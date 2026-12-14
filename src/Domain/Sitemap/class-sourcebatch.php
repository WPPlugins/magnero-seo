<?php
/**
 * One batch of a sitemap source: the rows it scanned and the entries it accepted.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use InvalidArgumentException;

/**
 * What a Source::next() call gives back, as an immutable value whose invariants are checked once, when it is made, so
 * that everything that reads a batch can rely on them:
 *
 *  - after_id is the cursor the batch continues from: the last identifier that was SCANNED before it (not the last one
 *    that was accepted), 0 for the beginning. It cannot be negative; a negative value is a mistake of the caller and
 *    raises an InvalidArgumentException, not a SourceError.
 *  - scanned_ids is every row the source looked at for this batch, accepted or not: a real list (keys 0, 1, 2 ...) of
 *    integers, each greater than the one before and the first greater than after_id. An identifier is a positive integer
 *    and PHP_INT_MAX is a real one. Nothing else counts: a numeric string, a float, a boolean or null is not an
 *    identifier and is not converted, and a list that is out of order or has a repeat is not sorted or repaired.
 *  - entries is the accepted rows: a real list of Entry values whose id is set (so it is positive), strictly ascending,
 *    and every one of them is among scanned_ids. A scanned row with no entry was rejected.
 *  - exhausted says that the source has nothing after the last scanned row. Only the source can say so: it is never
 *    worked out from the size of the batch. A batch with fewer rows than were asked for is valid and not exhausted (a
 *    source may hand out smaller batches, for instance to stay inside a memory budget); a batch with rows and
 *    exhausted = true is the last one. An empty batch (no scanned row) is valid only when it is exhausted, because
 *    otherwise the reader could not move on. A batch of rejected rows only (scanned_ids set, entries empty,
 *    exhausted = false) is valid and moves the cursor on.
 *  - scanned_to is the last scanned identifier, or after_id for an empty batch: where the next call continues from.
 *
 * A batch has no fixed maximum size here: how many rows were asked for is a fact of the reader (SourceWalk checks that
 * a batch holds no more). A batch that breaks any of the rules above raises SourceError::ORDER_BROKEN, a fixed safe
 * reason that carries none of the values. Nothing here reads the database, the clock or WordPress.
 *
 * What a batch holds is its own. A readonly array is not enough for that: a slot of the caller's array that is a PHP
 * reference (a list built with &$id or &$entry, or a variable bound to a slot) stays shared with the caller's variable
 * and with every copy of the array that is read back, so the caller could change a scanned identifier or an entry
 * of a finished batch afterwards. So the two lists are first checked exactly as they were given and then copied by value
 * into new arrays: the same values in the same order under the keys 0, 1, 2 ..., with no reference in any slot. A
 * reference in the caller's array is therefore accepted when its value is valid, and nothing the caller does with its
 * variables or its array afterwards, nor with an array it read back from the batch, reaches the batch. The Entry
 * objects themselves are shared: an Entry is final and readonly, so a shared handle cannot change.
 */
final class SourceBatch {

	/**
	 * Creates the batch; use create().
	 *
	 * @param int     $after_id    The cursor the batch continues from.
	 * @param int[]   $scanned_ids Every scanned row, strictly ascending, all greater than the cursor.
	 * @param Entry[] $entries     The accepted rows, strictly ascending, a subset of the scanned rows.
	 * @param bool    $exhausted   Whether the source has nothing after the last scanned row.
	 * @param int     $scanned_to  The last scanned identifier, the cursor for an empty batch.
	 */
	private function __construct(
		public readonly int $after_id,
		public readonly array $scanned_ids,
		public readonly array $entries,
		public readonly bool $exhausted,
		public readonly int $scanned_to,
	) {
	}

	/**
	 * Checks what a source returned and makes the batch. The lists are checked exactly as they were given (nothing is
	 * cast, sorted, filtered or re-indexed to make them pass) and then kept as independent copies of their values, with no
	 * PHP reference in any slot.
	 *
	 * @param int     $after_id    The cursor the batch continues from: the last scanned identifier before it, 0 at the start.
	 * @param int[]   $scanned_ids Every row scanned for this batch, accepted or not.
	 * @param Entry[] $entries     The accepted rows.
	 * @param bool    $exhausted   Whether the source has nothing after the last scanned row.
	 * @return self The batch.
	 * @throws InvalidArgumentException When the cursor is negative.
	 * @throws SourceError              When the identifiers or the entries break the rules, or an empty batch is not exhausted (ORDER_BROKEN).
	 */
	public static function create( int $after_id, array $scanned_ids, array $entries, bool $exhausted ): self {
		if ( $after_id < 0 ) {
			$error = new InvalidArgumentException( 'The cursor of a batch cannot be negative.' );

			throw $error;
		}

		if ( ! self::ids_are_sound( $after_id, $scanned_ids ) || ( array() === $scanned_ids && ! $exhausted ) || ! self::entries_are_sound( $scanned_ids, $entries ) ) {
			$error = SourceError::order_broken();

			throw $error;
		}

		$ids = array();

		foreach ( $scanned_ids as $id ) {
			$ids[] = $id;
		}

		$accepted = array();

		foreach ( $entries as $entry ) {
			$accepted[] = $entry;
		}

		$last = array_key_last( $ids );

		return new self( $after_id, $ids, $accepted, $exhausted, null === $last ? $after_id : $ids[ $last ] );
	}

	/**
	 * Whether the scanned identifiers are a real list of integers that rise strictly from above the cursor.
	 *
	 * @param int                     $after_id The cursor.
	 * @param array<array-key, mixed> $ids      The candidate identifiers.
	 */
	private static function ids_are_sound( int $after_id, array $ids ): bool {
		if ( ! array_is_list( $ids ) ) {
			return false;
		}

		$previous = $after_id;

		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id <= $previous ) {
				return false;
			}

			$previous = $id;
		}

		return true;
	}

	/**
	 * Whether the entries are a real list of Entry values with an identifier that rise strictly and are all among the
	 * scanned identifiers (which are already known to be a strictly ascending list). One pass over both lists: each entry
	 * has to meet its own scanned identifier ahead of the one before, so a repeat or a fall is a miss.
	 *
	 * @param array<array-key, mixed> $scanned The scanned identifiers, sound.
	 * @param array<array-key, mixed> $entries The candidate entries.
	 */
	private static function entries_are_sound( array $scanned, array $entries ): bool {
		if ( ! array_is_list( $entries ) ) {
			return false;
		}

		$count    = count( $scanned );
		$position = 0;

		foreach ( $entries as $entry ) {
			if ( ! $entry instanceof Entry || null === $entry->id ) {
				return false;
			}

			while ( $position < $count && $scanned[ $position ] < $entry->id ) {
				++$position;
			}

			if ( $position >= $count || $scanned[ $position ] !== $entry->id ) {
				return false;
			}

			++$position;
		}

		return true;
	}
}
