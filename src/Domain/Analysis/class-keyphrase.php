<?php
/**
 * A focus keyphrase, validated and folded for matching.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

use MagneroSEO\Domain\Text;

/**
 * One focus keyphrase: at most 8 words and 100 characters of plain text, kept as written. Matching keys are made on demand
 * by the rule of the language (keys()), because the Turkish ı and i are different letters. Validation never repairs:
 * markup, control characters, invalid UTF-8, no word, too many words or characters are refused with a code.
 */
final class Keyphrase {

	/**
	 * Most words of a phrase.
	 */
	public const MAX_WORDS = 8;

	/**
	 * Most characters of a phrase.
	 */
	public const MAX_CHARS = 100;

	public const ERROR_TYPE     = 'invalid_type';
	public const ERROR_ENCODING = 'invalid_utf8';
	public const ERROR_MARKUP   = 'contains_markup';
	public const ERROR_CONTROL  = 'contains_control';
	public const ERROR_EMPTY    = 'no_words';
	public const ERROR_LONG     = 'too_long';
	public const ERROR_WORDS    = 'too_many_words';

	/**
	 * Creates a phrase; parse() is the way in.
	 *
	 * @param string             $text  The phrase as written, white space squashed.
	 * @param array<int, string> $words The words as written.
	 */
	private function __construct( public readonly string $text, public readonly array $words ) {
	}

	/**
	 * The error code of a refused input, or null when the input is a usable phrase.
	 *
	 * @param mixed $input Candidate phrase, any type.
	 */
	public static function error( mixed $input ): ?string {
		if ( ! is_string( $input ) ) {
			return self::ERROR_TYPE;
		}

		if ( ! mb_check_encoding( $input, 'UTF-8' ) ) {
			return self::ERROR_ENCODING;
		}

		if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $input ) ) {
			return self::ERROR_CONTROL;
		}

		// Markup is refused, not stripped: what the editor typed must be what is stored.
		if ( 1 === preg_match( '/[<>]/', $input ) ) {
			return self::ERROR_MARKUP;
		}

		$text = Text::squash( $input );

		if ( Text::length( $text ) > self::MAX_CHARS ) {
			return self::ERROR_LONG;
		}

		$count = Tokenizer::count( $text );

		if ( 0 === $count ) {
			return self::ERROR_EMPTY;
		}

		return $count > self::MAX_WORDS ? self::ERROR_WORDS : null;
	}

	/**
	 * The phrase of an input, or null when error() refuses it.
	 *
	 * @param mixed $input Candidate phrase, any type.
	 */
	public static function parse( mixed $input ): ?self {
		if ( null !== self::error( $input ) || ! is_string( $input ) ) {
			return null;
		}

		$text = Text::squash( $input );

		return new self( $text, Tokenizer::words( $text ) );
	}

	/**
	 * The words as exact matching keys (see Fold::key()).
	 *
	 * @param bool $turkish Whether the Turkish rule for I applies.
	 * @return list<string>
	 */
	public function keys( bool $turkish ): array {
		return array_map( static fn ( string $word ): string => Fold::key( $word, $turkish ), $this->words );
	}

	/**
	 * The matching key of the whole phrase: its word keys joined by one space.
	 *
	 * @param bool $turkish Whether the Turkish rule for I applies.
	 */
	public function key( bool $turkish ): string {
		return implode( ' ', $this->keys( $turkish ) );
	}

	/**
	 * How many words the phrase has.
	 */
	public function size(): int {
		return count( $this->words );
	}
}
