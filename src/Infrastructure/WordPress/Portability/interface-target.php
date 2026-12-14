<?php
/**
 * One kind of thing an operation writes to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Item;

/**
 * The part of the engine that knows one kind of target (the SEO document of a post or a term, a focus document, the typed schema document of a post, a
 * redirect rule, a settings document). The engine owns the operation, the claims and the states; a target only reads and writes its own rows, with
 * exact compare-and-swap, and answers with a WriteResult. It never throws: a failure is a status word.
 *
 * Every write method is given the fence of the batch that holds the item (see FencedSql). A target that can put the fence into its own statement does;
 * a target that writes through a service it does not own checks the fence once, right before the call, and says so in its class comment.
 *
 * @phpstan-import-type Fence from FencedSql
 */
interface Target {

	/**
	 * The values the target holds right now, fresh from the database, for the fields of an item.
	 *
	 * @param Item $item The item (its object, its key and its field names are read; nothing is written).
	 * @return array{status: string, code: string, values: array<string, mixed>} STATUS "ok" with the value of every field of the item (null for a field that is not set), or "blocked" with a Code word (the object is gone, not supported, or its document cannot be read or written safely).
	 */
	public function snapshot( Item $item ): array;

	/**
	 * Whether the item can be written at all in the form it was planned, judged BEFORE anything is journalled or claimed: every value after is one the
	 * schema of the target accepts exactly as it is (nothing would be changed on its way in), and the object and its document are ones that can be
	 * written (it exists, it is of a supported type, its document is a version this build writes, there is one row where one belongs).
	 *
	 * @param Item $item The item.
	 * @return string The Code word of the problem, empty when the item can be written.
	 */
	public function validate( Item $item ): string;

	/**
	 * Writes the values after of the item, only while the fields hold the values before.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function apply( Item $item, array $fence ): WriteResult;

	/**
	 * Takes back what the operation wrote: every field that still holds exactly the value this operation wrote goes back to the value before; a field
	 * that holds anything else is left alone and reported as a conflict.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function rollback( Item $item, array $fence ): WriteResult;

	/**
	 * Judges an item that a run claimed and never settled, from the stored values alone: written (they are the values after), not written (they are the
	 * values before) or ambiguous (anything else). Nothing is written.
	 *
	 * @param Item $item The item.
	 */
	public function recover( Item $item ): WriteResult;
}
