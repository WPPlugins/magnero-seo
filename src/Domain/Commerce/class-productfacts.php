<?php
/**
 * The facts of one product, as the shop reported them and as far as they are valid.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

/**
 * What a shop plugin reported about one product, kept as far as valid: name (required, 300 chars), plain description (cut at 5000
 * with an ellipsis), SKU, GTIN (must pass Gtin), MPN, brand, up to five image URLs, the offer, rating counts by stars and up to five
 * reviews, and, for a product that has variants (a variable product), the typed set of its variants (VariantSet) and the ID of its group.
 * create() drops invalid parts and records fixed notes (gtin_invalid, image_invalid, rating_counts_invalid, review_invalid, variants_capped,
 * and the notes of the variants and of the adapter that VariantSet and ADAPTER_NOTES name).
 * rating() is computed from the counts only, null without a rating. Pure and stateless.
 *
 * A product that has variants has no offer of its own (a price range is not the relationship of a product to its variants: each variant has its own price); a product that has a single
 * price or a range of price OPTIONS (a download with variable prices) has an offer and no variants.
 */
final class ProductFacts {

	/**
	 * The notes an adapter may add to what it reports (anything else it names is dropped): the product has more price options than a range may cover, so no range is given.
	 */
	public const ADAPTER_NOTES = array( 'prices_over_capacity', 'variants_unreadable' );

	/**
	 * Most images kept.
	 */
	public const MAX_IMAGES = 5;

	/**
	 * Most reviews kept.
	 */
	public const MAX_REVIEWS = 5;

	/**
	 * Longest description, in characters.
	 */
	public const MAX_DESCRIPTION = 5000;

	/**
	 * Creates the value from parts the factory already checked.
	 *
	 * @param string          $name          The name.
	 * @param string          $description   The plain description, or an empty string.
	 * @param string          $sku           The SKU, or an empty string.
	 * @param string          $gtin          The digits of a valid GTIN, or an empty string.
	 * @param string          $mpn           The manufacturer part number, or an empty string.
	 * @param string          $brand         The brand, or an empty string.
	 * @param string[]        $images        The image addresses.
	 * @param Offer|null      $offer         The offer, or null when the product has no usable price.
	 * @param array<int, int> $rating_counts The number of ratings by stars, only the stars that have any.
	 * @param Review[]        $reviews       The reviews.
	 * @param string[]        $notes         The fixed notes of what was dropped.
	 * @param VariantSet|null $variants      The variants of the product, or null for a product that has none (or none that are valid).
	 * @param string          $group_id      The ID of the product group (the product's own SKU), or an empty string; it is never made up.
	 */
	private function __construct(
		public readonly string $name,
		public readonly string $description,
		public readonly string $sku,
		public readonly string $gtin,
		public readonly string $mpn,
		public readonly string $brand,
		public readonly array $images,
		public readonly ?Offer $offer,
		public readonly array $rating_counts,
		public readonly array $reviews,
		public readonly array $notes,
		public readonly ?VariantSet $variants = null,
		public readonly string $group_id = '',
	) {
	}

	/**
	 * The facts of a product, or null when it has no valid name.
	 *
	 * @param array<array-key, mixed> $data The fields: name, description, sku, gtin, mpn, brand, images, offer, rating_counts, reviews, variants (a VariantSet), group_id, notes (from ADAPTER_NOTES); a missing one is empty.
	 */
	public static function create( array $data ): ?self {
		$name = self::text( $data['name'] ?? null, 300 );

		if ( '' === $name ) {
			return null;
		}

		$notes       = array();
		$description = self::description( $data['description'] ?? null );
		$gtin        = $data['gtin'] ?? null;
		$digits      = Gtin::normalize( $gtin );

		if ( null === $digits && is_string( $gtin ) && '' !== trim( $gtin ) ) {
			$notes[] = 'gtin_invalid';
		}

		$counts = self::rating_counts( $data['rating_counts'] ?? null );

		if ( null === $counts ) {
			$notes[] = 'rating_counts_invalid';
			$counts  = array();
		}

		$reviews = array();

		foreach ( is_array( $data['reviews'] ?? null ) ? $data['reviews'] : array() as $review ) {
			if ( ! $review instanceof Review ) {
				$notes[] = 'review_invalid';

				continue;
			}

			if ( count( $reviews ) < self::MAX_REVIEWS ) {
				$reviews[] = $review;
			}
		}

		$images   = self::images( $data['images'] ?? null, $notes );
		$offer    = $data['offer'] ?? null;
		$variants = $data['variants'] ?? null;
		$variants = $variants instanceof VariantSet ? $variants : null;

		// A product that has variants has no offer of its own: the price of each variant is the variant's.
		if ( null !== $variants ) {
			$offer = null;

			if ( $variants->capped ) {
				$notes[] = 'variants_capped';
			}

			$notes = array_merge( $notes, $variants->notes );
		}

		foreach ( is_array( $data['notes'] ?? null ) ? $data['notes'] : array() as $note ) {
			if ( is_string( $note ) && in_array( $note, self::ADAPTER_NOTES, true ) ) {
				$notes[] = $note;
			}
		}

		return new self(
			$name,
			$description,
			self::text( $data['sku'] ?? null, 100 ),
			$digits ?? '',
			self::text( $data['mpn'] ?? null, 70 ),
			self::text( $data['brand'] ?? null, 100 ),
			$images,
			$offer instanceof Offer ? $offer : null,
			$counts,
			$reviews,
			array_values( array_unique( $notes ) ),
			$variants,
			self::text( $data['group_id'] ?? null, 100 )
		);
	}

