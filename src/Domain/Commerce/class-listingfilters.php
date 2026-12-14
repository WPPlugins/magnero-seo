<?php
/**
 * Shop listing URLs that only re-sort or filter a listing.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

/**
 * Tells from the NAMES of the query parameters of a request whether a product listing is only a re-sorted or filtered view of
 * another listing: WooCommerce's sorting (orderby), price filter (min_price, max_price), rating filter (rating_filter), the marker of a
 * layered navigation link (filtering) and attribute filters (filter_<attribute>, query_type_<attribute>). Values are never
 * looked at. The names are those of WooCommerce's own listing URLs; nothing is read from another shop plugin or by a slug of a taxonomy
 * that a site may have named differently. Pure and stateless.
 */
final class ListingFilters {

	/**
	 * Parameter names that are filters or sorting.
	 */
	private const EXACT = array( 'orderby', 'min_price', 'max_price', 'rating_filter', 'filtering' );

	/**
	 * Parameter name prefixes of attribute filters ("filter_" and "query_type_" of the layered navigation). The query variable of an attribute taxonomy itself ("pa_color" with plain
	 * permalinks) is NOT one: with those permalinks it is the address of the attribute's own archive, which is no re-sorted view of another listing and stays indexable.
	 */
	private const PREFIXES = array( 'filter_', 'query_type_' );

	/**
	 * Whether any of the parameter names is a filter or sorting parameter.
	 *
	 * @param array<array-key, mixed> $names The names of the query parameters; anything that is not a text is ignored.
	 */
	public static function in_query( array $names ): bool {
		foreach ( $names as $name ) {
			if ( ! is_string( $name ) ) {
				continue;
			}

			if ( in_array( $name, self::EXACT, true ) ) {
				return true;
			}

			foreach ( self::PREFIXES as $prefix ) {
				if ( strlen( $name ) > strlen( $prefix ) && str_starts_with( $name, $prefix ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
