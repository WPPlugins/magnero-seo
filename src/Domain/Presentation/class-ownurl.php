<?php
/**
 * Strict reader of an address that must be an address of this very site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Presentation;

/**
 * Reads ONE bounded http(s) address and says whether it is an address of the site whose home address is given, and what its path and query are. Pure: no WordPress call,
 * no state, nothing is requested and nothing is resolved; the address is only taken apart and judged.
 *
 * What is refused (the reason is one fixed word of Reason, never a message): an empty or longer than Limits::URL_BYTES address, invalid UTF-8, any control, space,
 * format or separator character, a backslash and the characters that break out of an attribute or a script; anything that is not an absolute http or https address
 * (a protocol-relative address included); userinfo; an IP literal in brackets; a host that is not plain ASCII (a punycode host is plain ASCII), has an empty label, ends in a dot or is
 * a number in any form but four canonical decimal parts; a port that is empty, has a leading zero or is above 65535; a path with an empty segment, a dot segment, an encoded slash
 * or backslash, an encoded control character, a double encoding (an encoded percent sign) or a percent sign that is not followed by two hexadecimal digits; more segments,
 * longer segments, more arguments or longer arguments than Limits allows; a query that is not name=value pairs of a lowercase name (an array syntax, a repeated name, an empty pair,
 * a plus sign). A fragment is dropped and noted ("fragment_ignored"): it never reaches a server.
 *
 * Same site means the same scheme, the same host (compared in lower case) and the same effective port (the port the address names, or the default of its scheme), and a path that
 * is the home path or below it: another scheme, host, port or a path outside the home path is FOREIGN_ORIGIN, whatever the rest says. An address below the home path that names an
 * admin, login, REST, content or other internal file is INTERNAL_PATH; one that carries a preview argument is PREVIEW_URL; "rest_route" is INTERNAL_PATH.
 *
 * The result holds the path below the home path as decoded segments (one decoding, valid UTF-8), whether it ended with a slash and the query as a map; it holds nothing the
 * caller could use as an address to request.
 */
final class OwnUrl {

	/**
	 * The query arguments that ask for a preview.
	 */
	private const PREVIEW_ARGS = array( 'preview', 'preview_id', 'preview_nonce' );

	/**
	 * Files below the home path that are never a page of the site.
	 */
	private const INTERNAL_FILES = array( 'xmlrpc.php', 'robots.txt', 'favicon.ico', 'wp-login.php' );

	/**
	 * Reads an address.
	 *
	 * @param string $url  The address as given.
	 * @param string $home The home address of the site (home_url( '/' )), trusted.
	 * @return array{ok: bool, reason: string, segments: list<string>, trailing_slash: bool, query: array<string, string>, notes: list<string>}
	 */
	public static function parse( string $url, string $home ): array {
		if ( '' === $url || strlen( $url ) > Limits::URL_BYTES || ! mb_check_encoding( $url, 'UTF-8' ) ) {
			return self::refused( Reason::INVALID_URL );
		}

		// ASCII control and space characters, the DEL byte, a backslash and the characters that break out of an attribute or a script; then the Unicode ones.
		if ( 1 === preg_match( '/[\x00-\x20\x7F<>"`{}|^\\\\]/', $url ) || 1 === preg_match( '/[\p{Cc}\p{Cf}\p{Z}]/u', $url ) ) {
			return self::refused( Reason::INVALID_URL );
		}

		$given = self::split( $url );
		$own   = self::split( $home );

		if ( null === $given ) {
			return self::refused( Reason::INVALID_URL );
		}

		if ( null === $own ) {
			return self::refused( Reason::UNAVAILABLE );
		}

		if ( $given['scheme'] !== $own['scheme'] || $given['host'] !== $own['host'] || $given['port'] !== $own['port'] ) {
			return self::refused( Reason::FOREIGN_ORIGIN );
		}

		$home_path = rtrim( $own['path'], '/' );
		$path      = '' === $given['path'] ? '/' : $given['path'];

		if ( '' !== $home_path && $path !== $home_path && ! str_starts_with( $path, $home_path . '/' ) ) {
			return self::refused( Reason::FOREIGN_ORIGIN );
		}

		$relative = substr( $path, strlen( $home_path ) );

		if ( str_contains( $relative, '//' ) ) {
			return self::refused( Reason::INVALID_URL );
		}

		$segments = self::segments( $relative );

		if ( null === $segments ) {
			return self::refused( Reason::INVALID_URL );
		}

		if ( array() !== $segments && self::is_internal( $segments[0] ) ) {
			return self::refused( Reason::INTERNAL_PATH );
		}

		$query = self::query( $given['query'] );

		if ( is_string( $query ) ) {
			return self::refused( $query );
		}

		return array(
			'ok'             => true,
			'reason'         => '',
			'segments'       => $segments,
			'trailing_slash' => '' === $relative || str_ends_with( $relative, '/' ),
			'query'          => $query,
			'notes'          => $given['fragment'] ? array( 'fragment_ignored' ) : array(),
		);
	}

