<?php
/**
 * Puts the "Google index" surfaces together: the column of the post lists and the box of the block editor.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use MagneroSEO\Admin\IndexColumn;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\IndexStatusService;
use MagneroSEO\Infrastructure\WordPress\Editor\IndexStatusAssets;
use MagneroSEO\Infrastructure\WordPress\Editor\IndexStatusRoutes;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;

/**
 * The one place that connects the stored URL Inspection results to the post lists and the editor, so that the bootstrap hands it the objects it already has and gets back two things to register:
 *
 *  - register(): the two REST routes and the enqueue of the script of the box (hooked to rest_api_init and enqueue_block_editor_assets, on every request: a REST request is not an admin request). Hooks only.
 *  - register_admin(): the "Google index" column of the post lists (hooked to load-edit.php; admin requests only). Hooks only.
 *
 * Both sit over ONE IndexStatusService, which asks the Google tools services of GoogleToolsComposition (the very object of the cron hook, the Analytics screen and the MCP tools) only when a surface needs them. The
 * reports permission is the role policy's own, asked for the person of the request through the closure of that composition (no permission of its own). Nothing is read, written, scheduled or sent when the
 * parts are built or registered.
 */
final class IndexStatusComposition {

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param IndexStatusRoutes $routes The routes.
	 * @param IndexStatusAssets $assets The script.
	 * @param IndexColumn       $column The column.
	 */
	private function __construct(
		private readonly IndexStatusRoutes $routes,
		private readonly IndexStatusAssets $assets,
		private readonly IndexColumn $column,
	) {
	}

	/**
	 * Builds the parts over the objects of the running site. Nothing is read, written, hooked or sent.
	 *
	 * @param GoogleToolsComposition $google  The Google tools composition (its services and its role policy).
	 * @param ObjectSupport          $support The post types that carry the data.
	 * @param Access                 $access  The object rights.
	 */
	public static function for_site( GoogleToolsComposition $google, ObjectSupport $support, Access $access ): self {
		$index   = new IndexStatusService( static fn () => $google->services() );
		$allowed = static fn (): bool => true === ( $google->allows )( get_current_user_id(), Permission::REPORTS );

		return new self(
			new IndexStatusRoutes( $access, $index, $allowed ),
			new IndexStatusAssets( dirname( __DIR__, 4 ) . '/magnero-seo.php', defined( 'MAGNERO_SEO_VERSION' ) ? (string) MAGNERO_SEO_VERSION : '0', $support, $access, $allowed ),
			new IndexColumn( $support, $index, $allowed )
		);
	}

	/**
	 * Hooks the routes and the script of the box.
	 */
	public function register(): void {
		$this->routes->register();
		$this->assets->register();
	}

	/**
	 * Hooks the column of the post lists (admin requests).
	 */
	public function register_admin(): void {
		$this->column->register();
	}
}
