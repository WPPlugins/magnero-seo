<?php
/**
 * Minimal autoloader for the MagneroSEO namespace (no Composer needed at runtime).
 *
 * Namespace folders keep their case under src/. The last name segment is the file, named the WordPress way:
 * class-<name>.php, interface-<name>.php or trait-<name>.php, all lowercase with underscores as hyphens.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'MagneroSEO\\';

		if ( strncmp( $class_name, $prefix, strlen( $prefix ) ) !== 0 ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );

		// Only plain class-name characters may reach the filesystem.
		if ( '' === $relative || preg_match( '/^[A-Za-z0-9_\\\\]+$/', $relative ) !== 1 ) {
			return;
		}

		$segments = explode( '\\', $relative );
		$name     = strtolower( str_replace( '_', '-', array_pop( $segments ) ) );
		$folder   = implode( '/', array_merge( array( __DIR__ . '/src' ), $segments ) );

		foreach ( array( 'class-', 'interface-', 'trait-' ) as $kind ) {
			$file = $folder . '/' . $kind . $name . '.php';

			if ( is_file( $file ) ) {
				require_once $file;

				return;
			}
		}
	}
);
