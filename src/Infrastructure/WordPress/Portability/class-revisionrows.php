<?php
/**
 * The first row of a revision history of one post or term: one statement, then a verified look at what the table holds.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * Both revision stores (RevisionStore for the SEO fields, TypedRevisionStore for the focus and the schema) add the FIRST row of their key to an object in the same way,
 * and this is the one place that does it. The meta tables have no unique index on (object, key), so no statement can promise that two requests that add the first row
 * at the same moment do not both succeed. What this class gives instead is a statement that is as strict as one statement can be (the object must exist and no row of
 * the exact key may exist yet) and a verified look right after it:
 *
 *  - "inserted one row" is not "recorded". The row ID the insert gave is read back (VerifiedReads: the exact rows of the key of the object, with the proof of the answer);
 *    the entry is recorded only when THIS row is there, holds exactly the bytes that were inserted, and is the only row of the key. A read that is not proven is not an
 *    answer: the row may be there, so nothing is claimed and nothing is tried again (a second insert could duplicate it).
 *  - When a second row of the key appeared at the same moment, THIS attempt's row is taken back, by its meta ID and the exact bytes it inserted (Rows::delete_meta),
 *    and never another row: a row of another writer, or one that holds other bytes, is left exactly as it is. What is left is read again; only a row that is proven gone
 *    lets the caller read the object again and go on (CONFLICT, which the caller may answer by trying again on the fresh state), anything else is FAILED and is not
 *    tried again by this class.
 *  - A row that does not stay as inserted (somebody removed it, or changed its bytes) is not this attempt's to touch: CONFLICT, and the caller reads the object again.
 *
 * Honest limits: this is a verified look, not a lock. Two writers that both see two rows can both take their own row back and leave none (the next change is recorded;
 * this one is reported as not recorded by the caller's CONFLICT/FAILED handling). The cache of the object is cleaned after the insert and after a take-back; a hook that
 * runs there cannot change the answer, because the answer is read from the database afterwards. The replace of an existing row is not here: it is a compare-and-swap on
 * the meta ID and the exact old bytes (Rows::replace_meta), and an affected row there is the proof.
 */
final class RevisionRows {

	public const RECORDED = 'recorded';
	public const CONFLICT = 'conflict';
	public const FAILED   = 'failed';

	/**
	 * Adds the first row of a key to an object and says what the table holds afterwards.
	 *
	 * @param string $type Object type: post or term.
	 * @param int    $id   Post or term ID.
	 * @param string $key  Exact meta key.
	 * @param string $text The exact bytes of the row.
	 * @return string RECORDED (this row is there with these bytes and is the only row of the key), CONFLICT (nothing of this attempt remains: the object is gone, a row of the key already stands, or this row was taken back or changed by somebody else; read again) or FAILED (not proven: the database could not be asked or the row may remain; nothing is claimed and nothing is tried again here).
	 */
	public static function insert_first( string $type, int $id, string $key, string $text ): string {
		global $wpdb;

		$terms     = 'term' === $type;
		$table     = $terms ? $wpdb->termmeta : $wpdb->postmeta;
		$column    = $terms ? 'term_id' : 'post_id';
		$owner     = $terms ? $wpdb->terms : $wpdb->posts;
		$owner_key = $terms ? 'term_id' : 'ID';
		$cache     = $terms ? 'term_meta' : 'post_meta';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Adds the first row of one key in one statement that also requires that the object exists (no orphan row) and has no row of the exact key yet (the table has no unique index on the key); what the table holds afterwards is read back below, and the cache of the object is cleaned right after.
		$affected = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (%i, meta_key, meta_value) SELECT %d, %s, %s FROM DUAL WHERE EXISTS (SELECT 1 FROM %i WHERE %i = %d) AND NOT EXISTS (SELECT 1 FROM %i WHERE %i = %d AND meta_key = %s AND meta_key = CAST(%s AS BINARY))', $table, $column, $id, $key, $text, $owner, $owner_key, $id, $table, $column, $id, $key, $key ) );
		$meta_id  = (int) $wpdb->insert_id;

		wp_cache_delete( $id, $cache );

		// No row was added: the object is gone or a row of the key stands already. Nothing of this attempt remains.
		if ( 0 === $affected ) {
			return self::CONFLICT;
		}

		// A database error, or a count that no single-row statement gives, or no row ID to look for: the row may be there and it cannot be named.
		if ( 1 !== $affected || $meta_id < 1 ) {
			return self::FAILED;
		}

		$rows = VerifiedReads::meta_rows_of_object( $type, $id, $key );

		if ( null === $rows ) {
			return self::FAILED;
		}

		$own = null;

		foreach ( $rows as $row ) {
			if ( $row['meta_id'] === $meta_id ) {
				$own = $row;
			}
		}

		if ( null === $own ) {
			// The read stops at three rows: this row may be behind them. Only a shorter list proves that it is gone.
			return count( $rows ) < 3 ? self::CONFLICT : self::FAILED;
		}

		// This row does not hold the bytes that were inserted: it was changed by somebody else and is not ours to touch.
		if ( $own['meta_value'] !== $text ) {
			return self::CONFLICT;
		}

		if ( 1 === count( $rows ) ) {
			return self::RECORDED;
		}

		// A second row of the key appeared at the same moment. Only THIS attempt's row is taken back, by its meta ID and the exact bytes inserted; whatever the answer of
		// the delete says, what the table holds is read again.
		Rows::delete_meta( $type, $meta_id, $id, $key, $text );
		wp_cache_delete( $id, $cache );

		return VerifiedReads::ABSENT === VerifiedReads::meta_row_state( $type, $key, $meta_id, $id ) ? self::CONFLICT : self::FAILED;
	}
}
