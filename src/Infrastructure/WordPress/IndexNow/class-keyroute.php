<?php
/**
 * Serves the key file that proves the site owns its host.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use Closure;
use MagneroSEO\Domain\IndexNow\Key;
use MagneroSEO\Domain\IndexNow\KeyVault;
use MagneroSEO\Domain\IndexNow\Origin;

/**
 * The virtual file the IndexNow protocol requires: a plain UTF-8 text file at "<home path><key>.txt" whose body is exactly the key. It is the one
 * public, protocol-required exception to "no key in any output": while it is served, the key is public by design (anybody who asks for that exact
 * address gets it, and that is how a search engine checks that the site owns the host), and it is not called confidential here. What stays private is
 * the stored copy (encrypted), every status, notice, log, tool answer and history row, and the secret store's own key.
 *
 * The route is read-only and writes no file. It answers only:
 *  - while the module is on and a key exists (otherwise the request goes on to WordPress and is a normal 404);
 *  - to GET and HEAD, on a front end page request;
 *  - for the exact current key at the exact path below the configured home path: the candidate is read from the raw request path (nothing is decoded
 *    or normalised, so a different case, a "..", an extra slash or a query-only difference is not the file), compared with the key in the
 *    configuration first by its reference (no decryption for any other ".txt" request) and then byte for byte with the decrypted key.
 * After a rotation the old path no longer matches: it is a 404 at once. The host of the request is never consulted; the location is the configured
 * home address's, so a forged Host header cannot make the product name any other host.
 */
final class KeyRoute {

	/**
	 * Creates the route. Nothing is read here.
	 *
	 * @param ConfigStore  $config The stored configuration (the options cache is enough: it is autoloaded).
	 * @param KeyVault     $vault  The encrypted key store.
	 * @param Closure      $home   Returns the configured home address (home_url( '/' )).
	 * @param Closure|null $finish Ends the request after an answer; exit when none is given (a test gives one).
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly KeyVault $vault,
		private readonly Closure $home,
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
	 * Answers a request for the current key file and ends the request, or does nothing at all. The cheapest checks come first: a request that is
	 * not a GET or HEAD of a path ending in ".txt" never reads a setting.
	 */
	public function serve(): void {
		if ( ! $this->is_front_request() ) {
			return;
		}

		$request = $this->request();

		if ( null === $request || ! in_array( $request['method'], array( 'GET', 'HEAD' ), true ) || ! str_ends_with( $request['path'], '.txt' ) ) {
			return;
		}

		$key = $this->key_of( $request['path'] );

		if ( null === $key ) {
			return;
		}

		$this->send( $key, 'HEAD' === $request['method'] );
		$this->end();
	}

	/**
	 * The key a request path asks for when it is the current key file, null for anything else.
	 *
	 * @param string $path The raw request path.
	 */
	public function key_of( string $path ): ?string {
		$config = $this->config->cached()['config'];

		if ( null === $config || ! $config->enabled || ! $config->has_key() ) {
			return null;
		}

		$origin = Origin::from_home( (string) ( $this->home )() );

		if ( null === $origin ) {
			return null;
		}

		$candidate = Key::candidate( $path, $origin->path );

		if ( null === $candidate || ! hash_equals( $config->key_ref, Key::ref( $candidate ) ) ) {
			return null;
		}

		$stored = $this->vault->read( false );

		return KeyVault::OPEN === $stored['state'] && null !== $stored['key'] && hash_equals( $stored['key'], $candidate ) ? $candidate : null;
	}

	/**
	 * Whether the request is a front end page view and not an admin, ajax, cron, REST or XML-RPC request.
	 */
	private function is_front_request(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return false;
		}

		return ! ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) );
	}

	/**
	 * The method and the path of the request exactly as the server got them (the part before the first "?"), or null when either is missing.
	 *
	 * @return array{method: string, path: string}|null
	 */
	private function request(): ?array {
		if ( ! isset( $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'] ) ) {
			return null;
		}

		$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) );
		$uri    = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );

		if ( ! is_string( $method ) || ! is_string( $uri ) ) {
			return null;
		}

		$mark = strpos( $uri, '?' );

		return array(
			'method' => $method,
			'path'   => false === $mark ? $uri : substr( $uri, 0, $mark ),
		);
	}

	/**
	 * Sends the answer: 200, the headers (when none went out yet) and the key as the whole body (none for HEAD).
	 *
	 * @param string $key  The key.
	 * @param bool   $head Whether the request is a HEAD.
	 */
	private function send( #[\SensitiveParameter] string $key, bool $head ): void {
		status_header( 200 );

		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=utf-8', true );
			header( 'Cache-Control: no-cache, max-age=0', true );
			header( 'X-Content-Type-Options: nosniff', true );
			header( 'X-Robots-Tag: noindex', true );
		}

		if ( ! $head ) {
			echo esc_html( $key );
		}
	}

	/**
	 * Ends the request after an answer.
	 */
	private function end(): void {
		if ( null !== $this->finish ) {
			( $this->finish )();

			return;
		}

		exit;
	}
}
