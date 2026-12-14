<?php
/**
 * The statements that write one meta row only while the exact bytes are the expected ones AND the run that writes still holds the operation.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Analysis\LinkEditing\Claim;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Domain\Portability\Operation;

/**
 * Why direct statements: update_metadata() compares the old value only when one is passed and then goes through the slashing and sanitising of the live
 * write path; nothing in it can make the write conditional on the exact bytes that were read, or on a ledger that may have been cancelled since. A check
 * before a write is a read followed by an unconditional write: an editor who saves between the two loses the change without a trace, and a run that was
 * cancelled still writes. These statements are ONE condition of ONE statement each:
 *
 *  - the row is found by its meta_id AND the object it belongs to (the post or term ID: a row ID alone could be one that belongs to another object) and compared
 *    by bytes ("meta_key = CAST(... AS BINARY)", "meta_value = CAST(... AS BINARY)": a byte comparison, not the collation-aware one of the column, where "A"
 *    equals "a"), so a row an editor changed by one capital letter is not ours to replace;
 *  - and the same statement requires, in a sub-query on the options table, that the slot of the operation still holds the head of THIS operation with
 *    THIS run (Operation::run_text()) and, after it in the same text, the item of THIS index held by THIS claim (Item::claim_text()). The claim is the run
 *    followed by 128 random bits (Claim), minted only by the claim step of this operation's batches, so the item that carries it is an item of this
 *    operation under this run. Cancelling, resuming, taking over, finishing or a newer batch replaces or clears the run or the claim with a statement of
 *    its own; a write whose statement starts after that change is committed finds no matching slot and changes nothing.
 *
 * What this settles and what it does not, stated plainly. It settles every write whose statement starts after the change of the slot was committed. It is
 * NOT an exact atomic promise: (1) LIKE cannot prove that the item lies inside the array of that very operation (the claim, which carries the run and 128
 * random bits and is only ever stored by this operation's claim step, is what makes that so); (2) whether the sub-query sees a slot change that was
 * committed while the statement was already executing depends on the engine and its isolation level; that window is the time of one statement, and a
 * recovery only judges an item GRACE seconds after its claim, which is the lease plus a margin larger than the default lock wait of the database; (3) the
 * sub-query reads the options table on the connection that writes, so a change that is not visible there (a replica that is behind) is not seen. No
 * concurrency test of this has been run, and it must be proved on the real database before the feature is accepted.
 *
 * The caches of the meta rows of the object are cleared right after every statement.
 *
 * @phpstan-type Fence array{option: string, operation: string, run: string, claim: string, index: int, deadline: int}
 */
final class FencedSql {

	/**
	 * Whether a fence is complete and well formed: a slot option of the module, an operation id, a run token, a claim that belongs to the run, an
	 * item index and a deadline. A fence that is not is never used.
	 *
	 * @param array<string, mixed> $fence The fence.
	 */
	public static function is_valid( array $fence ): bool {
		$option    = $fence['option'] ?? null;
		$operation = $fence['operation'] ?? null;
		$run       = $fence['run'] ?? null;
		$claim     = $fence['claim'] ?? null;
		$index     = $fence['index'] ?? null;
		$deadline  = $fence['deadline'] ?? null;

		if ( ! is_string( $option ) || ! in_array( $option, Names::slots(), true ) || ! is_string( $operation ) ) {
			return false;
		}

		$slot = Operation::slot_of( $operation );

		if ( null === $slot || Names::slot_option( $slot ) !== $option ) {
			return false;
		}

		if ( ! is_string( $run ) || ! is_string( $claim ) || ! Claim::belongs_to( $claim, $run ) ) {
			return false;
		}

		return is_int( $index ) && $index >= 1 && is_int( $deadline );
	}

	/**
	 * The LIKE pattern that finds the head of the operation with the run, and after it the item with the claim, in the stored slot text.
	 *
	 * @param array<string, mixed> $fence A valid fence.
	 */
	public static function pattern( array $fence ): string {
		global $wpdb;

		return '%' . $wpdb->esc_like( Operation::run_text( (string) $fence['operation'], (string) $fence['run'] ) ) . '%' . $wpdb->esc_like( Item::claim_text( (int) $fence['index'], (string) $fence['claim'] ) ) . '%';
	}

	/**
	 * Whether the slot still holds the operation under this run with the item held by this claim, as the database sees it now (a plain read; used to
	 * tell a closed fence from a row that changed, after a statement changed nothing).
	 *
	 * @param array<string, mixed> $fence A valid fence.
	 */
	public static function is_open( array $fence ): bool {
		global $wpdb;

		if ( ! self::is_valid( $fence ) ) {
			return false;
		}

		$token = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the stored slot of the operation right now, not a cached copy: it decides whether a write that changed nothing was stopped by the fence or by a changed row. The answer carries the token of this call (Proof), so that a statement that never ran, or an answer that belongs to another statement, is never read as an open fence.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, ( o.option_name IS NOT NULL ) AS fence_open FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS o ON o.option_name = %s AND o.option_value LIKE BINARY %s LIMIT 1', $token, $wpdb->options, (string) $fence['option'], self::pattern( $fence ) ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		// Only a proven "1" is an open fence; everything else (the fence is closed, or the answer is not proven) is closed, which is the side on which nothing is written.
		return null !== $proven && 1 === count( $proven ) && '1' === (string) ( $proven[0]['fence_open'] ?? '0' );
	}

