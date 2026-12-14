<?php
/**
 * The parts of a location that a public output can show, and the strict reading of the choices that name them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

/**
 * The one list of the parts a location can show on a page (name, address, phone, url, hours, payments, map), the parts shown when none is chosen, and the strict
 * readers of what a shortcode or a block says about them: a "show" text or list, and the ID of a location. Both public outputs (the shortcodes and the blocks) and the
 * editor preview read their attributes here, so that they cannot disagree. Pure: no WordPress call. Anything unreadable is the default or nothing, never an error.
 */
final class Parts {

	/**
	 * The parts a "show" choice can name, in the order they are shown.
	 */
	public const KNOWN = array( 'name', 'address', 'phone', 'url', 'hours', 'payments', 'map' );

	/**
	 * The parts shown when none is chosen or none that is chosen is known.
	 */
	public const DEFAULTS = array( 'name', 'address', 'phone', 'hours', 'map' );

	/**
	 * Most characters of a "show" text that are read; a longer one is read as no choice.
	 */
	public const MAX_SHOW_CHARS = 200;

	/**
	 * The parts a "show" text names: the known words in the order of KNOWN, or the default parts when it names none. Words are separated by commas and may be written in any case.
	 *
	 * @param string $show The text.
	 * @return string[]
	 */
	public static function from_text( string $show ): array {
		if ( strlen( $show ) > self::MAX_SHOW_CHARS ) {
			return self::DEFAULTS;
		}

		$named = array_map( 'trim', explode( ',', strtolower( $show ) ) );
		$known = array_values( array_intersect( self::KNOWN, $named ) );

		return array() === $known ? self::DEFAULTS : $known;
	}

	/**
	 * The parts a list of words names: the known words in the order of KNOWN, or the default parts when the value is not a list of texts or names none.
	 *
	 * @param mixed $given The value, any type.
	 * @return string[]
	 */
	public static function from_list( mixed $given ): array {
		if ( ! is_array( $given ) || ! array_is_list( $given ) || count( $given ) > count( self::KNOWN ) * 2 ) {
			return self::DEFAULTS;
		}

		$named = array();

		foreach ( $given as $word ) {
			if ( is_string( $word ) ) {
				$named[] = strtolower( trim( $word ) );
			}
		}

		$known = array_values( array_intersect( self::KNOWN, $named ) );

		return array() === $known ? self::DEFAULTS : $known;
	}

	/**
	 * The ID of a location that an attribute names: 0 for no ID (the primary location), a positive whole number, or null when the value is not one. A text is read strictly
	 * (digits only, no leading zero, at most sixteen), a number must be a whole number that is not negative; nothing is rounded or cast.
	 *
	 * @param mixed $value The value, any type.
	 */
	public static function id( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}

		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = trim( $value );

		if ( '' === $value ) {
			return 0;
		}

		return preg_match( '/\A[1-9][0-9]{0,15}\z/', $value ) === 1 ? (int) $value : null;
	}
}
