<?php
/**
 * One bounded run of IndexNow: takes a batch of the queue, sends it and settles it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use Closure;
use MagneroSEO\Domain\IndexNow\Backoff;
use MagneroSEO\Domain\IndexNow\Config;
use MagneroSEO\Domain\IndexNow\History;
use MagneroSEO\Domain\IndexNow\Judge;
use MagneroSEO\Domain\IndexNow\Key;
use MagneroSEO\Domain\IndexNow\KeyVault;
use MagneroSEO\Domain\IndexNow\Limits;
use MagneroSEO\Domain\IndexNow\Origin;
use MagneroSEO\Domain\IndexNow\Payload;
use MagneroSEO\Domain\IndexNow\QueueState;
use MagneroSEO\Domain\IndexNow\Result;
use MagneroSEO\Domain\IndexNow\Verdict;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * The only place that sends. One run, in this order, never more than one batch of at most TICK_URLS pages:
 *
 *  1. Gates, read from the stored rows themselves: the module is on, a key exists, the home address is a usable HTTPS origin, the key store opens and
 *     its key is the one the configuration refers to. Anything else answers with a fixed word and sends nothing.
 *  2. Takes a lease on the head of the queue by compare-and-swap (QueueState::claim). Only one run holds a lease; a lease that expired is taken over.
 *     While the sending is halted, a retry is not due or another run holds the batch, nothing is taken.
 *  3. Judges every page of the batch again, now (Judge, in bounded rounds): a page that is no longer public, indexable and canonical, whose address
 *     changed outside the site, or that a redirect rule claims, is left out and counted. Two pages with one address are sent once. Nothing is crawled. The same judgement is made again,
 *     on the pages that are left, after the check of the key file and before every POST (steps 5 and 6 are waits on the network), so that what changed meanwhile is seen at the send.
 *     A judgement that cannot be read (Judgement::read() answers null) is not a refusal: nothing more is verified or sent, the pages that are not settled stay queued and the run
 *     retries with the backoff, then halts (never gives up) with the word judge_unavailable; what an earlier POST of the same run already settled stays settled.
 *  4. Before it asks for the key file and before EVERY request that sends (the first POST included) the run asks, from the stored rows, whether it
 *     may still go on: the configuration is still the one it started under (on, same epoch, same key) AND the batch is still its own and its lease
 *     has not run out (QueueState::held). When less than RENEW_MARGIN seconds of the lease are left it is renewed by compare-and-swap first, so the
 *     lease covers the longest request. A run that finds itself replaced (the queue was emptied, the lease was taken over, the epoch moved) sends
 *     nothing more and clears nothing of the run that replaced it. What no check can remove is the request already in flight when the batch is
 *     taken from it: that is the "at least once" below, not a licence to send knowingly after the loss was seen.
 *  5. Checks that the key file of the site is reachable and says the key (Submitter::verify_key), before any real submission. A missing file, a
 *     wrong body, a redirect or a blocked request halts the sending until a person acts; a file that could not be reached at all is a failure that
 *     may pass and is retried with the backoff.
 *  6. Sends the list in POSTs of at most 10,000 URLs and 2 MiB each (Payload::split), in order, and stops at the first answer that is not final.
 *  7. Settles the queue by compare-and-swap, only while the run still owns its lease (QueueState::owns): the pages that are done leave the list,
 *     a retryable failure sets the retry wait (Backoff), a refused key or host halts the sending, and a batch that failed MAX_ATTEMPTS times is given up
 *     and counted. A run that lost its lease settles nothing and cannot clear another run's batch or bring back a configuration that changed.
 *  8. Records what happened in the history (a second row) and asks for the next run when pages are left.
 *
 * Atomicity, honestly: the notification to the other server and the two rows (the queue and the history) cannot be one transaction. A run that dies
 * after the POST and before step 7 leaves the lease to expire and the next run sends the same pages again: at-least-once, never claimed exactly-once.
 * The judgement of the pages and the request that follows it are not one atomic action either: a page can change in the moments between the judgement made for a POST and the request leaving.
 * That window is made as short as the code can make it (the pages are judged after every wait that is known, and only the gate of step 4 stands between the judgement and the request) and is not
 * claimed to be closed.
 * A 200 only means the service received the URLs; the product never records or says that a page was crawled or indexed.
 */
