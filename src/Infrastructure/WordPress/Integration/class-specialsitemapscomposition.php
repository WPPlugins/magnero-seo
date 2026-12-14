<?php
/**
 * Puts the news sitemap, the video sitemap and the podcast feed together: their stored names, their module, their one management service, their screen and editor box, and the bridge to the generic sitemap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use MagneroSEO\Admin\SpecialSitemapsEditor;
use MagneroSEO\Admin\SpecialSitemapsPanel;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Names as SchemaNames;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\ConfigStore;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Management;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Output;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Rights;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Services;
use MagneroSEO\Modules\SpecialSitemapsModule;

/**
 * The one place that connects the news sitemap, the video sitemap and the podcast feed to the plugin, so that the bootstrap names the objects it already has and gets back what it registers. The two
 * stored names (the registered option of the configuration and the registered post meta key of the document of a post) and the optional key of the advanced schema document are named here from
 * the registers of the product (OwnedData and the schema names), so that the uninstall and the export see exactly what is written and nothing in the family names a row itself.
 *
 *  - services: the whole family behind ONE handle (Lazy), built when somebody asks and kept. Building it reads, writes, hooks and queries nothing. It is given the very objects the head and the
 *    generic sitemaps ask, so that the three outputs list exactly what the shared indexing policy accepts: the settings (the exclusions by hand), the detector of other SEO plugins, the shop
 *    page defaults (cart, checkout and account are noindex) and the redirect rules (an address a rule claims is not a page). The schema document is read, and never written, for the
 *    videos of a page;
 *  - module: id "special-sitemaps", registered by the registry only while one of the three outputs is switched on (the configuration's "any family on", read from the options cache at boot, off by
 *    default). It hooks exactly the one callback that answers the addresses of the files, so while every output is off nothing of the family is hooked or served and no query is made;
 *  - management: the ONE service behind the screen, the box of the editor and the MCP tools (the rights of the role gate: the settings permission for the configuration, the WordPress right on the
 *    post and the content permission for a post). Reading its status never publishes anything and sends nothing;
 *  - discovery: the public bridge to the generic sitemap index and the robots.txt (see SpecialDiscovery). It is a plain object here, made with the legacy activity closure and, for a routed operation, a guarded
 *    one (the privacy of the site and the inspector as two calls of the guard of the operation). The standalone way is unchanged: index_locations() for the generic sitemap output and register_discovery() for the one
 *    robots.txt filter. The bootstrap of the shared router does not use them: its one shared set of callbacks (SpecialSitemapsHooks) reaches output() and discovery of the graph of the current site through its route
 *    (SpecialSitemapsRoute), and the routed module that stands for it in the registry is not this composition's module (see module).
 *
 * The admin side (register_admin()) is a base service: the screen and the box of the post editor are hooked on every admin request whatever the switches say, so that an author can prepare the
 * data of a post and the settings that switch an output on while every output is off. They are admin-post and post forms of their own, outside the settings form of the plugin, and hooked once
 * (both panel and editor guard against a second registration).
 */
final class SpecialSitemapsComposition {

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param Lazy                  $services  The handle of the whole family.
	 * @param SpecialSitemapsModule $module    The module of the registry (id "special-sitemaps").
	 * @param ConfigStore           $config    The stored configuration (the options cache; the switch of the registry).
	 * @param SpecialDiscovery      $discovery The public bridge to the generic sitemap index and the robots.txt.
	 * @param Gate                  $gate      The one gate (the closure of the settings permission is given to the screen).
	 * @param ObjectSupport         $support   The post types that carry the data.
	 *
	 * @phpstan-param Lazy<Services> $services
	 */
	private function __construct(
		private readonly Lazy $services,
		public readonly SpecialSitemapsModule $module,
		private readonly ConfigStore $config,
		public readonly SpecialDiscovery $discovery,
		private readonly Gate $gate,
		private readonly ObjectSupport $support,
	) {
	}

