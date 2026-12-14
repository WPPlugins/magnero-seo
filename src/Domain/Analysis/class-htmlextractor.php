<?php
/**
 * Reads the text, headings, links and images of an HTML fragment.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

use DOMDocument;
use DOMElement;
use DOMNode;
use MagneroSEO\Domain\Text;

/**
 * Extracts ContentFacts from stored post HTML with PHP's DOM, as a tolerant reader and nothing else:
 *
 *  - the fragment is loaded with LIBXML_NONET and without entity substitution or DTD loading, so nothing is fetched,
 *    no external entity is read and no entity is expanded into the document; the input is also cut at MAX_BYTES, so one
 *    huge post cannot take the memory of a batch;
 *  - nothing in the fragment is executed or rendered: script, style, template, svg, iframe and similar elements are
 *    skipped, comments (block delimiters included) are ignored, and no shortcode is expanded;
 *  - the tree is walked once, to a bounded depth, collecting the text of block level elements, the headings, every
 *    a[href] and every img.
 *
 * If the DOM extension is missing the visible text is still taken (with the same plain text rules the rest of the
 * plugin uses) but no heading, link or image is found; `parsed` is then false and the rules that need them stay silent.
 */
final class HtmlExtractor {

	/**
	 * Most bytes of a fragment that are read.
	 */
	public const MAX_BYTES = 524288;

	/**
	 * Most anchors kept.
	 */
	public const MAX_LINKS = 1000;

	/**
	 * Most images kept.
	 */
	public const MAX_IMAGES = 500;

	/**
	 * Deepest element nesting that is walked.
	 */
	private const MAX_DEPTH = 120;

	/**
	 * Elements whose content is never text of the page.
	 */
	private const SKIP = array( 'script', 'style', 'noscript', 'template', 'svg', 'canvas', 'iframe', 'object', 'embed', 'head', 'title', 'select', 'option', 'datalist', 'math', 'audio', 'video' );

	/**
	 * Elements that start and end a block of text.
	 */
	private const BLOCK = array( 'p', 'div', 'li', 'ul', 'ol', 'dl', 'dt', 'dd', 'section', 'article', 'header', 'footer', 'aside', 'main', 'nav', 'figure', 'figcaption', 'blockquote', 'pre', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'form', 'fieldset', 'address', 'details', 'summary', 'hr' );

	/**
	 * Whether the DOM extension is there.
	 */
	public static function available(): bool {
		return class_exists( DOMDocument::class );
	}

	/**
	 * The facts of a fragment.
	 *
	 * @param string $html      HTML fragment (the stored body of a post).
	 * @param int    $max_bytes Most bytes that are read.
	 */
	public static function extract( string $html, int $max_bytes = self::MAX_BYTES ): ContentFacts {
		return self::read( $html, $max_bytes )['facts'];
	}

	/**
	 * The facts of a fragment and, from the same parsing, how many of the words of the body sit in list items and in table cells (ANA-03: a text made of them is not judged
	 * by the rules of running prose). The structure is null when the fragment was not parsed (the HTML reader is missing or refused it).
	 *
	 * @param string $html      HTML fragment (the stored or the rendered body of a post).
	 * @param int    $max_bytes Most bytes that are read.
	 * @return array{facts: ContentFacts, structure: array{list_words: int, table_words: int}|null}
	 */
	public static function extract_with_structure( string $html, int $max_bytes = self::MAX_BYTES ): array {
		return self::read( $html, $max_bytes );
	}

	/**
	 * Reads a fragment once and gives its facts and its structure.
	 *
	 * @param string $html      HTML fragment.
	 * @param int    $max_bytes Most bytes that are read.
	 * @return array{facts: ContentFacts, structure: array{list_words: int, table_words: int}|null}
	 */
	private static function read( string $html, int $max_bytes ): array {
		$html      = Text::utf8( $html );
		$truncated = false;

		if ( strlen( $html ) > $max_bytes ) {
			$html      = (string) mb_strcut( $html, 0, max( 1, $max_bytes ), 'UTF-8' );
			$truncated = true;
		}

		if ( '' === trim( $html ) ) {
			return array(
				'facts'     => new ContentFacts( truncated: $truncated ),
				'structure' => array(
					'list_words'  => 0,
					'table_words' => 0,
				),
			);
		}

		if ( ! self::available() ) {
			$text = Text::from_html( $html );

			return array(
				'facts'     => new ContentFacts(
					text: $text,
					paragraphs: '' === $text ? array() : array( $text ),
					truncated: $truncated,
					parsed: false
				),
				'structure' => null,
			);
		}

		$body = self::load( $html );

		if ( null === $body ) {
			return array(
				'facts'     => new ContentFacts( truncated: $truncated, parsed: false ),
				'structure' => null,
			);
		}

		$state = new ExtractState( $truncated );

		self::walk( $body, $state, 0, true );
		self::flush( $state );

		$counts = array(
			'list_words'  => 0,
			'table_words' => 0,
		);

		self::shape( $body, 0, '', $counts );

		return array(
			'facts'     => new ContentFacts(
				text: Text::squash( $state->all ),
				paragraphs: $state->paragraphs,
				headings: $state->headings,
				links: $state->links,
				images: $state->images,
				truncated: $state->truncated,
			),
			'structure' => $counts,
		);
	}

