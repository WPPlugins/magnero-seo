<?php
/**
 * Puts the technical module together: its one stored row, its outputs, its one management service and its admin screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use MagneroSEO\Admin\TechnicalEditor;
use MagneroSEO\Admin\TechnicalPanel;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Technical\AttachmentPages;
use MagneroSEO\Infrastructure\WordPress\Technical\FeedOutput;
use MagneroSEO\Infrastructure\WordPress\Technical\FrontGate;
use MagneroSEO\Infrastructure\WordPress\Technical\LinkOutput;
use MagneroSEO\Infrastructure\WordPress\Technical\Management;
use MagneroSEO\Infrastructure\WordPress\Technical\MediaOutput;
use MagneroSEO\Infrastructure\WordPress\Technical\Names;
use MagneroSEO\Infrastructure\WordPress\Technical\PaginationOutput;
use MagneroSEO\Infrastructure\WordPress\Technical\RobotsOutput;
use MagneroSEO\Infrastructure\WordPress\Technical\Rights;
use MagneroSEO\Infrastructure\WordPress\Technical\SettingsStore;
use MagneroSEO\Infrastructure\WordPress\Technical\VerificationOutput;
use MagneroSEO\Modules\TechnicalModule;

/**
 * The one place that connects the technical module to the plugin, so that the bootstrap names the one stored row (the registered option of the settings, from the register of owned
 * data) and the objects it already has, and gets back what it registers:
 *
 *  - store: the versioned settings in one autoloaded option. The one read of a boot is its switch (SettingsStore::enabled(), read from the options cache), which the module registry is given
 *    under the id "technical": off unless the stored document is readable and says on;
 *  - module: the seven outputs (advanced robots directives, previous and next links, image text, attachment pages, verification tags, feeds, the target and rel of the links of a text, which asks
 *    the same HTML-page gate). Every output is only an object here; each hooks only
 *    what the stored choices ask for when the registry registers the module, so while the switch is off nothing of them is hooked, read, queried or printed. They share the head of the
 *    page (HeadOutput: the robots output asks it directly) and one gate of the front end for the others (FrontGate: HTML pages only). The feed output is given a proof of ownership of its own instead, built from the same head answer plus
 *    the guards that make a feed safe (feed_frontend()), because the HTML-page gate refuses feeds; without that proof it does nothing;
 *  - management: the ONE service behind the admin screen, the boxes of the editor and the MCP tools (the settings of the site and the eight robots fields of a post or a term, the rights of the
 *    role gate: the settings permission for the site, the content permission and the WordPress right on the object for an object). It sits behind a handle (Lazy) and is built when somebody asks,
 *    once; building it reads and hooks nothing.
 *
 * The admin side (register_admin()) is a base service: the screen and the editor boxes are hooked on every admin request whatever the switch says, so that the choices that switch the module on
 * (and the directives of an object) can be prepared while it is off. The screen is an admin-post form of its own, outside the settings form of the plugin. Nothing here reaches the network, and no
 * name of a row is written in this class: the name comes from OwnedData.
 */
final class TechnicalComposition {

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param SettingsStore   $store      The settings of the module.
	 * @param TechnicalModule $module     The seven outputs as one module of the registry (id "technical").
	 * @param Lazy            $management The handle of the one management service.
	 * @param Gate            $gate       The one gate (the closure of the settings permission is given to the screen).
	 * @param ObjectSupport   $support    The post types and taxonomies that carry the data.
	 *
	 * @phpstan-param Lazy<Management> $management
	 */
	private function __construct(
		public readonly SettingsStore $store,
		public readonly TechnicalModule $module,
		private readonly Lazy $management,
		private readonly Gate $gate,
		private readonly ObjectSupport $support,
	) {
	}

	/**
	 * Builds the parts for the running site. Nothing is read, written, hooked or queried.
	 *
	 * @param Gate               $gate      The one gate every transport asks.
	 * @param Access             $access    The object rights (the WordPress right on a post or a term).
	 * @param HeadOutput         $head      The shared head output, which owns the resolution of a page and decides who owns the head.
	 * @param SettingsRepository $settings  The site settings (the attachment policy and the feed read the shared indexing and author policies through them).
	 * @param MetaRepository     $post_meta The SEO documents of posts.
	 * @param MetaRepository     $term_meta The SEO documents of terms.
	 * @param ObjectSupport      $support   The post types and taxonomies that carry Magnero SEO data.
	 */
	public static function for_site( Gate $gate, Access $access, HeadOutput $head, SettingsRepository $settings, MetaRepository $post_meta, MetaRepository $term_meta, ObjectSupport $support ): self {
		$store = new SettingsStore( new Names( OwnedData::OPTION_TECHNICAL_SETTINGS ) );
		$front = new FrontGate( $head );

		$module = new TechnicalModule(
			new RobotsOutput( $store, $head ),
			new PaginationOutput( $store, $head, $front ),
			new MediaOutput( $store, $front ),
			new AttachmentPages( $store, $front, $settings, $post_meta ),
			new VerificationOutput( $store, $front ),
			new FeedOutput( $store, $settings, self::feed_frontend( $head, $front ) ),
			new LinkOutput( $store, $front )
		);

		$management = new Lazy( static fn (): Management => new Management( $store, Rights::for_site( $gate, $access ), $post_meta, $term_meta, $support ) );

		return new self( $store, $module, $management, $gate, $support );
	}

	/**
	 * The proof of ownership the feed output is given: whether this request is a real feed of the public front end that Magnero SEO owns. FrontGate::html_page() cannot be used, because it
	 * refuses feeds on purpose, and FrontGate and HeadOutput stay as they are. The answer is the head's own (HeadOutput::should_run(): not the admin, a main query exists, and no other full SEO
	 * plugin owns the front end), a read request (GET or HEAD), none of the requests that are never a front end page (AJAX, cron, REST, command line, JSON) and none of the requests a feed
	 * cannot be (an embed, a trackback, a preview, the robots.txt), and it must be a feed. It reads the query WordPress already built and nothing else; the feed output asks it at every use.
	 *
	 * @param HeadOutput $head  The shared head output, which decides who owns the front end.
	 * @param FrontGate  $front The gate of the front end (only its read-request check is used).
	 * @return Closure(): bool
	 */
	private static function feed_frontend( HeadOutput $head, FrontGate $front ): Closure {
		return static function () use ( $head, $front ): bool {
			if ( ! $head->should_run() || ! $front->read_request() ) {
				return false;
			}

			if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) ) {
				return false;
			}

			return is_feed() && ! ( is_robots() || is_embed() || is_trackback() || is_preview() );
		};
	}

	/**
	 * The one management service (the screen, the editor boxes and the MCP tools share it), built on the first call and kept.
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
	 * Hooks the screen's form target and the editor boxes (a post box, the rows of a term). Called on admin requests only, whatever the switch of the module says.
	 */
	public function register_admin(): TechnicalPanel {
		$management = $this->management();
		$panel      = new TechnicalPanel( $management, $this->gate->closure( Permission::SETTINGS ) );

		$panel->register();
		( new TechnicalEditor( $this->support, $management ) )->register();

		return $panel;
	}
}
