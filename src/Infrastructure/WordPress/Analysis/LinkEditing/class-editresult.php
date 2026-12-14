<?php
/**
 * What reading one body for a link change came to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\LinkEditing\Edit;

/**
 * The planned changes of one body, the occurrences that were found and left alone (with the reason, counted), the posts the new links point to, and
 * whether the changes outgrew what one post may have. A body that could not be read at all has a code instead and no changes.
 */
final class EditResult {

	/**
	 * Creates the result; the named constructors are the way in.
	 *
	 * @param array<int, Edit>   $edits   The planned changes in ascending order of offset.
	 * @param array<string, int> $skips   Occurrences that were found and not changed: reason => count.
	 * @param array<int, int>    $targets The posts the new links point to.
	 * @param bool               $over    Whether there are more changes than one post may have (the list holds the first ones only and must not be used).
	 * @param int                $matched Occurrences that were found, changed or not.
	 * @param string             $code    A Code word when the body could not be read, empty otherwise.
	 */
	private function __construct(
		public readonly array $edits,
		public readonly array $skips,
		public readonly array $targets,
		public readonly bool $over,
		public readonly int $matched,
		public readonly string $code,
	) {
	}

	/**
	 * A body that was read.
	 *
	 * @param array<int, Edit>   $edits   The planned changes.
	 * @param array<string, int> $skips   Occurrences that were found and not changed.
	 * @param array<int, int>    $targets The posts the new links point to.
	 * @param bool               $over    Whether there are more changes than one post may have.
	 * @param int                $matched Occurrences that were found.
	 */
	public static function read( array $edits, array $skips, array $targets, bool $over, int $matched ): self {
		return new self( $edits, $skips, array_values( array_unique( $targets ) ), $over, $matched, '' );
	}

	/**
	 * A body that could not be read.
	 *
	 * @param string $code A Code word.
	 */
	public static function refused( string $code ): self {
		return new self( array(), array(), array(), false, 0, $code );
	}
}
