<?php
/**
 * The facts of the sitemap topic, from the plain facts of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use MagneroSEO\Domain\Notifications\Topic;
use MagneroSEO\Domain\Notifications\TopicFacts;
use MagneroSEO\Domain\Sitemap\Diagnosis;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\RobotsFile;

/**
 * Asks the same pure function the sitemap settings screen asks (Diagnosis::of()) with the same plain facts (the sitemap switch, the visibility of the site, whether another SEO plugin is in charge, the robots.txt
 * choice, whether a robots.txt file exists next to WordPress and whether the site has a persistent object cache) and gives the codes it answers. Nothing is fetched: no request is made to the sitemap, to robots.txt or
 * to any server, so the facts are what the SETTINGS and the SITE say and never what a visitor or a search engine is served, and the messages say so. The facts are measured at the moment they are read (the source time
 * is the time of the reading) and never go stale.
 */
final class SitemapFacts {

	/**
	 * Creates the source.
	 *
	 * @param SettingsRepository $settings  The site settings (the sitemap switch and the robots.txt choice).
	 * @param PluginInspector    $inspector The facts about other SEO plugins.
	 */
	public function __construct( private readonly SettingsRepository $settings, private readonly PluginInspector $inspector ) {
	}

	/**
	 * The facts of the topic.
	 *
	 * @param int $now The time.
	 */
	public function __invoke( int $now ): TopicFacts {
		$site  = $this->settings->get();
		$codes = Diagnosis::of(
			$site->sitemap_enabled(),
			(bool) get_option( 'blog_public' ),
			$this->inspector->owns_frontend(),
			$site->sitemap_robots_line(),
			RobotsFile::exists(),
			(bool) wp_using_ext_object_cache()
		);

		$list = array( $codes['serving'] );

		foreach ( array( $codes['robots'], $codes['cache'] ) as $code ) {
			if ( null !== $code ) {
				$list[] = $code;
			}
		}

		return TopicFacts::make( Topic::SITEMAP_ALERT, $now, $now, array(), $list, true );
	}
}
