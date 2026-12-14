<?php
/**
 * The standard render: the blocks and the shortcodes of WordPress.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Rendering;

use WP_Post;

/**
 * ANA-02. Makes the HTML of a post the way WordPress makes it for the content of a page, in the same order and with the same functions that WordPress itself registers for the
 * filter "the_content" (checked in wp-includes/default-filters.php of the WordPress this plugin is developed against): do_blocks() renders the blocks, wpautop() makes the
 * paragraphs of text that has none, shortcode_unautop() takes them away around a shortcode that stands alone, and do_shortcode() expands the shortcodes. Nothing else of the
 * filter is applied, on purpose:
 *
 *  - "the_content" is a display filter that every plugin hooks (a table of contents, share buttons, advertising, related posts, a block that WordPress inserts by a block
 *    hook): applying the whole chain would make the result depend on plugins that are not part of the content and could print into it. The standard adapter is the content
 *    that the author wrote, blocks and shortcodes expanded; what a plugin adds around it on a page view is not in it, and this is said here, not hidden;
 *  - the character texturizing, the smilies and the lazy-loading attributes change no word of a text and no link or image, and are left out.
 *
 * It claims every post (it is the adapter of last resort and of every post that no builder claims), is always available and was checked against the WordPress source. Its
 * result is complete (coverage "full") unless ContentSource finds something missing: an unresolved shortcode, a text that was cut for size, a failed render.
 *
 * What "full" means here, and what it does not. It means: the blocks and the shortcodes of the content were expanded, as a visitor, in the context that RenderContext makes of a
 * page of this post (the post is the main query, the conditional tags answer for it, the side of the site is the front end), with no request to any address. It does NOT mean a
 * page view: no theme template ran, the head and the footer did not run, the request variables are those of the request that is running (a cron run, a command, a REST call, an
 * administration request), the filter "the_content" was not applied, and a callback that reads a request variable, a cookie or the time can print something else on a page
 * view. A rendering that depends on those is not detected as missing.
 */
final class StandardRenderer implements RenderAdapter {

	public const VERSION = 1;

	/**
	 * The id of the adapter.
	 */
	public function id(): string {
		return 'standard';
	}

	/**
	 * The version of the code of the adapter.
	 */
	public function version(): int {
		return self::VERSION;
	}

	/**
	 * Checked against the WordPress source (the functions and their order), so complete results are allowed.
	 */
	public function verified(): bool {
		return true;
	}

	/**
	 * There is no builder.
	 */
	public function provider(): string {
		return '';
	}

	/**
	 * Every post that no builder claimed.
	 *
	 * @param WP_Post $post The post.
	 */
	public function claims( WP_Post $post ): bool {
		return true;
	}

	/**
	 * It needs the four functions of WordPress; they are core functions, so only a very old or a stripped WordPress lacks them.
	 *
	 * @param WP_Post $post    The post.
	 * @param string  $content The bounded content of the post.
	 */
	public function unavailable( WP_Post $post, string $content ): ?string {
		foreach ( array( 'do_blocks', 'wpautop', 'shortcode_unautop', 'do_shortcode' ) as $function ) {
			if ( ! function_exists( $function ) ) {
				return 'renderer_missing';
			}
		}

		return null;
	}

	/**
	 * The blocks, the paragraphs and the shortcodes of the content.
	 *
	 * @param WP_Post $post    The post.
	 * @param string  $content The bounded content of the post.
	 */
	public function render( WP_Post $post, string $content ): string {
		return do_shortcode( shortcode_unautop( wpautop( do_blocks( $content ) ) ) );
	}
}
