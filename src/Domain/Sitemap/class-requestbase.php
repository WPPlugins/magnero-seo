<?php
/**
 * Pure rules for the home URL a sitemap request lives under.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use MagneroSEO\Domain\Multilingual\Language;
use MagneroSEO\Domain\Url;

/**
 * Two questions, both pure functions of text.
 *
 * The first, shape(): is this request target a sitemap address under SOME base at all? It is the cheap question asked before anything is asked of a multilingual plugin, and it is answered with the one vocabulary of
 * Route::parse() (the last path segment as a file name under the root, or a path that ends with a slash read as the flat query form), so no second copy of its patterns exists.
 *
 * The second, accept(): is the home URL that a multilingual plugin names for the language of the request one that may be used? Only when it is a clean absolute URL (Url::sanitize()) of the SAME scheme, host and
 * port as the home URL of the site, without query or fragment, and its path is exactly the base path of the site followed by the slug of the language, or by "language" and the slug (the two
 * directory forms of Polylang), and nothing else. Whatever else a plugin answers (another host, another scheme, a port, a path with one more or one less segment, an encoded or dotted segment, the home of
 * another language, the root home itself) is null, never repaired, so a foreign or arbitrary address is never built into a sitemap or a redirect and the caller keeps the home URL of the site.
 */
final class RequestBase {

	/**
	 * Whether a request target is a sitemap address under some base: a file of the vocabulary as its last segment, or the flat query form on a path that ends with a slash. The query variables are the ones
	 * of the raw query string (Route::parse() refuses a token that is not valid, and the flat variables beside a file).
	 *
	 * @param string               $path  The raw request path, without the query string.
	 * @param array<string, mixed> $query The query variables of the request.
	 */
	public static function shape( string $path, array $query ): bool {
		if ( ! str_starts_with( $path, '/' ) ) {
			return false;
		}

		if ( str_ends_with( $path, '/' ) ) {
			return null !== Route::parse( '/', $query, '/' );
		}

		$mark = strrpos( $path, '/' );

		return false !== $mark && null !== Route::parse( '/' . substr( $path, $mark + 1 ), $query, '/' );
	}

	/**
	 * The home URL of a language as given by a plugin, when it may be used; null otherwise.
	 *
	 * @param string $root_home The absolute home URL of the site.
	 * @param mixed  $candidate The answer of the plugin, any type.
	 * @param mixed  $slug      The slug of the language of the request as the plugin gave it, any type (it is judged here, never trusted).
	 * @return string|null The candidate exactly as given, null when it is not acceptable.
	 */
	public static function accept( string $root_home, mixed $candidate, mixed $slug ): ?string {
		if ( ! Language::is_slug( $slug ) || ! is_string( $candidate ) || Url::sanitize( $candidate ) !== $candidate || str_contains( $candidate, '?' ) || str_contains( $candidate, '#' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Domain stays WordPress-free; both are absolute http(s) URLs that Url::sanitize() accepted (the root home is checked below).
		$home = parse_url( $candidate );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Domain stays WordPress-free; the root home is an absolute http(s) URL, anything else is refused below.
		$root = parse_url( rtrim( $root_home, '/' ) . '/' );

		if ( ! is_array( $home ) || ! is_array( $root ) || ! isset( $home['scheme'], $home['host'], $root['scheme'], $root['host'] ) ) {
			return null;
		}

		if ( strtolower( $home['scheme'] ) !== strtolower( $root['scheme'] ) || strtolower( $home['host'] ) !== strtolower( $root['host'] ) || ( $home['port'] ?? null ) !== ( $root['port'] ?? null ) ) {
			return null;
		}

		$trimmed = trim( $root['path'] ?? '', '/' );
		$base    = '' === $trimmed ? '/' : '/' . $trimmed . '/';
		$path    = $home['path'] ?? '';

		return $path === $base . $slug . '/' || $path === $base . 'language/' . $slug . '/' ? $candidate : null;
	}
}
