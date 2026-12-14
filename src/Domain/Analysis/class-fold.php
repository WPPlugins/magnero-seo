<?php
/**
 * Unicode aware case folding with the Turkish rules for the letter I.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

use MagneroSEO\Domain\Text;
use Normalizer;

/**
 * Case folding for matching. Turkish has two letters I: dotted İ/i and dotless I/ı, and they make different words
 * (kır and kir). key() therefore keeps them apart: with the Turkish rule I becomes ı and İ becomes i; without it
 * both become i. ascii() is the loose form (ç→c, ğ→g, ı→i ...) for slugs and for lists of generic words; its matches
 * are heuristics and are never used as an exact key.
 *
 * Unicode normalisation (ANA-08, version 2): before anything is folded the text is put in normalisation form C when the intl extension is there, so "ü" typed as one letter
 * and as "u" plus a combining diaeresis are the same word, in a phrase, in a text and in the stored key of a focus keyphrase. The Turkish dotted İ is left to the case
 * rule below (its composed form is one code point). Without the extension nothing is normalised and normalises() says so: two spellings of one letter are then two keys, which
 * is the documented limit of such a server, not a silent equality.
 */
final class Fold {

	/**
	 * Version of the folding rules; part of every stored fingerprint, so a change regenerates stored results.
	 */
	public const VERSION = 2;

	/**
	 * Combining dot above (U+0307), left by the full case mapping of İ.
	 */
	private const COMBINING_DOT = 0x0307;

	/**
	 * Letters reduced by ascii(), after lower-casing.
	 */
	private const ASCII_MAP = array(
		'ç' => 'c',
		'ğ' => 'g',
		'ı' => 'i',
		'ö' => 'o',
		'ş' => 's',
		'ü' => 'u',
		'â' => 'a',
		'î' => 'i',
		'û' => 'u',
		'á' => 'a',
		'à' => 'a',
		'ä' => 'a',
		'å' => 'a',
		'é' => 'e',
		'è' => 'e',
		'ê' => 'e',
		'ë' => 'e',
		'í' => 'i',
		'ì' => 'i',
		'ï' => 'i',
		'ñ' => 'n',
		'ó' => 'o',
		'ò' => 'o',
		'ô' => 'o',
		'ú' => 'u',
		'ù' => 'u',
		'ß' => 'ss',
		'æ' => 'ae',
		'œ' => 'oe',
	);

	/**
	 * Whether a WordPress locale (tr_TR, tr) is Turkish.
	 *
	 * @param string $locale WordPress locale, for example tr_TR.
	 */
	public static function is_turkish( string $locale ): bool {
		return 1 === preg_match( '/^tr(?:[_-]|$)/i', trim( $locale ) );
	}

	/**
	 * Lower-case, with the Turkish pairs when asked: İ becomes i and I becomes ı. Without the flag I becomes i. Either
	 * way no combining dot above is left behind.
	 *
	 * @param string $value   Text, any bytes (invalid UTF-8 is repaired first).
	 * @param bool   $turkish Whether the Turkish rule for I applies.
	 */
	public static function lower( string $value, bool $turkish = false ): string {
		$value = self::normalise( $value );

		if ( $turkish ) {
			$value = strtr(
				$value,
				array(
					'I' => 'ı',
					'İ' => 'i',
				)
			);
		}

		$value = mb_strtolower( $value, 'UTF-8' );

		return str_replace( (string) mb_chr( self::COMBINING_DOT, 'UTF-8' ), '', $value );
	}

	/**
	 * Whether text is normalised to form C before it is folded (the intl extension is there).
	 */
	public static function normalises(): bool {
		return class_exists( Normalizer::class );
	}

	/**
	 * The text in normalisation form C when the intl extension is there, with invalid UTF-8 repaired first; the repaired text as it is otherwise.
	 *
	 * @param string $value Text, any bytes.
	 */
	public static function normalise( string $value ): string {
		$value = Text::utf8( $value );

		if ( ! self::normalises() ) {
			return $value;
		}

		$composed = Normalizer::normalize( $value, Normalizer::FORM_C );

		return is_string( $composed ) ? $composed : $value;
	}

	/**
	 * Upper-case, with the Turkish pairs when asked: i becomes İ and ı becomes I. Without the flag i becomes I.
	 *
	 * @param string $value   Text, any bytes (invalid UTF-8 is repaired first).
	 * @param bool   $turkish Whether the Turkish rule for i applies.
	 */
	public static function upper( string $value, bool $turkish = false ): string {
		$value = Text::utf8( $value );

		if ( $turkish ) {
			$value = strtr(
				$value,
				array(
					'i' => 'İ',
					'ı' => 'I',
				)
			);
		}

		return mb_strtoupper( $value, 'UTF-8' );
	}

	/**
	 * The exact matching key of a text: lower-case by the rule of the language, white space squashed.
	 *
	 * @param string $value   Text to fold.
	 * @param bool   $turkish Whether the Turkish rule for I applies.
	 */
	public static function key( string $value, bool $turkish = false ): string {
		return Text::squash( self::lower( $value, $turkish ) );
	}

	/**
	 * The loose form of a text: lower-case, then the Turkish and common Western letters reduced to ASCII (ç→c, ğ→g,
	 * ı→i, ö→o, ş→s, ü→u, é→e ...). Heuristic comparison only.
	 *
	 * @param string $value Text to fold.
	 */
	public static function ascii( string $value ): string {
		return Text::squash( strtr( self::lower( $value, true ), self::ASCII_MAP ) );
	}
}
