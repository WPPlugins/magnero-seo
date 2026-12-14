<?php
/**
 * Strict checks of the stored and the received data of the Google tools.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * Small pure checks that every reader of a stored document and every parser of an answer of Google uses, so that the rule "a stored value that is not exactly what
 * to_array() writes is not a document of this build" is spelled once. The checks only answer yes or no (or the cleaned text); nothing is repaired, and nothing
 * here knows a secret.
 */
final class Shape {

	/**
	 * Whether an array has exactly these keys, in this order.
	 *
	 * @param mixed    $value The value.
	 * @param string[] $keys  The keys.
	 */
	public static function exact( mixed $value, array $keys ): bool {
		return is_array( $value ) && array_keys( $value ) === $keys;
	}

	/**
	 * Whether a value is a whole number from $min to $max.
	 *
	 * @param mixed $value The value.
	 * @param int   $min   The smallest.
	 * @param int   $max   The largest.
	 */
	public static function whole( mixed $value, int $min, int $max ): bool {
		return is_int( $value ) && $value >= $min && $value <= $max;
	}

	/**
	 * Whether a value is lower case hexadecimal text of exactly this length.
	 *
	 * @param mixed $value  The value.
	 * @param int   $length The length.
	 */
	public static function hex( mixed $value, int $length ): bool {
		return is_string( $value ) && strlen( $value ) === $length && 1 === preg_match( '/^[0-9a-f]+$/D', $value );
	}

	/**
	 * Whether a value is exactly one of the words.
	 *
	 * @param mixed    $value The value.
	 * @param string[] $words The words.
	 */
	public static function word( mixed $value, array $words ): bool {
		return is_string( $value ) && in_array( $value, $words, true );
	}

	/**
	 * Whether a value is a finite number of at least $min (an integer is a number too).
	 *
	 * @param mixed $value The value.
	 * @param float $min   The smallest.
	 */
	public static function number( mixed $value, float $min = 0.0 ): bool {
		return ( is_int( $value ) || is_float( $value ) ) && is_finite( (float) $value ) && (float) $value >= $min;
	}

	/**
	 * Whether a value is text that is already clean: valid UTF-8, no control or format character, at most $max characters.
	 *
	 * @param mixed $value The value.
	 * @param int   $max   The most characters.
	 */
	public static function text( mixed $value, int $max ): bool {
		return is_string( $value ) && self::clean( $value, $max ) === $value;
	}

	/**
	 * The cleaned copy of a text of Google or of a person: valid UTF-8 only (anything else becomes an empty text), control and format characters become a space,
	 * runs of white space become one space, no space at both ends, at most $max characters. It is escaped wherever it is printed and never fetched.
	 *
	 * @param mixed $value The text as it arrived.
	 * @param int   $max   The most characters.
	 */
	public static function clean( mixed $value, int $max ): string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return '';
		}

		$text = (string) preg_replace( '/[\p{Cc}\p{Cf}\p{Z}<>]+/u', ' ', $value );

		return trim( mb_substr( trim( $text ), 0, max( 0, $max ), 'UTF-8' ) );
	}

	/**
	 * A number rounded to six places; null when it is not a finite number of at least $min.
	 *
	 * @param mixed $value The value.
	 * @param float $min   The smallest.
	 */
	public static function round( mixed $value, float $min = 0.0 ): ?float {
		return self::number( $value, $min ) ? round( (float) $value, 6 ) : null;
	}

	/**
	 * A Unix time from an RFC 3339 text of Google ("2026-10-13T08:15:30Z", fractions and offsets accepted); null when it is not one or lies outside 2000 to 2100.
	 *
	 * @param mixed $value The text.
	 */
	public static function time( mixed $value ): ?int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/D', $value ) ) {
			return null;
		}

		$time = strtotime( $value );

		return false !== $time && $time >= 946684800 && $time <= 4102444800 ? $time : null;
	}

	/**
	 * The state of a stored document by its version: "current" for this version, "newer" for a larger whole number, "invalid" for anything else.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 * @param int                     $version  The version of this build.
	 */
	public static function version_state( array $document, int $version ): string {
		$stored = $document['version'] ?? null;

		if ( ! is_int( $stored ) ) {
			return 'invalid';
		}

		return $stored === $version ? 'current' : ( $stored > $version ? 'newer' : 'invalid' );
	}
}
