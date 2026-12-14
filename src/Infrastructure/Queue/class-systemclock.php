<?php
/**
 * The real clock.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

/**
 * The system clock.
 */
final class SystemClock implements Clock {

	/**
	 * The current Unix time in seconds.
	 */
	public function now(): int {
		return time();
	}

	/**
	 * The current time in seconds with fractions.
	 */
	public function micro(): float {
		return microtime( true );
	}
}
