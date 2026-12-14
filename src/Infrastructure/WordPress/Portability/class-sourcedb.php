<?php
/**
 * The bounded, read-only database access of the source readers.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Capacity;

/**
 * Everything the readers of another SEO plugin's data may ask the database, and nothing else:
 *
 *  - every statement is a SELECT (or a SHOW of the structure of one table), prepared, with every table and column name an identifier placeholder taken from
 *    a FIXED list in the source code (the table name of a source is its prefix and a literal; no table, column, option or meta key is ever taken from input);
 *  - nothing of the source is loaded, called, hooked or booted: no vendor class, model, function, filter or cron is touched; a stored value is only ever
 *    unserialized without objects (SafeData);
 *  - the meta keys that come back are compared on bytes again in PHP (the database compares with a case-insensitive collation), so a look-alike key is
 *    never taken for the key of a source.
 *
 * THE BOUNDS ARE MADE BEFORE ANYTHING TRAVELS. A value is never fetched whole and judged in PHP: every statement that selects a stored value (a meta value, the
 * cell of a table row, an option) asks the database for the length in the same statement and sends NULL instead of a value that is over the bound
 * (Capacity::SOURCE_META_BYTES, SOURCE_CELL_BYTES, or the limit of an option), together with a flag that says it was over. There is no second statement for the
 * same value, so a value that grew between a size check and a read cannot slip through.
 *
 * AND NOTHING IS "ABSENT" BY ACCIDENT. A source read has five different answers and every method keeps them apart, so that no caller can take one for another
 * (a skipped object, a mirror that is read instead of a table row, or an import plan that is made on half of the facts):
 *
 *  - the genuine absence of a row, a key, a table or an option (the database answered and there is none): the object, the key or the state is simply not in the
 *    result (an option says OPTION_ABSENT, a table says "absent");
 *  - an SQL NULL value (the row exists and the value is NULL): the key is in the result with a null value;
 *  - a value over the bound: the object has the pseudo key "~big" with the names of the keys (or columns) that were over; the value is not in the result;
 *  - a read that went past the rows it is allowed (a page where one object holds more rows of the fixed keys than any healthy object can): every object of the
 *    page is read again on its own, and an object that still holds more rows than the bound has the pseudo key "~overflow" and nothing else of it;
 *  - a statement the database failed (a lost connection, a missing privilege, a lock timeout): EVERY object that was asked for has the pseudo key "~err" and
 *    nothing else (a table says "error", an option says OPTION_ERROR, an ID page is null). The error of the connection of THIS statement is read right after
 *    it, and a failure is never read as an empty answer.
 *
 * The consumers turn the pseudo keys into the losses of the object (FactBuilder, Converters::source_losses): an object with any of them is refused as a whole and
 * counted, and an object of a table that could not be read has no mirror fallback and no plan.
 *
 * AND NO ANSWER IS TRUSTED BECAUSE IT IS EMPTY. An authoritative read here is never "the error text is empty and no rows came back": that is also what a statement
 * that never ran looks like (a filter on "query" that swallows it, a layer that answers for the database), and wpdb then hands back the rows of the statement before
 * it. Every such statement is a LEFT JOIN of a one-row constant table with the table asked about, selects a token that only this call knows as "proof", and is run
 * after a reset of the connection (Proof). An answer counts only when every row carries the token; "nothing matches" is then one row with NULL in the key column, a
 * proven absence, and anything else is "unknown" (null, "~err", TABLE_ERROR, OPTION_ERROR). The shape of every row is checked too: a numeric ID that is one that was
 * asked for (and, for a page, one that follows the cursor in strictly ascending order), a key that is the exact key, a state word of the statement's own. A row
 * that is not of that shape makes the whole answer unknown; it is never skipped and never cast. The structure of the database (does this table exist, which columns
 * does it have) is asked of information_schema in the same way, never of SHOW. The hints any_meta() and any_row() are the only reads that are not proven: they feed a
 * screen's "what does this site have" and are never used as a fact of a plan.
 */
final class SourceDb {

	public const OPTION_ABSENT = 'absent';
	public const OPTION_LARGE  = 'large';
	public const OPTION_OK     = 'ok';
	public const OPTION_ERROR  = 'error';

