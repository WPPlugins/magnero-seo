<?php
/**
 * Bounded persistence of the 404 monitor: one row per path, in the 404 table of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\NotFound;

use InvalidArgumentException;
use MagneroSEO\Domain\Migration\Checkpoint;
use MagneroSEO\Domain\NotFound\LogFilter;
use MagneroSEO\Domain\NotFound\MonitorSettings;
use MagneroSEO\Domain\NotFound\Policy;
use MagneroSEO\Domain\Redirects\Rule;
use MagneroSEO\Domain\Redirects\Schedule;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaVersionStore;
use MagneroSEO\Infrastructure\WordPress\Redirects\Tables;
use wpdb;

/**
 * Bounded persistence of the 404 table: one row per canonical path. Internal and trusted: no capability check, no hook, no clock (callers pass an
 * exact UTC "Y-m-d H:i:s" text).
 *
 * - Gate: every operation reads the schema marker first and stops with status "schema" (and the marker word) unless it is current.
 * - Outcomes: ok, schema, invalid_input, not_found, corrupt, database (and "guard", of delete_while_setting() only). No exception, no SQL and no database text leave it; every statement is prepared.
 * - Rows: hash and canonical path (never the query), a counter that saturates at the largest unsigned BIGINT, first and last seen (UTC). The column
 *   referrer_host exists in the table and is never written.
 * - record(): a known path is one UPDATE. A new path needs the admission lock (Admission, taken once without waiting: "busy" when taken), then:
 *   re-check of the hash, an index-only capacity probe (at most max_rows entries, no COUNT), removal of the oldest rows by last_seen_at (a twentieth
 *   of the capacity) when the table is full, and an INSERT that falls back to the counter on a duplicate hash.
 * - Guarantee: while the lock works, admitting new paths cannot take the table above max_rows. Not covered: a crashed holder blocks new paths for at
 *   most Lock::TTL seconds, and after the capacity setting is lowered the table stays above it until later admissions and prune() trim it.
 * - prune(): the cleanup of the cron task, bounded by its row limit (expired rows first, then the oldest rows beyond the capacity).
 * - page(), count() and summary() read for the admin and the management tools: filters (LogFilter: a search text, a smallest counter, a window of the last
 *   time an address was seen) and three orders. The counter of a row is cumulative since its first time and the retention is by the last time seen, so the
 *   windows count addresses (rows), never requests; no daily number is derived from a cumulative one.
 *
 * @phpstan-type Entry array{id: int, uri_hash: string, uri: string, hits: string, first_seen_at: string, last_seen_at: string}
 * @phpstan-type Outcome array{status: string, marker?: string}
 */
final class Store {

	public const OK            = 'ok';
	public const SCHEMA        = 'schema';
	public const INVALID_INPUT = 'invalid_input';
	public const NOT_FOUND     = 'not_found';
	public const CORRUPT       = 'corrupt';
	public const DATABASE      = 'database';

	/**
	 * What delete_while_setting() answers when it deleted nothing because the settings option is no longer the row, with the bytes, that the caller proved: the log row is kept.
	 */
	public const GUARD = 'guard';

	/**
	 * What record() did with the path.
	 */
	public const ACTION_UPDATED  = 'updated';
	public const ACTION_INSERTED = 'inserted';
	public const ACTION_BUSY     = 'busy';

	/**
	 * The most rows one page of page() holds.
	 */
	public const MAX_PAGE = 100;

	/**
	 * The highest page number page() serves: with the largest page of 100 rows it reaches the largest capacity (10000 rows).
	 */
	public const MAX_PAGE_NUMBER = 100;

	/**
	 * The orders of page(): the last time a path was seen (newest first), the number of hits (most first) and the first time it was seen
	 * (newest first).
	 */
	public const ORDER_RECENT = 'recent';
	public const ORDER_HITS   = 'hits';
	public const ORDER_FIRST  = 'first';

	/**
	 * The largest value of an unsigned BIGINT, the ceiling of a hit counter.
	 */
	public const MAX_HITS = '18446744073709551615';

	/**
	 * The largest id this class accepts: PHP_INT_MAX, as text.
	 */
	private const MAX_ID = '9223372036854775807';

	/**
	 * The most rows one prune() statement removes.
	 */
	private const PRUNE_BATCH = 500;

	/**
	 * The length of a day in seconds, for the windows of the last time a path was seen (the class needs no WordPress constant).
	 */
	private const SECONDS_PER_DAY = 86400;

