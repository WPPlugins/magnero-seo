<?php
/**
 * The pinned transport on the WordPress HTTP API.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http\Crawler;

use MagneroSEO\Domain\Crawler\IpRules;
use MagneroSEO\Domain\Crawler\Limits;
use MagneroSEO\Domain\Crawler\Reason;
use MagneroSEO\Domain\Crawler\Target;
use Throwable;
use Traversable;
use WP_Error;

/**
 * Sends one request with wp_remote_request() (the WordPress HTTP API, so the site's own HTTP settings such as a blocked-hosts list apply) and pins its
 * connection to the address it was given. For the length of that one call, and no longer (everything is removed in a finally block):
 *
 *  - one CurlPin for this invocation is hooked at three seams of the site, all at the highest priority (see CurlPin): the final request is inspected BEFORE
 *    the library chooses a transport ("requests-requests.before_request": the pin knows the checker's request by the mark that the filter below wrote into
 *    its arguments and that WordPress keeps in the bridge object of the request, not by the url the request holds at that moment, so a url that an earlier
 *    callback changed ends the request there, and so does anything that is not exactly the checker's request and any transport that is not the cURL one,
 *    all before a connection), the cURL handle is pinned ("http_api_curl") and pinned once more at the last callback before the run
 *    ("requests-curl.before_send"). The run that the library would repeat on its own after a write error or an unknown encoding is cut by an exception
 *    from a fourth callback, which the inspection registers on the Requests hook manager of THIS request only (not on the site);
 *  - "http_request_args" at the very last priority puts the request arguments of THIS request back to what the checker set: no redirect, the certificate
 *    verified, no cookie, no stream to a file, the checker's headers only (no Authorization, no Referer, no credential another plugin may have added), the
 *    user agent of the product; and it writes the mark of the invocation into them. WordPress's own "reject_unsafe_urls" check is deliberately NOT used: it
 *    resolves the host a second time with gethostbyname(), which knows IPv4 only (an IPv6-only host and every IPv6 address would be refused), it exempts
 *    the site's own host, and it is no pin. The address check that counts is the checker's own (HostResolver and IpRules, every address of the answer), and
 *    the connection goes to exactly the address it judged;
 *  - "https_ssl_verify" at the very last priority makes sure the certificate is verified for THIS request, whatever any other filter returned: the filter
 *    is applied by WordPress at the real send, so the guarantee is made where the library reads it, not only in an earlier look. WordPress applies it for
 *    this request right before it hands the request to the Requests library (class-wp-http.php:398 and 416), so it also tells the pin that the request is
 *    about to be handed over;
 *  - "pre_http_request" only watches (with the exact address, so an answer given to another request is not noted): another plugin that answers the request
 *    itself is not overridden (the lab's guard is such a filter), but its answer is never taken for a pinned request: a request whose pin did not run is
 *    answered "unsupported_transport", whatever came back.
 *
 * Nothing is global: no host is allowed for the whole site, no filter or action outlives the call (the pin is released and each registration removed by its
 * exact callback and priority in the finally block, so no other registration is touched), and a request for another address that happens during it is not
 * touched and not made to fail. When the pin cannot run (no cURL transport, a stream transport, a short-circuited request, a changed address), the answer
 * is "unsupported_transport" and the request that was never pinned is not repeated by any other means. Honest limit of the seam gate: it prevents a
 * non-cURL transport and a changed request only where the Requests library fires "requests.before_request" before it chooses its transport, WordPress maps
 * that hook to an action and the bridge object keeps the two properties the pin reads (all read in the local 7.1.3 source, nothing run; Capabilities
 * refuses a core where the bridge cannot be read). Where the gate did not run on a request that reaches the cURL handle, "http_api_curl" refuses it before
 * the handle runs; a request that reaches neither seam is answered "unsupported_transport" and thrown away, which is detection, not prevention.
 *
 * What it answers: the status, the Location, the content type and a Retry-After from the answer; the body from the CurlPin (bounded, decoded); a body that
 * was longer than the cap is cut and marked. A transfer the pin ended (body over the cap, deadline, headers over the limit) still has the status the server
 * already sent. After the request the address cURL really connected to is compared with the pinned one: a difference is "pin_failed" and the answer is
 * thrown away.
 */
