<?php
/**
 * Puts the sidebar of the block editor together: its route, its assets and the one service behind them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Editor;

use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Analysis\AnalysisFactory;
use MagneroSEO\Infrastructure\WordPress\ContextFactory;
use MagneroSEO\Infrastructure\WordPress\MediaCatalog;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Management as SchemaManagement;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Technical\Management as TechnicalManagement;
use MagneroSEO\Modules\Registry;

/**
 * The one place that connects the sidebar of the block editor to the plugin, so that the bootstrap hands it the objects it already has and gets back one thing to register:
 *
 *  - the route (EditorRoutes): GET and POST of "editor/{id}" under magnero-seo/v1, hooked to rest_api_init on every request (a REST request is not an admin request, so this is registered
 *    outside the admin-only part of the boot);
 *  - the assets (EditorAssets): the script and the stylesheet of the sidebar, hooked to enqueue_block_editor_assets, which only exists in the editor, and the answer to the filter that tells
 *    the three classic boxes whether the sidebar replaces them;
 *  - the service (EditorService), behind a handle (Lazy): it is built when the first REST request reaches a handler, and building it reads, hooks and queries nothing. The same objects the
 *    admin screens, the boxes and the MCP tools use are the ones it works over: the SEO document repository of posts, the handle of the advanced schema, the handle of the technical module's
 *    management, the analysis factory (its reads and its one door), the settings, the module registry and the object rights. Nothing is a second copy of a service.
 *
 * The permissions are the product's own, asked through the objects above and never by this class: Access carries the one gate of the role policy (the content permission of the robots fields,
 * the entries and the keyphrases is answered by it, after the WordPress right on the post), the schema service and the technical service ask their own rights, and the sidebar adds no
 * permission, no role and no capability. Registering only hooks: no option is read, no table is touched, no query is sent, nothing is scheduled and nothing is requested over the network.
 */
final class EditorComposition {

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param EditorRoutes $routes The route.
	 * @param EditorAssets $assets The script and the stylesheet.
	 */
	private function __construct(
		private readonly EditorRoutes $routes,
		private readonly EditorAssets $assets,
	) {
	}

	/**
	 * Builds the parts over the objects of the running site. Nothing is read, written, hooked or queried.
	 *
	 * @param SettingsRepository $settings  The site settings.
	 * @param MetaRepository     $post_meta The SEO documents of posts.
	 * @param ObjectSupport      $support   The post types that carry the data.
	 * @param Access             $access    The object rights (it holds the gate of the role policy).
	 * @param AnalysisFactory    $analysis  The factory of the analysis services.
	 * @param Lazy               $schema    The handle of the advanced schema services.
	 * @param Lazy               $technical The handle of the technical module's management service.
	 * @param Registry           $modules   The module registry of this request.
	 *
	 * @phpstan-param Lazy<SchemaManagement>    $schema
	 * @phpstan-param Lazy<TechnicalManagement> $technical
	 */
	public static function for_site( SettingsRepository $settings, MetaRepository $post_meta, ObjectSupport $support, Access $access, AnalysisFactory $analysis, Lazy $schema, Lazy $technical, Registry $modules ): self {
		$service = new Lazy(
			static fn (): EditorService => new EditorService(
				new MetaPart( $post_meta, $access, $technical, static fn (): string => wp_salt( 'nonce' ), $settings ),
				new SchemaPart( $schema ),
				new FocusPart( $analysis, $access ),
				new SocialPart( $settings, $modules, new ContextFactory(), new MediaCatalog() ),
				new PageFacts( $settings, $modules )
			)
		);

		return new self(
			new EditorRoutes( $access, $service ),
			new EditorAssets( dirname( __DIR__, 4 ) . '/magnero-seo.php', defined( 'MAGNERO_SEO_VERSION' ) ? (string) MAGNERO_SEO_VERSION : '0', $support, $access )
		);
	}

	/**
	 * Hooks the route and the assets. Hooks only.
	 */
	public function register(): void {
		$this->routes->register();
		$this->assets->register();
	}
}
