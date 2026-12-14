<?php
/**
 * What one tick of the runner did.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

/**
 * The outcome of Runner::tick(): idle (nothing runnable), ran (one batch handled, or a cancel applied), busy (another runner holds
 * the lock), blocked (the stored queue is of a newer version or damaged), lost (the lock was lost during the batch and the batch was
 * discarded). `more` says whether an active job remains and `delay` how many seconds until it may run.
 */
final class TickResult {

	public const IDLE    = 'idle';
	public const RAN     = 'ran';
	public const BUSY    = 'busy';
	public const BLOCKED = 'blocked';
	public const LOST    = 'lost';

	/**
	 * Creates the result.
	 *
	 * @param string $outcome    One of the outcome constants.
	 * @param string $job_id     Id of the job that was worked on, empty when none.
	 * @param string $job_status Status of that job afterwards, empty when none.
	 * @param int    $processed  Items handled by the batch.
	 * @param bool   $more       Whether an active job remains.
	 * @param int    $delay      Seconds until the next batch may run.
	 */
	public function __construct(
		public readonly string $outcome,
		public readonly string $job_id = '',
		public readonly string $job_status = '',
		public readonly int $processed = 0,
		public readonly bool $more = false,
		public readonly int $delay = 0,
	) {
	}
}
