<?php
/**
 * What the HTML reader has collected so far.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * The mutable state of one HtmlExtractor run: the text of the block being read, the whole text, and the paragraphs, headings,
 * links and images found so far. It never leaves the extractor.
 */
final class ExtractState {

	/**
	 * The text of the block being read.
	 *
	 * @var string
	 */
	public string $buffer = '';

	/**
	 * The whole visible text.
	 *
	 * @var string
	 */
	public string $all = '';

	/**
	 * The text of each finished non-heading block.
	 *
	 * @var string[]
	 */
	public array $paragraphs = array();

	/**
	 * The headings, in order.
	 *
	 * @var array<int, array{level: int, text: string}>
	 */
	public array $headings = array();

	/**
	 * The anchors, in order.
	 *
	 * @var LinkFact[]
	 */
	public array $links = array();

	/**
	 * The images, in order.
	 *
	 * @var ContentImage[]
	 */
	public array $images = array();

	/**
	 * Creates the state.
	 *
	 * @param bool $truncated Whether anything was left out for size.
	 */
	public function __construct( public bool $truncated = false ) {
	}
}
