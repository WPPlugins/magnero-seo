<?php
/**
 * The fingerprint of a body: what a preview, a journal and a rollback compare against.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

/**
 * SHA-256 of the exact bytes of a post body, written as 64 lower-case hex digits. A fingerprint says "this exact text"; it is
 * never a lock. The write itself is guarded by comparing the stored bytes (see ContentWriter), and the fingerprint only lets a
 * screen, a tool and a journal talk about a body without carrying it.
 */
final class Fingerprint {

	/**
	 * The fingerprint of a text.
	 *
	 * @param string $content The exact bytes.
	 */
	public static function of( string $content ): string {
		return hash( 'sha256', $content );
	}

	/**
	 * Whether a value is a fingerprint.
	 *
	 * @param mixed $value Any value.
	 */
	public static function is_valid( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{64}$/D', $value );
	}

	/**
	 * The short form that is shown and that confirmations carry: the first 32 digits of a fingerprint.
	 *
	 * @param string $fingerprint A fingerprint.
	 */
	public static function short( string $fingerprint ): string {
		return substr( $fingerprint, 0, 32 );
	}
}
