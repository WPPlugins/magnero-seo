<?php
/**
 * Reads the stored facts of the site for the audit.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\Audit\SiteFacts;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\RobotsFile;

/**
 * Collects the site-level facts the audit reads, all of them from options, settings, the list of active plugins and a check for a
 * file next to WordPress. Nothing is requested from the live site, and nothing is cached: every call sees the site as it is now.
 */
final class SiteFactsReader {

	/**
	 * Creates the reader.
	 *
	 * @param SettingsRepository $settings  Site settings.
	 * @param PluginInspector    $inspector Facts about other SEO plugins.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly PluginInspector $inspector,
	) {
	}

	/**
	 * The facts of the site.
	 */
	public function read(): SiteFacts {
		$settings = $this->settings->get();

		return new SiteFacts(
			visible: (bool) get_option( 'blog_public' ),
			https: 'https' === strtolower( (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) ),
			pretty_permalinks: '' !== (string) get_option( 'permalink_structure' ),
			host_differs: strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ),
			other_seo_plugin: ! $this->inspector->owns_frontend(),
			metadata_on: $settings->metadata_enabled(),
			social_on: $settings->social_enabled(),
			schema_on: $settings->schema_enabled(),
			sitemap_on: $settings->sitemap_enabled(),
			redirects_on: $settings->redirects_enabled(),
			robots_line: $settings->sitemap_robots_line(),
			robots_file: RobotsFile::exists(),
			cron_disabled: defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);
	}
}
