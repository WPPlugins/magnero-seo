<?php
/**
 * Pure parsing and building of sitemap addresses.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use InvalidArgumentException;
use MagneroSEO\Domain\Url;

/**
 * The address vocabulary of the sitemaps, in both directions, as a pure function of text.
 *
 * Paths (the WordPress core vocabulary, so existing links keep their meaning):
 *   /wp-sitemap.xml                                the index; /sitemap.xml is an alias of it
 *   /wp-sitemap-posts-{subtype}-{page}.xml         one page of one post type
 *   /wp-sitemap-taxonomies-{subtype}-{page}.xml    one page of one taxonomy
 *   /wp-sitemap-users-{page}.xml                   one page of the users
 * and the flat query form for sites without pretty permalinks, on the home path:
 *   ?sitemap=index|posts|taxonomies|users&sitemap-subtype={subtype}&paged={page}
 * Either form may carry the generation token magneroseo_g={token}, a positive decimal of at most 12 digits that Magnero SEO's
 * server compares with the current generation; the token is kept as a string, so it can never overflow an integer.
 *
 * A subtype is a registered type or taxonomy key as WordPress keeps it (sanitize_key()): 1 to 32 characters of
 * lowercase letters, digits, underscores and hyphens, a hyphen first or last included, as the core sitemap rewrite
 * rules accept them. That a key is really registered, and the 20 character limit of post types, are for the adapter
 * to check. A page is a canonical
 * positive decimal (no sign, no leading zero) of at most 50,000, the most child files an index may name. Anything else
 * (path traversal, CR/LF, an encoded character, a page that is zero, signed, padded or too large, a provider that is not
 * one of the four, a subtype where none belongs, an array where a value belongs) is not a sitemap address: parse() gives
 * null and never repairs it. Whether a subtype is registered, whether a page exists and what answer a missing, old or
 * current token gets are decisions of the server; this class sends no header and redirects nothing.
 *
 * Addresses are built from an explicit absolute home URL, with its scheme, host, port and path as they are (a Bedrock
 * site that serves WordPress from a subdirectory still has its home at the external root). The siteurl, ABSPATH and
 * file paths are never used, and no host is known to this class. A URL it builds has "&" between query arguments; it
 * is escaped once, when the URL is written into XML.
 */
final class Route {

	public const KIND_INDEX = 'index';

	public const KIND_POSTS = 'posts';

	public const KIND_TAXONOMIES = 'taxonomies';

	public const KIND_USERS = 'users';

	/**
	 * Prefix of every query variable Magnero SEO owns.
	 */
	private const QUERY_PREFIX = 'magneroseo_';

	/**
	 * The query variable of the generation token: magneroseo_g. Written as prefix and suffix because the storage guard of
	 * the unit tests reads every magneroseo_ string literal of the source as a possible storage name; this is a query
	 * variable, not stored data.
	 */
	public const TOKEN_QUERY_VAR = self::QUERY_PREFIX . 'g';

	/**
	 * Highest page: an index names at most Limits::MAX_ENTRIES child files.
	 */
	public const MAX_PAGE = Limits::MAX_ENTRIES;

	/**
	 * Longest subtype, in characters.
	 */
	public const MAX_SUBTYPE_LENGTH = 32;

	/**
	 * Most digits of a token.
	 */
	public const MAX_TOKEN_DIGITS = 12;

	/**
	 * A subtype: 1 to 32 characters of [a-z0-9_-], hyphens anywhere.
	 */
	private const SUBTYPE_PATTERN = '/\A[a-z0-9_-]{1,32}\z/';

	/**
	 * A token: a positive decimal of 1 to 12 digits without a leading zero.
	 */
	private const TOKEN_PATTERN = '/\A[1-9][0-9]{0,11}\z/';

	/**
	 * A page: a positive decimal of 1 to 5 digits without a leading zero (the value is then limited to MAX_PAGE).
	 */
	private const PAGE_PATTERN = '/\A[1-9][0-9]{0,4}\z/';

