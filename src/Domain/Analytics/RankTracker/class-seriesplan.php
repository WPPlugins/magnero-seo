<?php
/**
 * The date windows a keyword series is read in.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\RankTracker;

use DateTimeImmutable;
use MagneroSEO\Domain\Analytics\Bounds;

/**
 * Search Console keeps about 16 months, one report request may cover at most Bounds::MAX_DAYS (92) days and may start at most Bounds::MAX_AGE_DAYS (480) days back, so a whole backfill of one keyword is six
 * windows (five of 92 days and one of 18). The newest window comes first: a keyword shows its latest three months after one request and fills backwards as the budget allows.
 *
 * All days are calendar days of UTC, the days the report bounds count in (Bounds::today()). A window ends LAG_DAYS days before today: the newest days are not final in Search Console and the request asks
 * for final data only, so they would be missing anyway; leaving them out keeps "no row" from being read as "no impressions yet". The daily refresh re-reads the last OVERLAP days it already has, so a
 * day that came back late is completed.
 */
final class SeriesPlan {

	/**
	 * The newest days that are left out (their data is not final yet).
	 */
	public const LAG_DAYS = 3;

	/**
	 * The days before the newest stored day that a refresh reads again.
	 */
	public const OVERLAP = 2;

	/**
	 * The last day a window may end on: LAG_DAYS days before today.
	 *
	 * @param DateTimeImmutable $today Today, at midnight UTC (Bounds::today()).
	 */
	public static function end_day( DateTimeImmutable $today ): string {
		return $today->modify( '-' . self::LAG_DAYS . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * The oldest day a window may start on.
	 *
	 * @param DateTimeImmutable $today Today, at midnight UTC.
	 */
	public static function floor_day( DateTimeImmutable $today ): string {
		return $today->modify( '-' . Bounds::MAX_AGE_DAYS . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * The windows of a whole backfill, newest first, each inside the report bounds.
	 *
	 * @param DateTimeImmutable $today Today, at midnight UTC.
	 * @return list<array{start: string, end: string}>
	 */
	public static function backfill_windows( DateTimeImmutable $today ): array {
		$floor   = $today->modify( '-' . Bounds::MAX_AGE_DAYS . ' days' );
		$cursor  = $today->modify( '-' . self::LAG_DAYS . ' days' );
		$windows = array();

		while ( $cursor >= $floor ) {
			$start     = $cursor->modify( '-' . ( Bounds::MAX_DAYS - 1 ) . ' days' );
			$start     = $start < $floor ? $floor : $start;
			$windows[] = array(
				'start' => $start->format( 'Y-m-d' ),
				'end'   => $cursor->format( 'Y-m-d' ),
			);
			$cursor    = $start->modify( '-1 day' );
		}

		return $windows;
	}

	/**
	 * The window of a daily refresh of a series whose newest read day is known; null when it is up to date.
	 *
	 * @param DateTimeImmutable $today      Today, at midnight UTC.
	 * @param string            $fetched_to The last day a read of the series reached ("YYYY-MM-DD").
	 * @return array{start: string, end: string}|null
	 */
	public static function refresh_window( DateTimeImmutable $today, string $fetched_to ): ?array {
		$end = self::end_day( $today );

		if ( ! SeriesRows::is_day( $fetched_to ) || $fetched_to >= $end ) {
			return null;
		}

		$last  = new DateTimeImmutable( $end . ' 00:00:00 UTC' );
		$start = ( new DateTimeImmutable( $fetched_to . ' 00:00:00 UTC' ) )->modify( '-' . ( self::OVERLAP - 1 ) . ' days' );
		$least = $last->modify( '-' . ( Bounds::MAX_DAYS - 1 ) . ' days' );
		$floor = $today->modify( '-' . Bounds::MAX_AGE_DAYS . ' days' );
		$start = $start < $least ? $least : $start;
		$start = $start < $floor ? $floor : $start;

		return array(
			'start' => $start->format( 'Y-m-d' ),
			'end'   => $end,
		);
	}
}
