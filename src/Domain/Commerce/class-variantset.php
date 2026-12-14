<?php
/**
 * The variants of one product, with the ways they differ, as far as they are valid.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

/**
 * The typed relationship between a product (a ProductGroup in schema.org) and its variants (hasVariant), and what it varies by (variesBy): a bounded list of Variants, the axes they
 * differ by, how many variants the shop plugin says there are in all, and whether this list is all of them. Created only by create(), which keeps what is valid and says what it dropped
 * in fixed notes:
 *
 *  - Identity. A variant ID, a SKU (compared without regard to case), a GTIN and an address are each the identity of ONE variant: a second variant that has the same one loses that identifier
 *    (variant_sku_duplicate, variant_gtin_duplicate, variant_url_duplicate) and a repeated ID is dropped (variant_id_duplicate); the variant itself stays unless it is the repeated ID. An address
 *    that is not on the host of the product's own page is dropped (variant_url_foreign): a variant is the product's own, never a link to somebody else.
 *  - Axes. An axis is kept only when EVERY variant has a value for it and the variants have at least two different values (compared without regard to case); otherwise it varies nothing
 *    that can be stated, and it is dropped from the set and from the variants (axis_dropped).
 *  - Bounds. At most MAX_VARIANTS variants are kept. When the shop plugin says there are more (total above the variants kept, or above MAX_VARIANTS) the set is CAPPED: it holds a part of the
 *    variants and says so (capped is true), and nothing may present it as all of them (no range of prices, no count, no structured data: see ProductSchema).
 *  - A set without a single variant is no set (null), and variants in different currencies are no set.
 * Pure and stateless.
 */
final class VariantSet {

	/**
	 * Most variants kept (and read from a shop plugin) for one product.
	 */
	public const MAX_VARIANTS = 50;

	/**
	 * Creates the set from parts the factory already checked.
	 *
	 * @param Variant[]     $variants The variants, in the order the shop plugin gave them.
	 * @param VariantAxis[] $axes     The axes that vary the variants, in the order given.
	 * @param int           $total    How many variants the shop plugin says there are.
	 * @param bool          $capped   Whether the variants are only a part of them.
	 * @param string[]      $notes    The fixed notes of what was dropped.
	 */
	private function __construct(
		public readonly array $variants,
		public readonly array $axes,
		public readonly int $total,
		public readonly bool $capped,
		public readonly array $notes,
	) {
	}

	/**
	 * The set, or null when there is no valid variant or the variants have more than one currency.
	 *
	 * @param array<array-key, mixed> $variants   The variants (anything that is no Variant is ignored).
	 * @param array<array-key, mixed> $axes       The axes the product's variations choose a value of (anything that is no VariantAxis is ignored; a key that repeats counts once).
	 * @param mixed                   $total      How many variants the shop plugin says there are in all, a whole number; anything else (or less than the variants given) is the number of variants given.
	 * @param string                  $parent_url The address of the product's own page: the host every variant address has to be on.
	 */
	public static function create( array $variants, array $axes, mixed $total, string $parent_url ): ?self {
		$given = array_values( array_filter( $variants, static fn ( mixed $variant ): bool => $variant instanceof Variant ) );
		$notes = array();

		if ( array() === $given ) {
			return null;
		}

		$count = count( $given );
		$all   = is_int( $total ) && $total >= $count ? $total : $count;
		$kept  = array_slice( $given, 0, self::MAX_VARIANTS );
		$host  = self::host( $parent_url );
		$seen  = array(
			'id'  => array(),
			'sku' => array(),
			'gtn' => array(),
			'url' => array(),
		);
		$list  = array();

		foreach ( $kept as $variant ) {
			if ( isset( $seen['id'][ $variant->id ] ) ) {
				$notes[] = 'variant_id_duplicate';

				continue;
			}

			$seen['id'][ $variant->id ] = true;
			$list[]                     = self::identified( $variant, $host, $seen, $notes );
		}

		$currency = $list[0]->offer->currency;

		foreach ( $list as $variant ) {
			if ( $variant->offer->currency !== $currency ) {
				return null;
			}
		}

		$axes = self::kept_axes( $axes, $list, $notes );

		return new self(
			array_map( static fn ( Variant $variant ): Variant => $variant->adjusted( $variant->sku, $variant->gtin, $variant->url, self::only( $variant->values, $axes ), $variant->notes ), $list ),
			$axes,
			$all,
			$all > $count || $count > self::MAX_VARIANTS,
			array_values( array_unique( $notes ) )
		);
	}

