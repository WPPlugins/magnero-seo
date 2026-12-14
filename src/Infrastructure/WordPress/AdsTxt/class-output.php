<?php
/**
 * Serves the ads.txt file at the root of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AdsTxt;

use Closure;
use MagneroSEO\Domain\AdsTxt\Content;
use MagneroSEO\Domain\AdsTxt\Response;
use MagneroSEO\Domain\AdsTxt\Settings;
use MagneroSEO\Domain\AdsTxt\Status;
use MagneroSEO\Infrastructure\WordPress\Tracking\Store;

/**
 * Hooks exactly one thing, the template redirect at priority 0 (before the theme, the canonical redirect and the 404 template), and answers ONE address: "/ads.txt" at the root of the site, GET and HEAD. Everything else is
 * left alone, cheapest check first: a request that is not a front end page view, whose method is not GET or HEAD, or whose path is not exactly that (the query is ignored, the case and a trailing slash are not) is never
 * answered, never reads a setting and never touches a header.
 *
 * What an answer is made of: the switch and the added lines are read through the options cache (autoloaded, strict: a document that is damaged or newer is "off"), the AdSense publisher ID is asked of the visitor
 * measurement (the closure the composition gives; a document of its own that cannot be read is "no ID"), and the file is made NOW from both (Content): nothing is remembered between requests, so a changed or removed ID
 * is never answered from an old copy. No line to serve (the switch is off, or neither an ID nor a line exists) means the request goes on to WordPress and is whatever WordPress makes of it. The status, the headers and the
 * body are the pure Response.
 *
 * The address is the root of the DOMAIN: a site whose address has a folder in it (a site in a sub folder, a site of a multisite network that lives in a path) does not own it and answers nothing, and every site of a
 * network with its own host (sub domains or mapped domains) answers its own host with its own settings, because the row is the row of the site the request is for. A file named ads.txt in the web root is answered by the web
 * server before WordPress runs, so this output is never reached for it; the product only reports that it found such a file (File) and never reads, changes or removes it.
 */
final class Output {

	/**
	 * The one address.
	 */
	public const PATH = '/ads.txt';

	/**
	 * Creates the output. Nothing is read or hooked here.
	 *
	 * @param Store        $settings  The store of the settings.
	 * @param Closure      $publisher Returns the saved AdSense publisher ID ("ca-pub-" and sixteen digits), or null for none.
	 * @param Closure      $home      Returns the configured home address (home_url( '/' )).
	 * @param Closure|null $finish    Ends the request after an answer was sent; null for the real exit. A test passes a closure that returns.
	 * @param File|null    $file      Checks whether a physical ads.txt file exists in the web root; when present, virtual output yields to it.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Closure(): (string|null) $publisher
	 * @phpstan-param Closure(): string $home
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Closure $publisher,
		private readonly Closure $home,
		private readonly ?Closure $finish = null,
		private readonly ?File $file = null,
	) {
	}

	/**
	 * Hooks the callback. Hooking it again changes nothing.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
	}

	/**
	 * Answers the address of the file and ends the request, or does nothing at all.
	 */
	public function serve(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return;
		}

		$request = self::request();

		if ( null === $request ) {
			return;
		}

		$response = $this->answer( $request['method'], $request['uri'], $request['etag'] );

		if ( null === $response ) {
			return;
		}

		$this->send( $response );

		if ( null !== $this->finish ) {
			( $this->finish )();

			return;
		}

		exit;
	}

	/**
	 * The answer for a request, or null when the request is not for the file or there is nothing to serve. No WordPress function is called here.
	 *
	 * @param string $method The request method.
	 * @param string $uri    The request target exactly as the server got it (the path and, perhaps, a query).
	 * @param string $etag   The If-None-Match header, the empty text for none.
	 * @return array{status: int, headers: array<string, string>, body: string}|null
	 */
	public function answer( string $method, string $uri, string $etag ): ?array {
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return null;
		}

		$mark = strpos( $uri, '?' );
		$path = false === $mark ? $uri : substr( $uri, 0, $mark );

		if ( self::PATH !== $path ) {
			return null;
		}

		$content = $this->content();

		return '' === $content ? null : Response::of( $method, $content, $etag );
	}

	/**
	 * The text of the file as it would be served now, the empty text when nothing is served (the switch is off, the site does not own the root of its domain, a physical ads.txt file exists, or there is no line).
	 */
	public function content(): string {
		$config = $this->settings->read( false )['doc'];

		if ( null === $config || ! $config->enabled() || ! Status::at_root( (string) ( $this->home )() ) || ( null !== $this->file && Status::FILE_PRESENT === $this->file->state() ) ) {
			return '';
		}

		$publisher = ( $this->publisher )();

		return Content::compose( is_string( $publisher ) ? $publisher : null, $config->extra() );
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
			// WordPress sends these two with the 404 it had decided on before this answer; the file is cacheable, so they must not stay.
			header_remove( 'Expires' );
			header_remove( 'Pragma' );

			foreach ( $response['headers'] as $name => $value ) {
				header( $name . ': ' . $value, true );
			}
		}

		if ( '' !== $response['body'] ) {
			echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The text/plain ads.txt document with nosniff, every line checked by Lines: HTML escaping would rewrite "&".
		}
	}
}
