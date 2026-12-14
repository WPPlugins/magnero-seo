<?php
/**
 * How long to wait before a failed check is tried again.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * The product's own backoff for a failure that may pass (a server error, a timeout, a connection or name problem, a throttled answer, a robots file that
 * could not be fetched). The wait after the n-th failed try is BACKOFF_BASE seconds times two to the power of n minus one (10 minutes, 20 minutes, 40
 * minutes), never more than BACKOFF_CAP (6 hours). When the server sent a Retry-After (whole seconds, or a date that was already turned into seconds) the
 * longer of the two is used, still never more than RETRY_AFTER_CAP, so a server can ask for more patience but never an unbounded wait. After MAX_RETRIES
 * retries (the first try is not one) the check is given up and its last failure is recorded as the result: never as a broken link.
 *
 * Pure: no clock and no sleep. The caller adds the wait to the time it was given.
 */
final class Backoff {

	/**
	 * Seconds to wait after the $failures-th failed try, counted from 1.
	 *
	 * @param int      $failures    The number of failed tries so far.
	 * @param int|null $retry_after The seconds the server asked for, null for none.
	 */
	public static function delay( int $failures, ?int $retry_after = null ): int {
		$steps = max( 0, min( 20, $failures - 1 ) );
		$wait  = min( Limits::BACKOFF_CAP, Limits::BACKOFF_BASE * ( 2 ** $steps ) );

		if ( null !== $retry_after && $retry_after > 0 ) {
			$wait = max( $wait, min( Limits::RETRY_AFTER_CAP, $retry_after ) );
		}

		return $wait;
	}

	/**
	 * Whether a check that has failed this often is given up: the first try plus MAX_RETRIES retries have all failed.
	 *
	 * @param int $failures The number of failed tries so far.
	 */
	public static function exhausted( int $failures ): bool {
		return $failures > Limits::MAX_RETRIES;
	}
}
