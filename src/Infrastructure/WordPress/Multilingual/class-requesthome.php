<?php
/**
 * The home URL a sitemap request lives under, from Polylang's documented functions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use MagneroSEO\Domain\Multilingual\Language;
use MagneroSEO\Domain\Multilingual\State;
use MagneroSEO\Domain\Sitemap\RequestBase;
use MagneroSEO\Domain\Sitemap\RequestContext;
use Throwable;

/**
 * Answers ONE question for the XML sitemap output: which home URL is the address of this request relative to. WordPress' own home_url() is not language aware for a callback at template_redirect that
 * Polylang does not know (its filter is only applied for callers on its white list), so a language-prefixed sitemap address, which Polylang's own rewrite rules route here, would be read against the
 * home of the site, would parse to nothing and would be answered by core with a 404. The home of a language is therefore asked of Polylang through its documented functions, and judged before it is used.
 *
 * It is independent of the preferences of the multilingual layer and of its language service: with the layer switched OFF the content, the scope and the kept lists never ask a provider, but the
 * ADDRESS space of a site with a ready Polylang is Polylang's, so this class still asks. That is a disclosed, bounded exception, counted on its own door: in the order
 *
 *  1. a target that is not a sitemap address (RequestBase::shape(), pure) asks nothing, so an ordinary page that only mentions the word never makes a provider call;
 *  2. only a READY Polylang is asked (the detector's probes, no API call): WPML, no plugin, a conflict and a Polylang that is not ready give the home of the site and ask nothing (no WPML call is invented);
 *  3. at most TWO documented reads: pll_current_language( 'slug' ), then pll_home_url( slug ) with that slug (the plugin is not asked for the current language a second time inside the home);
 *  4. the answer is judged by RequestBase::accept() (same origin, base path of the site, then exactly the slug or "language/" and the slug, nothing else), and the request path must lie under that home;
 *     otherwise the home of the site is used, which is what the product did before this class existed. The bare root address therefore keeps its old home, and a plugin that answers something
 *     that cannot be trusted (a foreign host, another path, a thrown error) is never followed and never redirected to.
 *
 * Nothing is kept between calls: every call is a new resolution and returns an immutable RequestContext. The class asks nothing at construction, so composing it reads nothing. Only the directory forms
 * of Polylang that are routed under the home of the site are supported here; a domain or subdomain site, and a site with index permalinks, get the home of the site (the old behaviour).
 */
final class RequestHome {

	/**
	 * Creates the resolver.
	 *
	 * @param Functions $door     The counted door to the documented functions (its own, apart from the one of the language service).
	 * @param Detector  $detector The detector over the same door (probes only).
	 */
	public function __construct(
		private readonly Functions $door,
		private readonly Detector $detector,
	) {
	}

	/**
	 * The home a request is relative to: the home of its language when Polylang gives a home that may be used and the request lies under it, the home of the site otherwise.
	 *
	 * @param string               $root_home The absolute home URL of the site (WordPress' home_url( '/' )).
	 * @param string               $path      The raw request path, without the query string.
	 * @param array<string, mixed> $query     The query variables of the raw query string.
	 */
	public function resolve( string $root_home, string $path, array $query ): RequestContext {
		$root = RequestContext::root( $root_home );

		if ( ! RequestBase::shape( $path, $query ) || State::POLYLANG !== $this->detector->detect() ) {
			return $root;
		}

		try {
			$slug = $this->door->call( 'pll_current_language', array( 'slug' ) );

			if ( ! Language::is_slug( $slug ) ) {
				return $root;
			}

			$home = RequestBase::accept( $root_home, $this->door->call( 'pll_home_url', array( $slug ) ), $slug );
		} catch ( Throwable ) {
			return $root;
		}

		if ( null === $home ) {
			return $root;
		}

		$lies_under = self::lies_under( $path, $home );

		return $lies_under ? RequestContext::language( $home, $slug ) : $root;
	}

	/**
	 * Whether the request path is the path of the home, or lies under it. The home URL was accepted, so it has a path of its own with a leading and a trailing slash.
	 *
	 * @param string $path The raw request path.
	 * @param string $home The accepted home URL of the language.
	 */
	private static function lies_under( string $path, string $home ): bool {
		$matches = array();

		preg_match( '#\Ahttps?://[^/]+(/.*)\z#i', $home, $matches );

		$prefix = $matches[1] ?? '/';

		return str_starts_with( $path, $prefix ) || rtrim( $prefix, '/' ) === $path;
	}
}
