<?php
/**
 * The addresses that may be written into a link, and how they are written.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

use MagneroSEO\Domain\Url;

/**
 * An address typed by a person (a replacement target outside the site, an old address to look for) is accepted only when it is an absolute
 * http or https address without credentials, spaces, controls, quotes or angle brackets (the rules of the shared Url::sanitize()), of at
 * most URL_BYTES, and written as it is: no HTML entity inside it (a person who pastes "a?x=1&amp;y=2" is asked for "a?x=1&y=2", because
 * decoding or keeping it silently would make one of the two spellings wrong). Nothing here asks the address of anything; no request is
 * made, ever.
 *
 * An address is written into a double-quoted attribute with attribute(), which encodes every character that has a meaning in HTML exactly
 * once, so the stored attribute decodes back to the very address that was checked.
 */
final class UrlCheck {

	/**
	 * A character reference: named, decimal or hexadecimal.
	 */
	private const ENTITY = '/&(?:#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6}|[A-Za-z][A-Za-z0-9]{1,31});/';

	/**
	 * The address as it may be written, or null when it is not an acceptable replacement target.
	 *
	 * @param mixed $value The address as typed.
	 */
	public static function external( mixed $value ): ?string {
		$url = Url::sanitize( $value );

		if ( null === $url || strlen( $url ) > Capacity::URL_BYTES || self::has_entity( $url ) ) {
			return null;
		}

		return $url;
	}

	/**
	 * Whether a text holds something that reads as an HTML character reference.
	 *
	 * @param string $value Any text.
	 */
	public static function has_entity( string $value ): bool {
		return 1 === preg_match( self::ENTITY, $value );
	}

	/**
	 * An address (or any text) encoded for a double-quoted attribute value: &, <, >, " and ' become their references, once.
	 *
	 * @param string $url The decoded address.
	 */
	public static function attribute( string $url ): string {
		return htmlspecialchars( $url, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8', true );
	}
}