	/**
	 * The segments of a path below the home path, decoded once, or null when the path is not acceptable.
	 *
	 * @param string $relative The path below the home path: empty, or starting with a slash.
	 * @return list<string>|null
	 */
	private static function segments( string $relative ): ?array {
		$trimmed = trim( $relative, '/' );

		if ( '' === $trimmed ) {
			return array();
		}

		$parts = explode( '/', $trimmed );

		if ( count( $parts ) > Limits::PATH_SEGMENTS ) {
			return null;
		}

		$segments = array();

		foreach ( $parts as $part ) {
			if ( '' === $part || strlen( $part ) > Limits::SEGMENT_BYTES ) {
				return null;
			}

			$decoded = self::decode( $part, false );

			if ( null === $decoded || '.' === $decoded || '..' === $decoded ) {
				return null;
			}

			$segments[] = $decoded;
		}

		return $segments;
	}

	/**
	 * Whether the first segment is a file or a folder of the installation and not a page of the site.
	 *
	 * @param string $first The first decoded segment below the home path.
	 */
	private static function is_internal( string $first ): bool {
		$lower = strtolower( $first );

		return str_starts_with( $lower, 'wp-' ) || in_array( $lower, self::INTERNAL_FILES, true ) || ( str_ends_with( $lower, '.php' ) && 'index.php' !== $lower );
	}

	/**
	 * The query of the address as a map of decoded values, or the reason it is refused.
	 *
	 * @param string|null $raw The query text without its question mark, null when the address has none.
	 * @return array<string, string>|string The map, or one of the reason constants.
	 */
	private static function query( ?string $raw ): array|string {
		if ( null === $raw || '' === $raw ) {
			return array();
		}

		$pairs = explode( '&', $raw );

		if ( count( $pairs ) > Limits::QUERY_ARGS ) {
			return Reason::INVALID_URL;
		}

		$query = array();

		foreach ( $pairs as $pair ) {
			if ( '' === $pair ) {
				return Reason::INVALID_URL;
			}

			$equals = strpos( $pair, '=' );
			$name   = false === $equals ? $pair : substr( $pair, 0, $equals );
			$value  = false === $equals ? '' : substr( $pair, $equals + 1 );

			if ( 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,39}\z/D', $name ) || isset( $query[ $name ] ) || strlen( $value ) > Limits::QUERY_VALUE_BYTES || str_contains( $value, '+' ) ) {
				return Reason::INVALID_URL;
			}

			$decoded = self::decode( $value, true );

			if ( null === $decoded ) {
				return Reason::INVALID_URL;
			}

			$query[ $name ] = $decoded;
		}

		if ( isset( $query['rest_route'] ) ) {
			return Reason::INTERNAL_PATH;
		}

		foreach ( self::PREVIEW_ARGS as $name ) {
			if ( isset( $query[ $name ] ) ) {
				return Reason::PREVIEW_URL;
			}
		}

