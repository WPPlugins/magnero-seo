<?php
/**
 * Telephone numbers of a location.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

use MagneroSEO\Domain\Issue;

/**
 * Reads a telephone number as written for people: optional leading plus, digits with single spaces, dots, hyphens and balanced
 * brackets, 7 to 15 digits, at most 40 characters. The spelling is kept (only spacing is trimmed). Pure and stateless.
 */
final class Phone {

	/**
	 * Fewest digits of a number.
	 */
	public const MIN_DIGITS = 7;

	/**
	 * Most digits of a number: the E.164 limit.
	 */
	public const MAX_DIGITS = 15;

	/**
	 * Longest text of a number.
	 */
	public const MAX_LENGTH = 40;

	/**
	 * The telephone number of a value, or an empty string for none.
	 *
	 * @param mixed   $value  Candidate, any type; null and an empty text are no number.
	 * @param string  $path   Path of the field.
	 * @param Issue[] $issues The issues found so far; this call appends to it.
	 */
	public static function read( mixed $value, string $path, array &$issues ): string {
		if ( null === $value ) {
			return '';
		}

		if ( ! is_string( $value ) ) {
			$issues[] = Fields::issue( $path, Fields::INVALID );

			return '';
		}

		$text = trim( $value );

		if ( '' === $text ) {
			return '';
		}

		if ( strlen( $text ) > self::MAX_LENGTH ) {
			$issues[] = Fields::issue( $path, Fields::TOO_LONG );

			return '';
		}

		$digits = preg_replace( '/[^0-9]/', '', $text );

		if ( ! self::is_phone_text( $text ) || ! is_string( $digits ) || strlen( $digits ) < self::MIN_DIGITS || strlen( $digits ) > self::MAX_DIGITS ) {
			$issues[] = Fields::issue( $path, Fields::INVALID );

			return '';
		}

		return $text;
	}

	/**
	 * The "tel:" address of an accepted number: the plus sign, when there was one, and the digits.
	 *
	 * @param string $number A number that read() accepted.
	 */
	public static function uri( string $number ): string {
		$digits = (string) preg_replace( '/[^0-9]/', '', $number );

		return 'tel:' . ( str_starts_with( $number, '+' ) ? '+' : '' ) . $digits;
	}

	/**
	 * Whether a trimmed text only holds what a written number holds, in an order that makes sense: a leading plus sign, then
	 * digits, single separators between them and brackets that open before they close and are never nested.
	 *
	 * @param string $text A trimmed text.
	 */
	private static function is_phone_text( string $text ): bool {
		if ( preg_match( '/\A\+?[0-9(][0-9 ().\-]*\z/', $text ) !== 1 || preg_match( '/[ .\-]{2}/', $text ) === 1 ) {
			return false;
		}

		$open = false;

		foreach ( str_split( $text ) as $character ) {
			if ( '(' === $character ) {
				if ( $open ) {
					return false;
				}

				$open = true;
			} elseif ( ')' === $character ) {
				if ( ! $open ) {
					return false;
				}

				$open = false;
			}
		}

		return ! $open && ! str_ends_with( $text, ' ' ) && ! str_ends_with( $text, '-' ) && ! str_ends_with( $text, '.' );
	}
}
