<?php
/**
 * The stored facts the site-level audit rules read.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Audit;

/**
 * What the audit knows about the site as a whole without any request: its visibility setting, address, permalink structure, the
 * module switches, whether another SEO plugin is in charge, and what the local checks of the sitemap and robots.txt say. Nothing
 * here was fetched from the live site.
 */
final class SiteFacts {

	/**
	 * Creates the facts.
	 *
	 * @param bool      $visible           Whether the site is visible to search engines (the "blog_public" option).
	 * @param bool      $https             Whether the site address uses https.
	 * @param bool      $pretty_permalinks Whether the permalink structure has post names in addresses.
	 * @param bool      $host_differs      Whether the WordPress address and the site address are on different hosts.
	 * @param bool      $other_seo_plugin  Whether another full SEO plugin is in charge of the head output.
	 * @param bool      $metadata_on       Whether the metadata module is on.
	 * @param bool      $social_on         Whether the social module is on.
	 * @param bool      $schema_on         Whether the schema module is on.
	 * @param bool      $sitemap_on        Whether the sitemap module is on.
	 * @param bool      $redirects_on      Whether the redirects module is on.
	 * @param bool      $robots_line       Whether the settings ask for the sitemap line in robots.txt.
	 * @param bool|null $robots_file       Whether a robots.txt file exists next to WordPress, null when that could not be found out.
	 * @param bool      $cron_disabled     Whether WP-Cron is switched off (DISABLE_WP_CRON).
	 */
	public function __construct(
		public readonly bool $visible,
		public readonly bool $https,
		public readonly bool $pretty_permalinks,
		public readonly bool $host_differs,
		public readonly bool $other_seo_plugin,
		public readonly bool $metadata_on,
		public readonly bool $social_on,
		public readonly bool $schema_on,
		public readonly bool $sitemap_on,
		public readonly bool $redirects_on,
		public readonly bool $robots_line,
		public readonly ?bool $robots_file,
		public readonly bool $cron_disabled,
	) {
	}
}