final class WordPressPinnedTransport implements PinnedTransport {

	/**
	 * Longest Location header that is read, in bytes. Longer ones are cut: they are refused as addresses later anyway.
	 */
	private const LOCATION_BYTES = 8192;

	/**
	 * The response headers the diagnostics read, besides the ones above: every value of each is kept (see observed()), each at most VALUE_BYTES bytes.
	 */
	private const OBSERVED    = array( 'x-robots-tag', 'link' );
	private const VALUE_BYTES = 4096;

	/**
	 * The curl error numbers that are about the certificate or the secure connection.
	 */
	private const TLS_ERRORS = array( 35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91, 98 );

	/**
	 * The curl error numbers that are about the connection breaking.
	 */
	private const CONNECTION_ERRORS = array( 7, 52, 55, 56 );

	/**
	 * Why this server cannot make a pinned request to this address.
	 *
	 * @param Target $target The address.
	 */
	public function unsupported( Target $target ): string {
		return Capabilities::problem( $target );
	}

	/**
	 * Sends the request pinned to the address.
	 *
	 * @param Fetch  $fetch The request.
	 * @param string $ip    The public address to connect to.
	 */
	public function send( Fetch $fetch, string $ip ): FetchResponse {
		$problem = Capabilities::problem( $fetch->target );

		if ( '' !== $problem ) {
			return FetchResponse::failed( $problem );
		}

		if ( ! IpRules::is_public( $ip ) ) {
			return FetchResponse::failed( Reason::REASON_UNSAFE_ADDRESS );
		}

		$target = $fetch->target;
		$url    = $target->url();
		$pin    = new CurlPin( $url, $target->host, $target->port(), $ip, $fetch->max_bytes, $fetch->timeout, microtime( true ) + $fetch->timeout + 1.0, $fetch->method );
		$args   = self::arguments( $fetch );
		$short  = false;
		$bundle = ABSPATH . constant( 'WPINC' ) . '/certificates/ca-bundle.crt';

		// Put back, for THIS request only (the exact address, compared on every call), what must not be left to the filters of the site, and mark the
		// request: the mark travels with the arguments into the bridge object that WordPress builds for the request, which is how the pin tells this
		// invocation from every other request whatever url a callback hands over later. The three filters below run last (the highest priority) and are
		// removed in the finally block.
		$mark   = $pin->mark();
		$force  = static fn ( mixed $current, mixed $request_url = '' ): mixed => $request_url === $url ? array_merge( is_array( $current ) ? $current : array(), $args, array( CurlPin::MARK => $mark ) ) : $current;
		$verify = static function ( mixed $current, mixed $request_url = '' ) use ( $url, $bundle, $pin ): mixed {
			if ( $request_url !== $url ) {
				return $current;
			}

			// WordPress applies this filter for the request it is about to hand to the Requests library, right before it does.
			$pin->arm();

			// Verification is never switched off for the checker's request: a filter that returned false (or anything that is not a certificate file or "true")
			// is replaced by the certificate bundle of WordPress. This is applied at the real send, where the Requests library reads the answer.
			return true === $current || ( is_string( $current ) && '' !== $current ) ? $current : ( is_file( $bundle ) ? $bundle : true );
		};
		$watch  = static function ( mixed $pre, mixed $request_args = null, mixed $request_url = '' ) use ( $url, &$short ): mixed {
			unset( $request_args );

			// Only an answer given to THIS request counts (another request that happens meanwhile is not this one and does not set the flag).
			if ( $request_url === $url && false !== $pre ) {
				$short = true;
			}

			return $pre;
		};

		add_filter( 'http_request_args', $force, PHP_INT_MAX, 2 );
		add_filter( 'https_ssl_verify', $verify, PHP_INT_MAX, 2 );
		add_filter( 'pre_http_request', $watch, PHP_INT_MAX, 3 );
		add_action( 'requests-requests.before_request', array( $pin, 'before_request' ), PHP_INT_MAX, 5 );
		add_action( 'http_api_curl', array( $pin, 'hook' ), PHP_INT_MAX, 3 );
		add_action( 'requests-curl.before_send', array( $pin, 'reapply' ), PHP_INT_MAX, 1 );

		$raw    = null;
		$thrown = null;

		try {
			$raw = wp_remote_request( $url, $args );
		} catch ( Throwable $error ) {
			$thrown = $error;
		} finally {
			// The pin first: from here on every callback of it does nothing, including the one that the inspection registered on the hook manager of the
			// request (which cannot be unregistered and goes away with the request). Then each registration of this call, by its exact callback and priority.
			$pin->release();

			remove_action( 'requests-curl.before_send', array( $pin, 'reapply' ), PHP_INT_MAX );
			remove_action( 'http_api_curl', array( $pin, 'hook' ), PHP_INT_MAX );
			remove_action( 'requests-requests.before_request', array( $pin, 'before_request' ), PHP_INT_MAX );
			remove_filter( 'pre_http_request', $watch, PHP_INT_MAX );
			remove_filter( 'https_ssl_verify', $verify, PHP_INT_MAX );
			remove_filter( 'http_request_args', $force, PHP_INT_MAX );
		}

		return self::answer( $pin, $raw, $thrown, $short );
	}

