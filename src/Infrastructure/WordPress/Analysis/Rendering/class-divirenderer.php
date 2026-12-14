<?php
/**
 * The render of a page built with the Divi builder.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Rendering;

use WP_Block_Type_Registry;
use WP_Post;

/**
 * ADM-10. The Divi builder has two storage models and no single renderer to call, so this adapter calls none of Divi's own functions:
 *
 *  - Divi 4 keeps the page as shortcodes ("[et_pb_section ...]") in the content of the post, and the page is made by expanding them. The standard blocks-and-shortcodes render
 *    makes the same page when (and only when) Divi has registered its shortcodes in the running request. Divi registers them for a page view, the editor and its Ajax calls; in
 *    a cron run or on the command line it may not have, and then the shortcodes stay in the text. The adapter checks that the shortcode "et_pb_section" exists before it
 *    renders such a post (otherwise: "divi_framework_not_loaded"), and ContentSource finds the tags that stayed unresolved afterwards (a partial result with the reason
 *    "unresolved_shortcodes").
 *  - Divi 5 keeps the page as blocks ("<!-- wp:divi/... -->"). They render with do_blocks() when the block types of Divi are registered; the adapter checks that at least one
 *    block type whose name starts with "divi/" is registered (otherwise "divi_blocks_not_registered").
 *
 * It claims a post whose meta "_et_pb_use_builder" is "on" (the marker Divi writes; the single read of that one key is the only meta this class reads itself: the ordinary read of
 * WordPress, answered from measured rows in a batch of the content analysis, and loading the meta of that one post into the cache outside a batch). The conditional display of
 * Divi modules (rules on the visitor, the device or the date), dynamic content fields and the library items are decided by Divi at run time: nothing here claims to know them.
 *
 * This was written from the public documentation of the two storage models, NOT checked against the source of Divi: no copy of Divi is available in this development
 * environment. So verified() is false: a text rendered by this adapter is reported as partial with the reason "builder_unverified" (read and scored, never called a complete
 * analysis of a Divi page), and nothing says that Divi renders in a cron run or on the command line as it does on a page view.
 */
final class DiviRenderer implements RenderAdapter {

	public const VERSION = 1;

	/**
	 * The id of the adapter.
	 */
	public function id(): string {
		return 'divi';
	}

	/**
	 * The version of the code of the adapter.
	 */
	public function version(): int {
		return self::VERSION;
	}

	/**
	 * Not checked against the source of Divi (see the class): never a complete result.
	 */
	public function verified(): bool {
		return false;
	}

	/**
	 * The version text of Divi, empty when none of its version constants is defined.
	 */
	public function provider(): string {
		foreach ( array( 'ET_BUILDER_PRODUCT_VERSION', 'ET_BUILDER_VERSION', 'ET_CORE_VERSION' ) as $name ) {
			if ( defined( $name ) ) {
				return (string) constant( $name );
			}
		}

		return '';
	}

	/**
	 * Whether the post is built with Divi (its marker meta).
	 *
	 * @param WP_Post $post The post.
	 */
	public function claims( WP_Post $post ): bool {
		return 'on' === get_post_meta( (int) $post->ID, '_et_pb_use_builder', true );
	}

	/**
	 * Why the page cannot be rendered here, or null: the shortcodes or the blocks that the content is made of are not registered in this request.
	 *
	 * @param WP_Post $post    The post.
	 * @param string  $content The bounded content of the post.
	 */
	public function unavailable( WP_Post $post, string $content ): ?string {
		if ( str_contains( $content, '[et_pb_' ) && ! shortcode_exists( 'et_pb_section' ) ) {
			return 'divi_framework_not_loaded';
		}

		if ( str_contains( $content, '<!-- wp:divi/' ) && ! $this->has_blocks() ) {
			return 'divi_blocks_not_registered';
		}

		return null;
	}

	/**
	 * The HTML of the page: the blocks and the shortcodes of the content expanded (see the class for what that means for Divi).
	 *
	 * @param WP_Post $post    The post.
	 * @param string  $content The bounded content of the post.
	 */
	public function render( WP_Post $post, string $content ): string {
		return do_shortcode( shortcode_unautop( wpautop( do_blocks( $content ) ) ) );
	}

	/**
	 * Whether a block type of Divi (a name that starts with "divi/") is registered.
	 */
	private function has_blocks(): bool {
		foreach ( array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $name ) {
			if ( str_starts_with( (string) $name, 'divi/' ) ) {
				return true;
			}
		}

		return false;
	}
}
