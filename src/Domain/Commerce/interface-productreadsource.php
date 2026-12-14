<?php
/**
 * Port to a shop plugin that tells a known exclusion from an unreadable product.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

use Closure;

/**
 * A ProductSource that can also say why it has no facts. facts() keeps its old answers (the facts, or null for every kind of absence);
 * read_facts() classifies the same read as known, excluded for a closed reason, or unavailable.
 */
interface ProductReadSource extends ProductSource {

	/**
	 * The typed outcome of one read of a product.
	 *
	 * @param int     $post_id The ID of the product post.
	 * @param bool    $reviews Whether the ratings and the written reviews are read as well; false reads none of them.
	 * @param Closure $allow   Asked before and after every call into the shop plugin; the read may continue only while it answers the literal true (that is the origin's own check, not a permission).
	 */
	public function read_facts( int $post_id, bool $reviews, Closure $allow ): ProductRead;
}
