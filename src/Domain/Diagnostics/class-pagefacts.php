<?php
/**
 * What was parsed out of the HTML a page really served.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

/**
 * The few facts of one served HTML document that the live checks compare with the decision of the product: how many title elements and what the first ones say, how many
 * canonical links and where they point, what every robots meta tag says, what the structured data of the page looks like (counts and the addresses its page nodes name, never
 * the JSON), and the insecure http:// references found in the source that was parsed. Every list is short and every text is cleaned (Status::clean()): a page is data to
 * look at, never instructions, and nothing of its body is kept beyond these facts.
 *
 * The facts say what the PARSED SOURCE contains. They say nothing about what a browser executed, what a script added later or what a search engine selected: a page whose
 * tags are written by JavaScript has none of them here, which is why the caller reads "head_closed" and "truncated" before it takes an absence for a fact.
 */
final class PageFacts {

	/**
	 * Creates the facts.
	 *
	 * @param bool                 $head_closed     Whether the end of the head (or the start of the body) was seen: only then is "no canonical" a statement about the head.
	 * @param bool                 $truncated       Whether the document was cut at its bound or ended inside a tag, so that what follows the cut is unknown.
	 * @param int                  $title_count     Title elements of the head.
	 * @param string[]             $titles          The text of the first title elements.
	 * @param int                  $canonical_count Canonical links of the head.
	 * @param string[]             $canonicals      The addresses of the first canonical links as written.
	 * @param int                  $robots_count    Robots meta tags of the head.
	 * @param string[]             $robots          The contents of the first robots meta tags.
	 * @param array<string, mixed> $jsonld          The structured data: JSON-LD blocks, how many were valid JSON, how many were not, nodes in all, whether a bound was passed, the addresses the page nodes name and the types found.
	 * @param array<string, mixed> $insecure        The insecure references of an https page: how many and the first few.
	 *
	 * @phpstan-param array{blocks: int, valid: int, invalid: int, nodes: int, over: bool, urls: string[], types: string[]} $jsonld
	 * @phpstan-param array{count: int, samples: string[]} $insecure
	 */
	public function __construct(
		public readonly bool $head_closed,
		public readonly bool $truncated,
		public readonly int $title_count,
		public readonly array $titles,
		public readonly int $canonical_count,
		public readonly array $canonicals,
		public readonly int $robots_count,
		public readonly array $robots,
		public readonly array $jsonld,
		public readonly array $insecure,
	) {
	}

	/**
	 * Facts of a document with nothing found (used by a caller that parsed an empty document).
	 */
	public static function none(): self {
		return new self(
			false,
			false,
			0,
			array(),
			0,
			array(),
			0,
			array(),
			array(
				'blocks'  => 0,
				'valid'   => 0,
				'invalid' => 0,
				'nodes'   => 0,
				'over'    => false,
				'urls'    => array(),
				'types'   => array(),
			),
			array(
				'count'   => 0,
				'samples' => array(),
			)
		);
	}
}
