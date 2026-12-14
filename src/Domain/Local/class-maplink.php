<?php
/**
 * The link that opens a location on a public map.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

use MagneroSEO\Domain\Url;

/**
 * The one outward link of a location to a public map website, from its coordinates (else its address): Google Maps URLs
 * (api=1 is the URL format version, not a key) or OpenStreetMap. No embed, script, key, tracking parameter or server request; every
 * value is percent-encoded. Pure and stateless.
 */
final class MapLink {

	/**
	 * The provider that gives no link.
	 */
	public const NONE = 'none';

	/**
	 * The link of a location, or null when the provider is none or the address that would come out is not accepted.
	 *
	 * @param string   $provider One of LocalPrefs::MAP_PROVIDERS.
	 * @param Location $location The location.
	 */
	public static function url( string $provider, Location $location ): ?string {
		if ( self::NONE === $provider || ! in_array( $provider, LocalPrefs::MAP_PROVIDERS, true ) ) {
			return null;
		}

		$has_geo = $location->has_geo();
		$query   = $has_geo ? $location->latitude . ',' . $location->longitude : implode( ', ', $location->address_lines() );

		if ( 'google' === $provider ) {
			$url = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $query );
		} elseif ( $has_geo ) {
			$url = 'https://www.openstreetmap.org/?mlat=' . rawurlencode( $location->latitude ) . '&mlon=' . rawurlencode( $location->longitude ) . '#map=17/' . rawurlencode( $location->latitude ) . '/' . rawurlencode( $location->longitude );
		} else {
			$url = 'https://www.openstreetmap.org/search?query=' . rawurlencode( $query );
		}

		return Url::sanitize( $url );
	}
}
