<?php
/**
 * One variant of a product that has variants.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

/**
 * One variant of a product (a variation of a variable product): the ID the shop plugin gave it, its name, its own SKU and GTIN (never those of the product it belongs to), its own address and
 * image when it has them, ONE price (an Offer; a variant that has no valid price is no variant: nothing is written for it) and the value it has for each way the variants differ
 * (colour, size, ...: attribute key to text). Created only by create(), which keeps what is valid and records fixed notes (variant_gtin_invalid, variant_url_invalid, variant_image_invalid,
 * variant_value_invalid) for what it dropped. Whether a SKU, a GTIN or an address is only the variant's own and fits the product is for VariantSet to say. Pure and stateless.
 */
final class Variant {

	/**
	 * Longest name, in characters.
	 */
	public const MAX_NAME = 300;

	/**
	 * Longest SKU, in characters.
	 */
	public const MAX_SKU = 100;

	/**
	 * Longest value of an attribute, in characters.
	 */
	public const MAX_VALUE = 100;

	/**
	 * Creates the value from parts the factory already checked.
	 *
	 * @param int                   $id     The ID the shop plugin gave the variant.
	 * @param string                $name   The name, or an empty string.
	 * @param string                $sku    The variant's own SKU, or an empty string.
	 * @param string                $gtin   The digits of a valid GTIN of the variant, or an empty string.
	 * @param string                $url    The address of the variant, or an empty string.
	 * @param string                $image  The address of the variant's own image, or an empty string.
	 * @param Offer                 $offer  The one price of the variant.
	 * @param array<string, string> $values The value of the variant for each way the variants differ, by attribute key.
	 * @param string[]              $notes  The fixed notes of what was dropped.
	 */
	private function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $sku,
		public readonly string $gtin,
		public readonly string $url,
		public readonly string $image,
		public readonly Offer $offer,
		public readonly array $values,
		public readonly array $notes,
	) {
	}

	/**
	 * The variant, or null when it has no valid ID or no valid single price.
	 *
	 * @param array<array-key, mixed> $data The fields: id (a whole number from 1), name, sku, gtin, url, image, offer (an Offer of one price), values (attribute key to text); a missing one is empty.
	 */
	public static function create( array $data ): ?self {
		$id    = $data['id'] ?? null;
		$offer = $data['offer'] ?? null;

		if ( ! is_int( $id ) || $id < 1 || ! $offer instanceof Offer || $offer->is_range() ) {
			return null;
		}

		$notes = array();
		$gtin  = $data['gtin'] ?? null;
		$found = Gtin::normalize( $gtin );

		if ( null === $found && is_string( $gtin ) && '' !== trim( $gtin ) ) {
			$notes[] = 'variant_gtin_invalid';
		}

		$url = self::address( $data['url'] ?? null, 'variant_url_invalid', $notes );

		return new self(
			$id,
			self::text( $data['name'] ?? null, self::MAX_NAME ),
			self::text( $data['sku'] ?? null, self::MAX_SKU ),
			$found ?? '',
			$url,
			self::address( $data['image'] ?? null, 'variant_image_invalid', $notes ),
			$offer,
			self::values( $data['values'] ?? null, $notes ),
			array_values( array_unique( $notes ) )
		);
	}

	/**
	 * The same variant with its SKU, GTIN, address and values replaced by the ones the set of variants accepted for it (nothing else changes).
	 *
	 * @param string                $sku    The SKU, an empty string for none.
	 * @param string                $gtin   The GTIN digits, an empty string for none.
	 * @param string                $url    The address, an empty string for none.
	 * @param array<string, string> $values The values by attribute key.
	 * @param string[]              $notes  The notes to add.
	 */
	public function adjusted( string $sku, string $gtin, string $url, array $values, array $notes = array() ): self {
		return new self( $this->id, $this->name, $sku, $gtin, $url, $this->image, $this->offer, $values, array_values( array_unique( array_merge( $this->notes, $notes ) ) ) );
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
	 * An absolute http(s) address, or an empty string; a value that is given and is not one adds the note.
	 *
	 * @param mixed    $value Candidate, any type.
	 * @param string   $note  The note of an address that is given and not valid.
	 * @param string[] $notes The notes so far; this call appends to it.
	 */
	private static function address( mixed $value, string $note, array &$notes ): string {
		if ( null === $value || '' === $value ) {
			return '';
		}

		$url = Url::sanitize( $value );

		if ( null === $url ) {
			$notes[] = $note;

			return '';
		}

		return $url;
	}

	/**
	 * The values of the variant: attribute key to a plain text of at most MAX_VALUE characters; one that is not valid is dropped with a note.
	 *
	 * @param mixed    $value Candidate, any type.
	 * @param string[] $notes The notes so far; this call appends to it.
	 * @return array<string, string>
	 */
	private static function values( mixed $value, array &$notes ): array {
		$values = array();

		foreach ( is_array( $value ) ? $value : array() as $key => $text ) {
			$plain = self::text( $text, self::MAX_VALUE );

			if ( ! is_string( $key ) || '' === $key || '' === $plain ) {
				if ( is_string( $text ) && '' !== trim( $text ) ) {
					$notes[] = 'variant_value_invalid';
				}

				continue;
			}

			$values[ $key ] = $plain;
		}

		return $values;
	}
}
