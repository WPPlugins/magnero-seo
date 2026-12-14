<?php
/**
 * The IndexNow key: its shape, its file name and the reference the route uses to recognise it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

/**
 * Pure rules about the key. A key is 8 to 128 characters of ASCII letters, digits and hyphens (IndexNow documentation); this product only ever
 * generates one itself, from 16 random bytes (32 hexadecimal characters), and never accepts one from a person or a tool.
 *
 * The key is public by design while it is served: IndexNow proves that the site owner controls the host by fetching a text file whose name is the
 * key and whose body is the key, so anyone who asks for that exact address gets it. It is still never put into a status, a notice, a log, a history
 * row or an error text, and it is stored encrypted: what the site keeps private is the link between "this key" and "this site's settings", not the
 * file it serves. The reference (a hash of the key) is what the plain configuration keeps, so the route can tell a request for the key file from any
 * other ".txt" request without decrypting anything, and so a changed key is noticed.
 */
final class Key {

	/**
	 * The shape of a key.
	 */
	private const PATTERN = '/\A[A-Za-z0-9-]{8,128}\z/';

	/**
	 * Whether a value is a key of the allowed shape.
	 *
	 * @param mixed $key The value.
	 */
	public static function is_valid( mixed $key ): bool {
		return is_string( $key ) && 1 === preg_match( self::PATTERN, $key );
	}

	/**
	 * A key from random bytes: exactly KEY_BYTES of them, as lower-case hexadecimal text; null for any other length.
	 *
	 * @param string $bytes The random bytes.
	 */
	public static function from_bytes( #[\SensitiveParameter] string $bytes ): ?string {
		return Limits::KEY_BYTES === strlen( $bytes ) ? bin2hex( $bytes ) : null;
	}

	/**
	 * The reference of a key: 64 hexadecimal characters that cannot be turned back into the key by guessing (the key has 128 random bits).
	 *
	 * @param string $key The key.
	 */
	public static function ref( #[\SensitiveParameter] string $key ): string {
		return hash( 'sha256', 'magneroseo-indexnow-ref|' . $key );
	}

	/**
	 * Whether a reference has the shape ref() gives.
	 *
	 * @param mixed $ref The value.
	 */
	public static function is_ref( mixed $ref ): bool {
		return is_string( $ref ) && 1 === preg_match( '/\A[0-9a-f]{64}\z/', $ref );
	}

	/**
	 * The name of the key file.
	 *
	 * @param string $key The key.
	 */
	public static function file_name( #[\SensitiveParameter] string $key ): string {
		return $key . '.txt';
	}

	/**
	 * The key a request path asks for, null when the path is not exactly "<home path><key>.txt". The comparison is on the raw bytes: nothing is
	 * decoded, repaired or case-folded, so "/KEY.txt", "/a/../KEY.txt" and "/KEY.txt/" are not key requests.
	 *
	 * @param string $path      The request path, without the query string.
	 * @param string $home_path The home path with both slashes: "/" or "/blog/".
	 */
	public static function candidate( string $path, string $home_path ): ?string {
		if ( ! str_starts_with( $path, $home_path ) ) {
			return null;
		}

		$rest = substr( $path, strlen( $home_path ) );

		if ( 1 !== preg_match( '/\A([A-Za-z0-9-]{8,128})\.txt\z/', $rest, $found ) ) {
			return null;
		}

		return $found[1];
	}
}
