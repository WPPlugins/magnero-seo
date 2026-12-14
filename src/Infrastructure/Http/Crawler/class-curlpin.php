<?php
/**
 * Pins the cURL handle of exactly one WordPress HTTP API request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http\Crawler;

use CurlHandle;
use MagneroSEO\Domain\Crawler\IpRules;
use MagneroSEO\Domain\Crawler\Limits;
use stdClass;
use Throwable;
use WP_HTTP_Requests_Hooks;

// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt_array,WordPress.WP.AlternativeFunctions.curl_curl_getinfo,WordPress.WP.AlternativeFunctions.curl_curl_errno -- This class exists to use the cURL handle that the WordPress HTTP API hands to its "http_api_curl" action: the WordPress API has no argument that pins a connection to an address, and every other use of cURL on the site stays with that API. The calls are confined to this one file.

/**
 * The only place the product touches a cURL handle, and the gate of the exact request at the seams of the WordPress HTTP API that matter. One pin belongs to
 * ONE invocation of wp_remote_request(): the caller installs it for that call and removes it in a finally block. It knows its invocation by what the
 * invocation carries, never by the address that a hook may have put in the url it hands over by reference:
 *
 *  - the MARK. The caller's "http_request_args" filter (the last priority, for the exact address; the address it is called with cannot be changed by any
 *    callback) writes one private object into the request arguments (MARK). WordPress builds ONE bridge object for the request from that address and
 *    those arguments (WP_HTTP_Requests_Hooks, class-wp-http.php:345); the bridge fires every Requests hook of the request and is what the action
 *    "http_api_curl" reports as its second and third argument (class-wp-http-requests-hooks.php:58). The bridge holds both as protected properties
 *    (Capabilities::origin_of()): a callback that changes the url or the options of a Requests hook, which are handed over by reference, does not change
 *    them. A request whose bridge carries the mark IS this invocation, and so is a request whose bridge was built for this very address WITHOUT the mark
 *    (the mark was stripped). A request whose bridge was built for another address and carries no mark is another request of the site: every callback below
 *    leaves it alone and throws nothing for it.
 *
 * What it does, in the order the seams run:
 *
 *  1. before_request() — the Requests library fires "requests.before_request" (WordPress: the action "requests-requests.before_request") with the final
 *     url, headers, data, type and options of the request BEFORE it chooses a transport and before it sends anything (Requests.php: set_defaults() 453,
 *     the hook 455, the choice 457–467, the send 469). The callback runs with the highest priority, so after every other callback of the site. It first
 *     decides WHOSE request this is from the bridge (above), not from the url. On this invocation it throws PinFailure, which ends the request before any
 *     transport is chosen or any connection is made, when: the url is no longer the address of the checker (changed by any earlier callback, or not a
 *     string; the form that the library's own IRI/IDNA step gives the same address is the same address), or the request is not exactly the checker's
 *     (method, no body, only the headers of the checker with plain text values, no proxy, no credentials, no cookies, certificate AND host name verified,
 *     no redirect, nothing streamed to a file) or the transport the library is about to use (the "transport" option, or its cached selection read right
 *     here) is not its cURL transport. A bridge that cannot be read, or that carries no mark for this very address, ends the request there too while this
 *     request is about to be sent. Only when everything is exactly right it records the exact url and the header lines that the library will give the
 *     handle and registers the repeat cut (4) on the Requests hook manager OF THIS REQUEST. This reads the final values; it does not depend on a callback
 *     being able to change them. The gate sets seam_checked(); a request on which it did not run is never sent: hook() refuses it.
 *  2. hook() — the action "http_api_curl" with the cURL handle of the request, right before the run. The request is the checker's when the arguments and
 *     the address it reports (both are the bridge's) carry the mark and the address; anything else is left alone. On the checker's request it throws
 *     PinFailure, before the handle runs, when the gate did not pass, when the address differs or when a second handle shows up. Otherwise it PINS the
 *     handle (pin()).
 *  3. reapply() — the same pin once more at the last callback before the run ("requests-curl.before_send", highest priority), so that a callback of the
 *     site that ran after hook() cannot leave the handle different from what was pinned; it acts only on the handle that hook() pinned. Nothing of the
 *     library runs between it and the run except the verification options that the gate has already read (Curl.php 174–205).
 *  4. after_send() — "curl.after_send" of the Requests library, fired right after the first run and BEFORE the library looks at its result. The library
 *     has a second run of the same handle in its own code (Requests/src/Transport/Curl.php:210–216): after a write error or an unknown content encoding it
 *     resets the encoding and runs the handle again, with no hook before it, so that second request would pass none of the checker's gates (the lease, the
 *     rate of the host, the budget). It cannot be reached when this callback throws: the exception leaves Curl::request() before the repeat. The callback is
 *     registered by the gate on the hook manager of THIS request (a Requests\Hooks callback, which Requests\Hooks::dispatch() runs before the WordPress
 *     action of the same name), not as an action of the whole site: a request made by other code in the meantime never reaches it, and what it throws is
 *     thrown in this request only. So when the first run ended with one of those two errors, PinFailure is thrown and the answer of the request is
 *     "transport_error". The checker never repeats a request on its own.
 *  5. peer() — after the request: the address cURL really connected to (CURLINFO_PRIMARY_IP), compared by the caller with the pinned one. A pin that cURL
 *     silently ignored is found out this way (after the connection: a detection, the prevention is the pin and the gates above).
 *
 * pin() sets, on the handle of the checker only: only http and https, no redirects followed by cURL, no proxy (cURL's own environment lookup and a pre-proxy
 * included), peer and host verified, bounded waits, the exact url the gate accepted, no port override, no "connect to" mapping, the user agent of the
 * product, exactly the header lines of the checker and, with them, an EMPTY Authorization, Cookie and Referer header (an empty header of that name switches
 * the internal header of cURL off: whatever credential, cookie jar or referrer another callback put on the handle with a cURL option is never sent). And
 * CURLOPT_RESOLVE, which tells cURL the address for the host name and port (not for a host that is itself an IP address), so cURL does not ask DNS at all,
 * and the name stays the host of the request (the certificate is verified for the name, the Host header and the server name indication are the name's). The
 * address comes from HostResolver, which judged every address of the answer; nothing resolves the name between that check and the connection. It BOUNDS the
 * answer: a write callback of its own keeps at most the cap plus one byte of the DECODED body (so a compressed body cannot grow past it), and a progress
 * callback ends the transfer when the cap is passed, the wall-clock deadline is passed or the headers are larger than Limits::HEADER_BYTES. An ended
 * transfer is not an error of the checker: the status the server already sent stays readable. If an option cannot be set it throws PinFailure.
 *
 * What this relies on is the source that was READ (WordPress 7.1.3 core in the lab: Requests/src/Requests.php, Requests/src/Hooks.php,
 * Requests/src/Transport/Curl.php, class-wp-http.php, class-wp-http-requests-hooks.php); nothing has been run. The order of those hooks, the mapping of the
 * Requests hooks to WordPress actions and the two protected properties of the bridge are core internals: a different version may change what this class
 * guarantees, and only the source-reviewed version is claimed. Capabilities::has_provenance() refuses, before any request, a core whose bridge cannot be
 * read as described.
 *
 * What stays outside, because PHP cannot read an option back from a handle and the pin can only set what it knows: cooperating hooks (a plugin that adds
 * its own header, credential, proxy or address rewrite to every request) are what it is built for; code that deliberately defeats it is not. Options of a
 * handle that the pin does not set (a Unix socket path, DNS-over-HTTPS or DNS server options, a client certificate, the request method and body options on
 * the handle, a CA file other than the one the library sets after the last callback) can be set by another callback of the site and cannot be undone here;
 * neither can a callback that is registered later at the same highest priority on a seam. An arbitrary PHP callback in the same process cannot be
 * sandboxed by a hook, and this class does not claim to.
 */
