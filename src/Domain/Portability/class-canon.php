<?php
/**
 * The canonical form of a stored value, and its hash.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * One way to turn a value of a field (a text, a flag, a list, a small array) into bytes, so that "the same value" has one meaning everywhere in the
 * family: the preview, the journal, the check before a write and the rollback all compare with it. Associative arrays are put in key order, lists keep
 * their order, texts and numbers are written as they are, and nothing is ever normalised on the way (a text keeps its spaces, "" is not null, false is
 * not null, 0 is not false). A value that cannot be written (a resource, invalid UTF-8) has no canonical form: null.
 */
final class Canon {

	/**
	 * The canonical JSON text of a value, or null when it has none.
	 *
	 * @param mixed $value Any value of a field.
	 */
	public static function encode( mixed $value ): ?string {
		$sorted = self::sorted( $value );

		// JSON_PRESERVE_ZERO_FRACTION keeps the integer 1 and the float 1.0 apart ("1" and "1.0"): the type of a value is part of its identity here, so a typed target never reads "1" for "1.0".
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP writer of the domain (no WordPress call there); wp_json_encode() retries a failed encoding on a sanitised copy, which would compare something other than what was given.
		$json = json_encode( $sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );

		return false === $json ? null : $json;
	}

	/**
	 * The first 32 hex digits of the SHA-256 of the canonical form (128 bits), empty for a value that has none.
	 *
	 * @param mixed $value Any value of a field.
	 */
	public static function hash( mixed $value ): string {
		$text = self::encode( $value );

		return null === $text ? '' : substr( hash( 'sha256', $text ), 0, 32 );
	}

	/**
	 * Whether two values are the same value: the same canonical form, and one that exists.
	 *
	 * @param mixed $first  A value.
	 * @param mixed $second Another value.
	 */
	public static function same( mixed $first, mixed $second ): bool {
		$left  = self::encode( $first );
		$right = self::encode( $second );

		return null !== $left && $left === $right;
	}

	/**
	 * The first 32 hex digits of the SHA-256 of the exact bytes of a stored row, empty for no row.
	 *
	 * @param string|null $raw The stored text, null when there is no row.
	 */
	public static function raw_hash( ?string $raw ): string {
		return null === $raw ? '' : substr( hash( 'sha256', $raw ), 0, 32 );
	}

	/**
	 * Whether a text is a hash of this family (32 lower case hex digits).
	 *
	 * @param mixed $value Candidate.
	 */
	public static function is_hash( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $value );
	}

	/**
	 * A copy of a value with every associative array in key order.
	 *
	 * @param mixed $value Any value.
	 */
	private static function sorted( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$out = array();

		foreach ( $value as $key => $item ) {
			$out[ $key ] = self::sorted( $item );
		}

		if ( ! array_is_list( $out ) ) {
			ksort( $out, SORT_STRING );
		}

		return $out;
	}
}
