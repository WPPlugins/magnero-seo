<?php
/**
 * What the product itself decided about one page, the thing a served page is compared with.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

/**
 * The typed expectation of one public object, read from the shared resolver and the shared indexing and sitemap policy (never from the page that was served): its address (the
 * permalink the product advertises), the document title and the canonical address the resolver decided (null when the page is noindex, as Resolution::canonical_url() is), the
 * index and follow decisions, whether the product's structured data is expected on the page, whether the product's own sitemap is expected to hold the page (null when the
 * product does not serve a sitemap, so there is no expectation) and whether the site address uses https. A value that the product does not know is an empty text or null, and
 * the comparison then says "unavailable", never "pass".
 */
final class Expected {

	/**
	 * Creates the expectation.
	 *
	 * @param string      $url       The address the product advertises for the page (the address that is requested).
	 * @param string      $title     The document title the resolver decided, empty when unknown.
	 * @param string|null $canonical The canonical address the resolver decided, null when the page is not to carry one.
	 * @param bool        $noindex   Whether the page must not be indexed.
	 * @param bool        $nofollow  Whether the links of the page must not be followed.
	 * @param bool        $schema    Whether the structured data of the product is expected on the page.
	 * @param bool|null   $sitemap   Whether the sitemap the product serves is expected to name the page, null when the product serves none.
	 * @param bool        $https     Whether the address of the site uses https.
	 */
	public function __construct(
		public readonly string $url,
		public readonly string $title,
		public readonly ?string $canonical,
		public readonly bool $noindex,
		public readonly bool $nofollow,
		public readonly bool $schema,
		public readonly ?bool $sitemap,
		public readonly bool $https,
	) {
	}
}