		return $query;
	}

	/**
	 * Decodes one segment or one value once, strictly: every percent sign is followed by two hexadecimal digits, the result is valid UTF-8 with no control character, no
	 * backslash and no percent sign (a double encoding is refused), and a segment has no slash either.
	 *
	 * @param string $text        The text as written.
	 * @param bool   $allow_slash Whether the decoded text may hold a slash (a query value such as a category path may).
	 * @return string|null The decoded text, null when it is refused.
	 */
	private static function decode( string $text, bool $allow_slash ): ?string {
		if ( 1 === preg_match( '/%(?![0-9A-Fa-f]{2})/', $text ) ) {
			return null;
		}

		$decoded = rawurldecode( $text );

		if ( ! mb_check_encoding( $decoded, 'UTF-8' ) || str_contains( $decoded, '%' ) || str_contains( $decoded, '\\' ) ) {
			return null;
		}

		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $decoded ) || 1 === preg_match( '/[\p{Cc}\p{Cf}\p{Z}]/u', $decoded ) ) {
			return null;
		}

		if ( ! $allow_slash && str_contains( $decoded, '/' ) ) {
			return null;
		}

		return $decoded;
	}

	/**
	 * Takes an address apart: the scheme and the host in lower case, the effective port, the path, the query text and whether a fragment was there. Null when the address is
	 * not an absolute http or https address with a plain authority.
	 *
	 * @param string $url The address.
	 * @return array{scheme: string, host: string, port: int, path: string, query: string|null, fragment: bool}|null
	 */
	private static function split( string $url ): ?array {
		if ( 1 !== preg_match( '~\A(https?)://([^/?#]+)([^?#]*)(?:\?([^#]*))?(#.*)?\z~Di', $url, $found ) ) {
			return null;
		}

		$scheme = strtolower( $found[1] );

		if ( 1 !== preg_match( '~\A([a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?)(?::([0-9]{1,5}))?\z~Di', $found[2], $authority ) ) {
			return null;
		}

		$host = strtolower( $authority[1] );
		$port = $authority[2] ?? '';

		if ( str_contains( $host, '..' ) || str_contains( $host, '.-' ) || str_contains( $host, '-.' ) || ! self::is_plain_host( $host ) ) {
			return null;
		}

		if ( '' !== $port && ( str_starts_with( $port, '0' ) || (int) $port > 65535 ) ) {
			return null;
		}

		return array(
			'scheme'   => $scheme,
			'host'     => $host,
			'port'     => '' === $port ? ( 'https' === $scheme ? 443 : 80 ) : (int) $port,
			'path'     => $found[3],
			'query'    => isset( $found[4] ) && '' !== $found[4] ? $found[4] : null,
			'fragment' => isset( $found[5] ),
		);
	}

	/**
	 * Whether a host is a name or a canonical IPv4 address: a host made only of digits and dots must be exactly four decimal parts without a leading zero, each up to 255, and a
	 * host that starts like a hexadecimal number is refused, so no spelling of a number that a resolver might read as an address (a single number, a hexadecimal or an octal form) is taken.
	 *
	 * @param string $host The host in lower case.
	 */
	private static function is_plain_host( string $host ): bool {
		if ( 1 === preg_match( '/\A0x/', $host ) ) {
			return false;
		}

		if ( 1 !== preg_match( '/\A[0-9.]+\z/', $host ) ) {
			return true;
		}

		return 1 === preg_match( '/\A(?:(?:0|[1-9][0-9]{0,2})\.){3}(?:0|[1-9][0-9]{0,2})\z/', $host ) && ! in_array( true, array_map( static fn ( string $part ): bool => (int) $part > 255, explode( '.', $host ) ), true );
	}

	/**
	 * A refusal.
	 *
	 * @param string $reason One of the reason constants.
	 * @return array{ok: bool, reason: string, segments: list<string>, trailing_slash: bool, query: array<string, string>, notes: list<string>}
	 */
	private static function refused( string $reason ): array {
		return array(
			'ok'             => false,
			'reason'         => $reason,
			'segments'       => array(),
			'trailing_slash' => false,
			'query'          => array(),
			'notes'          => array(),
		);
	}
}