final class Worker {

	/**
	 * Pages that are loaded into the caches and judged together.
	 */
	private const JUDGE_CHUNK = 200;

	/**
	 * Most pages one run takes.
	 *
	 * @var int
	 */
	private readonly int $tick_urls;

	/**
	 * Creates the worker.
	 *
	 * @param ConfigStore  $config    The stored configuration.
	 * @param QueueStore   $queue     The stored queue.
	 * @param HistoryStore $history   The stored history.
	 * @param KeyVault     $vault     The encrypted key store.
	 * @param Judge        $judge     The judge of a page.
	 * @param Submitter    $submitter The requests.
	 * @param Scheduler    $schedule  The scheduler of the next run.
	 * @param Context      $context   The time and the random source.
	 * @param Closure      $home      Returns the configured home address (home_url( '/' )).
	 * @param int          $tick_urls Most pages one run takes (TICK_URLS; a test may give another, never above the capacity).
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly QueueStore $queue,
		private readonly HistoryStore $history,
		private readonly KeyVault $vault,
		private readonly Judge $judge,
		private readonly Submitter $submitter,
		private readonly Scheduler $schedule,
		private readonly Context $context,
		private readonly Closure $home,
		int $tick_urls = Limits::TICK_URLS,
	) {
		$this->tick_urls = max( 1, min( Limits::MAX_PENDING, $tick_urls ) );
	}

	/**
	 * The callback of the cron event: one run, and the next one asked for when pages are left. Nothing runs while the module is off, and the
	 * event is cleared then, so a switched-off module leaves no schedule behind.
	 */
	public function tick(): void {
		$stored = $this->config->fresh();

		if ( null === $stored['config'] || ! $stored['config']->enabled ) {
			$this->schedule->clear();

			return;
		}

		$this->run( History::CRON );
	}

	/**
	 * One run.
	 *
	 * @param string $started_by History::CRON or History::MANUAL.
	 */
	public function run( string $started_by = History::CRON ): Result {
		try {
			return $this->execute( History::MANUAL === $started_by ? History::MANUAL : History::CRON );
		} finally {
			$this->rearm();
		}
	}

	/**
	 * Asks for the next run when pages are left and nothing stops them: at the retry time, after the lease of another run, or after the usual delay.
	 */
	private function rearm(): void {
		$stored = $this->config->fresh();

		if ( null === $stored['config'] || ! $stored['config']->enabled ) {
			return;
		}

		$state = $this->queue->read( $stored['config']->epoch )['queue'];

		if ( null === $state || array() === $state->items || null !== $state->halt ) {
			return;
		}

		$now = $this->context->now();
		$due = max( $now + Limits::TICK_DELAY, $state->retry['n'] ?? 0, $state->lease['u'] ?? 0 );

		$this->schedule->schedule( max( 1, $due - $now ) );
	}

