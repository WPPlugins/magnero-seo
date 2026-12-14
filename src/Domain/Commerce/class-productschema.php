<?php
/**
 * The Product structured data of one product page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

use MagneroSEO\Domain\Schema\Identity;

/**
 * Turns the facts of one product into one schema.org Product node from reported facts only (no SKU from the ID, no seller, no
 * condition, no invented rating). A node is built only when there is an offer, a rating, a review or a set of variants; otherwise null and the note
 * "no_offer_or_rating", so the caller keeps the shop plugin's own output. With reviews not allowed neither rating nor reviews are
 * written. "@id" is "<page URL>#magneroseo-product". Pure and stateless.
 *
 * A product that has variants (VariantSet) is a ProductGroup, which is the relationship schema.org and Google describe for them and not a price range: the group carries its name,
 * brand, images, rating and reviews, "productGroupID" (only the product's own SKU, never made up), "variesBy" (the schema.org properties of the axes that have one: color, size, material,
 * pattern) and "hasVariant", one Product for each variant with its own "@id" ("<page URL>#magneroseo-variant-<variant ID>"), name, address, SKU, GTIN, image, its value for each axis (a
 * schema.org property, or an additionalProperty for an axis that has none) and its own Offer. The group has no SKU, GTIN or offer of its own: those belong to the variants. A set of variants
 * that is CAPPED (the shop has more variants than are held) gives no node and the note "variants_over_capacity": a part of the variants is never written as if it were all of them, and the
 * caller keeps the shop plugin's own output of that product. The same holds for a product whose adapter says it could not state its prices (prices_over_capacity) or its variants
 * (variants_unreadable): no node, with that note, so the shop plugin's own output stays and is never replaced by a poorer one.
 */
final class ProductSchema {

	/**
	 * The note of a product that has no offer, no rating and no review to write.
	 */
	public const NO_OFFER_OR_RATING = 'no_offer_or_rating';

	/**
	 * The note of a product whose variants are only a part of the variants that it has.
	 */
	public const VARIANTS_OVER_CAPACITY = 'variants_over_capacity';

	/**
	 * The note of a page URL that cannot make an identifier.
	 */
	public const INVALID_PAGE_URL = 'invalid_page_url';

	/**
	 * The key of the identifier of the product node.
	 */
	public const KEY = 'product';

	/**
	 * The start of the key of the identifier of a variant node, followed by a hyphen and the ID of the variant.
	 */
	public const VARIANT_KEY = 'variant';

	/**
	 * The "@id" of the product node of a page, or null when the page URL is not accepted.
	 *
	 * @param string $page_url The URL of the page.
	 */
	public static function id( string $page_url ): ?string {
		return Identity::from_url( $page_url, self::KEY );
	}

	/**
	 * The node of a product.
	 *
	 * @param ProductFacts $facts           The facts of the product.
	 * @param string       $page_url        The canonical URL of the page of the product.
	 * @param bool         $include_reviews Whether the rating and the reviews may be written.
	 * @return array{node: array<string, mixed>|null, diagnostics: string[]}
	 */
	public static function node( ProductFacts $facts, string $page_url, bool $include_reviews ): array {
		$id = self::id( $page_url );

		if ( null === $id ) {
			return self::result( null, array( self::INVALID_PAGE_URL ) );
		}

		$group = $facts->variants;

		// A part of the variants is never written as if it were all of them: no node, and the caller keeps the shop plugin's own output.
		if ( null !== $group && $group->capped ) {
			return self::result( null, array( self::VARIANTS_OVER_CAPACITY ) );
		}

		// The adapter said it could not state the price or the variants of the product: a node without them would replace the shop plugin's fuller output with a poorer one.
		foreach ( ProductFacts::ADAPTER_NOTES as $note ) {
			if ( in_array( $note, $facts->notes, true ) ) {
				return self::result( null, array( $note ) );
			}
		}

		$rating  = $include_reviews ? $facts->rating() : null;
		$reviews = $include_reviews ? $facts->reviews : array();

		if ( null === $facts->offer && null === $group && null === $rating && array() === $reviews ) {
			return self::result( null, array( self::NO_OFFER_OR_RATING ) );
		}

		$node = array(
			'@id'   => $id,
			'@type' => null === $group ? 'Product' : 'ProductGroup',
			'name'  => $facts->name,
			'url'   => $page_url,
		);

		if ( '' !== $facts->description ) {
			$node['description'] = $facts->description;
		}

		// The SKU and the GTIN of a product that has variants are its variants' own; the product's own SKU is the ID of its group.
		if ( null === $group && '' !== $facts->sku ) {
			$node['sku'] = $facts->sku;
		}

		if ( null !== $group && '' !== $facts->group_id ) {
			$node['productGroupID'] = $facts->group_id;
		}

		if ( null === $group && '' !== $facts->gtin ) {
			$node[ Gtin::property( $facts->gtin ) ] = $facts->gtin;
		}

		if ( '' !== $facts->mpn ) {
			$node['mpn'] = $facts->mpn;
		}

		if ( '' !== $facts->brand ) {
			$node['brand'] = array(
				'@type' => 'Brand',
				'name'  => $facts->brand,
			);
		}

		if ( array() !== $facts->images ) {
			$node['image'] = $facts->images;
		}

		if ( null !== $group ) {
			$node += self::variants( $group, $facts->name, $page_url );

			// A group that holds no variant (no identifier could be made for any of them) says nothing a page can use.
			if ( ! isset( $node['hasVariant'] ) ) {
				return self::result( null, array( self::INVALID_PAGE_URL ) );
			}
		}

		if ( null !== $facts->offer ) {
			$node['offers'] = self::offer( $facts->offer );
		}

		if ( null !== $rating ) {
			$node['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => $rating['value'],
				'bestRating'  => 5,
				'worstRating' => 1,
				'ratingCount' => $rating['count'],
			);
		}

		if ( array() !== $reviews ) {
			$node['review'] = array_map( array( self::class, 'review' ), $reviews );
		}

		return self::result( $node, array() );
	}

