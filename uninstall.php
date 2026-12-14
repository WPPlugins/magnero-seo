<?php
/**
 * Magnero SEO uninstall entry point. WordPress runs this file when the plugin is deleted from the Plugins screen
 * (or with `wp plugin uninstall`), after deactivation; deactivating never deletes any data.
 *
 * By default nothing is deleted. Data is removed only when the settings document says, with an exact true
 * "delete_data_on_uninstall", that it may be, and then only the full option names and meta keys listed in
 * MagneroSEO\Domain\OwnedData. Multisite installs are refused without touching any blog or network option.
 *
 * @package MagneroSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Only WordPress' uninstall flow (uninstall_plugin()) defines this constant; anything else that loads the file
// deletes nothing.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) || ! is_string( WP_UNINSTALL_PLUGIN ) || basename( WP_UNINSTALL_PLUGIN ) !== 'magnero-seo.php' ) {
	return;
}

// Same gate as magnero-seo.php and, like it, free of PHP 8 syntax: on an interpreter that cannot parse the plugin
// nothing is loaded and nothing is deleted.
if ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
	return;
}

require_once __DIR__ . '/autoload.php';

$magneroseo_result = ( new \MagneroSEO\Infrastructure\WordPress\Uninstaller() )->run();

/**
 * Fires when the uninstall routine has finished, with its outcome: status, reason and the registered rows that
 * remain (names from the register, never stored content).
 *
 * @param array{status: string, reason: string, remaining: list<string>} $magneroseo_result
 */
do_action( 'magneroseo_uninstall_result', $magneroseo_result );
