<?php
/**
 * What the server can tell about the consent source, and what it cannot.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Tracking;

/**
 * A read-only look at the consent source for the screens and the tools (never for a decision about a visitor). The consent source of this build is the WP Consent API together with a consent management plugin that reports
 * through it. The server can say two things only: whether the API's PHP functions exist in this request ("api_present" or "api_missing") and which version of the API plugin is active (read from the header of its main
 * file, null when it cannot be found or read). It CANNOT say that a consent management plugin is installed, working, or that any visitor consented: whether a
 * visitor allowed a category is a fact of that visitor's browser, read there, and a page the server renders may be served from a cache to anybody. So the state of the consent management plugin is always reported as
 * "unproven", and so is the type the API declares for the site ("site_type" is the answer of the API's PHP function in this request; a plugin that decides the type per visitor decides it again in the browser, and nothing
 * on the page ever uses this value).
 *
 * The file of the API plugin is looked up by the base name "wp-consent-api.php" among the active plugins; a copy that is installed under another file name is not found (the version is then null; nothing else changes).
 * The contract of the browser side was read from version 2.1.0 of the API (the directory version and the header of its main file on 13 October 2026); no other version, and no consent management plugin, has been run against
 * it, and the registration filters of the API ("wp_consent_api_registered_<plugin>") are a declaration of compliance by a plugin, not proof that a consent management plugin works, so they are not read.
 */
final class ConsentProbe {

	/**
	 * The states of the API.
	 */
	public const API_PRESENT = 'api_present';
	public const API_MISSING = 'api_missing';

	/**
	 * The base name of the main file of the API plugin.
	 */
	private const MAIN_FILE = 'wp-consent-api.php';

	/**
	 * What the server can say.
	 *
	 * @return array{source: string, api: string, version: string|null, site_type: string, cmp: string}
	 */
	public function read(): array {
		$present = function_exists( 'wp_has_consent' ) && function_exists( 'wp_get_consent_type' );
		$type    = $present ? self::api_call( 'wp_get_consent_type' ) : '';

		return array(
			'source'    => 'wp_consent_api',
			'api'       => $present ? self::API_PRESENT : self::API_MISSING,
			'version'   => $present ? $this->version() : null,
			'site_type' => is_string( $type ) && in_array( $type, array( 'optin', 'optout' ), true ) ? $type : '',
			'cmp'       => 'unproven',
		);
	}

	/**
	 * Calls a PHP function of the API by its name. The function belongs to the API plugin, not to WordPress, so nothing can resolve the name before the call: it is called only while it is callable, and the answer is whatever it returned.
	 *
	 * @param string $name The name of the function.
	 */
	private static function api_call( string $name ): mixed {
		return is_callable( $name ) ? call_user_func( $name ) : '';
	}

	/**
	 * The version in the header of the main file of the API plugin among the active ones, null when none is found or its header cannot be read.
	 */
	private function version(): ?string {
		$active = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		foreach ( $active as $entry ) {
			if ( ! is_string( $entry ) || self::MAIN_FILE !== basename( $entry ) || str_contains( $entry, '..' ) ) {
				continue;
			}

			$header = get_file_data( WP_PLUGIN_DIR . '/' . $entry, array( 'Version' => 'Version' ) );
			$found  = $header['Version'] ?? '';

			return 1 === preg_match( '/^[0-9A-Za-z][0-9A-Za-z.+_-]{0,31}$/D', $found ) ? $found : null;
		}

		return null;
	}
}
