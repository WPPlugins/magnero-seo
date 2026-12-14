<?php
/**
 * The home URL one sitemap request lives under, with the language slug it was resolved for.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

/**
 * What the address of ONE sitemap request is relative to: the absolute home URL (with its trailing slash) that the route is read under and that every URL of the answer is built from, and, only when that
 * home is the home of a language, the slug of that language. It is immutable and made once for a request; nothing here is read, kept or changed afterwards, so the route, the plans, the kept lists, the
 * alias redirect and the child addresses of one answer cannot disagree about the home. A context without a slug is the home of the site itself (the bare root, a site without a multilingual plugin).
 */
final class RequestContext {

	/**
	 * Creates the context; use root() or language().
	 *
	 * @param string      $home The absolute home URL.
	 * @param string|null $slug The slug of the language the home belongs to, null for the home of the site.
	 */
	private function __construct(
		public readonly string $home,
		public readonly ?string $slug,
	) {
	}

	/**
	 * The home of the site itself, the one WordPress gives for the root.
	 *
	 * @param string $home The absolute home URL of the site.
	 */
	public static function root( string $home ): self {
		return new self( $home, null );
	}

	/**
	 * The home of one language, already judged by RequestBase::accept().
	 *
	 * @param string $home The absolute home URL of the language.
	 * @param string $slug The slug of the language.
	 */
	public static function language( string $home, string $slug ): self {
		return new self( $home, $slug );
	}
}
