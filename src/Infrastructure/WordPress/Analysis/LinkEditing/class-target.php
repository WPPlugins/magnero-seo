<?php
/**
 * A post that may be linked to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

/**
 * The answer of TargetPolicy for a post that passed every check: its ID, the address a link to it is written with, and its title as a person reads it.
 */
final class Target {

	/**
	 * Creates the target.
	 *
	 * @param int    $id    Post ID.
	 * @param string $url   The absolute address of page one of the post.
	 * @param string $title Plain title, empty when the post has none.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $url,
		public readonly string $title,
	) {
	}
}
