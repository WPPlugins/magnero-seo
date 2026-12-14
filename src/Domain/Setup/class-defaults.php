<?php
/**
 * The local defaults the setup guide may fill in by itself: only settings that are still empty.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Setup;

use MagneroSEO\Domain\SettingsSchema;

/**
 * The preflight of the setup guide: which settings are still empty and could take a value that the site already knows about itself (its title, the logo of its
 * theme). Pure: the stored settings document and the facts of the site are handed in; nothing is read, written or sent.
 *
 * A setting is "missing" only while it holds its empty default (an empty site name, no logo). A setting that holds anything else is the owner's and is never in
 * the patch, whatever the facts say. A fact that is absent, empty or refused by the schema of the settings fills nothing. The patch is validated by the one
 * schema of the settings, like any answer of the guide, so a value that the settings form would refuse is never proposed.
 *
 * Only the identity of the site is filled: what is kept out of search results, the modules, the templates, the sitemap details, the redirect hosts and the
 * data retention are choices, never defaults the guide takes for the owner.
 */
final class Defaults {

	/**
	 * The settings the preflight may fill, in the order of the steps.
	 */
	public const FIELDS = array( 'schema_site_name', 'schema_site_logo_id' );

	/**
	 * The patch of the settings that are still empty and that a fact of the site can fill.
	 *
	 * @param array<string, mixed> $current The stored settings document (Settings::to_array()).
	 * @param array<string, mixed> $facts   What the site knows about itself: "site_name" (the title of the site, as text) and "logo_id" (the attachment ID of the logo of the theme).
	 * @return array<string, mixed> The settings to fill, by key, validated; empty when nothing is missing or nothing can fill it.
	 */
	public static function missing( array $current, array $facts ): array {
		$patch = array();
		$name  = $facts['site_name'] ?? null;
		$logo  = $facts['logo_id'] ?? null;

		if ( '' === trim( (string) ( $current['schema_site_name'] ?? '' ) ) && is_string( $name ) && '' !== trim( $name ) ) {
			$patch['schema_site_name'] = $name;
		}

		if ( 0 === ( $current['schema_site_logo_id'] ?? 0 ) && is_int( $logo ) && $logo > 0 ) {
			$patch['schema_site_logo_id'] = $logo;
		}

		$filled = array();

		// Each value is judged on its own, so a name the schema refuses does not hold back a valid logo. A value the schema turns into nothing (a reset) fills nothing.
		foreach ( $patch as $field => $value ) {
			$parsed = SettingsSchema::parse( array( $field => $value ), null, null );

			if ( array() === $parsed['issues'] && null !== ( $parsed['patch'][ $field ] ?? null ) ) {
				$filled[ $field ] = $parsed['patch'][ $field ];
			}
		}

		return $filled;
	}
}
