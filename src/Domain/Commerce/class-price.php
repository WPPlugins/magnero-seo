<?php
/**
 * Prices as exact decimals.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

/**
 * The one place that reads a price and compares two of them, always as an exact decimal and never as a floating point number: a price is a plain decimal text from "0" (at
 * most twelve whole digits and four decimals) or a whole number, kept as that text, and two prices compare as whole numbers of ten-thousandths. Anything else (a float that
 * cannot be written exactly in four decimals, a negative, a text with a sign, an exponent, a currency symbol or a thousands separator) is not a price. Pure and stateless.
 */
final class Price {

	/**
	 * The pattern of a price that is kept: whole digits (no leading zero) and up to four decimals.
	 */
	public const PATTERN = '/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,4})?\z/';

	/**
	 * Most decimals a price has.
	 */
	public const DECIMALS = 4;

	/**
	 * A price from what a source reports: a whole number from zero, or a plain decimal text of the pattern, as that text.
	 *
	 * @param mixed $value Candidate, any type; a float is never a price here (see from_float()).
	 */
	public static function read( mixed $value ): ?string {
		if ( is_int( $value ) && $value >= 0 && $value < 1000000000000 ) {
			return (string) $value;
		}

		return is_string( $value ) && preg_match( self::PATTERN, $value ) === 1 ? $value : null;
	}

	/**
	 * A price from what a shop plugin that works with floats reports: a whole number, a plain decimal text (which may be longer than the pattern, but only in zeros that are cut), or a float that
	 * is finite and not negative, which is written with four decimals and no trailing zeros. A float with more than four significant decimals is rounded the way number_format() rounds; the price
	 * that comes out is what the shop shows with its own decimals, and a value that does not fit the pattern after that is not a price.
	 *
	 * @param mixed $value Candidate, any type.
	 */
	public static function from_shop( mixed $value ): ?string {
		if ( is_float( $value ) ) {
			return is_finite( $value ) && $value >= 0 && $value < 1000000000000 ? self::read( rtrim( rtrim( number_format( $value, self::DECIMALS, '.', '' ), '0' ), '.' ) ) : null;
		}

		if ( is_string( $value ) ) {
			$value = trim( $value );

			if ( preg_match( '/\A(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/', $value ) !== 1 ) {
				return null;
			}

			// Zeros after the fourth decimal are no precision; anything else is not exact in four decimals.
			if ( str_contains( $value, '.' ) ) {
				$value = rtrim( rtrim( $value, '0' ), '.' );
			}
		}

		return self::read( is_string( $value ) ? ( '' === $value ? '0' : $value ) : $value );
	}

	/**
	 * The price as a number of ten-thousandths, so that prices compare without floating point.
	 *
	 * @param string $price A price that read() accepted.
	 */
	public static function scaled( string $price ): int {
		$parts = explode( '.', $price );

		return (int) $parts[0] * 10000 + (int) str_pad( $parts[1] ?? '', self::DECIMALS, '0' );
	}

	/**
	 * Compares two prices as exact decimals: negative when the first is lower, zero when they are equal, positive when it is higher.
	 *
	 * @param string $left  A price that read() accepted.
	 * @param string $right A price that read() accepted.
	 */
	public static function compare( string $left, string $right ): int {
		return self::scaled( $left ) <=> self::scaled( $right );
	}

	/**
	 * The lowest and the highest of a list of prices, as the texts they were given in, or null for an empty list. A price that read() does not accept stops the comparison (null): a
	 * range is never made of a price that is not one.
	 *
	 * @param string[] $prices The prices.
	 * @return array{low: string, high: string}|null
	 */
	public static function bounds( array $prices ): ?array {
		$low  = null;
		$high = null;

		foreach ( $prices as $price ) {
			if ( null === self::read( $price ) ) {
				return null;
			}

			if ( null === $low || self::compare( $price, $low ) < 0 ) {
				$low = $price;
			}

			if ( null === $high || self::compare( $price, $high ) > 0 ) {
				$high = $price;
			}
		}

		return null === $low || null === $high ? null : array(
			'low'  => $low,
			'high' => $high,
		);
	}
}
