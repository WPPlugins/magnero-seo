<?php
/**
 * The installation scope the secret store is bound to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * The text that says which installation a key and a ciphertext belong to: the blog ID and the canonical origin the site is configured with
 * (the "home" setting). The origin is lower-case scheme and host, the port unless it is the default one of the scheme, and the path without a
 * trailing slash; a query, a fragment and anything before an "@" are not part of it. It is a pure function of the two values it is given, so it
 * can be proved without WordPress, and the caller must hand it the configured value, never a value taken from the request (a forged Host header
 * must not be able to change what the vault opens under).
 */
final class Scope {

	/**
	 * The scope of an installation.
	 *
	 * @param int    $site The ID of the site (the blog of a network).
	 * @param string $home The configured home address.
	 */
	public static function of( int $site, string $home ): string {
		$home = trim( $home );

		if ( 1 !== preg_match( '#^(https?)://([^/:?\#@\s]{1,253})(?::([0-9]{1,5}))?(/[^?\#\s]*)?(?:[?\#].*)?$#i', $home, $parts ) ) {
			// Not an address this can read: still deterministic, and still different for every different text.
			return $site . '|?' . hash( 'sha256', $home );
		}

		$scheme = strtolower( $parts[1] );
		$port   = $parts[3] ?? '';
		$port   = ( 'http' === $scheme && '80' === $port ) || ( 'https' === $scheme && '443' === $port ) ? '' : $port;
		$path   = rtrim( $parts[4] ?? '', '/' );

		return $site . '|' . $scheme . '://' . strtolower( $parts[2] ) . ( '' === $port ? '' : ':' . $port ) . $path;
	}
}
