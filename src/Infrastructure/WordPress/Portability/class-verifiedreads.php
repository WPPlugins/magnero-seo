<?php
/**
 * Reads of the product's own rows that tell "there is nothing" apart from "the database could not be asked", with the proof of the answer (see Proof).
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Analysis\Document;

/**
 * The shared row readers of the product (Rows) turn a failed query into an empty answer: a list with no row, a null value. For a decision about a write that may
 * have happened that is not good enough, because "the database was not reachable for a moment" would read as "the row is gone" and the journal of the engine would
 * lose the identity of a write it had made. These readers ask the same questions and answer null (or "unknown") unless the answer is PROVEN to be this
 * statement's own (Proof: a one-row constant table joined with the table asked about, a token that only this call knows, a reset of the connection before the
 * statement), and then they check the shape of every row they got:
 *
 *  - "there is nothing" is the proven answer of a statement that ran and matched no row (one row, with the token and NULL in the key column);
 *  - a row is kept only when it is exactly what was asked for: the meta ID is a number, the object is the object asked for, the key is the exact key (byte for byte),
 *    and the value is a text (an SQL NULL value, a value over the bound and a row of any other shape make the whole answer unknown: they are never turned into an
 *    empty text and never skipped);
 *  - the values are bounded BEFORE they travel: a value over Capacity-sized own-document bound is replaced by NULL inside the statement and flagged, so a huge value
 *    never reaches PHP; the number of rows is bounded too (three: enough to see that there is more than one, never more than that is transferred).
 *
 * Nothing here writes.
 */
final class VerifiedReads {

	public const PRESENT = 'present';
	public const ABSENT  = 'absent';
	public const UNKNOWN = 'unknown';

	/**
	 * The most bytes of one document of the product that is read (the largest document of the product is 256 KiB, Document::MAX_BYTES), and of one option.
	 */
	private const ROW_BYTES    = Document::MAX_BYTES;
	private const OPTION_BYTES = 1048576;

	/**
	 * The rows of one object whose key is, byte for byte, this key (ascending by meta ID), at most three of them (more than one is already the answer "duplicate"),
	 * or null when the answer is not proven or a row is not exactly what was asked for.
	 *
	 * @param string $type      Object type: post or term.
	 * @param int    $object_id Post or term ID.
	 * @param string $key       Exact meta key.
	 * @param int    $max_bytes The most bytes of one value that may travel (1 up to the bound of the own documents, which is also the default): a longer value makes the whole answer unknown, as before.
	 * @return list<array{meta_id: int, object_id: int, meta_key: string, meta_value: string}>|null
	 */
	public static function meta_rows_of_object( string $type, int $object_id, string $key, int $max_bytes = self::ROW_BYTES ): ?array {
		global $wpdb;

		[$table, $column] = self::meta_table( $type );

		$bound = max( 1, min( self::ROW_BYTES, $max_bytes ) );

		$token = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The rows of one key of one object, exactly: the connection is reset first, the statement carries a token and always answers with at least one row (the left join of a constant row), and the value is replaced by NULL inside the statement when it is over the bound, so that an empty or foreign answer is never read as "there is nothing" and a huge value never travels.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT %s AS proof, m.meta_id AS meta_id, m.%i AS object_id, m.meta_key AS meta_key, CASE WHEN m.meta_id IS NULL THEN NULL WHEN m.meta_value IS NULL THEN 'n' WHEN LENGTH( m.meta_value ) > %d THEN 'b' ELSE 't' END AS vstate, IF( m.meta_value IS NOT NULL AND LENGTH( m.meta_value ) > %d, NULL, m.meta_value ) AS meta_value FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS m ON m.%i = %d AND m.meta_key = %s AND m.meta_key = CAST( %s AS BINARY ) ORDER BY m.meta_id ASC LIMIT 3", $token, $column, $bound, $bound, $table, $column, $object_id, $key, $key ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		if ( null === $proven ) {
			return null;
		}

		if ( Proof::is_miss( $proven[0], 'meta_id' ) ) {
			return 1 === count( $proven ) ? array() : null;
		}

		$clean = array();

