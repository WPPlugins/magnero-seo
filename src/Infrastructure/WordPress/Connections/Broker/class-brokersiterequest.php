<?php
/**
 * The address and the exact JSON body of the "add this site to Search Console" routes of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use MagneroSEO\Domain\Analytics\GoogleTools\UrlPolicy;

/**
 * Pure builders for CONTRACT.md "Add this site to Search Console": the canonical URL-prefix address of the site and the one body both routes carry, {"site_url": "<address>"}.
 *
 * The address is the origin and the path of the site's canonical address (the one of the pinned installation frame) with a trailing slash, in the spelling of the public address rule the plugin and the broker share
 * (UrlPolicy, held to the broker's tool-url-policy.ts by one fixture): "https://example.com/" or "https://example.com/blog/". It is answered only for an address Google could fetch: a host name that is not a local,
 * development or private name, no IP address, no port and no credentials. The broker derives the same address from the address it registered for this installation and refuses any other
 * (site_mismatch): the body can never choose a site, it only says which address this plugin means. Nothing is repaired, cut or defaulted.
 */
final class BrokerSiteRequest {

	/**
	 * Longest address the broker accepts.
	 */
	public const MAX_ADDRESS = 512;

	private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	/**
	 * The URL-prefix address of a site, or null when it is no address Google can reach.
	 *
	 * @param string $site_url The canonical address of the site (BrokerInstallation::$site_url).
	 */
	public static function address( string $site_url ): ?string {
		if ( 1 !== preg_match( '#^(https?)://([^/?\#]+)(/[^?\#]*)?(?:\?[^\#]*)?$#D', $site_url, $found ) ) {
			return null;
		}

		$path   = $found[3] ?? '/';
		$path   = str_ends_with( $path, '/' ) ? $path : $path . '/';
		$judged = UrlPolicy::inspect( $found[1] . '://' . $found[2] . $path );

		if ( ! $judged['ok'] || strlen( $judged['url'] ) > self::MAX_ADDRESS ) {
			return null;
		}

		return $judged['url'];
	}

	/**
	 * Whether the address of a site is one that only this computer or this network can reach (a local or development name, an IP address, a port): the case a person can be told in plain words. Pure.
	 *
	 * @param string $site_url The canonical address of the site.
	 */
	public static function is_local( string $site_url ): bool {
		if ( 1 !== preg_match( '#^(https?)://([^/?\#]+)(/[^?\#]*)?(?:\?[^\#]*)?$#D', $site_url, $found ) ) {
			return false;
		}

		$judged = UrlPolicy::inspect( $found[1] . '://' . $found[2] . ( $found[3] ?? '/' ) );

		return ! $judged['ok'] && in_array( $judged['reason'], array( UrlPolicy::HOST, UrlPolicy::PORT ), true );
	}

	/**
	 * The body of both routes: {"site_url"}; null when the address is not one this request may carry.
	 *
	 * @param string $address The address from address().
	 */
	public static function site( string $address ): ?string {
		if ( '' === $address || strlen( $address ) > self::MAX_ADDRESS || null === self::address( $address ) || self::address( $address ) !== $address ) {
			return null;
		}

		$text = wp_json_encode( array( 'site_url' => $address ), self::JSON );

		return is_string( $text ) ? $text : null;
	}
}
