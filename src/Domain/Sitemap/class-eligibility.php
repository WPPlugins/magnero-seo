<?php
/**
 * Sitemap eligibility: the shared indexing decision of a page in, an accepted entry or one fixed reason out.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use InvalidArgumentException;
use MagneroSEO\Domain\IndexDecision;

/**
 * Decides whether one page becomes a sitemap Entry, and says why not when it does not. It is the one seam between the
 * shared indexing policy and the sitemap protocol layer, and it adds no indexing policy of its own: whether a page may be
 * indexed is what Indexing::decide() already said, and only that IndexDecision is read here (nothing is recomputed,
 * loosened or changed, and no Settings object is involved: the adapter reads the switches and passes them in).
 *
 * The call is a pure function of its arguments: no WordPress, no query, no global, no clock, no file, no network, no
 * storage and no callback. It is a seam of the sitemap, not a served sitemap: where the pages come from, which of them are
 * visible, which images belong to media the site may publish, caching and HTTP are the business of the adapters and the
 * server around it.
 *
 * Precedence, the first rule that applies wins and its fixed code is returned (an Entry reason is a string too, listed here
 * as "protocol"):
 *  1. The source id is not a positive integer: Entry::REASON_ID.
 *  2. The adapter says the source (post type, taxonomy, users) is off: REASON_SOURCE_DISABLED.
 *  3. The adapter says the page is excluded by hand: REASON_MANUAL_EXCLUDED. Neither switch is loosened by custom meta.
 *  4. The decision is noindex, whatever the reason (site private, restricted content, author barrier, the object's own
 *     value, the default of the type): REASON_NOINDEX. Nofollow alone excludes nothing.
 *  5. The decision declares no canonical address: REASON_MISSING_CANONICAL. It declares one but the page has no address of
 *     its own: REASON_MISSING_OWN_URL.
 *  6. The preferred address must be the page itself: the declared canonical has to be the same string as the own URL the
 *     shared policy sanitized, byte for byte. A custom canonical that names anything else, another host or another path
 *     of the same host, is REASON_CANONICAL_ELSEWHERE; the target is never put in the sitemap instead. The identity is
 *     exact on purpose: no trailing slash, case or fragment repair, no guessing.
 *  7. The home URL must be an absolute, credential-free http(s) URL without query or fragment (as Route::home_path()
 *     reads it), else REASON_INVALID_HOME_URL: the check fails closed. The code never carries the supplied URL.
 *  8. The canonical must be on the origin of the home URL: the same scheme, host (compared in lower case) and effective
 *     port (an absent port is 80 for http and 443 for https), else REASON_OUTSIDE_ORIGIN. An address that cannot be read as
 *     an absolute http(s) URL at all (a hand made decision can carry any text) is Entry::REASON_LOC_URL: the check fails
 *     closed here and never leaves the question to the protocol layer.
 *  9. A fragment in the canonical is REASON_FRAGMENT_URL; it is never stripped silently.
 * 10. A path segment that is "." or ".." (or one of their percent-encoded spellings %2e, %2E and mixes of them) is
 *     REASON_UNSAFE_PATH, so that a traversal cannot walk out of the site path; the URL is not normalized or repaired, and
 *     path separators are not decoded.
 * 11. The path must be inside the site path: for a home path of "/blog/" the path "/blog", "/blog/" or anything below
 *     "/blog/" (comparison is case sensitive, "/blogger/" is outside); a home at the root allows every path. A query
 *     string alone is fine (plain permalinks). Otherwise REASON_OUTSIDE_SITE_PATH.
 * 12. protocol: what is left goes to Entry::accept() with the canonical, the lastmod and the images as given, and its
 *     answer is returned unchanged: an Entry, or one of its fixed reasons (invalid UTF-8, characters XML 1.0 cannot carry,
 *     a loc of 2,048 characters or more, a lastmod that is not canonical, invalid or too many images). No date is invented,
 *     nothing is truncated.
 *
 * Images may be on another host (a CDN): only the protocol rules of Entry apply to them here. Whether an image is public
 * media of this site is not decided and not claimed by this class.
 */
final class Eligibility {

	/**
	 * The source (post type, taxonomy, users) is switched off by the adapter.
	 */
	public const REASON_SOURCE_DISABLED = 'source_disabled';

