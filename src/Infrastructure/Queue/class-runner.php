<?php
/**
 * Runs one batch of the oldest runnable job under the queue lock.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

use Closure;
use MagneroSEO\Domain\Migration\Lock;
use Throwable;

/**
 * One tick: take the lock, apply pending cancels, pick the oldest runnable job whose handler exists, run one bounded batch and
 * write the new checkpoint with a compare-and-swap, then release the lock.
 *
 *  - A batch that throws or reports a failure is retried from the same checkpoint after a delay (30 s, then 120 s) and fails the
 *    job at the third failed attempt; a batch that handles nothing and does not finish counts as a failure too.
 *  - A cancel request ends the job after the batch in flight; whatever that batch did stays counted.
 *  - If the lock was lost while the batch ran (it outlived the lock time and another runner took over), the batch result is
 *    discarded and nothing is written. The check of the lock and the write of the checkpoint are two steps, so the write is fenced by the
 *    run too: marking the job as running takes the next run generation of the job (Job::$run, written in the same compare-and-swap that
 *    marks it), and the batch is applied only to a job that still has the generation this run took. Another run that took the job over
 *    has marked it, so it has another generation whether it has written a checkpoint yet or not (the job stands at one checkpoint from
 *    the moment it is marked until the run writes its own, so the checkpoint alone can not tell the two apart); what a late batch did,
 *    or failed at, is not applied (not the position, not the counters, not a failed attempt) and the tick says "lost". A request to cancel,
 *    a retry of a person and the clock change nothing of it, so a cancel that is asked for while a batch runs still lets that batch count.
 *    A job that has no generation left to give (Job::MAX_COUNT runs) is ended as failed with the error "generation_exhausted" instead of
 *    being run by a run that could not be told from the one before it.
 *  - A crash leaves the job running at its last checkpoint; the next tick resumes there.
 */
final class Runner {

	/**
	 * Failed attempts at one checkpoint before the job fails.
	 */
	public const MAX_ATTEMPTS = 3;

	/**
	 * Seconds to wait after the first and the second failed attempt.
	 */
	public const BACKOFF = array(
		1 => 30,
		2 => 120,
	);

	/**
	 * Creates the runner.
	 *
	 * @param Jobs                   $jobs     The queue document.
	 * @param Clock                  $clock    The clock.
	 * @param Closure                $new_lock Makes a lock handle with a fresh owner token; a Closure that returns a Lock.
	 * @param array<string, Handler> $handlers The handlers by job type.
	 * @param int                    $items    Items per batch (clamped by Budget).
	 * @param float                  $seconds  Seconds per batch (clamped by Budget).
	 */
	public function __construct(
		private readonly Jobs $jobs,
		private readonly Clock $clock,
		private readonly Closure $new_lock,
		private readonly array $handlers,
		private readonly int $items = Budget::MAX_ITEMS,
		private readonly float $seconds = 8.0,
	) {
	}

	/**
	 * Runs one tick.
	 */
	public function tick(): TickResult {
		$lock = ( $this->new_lock )();

		if ( ! $lock->acquire( $this->clock->now() ) ) {
			return new TickResult( TickResult::BUSY );
		}

		try {
			return $this->locked( $lock );
		} finally {
			$lock->release();
		}
	}

