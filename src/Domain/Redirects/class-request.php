<?php
/**
 * One front end request read strictly for the redirect adapter, and the same-request guard of a location.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

/**
 * A front end page view as the redirect adapter may look it up: the method, the raw path and the raw query exactly as the
 * server received them, or nothing. It is pure: it uses no WordPress function, no global, no clock, no database and no network, and
 * it never reads a Host header or a forwarded header (the origin it knows is the home URL it is given, which the caller takes from
 * WordPress as the trusted origin of the site).
 *
 * The method parse() reads one request target in origin-form and nothing else. It does not decode, trim, lower-case, unslash, re-order or
 * re-encode anything: the path and the query it holds are the bytes it was given, and the path is what a rule source is compared
 * with (a full path of the origin, so a site in "/blog/" has rules whose sources start with "/blog/"; the home path is never
 * stripped). A request that is not read is null, and a null means "do nothing", never "repair it". It is null when:
 *  - the method is not exactly "GET" or "HEAD" (no other method and no other case);
 *  - the target is not a path of the origin: no leading slash (an absolute URL, "*", an authority), a network path ("//host"), a
 *    fragment ("#"), a control byte, a space, a backslash, a non-ASCII byte, a percent sign that does not start two hex digits, a dot
 *    segment, a path over 2048 bytes or a query over 2048 bytes (the checks are Rule::normalize_source() for the path and
 *    MatchRule::valid_query() for the query, so the caps are the ones of the rules and of the matcher);
 *  - the home URL is not an absolute http(s) origin with a valid path, or the REST prefix it was given is not a valid path segment
 *    (an unusable fact of the site is a refusal, never a guess);
 *  - the path is not under the home path;
 *  - the path is an endpoint of WordPress that a redirect must never answer (below);
 *  - the query holds a name that WordPress treats as a special request (below).
 *
 * The endpoints are judged on the path below the home path, in its canonical percent-escape form (the decoding of escapes of letters,
 * digits and "-._~" and upper-case hex digits that Rule defines, so "/wp%2Dadmin/" is "/wp-admin/") and without regard to ASCII case,
 * because a server may serve a file under any case: the first segment is "wp-admin" (a whole segment: "wp-administrator" is not
 * one), "wp-login.php", "xmlrpc.php", "wp-cron.php", "wp-json" or the REST prefix of the site (the prefix and what follows it), or
 * the whole path is "sitemap.xml" or a "wp-sitemap*.xml" or "wp-sitemap*.xsl" file. The same names behind the front controller
 * ("index.php/wp-login.php", "index.php/index.php/wp-json/...") are the same endpoints, which is why the leading "index.php/" is taken
 * off, as often as it stands, for this judgement only. "index.php" on its own and every other path stay requests that a rule may answer.
 *
 * The query names are read the way PHP reads them into query variables, as a superset: a name is decoded ("%72est_route", "rest+route",
 * "+" as a space), cut at a NUL byte, stripped of leading spaces, cut before the first "[" (so "sitemap[]" and "preview[x]" are the
 * names "sitemap" and "preview"), and a space or a dot becomes an underscore. The names "rest_route", "preview" and every name that
 * starts with "sitemap" ("sitemap", "sitemap-subtype", "sitemap-stylesheet"), in any ASCII case and in any spelling and duplicate,
 * make the request special: a single one of them anywhere in the query is enough. The values are not looked at.
 *
 * Same-request guard: targets_itself() says whether a location is, or may be, the request itself. The location is cut at its
 * fragment first (a fragment is not part of what the server is asked for), then judged as a path and a raw query: a root-relative
 * location, or an absolute http(s) URL of exactly the origin of the home URL (the same scheme, host and port, default ports 80 and
 * 443 written or not, host case aside) is the request when its path has the same canonical form as the path of the request and its
 * query is byte for byte the query of the request. Any other origin is another request. A location that cannot be read (not a
 * string, no leading slash and no http(s) origin, a network path, a path Rule refuses) is answered "true": a guess is never made, and
 * a caller that gets true declines to redirect. This is the guard of one hop; it does not follow a chain of rules.
 *
 * Next request: follow() says what a location leads to, for a caller that audits a chain of rules before it answers the first one
 * (Preflight). It shares the origin logic of the guard (the location is cut at its fragment first, an absolute location without a
 * path is the root, the scheme, the host without case and the port with default ports 80 and 443 written or not make the origin)
 * and the judgement of parse() (the bytes and caps of Rule and MatchRule, the home path, the endpoints, the special query names),
 * and answers exactly one of five words, with the Request the adapter would read when the location is followed:
 *  - FOLLOW_REQUEST: a location of the origin that the adapter would read on the next GET or HEAD request (the method is the one
 *    of this request); the Request holds the raw path and the raw query of the location, without its fragment;
 *  - FOLLOW_OTHER_ORIGIN: an absolute location of another scheme, another host or another port (the same host on another port is
 *    another origin), where no rule of this site is looked at;
 *  - FOLLOW_OUTSIDE_HOME: a path of this origin that is not under the home path, where the adapter does not run;
 *  - FOLLOW_EXCLUDED: an endpoint of WordPress or a request with a special query name, where the adapter does not run either;
 *  - FOLLOW_INVALID: a location that cannot be read (not a string, empty, no leading slash and no http(s) origin, a network path, a
 *    path or a query that Rule or MatchRule refuses, a dot segment), which is never guessed: it is not "the end of the chain".
 * The last two are about this adapter only; they say nothing about what the rest of WordPress does at that address. Nothing is
 * repaired, decoded or re-encoded, and no Host header is read.
 */
