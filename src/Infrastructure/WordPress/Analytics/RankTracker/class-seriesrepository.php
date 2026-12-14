<?php
/**
 * Reads and writes the daily rank series table.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker;

use InvalidArgumentException;
use MagneroSEO\Domain\Analytics\RankTracker\SeriesRows;
use MagneroSEO\Domain\Analytics\RankTracker\SeriesStore;
use wpdb;

/**
 * The only code that touches the table of SeriesTable. Every statement is prepared (the table is an identifier placeholder, every value a placeholder), reads are bounded by an explicit keyword set and day range,
 * and writes are one upsert per batch: a day of a keyword is written over, never duplicated. A failed statement answers false or an empty read, never an exception, and nothing is hidden: the caller says what was
 * not stored.
 *
 * The table holds numbers and dates only. Retention is by day (prune_before()): the rows older than the 16 months Search Console keeps are of no use and go.
 */
final class SeriesRepository implements SeriesStore {

	/**
	 * Most rows one upsert statement carries.
	 */
	public const BATCH = 100;

	/**
	 * Most keywords one read asks for.
	 */
	public const MAX_KEYWORDS = 600;

	/**
	 * Creates the repository.
	 *
	 * @param wpdb   $db    The database of the site.
	 * @param string $table The full table name (SeriesTable::name()).
	 */
	public function __construct( private readonly wpdb $db, private readonly string $table ) {
	}

