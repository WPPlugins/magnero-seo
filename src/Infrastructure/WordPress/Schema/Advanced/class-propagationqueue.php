<?php
/**
 * The propagation of schema changes inside the shared queue: the same job document, the same lock and the same cron event, with its own handler.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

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
 * The existing queue (Jobs, Runner, QueueService, CronScheduler, the lock and the clock of the shared queue) composed with ONE more handler, the propagation of schema changes. It adds no storage, no
 * lock and no cron event: it is built over the very names of the shared queue (the job document, the lock and the tick hook, given by the register of owned data through StorageNames), exactly as the live
 * phase of the audit is (Diagnostics\LiveQueue), so there is still one job document, one lock, one scheduler and one event for all background work of the product. The runner of the analysis and the one
 * of the live audit do not know this job type and pass over it, and this runner passes over theirs; the lock keeps them from running at the same time.
 *
 * The cron callback is hooked after the one of the live audit (priority 12) and is hooked on every request, whatever the schema switch says: a task can outlive a switch, and an idle tick costs one read of
 * the job document. It runs one bounded batch of the oldest job of this type and asks the shared scheduler for the next tick while one remains (a busy lock asks for a retry in a few seconds). Starting a
 * job only writes a queued job document entry and asks for a tick; it walks no post.
 */
final class PropagationQueue {

	/**
	 * The seconds until a tick is asked for again when the lock was busy.
	 */
	private const BUSY_DELAY = 5;

	/**
	 * The most posts one batch handles, and the most seconds it may take.
	 */
	private const BATCH_ITEMS   = 25;
	private const BATCH_SECONDS = 8.0;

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
	 * @param Handler      $handler The handler of the propagation.
	 */
	public function __construct( private readonly StorageNames $names, private readonly Handler $handler ) {
	}

	/**
	 * The queue service for the propagation (start, cancel, retry, tick, status). Building it reads and writes nothing.
	 */
	public function service(): QueueService {
		if ( null === $this->service ) {
			$jobs     = new Jobs( new OptionJobStore( $this->names->jobs_option ) );
			$clock    = new SystemClock();
			$handlers = array( $this->handler->type() => $this->handler );
			$lock     = fn (): Lock => new Lock( new QueueLockStore( $this->names->lock_option ), bin2hex( random_bytes( 16 ) ) );
			$runner   = new Runner( $jobs, $clock, $lock, $handlers, self::BATCH_ITEMS, self::BATCH_SECONDS );

			$this->service = new QueueService( $jobs, $runner, new CronScheduler( $this->names->tick_hook ), $clock, $handlers, Job::new_id( ... ) );
		}

		return $this->service;
	}

	/**
	 * Hooks the tick of the propagation to the cron event of the shared queue, after the callback of the live audit. It creates no work.
	 */
	public function register(): void {
		add_action( $this->names->tick_hook, array( $this, 'on_tick' ), 12 );
	}

	/**
	 * The cron callback: one bounded batch of the oldest runnable job of this type; the next tick is asked for while one remains.
	 */
	public function on_tick(): void {
		$result = $this->service()->tick();

		if ( TickResult::BUSY !== $result->outcome ) {
			return;
		}

		// The lock was busy (another runner of the shared queue holds it): ask again soon, but only while a job of this type is waiting.
		$job = $this->service()->status()->latest( $this->handler->type() );

		if ( null !== $job && $job->is_active() ) {
			( new CronScheduler( $this->names->tick_hook ) )->schedule( self::BUSY_DELAY );
		}
	}

	/**
	 * Makes sure a job of this type is waiting to run: starts one unless one is active (the queue allows one active job of a type).
	 *
	 * @return bool Whether a job is active afterwards (started now, or already there).
	 */
	public function start(): bool {
		$answer = $this->service()->start( $this->handler->type(), array(), 0 );

		return QueueService::STARTED === $answer['status'] || QueueService::ALREADY === $answer['status'];
	}

	/**
	 * The latest job of this type, null for none.
	 */
	public function latest(): ?Job {
		return $this->service()->status()->latest( $this->handler->type() );
	}
}