final class Request {

	/**
	 * The methods a redirect may answer.
	 */
	public const METHODS = array( 'GET', 'HEAD' );

	/**
	 * The words of follow(): what a location leads to.
	 */
	public const FOLLOW_REQUEST      = 'request';
	public const FOLLOW_OTHER_ORIGIN = 'other_origin';
	public const FOLLOW_OUTSIDE_HOME = 'outside_home';
	public const FOLLOW_EXCLUDED     = 'excluded';
	public const FOLLOW_INVALID      = 'invalid';

	/**
	 * The first segments (compared lower case, below the home path) that are endpoints of WordPress.
	 */
	private const ENDPOINT_SEGMENTS = array( 'wp-admin', 'wp-login.php', 'xmlrpc.php', 'wp-cron.php', 'wp-json' );

	/**
	 * The front controller that may stand in front of any WordPress path (index permalinks and PATH_INFO).
	 */
	private const FRONT_CONTROLLER = 'index.php/';

	/**
	 * The query names that make a request a special one, besides every name that starts with "sitemap".
	 */
	private const SENSITIVE_QUERY_NAMES = array( 'rest_route', 'preview' );

	/**
	 * An absolute http(s) URL: scheme, a host of dot separated labels or an IP literal in brackets, an optional port and then
	 * whatever follows (a path, a query, a fragment or nothing). There is no room for credentials.
	 */
	private const ABSOLUTE = '#\A(?<scheme>https?)://(?<host>[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*|\[[0-9a-f:.]{2,45}\])(?::(?<port>[0-9]{1,5}))?(?<rest>[/?\#].*)?\z#Di';

	/**
	 * Builds a request; use parse().
	 *
	 * @param string $method         "GET" or "HEAD".
	 * @param string $path           The raw path, as received.
	 * @param string $query          The raw query without the question mark, as received.
	 * @param string $canonical_path The path in the canonical escape form of Rule.
	 * @param string $home_scheme    "http" or "https" (lower case).
	 * @param string $home_host      The host of the home URL, lower case.
	 * @param string $home_port      The port of the home URL, empty for the default port of its scheme.
	 * @param string $home_path      The home path in the canonical escape form, with a leading and a trailing slash.
	 * @param string $rest_prefix    The lower case REST prefix of the site, "" for none.
	 */
	private function __construct(
		public readonly string $method,
		public readonly string $path,
		public readonly string $query,
		public readonly string $canonical_path,
		public readonly string $home_scheme,
		public readonly string $home_host,
		public readonly string $home_port,
		private readonly string $home_path,
		private readonly string $rest_prefix
	) {
	}

