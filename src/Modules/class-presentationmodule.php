<?php
/**
 * The public SEO projection module: the head of a page as REST data, and the block bindings source.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\WordPress\Presentation\BlockSource;
use MagneroSEO\Infrastructure\WordPress\Presentation\EditorAssets;
use MagneroSEO\Infrastructure\WordPress\Presentation\RestRoutes;

/**
 * Adapter of the three outputs of the public SEO projection to the module registry: the REST routes (the public head of an address, and the separately authorized preview), the block bindings
 * source and the script of the block editor. It needs no other module and names no dependency on purpose: the metadata, social and schema modules of the site have their own switches, the projection
 * only DESCRIBES the parts that are on, and no switch of this module (or the lack of one) turns another module on or off. Every output checks the stored switches of this module itself (the module switch, and
 * the one of the output), so a registry without the override for the id "presentation" still serves and registers nothing while the stored document says off.
 *
 * Construction does nothing; register() only asks each output to hook itself: the routes on "rest_api_init", the source on "init" and the editor script on "enqueue_block_editor_assets". With the module off
 * (the bootstrap hands the registry the stored switch, the one autoloaded row read at boot) none of that is hooked, so a request that never needs the projection does no work for it, and a page view, a
 * save or an admin screen builds none of its objects. Nothing here writes, schedules or caches anything.
 */
final class PresentationModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param RestRoutes   $routes The public route and the preview route.
	 * @param BlockSource  $blocks The block bindings source.
	 * @param EditorAssets $assets The script of the block editor.
	 */
	public function __construct(
		private readonly RestRoutes $routes,
		private readonly BlockSource $blocks,
		private readonly EditorAssets $assets,
	) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'presentation';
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
	 * Asks every output to hook itself. Nothing else.
	 */
	public function register(): void {
		$this->routes->register();
		$this->blocks->register();
		$this->assets->register();
	}
}
