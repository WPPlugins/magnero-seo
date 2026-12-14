<?php
/**
 * The operations of the Google tools that can lead to a request to Google: run, queue and process.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\Answer;
use MagneroSEO\Domain\Analytics\GoogleTools\CentralToolIdentity;
use MagneroSEO\Domain\Analytics\GoogleTools\Identity;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\PageSpeedRequest;
use MagneroSEO\Domain\Analytics\GoogleTools\QueueState;
use MagneroSEO\Domain\Analytics\GoogleTools\Results;
use MagneroSEO\Domain\Analytics\GoogleTools\Watchlist;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * Everything the screen and the tools do that sends, or queues work that sends, an address to Google. Every method is a REAL operation of the shared services (the same course for a person and for a tool;
 * there is no stand-in): it asks who is asking, applies the same looks as the queue's run (Boundary: rights, switches, the connection and its identity, the object and its address, the key), and only then acts.
 *
 * - inspect() and its dry run: one URL Inspection of one object now (the Runner's course: budget, token of this very connection, the last look, the request, the look after, the stored result). The dry run
 *   makes every look and says what would be sent and whether the local budget allows it; it asks nobody, writes nothing and counts nothing;
 * - enqueue_inspections(), watch_refresh(), pagespeed_run(): put units in the queue under the identity that is current now and the person who asked as the actor (the queue sends nothing by itself in these calls;
 *   its units are sent by process() or by the schedule, each under the actor's rights read again). A dry run judges the same things and writes nothing. Enqueueing is a promise to send once a person or the schedule
 *   processes it: nothing is said to be sent, and no enqueue is reported as done when the queue could not take the job;
 * - process(): one bounded run of the queue now (see Worker); only the jobs of the person (or every job for an administrator).
 *
 * Every refusal is a fixed word (see Boundary and Targets); a failure of the provider is told apart from a verdict (a page that is not indexed is a result, a quota answer is a failure with its own word). Nothing
 * here claims that a request was received, indexed or measured beyond what the answer of the provider said, and nothing is exactly once.
 */
final class Actions {

	/**
	 * The words that hold for every object of a call (they end it at once instead of being listed per object).
	 */
	private const CALL_WORDS = array( 'module_off', 'disabled', 'not_connected', 'reauthorize', 'no_property', 'connection_blocked', 'settings_unreadable', 'watchlist_unreadable', 'no_disclosure', 'key_missing', 'key_locked', 'key_mismatch', 'schedule_off', 'identity_changed', 'central_not_ready', 'backend_changed', 'backend_unavailable' );

	/**
	 * Creates the operations.
	 *
	 * @param Store                $watchlist  The store of the watchlist.
	 * @param Queue                $queue      The queue.
	 * @param Boundary             $boundary   The conditions, read fresh.
	 * @param Runner               $runner     The runner of one unit.
	 * @param Authority            $authority  The rights.
	 * @param Connection           $connection The Search Console connection (the site).
	 * @param Worker               $worker     The run that processes the queue.
	 * @param Scheduler            $schedule   The scheduler of the next run.
	 * @param Context              $context    The request facts.
	 * @param CentralTools|null    $central    The central backend (none: every path is the direct one). While the stored backend is "central", URL Inspection and the watchlist are only ever QUEUED (accepted, pending: never run or shown as finished here) under the full central identity of the person who asked; "blocked" refuses; neither falls back to the direct path.
	 * @param CentralBoundary|null $cboundary  The central looks (the same ones the queued unit is judged by).
	 *
	 * @phpstan-param Store<Watchlist> $watchlist
	 */
	public function __construct(
		private readonly Store $watchlist,
		private readonly Queue $queue,
		private readonly Boundary $boundary,
		private readonly Runner $runner,
		private readonly Authority $authority,
		private readonly Connection $connection,
		private readonly Worker $worker,
		private readonly Scheduler $schedule,
		private readonly Context $context,
		private readonly ?CentralTools $central = null,
		private readonly ?CentralBoundary $cboundary = null,
	) {
	}

	/**
	 * The backend selected now (read from the row): "direct" when the site has no central parts.
	 */
	private function mode(): string {
		return null === $this->central || null === $this->cboundary ? CentralTools::DIRECT : $this->central->mode();
	}