	/**
	 * Replaces the value of one meta row only while it is exactly $expected and the fence is open.
	 *
	 * @param string               $type      Object type: post or term.
	 * @param int                  $meta_id   Meta ID of the row.
	 * @param int                  $object_id Post or term ID.
	 * @param string               $key       Exact meta key.
	 * @param string               $expected  Value that must be stored right now.
	 * @param string               $value     Replacement value.
	 * @param array<string, mixed> $fence     A valid fence.
	 * @return bool|null True when one row was replaced, false when nothing changed, null on a database error.
	 */
	public static function replace( string $type, int $meta_id, int $object_id, string $key, string $expected, string $value, array $fence ): ?bool {
		global $wpdb;

		if ( ! self::is_valid( $fence ) ) {
			return false;
		}

		[$table, $column] = self::table( $type );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap on the exact stored bytes of one row OF ONE OBJECT (the object column is part of the condition, so a row ID that belongs to another object is never changed), fenced by the operation that writes (see the class comment); the cache of the object is cleaned right after.
		$affected = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d AND %i = %d AND meta_key = CAST(%s AS BINARY) AND meta_value = CAST(%s AS BINARY) AND EXISTS (SELECT 1 FROM %i WHERE option_name = %s AND option_value LIKE BINARY %s)', $table, $value, $meta_id, $column, $object_id, $key, $expected, $wpdb->options, (string) $fence['option'], self::pattern( $fence ) ) );

		self::forget( $type, $object_id );

		return false === $affected ? null : 1 === $affected;
	}

	/**
	 * Deletes one meta row only while it is exactly $expected and the fence is open.
	 *
	 * @param string               $type      Object type: post or term.
	 * @param int                  $meta_id   Meta ID of the row.
	 * @param int                  $object_id Post or term ID.
	 * @param string               $key       Exact meta key.
	 * @param string               $expected  Value that must be stored right now.
	 * @param array<string, mixed> $fence     A valid fence.
	 * @return bool|null True when one row was deleted, false when nothing changed, null on a database error.
	 */
	public static function delete( string $type, int $meta_id, int $object_id, string $key, string $expected, array $fence ): ?bool {
		global $wpdb;

		if ( ! self::is_valid( $fence ) ) {
			return false;
		}

		[$table, $column] = self::table( $type );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional delete on the exact stored bytes of one row OF ONE OBJECT, fenced by the operation that writes, so a row an editor changed since it was read survives and a row of another object is never deleted.
		$affected = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_id = %d AND %i = %d AND meta_key = CAST(%s AS BINARY) AND meta_value = CAST(%s AS BINARY) AND EXISTS (SELECT 1 FROM %i WHERE option_name = %s AND option_value LIKE BINARY %s)', $table, $meta_id, $column, $object_id, $key, $expected, $wpdb->options, (string) $fence['option'], self::pattern( $fence ) ) );

		self::forget( $type, $object_id );

		return false === $affected ? null : 1 === $affected;
	}

	/**
	 * Adds the first row of a key to an object, only while the object has no row of exactly that key and the fence is open.
	 *
	 * @param string               $type      Object type: post or term.
	 * @param int                  $object_id Post or term ID.
	 * @param string               $key       Exact meta key.
	 * @param string               $value     The value of the new row.
	 * @param array<string, mixed> $fence     A valid fence.
	 * @return int|bool|null The meta ID of the new row, false when nothing was added, null on a database error.
	 */
	public static function insert( string $type, int $object_id, string $key, string $value, array $fence ): int|bool|null {
		global $wpdb;

		if ( ! self::is_valid( $fence ) ) {
			return false;
		}

		[$table, $column] = self::table( $type );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Adds the first row of a key in one statement that also requires that the operation still holds the run; the callers look again right after for a second row that a concurrent insert may have added (the table has no unique index on the key).
		$affected = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (%i, meta_key, meta_value) SELECT %d, %s, %s FROM DUAL WHERE EXISTS (SELECT 1 FROM %i WHERE option_name = %s AND option_value LIKE BINARY %s) AND NOT EXISTS (SELECT 1 FROM %i WHERE %i = %d AND meta_key = %s AND meta_key = CAST(%s AS BINARY))', $table, $column, $object_id, $key, $value, $wpdb->options, (string) $fence['option'], self::pattern( $fence ), $table, $column, $object_id, $key, $key ) );

		self::forget( $type, $object_id );

		if ( false === $affected ) {
			return null;
		}

		return 1 === $affected && (int) $wpdb->insert_id > 0 ? (int) $wpdb->insert_id : false;
	}

	/**
	 * Clears the meta cache of one object.
	 *
	 * @param string $type      Object type: post or term.
	 * @param int    $object_id Post or term ID.
	 */
	public static function forget( string $type, int $object_id ): void {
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
	private static function table( string $type ): array {
		global $wpdb;

		return 'term' === $type ? array( $wpdb->termmeta, 'term_id' ) : array( $wpdb->postmeta, 'post_id' );
	}
}
