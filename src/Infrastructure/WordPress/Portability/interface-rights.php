<?php
/**
 * The questions about who may write what that the engine asks.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Item;

/**
 * The two questions of the engine, as one seam: whether a person may run an operation of a kind at all, and whether a person may write one item (the
 * right on that very post or term is WordPress's own edit_post or edit_term, asked of the person the run is made for, at the moment of the write and
 * again at a rollback; a permission of the role policy never stands in for it). ObjectRights answers them with the real WordPress rights; a test answers
 * them with a recording stand-in.
 */
interface Rights {

	/**
	 * Whether the person may run (preview, confirm, resume, cancel, roll back) operations of a kind. The rights are read live and the readers of other plugins run while they are read, so
	 * the answer is not a pure function of the arguments: a caller that asks again after a read gets a new answer, not the first one.
	 *
	 * @param string $kind    An Operation kind.
	 * @param int    $user_id The user ID.
	 *
	 * @phpstan-impure
	 */
	public function may_run( string $kind, int $user_id ): bool;

	/**
	 * Whether the person may act on an operation that somebody made: its owner, or an administrator (manage_options). A person who is neither never
	 * confirms, resumes, cancels, rolls back or reads another person's operation, whatever else they may do.
	 *
	 * @param int $owner   The user ID that asked for the preview.
	 * @param int $user_id The user ID that asks.
	 */
	public function may_manage( int $owner, int $user_id ): bool;

	/**
	 * Why the person may not write an item: a Code word (forbidden, object missing, not supported), empty when allowed.
	 *
	 * @param Item $item    The item.
	 * @param int  $user_id The user ID the run is made for.
	 */
	public function refusal( Item $item, int $user_id ): string;
}
