<?php
/**
 * Direct access to the product's own option and meta rows.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;


/**
 * Direct access to the product's own option and meta rows, for the few operations the options and meta APIs
 * cannot express:
 *
 *  - an insert that fails when the row exists (the lock), and updates/deletes conditioned on the exact stored
 *    value (the lock takeover and release, and the migration's compare-and-swap writes), each one a single
 *    SQL statement and therefore atomic;
 *  - an ascending walk over every row of one meta key, whatever the post type or status of its owner;
 *  - existence checks that cannot be answered from a cache.
 *
 * Every statement is prepared, names its table through a placeholder and touches one exact option name or meta
 * key of the product's register. Writes bypass the APIs on purpose, so they clear the caches the APIs would.
 *
 * Comparisons that must be exact are done on bytes. The option_value, meta_key and meta_value columns use a
 * case- and accent-insensitive collation (utf8mb4_unicode_520_ci), where "A" = "a" and trailing spaces are
 * ignored; a plain "= %s" would let a compare-and-swap succeed against a row a user changed by one capital
 * letter, and a meta key that differs only in case would be taken for ours. "= CAST(%s AS BINARY)" compares
 * bytes. The collation-aware "meta_key = %s" stays next to it so the index on meta_key is still used.
 */
final class Rows {

	// ---------------------------------------------------------------- options

