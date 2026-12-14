<?php
/**
 * The contract of a sitemap source: an ordered stream of the objects of one kind, read in batches.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

/**
 * An ordered, resumable stream of the objects (posts of one type, terms of one taxonomy, users) that may belong in a
 * sitemap. It is a contract only: what the objects are, how they are read and what makes one of them an Entry (the
 * eligibility decision) belong to the adapter that implements it. Nothing in the contract knows WordPress.
 *
 * How the stream is read: by keyset, never by offset. A reader asks for the next batch after a cursor and gets the rows
 * whose identifier is greater than the cursor, in ascending order, and moves the cursor to the last row that was SCANNED
 * (accepted or not), so rows that are excluded or ineligible are passed over and the stream always moves forward. See
 * SourceBatch for the rules a batch has to keep and SourceWalk for the reader that checks them.
 *
 * What the contract does not promise: a stable snapshot. A source reads the store as it is at the time of each call, so
 * an object that changes behind the cursor is not seen again and one that appears ahead of it is seen. Whether the
 * counts, the bytes and the windows built from a stream still describe the store is for the code that plans and serves
 * them to find out; finishing a walk is not a claim that the store held still.
 */
interface Source {

	/**
	 * The identifier of the source, for the plan and for diagnostics: one stable, non-empty text per source, for example
	 * "posts:post", "terms:category" or "users". It only tells sources apart. Whether the kind it names is registered, what
	 * the address of its pages is and how it is served are not decided here and not checked here.
	 */
	public function key(): string;

	/**
	 * Reads the next batch: the rows of the source whose identifier is greater than $after_id, in ascending order, at most
	 * $limit of them.
	 *
	 * Rules of the call:
	 *  - $after_id is the last SCANNED identifier of the previous batch (0 at the start), not the last accepted one. The
	 *    batch echoes it as its own after_id.
	 *  - The batch scans at most $limit rows and lists every one of them in scanned_ids; those that are accepted are also
	 *    in entries. It may scan fewer than $limit, for example to stay inside a memory budget, and it must scan at least
	 *    one unless the source is exhausted: the cursor must be able to move.
	 *  - exhausted is true only when the source itself knows that nothing follows the last scanned row. The reader never
	 *    concludes it from a short batch.
	 *  - Every call is independent and the same call on the same store gives the same batch: the result does not depend on
	 *    how earlier batches were cut, and nothing is remembered between calls.
	 *  - A source that cannot read, cannot stay inside its memory, or finds the store in a state it cannot use raises a
	 *    SourceError (one of its fixed reasons). It does not fall back to anything else, return a partial batch to hide the
	 *    failure, retry quietly or swallow the failure: what it throws reaches the reader as it is.
	 *
	 * @param int $after_id The cursor: the last scanned identifier before this batch, at least 0.
	 * @param int $limit    The most rows the batch may scan, at least 1.
	 * @return SourceBatch The batch, with the invariants of SourceBatch::create().
	 * @throws SourceError When the source cannot give a batch it can stand behind.
	 */
	public function next( int $after_id, int $limit ): SourceBatch;
}
