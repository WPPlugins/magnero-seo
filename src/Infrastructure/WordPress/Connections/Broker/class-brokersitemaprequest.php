<?php
/**
 * The exact JSON body of the sitemap submission route of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * The one body of CONTRACT.md "Sitemap submission to Search Console" (SM-2): {"sitemap": "<address>"}, built from the address of this site's own sitemap index and nothing else. It is a pure builder: the address is data, never
 * fetched here. The broker judges it again against the registered site, the plugin's own sitemap addresses and the mapped property, so this check only refuses what could never be a sitemap address (an address that is not
 * plain printable ASCII, not http or https, or longer than the broker reads), and nothing is repaired, cut or defaulted.
 */
final class BrokerSitemapRequest {

	/**
	 * Longest address the broker accepts.
	 */
	public const MAX_ADDRESS = 2000;

	private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	/**
	 * Whether a text may be sent as a sitemap address.
	 *
	 * @param string $address The address.
	 */
	public static function fits( string $address ): bool {
		return strlen( $address ) <= self::MAX_ADDRESS && 1 === preg_match( '#^https?://[\x21-\x7e]+$#D', $address ) && ! str_contains( $address, '#' );
	}

	/**
	 * The body: {"sitemap"}; null when the address is not one this request may carry.
	 *
	 * @param string $address The sitemap address.
	 */
	public static function body( string $address ): ?string {
		if ( ! self::fits( $address ) ) {
			return null;
		}

		$json = wp_json_encode( array( 'sitemap' => $address ), self::JSON );

		return is_string( $json ) ? $json : null;
	}
}
