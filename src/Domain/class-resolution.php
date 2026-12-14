<?php
/**
 * Resolved SEO values of one request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * The single answer for one request. Head output, social tags (and later schema and sitemap) read this
 * object; none of them recomputes a canonical URL or robots decision of its own.
 */
final class Resolution {

	/**
	 * Creates the resolution.
	 *
	 * @param string                $title       Document title.
	 * @param string                $description Meta description, empty when there is none.
	 * @param string|null           $url         The URL this page declares for itself (custom canonical or own URL). It is kept for noindex pages too; see canonical_url().
	 * @param bool                  $noindex     Whether the page must not be indexed.
	 * @param bool                  $nofollow    Whether links on the page must not be followed.
	 * @param array<string, string> $og          Open Graph values keyed by property without "og:"; empty values are absent.
	 * @param array<string, string> $twitter     Twitter values keyed by name without "twitter:"; empty values are absent.
	 * @param string[]              $diagnostics Machine readable notes about input that was ignored.
	 * @param array<string, mixed>  $meta        The stored per object document that counted for this page (see IndexDecision::$meta): empty for restricted content, for a page without an object and when nothing is stored. It is what the outputs that add to the head from the object's own choices (the advanced robots directives) read, so none of them reads the object's row a second time or reads the row of content that is not public.
	 *
	 * @phpstan-param array<string, string|bool> $meta
	 */
	public function __construct(
		public readonly string $title,
		public readonly string $description,
		public readonly ?string $url,
		public readonly bool $noindex,
		public readonly bool $nofollow,
		public readonly array $og,
		public readonly array $twitter,
		public readonly array $diagnostics = array(),
		public readonly array $meta = array(),
	) {
	}

	/**
	 * The URL for <link rel="canonical">: absent for noindex pages. A stored custom canonical is not
	 * deleted by this; it is only not written where the page is not indexable.
	 */
	public function canonical_url(): ?string {
		return $this->noindex ? null : $this->url;
	}
}