	/**
	 * The run itself (see the class comment).
	 *
	 * @param string $started_by History::CRON or History::MANUAL.
	 */
	private function execute( string $started_by ): Result {
		$now    = $this->context->now();
		$config = $this->config->fresh()['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( ! $config->enabled ) {
			return new Result( Result::DISABLED );
		}

		if ( ! $config->has_key() ) {
			return new Result( Result::NO_KEY );
		}

		$inspected = Origin::inspect( (string) ( $this->home )() );
		$origin    = $inspected['origin'];

		if ( null === $origin ) {
			return new Result( Result::ORIGIN, $inspected['problem'] );
		}

		$vault = $this->vault->read();
		$key   = $vault['key'];

		if ( KeyVault::OPEN !== $vault['state'] || null === $key ) {
			return new Result( Result::LOCKED, $vault['state'] );
		}

		if ( ! hash_equals( $config->key_ref, Key::ref( $key ) ) ) {
			return new Result( Result::BLOCKED, 'key_mismatch' );
		}

		$token = $this->context->random( 16 );
		$taken = $this->claim( $token, $now, $config );

		if ( $taken instanceof Result ) {
			return $taken;
		}

		$ids   = $taken->head( $taken->lease['n'] ?? 0 );
		$plan  = $this->plan( $ids, $origin );
		$prior = $taken->retry['a'] ?? 0;

		// A page that could not be judged is unknown, not refused: the whole batch stays (retry, then halt), and the key file is not asked for.
		if ( null === $plan ) {
			$stop = self::judge_unavailable( $prior + 1 );

			return $this->close( $this->settle( $token, $config->epoch, 0, array(), $stop, $prior + 1 ), $now, array( self::judge_row( $stop, $prior + 1 ) ), $started_by, array(), '' );
		}

		if ( array() === $plan['urls'] ) {
			$skipped = array( 'skipped' => count( $plan['skip'] ) );

			return $this->close( $this->settle( $token, $config->epoch, count( $ids ), $skipped, null ), $now, array( array( History::SKIPPED, 0, 0, 1, 'not_eligible' ) ), $started_by, $skipped, '' );
		}

		// The judging above may have taken a while: before the first request of the run, the key file included, it asks whether it may go on.
		$gate = $this->may_send( $token, $config );

		if ( '' !== $gate ) {
			return $this->abandon( $gate, $token, $config );
		}

		$problem = $this->submitter->verify_key( $origin, $key );

		if ( '' !== $problem ) {
			return $this->key_problem( $problem, $token, $config, $prior, count( $plan['urls'] ), $now, $started_by );
		}

		// The key file was a wait on the network: what the judging above said about the pages is not trusted for the send (send_all() judges what is left again before every POST).
		return $this->send_all( $token, $config, $origin, $key, $ids, $prior, $now, $started_by );
	}

	/**
	 * Ends a run that found, before it asked anything of any server, that it may not go on: a configuration that changed gives its batch back (the
	 * lease only, nothing else of the queue changes); a batch that is not its own any more is left to whoever has it, and nothing of it is touched.
	 *
	 * @param string $why    "changed" or "lost".
	 * @param string $token  The token of the run.
	 * @param Config $config The configuration the run works under.
	 */
	private function abandon( string $why, string $token, Config $config ): Result {
		if ( 'changed' !== $why ) {
			return new Result( Result::BUSY, 'stale' );
		}

		$this->queue->update( static fn ( QueueState $state ): ?QueueState => $state->release( $token ), $config->epoch );

		return new Result( Result::NOTHING, 'changed' );
	}

	/**
	 * Takes the head of the queue for this run: brings the queue to the epoch of the configuration first (a change of the switch or of the key
	 * ends every lease, retry wait and halt of the older epoch), then claims.
	 *
	 * @param string $token  The token of the run.
	 * @param int    $now    The Unix time.
	 * @param Config $config The configuration this run works under.
	 * @return Result|QueueState The answer that says why nothing was taken, or the queue this run owns.
	 */
	private function claim( string $token, int $now, Config $config ): Result|QueueState {
		$count   = $this->tick_urls;
		$refused = false;
		$taken   = $this->queue->update(
			static function ( QueueState $state ) use ( $token, $now, $config, $count, &$refused ): ?QueueState {
				// The epoch only moves forward: a queue that is already under a newer epoch than this run's configuration belongs to a newer
				// configuration, and this run (which still holds the older one) takes nothing and changes nothing.
				if ( $state->epoch > $config->epoch ) {
					$refused = true;

					return null;
				}

				$refused = false;
				$synced  = $state->with_epoch( $config->epoch );

				return $synced->claim( $token, $now, $count ) ?? ( $synced === $state ? null : $synced );
			},
			$config->epoch
		);

		if ( $refused ) {
			return new Result( Result::NOTHING, 'changed' );
		}

		if ( QueueStore::CONFLICT === $taken['status'] ) {
			return new Result( Result::BUSY );
		}

		if ( QueueStore::BLOCKED === $taken['status'] ) {
			return new Result( Result::BLOCKED, 'queue' );
		}

		$queue = $taken['queue'];

		if ( QueueStore::FAILED === $taken['status'] || null === $queue ) {
			return new Result( Result::FAILED, 'queue' );
		}

		if ( ! $queue->owns( $token ) ) {
			$why = $queue->block( $now );

			return new Result( Result::NOTHING, '' === $why ? 'busy' : $why, $queue->revision );
		}

		return $queue;
	}

