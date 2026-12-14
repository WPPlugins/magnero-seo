<?php
/**
 * The LocalBusiness structured data of one location.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

use MagneroSEO\Domain\Schema\Identity;

/**
 * Turns one location into one schema.org node (its chosen LocalBusiness type) from stored fields only: nothing is derived, invented or
 * defaulted (no sameAs, rating, review or image). The "@id" is "<home>#magneroseo-local-<ID>", stable across edits and never the owner's
 * "#magneroseo-owner"; an Organization identity is named as "parentOrganization" by "@id" only. Order: @id, @type, name, url, telephone,
 * address, geo, logo, priceRange, currenciesAccepted, paymentAccepted, openingHoursSpecification, hasMap, parentOrganization. Pure.
 */
final class LocalSchema {

	/**
	 * The note of a home URL that cannot make an identifier.
	 */
	public const INVALID_HOME_URL = 'invalid_home_url';

	/**
	 * The note of a location that is not to be written as structured data.
	 */
	public const OUTPUT_OFF = 'output_off';

	/**
	 * The prefix of the identity key of a location, followed by its ID.
	 */
	public const KEY_PREFIX = 'local-';

	/**
	 * The "@id" of the node of a location, or null when the home URL is not accepted.
	 *
	 * @param string $home_url The home URL of the site.
	 * @param int    $id       The ID of the location, at least 1.
	 */
	public static function id( string $home_url, int $id ): ?string {
		return $id < 1 ? null : Identity::from_url( $home_url, self::KEY_PREFIX . $id );
	}

	/**
	 * The node of a location.
	 *
	 * @param Location                                                          $location The location.
	 * @param string                                                            $home_url The home URL of the site, the base of the identifier.
	 * @param array{'@type': string, url: string, width: int, height: int}|null $logo     The checked logo ImageObject, or null for none.
	 * @param string|null                                                       $owner_id The "@id" of the Organization node of the site identity, or null when the location is not to name one.
	 * @param string|null                                                       $map_url  The map link of the location, or null for none.
	 * @param string                                                            $today    A date written Y-m-d: exceptions of the hours before it are left out.
	 * @return array{node: array<string, mixed>|null, diagnostics: string[]}
	 */
	public static function node( Location $location, string $home_url, ?array $logo, ?string $owner_id, ?string $map_url, string $today ): array {
		if ( ! $location->output ) {
			return self::result( null, array( self::OUTPUT_OFF ) );
		}

		$id = self::id( $home_url, $location->id );

		if ( null === $id ) {
			return self::result( null, array( self::INVALID_HOME_URL ) );
		}

		$node = array(
			'@id'   => $id,
			'@type' => $location->type,
			'name'  => $location->name,
		);

		if ( '' !== $location->url ) {
			$node['url'] = $location->url;
		}

		if ( '' !== $location->phone ) {
			$node['telephone'] = $location->phone;
		}

		$node['address'] = self::address( $location );

		if ( $location->has_geo() ) {
			$node['geo'] = array(
				'@type'     => 'GeoCoordinates',
				'latitude'  => (float) $location->latitude,
				'longitude' => (float) $location->longitude,
			);
		}

		if ( null !== $logo ) {
			$node['logo'] = $logo;
		}

		if ( '' !== $location->price_range ) {
			$node['priceRange'] = $location->price_range;
		}

		if ( array() !== $location->currencies ) {
			$node['currenciesAccepted'] = implode( ', ', $location->currencies );
		}

		if ( array() !== $location->payments ) {
			$node['paymentAccepted'] = implode( ', ', array_map( array( Payments::class, 'text' ), $location->payments ) );
		}

		$specifications = $location->hours->specifications( $today );

		if ( array() !== $specifications ) {
			$node['openingHoursSpecification'] = $specifications;
		}

		if ( null !== $map_url ) {
			$node['hasMap'] = $map_url;
		}

		if ( null !== $owner_id && $owner_id !== $id ) {
			$node['parentOrganization'] = array( '@id' => $owner_id );
		}

		return self::result( $node, array() );
	}

	/**
	 * The PostalAddress of a location.
	 *
	 * @param Location $location The location.
	 * @return array<string, string>
	 */
	private static function address( Location $location ): array {
		$address = array(
			'@type'           => 'PostalAddress',
			'streetAddress'   => $location->street,
			'addressLocality' => $location->locality,
		);

		if ( '' !== $location->region ) {
			$address['addressRegion'] = $location->region;
		}

		if ( '' !== $location->postal_code ) {
			$address['postalCode'] = $location->postal_code;
		}

		$address['addressCountry'] = $location->country;

		return $address;
	}

	/**
	 * The result of a build.
	 *
	 * @param array<string, mixed>|null $node        The node, or null.
	 * @param string[]                  $diagnostics The fixed notes.
	 * @return array{node: array<string, mixed>|null, diagnostics: string[]}
	 */
	private static function result( ?array $node, array $diagnostics ): array {
		return array(
			'node'        => $node,
			'diagnostics' => $diagnostics,
		);
	}
}
