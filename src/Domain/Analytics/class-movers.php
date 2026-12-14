<?php
/**
 * Winning and losing keywords and pages: two Search Console periods joined on the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics;

use DateTimeImmutable;

/**
 * Pure rules, no WordPress call and no network. The report of winning and losing keywords (queries) and pages is two Search Console reads of the same length, by query and by page (the current
 * period and the one right before it), joined here on the first dimension value, so Google is asked nothing that the Analytics screen could not ask itself and nothing is kept beyond the stored
 * reports of the screen.
 *
 * The periods are fixed to whole weeks so that the same four queries are asked all week and a stored report stays the report of the week: the current period is the last 28 days that end on the most
 * recent Sunday that is at least three days old (Search Console's finalized data lags about two days), the previous period is the 28 days before it.
 *
 * What counts. A row is compared only when it appears in BOTH periods, has at least the minimum number of impressions in BOTH of them and has a known position in both (a missing row is never read as
 * position 0, and a row that exists in one period only is neither a winner nor a loser: it is new or gone, not moved). The change is the previous average position minus the current one, so a
 * positive change (the number got smaller: closer to the top) is a win and a negative one a loss; a change smaller than MIN_CHANGE (the position is shown with one decimal) is no change at all.
 * Winners are sorted by the largest gain, losers by the largest loss; the ties go to the row with more current impressions and then to the key, so the order never depends on the order Google answered in.
 *
 * Honest limits. Each period is the first page of Google's answer (the top rows by clicks, at most ROWS of them), so a row outside the top of either period is not compared; "limited" says so when a
 * page came back full. The positions are Search Console's average position over the period, not a live rank.
 */
final class Movers {

	/**
	 * Days of one period.
	 */
	public const PERIOD_DAYS = 28;

	/**
	 * Days back the latest possible end of the current period lies (the data lag, rounded up to be safe).
	 */
	public const LAG_DAYS = 3;

	/**
	 * The dimensions the report is made for.
	 */
	public const DIMENSIONS = array( 'query', 'page' );

	/**
	 * Rows asked of Google for each period (one page, the top rows by clicks).
	 */
	public const ROWS = 100;

	/**
	 * Rows of each list (winners, losers).
	 */
	public const LIST_SIZE = 10;

	/**
	 * The thresholds of impressions the screen offers (the minimum in both periods), and the default.
	 */
	public const THRESHOLDS  = array( 10, 50, 100, 500 );
	public const DEFAULT_MIN = 50;

	/**
	 * The smallest change of the average position that counts.
	 */
	public const MIN_CHANGE = 0.1;

	/**
	 * The two periods that end on the latest whole week, as two ranges ("YYYY-MM-DD").
	 *
	 * @param DateTimeImmutable $today Today, at midnight UTC.
	 * @return array{current: array{start: string, end: string}, previous: array{start: string, end: string}}
	 */
	public static function periods( DateTimeImmutable $today ): array {
		$edge = $today->modify( '-' . self::LAG_DAYS . ' days' );
		$end  = $edge->modify( '-' . (int) $edge->format( 'w' ) . ' days' );
		$cut  = $end->modify( '-' . self::PERIOD_DAYS . ' days' );

		return array(
			'current'  => array(
				'start' => $end->modify( '-' . ( self::PERIOD_DAYS - 1 ) . ' days' )->format( 'Y-m-d' ),
				'end'   => $end->format( 'Y-m-d' ),
			),
			'previous' => array(
				'start' => $cut->modify( '-' . ( self::PERIOD_DAYS - 1 ) . ' days' )->format( 'Y-m-d' ),
				'end'   => $cut->format( 'Y-m-d' ),
			),
		);
	}

	/**
	 * The two bounded queries of one dimension: the current period and the previous one.
	 *
	 * @param DateTimeImmutable $today     Today, at midnight UTC.
	 * @param string            $dimension "query" or "page".
	 * @return array{current: SearchQuery, previous: SearchQuery}|null Null for a dimension that is not one of DIMENSIONS or a range that the bounds refuse.
	 */
	public static function queries( DateTimeImmutable $today, string $dimension ): ?array {
		if ( ! in_array( $dimension, self::DIMENSIONS, true ) ) {
			return null;
		}

		$built = array();

		foreach ( self::periods( $today ) as $name => $range ) {
			$parsed = SearchQuery::from_input(
				array(
					'start'      => $range['start'],
					'end'        => $range['end'],
					'dimensions' => array( $dimension ),
					'limit'      => self::ROWS,
					'page'       => 1,
				),
				$today
			);

			if ( null === $parsed['query'] ) {
				return null;
			}

			$built[ $name ] = $parsed['query'];
		}

		return array(
			'current'  => $built['current'],
			'previous' => $built['previous'],
		);
	}