final class CurlPin {

	/**
	 * The key of the request arguments under which the caller's filter puts the mark of the invocation. It is not a storage name: it lives in one in-memory
	 * array for the length of one call.
	 */
	public const MARK = 'magnero-seo-pin';

	/**
	 * Whether the hook ran and pinned the handle.
	 *
	 * @var bool
	 */
	private bool $applied = false;

	/**
	 * The handle of the request, kept for the questions asked after it ended.
	 *
	 * @var CurlHandle|null
	 */
	private ?CurlHandle $handle = null;

	/**
	 * The start of the body, at most the cap plus one byte.
	 *
	 * @var string
	 */
	private string $buffer = '';

	/**
	 * Decoded body bytes received so far.
	 *
	 * @var int
	 */
	private int $received = 0;

	/**
	 * Whether the body is longer than the cap.
	 *
	 * @var bool
	 */
	private bool $over = false;

	/**
	 * Whether the transfer was ended because the deadline passed.
	 *
	 * @var bool
	 */
	private bool $late = false;

	/**
	 * Whether the Requests library was about to repeat the request on its own (see after_send()) and the repeat was cut.
	 *
	 * @var bool
	 */
	private bool $repeat_blocked = false;

	/**
	 * Whether the inspection of the final request (before_request()) ran and found it exactly the checker's request.
	 *
	 * @var bool
	 */
	private bool $seam_checked = false;

