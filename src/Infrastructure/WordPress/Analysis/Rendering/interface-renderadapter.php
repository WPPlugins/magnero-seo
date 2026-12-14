<?php
/**
 * One way of making the rendered HTML of a post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Rendering;

use WP_Post;

/**
 * An explicit, guarded adapter of one renderer: the standard one (WordPress blocks and shortcodes) or one builder. An adapter only turns the (already bounded) content of a post
 * into HTML. Everything around it is the job of ContentSource and RenderContext, which every adapter runs inside: the scoped globals, the signed-out visitor, the blocked HTTP
 * requests, the buffers, the re-entry guard, the bounds on what goes in and what comes out, the fall back to the saved text with a visible reason, and the provenance.
 *
 * An adapter never reads the whole meta of a post, never writes anything and never makes a request. It claims a post only when the post is built with its builder (a marker
 * that the builder itself writes), says by unavailable() why it cannot render here (the builder is not active, or the API it needs is not there) and may throw to say that it failed
 * (ContentSource turns it into a visible reason, never into a complete text).
 */
interface RenderAdapter {

	/**
	 * The id of the adapter, lower-case letters, digits and underscores: "standard", "elementor", "divi".
	 */
	public function id(): string;

	/**
	 * The version of the code of the adapter (it grows when what the adapter makes can change).
	 */
	public function version(): int;

	/**
	 * Whether the way the adapter uses the builder was checked against the builder's own source. An adapter that was not checked never makes a COMPLETE result: what it renders is
	 * reported as partial with the reason "builder_unverified" (the text is read, the score is made, but it is not called a full analysis of the builder's page).
	 */
	public function verified(): bool;

	/**
	 * The version text of the builder, "" when there is none (the standard renderer).
	 */
	public function provider(): string;

	/**
	 * Whether the post is rendered by this adapter (built with its builder).
	 *
	 * @param WP_Post $post The post.
	 */
	public function claims( WP_Post $post ): bool;

	/**
	 * Why the adapter cannot render this post here, or null when it can: a code of lower-case letters, digits and underscores.
	 *
	 * @param WP_Post $post    The post.
	 * @param string  $content The bounded content of the post.
	 */
	public function unavailable( WP_Post $post, string $content ): ?string;

	/**
	 * The HTML of the post, or null when this adapter produced nothing it can stand behind. It runs inside the render context.
	 *
	 * @param WP_Post $post    The post.
	 * @param string  $content The bounded content of the post.
	 */
	public function render( WP_Post $post, string $content ): ?string;
}