	/**
	 * The database object whose prefix names the table (the global $wpdb for the current site).
	 *
	 * @var wpdb
	 */
	private readonly object $db;

	/**
	 * Builds the store.
	 *
	 * @param wpdb               $db        Database object whose prefix names the table (Tables::names()).
	 * @param SchemaVersionStore $marker    The schema marker collaborator; a fixture passes one with another option name.
	 * @param Admission|null     $admission The admission lock of new paths; null admits without serializing (only a test, or a caller that
	 *                                      has its own guarantee, passes none).
	 */
	public function __construct( wpdb $db, private readonly SchemaVersionStore $marker, private readonly ?Admission $admission = null ) {
		$this->db = $db;
	}

	/**
	 * A store for the current site with the product's own marker and admission lock.
	 */
	public static function for_current_site(): self {
		global $wpdb;

		return new self( $wpdb, new SchemaVersionStore(), Admission::for_current_site() );
	}

	/**
	 * Counts one 404 of a path (see the class comment for the statements).
	 *
	 * @param mixed $hash     The hash of the path: lower case SHA-256 hex, the hash of the path.
	 * @param mixed $path     The canonical path, at most Policy::MAX_PATH_BYTES bytes.
	 * @param mixed $now      The current time: an exact UTC "Y-m-d H:i:s" text.
	 * @param mixed $max_rows The capacity: an int from MonitorSettings::MAX_ROWS_MIN to MAX_ROWS_MAX.
	 * @return array{status: string, marker?: string, action: string, evicted: int}
	 */
	public function record( mixed $hash, mixed $path, mixed $now, mixed $max_rows ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge(
				$table,
				array(
					'action'  => '',
					'evicted' => 0,
				)
			);
		}

