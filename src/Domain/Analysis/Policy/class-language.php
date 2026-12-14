<?php
/**
 * The languages the readability rules are written for.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Policy;

/**
 * ANA-03. The readability rules (sentence and paragraph length, transition words, variety) are rules of thumb written for two languages, Turkish and English, each with
 * its own list of transition words. For every other language the product has no rule set, and it says so ("unsupported_language") instead of scoring the text with the
 * rules of a language it is not written in: no readability finding counts towards the score, and the score of the rest of the checks is not changed by it.
 *
 * The language is read from the WordPress locale of the content (tr_TR, tr, en_GB, en_US ...). It is never guessed from the text, and never taken from the locale of
 * the person who asks (see ContentLocale), so the same content gets the same answer on a save, in the background, in the command line and in a tool.
 */
final class Language {

	public const TURKISH = 'tr';
	public const ENGLISH = 'en';

	/**
	 * The answer for a locale that no rule set exists for.
	 */
	public const NONE = '';

	/**
	 * The language of a WordPress locale: "tr" or "en", or NONE for anything else (also for an empty or malformed locale).
	 *
	 * @param string $locale A WordPress locale, for example tr_TR.
	 */
	public static function of( string $locale ): string {
		$locale = trim( $locale );

		if ( 1 === preg_match( '/^tr(?:[_-]|$)/i', $locale ) ) {
			return self::TURKISH;
		}

		return 1 === preg_match( '/^en(?:[_-]|$)/i', $locale ) ? self::ENGLISH : self::NONE;
	}

	/**
	 * Whether the readability rules exist for a language.
	 *
	 * @param string $language A language of this class.
	 */
	public static function has_rules( string $language ): bool {
		return self::TURKISH === $language || self::ENGLISH === $language;
	}
}
