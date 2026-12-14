<?php
/**
 * The closed codec of the alternative text of an attachment: the stored bytes of the row and the text WordPress reads from them, kept together.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\AI\Limits;
use MagneroSEO\Domain\AI\Validator;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Capacity;

/**
 * The value of the row "_wp_attachment_image_alt" of an attachment, as the journal keeps it: the present shape is exactly array{text: string, raw: string}, where "raw" is the exact
 * text of the database cell and "text" is the string WordPress hands out for it (get_post_meta). Absence of the row is null at the boundary of the target and is never a present value; a
 * stored value that is not acceptable is also null HERE, so a caller that must tell "missing" from "unusable" asks the row first (see AltTarget::read) and only then this codec.
 *
 * WordPress stores a string as it is, except a string that looks like serialized data, which it serializes once more (maybe_serialize), and it reads a cell that looks serialized by
 * unserializing it (maybe_unserialize). The codec therefore reads a cell like this and nothing else:
 *
 *  - it is at most Capacity::SOURCE_VALUE_BYTES bytes of valid UTF-8, and so is the text;
 *  - a cell that does not look serialized (the strict test of WordPress) is the text itself, exactly: spaces, markup, any length and the empty text are kept;
 *  - a cell that does look serialized must be exactly ONE canonical serialized STRING (s:LENGTH:"...";, the length the exact number of bytes, no leading zero, nothing before or after but the white space
 *    WordPress trims). Its text is the string inside; that text is NEVER read again (a text that itself looks serialized is a text). A serialized array, object, enumeration, flag, number or null, a
 *    serialized string with a wrong length or anything else that looks serialized is refused: WordPress would hand out something that is not a string (or false), and nothing here ever calls unserialize().
 *
 * The codec is deliberately stricter than PHP's own unserialize() in one place, and says so rather than claiming that every string WordPress could have stored is accepted: a serialized string whose length is not written
 * in the canonical form (a leading zero) or that is followed by more serialized data before its end (two strings in one cell) is refused, although PHP may still decode it; such a cell is never a baseline to plan from or to restore over.
 *
 * A NEW text is judged by the rule of the suggestions of the model (Validator::plain with Limits::ALT_CHARS) and must come out exactly as it went in: it is refused, never trimmed, squeezed or cleaned. Its
 * cell is what WordPress would store (the text itself, or its serialization when the text looks serialized in the wide test of maybe_serialize), so a literal that looks serialized round-trips as a string.
 * An old text that a person wrote is never judged by that rule: it keeps its length and its markup, and is restored byte for byte.
 */
final class AltValue {

	/**
	 * The fingerprint of an absent row and of a present one is the SHA-256 of the canonical list of the logical texts (an empty list for none, a list of one text), the one the image reader of the AI module
	 * computes for the same row; the raw cell is not part of it (two cells of one text have one fingerprint), but it is part of the identity of the value in the journal and in every comparison.
	 *
	 * @param array{text: string, raw: string}|null $value The present value, null for no row.
	 * @return string 64 hex digits, empty when the value is not a valid present value (it has no fingerprint).
	 */
	public static function fingerprint( ?array $value ): string {
		if ( null !== $value && null === self::from_value( $value ) ) {
			return '';
		}

		$canonical = Canon::encode( null === $value ? array() : array( $value['text'] ) );

		return null === $canonical ? '' : hash( 'sha256', $canonical );
	}

	/**
	 * The value of a stored cell, null when the cell is not acceptable (see the class comment).
	 *
	 * @param string $raw The exact text of the cell.
	 * @return array{text: string, raw: string}|null
	 */
	public static function from_raw( string $raw ): ?array {
		if ( strlen( $raw ) > Capacity::SOURCE_VALUE_BYTES || ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			return null;
		}

		$text = $raw;

		if ( self::looks_serialized( $raw, true ) ) {
			$text = self::serialized_string( trim( $raw ) );

			if ( null === $text || strlen( $text ) > Capacity::SOURCE_VALUE_BYTES || ! mb_check_encoding( $text, 'UTF-8' ) ) {
				return null;
			}
		}

		return array(
			'text' => $text,
			'raw'  => $raw,
		);
	}

