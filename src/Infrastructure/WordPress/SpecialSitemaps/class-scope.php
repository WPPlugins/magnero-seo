<?php
/**
 * The facts one build of a special output rests on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use MagneroSEO\Domain\Settings;

/**
 * The facts of one build, read once and handed to every source so that no two posts of a file are judged by different settings or different clocks:
 * the settings of the product, the posts that are excluded from the sitemaps by hand (the very list the generic sitemap honours), the absolute home
 * address the addresses are made on (home_url( '/' ); never the Host header), whether WordPress considers the site public (the "discourage search
 * engines" option, the one authority the core sitemaps and robots.txt use) and the moment the build is made for, Unix seconds UTC. Immutable.
 */
final class Scope {

	/**
	 * Creates the scope.
	 *
	 * @param Settings        $settings    The settings of the product as they are for this build.
	 * @param array<int, int> $excluded    The IDs of the posts excluded by hand, as keys.
	 * @param string          $home        The absolute home address.
	 * @param bool            $site_public Whether the site is public.
	 * @param int             $now         The moment, Unix seconds UTC.
	 */
	public function __construct(
		public readonly Settings $settings,
		public readonly array $excluded,
		public readonly string $home,
		public readonly bool $site_public,
		public readonly int $now,
	) {
	}
}
