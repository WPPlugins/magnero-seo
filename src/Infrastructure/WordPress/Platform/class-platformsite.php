<?php
/**
 * The canonical address of this site, in exactly the form the platform stores, hashes and signs.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Platform;

/**
 * Turns home_url() into the canonical full site address of the platform contract and refuses everything the contract refuses (nothing is repaired in a way that
 * could make two different sites look alike):
 *
 * The form:
 *
 *   https://host[:port][/segment...]
 *
 * Lowercase ASCII or punycode DNS host with at least two labels (the last not all digits), no IP address, no credentials; the default port is dropped and any explicit
 * port is refused; no trailing slash, query or fragment; a folder of the site is kept (a site in a subdirectory is a different site from its host). Path segments are
 * plain characters or uppercase %XX escapes of bytes that need one, never of a separator, a control byte or an unreserved character, and are never "." or "..". At
 * most 2048 bytes. The local exception (allow_local) also accepts http, a dotted IPv4 address, a host with one label and any port, the same way the platform does in a local
 * environment.
 *
 * A local development site (is_local_host(): localhost, a name ending in .localhost, .test, .local, .internal, .ddev.site, .lndo.site or .docksal.site, a loopback, private or link-local
 * IPv4 literal, or ::1, fc00::/7 or fe80::/10 as a bracketed IPv6 literal) gets the same latitude without any operator setting, because the platform accepts it without a connection proof: http, one
 * label, an explicit port from 1 to 65535 and the IP literals. An IPv6 literal must already be in its canonical lowercase compressed form, and an IPv4-mapped one (::ffff:a.b.c.d) is refused, as
 * the platform refuses it. This list mirrors the platform's (apps/panel licensing/local-site.ts) and must change with it. A public host keeps the rules above exactly.
 *
 * The entitlement origin is only scheme://host[:port] of it; the full address is what a stored connection is bound to, so moving a site to another folder needs a new pairing.
 */
final class PlatformSite {

	public const MAX_LENGTH = 2048;

	/**
	 * The name endings of a local development host (with the dot), as the platform lists them.
	 *
	 * @var list<string>
	 */
	private const LOCAL_SUFFIXES = array( '.localhost', '.test', '.local', '.internal', '.ddev.site', '.lndo.site', '.docksal.site' );

	/**
	 * The canonical address; null when the site has none the platform would accept.
	 *
	 * @param string $home        home_url() as WordPress gives it.
	 * @param bool   $allow_local Whether the local exception is honoured.
	 */
	public static function canonical( string $home, bool $allow_local ): ?string {
		$home = trim( $home );

		if ( '' === $home || strlen( $home ) > self::MAX_LENGTH || 1 !== preg_match( '/^[\x21-\x7E]+$/D', $home ) ) {
			return null;
		}

		$parts = wp_parse_url( $home );

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		$path   = rtrim( $parts['path'] ?? '', '/' );
		$port   = $parts['port'] ?? null;
		$local  = $allow_local || self::is_local_host( $host );

		if ( ( 'https' !== $scheme && ! ( $local && 'http' === $scheme ) ) || ! self::valid_host( $host, $local ) || ! self::valid_path( $path ) ) {
			return null;
		}

		if ( null !== $port ) {
			$default = 'https' === $scheme ? 443 : 80;

			if ( $port !== $default && ! $local ) {
				return null;
			}

			// A local host is judged by the text as well: the platform refuses a port with a leading zero, and nothing is repaired.
			if ( $local && ( $port < 1 || $port > 65535 || 1 === preg_match( '#^[A-Za-z][A-Za-z0-9+.-]*://[^/?\#]*:0[0-9]*(?:[/?\#]|$)#D', $home ) ) ) {
				return null;
			}
		}

		$suffix = null === $port || ( 'https' === $scheme ? 443 : 80 ) === $port ? '' : ':' . $port;
		$url    = $scheme . '://' . $host . $suffix . $path;

		return strlen( $url ) <= self::MAX_LENGTH ? $url : null;
	}

	/**
	 * The host-only origin of a canonical address: scheme://host[:port].
	 *
	 * @param string $url A canonical address.
	 */
	public static function origin( string $url ): ?string {
		return 1 === preg_match( '#^(https?://(?:[a-z0-9.-]+|\[[0-9a-f:]+\])(?::[0-9]{1,5})?)(?:/|$)#D', $url, $match ) ? $match[1] : null;
	}

	/**
	 * Whether the authority of a canonical address (or of an expected Host header) ends with an explicit port. The colons of a bracketed IPv6 address are not a port: only digits after the
	 * last colon, with nothing after them, are.
	 *
	 * @param string $authority The host with its port, as authority() gives it.
	 */
	public static function has_port( string $authority ): bool {
		return 1 === preg_match( '/^(?:\[[0-9a-f:]+\]|[a-z0-9.-]+):[0-9]{1,5}$/D', $authority );
	}

