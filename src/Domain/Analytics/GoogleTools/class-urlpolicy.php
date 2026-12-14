<?php
/**
 * The strict judgement of an address that may be sent to Google, and of its place under a Search Console property.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * Pure rules, no WordPress call and no network: an address is "public" for this family only when it is a plain http or https address with a registered looking host
 * name (never an IP address in any spelling, never a name without a dot, never a local or private suffix, never a lookalike of one such as the hosts that resolve to
 * 127.0.0.1), no user name or password, no port (not even the default one written out), no fragment, a path in the plain shape (no dot segment, no encoded slash, no
 * double slash, none of the administration or API paths, no segment that looks like a token) and a query that holds only the plain keys WordPress itself uses
 * for its "plain" permalinks, each with a plain value. Everything else (a signed address, a query that could carry a secret, a session, a nonce, an address with a
 * port, a draft preview) is refused with one fixed word. There is no exemption for a local or a development site: such a site fails the host rule by design.
 *
 * The same class answers where an address lies: on this very site (the same scheme and host as the home address, below its path) and inside a Search Console property
 * (a "URL prefix" property: the same scheme, host, default port and a path below the property's path; a "domain" property: the host or a subdomain of the domain,
 * compared label by label so that "evil-example.com" is not inside "example.com"). Percent encoding is normalized first (upper case hexadecimal digits, unreserved
 * characters written plain), so two spellings of one address are one address, and an encoded slash or dot is never decoded into a boundary.
 */
final class UrlPolicy {

	/**
	 * Longest address, in bytes.
	 */
	public const MAX_LENGTH = 2000;

	/**
	 * The fixed words of a refusal.
	 */
	public const INVALID  = 'invalid_url';
	public const USERINFO = 'userinfo';
	public const PORT     = 'port';
	public const HOST     = 'host_not_public';
	public const PATH     = 'path';
	public const QUERY    = 'query';
	public const SECRET   = 'secret_like';

	/**
	 * The query keys of WordPress's plain permalinks, the only ones an address may carry.
	 */
	private const QUERY_KEYS = array( 'author', 'cat', 'm', 'name', 'p', 'page', 'page_id', 'pagename', 'paged', 'post_type', 'tag' );

	/**
	 * Path starts that are never an address of this family (lower case).
	 */
	private const DENIED_PATHS = array( '/wp-admin', '/wp-login.php', '/wp-json', '/xmlrpc.php', '/wp-cron.php', '/wp-config.php' );

	/**
	 * The last labels of a host that name no public site.
	 */
	private const DENIED_TLDS = array( 'localhost', 'local', 'localdomain', 'internal', 'intranet', 'lan', 'home', 'corp', 'test', 'example', 'invalid', 'onion', 'arpa', 'private' );

	/**
	 * Suffixes of hosts that resolve to a private or a loopback address by design (each with its leading dot).
	 */
	private const DENIED_SUFFIXES = array( '.ddev.site', '.nip.io', '.sslip.io', '.xip.io', '.localtest.me', '.lvh.me', '.home.arpa' );