	/**
	 * Judges every page of the batch again and cuts the list of addresses.
	 *
	 * @param array  $ids    The pages of the batch, in queue order.
	 * @param Origin $origin The site origin.
	 * @return array{urls: list<string>, where: list<int>, skip: array<int, true>}|null The addresses to send, the position of each in the batch and the positions that are left out; null when any page could not be judged (nothing is then left out or sent).
	 *
	 * @phpstan-param list<int> $ids
	 */
	private function plan( array $ids, Origin $origin ): ?array {
		$urls = array();
		$to   = array();
		$skip = array();
		$seen = array();

		foreach ( array_chunk( $ids, self::JUDGE_CHUNK, true ) as $part ) {
			$answers = Judgement::read( $this->judge, array_values( $part ), $origin );

			if ( null === $answers ) {
				return null;
			}

			foreach ( $part as $position => $id ) {
				$url = $answers[ $id ]['url'];

				if ( null === $url || isset( $seen[ $url ] ) || '' !== $origin->admits( $url ) ) {
					$skip[ $position ] = true;

					continue;
				}

				$seen[ $url ] = true;
				$urls[]       = $url;
				$to[]         = $position;
			}
		}

		return array(
			'urls'  => $urls,
			'where' => $to,
			'skip'  => $skip,
		);
	}

	/**
	 * Whether the configuration is still the one the run works under: on, the same epoch and the same key.
	 *
	 * @param Config $config The configuration the run works under.
	 */
	private function unchanged( Config $config ): bool {
		$now = $this->config->fresh()['config'];

		return null !== $now && $now->enabled && $now->epoch === $config->epoch && hash_equals( $config->key_ref, $now->key_ref );
	}

	/**
	 * Whether the run may go on to a request now, from the stored rows: an empty text when it may, "changed" when the configuration is not the one it
	 * started under (switched off, a new key), "lost" when the batch is not its own any more or its lease has run out. A lease that is live but near its
	 * end is renewed first (compare-and-swap), so that it covers the request that is about to be made.
	 *
	 * @param string $token  The token of the run.
	 * @param Config $config The configuration the run works under.
	 */
	private function may_send( string $token, Config $config ): string {
		if ( ! $this->unchanged( $config ) ) {
			return 'changed';
		}

		$now  = $this->context->now();
		$kept = false;
		$done = $this->queue->update(
			static function ( QueueState $state ) use ( $token, $now, &$kept ): ?QueueState {
				$held = $state->held( $token, $now );
				$kept = null !== $held;

				return $held === $state ? null : $held;
			},
			$config->epoch
		);

		return $kept && in_array( $done['status'], array( QueueStore::APPLIED, QueueStore::UNCHANGED ), true ) ? '' : 'lost';
	}