	/**
	 * The raw (serialized) value of an option, read from the database, or null.
	 *
	 * @param string $name Option name.
	 */
	public static function option( string $name ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the raw stored value that compare-and-swap writes are conditioned on; a cached copy would defeat that.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $name ) );

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Whether the option row exists in the database.
	 *
	 * @param string $name Option name.
	 */
	public static function option_exists( string $name ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence must come from the database, not from a cache that a direct write may have outdated.
		return $wpdb->get_var( $wpdb->prepare( 'SELECT option_id FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $name ) ) !== null;
	}

	/**
	 * Creates a non-autoloaded option row; false when the name is taken. INSERT IGNORE keeps the unique
	 * option_name index as the arbiter, so two callers can never both create it, and a refused insert is
	 * not logged as a database error.
	 *
	 * @param string $name  Option name.
	 * @param string $value Serialized value to store.
	 */
	public static function insert_option( string $name, string $value ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() checks and then inserts in two steps; an atomic insert is the only race-free way to take a lock.
		$affected = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, $name, $value ) );

		self::forget_option( $name );
		self::announce( 1 === $affected, 'option', $name, 0 );

		return 1 === $affected;
	}

	/**
	 * Replaces the value only while it is exactly $expected.
	 *
	 * @param string $name     Option name.
	 * @param string $expected Value that must be stored right now.
	 * @param string $value    Replacement value.
	 */
	public static function replace_option( string $name, string $expected, string $value ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap on the exact stored bytes: update_option() has no "only if unchanged" form.
		$affected = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = CAST(%s AS BINARY)', $wpdb->options, $value, $name, $expected ) );

		self::forget_option( $name );
		self::announce( 1 === $affected, 'option', $name, 0 );

		return 1 === $affected;
	}

	/**
	 * Deletes the row only while its value is exactly $expected.
	 *
	 * @param string $name     Option name.
	 * @param string $expected Value that must be stored right now.
	 */
	public static function delete_option( string $name, string $expected ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional delete on the exact stored bytes: delete_option() cannot refuse to delete somebody else's newer value.
		$affected = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = CAST(%s AS BINARY)', $wpdb->options, $name, $expected ) );

		self::forget_option( $name );
		self::announce( 1 === $affected, 'option', $name, 0 );

		return 1 === $affected;
	}

	/**
	 * Names of the option rows that hold the per-user notice transients of the register: "_transient_" or
	 * "_transient_timeout_", the registered prefix, and a user id of digits only, nothing else. Read-only: it
	 * lists names, and every deletion that follows is of one exact name. A leftover of a
	 * deleted user is included (the register says prefix + user id, whoever the user was); a similar name that
	 * is not exactly that form (letters, a different prefix) is not. Rows are walked by option_id in pages, so a
	 * page of other transients cannot end the walk early.
	 *
	 * @param string $prefix Registered notice transient prefix.
	 * @return string[]
	 */
	public static function user_transient_names( string $prefix ): array {
		global $wpdb;

		if ( preg_match( '/^[a-z0-9_]+$/', $prefix ) !== 1 ) {
			return array();
		}

		$like_value   = $wpdb->esc_like( '_transient_' . $prefix ) . '%';
		$like_timeout = $wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%';
		$regexp       = '^_transient_(timeout_)?' . $prefix . '[0-9]+$';
		$exact        = '/^_transient_(timeout_)?' . $prefix . '[0-9]+$/';
		$names        = array();
		$after        = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The notice transients of users that no longer exist cannot be listed through the transient API; this walks the transient rows of the registered prefix and an all-digits user id only.
			$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT option_id, option_name FROM %i WHERE (option_name LIKE %s OR option_name LIKE %s) AND option_name REGEXP %s AND option_id > %d ORDER BY option_id ASC LIMIT %d', $wpdb->options, $like_value, $like_timeout, $regexp, $after, 100 ), ARRAY_A );
			$rows      = is_array( $rows ) ? $rows : array();
			$row_count = count( $rows );

			foreach ( $rows as $row ) {
				$after = (int) $row['option_id'];

				// The database match is case-insensitive; the exact form is decided here, on bytes.
				if ( preg_match( $exact, (string) $row['option_name'] ) === 1 ) {
					$names[] = (string) $row['option_name'];
				}
			}
		} while ( 100 === $row_count );

		return $names;
	}

	/**
	 * Names of the site transients of one registered base name (OwnedData "site_transients"), as the transient API names them (without "_site_transient_" and "_site_transient_timeout_"): the base itself, or the base, "_"
	 * and exactly 12 lowercase hexadecimal characters, nothing else. They are read from the options table of this site, where a single site keeps them (the uninstaller works on a single site only). Read-only: it lists names, and every deletion that follows is of one exact name through the transient API. A site transient that lives only in an external object cache has no row and is not
	 * listed; it expires on its own (an hour at most) and the exact base name is deleted through the API anyway. The rows are walked by their number in pages, so a page of other rows cannot end the walk early.
	 *
	 * @param string $base A registered base name.
	 * @return string[]
	 */
	public static function site_transient_names( string $base ): array {
		global $wpdb;

		if ( preg_match( '/^[a-z0-9_]+$/', $base ) !== 1 ) {
			return array();
		}

		$like_value   = $wpdb->esc_like( '_site_transient_' . $base ) . '%';
		$like_timeout = $wpdb->esc_like( '_site_transient_timeout_' . $base ) . '%';
		$regexp       = '^_site_transient_(timeout_)?' . $base . '(_[0-9a-f]{12})?$';
		$exact        = '/^_site_transient_(?:timeout_)?(' . $base . '(?:_[0-9a-f]{12})?)$/';
		$names        = array();
		$after        = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The site transients of the registered base names cannot be listed through the transient API (the name carries a hash); this walks the rows of the registered base and the 12 hexadecimal characters only.
			$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT option_id, option_name FROM %i WHERE (option_name LIKE %s OR option_name LIKE %s) AND option_name REGEXP %s AND option_id > %d ORDER BY option_id ASC LIMIT %d', $wpdb->options, $like_value, $like_timeout, $regexp, $after, 100 ), ARRAY_A );
			$rows      = is_array( $rows ) ? $rows : array();
			$row_count = count( $rows );

			foreach ( $rows as $row ) {
				$after = (int) $row['option_id'];

				// The database match is case-insensitive; the exact form is decided here, on bytes.
				if ( preg_match( $exact, (string) $row['option_name'], $found ) === 1 ) {
					$names[] = $found[1];
				}
			}
		} while ( 100 === $row_count );

		return array_values( array_unique( $names ) );
	}

	/**
	 * Clears the object cache entries of an option row.
	 *
	 * @param string $name Option name.
	 */
	private static function forget_option( string $name ): void {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Tells the page cache purger that a row of the product changed: the statements above bypass the options and meta APIs, so no core action does. Nothing is announced for a statement that changed
	 * no row, and nothing happens where WordPress has no actions (a unit run).
	 *
	 * @param bool   $changed   Whether the statement changed a row.
	 * @param string $kind      "option", "post_meta" or "term_meta".
	 * @param string $name      Option name or meta key.
	 * @param int    $object_id Post or term ID (0 for an option).
	 */
	private static function announce( bool $changed, string $kind, string $name, int $object_id ): void {
		if ( $changed && function_exists( 'do_action' ) ) {
			do_action( 'magneroseo_row_changed', $kind, $name, $object_id );
		}
	}

	// ---------------------------------------------------------------- meta

	/**
	 * Whether any row of the exact meta key exists, whatever its owner.
	 *
	 * @param string $type Object type: post or term.
	 * @param string $key  Meta key.
	 */
	public static function meta_exists( string $type, string $key ): bool {
		global $wpdb;

		[$table] = self::meta_table( $type );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether any row of the key is left, whatever its owner or the owner's status; the meta APIs only answer per object.
		return $wpdb->get_var( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE meta_key = %s AND meta_key = CAST(%s AS BINARY) LIMIT 1', $table, $key, $key ) ) !== null;
	}

	/**
	 * At most $limit rows of one meta key with a meta_id above $after, ascending.
	 *
	 * @param string $type  Object type: post or term.
	 * @param string $key   Exact meta key.
	 * @param int    $after Meta ID the walk continues after.
	 * @param int    $limit Maximum number of rows.
	 * @return array<int, array{meta_id: int, object_id: int, meta_key: string, meta_value: string}>
	 */
	public static function meta_rows( string $type, string $key, int $after, int $limit ): array {
		global $wpdb;

		[$table, $column] = self::meta_table( $type );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A bounded, cursor-ordered walk over one meta key that includes every owner; WP_Query cannot page by meta_id or reach trashed or unregistered post types.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, %i AS object_id, meta_key, meta_value FROM %i WHERE meta_key = %s AND meta_key = CAST(%s AS BINARY) AND meta_id > %d ORDER BY meta_id ASC LIMIT %d', $column, $table, $key, $key, $after, $limit ), ARRAY_A );

		return self::rows( $rows );
	}

	/**
	 * The rows of one object whose key is, byte for byte, this key (ascending). A row whose key differs by a
	 * capital letter, a trailing space or anything else is not among them, however the collation compares.
	 *
	 * @param string $type      Object type: post or term.
	 * @param int    $object_id Post or term ID.
	 * @param string $key       Exact meta key.
	 * @return array<int, array{meta_id: int, object_id: int, meta_key: string, meta_value: string}>
	 */
	public static function meta_rows_of_object( string $type, int $object_id, string $key ): array {
		global $wpdb;

		[$table, $column] = self::meta_table( $type );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The meta API finds "the row of this key" with a collation-insensitive "meta_key = %s", which also finds look-alike keys of the same object; the product's own row must be located by bytes so that a write or a delete touches only it.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, %i AS object_id, meta_key, meta_value FROM %i WHERE %i = %d AND meta_key = %s AND meta_key = CAST(%s AS BINARY) ORDER BY meta_id ASC', $column, $table, $column, $object_id, $key, $key ), ARRAY_A );

		return self::rows( $rows );
	}

	/**
	 * The row with exactly this meta_id (and meta key), or null.
	 *
	 * @param string $type    Object type: post or term.
	 * @param string $key     Exact meta key.
	 * @param int    $meta_id Meta ID of the row.
	 * @return array{meta_id: int, object_id: int, meta_key: string, meta_value: string}|null
	 */
	public static function meta_row( string $type, string $key, int $meta_id ): ?array {
		global $wpdb;

		[$table, $column] = self::meta_table( $type );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Re-reads one row after a compare-and-swap conflict; it must see what is stored now, not a cache.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, %i AS object_id, meta_key, meta_value FROM %i WHERE meta_key = %s AND meta_key = CAST(%s AS BINARY) AND meta_id = %d LIMIT 1', $column, $table, $key, $key, $meta_id ), ARRAY_A );
		$rows = self::rows( $rows );

		return $rows[0] ?? null;
	}

	/**
	 * Replaces the value of one row only while it belongs to the given object and is exactly $expected. The object is part of the condition of the statement, not only of
	 * the cache that is cleared afterwards: a row ID that was moved to another object, or never was this object's, is never changed.
	 *
	 * @param string $type      Object type: post or term.
	 * @param int    $meta_id   Meta ID of the row.
	 * @param int    $object_id Post or term ID the row must belong to.
	 * @param string $key       Exact meta key.
	 * @param string $expected  Value that must be stored right now.
	 * @param string $value     Replacement value.
	 */
	public static function replace_meta( string $type, int $meta_id, int $object_id, string $key, string $expected, string $value ): bool {
		global $wpdb;

		[$table, $column] = self::meta_table( $type );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap on the exact stored bytes of one row of one object: update_metadata() only compares when a previous value is passed and then goes through the slashing and sanitising of the live write path.
		$affected = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d AND %i = %d AND meta_key = CAST(%s AS BINARY) AND meta_value = CAST(%s AS BINARY)', $table, $value, $meta_id, $column, $object_id, $key, $expected ) );

		self::forget_meta( $type, $object_id );
		self::announce( 1 === $affected, $type . '_meta', $key, $object_id );

		return 1 === $affected;
	}

	/**
	 * Deletes one row only while it belongs to the given object and its value is exactly $expected. The object is part of the condition of the statement (see
	 * replace_meta()): a row of another object is never deleted.
	 *
	 * @param string $type      Object type: post or term.
	 * @param int    $meta_id   Meta ID of the row.
	 * @param int    $object_id Post or term ID the row must belong to.
	 * @param string $key       Exact meta key.
	 * @param string $expected  Value that must be stored right now.
	 */
	public static function delete_meta( string $type, int $meta_id, int $object_id, string $key, string $expected ): bool {
		global $wpdb;

		[$table, $column] = self::meta_table( $type );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional delete on the exact stored bytes of one row of one object, so a row a user changed since it was read survives and a row of another object is never touched.
		$affected = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_id = %d AND %i = %d AND meta_key = CAST(%s AS BINARY) AND meta_value = CAST(%s AS BINARY)', $table, $meta_id, $column, $object_id, $key, $expected ) );

		self::forget_meta( $type, $object_id );
		self::announce( 1 === $affected, $type . '_meta', $key, $object_id );

		return 1 === $affected;
	}

	/**
	 * Clears the meta cache of one object.
	 *
	 * @param string $type      Object type: post or term.
	 * @param int    $object_id Post or term ID.
	 */
	private static function forget_meta( string $type, int $object_id ): void {
		if ( $object_id > 0 ) {
			wp_cache_delete( $object_id, 'term' === $type ? 'term_meta' : 'post_meta' );
		}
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

	/**
	 * A SQL NULL value is read as an empty one, so a row is never dropped from the walk (dropping rows would
	 * let a page of them end the walk early).
	 *
	 * @param mixed $rows Result of the query, any type.
	 * @return array<int, array{meta_id: int, object_id: int, meta_key: string, meta_value: string}>
	 */
	private static function rows( mixed $rows ): array {
		$list  = is_array( $rows ) ? $rows : array();
		$clean = array();

		foreach ( $list as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['meta_id'], $row['object_id'] ) ) {
				continue;
			}

			$value = $row['meta_value'] ?? '';

			$clean[] = array(
				'meta_id'    => (int) $row['meta_id'],
				'object_id'  => (int) $row['object_id'],
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- False positive: this is the shape of a result row being normalized, not a query; nothing is built or run here (the SELECT already ran in the caller).
				'meta_key'   => (string) ( $row['meta_key'] ?? '' ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- False positive: this is the shape of a result row being normalized, not a query; nothing is built or run here (the SELECT already ran in the caller).
				'meta_value' => is_string( $value ) ? $value : '',
			);
		}

		return $clean;
	}
}
