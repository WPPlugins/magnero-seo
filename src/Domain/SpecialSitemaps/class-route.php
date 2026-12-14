<?php
/**
 * Pure parsing and building of the addresses of the special files.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use InvalidArgumentException;

/**
 * The address vocabulary of the news sitemap, the video sitemap and the podcast feed, in both directions, as a pure function of text.
 *
 * Paths, relative to the home path of the site:
 *   magnero-news-sitemap.xml            the first news file; magnero-news-sitemap-2.xml and up are the next ones (at most 1,000 articles each)
 *   magnero-news-sitemap-index.xml      the index of the news files
 *   magnero-video-sitemap.xml           the first video file; magnero-video-sitemap-2.xml and up are the next ones
 *   magnero-video-sitemap-index.xml     the index of the video files
 *   magnero-podcast.xml                 the podcast feed
 * and, for a site without pretty permalinks, the flat query form on the home path: the query variable of Names::QUERY_VAR with one of the words
 * news, news-index, video, video-index or podcast, and "paged" for a file after the first.
 *
 * A page is a canonical positive decimal (no sign, no leading zero) of at most the number of files the family may have. Anything else (path traversal,
 * CR/LF, an encoded character, a page that is zero, one, signed, padded or too large, an unknown word, an array where a value belongs, a flat variable
 * together with a path form) is not an address: parse() gives null and never repairs it. Whether a family is on, whether a page exists and what answer
 * a missing one gets are decisions of the server; this class sends no header and redirects nothing.
 *
 * Addresses are built from an explicit absolute home URL (Site::base()), with its scheme, host, port and path as they are. The site address of the core
 * installation, the Host header and file paths are never used.
 */
final class Route {

	public const ROLE_FILE  = 'file';
	public const ROLE_INDEX = 'index';

	/**
	 * The path form of the news and video files and indexes: the family, then nothing (the first file), a page from 2 or the word "index".
	 */
	private const FILE_PATTERN = '/\Amagnero-(news|video)-sitemap(?:-(index|[2-9]|[1-9][0-9]{1,4}))?\.xml\z/';

	/**
	 * The path of the feed.
	 */
	private const FEED_PATH = 'magnero-podcast.xml';

	/**
	 * A page of the flat form: a positive decimal of 1 to 5 digits without a leading zero.
	 */
	private const PAGE_PATTERN = '/\A[1-9][0-9]{0,4}\z/';

	/**
	 * Creates the route; use file(), index() or parse().
	 *
	 * @param string $family One of the Config::FAMILY_ words.
	 * @param string $role   ROLE_FILE or ROLE_INDEX.
	 * @param int    $page   The page of a file, from 1; 1 for an index and for the feed.
	 */
	private function __construct(
		public readonly string $family,
		public readonly string $role,
		public readonly int $page,
	) {
	}

	/**
	 * One file of a family.
	 *
	 * @param string $family One of the Config::FAMILY_ words.
	 * @param int    $page   The page, from 1.
	 * @throws InvalidArgumentException When the family is not known or the page is not a page of it.
	 */
	public static function file( string $family, int $page = 1 ): self {
		if ( ! in_array( $family, Config::FAMILIES, true ) || $page < 1 || $page > self::max_page( $family ) ) {
			$error = new InvalidArgumentException( 'A special file is a known family and a page of it.' );

			throw $error;
		}

		return new self( $family, self::ROLE_FILE, $page );
	}

	/**
	 * The index of the files of a family (the news and the video files have one).
	 *
	 * @param string $family Config::FAMILY_NEWS or Config::FAMILY_VIDEO.
	 * @throws InvalidArgumentException When the family has no index.
	 */
	public static function index( string $family ): self {
		if ( Config::FAMILY_NEWS !== $family && Config::FAMILY_VIDEO !== $family ) {
			$error = new InvalidArgumentException( 'Only the news and the video files have an index.' );

			throw $error;
		}

		return new self( $family, self::ROLE_INDEX, 1 );
	}

	/**
	 * The most files a family may have.
	 *
	 * @param string $family One of the Config::FAMILY_ words.
	 */
	public static function max_page( string $family ): int {
		return match ( $family ) {
			Config::FAMILY_NEWS => Limits::NEWS_MAX_FILES,
			Config::FAMILY_VIDEO => Limits::VIDEO_MAX_FILES,
			default => 1,
		};
	}

