<?php
/**
 * Strict checks of the stored document of the visitor measurement.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * Small pure checks that the strict reader of the stored document uses, so that the rule "a stored value that is not exactly what to_array() writes is not a document of this build" is spelled once. They only
 * answer yes or no; nothing is repaired and nothing here knows a provider.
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
	 * Whether a value is exactly one of the words.
	 *
	 * @param mixed    $value The value.
	 * @param string[] $words The words.
	 */
	public static function word( mixed $value, array $words ): bool {
		return is_string( $value ) && in_array( $value, $words, true );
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
