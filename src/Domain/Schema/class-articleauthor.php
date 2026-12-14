<?php
/**
 * The inline author of an article, from the public display name the caller already has.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema;

use MagneroSEO\Domain\Text;

/**
 * Turns one supplied public display name into the inline author of a BlogPosting, or into nothing.
 *
 * What it is: a pure, stateless function of the one value it is given. It reads no setting, request, user, clock,
 * environment or global, performs no I/O, adds no hook, keeps nothing between calls and calls no method of what it receives:
 * the value is only looked at with type checks, so an object (a Stringable, JsonSerializable, Countable or magic-call one
 * included) is never converted, counted or iterated. It builds a fresh array every time.
 *
 * What it is not: it does not look anybody up. The name must be a public display name that the caller already knows to be
 * public (the adapter fills it from the shared Context, only for the content that is public); it never reads a login, a
 * nicename, an e-mail address, a biography or a profile address, never makes a profile or any other address up, never
 * guesses a name from anything else and never falls back to a site or organisation name. It does not split a prefix, a
 * title or a job from the name and no fuzzy parsing is done.
 *
 * The contract, in the order it is applied:
 *  - Absent: null and the empty string are "no author", silently. Nothing is reported, because nothing was supplied.
 *  - Anything that is supplied and is not a string (a number, a boolean, an array, an object) is unsafe.
 *  - The raw string must not be longer than 8,192 bytes. This is measured before any normalisation, so a long value that
 *    would normalise to something short is still refused, and no cost grows with an oversized input.
 *  - The name is then normalised once with Text::from_html(): valid UTF-8, no markup, no control characters, entities
 *    decoded, single spaces. It is kept whole and never cut; "0", Turkish and any other Unicode text are text.
 *  - A name that is empty after that (blank, only markup or only control characters) is unsafe.
 *  - A name that holds a literal "@" after that is unsafe. This is the conservative product rule that keeps an e-mail
 *    address, a handle or anything shaped like one out of the page; it is not an e-mail detector, and the "@" of a markup
 *    attribute that the normalisation removes is not in the name.
 *  - A name that a second Text::from_html() would change is unsafe. The shared GraphValidator normalises every name once
 *    more, so a name that is not stable under it (for example the double encoded "&amp;#64;") would be printed in another
 *    spelling than the one checked here, and the "@" rule could be walked around.
 *  - A normalised name longer than 8,192 bytes is unsafe (the validator's own bound), which only a changed encoding
 *    setting of the host can cause.
 *
 * Output: {"author": {"@type": "Person", "name": the accepted plain display name}, "diagnostics": []} for an accepted
 * name, {"author": null, "diagnostics": []} for an absent one and {"author": null, "diagnostics": ["unsafe_name"]} for an
 * unsafe one. The code is fixed and holds nothing of the input. The author is inline data without an "@id" and without a
 * URL: it is not a separate node and it is not a reference.
 *
 * Limits, not hidden: this is the single-author baseline of WordPress, one Person with a name. It is no claim that the name
 * is the byline of every theme, that the person has a public profile page, or that a search engine shows an author; an
 * organisation, several authors and the choice of a profile are not part of it.
 */
final class ArticleAuthor {

	/**
	 * Longest name in bytes, before and after the normalisation; the bound of the shared validator's text.
	 */
	public const MAX_NAME_BYTES = 8192;

	/**
	 * The diagnostic of a supplied name that is refused; it holds nothing of the input.
	 */
	public const UNSAFE_NAME = 'unsafe_name';

	/**
	 * The inline author of one public display name.
	 *
	 * @param mixed $name The public display name, any type; null and the empty string mean that there is none.
	 * @return array{author: array{'@type': string, name: string}|null, diagnostics: string[]} The author and no notes for an accepted name, no author and no notes for an absent one, no author and the fixed code for a name that is refused.
	 */
	public static function from_display_name( mixed $name ): array {
		if ( null === $name || '' === $name ) {
			return array(
				'author'      => null,
				'diagnostics' => array(),
			);
		}

		$plain = self::accept( $name );

		if ( null === $plain ) {
			return array(
				'author'      => null,
				'diagnostics' => array( self::UNSAFE_NAME ),
			);
		}

		return array(
			'author'      => array(
				'@type' => 'Person',
				'name'  => $plain,
			),
			'diagnostics' => array(),
		);
	}

	/**
	 * The accepted plain name, or null.
	 *
	 * @param mixed $name The supplied name, never null or the empty string.
	 */
	private static function accept( mixed $name ): ?string {
		if ( ! is_string( $name ) || strlen( $name ) > self::MAX_NAME_BYTES ) {
			return null;
		}

		$plain = Text::from_html( $name );

		if ( '' === $plain || str_contains( $plain, '@' ) || strlen( $plain ) > self::MAX_NAME_BYTES ) {
			return null;
		}

		return Text::from_html( $plain ) === $plain ? $plain : null;
	}
}
