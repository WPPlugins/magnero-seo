<?php
/**
 * Strict checks of the stored documents of the notifications.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * Small pure checks that every strict reader of a stored document uses, so that the rule "a stored value that is not exactly what to_array() writes is not a document of this build" is spelled
 * once. They only answer yes or no (or the cleaned text); nothing is repaired and nothing here knows an address or a secret.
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
	 * Whether a value is a plain lower case word: letters, digits and underscores, starting with a letter, at most $max characters.
	 *
	 * @param mixed $value The value.
	 * @param int   $max   The most characters.
	 */
	public static function token( mixed $value, int $max = 30 ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-z][a-z0-9_]*$/D', $value ) && strlen( $value ) <= $max;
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
	 * Whether a value is a list (no gaps, no names) of at most $max items.
	 *
	 * @param mixed $value The value.
	 * @param int   $max   The most items.
	 */
	public static function list_of( mixed $value, int $max ): bool {
		return is_array( $value ) && array_is_list( $value ) && count( $value ) <= $max;
	}

	/**
	 * The cleaned copy of a text that was typed or measured: valid UTF-8 only (anything else becomes an empty text), control and format characters and the angle brackets become a space, runs of
	 * white space become one space, no space at both ends, at most $max characters. It is never an address, a link or markup.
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