	/**
	 * Whether the transfer was ended because the headers are too large.
	 *
	 * @var bool
	 */
	private bool $headers_over = false;

	/**
	 * Whether the request is about to be handed to the Requests library and its inspection has not passed yet (set by arm(), cleared when the inspection
	 * passes).
	 *
	 * @var bool
	 */
	private bool $armed = false;

	/**
	 * Whether the caller is done with the pin: every callback then does nothing.
	 *
	 * @var bool
	 */
	private bool $released = false;

	/**
	 * The exact url the inspection accepted: the string the library gives the handle.
	 *
	 * @var string|null
	 */
	private ?string $gated_url = null;

	/**
	 * The header lines the library gives the handle for the request the inspection accepted, with the internal headers of cURL that must not be sent
	 * switched off.
	 *
	 * @var list<string>
	 */
	private array $header_lines = array();

	/**
	 * The identity of this invocation: one object nobody else holds, put in the request arguments by the caller's filter and found again in the bridge of
	 * the request.
	 *
	 * @var object
	 */
	private readonly object $mark;

	/**
	 * The request headers that the library or WordPress may add to a request on their own (the user agent comes from the options, the accept encoding from
	 * the transport): nothing else may be on the request.
	 */
	private const HEADERS = array( 'accept', 'user-agent', 'accept-encoding', 'connection', 'expect' );

	/**
	 * The headers that are sent empty, which switches the internal header of cURL of that name off: what a callback set with a cURL credential, cookie or
	 * referrer option never reaches the server.
	 */
	private const SWITCHED_OFF = array( 'Authorization:', 'Cookie:', 'Referer:' );

	/**
	 * Options of the handle that move the connection to another place, set to "none" for every option the cURL build knows (the values are the documented
	 * "not set" ones: no port override, no "connect to" mapping, no pre-proxy).
	 */
	private const CLEARED = array(
		'CURLOPT_PORT'       => 0,
		'CURLOPT_CONNECT_TO' => array(),
		'CURLOPT_PRE_PROXY'  => '',
	);

	/**
	 * Creates the pin of one request.
	 *
	 * @param string $url       The exact address of the request (the callbacks run only for it).
	 * @param string $host      The host of the address, lower case (an IP address for a host that is one).
	 * @param int    $port      The port: 80 or 443.
	 * @param string $ip        The public address to connect to.
	 * @param int    $max_bytes The most body bytes that are kept.
	 * @param int    $timeout   The seconds the whole request may take.
	 * @param float  $deadline  The Unix time (with fractions) after which the transfer is ended.
	 * @param string $method    HEAD or GET.
	 */
	public function __construct(
		private readonly string $url,
		private readonly string $host,
		private readonly int $port,
		private readonly string $ip,
		private readonly int $max_bytes,
		private readonly int $timeout,
		private readonly float $deadline,
		private readonly string $method = 'GET',
	) {
		$this->mark = new stdClass();
	}

	/**
	 * The mark of this invocation, for the caller's "http_request_args" filter to write into the request arguments under MARK.
	 */
	public function mark(): object {
		return $this->mark;
	}

	/**
	 * Notes that the WordPress HTTP API is about to hand the request of this address to the Requests library: called by the caller's "https_ssl_verify"
	 * filter, which the API applies for exactly this request right before that, so that a request that arrives at the inspection without a bridge that can
	 * be attributed is known to be this one with its provenance stripped.
	 */
	public function arm(): void {
		if ( ! $this->released && ! $this->seam_checked ) {
			$this->armed = true;
		}
	}

