<?php
/**
 * A short fingerprint of the public facts of a product.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

/**
 * A short, stable fingerprint of what a product page can say about the product: its name, description, identifiers, brand, images, its offer or, for a product that has variants, every
 * variant (ID, name, SKU, GTIN, address, image, price, currency, availability, values) and the axes, and, only when reviews are written, the rating and the reviews. Two products with the
 * same facts have the same digest, and any change of a fact that the structured data writes changes it, so a caller that kept a digest knows exactly whether a change of the shop plugin's
 * data moved what the page prints. It holds no order, customer or download address (the facts have none), it is made from the facts as they are valid (ProductFacts), and it says
 * nothing about a note of what was dropped. Pure and stateless.
 */
final class ProductDigest {

	/**
	 * The recipe of the digest; a digest of another recipe is never compared with this one.
	 */
	public const RECIPE = 'cm1';

	/**
	 * The digest of the facts of a product.
	 *
	 * @param ProductFacts $facts           The facts.
	 * @param bool         $include_reviews Whether the rating and the reviews are part of what the page writes.
	 */
	public static function of( ProductFacts $facts, bool $include_reviews ): string {
		$rating = $include_reviews ? $facts->rating() : null;
		$data   = array(
			'name'        => $facts->name,
			'description' => $facts->description,
			'sku'         => $facts->sku,
			'gtin'        => $facts->gtin,
			'mpn'         => $facts->mpn,
			'brand'       => $facts->brand,
			'group'       => $facts->group_id,
			'images'      => $facts->images,
			'offer'       => self::offer( $facts->offer ),
			'rating'      => $rating,
			'reviews'     => $include_reviews ? array_map( static fn ( Review $review ): array => array( $review->author, $review->rating, $review->body, $review->date ), $facts->reviews ) : array(),
			'variants'    => self::variants( $facts->variants ),
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Domain stays WordPress-free; the text is only hashed, never printed or stored.
		$text = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE );

		return self::RECIPE . ':' . substr( hash( 'sha256', false === $text ? '' : $text ), 0, 32 );
	}

	/**
	 * The offer as a list of its parts, or null.
	 *
	 * @param Offer|null $offer The offer.
	 * @return array<int, mixed>|null
	 */
	private static function offer( ?Offer $offer ): ?array {
		return null === $offer ? null : array( $offer->kind, $offer->price, $offer->high_price, $offer->count, $offer->currency, $offer->availability, $offer->url, $offer->valid_until );
	}

	/**
	 * The variants and the axes as lists of their parts, or null.
	 *
	 * @param VariantSet|null $set The variants.
	 * @return array<string, mixed>|null
	 */
	private static function variants( ?VariantSet $set ): ?array {
		if ( null === $set ) {
			return null;
		}

		return array(
			'total'  => $set->total,
			'capped' => $set->capped,
			'axes'   => array_map( static fn ( VariantAxis $axis ): array => array( $axis->key, $axis->label, $axis->property ), $set->axes ),
			'items'  => array_map(
				static fn ( Variant $variant ): array => array( $variant->id, $variant->name, $variant->sku, $variant->gtin, $variant->url, $variant->image, self::offer( $variant->offer ), $variant->values ),
				$set->variants
			),
		);
	}
}
