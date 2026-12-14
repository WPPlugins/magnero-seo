<?php
/**
 * The reader of a sitemap source: a lazy stream of its accepted entries over a range of identifiers.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use Generator;
use InvalidArgumentException;

/**
 * Walks a Source batch after batch by keyset and yields the accepted entries of a range of identifiers, one at a time.
 *
 * The range is (after, last]: only entries whose identifier is greater than $after_id and not greater than $last_id are
 * yielded, in ascending order, however many rows a batch scanned beyond $last_id. The walk starts at the cursor $after_id
 * and, after every batch, moves it to the last SCANNED identifier of that batch (SourceBatch::$scanned_to), so a batch of
 * rejected rows moves it forward like any other and the walk always makes progress; no offset is used, nothing is
 * retried and no sum is made of an identifier (PHP_INT_MAX is a real identifier and cannot overflow).
 *
 * It stops when the source says it is exhausted or when the cursor has reached $last_id, whichever comes first, and it
 * never asks the source for anything when the range is empty ($after_id equal to $last_id). It does not infer the end from
 * the size of a batch: a short batch that is not exhausted is simply followed by the next one.
 *
 * What it checks on every batch BEFORE it yields anything from it: the batch continues from exactly the cursor that was
 * asked and does not hold more scanned rows than the limit that was asked ($batch). Everything else a batch has to keep is
 * guaranteed by the way SourceBatch is made and is relied on. A batch that fails the checks raises
 * SourceError::ORDER_BROKEN; an error the source raises itself reaches the caller as it is, and neither is retried or
 * swallowed.
 *
 * It is lazy and keeps one batch at a time: the batch before is released before the next one is asked for, and when the
 * caller stops taking entries no further batch is read. It builds no list of the whole source, of the entries or of the
 * rejected rows.
 *
 * What it does not do: it makes no snapshot of the store and does not check counts, bytes or windows against anything.
 * A finished walk says that the source was read to the end of the range as the store was at the time of each call, not
 * that the store held still meanwhile.
 */
final class SourceWalk {

	/**
	 * The accepted entries of a source in the range (after, last], lazily, in ascending identifier order.
	 *
	 * The arguments are checked at once, when this method is called, not when the stream is first read.
	 *
	 * @param Source $source   The source to read.
	 * @param int    $after_id The cursor to start from: only identifiers above it are read, at least 0.
	 * @param int    $last_id  The last identifier of the range, not below $after_id; PHP_INT_MAX for no upper end.
	 * @param int    $batch    The most rows asked of the source in one call, at least 1 (a database batch, not a protocol limit).
	 * @return Generator<int, Entry, mixed, void> The accepted entries.
	 * @throws InvalidArgumentException When the cursor is negative, the last identifier is below it or the batch is below 1.
	 * @throws SourceError              While the stream is read: when a batch breaks the contract, or when the source raises it (it reaches the caller as it is).
	 */
	public static function entries( Source $source, int $after_id = 0, int $last_id = PHP_INT_MAX, int $batch = 500 ): Generator {
		if ( $after_id < 0 || $last_id < $after_id || $batch < 1 ) {
			$error = new InvalidArgumentException( 'A walk needs a cursor of at least 0, a last identifier not below it and a batch of at least 1.' );

			throw $error;
		}

		return self::walk( $source, $after_id, $last_id, $batch );
	}

	/**
	 * The stream itself; the arguments are already checked.
	 *
	 * @param Source $source   The source to read.
	 * @param int    $after_id The cursor to start from.
	 * @param int    $last_id  The last identifier of the range.
	 * @param int    $batch    The most rows asked of the source in one call.
	 * @return Generator<int, Entry, mixed, void> The accepted entries.
	 * @throws SourceError When a batch continues from another cursor or holds more rows than were asked for.
	 */
	private static function walk( Source $source, int $after_id, int $last_id, int $batch ): Generator {
		$cursor = $after_id;

		while ( $cursor < $last_id ) {
			$result = $source->next( $cursor, $batch );

			if ( $result->after_id !== $cursor || count( $result->scanned_ids ) > $batch ) {
				$error = SourceError::order_broken();

				throw $error;
			}

			foreach ( $result->entries as $entry ) {
				if ( $entry->id > $last_id ) {
					break;
				}

				yield $entry;
			}

			if ( $result->exhausted || $result->scanned_to >= $last_id ) {
				return;
			}

			$cursor = $result->scanned_to;

			unset( $result );
		}
	}
}