	/**
	 * Judges an address.
	 *
	 * @param string $url The address as written.
	 * @return array{ok: bool, reason: string, url: string, scheme: string, host: string, path: string, query: string} The normalized address and its parts, or the fixed word of the refusal.
	 */
	public static function inspect( string $url ): array {
		if ( '' === $url || strlen( $url ) > self::MAX_LENGTH || 1 !== preg_match( '/^[\x21-\x7e]+$/D', $url ) || str_contains( $url, '\\' ) ) {
			return self::refused( self::INVALID );
		}

		if ( 1 !== preg_match( '#^(https?)://([^/?\#]+)(/[^?\#]*)?(?:\?([^\#]*))?$#D', $url, $found ) ) {
			return self::refused( str_contains( $url, '#' ) ? self::INVALID : ( 1 === preg_match( '#^https?://#', $url ) ? self::HOST : self::INVALID ) );
		}

		$authority = $found[2];

		if ( str_contains( $authority, '@' ) ) {
			return self::refused( self::USERINFO );
		}

		if ( str_contains( $authority, '[' ) || str_contains( $authority, ']' ) ) {
			return self::refused( self::HOST );
		}

		if ( str_contains( $authority, ':' ) ) {
			return self::refused( self::PORT );
		}

		$host = strtolower( $authority );

		if ( ! self::public_host( $host ) ) {
			return self::refused( self::HOST );
		}

		$path = self::path( $found[3] ?? '' );

		if ( null === $path ) {
			return self::refused( self::PATH );
		}

		if ( self::secret_like( $path ) ) {
			return self::refused( self::SECRET );
		}

		$query = self::query( $found[4] ?? '' );

		if ( null === $query ) {
			return self::refused( self::QUERY );
		}

		return array(
			'ok'     => true,
			'reason' => '',
			'url'    => $found[1] . '://' . $host . $path . ( '' === $query ? '' : '?' . $query ),
			'scheme' => $found[1],
			'host'   => $host,
			'path'   => $path,
			'query'  => $query,
		);
	}

	/**
	 * Whether an address lies on this site: the same scheme and host as the home address, a path below the home path, and not a place of WordPress itself (see is_internal()).
	 *
	 * @param array{ok: bool, reason: string, url: string, scheme: string, host: string, path: string, query: string} $parts  The judged address.
	 * @param array{ok: bool, reason: string, url: string, scheme: string, host: string, path: string, query: string} $home   The judged home address.
	 * @param array                                                                                                   $places The addresses (or paths) of the places WordPress serves for itself on this installation, as WordPress builds them.
	 *
	 * @phpstan-param list<string> $places
	 */
	public static function on_site( array $parts, array $home, array $places = array() ): bool {
		if ( ! $parts['ok'] || ! $home['ok'] || $parts['scheme'] !== $home['scheme'] || $parts['host'] !== $home['host'] ) {
			return false;
		}

		$root = rtrim( $home['path'], '/' );
		$base = $root . '/';

		if ( ! str_starts_with( $parts['path'], $base ) && $parts['path'] !== $root ) {
			return false;
		}

		return ! self::is_internal( $parts, $home, $places );
	}

