<?php
/**
 * The queue as one service: start, cancel, retry, tick and status.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

use Closure;
use MagneroSEO\Domain\Analysis\Document;

/**
 * What an admin screen, a cron event, a REST route or a command talks to. It authorises nothing: the caller has checked the user
 * and the nonce (a request for a job goes through WordPress\Analysis\Actions, which asks the site-work right; the cron callback is the system). It makes sure of the rest: at most one active job per type, parameters validated by the handler of the type,
 * cancel and retry rules, every write a compare-and-swap, and no write over a queue document of a newer version.
 */
final class QueueService {

	public const STARTED     = 'started';
	public const ALREADY     = 'already_active';
	public const INVALID     = 'invalid_parameters';
	public const UNSUPPORTED = 'unsupported_type';
	public const BLOCKED     = 'blocked';
	public const FAILED      = 'failed';

	public const CANCELLED = 'cancelled';
	public const REQUESTED = 'cancel_requested';
	public const UNKNOWN   = 'unknown_job';
	public const FINISHED  = 'already_finished';

	public const QUEUED      = 'queued';
	public const NOT_FAILED  = 'not_failed';
	public const RETRY_LIMIT = 'retry_limit';

	/**
	 * Most times a user may retry one job.
	 */
	public const MAX_RETRIES = 5;

	/**
	 * Creates the service.
	 *
	 * @param Jobs                   $jobs      The queue document.
	 * @param Runner                 $runner    The runner.
	 * @param Scheduler              $scheduler Asks for later ticks.
	 * @param Clock                  $clock     The clock.
	 * @param array<string, Handler> $handlers  The handlers by job type.
	 * @param Closure                $new_id    Makes a job id (16 hex characters); a Closure that returns a string.
	 */
	public function __construct(
		private readonly Jobs $jobs,
		private readonly Runner $runner,
		private readonly Scheduler $scheduler,
		private readonly Clock $clock,
		private readonly array $handlers,
		private readonly Closure $new_id,
	) {
	}

	/**
	 * Whether a job type has a handler.
	 *
	 * @param string $type Job type.
	 */
	public function supports( string $type ): bool {
		return isset( $this->handlers[ $type ] );
	}

	/**
	 * Starts a job of a type unless one of that type is active.
	 *
	 * @param string                         $type   Job type.
	 * @param array<string, int|bool|string> $params Requested parameters.
	 * @param int                            $user   Id of the user who asked, 0 for the system.
	 * @return array{status: string, job: Job|null}
	 */
	public function start( string $type, array $params, int $user ): array {
		if ( ! isset( $this->handlers[ $type ] ) ) {
			return $this->started( self::UNSUPPORTED );
		}

		$clean = $this->handlers[ $type ]->params( $params );

		if ( null === $clean || null === Job::params( $clean ) ) {
			return $this->started( self::INVALID );
		}

		$snapshot = $this->jobs->snapshot();

		if ( null === $snapshot['list'] ) {
			return $this->started( self::BLOCKED );
		}

		if ( null !== $snapshot['list']->active( $type ) ) {
			return $this->started( self::ALREADY, $snapshot['list']->active( $type ) );
		}

		// The handler's begin() may count rows; it runs once, here, never on a page view.
		$begin = $this->handlers[ $type ]->begin( $clean );
		$now   = $this->clock->now();
		$job   = Job::create( ( $this->new_id )(), $type, $clean, $begin['cursor'], $begin['stage'], $begin['total'], $user, $now );

		$result = $this->jobs->update(
			static function ( JobList $queue ) use ( $type, $job ): ?JobList {
				return null === $queue->active( $type ) ? $queue->with_job( $job ) : null;
			}
		);

		if ( Jobs::BLOCKED === $result['status'] ) {
			return $this->started( self::BLOCKED );
		}

		if ( Jobs::UNCHANGED === $result['status'] ) {
			return $this->started( self::ALREADY, null === $result['list'] ? null : $result['list']->active( $type ) );
		}

		if ( Jobs::APPLIED !== $result['status'] ) {
			return $this->started( self::FAILED );
		}

		$this->scheduler->schedule( 1 );

		return $this->started( self::STARTED, $job );
	}

