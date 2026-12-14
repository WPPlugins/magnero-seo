<?php
/**
 * The small cryptographic helpers of the platform connection: strict base64url, sealing of secrets at rest, and the Ed25519 signature of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Platform;

use SodiumException;
use Throwable;

/**
 * Pure helpers over libsodium; no WordPress call and no storage. Every function answers null or false when sodium cannot do what was asked: nothing here throws.
 *
 * Sealing: a secret (the private key of the site, the polling secret of one pairing) is stored as base64url of nonce plus a libsodium secretbox. The box key is derived
 * from the secret salt of the site and the id of the installation and from a purpose name, so that a stored value cannot be opened as another kind of secret, on another
 * installation, or after the salts of the site changed; in any of those cases open() answers null and the caller fails closed. Plain secrets are wiped from memory
 * after use where PHP allows it.
 */
final class PlatformCrypto {

	private const CONTEXT = "magneroseo-platform-box-v1\n";

	/**
	 * Base64url without padding.
	 *
	 * @param string $raw Raw bytes.
	 */
	public static function encode( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	/**
	 * Strict base64url (no padding, canonical) of exactly $bytes raw bytes; null for anything else.
	 *
	 * @param string $text  The encoded text.
	 * @param int    $bytes The exact length of the decoded value.
	 */
	public static function decode_exact( string $text, int $bytes ): ?string {
		if ( '' === $text || 1 !== preg_match( '/^[A-Za-z0-9_-]+$/D', $text ) ) {
			return null;
		}

		$raw = base64_decode( strtr( $text, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $text ) % 4 ) % 4 ), true );

		return is_string( $raw ) && strlen( $raw ) === $bytes && self::encode( $raw ) === $text ? $raw : null;
	}

	/**
	 * Whether every sodium function and constant that this class, the service and the verifier of the grant call exists, so that unsupported crypto is an answer ("not available") and never an Error.
	 */
	public static function available(): bool {
		$functions = array(
			'sodium_crypto_sign_keypair',
			'sodium_crypto_sign_publickey',
			'sodium_crypto_sign_secretkey',
			'sodium_crypto_sign_publickey_from_secretkey',
			'sodium_crypto_sign_detached',
			'sodium_crypto_sign_verify_detached',
			'sodium_crypto_secretbox',
			'sodium_crypto_secretbox_open',
			'sodium_crypto_generichash',
			'sodium_memzero',
			'sodium_base642bin',
			'sodium_bin2base64',
		);

		foreach ( $functions as $function ) {
			if ( ! function_exists( $function ) ) {
				return false;
			}
		}

		foreach ( array( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES', 'SODIUM_CRYPTO_SECRETBOX_MACBYTES', 'SODIUM_CRYPTO_SECRETBOX_KEYBYTES', 'SODIUM_CRYPTO_SIGN_SECRETKEYBYTES', 'SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING' ) as $constant ) {
			if ( ! defined( $constant ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A new Ed25519 key pair.
	 *
	 * @return array{public: string, secret: string}|null Raw public key (32 bytes) and raw secret key (64 bytes).
	 */
	public static function new_signing_pair(): ?array {
		if ( ! self::available() ) {
			return null;
		}

		try {
			$pair   = sodium_crypto_sign_keypair();
			$public = sodium_crypto_sign_publickey( $pair );
			$secret = sodium_crypto_sign_secretkey( $pair );
			sodium_memzero( $pair );
		} catch ( SodiumException ) {
			return null;
		}

		return array(
			'public' => $public,
			'secret' => $secret,
		);
	}

	/**
	 * Seals a secret for storage.
	 *
	 * @param string $plain    The secret.
	 * @param string $purpose  What the secret is (a fixed word).
	 * @param string $salt     The secret salt of the site.
	 * @param string $instance The installation id.
	 */
	public static function seal( string $plain, string $purpose, string $salt, string $instance ): ?string {
		$key = self::box_key( $purpose, $salt, $instance );

		if ( null === $key ) {
			return null;
		}

		try {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$sealed = self::encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) );
			sodium_memzero( $key );

			return $sealed;
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Opens a sealed secret; null when it cannot be opened (damaged, another purpose, another installation, or other salts).
	 *
	 * @param string $sealed   The stored text.
	 * @param string $purpose  What the secret is.
	 * @param string $salt     The secret salt of the site.
	 * @param string $instance The installation id.
	 */
	public static function open( string $sealed, string $purpose, string $salt, string $instance ): ?string {
		$key = self::box_key( $purpose, $salt, $instance );

		if ( null === $key || 1 !== preg_match( '/^[A-Za-z0-9_-]{40,200}$/D', $sealed ) ) {
			return null;
		}

		$raw = base64_decode( strtr( $sealed, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $sealed ) % 4 ) % 4 ), true );

		if ( ! is_string( $raw ) || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}

		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
			sodium_memzero( $key );
		} catch ( SodiumException ) {
			return null;
		}

		return is_string( $plain ) ? $plain : null;
	}

	/**
	 * The detached Ed25519 signature of a message, base64url.
	 *
	 * @param string $message The bytes to sign.
	 * @param string $secret  The raw 64 byte secret key.
	 */
	public static function sign( string $message, string $secret ): ?string {
		if ( ! self::available() || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
			return null;
		}

		try {
			return self::encode( sodium_crypto_sign_detached( $message, $secret ) );
		} catch ( SodiumException ) {
			return null;
		}
	}

	/**
	 * Whether a raw secret key is the pair of a raw public key (the key of the site is used only while it is whole).
	 *
	 * @param string $secret The raw secret key.
	 * @param string $public The raw public key.
	 */
	public static function is_pair( string $secret, string $public ): bool {
		if ( ! self::available() || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
			return false;
		}

		try {
			return hash_equals( $public, sodium_crypto_sign_publickey_from_secretkey( $secret ) );
		} catch ( SodiumException ) {
			return false;
		}
	}

	/**
	 * The box key of one purpose.
	 *
	 * @param string $purpose  What the secret is.
	 * @param string $salt     The secret salt of the site.
	 * @param string $instance The installation id.
	 */
	private static function box_key( string $purpose, string $salt, string $instance ): ?string {
		if ( ! self::available() || strlen( $salt ) < 16 || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $instance ) || 1 !== preg_match( '/^[a-z_]{1,24}$/D', $purpose ) ) {
			return null;
		}

		try {
			return sodium_crypto_generichash( self::CONTEXT . $purpose . "\n" . $instance, sodium_crypto_generichash( $salt, '', 32 ), SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
		} catch ( SodiumException ) {
			return null;
		}
	}
}
