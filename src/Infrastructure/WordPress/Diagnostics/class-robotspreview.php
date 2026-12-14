<?php
/**
 * The robots.txt that WordPress would generate right now, and the hint whether a physical file may hide it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use MagneroSEO\Infrastructure\WordPress\Sitemap\RobotsFile;

/**
 * Two facts that are NOT the served robots.txt and are never shown as if they were:
 *
 *  - generated(): the text of the virtual robots.txt as WordPress builds it (the default text of core, then every callback of the "robots_txt" filter, the product's own and
 *    the ones of other code, in the order the filter runs them). It is what a visitor gets only when the web server hands the request to WordPress. It is built here the way
 *    core's do_robots() builds it, without sending a header or printing anything, so it is a preview of the filter chain and says nothing about the web server.
 *  - physical_file_hint(): whether a robots.txt FILE exists in the folder of WordPress or the one above it (RobotsFile). A file the web server serves is served as it is and
 *    WordPress is never asked, so a virtual line cannot reach a visitor then. The hint cannot know the real document root, a CDN or a rewrite of the server: it is a heuristic
 *    and the screen says so; only a request to the real address (the served observation) shows what is served and, in the end, who served it is not known either.
 *
 * No filesystem path is ever returned: the hint is true, false or null (the folders could not be looked at).
 */
final class RobotsPreview {

	/**
	 * The text of the virtual robots.txt as WordPress generates it now.
	 */
	public function generated(): string {
		$public  = (bool) get_option( 'blog_public' );
		$output  = "User-agent: *\n";
		$output .= 'Disallow: ' . (string) wp_parse_url( admin_url(), PHP_URL_PATH ) . "\n";
		$output .= 'Allow: ' . (string) wp_parse_url( admin_url( 'admin-ajax.php' ), PHP_URL_PATH ) . "\n";

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- robots_txt is the WordPress core filter that do_robots() applies to the text of the virtual robots.txt; it is applied here with the same two arguments to show what WordPress would serve, so its name must not be prefixed.
		$text = apply_filters( 'robots_txt', $output, $public );

		return is_string( $text ) ? $text : $output;
	}

	/**
	 * Whether a robots.txt file exists next to WordPress: true, false, or null when the folders could not be looked at.
	 */
	public function physical_file_hint(): ?bool {
		return RobotsFile::exists();
	}
}
