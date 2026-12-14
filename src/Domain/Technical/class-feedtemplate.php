<?php
/**
 * The text that may be put before and after the content of a post in a feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Technical;

use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

/**
 * A short plain text with six placeholders, rendered into the small piece of HTML that is added before or after the content of an entry of a feed:
 *
 *  - {title}: the title of the post, {site_title}: the title of the site, {author}: the PUBLIC display name of the author (never an e-mail address or any other field of the
 *    user): plain text, escaped;
 *  - {permalink}: the address of the post, {site_url}: the address of the site, {author_url}: the address of the page of the author, which has a value only when that page is
 *    one that the site offers to search engines (the shared author policy): each is written as a link to exactly that address, by this class and nowhere else, and only
 *    when it is an absolute http or https address without credentials (Url::sanitize()); anything else leaves the placeholder empty.
 *
 * The template is plain text: it takes no markup at all (a "<" or a ">" refuses it), and everything of it that is not a placeholder is escaped as text. A placeholder whose
 * value is not available (an author who is not eligible has no address) is empty, never a literal brace or a made-up value. The text of a placeholder is never scanned for
 * placeholders again. The template, and the text of a placeholder, are bounded (see Limits). Pure.
 */
final class FeedTemplate {

	/**
	 * The placeholders.
	 */
	public const TOKENS = array( 'title', 'permalink', 'site_title', 'site_url', 'author', 'author_url' );

	/**
	 * The placeholders that are written as a link to an address.
	 */
	public const LINKS = array( 'permalink', 'site_url', 'author_url' );

	/**
	 * What the feed answers about robots: nothing of its own (what the site already says), or the header that asks not to index it.
	 */
	public const ROBOTS_INHERIT = 'inherit';

	public const ROBOTS_NOINDEX = 'noindex';

	public const ROBOTS = array( self::ROBOTS_INHERIT, self::ROBOTS_NOINDEX );

	/**
	 * Why a template is refused, as a fixed word, or null when it is acceptable. The empty template is acceptable (it adds nothing).
	 *
	 * @param string $template The template.
	 */
	public static function issue( string $template ): ?string {
		if ( '' === $template ) {
			return null;
		}

		if ( ! mb_check_encoding( $template, 'UTF-8' ) ) {
			return 'invalid_utf8';
		}

		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $template ) ) {
			return 'control_characters';
		}

		if ( str_contains( $template, '<' ) || str_contains( $template, '>' ) ) {
			return 'markup_not_allowed';
		}

		if ( Text::length( $template ) > Limits::FEED_TEMPLATE_CHARS ) {
			return 'too_long';
		}

		return array() === Placeholders::unknown( $template, self::TOKENS ) ? null : 'unknown_token';
	}

	/**
	 * The HTML of a template for one entry. Everything is escaped here; the result holds only text and the links this class writes.
	 *
	 * @param string                $template The template (accepted by issue()).
	 * @param array<string, string> $values   The value of each placeholder: plain text for the text ones, an address for the link ones (an empty text when there is none).
	 */
	public static function render( string $template, array $values ): string {
		if ( '' === $template ) {
			return '';
		}

		$parts = array();

		foreach ( self::TOKENS as $name ) {
			$value = Text::plain( (string) ( $values[ $name ] ?? '' ) );

			if ( in_array( $name, self::LINKS, true ) ) {
				$url            = Url::sanitize( $value );
				$parts[ $name ] = null === $url ? '' : '<a href="' . self::escape( $url ) . '">' . self::escape( $url ) . '</a>';

				continue;
			}

			if ( Text::length( $value ) > Limits::FEED_VALUE_CHARS ) {
				$value = rtrim( mb_substr( $value, 0, Limits::FEED_VALUE_CHARS, 'UTF-8' ) );
			}

			$parts[ $name ] = self::escape( $value );
		}

		// The braces and the names of the placeholders are not changed by escaping, so the template is escaped first and the placeholders are filled after.
		return Placeholders::fill( self::escape( $template ), $parts );
	}

	/**
	 * Text for HTML.
	 *
	 * @param string $text Plain text.
	 */
	private static function escape( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
