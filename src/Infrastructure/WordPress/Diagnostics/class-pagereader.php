<?php
/**
 * Reads the HTML a page really served into the facts of PageFacts, with the HTML API of WordPress.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use MagneroSEO\Domain\Diagnostics\Limits;
use MagneroSEO\Domain\Diagnostics\PageFacts;
use MagneroSEO\Domain\Diagnostics\Status;
use WP_HTML_Tag_Processor;

/**
 * A bounded, read-only pass over one HTML document with WP_HTML_Tag_Processor: it runs no script, expands nothing, loads nothing (no DTD, no entity, no resource) and builds no
 * tree. Characters references are decoded by the processor only for the text it hands over. What it collects:
 *
 *  - in the head (until its end tag or the first body tag; an SVG title is not a title of the document): the title elements (count and the text of the first), the robots meta
 *    tags (count and content) and the canonical links (count and address as written);
 *  - anywhere: the JSON-LD blocks (script elements of type application/ld+json): each is decoded with the depth bound of the product, the aggregate bytes are bounded
 *    (Limits::JSONLD_BYTES), the nodes are counted (Limits::JSONLD_NODES), and only the addresses of the page nodes (a node whose type ends in "Page") and the types are kept. A
 *    bound that is passed is reported as "over" and nothing more is read, never as valid or invalid;
 *  - on an https page: the insecure http:// references of the subresources of the PARSED source (images, scripts, frames, media sources, embeds, objects, and the stylesheet,
 *    icon and preload links). A link to another page is not mixed content and is never counted.
 *
 * The facts describe the source that was served, not the page a browser built from it: tags that a script writes later are not here, which is why the caller reads
 * "head_closed" and "truncated" before it takes an absence for a fact. The document is cut at its bound by the fetcher; a document that ends inside a tag is "truncated" too.
 */
final class PageReader {

	/**
	 * The most items of each list that are kept.
	 */
	private const TITLES    = 3;
	private const CANONICAL = 3;
	private const ROBOTS    = 5;
	private const URLS      = 10;
	private const TYPES     = 20;
	private const SAMPLES   = 5;

	/**
	 * The link relations whose address is a subresource of the page.
	 */
	private const SUBRESOURCE_RELS = array( 'stylesheet', 'icon', 'shortcut', 'preload', 'modulepreload', 'apple-touch-icon' );

	/**
	 * The elements that load a subresource, and the attribute that holds its address.
	 */
	private const SUBRESOURCE_TAGS = array(
		'IMG'    => 'src',
		'SCRIPT' => 'src',
		'IFRAME' => 'src',
		'AUDIO'  => 'src',
		'VIDEO'  => 'src',
		'SOURCE' => 'src',
		'EMBED'  => 'src',
		'OBJECT' => 'data',
	);

	/**
	 * Reads a document.
	 *
	 * @param string $html      The decoded body.
	 * @param bool   $truncated Whether the fetcher cut the body at its bound.
	 * @param bool   $https     Whether the page was served over https (only then the insecure references are looked for).
	 */
	public static function read( string $html, bool $truncated, bool $https ): PageFacts {
		$processor = new WP_HTML_Tag_Processor( $html );
		$in_head   = true;
		$closed    = false;
		$svg       = 0;
		$titles    = array();
		$title_n   = 0;
		$canonical = array();
		$canon_n   = 0;
		$robots    = array();
		$robots_n  = 0;
		$mixed_n   = 0;
		$mixed     = array();
		$json      = array(
			'blocks'  => 0,
			'valid'   => 0,
			'invalid' => 0,
			'nodes'   => 0,
			'over'    => false,
			'urls'    => array(),
			'types'   => array(),
		);

		$json_used = 0;

		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $processor->get_tag();

			if ( null === $tag ) {
				continue;
			}

			if ( $processor->is_tag_closer() ) {
				if ( 'HEAD' === $tag ) {
					$in_head = false;
					$closed  = true;
				} elseif ( 'SVG' === $tag && $svg > 0 ) {
					--$svg;
				}

				continue;
			}

			if ( 'BODY' === $tag ) {
				$in_head = false;
				$closed  = true;

				continue;
			}

			if ( 'SVG' === $tag ) {
				++$svg;

				continue;
			}

			if ( $in_head && 'TITLE' === $tag && 0 === $svg ) {
				++$title_n;

				if ( count( $titles ) < self::TITLES ) {
					$titles[] = Status::clean( $processor->get_modifiable_text(), 300 );
				}

				continue;
			}

			if ( $in_head && 'META' === $tag ) {
				$name = $processor->get_attribute( 'name' );

				if ( is_string( $name ) && 'robots' === strtolower( trim( $name ) ) ) {
					++$robots_n;
					$content = $processor->get_attribute( 'content' );

					if ( count( $robots ) < self::ROBOTS ) {
						$robots[] = is_string( $content ) ? Status::clean( $content, 200 ) : '';
					}
				}

				continue;
			}

			if ( 'LINK' === $tag ) {
				$rel  = $processor->get_attribute( 'rel' );
				$href = $processor->get_attribute( 'href' );
				$rels = is_string( $rel ) ? preg_split( '/\s+/', strtolower( trim( $rel ) ), -1, PREG_SPLIT_NO_EMPTY ) : false;
				$rels = is_array( $rels ) ? $rels : array();

				if ( $in_head && in_array( 'canonical', $rels, true ) ) {
					++$canon_n;

					if ( count( $canonical ) < self::CANONICAL ) {
						$canonical[] = is_string( $href ) ? self::value( $href ) : '';
					}
				}

				if ( $https && is_string( $href ) && array() !== array_intersect( $rels, self::SUBRESOURCE_RELS ) ) {
					self::insecure( $href, $mixed_n, $mixed );
				}

				continue;
			}

			if ( 'SCRIPT' === $tag ) {
				$type = $processor->get_attribute( 'type' );

				if ( is_string( $type ) && 'application/ld+json' === strtolower( trim( $type ) ) ) {
					self::json_ld( $processor->get_modifiable_text(), $json, $json_used );
				}
			}

			if ( $https && isset( self::SUBRESOURCE_TAGS[ $tag ] ) ) {
				$address = $processor->get_attribute( self::SUBRESOURCE_TAGS[ $tag ] );

				if ( is_string( $address ) ) {
					self::insecure( $address, $mixed_n, $mixed );
				}
			}
		}