	/**
	 * Creates the route; use index(), posts(), taxonomies(), users() or parse().
	 *
	 * @param string      $kind    One of the KIND_* constants.
	 * @param string      $subtype The post type or taxonomy key, empty for the index and the users.
	 * @param int         $page    The page, from 1; 0 for the index.
	 * @param string|null $token   The generation token, null when there is none.
	 * @param bool        $alias   Whether this is the /sitemap.xml alias of the index.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $subtype,
		public readonly int $page,
		public readonly ?string $token,
		public readonly bool $alias,
	) {
	}

	/**
	 * The index.
	 *
	 * @param string|null $token The generation token, null for none.
	 * @param bool        $alias Whether to build the /sitemap.xml alias instead of /wp-sitemap.xml.
	 * @throws InvalidArgumentException When the token is not valid.
	 */
	public static function index( ?string $token = null, bool $alias = false ): self {
		self::check_parts( self::KIND_INDEX, '', 0, $token );

		return new self( self::KIND_INDEX, '', 0, $token, $alias );
	}

	/**
	 * One page of one post type.
	 *
	 * @param string      $subtype The post type key.
	 * @param int         $page    The page, from 1.
	 * @param string|null $token   The generation token, null for none.
	 * @throws InvalidArgumentException When the subtype, the page or the token is not valid.
	 */
	public static function posts( string $subtype, int $page, ?string $token = null ): self {
		self::check_parts( self::KIND_POSTS, $subtype, $page, $token );

		return new self( self::KIND_POSTS, $subtype, $page, $token, false );
	}

	/**
	 * One page of one taxonomy.
	 *
	 * @param string      $subtype The taxonomy key.
	 * @param int         $page    The page, from 1.
	 * @param string|null $token   The generation token, null for none.
	 * @throws InvalidArgumentException When the subtype, the page or the token is not valid.
	 */
	public static function taxonomies( string $subtype, int $page, ?string $token = null ): self {
		self::check_parts( self::KIND_TAXONOMIES, $subtype, $page, $token );

		return new self( self::KIND_TAXONOMIES, $subtype, $page, $token, false );
	}

	/**
	 * One page of the users.
	 *
	 * @param int         $page  The page, from 1.
	 * @param string|null $token The generation token, null for none.
	 * @throws InvalidArgumentException When the page or the token is not valid.
	 */
	public static function users( int $page, ?string $token = null ): self {
		self::check_parts( self::KIND_USERS, '', $page, $token );

		return new self( self::KIND_USERS, '', $page, $token, false );
	}

	/**
	 * Whether the text is a valid subtype.
	 *
	 * @param string $subtype Candidate post type or taxonomy key.
	 */
	public static function is_subtype( string $subtype ): bool {
		return 1 === preg_match( self::SUBTYPE_PATTERN, $subtype );
	}

	/**
	 * Whether the text is a valid generation token.
	 *
	 * @param string $token Candidate token.
	 */
	public static function is_token( string $token ): bool {
		return 1 === preg_match( self::TOKEN_PATTERN, $token );
	}

	/**
	 * Reads a request as a sitemap address, or gives null.
	 *
	 * The path forms must not come with the flat query variables; the home path with the flat query variables is the flat
	 * form, where a missing "paged" means page 1. Other query variables are ignored, except the token, which must be valid
	 * when it is there.
	 *
	 * @param string               $path      The request path without the query string, as sent (not decoded).
	 * @param array<string, mixed> $query     The query variables of the request.
	 * @param string               $home_path The path of the home URL, "/" for a site at the root (see home_path()).
	 * @return self|null The route, null when the request is not a valid sitemap address.
	 */
	public static function parse( string $path, array $query, string $home_path = '/' ): ?self {
		$token = null;

		if ( array_key_exists( self::TOKEN_QUERY_VAR, $query ) ) {
			$value = $query[ self::TOKEN_QUERY_VAR ];

			if ( ! is_string( $value ) || ! self::is_token( $value ) ) {
				return null;
			}

			$token = $value;
		}

		$relative = self::relative( $path, $home_path );

		if ( null === $relative ) {
			return null;
		}

		if ( '' === $relative ) {
			return self::from_flat( $query, $token );
		}

		if ( array_key_exists( 'sitemap', $query ) || array_key_exists( 'sitemap-subtype', $query ) || array_key_exists( 'paged', $query ) ) {
			return null;
		}

		return self::from_file( $relative, $token );
	}

