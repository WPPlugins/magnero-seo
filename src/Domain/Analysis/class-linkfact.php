<?php
/**
 * One anchor of a document, as written.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * One link of a document exactly as the markup has it: the raw address, the words of the anchor, and the attributes
 * that matter for SEO. Nothing is resolved or judged here (see Links\LinkClassifier).
 */
final class LinkFact {

	/**
	 * Creates the fact.
	 *
	 * @param string             $href      The href attribute, trimmed, not resolved.
	 * @param string             $text      Anchor text: the text of the anchor, or the alt text of its image when it has no text.
	 * @param array<int, string> $rel       The rel tokens, lower-case.
	 * @param string             $target    The target attribute, lower-case, empty when absent.
	 * @param bool               $has_image Whether the anchor holds an image.
	 */
	public function __construct(
		public readonly string $href,
		public readonly string $text,
		public readonly array $rel = array(),
		public readonly string $target = '',
		public readonly bool $has_image = false,
	) {
	}

	/**
	 * Whether the rel attribute has a token.
	 *
	 * @param string $token Lower-case token, for example nofollow.
	 */
	public function has_rel( string $token ): bool {
		return in_array( $token, $this->rel, true );
	}
}
