<?php
/**
 * Reads the key material of the secret store from the server.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections;

use MagneroSEO\Domain\Connections\KeyMaterial;
use MagneroSEO\Domain\Connections\Scope;

/**
 * Gathers what KeyMaterial derives the key from, and nothing from the database: the explicit key (the constant MAGNERO_SEO_SECRET_KEY, else the
 * environment variable of the same name) and the six salt constants of wp-config.php. The salts WordPress writes into the options table when
 * wp-config.php has none are never read here: the secret store must not be openable by whoever can read the database.
 */
final class KeySource {

	/**
	 * The name of the explicit key, as a constant and as an environment variable.
	 */
	public const EXPLICIT = 'MAGNERO_SEO_SECRET_KEY';

	/**
	 * The six salt constants, in the fixed order KeyMaterial derives from.
	 */
	public const SALTS = array( 'AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT', 'NONCE_KEY', 'NONCE_SALT' );

	/**
	 * The installation the key and the ciphertext belong to: the blog ID and the canonical origin the site is configured with (see Scope). The
	 * origin is the "home" setting (which WP_HOME overrides), read from the options and never from the request, so a forged Host header cannot change
	 * it; and it is not the blog ID alone, because two independent installations are both "blog 1".
	 *
	 * @param int $site The ID of the site (the blog of a network).
	 */
	public function scope( int $site ): string {
		return Scope::of( $site, (string) get_option( 'home', '' ) );
	}

	/**
	 * The key material of this server for one installation.
	 *
	 * @param string $scope The installation (scope()).
	 */
	public function material( string $scope ): KeyMaterial {
		$explicit = defined( self::EXPLICIT ) ? constant( self::EXPLICIT ) : getenv( self::EXPLICIT );
		$salts    = array();

		foreach ( self::SALTS as $name ) {
			$value   = defined( $name ) ? constant( $name ) : '';
			$salts[] = is_string( $value ) ? $value : '';
		}

		return new KeyMaterial( is_string( $explicit ) ? $explicit : null, $salts, $scope );
	}
}
