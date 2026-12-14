<?php
/**
 * The body of a notification and the splitting of a long list into bounded POSTs.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

/**
 * The JSON document the endpoint takes: host, key, keyLocation and urlList, nothing else. split() cuts a list of URLs into POSTs so that none holds
 * more than the protocol's 10,000 URLs or more than the product's body limit in bytes: 10,000 URLs are one POST, 10,001 are two. The order of the
 * list is kept and no URL is dropped, changed or repeated.
 *
 * Pure: no WordPress call. The key is only ever put into the body at the moment of the send; nothing here stores or returns it other than in the
 * body that is handed to the transport.
 */
final class Payload {

	/**
	 * The body of one notification, null when it cannot be encoded.
	 *
	 * @param string             $host     The host.
	 * @param string             $key      The key.
	 * @param string             $location The address of the key file.
	 * @param array<int, string> $urls     The URLs.
	 *
	 * @phpstan-param list<string> $urls
	 */
	public static function body( string $host, #[\SensitiveParameter] string $key, string $location, array $urls ): ?string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure writer of an outgoing body (no WordPress call in the domain); wp_json_encode() retries a failed encoding on a sanitised copy, which would send something other than what was given, while this must fail closed.
		$body = json_encode(
			array(
				'host'        => $host,
				'key'         => $key,
				'keyLocation' => $location,
				'urlList'     => array_values( $urls ),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		return is_string( $body ) ? $body : null;
	}

	/**
	 * Cuts a list of URLs into POSTs.
	 *
	 * @param array<int, string> $urls      The URLs, in the order they are to be sent.
	 * @param string             $host      The host.
	 * @param string             $key       The key.
	 * @param string             $location  The address of the key file.
	 * @param int                $max_urls  The most URLs of one POST (never more than the protocol's).
	 * @param int                $max_bytes The most bytes of one body (never more than the product's).
	 * @return list<list<string>> The lists of URLs, one per POST; empty for no URL.
	 *
	 * @phpstan-param list<string> $urls
	 */
	public static function split( array $urls, string $host, #[\SensitiveParameter] string $key, string $location, int $max_urls = Limits::MAX_URLS_PER_POST, int $max_bytes = Limits::MAX_PAYLOAD_BYTES ): array {
		$max_urls  = max( 1, min( Limits::MAX_URLS_PER_POST, $max_urls ) );
		$max_bytes = max( 1, min( Limits::MAX_PAYLOAD_BYTES, $max_bytes ) );
		$empty     = self::body( $host, $key, $location, array() );
		$used      = null === $empty ? $max_bytes : strlen( $empty );
		$chunks    = array();
		$current   = array();
		$size      = $used;

		foreach ( array_values( $urls ) as $url ) {
			// A URL costs its own JSON text (quotes and escapes) and one comma.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Measures one URL as the body will write it; the same pure writer as body().
			$text = json_encode( $url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$cost = ( is_string( $text ) ? strlen( $text ) : $max_bytes ) + 1;

			if ( array() !== $current && ( count( $current ) >= $max_urls || $size + $cost > $max_bytes ) ) {
				$chunks[] = $current;
				$current  = array();
				$size     = $used;
			}

			$current[] = $url;
			$size     += $cost;
		}

		if ( array() !== $current ) {
			$chunks[] = $current;
		}

		return $chunks;
	}
}
