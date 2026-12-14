<?php
/**
 * One kind of stored document the migration walks.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Migration;

use MagneroSEO\Domain\VersionDecision;

/**
 * One kind of stored document the migration walks: the site settings, the post rows, the term rows.
 *
 * A stage reads in ascending cursor order and writes with compare-and-swap: replace() changes a record only
 * while it still holds what next()/find() returned. Nothing here knows about the checkpoint or the lock.
 */
interface Stage {

	/**
	 * The record was replaced.
	 */
	public const APPLIED = 'applied';

	/**
	 * The record changed since it was read; nothing was written and a fresh read may decide again.
	 */
	public const CONFLICT = 'conflict';

	/**
	 * The write did not happen although the record was unchanged (storage error); nothing was written.
	 */
	public const FAILED = 'failed';

	/**
	 * A short, stable name used in the checkpoint ("settings", "posts", "terms").
	 */
	public function name(): string;

	/**
	 * At most $limit records with a cursor greater than $cursor, ascending.
	 *
	 * @param int $cursor Position after which to read.
	 * @param int $limit  Maximum number of records.
	 * @return Record[]
	 */
	public function next( int $cursor, int $limit ): array;

	/**
	 * The record at exactly this cursor, or null when it is gone.
	 *
	 * @param int $cursor Exact position of the record.
	 */
	public function find( int $cursor ): ?Record;

	/**
	 * Decides what to do with one stored value.
	 *
	 * @param mixed $value Stored value, already decoded.
	 */
	public function evaluate( mixed $value ): VersionDecision;

	/**
	 * Replaces $record by $converted only while it is unchanged. An empty array removes the record.
	 *
	 * @param Record                  $record    The record as it was read.
	 * @param array<array-key, mixed> $converted Converted value to store; an empty array removes the record.
	 * @return self::APPLIED|self::CONFLICT|self::FAILED
	 */
	public function replace( Record $record, array $converted ): string;
}
