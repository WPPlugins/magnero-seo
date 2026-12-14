<?php
/**
 * Reads a sitemap file that was really served into the few facts the diagnosis keeps.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use LibXMLError;
use XMLReader;

/**
 * A sitemap index or a urlset reduced to what the diagnostics need: its kind, how many addresses it names, for an index the addresses of its child files (at most
 * Limits::SITEMAP_CHILDREN, each at most Limits::URL_BYTES bytes), for a urlset the digests of its addresses (Membership::digest_of(), at most Limits::MEMBERSHIP_PER_FILE; more
 * is reported as "over", never cut silently), and how many addresses were not usable. The parse is bounded and cannot expand anything:
 *
 *  - a document with a DOCTYPE or an ENTITY declaration is refused whole (nothing is parsed), so no entity is ever expanded and nothing is loaded from anywhere; the parser is
 *    given no network access and no option that substitutes entities or loads a DTD;
 *  - the body is at most Limits::SITEMAP_BYTES bytes (a larger one is refused before it is parsed) and a file of more than 50,000 addresses (the protocol maximum) is refused;
 *  - the root must be "sitemapindex" or "urlset" of the sitemap namespace, and only the "loc" of each "sitemap" or "url" entry (two levels below the root) is read: the image,
 *    video, news and alternate-language children of an entry are never read for the diagnosis;
 *  - every failure is a fixed word: xml_unavailable (the XML reader of PHP is missing), body_too_large, xml_doctype_refused, invalid_xml, not_sitemap, too_many_entries.
 *
 * The facts say what the PARSED FILE contains. They do not say that a search engine fetched, accepted or indexed anything. No network, no clock.
 */
final class SitemapReader {

	public const INDEX  = 'index';
	public const URLSET = 'urlset';

	private const NAMESPACE_URI = 'http://www.sitemaps.org/schemas/sitemap/0.9';
	private const MAX_ENTRIES   = 50000;

	/**
	 * Reads one sitemap document.
	 *
	 * @param string $body The decompressed body, at most Limits::SITEMAP_BYTES bytes.
	 * @return array{ok: bool, kind: string, reason: string, count: int, children: string[], digests: string, over: bool, invalid: int}
	 */
	public static function read( string $body ): array {
		if ( strlen( $body ) > Limits::SITEMAP_BYTES ) {
			return self::failed( 'body_too_large' );
		}

		if ( ! class_exists( XMLReader::class ) ) {
			return self::failed( 'xml_unavailable' );
		}

		if ( 1 === preg_match( '/<!(?:DOCTYPE|ENTITY)/i', $body ) ) {
			return self::failed( 'xml_doctype_refused' );
		}

		$previous = libxml_use_internal_errors( true );
		$reader   = XMLReader::XML( $body, null, LIBXML_NONET | LIBXML_COMPACT );

		if ( ! $reader instanceof XMLReader ) {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );

			return self::failed( 'invalid_xml' );
		}

		$kind     = '';
		$count    = 0;
		$invalid  = 0;
		$over     = false;
		$children = array();
		$digests  = '';
		$reason   = '';

		while ( $reader->read() ) {
			$node = self::property( $reader, 'nodeType' );

			if ( XMLReader::ELEMENT !== $node ) {
				continue;
			}

			if ( 0 === $reader->depth ) {
				$kind = self::kind_of( $reader );

				if ( '' === $kind ) {
					$reason = 'not_sitemap';

					break;
				}

				continue;
			}

			$name      = self::property( $reader, 'localName' );
			$namespace = self::property( $reader, 'namespaceURI' );

			if ( 2 !== $reader->depth || 'loc' !== $name || self::NAMESPACE_URI !== $namespace ) {
				continue;
			}

			$loc = trim( $reader->readString() );

			++$count;

			if ( $count > self::MAX_ENTRIES ) {
				$reason = 'too_many_entries';

				break;
			}

			if ( '' === $loc || strlen( $loc ) > Limits::URL_BYTES || 1 === preg_match( '/[\x00-\x20\x7F<>"]/', $loc ) ) {
				++$invalid;

				continue;
			}

			if ( self::INDEX === $kind ) {
				if ( count( $children ) < Limits::SITEMAP_CHILDREN ) {
					$children[] = $loc;
				} else {
					$over = true;
				}

				continue;
			}

			if ( $count - $invalid <= Limits::MEMBERSHIP_PER_FILE ) {
				$digests .= Membership::digest_of( $loc );
			} else {
				$over = true;
			}
		}

		// Only errors count: a warning of the parser does not make a well formed document invalid.
		$errors = array_filter( libxml_get_errors(), static fn ( LibXMLError $error ): bool => $error->level >= LIBXML_ERR_ERROR );

		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$reader->close();

		if ( '' !== $reason ) {
			return self::failed( $reason );
		}

		if ( '' === $kind || array() !== $errors ) {
			return self::failed( '' === $kind && array() === $errors ? 'not_sitemap' : 'invalid_xml' );
		}

		return array(
			'ok'       => true,
			'kind'     => $kind,
			'reason'   => '',
			'count'    => $count,
			'children' => $children,
			'digests'  => $over && self::URLSET === $kind ? '' : $digests,
			'over'     => $over,
			'invalid'  => $invalid,
		);
	}

	/**
	 * The kind of document from its root element, an empty text when the root is not a sitemap root of the sitemap namespace.
	 *
	 * @param XMLReader $reader The reader, positioned on the root element.
	 */
	private static function kind_of( XMLReader $reader ): string {
		$namespace = self::property( $reader, 'namespaceURI' );
		$name      = self::property( $reader, 'localName' );

		if ( self::NAMESPACE_URI !== $namespace ) {
			return '';
		}

		return match ( $name ) {
			'sitemapindex' => self::INDEX,
			'urlset' => self::URLSET,
			default => '',
		};
	}

	/**
	 * A property of the reader that PHP spells in camel case (nodeType, localName, namespaceURI) and that cannot be renamed. It is read by its name as text, so that this class does not write a name that is not in snake case.
	 *
	 * @param XMLReader $reader The reader.
	 * @param string    $name   The property: "nodeType", "localName" or "namespaceURI".
	 */
	private static function property( XMLReader $reader, string $name ): mixed {
		return $reader->$name;
	}

	/**
	 * The answer of a document that cannot be used.
	 *
	 * @param string $reason The fixed word.
	 * @return array{ok: bool, kind: string, reason: string, count: int, children: string[], digests: string, over: bool, invalid: int}
	 */
	private static function failed( string $reason ): array {
		return array(
			'ok'       => false,
			'kind'     => '',
			'reason'   => $reason,
			'count'    => 0,
			'children' => array(),
			'digests'  => '',
			'over'     => false,
			'invalid'  => 0,
		);
	}
}