	/**
	 * Ends the life of the pin: no callback does anything afterwards (the repeat cut lives on the hook manager of the request, which the caller cannot
	 * unregister it from).
	 */
	public function release(): void {
		$this->released = true;
		$this->armed    = false;
	}

	/**
	 * The callback of the action "requests-requests.before_request": inspects the final request before the library chooses a transport. Values are read
	 * by value: nothing here depends on being able to change them. It first decides whose request this is, from the bridge of the request and not from the
	 * url; it leaves another request alone, and on the checker's own request anything that is not exactly the checker's request makes the request end here.
	 *
	 * @param mixed $url     The address of the request.
	 * @param mixed $headers The request headers.
	 * @param mixed $data    The data of the request.
	 * @param mixed $type    The method.
	 * @param mixed $options The options of the request.
	 * @throws PinFailure When the request is the checker's and is not exactly the checker's request, or when its provenance cannot be established.
	 */
	public function before_request( mixed $url = null, mixed $headers = null, mixed $data = null, mixed $type = null, mixed $options = null ): void {
		if ( $this->released ) {
			return;
		}

		$hooks  = is_array( $options ) ? ( $options['hooks'] ?? null ) : null;
		$origin = $hooks instanceof WP_HTTP_Requests_Hooks ? Capabilities::origin_of( $hooks ) : null;

		if ( null === $origin || ! $hooks instanceof WP_HTTP_Requests_Hooks ) {
			// No bridge of the WordPress HTTP API, or one that cannot be read. While the checker's request is about to be handed over it cannot be told
			// from this one, so it ends here; at any other time this is some other request of the site.
			if ( $this->armed ) {
				throw new PinFailure( 'provenance' );
			}

			return;
		}

		if ( ( $origin['request'][ self::MARK ] ?? null ) !== $this->mark ) {
			// Built for this very address and without the mark: the checker's request with its provenance stripped. Any other address: another request.
			if ( $origin['url'] === $this->url ) {
				throw new PinFailure( 'provenance' );
			}

			return;
		}

		// The checker's request, whatever the url that a callback has put in the by-reference parameter.
		if ( $origin['url'] !== $this->url || ! is_string( $url ) || ! in_array( $url, $this->accepted_urls(), true ) ) {
			throw new PinFailure( 'url' );
		}

		$lines = $this->inspect( $headers, $data, $type, $options );

		if ( null === $lines ) {
			throw new PinFailure( 'request' );
		}

		try {
			$hooks->register( 'curl.after_send', array( $this, 'after_send' ) );
		} catch ( Throwable ) {
			throw new PinFailure( 'repeat' );
		}

		$this->gated_url    = $url;
		$this->header_lines = $lines;
		$this->seam_checked = true;
		$this->armed        = false;
	}

	/**
	 * The callback of the action "http_api_curl": pins the handle of the checker's request. Whose request this is comes from the arguments and the address
	 * that the bridge reports (see the class), not from the handle.
	 *
	 * @param mixed $handle The cURL handle of the request.
	 * @param mixed $args   The arguments of the request, as the bridge holds them.
	 * @param mixed $url    The address of the request, as the bridge holds it.
	 * @throws PinFailure When the checker's request did not pass the inspection, is not for the address of the checker or has a second handle, or when an
	 *                    option of the pin could not be set.
	 */
	public function hook( mixed $handle, mixed $args = null, mixed $url = null ): void {
		if ( $this->released || ! is_array( $args ) || ( $args[ self::MARK ] ?? null ) !== $this->mark ) {
			return;
		}

		if ( $url !== $this->url || $this->applied || ! $this->seam_checked || ! $handle instanceof CurlHandle ) {
			throw new PinFailure( 'seam' );
		}

		$this->pin( $handle );

		$this->handle  = $handle;
		$this->applied = true;
	}

	/**
	 * The callback of the action "requests-curl.before_send" at the highest priority: the pin once more, so that nothing that ran after hook() leaves the
	 * handle different. It acts only on the handle that hook() pinned.
	 *
	 * @param mixed $handle The cURL handle of the request.
	 * @throws PinFailure When an option of the pin could not be set.
	 */
	public function reapply( mixed $handle = null ): void {
		if ( $this->released || ! $this->applied || ! $handle instanceof CurlHandle || $handle !== $this->handle ) {
			return;
		}

		$this->pin( $handle );
	}

