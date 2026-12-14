<?php
/**
 * The daily points of a Search Console report.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\RankTracker;

use MagneroSEO\Domain\Analytics\Table;

/**
 * Reads a report table whose dimensions are the date (one keyword, filtered by its query) or the query and the date (many keywords at once) into daily points: the day, the average position, the clicks and
 * the impressions of that day, each as Search Console gave it (the position is kept as a decimal, the clicks and impressions are whole numbers).
 *
 * A table that is not exactly what was asked for (other dimensions, other metrics, a day that is not a real calendar day) is not read at all: null, and the caller keeps it as a malformed answer. A row whose
 * figures cannot be a measurement (an average position under 1, a negative or absurd count) is left out, never stored as position 0: no row for a day means "no data" for that day, which is not the same as
 * "not ranking" (Search Console reports the average position of the impressions it had, only for the queries and days it chooses to report).
 */
final class SeriesRows {

	/**
	 * The largest count a day keeps (the column is a 32 bit unsigned integer).
	 */
	public const MAX_COUNT = 4294967295;

	/**
	 * The metrics of a Search Console row in the order of its values.
	 */
	private const METRICS = array( 'clicks', 'impressions', 'ctr', 'position' );

	/**
	 * The points of a report grouped by the date only (the report of one keyword).
	 *
	 * @param Table $table The table.
	 * @return list<array{day: string, position: float, clicks: int, impressions: int}>|null Newest last; null when the table is not a report by date.
	 */
	public static function by_day( Table $table ): ?array {
		if ( array( 'date' ) !== $table->dimensions || self::METRICS !== $table->metrics ) {
			return null;
		}

		$points = array();

		foreach ( $table->rows as $row ) {
			$day = $row['keys'][0] ?? '';

			if ( ! self::is_day( $day ) ) {
				return null;
			}

			$point = self::point( $day, $row['values'] );

			if ( null !== $point ) {
				$points[ $day ] = $point;
			}
		}

		ksort( $points );

		return array_values( $points );
	}

	/**
	 * The points of a report grouped by the query and the date (the report of many keywords), by query text (lower case).
	 *
	 * @param Table $table The table.
	 * @return array<string, list<array{day: string, position: float, clicks: int, impressions: int}>>|null Null when the table is not a report by query and date.
	 */
	public static function by_query_and_day( Table $table ): ?array {
		if ( array( 'query', 'date' ) !== $table->dimensions || self::METRICS !== $table->metrics ) {
			return null;
		}

		$grouped = array();

		foreach ( $table->rows as $row ) {
			$query = $row['keys'][0] ?? '';
			$day   = $row['keys'][1] ?? '';

			if ( '' === $query || ! self::is_day( $day ) ) {
				return null;
			}

			$point = self::point( $day, $row['values'] );

			if ( null !== $point ) {
				$grouped[ mb_strtolower( $query, 'UTF-8' ) ][ $day ] = $point;
			}
		}

		$out = array();

		foreach ( $grouped as $query => $days ) {
			ksort( $days );

			$out[ (string) $query ] = array_values( $days );
		}

		return $out;
	}

	/**
	 * Whether a text is a real calendar day, "YYYY-MM-DD".
	 *
	 * @param string $day The text.
	 */
	public static function is_day( string $day ): bool {
		if ( 1 !== preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $day, $part ) ) {
			return false;
		}

		return checkdate( (int) $part[2], (int) $part[3], (int) $part[1] );
	}

	/**
	 * One point, or null when its figures cannot be a measurement.
	 *
	 * @param string       $day    The day.
	 * @param array<mixed> $values The four metric values: clicks, impressions, click-through rate, average position.
	 * @return array{day: string, position: float, clicks: int, impressions: int}|null
	 */
	private static function point( string $day, array $values ): ?array {
		$clicks      = $values[0] ?? null;
		$impressions = $values[1] ?? null;
		$position    = $values[3] ?? null;

		if ( ! is_numeric( $clicks ) || ! is_numeric( $impressions ) || ! is_numeric( $position ) ) {
			return null;
		}

		$clicks      = (float) $clicks;
		$impressions = (float) $impressions;
		$position    = (float) $position;

		if ( $position < 1.0 || $position > 1.0e6 || $clicks < 0.0 || $impressions < 1.0 || $clicks > self::MAX_COUNT || $impressions > self::MAX_COUNT ) {
			return null;
		}

		return array(
			'day'         => $day,
			'position'    => round( $position, 4 ),
			'clicks'      => (int) round( $clicks ),
			'impressions' => (int) round( $impressions ),
		);
	}
}
