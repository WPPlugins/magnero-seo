<?php
/**
 * What may be shown on the command line: values only, never a secret, a token or a nonce.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CLI;

/**
 * The one cleaning every answer passes. It is a second line, not the first: the facades already project what a person may see. It drops what must never be printed
 * whatever the facade gave (a key that names a nonce, a token, a secret, a password, an authorization or a cookie), keeps only scalars and lists or objects of them, bounds the
 * depth, the number of entries and the length of a text, and removes the control characters that could move a terminal or break a line of a table.
 */
final class Redactor {

	/**
	 * The keys that are dropped, wherever they are.
	 */
	private const DROPPED_KEY = '/(nonce|token|secret|passw|authoriz|cookie|credential|api[_-]?key|private[_-]?key|bearer|salt)/i';

	/**
	 * The deepest an array may be.
	 */
	public const MAX_DEPTH = 8;

	/**
	 * The most entries of one array.
	 */
	public const MAX_ITEMS = 1000;

	/**
	 * The longest text of a value, in bytes.
	 */
	public const MAX_TEXT = 8192;

	/**
	 * A value cleaned: scalars as they are (a number that is not finite becomes null), texts cleaned, arrays cleaned entry by entry, everything else (an object, a closure,
	 * a resource) dropped to null.
	 *
	 * @param mixed $value The value.
	 * @param int   $depth How deep the value is.
	 */
	public static function clean( mixed $value, int $depth = 0 ): mixed {
		if ( is_bool( $value ) || is_int( $value ) || null === $value ) {
			return $value;
		}

		if ( is_float( $value ) ) {
			return is_finite( $value ) ? $value : null;
		}

		if ( is_string( $value ) ) {
			return self::text( $value, self::MAX_TEXT );
		}

		if ( ! is_array( $value ) || $depth >= self::MAX_DEPTH ) {
			return null;
		}

		$out = array();

		foreach ( array_slice( $value, 0, self::MAX_ITEMS, true ) as $key => $item ) {
			if ( is_string( $key ) && ( 1 === preg_match( self::DROPPED_KEY, $key ) || strlen( $key ) > 64 ) ) {
				continue;
			}

			$out[ $key ] = self::clean( $item, $depth + 1 );
		}

		return $out;
	}

	/**
	 * A text of at most a number of bytes: valid UTF-8, with no control character but the line break and the tab.
	 *
	 * @param string $text The text.
	 * @param int    $max  The most bytes.
	 */
	public static function text( string $text, int $max = 400 ): string {
		$text = mb_scrub( $text, 'UTF-8' );
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );

		return strlen( $text ) > $max ? mb_strcut( $text, 0, $max, 'UTF-8' ) : $text;
	}

	/**
	 * A text on one line: every run of white space is one space, no control character, at most a number of bytes.
	 *
	 * @param string $text The text.
	 * @param int    $max  The most bytes.
	 */
	public static function line( string $text, int $max = 300 ): string {
		$text = mb_scrub( $text, 'UTF-8' );
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text );
		$text = trim( (string) preg_replace( '/ {2,}/', ' ', $text ) );

		return strlen( $text ) > $max ? mb_strcut( $text, 0, $max, 'UTF-8' ) : $text;
	}

	/**
	 * Whether a key may be shown.
	 *
	 * @param string $key The key.
	 */
	public static function key_allowed( string $key ): bool {
		return 1 !== preg_match( self::DROPPED_KEY, $key );
	}
}
