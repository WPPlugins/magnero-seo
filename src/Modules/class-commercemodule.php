<?php
/**
 * The commerce module: product structured data and default noindex of the shop's own pages.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommerceChangeHooks;
use MagneroSEO\Infrastructure\WordPress\Commerce\PageRobots;
use MagneroSEO\Infrastructure\WordPress\Commerce\ProductSchemaOutput;

/**
 * Adapter of the commerce outputs (the Product script with the replacement of the shop plugin's own markup, the default noindex of
 * the cart, checkout and account pages, and the one change action of the facts of a product) to the module registry. It needs no other module and no shop plugin: without one the outputs
 * find no product and no special page, and no shop plugin action ever fires. Construction does nothing; register() hooks the two outputs (each only when the module was made to) and the change hooks, so nothing is hooked, read or
 * printed while the module is off. The module's switch is CommercePrefs::$enabled (off by default); the bootstrap hands it to the
 * registry as the override for the id "commerce", and both outputs check it again themselves. In the real composition the bootstrap makes the module with both outputs' own registration off: the product script (wp_head
 * priority 4) with its three replacement filters is ONE shared CommerceSchemaHooks and the shop robots filter is ONE shared CommerceRobotsHooks, each routed to the graph of the site WordPress is on and reserved even while the
 * first graph's commerce switch is off, so the module then registers only the change hooks, which stay bound to the graph that boots first.
 *
 * The change hooks (CommerceChangeHooks: the action "magneroseo_commerce_changed") are given by the bootstrap as the optional third argument (the two registration flags follow it); without one the module makes its own, which
 * hooks exactly the same. They are listened to by other modules (the sitemap's modification tracker, IndexNow), which have to be wired for it: the module itself only announces.
 * The compatibility declarations for WooCommerce are NOT the module's business (WooCompatibility): they belong to the plugin, whatever this module's switch says.
 */
final class CommerceModule implements Module {

	/**
	 * The change hooks of the module.
	 *
	 * @var CommerceChangeHooks
	 */
	private readonly CommerceChangeHooks $changes;

	/**
	 * Creates the module.
	 *
	 * @param ProductSchemaOutput      $schema          The product structured data output.
	 * @param PageRobots               $robots          The default noindex of the shop's own pages.
	 * @param CommerceChangeHooks|null $changes         The announcer of the changes of the facts of a product, or null for the module's own.
	 * @param bool                     $register_robots Whether register() hooks the robots filter itself (the default, for standalone callers); the bootstrap passes false because one shared filter serves every graph.
	 * @param bool                     $register_schema Whether register() hooks the product script and the three replacement filters itself (the default, for standalone callers); the bootstrap passes false because one shared set of four callbacks serves every graph.
	 */
	public function __construct(
		private readonly ProductSchemaOutput $schema,
		private readonly PageRobots $robots,
		?CommerceChangeHooks $changes = null,
		private readonly bool $register_robots = true,
		private readonly bool $register_schema = true,
	) {
		$this->changes = $changes ?? new CommerceChangeHooks();
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'commerce';
	}

	/**
	 * The module needs no other module.
	 *
	 * @return string[]
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * Hooks the two outputs and the change hooks. Nothing else. The robots filter and the product script with its three filters are each hooked only when the module was made to do so; a bootstrap that reserves one shared
	 * robots filter and one shared set of four schema callbacks for every graph makes it not. The change hooks are always registered here.
	 */
	public function register(): void {
		if ( $this->register_schema ) {
			$this->schema->register();
		}

		if ( $this->register_robots ) {
			$this->robots->register();
		}

		$this->changes->register();
	}
}