	/**
	 * Whether a host (as wp_parse_url() gives it, a bracketed IPv6 literal with its brackets) is a local development host. This is the list of the platform
	 * (apps/panel licensing/local-site.ts isLocalHost()) and nothing else: localhost, a name ending in a local suffix, or an IP literal in a loopback, private or link-local range. An IPv4-mapped
	 * IPv6 literal is never local here: the platform refuses those spellings as a site address.
	 *
	 * @param string $host The host.
	 */
	public static function is_local_host( string $host ): bool {
		$name = strtolower( $host );

		if ( str_starts_with( $name, '[' ) ) {
			return str_ends_with( $name, ']' ) && self::is_local_ipv6( substr( $name, 1, -1 ) );
		}

		if ( 1 === preg_match( '/^[0-9.]+$/D', $name ) ) {
			return self::is_local_ipv4( $name );
		}

		if ( 'localhost' === $name ) {
			return true;
		}

		foreach ( self::LOCAL_SUFFIXES as $suffix ) {
			if ( str_ends_with( $name, $suffix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether text is a loopback (127/8), private (10/8, 172.16/12, 192.168/16) or link-local (169.254/16) IPv4 address.
	 *
	 * @param string $address The text.
	 */
	private static function is_local_ipv4( string $address ): bool {
		if ( false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return false;
		}

		$octets = array_map( 'intval', explode( '.', $address ) );

		return 127 === $octets[0] || 10 === $octets[0] || ( 172 === $octets[0] && $octets[1] >= 16 && $octets[1] <= 31 ) || ( 192 === $octets[0] && 168 === $octets[1] ) || ( 169 === $octets[0] && 254 === $octets[1] );
	}

	/**
	 * Whether text is an IPv6 address in the canonical lowercase compressed form (what inet_ntop() writes) that is ::1, in fc00::/7 or in fe80::/10. The IPv4-mapped range is not accepted.
	 *
	 * @param string $address The text between the brackets.
	 */
	private static function is_local_ipv6( string $address ): bool {
		if ( false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return false;
		}

		$packed = inet_pton( $address );

		if ( false === $packed || 16 !== strlen( $packed ) || inet_ntop( $packed ) !== $address ) {
			return false;
		}

		$first  = ord( $packed[0] );
		$second = ord( $packed[1] );

		return "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\1" === $packed || 0xFC === ( $first & 0xFE ) || ( 0xFE === $first && 0x80 === ( $second & 0xC0 ) );
	}

	/**
	 * The host (with its explicit port) of a canonical address.
	 *
	 * @param string $url A canonical address.
	 */
	public static function authority( string $url ): ?string {
		$origin = self::origin( $url );

		return null === $origin ? null : substr( $origin, (int) strpos( $origin, '://' ) + 3 );
	}

	/**
	 * Whether a host is acceptable.
	 *
	 * @param string $host  The lowercase host.
	 * @param bool   $local Whether the local latitude applies (the operator exception or a local development host).
	 */
	private static function valid_host( string $host, bool $local ): bool {
		if ( '' === $host || strlen( $host ) > 253 ) {
			return false;
		}

		if ( str_starts_with( $host, '[' ) ) {
			// An IPv6 literal is only for a local development host, in its canonical spelling and never IPv4-mapped (is_local_host() checks all three).
			return self::is_local_host( $host );
		}

		if ( 1 === preg_match( '/^[0-9.]+$/D', $host ) ) {
			return $local && false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
		}

		$labels = explode( '.', $host );

		if ( count( $labels ) < 2 && ! $local ) {
			return false;
		}

		foreach ( $labels as $label ) {
			if ( 1 !== preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label ) ) {
				return false;
			}
		}

		return 1 !== preg_match( '/^[0-9]+$/D', $labels[ count( $labels ) - 1 ] );
	}

	/**
	 * Whether a path (without its trailing slash) is canonical.
	 *
	 * @param string $path The path, '' for the root.
	 */
	private static function valid_path( string $path ): bool {
		if ( '' === $path ) {
			return true;
		}

		if ( 1 !== preg_match( '#^(?:/[A-Za-z0-9._~%-]+)+$#D', $path ) ) {
			return false;
		}

		foreach ( explode( '/', substr( $path, 1 ) ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return false;
			}

			if ( false !== preg_match_all( '/%(.{0,2})/', $segment, $escapes ) ) {
				foreach ( $escapes[1] as $hex ) {
					if ( 1 !== preg_match( '/^[0-9A-F]{2}$/D', $hex ) ) {
						return false;
					}

					$byte = (int) hexdec( $hex );
					$char = chr( $byte );

					if ( $byte < 0x20 || 0x7F === $byte || '/' === $char || '\\' === $char || 1 === preg_match( '/^[A-Za-z0-9._~-]$/D', $char ) ) {
						return false;
					}
				}
			}
		}

		return true;
	}
}
