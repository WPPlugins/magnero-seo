<?php
/**
 * Whether this server can make a pinned, verified, bounded request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http\Crawler;

use MagneroSEO\Domain\Crawler\Reason;
use MagneroSEO\Domain\Crawler\Target;
use WP_Http;
use WP_HTTP_Proxy;
use WP_HTTP_Requests_Hooks;

/**
 * Checks, before any request, that everything the safe request needs is there; when anything is missing the answer is a fixed word and no request is made
 * (there is never a fallback to a transport that would resolve the name on its own). Nothing is sent and nothing is written to find out.
 *
 *  - unsupported_transport: the cURL extension (with the options CURLOPT_RESOLVE, the progress and write callbacks and CURLINFO_PRIMARY_IP, a cURL library
 *    of 7.64 or newer, built with SSL) and the WordPress HTTP API are required, and the transport that the Requests library of WordPress has SELECTED for
 *    this kind of address (the one it will really use, read from its own selection, not merely "the cURL transport could be used") must be its cURL
 *    transport, because the connection is pinned with the cURL handle that the WordPress HTTP API hands to the "http_api_curl" action. The stream
 *    transport (fsockopen) and any custom transport cannot be pinned this way and are never used: a site whose selected transport is another one is refused
 *    before any connection. The same word is the answer when the provenance of a request cannot be established on this site (see origin_of() and
 *    has_provenance()): the pin knows its own request by what WordPress records in the hook bridge of that request, and a core where that record cannot be
 *    read gets no request at all instead of a request that nothing could attribute.
 *  - unsupported_proxy: the site sends this address through a proxy (the WordPress proxy constants, or a proxy variable of the environment). The checker
 *    cannot pin a connection that a proxy makes, and it will not bypass the proxy the site's operator configured, so it does not ask.
 *  - external_blocked: the site blocks external requests (WP_HTTP_BLOCK_EXTERNAL) and this host is not on its list.
 *
 * Certificate verification is not a capability that is read here: it is FORCED at the real send (WordPressPinnedTransport puts a last-priority filter of
 * the exact request on "https_ssl_verify" and forces the request arguments), so a site that switched verification off for its own requests still gets a
 * verified request from the checker. Honest limits: the selection of the transport is cached by the Requests library for the whole process and can be
 * changed by other code in the same request; the checker reads it right before each request and confirms afterwards that the pin really ran (a request
 * whose pin did not run is answered "unsupported_transport" and its answer thrown away), which detects such a change but cannot prevent a request that
 * another plugin sends through its own transport.
 */
final class Capabilities {

	/**
	 * The oldest cURL library the pin accepts (7.64.0, as the number cURL reports): it understands the bracketed IPv6 form of CURLOPT_RESOLVE and reports the
	 * primary IP.
	 */
	private const MIN_CURL = 0x074000;

	/**
	 * The class of the Requests transport that can be pinned.
	 */
	public const CURL_TRANSPORT = 'WpOrg\Requests\Transport\Curl';

	/**
	 * The class of the bridge that connects the Requests hooks of every WordPress HTTP API request to WordPress actions (class-wp-http-requests-hooks.php).
	 */
	public const HOOKS_CLASS = 'WP_HTTP_Requests_Hooks';

	/**
	 * The proxy variables of the environment that count as a proxy.
	 */
	private const PROXY_VARIABLES = array( 'http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY' );

	/**
	 * Why a pinned request to this address cannot be made, an empty text when it can.
	 *
	 * @param Target $target The address.
	 * @return string An empty text, or one of unsupported_transport, unsupported_proxy, external_blocked.
	 */
	public static function problem( Target $target ): string {
		if ( ! self::has_curl() || ! self::has_wordpress_transport() || ! self::has_provenance() || self::CURL_TRANSPORT !== self::selected_transport( $target->url() ) ) {
			return Reason::REASON_UNSUPPORTED_TRANSPORT;
		}

		if ( self::uses_proxy( $target->url() ) ) {
			return Reason::REASON_UNSUPPORTED_PROXY;
		}

		return self::is_blocked( $target->url() ) ? Reason::REASON_EXTERNAL_BLOCKED : '';
	}

	/**
	 * Whether the cURL extension has everything the pin uses.
	 */
	public static function has_curl(): bool {
		if ( ! function_exists( 'curl_init' ) || ! function_exists( 'curl_setopt' ) || ! function_exists( 'curl_getinfo' ) || ! function_exists( 'curl_version' ) || ! function_exists( 'curl_errno' ) ) {
			return false;
		}

		foreach ( array( 'CURLOPT_RESOLVE', 'CURLOPT_PROGRESSFUNCTION', 'CURLOPT_NOPROGRESS', 'CURLOPT_WRITEFUNCTION', 'CURLOPT_FOLLOWLOCATION', 'CURLOPT_MAXREDIRS', 'CURLOPT_PROTOCOLS', 'CURLOPT_PROXY', 'CURLOPT_NOPROXY', 'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_SSL_VERIFYHOST', 'CURLOPT_CONNECTTIMEOUT', 'CURLOPT_TIMEOUT', 'CURLOPT_URL', 'CURLINFO_PRIMARY_IP', 'CURLINFO_RESPONSE_CODE', 'CURLINFO_HEADER_SIZE', 'CURLPROTO_HTTP', 'CURLPROTO_HTTPS', 'CURL_VERSION_SSL', 'CURLE_WRITE_ERROR', 'CURLE_BAD_CONTENT_ENCODING' ) as $constant ) {
			if ( ! defined( $constant ) ) {
				return false;
			}
		}

		$version = curl_version();

		if ( ! is_array( $version ) || ! isset( $version['version_number'], $version['features'] ) || ! is_int( $version['version_number'] ) || ! is_int( $version['features'] ) ) {
			return false;
		}

		// The library needs SSL: without it the Requests library of WordPress would pick the stream transport for an https address, which cannot be pinned.
		return $version['version_number'] >= self::MIN_CURL && 0 !== ( $version['features'] & CURL_VERSION_SSL );
	}

