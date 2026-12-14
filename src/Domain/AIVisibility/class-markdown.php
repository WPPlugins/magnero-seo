<?php
/**
 * Markdown escaping for the llms.txt guide.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AIVisibility;

use MagneroSEO\Domain\Text;

/**
 * The only two ways a value of the site enters the text of the guide: as PLAIN TEXT that is escaped so that no character of it can open, close or change a Markdown construct (a link, a list, a heading, emphasis, code, a
 * table, raw HTML), and as an ADDRESS that is checked and written so that it cannot end the link it sits in. Nothing is trusted: titles and descriptions are edited by many people, and the guide is read by machines.
 */
final class Markdown {

	/**
	 * The characters that are escaped with a backslash in plain text.
	 */
	private const SPECIAL = '/([\\\\`*_{}\[\]()<>#+!|~])/u';

	/**
	 * A plain text as one line of Markdown text: valid UTF-8, markup and entities removed, white space (line breaks included) squeezed to single spaces, cut at the bound (the cut is marked with an ellipsis) and every
	 * character that has a meaning in Markdown escaped. An empty text stays empty.
	 *
	 * @param string $text The text, as WordPress gives it (it may hold markup or entities).
	 * @param int    $max  The most characters, the ellipsis included.
	 */
	public static function text( string $text, int $max ): string {
		$plain = Text::from_html( $text );

		if ( '' === $plain ) {
			return '';
		}

		return (string) preg_replace( self::SPECIAL, '\\\\$1', Text::truncate( $plain, $max ) );
	}

	/**
	 * An address as it is written inside the parentheses of a Markdown link: an absolute http or https address of at most 2,000 bytes with no white space, no control character and none of the characters that would end or
	 * change the link (angle brackets, quotes, back quotes, backslash), the parentheses and the square brackets written as percent signs. Null for anything else.
	 *
	 * @param string $url The address.
	 */
	public static function url( string $url ): ?string {
		if ( strlen( $url ) > 2000 || 1 !== preg_match( '#^https?://[^\s\x00-\x1f\x7f<>"\'`\\\\]+$#Du', $url ) ) {
			return null;
		}

		return str_replace( array( '(', ')', '[', ']' ), array( '%28', '%29', '%5B', '%5D' ), $url );
	}
}
