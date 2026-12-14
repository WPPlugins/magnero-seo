<?php
/**
 * The address of the site, as text.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use InvalidArgumentException;

/**
 * Pure rules about the home address of the site: its base for building addresses and whether another address is on the same origin. The home address
 * comes from the caller (home_url( '/' ) in WordPress); the Host header, the site address of the core installation and the file system are never
 * read here. A home address has to be an absolute http or https address without credentials.
 */
final class Site {

	/**
	 * The base of the site for building addresses: scheme, host, port as given, the home path, and a trailing slash. A query and a fragment of the
	 * home address are dropped.
	 *
	 * @param string $home_url The absolute home address, for example https://example.com:8443/blog/ .
	 * @throws InvalidArgumentException When it is not an absolute http or https address without credentials.
	 */
	public static function base( string $home_url ): string {
		$matches = array();

		if ( 1 !== preg_match( '~\A(https?://[^/?#@]+)(/[^?#]*)?(?:\?[^#]*)?(?:\#.*)?\z~i', $home_url, $matches ) ) {
			$error = new InvalidArgumentException( 'The home address must be an absolute http or https address without credentials.' );

			throw $error;
		}

		$path = trim( $matches[2] ?? '', '/' );

		return $matches[1] . '/' . ( '' === $path ? '' : $path . '/' );
	}

	/**
	 * The origin of an absolute http or https address: the scheme and the host in lower case and the effective port. Null when the text is not shaped
	 * like one (credentials, a port that is not a number, no host).
	 *
	 * @param string $url The address.
	 * @return array{scheme: string, host: string, port: int}|null
	 */
	public static function origin( string $url ): ?array {
		$matches = array();

		if ( 1 !== preg_match( '~\A(https?)://([^/?#]+)~i', $url, $matches ) ) {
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
		$port   = 'https' === $scheme ? 443 : 80;

		if ( '' !== $port_text ) {
			$port = (int) $port_text;
		}

		return array(
			'scheme' => $scheme,
			'host'   => mb_strtolower( $host, 'UTF-8' ),
			'port'   => $port,
		);
	}

	/**
	 * Whether an address is on the origin of the home address (the same scheme, host and effective port).
	 *
	 * @param string $home_url The absolute home address.
	 * @param string $url      The address to judge.
	 */
	public static function admits( string $home_url, string $url ): bool {
		$home = self::origin( $home_url );
		$page = self::origin( $url );

		return null !== $home && null !== $page && $home === $page;
	}
}