		return $this->do_record( $table, $hash, $path, $now, $max_rows );
	}

	/**
	 * One page of rows, optionally filtered (a search text, a smallest counter, a window of the last time seen). The table is bounded by its capacity (at
	 * most 10000 rows) and a page is at most 100 rows, so the page number is a bounded offset, never an unbounded one.
	 *
	 * @param mixed          $page     The page number, an int from 1 to MAX_PAGE_NUMBER.
	 * @param mixed          $per_page How many rows at most, an int from 1 to 100.
	 * @param mixed          $order    One of the ORDER_ words.
	 * @param LogFilter|null $filter   The filters, null for none.
	 * @param mixed          $now      The current time: an exact UTC "Y-m-d H:i:s" text, needed by the window of the last time seen.
	 * @return array{status: string, marker?: string, items: list<array{id: int, entry: Entry|null}>}
	 */
	public function page( mixed $page = 1, mixed $per_page = 20, mixed $order = self::ORDER_RECENT, ?LogFilter $filter = null, mixed $now = null ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge( $table, array( 'items' => array() ) );
		}

		return $this->do_page( $table, $page, $per_page, $order, $filter, $now );
	}

	/**
	 * The number of rows, or of the rows a filter keeps. The table is bounded by its capacity (at most 10000 rows), so a plain count is cheap; it is for the
	 * admin screen, never for a front end request.
	 *
	 * @param LogFilter|null $filter The filters, null for none.
	 * @param mixed          $now    The current time: an exact UTC "Y-m-d H:i:s" text, needed by the window of the last time seen.
	 * @return array{status: string, marker?: string, count: int}
	 */
	public function count( ?LogFilter $filter = null, mixed $now = null ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge( $table, array( 'count' => 0 ) );
		}

		$clause = $this->clause( $filter, $now );

		if ( null === $clause ) {
			return array(
				'status' => self::INVALID_INPUT,
				'count'  => 0,
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The statement is built from fixed texts (the clause of the filters); the table is an identifier placeholder and every value, the search text, the counter and the time, a placeholder given in the same order.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT COUNT(*) AS total FROM %i' . $clause['sql'], ...array_merge( array( $table ), $clause['args'] ) ) );
		$text = null === $rows || 1 !== count( $rows ) ? null : self::unsigned( $rows[0]['total'] ?? null );

		return array(
			'status' => null === $text ? self::DATABASE : self::OK,
			'count'  => null === $text ? 0 : (int) $text,
		);
	}

	/**
	 * What the log holds and how fresh it is, counted: the rows, how many were last seen within one, seven and thirty days (addresses seen in the window,
	 * never requests in it: the counter of a row is cumulative since its first time and is not cut into days), how many are older than the retention (the
	 * rows the next cleanup removes) and the first and the last time anything was seen. One aggregate statement over a table of at most 10000 rows.
	 *
	 * @param mixed $now      The current time: an exact UTC "Y-m-d H:i:s" text.
	 * @param mixed $ttl_days The retention of the monitor in days: an int from MonitorSettings::TTL_DAYS_MIN to TTL_DAYS_MAX.
	 * @return array{status: string, marker?: string, counts: array<string, int|string|null>|null}
	 */
	public function summary( mixed $now, mixed $ttl_days ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge( $table, array( 'counts' => null ) );
		}

		if ( ! is_string( $now ) || ! Schedule::is_timestamp( $now ) || ! is_int( $ttl_days ) || $ttl_days < MonitorSettings::TTL_DAYS_MIN || $ttl_days > MonitorSettings::TTL_DAYS_MAX ) {
			return array(
				'status' => self::INVALID_INPUT,
				'counts' => null,
			);
		}

		$at = (int) strtotime( $now . ' UTC' );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the four times are placeholders.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT COUNT(*) AS total, SUM( last_seen_at >= %s ) AS seen_1, SUM( last_seen_at >= %s ) AS seen_7, SUM( last_seen_at >= %s ) AS seen_30, SUM( last_seen_at < %s ) AS expiring, MIN( first_seen_at ) AS oldest, MAX( last_seen_at ) AS newest FROM %i', gmdate( 'Y-m-d H:i:s', $at - self::SECONDS_PER_DAY ), gmdate( 'Y-m-d H:i:s', $at - 7 * self::SECONDS_PER_DAY ), gmdate( 'Y-m-d H:i:s', $at - 30 * self::SECONDS_PER_DAY ), gmdate( 'Y-m-d H:i:s', $at - $ttl_days * self::SECONDS_PER_DAY ), $table ) );

		if ( null === $rows || 1 !== count( $rows ) ) {
			return array(
				'status' => self::DATABASE,
				'counts' => null,
			);
		}

		$counts = array();
		$names  = array(
			'total'    => 'rows',
			'seen_1'   => 'seen_1_day',
			'seen_7'   => 'seen_7_days',
			'seen_30'  => 'seen_30_days',
			'expiring' => 'expiring',
		);

		// SUM() of an empty table is NULL: that is no row, not a missing answer.
		foreach ( $names as $column => $name ) {
			$value = $rows[0][ $column ] ?? null;
			$text  = null === $value && 'total' !== $column ? '0' : self::unsigned( $value );

			if ( null === $text ) {
				return array(
					'status' => self::DATABASE,
					'counts' => null,
				);
			}

			$counts[ $name ] = (int) $text;
		}

		foreach ( array(
			'oldest' => 'oldest_first_seen',
			'newest' => 'newest_last_seen',
		) as $column => $name ) {
			$value = $rows[0][ $column ] ?? null;

			if ( null !== $value && ( ! is_string( $value ) || ! Schedule::is_timestamp( $value ) ) ) {
				return array(
					'status' => self::DATABASE,
					'counts' => null,
				);
			}

			$counts[ $name ] = $value;
		}

		return array(
			'status' => self::OK,
			'counts' => $counts,
		);
	}

	/**
	 * Reads one row.
	 *
	 * @param mixed $id The id of the row: a positive whole number within PHP_INT_MAX, as an int or a canonical decimal text.
	 * @return array{status: string, marker?: string, entry: Entry|null}
	 */
	public function get( mixed $id ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge( $table, array( 'entry' => null ) );
		}

		$row_id = self::positive_id( $id );

		if ( null === $row_id ) {
			return array(
				'status' => self::INVALID_INPUT,
				'entry'  => null,
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the id a placeholder.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT id, uri_hash, uri, hits, first_seen_at, last_seen_at FROM %i WHERE id = %d LIMIT 1', $table, $row_id ) );

		if ( null === $rows ) {
			return array(
				'status' => self::DATABASE,
				'entry'  => null,
			);
		}

		if ( array() === $rows ) {
			return array(
				'status' => self::NOT_FOUND,
				'entry'  => null,
			);
		}

		$entry = 1 === count( $rows ) ? self::decode_row( $rows[0] ) : null;
		$valid = null !== $entry && $entry['id'] === $row_id;

		return array(
			'status' => $valid ? self::OK : self::CORRUPT,
			'entry'  => $valid ? $entry : null,
		);
	}

	/**
	 * Deletes one row.
	 *
	 * @param mixed $id The id of the row (see get()).
	 * @return Outcome
	 */
	public function delete( mixed $id ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return $table;
		}

		$row_id = self::positive_id( $id );

		if ( null === $row_id ) {
			return array( 'status' => self::INVALID_INPUT );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the id a placeholder.
		$done = $this->write( (string) $this->db->prepare( 'DELETE FROM %i WHERE id = %d', $table, $row_id ) );

		if ( false === $done ) {
			return array( 'status' => self::DATABASE );
		}

		return array( 'status' => 1 === $done ? self::OK : self::NOT_FOUND );
	}

	/**
	 * Deletes one row only while the option of the 404 settings still is the row, with the bytes, that the caller proved: for the row whose address was ignored, which may go only while the
	 * settings document that holds the ignored address is the stored one. The condition is part of the one statement that deletes (DELETE ... WHERE id = and EXISTS of the option row by its
	 * number, its name and its exact bytes), so nothing can change the settings between a check and the delete: a settings document that was replaced (the address unignored, a document of
	 * a newer version, a row deleted and created again, a row renamed to another spelling) after the caller read it keeps the log row. The option name is not a parameter, and it is compared on
	 * bytes as well as by the collation of the column (which ignores case); the row number and the bytes are checked here (a positive whole number, a non-empty text of at most
	 * SettingsStore::MAX_BYTES bytes).
	 *
	 * The answer is OK (the row is deleted), NOT_FOUND (the log row is not there), GUARD (the log row is there and the settings are no longer what was proven: nothing was deleted),
	 * INVALID_INPUT, SCHEMA or DATABASE. A statement that deleted nothing is told apart by reading the log row again; a read the database refused is DATABASE, never NOT_FOUND and never OK.
	 *
	 * @param mixed $id        The id of the log row (see get()).
	 * @param mixed $option_id The number of the row of the settings option: a positive whole number within PHP_INT_MAX, as an int or a canonical decimal text.
	 * @param mixed $raw       The exact stored text of that option row: a non-empty text of at most SettingsStore::MAX_BYTES bytes.
	 * @return Outcome
	 */
	public function delete_while_setting( mixed $id, mixed $option_id, mixed $raw ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return $table;
		}

		$row_id     = self::positive_id( $id );
		$setting_id = self::positive_id( $option_id );

		if ( null === $row_id || null === $setting_id || ! is_string( $raw ) || '' === $raw || strlen( $raw ) > SettingsStore::MAX_BYTES ) {
			return array( 'status' => self::INVALID_INPUT );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; both tables are identifier placeholders and the values placeholders. The name of the settings option is the constant of its store.
		$done = $this->write( (string) $this->db->prepare( 'DELETE FROM %i WHERE id = %d AND EXISTS ( SELECT 1 FROM %i WHERE option_id = %d AND option_name = %s AND option_name = CAST(%s AS BINARY) AND option_value = CAST(%s AS BINARY) )', $table, $row_id, $this->db->options, $setting_id, SettingsStore::OPTION, SettingsStore::OPTION, $raw ) );

		if ( false === $done ) {
			return array( 'status' => self::DATABASE );
		}

		if ( 1 === $done ) {
			return array( 'status' => self::OK );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the id a placeholder.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT id FROM %i WHERE id = %d LIMIT 1', $table, $row_id ) );

		if ( null === $rows ) {
			return array( 'status' => self::DATABASE );
		}

		return array( 'status' => array() === $rows ? self::NOT_FOUND : self::GUARD );
	}

	/**
	 * Removes every row (the "clear the log" of the admin). One statement; the table is bounded by its capacity.
	 *
	 * @return array{status: string, marker?: string, deleted: int}
	 */
	public function clear(): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge( $table, array( 'deleted' => 0 ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder.
		$done = $this->write( (string) $this->db->prepare( 'DELETE FROM %i', $table ) );

		return array(
			'status'  => false === $done ? self::DATABASE : self::OK,
			'deleted' => false === $done ? 0 : $done,
		);
	}

	/**
	 * One round of the cleanup: first the rows that were not seen since the cutoff (the oldest first), then, while the table holds more than
	 * the capacity, the oldest rows beyond it (by last_seen_at, never the whole table). The work of one call is bounded by $limit rows and
	 * by PRUNE_BATCH rows per statement; "more" says that the limit was reached and rows that qualify may be left for the next round.
	 *
	 * @param mixed $cutoff   An exact UTC "Y-m-d H:i:s" text: rows last seen before it are removed.
	 * @param mixed $max_rows The capacity: an int from MonitorSettings::MAX_ROWS_MIN to MAX_ROWS_MAX.
	 * @param mixed $limit    The most rows this call removes, an int from 1 to 10000.
	 * @return array{status: string, marker?: string, expired: int, over_capacity: int, more: bool}
	 */
	public function prune( mixed $cutoff, mixed $max_rows, mixed $limit ): array {
		$table  = $this->gate();
		$result = array(
			'status'        => self::OK,
			'expired'       => 0,
			'over_capacity' => 0,
			'more'          => false,
		);

		if ( is_array( $table ) ) {
			return array_merge( $result, $table );
		}

		if ( ! is_string( $cutoff ) || ! Schedule::is_timestamp( $cutoff ) || ! self::capacity_is_valid( $max_rows ) || ! is_int( $limit ) || $limit < 1 || $limit > 10000 ) {
			return array_replace( $result, array( 'status' => self::INVALID_INPUT ) );
		}

		$left = $limit;

		while ( $left > 0 ) {
			$batch = min( $left, self::PRUNE_BATCH );

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and every value a placeholder.
			$done = $this->write( (string) $this->db->prepare( 'DELETE FROM %i WHERE last_seen_at < %s ORDER BY last_seen_at ASC, id ASC LIMIT %d', $table, $cutoff, $batch ) );

			if ( false === $done || $done > $batch ) {
				return array_replace( $result, array( 'status' => self::DATABASE ) );
			}

			$result['expired'] += $done;
			$left              -= $done;

			if ( $done < $batch ) {
				break;
			}
		}

		$result['more'] = 0 === $left;

		// The limit is used up: the rest waits for the next round, and the table is not even counted.
		if ( $left < 1 ) {
			return $result;
		}

		$counted = $this->count();

		if ( self::OK !== $counted['status'] ) {
			return array_replace( $result, array( 'status' => self::DATABASE ) );
		}

		$excess = $counted['count'] - (int) $max_rows;

		while ( $excess > 0 && $left > 0 ) {
			$batch = min( $excess, $left, self::PRUNE_BATCH );

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the limit a placeholder.
			$done = $this->write( (string) $this->db->prepare( 'DELETE FROM %i ORDER BY last_seen_at ASC, id ASC LIMIT %d', $table, $batch ) );

			if ( false === $done || $done > $batch ) {
				return array_replace( $result, array( 'status' => self::DATABASE ) );
			}

			$result['over_capacity'] += $done;
			$left                    -= $done;
			$excess                  -= $done;

			if ( 0 === $done ) {
				break;
			}
		}

		$result['more'] = $result['more'] || $excess > 0;

		return $result;
	}

	// ---------------------------------------------------------------- the gate

	/**
	 * The table name when the marker is current, else the outcome that says why not (the product table is not looked at).
	 *
	 * @return string|Outcome
	 */
	private function gate(): string|array {
		$state = $this->marker->state();

		if ( Checkpoint::STATE_CURRENT !== $state ) {
			return array(
				'status' => self::SCHEMA,
				'marker' => $state,
			);
		}

		try {
			return Tables::names( $this->db )[ Tables::NOT_FOUND ];
		} catch ( InvalidArgumentException ) {
			return array( 'status' => self::DATABASE );
		}
	}

	// ---------------------------------------------------------------- the operations on the table

	/**
	 * The statements of one 404 (see the class comment).
	 *
	 * @param string $table    The table name.
	 * @param mixed  $hash     The hash of the path.
	 * @param mixed  $path     The canonical path.
	 * @param mixed  $now      The current time.
	 * @param mixed  $max_rows The capacity.
	 * @return array{status: string, action: string, evicted: int}
	 */
	private function do_record( string $table, mixed $hash, mixed $path, mixed $now, mixed $max_rows ): array {
		$refused = array(
			'status'  => self::INVALID_INPUT,
			'action'  => '',
			'evicted' => 0,
		);

		if ( ! is_string( $hash ) || ! is_string( $path ) || ! is_string( $now ) || ! Schedule::is_timestamp( $now ) || ! self::capacity_is_valid( $max_rows ) ) {
			return $refused;
		}

		if ( strlen( $path ) > Policy::MAX_PATH_BYTES || Rule::normalize_source( $path ) !== $path || ! hash_equals( Rule::hash_for( $path ), $hash ) ) {
			return $refused;
		}

		$failed = array(
			'status'  => self::DATABASE,
			'action'  => '',
			'evicted' => 0,
		);

		// 1. A path that is already there: one statement. The boolean is 0 at the ceiling, so "hits + 0" is all that is evaluated there.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and every value a placeholder.
		$done = $this->write( (string) $this->db->prepare( 'UPDATE %i SET hits = hits + ( hits < 18446744073709551615 ), last_seen_at = %s WHERE uri_hash = %s', $table, $now, $hash ) );

		if ( false === $done ) {
			return $failed;
		}

		if ( $done > 0 ) {
			return array(
				'status'  => self::OK,
				'action'  => self::ACTION_UPDATED,
				'evicted' => 0,
			);
		}

		// 2. A new path is admitted by one request at a time. A request that finds the turnstile taken does not wait and does not retry.
		if ( null !== $this->admission && ! $this->admission->enter() ) {
			return array(
				'status'  => self::OK,
				'action'  => self::ACTION_BUSY,
				'evicted' => 0,
			);
		}

		try {
			return $this->admit( $table, (string) $hash, (string) $path, $now, (int) $max_rows );
		} finally {
			$this->admission?->leave();
		}
	}

	/**
	 * The steps of one admission, run with the admission lock held: the check that the path is still new, the room check, the removal of the
	 * oldest rows when the table is at the limit, and the insert.
	 *
	 * @param string $table    The table name.
	 * @param string $hash     The hash of the path.
	 * @param string $path     The canonical path.
	 * @param string $now      The current time.
	 * @param int    $max_rows The capacity.
	 * @return array{status: string, action: string, evicted: int}
	 */
	private function admit( string $table, string $hash, string $path, string $now, int $max_rows ): array {
		$failed = array(
			'status'  => self::DATABASE,
			'action'  => '',
			'evicted' => 0,
		);

		// The path may be there already: a counter at its ceiling in the same second changes no row, and another request may have inserted it
		// before this one got the lock. A known path needs no room: it is counted and nothing is removed.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the hash a placeholder.
		$known = $this->read( (string) $this->db->prepare( 'SELECT id FROM %i WHERE uri_hash = %s LIMIT 1', $table, $hash ) );

		if ( null === $known ) {
			return $failed;
		}

		if ( array() !== $known ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and every value a placeholder.
			$counted = $this->write( (string) $this->db->prepare( 'UPDATE %i SET hits = hits + ( hits < 18446744073709551615 ), last_seen_at = %s WHERE uri_hash = %s', $table, $now, $hash ) );

			return array(
				'status'  => false === $counted ? self::DATABASE : self::OK,
				'action'  => false === $counted ? '' : self::ACTION_UPDATED,
				'evicted' => 0,
			);
		}

		// Is there room? One index-only read of at most max_rows entries: a row at the position of the capacity means full.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the offset a placeholder.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT last_seen_at FROM %i ORDER BY last_seen_at ASC LIMIT 1 OFFSET %d', $table, $max_rows - 1 ) );

		if ( null === $rows ) {
			return $failed;
		}

		$evicted = 0;

		if ( array() !== $rows ) {
			$batch = max( 1, intdiv( $max_rows, 20 ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the limit a placeholder.
			$removed = $this->write( (string) $this->db->prepare( 'DELETE FROM %i ORDER BY last_seen_at ASC, id ASC LIMIT %d', $table, $batch ) );

			if ( false === $removed || $removed > $batch ) {
				return $failed;
			}

			$evicted = $removed;
		}

		// The new row. A concurrent request that inserted the same path first turns this statement into a count of that row.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and every value a placeholder.
		$inserted = $this->write( (string) $this->db->prepare( 'INSERT INTO %i ( uri_hash, uri, hits, first_seen_at, last_seen_at, referrer_host ) VALUES ( %s, %s, 1, %s, %s, NULL ) ON DUPLICATE KEY UPDATE hits = hits + ( hits < 18446744073709551615 ), last_seen_at = %s', $table, $hash, $path, $now, $now, $now ) );

		if ( false === $inserted ) {
			return array_replace( $failed, array( 'evicted' => $evicted ) );
		}

		return array(
			'status'  => self::OK,
			'action'  => self::ACTION_INSERTED,
			'evicted' => $evicted,
		);
	}

	/**
	 * Reads one page.
	 *
	 * @param string         $table    The table name.
	 * @param mixed          $page     The page number.
	 * @param mixed          $per_page The page size.
	 * @param mixed          $order    The order word.
	 * @param LogFilter|null $filter   The filters, null for none.
	 * @param mixed          $now      The current time.
	 * @return array{status: string, items: list<array{id: int, entry: Entry|null}>}
	 */
	private function do_page( string $table, mixed $page, mixed $per_page, mixed $order, ?LogFilter $filter, mixed $now ): array {
		$empty = array(
			'status' => self::INVALID_INPUT,
			'items'  => array(),
		);

		if ( ! is_int( $page ) || $page < 1 || $page > self::MAX_PAGE_NUMBER || ! is_int( $per_page ) || $per_page < 1 || $per_page > self::MAX_PAGE || ! in_array( $order, array( self::ORDER_RECENT, self::ORDER_HITS, self::ORDER_FIRST ), true ) ) {
			return $empty;
		}

		$clause = $this->clause( $filter, $now );

		if ( null === $clause ) {
			return $empty;
		}

		// A fixed text chosen by the closed list of orders, never built from input.
		$sorted = match ( $order ) {
			self::ORDER_HITS => 'hits DESC, last_seen_at DESC, id DESC',
			self::ORDER_FIRST => 'first_seen_at DESC, id DESC',
			default => 'last_seen_at DESC, id DESC',
		};

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The statement is built from fixed texts (the clause of the filters and the order); the table is an identifier placeholder and every value, the search text, the counter, the time, the limit and the offset, a placeholder given in the same order.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT id, uri_hash, uri, hits, first_seen_at, last_seen_at FROM %i' . $clause['sql'] . ' ORDER BY ' . $sorted . ' LIMIT %d OFFSET %d', ...array_merge( array( $table ), $clause['args'], array( $per_page, ( $page - 1 ) * $per_page ) ) ) );

		if ( null === $rows || count( $rows ) > $per_page ) {
			return array_replace( $empty, array( 'status' => self::DATABASE ) );
		}

		$items = array();
		$seen  = array();

		foreach ( $rows as $row ) {
			$id = self::positive_id( $row['id'] ?? null );

			// Ids are unique; a repeated or invalid one means the answer cannot be trusted.
			if ( null === $id || isset( $seen[ $id ] ) ) {
				return array_replace( $empty, array( 'status' => self::CORRUPT ) );
			}

			$seen[ $id ] = true;
			$entry       = self::decode_row( $row );
			$items[]     = array(
				'id'    => $id,
				'entry' => null !== $entry && $entry['id'] === $id ? $entry : null,
			);
		}

		return array(
			'status' => self::OK,
			'items'  => $items,
		);
	}

	/**
	 * The WHERE clause of the filters and its values, in the order of the placeholders. A fixed text for each filter that is set; the values (the search text
	 * as a LIKE pattern with its wildcards escaped, the smallest counter, the earliest time seen) are always placeholders. Null when the window of the last
	 * time seen is asked for without a valid current time.
	 *
	 * @param LogFilter|null $filter The filters, null for none.
	 * @param mixed          $now    The current time: an exact UTC "Y-m-d H:i:s" text.
	 * @return array{sql: string, args: list<int|string>}|null
	 */
	private function clause( ?LogFilter $filter, mixed $now ): ?array {
		$parts = array();
		$args  = array();

		if ( null !== $filter ) {
			if ( '' !== $filter->search ) {
				$parts[] = 'uri LIKE %s';
				$args[]  = '%' . $this->db->esc_like( $filter->search ) . '%';
			}

			if ( null !== $filter->min_hits ) {
				$parts[] = 'hits >= %d';
				$args[]  = $filter->min_hits;
			}

			if ( null !== $filter->seen_within_days ) {
				if ( ! is_string( $now ) || ! Schedule::is_timestamp( $now ) ) {
					return null;
				}

				$parts[] = 'last_seen_at >= %s';
				$args[]  = gmdate( 'Y-m-d H:i:s', (int) strtotime( $now . ' UTC' ) - $filter->seen_within_days * self::SECONDS_PER_DAY );
			}
		}

		return array(
			'sql'  => array() === $parts ? '' : ' WHERE ' . implode( ' AND ', $parts ),
			'args' => $args,
		);
	}

	// ---------------------------------------------------------------- reading rows

	/**
	 * A stored row as a typed value, or null when any part of it is not valid: the id, the counter, the path (it has to be canonical and no
	 * longer than the recorder keeps) and its hash (it has to be the hash of the path), and both times.
	 *
	 * @param array<string, mixed> $row A row of the table with the six columns.
	 * @return Entry|null
	 */
	private static function decode_row( array $row ): ?array {
		$id   = self::positive_id( $row['id'] ?? null );
		$hits = self::unsigned( $row['hits'] ?? null );
		$uri  = $row['uri'] ?? null;
		$hash = $row['uri_hash'] ?? null;
		$from = $row['first_seen_at'] ?? null;
		$last = $row['last_seen_at'] ?? null;

		if ( null === $id || null === $hits || ! is_string( $uri ) || ! is_string( $hash ) || ! is_string( $from ) || ! is_string( $last ) ) {
			return null;
		}

		if ( strlen( $uri ) > Policy::MAX_PATH_BYTES || Rule::normalize_source( $uri ) !== $uri || ! hash_equals( Rule::hash_for( $uri ), $hash ) ) {
			return null;
		}

		if ( ! Schedule::is_timestamp( $from ) || ! Schedule::is_timestamp( $last ) ) {
			return null;
		}

		return array(
			'id'            => $id,
			'uri_hash'      => $hash,
			'uri'           => $uri,
			'hits'          => $hits,
			'first_seen_at' => $from,
			'last_seen_at'  => $last,
		);
	}

	/**
	 * Whether a capacity is a whole number in the range of the settings.
	 *
	 * @param mixed $max_rows The capacity.
	 */
	private static function capacity_is_valid( mixed $max_rows ): bool {
		return is_int( $max_rows ) && $max_rows >= MonitorSettings::MAX_ROWS_MIN && $max_rows <= MonitorSettings::MAX_ROWS_MAX;
	}

	/**
	 * A positive whole number within PHP_INT_MAX: an int, or a canonical decimal text (digits only, no sign, no space, no leading zero).
	 * Nothing else is converted.
	 *
	 * @param mixed $value Anything.
	 */
	private static function positive_id( mixed $value ): ?int {
		$text = self::unsigned( $value );

		if ( null === $text || '0' === $text || strlen( $text ) > 19 || ( 19 === strlen( $text ) && strcmp( $text, self::MAX_ID ) > 0 ) ) {
			return null;
		}

		return (int) $text;
	}

	/**
	 * An unsigned BIGINT as canonical decimal text: an int that is not negative, or digits only, no sign, no space, no leading zero, not
	 * above the largest unsigned BIGINT. PHP has no integer for the top half of that range, so the text is kept.
	 *
	 * @param mixed $value Anything.
	 */
	private static function unsigned( mixed $value ): ?string {
		if ( is_int( $value ) ) {
			return $value >= 0 ? (string) $value : null;
		}

		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 20 || strspn( $value, '0123456789' ) !== strlen( $value ) ) {
			return null;
		}

		if ( strlen( $value ) > 1 && '0' === $value[0] ) {
			return null;
		}

		return 20 === strlen( $value ) && strcmp( $value, self::MAX_HITS ) > 0 ? null : $value;
	}

	// ---------------------------------------------------------------- the database

	/**
	 * Runs a prepared SELECT and gives its rows, or null when the database refused it or did not answer with rows. The error text is never
	 * read out of the object and nothing is printed.
	 *
	 * @param string $sql A prepared statement.
	 * @return array<int, array<string, mixed>>|null
	 */
	private function read( string $sql ): ?array {
		$previous = $this->db->suppress_errors( true );

		// ARRAY_A is the output type WordPress defines as this text; it is spelled out so that the class needs no WordPress constant.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A direct, prepared read of the product's own table; a cached answer would defeat the point of the counters and the cleanup.
		$rows   = $this->db->get_results( $sql, 'ARRAY_A' );
		$failed = '' !== $this->db->last_error || ! is_array( $rows );

		$this->db->suppress_errors( $previous );

		if ( $failed || ! is_array( $rows ) ) {
			return null;
		}

		return array_values( $rows );
	}

	/**
	 * Runs a prepared INSERT, UPDATE or DELETE and gives the number of rows it changed, or false when the database refused it.
	 *
	 * @param string $sql A prepared statement.
	 */
	private function write( string $sql ): int|false {
		$previous = $this->db->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A direct, prepared write of the product's own table (the counters and the cleanup need exact statements).
		$result = $this->db->query( $sql );
		$failed = false === $result || '' !== $this->db->last_error;

		$this->db->suppress_errors( $previous );

		return $failed ? false : (int) $result;
	}
}
