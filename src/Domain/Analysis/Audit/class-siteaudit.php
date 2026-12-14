<?php
/**
 * The site-level audit rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Audit;

/**
 * Decides which site-level audit rules the site breaks, from stored settings and the state of WordPress alone (ANA-06). It makes no
 * request: a rule about what the live site serves belongs to AuditCatalog::HTTP_CHECKS and is not decided here.
 */
final class SiteAudit {

	/**
	 * The rules the site breaks, most important first.
	 *
	 * @param SiteFacts $facts The site's stored facts.
	 * @return string[]
	 */
	public static function evaluate( SiteFacts $facts ): array {
		$rules = array();

		$checks = array(
			'site_hidden'            => ! $facts->visible,
			'other_seo_plugin'       => $facts->other_seo_plugin,
			'metadata_off'           => ! $facts->metadata_on,
			'permalinks_plain'       => ! $facts->pretty_permalinks,
			'not_https'              => ! $facts->https,
			'home_site_host_differs' => $facts->host_differs,
			'sitemap_off'            => ! $facts->sitemap_on,
			'robots_file_physical'   => $facts->sitemap_on && $facts->robots_line && true === $facts->robots_file,
			'social_off'             => ! $facts->social_on,
			'schema_off'             => ! $facts->schema_on,
			'redirects_off'          => ! $facts->redirects_on,
			'wp_cron_disabled'       => $facts->cron_disabled,
		);

		foreach ( $checks as $rule => $broken ) {
			if ( $broken ) {
				$rules[] = $rule;
			}
		}

		return AuditCatalog::order( $rules );
	}
}