	/**
	 * Cancels a job: a queued one at once, a running one after the batch in flight.
	 *
	 * @param string $id Job id.
	 * @return string CANCELLED, REQUESTED, UNKNOWN, FINISHED, BLOCKED or FAILED.
	 */
	public function cancel( string $id ): string {
		$now = $this->clock->now();
		$out = self::UNKNOWN;

		$result = $this->jobs->update(
			static function ( JobList $queue ) use ( $id, $now, &$out ): ?JobList {
				$job = $queue->find( $id );

				if ( null === $job ) {
					$out = self::UNKNOWN;

					return null;
				}

				if ( ! $job->is_active() ) {
					$out = self::FINISHED;

					return null;
				}

				if ( Job::QUEUED === $job->status ) {
					$out = self::CANCELLED;

					return $queue->with_job(
						$job->with(
							array(
								'status'   => Job::CANCELLED,
								'cancel'   => true,
								'updated'  => $now,
								'finished' => $now,
							)
						)
					);
				}

				$out = self::REQUESTED;

				return $queue->with_job(
					$job->with(
						array(
							'cancel'  => true,
							'updated' => $now,
						)
					)
				);
			}
		);

		if ( Jobs::BLOCKED === $result['status'] ) {
			return self::BLOCKED;
		}

		if ( Jobs::CONFLICT === $result['status'] || Jobs::UNSTORED === $result['status'] ) {
			return self::FAILED;
		}

		return $out;
	}

	/**
	 * Retries a failed job from its checkpoint, at most MAX_RETRIES times.
	 *
	 * @param string $id Job id.
	 * @return string QUEUED, UNKNOWN, NOT_FAILED, RETRY_LIMIT, ALREADY (another job of the type is active), BLOCKED or FAILED.
	 */
	public function retry( string $id ): string {
		$now = $this->clock->now();
		$out = self::UNKNOWN;

		$result = $this->jobs->update(
			static function ( JobList $queue ) use ( $id, $now, &$out ): ?JobList {
				$job = $queue->find( $id );

				if ( null === $job ) {
					$out = self::UNKNOWN;

					return null;
				}

				if ( Job::FAILED !== $job->status ) {
					$out = self::NOT_FAILED;

					return null;
				}

				if ( $job->retries >= self::MAX_RETRIES ) {
					$out = self::RETRY_LIMIT;

					return null;
				}

				if ( null !== $queue->active( $job->type ) ) {
					$out = self::ALREADY;

					return null;
				}

				$out = self::QUEUED;

				return $queue->with_job(
					$job->with(
						array(
							'status'   => Job::QUEUED,
							'attempts' => 0,
							'retries'  => $job->retries + 1,
							'error'    => '',
							'updated'  => $now,
							'finished' => 0,
							'next_run' => $now,
							'cancel'   => false,
						)
					)
				);
			}
		);

		if ( Jobs::BLOCKED === $result['status'] ) {
			return self::BLOCKED;
		}

		if ( Jobs::CONFLICT === $result['status'] || Jobs::UNSTORED === $result['status'] ) {
			return self::FAILED;
		}

		if ( self::QUEUED === $out ) {
			$this->scheduler->schedule( 1 );
		}

		return $out;
	}

	/**
	 * One tick, as the cron event runs it: one bounded batch, and a new request for the next tick when work remains.
	 */
	public function tick(): TickResult {
		$result = $this->runner->tick();

		if ( $result->more ) {
			$this->scheduler->schedule( max( 2, $result->delay ) );
		}

		return $result;
	}

	/**
	 * The picture of the queue for a screen.
	 */
	public function status(): QueueStatus {
		$snapshot = $this->jobs->snapshot();

		return new QueueStatus( $snapshot['state'], null === $snapshot['list'] ? array() : $snapshot['list']->jobs(), $this->scheduler->next(), $this->scheduler->is_automatic(), $this->clock->now() );
	}

	/**
	 * Removes a damaged queue document so that the queue can start again. A usable one, one of a newer version and one that has a field of a later build (a job with a key this build does not
	 * know) are left alone, byte for byte: only a queue that is damaged (QueueStatus::is_resettable()) is removed.
	 */
	public function reset_damaged(): bool {
		return $this->jobs->reset_invalid();
	}

	/**
	 * Whether a queue that was written by a later build blocks this one: its version is later, or a job has a field this build does not know (QueueStatus::is_foreign()).
	 */
	public function is_blocked_by_newer(): bool {
		return in_array( $this->jobs->snapshot()['state'], array( Document::NEWER, JobList::UNKNOWN_FIELDS ), true );
	}

	/**
	 * The result array of start().
	 *
	 * @param string   $status One of the status constants.
	 * @param Job|null $job    The job started, or the active one that blocked the start.
	 * @return array{status: string, job: Job|null}
	 */
	private function started( string $status, ?Job $job = null ): array {
		return array(
			'status' => $status,
			'job'    => $job,
		);
	}
}
