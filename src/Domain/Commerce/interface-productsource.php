<?php
/**
 * Port to a shop plugin that has products.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

/**
 * What the commerce module asks of a shop plugin: whether it is there, which post type its products are, and the facts of one
 * product. The adapter owns every call to the shop plugin; the domain owns every decision about what is valid and what is written.
 * An adapter reads products only through the plugin's own product functions, never an order, a customer or a table of the shop,
 * and it never changes anything.
 */
interface ProductSource {

	/**
	 * The id of the shop plugin: one of the Dependency ids.
	 */
	public function provider(): string;

	/**
	 * The post type of the products of this shop plugin.
	 */
	public function post_type(): string;

	/**
	 * Whether the shop plugin is loaded and answers now. While it is not, facts() answers null without calling it.
	 */
	public function is_available(): bool;

	/**
	 * The facts of one product, or null when the plugin is not available, the post is no product of this plugin or the product has no valid name.
	 *
	 * @param int  $post_id The ID of the product post.
	 * @param bool $reviews Whether the ratings and the written reviews are read as well; false reads none of them.
	 */
	public function facts( int $post_id, bool $reviews ): ?ProductFacts;
}