		return new PageFacts(
			$closed,
			$truncated || $processor->paused_at_incomplete_token(),
			$title_n,
			$titles,
			$canon_n,
			$canonical,
			$robots_n,
			$robots,
			$json,
			array(
				'count'   => $mixed_n,
				'samples' => $mixed,
			)
		);
	}

	/**
	 * Counts an insecure reference.
	 *
	 * @param string   $address The attribute value.
	 * @param int      $count   The references counted so far (updated).
	 * @param string[] $samples The first few references (updated).
	 */
	private static function insecure( string $address, int &$count, array &$samples ): void {
		if ( 1 !== preg_match( '#\A\s*http://#i', $address ) ) {
			return;
		}

		++$count;

		if ( count( $samples ) < self::SAMPLES ) {
			$samples[] = self::value( trim( $address ) );
		}
	}

	/**
	 * An address as written, cleaned and cut.
	 *
	 * @param string $value The attribute value.
	 */
	private static function value( string $value ): string {
		return Status::clean( trim( $value ), 512 );
	}

	/**
	 * Reads one JSON-LD block into the counters.
	 *
	 * @param string               $text The text of the script element.
	 * @param array<string, mixed> $json The counters (updated).
	 * @param int                  $used The bytes of JSON-LD read so far (updated).
	 */
	private static function json_ld( string $text, array &$json, int &$used ): void {
		if ( $json['over'] ) {
			return;
		}

		++$json['blocks'];

		$used += strlen( $text );

		if ( $used > Limits::JSONLD_BYTES ) {
			$json['over'] = true;

			return;
		}

		$data = json_decode( trim( $text ), true, Limits::JSONLD_DEPTH );

		if ( null === $data ) {
			if ( JSON_ERROR_DEPTH === json_last_error() ) {
				$json['over'] = true;

				return;
			}

			++$json['invalid'];

			return;
		}

		if ( ! is_array( $data ) ) {
			++$json['invalid'];

			return;
		}

		++$json['valid'];

		self::walk( $data, $json );
	}

	/**
	 * Walks a decoded JSON-LD value: counts its nodes (arrays that are not lists), keeps the types and the addresses of the page nodes. The walk stops at the node bound.
	 *
	 * @param array<array-key, mixed> $value The decoded value.
	 * @param array<string, mixed>    $json  The counters (updated).
	 */
	private static function walk( array $value, array &$json ): void {
		if ( $json['over'] ) {
			return;
		}

		if ( ! array_is_list( $value ) ) {
			++$json['nodes'];

			if ( $json['nodes'] > Limits::JSONLD_NODES ) {
				$json['over'] = true;

				return;
			}

			self::note( $value, $json );
		}

		foreach ( $value as $item ) {
			if ( is_array( $item ) ) {
				self::walk( $item, $json );
			}
		}
	}

	/**
	 * Keeps the types of a node and, for a page node, its address.
	 *
	 * @param array<array-key, mixed> $node The node.
	 * @param array<string, mixed>    $json The counters (updated).
	 */
	private static function note( array $node, array &$json ): void {
		$types = $node['@type'] ?? null;
		$types = is_string( $types ) ? array( $types ) : ( is_array( $types ) ? $types : array() );
		$page  = false;

		foreach ( $types as $type ) {
			if ( ! is_string( $type ) ) {
				continue;
			}

			$type = Status::clean( $type, 64 );

			if ( '' !== $type && count( $json['types'] ) < self::TYPES && ! in_array( $type, $json['types'], true ) ) {
				$json['types'][] = $type;
			}

			if ( str_ends_with( $type, 'Page' ) ) {
				$page = true;
			}
		}

		$url = $node['url'] ?? null;

		if ( $page && is_string( $url ) && count( $json['urls'] ) < self::URLS ) {
			$json['urls'][] = self::value( $url );
		}
	}
}