	/**
	 * The lowest and the highest price of the variants, exactly, and their currency. It is the range of the variants that are in the set: when the set is capped it is only the range of those
	 * (check capped before calling it a range of the product).
	 *
	 * @return array{low: string, high: string, currency: string}|null
	 */
	public function price_range(): ?array {
		$bounds = Price::bounds( array_map( static fn ( Variant $variant ): string => $variant->offer->price, $this->variants ) );

		return null === $bounds ? null : array(
			'low'      => $bounds['low'],
			'high'     => $bounds['high'],
			'currency' => $this->variants[0]->offer->currency,
		);
	}

	/**
	 * The variant with its identity checked against the ones before it: a SKU, a GTIN or an address that an earlier variant has is dropped from this one, and an address that is not on the
	 * host of the product's page is dropped.
	 *
	 * @param Variant                                                                                                   $variant The variant.
	 * @param string                                                                                                    $host    The host of the product's page (lower case), an empty string when it has none.
	 * @param array{id: array<int, true>, sku: array<string, true>, gtn: array<string, true>, url: array<string, true>} $seen    The identities of the variants before; this call appends to it.
	 * @param string[]                                                                                                  $notes   The notes so far; this call appends to it.
	 */
	private static function identified( Variant $variant, string $host, array &$seen, array &$notes ): Variant {
		$sku  = $variant->sku;
		$gtin = $variant->gtin;
		$url  = $variant->url;
		$low  = strtolower( $sku );

		if ( '' !== $sku && isset( $seen['sku'][ $low ] ) ) {
			$notes[] = 'variant_sku_duplicate';
			$sku     = '';
		}

		if ( '' !== $gtin && isset( $seen['gtn'][ $gtin ] ) ) {
			$notes[] = 'variant_gtin_duplicate';
			$gtin    = '';
		}

		if ( '' !== $url && ( '' === $host || self::host( $url ) !== $host ) ) {
			$notes[] = 'variant_url_foreign';
			$url     = '';
		}

		if ( '' !== $url && isset( $seen['url'][ $url ] ) ) {
			$notes[] = 'variant_url_duplicate';
			$url     = '';
		}

		if ( '' !== $sku ) {
			$seen['sku'][ strtolower( $sku ) ] = true;
		}

		if ( '' !== $gtin ) {
			$seen['gtn'][ $gtin ] = true;
		}

		if ( '' !== $url ) {
			$seen['url'][ $url ] = true;
		}

		return $variant->adjusted( $sku, $gtin, $url, $variant->values, $variant->notes );
	}

	/**
	 * The axes that vary the variants: every variant has a value for the axis and there are at least two different values; the others are dropped with a note.
	 *
	 * @param array<array-key, mixed> $axes  The axes offered.
	 * @param Variant[]               $variants The variants of the set.
	 * @param string[]                $notes    The notes so far; this call appends to it.
	 * @return VariantAxis[]
	 */
	private static function kept_axes( array $axes, array $variants, array &$notes ): array {
		$kept = array();
		$keys = array();

		foreach ( $axes as $axis ) {
			if ( ! $axis instanceof VariantAxis || isset( $keys[ $axis->key ] ) ) {
				continue;
			}

			$keys[ $axis->key ] = true;
			$distinct           = array();
			$complete           = true;

			foreach ( $variants as $variant ) {
				$value = $variant->values[ $axis->key ] ?? '';

				if ( '' === $value ) {
					$complete = false;

					break;
				}

				$distinct[ mb_strtolower( $value, 'UTF-8' ) ] = true;
			}

			if ( $complete && count( $distinct ) >= 2 ) {
				$kept[] = $axis;
			} else {
				$notes[] = 'axis_dropped';
			}
		}

		return $kept;
	}

	/**
	 * The values of a variant for the axes that are kept.
	 *
	 * @param array<string, string> $values The values by attribute key.
	 * @param VariantAxis[]         $axes   The axes that are kept.
	 * @return array<string, string>
	 */
	private static function only( array $values, array $axes ): array {
		$only = array();

		foreach ( $axes as $axis ) {
			if ( isset( $values[ $axis->key ] ) ) {
				$only[ $axis->key ] = $values[ $axis->key ];
			}
		}

		return $only;
	}

	/**
	 * The host of an address in lower case, or an empty string when it has none.
	 *
	 * @param string $url An address.
	 */
	private static function host( string $url ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Domain stays WordPress-free; only the host of an address that Url::sanitize() already accepted is read.
		$host = parse_url( $url, PHP_URL_HOST );

		return is_string( $host ) ? strtolower( $host ) : '';
	}
}
