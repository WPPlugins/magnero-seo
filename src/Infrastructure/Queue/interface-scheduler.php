<?php
/**
 * Wakes the queue up later.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

/**
 * Asks for the next tick of the queue. The queue never relies on it for correctness: a job is resumable from its checkpoint
 * whenever a tick happens, and a tick can also be requested by hand.
 */
interface Scheduler {

	/**
	 * Asks for a tick in about $delay seconds, unless one is already due sooner.
	 *
	 * @param int $delay Seconds from now.
	 */
	public function schedule( int $delay ): bool;

	/**
	 * Unix time of the next requested tick, null when none is pending.
	 */
	public function next(): ?int;

	/**
	 * Cancels every requested tick.
	 */
	public function clear(): void;

	/**
	 * Whether ticks happen by themselves on this site (false when WP-Cron is switched off and no other trigger is known).
	 */
	public function is_automatic(): bool;
}
