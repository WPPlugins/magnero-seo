<?php
/**
 * The transport that sends through the WordPress HTTP API.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http;

use Closure;
use Traversable;

/**
 * Sends a request with wp_remote_request() and answers a Response. It sets what a request of the product always has: the certificate is verified,
 * redirects are not followed (a redirect is an error), the address must pass WordPress's own check of unsafe addresses, the wait is the request's
 * (at most 20 seconds), the response is cut at the cap plus one byte (so a body over the cap is noticed, never read whole) and the user agent
 * names the product only (the default one would hand the site address to the other server). It judges nothing about the address: the guard in
 * front of it does. A closure can stand in for wp_remote_request() so that a test sees the arguments without a network.
 */
final class WordPressTransport implements Transport {

	/**
	 * Creates the transport.
	 *
	 * @param Closure|null $dispatch Takes the address and the arguments and returns what wp_remote_request() returns; wp_remote_request() when none is given.
	 */
	public function __construct( private readonly ?Closure $dispatch = null ) {
	}

	/**
	 * Sends the request.
	 *
	 * @param Request $request The request.
	 */
	public function send( Request $request ): Response {
		$args = array(
			'method'              => $request->method,
			'timeout'             => $request->timeout,
			'redirection'         => 0,
			'sslverify'           => true,
			'reject_unsafe_urls'  => true,
			'limit_response_size' => $request->max_bytes + 1,
			'decompress'          => true,
			'httpversion'         => '1.1',
			'user-agent'          => 'Magnero-SEO',
			'headers'             => array_merge( array( 'Accept' => 'application/json' ), $request->headers ),
		);

		if ( 'POST' === $request->method ) {
			$args['body'] = $request->body;
		}

		return self::normalize( null === $this->dispatch ? wp_remote_request( $request->url, $args ) : ( $this->dispatch )( $request->url, $args ) );
	}

	/**
	 * Turns what wp_remote_request() returns into a Response: an error object or anything that is not a response array is a transport failure.
	 *
	 * @param mixed $raw What the dispatch returned.
	 */
	public static function normalize( mixed $raw ): Response {
		if ( ! is_array( $raw ) || ! is_array( $raw['response'] ?? null ) || ! is_int( $raw['response']['code'] ?? null ) ) {
			return Response::failed( Response::TRANSPORT );
		}

		$headers = $raw['headers'] ?? array();
		$all     = is_array( $headers ) ? $headers : ( $headers instanceof Traversable ? iterator_to_array( $headers ) : array() );
		$kept    = array();

		foreach ( $all as $name => $value ) {
			if ( is_string( $name ) && 'retry-after' === strtolower( $name ) && is_string( $value ) && 1 === preg_match( '/^\d{1,6}$/D', $value ) ) {
				$kept['retry-after'] = $value;
			}
		}

		return new Response( $raw['response']['code'], is_string( $raw['body'] ?? null ) ? $raw['body'] : '', $kept );
	}
}