	/**
	 * Loads the fragment and returns its body element, or null when the reader refuses it.
	 *
	 * @param string $html HTML fragment, valid UTF-8.
	 */
	private static function load( string $html ): ?DOMElement {
		$previous = libxml_use_internal_errors( true );
		$document = new DOMDocument( '1.0', 'UTF-8' );

		// The XML declaration is what makes libxml read the fragment as UTF-8. Entities are not substituted and no DTD is
		// loaded: the flags below are the whole list.
		$loaded = $document->loadHTML( '<?xml encoding="UTF-8"><!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );

		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			return null;
		}

		$body = $document->getElementsByTagName( 'body' )->item( 0 );

		return $body instanceof DOMElement ? $body : null;
	}

	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- nodeType, nodeValue, nodeName and childNodes are the property names of PHP's DOM classes; they cannot be renamed.

	/**
	 * Walks the children of a node and collects what they say.
	 *
	 * @param DOMNode      $node Node whose children are read.
	 * @param ExtractState $state Collected facts, changed in place.
	 * @param int          $depth Nesting depth of $node.
	 * @param bool         $text Whether text nodes count as text of the page (false inside a heading, whose text is taken whole).
	 */
	private static function walk( DOMNode $node, ExtractState $state, int $depth, bool $text ): void {
		if ( $depth > self::MAX_DEPTH ) {
			$state->truncated = true;

			return;
		}

		foreach ( $node->childNodes as $child ) {
			if ( XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType ) {
				if ( $text ) {
					$state->buffer .= $child->nodeValue ?? '';
					$state->all    .= $child->nodeValue ?? '';
				}

				continue;
			}

			if ( ! $child instanceof DOMElement ) {
				continue;
			}

			$name = strtolower( $child->nodeName );

			if ( in_array( $name, self::SKIP, true ) ) {
				continue;
			}

			if ( 1 === preg_match( '/^h([1-6])$/', $name, $level ) ) {
				self::heading( $child, (int) $level[1], $state, $depth, $text );

				continue;
			}

			if ( 'img' === $name ) {
				self::image( $child, $state );

				continue;
			}

			if ( 'br' === $name ) {
				if ( $text ) {
					$state->buffer .= ' ';
					$state->all    .= ' ';
				}

				continue;
			}

			if ( 'a' === $name ) {
				self::link( $child, $state );
			}

			$block = in_array( $name, self::BLOCK, true );

			if ( $block ) {
				self::flush( $state );
			}

			self::walk( $child, $state, $depth + 1, $text );

			if ( $block ) {
				self::flush( $state );
			}
		}
	}

	/**
	 * Counts the words of the visible text that sit in list items and in table cells (a table cell inside a list item, or the other way round, counts as the table).
	 * The same skipped elements and the same depth bound as the walk of the facts; nothing is collected but two numbers.
	 *
	 * @param DOMNode                                  $node   Node whose children are read.
	 * @param int                                      $depth  Nesting depth of $node.
	 * @param string                                   $kind   "list", "table" or "" for the container the text is in.
	 * @param array{list_words: int, table_words: int} $counts The words counted so far, changed in place.
	 */
	private static function shape( DOMNode $node, int $depth, string $kind, array &$counts ): void {
		if ( $depth > self::MAX_DEPTH ) {
			return;
		}

		foreach ( $node->childNodes as $child ) {
			if ( XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType ) {
				if ( 'list' === $kind ) {
					$counts['list_words'] += Tokenizer::count( (string) $child->nodeValue );
				} elseif ( 'table' === $kind ) {
					$counts['table_words'] += Tokenizer::count( (string) $child->nodeValue );
				}

				continue;
			}

			if ( ! $child instanceof DOMElement ) {
				continue;
			}

			$name = strtolower( $child->nodeName );

			if ( in_array( $name, self::SKIP, true ) ) {
				continue;
			}

			$inside = $kind;

			if ( 'td' === $name || 'th' === $name || 'table' === $name ) {
				$inside = 'table';
			} elseif ( 'li' === $name && 'table' !== $kind ) {
				$inside = 'list';
			}

			self::shape( $child, $depth + 1, $inside, $counts );
		}
	}