	/**
	 * Builds the parts for the running site. Nothing is read, written, hooked or queried.
	 *
	 * @param Gate               $gate          The one gate every transport asks.
	 * @param Access             $access        The object rights (the WordPress right on a post).
	 * @param SettingsRepository $settings      The site settings.
	 * @param PluginInspector    $inspector     The detector of other SEO plugins.
	 * @param ObjectSupport      $support       The post types that carry Magnero SEO data.
	 * @param PageDefaults|null  $page_defaults The defaults of the pages of the optional modules (the very object the head and the sitemaps ask).
	 * @param Closure            $redirected    Takes an absolute path and returns whether a redirect rule of the product claims it.
	 */
	public static function for_site( Gate $gate, Access $access, SettingsRepository $settings, PluginInspector $inspector, ObjectSupport $support, ?PageDefaults $page_defaults, Closure $redirected ): self {
		$services = new Lazy(
			static fn (): Services => Services::for_site(
				array(
					'config' => OwnedData::OPTION_SPECIAL_SITEMAPS_CONFIG,
					'doc'    => OwnedData::META_SPECIAL_SITEMAPS,
				),
				SchemaNames::META_KEY,
				Rights::for_site( $gate, $access ),
				$settings,
				$inspector,
				$support,
				$page_defaults,
				$redirected
			)
		);
		$config   = Services::config_store( OwnedData::OPTION_SPECIAL_SITEMAPS_CONFIG );

		// The files are served only while the site is public and no other full SEO plugin owns the front end: the very two facts the files ask themselves.
		$active = static fn (): bool => (bool) get_option( 'blog_public' ) && $inspector->owns_frontend();

		// The same two facts for a routed operation: the privacy of the site and the inspector are two separate calls of the guard of the operation, the second one only while the first said yes. The legacy closure
		// above is unchanged and is what a caller without a guard uses.
		$guarded_active = static function ( OperationGuard $guard ) use ( $inspector ): bool {
			if ( ! (bool) $guard->run( static fn (): mixed => get_option( 'blog_public' ) ) ) {
				return false;
			}

			return true === $guard->run( static fn (): bool => $inspector->owns_frontend() );
		};
		$discovery      = new SpecialDiscovery( $config, $services, $settings, $active, static fn (): int => time(), null, $guarded_active );

		return new self( $services, new SpecialSitemapsModule( $services ), $config, $discovery, $gate, $support );
	}

	/**
	 * Whether any of the three outputs is switched on: what the bootstrap reads once, from one small autoloaded row, to give the module registry its choice. Off when nothing is stored or the
	 * stored value cannot be read.
	 */
	public function enabled(): bool {
		return $this->config->enabled();
	}

	/**
	 * The one management service (the screen, the box of the editor and the MCP tools share it), built on the first call and kept.
	 */
	public function management(): Management {
		return $this->services->get()->management;
	}

	/**
	 * The output of the news sitemap, the video sitemap and the podcast feed of this graph: the very object of the services behind the one Lazy handle, built on the first call and kept. The shared special sitemap
	 * callbacks reach it only through the route of the graph (SpecialSitemapsRoute::output()), which proves the site before and after this call; asking for it registers and hooks nothing.
	 */
	public function output(): Output {
		return $this->services->get()->output;
	}

	/**
	 * The closure the MCP services are given: it answers the very management service of the screen, and is called only by a tool that already passed its permission checks.
	 *
	 * @return Closure(): Management
	 */
	public function mcp(): Closure {
		return fn (): Management => $this->management();
	}

	/**
	 * The closure the generic sitemap output is given for its index: it answers the addresses of the eligible news and video files (SpecialDiscovery::locations()). It is called only for a valid
	 * request of the generic index, and builds the sources only while a family is on and complete.
	 *
	 * @return Closure(string, string, bool): list<string>
	 */
	public function index_locations(): Closure {
		return $this->discovery->locations( ... );
	}

	/**
	 * Hooks the form target of the screen and the box of the post editor, and returns the panel of the screen. Called on admin requests only, whatever the switches say.
	 */
	public function register_admin(): SpecialSitemapsPanel {
		$services = $this->services->get();
		$panel    = new SpecialSitemapsPanel( $services->management, $this->support, $this->gate->closure( Permission::SETTINGS ) );

		$panel->register();
		( new SpecialSitemapsEditor( $services->management, $services->config ) )->register();

		return $panel;
	}

	/**
	 * Hooks the one robots.txt filter that writes the Sitemap lines of the special indexes. The bootstrap calls it only while the module is registered, whether the generic sitemap module is on or off.
	 */
	public function register_discovery(): void {
		$this->discovery->register();
	}
}