		foreach ( $proven as $row ) {
			if ( ! Proof::is_id( $row['meta_id'] ?? null ) || (int) $row['meta_id'] < 1 || ! Proof::is_id( $row['object_id'] ?? null ) || (int) $row['object_id'] !== $object_id || ( $row['meta_key'] ?? null ) !== $key || 't' !== ( $row['vstate'] ?? null ) || ! is_string( $row['meta_value'] ?? null ) ) {
				return null;
			}

			$clean[] = array(
				'meta_id'    => (int) $row['meta_id'],
				'object_id'  => $object_id,
				'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The name of a column of the proven ANSWER row, not an argument of a meta query: the read above takes ONE object ID and ONE exact key (both compared in the statement, byte for byte for the key), ordered by meta ID with LIMIT 3.
				'meta_value' => $row['meta_value'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The same answer row: its value cell, bounded inside the statement by ROW_BYTES; no meta_value condition is sent to the database.
			);
		}

		return $clean;
	}

	/**
	 * Whether the row with exactly this meta ID, object and key exists, by a count that carries the proof: a number with the token of this call is the only thing
	 * that answers PRESENT or ABSENT.
	 *
	 * @param string $type      Object type: post or term.
	 * @param string $key       Exact meta key.
	 * @param int    $meta_id   Meta ID of the row.
	 * @param int    $object_id Post or term ID the row must belong to.
	 * @return string PRESENT, ABSENT (a proven count of none) or UNKNOWN (the answer is not proven).
	 */
	public static function meta_row_state( string $type, string $key, int $meta_id, int $object_id ): string {
		global $wpdb;

		[$table, $column] = self::meta_table( $type );

		$token = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A count of one row by its ID, its object and its exact key, with the token of this call: one row that is always there when the statement ran, so that "none" is a proven answer and a missing or foreign answer is told apart from it.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, COUNT( m.meta_id ) AS n FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS m ON m.meta_id = %d AND m.%i = %d AND m.meta_key = %s AND m.meta_key = CAST( %s AS BINARY )', $token, $table, $meta_id, $column, $object_id, $key, $key ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		if ( null === $proven || 1 !== count( $proven ) || ! Proof::is_id( $proven[0]['n'] ?? null ) ) {
			return self::UNKNOWN;
		}

		return match ( (int) $proven[0]['n'] ) {
			0 => self::ABSENT,
			1 => self::PRESENT,
			default => self::UNKNOWN,
		};
	}

	/**
	 * The stored text of an option and whether the answer is proven.
	 *
	 * @param string $name Option name.
	 * @return array{ok: bool, value: string|null} "ok" false when the answer is not proven, or the row is over the bound, or is not exactly the option asked for (the value is null then and means nothing); else the exact text, null when the database proved that there is no row.
	 */
	public static function option( string $name ): array {
		global $wpdb;

		$unknown = array(
			'ok'    => false,
			'value' => null,
		);
		$token   = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the exact stored text that compare-and-swap writes are conditioned on: one statement for the length and the value (the value is replaced by NULL inside it when it is over the bound), with the token of this call and the left join of a constant row, so that "there is no row" is a proven answer.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, o.option_name AS option_name, LENGTH( o.option_value ) AS bytes, IF( LENGTH( o.option_value ) > %d, NULL, o.option_value ) AS option_text FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS o ON o.option_name = %s AND o.option_name = CAST( %s AS BINARY ) LIMIT 1', $token, self::OPTION_BYTES, $wpdb->options, $name, $name ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		if ( null === $proven || 1 !== count( $proven ) ) {
			return $unknown;
		}

		if ( Proof::is_miss( $proven[0], 'option_name' ) ) {
			return array(
				'ok'    => true,
				'value' => null,
			);
		}

		if ( ( $proven[0]['option_name'] ?? null ) !== $name || ! Proof::is_id( $proven[0]['bytes'] ?? null ) || (int) $proven[0]['bytes'] > self::OPTION_BYTES || ! is_string( $proven[0]['option_text'] ?? null ) ) {
			return $unknown;
		}

		return array(
			'ok'    => true,
			'value' => $proven[0]['option_text'],
		);
	}

	/**
	 * The meta table and its object id column for an object type.
	 *
	 * @param string $type Object type: post or term.
	 * @return array{0: string, 1: string} The meta table and its object id column.
	 */
	private static function meta_table( string $type ): array {
		global $wpdb;

		return 'term' === $type ? array( $wpdb->termmeta, 'term_id' ) : array( $wpdb->postmeta, 'post_id' );
	}
}