	/**
	 * The lowest and highest price the product states, exactly, and whether that is only a part of what the product has: the single price or the range of an offer, else the range of the
	 * variants that are in the set (partial when the set is capped). Null when the product states no price.
	 *
	 * @return array{low: string, high: string, currency: string, partial: bool}|null
	 */
	public function price_summary(): ?array {
		if ( null !== $this->offer ) {
			return array(
				'low'      => $this->offer->price,
				'high'     => '' === $this->offer->high_price ? $this->offer->price : $this->offer->high_price,
				'currency' => $this->offer->currency,
				'partial'  => false,
			);
		}

		$range = null === $this->variants ? null : $this->variants->price_range();

		return null === $range || null === $this->variants ? null : array(
			'low'      => $range['low'],
			'high'     => $range['high'],
			'currency' => $range['currency'],
			'partial'  => $this->variants->capped,
		);
	}

	/**
	 * The aggregate rating the counts give: the average of every rating given, to two decimals, and how many ratings there are. Null
	 * when nobody rated the product.
	 *
	 * @return array{value: float, count: int}|null
	 */
	public function rating(): ?array {
		$total = array_sum( $this->rating_counts );

		if ( $total < 1 ) {
			return null;
		}

		$weighted = 0;

		foreach ( $this->rating_counts as $stars => $count ) {
			$weighted += $stars * $count;
		}

		return array(
			'value' => round( $weighted / $total, 2 ),
			'count' => $total,
		);
	}

	/**
	 * A plain text of at most $max characters, or an empty string when it is not text, not valid UTF-8, empty or longer.
	 *
	 * @param mixed $value Candidate, any type.
	 * @param int   $max   Most characters.
	 */
	private static function text( mixed $value, int $max ): string {
		if ( ! is_string( $value ) || strlen( $value ) > $max * 4 + 64 || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return '';
		}

		$text = Text::from_html( $value );

		return Text::length( $text ) <= $max ? $text : '';
	}

	/**
	 * The description: plain text, cut at the limit with an ellipsis.
	 *
	 * @param mixed $value Candidate, any type.
	 */
	private static function description( mixed $value ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 200000 || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return '';
		}

		return Text::truncate( Text::from_html( $value ), self::MAX_DESCRIPTION );
	}

	/**
	 * The image addresses that are valid, without repeats, at most MAX_IMAGES.
	 *
	 * @param mixed    $value Candidate, any type.
	 * @param string[] $notes The notes so far; this call appends to it.
	 * @return string[]
	 */
	private static function images( mixed $value, array &$notes ): array {
		$images = array();

		foreach ( is_array( $value ) ? $value : array() as $image ) {
			$url = Url::sanitize( $image );

			if ( null === $url ) {
				$notes[] = 'image_invalid';

				continue;
			}

			if ( count( $images ) < self::MAX_IMAGES && ! in_array( $url, $images, true ) ) {
				$images[] = $url;
			}
		}

		return $images;
	}

	/**
	 * The rating counts by stars: only the stars 1 to 5 with a whole number of ratings from zero up; null for anything else.
	 *
	 * @param mixed $value Candidate, any type; null and an empty array are no ratings.
	 * @return array<int, int>|null
	 */
	private static function rating_counts( mixed $value ): ?array {
		if ( null === $value || array() === $value ) {
			return array();
		}

		if ( ! is_array( $value ) ) {
			return null;
		}

		$counts = array();

		foreach ( $value as $stars => $count ) {
			if ( ! is_int( $stars ) || $stars < 1 || $stars > 5 || ! is_int( $count ) || $count < 0 || $count > 100000000 ) {
				return null;
			}

			if ( $count > 0 ) {
				$counts[ $stars ] = $count;
			}
		}

		ksort( $counts );

		return $counts;
	}
}