	/**
	 * The "variesBy" and "hasVariant" of a product group: the schema.org properties the variants differ by, and one Product for each variant. A variant whose identifier cannot be made (the page
	 * address, with the variant's key, is no accepted address) is left out; node() writes no group at all when none is left.
	 *
	 * @param VariantSet $group    The variants.
	 * @param string     $name     The name of the product, the beginning of the name of a variant that has none.
	 * @param string     $page_url The canonical URL of the page of the product.
	 * @return array<string, mixed>
	 */
	private static function variants( VariantSet $group, string $name, string $page_url ): array {
		$varies = array();

		foreach ( $group->axes as $axis ) {
			if ( '' !== $axis->property ) {
				$varies[] = $axis->schema_property();
			}
		}

		$variants = array();

		foreach ( $group->variants as $variant ) {
			$node = self::variant( $variant, $group, $name, $page_url );

			if ( null !== $node ) {
				$variants[] = $node;
			}
		}

		$out = array();

		if ( array() !== $varies ) {
			$out['variesBy'] = $varies;
		}

		if ( array() !== $variants ) {
			$out['hasVariant'] = $variants;
		}

		return $out;
	}

	/**
	 * The Product node of one variant.
	 *
	 * @param Variant    $variant  The variant.
	 * @param VariantSet $group    The set it belongs to (its axes).
	 * @param string     $name     The name of the product.
	 * @param string     $page_url The canonical URL of the page of the product.
	 * @return array<string, mixed>|null
	 */
	private static function variant( Variant $variant, VariantSet $group, string $name, string $page_url ): ?array {
		$id = Identity::from_url( $page_url, self::VARIANT_KEY . '-' . $variant->id );

		if ( null === $id ) {
			return null;
		}

		$values = array();

		foreach ( $group->axes as $axis ) {
			if ( isset( $variant->values[ $axis->key ] ) ) {
				$values[] = $variant->values[ $axis->key ];
			}
		}

		$node = array(
			'@id'   => $id,
			'@type' => 'Product',
			'name'  => '' !== $variant->name ? $variant->name : trim( $name . ' ' . implode( ', ', $values ) ),
		);

		if ( '' !== $variant->url ) {
			$node['url'] = $variant->url;
		}

		if ( '' !== $variant->sku ) {
			$node['sku'] = $variant->sku;
		}

		if ( '' !== $variant->gtin ) {
			$node[ Gtin::property( $variant->gtin ) ] = $variant->gtin;
		}

		if ( '' !== $variant->image ) {
			$node['image'] = $variant->image;
		}

		$additional = array();

		foreach ( $group->axes as $axis ) {
			if ( ! isset( $variant->values[ $axis->key ] ) ) {
				continue;
			}

			if ( '' !== $axis->property ) {
				$node[ $axis->property ] = $variant->values[ $axis->key ];
			} else {
				$additional[] = array(
					'@type' => 'PropertyValue',
					'name'  => $axis->label,
					'value' => $variant->values[ $axis->key ],
				);
			}
		}

		if ( array() !== $additional ) {
			$node['additionalProperty'] = $additional;
		}

		$node['offers'] = self::offer( $variant->offer );

		return $node;
	}

	/**
	 * The offer node.
	 *
	 * @param Offer $offer The offer.
	 * @return array<string, mixed>
	 */
	private static function offer( Offer $offer ): array {
		$node = array( '@type' => $offer->kind );

		if ( $offer->is_range() ) {
			$node['lowPrice']  = $offer->price;
			$node['highPrice'] = $offer->high_price;
		} else {
			$node['price'] = $offer->price;
		}

		$node['priceCurrency'] = $offer->currency;

		if ( $offer->is_range() ) {
			$node['offerCount'] = $offer->count;
		}

		if ( '' !== $offer->availability ) {
			$node['availability'] = 'https://schema.org/' . $offer->availability;
		}

		if ( '' !== $offer->url ) {
			$node['url'] = $offer->url;
		}

		if ( '' !== $offer->valid_until ) {
			$node['priceValidUntil'] = $offer->valid_until;
		}

		return $node;
	}

	/**
	 * The node of one review.
	 *
	 * @param Review $review The review.
	 * @return array<string, mixed>
	 */
	private static function review( Review $review ): array {
		$node = array(
			'@type'         => 'Review',
			'reviewRating'  => array(
				'@type'       => 'Rating',
				'ratingValue' => $review->rating,
				'bestRating'  => 5,
				'worstRating' => 1,
			),
			'author'        => array(
				'@type' => 'Person',
				'name'  => $review->author,
			),
			'datePublished' => $review->date,
		);

		if ( '' !== $review->body ) {
			$node['reviewBody'] = $review->body;
		}

		return $node;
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