	/**
	 * Whether an address of this site is, or lies below, a place of WordPress itself: the administration, the login, the REST API, the endpoints of XML-RPC and of the cron and the configuration file. Such
	 * an address is never one that is sent to another service, wherever the installation keeps the place. The places are known from two sources: the home path (a home address under "/blog/" has its
	 * places at "/blog/wp-admin", "/blog/wp-login.php", "/blog/wp-json" and so on) and the addresses WordPress itself gives for them, which the caller passes in (WordPress in a folder of its own, as the
	 * Bedrock layout does, serves the administration at "/wp/wp-admin/" and the login at "/wp/wp-login.php" while the home address stays at the root; a plugin can also change the prefix of the REST API).
	 * A place is compared as a whole path prefix: "/wp-json-feed/" is not below "/wp-json", and "/wp/about/" is not below "/wp/wp-admin". The root is never a place (it would be the whole site), and a place on
	 * another host is not one of this address space. An address that is not an address of this site (another scheme or host) is not "internal" either: it is simply not on this site.
	 *
	 * @param array{ok: bool, reason: string, url: string, scheme: string, host: string, path: string, query: string} $parts  The judged address.
	 * @param array{ok: bool, reason: string, url: string, scheme: string, host: string, path: string, query: string} $home   The judged home address.
	 * @param array                                                                                                   $places The addresses (or paths) of the places WordPress serves for itself on this installation.
	 *
	 * @phpstan-param list<string> $places
	 */
	public static function is_internal( array $parts, array $home, array $places = array() ): bool {
		if ( ! $parts['ok'] || ! $home['ok'] || $parts['scheme'] !== $home['scheme'] || $parts['host'] !== $home['host'] ) {
			return false;
		}

		$path     = strtolower( $parts['path'] );
		$base     = strtolower( rtrim( $home['path'], '/' ) );
		$prefixes = array();

		foreach ( self::DENIED_PATHS as $denied ) {
			$prefixes[] = $base . $denied;
		}

		foreach ( $places as $place ) {
			$prefix = self::place_prefix( $place, $parts['host'] );

			if ( null !== $prefix ) {
				$prefixes[] = $prefix;
			}
		}

		foreach ( $prefixes as $prefix ) {
			if ( $path === $prefix || str_starts_with( $path, $prefix . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The path prefix of a place of WordPress, in lower case without a trailing slash; null when the place says nothing that can be compared (it is on another host, it is not an address or a path, or it is the
	 * root).
	 *
	 * @param string $place The address or the path of the place, as WordPress gives it.
	 * @param string $host  The lower case host of the address that is judged.
	 */
	private static function place_prefix( string $place, string $host ): ?string {
		$place = trim( $place );
		$path  = '';

		if ( 1 === preg_match( '#^https?://([^/?\#]+)(/[^?\#]*)?#i', $place, $found ) ) {
			if ( strtolower( $found[1] ) !== $host ) {
				return null;
			}

			$path = $found[2] ?? '';
		} elseif ( str_starts_with( $place, '/' ) ) {
			$path = (string) strtok( $place, '?#' );
		}

		$path = strtolower( rtrim( $path, '/' ) );

		return '' === $path ? null : $path;
	}

	/**
	 * Whether an address lies inside a Search Console property. A property that this class cannot read with certainty (an odd character, a port that is not the default
	 * one) contains nothing: the answer is false, never a guess.
	 *
	 * @param string                                                                                                  $property The property id ("sc-domain:example.com" or "https://example.com/path/").
	 * @param array{ok: bool, reason: string, url: string, scheme: string, host: string, path: string, query: string} $parts    The judged address.
	 */
	public static function within_property( string $property, array $parts ): bool {
		if ( ! $parts['ok'] ) {
			return false;
		}

		if ( str_starts_with( $property, 'sc-domain:' ) ) {
			$domain = strtolower( substr( $property, 10 ) );

			if ( ! self::host_shape( $domain ) ) {
				return false;
			}

			return $parts['host'] === $domain || str_ends_with( $parts['host'], '.' . $domain );
		}

		if ( 1 !== preg_match( '#^(https?)://([A-Za-z0-9.-]{1,253})(?::([0-9]{1,5}))?(/[A-Za-z0-9\-._~!$&\'()*+,;=:@%/]*)$#D', $property, $found ) ) {
			return false;
		}

		$default = 'https' === $found[1] ? '443' : '80';

		if ( '' !== $found[3] && $default !== $found[3] ) {
			return false;
		}

		$path = self::path( $found[4] );
		$host = strtolower( $found[2] );

		if ( null === $path || $found[1] !== $parts['scheme'] || $host !== $parts['host'] ) {
			return false;
		}

		$base = rtrim( $path, '/' );

		return $parts['path'] === $base || str_starts_with( $parts['path'], $base . '/' );
	}

	/**
	 * The refusal.
	 *
	 * @param string $reason The fixed word.
	 * @return array{ok: bool, reason: string, url: string, scheme: string, host: string, path: string, query: string}
	 */
	private static function refused( string $reason ): array {
		return array(
			'ok'     => false,
			'reason' => $reason,
			'url'    => '',
			'scheme' => '',
			'host'   => '',
			'path'   => '',
			'query'  => '',
		);
	}

	/**
	 * Whether a text has the shape of a host name of at least two labels (letters, digits and hyphens, no empty label, no hyphen at a label's end).
	 *
	 * @param string $host The lower case host.
	 */
	private static function host_shape( string $host ): bool {
		return strlen( $host ) <= 253 && 1 === preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host );
	}

	/**
	 * Whether a host names a public site: the shape of a registered name, its last label has a letter in it (so no IP address in any spelling), no label is a hexadecimal
	 * number and no denied last label or suffix applies.
	 *
	 * @param string $host The lower case host.
	 */
	private static function public_host( string $host ): bool {
		if ( ! self::host_shape( $host ) ) {
			return false;
		}

		$labels = explode( '.', $host );
		$last   = (string) end( $labels );

		if ( 1 !== preg_match( '/[a-z]/', $last ) || in_array( $last, self::DENIED_TLDS, true ) ) {
			return false;
		}

		foreach ( $labels as $label ) {
			if ( 1 === preg_match( '/^0x[0-9a-f]*$/', $label ) ) {
				return false;
			}
		}

		foreach ( self::DENIED_SUFFIXES as $suffix ) {
			if ( str_ends_with( '.' . $host, $suffix ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The path in its normal form: the plain characters of a path only, percent encoding in upper case with the unreserved characters written plain, no encoded slash,
	 * backslash or control character, no dot segment, no empty segment and none of the denied starts. Null when it is not such a path.
	 *
	 * @param string $path The path as written, empty for none.
	 */
	private static function path( string $path ): ?string {
		if ( '' === $path ) {
			return '/';
		}

		if ( 1 !== preg_match( '#^/[A-Za-z0-9\-._~!$&\'()*+,;=:@%/]*$#D', $path ) ) {
			return null;
		}

		$out    = '';
		$length = strlen( $path );

		for ( $at = 0; $at < $length; ++$at ) {
			$char = $path[ $at ];

			if ( '%' !== $char ) {
				$out .= $char;

				continue;
			}

			$hex = substr( $path, $at + 1, 2 );

			if ( 1 !== preg_match( '/^[0-9A-Fa-f]{2}$/D', $hex ) ) {
				return null;
			}

			$byte = (int) hexdec( $hex );

			if ( 0x2F === $byte || 0x5C === $byte || $byte < 0x20 || 0x7F === $byte ) {
				return null;
			}

			$plain = chr( $byte );
			$out  .= 1 === preg_match( '/^[A-Za-z0-9\-._~]$/D', $plain ) ? $plain : '%' . strtoupper( $hex );
			$at   += 2;
		}

		if ( str_contains( $out, '//' ) || 1 === preg_match( '#(?:^|/)\.{1,2}(?:/|$)#', $out ) ) {
			return null;
		}

		$lower = strtolower( $out );

		foreach ( self::DENIED_PATHS as $denied ) {
			if ( $lower === $denied || str_starts_with( $lower, $denied . '/' ) ) {
				return null;
			}
		}

		return $out;
	}

	/**
	 * Whether a segment of the path looks like a token: 32 or more letters and digits (no separator) with both a letter and a digit in them.
	 *
	 * @param string $path The normalized path.
	 */
	private static function secret_like( string $path ): bool {
		foreach ( explode( '/', $path ) as $segment ) {
			if ( strlen( $segment ) >= 32 && 1 === preg_match( '/^[A-Za-z0-9]+$/D', $segment ) && 1 === preg_match( '/[A-Za-z]/', $segment ) && 1 === preg_match( '/[0-9]/', $segment ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The query in its normal form (the allowed keys, each once, plain values, sorted by key); an empty text for none; null when it is not such a query.
	 *
	 * @param string $query The query without the question mark.
	 */
	private static function query( string $query ): ?string {
		if ( '' === $query ) {
			return '';
		}

		$pairs = array();

		foreach ( explode( '&', $query ) as $pair ) {
			$at = strpos( $pair, '=' );

			if ( false === $at ) {
				return null;
			}

			$key   = substr( $pair, 0, $at );
			$value = substr( $pair, $at + 1 );

			if ( ! in_array( $key, self::QUERY_KEYS, true ) || isset( $pairs[ $key ] ) || 1 !== preg_match( '/^[A-Za-z0-9._~-]{1,100}$/D', $value ) ) {
				return null;
			}

			$pairs[ $key ] = $value;
		}

		ksort( $pairs );

		$parts = array();

		foreach ( $pairs as $key => $value ) {
			$parts[] = $key . '=' . $value;
		}

		return implode( '&', $parts );
	}
}