	/**
	 * Sets the options of the pin on the handle: the connection (the exact url, no port override, no "connect to", the one resolved address, no proxy),
	 * the protocols, no redirects, the verification of the certificate and the name, the bounds, the user agent, the header lines of the checker with the
	 * internal credential, cookie and referrer headers of cURL switched off, and the two callbacks that bound the answer.
	 *
	 * @param CurlHandle $handle The handle.
	 * @throws PinFailure When the inspection has not given the url or an option could not be set.
	 */
	private function pin( CurlHandle $handle ): void {
		if ( null === $this->gated_url ) {
			throw new PinFailure( 'seam' );
		}

		$resolve = array();

		if ( ! IpRules::is_literal( $this->host ) ) {
			$address = str_contains( $this->ip, ':' ) ? '[' . $this->ip . ']' : $this->ip;
			$resolve = array( $this->host . ':' . $this->port . ':' . $address );
		}

		$options = array(
			CURLOPT_URL              => $this->gated_url,
			CURLOPT_RESOLVE          => $resolve,
			CURLOPT_PROTOCOLS        => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_FOLLOWLOCATION   => false,
			CURLOPT_MAXREDIRS        => 0,
			CURLOPT_PROXY            => '',
			CURLOPT_NOPROXY          => '*',
			CURLOPT_SSL_VERIFYPEER   => true,
			CURLOPT_SSL_VERIFYHOST   => 2,
			CURLOPT_CONNECTTIMEOUT   => max( 1, min( 5, $this->timeout ) ),
			CURLOPT_TIMEOUT          => max( 1, $this->timeout ),
			CURLOPT_USERAGENT        => Limits::PRODUCT_TOKEN,
			CURLOPT_HTTPHEADER       => $this->header_lines,
			CURLOPT_NOPROGRESS       => false,
			CURLOPT_PROGRESSFUNCTION => $this->progress( ... ),
			CURLOPT_WRITEFUNCTION    => $this->write( ... ),
		);

		foreach ( self::CLEARED as $name => $value ) {
			$option = defined( $name ) ? constant( $name ) : null;

			if ( is_int( $option ) ) {
				$options[ $option ] = $value;
			}
		}

		if ( ! curl_setopt_array( $handle, $options ) ) {
			throw new PinFailure( 'pin' );
		}
	}

	/**
	 * The callback of "curl.after_send" on the Requests hook manager of the checker's request (registered by before_request()), which the Requests library
	 * fires right after it ran the handle and BEFORE it looks at the result. The library has a second run of the same handle in its own code
	 * (Requests/src/Transport/Curl.php:210–216): when the first one ended with a write error or an unknown content encoding it resets the encoding and runs
	 * the handle again, without firing the "before send" hook again, so that second request would pass none of the checker's gates (the lease, the rate of
	 * the host, the budget). Throwing here leaves Curl::request() before the repeat, whatever the state of the handle is: there is no option to set that
	 * could fail to take effect. The answer of the request is then "transport_error" and nothing that the first run received is taken for an answer. The
	 * checker never repeats a request on its own.
	 *
	 * @throws PinFailure When the first run ended in a way that makes the library repeat it.
	 */
	public function after_send(): void {
		if ( $this->released || ! $this->applied || null === $this->handle || $this->repeat_blocked ) {
			return;
		}

		$errno = curl_errno( $this->handle );

		if ( ( defined( 'CURLE_WRITE_ERROR' ) && CURLE_WRITE_ERROR === $errno ) || ( defined( 'CURLE_BAD_CONTENT_ENCODING' ) && CURLE_BAD_CONTENT_ENCODING === $errno ) ) {
			$this->repeat_blocked = true;

			throw new PinFailure( 'repeat' );
		}
	}

	/**
	 * Whether the library was about to repeat the request and the repeat was cut.
	 */
	public function repeat_blocked(): bool {
		return $this->repeat_blocked;
	}

	/**
	 * Whether the hook ran and pinned the handle of the request.
	 */
	public function applied(): bool {
		return $this->applied;
	}

	/**
	 * Whether the inspection of the final request ran and found it exactly the checker's request.
	 */
	public function seam_checked(): bool {
		return $this->seam_checked;
	}

	/**
	 * Whether the body is longer than the cap.
	 */
	public function over(): bool {
		return $this->over;
	}

