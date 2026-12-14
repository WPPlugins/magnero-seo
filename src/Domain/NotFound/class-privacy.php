<?php
/**
 * Privacy filter of the 404 monitor: paths that may carry personal data or a secret are never recorded.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\NotFound;

/**
 * Whether a request path may carry personal data or a secret, per segment after one round of percent decoding: an "@"; a segment over 96 bytes; a
 * UUID, a hexadecimal digest of 20 or more characters, a number of 12 or more digits; a JSON Web Token; a token of 24 or more characters holding a
 * digit, a lower case and an upper case letter. Deliberately cautious (a harmless path may be dropped); it lowers the chance of storing private data,
 * it does not guarantee that a stored path holds none. Pure.
 */
final class Privacy {

	/**
	 * The longest segment, in bytes, that is still read as a slug.
	 */
	public const SEGMENT_MAX_BYTES = 96;

	/**
	 * The characters of a token.
	 */
	private const TOKEN_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

	/**
	 * Whether the path may hold personal data or a secret.
	 *
	 * @param string $path A request path, with or without its percent escapes decoded, without its query.
	 */
	public static function is_sensitive( string $path ): bool {
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}

			$text = rawurldecode( $segment );

			if ( strlen( $text ) > self::SEGMENT_MAX_BYTES || str_contains( $text, '@' ) || self::is_token( $text ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether one decoded segment looks like an identifier that is not a slug.
	 *
	 * @param string $text One decoded segment.
	 */
	private static function is_token( string $text ): bool {
		$length = strlen( $text );

		if ( 1 === preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/Di', $text ) || 1 === preg_match( '/\A[0-9a-f]{20,}\z/Di', $text ) || 1 === preg_match( '/\A[0-9]{12,}\z/D', $text ) ) {
			return true;
		}

		if ( 1 === preg_match( '/\Aeyj[A-Za-z0-9_-]{4,}\.[A-Za-z0-9_-]{4,}\.[A-Za-z0-9_-]*\z/Di', $text ) ) {
			return true;
		}

		if ( $length < 24 || strspn( $text, self::TOKEN_BYTES ) !== $length ) {
			return false;
		}

		return 1 === preg_match( '/[0-9]/', $text ) && 1 === preg_match( '/[a-z]/', $text ) && 1 === preg_match( '/[A-Z]/', $text );
	}
}
