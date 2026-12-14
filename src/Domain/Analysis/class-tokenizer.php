<?php
/**
 * Splits plain text into words and sentences, by Unicode character classes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

use MagneroSEO\Domain\Text;

/**
 * Word and sentence splitting on code points. A word is a run of letters, digits and combining marks; an apostrophe or
 * hyphen between two runs stays inside ("Türkiye'nin", "e-posta"). Emoji, symbols and punctuation are separators.
 * Sentences end at . ! ? … (and full-width forms) before white space; an abbreviation such as "Dr." also ends one.
 */
final class Tokenizer {

	/**
	 * One word: letters, digits and marks, with single apostrophes or hyphens inside.
	 */
	private const WORD = '/[\p{L}\p{N}\p{M}]+(?:[\'\x{2019}\x{02BC}\-][\p{L}\p{N}\p{M}]+)*/u';

	/**
	 * White space that ends a sentence: it follows the end mark, or the end mark and one closing quote or bracket.
	 */
	private const SENTENCE_END = '/(?:(?<=[.!?\x{2026}\x{3002}\x{FF01}\x{FF1F}])|(?<=[.!?\x{2026}\x{3002}\x{FF01}\x{FF1F}]["\'\x{201D}\x{2019})\]]))\s+/u';

	/**
	 * The words of a text, in order, as written.
	 *
	 * @param string $text Plain text.
	 * @return list<string>
	 */
	public static function words( string $text ): array {
		$found = preg_match_all( self::WORD, Text::utf8( $text ), $matches );

		return false === $found || 0 === $found ? array() : array_values( $matches[0] );
	}

	/**
	 * The words of a text as exact matching keys (see Fold::key()), in order.
	 *
	 * @param string $text    Plain text.
	 * @param bool   $turkish Whether the Turkish rule for I applies.
	 * @return list<string>
	 */
	public static function keys( string $text, bool $turkish = false ): array {
		return array_map( static fn ( string $word ): string => Fold::key( $word, $turkish ), self::words( $text ) );
	}

	/**
	 * The words of a text in their loose ASCII form (see Fold::ascii()), in order. For heuristic lists only.
	 *
	 * @param string $text Plain text.
	 * @return list<string>
	 */
	public static function loose( string $text ): array {
		return array_map( array( Fold::class, 'ascii' ), self::words( $text ) );
	}

	/**
	 * How many words a text has.
	 *
	 * @param string $text Plain text.
	 */
	public static function count( string $text ): int {
		return count( self::words( $text ) );
	}

	/**
	 * The sentences of one block of text, in order, without empty ones.
	 *
	 * @param string $block One block (a paragraph or a list item) of plain text.
	 * @return list<string>
	 */
	public static function sentences( string $block ): array {
		$block = Text::squash( $block );

		if ( '' === $block ) {
			return array();
		}

		$parts = preg_split( self::SENTENCE_END, $block );

		if ( false === $parts ) {
			return array( $block );
		}

		$sentences = array();

		foreach ( $parts as $part ) {
			$part = trim( $part );

			// A piece without a single word (a lone "..." or an emoji) is not a sentence.
			if ( '' !== $part && self::count( $part ) > 0 ) {
				$sentences[] = $part;
			}
		}

		return $sentences;
	}
}