	/**
	 * One URL Inspection of one object now, or (for a dry run) the check of it. It asks Google for the INDEXED version of the address: it cannot test whether the page could be indexed now and it cannot ask for it
	 * to be indexed. A result it stores is also given a cleanup opportunity (Worker::arrange_retention(): one single event of the cron hook at the expiry, asked for AFTER the answer is known and never changing it).
	 *
	 * @param string $kind "post", "term" or "url".
	 * @param int    $id   The ID.
	 * @param bool   $dry  Whether to only check.
	 */
	public function inspect( string $kind, int $id, bool $dry ): Answer {
		$user = $this->authority->user();

		if ( ! in_array( $kind, Results::KINDS, true ) || $id < 1 ) {
			return Answer::no( Result::INVALID, 'object' );
		}

		if ( ! $this->authority->may_read_object( $user, $kind, $id ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		if ( CentralTools::DIRECT !== $this->mode() ) {
			return $this->inspect_central( $user, $kind, $id, $dry );
		}

		if ( $dry ) {
			$look = $this->boundary->inspection( $user, $kind, $id, null );

			if ( '' !== $look['word'] || null === $look['binding'] ) {
				return self::refusal( '' === $look['word'] ? 'connection_blocked' : $look['word'] );
			}

			$wait = $this->queue->peek( Limits::ENDPOINT_INSPECTION, Identity::target( $look['binding']->to_array() ), $this->context->now(), Limits::INSPECTION_MINUTE, Limits::INSPECTION_DAY );

			return Answer::ok(
				array(
					'preview' => array(
						'would_send' => null === $wait,
						'blocked_by' => null === $wait ? '' : $wait['word'],
						'retry_at'   => null === $wait ? 0 : $wait['retry_at'],
						'object'     => array(
							'kind'  => $kind,
							'id'    => $id,
							'label' => $look['label'],
						),
						'url'        => $look['url'],
						'sends'      => 'This address, to the Google Search Console URL Inspection API, under the connected property. The answer describes the version of the page Google has indexed; it is no live test and no request to index.',
					),
				)
			);
		}

		$run    = $this->runner->inspect( $user, $kind, $id, null );
		$answer = self::from_run( $run );

		// A single inspection never reaches the worker, so a result it stored (or may have stored: "uncertain") would have no tick of its own that cleans it up when it expires. The worker is asked for that one tick;
		// what it answers changes nothing of the answer above (the receipt of the provider and the state of the row stay as they are), and it is no promise of a cleanup. Nothing is asked when the row is proved untouched.
		if ( 'no' !== self::written_of( $run ) ) {
			$this->worker->arrange_retention();
		}

		return $answer;
	}

	/**
	 * One URL Inspection under the CENTRAL backend: never run here and never shown as finished. A dry run makes the same looks as the queued unit (the named person's rights, switches, the central identity, the public
	 * address inside the property) and says what would be queued; nothing is written. Otherwise ONE unit is durably queued under the full central identity of the person who asked (the actor of the job is that person),
	 * and the answer says it was accepted and is pending (word "queued"): the result appears in the stored results only after the queue ran it through the central session. A backend that is unreadable refuses;
	 * nothing falls back to the direct token, report or inspection.
	 *
	 * @param int    $user The person.
	 * @param string $kind "post", "term" or "url".
	 * @param int    $id   The ID.
	 * @param bool   $dry  Whether to only check.
	 */
	private function inspect_central( int $user, string $kind, int $id, bool $dry ): Answer {
		$look = null === $this->cboundary ? array(
			'word'  => 'backend_unavailable',
			'ident' => null,
		) : $this->cboundary->inspection( $user, $kind, $id, null );

		if ( '' !== $look['word'] || null === $look['ident'] ) {
			return self::refusal( '' === $look['word'] ? 'central_not_ready' : $look['word'] );
		}

		if ( $dry ) {
			$wait = $this->queue->peek( Limits::ENDPOINT_INSPECTION, substr( CentralToolIdentity::digest( $look['ident'] ), 0, 16 ), $this->context->now(), Limits::INSPECTION_MINUTE, Limits::INSPECTION_DAY );

			return Answer::ok(
				array(
					'preview' => array(
						'would_queue' => 1,
						'would_send'  => null === $wait,
						'blocked_by'  => null === $wait ? '' : $wait['word'],
						'retry_at'    => null === $wait ? 0 : $wait['retry_at'],
						'object'      => array(
							'kind'  => $kind,
							'id'    => $id,
							'label' => $look['label'],
						),
						'url'         => $look['url'],
						'sends'       => 'This address, queued for the central Google service (Search Console URL Inspection, under the connected property). Nothing is run now: the result appears in the stored results once the queue has processed it. The answer describes the version of the page Google has indexed; it is no live test and no request to index.',
					),
				)
			);
		}

		$units  = array(
			array(
				'k'  => $kind,
				'id' => $id,
				'sg' => '',
				'cg' => '',
			),
		);
		$queued = $this->queue_job( QueueState::INSPECTION, $units, $look['ident'], array() );

		return $queued->is_ok() ? Answer::ok(
			$queued->data + array(
				'accepted' => true,
				'pending'  => true,
				'finished' => false,
			),
			$queued->attempted,
			0,
			'queued'
		) : $queued;
	}

	/**
	 * Queues the URL Inspection of up to Limits::MAX_BULK objects (or only checks them, for a dry run). Each object is judged on its own (the person's right on it, public, on this site, inside the property);
	 * the objects that fail are listed with their word and the others are queued.
	 *
	 * @param list<array{kind: string, id: int}> $targets The objects.
	 * @param bool                               $dry     Whether to only check.
	 */
	public function enqueue_inspections( array $targets, bool $dry ): Answer {
		$user = $this->authority->user();

		if ( ! $this->authority->may_read( $user ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$unique = array();

		foreach ( $targets as $target ) {
			if ( ! in_array( $target['kind'], Results::KINDS, true ) || $target['id'] < 1 ) {
				return Answer::no( Result::INVALID, 'object' );
			}

			$unique[ $target['kind'] . '|' . $target['id'] ] = $target;
		}

		if ( array() === $unique ) {
			return Answer::no( Result::INVALID, 'nothing' );
		}

		if ( count( $unique ) > Limits::MAX_BULK ) {
			return Answer::no( Result::INVALID, 'too_many' );
		}

		$units   = array();
		$refused = array();
		$binding = null;
		$mode    = $this->mode();
		$central = null;

		if ( CentralTools::BLOCKED === $mode ) {
			return self::refusal( 'backend_unavailable' );
		}

		foreach ( $unique as $target ) {
			$look = CentralTools::CENTRAL === $mode && null !== $this->cboundary ? $this->cboundary->inspection( $user, $target['kind'], $target['id'], null ) : $this->boundary->inspection( $user, $target['kind'], $target['id'], null );

			if ( '' === $look['word'] && ( null !== ( $look['binding'] ?? null ) || null !== ( $look['ident'] ?? null ) ) ) {
				$binding = $look['binding'] ?? null;
				$central = $look['ident'] ?? null;
				$units[] = array(
					'k'  => $target['kind'],
					'id' => $target['id'],
					'sg' => '',
					'cg' => '',
				);

				continue;
			}

			if ( in_array( $look['word'], self::CALL_WORDS, true ) ) {
				return self::refusal( $look['word'] );
			}

			$refused[] = array(
				'kind' => $target['kind'],
				'id'   => $target['id'],
				'word' => '' === $look['word'] ? 'connection_blocked' : $look['word'],
			);
		}

		if ( $dry || ( null === $binding && null === $central ) || array() === $units ) {
			return Answer::ok(
				array(
					'would_queue' => count( $units ),
					'refused'     => $refused,
				)
			);
		}

		return $this->queue_job( QueueState::INSPECTION, $units, null === $central ? Worker::ident( $binding ) : $central, $refused );
	}

	/**
	 * Queues the read of the watched keywords (every enabled one, or the one item), or only checks them (a dry run). Nothing is shown from the read except what a refresh stores.
	 *
	 * @param int  $item The id of one item, 0 for every enabled item.
	 * @param bool $dry  Whether to only check.
	 */
	public function watch_refresh( int $item, bool $dry ): Answer {
		$user = $this->authority->user();

		if ( ! $this->authority->may_read( $user ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$read = $this->watchlist->read( true );
		$list = $read['doc'];

		if ( ! $list instanceof Watchlist ) {
			return Answer::no( Store::UNAVAILABLE === $read['state'] ? Result::FAILED : Result::BLOCKED, $read['state'] );
		}

		$ids = array();

		foreach ( $list->items() as $one ) {
			if ( ( 0 === $item && $one->enabled ) || $one->id === $item ) {
				$ids[] = $one->id;
			}
		}

		if ( array() === $ids ) {
			return Answer::no( $item > 0 ? Result::NOT_FOUND : Result::INVALID, $item > 0 ? '' : 'nothing' );
		}

		$units   = array();
		$refused = array();
		$binding = null;
		$mode    = $this->mode();
		$central = null;

		if ( CentralTools::BLOCKED === $mode ) {
			return self::refusal( 'backend_unavailable' );
		}

		foreach ( $ids as $id ) {
			$look = CentralTools::CENTRAL === $mode && null !== $this->cboundary ? $this->cboundary->watch( $user, $id, null, QueueState::MANUAL ) : $this->boundary->watch( $user, $id, null, QueueState::MANUAL );

			if ( '' === $look['word'] && ( null !== ( $look['binding'] ?? null ) || null !== ( $look['ident'] ?? null ) ) ) {
				$binding = $look['binding'] ?? null;
				$central = $look['ident'] ?? null;
				$units[] = array(
					'k'  => 'item',
					'id' => $id,
					'sg' => '',
					'cg' => '',
				);

				continue;
			}

			if ( in_array( $look['word'], self::CALL_WORDS, true ) ) {
				return self::refusal( $look['word'] );
			}

			$refused[] = array(
				'item' => $id,
				'word' => '' === $look['word'] ? 'connection_blocked' : $look['word'],
			);
		}

		if ( $dry || ( null === $binding && null === $central ) || array() === $units ) {
			return Answer::ok(
				array(
					'would_queue' => count( $units ),
					'refused'     => $refused,
				)
			);
		}

		return $this->queue_jobs( QueueState::WATCHLIST, $units, null === $central ? Worker::ident( $binding ) : $central, $refused );
	}

	/**
	 * Queues PageSpeed measurements of one object (each chosen strategy and category is a run of its own: at most eight), or only checks them (a dry run). This sends the address of the page to Google (the
	 * PageSpeed Insights service) with the stored API key once the units are processed; it needs the disclosure accepted, the key stored and the object to be public on this site.
	 *
	 * @param string             $kind       "post", "term" or "url".
	 * @param int                $id         The ID.
	 * @param array<int, string> $strategies One or two of PageSpeedRequest::STRATEGIES.
	 * @param array<int, string> $categories One to four of PageSpeedRequest::CATEGORIES.
	 * @param bool               $dry        Whether to only check.
	 *
	 * @phpstan-param list<string> $strategies
	 * @phpstan-param list<string> $categories
	 */
	public function pagespeed_run( string $kind, int $id, array $strategies, array $categories, bool $dry ): Answer {
		$user = $this->authority->user();

		if ( ! in_array( $kind, Results::KINDS, true ) || $id < 1 ) {
			return Answer::no( Result::INVALID, 'object' );
		}

		if ( ! $this->authority->may_read_object( $user, $kind, $id ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$strategies = array_values( array_unique( $strategies ) );
		$categories = array_values( array_unique( $categories ) );

		if ( array() === $strategies || array() !== array_diff( $strategies, PageSpeedRequest::STRATEGIES ) ) {
			return Answer::no( Result::INVALID, 'strategies' );
		}

		if ( array() === $categories || array() !== array_diff( $categories, PageSpeedRequest::CATEGORIES ) ) {
			return Answer::no( Result::INVALID, 'categories' );
		}

		$look = $this->boundary->pagespeed( $user, $kind, $id, null, QueueState::MANUAL );

		if ( '' !== $look['word'] || null === $look['settings'] ) {
			return self::refusal( '' === $look['word'] ? 'key_missing' : $look['word'] );
		}

		$units = array();

		foreach ( $strategies as $strategy ) {
			foreach ( $categories as $category ) {
				$units[] = array(
					'k'  => $kind,
					'id' => $id,
					'sg' => $strategy,
					'cg' => $category,
				);
			}
		}

		if ( $dry ) {
			$wait = $this->queue->peek( Limits::ENDPOINT_PAGESPEED, $look['target'], $this->context->now(), Limits::PAGESPEED_MINUTE, Limits::PAGESPEED_DAY );

			return Answer::ok(
				array(
					'preview' => array(
						'would_queue' => count( $units ),
						'would_send'  => null === $wait,
						'blocked_by'  => null === $wait ? '' : $wait['word'],
						'retry_at'    => null === $wait ? 0 : $wait['retry_at'],
						'url'         => $look['url'],
						'sends'       => 'This address and the measurement settings, to Google PageSpeed Insights, with the stored API key. Every strategy and category is a separate Lighthouse run.',
					),
				)
			);
		}

		return $this->queue_job(
			QueueState::PAGESPEED,
			$units,
			array(
				'service'       => 'pagespeed',
				'site'          => $this->connection->site(),
				'client'        => '',
				'authorization' => '',
				'scope'         => '',
				'property'      => '',
				'key'           => $look['settings']->key()['binding'],
			),
			array()
		);
	}

	/**
	 * One bounded run of the queue now: only the units of the person's jobs (every job for an administrator), each under its own actor's rights read again.
	 *
	 * The answer says what the queue took, not only what ran. A run that stopped because it lost its place ("lease_lost": BUSY), because the queue could not mark a unit ("begin_failed") or could not record
	 * an outcome ("settle_failed"), or that left a unit executed but unrecorded ("unsettled"), is a FAILURE with that word and the counters, never a plain success; it is "attempted" when a unit was executed
	 * (a request may have left and cannot be called back; a unit whose outcome the queue did not take stays marked as sending and is tried again later, so its request may be sent again). A run that
	 * ended by itself is a success; the counters then also say how many executed units the queue refused to record because the job or the unit was cancelled, changed or taken over ("discarded").
	 * A unit that was executed and whose result was already written before the queue refused it keeps that result (the rows are separate; see the Runner).
	 */
	public function process(): Answer {
		$user = $this->authority->user();

		if ( ! $this->authority->may_read( $user ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$run = $this->worker->process( $user );

		if ( ! $run['ran'] ) {
			return match ( $run['word'] ) {
				'forbidden' => Answer::no( Result::FORBIDDEN ),
				'leased' => Answer::no( Result::BUSY, 'leased' ),
				'failed' => Answer::no( Result::FAILED ),
				default => Answer::no( Result::BLOCKED, 'queue' ),
			};
		}

		$counts    = self::run_counts( $run['counts'] );
		$word      = self::run_word( $run['word'], $counts );
		$attempted = $run['processed'] > 0;
		$data      = array(
			'processed' => $run['processed'],
			'counts'    => $counts,
			'word'      => $word,
		);

		if ( 'lease_lost' === $word ) {
			return Answer::no( Result::BUSY, $word, $attempted, $data );
		}

		if ( '' !== $word ) {
			return Answer::no( Result::FAILED, $word, $attempted, $data );
		}

		return Answer::ok( $data, $attempted );
	}

	/**
	 * Queues units in chunks of at most Limits::MAX_UNITS_PER_JOB so watchlists with more than 50 keywords do not fail with invalid/too_many.
	 *
	 * @param string                                                  $kind    A kind of job.
	 * @param list<array{k: string, id: int, sg: string, cg: string}> $units   The units.
	 * @param array<string, mixed>                                    $ident   The identity the job is made under.
	 * @param list<array<string, mixed>>                              $refused The objects that were refused, with their words.
	 */
	private function queue_jobs( string $kind, array $units, array $ident, array $refused ): Answer {
		if ( count( $units ) <= Limits::MAX_UNITS_PER_JOB ) {
			return $this->queue_job( $kind, $units, $ident, $refused );
		}

		$queued  = 0;
		$waiting = 0;
		$job     = 0;

		foreach ( array_chunk( $units, Limits::MAX_UNITS_PER_JOB ) as $chunk ) {
			$one = $this->queue_job( $kind, $chunk, $ident, $refused );

			if ( ! $one->is_ok() ) {
				if ( $queued > 0 || $waiting > 0 ) {
					break;
				}

				return $one;
			}

			$queued  += (int) ( $one->data['queued'] ?? 0 );
			$waiting += (int) ( $one->data['already_waiting'] ?? 0 );

			if ( isset( $one->data['job'] ) && is_int( $one->data['job'] ) ) {
				$job = $one->data['job'];
			}
		}

		$data = array(
			'queued'          => $queued,
			'already_waiting' => $waiting,
			'refused'         => $refused,
		);

		if ( $job > 0 ) {
			$data = array( 'job' => $job ) + $data;
		}

		return Answer::ok( $data, $queued > 0 );
	}

	/**
	 * Puts a job in the queue and asks for a tick.
	 *
	 * @param string                                                  $kind    A kind of job.
	 * @param list<array{k: string, id: int, sg: string, cg: string}> $units   The units.
	 * @param array<string, mixed>                                    $ident   The identity the job is made under.
	 * @param list<array<string, mixed>>                              $refused The objects that were refused, with their words.
	 */
	private function queue_job( string $kind, array $units, array $ident, array $refused ): Answer {
		$made = $this->queue->enqueue(
			array(
				'kind'   => $kind,
				'origin' => QueueState::MANUAL,
				'actor'  => $this->authority->user(),
				'ident'  => $ident,
				'units'  => $units,
			),
			$this->context->now()
		);

		if ( ! $made['ok'] ) {
			return match ( $made['word'] ) {
				'duplicate' => Answer::ok(
					array(
						'queued'          => 0,
						'already_waiting' => count( $units ),
						'refused'         => $refused,
					)
				),
				'busy', 'full', 'queue_conflict' => Answer::no( Result::BUSY, $made['word'] ),
				'invalid' => Answer::no( Result::INVALID, 'too_many' ),
				default => Answer::no( Result::FAILED, 'queue' ),
			};
		}

		$this->schedule->schedule( 1 );

		return Answer::ok(
			array(
				'job'             => $made['job'],
				'queued'          => $made['added'],
				'already_waiting' => count( $units ) - $made['added'],
				'refused'         => $refused,
			),
			true
		);
	}

	/**
	 * The answer for a word that refused a call.
	 *
	 * @param string $word The fixed word.
	 */
	private static function refusal( string $word ): Answer {
		return Answer::no( self::code_of( Runner::SKIPPED, $word ), $word );
	}

	/**
	 * The answer of a unit that was run now. It carries "stored" (the result was written AND the unit succeeded with it) and "written", the closed state of the row of the result: "yes" (written, proved),
	 * "uncertain" (a write was tried and not proved) or "no" (nothing of this call was written). An outcome that is not a success is a failure whatever "written" says, and a failure after a write
	 * ("stored_" or "maybe_stored_" words) is never an answer of "nothing was stored": its view stays out of the answer, the row stays, and the word and "written" say so.
	 *
	 * The policy for an answer of Google whose result was not proved written:
	 *  - "no" (the write was refused or lost its race, proved: nothing of this call is on the row): a PARTIAL success. The call is done, with the word "not_stored", "stored": false, "written": "no" and the answer of
	 *    Google in the view, so that what the request cost is not lost; it is never a "stored" success, and every transport shows the word and "written".
	 *  - "uncertain" (the write failed in a way that does not say whether the row changed), or the word "write_unproven": a FAILURE with the word "write_unproven", "written": "uncertain" and attempted. The view is NOT
	 *    returned (it cannot be called stored, and nothing may read as a plain success), and the answer says that the row may or may not hold the result, so that the caller reads the stored results first and does
	 *    not repeat the call blindly. A shape that cannot be read counts as "uncertain" (written_of()).
	 * The view stays out of every failure, so a result whose authority was lost after the write is never handed out.
	 *
	 * @param array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string} $run What the runner answered.
	 */
	private static function from_run( array $run ): Answer {
		$written = self::written_of( $run );
		$word    = $run['word'];
		$data    = array(
			'stored'   => $run['stored'],
			'written'  => $written,
			'retry_at' => $run['retry_at'],
		);

		if ( Runner::DONE === $run['outcome'] ) {
			// An uncertain persistence is never a success: a failure with its word, the row state and no view.
			if ( 'uncertain' === $written || 'write_unproven' === $word ) {
				return Answer::no(
					Result::FAILED,
					'write_unproven',
					true,
					array_merge(
						$data,
						array(
							'stored'  => false,
							'written' => 'uncertain',
						)
					)
				);
			}

			// A proved "not stored" is a partial success that never goes out without its word.
			if ( '' === $word && 'yes' !== $written ) {
				$word = 'not_stored';
			}

			return Answer::ok( $data + ( null === $run['view'] ? array() : array( 'result' => $run['view'] ) ), true, 0, $word );
		}

		return Answer::no( self::code_of( $run['outcome'], $word ), $word, $run['attempted'], $data );
	}

	/**
	 * The closed state of the row of the result of a run: "yes" when the runner says the result was stored, otherwise what the runner said if it is one of the three words, and "uncertain" for anything else
	 * (a state that cannot be named is never reported as "no").
	 *
	 * @param array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string} $run What the runner answered.
	 */
	private static function written_of( array $run ): string {
		if ( true === $run['stored'] ) {
			return 'yes';
		}

		return in_array( $run['written'], array( 'yes', 'no', 'uncertain' ), true ) ? $run['written'] : 'uncertain';
	}

	/**
	 * The counters of a run, closed: only the known words, each a whole number of at least zero.
	 *
	 * @param array<string, mixed> $counts What the worker counted.
	 * @return array<string, int>
	 */
	private static function run_counts( array $counts ): array {
		$out = array();

		foreach ( array( 'done', 'failed', 'skipped', 'retry', 'wait', 'lease_lost', 'discarded', 'unsettled' ) as $name ) {
			if ( isset( $counts[ $name ] ) && is_int( $counts[ $name ] ) && $counts[ $name ] >= 0 ) {
				$out[ $name ] = $counts[ $name ];
			}
		}

		return $out;
	}

	/**
	 * The word of a run: empty for a run that went on to the end, otherwise the word of a run that must not be told as a success: "lease_lost", "begin_failed", "settle_failed", "unsettled" (units were executed and the queue did not take their
	 * outcome, whatever the run said) or "queue" (a word of the worker this class does not know).
	 *
	 * @param string             $word   The word of the worker.
	 * @param array<string, int> $counts The counters, closed.
	 */
	private static function run_word( string $word, array $counts ): string {
		if ( in_array( $word, array( 'lease_lost', 'begin_failed', 'settle_failed' ), true ) ) {
			return $word;
		}

		if ( '' !== $word ) {
			return 'queue';
		}

		if ( ( $counts['lease_lost'] ?? 0 ) > 0 ) {
			return 'lease_lost';
		}

		return ( $counts['unsettled'] ?? 0 ) > 0 ? 'unsettled' : '';
	}

	/**
	 * Whether a word is the word of a unit that failed after a write was made or tried ("stored_", "maybe_stored_" or "not_stored_", then the word of the check that failed).
	 *
	 * @param string $word The fixed word.
	 */
	private static function is_stored_word( string $word ): bool {
		return 1 === preg_match( '/\A(?:maybe_stored|not_stored|stored)_[a-z0-9_]{1,30}\z/D', $word );
	}

	/**
	 * The code of Result an outcome and its word stand for.
	 *
	 * @param string $outcome A Runner outcome.
	 * @param string $word    The fixed word.
	 */
	private static function code_of( string $outcome, string $word ): string {
		if ( Runner::WAIT === $outcome ) {
			return Result::BUSY;
		}

		return match ( true ) {
			// A failure after a write is a failure, never "stale" (which says that nothing was changed).
			self::is_stored_word( $word ) => Result::FAILED,
			'forbidden' === $word => Result::FORBIDDEN,
			in_array( $word, array( 'disabled', 'module_off', 'no_disclosure' ), true ) => Result::DISABLED,
			in_array( $word, array( 'not_connected', 'no_property', 'key_missing', 'central_not_ready' ), true ) => Result::NOT_CONNECTED,
			'reauthorize' === $word => Result::AUTH,
			'quota' === $word => Result::QUOTA,
			in_array( $word, array( 'key_rejected', 'permission' ), true ) => Result::PERMISSION,
			'rejected' === $word => Result::INVALID,
			'malformed' === $word => Result::MALFORMED,
			in_array( $word, array( 'unavailable', 'busy' ), true ) => Result::UNAVAILABLE,
			in_array( $word, array( 'identity_changed', 'changed_before_token', 'changed_before_sending', 'changed_while_sending', 'changed_before_storing', 'scope_changed', 'backend_changed' ), true ) => Result::STALE,
			Runner::FAILED === $outcome => Result::FAILED,
			default => Result::BLOCKED,
		};
	}
}
