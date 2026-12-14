<?php
/**
 * Whether the request is an ordinary page of the public front end that Magnero SEO owns the head of.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use MagneroSEO\Infrastructure\WordPress\HeadOutput;
use WP_Query;

/**
 * The one gate every front end output of the technical module asks, so that no output of it touches the admin, a REST call, an AJAX call, a feed, a preview, an embed, the
 * robots.txt, a trackback or a command line run, and none of them runs where another full SEO plugin owns the head (HeadOutput::should_run(), the same answer the head, the
 * schema and the social tags ask). It reads the query that WordPress already built; it sends no request, reads no option of its own and writes nothing.
 */
final class FrontGate {

	/**
	 * Creates the gate.
	 *
	 * @param HeadOutput $head The shared head output, which decides who owns the head.
	 */
	public function __construct( private readonly HeadOutput $head ) {
	}

	/**
	 * Whether this request is an ordinary HTML page of the front end and Magnero SEO owns its head.
	 */
	public function html_page(): bool {
		global $wp_query;

		// The head's own answer first: it is false in the admin and before the main query exists, which is also what the conditional tags below need.
		if ( ! $this->head->should_run() || ! $wp_query instanceof WP_Query ) {
			return false;
		}

		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) ) {
			return false;
		}

		return ! ( is_feed() || is_robots() || is_embed() || is_trackback() || is_preview() );
	}

	/**
	 * Whether the request is a read of a page: GET or HEAD, and nothing else. A redirect or a header is never made for a request that changes something.
	 */
	public function read_request(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		return 'GET' === $method || 'HEAD' === $method;
	}
}
