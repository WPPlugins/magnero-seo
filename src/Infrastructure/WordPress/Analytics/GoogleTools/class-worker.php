<?php
/**
 * The run that processes the queue of the Google tools: the cron tick and "process now".
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\CentralToolIdentity;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\QueueState;
use MagneroSEO\Domain\Analytics\GoogleTools\Settings;
use MagneroSEO\Domain\Analytics\GoogleTools\Watchlist;
use MagneroSEO\Domain\Connections\ReportBinding;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use Throwable;

/**
 * One bounded run over the queue. The same code serves the cron hook (on_tick(), which also looks at the schedules) and the person who presses "process now" (process(), only the units of the
 * jobs of that person, or of every person for an administrator). The course of a run:
 *
 *  - it takes the LEASE (a token and an expiry in the queue document): a second run that finds the lease held does nothing, a run whose lease ran out and was taken over records nothing any more
 *    (every change of a unit is fenced by the lease), and the lease is renewed before every unit and given back at the end. The lease alone is not the authority for a unit: marking a unit sending
 *    (Queue::begin_run()) hands the run a PERMIT for exactly that job, unit and try, and the Runner proves it against the queue document, read fresh, before and after the request and around the write of
 *    the result; the settling of the unit applies only while the same predicate holds (Queue::settle_run()), so a job that was cancelled, a unit that was cancelled, put back or taken over by another run
 *    is never settled by this run, whether or not this run still holds the lease;
 *  - the maintenance: the retention; the jobs of a family whose switch is off, or of every family while the connections module is off, are cancelled with their word; and (on the tick only) a schedule
 *    that an administrator switched on and that is due makes one job, under the identity that is current and with the person who switched it on as its actor. A due schedule that cannot run (its person was
 *    deleted or lost the right, or, for PageSpeed, no key is stored or the disclosure was not accepted) makes no job and sends nothing, and moves its due time ahead by RECHECK_SECONDS, so that the next
 *    tick is asked for at that time and not one second later on every run (schedule_blocks() says why it waits);
 *  - the local cleanup of the stored results and history by age (Retention): it runs FIRST, before the queue is looked at, so a queue that is absent, empty or unreadable never keeps old stored data
 *    alive, and it needs no lease (each of the two rows is its own compare-and-swap). It asks nobody, sends nothing and spends no budget. A run that has nothing to do for the queue (no lease, no
 *    job, no waiting unit, no schedule that is on or has a due time, nothing for the queue's own retention) takes no lease and writes no queue row: an idle tick leaves no default queue document
 *    behind;
 *  - then the units, oldest job first: a unit that has used all its tries is given up, otherwise it is marked sending (a try counted) BEFORE its request leaves, run by the Runner under the actor's rights
 *    and the identity of its job (every look is made again there), and settled by what came of it: done, failed, skipped, held back (a local budget or a cooldown: back to pending at the time it may be
 *    tried, the try given back), or a retry with a growing wait (the Retry-After of the provider is honoured within a cap), and given up after Limits::MAX_ATTEMPTS tries. A condition that holds for the whole job
 *    (the identity changed, the module or the family switched off, the schedule switched off, the right lost, the key unusable, PageSpeed not accepted) ends the rest of the job as cancelled with that word;
 *  - the run is bounded by a number of units (a PageSpeed unit weighs Limits::PSI_WEIGHT) and by seconds; when work remains the next tick is asked for at the time it is due, and so is the next
 *    expiry of the stored results and history (Retention::delay(): one single event of the one cron hook, never sooner than Limits::RETENTION_MIN_DELAY, never for data that cannot be written, and
 *    nothing when nothing is stored). That is a request for a tick, not a promise of a time: WP-Cron runs on a request of the site after the time, and not at all where it is switched off.
 *
 * Delivery is at least once: a run that dies between the request and the settling leaves the unit sending, and it is tried again after the time it was marked with. Nothing here claims exactly once, and a
 * request that has left cannot be recalled. What a cancelled job's unit that was in flight leaves behind is exactly this, and no more: the queue never records the unit as done by that run (the settling
 * is refused), and the Runner withholds the answer from the caller and does not write it when it sees the cancel before the write; the result row and the queue row are two rows, so a cancel that lands
 * between the Runner's last check and its write, or between the write and the check after it, can leave the result on its row (the Runner then says "stored_" or "maybe_stored_" in the word of the failed
 * unit and returns no view; when the queue refuses the settling this class counts the unit as discarded, and it has nothing to undo the row with). A run counts a unit as settled ONLY when the queue change was applied; a lease that is still held proves
 * nothing about the unit. The callbacks of the queue are pure (see Queue); no request and no history write is made inside one.
 */