	/**
	 * Reads a request, or gives null (see the class comment). Nothing is repaired and nothing is thrown.
	 *
	 * @param mixed $method      The request method as received, any type.
	 * @param mixed $request_uri The request target as received (REQUEST_URI), any type.
	 * @param mixed $home_url    The absolute home URL of the site, with its path ("https://example.com/blog/"), any type.
	 * @param mixed $rest_prefix The REST prefix of the site ("wp-json"), a path segment without slashes; "" for none, any type.
	 */
	public static function parse( mixed $method, mixed $request_uri, mixed $home_url, mixed $rest_prefix = '' ): ?self {
		if ( ! is_string( $method ) || ! in_array( $method, self::METHODS, true ) || ! is_string( $request_uri ) || ! is_string( $home_url ) ) {
			return null;
		}

		$prefix = self::rest_prefix( $rest_prefix );
		$home   = self::home( $home_url );

		if ( null === $prefix || null === $home ) {
			return null;
		}

		$mark  = strpos( $request_uri, '?' );
		$path  = false === $mark ? $request_uri : substr( $request_uri, 0, $mark );
		$query = false === $mark ? '' : substr( $request_uri, $mark + 1 );

		$judged = self::judge( $path, $query, $prefix, $home['path'] );

		if ( self::FOLLOW_REQUEST !== $judged['kind'] ) {
			return null;
		}

		return new self( $method, $path, $query, $judged['canonical'], $home['scheme'], $home['host'], $home['port'], $home['path'], $prefix );
	}

	/**
	 * The host of a location exactly as it is written: empty for a root-relative location, null when it cannot be read (not a string,
	 * a network path, no leading slash and no http(s) origin). A port, a path and a query are not part of it. The case is kept on
	 * purpose: WordPress compares the host of a redirect as written, so a caller that must send the location unchanged has to see it.
	 *
	 * @param mixed $location A redirect location, any type.
	 */
	public static function host_of( mixed $location ): ?string {
		if ( ! is_string( $location ) || '' === $location ) {
			return null;
		}

		if ( '/' === $location[0] ) {
			return 1 === strlen( $location ) || '/' !== $location[1] ? '' : null;
		}

		$absolute = self::absolute( $location );

		return null === $absolute ? null : $absolute['written'];
	}

	/**
	 * Whether a location is, or may be, this very request (see the class comment). True also for a location that cannot be read.
	 *
	 * @param mixed $location A redirect location, any type.
	 */
	public function targets_itself( mixed $location ): bool {
		$where = $this->locate( $location );

		if ( null === $where ) {
			return true;
		}

		// Another origin is another request; only the same scheme, host and port can be this one.
		if ( ! $where['same_origin'] ) {
			return false;
		}

		$canonical = Rule::normalize_source( $where['path'] );

		// A path Rule refuses (a network path, a dot segment, a bad escape) is not judged: it is taken as the request itself.
		if ( null === $canonical ) {
			return true;
		}

		return $canonical === $this->canonical_path && $where['query'] === $this->query;
	}

	/**
	 * What a location leads to, and the request the adapter would read there (see the class comment): one of the FOLLOW_ words and a
	 * Request for FOLLOW_REQUEST, null for the others. A new request has the method of this one and the raw path and raw query of the
	 * location (its fragment is not sent to a server).
	 *
	 * @param mixed $location A redirect location, any type.
	 * @return array{kind: string, request: self|null}
	 */
	public function follow( mixed $location ): array {
		$where = $this->locate( $location );

		if ( null === $where ) {
			return array(
				'kind'    => self::FOLLOW_INVALID,
				'request' => null,
			);
		}

		if ( ! $where['same_origin'] ) {
			return array(
				'kind'    => self::FOLLOW_OTHER_ORIGIN,
				'request' => null,
			);
		}

		$judged = self::judge( $where['path'], $where['query'], $this->rest_prefix, $this->home_path );

		return array(
			'kind'    => $judged['kind'],
			'request' => self::FOLLOW_REQUEST === $judged['kind'] ? new self( $this->method, $where['path'], $where['query'], $judged['canonical'], $this->home_scheme, $this->home_host, $this->home_port, $this->home_path, $this->rest_prefix ) : null,
		);
	}