	/**
	 * Sends what is left of the batch in POSTs and settles the queue. Before every POST, the first included (it follows the check of the key file, a wait on the network of its own, and every later POST
	 * follows the wait for the one before), the run asks again whether it may go on (may_send(): the configuration, the lease) and judges the pages that are left again, so that a page that stopped being
	 * public, was protected or deleted, or whose address moved while the run waited is left out or sent under its new address. The pages that are left out are consumed with the POST that follows them
	 * (or with the end of the batch) and counted, never kept for ever. What no check can remove is the moment between the last judgement and the request leaving: that is the "at least once" of the
	 * class comment, not a licence to send knowingly after a change was seen.
	 *
	 * @param string $token      The token of the run.
	 * @param Config $config     The configuration the run works under.
	 * @param Origin $origin     The origin.
	 * @param string $key        The key.
	 * @param array  $ids        The pages of the batch, in queue order.
	 * @param int    $prior      The failed tries of this batch before this run.
	 * @param int    $now        The Unix time at the start of the run.
	 * @param string $started_by CRON or MANUAL.
	 *
	 * @phpstan-param list<int> $ids
	 */
	private function send_all( string $token, Config $config, Origin $origin, #[\SensitiveParameter] string $key, array $ids, int $prior, int $now, string $started_by ): Result {
		$total    = count( $ids );
		$rows     = array();
		$delta    = array(
			'received'  => 0,
			'verifying' => 0,
			'failed'    => 0,
			'skipped'   => 0,
		);
		$consumed = 0;
		$number   = 0;
		$stop     = null;
		$attempt  = $prior + 1;
		$detail   = '';

		while ( $consumed < $total ) {
			$attempt = $number > 0 ? 1 : $prior + 1;
			$left    = array_slice( $ids, $consumed );
			$plan    = $this->plan( $left, $origin );

			// A recheck that cannot be read stops before the next send and before the next page is consumed: what was already sent (consumed, delta, rows) is
			// settled as it is, and the unknown rest waits for the retry, or for a person once the tries are used up. Nothing is relabelled, dropped or skipped.
			if ( null === $plan ) {
				$stop   = self::judge_unavailable( $attempt );
				$rows[] = self::judge_row( $stop, $attempt );

				break;
			}

			// Nothing that is left is eligible now: all of it is left out and counted, and nothing is sent for it.
			if ( array() === $plan['urls'] ) {
				$delta['skipped'] += count( $left );
				$rows[]            = array( History::SKIPPED, 0, 0, 1, 'not_eligible' );
				$consumed          = $total;

				break;
			}

			// Before every POST, the first included, the run asks again whether it may still send (see the class comment). The pages were judged just before and nothing but this question stands between that
			// judgement and the request.
			$gate = $this->may_send( $token, $config );

			if ( '' !== $gate ) {
				$detail = $gate;

				break;
			}

			$chunks = Payload::split( $plan['urls'], $origin->host, $key, $origin->key_location( $key ) );
			$chunk  = $chunks[0];
			$size   = count( $chunk );
			$first  = $plan['where'][0];
			$next   = $size < count( $plan['urls'] ) ? $plan['where'][ $size ] : count( $left );

			$verdict = $this->submitter->send( $origin, $key, $chunk );

			if ( $verdict->took() ) {
				$kind = Verdict::RECEIVED === $verdict->kind ? 'received' : 'verifying';

				$delta[ $kind ]   += $size;
				$delta['skipped'] += $next - $size;
				$rows[]            = array( Verdict::RECEIVED === $verdict->kind ? History::RECEIVED : History::VERIFYING, $verdict->status, $size, $attempt, $verdict->code );
				$consumed         += $next;

				++$number;

				continue;
			}

			if ( Verdict::DROP === $verdict->kind ) {
				$delta['failed']  += $size;
				$delta['skipped'] += $next - $size;
				$rows[]            = array( History::FAILED, $verdict->status, $size, $attempt, $verdict->code );
				$consumed         += $next;

				++$number;

				continue;
			}

			if ( Verdict::RETRY === $verdict->kind && Backoff::exhausted( $attempt ) ) {
				$delta['failed']  += $size;
				$delta['skipped'] += $next - $size;
				$rows[]            = array( History::FAILED, $verdict->status, $size, $attempt, 'max_attempts' );
				$consumed         += $next;

				break;
			}

			// The pages that come before the first address of the chunk were left out: they are settled, the chunk and everything after it waits.
			$delta['skipped'] += $first;
			$consumed         += $first;
			$rows[]            = array( Verdict::HALT === $verdict->kind ? History::BLOCKED : History::RETRY, $verdict->status, $size, $attempt, $verdict->code );
			$stop              = $verdict;

			break;
		}

		if ( 'lost' === $detail && 0 === $consumed ) {
			$released = $this->queue->update( static fn ( QueueState $state ): ?QueueState => $state->release( $token ), $config->epoch );

			return QueueStore::APPLIED === $released['status'] ? new Result( Result::NOTHING, 'lost' ) : new Result( Result::BUSY, 'stale' );
		}

		return $this->close( $this->settle( $token, $config->epoch, $consumed, $delta, $stop, $attempt ), $now, $rows, $started_by, $delta, $detail );
	}

