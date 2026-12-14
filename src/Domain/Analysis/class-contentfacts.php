<?php
/**
 * What a piece of HTML says: its text, headings, links and images.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * The facts of one HTML fragment, extracted once and read by every rule. All values are plain text or small value
 * objects; no node, no markup and no raw HTML is kept.
 *
 * `paragraphs` holds the text of every block level element that is not a heading (paragraph, list item, quote, table
 * cell ...) in document order; `text` is the whole visible text with the headings in it. `truncated` says that the
 * fragment was longer than the extractor reads, or had more links or images than it keeps, so the numbers are a lower
 * bound.
 */
final class ContentFacts {

	/**
	 * Creates the facts.
	 *
	 * @param string                                      $text       The visible text, white space squashed.
	 * @param array<int, string>                          $paragraphs The text of each non-heading block.
	 * @param array<int, array{level: int, text: string}> $headings   The headings, in order.
	 * @param array<int, LinkFact>                        $links      The anchors with an href, in order.
	 * @param array<int, ContentImage>                    $images     The img elements, in order.
	 * @param bool                                        $truncated  Whether anything was left out for size.
	 * @param bool                                        $parsed     Whether the fragment was parsed (false when the HTML reader is not available).
	 */
	public function __construct(
		public readonly string $text = '',
		public readonly array $paragraphs = array(),
		public readonly array $headings = array(),
		public readonly array $links = array(),
		public readonly array $images = array(),
		public readonly bool $truncated = false,
		public readonly bool $parsed = true,
	) {
	}

	/**
	 * An empty document.
	 */
	public static function blank(): self {
		return new self();
	}

	/**
	 * How many words the visible text has.
	 */
	public function word_count(): int {
		return Tokenizer::count( $this->text );
	}
}
