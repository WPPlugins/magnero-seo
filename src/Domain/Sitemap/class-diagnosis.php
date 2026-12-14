<?php
/**
 * What the sitemap is doing on this site, as fixed codes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

/**
 * Turns the plain facts an administrator's screen can read without any request to the network (the module switch, whether the
 * site is public, whether another SEO plugin is in charge, the robots.txt choice, whether a robots.txt file exists next to
 * WordPress and whether the site has a persistent object cache) into three fixed codes: who serves the sitemap, what the
 * robots.txt does about it and where the lists of the files are kept. The words for the codes belong to the screen.
 *
 * What it is: a pure, stateless function. It reads no setting, request, clock or global and calls nothing. The rules are the
 * ones the sitemap output itself applies: Magnero SEO serves the sitemap only while the module is on, the site is public and no
 * other full SEO plugin is in charge; otherwise it leaves WordPress's own sitemap exactly as it was.
 *
 * What it is not: a probe. It does not fetch robots.txt or the sitemap, so it cannot say what a visitor is served by the web
 * server; a robots.txt file next to WordPress is served by the web server as it is, and the line Magnero SEO adds belongs to the
 * robots.txt that WordPress generates when no such file exists. It claims nothing about crawling, indexing or ranking.
 */
final class Diagnosis {

	/**
	 * Magnero SEO serves the sitemap, and WordPress's own sitemap is switched off while it does.
	 */
	public const SERVING = 'serving';

	/**
	 * The sitemap module is off: WordPress's own sitemap is left as it is.
	 */
	public const MODULE_OFF = 'module_off';

	/**
	 * The site asks search engines to stay away: neither Magnero SEO nor WordPress serves a sitemap.
	 */
	public const SITE_HIDDEN = 'site_hidden';

	/**
	 * Another full SEO plugin is in charge: Magnero SEO serves nothing and changes nothing.
	 */
	public const OTHER_PLUGIN = 'other_plugin';

	/**
	 * The line naming the sitemap is added to the robots.txt that WordPress generates.
	 */
	public const ROBOTS_ADDED = 'robots_added';

	/**
	 * The administrator chose not to name the sitemap in robots.txt.
	 */
	public const ROBOTS_OPTED_OUT = 'robots_opted_out';

	/**
	 * A robots.txt file exists next to WordPress, is served as it is and is not changed.
	 */
	public const ROBOTS_FILE = 'robots_file';

	/**
	 * The lists of the sitemap files are kept in a persistent object cache.
	 */
	public const CACHE_SHARED = 'cache_shared';

	/**
	 * The site has no persistent object cache: the lists live for one request.
	 */
	public const CACHE_REQUEST = 'cache_request';

	/**
	 * The codes for a state of the site.
	 *
	 * @param bool      $enabled          Whether the sitemap module is switched on.
	 * @param bool      $visible          Whether the site is visible to search engines (the "blog_public" option).
	 * @param bool      $owns_frontend    Whether no other full SEO plugin is in charge.
	 * @param bool      $robots_line      Whether the settings ask for the sitemap line in robots.txt.
	 * @param bool|null $robots_file      Whether a robots.txt file exists next to WordPress; null when that could not be found out (then it is read as no file).
	 * @param bool      $persistent_cache Whether the site has a persistent object cache.
	 * @return array{serving: string, robots: string|null, cache: string|null} Who serves the sitemap; the robots.txt state and the cache state, both null while Magnero SEO serves nothing (there is nothing to say about them then).
	 */
	public static function of( bool $enabled, bool $visible, bool $owns_frontend, bool $robots_line, ?bool $robots_file, bool $persistent_cache ): array {
		if ( ! $enabled ) {
			$serving = self::MODULE_OFF;
		} elseif ( ! $visible ) {
			$serving = self::SITE_HIDDEN;
		} elseif ( ! $owns_frontend ) {
			$serving = self::OTHER_PLUGIN;
		} else {
			$serving = self::SERVING;
		}

		if ( self::SERVING !== $serving ) {
			return array(
				'serving' => $serving,
				'robots'  => null,
				'cache'   => null,
			);
		}

		if ( true === $robots_file ) {
			$robots = self::ROBOTS_FILE;
		} else {
			$robots = $robots_line ? self::ROBOTS_ADDED : self::ROBOTS_OPTED_OUT;
		}

		return array(
			'serving' => $serving,
			'robots'  => $robots,
			'cache'   => $persistent_cache ? self::CACHE_SHARED : self::CACHE_REQUEST,
		);
	}
}