	/**
	 * Where a location points: null when it cannot be read; otherwise whether it is of the origin of the home URL and, when it is, its
	 * raw path and raw query. The location is cut at its fragment first; a root-relative location is of the origin; an absolute http(s)
	 * location is when its scheme, host (without case) and port (default ports written or not) are the home's, and then it has the path
	 * "/" when it has none. Nothing of the path or the query is judged here.
	 *
	 * @param mixed $location A redirect location, any type.
	 * @return array{same_origin: bool, path: string, query: string}|null
	 */
	private function locate( mixed $location ): ?array {
		if ( ! is_string( $location ) ) {
			return null;
		}

		$cut      = strpos( $location, '#' );
		$location = false === $cut ? $location : substr( $location, 0, $cut );

		if ( '' === $location ) {
			return null;
		}

		if ( '/' !== $location[0] ) {
			$absolute = self::absolute( $location );

			if ( null === $absolute ) {
				return null;
			}

			if ( $absolute['scheme'] !== $this->home_scheme || $absolute['host'] !== $this->home_host || $absolute['port'] !== $this->home_port ) {
				return array(
					'same_origin' => false,
					'path'        => '',
					'query'       => '',
				);
			}

			$location = '' === $absolute['rest'] || '?' === $absolute['rest'][0] ? '/' . $absolute['rest'] : $absolute['rest'];
		}

		$mark = strpos( $location, '?' );

		return array(
			'same_origin' => true,
			'path'        => false === $mark ? $location : substr( $location, 0, $mark ),
			'query'       => false === $mark ? '' : substr( $location, $mark + 1 ),
		);
	}

	/**
	 * Judges a raw path and a raw query of the origin the way parse() does: the bytes and caps of the rules and of the matcher, the
	 * home path, the endpoints of WordPress and the special query names.
	 *
	 * @param string $path      The raw path.
	 * @param string $query     The raw query without the question mark.
	 * @param string $prefix    The lower case REST prefix, "" for none.
	 * @param string $home_path The canonical home path, with a leading and a trailing slash.
	 * @return array{kind: string, canonical: string} FOLLOW_REQUEST with the canonical path, or the word that says why not (the canonical path is empty then).
	 */
	private static function judge( string $path, string $query, string $prefix, string $home_path ): array {
		// The caps and the byte rules are the ones of the rules and of the matcher; a request they refuse could never match.
		$canonical = Rule::normalize_source( $path );

		if ( null === $canonical || null === MatchRule::valid_query( $query ) ) {
			return array(
				'kind'      => self::FOLLOW_INVALID,
				'canonical' => '',
			);
		}

		$relative = self::below_home( $canonical, $home_path );

		if ( null === $relative ) {
			return array(
				'kind'      => self::FOLLOW_OUTSIDE_HOME,
				'canonical' => '',
			);
		}

		if ( self::is_endpoint( $relative, $prefix ) || self::has_special_name( $query ) ) {
			return array(
				'kind'      => self::FOLLOW_EXCLUDED,
				'canonical' => '',
			);
		}

		return array(
			'kind'      => self::FOLLOW_REQUEST,
			'canonical' => $canonical,
		);
	}

	/**
	 * The REST prefix as a lower case path segment, "" for none, or null when it is not usable.
	 *
	 * @param mixed $prefix The prefix as WordPress gives it, any type.
	 */
	private static function rest_prefix( mixed $prefix ): ?string {
		if ( ! is_string( $prefix ) ) {
			return null;
		}

		if ( '' === $prefix ) {
			return '';
		}

		$canonical = '/' === $prefix[0] || str_ends_with( $prefix, '/' ) ? null : Rule::normalize_source( '/' . $prefix );

		return null === $canonical ? null : strtolower( substr( $canonical, 1 ) );
	}

	/**
	 * The parts of the home URL, or null when it is not an absolute http(s) origin with a valid path.
	 *
	 * @param string $home_url The home URL.
	 * @return array{scheme: string, host: string, port: string, path: string}|null
	 */
	private static function home( string $home_url ): ?array {
		$absolute = self::absolute( $home_url );

		if ( null === $absolute ) {
			return null;
		}

		$path = '' === $absolute['rest'] ? '/' : $absolute['rest'];

		// A home URL is an origin and a path: no query and no fragment.
		if ( '/' !== $path[0] || strcspn( $path, '?#' ) !== strlen( $path ) ) {
			return null;
		}

		$canonical = Rule::normalize_source( $path );

		return null === $canonical ? null : array(
			'scheme' => $absolute['scheme'],
			'host'   => $absolute['host'],
			'port'   => $absolute['port'],
			'path'   => $canonical,
		);
	}