	/**
	 * The page is excluded by hand.
	 */
	public const REASON_MANUAL_EXCLUDED = 'manual_excluded';

	/**
	 * The shared indexing decision is noindex.
	 */
	public const REASON_NOINDEX = 'noindex';

	/**
	 * The indexable page declares no canonical address.
	 */
	public const REASON_MISSING_CANONICAL = 'missing_canonical';

	/**
	 * The page declares a canonical address but has none of its own to compare it with.
	 */
	public const REASON_MISSING_OWN_URL = 'missing_own_url';

	/**
	 * The page declares a canonical address that is not its own.
	 */
	public const REASON_CANONICAL_ELSEWHERE = 'canonical_elsewhere';

	/**
	 * The home URL is not a usable site address.
	 */
	public const REASON_INVALID_HOME_URL = 'invalid_home_url';

	/**
	 * The canonical is not on the origin (scheme, host, port) of the site.
	 */
	public const REASON_OUTSIDE_ORIGIN = 'outside_origin';

	/**
	 * The canonical has a fragment.
	 */
	public const REASON_FRAGMENT_URL = 'fragment_url';

	/**
	 * The canonical path has a dot segment.
	 */
	public const REASON_UNSAFE_PATH = 'unsafe_path';

	/**
	 * The canonical path is not inside the site path.
	 */
	public const REASON_OUTSIDE_SITE_PATH = 'outside_site_path';

	/**
	 * The reasons this class gives itself, in precedence order. The protocol reasons of Entry, and Entry::REASON_ID for a
	 * source id that is not positive, come on top of these and are returned unchanged.
	 */
	public const REASONS = array(
		self::REASON_SOURCE_DISABLED,
		self::REASON_MANUAL_EXCLUDED,
		self::REASON_NOINDEX,
		self::REASON_MISSING_CANONICAL,
		self::REASON_MISSING_OWN_URL,
		self::REASON_CANONICAL_ELSEWHERE,
		self::REASON_INVALID_HOME_URL,
		self::REASON_OUTSIDE_ORIGIN,
		self::REASON_FRAGMENT_URL,
		self::REASON_UNSAFE_PATH,
		self::REASON_OUTSIDE_SITE_PATH,
	);

	/**
	 * Path segments that walk up or stay put, in lower case: "." and ".." and their percent-encoded spellings.
	 */
	private const DOT_SEGMENTS = array( '.', '..', '%2e', '%2e.', '.%2e', '%2e%2e' );

	/**
	 * The accepted entry for a page, or the fixed reason it is not in the sitemap.
	 *
	 * @param int                     $id             Keyset id of the source row (post, term or user), positive.
	 * @param IndexDecision           $decision       What Indexing::decide() said about the page; read only.
	 * @param string                  $home_url       Absolute home URL of the site as it is served, for example https://example.com/blog/ (the external root of a Bedrock site, never its WordPress core path).
	 * @param bool                    $source_enabled Whether the adapter has the source of this page switched on.
	 * @param bool                    $excluded       Whether the page is excluded by hand.
	 * @param string|null             $lastmod        Canonical lastmod (see Lastmod::choose()) or null, passed on unchanged.
	 * @param array<array-key, mixed> $images         List of image locs, passed on unchanged; images may be on another host.
	 * @return Entry|string The entry, or one of the fixed reason strings (REASONS, or a reason of Entry).
	 */
	public static function accept( int $id, IndexDecision $decision, string $home_url, bool $source_enabled = true, bool $excluded = false, ?string $lastmod = null, array $images = array() ): Entry|string {
		if ( $id < 1 ) {
			return Entry::REASON_ID;
		}

		if ( ! $source_enabled ) {
			return self::REASON_SOURCE_DISABLED;
		}

		if ( $excluded ) {
			return self::REASON_MANUAL_EXCLUDED;
		}

		if ( $decision->noindex ) {
			return self::REASON_NOINDEX;
		}

		$canonical = $decision->canonical_url();

		if ( null === $canonical ) {
			return self::REASON_MISSING_CANONICAL;
		}

		if ( null === $decision->own_url ) {
			return self::REASON_MISSING_OWN_URL;
		}

		if ( $canonical !== $decision->own_url ) {
			return self::REASON_CANONICAL_ELSEWHERE;
		}

		$site = self::site( $home_url );

		if ( null === $site ) {
			return self::REASON_INVALID_HOME_URL;
		}

		$page = self::parts( $canonical );

		if ( null === $page ) {
			return Entry::REASON_LOC_URL;
		}

		if ( $page['scheme'] !== $site['scheme'] || $page['host'] !== $site['host'] || $page['port'] !== $site['port'] ) {
			return self::REASON_OUTSIDE_ORIGIN;
		}

		if ( $page['fragment'] ) {
			return self::REASON_FRAGMENT_URL;
		}

		if ( self::has_dot_segment( $page['path'] ) ) {
			return self::REASON_UNSAFE_PATH;
		}

		if ( ! self::in_scope( $page['path'], $site['path'] ) ) {
			return self::REASON_OUTSIDE_SITE_PATH;
		}

		return Entry::accept( $id, $canonical, $lastmod, $images );
	}

