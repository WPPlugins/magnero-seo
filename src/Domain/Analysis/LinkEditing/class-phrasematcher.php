<?php
/**
 * Finds a phrase in a text, by whole words, with a stated rule for case, white space and the Turkish letter I.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Fold;
use MagneroSEO\Domain\Text;

/**
 * The matching rule of link insertion, in one place. It is deliberately plain, so that what the preview shows is what a person expects:
 *
 *  - the text is the DECODED text of one HTML text node (entities already read once by the caller), so "kedi&nbsp;bakımı" is the text "kedi bakımı";
 *  - a match is a run of whole characters equal to the phrase, character for character; there is no stemming and no inflection guess:
 *    "kitap" is not found in "kitaplık", and the Turkish suffix after an apostrophe ("SEO'nun") does not stop "SEO" from being a whole word;
 *  - the match must start and end on a word boundary inside the node: the characters next to it may not be letters, digits, marks or an underscore;
 *    a match at the very edge of the node is reported with its edge flag so the caller can look at what lies beyond;
 *  - case: "sensitive" compares the characters as they are; "insensitive" folds each character with the shared Fold rules, in which the Turkish I
 *    pairs stay apart when the site language is Turkish (I is ı and İ is i), and I is i otherwise;
 *  - white space: every white space character of the text (space, tab, line break, no-break space and the other Unicode spaces) is one space,
 *    one for one, so a phrase with single spaces matches text separated by one no-break space but not by two spaces in a row;
 *  - there is no Unicode normalisation: a letter written as one code point and the same letter written as two are different texts.
 *
 * Positions are in characters, not bytes; the caller maps them back to the bytes of the node.
 */
final class PhraseMatcher {

	/**
	 * The white space characters that count as a space.
	 */
	private const SPACES = '/[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]/u';

	/**
	 * A phrase as it is stored and compared: valid UTF-8, no controls, one space between words, trimmed.
	 *
	 * @param string $phrase The phrase as typed.
	 */
	public static function clean( string $phrase ): string {
		return Text::squash( Text::utf8( $phrase ) );
	}

	/**
	 * Where a phrase occurs in a text, from left to right, without overlaps.
	 *
	 * @param string      $text      The decoded text of one text node (valid UTF-8).
	 * @param string      $phrase    The phrase, as returned by clean().
	 * @param bool        $sensitive Whether case matters.
	 * @param bool        $turkish   Whether the Turkish rule for the letter I applies (only used when case does not matter).
	 * @param int         $max       Most occurrences returned; the search stops there. A caller that must know whether there were more asks for one more than it can use.
	 * @param string|null $haystack  The text as prepare() makes it for the same two flags, when the caller has it already (many phrases are looked for in one text); null to make it here.
	 * @return array<int, array{start: int, length: int, left_edge: bool, right_edge: bool}> Character position and length of each occurrence, and whether it touches an edge of the text.
	 */
	public static function find( string $text, string $phrase, bool $sensitive, bool $turkish, int $max, ?string $haystack = null ): array {
		$needle = self::prepare( $phrase, $sensitive, $turkish );

		if ( '' === $needle || '' === $text || $max < 1 ) {
			return array();
		}

		$haystack ??= self::prepare( $text, $sensitive, $turkish );
		$total      = mb_strlen( $haystack, 'UTF-8' );
		$size       = mb_strlen( $needle, 'UTF-8' );
		$found      = array();
		$offset     = 0;
		$hits       = 0;

		if ( mb_strlen( $text, 'UTF-8' ) !== $total ) {
			return array();
		}

		while ( $offset <= $total - $size && $hits < $max ) {
			$at = mb_strpos( $haystack, $needle, $offset, 'UTF-8' );

			if ( false === $at ) {
				break;
			}

			$left  = $at > 0 ? mb_substr( $text, $at - 1, 1, 'UTF-8' ) : '';
			$right = $at + $size < $total ? mb_substr( $text, $at + $size, 1, 'UTF-8' ) : '';

			if ( ( '' === $left || ! self::is_word( $left ) ) && ( '' === $right || ! self::is_word( $right ) ) ) {
				++$hits;

				$found[] = array(
					'start'      => $at,
					'length'     => $size,
					'left_edge'  => 0 === $at,
					'right_edge' => $at + $size === $total,
				);
				$offset  = $at + $size;

				continue;
			}

			$offset = $at + 1;
		}

		return $found;
	}

	/**
	 * Whether a character is part of a word: a letter, a digit, a mark or an underscore.
	 *
	 * @param string $char One character.
	 */
	public static function is_word( string $char ): bool {
		return 1 === preg_match( '/^[\p{L}\p{N}\p{M}_]$/u', $char );
	}

	/**
	 * A text as it is compared: every white space character a space, and for case-insensitive matching every character folded. The result
	 * has as many characters as the text, so positions in it are positions in the text.
	 *
	 * @param string $value     The text.
	 * @param bool   $sensitive Whether case matters.
	 * @param bool   $turkish   Whether the Turkish rule for the letter I applies.
	 */
	public static function prepare( string $value, bool $sensitive, bool $turkish ): string {
		$spaced = preg_replace( self::SPACES, ' ', $value );
		$text   = is_string( $spaced ) ? $spaced : $value;

		if ( $sensitive ) {
			return $text;
		}

		$folded = Fold::lower( $text, $turkish );

		return mb_strlen( $folded, 'UTF-8' ) === mb_strlen( $text, 'UTF-8' ) ? $folded : self::fold_each( $text, $turkish );
	}

	/**
	 * Folds a text one character at a time, keeping a character as it is when its fold is not exactly one character.
	 *
	 * @param string $text    The text.
	 * @param bool   $turkish Whether the Turkish rule for the letter I applies.
	 */
	private static function fold_each( string $text, bool $turkish ): string {
		$out = '';

		foreach ( mb_str_split( $text, 1, 'UTF-8' ) as $char ) {
			$one  = Fold::lower( $char, $turkish );
			$out .= 1 === mb_strlen( $one, 'UTF-8' ) ? $one : $char;
		}

		return $out;
	}
}
