<?php
/**
 * Source of time for the queue.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

/**
 * The clock the queue reads, so that tests control it.
 */
interface Clock {

	/**
	 * The current Unix time in seconds.
	 */
	public function now(): int;

	/**
	 * A monotonic-enough time in seconds with fractions, for time budgets.
	 */
	public function micro(): float;
}
