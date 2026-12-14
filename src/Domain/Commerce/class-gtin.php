<?php
/**
 * Global Trade Item Numbers.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

/**
 * Reads a GTIN (8, 12, 13 or 14 digits, spaces and hyphens ignored) and accepts it only with a correct GS1 check digit; names its
 * schema.org property. A number that is not valid is no identifier: nothing is repaired or padded. Pure and stateless.
 */
final class Gtin {

	/**
	 * The lengths of the four kinds, with the schema.org property each one is written as.
	 */
	private const PROPERTIES = array(
		8  => 'gtin8',
		12 => 'gtin12',
		13 => 'gtin13',
		14 => 'gtin14',
	);

	/**
	 * The digits of a valid GTIN, or null when the value is not one.
	 *
	 * @param mixed $value Candidate, any type; only a text counts.
	 */
	public static function normalize( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > 32 || preg_match( '/\A[0-9][0-9 \-]*\z/', trim( $value ) ) !== 1 ) {
			return null;
		}

		$digits = (string) preg_replace( '/[^0-9]/', '', $value );

		if ( ! isset( self::PROPERTIES[ strlen( $digits ) ] ) || ! self::has_valid_check_digit( $digits ) ) {
			return null;
		}

		return $digits;
	}

	/**
	 * The schema.org property of a valid GTIN: gtin8, gtin12, gtin13 or gtin14.
	 *
	 * @param string $digits The digits that normalize() returned.
	 */
	public static function property( string $digits ): string {
		return self::PROPERTIES[ strlen( $digits ) ] ?? '';
	}

	/**
	 * Whether the last digit is the GS1 check digit of the others: from the digit next to it, going left, the weights are 3, 1, 3, 1 ...
	 * and the check digit brings the weighted sum up to a multiple of ten.
	 *
	 * @param string $digits The digits.
	 */
	private static function has_valid_check_digit( string $digits ): bool {
		$length = strlen( $digits );
		$sum    = 0;

		for ( $index = $length - 2, $weight = 3; $index >= 0; --$index, $weight = 4 - $weight ) {
			$sum += (int) $digits[ $index ] * $weight;
		}

		return ( 10 - $sum % 10 ) % 10 === (int) $digits[ $length - 1 ];
	}
}
