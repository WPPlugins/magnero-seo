<?php
/**
 * The live phase of the audit inside the shared queue: the same job document, the same lock and the same cron event, with its own handler.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use MagneroSEO\Domain\Diagnostics\Limits;
use MagneroSEO\Domain\Migration\Lock;
use MagneroSEO\Infrastructure\Queue\CronScheduler;
use MagneroSEO\Infrastructure\Queue\Handler;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\Queue\Jobs;
use MagneroSEO\Infrastructure\Queue\OptionJobStore;
use MagneroSEO\Infrastructure\Queue\QueueLockStore;
use MagneroSEO\Infrastructure\Queue\QueueService;
use MagneroSEO\Infrastructure\Queue\Runner;
use MagneroSEO\Infrastructure\Queue\StorageNames;
use MagneroSEO\Infrastructure\Queue\SystemClock;
use MagneroSEO\Infrastructure\Queue\TickResult;

/**
 * The existing queue (Jobs, Runner, QueueService, CronScheduler, the lock and the clock of the shared queue) composed with ONE more handler, the live phase. It adds no storage, no
 * lock and no cron event: it is built over the very names of the shared queue (the job document, the lock and the tick hook, given by the register of owned data through
 * StorageNames), so there is still one job document, one lock, one scheduler and one event for all background work of the product. What is new is only the map of handlers of THIS
 * runner: it knows the live phase and nothing else. The runner of the analysis does not know this job type and passes over it (a runner only picks the jobs it has a handler
 * for), and this runner passes over theirs, so each runs only its own jobs and the lock keeps them from running at the same time. Starting, cancelling and retrying a job of this
 * type go through the same QueueService class, which refuses to touch any other type here.
 *
 * The cron callback is hooked after the one of the analysis (priority 11): it runs one bounded batch of the oldest live job and asks the shared scheduler for the next tick while
 * one remains (a busy lock asks for a retry in a few seconds). Switching the diagnostics off never clears the shared event: the other jobs of the queue still need it. The batch is
 * allowed Limits::TICK_SECONDS seconds, the limit of a tick of the link checker.
 */
final class LiveQueue {

	/**
	 * The seconds until a tick is asked for again when the lock was busy.
	 */
	private const BUSY_DELAY = 5;

	/**
	 * The built service.
	 *
	 * @var QueueService|null
	 */
	private ?QueueService $service = null;

	/**
	 * Creates the queue.
	 *
	 * @param StorageNames $names   The storage names of the shared queue (job document, lock, tick hook).
	 * @param Handler      $handler The handler of the live phase.
	 */
	public function __construct( private readonly StorageNames $names, private readonly Handler $handler ) {
	}

	/**
	 * The queue service for the live phase (start, cancel, retry, tick, status). Building it reads and writes nothing.
	 */
	public function service(): QueueService {
		if ( null === $this->service ) {
			$jobs     = new Jobs( new OptionJobStore( $this->names->jobs_option ) );
			$clock    = new SystemClock();
			$handlers = array( $this->handler->type() => $this->handler );
			$lock     = fn (): Lock => new Lock( new QueueLockStore( $this->names->lock_option ), bin2hex( random_bytes( 16 ) ) );
			$runner   = new Runner( $jobs, $clock, $lock, $handlers, 25, (float) Limits::TICK_SECONDS );

			$this->service = new QueueService( $jobs, $runner, new CronScheduler( $this->names->tick_hook ), $clock, $handlers, Job::new_id( ... ) );
		}

		return $this->service;
	}

	/**
	 * Hooks the tick of the live phase to the cron event of the shared queue, after the callback of the analysis. It creates no work.
	 */
	public function register(): void {
		add_action( $this->names->tick_hook, array( $this, 'on_tick' ), 11 );
	}

	/**
	 * The cron callback: one bounded batch of the oldest runnable live job; the next tick is asked for while one remains.
	 */
	public function on_tick(): void {
		$result = $this->service()->tick();

		if ( TickResult::BUSY !== $result->outcome ) {
			return;
		}

		// The lock was busy (another runner of the shared queue holds it): ask again soon, but only while a live job is waiting.
		$job = $this->service()->status()->latest( $this->handler->type() );

		if ( null !== $job && $job->is_active() ) {
			( new CronScheduler( $this->names->tick_hook ) )->schedule( self::BUSY_DELAY );
		}
	}
}