	/**
	 * The tick, with the lock held.
	 *
	 * @param Lock $lock The lock this runner holds.
	 */
	private function locked( Lock $lock ): TickResult {
		$now = $this->clock->now();

		// Cancels first: a cancelled job must not run another batch.
		$reaped = $this->jobs->update(
			static function ( JobList $queue ) use ( $now ): ?JobList {
				$changed = false;

				foreach ( $queue->jobs() as $job ) {
					if ( $job->is_active() && $job->cancel ) {
						$queue   = $queue->with_job(
							$job->with(
								array(
									'status'   => Job::CANCELLED,
									'finished' => $now,
									'updated'  => $now,
								)
							)
						);
						$changed = true;
					}
				}

				return $changed ? $queue : null;
			}
		);

		if ( Jobs::BLOCKED === $reaped['status'] || null === $reaped['list'] ) {
			return new TickResult( TickResult::BLOCKED );
		}

		$job = $this->pick( $reaped['list'], $now );

		if ( null === $job ) {
			return $this->idle( $reaped['list'], $now );
		}

		$handler = $this->handlers[ $job->type ];

		$marked = $this->jobs->update(
			static function ( JobList $queue ) use ( $job, $now ): ?JobList {
				$current = $queue->find( $job->id );

				if ( null === $current || ! $current->is_active() ) {
					return null;
				}

				// The generation is a token that only grows. A job that has none left to give is ended here, as failed and with its reason, and no batch runs: a run that could not be told
				// from the one before it would be a run that nothing fences.
				if ( ! $current->cancel && $current->run >= Job::MAX_COUNT ) {
					return $queue->with_job(
						$current->with(
							array(
								'status'   => Job::FAILED,
								'error'    => 'generation_exhausted',
								'updated'  => $now,
								'finished' => $now,
							)
						)
					);
				}

				return $queue->with_job(
					$current->with(
						array(
							'status'   => $current->cancel ? Job::CANCELLED : Job::RUNNING,
							'started'  => 0 === $current->started ? $now : $current->started,
							'updated'  => $now,
							'finished' => $current->cancel ? $now : 0,
							'run'      => $current->cancel ? $current->run : $current->run + 1,
						)
					)
				);
			}
		);

		$running = null === $marked['list'] ? null : $marked['list']->find( $job->id );

		// A mark that was not written is no mark: the job as it was read is another run's, and no batch is run on it.
		if ( Jobs::APPLIED !== $marked['status'] || null === $running || Job::RUNNING !== $running->status ) {
			return new TickResult( TickResult::RAN, $job->id, null === $running ? '' : $running->status );
		}

		try {
			$batch = $handler->process( $running, new Budget( $this->clock, $this->items, $this->seconds ) );
		} catch ( Throwable ) {
			$batch = Batch::failed( 'handler_exception' );
		}

		if ( ! $lock->owns( $this->clock->now() ) ) {
			return new TickResult( TickResult::LOST, $job->id, Job::RUNNING );
		}

		$done  = $this->clock->now();
		$moved = false;
		$kept  = $this->jobs->update(
			static function ( JobList $queue ) use ( $job, $running, $batch, $done, &$moved ): ?JobList {
				$current = $queue->find( $job->id );

				// The lock check above and this write are two steps: the lease can end between them and another run can take the job over, mark it and write its checkpoint (or only mark it). What this
				// batch did (or failed at) was done by the run that took the generation it has; on a job that another run took since (the compare-and-swap read it fresh) none of it is applied, not
				// the position, not the counters and not a failed attempt.
				$moved = null !== $current && $current->is_active() && $current->run !== $running->run;

				return null === $current || ! $current->is_active() || $moved ? null : $queue->with_job( self::advance( $current, $batch, $done ) );
			}
		);

		if ( $moved ) {
			return new TickResult( TickResult::LOST, $job->id, Job::RUNNING );
		}

		$after = null === $kept['list'] ? null : $kept['list']->find( $job->id );

		if ( null === $after ) {
			return new TickResult( TickResult::RAN, $job->id );
		}

		// A checkpoint that could not be written counts for nothing: the next tick repeats the batch.
		$saved = Jobs::APPLIED === $kept['status'] && ! $batch->has_failed();

		return new TickResult( TickResult::RAN, $job->id, $after->status, $saved ? $batch->processed : 0, $after->is_active(), max( 0, $after->next_run - $done ) );
	}

