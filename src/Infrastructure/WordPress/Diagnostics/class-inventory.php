<?php
/**
 * The list of the sitemap endpoints of the site and which of them the product serves and names in robots.txt.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\Route as SitemapRoute;
use MagneroSEO\Domain\SpecialSitemaps\Route as SpecialRoute;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use WP_Rewrite;

/**
 * What the site is SUPPOSED to serve, from the settings and the public contract of the sitemap outputs (no request, no file, no query of content): the general sitemap index of
 * the product, the news index, the video index, and the sitemap index of WordPress itself. For each one: its address (built with the home address and the permalink form, exactly
 * as the outputs build theirs), whether it is served now (the output is on, the site is public and no other full SEO plugin owns the front end; a family of the special outputs
 * only when it has files) and whether the product names it in the robots.txt it generates (served, and the choice to name the sitemap in robots.txt is on). A map that is off
 * contributes no line, and the podcast feed is an RSS feed and is never listed as a sitemap.
 *
 * It is the EXPECTATION the served files are compared with. It says nothing about what the web server answers: the diagnosis requests the real files and shows both.
 */
final class Inventory {

	public const GENERAL = 'general';
	public const NEWS    = 'news';
	public const VIDEO   = 'video';
	public const CORE    = 'core';

	/**
	 * Creates the inventory.
	 *
	 * @param SettingsRepository $settings  Site settings.
	 * @param PluginInspector    $inspector Facts about other SEO plugins.
	 * @param Closure|null       $special   Asks the public bridge of the news and video outputs for addresses: takes "indexes", the home address and whether the addresses have the path form, returns a list of text; null for no special outputs.
	 *
	 * @phpstan-param (Closure(string, string, bool): array<int, string>)|null $special
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly PluginInspector $inspector,
		private readonly ?Closure $special = null,
	) {
	}

	/**
	 * The endpoints, in a fixed order.
	 *
	 * @return array<int, array{kind: string, url: string, serving: bool, line: bool}>
	 */
	public function endpoints(): array {
		$settings = $this->settings->get();
		$home     = home_url( '/' );
		$pretty   = self::pretty();
		$public   = (bool) get_option( 'blog_public' );
		$product  = $settings->sitemap_enabled() && $public && $this->inspector->owns_frontend();
		$named    = $settings->sitemap_robots_line();
		$out      = array();

		try {
			$general = SitemapRoute::index()->url( $home, $pretty );
		} catch ( InvalidArgumentException ) {
			$general = '';
		}

		if ( '' !== $general ) {
			$out[] = array(
				'kind'    => self::GENERAL,
				'url'     => $general,
				'serving' => $product,
				'line'    => $product && $named,
			);
		}

		$indexes = null === $this->special ? array() : ( $this->special )( 'indexes', $home, $pretty );

		foreach ( array( self::NEWS, self::VIDEO ) as $family ) {
			try {
				$url = SpecialRoute::index( $family )->url( $home, $pretty );
			} catch ( InvalidArgumentException ) {
				continue;
			}

			$serving = in_array( $url, $indexes, true );
			$out[]   = array(
				'kind'    => $family,
				'url'     => $url,
				'serving' => $serving,
				'line'    => $serving && $named,
			);
		}

		$core    = $pretty ? home_url( '/wp-sitemap.xml' ) : add_query_arg( 'sitemap', 'index', $home );
		$serving = ! $product && $public && function_exists( 'wp_sitemaps_get_server' ) && true === wp_sitemaps_get_server()->sitemaps_enabled();
		$out[]   = array(
			'kind'    => self::CORE,
			'url'     => $core,
			'serving' => $serving,
			'line'    => $serving,
		);

		return $out;
	}

	/**
	 * The addresses the product names in the robots.txt it generates (the lines of the endpoints that are served and named), in the order of endpoints().
	 *
	 * @return string[]
	 */
	public function lines(): array {
		$urls = array();

		foreach ( $this->endpoints() as $endpoint ) {
			if ( self::CORE !== $endpoint['kind'] && $endpoint['line'] ) {
				$urls[] = $endpoint['url'];
			}
		}

		return $urls;
	}

	/**
	 * Whether the site uses pretty permalinks, which decides the form of every address.
	 */
	private static function pretty(): bool {
		global $wp_rewrite;

		return $wp_rewrite instanceof WP_Rewrite && $wp_rewrite->using_permalinks();
	}
}