	/**
	 * The request arguments of the checker: everything that matters for safety is fixed here and put back by the late filter.
	 *
	 * @param Fetch $fetch The request.
	 * @return array<string, mixed>
	 */
	private static function arguments( Fetch $fetch ): array {
		return array(
			'method'              => $fetch->method,
			'timeout'             => $fetch->timeout,
			'redirection'         => 0,
			'httpversion'         => '1.1',
			'user-agent'          => Limits::PRODUCT_TOKEN,
			'blocking'            => true,
			'headers'             => array( 'Accept' => $fetch->accept ),
			'cookies'             => array(),
			'body'                => null,
			'decompress'          => true,
			'sslverify'           => true,
			'reject_unsafe_urls'  => false,
			'stream'              => false,
			'filename'            => null,
			'limit_response_size' => $fetch->max_bytes + 1,
		);
	}

	/**
	 * Builds the answer from what happened.
	 *
	 * @param CurlPin        $pin    The pin of the request.
	 * @param mixed          $raw    What wp_remote_request() returned.
	 * @param Throwable|null $thrown What the call threw, null for nothing.
	 * @param bool           $short  Whether another filter answered the request itself.
	 */
	private static function answer( CurlPin $pin, mixed $raw, ?Throwable $thrown, bool $short ): FetchResponse {
		// The Requests library was about to run the handle a second time on its own (a write error, or an encoding cURL does not know): the exception of
		// the pin cut it before the repeat (see CurlPin::after_send()), and whatever the first run received is not an answer.
		if ( $pin->repeat_blocked() ) {
			return FetchResponse::failed( Reason::REASON_TRANSPORT_ERROR );
		}

		if ( $thrown instanceof PinFailure ) {
			return FetchResponse::failed( Reason::REASON_UNSUPPORTED_TRANSPORT );
		}

		if ( null !== $thrown ) {
			return FetchResponse::failed( Reason::REASON_TRANSPORT_ERROR );
		}

		if ( ! $pin->applied() ) {
			// Nothing went through the pinned transport: WordPress refused the request before it (a blocked host), or something answered it, or the transport was
			// not cURL. Whatever came back is not taken for an answer of the other server.
			return FetchResponse::failed( $raw instanceof WP_Error && ! $short ? self::not_sent( $raw ) : Reason::REASON_UNSUPPORTED_TRANSPORT );
		}

		// The inspection of the final request at the Requests seam must have run (and passed: a request that did not pass never got this far). A request on
		// which it did not run is not trusted, whatever came back.
		if ( $short || ! $pin->seam_checked() ) {
			return FetchResponse::failed( Reason::REASON_UNSUPPORTED_TRANSPORT );
		}

		if ( $pin->late() ) {
			return FetchResponse::failed( Reason::REASON_TIMEOUT );
		}

		if ( $pin->headers_over() ) {
			return FetchResponse::failed( Reason::REASON_TRANSPORT_ERROR );
		}

		if ( $raw instanceof WP_Error ) {
			return self::ended( $pin, $raw );
		}

		$code = is_array( $raw ) && is_array( $raw['response'] ?? null ) && is_int( $raw['response']['code'] ?? null ) ? $raw['response']['code'] : 0;

		if ( $code < 100 ) {
			return FetchResponse::failed( Reason::REASON_TRANSPORT_ERROR );
		}

		if ( ! $pin->peer_matches( true ) ) {
			return FetchResponse::failed( Reason::REASON_PIN_FAILED );
		}

		$headers = is_array( $raw ) ? ( $raw['headers'] ?? array() ) : array();

		if ( self::headers_size( $headers ) > Limits::HEADER_BYTES ) {
			return FetchResponse::failed( Reason::REASON_TRANSPORT_ERROR );
		}

		$type = self::header( $headers, 'content-type' );
		$seen = self::observed( $headers );

		return new FetchResponse(
			$code,
			$pin->body(),
			self::header( $headers, 'location' ),
			null === $type ? null : strtolower( trim( explode( ';', $type )[0] ) ),
			self::retry_after( self::header( $headers, 'retry-after' ) ),
			'',
			$pin->over(),
			$pin->peer(),
			$seen['headers'],
			$seen['note']
		);
	}

