<?php
/**
 * The xml-stylesheet instruction that lets a browser show a sitemap as a page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use MagneroSEO\Domain\Url;

/**
 * Builds the processing instruction that points a sitemap document at a local XSLT stylesheet, and judges whether the
 * stylesheet may be named at all. Pure: no WordPress function, no clock, no state.
 *
 * The instruction is only a hint for a browser; a crawler reads the entries and ignores it, so the document keeps its
 * meaning without it. It is written between the XML declaration and the root element, in that order and nowhere else:
 *
 *     <?xml version="1.0" encoding="UTF-8"?>
 *     <?xml-stylesheet type="text/xsl" href="https://example.test/…/sitemap-en.xsl"?>
 *     <urlset …>
 *
 * A browser applies a stylesheet only from the origin of the document, so an address on another scheme, host or port is
 * not named (same_origin()): the document stays plain XML, which is always valid. An address that is not an absolute
 * credential-free http(s) URL without whitespace, quotes or angle brackets (Url::sanitize()) is not named either, so
 * nothing of it can end the instruction or its attribute.
 */
final class Stylesheet {

	/**
	 * The XML declaration every sitemap document starts with, the line feed included.
	 */
	public const DECLARATION = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";

	/**
	 * The instruction for a stylesheet address, its line feed included, or null when the address may not be named.
	 *
	 * @param string $href The absolute address of the stylesheet.
	 */
	public static function instruction( string $href ): ?string {
		$url = Url::sanitize( $href );

		if ( null === $url || $url !== $href || ! XmlWriter::is_xml_text( $url ) ) {
			return null;
		}

		return '<?xml-stylesheet type="text/xsl" href="' . str_replace( '&', '&amp;', $url ) . '"?>' . "\n";
	}

	/**
	 * Whether two absolute addresses have the same origin: the same scheme, the same host (case does not matter) and the same port (the default port of the scheme when none is written).
	 *
	 * @param string $href     The address of the stylesheet.
	 * @param string $home_url The address of the site the sitemap is served under.
	 */
	public static function same_origin( string $href, string $home_url ): bool {
		$left  = self::origin( $href );
		$right = self::origin( $home_url );

		return null !== $left && $left === $right;
	}

	/**
	 * The origin of an absolute http(s) address as text, null for anything else.
	 *
	 * @param string $url The address.
	 */
	private static function origin( string $url ): ?string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Domain stays WordPress-free; only the scheme, host and port of an absolute http(s) address are read.
		$parts = parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || '' === $parts['host'] ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );

		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return null;
		}

		$port = $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 );

		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}
}
