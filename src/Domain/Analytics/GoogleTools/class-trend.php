<?php
/**
 * The change between the two newest snapshots of a watched keyword, only when they are comparable.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * A trend is a difference of two real observations or nothing. It is made only from the newest snapshot and the one right before it, and only when both carry data, were read under the
 * same identity (the same site, authorization and property) and cover windows of the same number of days (the item's scope, and so its device, country, search type and page, is the same by
 * construction: the snapshots of one series are the series of one scope). Anything else gives no delta, with the fixed word that says why: no snapshot, no data in the newest, no earlier
 * snapshot, no data in the earlier one, or windows that cannot be compared. A position that is absent is never read as 0, a gap is never filled and a delta is never invented across an
 * incomparable pair. The position is the average position of the selected report, so "improved" means a smaller average, not a rank anyone holds.
 */
final class Trend {

	/**
	 * Positions that differ by less than this are "unchanged".
	 */
	public const MIN_CHANGE = 0.05;

	/**
	 * The trend of a series.
	 *
	 * @param list<array<string, mixed>> $snaps The snapshots of the current identity, oldest first.
	 * @return array{state: string, observed_at: int|null, position: float|null, previous_position: float|null, delta: float|null, direction: string, reason: string, window: array{start: string, end: string, days: int}|null}
	 */
	public static function of( array $snaps ): array {
		$count = count( $snaps );

		if ( 0 === $count ) {
			return self::answer( 'none', null, null, null, null, 'no_snapshot', null );
		}

		/**
		 * Snapshots are written by History only.
		 *
		 * @var array{t: int, i: string, ws: string, we: string, d: int, s: string, c: float|null, m: float|null, r: float|null, p: float|null, n: list<string>} $latest
		 */
		$latest = $snaps[ $count - 1 ];
		$window = array(
			'start' => $latest['ws'],
			'end'   => $latest['we'],
			'days'  => $latest['d'],
		);

		if ( History::DATA !== $latest['s'] ) {
			return self::answer( 'no_data', $latest['t'], null, null, null, 'no_data', $window );
		}

		$position = $latest['p'];

		if ( $count < 2 ) {
			return self::answer( 'data', $latest['t'], $position, null, null, 'no_previous', $window );
		}

		/**
		 * Snapshots are written by History only.
		 *
		 * @var array{t: int, i: string, ws: string, we: string, d: int, s: string, c: float|null, m: float|null, r: float|null, p: float|null, n: list<string>} $before
		 */
		$before = $snaps[ $count - 2 ];

		if ( History::DATA !== $before['s'] || null === $before['p'] ) {
			return self::answer( 'data', $latest['t'], $position, null, null, 'previous_no_data', $window );
		}

		if ( $before['i'] !== $latest['i'] || $before['d'] !== $latest['d'] ) {
			return self::answer( 'data', $latest['t'], $position, $before['p'], null, 'incomparable_window', $window );
		}

		return self::answer( 'data', $latest['t'], $position, $before['p'], round( (float) $position - $before['p'], 2 ), '', $window );
	}

	/**
	 * One answer.
	 *
	 * @param string                                            $state    "none", "no_data" or "data".
	 * @param int|null                                          $at       The time of the newest snapshot.
	 * @param float|null                                        $position The newest average position, null when none.
	 * @param float|null                                        $before   The earlier average position, null when none.
	 * @param float|null                                        $delta    The difference, null when none is allowed.
	 * @param string                                            $reason   The fixed word that says why there is no delta, empty when there is one.
	 * @param array{start: string, end: string, days: int}|null $window   The window of the newest snapshot.
	 * @return array{state: string, observed_at: int|null, position: float|null, previous_position: float|null, delta: float|null, direction: string, reason: string, window: array{start: string, end: string, days: int}|null}
	 */
	private static function answer( string $state, ?int $at, ?float $position, ?float $before, ?float $delta, string $reason, ?array $window ): array {
		$direction = '';

		if ( null !== $delta ) {
			$direction = abs( $delta ) < self::MIN_CHANGE ? 'unchanged' : ( $delta < 0.0 ? 'improved' : 'declined' );
		}

		return array(
			'state'             => $state,
			'observed_at'       => $at,
			'position'          => $position,
			'previous_position' => $before,
			'delta'             => $delta,
			'direction'         => $direction,
			'reason'            => $reason,
			'window'            => $window,
		);
	}
}