	/**
	 * The allowlisted headers of the answer (OBSERVED) with EVERY value the server sent, in order: a header the server repeats comes back as a list, never as its first value and never
	 * joined or cut. The headers are not read (null with a fixed word) when they cannot be walked, when a value is not text (malformed) or when one value is longer than VALUE_BYTES
	 * (oversize): the caller then knows the headers were not read, which is never the same as "the server sent none". The aggregate size of all the headers is bounded already
	 * (Limits::HEADER_BYTES, checked before this is called).
	 *
	 * @param mixed $headers The headers of the answer: an array or the case-insensitive dictionary of the Requests library.
	 * @return array{headers: array<string, string[]>|null, note: string}
	 */
	private static function observed( mixed $headers ): array {
		$all = is_array( $headers ) ? $headers : ( $headers instanceof Traversable ? iterator_to_array( $headers ) : null );

		if ( null === $all ) {
			return array(
				'headers' => null,
				'note'    => 'unavailable',
			);
		}

		$out = array();

		foreach ( $all as $key => $value ) {
			$name = is_string( $key ) ? strtolower( $key ) : '';

			if ( ! in_array( $name, self::OBSERVED, true ) ) {
				continue;
			}

			foreach ( is_array( $value ) ? $value : array( $value ) as $one ) {
				if ( ! is_string( $one ) ) {
					return array(
						'headers' => null,
						'note'    => 'malformed',
					);
				}

				if ( strlen( $one ) > self::VALUE_BYTES ) {
					return array(
						'headers' => null,
						'note'    => 'oversize',
					);
				}

				$out[ $name ][] = $one;
			}
		}

		return array(
			'headers' => $out,
			'note'    => '',
		);
	}

