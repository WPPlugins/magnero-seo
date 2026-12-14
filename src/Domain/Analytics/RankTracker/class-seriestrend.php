<?php
/**
 * What a keyword's daily series says: the latest position, the 7 and 28 day change and the sparkline.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\RankTracker;

use DateTimeImmutable;

/**
 * Pure reading of a series, relative to a reference day (the newest day a report may have, SeriesPlan::end_day()), never to what the series happens to hold: a keyword with no recent data is shown as
 * having none, not anchored to its last old day.
 *
 * The figure of a period is the IMPRESSION-WEIGHTED average position of its days (the way Search Console averages positions over a period; a plain mean of daily averages would let a day with one
 * impression count as much as a day with a thousand). A period without a single day of data has no figure and so no change: "no data" is never turned into a position or into "not ranking". The change
 * compares the last N days with the N days before them; a positive "gain" means the average position number became smaller (a better place), a negative one that it became larger. A change under FLAT_BELOW
 * positions is "flat". Everything here is Search Console's average position of the impressions it reported, not a live rank check.
 */
final class SeriesTrend {

	/**
	 * The change (in positions) below which a keyword is "flat".
	 */
	public const FLAT_BELOW = 0.1;

	/**
	 * The days of the sparkline.
	 */
	public const SPARK_DAYS = 28;

	/**
	 * The periods of the two changes, in days.
	 */
	public const SHORT = 7;
	public const LONG  = 28;

	/**
	 * The reading of a series.
	 *
	 * @param list<array{day: string, position: float, clicks: int, impressions: int}> $points The points, in any order.
	 * @param string                                                                   $end    The reference day ("YYYY-MM-DD").
	 * @return array{latest: array{day: string, position: float, clicks: int, impressions: int}|null, age: int|null, change_7: array{previous: float, current: float, gain: float, direction: string}|null, change_28: array{previous: float, current: float, gain: float, direction: string}|null, spark: list<float|null>, days: int}
	 */
	public static function of( array $points, string $end ): array {
		$by_day = array();

		foreach ( $points as $point ) {
			$by_day[ $point['day'] ] = $point;
		}

		ksort( $by_day );

		$latest = null;
		$least  = self::shift( $end, -( self::LONG - 1 ) );

		foreach ( $by_day as $day => $point ) {
			if ( $day <= $end && $day >= $least ) {
				$latest = $point;
			}
		}

		return array(
			'latest'    => $latest,
			'age'       => null === $latest ? null : self::between( $latest['day'], $end ),
			'change_7'  => self::change( $by_day, $end, self::SHORT ),
			'change_28' => self::change( $by_day, $end, self::LONG ),
			'spark'     => self::spark( $by_day, $end, self::SPARK_DAYS ),
			'days'      => count( $by_day ),
		);
	}

	/**
	 * The impression-weighted average position of the days from a first day to a last day (both included); null when no day of the period has data.
	 *
	 * @param array<string, array{day: string, position: float, clicks: int, impressions: int}> $by_day The points by day.
	 * @param string                                                                            $from   The first day.
	 * @param string                                                                            $to     The last day.
	 */
	public static function average( array $by_day, string $from, string $to ): ?float {
		$weight = 0.0;
		$sum    = 0.0;

		foreach ( $by_day as $day => $point ) {
			if ( $day >= $from && $day <= $to && $point['impressions'] > 0 ) {
				$weight += $point['impressions'];
				$sum    += $point['position'] * $point['impressions'];
			}
		}

		return $weight > 0.0 ? round( $sum / $weight, 2 ) : null;
	}

	/**
	 * The change of the last N days against the N days before them; null when either period has no data.
	 *
	 * @param array<string, array{day: string, position: float, clicks: int, impressions: int}> $by_day The points by day.
	 * @param string                                                                            $end    The reference day.
	 * @param int                                                                               $days   The length of a period.
	 * @return array{previous: float, current: float, gain: float, direction: string}|null
	 */
	public static function change( array $by_day, string $end, int $days ): ?array {
		$current  = self::average( $by_day, self::shift( $end, -( $days - 1 ) ), $end );
		$previous = self::average( $by_day, self::shift( $end, -( 2 * $days - 1 ) ), self::shift( $end, -$days ) );

		if ( null === $current || null === $previous ) {
			return null;
		}

		$gain = round( $previous - $current, 2 );

		return array(
			'previous'  => $previous,
			'current'   => $current,
			'gain'      => $gain,
			'direction' => $gain >= self::FLAT_BELOW ? 'up' : ( $gain <= -self::FLAT_BELOW ? 'down' : 'flat' ),
		);
	}

	/**
	 * One position per day for the last days up to the reference day, oldest first; null for a day without data (a gap is a gap, never a position).
	 *
	 * @param array<string, array{day: string, position: float, clicks: int, impressions: int}> $by_day The points by day.
	 * @param string                                                                            $end    The reference day.
	 * @param int                                                                               $days   The number of days.
	 * @return list<float|null>
	 */
	public static function spark( array $by_day, string $end, int $days ): array {
		$out = array();

		for ( $offset = $days - 1; $offset >= 0; --$offset ) {
			$day   = self::shift( $end, -$offset );
			$out[] = isset( $by_day[ $day ] ) ? $by_day[ $day ]['position'] : null;
		}

		return $out;
	}

	/**
	 * A day moved by a number of days.
	 *
	 * @param string $day    "YYYY-MM-DD".
	 * @param int    $offset Days, negative for earlier.
	 */
	private static function shift( string $day, int $offset ): string {
		return ( new DateTimeImmutable( $day . ' 00:00:00 UTC' ) )->modify( ( $offset >= 0 ? '+' : '' ) . $offset . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * The whole days from one day to a later one.
	 *
	 * @param string $from The earlier day.
	 * @param string $to   The later day.
	 */
	private static function between( string $from, string $to ): int {
		return (int) ( new DateTimeImmutable( $from . ' 00:00:00 UTC' ) )->diff( new DateTimeImmutable( $to . ' 00:00:00 UTC' ) )->format( '%r%a' );
	}
}
