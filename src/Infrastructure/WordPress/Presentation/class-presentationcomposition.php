<?php
/**
 * Puts the public SEO projection together: its one stored row, its outputs, its one management service and its admin screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use Closure;
use MagneroSEO\Admin\PresentationPanel;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Provider;
use MagneroSEO\Infrastructure\WordPress\Multilingual\ContextLanguage;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SchemaHeadOutput;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Technical\SettingsStore as TechnicalSettings;
use MagneroSEO\Modules\PresentationModule;

/**
 * The one place that connects the public SEO projection to the plugin, so that the bootstrap names the one stored row (the registered option of the settings, from the register of owned data) and the objects it
 * already has, and gets back what it registers:
 *
 *  - store: the versioned switches in one autoloaded option. The one read of a boot is its master switch (SettingsStore::enabled(), read from the options cache), which the module registry is given under the id
 *    "presentation": off unless the stored document is readable and says on;
 *  - module: the three outputs (the REST routes, the block bindings source, the script of the block editor). Every output is only an object here; each hooks only what the stored switches ask for when the registry
 *    registers the module, so while the switch is off nothing of them is hooked, read, queried or printed;
 *  - management: the ONE service behind the admin screen and the MCP tools (the switches, the status and the projection of an address, a post or a term, with the rights of the role gate). It sits behind a handle (Lazy)
 *    and is built when somebody asks, once; building it reads and hooks nothing.
 *
 * The constructor chain, in order: the settings store (the name of its row), the builder of explicit contexts (the object support and the page defaults of the optional modules), the route resolver (over the builder), the
 * advanced robots reader (over the stored settings of the technical module, null while that module is not wired), the projection service (the settings, the two SEO meta repositories, the plugin inspector, the builder, the
 * resolver, the schema head output whose graph_for() composes the structured data, the robots reader), the rights (the role gate and the object rights) and the three outputs over the store and the service.
 *
 * The admin side (register_admin()) is a base service: the form target of the screen is hooked on every admin request whatever the switch says, so that the choices that switch the feature on can be prepared while it is
 * off. The screen is an admin-post form of its own, outside the settings form of the plugin. Nothing here reaches the network, and no name of a row is written in this class: the name is an argument, given by the
 * bootstrap from the register of owned data.
 */
final class PresentationComposition {

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param SettingsStore      $store      The switches of the projection.
	 * @param PresentationModule $module     The three outputs as one module of the registry (id "presentation").
	 * @param Lazy               $management The handle of the one management service.
	 * @param ProjectionService  $projection The one service that projects a page.
	 * @param Gate               $gate       The one gate (the closure of the settings permission is given to the screen).
	 *
	 * @phpstan-param Lazy<Management> $management
	 */
	private function __construct(
		public readonly SettingsStore $store,
		public readonly PresentationModule $module,
		private readonly Lazy $management,
		private readonly ProjectionService $projection,
		private readonly Gate $gate,
	) {
	}

	/**
	 * Builds the parts for the running site. Nothing is read, written, hooked or queried.
	 *
	 * @param Gate                   $gate            The one gate every transport asks.
	 * @param Access                 $access          The object rights (the WordPress right on a post or a term).
	 * @param ObjectSupport          $support         The post types and taxonomies that carry Magnero SEO data.
	 * @param SettingsRepository     $settings        The site settings (which of the metadata, social and schema modules are on).
	 * @param MetaRepository         $post_meta       The SEO documents of posts.
	 * @param MetaRepository         $term_meta       The SEO documents of terms.
	 * @param PluginInspector        $inspector       The detector of other full SEO plugins.
	 * @param SchemaHeadOutput       $schema          The schema head output whose graph_for() composes the structured data of a page.
	 * @param PageDefaults|null      $page_defaults   The defaults of single pages that optional modules know (the shop's cart, checkout and account pages), null for none.
	 * @param TechnicalSettings|null $technical       The stored settings of the technical module (the advanced robots directives), null while that module is not wired.
	 * @param string                 $settings_option The registered option of the switches (the register of owned data names it).
	 * @param Provider|null          $custom          The reader of the mapped ACF fields that the explicit contexts take (the one explicit dependency for them), null for none.
	 * @param ContextLanguage|null   $language        The reader of the language of a post or a term that the explicit contexts take (the one shared with the other outputs), null for none: then every context is what it always was.
	 */
	public static function for_site( Gate $gate, Access $access, ObjectSupport $support, SettingsRepository $settings, MetaRepository $post_meta, MetaRepository $term_meta, PluginInspector $inspector, SchemaHeadOutput $schema, ?PageDefaults $page_defaults, ?TechnicalSettings $technical, string $settings_option, ?Provider $custom = null, ?ContextLanguage $language = null ): self {
		$store      = new SettingsStore( new Names( $settings_option ) );
		$contexts   = new ExplicitContexts( $support, $page_defaults, $custom, $language );
		$projection = new ProjectionService( $settings, $post_meta, $term_meta, $inspector, $contexts, new RouteResolver( $contexts ), $schema, new AdvancedRobots( $technical ) );
		$rights     = Rights::for_site( $gate, $access );
		$management = new Lazy( static fn (): Management => new Management( $store, $rights, $projection, $settings ) );

		// The status route asks the one management service, built when a request that passed its permission callback reaches it.
		$module = new PresentationModule(
			new RestRoutes( $store, $projection, $rights, static fn (): ?array => $management->get()->status() ),
			new BlockSource( $store, $projection ),
			new EditorAssets( dirname( __DIR__, 4 ) . '/magnero-seo.php', defined( 'MAGNERO_SEO_VERSION' ) ? (string) MAGNERO_SEO_VERSION : '0', $store )
		);

		return new self( $store, $module, $management, $projection, $gate );
	}

	/**
	 * Whether the master switch is on: what the module registry is given under the id "presentation".
	 */
	public function enabled(): bool {
		return $this->store->enabled();
	}

	/**
	 * The one projection service (a route, the block source and the management share it).
	 */
	public function projection(): ProjectionService {
		return $this->projection;
	}

	/**
	 * The one management service (the screen and the MCP tools share it), built on the first call and kept.
	 */
	public function management(): Management {
		return $this->management->get();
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
	 * Hooks the form target of the screen. Called on admin requests only, whatever the switch of the module says.
	 */
	public function register_admin(): PresentationPanel {
		$panel = new PresentationPanel( $this->management(), $this->gate->closure( Permission::SETTINGS ) );

		$panel->register();

		return $panel;
	}
}