	/**
	 * The new state of a job after a batch.
	 *
	 * @param Job   $job   The job as stored.
	 * @param Batch $batch What the batch reported.
	 * @param int   $now   Unix time.
	 */
	public static function advance( Job $job, Batch $batch, int $now ): Job {
		if ( $batch->has_failed() ) {
			return self::fail( $job, $batch->error, $now );
		}

		if ( ! $batch->done && 0 === $batch->processed && $batch->cursor === $job->cursor && $batch->stage === $job->stage ) {
			return self::fail( $job, 'no_progress', $now );
		}

		$counters = $job->counters;

		foreach ( $batch->counters as $name => $increment ) {
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,23}$/D', $name ) || $increment < 0 ) {
				continue;
			}

			if ( ! isset( $counters[ $name ] ) && count( $counters ) >= Job::MAX_COUNTERS ) {
				continue;
			}

			$counters[ $name ] = min( Job::MAX_COUNT, ( $counters[ $name ] ?? 0 ) + $increment );
		}

		$status = Job::RUNNING;

		if ( $batch->done ) {
			$status = Job::COMPLETED;
		} elseif ( $job->cancel ) {
			$status = Job::CANCELLED;
		}

		return $job->with(
			array(
				'status'    => $status,
				'cursor'    => $batch->cursor,
				'stage'     => $batch->stage,
				'processed' => min( Job::MAX_COUNT, $job->processed + max( 0, $batch->processed ) ),
				'total'     => $batch->total ?? $job->total,
				'counters'  => $counters,
				'attempts'  => 0,
				'error'     => '',
				'updated'   => $now,
				'finished'  => Job::RUNNING === $status ? 0 : $now,
				'next_run'  => $now,
			)
		);
	}

	/**
	 * The new state of a job after a failed attempt: back to the queue after a delay, or failed for good at the third attempt.
	 *
	 * @param Job    $job   The job as stored.
	 * @param string $error Failure code.
	 * @param int    $now   Unix time.
	 */
	private static function fail( Job $job, string $error, int $now ): Job {
		$attempts = $job->attempts + 1;

		if ( $job->cancel ) {
			return $job->with(
				array(
					'status'   => Job::CANCELLED,
					'attempts' => $attempts,
					'error'    => $error,
					'updated'  => $now,
					'finished' => $now,
				)
			);
		}

		if ( $attempts >= self::MAX_ATTEMPTS ) {
			return $job->with(
				array(
					'status'   => Job::FAILED,
					'attempts' => $attempts,
					'error'    => $error,
					'updated'  => $now,
					'finished' => $now,
				)
			);
		}

		return $job->with(
			array(
				'status'   => Job::QUEUED,
				'attempts' => $attempts,
				'error'    => $error,
				'updated'  => $now,
				'next_run' => $now + self::BACKOFF[ $attempts ],
			)
		);
	}

	/**
	 * The oldest active job that has a handler and may run now.
	 *
	 * @param JobList $queue The jobs.
	 * @param int     $now  Unix time.
	 */
	private function pick( JobList $queue, int $now ): ?Job {
		$picked = null;

		foreach ( $queue->jobs() as $job ) {
			if ( $job->is_active() && isset( $this->handlers[ $job->type ] ) && $job->next_run <= $now && ( null === $picked || $job->created < $picked->created ) ) {
				$picked = $job;
			}
		}

		return $picked;
	}

	/**
	 * The result when nothing can run now: whether something is waiting, and for how long.
	 *
	 * @param JobList $queue The jobs.
	 * @param int     $now  Unix time.
	 */
	private function idle( JobList $queue, int $now ): TickResult {
		$wait = null;

		foreach ( $queue->jobs() as $job ) {
			if ( $job->is_active() && isset( $this->handlers[ $job->type ] ) ) {
				$wait = null === $wait ? $job->next_run : min( $wait, $job->next_run );
			}
		}

		return new TickResult( TickResult::IDLE, more: null !== $wait, delay: null === $wait ? 0 : max( 0, $wait - $now ) );
	}
}