	/**
	 * The origin and the path of the site, or null when the home URL is not a usable site address.
	 *
	 * @param string $home_url The home URL as given.
	 * @return array{scheme: string, host: string, port: int, path: string}|null The parts; the path is the home path, "/" or "/blog/".
	 */
	private static function site( string $home_url ): ?array {
		try {
			$home_path = Route::home_path( $home_url );
		} catch ( InvalidArgumentException ) {
			return null;
		}

		$parts = self::parts( $home_url );

		if ( null === $parts ) {
			return null;
		}

		return array(
			'scheme' => $parts['scheme'],
			'host'   => $parts['host'],
			'port'   => $parts['port'],
			'path'   => $home_path,
		);
	}

	/**
	 * Reads the origin and the path of an absolute http(s) URL without any library or global function, or gives null when
	 * the text is not shaped like one (credentials, a port that is not a number, no host).
	 *
	 * @param string $url The URL.
	 * @return array{scheme: string, host: string, port: int, path: string, fragment: bool}|null The parts: scheme and host in lower case, the effective port, the path ("/" when there is none) and whether a fragment is present.
	 */
	private static function parts( string $url ): ?array {
		$matches = array();

		if ( 1 !== preg_match( '~\A(https?)://([^/?#]+)([^?#]*)(?:\?[^#]*)?(#.*)?\z~i', $url, $matches ) ) {
			return null;
		}

		$authority = $matches[2];
		$colon     = strrpos( $authority, ':' );
		$host      = $authority;
		$port_text = '';

		if ( false !== $colon ) {
			$host      = substr( $authority, 0, $colon );
			$port_text = substr( $authority, $colon + 1 );
		}

		if ( '' === $host || str_contains( $authority, '@' ) || 1 !== preg_match( '/\A[0-9]*\z/', $port_text ) ) {
			return null;
		}

		$scheme = strtolower( $matches[1] );
		$port   = 80;

		if ( '' !== $port_text ) {
			$port = (int) $port_text;
		} elseif ( 'https' === $scheme ) {
			$port = 443;
		}

		return array(
			'scheme'   => $scheme,
			'host'     => mb_strtolower( $host, 'UTF-8' ),
			'port'     => $port,
			'path'     => '' === $matches[3] ? '/' : $matches[3],
			'fragment' => isset( $matches[4] ),
		);
	}

	/**
	 * Whether a path has a segment that is a dot or two dots, spelled plainly or percent-encoded. Nothing is decoded
	 * otherwise: the other percent escapes, path separators included, stay as they are.
	 *
	 * @param string $path The path of the URL.
	 */
	private static function has_dot_segment( string $path ): bool {
		foreach ( explode( '/', $path ) as $segment ) {
			if ( in_array( strtolower( $segment ), self::DOT_SEGMENTS, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a path is inside the site path: any path for a home at the root, else the home path without its trailing
	 * slash or anything below the home path. The comparison is case sensitive.
	 *
	 * @param string $path      The path of the page, starting with a slash.
	 * @param string $home_path The home path, "/" or "/blog/".
	 */
	private static function in_scope( string $path, string $home_path ): bool {
		if ( '/' === $home_path ) {
			return true;
		}

		return rtrim( $home_path, '/' ) === $path || str_starts_with( $path, $home_path );
	}
}
