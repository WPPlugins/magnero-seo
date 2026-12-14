<?php
/**
 * Authenticated encryption of one secret document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * XChaCha20-Poly1305 (libsodium's IETF AEAD) over one text, with the address of the ciphertext bound in as associated data: a ciphertext that was
 * moved to another row, another revision or another key id does not open. The key is 32 bytes, the nonce 24 random bytes per message and never
 * reused. sodium is the PHP extension, or the sodium_compat that WordPress loads when the extension is missing; available() says whether either one
 * has the functions. Nothing here throws on a bad ciphertext: open() answers null, and the caller decides what "locked" means.
 */
final class Cipher {

	/**
	 * Bytes of the key.
	 */
	public const KEY_BYTES = 32;

	/**
	 * Whether the functions of the cipher exist in this PHP.
	 */
	public static function available(): bool {
		return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			&& function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' )
			&& defined( 'SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES' )
			&& defined( 'SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES' );
	}

	/**
	 * Encrypts a text.
	 *
	 * @param string $plain     The text.
	 * @param string $key       The 32-byte key.
	 * @param string $aad       The associated data that must be given again to open it.
	 * @param string $nonce     The 24 bytes of the nonce; empty makes a fresh random one (a fixed one is for tests only).
	 * @return array{n: string, c: string}|null The nonce and the ciphertext as hexadecimal text, null when the cipher is not available or the key is wrong.
	 */
	public static function seal( #[\SensitiveParameter] string $plain, #[\SensitiveParameter] string $key, string $aad, string $nonce = '' ): ?array {
		if ( ! self::available() || self::KEY_BYTES !== strlen( $key ) ) {
			return null;
		}

		$nonce = '' === $nonce ? random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES ) : $nonce;

		if ( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES !== strlen( $nonce ) ) {
			return null;
		}

		return array(
			'n' => bin2hex( $nonce ),
			'c' => bin2hex( sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plain, $aad, $nonce, $key ) ),
		);
	}

	/**
	 * Decrypts a text.
	 *
	 * @param string $nonce The nonce, hexadecimal.
	 * @param string $c     The ciphertext, hexadecimal.
	 * @param string $key   The 32-byte key.
	 * @param string $aad   The associated data the text was sealed with.
	 * @return string|null The text, null when anything is wrong: the key, the nonce, the ciphertext, the associated data or a single changed bit.
	 */
	public static function open( string $nonce, string $c, #[\SensitiveParameter] string $key, string $aad ): ?string {
		if ( ! self::available() || self::KEY_BYTES !== strlen( $key ) || 1 !== preg_match( '/^[0-9a-f]{48}$/D', $nonce ) || 1 !== preg_match( '/^[0-9a-f]+$/D', $c ) || 0 !== strlen( $c ) % 2 || strlen( $c ) < 32 || strlen( $c ) > 524288 ) {
			return null;
		}

		$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( (string) hex2bin( $c ), $aad, (string) hex2bin( $nonce ), $key );

		return is_string( $plain ) ? $plain : null;
	}
}
