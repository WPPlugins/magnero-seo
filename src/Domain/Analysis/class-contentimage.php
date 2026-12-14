<?php
/**
 * One image of a document, as written.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * One img element of a document: where it points, and the text alternatives it carries. An absent alt attribute (null)
 * and an empty one ("") are different facts: the first is an accessibility error, the second says the image is
 * decorative.
 */
final class ContentImage {

	/**
	 * Creates the fact.
	 *
	 * @param string      $src           The image address (src, or data-src when src is empty or inline), trimmed.
	 * @param string|null $alt           The alt attribute, null when absent, squashed.
	 * @param string|null $title         The title attribute, null when absent, squashed.
	 * @param int         $attachment_id The attachment id from the wp-image-N class, 0 when there is none.
	 */
	public function __construct(
		public readonly string $src,
		public readonly ?string $alt,
		public readonly ?string $title,
		public readonly int $attachment_id = 0,
	) {
	}
}