	/**
	 * Whether a minimum of impressions is one the screen offers; the default for anything else.
	 *
	 * @param mixed $value The asked value (a number or plain digits).
	 */
	public static function threshold( mixed $value ): int {
		$number = is_int( $value ) ? $value : ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,4}$/D', $value ) ? (int) $value : 0 );

		return in_array( $number, self::THRESHOLDS, true ) ? $number : self::DEFAULT_MIN;
	}

	/**
	 * Joins two periods of one dimension and picks the winners and the losers.
	 *
	 * @param Table $current  The current period, grouped by one dimension.
	 * @param Table $previous The previous period, grouped by the same dimension.
	 * @param int   $min      The least impressions a row needs in BOTH periods.
	 * @return array{winners: list<array<string, mixed>>, losers: list<array<string, mixed>>, compared: int, limited: bool}
	 */
	public static function compare( Table $current, Table $previous, int $min ): array {
		$now    = self::index( $current );
		$before = self::index( $previous );
		$moved  = array();
		$count  = 0;

		if ( null === $now || null === $before ) {
			return array(
				'winners'  => array(),
				'losers'   => array(),
				'compared' => 0,
				'limited'  => false,
			);
		}

		foreach ( $now as $key => $a ) {
			$b = $before[ $key ] ?? null;

			if ( null === $b || $a['impressions'] < $min || $b['impressions'] < $min ) {
				continue;
			}

			++$count;
			$change = $b['position'] - $a['position'];

			if ( abs( $change ) < self::MIN_CHANGE ) {
				continue;
			}

			$moved[] = array(
				'key'                => (string) $key,
				'position'           => $a['position'],
				'position_before'    => $b['position'],
				'change'             => $change,
				'clicks'             => $a['clicks'],
				'clicks_before'      => $b['clicks'],
				'impressions'        => $a['impressions'],
				'impressions_before' => $b['impressions'],
			);
		}

		usort(
			$moved,
			static function ( array $x, array $y ): int {
				$by_change = abs( $y['change'] ) <=> abs( $x['change'] );

				if ( 0 !== $by_change ) {
					return $by_change;
				}

				$by_impressions = $y['impressions'] <=> $x['impressions'];

				return 0 !== $by_impressions ? $by_impressions : strcmp( $x['key'], $y['key'] );
			}
		);

		$winners = array_values( array_filter( $moved, static fn ( array $row ): bool => $row['change'] > 0 ) );
		$losers  = array_values( array_filter( $moved, static fn ( array $row ): bool => $row['change'] < 0 ) );

		return array(
			'winners'  => array_slice( $winners, 0, self::LIST_SIZE ),
			'losers'   => array_slice( $losers, 0, self::LIST_SIZE ),
			'compared' => $count,
			'limited'  => count( $current->rows ) >= self::ROWS || count( $previous->rows ) >= self::ROWS,
		);
	}

	/**
	 * The rows of a table by their one key, with the three figures the comparison needs; null for a table that is not a report of Search Console grouped by exactly one dimension.
	 *
	 * @param Table $table The table.
	 * @return array<string, array{clicks: float, impressions: float, position: float}>|null
	 */
	private static function index( Table $table ): ?array {
		$clicks      = array_search( 'clicks', $table->metrics, true );
		$impressions = array_search( 'impressions', $table->metrics, true );
		$position    = array_search( 'position', $table->metrics, true );

		if ( 1 !== count( $table->dimensions ) || false === $clicks || false === $impressions || false === $position ) {
			return null;
		}

		$rows = array();

		foreach ( $table->rows as $row ) {
			$key = $row['keys'][0] ?? '';

			// A row without a known, positive position is not compared (a position is 1 or more; nothing is read as 0).
			if ( '' === $key || isset( $rows[ $key ] ) || ! isset( $row['values'][ $position ] ) || $row['values'][ $position ] < 1.0 ) {
				continue;
			}

			$rows[ $key ] = array(
				'clicks'      => (float) ( $row['values'][ $clicks ] ?? 0.0 ),
				'impressions' => (float) ( $row['values'][ $impressions ] ?? 0.0 ),
				'position'    => (float) $row['values'][ $position ],
			);
		}

		return $rows;
	}
}