	/**
	 * The verdict of a batch whose pages could not be judged: tried again with the backoff, and halted (never given up) once the tries are used up,
	 * so that the pages that wait are kept for a person.
	 *
	 * @param int $attempt The failed tries of the batch counting this run.
	 */
	private static function judge_unavailable( int $attempt ): Verdict {
		return Backoff::exhausted( $attempt ) ? Verdict::halted( 'judge_unavailable' ) : Verdict::retry_later( 'judge_unavailable' );
	}

	/**
	 * The history row of a batch whose pages could not be judged: no request was made, so no status and no addresses.
	 *
	 * @param Verdict $stop    What judge_unavailable() answered.
	 * @param int     $attempt The failed tries of the batch counting this run.
	 * @return array{0: string, 1: int, 2: int, 3: int, 4: string}
	 */
	private static function judge_row( Verdict $stop, int $attempt ): array {
		return array( Verdict::HALT === $stop->kind ? History::BLOCKED : History::RETRY, 0, 0, $attempt, $stop->code );
	}

	/**
	 * A key file that could not be confirmed: halted for a missing file, a wrong body, a redirect or a blocked request; a failure that may pass
	 * (nothing could be reached) is retried with the backoff, and halted after MAX_ATTEMPTS tries.
	 *
	 * @param string $problem    The fixed word of Submitter::verify_key().
	 * @param string $token      The token of the run.
	 * @param Config $config     The configuration the run works under.
	 * @param int    $prior      The failed tries of this batch before this run.
	 * @param int    $urls       How many addresses the batch holds.
	 * @param int    $now        The Unix time.
	 * @param string $started_by CRON or MANUAL.
	 */
	private function key_problem( string $problem, string $token, Config $config, int $prior, int $urls, int $now, string $started_by ): Result {
		$attempt = $prior + 1;
		$halt    = 'key_unreachable' !== $problem || Backoff::exhausted( $attempt );
		$stop    = $halt ? Verdict::halted( $problem ) : Verdict::retry_later( $problem );
		$rows    = array( array( $halt ? History::BLOCKED : History::RETRY, 0, $urls, $attempt, $problem ) );

		return $this->close( $this->settle( $token, $config->epoch, 0, array(), $stop, $attempt ), $now, $rows, $started_by, array(), '' );
	}