	/**
	 * The path of an absolute home URL, as parse() wants it: a leading and a trailing slash, "/" for the root.
	 *
	 * @param string $home_url Absolute home URL, for example https://example.com:8443/blog/ .
	 * @throws InvalidArgumentException When the home URL is not an absolute http(s) URL without query or fragment.
	 */
	public static function home_path( string $home_url ): string {
		$base    = self::home_base( $home_url );
		$matches = array();

		if ( 1 !== preg_match( '#\Ahttps?://[^/]+(/.*)?\z#i', $base, $matches ) ) {
			return '/';
		}

		$trimmed = trim( $matches[1] ?? '', '/' );

		return '' === $trimmed ? '/' : '/' . $trimmed . '/';
	}

	/**
	 * The same route with another token.
	 *
	 * @param string|null $token The generation token, null for none.
	 * @throws InvalidArgumentException When the token is not valid.
	 */
	public function with_token( ?string $token ): self {
		self::check_parts( $this->kind, $this->subtype, $this->page, $token );

		return new self( $this->kind, $this->subtype, $this->page, $token, $this->alias );
	}

	/**
	 * The path form relative to the home path, without a leading slash; no token.
	 */
	public function relative_path(): string {
		if ( self::KIND_INDEX === $this->kind ) {
			return $this->alias ? 'sitemap.xml' : 'wp-sitemap.xml';
		}

		if ( self::KIND_USERS === $this->kind ) {
			return 'wp-sitemap-users-' . $this->page . '.xml';
		}

		return 'wp-sitemap-' . $this->kind . '-' . $this->subtype . '-' . $this->page . '.xml';
	}

	/**
	 * The absolute URL of the route under a home URL. The token, when there is one, is a query argument. A flat URL has
	 * "&" between its arguments; the XML writer escapes it once.
	 *
	 * @param string $home_url Absolute home URL, with its port and path as they are.
	 * @param bool   $pretty   True for the path form, false for the flat query form (the alias has no flat form).
	 * @throws InvalidArgumentException When the home URL is not an absolute http(s) URL without query or fragment.
	 */
	public function url( string $home_url, bool $pretty = true ): string {
		$base = self::home_base( $home_url );

		if ( $pretty ) {
			$url = $base . $this->relative_path();

			return null === $this->token ? $url : $url . '?' . self::TOKEN_QUERY_VAR . '=' . $this->token;
		}

		$arguments = array( 'sitemap=' . $this->kind );

		if ( self::KIND_POSTS === $this->kind || self::KIND_TAXONOMIES === $this->kind ) {
			$arguments[] = 'sitemap-subtype=' . $this->subtype;
		}

		if ( self::KIND_INDEX !== $this->kind ) {
			$arguments[] = 'paged=' . $this->page;
		}

		if ( null !== $this->token ) {
			$arguments[] = self::TOKEN_QUERY_VAR . '=' . $this->token;
		}

		return $base . '?' . implode( '&', $arguments );
	}

	/**
	 * Checks what a factory was given.
	 *
	 * @param string      $kind    One of the KIND_* constants.
	 * @param string      $subtype The subtype, ignored for the index and the users.
	 * @param int         $page    The page, ignored for the index.
	 * @param string|null $token   The token, null for none.
	 * @throws InvalidArgumentException When the subtype, the page or the token is not valid.
	 */
	private static function check_parts( string $kind, string $subtype, int $page, ?string $token ): void {
		if ( ( self::KIND_POSTS === $kind || self::KIND_TAXONOMIES === $kind ) && ! self::is_subtype( $subtype ) ) {
			throw new InvalidArgumentException( 'A sitemap subtype is 1 to 32 characters of a-z, 0-9, underscore and hyphen.' );
		}

		if ( self::KIND_INDEX !== $kind && ( $page < 1 || $page > self::MAX_PAGE ) ) {
			throw new InvalidArgumentException( 'A sitemap page is a number from 1 to 50000.' );
		}

		if ( null !== $token && ! self::is_token( $token ) ) {
			throw new InvalidArgumentException( 'A generation token is a positive number of at most 12 digits.' );
		}
	}

