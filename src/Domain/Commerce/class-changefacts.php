<?php
/**
 * The public facts of a product that a change of a shop plugin's data can move.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

/**
 * The fixed words for the public SEO facts of a product that the shop plugin's own data feeds (price, availability, brand, identifiers, variants, images), and the one reading of
 * which of them a change of a named property or meta key of a shop plugin FEEDS. It is evidence about the DATA THAT CHANGED, not about the printed value: that "sale_price" was
 * written proves the price fact may have moved, never that it did (a write of a value the product printed already moves nothing); the one that wants to know has to read the facts
 * again (ProductDigest). Nothing here knows an order, a customer or a stock quantity: a quantity is no public fact (the availability status is), and a property that feeds none of
 * the facts is not a fact. Pure and stateless.
 */
final class ChangeFacts {

	/**
	 * The price of the product, with its currency and its sale end date (the prices of its variants belong to VARIANTS).
	 */
	public const PRICE = 'price';

	/**
	 * The availability (InStock, OutOfStock, BackOrder).
	 */
	public const AVAILABILITY = 'availability';

	/**
	 * The brand.
	 */
	public const BRAND = 'brand';

	/**
	 * The SKU, the GTIN and the manufacturer part number.
	 */
	public const IDENTIFIERS = 'identifiers';

	/**
	 * The variants (each one's price, availability, SKU, GTIN, address, image and values) and the ways they differ.
	 */
	public const VARIANTS = 'variants';

	/**
	 * The images.
	 */
	public const IMAGES = 'images';

	/**
	 * Every fact, in the order they are reported.
	 */
	public const ALL = array( self::PRICE, self::AVAILABILITY, self::BRAND, self::IDENTIFIERS, self::VARIANTS, self::IMAGES );

	/**
	 * The properties of a WooCommerce product (the names its "updated props" action gives) and the facts each feeds.
	 */
	private const WOO_PROPS = array(
		'price'             => array( self::PRICE ),
		'regular_price'     => array( self::PRICE ),
		'sale_price'        => array( self::PRICE ),
		'date_on_sale_from' => array( self::PRICE ),
		'date_on_sale_to'   => array( self::PRICE ),
		'tax_status'        => array( self::PRICE ),
		'tax_class'         => array( self::PRICE ),
		'stock_status'      => array( self::AVAILABILITY ),
		'manage_stock'      => array( self::AVAILABILITY ),
		'backorders'        => array( self::AVAILABILITY ),
		'sku'               => array( self::IDENTIFIERS ),
		'global_unique_id'  => array( self::IDENTIFIERS ),
		'image_id'          => array( self::IMAGES ),
		'gallery_image_ids' => array( self::IMAGES ),
		'attributes'        => array( self::VARIANTS, self::BRAND ),
	);

	/**
	 * The properties of a variation that feed the variants beyond the ones above: its status (a disabled variation is no variant), its place in the order, its name and the
	 * product it belongs to.
	 */
	private const VARIATION_PROPS = array( 'status', 'menu_order', 'name', 'parent_id' );

	/**
	 * The post meta keys of Easy Digital Downloads and the fact each feeds.
	 */
	private const EDD_KEYS = array(
		'edd_price'           => self::PRICE,
		'edd_variable_prices' => self::PRICE,
		'_variable_pricing'   => self::PRICE,
		'edd_sku'             => self::IDENTIFIERS,
	);

	/**
	 * Whether a value is one of the facts.
	 *
	 * @param mixed $fact Candidate, any type.
	 */
	public static function is_fact( mixed $fact ): bool {
		return is_string( $fact ) && in_array( $fact, self::ALL, true );
	}

	/**
	 * The facts that a change of properties of a WooCommerce product feeds, without repeats, in the order of ALL. A property that is not named here feeds none (a name, a description
	 * and a status are fields of the post, which the post's own fingerprint sees; a stock quantity is no public fact).
	 *
	 * @param mixed $props The names of the changed properties, any type; anything that is not a list of texts feeds nothing.
	 * @param bool  $variation Whether the changed object is a variation: a change of one of its properties feeds the variants of its product (VARIANTS), whichever fact that property feeds on a product, and so does a change of its status, its place, its name or its product.
	 * @return string[]
	 */
	public static function from_woo_props( mixed $props, bool $variation = false ): array {
		$found = array();

		foreach ( is_array( $props ) ? $props : array() as $prop ) {
			if ( ! is_string( $prop ) ) {
				continue;
			}

			if ( isset( self::WOO_PROPS[ $prop ] ) ) {
				foreach ( self::WOO_PROPS[ $prop ] as $fact ) {
					$found[ $variation ? self::VARIANTS : $fact ] = true;
				}
			} elseif ( $variation && in_array( $prop, self::VARIATION_PROPS, true ) ) {
				$found[ self::VARIANTS ] = true;
			}
		}

		return array_values( array_filter( self::ALL, static fn ( string $fact ): bool => isset( $found[ $fact ] ) ) );
	}

	/**
	 * The fact a write of a post meta key of Easy Digital Downloads feeds, or null for a key that feeds none.
	 *
	 * @param mixed $key The meta key, any type.
	 */
	public static function from_edd_meta_key( mixed $key ): ?string {
		return is_string( $key ) && isset( self::EDD_KEYS[ $key ] ) ? self::EDD_KEYS[ $key ] : null;
	}
}