	/**
	 * Whether the transfer was ended because the deadline passed.
	 */
	public function late(): bool {
		return $this->late;
	}

	/**
	 * Whether the transfer was ended because the headers are larger than the limit.
	 */
	public function headers_over(): bool {
		return $this->headers_over;
	}

	/**
	 * The body, at most the cap.
	 */
	public function body(): string {
		return substr( $this->buffer, 0, $this->max_bytes );
	}

	/**
	 * The status cURL read, 0 when none was read.
	 */
	public function status(): int {
		$status = null === $this->handle ? 0 : curl_getinfo( $this->handle, CURLINFO_RESPONSE_CODE );

		return is_int( $status ) ? $status : 0;
	}

	/**
	 * The address a redirect points at as cURL resolved it (absolute), null when there is none. Used only when the transfer was ended before the headers
	 * could be taken from the answer of the WordPress API.
	 */
	public function redirect_url(): ?string {
		if ( null === $this->handle || ! defined( 'CURLINFO_REDIRECT_URL' ) ) {
			return null;
		}

		$url = curl_getinfo( $this->handle, CURLINFO_REDIRECT_URL );

		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * The content type cURL read, without parameters, null when there is none.
	 */
	public function content_type(): ?string {
		if ( null === $this->handle || ! defined( 'CURLINFO_CONTENT_TYPE' ) ) {
			return null;
		}

		$type = curl_getinfo( $this->handle, CURLINFO_CONTENT_TYPE );

		return is_string( $type ) && '' !== $type ? strtolower( trim( explode( ';', $type )[0] ) ) : null;
	}

	/**
	 * The address the connection went to, in its canonical text form, an empty text when no connection was made.
	 */
	public function peer(): string {
		if ( null === $this->handle ) {
			return '';
		}

		$peer = curl_getinfo( $this->handle, CURLINFO_PRIMARY_IP );

		return is_string( $peer ) ? ( IpRules::normalize( $peer ) ?? '' ) : '';
	}

	/**
	 * Whether the connection went to the pinned address. A request that got an answer must have a peer, and it must be the pinned one.
	 *
	 * @param bool $answered Whether an answer arrived.
	 */
	public function peer_matches( bool $answered ): bool {
		$peer = $this->peer();

		if ( '' === $peer ) {
			return ! $answered;
		}

		return IpRules::normalize( $this->ip ) === $peer;
	}

	/**
	 * The addresses this request has at the Requests seam: the address as WordPress passes it, and the form the library gives it first (it passes the address
	 * through its IRI class with the host encoded by its IDNA encoder, Requests.php set_defaults(), before it fires the hook). Both are the same request.
	 *
	 * @return list<string>
	 */
	private function accepted_urls(): array {
		$urls = array( $this->url );

		if ( class_exists( 'WpOrg\Requests\Iri' ) && class_exists( 'WpOrg\Requests\IdnaEncoder' ) ) {
			$iri       = new \WpOrg\Requests\Iri( $this->url );
			$iri->host = \WpOrg\Requests\IdnaEncoder::encode( $iri->ihost );
			$urls[]    = (string) $iri->uri;
		}

		return $urls;
	}

	/**
	 * Inspects the final request of the checker: the method; no body; only the headers of the checker, with plain text values; no credentials, no proxy, no
	 * cookies; no redirect; verification of the certificate and the host name; no file; and the transport the library is about to use is its cURL transport.
	 * When all of it holds, the answer is the list of header lines that the library gives the handle for this request (Curl.php setup_handle(): its
	 * "Connection" and "Expect" additions, then the flattening), followed by the headers that are sent empty to switch off the internal ones of cURL.
	 *
	 * @param mixed $headers The request headers.
	 * @param mixed $data    The data of the request.
	 * @param mixed $type    The method.
	 * @param mixed $options The options of the request.
	 * @return list<string>|null The header lines, null when the request is not exactly the checker's.
	 */
	private function inspect( mixed $headers, mixed $data, mixed $type, mixed $options ): ?array {
		if ( $type !== $this->method || ! is_array( $headers ) || ! is_array( $options ) || ! ( null === $data || '' === $data || array() === $data ) ) {
			return null;
		}

		foreach ( $headers as $name => $value ) {
			if ( ! is_string( $name ) || ! in_array( strtolower( $name ), self::HEADERS, true ) || ! is_string( $value ) || 1 === preg_match( '/[\r\n\0]/', $value ) ) {
				return null;
			}
		}

		// The library turns the cookies option into an empty cookie jar when there are none: an empty jar is no cookie, a jar with one is refused.
		$cookies = $options['cookies'] ?? false;

		if ( $cookies instanceof \Traversable ? array() !== iterator_to_array( $cookies ) : ( false !== $cookies && array() !== $cookies ) ) {
			return null;
		}

		$verify = $options['verify'] ?? null;

		if ( false !== ( $options['auth'] ?? false ) || false !== ( $options['proxy'] ?? false ) || false !== ( $options['follow_redirects'] ?? true ) || false !== ( $options['filename'] ?? false ) ) {
			return null;
		}

		if ( ! ( true === $verify || ( is_string( $verify ) && '' !== $verify ) ) || false === ( $options['verifyname'] ?? true ) || true !== ( $options['blocking'] ?? true ) || ( $options['type'] ?? $type ) !== $type ) {
			return null;
		}

		// The transport the library is about to use: the one the options name, or its own selection, read here, in the same breath as the choice.
		$transport = $options['transport'] ?? null;

		if ( ! empty( $transport ) ) {
			$class = is_object( $transport ) ? $transport::class : ( is_string( $transport ) ? ltrim( $transport, '\\' ) : '' );
		} else {
			$class = Capabilities::selected_transport( $this->url );
		}

		if ( Capabilities::CURL_TRANSPORT !== $class ) {
			return null;
		}

		// What the library does with the headers before it gives them to the handle (Curl.php setup_handle(), the lines before the flattening).
		if ( ! isset( $headers['Connection'] ) ) {
			$headers['Connection'] = 'close';
		}

		if ( ! isset( $headers['Expect'] ) && 1.1 === ( $options['protocol_version'] ?? 1.1 ) ) {
			$headers['Expect'] = '';
		}

		$lines = array();

		foreach ( $headers as $name => $value ) {
			$lines[] = $name . ': ' . $value;
		}

		return array_merge( $lines, self::SWITCHED_OFF );
	}

	/**
	 * The write callback of cURL: keeps the start of the body and notes when it passes the cap. It always takes everything cURL gives it (an answer of
	 * less would be a write error that makes the Requests library repeat the request); the progress callback ends the transfer.
	 *
	 * @param mixed $handle The cURL handle (not used).
	 * @param mixed $data   The decoded bytes of the body.
	 */
	private function write( mixed $handle, mixed $data ): int {
		unset( $handle );

		if ( ! is_string( $data ) ) {
			return 0;
		}

		$length          = strlen( $data );
		$this->received += $length;
		$room            = $this->max_bytes + 1 - strlen( $this->buffer );

		if ( $room > 0 ) {
			$this->buffer .= substr( $data, 0, $room );
		}

		if ( $this->received > $this->max_bytes ) {
			$this->over = true;
		}

		return $length;
	}

	/**
	 * The progress callback of cURL: a non-zero answer ends the transfer. It does so when the body passed the cap, when the deadline passed or when the
	 * headers are larger than the limit.
	 *
	 * @param mixed $handle   The cURL handle.
	 * @param mixed $download Bytes expected (not used).
	 * @param mixed $received Bytes received (not used: the write callback counts the decoded ones).
	 * @param mixed $upload   Bytes to send (not used).
	 * @param mixed $sent     Bytes sent (not used).
	 */
	private function progress( mixed $handle = null, mixed $download = 0, mixed $received = 0, mixed $upload = 0, mixed $sent = 0 ): int {
		unset( $download, $received, $upload, $sent );

		if ( $this->over || $this->headers_over ) {
			return 1;
		}

		if ( microtime( true ) > $this->deadline ) {
			$this->late = true;

			return 1;
		}

		if ( $handle instanceof CurlHandle ) {
			$size = curl_getinfo( $handle, CURLINFO_HEADER_SIZE );

			if ( is_int( $size ) && $size > Limits::HEADER_BYTES ) {
				$this->headers_over = true;

				return 1;
			}
		}

		return 0;
	}
}

// phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_setopt_array,WordPress.WP.AlternativeFunctions.curl_curl_getinfo,WordPress.WP.AlternativeFunctions.curl_curl_errno