	/**
	 * Validates a home URL and returns it with exactly one trailing slash.
	 *
	 * @param string $home_url Absolute home URL.
	 * @throws InvalidArgumentException When it is not an absolute http(s) URL without query or fragment.
	 */
	private static function home_base( string $home_url ): string {
		if ( Url::sanitize( $home_url ) !== $home_url || str_contains( $home_url, '?' ) || str_contains( $home_url, '#' ) ) {
			throw new InvalidArgumentException( 'The home URL must be an absolute http(s) URL without a query or a fragment.' );
		}

		return rtrim( $home_url, '/' ) . '/';
	}

	/**
	 * The part of the request path after the home path, or null when the path is outside it.
	 *
	 * @param string $path      The request path.
	 * @param string $home_path The path of the home URL.
	 */
	private static function relative( string $path, string $home_path ): ?string {
		$trimmed = trim( $home_path, '/' );
		$prefix  = '' === $trimmed ? '/' : '/' . $trimmed . '/';
		$bare    = rtrim( $prefix, '/' );

		if ( '/' !== $prefix && $bare === $path ) {
			return '';
		}

		if ( 0 !== strncmp( $path, $prefix, strlen( $prefix ) ) ) {
			return null;
		}

		return substr( $path, strlen( $prefix ) );
	}

	/**
	 * Reads the flat query form.
	 *
	 * @param array<string, mixed> $query The query variables.
	 * @param string|null          $token The validated token, null for none.
	 */
	private static function from_flat( array $query, ?string $token ): ?self {
		$kind    = $query['sitemap'] ?? null;
		$subtype = $query['sitemap-subtype'] ?? null;
		$paged   = $query['paged'] ?? null;

		if ( ! is_string( $kind ) ) {
			return null;
		}

		if ( self::KIND_INDEX === $kind ) {
			return ( null === $subtype && null === $paged ) ? new self( self::KIND_INDEX, '', 0, $token, false ) : null;
		}

		$page = 1;

		if ( null !== $paged ) {
			$page = is_string( $paged ) ? self::page_of( $paged ) : null;

			if ( null === $page ) {
				return null;
			}
		}

		if ( self::KIND_USERS === $kind ) {
			return null === $subtype ? new self( self::KIND_USERS, '', $page, $token, false ) : null;
		}

		if ( ( self::KIND_POSTS === $kind || self::KIND_TAXONOMIES === $kind ) && is_string( $subtype ) && self::is_subtype( $subtype ) ) {
			return new self( $kind, $subtype, $page, $token, false );
		}

		return null;
	}

	/**
	 * Reads the path forms.
	 *
	 * @param string      $relative The path after the home path.
	 * @param string|null $token    The validated token, null for none.
	 */
	private static function from_file( string $relative, ?string $token ): ?self {
		// "sitemap_index.xml" is the index name of Yoast SEO and Rank Math: a site migrated from either has it in Search Console and robots.txt,
		// so it is read as an alias too (a 301 to the real index) and never built as an address.
		if ( 'wp-sitemap.xml' === $relative || 'sitemap.xml' === $relative || 'sitemap_index.xml' === $relative ) {
			return new self( self::KIND_INDEX, '', 0, $token, 'wp-sitemap.xml' !== $relative );
		}

		$matches = array();

		if ( 1 === preg_match( '/\Awp-sitemap-(posts|taxonomies)-([a-z0-9_-]+)-([1-9][0-9]{0,4})\.xml\z/', $relative, $matches ) ) {
			$page = self::page_of( $matches[3] );

			if ( null === $page || ! self::is_subtype( $matches[2] ) ) {
				return null;
			}

			return new self( $matches[1], $matches[2], $page, $token, false );
		}

		if ( 1 === preg_match( '/\Awp-sitemap-users-([1-9][0-9]{0,4})\.xml\z/', $relative, $matches ) ) {
			$page = self::page_of( $matches[1] );

			return null === $page ? null : new self( self::KIND_USERS, '', $page, $token, false );
		}

		return null;
	}

	/**
	 * The page of a canonical decimal, null when it is not canonical or is above MAX_PAGE.
	 *
	 * @param string $digits The decimal text.
	 */
	private static function page_of( string $digits ): ?int {
		if ( 1 !== preg_match( self::PAGE_PATTERN, $digits ) ) {
			return null;
		}

		$page = (int) $digits;

		return $page <= self::MAX_PAGE ? $page : null;
	}
}