	/**
	 * Records a heading: the text of the whole element, and the links and images inside it.
	 *
	 * @param DOMElement   $element Heading element.
	 * @param int          $level Heading level, 1 to 6.
	 * @param ExtractState $state Collected facts, changed in place.
	 * @param int          $depth Nesting depth of the parent.
	 * @param bool         $text Whether the surrounding text counts as text of the page.
	 */
	private static function heading( DOMElement $element, int $level, ExtractState $state, int $depth, bool $text ): void {
		self::flush( $state );

		$heading = self::plain_text( $element, 0 );

		if ( $text ) {
			$state->headings[] = array(
				'level' => $level,
				'text'  => $heading,
			);
			$state->all       .= ' ' . $heading . ' ';
		}

		// Links and images inside the heading still count; its text is already taken whole.
		self::walk( $element, $state, $depth + 1, false );
	}

	/**
	 * Records an anchor that has an href attribute.
	 *
	 * @param DOMElement   $element Anchor element.
	 * @param ExtractState $state Collected facts, changed in place.
	 */
	private static function link( DOMElement $element, ExtractState $state ): void {
		if ( ! $element->hasAttribute( 'href' ) ) {
			return;
		}

		if ( count( $state->links ) >= self::MAX_LINKS ) {
			$state->truncated = true;

			return;
		}

		$text      = self::plain_text( $element, 0 );
		$has_image = $element->getElementsByTagName( 'img' )->length > 0;

		if ( '' === $text && $has_image ) {
			foreach ( $element->getElementsByTagName( 'img' ) as $image ) {
				if ( $image instanceof DOMElement ) {
					$text = Text::squash( $image->getAttribute( 'alt' ) );

					if ( '' !== $text ) {
						break;
					}
				}
			}
		}

		$rel = preg_split( '/\s+/', strtolower( trim( $element->getAttribute( 'rel' ) ) ), -1, PREG_SPLIT_NO_EMPTY );

		$state->links[] = new LinkFact(
			href: trim( $element->getAttribute( 'href' ) ),
			text: $text,
			rel: false === $rel ? array() : array_values( array_unique( $rel ) ),
			target: strtolower( trim( $element->getAttribute( 'target' ) ) ),
			has_image: $has_image
		);
	}

	/**
	 * Records an img element.
	 *
	 * @param DOMElement   $element Image element.
	 * @param ExtractState $state Collected facts, changed in place.
	 */
	private static function image( DOMElement $element, ExtractState $state ): void {
		if ( count( $state->images ) >= self::MAX_IMAGES ) {
			$state->truncated = true;

			return;
		}

		$src = trim( $element->getAttribute( 'src' ) );

		if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
			foreach ( array( 'data-src', 'data-lazy-src' ) as $lazy ) {
				$candidate = trim( $element->getAttribute( $lazy ) );

				if ( '' !== $candidate ) {
					$src = $candidate;

					break;
				}
			}
		}

		$attachment = 1 === preg_match( '/(?:^|\s)wp-image-([0-9]{1,10})(?:\s|$)/', $element->getAttribute( 'class' ), $match ) ? (int) $match[1] : 0;

		$state->images[] = new ContentImage(
			src: $src,
			alt: $element->hasAttribute( 'alt' ) ? Text::squash( $element->getAttribute( 'alt' ) ) : null,
			title: $element->hasAttribute( 'title' ) ? Text::squash( $element->getAttribute( 'title' ) ) : null,
			attachment_id: $attachment
		);
	}

	/**
	 * Moves the collected inline text into a paragraph.
	 *
	 * @param ExtractState $state Collected facts, changed in place.
	 */
	private static function flush( ExtractState $state ): void {
		$text = Text::squash( $state->buffer );

		if ( '' !== $text ) {
			$state->paragraphs[] = $text;
		}

		$state->buffer = '';
		$state->all   .= ' ';
	}

	/**
	 * The text of an element without script, style and the other skipped elements, white space squashed.
	 *
	 * @param DOMNode $node  Element to read.
	 * @param int     $depth Nesting depth below the starting element.
	 */
	private static function plain_text( DOMNode $node, int $depth ): string {
		return Text::squash( self::raw_text( $node, $depth ) );
	}

	/**
	 * The text of an element as it runs, nothing trimmed, so that "foo<b> bar</b>" keeps its space.
	 *
	 * @param DOMNode $node  Element to read.
	 * @param int     $depth Nesting depth below the starting element.
	 */
	private static function raw_text( DOMNode $node, int $depth ): string {
		if ( $depth > self::MAX_DEPTH ) {
			return '';
		}

		$text = '';

		foreach ( $node->childNodes as $child ) {
			if ( XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType ) {
				$text .= $child->nodeValue ?? '';

				continue;
			}

			if ( ! $child instanceof DOMElement ) {
				continue;
			}

			$name = strtolower( $child->nodeName );

			if ( 'br' === $name ) {
				$text .= ' ';
			} elseif ( ! in_array( $name, self::SKIP, true ) ) {
				$text .= self::raw_text( $child, $depth + 1 );
			}
		}

		return $text;
	}

	// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
}