	/**
	 * The answer for a request that ended in an error of the WordPress API after the pin ran. A transfer that the pin ended because the body is over the
	 * cap is not an error: the status the server sent is the answer, with the body cut.
	 *
	 * @param CurlPin  $pin   The pin of the request.
	 * @param WP_Error $error The error.
	 */
	private static function ended( CurlPin $pin, WP_Error $error ): FetchResponse {
		if ( $pin->over() && $pin->status() >= 100 ) {
			if ( ! $pin->peer_matches( true ) ) {
				return FetchResponse::failed( Reason::REASON_PIN_FAILED );
			}

			return new FetchResponse( $pin->status(), $pin->body(), $pin->redirect_url(), $pin->content_type(), null, '', true, $pin->peer() );
		}

		if ( 1 === preg_match( '/cURL error ([0-9]{1,3})/', $error->get_error_message(), $found ) ) {
			$number = (int) $found[1];

			if ( 28 === $number ) {
				return FetchResponse::failed( Reason::REASON_TIMEOUT );
			}

			if ( 6 === $number ) {
				return FetchResponse::failed( Reason::REASON_DNS_FAILED );
			}

			if ( in_array( $number, self::TLS_ERRORS, true ) ) {
				return FetchResponse::failed( Reason::REASON_TLS_FAILED );
			}

			if ( in_array( $number, self::CONNECTION_ERRORS, true ) ) {
				return FetchResponse::failed( Reason::REASON_CONNECTION_FAILED );
			}
		}

		return FetchResponse::failed( Reason::REASON_TRANSPORT_ERROR );
	}

	/**
	 * The word for a request that WordPress refused before it reached the transport.
	 *
	 * @param WP_Error $error The error.
	 */
	private static function not_sent( WP_Error $error ): string {
		return match ( $error->get_error_code() ) {
			'http_request_not_executed' => Reason::REASON_EXTERNAL_BLOCKED,
			'http_request_failed' => Reason::REASON_TRANSPORT_ERROR,
			default => Reason::REASON_UNSUPPORTED_TRANSPORT,
		};
	}

	/**
	 * One header of the answer, without case, as text (the first value of a list), cut at a bound; null when it is not there.
	 *
	 * @param mixed  $headers The headers of the answer: an array or the case-insensitive dictionary of the Requests library.
	 * @param string $name    The lower-case name.
	 */
	private static function header( mixed $headers, string $name ): ?string {
		$all = is_array( $headers ) ? $headers : ( $headers instanceof Traversable ? iterator_to_array( $headers ) : array() );

		foreach ( $all as $key => $value ) {
			if ( ! is_string( $key ) || strtolower( $key ) !== $name ) {
				continue;
			}

			$value = is_array( $value ) ? ( $value[0] ?? null ) : $value;

			return is_string( $value ) ? substr( $value, 0, self::LOCATION_BYTES ) : null;
		}

		return null;
	}

	/**
	 * The size of the headers of the answer in bytes (names and values).
	 *
	 * @param mixed $headers The headers of the answer.
	 */
	private static function headers_size( mixed $headers ): int {
		$all  = is_array( $headers ) ? $headers : ( $headers instanceof Traversable ? iterator_to_array( $headers ) : array() );
		$size = 0;

		foreach ( $all as $key => $value ) {
			$size += strlen( (string) $key ) + ( is_array( $value ) ? strlen( implode( ',', array_map( 'strval', $value ) ) ) : strlen( (string) $value ) ) + 4;
		}

		return $size;
	}

	/**
	 * A Retry-After in whole seconds: delta-seconds, or an HTTP date turned into the seconds from now. Null when it is neither.
	 *
	 * @param string|null $value The header value.
	 */
	private static function retry_after( ?string $value ): ?int {
		if ( null === $value ) {
			return null;
		}

		$value = trim( $value );

		if ( 1 === preg_match( '/\A[0-9]{1,7}\z/', $value ) ) {
			return (int) $value;
		}

		if ( 1 === preg_match( '/\A[A-Za-z]{3}, [0-9]{2} [A-Za-z]{3} [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT\z/', $value ) ) {
			$time = strtotime( $value );

			return false === $time ? null : max( 0, $time - time() );
		}

		return null;
	}
}
