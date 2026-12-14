<?php
/**
 * The human names of the modules, in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The id of a module ("technical", "special-sitemaps") is a fixed English key that code, settings and tool answers use; the name a person reads is a translated label. This is the one place that maps the
 * ids of the module registry to those labels: the admin cards and lists of attention (SettingsPage) and the answers of the MCP tools (the status summary and the diagnostics) both ask it, so a Turkish
 * administrator or assistant never sees "Technical" for the technical module. An id that is not known comes back as it is (never an empty text).
 */
final class ModuleNames {

	/**
	 * The name of a module of the registry.
	 *
	 * @param string $id Registry id of the module.
	 */
	public static function label( string $id ): string {
		return match ( $id ) {
			'metadata' => __( 'Metadata', 'magnero-seo' ),
			'social' => __( 'Social', 'magnero-seo' ),
			'schema' => __( 'Schema', 'magnero-seo' ),
			'sitemap' => __( 'Sitemap', 'magnero-seo' ),
			'redirects' => __( 'Redirects', 'magnero-seo' ),
			'technical' => __( 'Technical SEO', 'magnero-seo' ),
			'crawler' => __( 'Link checker', 'magnero-seo' ),
			'special-sitemaps' => __( 'News, video & podcast', 'magnero-seo' ),
			'notfound' => __( '404 monitor', 'magnero-seo' ),
			'local' => __( 'Local SEO', 'magnero-seo' ),
			'commerce' => __( 'WooCommerce', 'magnero-seo' ),
			'mcp' => __( 'MCP', 'magnero-seo' ),
			'indexnow' => __( 'IndexNow', 'magnero-seo' ),
			'diagnostics' => __( 'Diagnostics', 'magnero-seo' ),
			'presentation' => __( 'Public SEO output', 'magnero-seo' ),
			'ai' => __( 'AI suggestions', 'magnero-seo' ),
			'ai-visibility' => __( 'llms.txt and brand sampling', 'magnero-seo' ),
			'notifications' => __( 'Notifications', 'magnero-seo' ),
			'tracking' => __( 'Visitor measurement', 'magnero-seo' ),
			default => $id,
		};
	}

	/**
	 * The status list of the registry with a "label" added to every module (the id and every other field stay as they were).
	 *
	 * @param array<string, array<string, mixed>> $modules The status of the registry, by module id.
	 * @return array<string, array<string, mixed>>
	 */
	public static function with_labels( array $modules ): array {
		foreach ( $modules as $id => $status ) {
			if ( is_array( $status ) ) {
				$modules[ $id ] = array( 'label' => self::label( (string) $id ) ) + $status;
			}
		}

		return $modules;
	}
}
