<?php
/**
 * A canonical text of a value, for revisions and digests.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

/**
 * Turns a plain value (null, bool, int, float, string and arrays of them) into one text that is the same for the same value and different for every
 * different one: each part carries its type and its length, so no two values can give the same text. Pure; no JSON, no WordPress, no clock.
 *
 * It is the base of the revision of a document (the 20 hexadecimal digits a write has to carry back) and of the digest that tells the sitemap whether
 * what a page prints really changed. It is not a storage format.
 */
final class Canonical {

	/**
	 * The length of a revision: 20 lower case hexadecimal digits, the shape the MCP tools and the forms carry.
	 */
	public const REVISION_LENGTH = 20;

	/**
	 * The canonical text of a value.
	 *
	 * @param mixed $value The value; an object or a resource counts as one fixed mark.
	 */
	public static function of( mixed $value ): string {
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
			$text .= ( is_int( $key ) ? 'i' . $key : 's' . strlen( $key ) . ':' . $key ) . '=' . self::of( $item ) . ',';
		}

		return $text . ']';
	}

	/**
	 * The SHA-256 digest of a value, 64 lower case hexadecimal digits.
	 *
	 * @param mixed $value The value.
	 */
	public static function hash( mixed $value ): string {
		return hash( 'sha256', self::of( $value ) );
	}

	/**
	 * The revision of a value: the first 20 digits of its digest.
	 *
	 * @param mixed $value The value.
	 */
	public static function revision( mixed $value ): string {
		return substr( self::hash( $value ), 0, self::REVISION_LENGTH );
	}
}
