<?php
/**
 * One phrase that may become a link, with everything the editor needs to write it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

/**
 * A phrase, the address it links to (already checked: the target is eligible), the post that address belongs to, whether case matters and how many
 * links the phrase may add to one body. Jobs are tried in the order they are given: that order is the priority when two phrases overlap and are
 * equally long.
 */
final class InsertJob {

	/**
	 * Creates the job.
	 *
	 * @param string $phrase    The phrase, cleaned.
	 * @param string $url       The address written into the link (decoded form; the editor encodes it).
	 * @param int    $target    The post the address belongs to.
	 * @param bool   $sensitive Whether case matters.
	 * @param int    $limit     Most links this phrase may add to one body.
	 */
	public function __construct(
		public readonly string $phrase,
		public readonly string $url,
		public readonly int $target,
		public readonly bool $sensitive,
		public readonly int $limit,
	) {
	}
}
