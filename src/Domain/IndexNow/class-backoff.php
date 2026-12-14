<?php
/**
 * How long to wait before a failed batch is tried again.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

/**
 * The product's own backoff: the IndexNow documentation names no retry timing, so this is the documented product policy. The wait after the n-th
 * failed try of a batch is BACKOFF_BASE seconds times two to the power of n minus one (60 s, 2 min, 4 min, 8 min, 16 min, 32 min), never more than
 * BACKOFF_CAP (6 hours). When the service sent a Retry-After (a whole number of seconds) the longer of the two is used, still never more than the
 * cap, so a server can ask for more patience but never an unbounded wait. After MAX_ATTEMPTS failed tries the batch is given up, visibly.
 *
 * Pure: no clock and no sleep. The caller adds the wait to the time it was given.
 */
final class Backoff {

	/**
	 * Seconds to wait after the $attempt-th failed try, counted from 1.
	 *
	 * @param int      $attempt     The number of failed tries so far.
	 * @param int|null $retry_after The seconds the service asked for, null for none.
	 */
	public static function delay( int $attempt, ?int $retry_after = null ): int {
		$steps = max( 0, min( 20, $attempt - 1 ) );
		$wait  = min( Limits::BACKOFF_CAP, Limits::BACKOFF_BASE * ( 2 ** $steps ) );

		if ( null !== $retry_after && $retry_after > 0 ) {
			$wait = max( $wait, min( Limits::BACKOFF_CAP, $retry_after ) );
		}

		return $wait;
	}

	/**
	 * Whether a batch that has failed this often is given up.
	 *
	 * @param int $attempt The number of failed tries so far.
	 */
	public static function exhausted( int $attempt ): bool {
		return $attempt >= Limits::MAX_ATTEMPTS;
	}
}
