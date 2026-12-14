<?php
/**
 * Puts one meta row of the product in its new state with one conditional statement, and says exactly what happened.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * The one place where the targets that live in a meta row (the SEO document, the focus document) change it: replace the row, delete it when it becomes
 * empty, or add the first row. Every statement is FencedSql (exact bytes, the row found by its meta_id, the run still holding the operation).
 *
 * The answer is a WriteResult: WRITTEN (with the meta ID and the hash of the exact new bytes; a note word when something about the row next to it is not
 * known), UNCHANGED (there was no row and none is to be written), CONFLICT (the row changed under the statement, or a concurrent insert made a second row
 * and this one was taken back), FENCED (the run was cancelled, taken over or finished), EXPIRED (the lease was over right before the statement) or FAILED
 * (the database refused it, or could not be asked what the row holds). Nothing is announced here.
 *
 * Every question asked AFTER a statement (is there a second row, is my row still there, what does the row hold now) is a verified read (VerifiedReads):
 * a database that could not be asked is never read as "there is no row". A write that did happen therefore never loses the identity of its row (the
 * meta ID and the hash of its bytes) because of a failed read, and a row that is not this write's is never deleted.
 */
final class RowWriter {

	/**
	 * Changes the row of a key of one object from the bytes that were read to the new bytes.
	 *
	 * @param string               $type     Object type: post or term.
	 * @param int                  $id       Post or term ID.
	 * @param string               $key      Exact meta key.
	 * @param int                  $meta_id  The meta ID of the row that was read, 0 when there was none.
	 * @param string|null          $expected The exact bytes that were read, null when there was no row.
	 * @param string|null          $new_raw  The exact new bytes, null when the row is to be deleted (or none added).
	 * @param array<string, mixed> $fence    The fence of the batch.
	 * @param Clock                $clock    The clock, for the lease.
	 */
	public static function put( string $type, int $id, string $key, int $meta_id, ?string $expected, ?string $new_raw, array $fence, Clock $clock ): WriteResult {
		if ( ! FencedSql::is_valid( $fence ) ) {
			return WriteResult::of( WriteResult::FENCED, Code::FENCED );
		}

		// The lease is read again here, after every step that runs the hooks of other plugins: a batch that was held up there for longer than its lease writes nothing.
		if ( $clock->now() >= (int) $fence['deadline'] ) {
			return WriteResult::of( WriteResult::EXPIRED, Code::LEASE_EXPIRED );
		}

		if ( null === $expected ) {
			if ( null === $new_raw ) {
				return WriteResult::of( WriteResult::UNCHANGED, Code::ALREADY_CURRENT );
			}

			$inserted = FencedSql::insert( $type, $id, $key, $new_raw, $fence );

			if ( null === $inserted ) {
				return WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED );
			}

			if ( ! is_int( $inserted ) ) {
				return self::refused( $type, $id, $key, null, $fence );
			}

			return self::after_insert( $type, $id, $key, $inserted, $new_raw );
		}

		$done = null === $new_raw
			? FencedSql::delete( $type, $meta_id, $id, $key, $expected, $fence )
			: FencedSql::replace( $type, $meta_id, $id, $key, $expected, $new_raw, $fence );

		if ( null === $done ) {
			return WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED );
		}

		if ( ! $done ) {
			return self::refused( $type, $id, $key, $expected, $fence );
		}

		return WriteResult::written( $meta_id, Canon::raw_hash( $new_raw ), false );
	}

	/**
	 * What follows an insert that added a row: the table has no unique index on the key, so a second row that a concurrent insert added at the same moment
	 * is looked for, and THIS row, never the other, is taken back. What the look and the take-back came to is read, never assumed:
	 *
	 *  - the rows could not be read: the write STANDS (the insert returned its row ID), nothing is taken back on a guess, and the note says the readback is unknown;
	 *  - this row is not among the rows that are there (somebody removed it): nothing of this write remains, a conflict;
	 *  - a second row is there and this row was deleted (by its ID and its exact bytes): nothing of this write remains, a conflict;
	 *  - it was not deleted and the database says the row is gone: nothing of this write remains either, a conflict;
	 *  - it was not deleted and the row is still there (a database error on the delete, or somebody changed it), or the database cannot say: the write STANDS
	 *    next to the other row. Neither row is deleted any more, the item is applied (so it keeps its promise of rollback, which stays blocked while the
	 *    document has two rows), and the note says why. A foreign or changed row is never deleted.
	 *
	 * @param string $type     Object type: post or term.
	 * @param int    $id       Post or term ID.
	 * @param string $key      Exact meta key.
	 * @param int    $inserted The meta ID the insert returned.
	 * @param string $new_raw  The exact bytes that were inserted.
	 */
	private static function after_insert( string $type, int $id, string $key, int $inserted, string $new_raw ): WriteResult {
		$rows = VerifiedReads::meta_rows_of_object( $type, $id, $key );

		if ( null === $rows ) {
			return WriteResult::written( $inserted, Canon::raw_hash( $new_raw ), false, Code::READBACK_UNKNOWN );
		}

		$own = false;

		foreach ( $rows as $row ) {
			$own = $own || $row['meta_id'] === $inserted;
		}

		if ( ! $own ) {
			return WriteResult::of( WriteResult::CONFLICT, Code::OBJECT_CONFLICT );
		}

		if ( count( $rows ) < 2 ) {
			return WriteResult::written( $inserted, Canon::raw_hash( $new_raw ), false );
		}

		if ( Rows::delete_meta( $type, $inserted, $id, $key, $new_raw ) ) {
			return WriteResult::of( WriteResult::CONFLICT, Code::OBJECT_CONFLICT );
		}

		$state = VerifiedReads::meta_row_state( $type, $key, $inserted, $id );

		if ( VerifiedReads::ABSENT === $state ) {
			return WriteResult::of( WriteResult::CONFLICT, Code::OBJECT_CONFLICT );
		}

		return WriteResult::written( $inserted, Canon::raw_hash( $new_raw ), false, VerifiedReads::PRESENT === $state ? Code::DUPLICATE_WRITTEN : Code::READBACK_UNKNOWN );
	}

	/**
	 * What a statement that changed nothing means: the fence was closed (the run was cancelled, taken over or finished), or the row changed under it. A
	 * statement that changed no row wrote nothing, whatever the reason; the reason is read from the database, and when the database cannot be asked it is
	 * not guessed (a technical failure that can be tried again).
	 *
	 * @param string               $type     Object type: post or term.
	 * @param int                  $id       Post or term ID.
	 * @param string               $key      Exact meta key.
	 * @param string|null          $expected The bytes the statement expected, null when it expected no row.
	 * @param array<string, mixed> $fence    The fence of the batch.
	 */
	private static function refused( string $type, int $id, string $key, ?string $expected, array $fence ): WriteResult {
		if ( ! FencedSql::is_open( $fence ) ) {
			return WriteResult::of( WriteResult::FENCED, Code::FENCED );
		}

		$rows = VerifiedReads::meta_rows_of_object( $type, $id, $key );

		if ( null === $rows ) {
			return WriteResult::of( WriteResult::FAILED, Code::READ_FAILED );
		}

		$current = 1 === count( $rows ) ? $rows[0]['meta_value'] : null;

		if ( count( $rows ) > 1 || $current !== $expected ) {
			return WriteResult::of( WriteResult::CONFLICT, Code::OBJECT_CONFLICT );
		}

		return WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED );
	}
}