	/**
	 * Reads a request as the address of a special file, or gives null.
	 *
	 * @param string               $path      The request path without the query string, as sent (not decoded).
	 * @param array<string, mixed> $query     The query variables of the request (only Names::QUERY_VAR and "paged" are looked at).
	 * @param string               $home_path The path of the home URL, "/" for a site at the root (see Site::base() and the generic Route::home_path()).
	 * @return self|null The route, null when the request is not the address of a special file.
	 */
	public static function parse( string $path, array $query, string $home_path = '/' ): ?self {
		$relative = self::relative( $path, $home_path );

		if ( null === $relative ) {
			return null;
		}

		if ( '' === $relative ) {
			return self::from_flat( $query );
		}

		if ( array_key_exists( Names::QUERY_VAR, $query ) ) {
			return null;
		}

		return self::from_file( $relative );
	}

	/**
	 * The path form relative to the home path, without a leading slash.
	 */
	public function relative_path(): string {
		if ( Config::FAMILY_PODCAST === $this->family ) {
			return self::FEED_PATH;
		}

		$name = 'magnero-' . $this->family . '-sitemap';

		if ( self::ROLE_INDEX === $this->role ) {
			return $name . '-index.xml';
		}

		return $name . ( $this->page > 1 ? '-' . $this->page : '' ) . '.xml';
	}

	/**
	 * The word of the flat form.
	 */
	public function word(): string {
		return $this->family . ( self::ROLE_INDEX === $this->role ? '-index' : '' );
	}

	/**
	 * The absolute address of the route under a home URL.
	 *
	 * @param string $home_url Absolute home URL, with its port and path as they are.
	 * @param bool   $pretty   True for the path form, false for the flat query form.
	 * @throws InvalidArgumentException When the home URL is not an absolute http(s) URL without credentials.
	 */
	public function url( string $home_url, bool $pretty = true ): string {
		$base = Site::base( $home_url );

		if ( $pretty ) {
			return $base . $this->relative_path();
		}

		$url = $base . '?' . Names::QUERY_VAR . '=' . $this->word();

		return self::ROLE_FILE === $this->role && $this->page > 1 ? $url . '&paged=' . $this->page : $url;
	}

	/**
	 * The path after the home path, '' for the home path itself, null for a path that is not under it.
	 *
	 * @param string $path      The request path.
	 * @param string $home_path The home path, "/" or "/blog/".
	 */
	private static function relative( string $path, string $home_path ): ?string {
		if ( ! str_starts_with( $path, '/' ) ) {
			return null;
		}

		if ( rtrim( $home_path, '/' ) === $path ) {
			return '';
		}

		if ( ! str_starts_with( $path, $home_path ) ) {
			return null;
		}

		return substr( $path, strlen( $home_path ) );
	}

	/**
	 * The route of a path form file name.
	 *
	 * @param string $name The file name relative to the home path.
	 */
	private static function from_file( string $name ): ?self {
		if ( self::FEED_PATH === $name ) {
			return new self( Config::FAMILY_PODCAST, self::ROLE_FILE, 1 );
		}

		$parts = array();

		if ( 1 !== preg_match( self::FILE_PATTERN, $name, $parts ) ) {
			return null;
		}

		$family = $parts[1];
		$tail   = $parts[2] ?? '';

		if ( 'index' === $tail ) {
			return new self( $family, self::ROLE_INDEX, 1 );
		}

		$page = '' === $tail ? 1 : (int) $tail;

		return $page > self::max_page( $family ) ? null : new self( $family, self::ROLE_FILE, $page );
	}

	/**
	 * The route of the flat form.
	 *
	 * @param array<string, mixed> $query The query variables.
	 */
	private static function from_flat( array $query ): ?self {
		$word = $query[ Names::QUERY_VAR ] ?? null;

		if ( ! is_string( $word ) ) {
			return null;
		}

		$page = 1;

		if ( array_key_exists( 'paged', $query ) ) {
			$paged = $query['paged'];

			if ( ! is_string( $paged ) || 1 !== preg_match( self::PAGE_PATTERN, $paged ) ) {
				return null;
			}

			$page = (int) $paged;
		}

		if ( Config::FAMILY_PODCAST === $word ) {
			return 1 === $page ? new self( Config::FAMILY_PODCAST, self::ROLE_FILE, 1 ) : null;
		}

		foreach ( array( Config::FAMILY_NEWS, Config::FAMILY_VIDEO ) as $family ) {
			if ( $family === $word ) {
				return $page > self::max_page( $family ) ? null : new self( $family, self::ROLE_FILE, $page );
			}

			if ( $family . '-index' === $word ) {
				return 1 === $page && ! array_key_exists( 'paged', $query ) ? new self( $family, self::ROLE_INDEX, 1 ) : null;
			}
		}

		return null;
	}
}
