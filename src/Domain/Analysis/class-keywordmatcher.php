<?php
/**
 * Finds a keyphrase in a list of word keys, with a heuristic for Turkish suffixes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * Matches a keyphrase against the word keys of a text (Tokenizer::keys(), made with the same $turkish flag). Two kinds,
 * reported apart: exact (the keys are equal; for Turkish the ı and i stay different) and inflected (Turkish only: the
 * phrase word followed by a suffix chain, with the softening kitap→kitabı, ağaç→ağacı, çocuk→çocuğu, renk→rengi). Inflected
 * is a heuristic: a derived word such as kitaplık also matches kitap, and a word of fewer than 4 letters needs an
 * apostrophe before the suffix. Occurrences do not overlap.
 */
final class KeywordMatcher {

	/**
	 * The longest suffix chain behind a stem, in characters, apostrophe included.
	 */
	private const MAX_SUFFIX = 9;

	/**
	 * Last consonants of a stem that soften before a vowel, and what they become.
	 */
	private const SOFTENING = array(
		'p' => 'b',
		'ç' => 'c',
		't' => 'd',
		'k' => 'ğ',
	);

	/**
	 * How a word key matches a phrase word key: 'exact', 'inflected' or '' for no match.
	 *
	 * @param string $word    Word key of the text.
	 * @param string $phrase  Word key of the phrase.
	 * @param bool   $turkish Whether the Turkish suffix heuristic applies.
	 */
	public static function word( string $word, string $phrase, bool $turkish ): string {
		if ( '' === $word || '' === $phrase ) {
			return '';
		}

		if ( $word === $phrase ) {
			return 'exact';
		}

		return $turkish && self::inflected( $word, $phrase ) ? 'inflected' : '';
	}

	/**
	 * Where a phrase occurs in a text, from left to right, without overlaps.
	 *
	 * @param array<int, string> $keys    Word keys of the text, in order.
	 * @param Keyphrase          $phrase  The phrase.
	 * @param bool               $turkish Whether the Turkish suffix heuristic applies.
	 * @return list<array{position: int, kind: string}> Index of the first word of every occurrence, and 'exact' (all words exact) or 'inflected'.
	 */
	public static function find( array $keys, Keyphrase $phrase, bool $turkish ): array {
		$words = $phrase->keys( $turkish );
		$size  = count( $words );
		$total = count( $keys );
		$found = array();

		if ( 0 === $size || $total < $size ) {
			return array();
		}

		$index = 0;

		while ( $index <= $total - $size ) {
			$kind = self::occurrence( $keys, $index, $words, $turkish );

			if ( '' === $kind ) {
				++$index;

				continue;
			}

			$found[] = array(
				'position' => $index,
				'kind'     => $kind,
			);

			$index += $size;
		}

		return $found;
	}

	/**
	 * How many times a phrase occurs in a text.
	 *
	 * @param array<int, string> $keys    Word keys of the text, in order.
	 * @param Keyphrase          $phrase  The phrase.
	 * @param bool               $turkish Whether the Turkish suffix heuristic applies.
	 */
	public static function count( array $keys, Keyphrase $phrase, bool $turkish ): int {
		return count( self::find( $keys, $phrase, $turkish ) );
	}

	/**
	 * Whether a text contains the phrase at least once (the text is cut into word keys here).
	 *
	 * @param string    $text    Plain text.
	 * @param Keyphrase $phrase  The phrase.
	 * @param bool      $turkish Whether the Turkish suffix heuristic applies.
	 */
	public static function contains( string $text, Keyphrase $phrase, bool $turkish ): bool {
		return array() !== self::find( Tokenizer::keys( $text, $turkish ), $phrase, $turkish );
	}

	/**
	 * The kind of the occurrence that starts at $index, or '' when there is none.
	 *
	 * @param array<int, string> $keys    Word keys of the text.
	 * @param int                $index   Index of the first word.
	 * @param array<int, string> $words   Word keys of the phrase.
	 * @param bool               $turkish Whether the Turkish suffix heuristic applies.
	 */
	private static function occurrence( array $keys, int $index, array $words, bool $turkish ): string {
		$kind = 'exact';

		foreach ( $words as $offset => $word ) {
			$how = self::word( $keys[ $index + $offset ], $word, $turkish );

			if ( '' === $how ) {
				return '';
			}

			if ( 'inflected' === $how ) {
				$kind = 'inflected';
			}
		}

		return $kind;
	}

	/**
	 * Whether a word is a Turkish inflection of a stem: the stem (or its softened form before a vowel) followed by a
	 * plain suffix chain.
	 *
	 * @param string $word Word key of the text.
	 * @param string $stem Word key of the phrase.
	 */
	private static function inflected( string $word, string $stem ): bool {
		$length = mb_strlen( $stem, 'UTF-8' );

		if ( $length < 2 ) {
			return false;
		}

		if ( str_starts_with( $word, $stem ) && self::suffix( mb_substr( $word, $length, null, 'UTF-8' ), $length, false ) ) {
			return true;
		}

		$last = mb_substr( $stem, -1, 1, 'UTF-8' );

		if ( $length < 4 || ! isset( self::SOFTENING[ $last ] ) ) {
			return false;
		}

		$base     = mb_substr( $stem, 0, $length - 1, 'UTF-8' );
		$softened = $base . self::SOFTENING[ $last ];

		if ( str_starts_with( $word, $softened ) && self::suffix( mb_substr( $word, $length, null, 'UTF-8' ), $length, true ) ) {
			return true;
		}

		// A nasal before the k: renk → rengi.
		return 'k' === $last && 'n' === mb_substr( $base, -1, 1, 'UTF-8' ) && str_starts_with( $word, mb_substr( $base, 0, $length - 2, 'UTF-8' ) . 'ng' ) && self::suffix( mb_substr( $word, $length, null, 'UTF-8' ), $length, true );
	}

	/**
	 * Whether the rest of a word is a plausible suffix chain.
	 *
	 * @param string $rest   What follows the stem.
	 * @param int    $length Length of the stem in characters.
	 * @param bool   $vowel  Whether the chain must start with a vowel (after a softened stem).
	 */
	private static function suffix( string $rest, int $length, bool $vowel ): bool {
		$size = mb_strlen( $rest, 'UTF-8' );

		if ( 0 === $size || $size > self::MAX_SUFFIX ) {
			return false;
		}

		$apostrophe = 1 === preg_match( '/^[\'\x{2019}\x{02BC}]/u', $rest );

		// Short stems (SEO, URL, PHP) take a suffix only behind an apostrophe.
		if ( $length < 4 && ! $apostrophe ) {
			return false;
		}

		if ( 1 !== preg_match( '/^[\'\x{2019}\x{02BC}]?\p{L}+$/u', $rest ) ) {
			return false;
		}

		return ! $vowel || 1 === preg_match( '/^[aeiıioöuü]/u', $rest );
	}
}
