<?php
/**
 * Pure text normalisation helpers.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * Pure text normalisation. Nothing here escapes for HTML: storage keeps plain text and every
 * output context escapes at the moment of printing.
 */
final class Text {

	/**
	 * Normalises user supplied text: valid UTF-8, no markup, no control characters, single spaces.
	 * Idempotent, and leaves entities and a lone "<" or ">" untouched.
	 *
	 * @param string $value Raw user supplied text.
	 */
	public static function plain( string $value ): string {
		return self::squash( self::strip_markup( self::utf8( $value ) ) );
	}

	/**
	 * Normalises text produced by WordPress APIs, which is HTML (entities from wptexturize and friends).
	 *
	 * @param string $value HTML text produced by a WordPress API.
	 */
	public static function from_html( string $value ): string {
		$value = html_entity_decode( self::strip_markup( self::utf8( $value ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return self::squash( self::utf8( $value ) );
	}

	/**
	 * Returns the input when it is valid UTF-8, otherwise a copy with invalid sequences replaced.
	 *
	 * @param string $value Text that may hold invalid UTF-8.
	 */
	public static function utf8( string $value ): string {
		if ( mb_check_encoding( $value, 'UTF-8' ) ) {
			return $value;
		}

		$converted = mb_convert_encoding( $value, 'UTF-8', 'UTF-8' );

		return is_string( $converted ) ? $converted : '';
	}

	/**
	 * Turns control characters and line separators into spaces, collapses whitespace and trims.
	 *
	 * @param string $value Text to normalise.
	 */
	public static function squash( string $value ): string {
		$value = preg_replace( '/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{2028}\x{2029}]+/u', ' ', $value ) ?? '';
		$value = preg_replace( '/\s+/u', ' ', $value ) ?? '';

		return trim( $value );
	}

	/**
	 * Length in characters, not bytes.
	 *
	 * @param string $value Text to measure.
	 */
	public static function length( string $value ): int {
		return mb_strlen( $value, 'UTF-8' );
	}

	/**
	 * Cuts to at most $max characters without splitting a code point, preferring a word boundary,
	 * and marks the cut with an ellipsis.
	 *
	 * @param string $value Text to cut.
	 * @param int    $max   Maximum length in characters, the ellipsis included.
	 */
	public static function truncate( string $value, int $max ): string {
		if ( $max < 1 ) {
			return '';
		}

		if ( self::length( $value ) <= $max ) {
			return $value;
		}

		$cut   = mb_substr( $value, 0, $max - 1, 'UTF-8' );
		$space = mb_strrpos( $cut, ' ', 0, 'UTF-8' );

		if ( false !== $space && $space >= (int) floor( ( $max - 1 ) * 0.6 ) ) {
			$cut = mb_substr( $cut, 0, $space, 'UTF-8' );
		}

		$cut = preg_replace( '/[\s,.;:\-–—]+$/u', '', $cut ) ?? '';

		return $cut . '…';
	}

	/**
	 * Removes comments, script/style blocks and complete tags. Repeats until stable so that nested
	 * fragments such as "<<b>b>" cannot reassemble a tag.
	 *
	 * @param string $value Text that may contain markup.
	 */
	private static function strip_markup( string $value ): string {
		do {
			$before = $value;
			$value  = preg_replace( '#<!--.*?-->#s', ' ', $value ) ?? '';
			$value  = preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', ' ', $value ) ?? '';
			$value  = preg_replace( '#</?[A-Za-z][^<>]*>#', ' ', $value ) ?? '';
		} while ( $value !== $before );

		return $value;
	}
}
