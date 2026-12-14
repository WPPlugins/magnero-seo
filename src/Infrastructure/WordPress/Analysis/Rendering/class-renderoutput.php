<?php
/**
 * The text a content source made, with where it came from.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Rendering;

use MagneroSEO\Domain\Analysis\Policy\RenderProvenance;

/**
 * The HTML that the analysis reads (rendered blocks and shortcodes, a builder's output, or the saved text with its shortcodes removed) and its provenance. The HTML is
 * handed to the bounded extractor and kept nowhere: neither this value nor the result of an analysis stores it.
 */
final class RenderOutput {

	/**
	 * Creates the output.
	 *
	 * @param string           $html       The HTML.
	 * @param RenderProvenance $provenance Who made it, how completely and why not completely.
	 */
	public function __construct( public readonly string $html, public readonly RenderProvenance $provenance ) {
	}
}