	/**
	 * Whether the WordPress HTTP API and its Requests library with the cURL transport class are there.
	 */
	public static function has_wordpress_transport(): bool {
		return function_exists( 'wp_remote_request' ) && class_exists( 'WpOrg\Requests\Requests' ) && class_exists( self::CURL_TRANSPORT ) && interface_exists( 'WpOrg\Requests\Capability' );
	}

	/**
	 * Whether this core keeps the record that the pin needs to know its own request: the bridge object that the WordPress HTTP API builds for every request
	 * (it fires the Requests hooks of that request) must be a hook manager of the Requests library and must give back, by origin_of(), the address and the
	 * arguments it was built with. A bridge is built for a made-up address and read back; nothing is sent, nothing is stored and no hook runs.
	 */
	public static function has_provenance(): bool {
		// The interface is looked up in the interfaces that the class really implements at run time: the stubs of WordPress prove a fixed hierarchy for the one release they describe, and the
		// answer of this site is what counts.
		if ( ! class_exists( self::HOOKS_CLASS ) || ! in_array( 'WpOrg\Requests\HookManager', (array) class_implements( self::HOOKS_CLASS ), true ) ) {
			return false;
		}

		$probe  = array( 'probe' => true );
		$origin = self::origin_of( new WP_HTTP_Requests_Hooks( 'https://probe.invalid/', $probe ) );

		return null !== $origin && 'https://probe.invalid/' === $origin['url'] && $probe === $origin['request'];
	}

	/**
	 * What the bridge of one request says about the request it was built for: the address WordPress was called with (after its own cleaning of the
	 * scheme) and the request arguments after every "http_request_args" filter. The bridge fires every Requests hook of the request and is what the action
	 * "http_api_curl" reports from; both values are protected properties set by its constructor, so a callback that changes the address or the options that
	 * a Requests hook hands over by reference does not change them. They are read from the array form of the object (the documented mangling of a
	 * protected property name), these two only, and nothing else of the object is looked at. Null when either cannot be read: where provenance cannot be
	 * established the caller refuses instead of guessing.
	 *
	 * @param WP_HTTP_Requests_Hooks $hooks The bridge of the request (the "hooks" option of the Requests library).
	 * @return array{url: string, request: array<array-key, mixed>}|null
	 */
	public static function origin_of( WP_HTTP_Requests_Hooks $hooks ): ?array {
		$state   = (array) $hooks;
		$prefix  = chr( 0 ) . '*' . chr( 0 );
		$url     = $state[ $prefix . 'url' ] ?? null;
		$request = $state[ $prefix . 'request' ] ?? null;

		if ( ! is_string( $url ) || ! is_array( $request ) ) {
			return null;
		}

		return array(
			'url'     => $url,
			'request' => $request,
		);
	}

	/**
	 * The transport the Requests library will really use for an address: the class it has selected (and cached) for the capabilities of the request, an
	 * empty text when none is usable. The selection is read from the library itself: has_capabilities() makes it choose (and caches the choice in its
	 * public static "transport" table under the same key the library uses), and the cached class is read back.
	 *
	 * @param string $url The address of the request.
	 */
	public static function selected_transport( string $url ): string {
		if ( ! self::has_wordpress_transport() ) {
			return '';
		}

		$capabilities = array( \WpOrg\Requests\Capability::SSL => 0 === stripos( $url, 'https://' ) );

		if ( ! \WpOrg\Requests\Requests::has_capabilities( $capabilities ) ) {
			return '';
		}

		ksort( $capabilities );

		// The key is built exactly as the library builds it (Requests::get_transport_class()).
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only the lookup key of the Requests transport table, which the library itself writes as the serialized capability array; nothing is unserialized and no stored or received data goes through it.
		$selected = \WpOrg\Requests\Requests::$transport[ serialize( $capabilities ) ] ?? '';

		return is_string( $selected ) ? ltrim( $selected, '\\' ) : '';
	}

	/**
	 * Whether the site sends a request to this address through a proxy: the WordPress proxy (constants) or a proxy variable of the environment.
	 *
	 * @param string $url The address.
	 */
	private static function uses_proxy( string $url ): bool {
		if ( class_exists( 'WP_HTTP_Proxy' ) ) {
			$proxy = new WP_HTTP_Proxy();

			if ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) {
				return true;
			}
		}

		foreach ( self::PROXY_VARIABLES as $name ) {
			$value = getenv( $name );

			if ( is_string( $value ) && '' !== $value ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the site blocks requests to this address (WP_HTTP_BLOCK_EXTERNAL and its list of accessible hosts).
	 *
	 * @param string $url The address.
	 */
	private static function is_blocked( string $url ): bool {
		return class_exists( 'WP_Http' ) && ( new WP_Http() )->block_request( $url );
	}
}