	/**
	 * A value as the journal holds it: exactly the two keys, and a cell that reads as exactly that text.
	 *
	 * @param mixed $value The value.
	 * @return array{text: string, raw: string}|null
	 */
	public static function from_value( mixed $value ): ?array {
		if ( ! is_array( $value ) || 2 !== count( $value ) || ! is_string( $value['text'] ?? null ) || ! is_string( $value['raw'] ?? null ) ) {
			return null;
		}

		$read = self::from_raw( $value['raw'] );

		return null !== $read && $read['text'] === $value['text'] ? $read : null;
	}

	/**
	 * The value a NEW text makes: the text must be exactly what Validator::plain accepts for an alternative text (not empty, at most Limits::ALT_CHARS characters, plain, nothing to squeeze), else null.
	 *
	 * @param string $text The text.
	 * @return array{text: string, raw: string}|null
	 */
	public static function for_text( string $text ): ?array {
		$plain = Validator::plain( $text, Limits::ALT_CHARS );

		if ( null === $plain || $plain !== $text ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Writes exactly the cell that maybe_serialize() of WordPress stores for a STRING that looks serialized (a validated plain text, never data of a visitor or an object); this codec is pure and calls no WordPress function, and the cell is read back and compared with the text below before it is returned.
		$cell = self::looks_serialized( $text, false ) ? serialize( $text ) : $text;

		$value = self::from_raw( $cell );

		return null !== $value && $value['text'] === $text ? $value : null;
	}

	/**
	 * Whether a text looks serialized to WordPress (is_serialized): the strict test is the one that decides how a stored cell is read, the wide one decides how a string is stored.
	 *
	 * @param string $data   The text.
	 * @param bool   $strict Whether to apply the strict test.
	 */
	private static function looks_serialized( string $data, bool $strict ): bool {
		$data = trim( $data );

		if ( 'N;' === $data ) {
			return true;
		}

		if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
			return false;
		}

		if ( $strict ) {
			$last = substr( $data, -1 );

			if ( ';' !== $last && '}' !== $last ) {
				return false;
			}
		} else {
			$semicolon = strpos( $data, ';' );
			$brace     = strpos( $data, '}' );

			if ( false === $semicolon && false === $brace ) {
				return false;
			}

			if ( ( false !== $semicolon && $semicolon < 3 ) || ( false !== $brace && $brace < 4 ) ) {
				return false;
			}
		}

		$token = $data[0];

		if ( 's' === $token ) {
			if ( $strict ? '"' !== substr( $data, -2, 1 ) : ! str_contains( $data, '"' ) ) {
				return false;
			}

			return 1 === preg_match( '/^s:[0-9]+:/s', $data );
		}

		if ( 'a' === $token || 'O' === $token || 'E' === $token ) {
			return 1 === preg_match( '/^' . $token . ':[0-9]+:/s', $data );
		}

		if ( 'b' === $token || 'i' === $token || 'd' === $token ) {
			return 1 === preg_match( '/^' . $token . ':[0-9.E+-]+;' . ( $strict ? '$' : '' ) . '/D', $data );
		}

		return false;
	}

	/**
	 * The string inside a canonical serialized string, null for anything else: the length is the exact number of bytes between the quotes (digits only, no leading zero) and the text ends right after them.
	 *
	 * @param string $data The trimmed cell.
	 */
	private static function serialized_string( string $data ): ?string {
		if ( 1 !== preg_match( '/^s:(0|[1-9][0-9]{0,5}):"/D', $data, $head ) ) {
			return null;
		}

		$length = (int) $head[1];
		$start  = strlen( $head[0] );

		if ( strlen( $data ) !== $start + $length + 2 || '";' !== substr( $data, $start + $length ) ) {
			return null;
		}

		return substr( $data, $start, $length );
	}
}
