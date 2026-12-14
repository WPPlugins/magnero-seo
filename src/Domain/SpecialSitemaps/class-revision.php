<?php
/**
 * The revision of a stored document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

/**
 * Turns a plain value (null, bool, int, float, string and arrays of them) into one text that is the same for the same value and different for every
 * different one: each part carries its type and its length, so no two values can give the same text. The revision of a document is the first 20
 * digits of the SHA-256 digest of that text, the shape the forms and the tools carry back with a change. Because the stored document is canonical
 * (it reads back to the same bytes), a revision is a function of the exact stored bytes: the same bytes, the same revision. Pure; no JSON, no
 * WordPress, no clock.
 */
final class Revision {

	/**
	 * The length of a revision: 20 lower case hexadecimal digits.
	 */
	public const LENGTH = 20;

	/**
	 * The pattern of a revision.
	 */
	public const PATTERN = '/\A[0-9a-f]{20}\z/';

	/**
	 * The revision of a value.
	 *
	 * @param mixed $value The value.
	 */
	public static function of( mixed $value ): string {
		return substr( hash( 'sha256', self::text( $value ) ), 0, self::LENGTH );
	}

	/**
	 * Whether a text has the shape of a revision.
	 *
	 * @param mixed $value The candidate.
	 */
	public static function is_valid( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::PATTERN, $value );
	}

	/**
	 * The canonical text of a value.
	 *
	 * @param mixed $value The value; an object or a resource counts as one fixed mark.
	 */
	private static function text( mixed $value ): string {
		if ( null === $value ) {
			return 'n';
		}

		if ( is_bool( $value ) ) {
			return $value ? 't' : 'f';
		}

		if ( is_int( $value ) ) {
			return 'i' . $value . ';';
		}

		if ( is_float( $value ) ) {
			return 'd' . $value . ';';
		}

		if ( is_string( $value ) ) {
			return 's' . strlen( $value ) . ':' . $value;
		}

		if ( ! is_array( $value ) ) {
			return 'x';
		}

		$text = ( array_is_list( $value ) ? 'l' : 'm' ) . count( $value ) . '[';

		foreach ( $value as $key => $item ) {
			$text .= ( is_int( $key ) ? 'i' . $key : 's' . strlen( $key ) . ':' . $key ) . '=' . self::text( $item ) . ',';
		}

		return $text . ']';
	}
}
