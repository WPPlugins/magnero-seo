<?php
/**
 * Serves the llms.txt guide at the root of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AIVisibility;

use Closure;
use MagneroSEO\Domain\AIVisibility\LlmsResponse;
use MagneroSEO\Domain\AIVisibility\Settings;
use MagneroSEO\Infrastructure\WordPress\AI\Store;

/**
 * Hooks exactly one thing, the template redirect at priority 0 (before the theme, the canonical redirect and the 404 template), and answers ONE address: "/llms.txt" at the root of the site, GET and HEAD. Everything
 * else is left alone, cheapest check first: a request that is not a front end page view, whose target is not exactly that path (the query is ignored, the case is not), or whose settings do not say the guide is on (module
 * on, guide on, at least one group chosen) is never answered, never reads a post and never touches a header, so while the module is off the address is whatever WordPress makes of it (a 404).
 *
 * What an answer is made of: the settings are read through the options cache (autoloaded, strict: a document that is damaged or newer is "off"), the guide is built NOW from what is public now (LlmsGuide: nothing is
 * remembered between requests, so a page that became private, protected or noindex is never named from an old copy), and the decision of the status, the headers and the body is the pure LlmsResponse (a ready guide is 200
 * as plain text with an ETag and "Cache-Control: no-cache", 304 when the ETag matches, 404 for a site that is not public, 503 with "Retry-After" and no cache for anything the guide could not be made from). The text is
 * written as it is: it is plain text that a browser is told never to sniff (so it can never run as markup), and every value of the site in it was escaped for Markdown by LlmsDocument.
 *
 * A file named llms.txt in the web root is answered by the web server before WordPress runs, so this output is never reached for it; the product only reports that it found such a file (LlmsFile) and does not
 * claim a served virtual guide when it cannot tell.
 */
final class LlmsOutput {

	/**
	 * The one address.
	 */
	public const PATH = '/llms.txt';

	/**
	 * Creates the output. Nothing is read or hooked here.
	 *
	 * @param Store        $settings  The store of the settings.
	 * @param LlmsGuide    $guide     The builder of the guide.
	 * @param Closure      $site_name Returns the name of the site.
	 * @param Closure|null $finish    Ends the request after an answer was sent; null for the real exit. A verification passes a closure that returns.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Closure(): string $site_name
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly LlmsGuide $guide,
		private readonly Closure $site_name,
		private readonly ?Closure $finish = null,
	) {
	}

	/**
	 * Hooks the callback. Hooking it again changes nothing.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
	}

	/**
	 * Answers the guide's address and ends the request, or does nothing at all.
	 */
	public function serve(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return;
		}

		$request = self::request();

		if ( null === $request || self::PATH !== wp_parse_url( $request['uri'], PHP_URL_PATH ) ) {
			return;
		}

		$config = $this->settings->read( false )['doc'];

		if ( null === $config || ! $config->llms_ready() ) {
			return;
		}

		if ( ! in_array( strtoupper( $request['method'] ), array( 'GET', 'HEAD' ), true ) ) {
			$response = LlmsResponse::of( $request['method'], '', '', '' );
		} else {
			$guide    = $this->guide->build( $config, ( $this->site_name )() );
			$response = LlmsResponse::of( $request['method'], $guide['state'], $guide['text'], $request['etag'] );
		}

		$this->send( $response );

		if ( null !== $this->finish ) {
			( $this->finish )();

			return;
		}

		exit;
	}

	/**
	 * The method, the target and the If-None-Match header of the request, exactly as the server got them, or null when the method or the target is missing.
	 *
	 * @return array{method: string, uri: string, etag: string}|null
	 */
	private static function request(): ?array {
		if ( ! isset( $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'] ) ) {
			return null;
		}

		$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) );
		$uri    = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		$etag   = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) : '';

		if ( ! is_string( $method ) || ! is_string( $uri ) || ! is_string( $etag ) ) {
			return null;
		}

		return array(
			'method' => $method,
			'uri'    => $uri,
			'etag'   => $etag,
		);
	}

	/**
	 * Sends a decided answer: the status, the headers (when none went out yet) and the body.
	 *
	 * @param array{status: int, headers: array<string, string>, body: string} $response The answer.
	 */
	private function send( array $response ): void {
		status_header( $response['status'] );

		if ( ! headers_sent() ) {
			foreach ( $response['headers'] as $name => $value ) {
				header( $name . ': ' . $value, true );
			}
		}

		if ( '' !== $response['body'] ) {
			echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The text/plain llms.txt document with nosniff, values Markdown-escaped: HTML escaping would rewrite "&" in its URLs.
		}
	}
}