	/**
	 * Settles the queue for the run: the end of the batch (no stop), a failure that may pass (a retry verdict) or a halt, only while the run still
	 * owns its lease.
	 *
	 * @param string             $token    The token of the run.
	 * @param int                $epoch    The epoch of the configuration (a queue that is not stored yet starts under it).
	 * @param int                $consumed How many pages of the batch are done.
	 * @param array<string, int> $delta    The growth of the counters.
	 * @param Verdict|null       $stop     The verdict that stopped the run, null when it ended.
	 * @param int                $attempt  The failed tries of the batch counting this run.
	 * @return array{status: string, queue: QueueState|null, stale: bool}
	 */
	private function settle( string $token, int $epoch, int $consumed, array $delta, ?Verdict $stop, int $attempt = 1 ): array {
		$stale = false;
		$now   = $this->context->now();
		$done  = $this->queue->update(
			static function ( QueueState $state ) use ( $token, $consumed, $delta, $stop, $now, $attempt, &$stale ): ?QueueState {
				$next = match ( true ) {
					null === $stop => $state->finish( $token, $consumed, $delta ),
					Verdict::HALT === $stop->kind => $state->halt_with( $token, $consumed, $delta, $stop->code, $now ),
					default => $state->defer( $token, $consumed, $delta, $attempt, $now + Backoff::delay( $attempt, $stop->retry_after ), $stop->code ),
				};

				$stale = null === $next;

				return $next;
			},
			$epoch
		);

		return array(
			'status' => $done['status'],
			'queue'  => $done['queue'],
			'stale'  => $stale,
		);
	}

	/**
	 * Records the history of the run and builds its answer.
	 *
	 * @param array{status: string, queue: QueueState|null, stale: bool} $settled    What settle() answered.
	 * @param int                                                        $now        The Unix time at the start of the run.
	 * @param list<array{0: string, 1: int, 2: int, 3: int, 4: string}>  $rows       The history rows: kind, status, URLs, try, word.
	 * @param string                                                     $started_by CRON or MANUAL.
	 * @param array<string, int>                                         $delta      The growth of the counters.
	 * @param string                                                     $detail     A fixed word that says the run was cut short, empty for none.
	 */
	private function close( array $settled, int $now, array $rows, string $started_by, array $delta, string $detail ): Result {
		$time     = max( $now, $this->context->now() );
		$recorded = HistoryStore::UNCHANGED;

		if ( array() !== $rows ) {
			$recorded = $this->history->update(
				static function ( History $history ) use ( $rows, $time, $started_by ): History {
					foreach ( $rows as $row ) {
						$history = $history->with_row( $time, $row[0], $row[1], $row[2], $row[3], $row[4], $started_by, $time );
					}

					return $history;
				}
			)['status'];
		}

		$queue = $settled['queue'];
		$data  = array(
			'received'  => $delta['received'] ?? 0,
			'verifying' => $delta['verifying'] ?? 0,
			'failed'    => $delta['failed'] ?? 0,
			'skipped'   => $delta['skipped'] ?? 0,
			'pending'   => null === $queue ? 0 : $queue->pending(),
			'history'   => in_array( $recorded, array( HistoryStore::APPLIED, HistoryStore::UNCHANGED ), true ) ? 'recorded' : 'not_recorded',
		);
		$last  = array() === $rows ? null : $rows[ count( $rows ) - 1 ];

		if ( null !== $last && '' !== $last[4] ) {
			$data['last_word'] = $last[4];
		}

		$revision = null === $queue ? 0 : $queue->revision;

		// A configuration that changed under the run is the reason it stopped, whether or not the lease it held was ended by the same change.
		if ( 'changed' === $detail ) {
			return new Result( Result::NOTHING, 'changed', $revision, $data );
		}

		if ( $settled['stale'] ) {
			return new Result( Result::BUSY, 'stale', $revision, $data );
		}

		if ( QueueStore::APPLIED !== $settled['status'] && QueueStore::UNCHANGED !== $settled['status'] ) {
			return new Result( Result::FAILED, 'queue', 0, $data );
		}

		if ( '' !== $detail ) {
			return new Result( Result::NOTHING, $detail, $revision, $data );
		}

		$stopped = null !== $last && in_array( $last[0], array( History::RETRY, History::BLOCKED ), true );

		return new Result( $stopped ? Result::UNAVAILABLE : Result::OK, $stopped ? $last[4] : '', $revision, $data );
	}
}