	/**
	 * The parts of an absolute http(s) URL, or null. The scheme and the host are lower case ("written" is the host as it is written),
	 * the port is empty for the default port of the scheme, and "rest" is what follows the authority (empty, or starting with "/",
	 * "?" or "#").
	 *
	 * @param string $url The URL.
	 * @return array{scheme: string, host: string, written: string, port: string, rest: string}|null
	 */
	private static function absolute( string $url ): ?array {
		// Only a real match (1) is an origin: a PCRE error (false) refuses the URL.
		if ( preg_match( self::ABSOLUTE, $url, $parts ) !== 1 || strlen( $parts['host'] ) > 253 ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );
		$port   = $parts['port'] ?? '';

		if ( '' !== $port ) {
			$number = (int) $port;

			if ( $number < 1 || $number > 65535 ) {
				return null;
			}

			$port = ( 'http' === $scheme && 80 === $number ) || ( 'https' === $scheme && 443 === $number ) ? '' : (string) $number;
		}

		return array(
			'scheme'  => $scheme,
			'host'    => strtolower( $parts['host'] ),
			'written' => $parts['host'],
			'port'    => $port,
			'rest'    => $parts['rest'] ?? '',
		);
	}

	/**
	 * The canonical path below the home path, without its leading slash ("" for the home itself), or null when the path is not under
	 * the home path.
	 *
	 * @param string $canonical The canonical request path.
	 * @param string $home_path The canonical home path, with a leading and a trailing slash.
	 */
	private static function below_home( string $canonical, string $home_path ): ?string {
		$base = rtrim( $home_path, '/' );

		if ( $canonical === $base ) {
			return '';
		}

		return str_starts_with( $canonical, $base . '/' ) ? substr( $canonical, strlen( $base ) + 1 ) : null;
	}

	/**
	 * Whether a path below the home path is an endpoint of WordPress (see the class comment).
	 *
	 * @param string $relative The canonical path below the home path, without its leading slash.
	 * @param string $prefix   The lower case REST prefix, "" for none.
	 */
	private static function is_endpoint( string $relative, string $prefix ): bool {
		$candidates = array( strtolower( $relative ) );
		$current    = $candidates[0];

		// The front controller may stand in front of any path, once or more often; every form is judged.
		while ( str_starts_with( $current, self::FRONT_CONTROLLER ) ) {
			$current      = substr( $current, strlen( self::FRONT_CONTROLLER ) );
			$candidates[] = $current;
		}

		foreach ( $candidates as $candidate ) {
			$first = substr( $candidate, 0, strcspn( $candidate, '/' ) );

			if ( in_array( $first, self::ENDPOINT_SEGMENTS, true ) || 'sitemap.xml' === $candidate || 'sitemap_index.xml' === $candidate ) {
				return true;
			}

			if ( '' !== $prefix && ( $candidate === $prefix || str_starts_with( $candidate, $prefix . '/' ) ) ) {
				return true;
			}

			if ( ! str_contains( $candidate, '/' ) && str_starts_with( $candidate, 'wp-sitemap' ) && ( str_ends_with( $candidate, '.xml' ) || str_ends_with( $candidate, '.xsl' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the query holds a name that makes the request a special one (see the class comment).
	 *
	 * @param string $query The raw query, already checked for its bytes and its escapes.
	 */
	private static function has_special_name( string $query ): bool {
		if ( '' === $query ) {
			return false;
		}

		foreach ( explode( '&', $query ) as $pair ) {
			$name = urldecode( substr( $pair, 0, strcspn( $pair, '=' ) ) );
			$nul  = strpos( $name, "\0" );

			if ( false !== $nul ) {
				$name = substr( $name, 0, $nul );
			}

			$name = ltrim( $name, ' ' );
			$open = strpos( $name, '[' );
			$base = strtolower( str_replace( array( ' ', '.' ), '_', false === $open ? $name : substr( $name, 0, $open ) ) );

			if ( in_array( $base, self::SENSITIVE_QUERY_NAMES, true ) || str_starts_with( $base, 'sitemap' ) ) {
				return true;
			}
		}

		return false;
	}
}