	public const TABLE_PRESENT = 'present';
	public const TABLE_ABSENT  = 'absent';
	public const TABLE_ERROR   = 'error';

	/**
	 * The statuses of the posts that are read: everything a person can have written an SEO field for except trash and auto drafts.
	 */
	private const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * The ID of the posts of the supported types after a cursor, ascending, at most one page.
	 *
	 * @param int                $after The ID the page continues after.
	 * @param int                $limit How many at most (1 to Capacity::READ_PAGE).
	 * @param array<int, string> $types The supported post types.
	 * @return list<int>|null The IDs, strictly ascending and after the cursor (an empty list is a PROVEN end: the statement ran and matched nothing), null when the answer is not proven or a row is not what was asked for.
	 *
	 * @phpstan-param list<string> $types
	 */
	public function post_ids( int $after, int $limit, array $types ): ?array {
		global $wpdb;

		if ( array() === $types ) {
			return array();
		}

		$limit  = max( 1, min( Capacity::READ_PAGE, $limit ) );
		$types  = array_values( $types );
		$marks  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$status = implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) );
		$token  = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A keyset page of post IDs by the primary key, with the token of this call and the left join of a constant row (a proven end is one row with NULL): the placeholders of the two lists are built from counts and every value is a placeholder; WP_Query cannot page by ID without a count, and nothing is hydrated.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, p.ID AS id FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS p ON p.ID > %d AND p.post_type IN (' . $marks . ') AND p.post_status IN (' . $status . ') ORDER BY p.ID ASC LIMIT %d', ...array_merge( array( $token, $wpdb->posts, $after ), $types, self::STATUSES, array( $limit ) ) ), ARRAY_A );

		return self::ids( $rows, $token, $after );
	}

	/**
	 * The term_id of the terms of one taxonomy after a cursor, ascending, at most one page.
	 *
	 * @param string $taxonomy The taxonomy.
	 * @param int    $after    The term ID the page continues after.
	 * @param int    $limit    How many at most (1 to Capacity::READ_PAGE).
	 * @return list<int>|null The IDs (an empty list is a proven end), null when the answer is not proven or a row is not what was asked for.
	 */
	public function term_ids( string $taxonomy, int $after, int $limit ): ?array {
		global $wpdb;

		$limit = max( 1, min( Capacity::READ_PAGE, $limit ) );
		$token = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A keyset page of term IDs of one taxonomy by the primary key of the table that holds the taxonomy of a term, with the token of this call and the left join of a constant row; get_terms() cannot page by ID without a count and hydrates every term.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, t.term_id AS id FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS t ON t.taxonomy = %s AND t.term_id > %d ORDER BY t.term_id ASC LIMIT %d', $token, $wpdb->term_taxonomy, $taxonomy, $after, $limit ), ARRAY_A );

		return self::ids( $rows, $token, $after );
	}

	/**
	 * The values of fixed meta keys of up to one page of objects: object ID => key => the stored values of that key in row order (null for an SQL NULL). Only keys
	 * that equal a key of the list byte for byte come back. An object that has no row of any of the keys, and no problem, is not in the result.
	 *
	 * Per object the result may also hold the pseudo keys described in the class comment: "~big" (the keys whose value was over Capacity::SOURCE_META_BYTES; no
	 * value is in the result for them), "~overflow" (more rows of the keys than any healthy object holds) and "~err" (the database failed: every requested ID has
	 * it and nothing else).
	 *
	 * The statement: one SELECT of the object ID, the key, the value (replaced by NULL inside the statement when its length is over the bound) and the flag that says
	 * it was over, for the IDs and the keys, ordered by meta ID, with a limit of one more row than a page may hold. When that extra row comes back the page is
	 * incomplete, and every ID is read again on its own with its own limit.
	 *
	 * @param string             $type Object type: post or term.
	 * @param array<int, int>    $ids  The object IDs (at most one page).
	 * @param array<int, string> $keys The exact meta keys.
	 * @return array<int, array<string, list<string|null>>>
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-param list<string> $keys
	 */
	public function meta( string $type, array $ids, array $keys ): array {
		global $wpdb;

		$ids = array_slice( array_values( array_unique( array_map( 'intval', $ids ) ) ), 0, Capacity::READ_PAGE );

		if ( array() === $ids || array() === $keys ) {
			return array();
		}

		$table  = 'term' === $type ? $wpdb->termmeta : $wpdb->postmeta;
		$column = 'term' === $type ? 'term_id' : 'post_id';
		$cap    = max( 200, count( $ids ) * count( $keys ) * 3 );
		$read   = $this->meta_rows( $table, $column, $ids, $keys, $cap + 1 );

		if ( null === $read ) {
			return self::all_failed( $ids );
		}

		$out = array();

		if ( count( $read ) <= $cap ) {
			self::fold_meta( $out, $read );

			return $out;
		}

		// The page is not complete (the rows of one object used up the limit): every object is read again on its own, with the limit of one healthy object.
		$each = count( $keys ) * 3;

		foreach ( $ids as $id ) {
			$one = $this->meta_rows( $table, $column, array( $id ), $keys, $each + 1 );

			if ( null === $one ) {
				$out[ $id ] = array( '~err' => array( '1' ) );

				continue;
			}

			if ( count( $one ) > $each ) {
				$out[ $id ] = array( '~overflow' => array( '1' ) );

				continue;
			}

			self::fold_meta( $out, $one );
		}

		return $out;
	}

	/**
	 * Whether any row of one of the fixed meta keys exists (a cheap look, one row at most). It only feeds the "what does this site have" hint of a screen: a database
	 * that could not be asked says false there, and no import is ever planned from it.
	 *
	 * @param string             $type Object type: post or term.
	 * @param array<int, string> $keys The exact meta keys.
	 *
	 * @phpstan-param list<string> $keys
	 */
	public function any_meta( string $type, array $keys ): bool {
		global $wpdb;

		if ( array() === $keys ) {
			return false;
		}

		$table  = 'term' === $type ? $wpdb->termmeta : $wpdb->postmeta;
		$key_in = implode( ',', array_fill( 0, count( $keys ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Asks whether any row of a fixed list of meta keys exists; one row at most.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE meta_key IN (' . $key_in . ') LIMIT 1', ...array_merge( array( $table ), $keys ) ) );

		return null !== $found;
	}

	/**
	 * How many posts hold a non-empty value of one of the fixed meta keys of a source and hold no row of the product's own document key (a hint for the "found SEO data" notice, like
	 * any_meta(): never a fact of a plan). The count stops at the cap, so the statement reads at most that many distinct posts; a database that could not be asked says 0.
	 *
	 * @param array<int, string> $keys    The exact meta keys of the source.
	 * @param string             $own_key The exact meta key of the product's own per post document.
	 * @param int                $cap     The most posts counted, at least 1.
	 *
	 * @phpstan-param list<string> $keys
	 */
	public function count_posts_without( array $keys, string $own_key, int $cap ): int {
		global $wpdb;

		if ( array() === $keys || $cap < 1 ) {
			return 0;
		}

		$key_in = implode( ',', array_fill( 0, count( $keys ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Counts, up to a cap, the posts that hold a value of a fixed list of meta keys and none of the product's own key; the table and the keys are fixed.
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ( SELECT s.post_id FROM %i AS s WHERE s.meta_key IN (' . $key_in . ") AND s.meta_value <> '' AND NOT EXISTS ( SELECT 1 FROM %i AS o WHERE o.post_id = s.post_id AND o.meta_key = %s ) GROUP BY s.post_id LIMIT %d ) AS found", ...array_merge( array( $wpdb->postmeta ), $keys, array( $wpdb->postmeta, $own_key, $cap ) ) ) );

		return is_numeric( $count ) ? max( 0, (int) $count ) : 0;
	}

	/**
	 * Whether a table of the source has at least one row (a hint, like any_meta()).
	 *
	 * @param string $suffix The literal part of the table name.
	 */
	public function any_row( string $suffix ): bool {
		global $wpdb;

		if ( ! $this->table_exists( $suffix ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Asks whether one fixed table of the source has a row; one row at most.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $wpdb->prefix . $suffix ) );

		return null !== $found;
	}

	/**
	 * Whether a table of the site exists, by its exact name (a hint: a database that could not be asked says false; the reads that matter use table_state()).
	 *
	 * @param string $suffix The literal part of the table name, for example "aioseo_posts".
	 */
	public function table_exists( string $suffix ): bool {
		return self::TABLE_PRESENT === $this->table_state( $suffix );
	}

	/**
	 * Whether a table of the site exists, by its exact name (the table prefix of the current site and a literal of the source), asked of the structure tables of the
	 * database with the proof of the answer, so that a failure or a swallowed statement is kept apart from "there is no such table".
	 *
	 * @param string $suffix The literal part of the table name, for example "aioseo_posts".
	 * @return string TABLE_PRESENT, TABLE_ABSENT (a proven answer: the statement ran and no table has that exact name) or TABLE_ERROR (the answer is not proven).
	 */
	public function table_state( string $suffix ): string {
		global $wpdb;

		$name  = $wpdb->prefix . $suffix;
		$token = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Asks the structure tables of the database whether one fixed table exists, by its exact (binary) name, with the token of this call and the left join of a constant row; there is no API for it.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, t.TABLE_NAME AS object_name FROM ( SELECT 1 AS one ) AS d LEFT JOIN information_schema.TABLES AS t ON t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = CAST( %s AS BINARY ) LIMIT 1', $token, $name ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		if ( null === $proven || 1 !== count( $proven ) ) {
			return self::TABLE_ERROR;
		}

		if ( Proof::is_miss( $proven[0], 'object_name' ) ) {
			return self::TABLE_ABSENT;
		}

		return ( $proven[0]['object_name'] ?? null ) === $name ? self::TABLE_PRESENT : self::TABLE_ERROR;
	}

	/**
	 * The columns of a table of the source that are in the fixed list (the table of an older release has fewer columns than the one of a newer release), asked of
	 * the structure tables of the database with the proof of the answer.
	 *
	 * @param string             $suffix  The literal part of the table name.
	 * @param array<int, string> $allowed The fixed list of columns that may be read.
	 * @return list<string>|null The columns, null when the answer is not proven (an empty list is a table that has none of the columns, never a failure; a table that has no column at all is not a table, so it is null too).
	 *
	 * @phpstan-param list<string> $allowed
	 */
	public function columns( string $suffix, array $allowed ): ?array {
		global $wpdb;

		$name  = $wpdb->prefix . $suffix;
		$token = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Asks the structure tables of the database which columns one fixed table has, with the token of this call and the left join of a constant row, in the order of the table; there is no API for it.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, c.COLUMN_NAME AS object_name FROM ( SELECT 1 AS one ) AS d LEFT JOIN information_schema.COLUMNS AS c ON c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = CAST( %s AS BINARY ) ORDER BY c.ORDINAL_POSITION ASC LIMIT 400', $token, $name ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		if ( null === $proven || Proof::is_miss( $proven[0], 'object_name' ) ) {
			return null;
		}

		$have = array();

		foreach ( $proven as $row ) {
			if ( ! is_string( $row['object_name'] ?? null ) ) {
				return null;
			}

			if ( in_array( $row['object_name'], $allowed, true ) ) {
				$have[] = $row['object_name'];
			}
		}

		return $have;
	}

	/**
	 * The rows of a table of the source with a given key column in a list of IDs (at most one page), keyed by that ID: the cells of the first row (lowest key,
	 * then the order the database gives), and for an ID that has more than one row the count "~rows" of all its rows. An ID that has no row is not in the result.
	 *
	 * The cells are bounded in the statement like the meta values: a cell over Capacity::SOURCE_CELL_BYTES is sent as NULL and its column is named in the pseudo
	 * key "~big" of the row. The pseudo keys "~overflow" and "~err" have the meaning of the class comment (a page that used up its limit is read again per ID).
	 *
	 * @param string             $suffix  The literal part of the table name.
	 * @param string             $key     The key column ("post_id" or "term_id").
	 * @param array<int, string> $columns The fixed columns to select (the key column included).
	 * @param array<int, int>    $ids     The IDs.
	 * @return array<int, array<string, mixed>>
	 *
	 * @phpstan-param list<string> $columns
	 * @phpstan-param list<int> $ids
	 */
	public function rows( string $suffix, string $key, array $columns, array $ids ): array {
		$ids = array_slice( array_values( array_unique( array_map( 'intval', $ids ) ) ), 0, Capacity::READ_PAGE );

		if ( array() === $ids || ! in_array( $key, $columns, true ) ) {
			return array();
		}

		$limit = count( $ids ) * 3;
		$read  = $this->table_rows( $suffix, $key, $columns, $ids, $limit + 1 );

		if ( null === $read ) {
			return self::all_failed_rows( $ids );
		}

		$out = array();

		if ( count( $read ) <= $limit ) {
			self::fold_rows( $out, $read, $key );

			return $out;
		}

		foreach ( $ids as $id ) {
			$one = $this->table_rows( $suffix, $key, $columns, array( $id ), 4 );

			if ( null === $one ) {
				$out[ $id ] = array( '~err' => true );

				continue;
			}

			if ( count( $one ) > 3 ) {
				$out[ $id ] = array( '~overflow' => true );

				continue;
			}

			self::fold_rows( $out, $one, $key );
		}

		return $out;
	}

	/**
	 * A page of rows of a table of the source after an ID, by keyset: the cells bounded in the statement (see rows()), at most $limit rows, the answer proven.
	 *
	 * @param string             $suffix  The literal part of the table name.
	 * @param string             $key     The key column, an integer ID.
	 * @param array<int, string> $columns The fixed columns to select (the key column included).
	 * @param int                $after   The ID the page continues after.
	 * @param int                $limit   How many rows at most (1 to Capacity::READ_PAGE).
	 * @return list<array<string, mixed>>|null The rows, strictly ascending by the key and after the cursor (each with "~big" as a list of the columns that were over the bound, empty for none; an empty list is a PROVEN end), null when the answer is not proven or a row is not what was asked for.
	 *
	 * @phpstan-param list<string> $columns
	 */
	public function page( string $suffix, string $key, array $columns, int $after, int $limit ): ?array {
		global $wpdb;

		$limit = max( 1, min( Capacity::READ_PAGE, $limit ) );
		$token = Proof::token();

		$count  = count( $columns );
		$select = implode( ', ', array_fill( 0, $count, 'IF( LENGTH( t.%i ) > %d, NULL, t.%i ) AS %i' ) ) . ", CONCAT_WS( ',', " . implode( ', ', array_fill( 0, $count, 'IF( LENGTH( t.%i ) > %d, %s, NULL )' ) ) . ' ) AS %i';
		$args   = self::bounded_args( $columns );

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- A bounded keyset read of fixed columns of one fixed table with the token of this call and the left join of a constant row: $select is not data but a text of two literal placeholder templates, one cell and one flag for each of the fixed columns, then the "~big" cell, so no column name, bound or value is ever written into it; every identifier is bound by a %i placeholder and every value by a %d or %s placeholder, and bounded_args() supplies exactly the seven arguments for each column plus one; the length of every cell is limited in the statement itself.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, ' . $select . ' FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS t ON t.%i > %d ORDER BY t.%i ASC LIMIT %d', ...array_merge( array( $token ), $args, array( $wpdb->prefix . $suffix, $key, $after, $key, $limit ) ) ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		if ( null === $proven ) {
			return null;
		}

		if ( Proof::is_miss( $proven[0], $key ) ) {
			return 1 === count( $proven ) ? array() : null;
		}

		$out  = array();
		$prev = $after;

		foreach ( $proven as $row ) {
			if ( ! Proof::is_id( $row[ $key ] ?? null ) || (int) $row[ $key ] <= $prev ) {
				return null;
			}

			$prev = (int) $row[ $key ];

			unset( $row['proof'] );

			$out[] = self::with_big( $row );
		}

		return $out;
	}

	/**
	 * A stored option of the site, read only up to a size, in ONE statement: the length and the value (replaced by NULL when it is over the limit) come back
	 * together, so the value that is read is the value whose length was judged, and the answer carries the proof of this call.
	 *
	 * @param string $name  The exact option name (a literal of the source).
	 * @param int    $limit The most bytes that are read.
	 * @return array{state: string, raw: string|null} OPTION_ABSENT (a proven answer: the statement ran and no option has that exact name), OPTION_LARGE (the row is over the limit; no byte of it was sent), OPTION_OK (the exact text; an empty text is a stored empty value) or OPTION_ERROR (the answer is not proven, or the row is not exactly the option that was asked for).
	 */
	public function option( string $name, int $limit = Capacity::SOURCE_OPTION_BYTES ): array {
		global $wpdb;

		$error = array(
			'state' => self::OPTION_ERROR,
			'raw'   => null,
		);
		$token = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the length of one fixed option and its value, which the statement itself replaces by NULL when it is over the limit, so that a huge option is never loaded and the length and the value are of the same read; the token of this call and the left join of a constant row make "there is no row" a proven answer; the raw stored value is wanted, not a cached copy.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, o.option_name AS option_name, LENGTH( o.option_value ) AS bytes, IF( LENGTH( o.option_value ) > %d, NULL, o.option_value ) AS option_text FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS o ON o.option_name = %s AND o.option_name = CAST( %s AS BINARY ) LIMIT 1', $token, $limit, $wpdb->options, $name, $name ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		if ( null === $proven || 1 !== count( $proven ) ) {
			return $error;
		}

		if ( Proof::is_miss( $proven[0], 'option_name' ) ) {
			return array(
				'state' => self::OPTION_ABSENT,
				'raw'   => null,
			);
		}

		if ( ( $proven[0]['option_name'] ?? null ) !== $name || ! Proof::is_id( $proven[0]['bytes'] ?? null ) ) {
			return $error;
		}

		if ( (int) $proven[0]['bytes'] > $limit ) {
			return array(
				'state' => self::OPTION_LARGE,
				'raw'   => null,
			);
		}

		return is_string( $proven[0]['option_text'] ?? null ) ? array(
			'state' => self::OPTION_OK,
			'raw'   => $proven[0]['option_text'],
		) : $error;
	}

	/**
	 * The IDs of a proven page of IDs: strictly ascending, all after the cursor, each a whole number; a single row with NULL is a proven end.
	 *
	 * @param mixed  $rows  What get_results() returned.
	 * @param string $token The token of the statement.
	 * @param int    $after The cursor.
	 * @return list<int>|null
	 */
	private static function ids( mixed $rows, string $token, int $after ): ?array {
		$proven = Proof::rows( $rows, $token );

		if ( null === $proven ) {
			return null;
		}

		if ( Proof::is_miss( $proven[0], 'id' ) ) {
			return 1 === count( $proven ) ? array() : null;
		}

		$out  = array();
		$prev = $after;

		foreach ( $proven as $row ) {
			if ( ! Proof::is_id( $row['id'] ?? null ) || (int) $row['id'] <= $prev ) {
				return null;
			}

			$prev  = (int) $row['id'];
			$out[] = $prev;
		}

		return $out;
	}

	/**
	 * The rows of the meta table for some objects and keys, proven: the value replaced by NULL inside the statement when it is over the bound, and the state of every
	 * value ("t" a text, "n" an SQL NULL, "b" over the bound) chosen by the statement itself.
	 *
	 * @param string             $table  The meta table.
	 * @param string             $column The object column.
	 * @param array<int, int>    $ids    The object IDs.
	 * @param array<int, string> $keys   The exact keys.
	 * @param int                $limit  The most rows.
	 * @return list<array{object_id: int, meta_key: string, vstate: string, meta_value: string|null}>|null Null when the answer is not proven or a row is not exactly what was asked for (an empty list is a proven "no row").
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-param list<string> $keys
	 */
	private function meta_rows( string $table, string $column, array $ids, array $keys, int $limit ): ?array {
		global $wpdb;

		$id_in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$key_in = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$cap    = Capacity::SOURCE_META_BYTES;
		$token  = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One bounded read of a fixed list of meta keys of a few objects, ordered by meta ID, with the token of this call and the left join of a constant row: the value is replaced by NULL inside the statement when it is over the bound, and its state is chosen by the statement; the placeholders are built from counts and every value is a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT %s AS proof, m.meta_id AS meta_id, m.%i AS object_id, m.meta_key AS meta_key, CASE WHEN m.meta_id IS NULL THEN NULL WHEN m.meta_value IS NULL THEN 'n' WHEN LENGTH( m.meta_value ) > %d THEN 'b' ELSE 't' END AS vstate, IF( m.meta_value IS NOT NULL AND LENGTH( m.meta_value ) > %d, NULL, m.meta_value ) AS meta_value FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS m ON m.%i IN (" . $id_in . ') AND m.meta_key IN (' . $key_in . ') ORDER BY m.meta_id ASC LIMIT %d', ...array_merge( array( $token, $column, $cap, $cap, $table, $column ), $ids, $keys, array( $limit ) ) ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		if ( null === $proven ) {
			return null;
		}

		if ( Proof::is_miss( $proven[0], 'meta_id' ) ) {
			return 1 === count( $proven ) ? array() : null;
		}

		$clean = array();

		foreach ( $proven as $row ) {
			$state = $row['vstate'] ?? null;
			$value = $row['meta_value'] ?? null;

			if ( ! Proof::is_id( $row['meta_id'] ?? null ) || (int) $row['meta_id'] < 1 || ! Proof::is_id( $row['object_id'] ?? null ) || ! in_array( (int) $row['object_id'], $ids, true ) || ! is_string( $row['meta_key'] ?? null ) || ! in_array( $row['meta_key'], $keys, true ) ) {
				return null;
			}

			if ( ! in_array( $state, array( 't', 'n', 'b' ), true ) || ( 't' === $state ? ! is_string( $value ) : null !== $value ) ) {
				return null;
			}

			$clean[] = array(
				'object_id'  => (int) $row['object_id'],
				'meta_key'   => $row['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The name of a column of the proven ANSWER row, not an argument of a meta query: the read above is bounded to at most Capacity::READ_PAGE (100) exact object IDs, only the exact keys listed, ordered by meta ID, at most one more row than the limit and a value over Capacity::SOURCE_META_BYTES comes back as NULL.
				'vstate'     => $state,
				'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The same answer row: its value cell, already bounded inside the statement by Capacity::SOURCE_META_BYTES; no meta_value condition is sent to the database.
			);
		}

		return $clean;
	}

	/**
	 * Adds rows of the meta table to the result: a value under the bound as it is, an SQL NULL as null, an oversize value as its key in "~big".
	 *
	 * @param array $out  The result so far (appended to).
	 * @param array $rows The proven rows.
	 *
	 * @phpstan-param array<int, array<string, list<string|null>>> $out
	 * @phpstan-param list<array{object_id: int, meta_key: string, vstate: string, meta_value: string|null}> $rows
	 */
	private static function fold_meta( array &$out, array $rows ): void {
		foreach ( $rows as $row ) {
			$id  = $row['object_id'];
			$key = $row['meta_key'];

			if ( 'b' === $row['vstate'] ) {
				if ( ! in_array( $key, $out[ $id ]['~big'] ?? array(), true ) ) {
					$out[ $id ]['~big'][] = $key;
				}

				continue;
			}

			$out[ $id ][ $key ][] = $row['meta_value'];
		}
	}

	/**
	 * The rows of a fixed table for some IDs, ordered by the key, with the cells bounded in the statement, proven.
	 *
	 * @param string             $suffix  The literal part of the table name.
	 * @param string             $key     The key column.
	 * @param array<int, string> $columns The fixed columns.
	 * @param array<int, int>    $ids     The IDs.
	 * @param int                $limit   The most rows.
	 * @return list<array<string, mixed>>|null Null when the answer is not proven or a row is not exactly what was asked for (an empty list is a proven "no row").
	 *
	 * @phpstan-param list<string> $columns
	 * @phpstan-param list<int> $ids
	 */
	private function table_rows( string $suffix, string $key, array $columns, array $ids, int $limit ): ?array {
		global $wpdb;

		$id_in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$token = Proof::token();

		$count  = count( $columns );
		$select = implode( ', ', array_fill( 0, $count, 'IF( LENGTH( t.%i ) > %d, NULL, t.%i ) AS %i' ) ) . ", CONCAT_WS( ',', " . implode( ', ', array_fill( 0, $count, 'IF( LENGTH( t.%i ) > %d, %s, NULL )' ) ) . ' ) AS %i';
		$args   = self::bounded_args( $columns );

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- One bounded read of fixed columns of one fixed table for some IDs, ordered by the key, with the token of this call and the left join of a constant row: $select is not data but a text of two literal placeholder templates, one cell and one flag for each of the fixed columns, then the "~big" cell, so no column name, bound or value is ever written into it, and the list of IDs is a text of %d placeholders only, one for each integer ID; every identifier is bound by a %i placeholder and every value by a %d or %s placeholder, and bounded_args() supplies exactly the seven arguments for each column plus one; the length of every cell is limited in the statement itself.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, ' . $select . ' FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS t ON t.%i IN (' . $id_in . ') ORDER BY t.%i ASC LIMIT %d', ...array_merge( array( $token ), $args, array( $wpdb->prefix . $suffix, $key ), $ids, array( $key, $limit ) ) ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		if ( null === $proven ) {
			return null;
		}

		if ( Proof::is_miss( $proven[0], $key ) ) {
			return 1 === count( $proven ) ? array() : null;
		}

		foreach ( $proven as $row ) {
			if ( ! Proof::is_id( $row[ $key ] ?? null ) || ! in_array( (int) $row[ $key ], $ids, true ) ) {
				return null;
			}
		}

		return $proven;
	}

	/**
	 * The arguments of the select list that bounds every cell inside the statement: each column is sent as NULL when its length is over Capacity::SOURCE_CELL_BYTES, and one
	 * more column ("~big") names the columns that were over, as a comma separated text (empty for none). The table is aliased "t". The select list itself is written in the
	 * statement of page() and of table_rows() (a text of placeholders only, one cell and one flag for each column, then the "~big" column); these are the values of those
	 * placeholders in order: for each column its cell (column, bound, column, column), then for each column its flag (column, bound, column), then "~big".
	 *
	 * @param array<int, string> $columns The fixed columns.
	 * @return list<string|int> The arguments of the placeholders of the select list, in order.
	 *
	 * @phpstan-param list<string> $columns
	 */
	private static function bounded_args( array $columns ): array {
		$cap     = Capacity::SOURCE_CELL_BYTES;
		$args    = array();
		$flagarg = array();

		foreach ( $columns as $column ) {
			array_push( $args, $column, $cap, $column, $column );
			array_push( $flagarg, $column, $cap, $column );
		}

		return array_merge( $args, $flagarg, array( '~big' ) );
	}

	/**
	 * A row with its "~big" text turned into a list of column names (empty for none).
	 *
	 * @param array<string, mixed> $row The row.
	 * @return array<string, mixed>
	 */
	private static function with_big( array $row ): array {
		$big = is_string( $row['~big'] ?? null ) ? $row['~big'] : '';

		$row['~big'] = '' === $big ? array() : array_values( array_unique( explode( ',', $big ) ) );

		return $row;
	}

	/**
	 * Adds proven rows of a table to the result by the key: the cells of the first row of an ID, the count "~rows" of all its rows, the oversize columns in "~big".
	 *
	 * @param array<int, array<string, mixed>> $out  The result so far (appended to).
	 * @param list<array<string, mixed>>       $rows The proven rows (every key is a whole number that was asked for).
	 * @param string                           $key  The key column.
	 */
	private static function fold_rows( array &$out, array $rows, string $key ): void {
		foreach ( $rows as $row ) {
			$row = self::with_big( $row );
			$id  = (int) $row[ $key ];

			unset( $row['proof'] );

			if ( isset( $out[ $id ] ) ) {
				$out[ $id ]['~rows'] = (int) ( $out[ $id ]['~rows'] ?? 1 ) + 1;

				continue;
			}

			if ( array() === $row['~big'] ) {
				unset( $row['~big'] );
			}

			$out[ $id ] = $row;
		}
	}

	/**
	 * The answer of a meta read that was not proven: every ID that was asked for says so and nothing else.
	 *
	 * @param array<int, int> $ids The IDs.
	 * @return array<int, array<string, list<string|null>>>
	 *
	 * @phpstan-param list<int> $ids
	 */
	private static function all_failed( array $ids ): array {
		$out = array();

		foreach ( $ids as $id ) {
			$out[ $id ] = array( '~err' => array( '1' ) );
		}

		return $out;
	}

	/**
	 * The answer of a table read that was not proven: every ID that was asked for says so and nothing else.
	 *
	 * @param array<int, int> $ids The IDs.
	 * @return array<int, array<string, mixed>>
	 *
	 * @phpstan-param list<int> $ids
	 */
	private static function all_failed_rows( array $ids ): array {
		$out = array();

		foreach ( $ids as $id ) {
			$out[ $id ] = array( '~err' => true );
		}

		return $out;
	}
}