	/**
	 * The repository of the current site, or null when its table name cannot be built.
	 */
	public static function for_current_site(): ?self {
		global $wpdb;

		try {
			return new self( $wpdb, SeriesTable::name( $wpdb ) );
		} catch ( InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * Writes the points of a keyword (a day that is already there is written over).
	 *
	 * @param int                                                                      $keyword The keyword id.
	 * @param list<array{day: string, position: float, clicks: int, impressions: int}> $points  The points.
	 * @return int The rows written (0 for none or when a statement failed).
	 */
	public function upsert( int $keyword, array $points ): int {
		if ( $keyword < 1 ) {
			return 0;
		}

		$written = 0;

		foreach ( array_chunk( $points, self::BATCH ) as $chunk ) {
			$marks = array();
			$args  = array( $this->table );

			foreach ( $chunk as $point ) {
				if ( ! SeriesRows::is_day( $point['day'] ) ) {
					continue;
				}

				$marks[] = '(%d, %s, %f, %d, %d)';
				$args[]  = $keyword;
				$args[]  = $point['day'];
				$args[]  = $point['position'];
				$args[]  = $point['clicks'];
				$args[]  = $point['impressions'];
			}

			if ( array() === $marks ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The statement is the fixed text below with one fixed group of placeholders per row; the table is an identifier placeholder and every value a placeholder, given in the same order.
			$done = $this->db->query( (string) $this->db->prepare( 'INSERT INTO %i (keyword_id, day_on, avg_position, clicks, impressions) VALUES ' . implode( ', ', $marks ) . ' ON DUPLICATE KEY UPDATE avg_position = VALUES(avg_position), clicks = VALUES(clicks), impressions = VALUES(impressions)', ...$args ) );

			if ( false === $done ) {
				return $written;
			}

			$written += count( $marks );
		}

		return $written;
	}

	/**
	 * The points of one keyword between two days (both included), oldest first.
	 *
	 * @param int    $keyword The keyword id.
	 * @param string $from    The first day.
	 * @param string $to      The last day.
	 * @return list<array{day: string, position: float, clicks: int, impressions: int}>
	 */
	public function points( int $keyword, string $from, string $to ): array {
		return $this->points_of( array( $keyword ), $from, $to )[ $keyword ] ?? array();
	}

	/**
	 * The points of several keywords between two days (both included), by keyword id, each oldest first.
	 *
	 * @param array<int, int> $keywords The keyword ids (at most MAX_KEYWORDS).
	 * @param string          $from     The first day.
	 * @param string          $to       The last day.
	 * @return array<int, list<array{day: string, position: float, clicks: int, impressions: int}>>
	 *
	 * @phpstan-param list<int> $keywords
	 */
	public function points_of( array $keywords, string $from, string $to ): array {
		$keywords = array_slice( array_values( array_filter( array_map( 'intval', $keywords ), static fn ( int $id ): bool => $id > 0 ) ), 0, self::MAX_KEYWORDS );

		if ( array() === $keywords || ! SeriesRows::is_day( $from ) || ! SeriesRows::is_day( $to ) ) {
			return array();
		}

		$marks = implode( ', ', array_fill( 0, count( $keywords ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The statement is fixed text with one placeholder per keyword id; the table is an identifier placeholder and every value a placeholder, given in the same order.
		$rows = $this->db->get_results( (string) $this->db->prepare( 'SELECT keyword_id, day_on, avg_position, clicks, impressions FROM %i WHERE keyword_id IN (' . $marks . ') AND day_on >= %s AND day_on <= %s ORDER BY keyword_id ASC, day_on ASC', $this->table, ...array_merge( $keywords, array( $from, $to ) ) ), ARRAY_A );
		$out  = array();

		if ( ! is_array( $rows ) ) {
			return $out;
		}

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['keyword_id'], $row['day_on'], $row['avg_position'], $row['clicks'], $row['impressions'] ) ) {
				continue;
			}

			$out[ (int) $row['keyword_id'] ][] = array(
				'day'         => (string) $row['day_on'],
				'position'    => (float) $row['avg_position'],
				'clicks'      => (int) $row['clicks'],
				'impressions' => (int) $row['impressions'],
			);
		}

		return $out;
	}

	/**
	 * The newest day a keyword has a row for.
	 *
	 * @param int $keyword The keyword id.
	 */
	public function newest_day( int $keyword ): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The statement is prepared in place: the table is an identifier placeholder and the keyword a placeholder.
		$day = $this->db->get_var( $this->db->prepare( 'SELECT MAX(day_on) FROM %i WHERE keyword_id = %d', $this->table, $keyword ) );

		return is_string( $day ) && SeriesRows::is_day( $day ) ? $day : null;
	}

	/**
	 * Deletes every row of a keyword.
	 *
	 * @param int $keyword The keyword id.
	 * @return bool Whether the statement ran.
	 */
	public function delete_keyword( int $keyword ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The statement is prepared in place: the table is an identifier placeholder and the keyword a placeholder.
		return false !== $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE keyword_id = %d', $this->table, $keyword ) );
	}

	/**
	 * Deletes the rows of every keyword that is not in the list (the keywords that left the watchlist by another way than the tracker heard of).
	 *
	 * @param array<int, int> $keep The keyword ids to keep (at most MAX_KEYWORDS; an empty list deletes every row).
	 * @return bool Whether the statement ran.
	 *
	 * @phpstan-param list<int> $keep
	 */
	public function delete_except( array $keep ): bool {
		$keep = array_slice( array_values( array_filter( array_map( 'intval', $keep ), static fn ( int $id ): bool => $id > 0 ) ), 0, self::MAX_KEYWORDS );

		if ( array() === $keep ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The statement is prepared in place: the table is an identifier placeholder.
			return false !== $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i', $this->table ) );
		}

		$marks = implode( ', ', array_fill( 0, count( $keep ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The statement is fixed text with one placeholder per keyword id; the table is an identifier placeholder and every value a placeholder.
		return false !== $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE keyword_id NOT IN (' . $marks . ')', $this->table, ...$keep ) );
	}

	/**
	 * Deletes the rows older than a day (the retention).
	 *
	 * @param string $day The first day that is kept.
	 * @return bool Whether the statement ran.
	 */
	public function prune_before( string $day ): bool {
		if ( ! SeriesRows::is_day( $day ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The statement is prepared in place: the table is an identifier placeholder and the day a placeholder.
		return false !== $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE day_on < %s', $this->table, $day ) );
	}

	/**
	 * The number of days stored for each keyword.
	 *
	 * @return array<int, int>
	 */
	public function day_counts(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The statement is prepared in place: the table is an identifier placeholder.
		$rows = $this->db->get_results( (string) $this->db->prepare( 'SELECT keyword_id, COUNT(*) AS days FROM %i GROUP BY keyword_id', $this->table ), ARRAY_A );
		$out  = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) && isset( $row['keyword_id'], $row['days'] ) ) {
				$out[ (int) $row['keyword_id'] ] = (int) $row['days'];
			}
		}

		return $out;
	}
}
