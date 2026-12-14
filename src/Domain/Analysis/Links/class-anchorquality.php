<?php
/**
 * Judges the text of a link.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

use MagneroSEO\Domain\Analysis\Tokenizer;
use MagneroSEO\Domain\Text;

/**
 * LNK-04: the words of an anchor tell a reader and a search engine what the target is about. This names the anchors that
 * tell nothing:
 *
 *  - empty: no text and no image alt text at all, or no word in it (punctuation or an emoji only);
 *  - generic: "click here", "devamı", "buraya tıklayın" and the like (Turkish and English lists, compared in loose ASCII
 *    form, so case and diacritics do not matter);
 *  - url: the address itself used as the text;
 *  - long: more than 100 characters, which is a sentence, not an anchor.
 *
 * The judgement is a heuristic on the text only: a generic anchor can be right (a "Read more" button of a theme) and a
 * descriptive one can still be wrong. The lists are short on purpose.
 */
final class AnchorQuality {

	public const EMPTY_TEXT = 'empty';
	public const GENERIC    = 'generic';
	public const URL        = 'url';
	public const LONG       = 'long';

	/**
	 * Longest anchor that is still an anchor, in characters.
	 */
	public const MAX_LENGTH = 100;

	/**
	 * Generic anchors, as written; they are compared in their loose ASCII form, without surrounding punctuation.
	 */
	private const GENERIC_PHRASES = array(
		'tıklayın',
		'tıklayınız',
		'tıkla',
		'buraya tıklayın',
		'buraya tıklayınız',
		'buraya tıkla',
		'buraya',
		'burada',
		'buradan',
		'buradan tıklayın',
		'devamı',
		'devamını oku',
		'devamını okuyun',
		'devamı için',
		'devamı için tıklayın',
		'daha fazla',
		'daha fazlası',
		'daha fazla bilgi',
		'daha fazla bilgi al',
		'detaylar',
		'detay',
		'detaylı bilgi',
		'incele',
		'inceleyin',
		'bağlantı',
		'link',
		'bu bağlantı',
		'bu link',
		'okumak için tıklayın',
		'tıklayarak',
		'click here',
		'click',
		'here',
		'read more',
		'learn more',
		'more',
		'more info',
		'this link',
		'this page',
		'continue reading',
		'see more',
		'details',
		'visit',
		'go',
		'link here',
	);

	/**
	 * The problem with an anchor text, or null when the text is fine.
	 *
	 * @param string $text The anchor text (the alt text of an image anchor already substituted when the anchor has no text).
	 */
	public static function judge( string $text ): ?string {
		$text = Text::squash( $text );

		// No word at all (nothing, punctuation, an emoji) tells nothing either.
		if ( 0 === Tokenizer::count( $text ) ) {
			return self::EMPTY_TEXT;
		}

		if ( 1 === preg_match( '#^(?:https?://|www\.)\S+$#iu', $text ) ) {
			return self::URL;
		}

		if ( Text::length( $text ) > self::MAX_LENGTH ) {
			return self::LONG;
		}

		return in_array( self::key( $text ), self::generic_keys(), true ) ? self::GENERIC : null;
	}

	/**
	 * The generic anchors as matching keys.
	 *
	 * @return list<string>
	 */
	private static function generic_keys(): array {
		static $keys = null;

		if ( null === $keys ) {
			$keys = array_map( array( self::class, 'key' ), self::GENERIC_PHRASES );
		}

		return $keys;
	}

	/**
	 * The loose key an anchor text is compared and counted by: its words in ASCII form (a heuristic, never an exact key).
	 *
	 * @param string $text Anchor text.
	 */
	public static function key( string $text ): string {
		return implode( ' ', Tokenizer::loose( $text ) );
	}
}
