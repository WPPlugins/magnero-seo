<?php
/**
 * The single, bounded WP-Cron event that renews the signed grant.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Platform;

use Closure;

/**
 * One dedicated hook, one pending single event at most, no recurring schedule and no loop. The event is created only after an authorized connect or renew worked (and, to
 * retry, by the event itself with a growing delay, for a limited number of failures), is replaced rather than added, and is removed when the connection is disconnected or
 * reset. The renewal itself runs in the cron request (never in a visitor's page view): the callback is registered on every request but only hooks a closure, and nothing
 * is read or sent until the event fires.
 *
 * When to renew (delay()): half way to the end of the current grant, never sooner than MIN_DELAY and never later than MAX_DELAY, plus a random spread of up to a tenth (at most
 * JITTER) so that sites do not call together; for a grant that is still valid the attempt, spread included, is always before its end (a margin of a quarter of what is left, at most a
 * minute), however short the grant is. After a failed attempt the delay grows from MIN_DELAY by doubling up to BACKOFF_CAP, with the same spread and the same limit before the end of a
 * valid grant, and after MAX_FAILURES failures no further event is made: the status says so and the owner renews by hand. A renewal that did not extend the end of the grant (the paid term
 * ends there) waits for that end instead (after_term()), so a success cannot repeat itself in a loop.
 */
final class PlatformRenewal {

	public const HOOK         = 'magneroseo_platform_renew';
	public const MIN_DELAY    = 300;
	public const MAX_DELAY    = 43200;
	public const BACKOFF_CAP  = 7200;
	public const JITTER       = 600;
	public const MAX_FAILURES = 8;

	/**
	 * Creates the scheduler.
	 *
	 * @param Closure|null $next_scheduled function (): int|false, the next time of the hook; wp_next_scheduled() when null.
	 * @param Closure|null $schedule       function ( int $when ): bool, makes one single event; wp_schedule_single_event() when null.
	 * @param Closure|null $clear          function (): void, removes every event of the hook; wp_clear_scheduled_hook() when null.
	 * @param Closure|null $spread         function ( int $max ): int, a random number from 0 to $max; random_int() when null.
	 */
	public function __construct(
		private readonly ?Closure $next_scheduled = null,
		private readonly ?Closure $schedule = null,
		private readonly ?Closure $clear = null,
		private readonly ?Closure $spread = null
	) {
	}

	/**
	 * The delay of the next attempt in seconds.
	 *
	 * @param int $now      Unix time.
	 * @param int $expires  The end of the current grant (0 when there is none).
	 * @param int $failures How many attempts in a row failed.
	 */
	public function delay( int $now, int $expires, int $failures ): int {
		$remaining = $expires - $now;

		if ( $failures > 0 || $remaining <= 0 ) {
			$delay = min( self::BACKOFF_CAP, self::MIN_DELAY * ( 2 ** max( 0, min( 6, $failures - 1 ) ) ) );
		} else {
			$delay = max( self::MIN_DELAY, min( self::MAX_DELAY, intdiv( $remaining, 2 ) ) );
		}

		// A grant that is still valid is asked again BEFORE it ends, however short it is (the platform may sign as little as a minute): the attempt, jitter included, lands at least a margin
		// (a quarter of what is left, at most a minute) ahead of the expiry. The minimum delay and the backoff never push an attempt past the end of a valid grant.
		$limit = $remaining > 1 ? $remaining - min( 60, intdiv( $remaining, 4 ) ) : 0;
		$room  = PHP_INT_MAX;

		if ( $remaining > 0 && $limit >= 1 ) {
			$delay = min( $delay, $limit );
			$room  = max( 0, $limit - $delay );
		}

		$delay = max( 1, $delay );

		return $delay + $this->random( min( self::JITTER, intdiv( $delay, 10 ), $room ) );
	}

	/**
	 * The delay of the next attempt after a renewal that did NOT extend the grant (the platform signed the same or an earlier end: the paid term ends there and a renewal cannot make it longer). Asking
	 * again sooner would only repeat the same answer in a loop, so the next attempt waits for the end of the grant (at least MIN_DELAY) plus a small spread: if the term was renewed in the account by
	 * then, that attempt gets a longer grant; if not, the platform refuses it and the grant is dropped.
	 *
	 * @param int $now     Unix time.
	 * @param int $expires The end of the grant that was just signed.
	 */
	public function after_term( int $now, int $expires ): int {
		$delay = max( self::MIN_DELAY, $expires - $now );

		return $delay + $this->random( min( self::JITTER, intdiv( $delay, 10 ) ) );
	}

	/**
	 * Replaces the pending event with one at a time.
	 *
	 * @param int $when Unix time of the event.
	 * @return bool Whether an event is pending afterwards.
	 */
	public function replace( int $when ): bool {
		$this->clear();

		return null === $this->schedule ? false !== wp_schedule_single_event( $when, self::HOOK ) : true === ( $this->schedule )( $when );
	}

	/**
	 * Whether an event is pending, and when.
	 */
	public function pending(): int {
		$next = null === $this->next_scheduled ? wp_next_scheduled( self::HOOK ) : ( $this->next_scheduled )();

		return is_int( $next ) ? $next : 0;
	}

	/**
	 * Removes every event of the hook.
	 */
	public function clear(): void {
		if ( null === $this->clear ) {
			wp_clear_scheduled_hook( self::HOOK );

			return;
		}

		( $this->clear )();
	}

	/**
	 * A random spread.
	 *
	 * @param int $max The largest value.
	 */
	private function random( int $max ): int {
		if ( $max <= 0 ) {
			return 0;
		}

		return null === $this->spread ? random_int( 0, $max ) : max( 0, min( $max, ( $this->spread )( $max ) ) );
	}
}