final class Worker {

	/**
	 * The words that end the rest of a job: they hold for every unit of it.
	 */
	private const JOB_WORDS = array( 'identity_changed', 'module_off', 'disabled', 'schedule_off', 'reauthorize', 'forbidden', 'key_missing', 'key_locked', 'key_mismatch', 'no_disclosure', 'settings_unreadable', 'connection_blocked', 'not_connected', 'no_property', 'backend_changed', 'backend_unavailable', 'central_not_ready', 'upgrade_required', 'keyword_limit' );

	/**
	 * Seconds until a schedule that is due but cannot make its job (its person lost the right, no key is stored, the disclosure was not accepted, the connection could not be read) is looked at again.
	 */
	private const RECHECK_SECONDS = 3600;

	/**
	 * Creates the worker.
	 *
	 * @param Store              $settings   The store of the settings.
	 * @param Store              $watchlist  The store of the watchlist.
	 * @param Queue              $queue      The queue.
	 * @param Runner             $runner     The runner of one unit.
	 * @param Authority          $authority  The rights.
	 * @param Connection         $connection The Search Console connection and the module switch.
	 * @param Scheduler          $schedule   The scheduler of the next run.
	 * @param Context            $context    The request facts.
	 * @param Retention|null     $retention  The local cleanup of the stored results and history; none for a worker made by hand (no cleanup is run or asked for then).
	 * @param CentralRunner|null $central_runner The runner of the units of CENTRAL jobs (a unit whose job identity is a central one is never given to the direct Runner); none: such a unit is skipped ("backend_unavailable").
	 * @param CentralTools|null  $central        The central backend (the identity of a scheduled central job is made for the recorded actor of the schedule, never for another person).
	 *
	 * @phpstan-param Store<Settings>  $settings
	 * @phpstan-param Store<Watchlist> $watchlist
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Store $watchlist,
		private readonly Queue $queue,
		private readonly Runner $runner,
		private readonly Authority $authority,
		private readonly Connection $connection,
		private readonly Scheduler $schedule,
		private readonly Context $context,
		private readonly ?Retention $retention = null,
		private readonly ?CentralRunner $central_runner = null,
		private readonly ?CentralTools $central = null,
	) {
	}

	/**
	 * The run of the cron hook. It never throws: whatever goes wrong stops this run, and the next tick starts again from the queue.
	 */
	public function on_tick(): void {
		try {
			$this->run( Limits::TICK_UNITS, Limits::TICK_SECONDS, null, true );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * A run a person starts. Only the units of the jobs of that person are processed, unless the person manages the connections (then every job's, each still under its own actor's rights).
	 *
	 * @param int $actor The person.
	 * @return array{ran: bool, word: string, processed: int, counts: array<string, int>, retention?: array{results: string, history: string}} Whether a run was made (false: nothing was done, with the word), the units executed, the units counted by what the queue did with them (settled by outcome, or not settled: see report()), and what the local cleanup of the stored results and history did to each row (left out when the worker has none).
	 */
	public function process( int $actor ): array {
		if ( ! $this->authority->may_read( $actor ) ) {
			return self::report( false, 'forbidden', 0, array() );
		}

		try {
			return $this->run( Limits::MANUAL_UNITS, Limits::MANUAL_SECONDS, $this->authority->may_manage( $actor ) ? null : $actor, false );
		} catch ( Throwable ) {
			return self::report( false, 'failed', 0, array() );
		}
	}

	/**
	 * Asks for the next tick at the time the queue, a schedule or the next expiry of the stored results and history needs one; nothing is asked for when nothing waits. The expiry is asked for even when the queue
	 * holds nothing or cannot be read (the cleanup of the stored data does not depend on the queue), and an earlier tick that is already waiting is never moved to a later time (the scheduler keeps the earlier one;
	 * a tick that runs asks again).
	 */
	public function reschedule(): void {
		$now        = $this->context->now();
		$candidates = array();
		$state      = $this->queue->read( true )['doc'];

		if ( null !== $state ) {
			$next = $state->next_due();

			if ( null !== $next ) {
				$candidates[] = max( $next, $now + 1 );
			}

			$settings = $this->settings->read( true )['doc'];

			if ( $settings instanceof Settings ) {
				foreach ( array( Settings::WATCHLIST, Settings::PAGESPEED ) as $service ) {
					if ( true === ( $settings->schedule( $service )['on'] ?? false ) && $settings->enabled( $service ) ) {
						$due          = $state->due( $service );
						$candidates[] = $due > 0 ? max( $due, $now + 1 ) : $now + Limits::TICK_DELAY;
					}
				}
			}
		}

		$expiry = $this->expiry_candidate( $now );

		if ( null !== $expiry ) {
			$candidates[] = $expiry;
		}

		if ( array() !== $candidates ) {
			$this->schedule->schedule( max( 1, min( $candidates ) - $now ) );
		}
	}

	/**
	 * Asks for the tick of the next expiry of the stored results and history, and for nothing else: used where stored data was just written outside the queue (a single URL Inspection) so that it too has a
	 * cleanup opportunity. It reads the two rows and may ask for ONE single event of the cron hook; it writes no row, makes no request and never throws. The word says what was asked, and is never a guarantee of
	 * a cleanup (a tick needs the site to be visited, and not every site runs WP-Cron).
	 *
	 * @return string "off" (this worker has no cleanup), "none" (nothing is stored that expires, or what is stored cannot be written), "scheduled" (a tick is waiting at or before the expiry), "refused" (the scheduler
	 *                did not take the event) or "failed" (the expiry could not be worked out).
	 */
	public function arrange_retention(): string {
		if ( null === $this->retention ) {
			return 'off';
		}

		try {
			$delay = $this->retention->delay( $this->context->now() );

			if ( null === $delay ) {
				return 'none';
			}

			return $this->schedule->schedule( $delay ) ? 'scheduled' : 'refused';
		} catch ( Throwable ) {
			return 'failed';
		}
	}

	/**
	 * The schedules that are switched on and cannot make their job, with the fixed word of why: "actor_lost" (the person the schedule runs for was deleted or lost the permission to manage the connections or
	 * to read the reports), "key_missing" (a PageSpeed schedule without a stored key) or "no_disclosure" (a PageSpeed schedule whose disclosure was not accepted). A schedule that is off, or that can make
	 * its job, is not in the answer. It only reads (the settings and the rights), writes nothing, sends nothing and never throws: the words are for a screen or a tool that wants to say why a schedule is
	 * waiting. The run itself looks at the same facts, and a due schedule that cannot run is looked at again only after RECHECK_SECONDS.
	 *
	 * @param bool $fresh Whether to read the database row of the settings (a decision) or the options cache (a screen).
	 * @return array<string, string> The word by service (Settings::WATCHLIST, Settings::PAGESPEED).
	 */
	public function schedule_blocks( bool $fresh = false ): array {
		try {
			$settings = $this->settings->read( $fresh )['doc'];

			if ( ! $settings instanceof Settings ) {
				return array();
			}

			$blocks = array();

			foreach ( array( Settings::WATCHLIST, Settings::PAGESPEED ) as $service ) {
				if ( true !== ( $settings->schedule( $service )['on'] ?? false ) || ! $settings->enabled( $service ) ) {
					continue;
				}

				$word = $this->blocked( $service, $settings );

				if ( '' !== $word ) {
					$blocks[ $service ] = $word;
				}
			}

			return $blocks;
		} catch ( Throwable ) {
			return array();
		}
	}

	/**
	 * Why a schedule that is on cannot make its job now, an empty text when nothing holds it back: the person it runs for may not manage the connections or read the reports ("actor_lost"), or, for a
	 * PageSpeed schedule, no key is stored ("key_missing") or the disclosure was not accepted ("no_disclosure"). The connection of Search Console is not asked here: it is a read of the connections
	 * module and its own reasons end the job, not the schedule.
	 *
	 * @param string   $service  Settings::WATCHLIST or Settings::PAGESPEED.
	 * @param Settings $settings The settings.
	 */
	private function blocked( string $service, Settings $settings ): string {
		$actor = (int) ( $settings->schedule( $service )['actor'] ?? 0 );

		if ( ! $this->authority->may_manage( $actor ) || ! $this->authority->may_read( $actor ) ) {
			return 'actor_lost';
		}

		if ( Settings::PAGESPEED !== $service ) {
			return '';
		}

		if ( ! $settings->key()['stored'] ) {
			return 'key_missing';
		}

		return $settings->ack() < 1 ? 'no_disclosure' : '';
	}

	/**
	 * One bounded run.
	 *
	 * @param int      $max_units   The most weight of units.
	 * @param int      $max_seconds The most seconds.
	 * @param int|null $actor       Only the jobs of this person, null for every person.
	 * @param bool     $scheduled   Whether the schedules are looked at (the tick only).
	 * @return array{ran: bool, word: string, processed: int, counts: array<string, int>, retention?: array{results: string, history: string}}
	 */
	private function run( int $max_units, int $max_seconds, ?int $actor, bool $scheduled ): array {
		$started   = $this->context->now();
		$retention = $this->keep( $started );
		$read      = $this->queue->read( true );

		if ( null === $read['doc'] ) {
			// The queue cannot be read and nothing is claimed, but the stored data keeps its own expiry: that one is still asked for (and nothing else can be).
			$this->reschedule();

			return self::report( false, 'queue_' . $read['state'], 0, array(), $retention );
		}

		// A queue with nothing to do is not claimed and not written (no lease, no default row): the stored data was cleaned above and the next expiry is asked for.
		if ( $this->idle( $read['doc'], $started, $scheduled ) ) {
			$this->reschedule();

			return self::report( true, '', 0, array(), $retention );
		}

		$owner = $this->context->random( 16 );

		if ( ! $this->queue->claim( $owner, $started ) ) {
			return self::report( false, 'leased', 0, array(), $retention );
		}

		$counts    = array();
		$processed = 0;
		$spent     = 0;
		$word      = '';

		try {
			$this->maintain( $started, $scheduled );

			// The guard bounds the loop even when a change of the queue keeps failing.
			$guard = 0;

			while ( $guard < 60 && $spent < $max_units && ( $this->context->now() - $started ) < $max_seconds ) {
				++$guard;

				$now   = $this->context->now();
				$state = $this->queue->read( true )['doc'];
				$next  = null === $state ? null : $state->next_unit( $now, $actor );

				if ( null === $state || null === $next ) {
					break;
				}

				if ( ! $this->queue->renew( $owner, $now ) ) {
					$word = 'lease_lost';

					break;
				}

				$job  = $state->job( $next['job'] );
				$unit = null === $job ? null : self::find_unit( $job, $next['unit'] );

				if ( null === $job || null === $unit ) {
					break;
				}

				if ( $unit['a'] >= Limits::MAX_ATTEMPTS ) {
					$gave = $this->queue->exhaust_run( $owner, $job['id'], $unit['n'], $now );

					if ( Queue::APPLIED === $gave ) {
						$counts['failed'] = ( $counts['failed'] ?? 0 ) + 1;

						continue;
					}

					// A unit that was not given up is counted nowhere; a queue that could not take the change stops the run (the same change is not tried again at once).
					$word = self::stop_word( $gave, 'settle_failed' );

					if ( '' !== $word ) {
						break;
					}

					continue;
				}

				// A try is counted and the unit is marked sending BEFORE the request leaves; the permit of the run for this unit is made from the document that mark wrote.
				$begun  = $this->queue->begin_run( $owner, $job, $unit, $now );
				$permit = $begun['permit'];

				if ( null === $permit ) {
					// The document is not what this run read (the job or the unit changed): look again, the guard bounds it. A lost lease or a queue that could not be read or written stops the run.
					$word = self::stop_word( $begun['word'], 'begin_failed' );

					if ( '' !== $word ) {
						break;
					}

					continue;
				}

				$result  = $this->execute( $permit );
				$settled = $this->settle( $permit, $result );
				$spent  += QueueState::PAGESPEED === $permit->kind ? Limits::PSI_WEIGHT : 1;

				// A unit that was executed is processed (a request may have left); it is COUNTED as settled only when the queue change was applied. The lease being held proves nothing about the unit.
				++$processed;

				if ( Queue::APPLIED === $settled['status'] ) {
					$counts[ $settled['outcome'] ] = ( $counts[ $settled['outcome'] ] ?? 0 ) + 1;

					continue;
				}

				$stop   = self::stop_word( $settled['status'], 'settle_failed' );
				$bucket = 'lease_lost' === $stop ? 'lease_lost' : ( '' !== $stop ? 'unsettled' : 'discarded' );

				$counts[ $bucket ] = ( $counts[ $bucket ] ?? 0 ) + 1;

				if ( '' !== $stop ) {
					$word = $stop;

					break;
				}
			}
		} finally {
			$this->queue->release( $owner );
			$this->reschedule();
		}

		return self::report( true, $word, $processed, $counts, $retention );
	}

	/**
	 * The local cleanup of the stored results and history of a run: each row on its own, by age, with nothing asked of Google. It never throws; what it says is a fixed word per row (see Retention::sweep()) and
	 * nothing for a worker that has no cleanup.
	 *
	 * @param int $now The time of the run.
	 * @return array{results: string, history: string}|array{} The word of each row, empty when this worker has no cleanup.
	 */
	private function keep( int $now ): array {
		if ( null === $this->retention ) {
			return array();
		}

		try {
			return $this->retention->sweep( $now );
		} catch ( Throwable ) {
			return array(
				'results' => 'failed',
				'history' => 'failed',
			);
		}
	}

	/**
	 * Whether a run has nothing to do for the queue: no lease (not even an expired one: taking that over is work), no job that is not finished, no waiting unit, nothing for the retention of the queue itself,
	 * and (on the tick) no schedule that is on or has a due time to clear. For such a queue the claim, the maintenance and the loop of a run would change nothing and would only write a lease and take it back
	 * (and, for a queue that is absent, create the default row), so none of it is done.
	 *
	 * @param QueueState $state     The queue as it was read.
	 * @param int        $now       The time of the run.
	 * @param bool       $scheduled Whether the schedules are looked at (the tick only).
	 */
	private function idle( QueueState $state, int $now, bool $scheduled ): bool {
		$counts = $state->counts();

		if ( null !== $state->lease() || 0 !== $counts['active_jobs'] || 0 !== $counts['pending'] || null !== $state->with_retention( $now ) ) {
			return false;
		}

		if ( ! $scheduled ) {
			return true;
		}

		$settings = $this->settings->read( true )['doc'];

		// Settings that cannot be read are not looked at by the maintenance either (it stops there), so they cannot make this run a busy one.
		if ( ! $settings instanceof Settings ) {
			return true;
		}

		foreach ( array( Settings::WATCHLIST, Settings::PAGESPEED ) as $service ) {
			if ( 0 !== $state->due( $service ) || ( true === ( $settings->schedule( $service )['on'] ?? false ) && $settings->enabled( $service ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The time of the next expiry of the stored results and history as a candidate for the next tick, null when there is none or when it could not be worked out (a failure to work it out asks for nothing: a
	 * tick that cannot say what it waits for must not turn into a tick that repeats forever).
	 *
	 * @param int $now The time.
	 */
	private function expiry_candidate( int $now ): ?int {
		if ( null === $this->retention ) {
			return null;
		}

		try {
			$delay = $this->retention->delay( $now );
		} catch ( Throwable ) {
			return null;
		}

		return null === $delay ? null : $now + $delay;
	}

	/**
	 * Runs one unit through the runner, with the permit of this run for it: the actor, the identity, the object and the origin come from the permit (the document as it was when the unit was marked sending),
	 * never from what the run read earlier. A thrown error is a failed unit with a fixed word (never its message); where it was thrown is not known, so a row of the result is not ruled out
	 * ("uncertain"), and the word says nothing of success.
	 *
	 * @param Permit $permit The permit of the run for the unit.
	 * @return array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string}
	 */
	private function execute( Permit $permit ): array {
		try {
			// A unit of a CENTRAL job (its identity says so) is run only by the central runner under the named actor of its permit; the direct runner is never given it, and a site without central parts skips it.
			if ( CentralToolIdentity::is_marked( $permit->ident ) ) {
				return null === $this->central_runner ? array(
					'outcome'     => Runner::SKIPPED,
					'word'        => 'backend_unavailable',
					'attempted'   => false,
					'retry_after' => 0,
					'retry_at'    => 0,
					'stored'      => false,
					'view'        => null,
					'written'     => 'no',
				) : $this->central_runner->run( $permit );
			}

			return match ( $permit->kind ) {
				QueueState::INSPECTION => $this->runner->inspect( $permit->actor, $permit->unit_kind, $permit->unit_id, $permit->ident, $permit ),
				QueueState::WATCHLIST => $this->runner->watch( $permit->actor, $permit->unit_id, $permit->ident, $permit->origin, $permit ),
				default => $this->runner->pagespeed( $permit->actor, $permit->unit_kind, $permit->unit_id, $permit->strategy, $permit->category, $permit->ident, $permit->origin, $permit ),
			};
		} catch ( Throwable ) {
			return array(
				'outcome'     => Runner::FAILED,
				'word'        => 'exception',
				'attempted'   => true,
				'retry_after' => 0,
				'retry_at'    => 0,
				'stored'      => false,
				'view'        => null,
				'written'     => 'uncertain',
			);
		}
	}

	/**
	 * Settles a unit by what came of it, and says what the queue did: only "applied" means the unit was settled as asked. The queue applies the change only while the document still says this run may
	 * (the lease, the job, the identity, the very try: QueueState::run_unit_word()); the lease being held says nothing of the unit, and no clock, queue or authority is asked inside the change itself.
	 * A skip that holds for the whole job (JOB_WORDS) ends the rest of the job only after the unit's own settling was applied.
	 *
	 * @param Permit               $permit The permit of the run for the unit.
	 * @param array<string, mixed> $result What the runner answered.
	 * @return array{status: string, outcome: string} The word of what the queue did ("applied", "lease_lost", "job_gone", "job_closed", "job_changed", "unit_gone", "unit_not_sending", "attempt_changed", "unit_changed", "queue_unreadable" or "store_failed") and the outcome the runner reported ("done", "failed", "skipped", "retry" or "wait").
	 */
	private function settle( Permit $permit, array $result ): array {
		$now     = $this->context->now();
		$word    = '' === $result['word'] ? 'ok' : $result['word'];
		$outcome = (string) $result['outcome'];

		// A central unit that the runner already put back as pending (Queue::wait_central() settled it) is not settled a second time.
		if ( true === ( $result['settled'] ?? false ) ) {
			return array(
				'status'  => Queue::APPLIED,
				'outcome' => $outcome,
			);
		}

		// Every change of the operation record of a central unit gave the runner a NEW permit: the settlement uses the CURRENT one; the old permit is obsolete and would be refused ("broker_changed").
		if ( ( $result['permit'] ?? null ) instanceof Permit ) {
			$permit = $result['permit'];
		}

		if ( Runner::DONE === $outcome ) {
			$status = $this->queue->settle_run( $permit, QueueState::DONE, $word, $now );
		} elseif ( Runner::WAIT === $outcome ) {
			$status = $this->queue->settle_run( $permit, QueueState::PENDING, $word, $now, max( $now + 1, (int) $result['retry_at'] ), true );
		} elseif ( Runner::RETRY === $outcome ) {
			$status = $permit->attempt >= Limits::MAX_ATTEMPTS
				? $this->queue->settle_run( $permit, QueueState::FAILED, $word, $now )
				: $this->queue->settle_run( $permit, QueueState::PENDING, $word, $now, $now + QueueState::backoff( $permit->attempt, (int) $result['retry_after'] ) );
		} elseif ( Runner::SKIPPED === $outcome ) {
			$status = $this->queue->settle_run( $permit, QueueState::SKIPPED, $word, $now );

			if ( Queue::APPLIED === $status && in_array( $word, self::JOB_WORDS, true ) ) {
				$this->queue->cancel( $permit->job, $word, $now, null );
			}
		} else {
			$status = $this->queue->settle_run( $permit, QueueState::FAILED, $word, $now );

			if ( Queue::APPLIED === $status && in_array( $word, self::JOB_WORDS, true ) ) {
				$this->queue->cancel( $permit->job, $word, $now, null );
			}
		}

		return array(
			'status'  => $status,
			'outcome' => $outcome,
		);
	}

	/**
	 * Whether what the queue answered to a change of this run ends the run, and the word of the run when it does: the lease was lost ("lease_lost"), or the queue could not be read or the change could
	 * not be proved written (the given word: the change is not tried again at once, and the unit, if it was marked, is tried again after the time it was marked with). Nothing else ends a run: the
	 * document changed under it, and the next look at the queue decides.
	 *
	 * @param string $status The word of what the queue did.
	 * @param string $failed The word of the run for a queue that could not be read or written.
	 * @return string The word that ends the run, empty when the run goes on.
	 */
	private static function stop_word( string $status, string $failed ): string {
		return match ( $status ) {
			'lease_lost' => 'lease_lost',
			Queue::UNREADABLE, Queue::UNPROVEN => $failed,
			default => '',
		};
	}

	/**
	 * The maintenance of a run: the retention, the jobs that can not go on, and (on the tick) the schedules.
	 *
	 * @param int  $now       The time.
	 * @param bool $scheduled Whether the schedules are looked at.
	 */
	private function maintain( int $now, bool $scheduled ): void {
		$this->queue->retention( $now );

		$settings = $this->settings->read( true )['doc'];

		if ( ! $settings instanceof Settings ) {
			return;
		}

		$module = $this->connection->module_on();
		$kinds  = array(
			Settings::INSPECTION => QueueState::INSPECTION,
			Settings::WATCHLIST  => QueueState::WATCHLIST,
			Settings::PAGESPEED  => QueueState::PAGESPEED,
		);

		foreach ( $kinds as $service => $kind ) {
			if ( ! $module || ! $settings->enabled( $service ) ) {
				$this->queue->cancel_all( $kind, $module ? 'disabled' : 'module_off', $now );
			}
		}

		if ( $scheduled && $module ) {
			$this->schedule_watchlist( $settings, $now );
			$this->schedule_pagespeed( $settings, $now );
		}
	}

	/**
	 * Makes the scheduled watchlist job when the schedule is on and due. A schedule that is off clears its due time.
	 *
	 * @param Settings $settings The settings.
	 * @param int      $now      The time.
	 */
	private function schedule_watchlist( Settings $settings, int $now ): void {
		$plan  = $settings->schedule( Settings::WATCHLIST );
		$state = $this->queue->read( true )['doc'];

		if ( null === $state ) {
			return;
		}

		if ( true !== ( $plan['on'] ?? false ) || ! $settings->enabled( Settings::WATCHLIST ) ) {
			if ( 0 !== $state->due( QueueState::WATCHLIST ) ) {
				$this->queue->set_due( QueueState::WATCHLIST, 0 );
			}

			return;
		}

		$actor = (int) ( $plan['actor'] ?? 0 );

		if ( $state->due( QueueState::WATCHLIST ) > $now ) {
			return;
		}

		// Due, but the person it runs for may not make the job (deleted, or the permission is gone): nothing is made and nothing is sent, and the due time moves ahead, so that the next look is sparse. A due
		// time left in the past would ask for a tick one second later on every run for as long as the schedule stays on (see reschedule()).
		if ( '' !== $this->blocked( Settings::WATCHLIST, $settings ) ) {
			$this->queue->set_due( QueueState::WATCHLIST, $now + self::RECHECK_SECONDS );

			return;
		}

		$next = $now + (int) Limits::INTERVALS[ (string) $plan['interval'] ];
		$mode = null === $this->central ? CentralTools::DIRECT : $this->central->mode();
		$list = $this->watchlist->read( true )['doc'];

		// The identity of the job: the direct report binding, or (central backend) the FULL central identity of the RECORDED actor of the schedule, made from a local session (no request); an unreadable backend, or an
		// actor without a central session, makes no job. No other person is ever substituted when the tick has no current user.
		if ( CentralTools::DIRECT === $mode ) {
			$conn  = $this->connection->search_console();
			$ident = $conn instanceof Result ? null : self::ident( $conn['binding'] );
		} elseif ( CentralTools::CENTRAL === $mode ) {
			$scope = $this->central?->scope( $actor );
			$ident = null === $scope ? null : $scope['identity'];
		} else {
			$ident = null;
		}

		if ( null === $ident || ! $list instanceof Watchlist ) {
			$this->queue->set_due( QueueState::WATCHLIST, $now + self::RECHECK_SECONDS );

			return;
		}

		$units = array();

		foreach ( $list->items() as $item ) {
			if ( $item->enabled ) {
				$units[] = array(
					'k'  => 'item',
					'id' => $item->id,
					'sg' => '',
					'cg' => '',
				);
			}
		}

		$queued = true;

		if ( array() !== $units ) {
			$queued = false;

			foreach ( array_chunk( $units, Limits::MAX_UNITS_PER_JOB ) as $chunk ) {
				$made = $this->queue->enqueue(
					array(
						'kind'   => QueueState::WATCHLIST,
						'origin' => QueueState::SCHEDULE,
						'actor'  => $actor,
						'ident'  => $ident,
						'units'  => $chunk,
					),
					$now
				);

				if ( $made['ok'] || 'duplicate' === $made['word'] ) {
					$queued = true;
				} else {
					break;
				}
			}
		}

		$this->queue->set_due( QueueState::WATCHLIST, $queued ? $next : $now + self::RECHECK_SECONDS );
	}

	/**
	 * Makes the scheduled PageSpeed job when the schedule is on and due: the configured addresses times the strategies and the categories the schedule names, at most Limits::SCHEDULE_PSI_UNITS requests.
	 *
	 * @param Settings $settings The settings.
	 * @param int      $now      The time.
	 */
	private function schedule_pagespeed( Settings $settings, int $now ): void {
		$plan  = $settings->schedule( Settings::PAGESPEED );
		$state = $this->queue->read( true )['doc'];

		if ( null === $state ) {
			return;
		}

		$pair = $settings->key();

		if ( true !== ( $plan['on'] ?? false ) || ! $settings->enabled( Settings::PAGESPEED ) ) {
			if ( 0 !== $state->due( QueueState::PAGESPEED ) ) {
				$this->queue->set_due( QueueState::PAGESPEED, 0 );
			}

			return;
		}

		$actor = (int) ( $plan['actor'] ?? 0 );

		if ( $state->due( QueueState::PAGESPEED ) > $now ) {
			return;
		}

		// Due, but it cannot run (the person lost the right, no key is stored, the disclosure was not accepted): nothing is made and nothing is sent, and the due time moves ahead (see schedule_watchlist()).
		if ( '' !== $this->blocked( Settings::PAGESPEED, $settings ) ) {
			$this->queue->set_due( QueueState::PAGESPEED, $now + self::RECHECK_SECONDS );

			return;
		}

		$units = array();

		foreach ( $settings->urls() as $entry ) {
			foreach ( (array) $plan['strategies'] as $strategy ) {
				foreach ( (array) $plan['categories'] as $category ) {
					if ( count( $units ) < Limits::SCHEDULE_PSI_UNITS ) {
						$units[] = array(
							'k'  => 'url',
							'id' => $entry['id'],
							'sg' => (string) $strategy,
							'cg' => (string) $category,
						);
					}
				}
			}
		}

		if ( array() !== $units ) {
			$this->queue->enqueue(
				array(
					'kind'   => QueueState::PAGESPEED,
					'origin' => QueueState::SCHEDULE,
					'actor'  => $actor,
					'ident'  => array(
						'service'       => 'pagespeed',
						'site'          => $this->connection->site(),
						'client'        => '',
						'authorization' => '',
						'scope'         => '',
						'property'      => '',
						'key'           => $pair['binding'],
					),
					'units'  => $units,
				),
				$now
			);
		}

		$this->queue->set_due( QueueState::PAGESPEED, $now + (int) Limits::INTERVALS[ (string) $plan['interval'] ] );
	}

	/**
	 * The stored identity of a Search Console job: the report binding as plain data and no key.
	 *
	 * @param ReportBinding $binding The identity.
	 * @return array{service: string, site: int, client: string, authorization: string, scope: string, property: string, key: string}
	 */
	public static function ident( ReportBinding $binding ): array {
		$plain = $binding->to_array();

		return array(
			'service'       => $plain['service'],
			'site'          => $plain['site'],
			'client'        => $plain['client'],
			'authorization' => $plain['authorization'],
			'scope'         => $plain['scope'],
			'property'      => $plain['property'],
			'key'           => '',
		);
	}

	/**
	 * One unit of a job by its number.
	 *
	 * @param array<string, mixed> $job  The job.
	 * @param int                  $unit The number of the unit.
	 * @return array<string, mixed>|null
	 */
	private static function find_unit( array $job, int $unit ): ?array {
		foreach ( $job['units'] as $one ) {
			if ( $one['n'] === $unit ) {
				return $one;
			}
		}

		return null;
	}

	/**
	 * The report of a run.
	 *
	 * @param bool                  $ran       Whether a run was made.
	 * @param string                $word      The fixed word of why nothing was done, or of why the run stopped: "lease_lost" (the run lost its place), "begin_failed" (the queue could not be read or written when a unit was to
	 *                                         be marked sending: nothing was sent for it) or "settle_failed" (the queue could not be read or written when a unit was to be settled or given up: the unit stays as it is and is tried
	 *                                         again after the time it was marked with).
	 * @param int                   $processed The units executed (a request may have left for each; not all of them were settled).
	 * @param array<string, int>    $counts    The units settled by outcome ("done", "failed", "skipped", "retry", "wait"; "failed" also for a unit given up), and the units that were executed but NOT settled: "lease_lost"
	 *                                         (the run lost its place), "discarded" (the queue refused: the job or the unit was cancelled, put back or taken over, or the change had nothing to do) and "unsettled" (the queue could not be read or written).
	 * @param array<string, string> $retention What the local cleanup of the stored results and history did to each row ("results" and "history", the words of Retention::sweep()): empty when this worker has none, and it is then
	 *                                         left out of the report. It is its own part of the report: the queue words above say nothing of it, and it says nothing of the queue (a run that stopped on the queue still cleaned the stored data, a
	 *                                         cleanup that failed does not make a run of the queue a failure).
	 * @return array{ran: bool, word: string, processed: int, counts: array<string, int>, retention?: array{results: string, history: string}}
	 */
	private static function report( bool $ran, string $word, int $processed, array $counts, array $retention = array() ): array {
		$report = array(
			'ran'       => $ran,
			'word'      => $word,
			'processed' => $processed,
			'counts'    => $counts,
		);

		if ( array() !== $retention ) {
			$report['retention'] = $retention;
		}

		return $report;
	}
}
