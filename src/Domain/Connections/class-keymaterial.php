<?php
/**
 * The key of the secret store and where it comes from.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * The encryption key of the secret store, derived from the one of two places that are not the database: an explicit key (a constant or an
 * environment variable of the server) or the six salts of wp-config.php. The explicit key wins when it is given (and when it is set but too short there is no key at all, never a quiet switch to the salts). A salt that is empty, still the
 * placeholder of the sample configuration or shorter than 32 characters counts as missing, and one missing salt means no salt key at all: the
 * salts WordPress makes up and keeps in the options table when wp-config.php has none are never used, because a key stored in the same database
 * as the ciphertext protects nothing. With neither place usable there is no key and the store stays locked; nothing is invented.
 *
 * The key is bound to the installation by a scope text the caller gives (the blog ID of a network and the canonical origin the site is configured
 * with, never the Host header of a request): the same salts, which a network shares, give every blog its own key, and the same explicit key or
 * copied salts give two independent installations (both "blog 1") their own keys, because their configured origins differ. A ciphertext copied to
 * another blog or another origin therefore does not open there (it reads as stored under another key), and a site whose configured origin changes
 * finds its old secrets locked until they are explicitly reset.
 *
 * The key and the material are never shown: key() is the only way to the key, and id() is a short fingerprint of it that tells a changed key from
 * a damaged ciphertext. The key is derived with a keyed BLAKE2b under a fixed context, so the same material always gives the same key.
 */
final class KeyMaterial {

	/**
	 * The key came from the explicit key.
	 */
	public const ENVIRONMENT = 'environment';

	/**
	 * The key came from the salts of wp-config.php.
	 */
	public const WP_CONFIG = 'wp_config';

	/**
	 * Neither place gave a usable key.
	 */
	public const NONE = 'none';

	/**
	 * Fewest characters of an explicit key and of a salt.
	 */
	public const MIN_LENGTH = 32;

	/**
	 * Number of salts the salt key needs.
	 */
	public const SALT_COUNT = 6;

	/**
	 * The text of an unedited wp-config-sample.php.
	 */
	private const PLACEHOLDER = 'put your unique phrase here';

	/**
	 * The derived key, null without a usable source.
	 *
	 * @var string|null
	 */
	private readonly ?string $key;

	/**
	 * Where the key came from: ENVIRONMENT, WP_CONFIG or NONE.
	 *
	 * @var string
	 */
	private readonly string $source;

	/**
	 * Why an explicit key was refused ("short"), an empty text otherwise.
	 *
	 * @var string
	 */
	private readonly string $problem;

	/**
	 * Derives the key.
	 *
	 * @param string|null $explicit The explicit key, null when none is given.
	 * @param string[]    $salts    The six salts of wp-config.php in a fixed order; an unset one is an empty text.
	 * @param string      $scope    The installation the key belongs to: the blog ID and the configured origin (see KeySource::scope()).
	 */
	public function __construct( #[\SensitiveParameter] ?string $explicit, #[\SensitiveParameter] array $salts, string $scope ) {
		$key     = null;
		$source  = self::NONE;
		$problem = '';

		if ( Cipher::available() && function_exists( 'sodium_crypto_generichash' ) ) {
			if ( null !== $explicit && '' !== $explicit ) {
				if ( strlen( $explicit ) >= self::MIN_LENGTH ) {
					$key    = self::derive( 'explicit', $explicit, $scope );
					$source = self::ENVIRONMENT;
				} else {
					$problem = 'short';
				}
			}

			// An explicit key that is set but too short is a mistake to fix, not a reason to quietly use another key.
			if ( null === $key && '' === $problem && self::SALT_COUNT === count( $salts ) && array() === array_filter( $salts, static fn ( string $salt ): bool => ! self::strong( $salt ) ) ) {
				$key    = self::derive( 'salts', implode( "\0", $salts ), $scope );
				$source = self::WP_CONFIG;
			}
		}

		$this->key     = $key;
		$this->source  = $source;
		$this->problem = $problem;
	}

	/**
	 * The 32-byte key, null without a usable source.
	 */
	public function key(): ?string {
		return $this->key;
	}

	/**
	 * Whether there is a key.
	 */
	public function usable(): bool {
		return null !== $this->key;
	}

	/**
	 * Where the key came from: ENVIRONMENT, WP_CONFIG or NONE.
	 */
	public function source(): string {
		return $this->source;
	}

	/**
	 * Why an explicit key was set aside, an empty text when it was not.
	 */
	public function problem(): string {
		return $this->problem;
	}

	/**
	 * A fingerprint of the key: 16 hexadecimal characters that cannot be turned back into the key; an empty text without a key.
	 */
	public function id(): string {
		return null === $this->key ? '' : substr( bin2hex( sodium_crypto_generichash( 'fingerprint', $this->key, 16 ) ), 0, 16 );
	}

	/**
	 * Whether a salt is a real one.
	 *
	 * @param string $salt The salt.
	 */
	private static function strong( string $salt ): bool {
		return strlen( $salt ) >= self::MIN_LENGTH && self::PLACEHOLDER !== strtolower( trim( $salt ) );
	}

	/**
	 * Derives the key of one source under its own context, so the two sources never give the same key for the same text.
	 *
	 * @param string $purpose  The source.
	 * @param string $material The text it gave.
	 * @param string $scope    The installation.
	 */
	private static function derive( string $purpose, #[\SensitiveParameter] string $material, string $scope ): string {
		return sodium_crypto_generichash( $scope . "\0" . $material, 'magneroseo/connections/vault/v1/' . $purpose, Cipher::KEY_BYTES );
	}
}
