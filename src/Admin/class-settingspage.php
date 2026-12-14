<?php
/**
 * Magnero SEO admin area: the menu, the screens and the settings form.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\CustomFields\Variables;
use MagneroSEO\Domain\DefaultImageCheck;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\SettingsSchema;
use MagneroSEO\Domain\Setup\Fingerprint;
use MagneroSEO\Domain\Sitemap\Diagnosis;
use MagneroSEO\Domain\Sitemap\HtmlCursor;
use MagneroSEO\Domain\Sitemap\Route;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\TemplateEngine;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\Access\Administration;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Localization\SettingsIssueMessages;
use MagneroSEO\Infrastructure\WordPress\Localization\VersionMessages;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommercePrefsStore;
use MagneroSEO\Infrastructure\WordPress\Commerce\Dependencies;
use MagneroSEO\Infrastructure\WordPress\Commerce\EddDownloads;
use MagneroSEO\Infrastructure\WordPress\Commerce\Functions;
use MagneroSEO\Infrastructure\WordPress\Commerce\InventoryReader;
use MagneroSEO\Infrastructure\WordPress\Commerce\PageIds;
use MagneroSEO\Infrastructure\WordPress\Commerce\WooProducts;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Catalog as AcfCatalog;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Provider as AcfProvider;
use MagneroSEO\Infrastructure\WordPress\Local\LocalPrefsStore;
use MagneroSEO\Infrastructure\WordPress\Local\LocationRepository;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\NotFound\Management as NotFoundManagement;
use MagneroSEO\Infrastructure\WordPress\NotFound\Schedule as NotFoundSchedule;
use MagneroSEO\Infrastructure\WordPress\NotFound\SettingsStore as NotFoundSettings;
use MagneroSEO\Infrastructure\WordPress\NotFound\Store as NotFoundStore;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management as RulesManagement;
use MagneroSEO\Infrastructure\WordPress\RestController;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Setup\Guide;
use MagneroSEO\Infrastructure\WordPress\Setup\ProgressStore;
use MagneroSEO\Infrastructure\WordPress\Setup\RepositoryPort;
use MagneroSEO\Infrastructure\WordPress\Sitemap\HtmlOutput;
use MagneroSEO\Infrastructure\WordPress\Sitemap\RobotsFile;
use MagneroSEO\Modules\Registry;
use WP_Post;
use WP_Rewrite;
use WP_Term;

/**
 * The Magnero SEO admin area: a top level menu with one entry per screen (AdminNavigation lists them) and one settings form, which
 * posts to admin-post.php and is saved by save_settings() (the nonce, the manage_options check, the validation of the one settings
 * schema and the messages of the Settings API as options.php keeps them, and the write over the document the form was checked
 * against, see save_settings()). A form that was printed before another writer changed the settings, an overview switch included
 * (the switches save through the REST route without a reload), is never saved over the newer settings: the save is refused with a message that
 * says to load the page again, and the form is not quietly brought up to date, because it would then write its old values of the other settings.
 * Every page prints the same document: all screens are on it, the one that was asked for is marked as current, and a
 * script (AdminAssets) that runs only on these pages then shows one screen at a time. Without the script nothing is hidden,
 * every setting is on the page and the form saves.
 *
 * The page is the shell of the original design inside the WordPress frame (which stays as it is): a plugin navigation in four groups (General, Site settings, Improve, Manage; nav_groups()) that
 * lists only the screens the person may open, a top bar with the breadcrumb and a help link, the content canvas and a footer. Under the width of a phone the navigation is a drawer that the script opens
 * with a menu button; without the script it simply stays above the content. The shell adds no route, no request and no field.
 *
 * The five module cards of the overview each carry a switch (render_dashboard()). The script binds it and saves one module setting
 * at once through the REST settings route (toggle_data() hands it the two REST addresses and the REST nonce); the capability, the
 * nonce and the blocked-settings checks are those of that route. The page itself adds no route and no write path.
 *
 * Five more cards (the technical module, the link checker and each of the news, video and podcast outputs) have a module whose flag is saved in a row of its own, so the route of the settings
 * cannot save it and the settings form has no field for it. Their switches are bound by the same script but saved by the adapter ModuleControl (its own route and the same nonce), through the
 * very service of each module; what they show is the saved choice read fresh from that service, a saved On is never printed as "Running", and an output that cannot serve says why. Without the
 * adapter, the script or the permission these cards have their badge and their link to their screen only, as before.
 *
 * The form is the complete settings document: whatever it does not post is reset to its default by the sanitiser. Every
 * setting has a visible control, wherever its screen is: the five module switches (the redirect one is printed once, on the
 * Modules screen), the title and description templates, the indexing and social choices, the sitemap ones (the Sitemap section
 * and the "sitemap" choice of every post type and taxonomy row), the site identity ones (a type select, a name field and the
 * media library ID of the logo) and the redirect hosts (one text area on the Redirects screen, one host name per line). Only what
 * is stored for a post type or taxonomy that has no row here (one that is not registered at the moment) travels as hidden
 * fields, so that saving the form keeps it as it is; a value that is not set is simply not posted.
 *
 * Who sees what is decided by the gate (the role policy over WordPress capabilities), the same question the forms and the services ask. An administrator
 * (manage_options) opens every screen. Somebody else opens only a screen that follows the gate (AdminNavigation::follows_gate()) and whose permission the gate
 * grants them: the menu has only those entries, the page prints only those screens, and a screen that is not offered answers 403. A page printed for such a
 * person has no settings form at all (the form is the whole settings document, with the security options in it, and is saved by save_settings() for administrators
 * only), no module switch of the overview and no list of the sites a redirect may reach: the screens of the rules, the log, the locations and the shop have forms
 * of their own that ask the same gate. Without the script, nothing of this changes.
 *
 * Planned screens only say that they are planned. They have no control, make no request, save nothing and show no sample
 * data. The data check is a form of its own (DataPanel) and stays outside the settings form.
 *
 * The Redirects screen has three sections: the rules (RedirectPanel: a list, a form and buttons, each control owned by a form of its own that
 * is printed after the settings form), the state of the module (its switch itself is on the Modules screen) and the list of other sites a
 * redirect may lead to. The 404 monitor (NotFoundPanel) and Local SEO (LocalPanel) screens sit outside the settings form, with plain forms
 * of their own. All three read their data only when they are the page that was asked for, and the script opens them by a full page load.
 */
final class SettingsPage {

	/**
	 * The icon of the top level menu entry: the "seo" icon of Hugeicons Free (Stroke Rounded, MIT License, copyright Hugeicons;
	 * the files and the licence text are in assets/admin/hugeicons/) as an inline SVG that WordPress paints in the colour of the
	 * admin scheme. WordPress only rewrites fill="..." in such an icon, so the strokes of the icon are the mask of one filled
	 * rectangle; the mask has no fill attribute (fill-opacity 0), and the colour is the one WordPress puts on the rectangle.
	 */
	private const MENU_ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCI+PG1hc2sgaWQ9Im0iIG1hc2tVbml0cz0idXNlclNwYWNlT25Vc2UiIHg9IjAiIHk9IjAiIHdpZHRoPSIyNCIgaGVpZ2h0PSIyNCI+PGcgZmlsbC1vcGFjaXR5PSIwIiBzdHJva2U9IiNmZmYiIHN0cm9rZS13aWR0aD0iMS41IiBzdHJva2UtbGluZWNhcD0icm91bmQiPjxwYXRoIGQ9Ik01IDIwTDcuNDEyODYgMTcuNTg3MU03LjQxMjg2IDE3LjU4NzFDOC4yMTcxNSAxOC4zOTE0IDkuMzI4MjYgMTguODg4OSAxMC41NTU2IDE4Ljg4ODlDMTMuMDEwMiAxOC44ODg5IDE1IDE2Ljg5OSAxNSAxNC40NDQ0QzE1IDExLjk4OTggMTMuMDEwMiAxMCAxMC41NTU2IDEwQzguMTAwOTYgMTAgNi4xMTExMSAxMS45ODk4IDYuMTExMTEgMTQuNDQ0NEM2LjExMTExIDE1LjY3MTcgNi42MDg1NyAxNi43ODI5IDcuNDEyODYgMTcuNTg3MVoiLz48cGF0aCBkPSJNMyAxNS4xODc3QzIuMzYzOTQgMTQuMDkxNCAyIDEyLjgxOTEgMiAxMS40NjIzQzIgNy4zNDA5OSA1LjM1Nzg2IDQgOS41IDRIMTQuNUMxOC42NDIxIDQgMjIgNy4zNDA5OSAyMiAxMS40NjIzQzIyIDE0LjcxMTQgMTkuOTEzIDE3LjQ3NTYgMTcgMTguNSIvPjwvZz48L21hc2s+PHJlY3Qgd2lkdGg9IjI0IiBoZWlnaHQ9IjI0IiBmaWxsPSIjYTdhYWFkIiBtYXNrPSJ1cmwoI20pIi8+PC9zdmc+';

	/**
	 * Position of the top level entry in the admin menu.
	 */
	private const MENU_POSITION = 58.5;

	/**
	 * Page slug of the top level entry: the slug of the overview screen, AdminNavigation::slug( AdminNavigation::DASHBOARD ).
	 * It is spelled out as a plain string because Plugin Check reads the slug argument of the menu calls statically; where it
	 * cannot, it takes the first argument, the visible title, for the prefix of the code.
	 */
	private const MENU_SLUG = 'magnero-seo-dashboard';

	/**
	 * Page slug of the earlier Settings page, AdminNavigation::ALIAS_SLUG; a plain string for the same reason.
	 */
	private const ALIAS_SLUG = 'magnero-seo';

	/**
	 * The setting that the switch of each overview card saves, by module id: the same five settings as the switches of the Modules screen.
	 */
	private const MODULE_SWITCHES = array(
		'metadata'  => 'metadata_enabled',
		'social'    => 'social_enabled',
		'schema'    => 'schema_enabled',
		'sitemap'   => 'sitemap_enabled',
		'redirects' => 'redirects_enabled',
	);

	/**
	 * The screens whose fields choose an image: the media library is loaded for them (and only for a person who may upload).
	 */
	private const MEDIA_SCREENS = array( 'titles', 'schema', 'local', 'setup' );

	/**
	 * The screens whose sections the script shows as the vertical settings navigation of the original design (the sections of every other screen keep a row of tabs).
	 */
	private const SETTINGS_LAYOUT = array( 'general', 'titles', 'sitemaps' );

	/**
	 * The screens AdminNavigation knows that this page never offers: no menu entry, no screen, nobody may open them. The central panel for several sites is a separate application, not a screen of this admin.
	 */
	private const HIDDEN_SCREENS = array( 'central' );

	/**
	 * The entries under the top level menu entry that stay plain links above the groups, in the order they are shown: the overview, and the setup guide while
	 * the person is given its entry.
	 */
	private const MENU_DIRECT = array( 'dashboard', 'setup' );

	/**
	 * The groups of the entries under the top level menu entry, below the direct entries, in the order they are shown, each with its screens in the order they
	 * are shown: with MENU_DIRECT the one map of screens to their place in the menu. The sub entries are still added in the order of AdminNavigation (without
	 * the script the menu is that plain list of links); the script (menu-groups.js) moves the existing entries into this order and puts a button above each
	 * group that folds it. An entry that neither names stays after the groups, without a group, so it is never left out.
	 */
	private const MENU_GROUPS = array(
		'settings'   => array( 'general', 'titles', 'schema', 'technical', 'local', 'commerce' ),
		'sitemaps'   => array( 'sitemaps', 'special-sitemaps' ),
		'content'    => array( 'content', 'links', 'redirects', '404' ),
		'reports'    => array( 'analytics', 'audit' ),
		'management' => array( 'modules', 'connections', 'mcp', 'roles', 'tools', 'presentation', 'help' ),
	);

	/**
	 * The action of the settings form: the name of the admin-post.php action that saves it, and the action of its nonce.
	 */
	private const SAVE_ACTION = 'magneroseo_save_settings';

	/**
	 * The element id of the settings form, which the field of the general settings (outside the form) points at.
	 */
	private const FORM_ID = 'magneroseo-settings-form';

	/**
	 * The field of the settings form, outside the document it posts, that names the document the form was printed from: its fingerprint.
	 */
	private const BASIS_FIELD = 'magneroseo_settings_basis';

	/**
	 * The two settings of the ACF field mapping. The settings form posts them from the card of the Titles screen (CustomFieldsPanel); a form that does not carry them, because it was printed without
	 * the card, never resets them: the stored values are kept (see save_posted()).
	 */
	private const ACF_FIELDS = array( 'acf_enabled', 'acf_mappings' );

	/**
	 * The card of the ACF field mapping on the Titles screen.
	 *
	 * @var CustomFieldsPanel
	 */
	private CustomFieldsPanel $custom_fields_panel;

	/**
	 * The reader of the mapped ACF fields for the real pages the previews are made from, null for none (the previews then carry no field value).
	 *
	 * @var AcfProvider|null
	 */
	private ?AcfProvider $custom_fields_provider;

	/**
	 * The screens and their page slugs.
	 *
	 * @var AdminNavigation
	 */
	private AdminNavigation $navigation;

	/**
	 * The stylesheets and the script.
	 *
	 * @var AdminAssets
	 */
	private AdminAssets $assets;

	/**
	 * The rule management section of the Redirects screen.
	 *
	 * @var RedirectPanel
	 */
	private RedirectPanel $redirect_panel;

	/**
	 * The 404 monitor screen.
	 *
	 * @var NotFoundPanel
	 */
	private NotFoundPanel $notfound_panel;

	/**
	 * The Local SEO screen.
	 *
	 * @var LocalPanel
	 */
	private LocalPanel $local_panel;

	/**
	 * The shop SEO screen.
	 *
	 * @var CommercePanel
	 */
	private CommercePanel $commerce_panel;

	/**
	 * The Roles & access screen.
	 *
	 * @var RolesPanel
	 */
	private RolesPanel $roles_panel;

	/**
	 * The setup guide screen.
	 *
	 * @var SetupPanel
	 */
	private SetupPanel $setup_panel;

	/**
	 * The advanced schema part of the Schema screen (the types, the templates and their entries); null when none was given, which leaves the screen
	 * with the site identity only.
	 *
	 * @var SchemaPanel|null
	 */
	private ?SchemaPanel $schema_panel;

	/**
	 * Why the import, export, bulk editing and revision controls are not on the Data screen ("multisite" or "unavailable"); an empty text while they are.
	 *
	 * @var string
	 */
	private string $portability_reason;

	/**
	 * The adapter behind the switches of the sixteen overview cards whose module keeps its own saved flag (see own_module_cards()); null when none was given, which leaves
	 * those cards with their badge and their link only.
	 *
	 * @var ModuleControl|null
	 */
	private ?ModuleControl $control;

	/**
	 * The saved state of the five families of those cards, read once for this page by family_states(); null until it was asked for.
	 *
	 * @var array<string, array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}>|null
	 */
	private ?array $family_states = null;

	/**
	 * The gate of the role policy: the one question every screen, form and service asks.
	 *
	 * @var Gate
	 */
	private Gate $gate;

	/**
	 * What prints the screens that have a panel of their own (the content analysis, the links, the audit, the connections and the analytics), by screen
	 * id: called only for the screen that is the page, because those screens read their own data.
	 *
	 * @var array<string, Closure>
	 */
	private array $bodies;

	/**
	 * The screen of every admin page this class added, by the hook suffix of the page.
	 *
	 * @var array<string, string>
	 */
	private array $hooks = array();

	/**
	 * What this request found out about who may open which screen.
	 *
	 * @var array<string, bool>
	 */
	private array $opens = array();

	/**
	 * The places of the menu entries the current person was given, for the menu script: the element id of the top level entry, the page slugs of the direct
	 * entries and, per group, its words and the page slugs of its entries. Empty until the menu was added, and when the person was given no entry.
	 *
	 * @var array{menu?: string, direct?: string[], groups?: list<array{id: string, label: string, pages: string[]}>}
	 */
	private array $menu_groups = array();

	/**
	 * The real pages the previews of the Titles screen are made from, by context (home, global, group:slug); null until they were looked up, which happens only
	 * while that screen is the page.
	 *
	 * @var array<string, array{values: array<string, string>, url: string, sample: string}>|null
	 */
	private ?array $previews = null;

	/**
	 * The id of the screen the page that is being printed was asked for (validated and authorized by render_screen()); the area of that screen alone is marked as the initial one, so
	 * that the stylesheet can leave every other screen unpainted from the first paint on, before the script of the page has run. Empty outside render_screen().
	 *
	 * @var string
	 */
	private string $initial_screen = '';

	/**
	 * Creates the settings page.
	 *
	 * @param SettingsRepository     $settings  Settings repository.
	 * @param ObjectSupport          $support   Post type and taxonomy support list.
	 * @param PluginInspector        $inspector Detector of other SEO plugins.
	 * @param DataPanel              $data      Data check and migration block.
	 * @param Registry               $modules   Registry of the front end modules, as booted for this request.
	 * @param RedirectPanel|null     $redirects The rule management of the Redirects screen; one over this site when null.
	 * @param NotFoundPanel|null     $notfound  The 404 monitor screen; one over this site when null.
	 * @param LocalPanel|null        $local     The Local SEO screen; one over this site when null.
	 * @param CommercePanel|null     $commerce  The shop SEO screen; one over this site when null.
	 * @param Gate|null              $gate      The gate of the role policy; one over this site when null.
	 * @param RolesPanel|null        $roles     The Roles & access screen; one over this site when null.
	 * @param SetupPanel|null        $setup     The setup guide screen; one over this site when null.
	 * @param array<string, Closure> $bodies    What prints each further screen that has a panel of its own (a closure that prints the content of the screen, called only while that screen is the page), by screen id; a screen that is READY and has no entry here prints a note instead.
	 * @param SchemaPanel|null       $schema    The advanced schema part of the Schema screen (types, templates, entries, preview); none when null, and the screen then holds the site identity only.
	 * @param string                 $portable  Why the controls of the portability family are not on the Data screen ("multisite" or "unavailable"); an empty text (the default) while they are, or for a page built by hand.
	 * @param ModuleControl|null     $control   The adapter behind the switches of the sixteen cards of the overview whose module keeps its own saved flag; none when null (those cards then have no switch: the link to their screen is the way to change them).
	 * @param CustomFieldsPanel|null $acf_panel The card of the ACF field mapping on the Titles screen; one over the registered ACF fields of this site when null.
	 * @param AcfProvider|null       $acf       The reader of the mapped ACF fields, used for the real pages the previews are made from; none when null (the previews then carry no field value).
	 * @param TechnicalPanel|null    $technical The forms of the technical module that stand in the Links and Webmaster tools sections of the general settings; none when null (those sections then say so).
	 * @param DiagnosticsPanel|null  $crumbs    The forms of the diagnostics that stand in the Breadcrumbs and robots.txt sections of the general settings; none when null (those sections then say so).
	 * @param AiPanel|null           $llms      The form of the llms.txt guide that stands in the llms.txt section of the general settings; none when null (that section then says so).
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly ObjectSupport $support,
		private readonly PluginInspector $inspector,
		private readonly DataPanel $data,
		private readonly Registry $modules,
		?RedirectPanel $redirects = null,
		?NotFoundPanel $notfound = null,
		?LocalPanel $local = null,
		?CommercePanel $commerce = null,
		?Gate $gate = null,
		?RolesPanel $roles = null,
		?SetupPanel $setup = null,
		array $bodies = array(),
		?SchemaPanel $schema = null,
		string $portable = '',
		?ModuleControl $control = null,
		?CustomFieldsPanel $acf_panel = null,
		?AcfProvider $acf = null,
		private readonly ?TechnicalPanel $technical = null,
		private readonly ?DiagnosticsPanel $crumbs = null,
		private readonly ?AiPanel $llms = null,
	) {
		$this->bodies                 = $bodies;
		$this->schema_panel           = $schema;
		$this->control                = $control;
		$this->custom_fields_panel    = $acf_panel ?? new CustomFieldsPanel( AcfCatalog::wordpress() );
		$this->custom_fields_provider = $acf;
		$this->navigation             = new AdminNavigation();
		$this->assets                 = new AdminAssets( dirname( __DIR__, 2 ) . '/magnero-seo.php', defined( 'MAGNERO_SEO_VERSION' ) ? (string) MAGNERO_SEO_VERSION : '0' );
		$this->gate                   = $gate ?? Gate::for_site();

		// Without panels from the bootstrap (a page built by hand), the panels are built over this site; nothing is hooked or read here. Each is given the
		// closure of its permission, the same one its management service asks, so that the page, the form and the service cannot disagree.
		$can_rules            = $this->gate->closure( Permission::REDIRECTS );
		$can_local            = $this->gate->closure( Permission::LOCAL );
		$rules                = RulesManagement::for_current_site( $can_rules );
		$schedule             = new NotFoundSchedule();
		$this->redirect_panel = $redirects ?? new RedirectPanel( $rules, $can_rules );
		$this->notfound_panel = $notfound ?? new NotFoundPanel( new NotFoundManagement( NotFoundStore::for_current_site(), new NotFoundSettings( $schedule ), $rules, $can_rules, $schedule ), null, $can_rules );
		$this->local_panel    = $local ?? new LocalPanel( new LocationRepository( OwnedData::OPTION_LOCAL_LOCATIONS ), new LocalPrefsStore( OwnedData::OPTION_LOCAL_PREFS ), $settings, $inspector, $modules, null, $can_local );
		$this->commerce_panel = $commerce ?? self::default_commerce_panel( $settings, $inspector, $modules, $can_local, $this->assets->enqueue_commerce_editor( ... ) );
		$this->roles_panel    = $roles ?? new RolesPanel( new Administration( $this->gate->policy(), $this->gate->closure( Permission::POLICY ) ), $this->gate );
		$this->setup_panel    = $setup ?? new SetupPanel( new Guide( new ProgressStore(), new RepositoryPort( $settings ), $this->gate->closure( Permission::SETTINGS ), null, null, Guide::local_facts( ... ) ), $inspector, $this->gate );

		$this->portability_reason = $portable;
	}

	/**
	 * The shop SEO screen over this site, for a page that is built without one: the same objects the bootstrap builds, nothing read or hooked here.
	 *
	 * @param SettingsRepository $settings      Settings repository.
	 * @param PluginInspector    $inspector     Detector of other SEO plugins.
	 * @param Registry           $modules       Registry of the front end modules.
	 * @param Closure            $can           Gives true while the current person may manage the local and shop settings.
	 * @param Closure            $editor_assets Enqueues the script of the product drawer (AdminAssets::enqueue_commerce_editor()); the panel calls it only when it prints a drawer with SEO fields for a product the person may change.
	 */
	private static function default_commerce_panel( SettingsRepository $settings, PluginInspector $inspector, Registry $modules, Closure $can, Closure $editor_assets ): CommercePanel {
		$api  = new Functions();
		$deps = new Dependencies( $api );

		return new CommercePanel( new CommercePrefsStore( OwnedData::OPTION_COMMERCE_PREFS ), $deps, array( new WooProducts( $api ), new EddDownloads( $api ) ), new PageIds( $api, $deps ), new InventoryReader( MetaRepository::for_posts() ), $settings, $inspector, $modules, null, $can, $editor_assets );
	}

	/**
	 * Hooks the admin menu and the save of the settings form. Nothing else is hooked here: the assets are hooked only once one of the Magnero SEO pages loads.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'save_settings' ) );
	}

	/**
	 * Saves the settings form: the request of admin-post.php that the form posts.
	 *
	 * Saving through options.php wrote the posted document over whatever was stored, so an administrator who had the page open while another one changed the settings took that change back by pressing "Save" (the
	 * hosts a redirect may go to and the deletion of the data on uninstall above all). The form is saved here instead, and the rules are the ones options.php had, with the missing one added:
	 *
	 *  - the right to manage the settings and the nonce of the action come first (the request dies with a 403 without them);
	 *  - the settings are read ONCE (a snapshot: the document, the reason it can not be written and the exact bytes of the row), and the fingerprint of that read has to be the one the form carries, in a
	 *    field of its own outside the document (the document the form was printed from): a form without it fails closed, a form printed from settings that changed since is refused (the overview
	 *    switches, which save through the REST route without a reload, change the settings too: the next save of a form that was printed before is refused the same way, with the message that says to
	 *    load the page again, and the form is never silently brought up to date, because it would then write its old values of every other setting over the new ones);
	 *  - the posted document is validated by the one settings schema, as the sanitiser of the Settings API does (what the form does not post is reset to its default), and a document of a newer version
	 *    is never written;
	 *  - the document is written over THAT snapshot by a conditional write on its exact bytes (SettingsRepository::save_from()): a row that changed after the check is a refused write, never an overwrite;
	 *  - the person is sent back to the screen the form was printed for (the safe referer of WordPress, else the overview), with the messages of the Settings API kept for the next page the way
	 *    options.php keeps them: "Settings saved." only when the settings were saved, and an error, never a success, for everything else.
	 *
	 * The sanitiser of the Settings API stays on the option for every other writer of the option (it validates, it does not make a write safe from a concurrent one).
	 */
	public function save_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form saves settings.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::SAVE_ACTION );

		// Tags are stripped while percent-encoding (e.g. default social image URLs) and line breaks stay intact; the settings schema validates every field strictly.
		$posted = isset( $_POST[ SettingsRepository::OPTION ] ) ? map_deep( wp_unslash( $_POST[ SettingsRepository::OPTION ] ), 'wp_strip_all_tags' ) : null;
		$basis  = isset( $_POST[ self::BASIS_FIELD ] ) && is_string( $_POST[ self::BASIS_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::BASIS_FIELD ] ) ) : '';
		$errors = $this->save_posted( $posted, $basis );

		if ( array() === $errors ) {
			add_settings_error( 'general', 'settings_updated', __( 'Settings saved.', 'magnero-seo' ), 'success' );
		}

		foreach ( $errors as $error ) {
			add_settings_error( SettingsRepository::OPTION, $error['code'], $error['message'] );
		}

		set_transient( 'settings_errors', get_settings_errors(), 30 );

		$referer = wp_get_referer();

		wp_safe_redirect( add_query_arg( 'settings-updated', 'true', is_string( $referer ) && '' !== $referer ? $referer : admin_url( 'admin.php?page=' . self::MENU_SLUG ) ) );
		exit;
	}

	/**
	 * Checks and writes the posted settings document over the snapshot it was checked against (see save_settings()).
	 *
	 * @param mixed  $posted The posted document, as the browser sent it.
	 * @param string $basis  The fingerprint of the document the form was printed from; empty for a form that carries none.
	 * @return list<array{code: string, message: string}> Why nothing was saved; empty when the settings were saved.
	 */
	private function save_posted( mixed $posted, string $basis ): array {
		if ( ! is_array( $posted ) ) {
			return array(
				array(
					'code'    => 'magneroseo_invalid_settings',
					'message' => __( 'The settings were not saved: the submitted value is not a settings document.', 'magnero-seo' ),
				),
			);
		}

		$taken = $this->settings->fresh();

		if ( null !== $taken['blocker'] ) {
			return array(
				array(
					'code'    => 'magneroseo_' . $taken['blocker']->code,
					'message' => __( 'The settings were not saved.', 'magnero-seo' ) . ' ' . VersionMessages::message( $taken['blocker'] ),
				),
			);
		}

		$changed = array(
			array(
				'code'    => 'magneroseo_settings_changed',
				'message' => __( 'The settings were not saved: they changed while this page was open. Load the page again and make the change again.', 'magnero-seo' ),
			),
		);

		if ( '' === $basis || ! hash_equals( Fingerprint::of( $taken['settings']->to_array() ), $basis ) ) {
			return $changed;
		}

		$input = SettingsSchema::coerce_form( $posted );

		// The ACF field mapping is posted by its own card. A form that does not carry it (printed without the card) does not mean "none": the stored values are kept, the way a switch that is
		// not on the form is never reset. When the form does carry it, it is the whole mapping (an empty list removes it) and is judged together with the templates of the same form.
		$stored = $taken['settings']->to_array();

		foreach ( self::ACF_FIELDS as $field ) {
			if ( ! array_key_exists( $field, $input ) ) {
				$input[ $field ] = $stored[ $field ];
			}
		}

		$parsed = SettingsSchema::parse( $input, null, null, $taken['settings'] );
		$errors = array();

		// Presented against the final coerced input (with the stored ACF fields put back) and the settings taken above: exactly what was judged, no type lists.
		$issues = array() === $parsed['issues'] ? array() : SettingsIssueMessages::project( $parsed['issues'], $input, null, null, $taken['settings'] );

		foreach ( $issues as $issue ) {
			$errors[] = array(
				'code'    => 'magneroseo_' . $issue->code,
				'message' => __( 'The settings were not saved.', 'magnero-seo' ) . ' ' . $issue->message,
			);
		}

		if ( array() !== $errors ) {
			return $errors;
		}

		return match ( $this->settings->save_from( $taken, Settings::from_stored( $input ) ) ) {
			SettingsRepository::WRITE_WRITTEN, SettingsRepository::WRITE_UNCHANGED => array(),
			SettingsRepository::WRITE_STALE => $changed,
			default => array(
				array(
					'code'    => 'magneroseo_write_failed',
					'message' => __( 'The settings could not be saved.', 'magnero-seo' ),
				),
			),
		};
	}

	/**
	 * Adds the menu: the top level entry with one sub entry per screen the person may open, and the earlier Settings page as an alias (for administrators).
	 * The entries are the screens that can_open() allows, so the menu never offers what the page or a form would refuse. Their groups (MENU_GROUPS) are
	 * handed to the menu script, which groups and folds them; without the script every entry is a plain link.
	 */
	public function add_page(): void {
		$this->hooks       = array();
		$this->opens       = array();
		$this->menu_groups = array();

		$ids = array_values( array_filter( $this->navigation->ids(), fn ( string $id ): bool => $this->can_open( $id ) ) );

		// Someone who may open no screen gets no entry and no hook.
		if ( array() === $ids ) {
			return;
		}

		// A finished setup guide leaves the menu (its entry and its place in the groups), never its page: it is added under no parent (core's hidden page), so its
		// address, the plugin row link, the link of the General settings and the restart still open it, with the same permission. A guide that is the only screen stays listed.
		$listed = in_array( 'setup', $ids, true ) && $this->setup_panel->menu_hidden() ? array_values( array_diff( $ids, array( 'setup' ) ) ) : $ids;
		$listed = array() === $listed ? $ids : $listed;

		// The entry leads to the overview; a person who may not see it is led to the first screen that they may open.
		$top      = in_array( AdminNavigation::DASHBOARD, $listed, true ) ? AdminNavigation::DASHBOARD : $listed[0];
		$top_slug = AdminNavigation::DASHBOARD === $top ? self::MENU_SLUG : $this->navigation->slug( $top );
		$top_hook = add_menu_page( 'Magnero SEO', 'Magnero SEO', $this->menu_capability( $top ), $top_slug, array( $this, 'render' ), self::MENU_ICON, self::MENU_POSITION );

		$this->remember( $top_hook, $top );
		$this->group_menu( $top_hook, $listed );

		foreach ( $ids as $id ) {
			$parent = in_array( $id, $listed, true ) ? $top_slug : '';
			$label  = $this->screen_label( $id );
			$menu   = $this->navigation->is_planned( $id )
				? sprintf(
					/* translators: 1: name of a screen, 2: the word that marks a screen that is only announced */
					__( '%1$s · %2$s', 'magnero-seo' ),
					$label,
					__( 'Soon', 'magnero-seo' )
				)
				: $label;

			$this->remember( add_submenu_page( $parent, $label, esc_html( $menu ), $this->menu_capability( $id ), $this->navigation->slug( $id ), array( $this, 'render' ) ), $id );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// The page of earlier versions. It only leads to the new pages, so that old links and the data check keep working.
		$alias = add_options_page( 'Magnero SEO', 'Magnero SEO', 'manage_options', self::ALIAS_SLUG, array( $this, 'render' ) );

		if ( is_string( $alias ) ) {
			add_action( 'load-' . $alias, array( $this, 'redirect_alias' ) );
		}
	}

	/**
	 * Whether the current person may open a screen: an administrator opens every screen; anybody else only a screen that follows the gate and whose
	 * permission the gate grants them. The menu, the page and the script all ask this, and the forms and services of the screen ask the gate itself.
	 *
	 * @param string $id Screen id.
	 */
	private function can_open( string $id ): bool {
		if ( ! isset( $this->opens[ $id ] ) ) {
			$this->opens[ $id ] = $this->navigation->has( $id ) && ! in_array( $id, self::HIDDEN_SCREENS, true ) && ( current_user_can( 'manage_options' ) || ( $this->navigation->follows_gate( $id ) && $this->gate->allows( $this->navigation->permission( $id ) ) ) );
		}

		return $this->opens[ $id ];
	}

	/**
	 * The capability WordPress is given for the menu entry of a screen: manage_options for an administrator, else the WordPress floor of the permission of the
	 * screen, which the gate has already found that the person holds, so that WordPress's own page check never refuses what this page allows.
	 *
	 * @param string $id Screen id.
	 */
	private function menu_capability( string $id ): string {
		return current_user_can( 'manage_options' ) ? 'manage_options' : (string) ( Permission::floor( $this->navigation->permission( $id ) ) ?? 'manage_options' );
	}

	/**
	 * The words of a group of the menu.
	 *
	 * @param string $group Group id, a key of MENU_GROUPS.
	 */
	private function menu_group_label( string $group ): string {
		return match ( $group ) {
			'settings' => __( 'SEO Settings', 'magnero-seo' ),
			'sitemaps' => __( 'Sitemaps', 'magnero-seo' ),
			'content' => __( 'Content & Links', 'magnero-seo' ),
			'reports' => __( 'Reports', 'magnero-seo' ),
			default => __( 'Management', 'magnero-seo' ),
		};
	}

	/**
	 * Keeps the direct entries and the groups of the entries the person was given for the menu script, and hooks the script and its style for every admin page, because the menu is on
	 * every admin page. A group none of whose screens the person may open is left out.
	 *
	 * @param string|false $top_hook Hook suffix of the top level entry that WordPress returned.
	 * @param string[]     $ids      The screens the person was given an entry for.
	 */
	private function group_menu( string|false $top_hook, array $ids ): void {
		if ( ! is_string( $top_hook ) || '' === $top_hook ) {
			return;
		}

		$groups = array();

		foreach ( self::MENU_GROUPS as $group => $screens ) {
			$pages = array_map( array( $this->navigation, 'slug' ), array_values( array_intersect( $screens, $ids ) ) );

			if ( array() !== $pages ) {
				$groups[] = array(
					'id'    => $group,
					'label' => $this->menu_group_label( $group ),
					'pages' => $pages,
				);
			}
		}

		// The element id WordPress prints on the top level entry: its hook suffix with every other character made a hyphen (wp-admin/menu-header.php).
		$this->menu_groups = array(
			'menu'   => (string) preg_replace( '|[^a-zA-Z0-9_:.]|', '-', $top_hook ),
			'direct' => array_map( array( $this->navigation, 'slug' ), array_values( array_intersect( self::MENU_DIRECT, $ids ) ) ),
			'groups' => $groups,
		);

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_menu_groups' ) );
		add_action( 'adminmenu', array( $this, 'print_menu_groups' ) );
	}

	/**
	 * Enqueues the small script and style that fold the groups of the menu, on every admin page (not the assets of the Magnero SEO screens).
	 */
	public function enqueue_menu_groups(): void {
		if ( array() !== $this->menu_groups ) {
			$this->assets->enqueue_menu_groups( $this->menu_groups );
		}
	}

	/**
	 * Prints the menu script right after the menu (the "adminmenu" action runs at the end of the menu list), so that the groups are folded before the page is
	 * drawn and the menu does not jump. On a page without the menu the script is printed in the footer, where it finds no menu and does nothing.
	 */
	public function print_menu_groups(): void {
		if ( array() !== $this->menu_groups ) {
			$this->assets->print_menu_groups();
		}
	}

	/**
	 * Remembers the hook suffix of a page that was added, and asks to be told when that page loads.
	 *
	 * @param string|false $hook   Hook suffix that WordPress returned, false when the user may not see the page.
	 * @param string       $screen Screen id of the page.
	 */
	private function remember( string|false $hook, string $screen ): void {
		if ( ! is_string( $hook ) || '' === $hook ) {
			return;
		}

		$this->hooks[ $hook ] = $screen;

		add_action( 'load-' . $hook, array( $this, 'on_load' ) );
	}

	/**
	 * Runs only while one of the Magnero SEO pages loads: hooks the assets. No other admin page gets any of this. The setup page is served as the full screen
	 * wizard here (before any admin markup), and the request ends there; a request the wizard does not serve goes on as before.
	 */
	public function on_load(): void {
		$hook = substr( (string) current_action(), strlen( 'load-' ) );

		if ( 'setup' === ( $this->hooks[ $hook ] ?? null ) ) {
			$this->setup_panel->serve_wizard( $this->assets );
		}

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueues the styles and the script, and only for a Magnero SEO page.
	 *
	 * @param string $hook_suffix Hook suffix of the admin page that is loading.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( ! isset( $this->hooks[ $hook_suffix ] ) ) {
			return;
		}

		$screen = $this->hooks[ $hook_suffix ];

		// The media library is loaded only for the screens whose fields choose an image, and only for somebody who may upload.
		if ( in_array( $screen, self::MEDIA_SCREENS, true ) && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}

		$this->assets->enqueue( $this->script_data(), $this->ui_data( $screen ) );

		// The rows of the ACF field mapping are on the page (in the settings form) for administrators only, so only they are given the script that adds and clears them.
		if ( current_user_can( 'manage_options' ) ) {
			$this->assets->enqueue_custom_fields();
		}
	}

	/**
	 * What the shared interface script gets to know besides its words: the real pages the title previews are made from (only while the Titles screen is the
	 * page) and the name of the separator field they follow. No setting is in it, and no page that is not public.
	 *
	 * @param string $screen The screen that is the page.
	 * @return array<string, mixed>
	 */
	private function ui_data( string $screen ): array {
		$contexts = $this->preview_contexts( 'titles' === $screen );

		if ( array() === $contexts ) {
			return array();
		}

		return array(
			'preview' => array(
				'separator' => $this->name( 'separator' ),
				'contexts'  => $contexts,
			),
		);
	}

	/**
	 * The page of earlier versions leads to the new one: the screen of the data check when it is the return of a data check
	 * (WordPress adds settings-updated to it), the overview otherwise. The message of a data check is kept by WordPress for
	 * the next page that shows settings messages, and that is the page this leads to.
	 */
	public function redirect_alias(): void {
		// The query of this request, read through WordPress, not from the superglobal: only the settings-updated marker is kept.
		$query = array();

		if ( isset( $_SERVER['REQUEST_URI'] ) ) {
			parse_str( (string) wp_parse_url( add_query_arg( array() ), PHP_URL_QUERY ), $query );
		}

		$returned = isset( $query['settings-updated'] );
		$args     = array( 'page' => $this->navigation->slug( $returned ? AdminNavigation::TOOLS : AdminNavigation::DASHBOARD ) );

		if ( $returned ) {
			$args['settings-updated'] = 'true';
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Prints the admin page of the screen the request asked for (the page slug of a Magnero SEO screen; the overview for
	 * anything else, as for the pages of the data check and of the tests that have no slug).
	 */
	public function render(): void {
		$this->render_screen( $this->current_screen() );
	}

	/**
	 * Prints the admin page: the header, the messages, every screen and the settings form, with one screen marked as the
	 * current one. Every screen and every control is always on the page, whichever screen is marked, so that nothing a
	 * request does depends on the screen it came from.
	 *
	 * @param string $screen Screen id to mark as current; an unknown id marks the overview.
	 */
	public function render_screen( string $screen ): void {
		$current = $this->navigation->has( $screen ) ? $screen : AdminNavigation::DASHBOARD;

		if ( ! $this->can_open( $current ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		$settings = $this->settings->get();
		$data     = $settings->to_array();
		$blocked  = null !== $this->settings->blocker();

		// The settings form is the whole settings document and save_settings() saves it for administrators only, so it is printed only for them.
		$manage = current_user_can( 'manage_options' );

		$this->initial_screen = $current;

		echo '<div class="wrap magneroseo-admin" data-magneroseo-screen="' . esc_attr( $current ) . '" data-magneroseo-form="' . ( $this->navigation->has_form( $current ) ? '1' : '0' ) . '" data-magneroseo-blocked="' . ( $blocked ? '1' : '0' ) . '">';
		// The one place where a browser that runs scripts is told, before it paints anything below, that the page will show one screen at a time: it marks the wrapper it stands in, and app.css then leaves the
		// other screens unpainted. A browser without scripts never marks it and paints every screen; the script of the page takes the mark off again when it takes over (or finds that it cannot).
		wp_print_inline_script_tag( "document.currentScript.parentNode.classList.add('magneroseo-early');" );
		echo '<a class="magneroseo-skip" href="#magneroseo-main">' . esc_html__( 'Skip to the content', 'magnero-seo' ) . '</a>';
		echo '<div class="magneroseo-shell">';

		echo '<div class="magneroseo-workspace">';

		$this->render_topbar( $current );

		echo '<hr class="wp-header-end" />';
		echo '<p class="magneroseo-live" id="magneroseo-live" role="status"></p><p class="magneroseo-live" id="magneroseo-alert" role="alert"></p>';

		// WordPress prints these messages by itself only on the pages under Settings; on a page of our own it is done here, all of
		// them: the refusals of save_settings() and of the sanitiser (this option), the result of a data check and the "Settings saved" of save_settings().
		settings_errors();

		if ( $manage ) {
			$this->render_blocked();
			$this->render_conflicts();
		}

		echo '<div class="magneroseo-body" id="magneroseo-main" tabindex="-1">';

		if ( $this->can_open( 'dashboard' ) ) {
			$this->render_dashboard();
		}

		if ( $manage ) {
			// The form posts to admin-post.php (save_settings()), with the nonce of its action, the screen it was printed for (the script keeps that field up to date) and, outside the document it
			// posts, the fingerprint of the document it was printed from: what the save is checked against.
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( self::FORM_ID ) . '" class="magneroseo-form" data-magneroseo-form>';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '" />';
			wp_nonce_field( self::SAVE_ACTION );
			echo '<input type="hidden" name="' . esc_attr( self::BASIS_FIELD ) . '" value="' . esc_attr( Fingerprint::of( $data ) ) . '" />';

			$this->render_modules( $data );
			$this->render_titles( $data, 'titles' === $current );
			$this->render_sitemaps( $settings, $data, 'sitemaps' === $current );
			$this->render_schema( $settings, 'schema' === $current );
			$this->render_redirects( $settings, 'redirects' === $current, true );

			$this->render_kept_entries( 'post_types', $this->support->post_types(), $data['post_types'] );
			$this->render_kept_entries( 'taxonomies', $this->support->taxonomies(), $data['taxonomies'] );
			$this->render_savebar( $blocked );

			echo '</form>';

			// The general settings stand right after the settings form, outside it: their sections hold the forms of other screens (a form cannot sit inside another), and their one field of the settings
			// document points at the settings form with the form attribute, so the form posts it from every screen as before.
			$this->render_general( $data, AdminNavigation::GENERAL === $current );

			// The empty forms of the buttons of the Google Search Console row of the Sitemap screen (a form cannot sit inside the settings form, so those buttons point at them).
			do_action( 'magneroseo_sitemap_gsc_forms' ); // SitemapGooglePanel::FORMS_HOOK, written out so the prefix is visible to the checkers.
		} elseif ( $this->can_open( 'redirects' ) ) {
			// Nobody but an administrator may change the list of the sites a redirect may reach (a security setting), so that part is left out.
			$this->render_redirects( $settings, 'redirects' === $current, false );
		}

		// The forms of the rule controls (a form cannot sit inside the settings form, so these controls point at them).
		if ( 'redirects' === $current ) {
			$this->redirect_panel->render_forms();
		}

		// The same for the template controls of the Schema screen, which belong to four forms of their own.
		if ( 'schema' === $current && null !== $this->schema_panel && $manage ) {
			$this->schema_panel->render_forms();
		}

		if ( $this->can_open( 'tools' ) ) {
			$this->render_tools( 'tools' === $current );
		}

		if ( $this->can_open( 'help' ) ) {
			$this->render_help();
		}

		if ( $this->can_open( '404' ) ) {
			$this->render_notfound( '404' === $current );
		}

		if ( $this->can_open( 'local' ) ) {
			$this->render_local( 'local' === $current );
		}

		if ( $this->can_open( 'commerce' ) ) {
			$this->render_commerce( 'commerce' === $current );
		}

		if ( $this->can_open( 'roles' ) ) {
			$this->render_roles();
		}

		if ( $this->can_open( 'setup' ) ) {
			$this->render_setup( 'setup' === $current );
		}

		foreach ( $this->navigation->panel_ids() as $id ) {
			if ( $this->can_open( $id ) ) {
				$this->render_panel( $id, $id === $current );
			}
		}

		foreach ( $this->navigation->planned_ids() as $id ) {
			if ( $this->can_open( $id ) ) {
				$this->render_planned( $id );
			}
		}

		// The canvas, then the footer, the workspace, the shell and the wrapper of the page.
		echo '</div>';

		$this->render_footer();

		echo '</div></div></div>';
	}

	/**
	 * The screen the request asked for: the page slug of a Magnero SEO screen, the overview for anything else (the pages of
	 * the data check and of the tests have none).
	 */
	private function current_screen(): string {
		global $plugin_page;

		return $this->navigation->screen_for_slug( is_string( $plugin_page ) ? $plugin_page : '' ) ?? AdminNavigation::DASHBOARD;
	}

	/**
	 * The address of a screen.
	 *
	 * @param string $screen Screen id.
	 */
	private function screen_url( string $screen ): string {
		try {
			$slug = $this->navigation->slug( $screen );
		} catch ( InvalidArgumentException ) {
			$slug = $this->navigation->slug( AdminNavigation::DASHBOARD );
		}

		return add_query_arg( 'page', $slug, admin_url( 'admin.php' ) );
	}

	/**
	 * What the script gets to know: the screens with their words and addresses, and its own sentences, translated here.
	 *
	 * @return array<string, mixed>
	 */
	private function script_data(): array {
		$screens = array();

		foreach ( $this->navigation->ids() as $id ) {
			// Only the screens this person may open are on the page, so only those are known to the script.
			if ( ! $this->can_open( $id ) ) {
				continue;
			}

			$screens[ $id ] = array(
				'label'  => $this->screen_label( $id ),
				'slug'   => $this->navigation->slug( $id ),
				'form'   => $this->navigation->has_form( $id ),
				// A screen that reads its data when it is the page is opened by a full page load, not by the script.
				'reload' => $this->navigation->reloads( $id ),
			);
		}

		$script = array(
			'screens' => $screens,
			'blocked' => null !== $this->settings->blocker(),
			'text'    => array(
				'clean'               => __( 'No unsaved changes.', 'magnero-seo' ),
				'dirty'               => __( 'You have unsaved changes.', 'magnero-seo' ),
				'discard'             => __( 'Discard changes', 'magnero-seo' ),
				'discardAsk'          => __( 'Discard all unsaved changes on this page?', 'magnero-seo' ),
				'discardYes'          => __( 'Discard', 'magnero-seo' ),
				'discardNo'           => __( 'Keep editing', 'magnero-seo' ),
				'discarded'           => __( 'Changes discarded.', 'magnero-seo' ),
				// Asked when a Save would throw away what another form of the same page holds: each Save posts only its own form.
				'otherUnsaved'        => __( 'Other sections of this page have unsaved changes. This Save does not include them, so they will be lost. Continue anyway?', 'magnero-seo' ),
				/* translators: %s: name of a screen */
				'opened'              => __( '%s opened.', 'magnero-seo' ),
				/* translators: %s: name of a screen */
				'sections'            => __( '%s sections', 'magnero-seo' ),
				/* translators: %s: name of a field */
				'invalidField'        => __( 'Check this field: %s', 'magnero-seo' ),
				'invalid'             => __( 'Check the highlighted field.', 'magnero-seo' ),
				// The module switches of the overview: what the saved choice is, and what the module is doing is a different word.
				'switchOn'            => __( 'On', 'magnero-seo' ),
				'switchOff'           => __( 'Off', 'magnero-seo' ),
				'switchSaving'        => __( 'Saving…', 'magnero-seo' ),
				'switchSavedChecking' => __( 'Saved. Checking the status…', 'magnero-seo' ),
				/* translators: %s: what the module is doing now, such as Running or Off */
				'switchSaved'         => __( 'Saved. Current status: %s.', 'magnero-seo' ),
				'switchSavedUnknown'  => __( 'Saved. The current status could not be read. Reload the page to see it.', 'magnero-seo' ),
				'switchBusy'          => __( 'Another change is being saved. Try again in a moment.', 'magnero-seo' ),
				'switchBlocked'       => __( 'Saving is disabled until the problem at the top of the page is resolved.', 'magnero-seo' ),
				'submitWait'          => __( 'A module change is being saved. Save the form again in a moment.', 'magnero-seo' ),
				'errorAuth'           => __( 'The change was not saved. You may not change these settings, or the page has expired. Reload the page and try again.', 'magnero-seo' ),
				'errorBlocked'        => __( 'The change was not saved. Saving is disabled until the problem at the top of the page is resolved.', 'magnero-seo' ),
				'errorRefused'        => __( 'The change was refused and nothing was saved. Reload the page and try again.', 'magnero-seo' ),
				'errorFailed'         => __( 'The change was not saved. Try again in a moment.', 'magnero-seo' ),
				'errorUnconfirmed'    => __( 'The change could not be confirmed. Reload the page to see what is saved.', 'magnero-seo' ),
				'stateRunning'        => __( 'Running', 'magnero-seo' ),
				'stateOff'            => __( 'Off', 'magnero-seo' ),
				'stateFailed'         => __( 'Failed to start', 'magnero-seo' ),
				'stateNotRunning'     => __( 'Not running', 'magnero-seo' ),
				'stateChecking'       => __( 'Checking…', 'magnero-seo' ),
				'stateUnknown'        => __( 'Status unavailable', 'magnero-seo' ),
				// The longer sentences under the checkboxes of the Modules screen, which the script keeps in step with the diagnostics.
				'runtimeRunning'      => __( 'Active on the site.', 'magnero-seo' ),
				'runtimeOff'          => __( 'Switched off.', 'magnero-seo' ),
				'runtimeFailed'       => __( 'Could not start; the rest of Magnero SEO keeps working.', 'magnero-seo' ),
				'runtimeNotRunning'   => __( 'Not running.', 'magnero-seo' ),
				'runtimeUnknown'      => __( 'The status could not be read. Reload the page to see it.', 'magnero-seo' ),
				// The switches of the five cards whose module keeps its own saved flag: the sentences of a refusal come from the server (fixed texts of the services' own words), these two are the script's.
				'familyRefreshed'     => __( 'The switch now shows what is saved.', 'magnero-seo' ),
				'familyBlocked'       => __( 'This switch cannot be used until the problem on its screen is resolved.', 'magnero-seo' ),
				// The screen search of the top bar: what it says when nothing matches and how many screens match (the count is announced, not printed).
				'searchNone'          => __( 'No screen matches.', 'magnero-seo' ),
				/* translators: %s: number of screens that match the search */
				'searchFound'         => __( 'Screens found: %s', 'magnero-seo' ),
			),
		);

		// The switches of the overview save through the REST route of the settings, which only administrators may call: nobody else is given them.
		if ( current_user_can( 'manage_options' ) ) {
			$script['toggles'] = $this->toggle_data();
		}

		// The switches of the sixteen cards of the modules that keep their own saved flag save through the adapter ModuleControl (its own route, the same nonce and the same administrator rule).
		if ( null !== $this->control && current_user_can( 'manage_options' ) ) {
			$script['families'] = $this->family_data();
		}

		return $script;
	}

	/**
	 * What the script needs to save the switch of a technical, link checker, news, video or podcast card: the address of the adapter's route and of the diagnostics (the registry word of a module of its
	 * own is read there after a save), the REST nonce of the logged in administrator, and for each family the SAVED state the page was printed with (the saved choice, the revision the next change must carry,
	 * a status word, the fixed sentence of what stops it from serving and, for an output, its badge), its name and whether its badge is the registry's word. The script uses the addresses only when they
	 * are of this origin and the routes that were meant. No verification code, no configured address and no row is in it.
	 *
	 * @return array<string, mixed>
	 */
	private function family_data(): array {
		$modules = array();
		$states  = $this->family_states();

		foreach ( $this->own_module_cards() as $id => $card ) {
			if ( isset( $states[ $id ] ) ) {
				$modules[ $id ] = $states[ $id ] + array(
					'label'    => $card['label'],
					'registry' => 'registry' === $card['kind'] ? $card['module'] : '',
				);
			}
		}

		return array(
			'url'            => rest_url( RestController::ROUTE_NAMESPACE . ModuleControl::ROUTE ),
			'diagnosticsUrl' => rest_url( RestController::ROUTE_NAMESPACE . '/diagnostics' ),
			'nonce'          => wp_create_nonce( 'wp_rest' ),
			'modules'        => $modules,
		);
	}

	/**
	 * The saved state of the five families of the cards that keep their own flag, read fresh once for this page (the cards and the script are given the same state); empty without the adapter.
	 *
	 * @return array<string, array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}>
	 */
	private function family_states(): array {
		if ( null === $this->control || ! current_user_can( 'manage_options' ) ) {
			return array();
		}

		$this->family_states ??= $this->control->states();

		return $this->family_states;
	}

	/**
	 * What the script needs to save a module switch of the overview: the two addresses of the REST API of this site (the settings
	 * document and the diagnostics), the nonce of the logged in administrator for it, and for each module the setting it saves, the
	 * name of its checkbox in the settings form and its name. The script uses the addresses only when they are of this origin.
	 *
	 * @return array<string, mixed>
	 */
	private function toggle_data(): array {
		$modules = array();

		foreach ( $this->module_cards() as $id => $card ) {
			$modules[ $id ] = array(
				'field'   => self::MODULE_SWITCHES[ $id ],
				'control' => $this->name( self::MODULE_SWITCHES[ $id ] ),
				'label'   => $card['label'],
			);
		}

		return array(
			'settingsUrl'    => rest_url( RestController::ROUTE_NAMESPACE . '/settings' ),
			'diagnosticsUrl' => rest_url( RestController::ROUTE_NAMESPACE . '/diagnostics' ),
			'nonce'          => wp_create_nonce( 'wp_rest' ),
			'modules'        => $modules,
		);
	}

	/**
	 * The groups of the plugin navigation, in the order of the original design (General, Site settings, Improve, Manage), each with the screens it lists. The screens the design has no place for
	 * stand with the closest group: the technical, news, video and podcast screens with the site settings (the settings of what the site prints), the public output with the management screens.
	 * A screen that no group names is added to the last group, so a screen that AdminNavigation gets later is never left out of the navigation.
	 *
	 * @return array<string, array{label: string, screens: string[]}>
	 */
	private function nav_groups(): array {
		$groups = array(
			'general' => array(
				'label'   => __( 'General', 'magnero-seo' ),
				'screens' => array( 'dashboard', 'modules', 'analytics' ),
			),
			'site'    => array(
				'label'   => __( 'Site settings', 'magnero-seo' ),
				'screens' => array( 'general', 'technical', 'titles', 'sitemaps', 'special-sitemaps', 'schema', 'local', 'commerce' ),
			),
			'improve' => array(
				'label'   => __( 'Improve', 'magnero-seo' ),
				'screens' => array( 'content', 'links', 'audit', '404', 'redirects' ),
			),
			'manage'  => array(
				'label'   => __( 'Manage', 'magnero-seo' ),
				'screens' => array( 'tools', 'presentation', 'roles', 'connections', 'mcp', 'setup', 'help' ),
			),
		);

		$named = array_merge( self::HIDDEN_SCREENS, ...array_column( $groups, 'screens' ) );

		foreach ( $this->navigation->ids() as $id ) {
			if ( ! in_array( $id, $named, true ) ) {
				$groups['manage']['screens'][] = $id;
			}
		}

		return $groups;
	}

	/**
	 * The name of the navigation group a screen stands in: the small line above the heading of the screen. A screen that no group names stands with the last one.
	 *
	 * @param string $id Screen id.
	 */
	private function screen_eyebrow( string $id ): string {
		$groups = $this->nav_groups();

		foreach ( $groups as $group ) {
			if ( in_array( $id, $group['screens'], true ) ) {
				return $group['label'];
			}
		}

		return $groups['manage']['label'];
	}

	/**
	 * Prints the bar above the content: the breadcrumb of the screen that is open and the link to the help screen for a person who may open it.
	 *
	 * @param string $current Screen id of the page that was asked for.
	 */
	private function render_topbar( string $current ): void {
		echo '<header class="magneroseo-topbar">';
		echo '<nav class="magneroseo-breadcrumb" aria-label="' . esc_attr__( 'Breadcrumb', 'magnero-seo' ) . '"><ol><li>Magnero SEO</li><li aria-current="page" data-magneroseo-crumb>' . esc_html( $this->screen_label( $current ) ) . '</li></ol></nav>';

		// The screen search of the original topbar. It is printed hidden: the script shows it, and only then, because it works on the links of the navigation that is on the page (the screens this person may
		// open, with their real addresses) and has nothing to do without it. It has no name, so no form ever posts it, and it asks no server.
		echo '<div class="magneroseo-topbar-actions"><div class="magneroseo-search-wrap" data-magneroseo-search hidden>';
		echo '<label class="magneroseo-search-box" for="magneroseo-screen-search"><span class="magneroseo-search-icon" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Find a screen', 'magnero-seo' ) . '</span></label>';
		echo '<input type="search" id="magneroseo-screen-search" placeholder="' . esc_attr__( 'Find a screen…', 'magnero-seo' ) . '" autocomplete="off" aria-controls="magneroseo-search-results" />';
		echo '<div class="magneroseo-search-results" id="magneroseo-search-results" role="group" aria-label="' . esc_attr__( 'Matching screens', 'magnero-seo' ) . '" hidden></div></div>';

		if ( $this->can_open( 'help' ) ) {
			echo '<a class="magneroseo-help-link" href="' . esc_url( $this->screen_url( 'help' ) ) . '"><span class="magneroseo-help-icon" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html( $this->screen_label( 'help' ) ) . '</span></a>';
		}

		echo '</div></header>';
	}

	/**
	 * Prints the footer of the page: the product and, when it is known, the version.
	 */
	private function render_footer(): void {
		$version = defined( 'MAGNERO_SEO_VERSION' ) ? (string) MAGNERO_SEO_VERSION : '';

		echo '<footer class="magneroseo-footer"><span class="magneroseo-footer-name">Magnero SEO</span>';

		if ( '' !== $version ) {
			echo '<span class="magneroseo-version">' . esc_html(
				sprintf(
					/* translators: %s: version number of the plugin */
					__( 'Version %s', 'magnero-seo' ),
					$version
				)
			) . '</span>';
		}

		echo '</footer>';
	}

	/**
	 * Opens the area of a screen: its heading and its one sentence, and the mark of a screen that is only announced.
	 *
	 * @param string $id Screen id.
	 */
	private function screen_open( string $id ): void {
		$label   = $this->screen_label( $id );
		$planned = $this->navigation->is_planned( $id );

		// The head of a screen is the page head of the original design: the group of the screen as a small line, its name, its one sentence, and the one action that the screen offers there.
		echo '<section class="magneroseo-screen" id="' . esc_attr( $this->navigation->screen_dom_id( $id ) ) . '" data-screen="' . esc_attr( $id ) . '" data-state="' . ( $planned ? 'planned' : 'ready' ) . '"' . ( $id === $this->initial_screen ? ' data-magneroseo-initial' : '' ) . ( in_array( $id, self::SETTINGS_LAYOUT, true ) ? ' data-magneroseo-layout="settings"' : '' ) . ' tabindex="-1" aria-label="' . esc_attr( $label ) . '">';
		echo '<header class="magneroseo-screen-head"><div class="magneroseo-screen-title"><p class="magneroseo-eyebrow">' . esc_html( $this->screen_eyebrow( $id ) ) . '</p><h2>' . esc_html( $label ) . '</h2>';

		if ( ! $planned ) {
			echo '<p class="magneroseo-lede">' . esc_html( $this->screen_lede( $id ) ) . '</p>';
		}

		echo '</div>';

		if ( $planned ) {
			echo '<span class="magneroseo-badge is-soon">' . esc_html__( 'Coming soon', 'magnero-seo' ) . '</span>';
		}

		// The overview leads to the site audit, where what needs attention is looked at; a person who may not open it is not offered the link.
		if ( 'dashboard' === $id && $this->can_open( 'audit' ) ) {
			echo '<div class="magneroseo-head-actions"><a class="button button-primary" href="' . esc_url( $this->screen_url( 'audit' ) ) . '">';
			/* translators: %s: name of a screen */
			echo esc_html( sprintf( __( 'Open %s', 'magnero-seo' ), $this->screen_label( 'audit' ) ) ) . '</a></div>';
		}

		echo '</header>';

		// The settings of a module that is switched off are kept but change no page: say it above them, with the way to the switch.
		if ( ! $planned && isset( ModuleControl::SCREEN_FAMILIES[ $id ] ) ) {
			echo wp_kses( ModuleControl::off_notice_for( $id, $this->family_states() ), Kses::admin() );
		}
	}

	/**
	 * Closes the area of a screen.
	 */
	private function screen_close(): void {
		echo '</section>';
	}

	/**
	 * Opens a section of a screen. The script turns the sections of a screen into tabs; without it they simply follow each
	 * other, each under its heading.
	 *
	 * @param string $screen  Screen id.
	 * @param string $section Section id.
	 * @param string $label   Section heading.
	 */
	private function section_open( string $screen, string $section, string $label ): void {
		echo '<section class="magneroseo-section" id="' . esc_attr( $this->navigation->section_dom_id( $screen, $section ) ) . '" data-section="' . esc_attr( $section ) . '" data-label="' . esc_attr( $label ) . '"><h3 class="magneroseo-section-title">' . esc_html( $label ) . '</h3>';
	}

	/**
	 * Closes a section.
	 */
	private function section_close(): void {
		echo '</section>';
	}

	/**
	 * The name of a screen, as the menu and the heading say it.
	 *
	 * @param string $id Screen id.
	 */
	private function screen_label( string $id ): string {
		return match ( $id ) {
			'dashboard' => __( 'Overview', 'magnero-seo' ),
			'modules' => __( 'Modules', 'magnero-seo' ),
			'general' => __( 'General settings', 'magnero-seo' ),
			'titles' => __( 'Titles & meta', 'magnero-seo' ),
			'sitemaps' => __( 'Sitemap', 'magnero-seo' ),
			'special-sitemaps' => __( 'News, video & podcast', 'magnero-seo' ),
			'schema' => __( 'Schema', 'magnero-seo' ),
			'technical' => __( 'Technical SEO', 'magnero-seo' ),
			'presentation' => __( 'Public SEO output', 'magnero-seo' ),
			'tools' => __( 'Tools & data', 'magnero-seo' ),
			'help' => __( 'Help & scope', 'magnero-seo' ),
			'analytics' => __( 'Analytics', 'magnero-seo' ),
			'local' => __( 'Local SEO', 'magnero-seo' ),
			'commerce' => __( 'WooCommerce', 'magnero-seo' ),
			'content' => __( 'Content analysis', 'magnero-seo' ),
			'links' => __( 'Links & images', 'magnero-seo' ),
			'audit' => __( 'Site audit', 'magnero-seo' ),
			'404' => __( '404 monitor', 'magnero-seo' ),
			'redirects' => __( 'Redirects', 'magnero-seo' ),
			'roles' => __( 'Roles & access', 'magnero-seo' ),
			'connections' => __( 'Connections', 'magnero-seo' ),
			'mcp' => __( 'MCP', 'magnero-seo' ),
			'central' => __( 'Central panel', 'magnero-seo' ),
			'setup' => __( 'Setup guide', 'magnero-seo' ),
			default => __( 'Magnero SEO', 'magnero-seo' ),
		};
	}

	/**
	 * The one sentence under the heading of a ready screen.
	 *
	 * @param string $id Screen id.
	 */
	private function screen_lede( string $id ): string {
		return match ( $id ) {
			'dashboard' => __( 'What is running on this site, and what is not.', 'magnero-seo' ),
			'modules' => __( 'Switch each part of Magnero SEO on or off.', 'magnero-seo' ),
			'general' => __( 'Site-wide links, breadcrumbs, verification codes, robots.txt and llms.txt, and what happens to your data on uninstall. Each section has its own Save.', 'magnero-seo' ),
			'titles' => __( 'Titles, descriptions and social tags for the whole site and for each content type.', 'magnero-seo' ),
			'sitemaps' => __( 'The XML sitemap: what it lists and how large its files are.', 'magnero-seo' ),
			'special-sitemaps' => __( 'A news sitemap, a video sitemap and a podcast feed, each off until you switch it on. They list only pages that the shared indexing rules accept, and they make no promise about what a search engine shows or accepts.', 'magnero-seo' ),
			'schema' => __( 'Who is behind this site, for structured data.', 'magnero-seo' ),
			'technical' => __( 'Advanced robots directives, links between the pages of a series, text for images, attachment pages, verification tags and feed text. Off until you switch it on; nothing here asks a search engine anything.', 'magnero-seo' ),
			'presentation' => __( 'The head of a page of this site as data for a headless front end or a developer, and the block bindings source. Off until you switch it on; it only describes pages that a visitor may see and never fetches or writes anything.', 'magnero-seo' ),
			'redirects' => __( 'The redirect rules, whether they answer visits, and which other sites a redirect may lead to.', 'magnero-seo' ),
			'404' => __( 'Addresses that visitors asked for and that do not exist, and what to do about them.', 'magnero-seo' ),
			'local' => __( 'Business locations, addresses and opening hours, for local search results.', 'magnero-seo' ),
			'commerce' => __( 'SEO for the pages and products of your shop (WooCommerce, Easy Digital Downloads).', 'magnero-seo' ),
			'roles' => __( 'Which roles may do what with Magnero SEO. Administrators always may.', 'magnero-seo' ),
			'setup' => __( 'A short guide to the basics of a new site, with a review before anything is changed.', 'magnero-seo' ),
			'content' => __( 'Checks of the content you write: the focus keyphrase, readability and the title and description, with the reason for every point.', 'magnero-seo' ),
			'links' => __( 'Links between the pages of this site and the images in them, read from the stored content, and the link checker. The scan and the link editing request nothing from other sites; the link checker asks other sites only after it is switched on and somebody with permission queues links.', 'magnero-seo' ),
			'audit' => __( 'A check of the site and of its posts against the stored data, with findings in order of priority. Checks that need a live request are listed as not run.', 'magnero-seo' ),
			'analytics' => __( 'Search and visitor reports from the accounts you connected, and the visitor measurement and ad tags of this site (Google Analytics 4, Matomo, Microsoft Clarity, Google AdSense or Google Ads). Nothing is reported until an account is connected, and nothing is measured until a provider is switched on and a visitor explicitly allows it.', 'magnero-seo' ),
			'connections' => __( 'Optional connections and services. Google requires account consent; IndexNow requires explicit activation, and activating it alone does not submit your pages in bulk; the AI suggestions, the llms.txt guide with the brand sampling and the notifications are off until you switch them on and send nothing until you consent to the exact content and its cost or add a recipient.', 'magnero-seo' ),
			'mcp' => __( 'The switches and the status of the MCP server, through which an AI assistant can use the SEO functions of this site as a signed-in user: off by default, read-only until changes are allowed, over HTTPS only, with a log of the changes that were made.', 'magnero-seo' ),
			'tools' => '' === $this->portability_reason
				? __( 'Check and migrate the data Magnero SEO stores, import from other SEO plugins, send settings and CSV files in and out, edit SEO fields in bulk and restore earlier values. Every import, bulk edit and restore is a preview first, and nothing is written until you confirm exactly that preview.', 'magnero-seo' )
				: __( 'Check and migrate the data Magnero SEO stores.', 'magnero-seo' ),
			'help' => __( 'What works today and what is planned.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The words of a section tab.
	 *
	 * @param string $id Section id.
	 */
	private function section_label( string $id ): string {
		return match ( $id ) {
			'links' => __( 'Links', 'magnero-seo' ),
			'breadcrumbs' => __( 'Breadcrumbs', 'magnero-seo' ),
			'webmaster' => __( 'Webmaster tools', 'magnero-seo' ),
			'robots' => __( 'robots.txt', 'magnero-seo' ),
			'llms' => __( 'llms.txt', 'magnero-seo' ),
			'data' => __( 'Privacy & system', 'magnero-seo' ),
			'global' => __( 'General meta', 'magnero-seo' ),
			'home' => __( 'Home page', 'magnero-seo' ),
			'types' => __( 'Content types', 'magnero-seo' ),
			'taxonomies' => __( 'Taxonomies', 'magnero-seo' ),
			'authors' => __( 'Authors', 'magnero-seo' ),
			'archives' => __( 'Archives', 'magnero-seo' ),
			'images' => __( 'Images', 'magnero-seo' ),
			'html' => __( 'HTML sitemap', 'magnero-seo' ),
			'special' => __( 'News, video & podcast', 'magnero-seo' ),
			'social' => __( 'Social', 'magnero-seo' ),
			'settings' => __( 'General', 'magnero-seo' ),
			'status' => __( 'Status', 'magnero-seo' ),
			'hosts' => __( 'Other sites', 'magnero-seo' ),
			'rules' => __( 'Rules', 'magnero-seo' ),
			'log' => __( 'Log', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * What a planned screen says it is for. Nothing of it exists yet.
	 *
	 * @param string $id Screen id.
	 */
	private function planned_text( string $id ): string {
		return match ( $id ) {
			'central' => __( 'A separate application for following and managing several independent sites in one place. It is not part of this WordPress admin, it is not connected, and no site is listed.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * Prints a screen that is only announced: it says so, says what it is for and offers nothing to press.
	 *
	 * @param string $id Screen id.
	 */
	private function render_planned( string $id ): void {
		$this->screen_open( $id );

		echo '<div class="magneroseo-card magneroseo-planned"><p class="magneroseo-planned-state">' . esc_html__( 'Not ready for use yet.', 'magnero-seo' ) . '</p>';
		echo '<p>' . esc_html( $this->planned_text( $id ) ) . '</p>';
		echo '<p class="magneroseo-note">' . esc_html__( 'Nothing on this screen is connected, saved or measured. It is shown so that you can see where it will be.', 'magnero-seo' ) . '</p></div>';

		$this->screen_close();
	}

	/**
	 * The five modules of the overview: their name, one sentence and the screen that holds their settings.
	 *
	 * @return array<string, array{label: string, text: string, screen: string}>
	 */
	private function module_cards(): array {
		return array(
			'metadata'  => array(
				'label'  => __( 'Metadata', 'magnero-seo' ),
				'text'   => __( 'Page title, meta description, robots directives and canonical link.', 'magnero-seo' ),
				'screen' => 'titles',
			),
			'social'    => array(
				'label'  => __( 'Social', 'magnero-seo' ),
				'text'   => __( 'Open Graph and Twitter card tags.', 'magnero-seo' ),
				'screen' => 'titles',
			),
			'schema'    => array(
				'label'  => __( 'Schema', 'magnero-seo' ),
				'text'   => __( 'Structured data (JSON-LD) that describes the site and its public pages.', 'magnero-seo' ),
				'screen' => 'schema',
			),
			'sitemap'   => array(
				'label'  => __( 'Sitemap', 'magnero-seo' ),
				'text'   => __( 'The XML sitemap of the public content of the site.', 'magnero-seo' ),
				'screen' => 'sitemaps',
			),
			'redirects' => array(
				'label'  => __( 'Redirects', 'magnero-seo' ),
				'text'   => __( 'Sends visitors from an old address to a new one, using the redirect rules stored on this site. The rules are managed on the Redirects screen.', 'magnero-seo' ),
				'screen' => 'redirects',
			),
		);
	}

	/**
	 * The modules of the overview that keep their own saved flag (not a setting of the settings document): the technical module, the link checker and each of the three outputs of the news, video and
	 * podcast family (each output has a flag of its own and a card of its own: there is no switch that turns them on together). For each: its name, one sentence, what to know about its switch, the screen
	 * that holds its settings, whether the badge is the registry's word for the module of this request ("registry": the technical module and the link checker, which have a module of their own) or the
	 * saved state ("saved": an output, because the three outputs share one module in the registry) and the registry id of the module.
	 *
	 * @return array<string, array{label: string, text: string, note: string, screen: string, kind: string, module: string}>
	 */
	private function own_module_cards(): array {
		return array(
			ModuleControl::TECHNICAL     => array(
				'label'  => ModuleControl::label( ModuleControl::TECHNICAL ),
				'text'   => __( 'Advanced robots directives, links between the pages of a series, text for images, attachment pages, verification tags and feed text.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Every choice on its screen is off or empty by default.', 'magnero-seo' ),
				'screen' => 'technical',
				'kind'   => 'registry',
				'module' => 'technical',
			),
			ModuleControl::CRAWLER       => array(
				'label'  => ModuleControl::label( ModuleControl::CRAWLER ),
				'text'   => __( 'Asks other sites whether the links in your content still work, politely and within bounds.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Even when it is on it asks nothing by itself: a check starts only when somebody with permission queues links.', 'magnero-seo' ),
				'screen' => 'links',
				'kind'   => 'registry',
				'module' => 'crawler',
			),
			ModuleControl::NEWS          => array(
				'label'  => ModuleControl::label( ModuleControl::NEWS ),
				'text'   => __( 'A news sitemap of the posts you prepare for it in the editor.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Its settings are on its screen, and it writes nothing until they are complete.', 'magnero-seo' ),
				'screen' => 'special-sitemaps',
				'kind'   => 'saved',
				'module' => 'special-sitemaps',
			),
			ModuleControl::VIDEO         => array(
				'label'  => ModuleControl::label( ModuleControl::VIDEO ),
				'text'   => __( 'A video sitemap of the videos you add to posts in the editor.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Its settings are on its screen, and it writes nothing until they are complete.', 'magnero-seo' ),
				'screen' => 'special-sitemaps',
				'kind'   => 'saved',
				'module' => 'special-sitemaps',
			),
			ModuleControl::PODCAST       => array(
				'label'  => ModuleControl::label( ModuleControl::PODCAST ),
				'text'   => __( 'A podcast feed of the episodes you prepare in the editor.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Its settings are on its screen, and it writes nothing until they are complete.', 'magnero-seo' ),
				'screen' => 'special-sitemaps',
				'kind'   => 'saved',
				'module' => 'special-sitemaps',
			),
			ModuleControl::AI            => array(
				'label'  => ModuleControl::label( ModuleControl::AI ),
				'text'   => __( 'Drafts of SEO titles, descriptions, FAQ entries and how-to steps that you ask for, page by page. A draft is only a suggestion: nothing is written to a page.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Even when it is on it sends nothing by itself: a call needs a model, a stored key, a budget and your consent to the exact text and its cost.', 'magnero-seo' ),
				'screen' => 'connections',
				'kind'   => 'registry',
				'module' => 'ai',
			),
			ModuleControl::AI_VISIBILITY => array(
				'label'  => ModuleControl::label( ModuleControl::AI_VISIBILITY ),
				'text'   => __( 'The llms.txt guide at the root of the site and the brand sampling.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. The guide names only public pages you choose; a sample is one call you consent to, with a budget.', 'magnero-seo' ),
				'screen' => 'connections',
				'kind'   => 'registry',
				'module' => 'ai-visibility',
			),
			ModuleControl::NOTIFICATIONS => array(
				'label'  => ModuleControl::label( ModuleControl::NOTIFICATIONS ),
				'text'   => __( 'Email and Slack summaries and alerts about the SEO state of this site, to the people and the channel you add.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Switching it on sends nothing: a message needs a confirmed recipient or a stored webhook and a planned delivery.', 'magnero-seo' ),
				'screen' => 'connections',
				'kind'   => 'registry',
				'module' => 'notifications',
			),
			ModuleControl::TRACKING      => array(
				'label'  => ModuleControl::label( ModuleControl::TRACKING ),
				'text'   => __( 'Google Analytics 4, Matomo, Microsoft Clarity, Google AdSense or Google Ads on the pages of your site, only after a visitor explicitly allows it in your consent tool.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Switching it on switches no provider on and starts no measurement: nothing is requested before a visitor allows it.', 'magnero-seo' ),
				'screen' => 'analytics',
				'kind'   => 'registry',
				'module' => 'tracking',
			),
			ModuleControl::NOTFOUND      => array(
				'label'  => ModuleControl::label( ModuleControl::NOTFOUND ),
				'text'   => __( 'Keeps a log of the addresses that visitors asked for and that do not exist, so that you can send them somewhere.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. It keeps its log on this site and sends nothing to another site.', 'magnero-seo' ),
				'screen' => '404',
				'kind'   => 'registry',
				'module' => 'notfound',
			),
			ModuleControl::LOCAL         => array(
				'label'  => ModuleControl::label( ModuleControl::LOCAL ),
				'text'   => __( 'Business locations, addresses and opening hours, for local search results.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Its other choices are on its screen and stay as they are.', 'magnero-seo' ),
				'screen' => 'local',
				'kind'   => 'registry',
				'module' => 'local',
			),
			ModuleControl::COMMERCE      => array(
				'label'  => ModuleControl::label( ModuleControl::COMMERCE ),
				'text'   => __( 'SEO for the pages and products of your shop (WooCommerce, Easy Digital Downloads).', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Its other choices are on its screen and stay as they are.', 'magnero-seo' ),
				'screen' => 'commerce',
				'kind'   => 'registry',
				'module' => 'commerce',
			),
			ModuleControl::MCP           => array(
				'label'  => ModuleControl::label( ModuleControl::MCP ),
				'text'   => __( 'Lets an AI assistant use the SEO functions of this site as a signed-in user. Off until you turn it on, and read-only until you allow changes.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Switching it on only lets the tools read and preview; changes by the tools stay off until you allow them on its screen. Only a person who may manage the secrets of this plugin can change it.', 'magnero-seo' ),
				'screen' => 'mcp',
				'kind'   => 'registry',
				'module' => 'mcp',
			),
			ModuleControl::INDEXNOW      => array(
				'label'  => ModuleControl::label( ModuleControl::INDEXNOW ),
				'text'   => __( 'Tells the search engines that take part in IndexNow which of your public pages are new or changed. Off until you switch it on; it never sends the whole site.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. It needs a verification key made on its screen first, and what it sends and when is set there.', 'magnero-seo' ),
				'screen' => 'connections',
				'kind'   => 'registry',
				'module' => 'indexnow',
			),
			ModuleControl::DIAGNOSTICS   => array(
				'label'  => ModuleControl::label( ModuleControl::DIAGNOSTICS ),
				'text'   => __( 'The checks of robots.txt, the sitemap and the visible breadcrumb that the site audit uses. Requests to the site itself stay off until you allow them.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Requests to the site itself stay off until you allow them on the audit screen.', 'magnero-seo' ),
				'screen' => 'audit',
				'kind'   => 'registry',
				'module' => 'diagnostics',
			),
			ModuleControl::PRESENTATION  => array(
				'label'  => ModuleControl::label( ModuleControl::PRESENTATION ),
				'text'   => __( 'Gives the head of a page of this site as data for a headless front end, and lets a block show a value of it. Off until you switch it on; it only describes pages that a visitor may see.', 'magnero-seo' ),
				'note'   => __( 'Off until you switch it on. Its other three switches are on its screen and stay as they are.', 'magnero-seo' ),
				'screen' => 'presentation',
				'kind'   => 'registry',
				'module' => 'presentation',
			),
		);
	}

	/**
	 * Prints the overview: the health of the modules, the facts about this site that Magnero SEO can really tell and a single
	 * route to the Modules screen. Individual switches and module settings live there, so this screen stays a general summary.
	 * There are no figures about visitors, rankings or scores, because nothing here measures them.
	 */
	private function render_dashboard(): void {
		$this->screen_open( 'dashboard' );

		$this->render_health();

		// Module switches and their individual settings live on Modules. Overview keeps one
		// short route to that screen instead of repeating every module card here.
		echo '<section class="magneroseo-card magneroseo-overview-module-link" aria-labelledby="magneroseo-overview-modules-title"><div><h3 id="magneroseo-overview-modules-title">' . esc_html__( 'Module status', 'magnero-seo' ) . '</h3><p>' . esc_html__( 'Review which parts of Magnero SEO are on or off and change them from one place.', 'magnero-seo' ) . '</p></div>';
		if ( $this->can_open( 'modules' ) ) {
			echo '<a class="button" href="' . esc_url( $this->screen_url( 'modules' ) ) . '">' . esc_html__( 'Manage modules', 'magnero-seo' ) . '</a>';
		}
		echo '</section>';

		$conflicts = $this->inspector->conflicts();
		$labels    = array_map( static fn ( array $conflict ): string => $conflict['label'], $conflicts );
		$blocked   = $this->settings->blocker();

		echo '<div class="magneroseo-dashboard-bottom"><div class="magneroseo-card"><h3>' . esc_html__( 'This site', 'magnero-seo' ) . '</h3><dl class="magneroseo-facts">';
		echo '<div><dt>' . esc_html__( 'Search engines', 'magnero-seo' ) . '</dt><dd>' . esc_html( (bool) get_option( 'blog_public' ) ? __( 'The site is visible to search engines.', 'magnero-seo' ) : __( 'The site asks search engines not to index it (Settings → Reading).', 'magnero-seo' ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Other SEO plugins', 'magnero-seo' ) . '</dt><dd>' . esc_html( array() === $labels ? __( 'None found. Magnero SEO prints the head tags it is switched on for.', 'magnero-seo' ) : implode( ', ', $labels ) ) . '</dd></div>';

		if ( current_user_can( 'manage_options' ) ) {
			echo '<div><dt>' . esc_html__( 'Settings', 'magnero-seo' ) . '</dt><dd>' . esc_html( null === $blocked ? __( 'They can be saved.', 'magnero-seo' ) : __( 'Saving is disabled until the problem at the top of the page is resolved.', 'magnero-seo' ) ) . '</dd></div>';
		}

		if ( is_multisite() ) {
			echo '<div><dt>' . esc_html__( 'Network', 'magnero-seo' ) . '</dt><dd>' . esc_html__( 'This is a multisite network. The data check works on single sites only.', 'magnero-seo' ) . '</dd></div>';
		}

		echo '</dl></div>';

		// The panel of the original design that leads to the setup guide: its own words and the link, and no progress figure (the guide keeps its progress on its own screen, which this page does not read).
		if ( $this->can_open( 'setup' ) ) {
			echo '<div class="magneroseo-card magneroseo-guide"><p class="magneroseo-eyebrow">' . esc_html( $this->screen_label( 'setup' ) ) . '</p><p>' . esc_html( $this->screen_lede( 'setup' ) ) . '</p><a class="magneroseo-link" href="' . esc_url( $this->screen_url( 'setup' ) ) . '">';
			/* translators: %s: name of a screen */
			echo esc_html( sprintf( __( 'Open %s', 'magnero-seo' ), $this->screen_label( 'setup' ) ) ) . '</a></div>';
		}

		echo '</div>';

		// Only the screens that are in this person's menu are counted: somebody who is not an administrator has none that is only announced.
		$planned = count( array_filter( $this->navigation->planned_ids(), fn ( string $id ): bool => $this->can_open( $id ) ) );

		if ( $planned > 0 ) {
			echo '<p class="magneroseo-note">' . esc_html(
				sprintf(
					/* translators: %d: number of screens in the menu that are only announced */
					_n(
						'%d screen in the menu is marked as coming soon. It is planned and not ready for use yet.',
						'%d screens in the menu are marked as coming soon. They are planned and not ready for use yet.',
						$planned,
						'magnero-seo'
					),
					$planned
				)
			) . '</p>';
		}

		$this->screen_close();
	}

	/**
	 * The name of a module of the registry, as the cards and the lists of attention say it.
	 *
	 * @param string $id Registry id of the module.
	 */
	private function module_label( string $id ): string {
		return match ( $id ) {
			'metadata' => __( 'Metadata', 'magnero-seo' ),
			'social' => __( 'Social', 'magnero-seo' ),
			'schema' => __( 'Schema', 'magnero-seo' ),
			'sitemap' => __( 'Sitemap', 'magnero-seo' ),
			'redirects' => __( 'Redirects', 'magnero-seo' ),
			'technical' => ModuleControl::label( ModuleControl::TECHNICAL ),
			'crawler' => ModuleControl::label( ModuleControl::CRAWLER ),
			'special-sitemaps' => __( 'News, video & podcast', 'magnero-seo' ),
			'notfound' => __( '404 monitor', 'magnero-seo' ),
			'local' => __( 'Local SEO', 'magnero-seo' ),
			'commerce' => __( 'WooCommerce', 'magnero-seo' ),
			'mcp' => __( 'MCP', 'magnero-seo' ),
			'indexnow' => __( 'IndexNow', 'magnero-seo' ),
			'diagnostics' => __( 'Diagnostics', 'magnero-seo' ),
			'presentation' => __( 'Public SEO output', 'magnero-seo' ),
			'ai' => ModuleControl::label( ModuleControl::AI ),
			'ai-visibility' => ModuleControl::label( ModuleControl::AI_VISIBILITY ),
			'notifications' => ModuleControl::label( ModuleControl::NOTIFICATIONS ),
			'tracking' => ModuleControl::label( ModuleControl::TRACKING ),
			default => $id,
		};
	}

	/**
	 * The screen that holds the switch and the settings of a module of the registry; an empty text for an id that is none of them.
	 *
	 * @param string $id Registry id of the module.
	 */
	private function module_screen( string $id ): string {
		return match ( $id ) {
			'metadata', 'social' => 'titles',
			'schema' => 'schema',
			'sitemap' => 'sitemaps',
			'redirects' => 'redirects',
			'technical' => 'technical',
			'crawler' => 'links',
			'special-sitemaps' => 'special-sitemaps',
			'notfound' => '404',
			'local' => 'local',
			'commerce' => 'commerce',
			'mcp' => 'mcp',
			'indexnow' => 'connections',
			'ai', 'ai-visibility', 'notifications' => 'connections',
			'tracking' => 'analytics',
			'diagnostics' => 'audit',
			'presentation' => 'presentation',
			default => '',
		};
	}

	/**
	 * Prints the numbers of the overview and the list of what needs attention. Every figure is a count of the registry of this request or a fact about this
	 * site that WordPress can tell; nothing is measured (no score, no traffic, no rank), and where nothing is known the card says so.
	 */
	private function render_health(): void {
		$running   = 0;
		$off       = 0;
		$attention = 0;

		foreach ( $this->modules->status() as $status ) {
			if ( Registry::REGISTERED === $status['reason'] ) {
				++$running;
			} elseif ( Registry::DISABLED === $status['reason'] ) {
				++$off;
			} else {
				++$attention;
			}
		}

		$total  = $running + $off + $attention;
		$issues = $this->attention_items();

		$total_note = sprintf(
			/* translators: %d: number of modules of the plugin */
			_n( 'of %d module', 'of %d modules', $total, 'magnero-seo' ),
			$total
		);

		// The hero of the original design, with the facts of this site in the place of its sample figures: the ring is the share of the modules that run (twentieths, as a class: no inline style), the
		// words are chosen from what was counted, and the card on its right lists what needs attention. Nothing here is a score and nothing is measured.
		$fill = $total > 0 ? (int) round( 20 * $running / $total ) : 0;

		if ( 0 === $total ) {
			$headline = __( 'No module status is available.', 'magnero-seo' );
		} elseif ( array() !== $issues ) {
			$headline = __( 'Something needs attention.', 'magnero-seo' );
		} elseif ( $running > 0 ) {
			$headline = __( 'Everything that is on is running.', 'magnero-seo' );
		} else {
			$headline = __( 'Nothing is switched on yet.', 'magnero-seo' );
		}

		echo '<div class="magneroseo-hero"><section class="magneroseo-card magneroseo-overview" aria-labelledby="magneroseo-overview-title">';
		echo '<div class="magneroseo-ring is-fill-' . esc_attr( (string) $fill ) . '" aria-hidden="true"><div><strong>' . esc_html( (string) $running ) . '</strong><small>' . esc_html( '/ ' . $total ) . '</small></div></div>';
		echo '<div class="magneroseo-overview-text"><p class="magneroseo-eyebrow">' . esc_html__( 'Active modules', 'magnero-seo' ) . '</p><h3 id="magneroseo-overview-title">' . esc_html( $headline ) . '</h3>';

		if ( $total > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: number of modules that run, 2: number of modules of the plugin */
					_n( '%1$d of %2$d module is running.', '%1$d of %2$d modules are running.', $total, 'magnero-seo' ),
					$running,
					$total
				)
			) . '</p>';
		}

		if ( $this->can_open( 'audit' ) ) {
			echo '<a class="magneroseo-link" href="' . esc_url( $this->screen_url( 'audit' ) ) . '">';
			/* translators: %s: name of a screen */
			echo esc_html( sprintf( __( 'Open %s', 'magnero-seo' ), $this->screen_label( 'audit' ) ) ) . '</a>';
		}

		echo '</div></section>';

		echo '<section class="magneroseo-card magneroseo-next magneroseo-attention" aria-labelledby="magneroseo-attention-title"><h3 class="magneroseo-eyebrow" id="magneroseo-attention-title">' . esc_html__( 'Needs attention', 'magnero-seo' );

		if ( array() !== $issues ) {
			echo ' <span class="magneroseo-count">' . esc_html( (string) count( $issues ) ) . '</span>';
		}

		echo '</h3>';

		if ( array() === $issues ) {
			echo '<p>' . esc_html__( 'Nothing was found that needs attention in what this page can read: the modules, whether search engines may index the site, other SEO plugins and the settings.', 'magnero-seo' ) . '</p>';

			if ( $this->can_open( 'setup' ) ) {
				echo '<a class="magneroseo-link" href="' . esc_url( $this->screen_url( 'setup' ) ) . '">';
				/* translators: %s: name of a screen */
				echo esc_html( sprintf( __( 'Open %s', 'magnero-seo' ), $this->screen_label( 'setup' ) ) ) . '</a>';
			}
		} else {
			echo '<ul class="magneroseo-attention-list">';

			foreach ( $issues as $issue ) {
				echo '<li><span class="magneroseo-badge ' . esc_attr( 'danger' === $issue['tone'] ? 'is-danger' : 'is-warning' ) . '">' . esc_html( 'danger' === $issue['tone'] ? __( 'Problem', 'magnero-seo' ) : __( 'Check', 'magnero-seo' ) ) . '</span> ' . esc_html( $issue['text'] );

				if ( '' !== $issue['url'] ) {
					echo ' <a class="magneroseo-link" href="' . esc_url( $issue['url'] ) . '">' . esc_html( $issue['link'] ) . '</a>';
				}

				echo '</li>';
			}

			echo '</ul>';
		}

		echo '</section></div>';

		Ui::metrics_open();
		Ui::metric( __( 'Running', 'magnero-seo' ), $total > 0 ? (string) $running : '', $total_note, $running > 0 ? 'success' : '' );
		Ui::metric( __( 'Switched off', 'magnero-seo' ), $total > 0 ? (string) $off : '', $total_note );
		Ui::metric( __( 'Need attention', 'magnero-seo' ), $total > 0 ? (string) $attention : '', __( 'A module that could not start or is blocked.', 'magnero-seo' ), $attention > 0 ? 'warning' : '' );

		if ( current_user_can( 'manage_options' ) ) {
			$blocked = null !== $this->settings->blocker();

			Ui::metric( __( 'Settings', 'magnero-seo' ), $blocked ? __( 'Saving disabled', 'magnero-seo' ) : __( 'Can be saved', 'magnero-seo' ), $blocked ? __( 'See the message at the top of the page.', 'magnero-seo' ) : '', $blocked ? 'danger' : 'success' );
		}

		Ui::metrics_close();
	}

	/**
	 * The facts that need attention, each with its words and the address where it can be dealt with (an empty address when there is none):
	 * a module that could not start or is blocked, search engines kept out by the Reading settings, another SEO plugin in charge of the head, and settings that
	 * cannot be saved. Only what this person may act on is listed.
	 *
	 * @return array<int, array{tone: string, text: string, link: string, url: string}>
	 */
	private function attention_items(): array {
		$items = array();

		foreach ( $this->modules->status() as $id => $status ) {
			if ( in_array( $status['reason'], array( Registry::REGISTERED, Registry::DISABLED ), true ) ) {
				continue;
			}

			$screen  = $this->module_screen( (string) $id );
			$items[] = array(
				'tone' => Registry::REGISTRATION_FAILED === $status['reason'] ? 'danger' : 'warning',
				'text' => sprintf(
					/* translators: 1: name of a module, 2: what is wrong with it */
					__( '%1$s: %2$s', 'magnero-seo' ),
					$this->module_label( (string) $id ),
					$this->module_status( (string) $id )
				),
				'link' => __( 'Open the screen', 'magnero-seo' ),
				'url'  => '' !== $screen && $this->can_open( $screen ) ? $this->screen_url( $screen ) : '',
			);
		}

		if ( ! (bool) get_option( 'blog_public' ) ) {
			$items[] = array(
				'tone' => 'warning',
				'text' => __( 'The site asks search engines not to index it.', 'magnero-seo' ),
				'link' => __( 'Open the Reading settings', 'magnero-seo' ),
				'url'  => current_user_can( 'manage_options' ) ? admin_url( 'options-reading.php' ) : '',
			);
		}

		if ( DefaultImageCheck::applies( $this->settings->get() ) ) {
			$items[] = array(
				'tone' => 'warning',
				'text' => __( 'No default sharing image: pages without a featured image have no og:image.', 'magnero-seo' ),
				'link' => __( 'Open the Titles & meta settings', 'magnero-seo' ),
				'url'  => $this->can_open( 'titles' ) ? $this->screen_url( 'titles' ) : '',
			);
		}

		$conflicts = array_map( static fn ( array $conflict ): string => $conflict['label'], $this->inspector->conflicts() );

		if ( array() !== $conflicts ) {
			$items[] = array(
				'tone' => 'warning',
				'text' => sprintf(
					/* translators: %s: names of other SEO plugins */
					__( 'Another SEO plugin is active (%s), so Magnero SEO prints no title, canonical, robots or social tags.', 'magnero-seo' ),
					implode( ', ', $conflicts )
				),
				'link' => '',
				'url'  => '',
			);
		}

		if ( current_user_can( 'manage_options' ) && null !== $this->settings->blocker() ) {
			$items[] = array(
				'tone' => 'danger',
				'text' => __( 'The stored settings cannot be saved until the problem at the top of the page is resolved.', 'magnero-seo' ),
				'link' => '',
				'url'  => '',
			);
		}

		return $items;
	}

	/**
	 * Prints the search and the state filter of the module cards (the script shows it; it only narrows the cards that are on the page).
	 *
	 * @param string $scope Element id of the grid of cards.
	 */
	private function render_module_filter( string $scope ): void {
		echo '<div class="magneroseo-toolbar" data-magneroseo-filter="' . esc_attr( $scope ) . '" data-magneroseo-filter-items=".magneroseo-module-card" hidden>';
		echo '<div class="magneroseo-toolbar-group"><span class="magneroseo-search"><label class="screen-reader-text" for="' . esc_attr( $scope . '-filter' ) . '">' . esc_html__( 'Search the modules', 'magnero-seo' ) . '</label>';
		echo '<input type="search" id="' . esc_attr( $scope . '-filter' ) . '" data-magneroseo-filter-search placeholder="' . esc_attr__( 'Search the modules', 'magnero-seo' ) . '" autocomplete="off" /></span>';
		echo '<div class="magneroseo-filters" role="group" aria-label="' . esc_attr__( 'Filter the modules', 'magnero-seo' ) . '">';

		$filters = array(
			'all'       => __( 'All', 'magnero-seo' ),
			'on'        => __( 'On', 'magnero-seo' ),
			'off'       => __( 'Off', 'magnero-seo' ),
			'attention' => __( 'Needs attention', 'magnero-seo' ),
		);

		foreach ( $filters as $value => $label ) {
			echo '<button type="button" data-magneroseo-filter-value="' . esc_attr( $value ) . '" aria-pressed="' . ( 'all' === $value ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button>';
		}

		echo '</div></div><p class="magneroseo-result-count magneroseo-toolbar-end" data-magneroseo-filter-count role="status"></p></div>';
	}

	/**
	 * Prints the state that replaces the cards while the filter shows none of them (hidden until the script needs it).
	 *
	 * @param string $scope Element id of the grid of cards.
	 */
	private function render_filter_empty( string $scope ): void {
		echo '<div data-magneroseo-filter-empty="' . esc_attr( $scope ) . '" hidden>';
		Ui::state( 'empty', __( 'No module matches', 'magnero-seo' ), __( 'Change the search or the filter to see the others.', 'magnero-seo' ) );
		echo '</div>';
	}

	/**
	 * The badge of a card whose saved state cannot be read or may not be changed: "Blocked" for stored settings that are newer or damaged, "Status unavailable" for anything else. The words are the ones of ModuleControl.
	 *
	 * @param string $status The status word of the state (blocked, unavailable or forbidden).
	 * @return array{class: string, word: string}
	 */
	private function unreadable_badge( string $status ): array {
		return 'blocked' === $status
			? array(
				'class' => 'is-danger',
				'word'  => __( 'Blocked', 'magnero-seo' ),
			)
			: array(
				'class' => 'is-warning',
				'word'  => __( 'Status unavailable', 'magnero-seo' ),
			);
	}

	/**
	 * The CSS class of the badge of a module state.
	 *
	 * @param string $reason Reason the registry gives for the module.
	 */
	private function state_class( string $reason ): string {
		return match ( $reason ) {
			Registry::REGISTERED => 'is-success',
			Registry::DISABLED => 'is-neutral',
			Registry::REGISTRATION_FAILED => 'is-danger',
			default => 'is-warning',
		};
	}

	/**
	 * The short word of a module state, for the overview.
	 *
	 * @param string $reason Reason the registry gives for the module.
	 */
	private function module_state( string $reason ): string {
		return match ( $reason ) {
			Registry::REGISTERED => __( 'Running', 'magnero-seo' ),
			Registry::DISABLED => __( 'Off', 'magnero-seo' ),
			Registry::REGISTRATION_FAILED => __( 'Failed to start', 'magnero-seo' ),
			default => __( 'Not running', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the module switches.
	 *
	 * @param array<string, mixed> $data The settings document.
	 */
	private function render_modules( array $data ): void {
		$this->screen_open( 'modules' );

		$this->render_module_filter( 'magneroseo-modules-cards' );

		echo '<div class="magneroseo-cards" id="magneroseo-modules-cards">';

		// The five modules whose switch is a field of the settings form: the card holds that very field (a hidden zero and the box), so that the form saves it
		// with the rest of the document and nothing else writes it.
		$texts = array(
			'metadata'  => __( 'Print the page title, meta description, robots directives and canonical link.', 'magnero-seo' ),
			'social'    => __( 'Print the Open Graph and Twitter card tags.', 'magnero-seo' ),
			'schema'    => __( 'Print structured data (JSON-LD) that describes the site and its public pages.', 'magnero-seo' ),
			'sitemap'   => __( 'Serve the XML sitemap of the public content of the site.', 'magnero-seo' ),
			'redirects' => __( 'Answer visits with the redirect rules stored on this site.', 'magnero-seo' ),
		);

		foreach ( $this->module_cards() as $id => $card ) {
			$key   = self::MODULE_SWITCHES[ $id ];
			$on    = (bool) $data[ $key ];
			$title = 'magneroseo-modules-title-' . $id;

			echo '<article class="magneroseo-card magneroseo-module-card magneroseo-module-' . esc_attr( $id ) . '" data-magneroseo-module-view="' . esc_attr( $id ) . '" data-magneroseo-state="' . ( $on ? 'on' : 'off' ) . '"><header class="magneroseo-module-top"><span class="magneroseo-module-icon" aria-hidden="true"></span>';

			// The one switch of the module, in the place the original design gives it (the top right of the card). It is the very field of the settings form, with the same name; its words are in the label
			// for assistive technology, and the card shows what the module is doing in the foot.
			$this->toggle_control( $key, $on, $texts[ $id ], false );

			echo '</header><h3 id="' . esc_attr( $title ) . '">' . esc_html( $card['label'] ) . '</h3>';

			echo '<div class="magneroseo-module-foot"><span class="magneroseo-module-state is-status"><span data-magneroseo-runtime="' . esc_attr( $id ) . '">' . esc_html( $this->module_status( $id ) ) . '</span></span>' . ( $this->can_open( $card['screen'] ) ? '<a class="magneroseo-link" href="' . esc_url( $this->screen_url( $card['screen'] ) ) . '" aria-describedby="' . esc_attr( $title ) . '">' . esc_html__( 'Open settings', 'magnero-seo' ) . '</a>' : '' ) . '</div></article>';
		}

		// The other modules keep their own flag and their own switch on their own screens (and on the overview): their cards say what the registry
		// says about this request and lead there. They are the same cards as on the overview.
		foreach ( $this->own_module_cards() as $id => $card ) {
			$this->render_family_view_card( $id, $card );
		}

		echo '</div>';

		$this->render_filter_empty( 'magneroseo-modules-cards' );

		echo '<p class="description">' . esc_html__( 'A change applies from the next page view. These settings stay available whichever modules are on.', 'magnero-seo' ) . '</p>';

		$this->screen_close();
	}

	/**
	 * Prints the on/off control of a setting of the settings form: a hidden zero (posted when the box is off) and the box, whose label is the switch.
	 *
	 * @param string $key     Setting key.
	 * @param bool   $checked Whether the box is on.
	 * @param string $text    Words beside the switch.
	 * @param bool   $visible Whether the words are printed beside the switch; when not, they are the name of the switch for assistive technology only.
	 */
	private function toggle_control( string $key, bool $checked, string $text, bool $visible = true ): void {
		$name = $this->name( $key );

		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" />'
			. '<label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . ' />' . ( $visible ? ' ' . esc_html( $text ) : '<span class="screen-reader-text">' . esc_html( $text ) . '</span>' ) . '</label>';
	}

	/**
	 * Prints the card of a module that keeps its own saved flag (the technical module, the link checker, the three outputs) on the Modules screen: what is saved,
	 * what the registry says, and the link to the screen that holds its settings. The saved switch is managed here through the family REST route.
	 *
	 * @param string                $id   Card id.
	 * @param array<string, string> $card The card: label, text, note, screen, kind and module.
	 */
	private function render_family_view_card( string $id, array $card ): void {
		$state = $this->family_states()[ $id ] ?? null;
		$title = 'magneroseo-modules-title-' . $id;
		$note  = 'magneroseo-modules-note-' . $id;
		$badge = null;
		$flag  = '';

		if ( 'registry' === $card['kind'] ) {
			$reason = $this->modules->status()[ $card['module'] ]['reason'] ?? Registry::DISABLED;
			$badge  = array(
				'class' => $this->state_class( $reason ),
				'word'  => $this->module_state( $reason ),
			);
			$flag   = in_array( $reason, array( Registry::REGISTERED, Registry::DISABLED ), true ) ? '' : ' data-magneroseo-attention';
		} elseif ( null !== $state ) {
			$badge = $state['badge'];
		}

		$known = null !== $state && 'ok' === $state['status'];

		// What is saved cannot be read or may not be changed: the badge says so instead of the registry's word, and the card is neither on nor off.
		if ( null !== $state && ! $known ) {
			$badge = $this->unreadable_badge( $state['status'] );
		}

		echo '<article class="magneroseo-card magneroseo-module-card magneroseo-module-' . esc_attr( $id ) . '" data-magneroseo-module-view="' . esc_attr( $id ) . '" data-magneroseo-state="' . ( ! $known ? '' : ( $state['enabled'] ? 'on' : 'off' ) ) . '"' . ( '' === $flag ? '' : ' data-magneroseo-attention' ) . '>';
		echo '<header class="magneroseo-module-top"><span class="magneroseo-module-icon" aria-hidden="true"></span>';

		if ( $known ) {
			echo '<span class="magneroseo-toggle" data-magneroseo-family-toggle hidden><button type="button" class="magneroseo-switch" id="magneroseo-modules-switch-' . esc_attr( $id ) . '" role="switch" aria-checked="' . ( $state['enabled'] ? 'true' : 'false' ) . '" aria-labelledby="' . esc_attr( $title ) . '" aria-describedby="' . esc_attr( $note ) . '" data-magneroseo-family-switch="' . esc_attr( $id ) . '" disabled><span class="magneroseo-switch-word" data-magneroseo-family-word aria-hidden="true">' . esc_html( $state['enabled'] ? __( 'On', 'magnero-seo' ) : __( 'Off', 'magnero-seo' ) ) . '</span></button></span>';
		}

		if ( null !== $badge ) {
			echo '<span class="magneroseo-badge ' . esc_attr( $badge['class'] ) . '" data-magneroseo-family-badge' . ( $known ? ' hidden' : '' ) . '>' . esc_html( $badge['word'] ) . '</span>';
		}

		echo '</header><h3 id="' . esc_attr( $title ) . '">' . esc_html( $card['label'] ) . '</h3>';
		echo '<p class="screen-reader-text" id="' . esc_attr( $note ) . '" data-magneroseo-family-note>' . esc_html( $card['note'] ) . '</p>';

		if ( null !== $state && '' !== $state['note'] ) {
			echo '<p class="magneroseo-toggle-note" data-state="' . esc_attr( 'blocked' === $state['status'] ? 'error' : 'warning' ) . '">' . esc_html( $state['note'] ) . '</p>';
		}

		echo '<div class="magneroseo-module-foot">';
		if ( $known ) {
			echo '<span class="magneroseo-module-state' . ( $state['enabled'] ? '' : ' is-off' ) . '" data-magneroseo-saved-state>' . esc_html( $state['enabled'] ? __( 'On', 'magnero-seo' ) : __( 'Off', 'magnero-seo' ) ) . '</span>';
		}
		if ( $this->can_open( $card['screen'] ) ) {
			echo '<a class="magneroseo-link" href="' . esc_url( $this->screen_url( $card['screen'] ) ) . '" aria-describedby="' . esc_attr( $title ) . '">' . esc_html__( 'Open settings', 'magnero-seo' ) . '</a>';
		}
		echo '</div></article>';
	}

	/**
	 * Prints the general settings, outside the settings form, in the six sections of the original design: Links (the switch of the technical module, the attachment pages, the links of the content and,
	 * under Advanced, the text of images and the feeds), Breadcrumbs, Webmaster tools (the verification codes), robots.txt (the virtual rules), llms.txt (the guide) and Privacy & system (deleting the
	 * data, and the facts of this install).
	 *
	 * The first five sections hold the forms of other screens (the technical module, the diagnostics, the llms.txt guide), printed by the panels of those screens with their own fields, nonces, revisions
	 * and permissions, each with its own Save; nothing here merges them or posts one for another. They read their stored settings only while this screen is the page (it is opened by a full page load);
	 * on any other page the section says so. The one field of the settings document here (deleting the data) points at the settings form with the form attribute, so that the settings form posts it from
	 * every screen as it always did; its Save is a button of that form. The search visibility of the archives is printed under Authors and Archives of the titles and meta settings only.
	 *
	 * @param array<string, mixed> $data   The settings document.
	 * @param bool                 $active Whether this screen is the page that was asked for.
	 */
	private function render_general( array $data, bool $active ): void {
		$this->screen_open( 'general' );

		$connected = array(
			'links'       => null !== $this->technical,
			'breadcrumbs' => null !== $this->crumbs,
			'webmaster'   => null !== $this->technical,
			'robots'      => null !== $this->crumbs,
			'llms'        => null !== $this->llms,
		);

		foreach ( $connected as $section => $has ) {
			$this->section_open( 'general', $section, $this->section_label( $section ) );
			echo '<div class="magneroseo-general-owner" data-magneroseo-owner>';

			if ( ! $has ) {
				echo '<div class="magneroseo-card"><p>' . esc_html__( 'This section is not connected on this site.', 'magnero-seo' ) . '</p></div>';
			} elseif ( $active ) {
				$this->render_general_owner( $section );
			} else {
				echo '<div class="magneroseo-card"><p>' . esc_html__( 'Open this section to see and edit it.', 'magnero-seo' ) . ' <a class="magneroseo-link" href="' . esc_url( AdminNavigation::general_url( $section ) ) . '">';
				/* translators: %s: name of a section of a screen */
				echo esc_html( sprintf( __( 'Open %s', 'magnero-seo' ), $this->section_label( $section ) ) ) . '</a></p></div>';
			}

			echo '</div>';
			$this->section_close();
		}

		$blocked = null !== $this->settings->blocker();
		$name    = $this->name( 'delete_data_on_uninstall' );

		$this->section_open( 'general', 'data', $this->section_label( 'data' ) );
		echo '<div class="magneroseo-card"><table class="form-table" role="presentation">';

		// The field of the settings document, outside the form and pointing at it: the hidden "0" and the switch, as checkbox_row() prints them, with the form attribute.
		echo '<tr><th scope="row">' . esc_html__( 'Deleting the plugin', 'magnero-seo' ) . '</th><td><input type="hidden" form="' . esc_attr( self::FORM_ID ) . '" name="' . esc_attr( $name ) . '" value="0" />'
			. '<label class="magneroseo-toggle-label"><input type="checkbox" form="' . esc_attr( self::FORM_ID ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( (bool) $data['delete_data_on_uninstall'], true, false ) . ' /> ' . esc_html__( 'Also delete all Magnero SEO data (settings and per-page SEO fields). Off by default: deleting the plugin keeps the data.', 'magnero-seo' ) . '</label></td></tr>';

		// Facts of this site that WordPress can tell, as rows of the same panel: who else prints the head, and the versions this runs on. They have no control and post nothing.
		$labels = array_map( static fn ( array $conflict ): string => $conflict['label'], $this->inspector->conflicts() );

		echo '<tr><th scope="row">' . esc_html__( 'Other SEO plugins', 'magnero-seo' ) . '</th><td>' . esc_html( array() === $labels ? __( 'None found. Magnero SEO prints the head tags it is switched on for.', 'magnero-seo' ) : implode( ', ', $labels ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'WordPress', 'magnero-seo' ) . '</th><td>' . esc_html( (string) get_bloginfo( 'version' ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'PHP', 'magnero-seo' ) . '</th><td>' . esc_html( PHP_VERSION ) . '</td></tr>';

		// The way back into the setup guide, which leaves the menu once it is finished: a plain link (opening the guide changes nothing).
		if ( $this->can_open( 'setup' ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Setup guide', 'magnero-seo' ) . '</th><td><a class="magneroseo-link" href="' . esc_url( $this->screen_url( 'setup' ) ) . '">' . esc_html__( 'Open the setup guide', 'magnero-seo' ) . '</a></td></tr>';
		}

		echo '</table>';

		// What is kept out of search results is set with the part of the site it is about, under Authors and Archives of the titles and meta settings: those fields are printed there, once.
		echo '<p class="description">' . esc_html__( 'Whether the author archives, the date archives and the search results are kept out of search results is set under Authors and Archives, in the titles and meta settings.', 'magnero-seo' );

		if ( $this->can_open( 'titles' ) ) {
			foreach ( array( 'authors', 'archives' ) as $part ) {
				/* translators: %s: name of a section of a screen */
				echo ' <a class="magneroseo-link" href="' . esc_url( $this->screen_url( 'titles' ) . '#' . $this->navigation->section_dom_id( 'titles', $part ) ) . '">' . esc_html( sprintf( __( 'Open %s', 'magnero-seo' ), $this->section_label( $part ) ) ) . '</a>';
			}
		}

		echo '</p><p class="magneroseo-actions"><button type="submit" form="' . esc_attr( self::FORM_ID ) . '" class="button button-primary"' . ( $blocked ? ' disabled="disabled"' : '' ) . '>' . esc_html__( 'Save', 'magnero-seo' ) . '</button></p></div>';
		$this->section_close();

		$this->screen_close();
	}

	/**
	 * Prints the form of another screen that stands in a section of the general settings, by the panel of that screen.
	 *
	 * @param string $section Section id of the general settings.
	 */
	private function render_general_owner( string $section ): void {
		if ( in_array( $section, array( 'links', 'webmaster' ), true ) ) {
			$this->technical?->render_general( $section );
		} elseif ( in_array( $section, array( 'breadcrumbs', 'robots' ), true ) ) {
			$this->crumbs?->render_general( $section );
		} else {
			$this->llms?->render_general();
		}
	}

	/**
	 * Prints a section of a screen that holds one card: a sentence that says where the controls of that group are (on another screen of this plugin) and the link to that screen, for a person who
	 * may open it. It has no control and posts nothing: it stands in the navigation of its screen where the original design has the group, and says the truth about where the group is today.
	 *
	 * @param string $screen   Screen id of the section.
	 * @param string $section  Section id; its label is section_label().
	 * @param string $text     The sentence.
	 * @param string $target   Screen id the controls are on.
	 * @param string $fragment Element id in that screen to open (a section), empty for the screen.
	 */
	private function render_pointer_section( string $screen, string $section, string $text, string $target, string $fragment = '' ): void {
		$this->section_open( $screen, $section, $this->section_label( $section ) );
		echo '<div class="magneroseo-card"><p>' . esc_html( $text ) . '</p>';

		if ( $this->can_open( $target ) ) {
			echo '<p><a class="magneroseo-link" href="' . esc_url( $this->screen_url( $target ) . ( '' === $fragment ? '' : '#' . $fragment ) ) . '">';
			/* translators: %s: name of a screen */
			echo esc_html( sprintf( __( 'Open %s', 'magnero-seo' ), $this->screen_label( $target ) ) ) . '</a></p>';
		}

		echo '</div>';
		$this->section_close();
	}

	/**
	 * Prints the title, description and social settings, and the panels of the post types and taxonomies that carry templates, each with the preview of
	 * what its templates make from a real page.
	 *
	 * @param array<string, mixed> $data   The settings document.
	 * @param bool                 $active Whether this screen is the page that was asked for (only then the real pages of the previews are looked up).
	 */
	private function render_titles( array $data, bool $active ): void {
		$this->screen_open( 'titles' );

		$contexts = $this->preview_contexts( $active );

		$this->section_open( 'titles', 'global', $this->section_label( 'global' ) );
		echo '<div class="magneroseo-card"><p>' . esc_html__( 'Templates may use these tokens:', 'magnero-seo' ) . ' ';

		foreach ( $this->template_tokens() as $token ) {
			echo '<code>{' . esc_html( $token ) . '}</code> ';
		}

		echo '</p><table class="form-table" role="presentation">';

		$this->select_row( 'separator', __( 'Separator', 'magnero-seo' ), $data['separator'], array_combine( Settings::SEPARATORS, Settings::SEPARATORS ) );
		$this->text_row( 'title_template', __( 'Title template', 'magnero-seo' ), $data['title_template'], 'text', '', true );
		$this->template_area_row( 'description_template', __( 'Description template', 'magnero-seo' ), $data['description_template'] );
		$this->checkbox_row( 'description_from_content', __( 'Summarise content', 'magnero-seo' ), (bool) $data['description_from_content'], __( 'Use the start of the content for {excerpt} when a post has no excerpt.', 'magnero-seo' ) );

		echo '</table>';
		$this->preview_box( 'global', $contexts, $data, 'title_template', 'description_template', '', '' );
		echo '</div>';

		// The card of the ACF field mapping: a card of the settings form (administrators only, like the whole form), next to the templates that use its variables.
		$this->custom_fields_panel->render( $this->settings->get(), $this->mapping_types(), SettingsRepository::OPTION );

		$this->section_close();

		$this->section_open( 'titles', 'home', $this->section_label( 'home' ) );
		echo '<div class="magneroseo-card"><table class="form-table" role="presentation">';

		$this->text_row( 'home_title_template', __( 'Home page title template', 'magnero-seo' ), $data['home_title_template'], 'text', '', true );
		$this->template_area_row( 'home_description_template', __( 'Home page description template', 'magnero-seo' ), $data['home_description_template'] );

		echo '</table>';
		$this->preview_box( 'home', $contexts, $data, 'home_title_template', 'home_description_template', 'title_template', 'description_template' );
		echo '</div>';
		$this->section_close();

		// One entry of the vertical navigation for each post type and each taxonomy, as the original has one for Posts, Pages, Products, Categories and Tags: its own panel, with its own templates, its
		// own search visibility and a preview made from a real page of that type. The types are the registered ones, so a custom type or taxonomy has its entry too.
		foreach ( $this->support->post_types() as $slug ) {
			$this->section_open( 'titles', 'post_types-' . $slug, $this->type_label( 'post_types', $slug ) );
			$this->render_context_panel( 'post_types', $slug, $data, $contexts );
			$this->section_close();
		}

		foreach ( $this->support->taxonomies() as $slug ) {
			$this->section_open( 'titles', 'taxonomies-' . $slug, $this->type_label( 'taxonomies', $slug ) );
			$this->render_context_panel( 'taxonomies', $slug, $data, $contexts );
			$this->section_close();
		}

		// The Authors and Archives entries of the original hold the real indexing choices: whether the author archives, the date archives and the search results are kept out of search results. They are the
		// fields that the general settings had under Indexing, moved here with the same names, values and notes (they are printed once, in this form, and nowhere else).
		$this->section_open( 'titles', 'authors', $this->section_label( 'authors' ) );
		echo '<div class="magneroseo-card"><table class="form-table" role="presentation">';
		$this->checkbox_row( 'noindex_author_archives', __( 'Author archives', 'magnero-seo' ), (bool) $data['noindex_author_archives'], __( 'noindex', 'magnero-seo' ) );
		echo '</table></div>';
		$this->section_close();

		$this->section_open( 'titles', 'archives', $this->section_label( 'archives' ) );
		echo '<div class="magneroseo-card"><table class="form-table" role="presentation">';
		$this->checkbox_row( 'noindex_date_archives', __( 'Date archives', 'magnero-seo' ), (bool) $data['noindex_date_archives'], __( 'noindex', 'magnero-seo' ) );
		$this->checkbox_row( 'noindex_search', __( 'Search results', 'magnero-seo' ), (bool) $data['noindex_search'], __( 'noindex', 'magnero-seo' ) );
		echo '</table></div>';
		$this->section_close();

		$this->section_open( 'titles', 'social', $this->section_label( 'social' ) );

		if ( DefaultImageCheck::applies( $this->settings->get() ) ) {
			echo '<p class="magneroseo-note" data-state="warning">' . esc_html__( 'No default sharing image: pages without a featured image have no og:image.', 'magnero-seo' ) . '</p>';
		}

		echo '<div class="magneroseo-card"><table class="form-table" role="presentation">';

		$this->media_row( 'default_social_image', __( 'Default social image URL', 'magnero-seo' ), (string) $data['default_social_image'], 'url', __( 'Use the address of an image from the media library (JPEG, PNG, WebP or GIF, at least 200 x 200 pixels). Pages whose own image cannot be used show this one.', 'magnero-seo' ) );
		$this->select_row( 'twitter_card', __( 'Twitter card', 'magnero-seo' ), $data['twitter_card'], array_combine( Settings::TWITTER_CARDS, Settings::TWITTER_CARDS ) );

		echo '</table></div>';
		$this->section_close();

		$this->screen_close();
	}

	/**
	 * Prints the panel of a post type or a taxonomy on the Titles screen: its templates (with the bar of tokens), its search visibility and the preview of what
	 * they make from a real page of that type. The fields are the same ones the table of the earlier screens held, with the same names, so that the settings
	 * form posts exactly what it did.
	 *
	 * @param string               $group    Settings group: post_types or taxonomies.
	 * @param string               $slug     Post type or taxonomy slug.
	 * @param array<string, mixed> $data     The settings document.
	 * @param array<string, mixed> $contexts The real pages the previews are made from, by context.
	 */
	private function render_context_panel( string $group, string $slug, array $data, array $contexts ): void {
		$entry   = $data[ $group ][ $slug ] ?? array();
		$noindex = $entry['noindex'] ?? null;
		$panel   = 'magneroseo-context-' . $group . '-' . $slug;
		$choice  = $this->name( $group, $slug, 'noindex' );

		// The panel stands in its own section, whose heading is the name of the type: the card says only which type it is (its slug) and that an empty template uses the global one.
		// The code and its question mark stay together at the start of the head (the head spreads its children apart); the question mark is named after the type, not its slug.
		echo '<div class="magneroseo-card magneroseo-context" id="' . esc_attr( $panel ) . '"><header><span class="magneroseo-context-head"><code>' . esc_html( $slug ) . '</code>';
		Ui::tip( __( 'An empty template uses the global one.', 'magnero-seo' ), $this->type_label( $group, $slug ), $panel . '-about' );
		echo '</span></header>';
		echo '<table class="form-table" role="presentation">';

		$fields = array(
			'title_template'       => __( 'Title template', 'magnero-seo' ),
			'description_template' => __( 'Description template', 'magnero-seo' ),
		);

		foreach ( $fields as $field => $field_label ) {
			$name = $this->name( $group, $slug, $field );

			// The description is a text area, as in the original design; the title stays one line. Same name, id and value either way.
			echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $field_label ) . '</label></th><td>';
			echo 'description_template' === $field
				? '<textarea class="large-text" rows="3" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">' . esc_textarea( (string) ( $entry[ $field ] ?? '' ) ) . '</textarea>'
				: '<input type="text" class="large-text" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) ( $entry[ $field ] ?? '' ) ) . '" />';
			Ui::token_bar( $name, $this->template_tokens( $group, $slug ) );
			echo '</td></tr>';
		}

		// Strict comparisons: unset (null) and an explicit false are different choices.
		echo '<tr><th scope="row"><label for="' . esc_attr( $choice ) . '">' . esc_html__( 'Search visibility', 'magnero-seo' ) . '</label></th><td><select id="' . esc_attr( $choice ) . '" name="' . esc_attr( $choice ) . '">'
			. '<option value=""' . ( null === $noindex ? ' selected="selected"' : '' ) . '>' . esc_html__( 'Default', 'magnero-seo' ) . '</option>'
			. '<option value="1"' . ( true === $noindex ? ' selected="selected"' : '' ) . '>' . esc_html__( 'noindex', 'magnero-seo' ) . '</option>'
			. '<option value="0"' . ( false === $noindex ? ' selected="selected"' : '' ) . '>' . esc_html__( 'index', 'magnero-seo' ) . '</option>'
			. '</select></td></tr></table>';

		$this->preview_box( $group . ':' . $slug, $contexts, $data, $this->path( $group, $slug, 'title_template' ), $this->path( $group, $slug, 'description_template' ), 'title_template', 'description_template' );
		echo '</div>';
	}

	/**
	 * The tokens a template may use: the seven names and the variables of the registered ACF mappings that apply to it, every one for a template of the whole site, those whose scope holds the
	 * type for the template of a post type, and none for the template of a taxonomy (a term is not a post and has no field of a post).
	 *
	 * @param string $group Settings group: post_types or taxonomies; empty for a template of the whole site.
	 * @param string $slug  Post type or taxonomy slug.
	 * @return string[]
	 */
	private function template_tokens( string $group = '', string $slug = '' ): array {
		$settings = $this->settings->get();

		if ( '' === $group ) {
			$names = $settings->acf_tokens();
		} else {
			$names = 'post_types' === $group ? $settings->acf_tokens( $slug ) : array();
		}

		return array_merge( TemplateEngine::TOKENS, $names );
	}

	/**
	 * The content types a mapping may apply to, for the card of the ACF field mapping: the slug and the label of each type that carries Magnero SEO data.
	 *
	 * @return array<string, string>
	 */
	private function mapping_types(): array {
		$types = array();

		foreach ( $this->support->post_types() as $slug ) {
			$types[ $slug ] = $this->type_label( 'post_types', $slug );
		}

		return $types;
	}

	/**
	 * The name of a post type or a taxonomy as the person knows it (its plural label), and its slug when the type has no label.
	 *
	 * @param string $group Settings group: post_types or taxonomies.
	 * @param string $slug  Post type or taxonomy slug.
	 */
	private function type_label( string $group, string $slug ): string {
		$object = 'post_types' === $group ? get_post_type_object( $slug ) : get_taxonomy( $slug );

		return is_object( $object ) && isset( $object->labels->name ) && '' !== (string) $object->labels->name ? (string) $object->labels->name : $slug;
	}

	/**
	 * The preview of what the templates of a context make, as a search result would show it: the address, the title and the description of a REAL page of
	 * the site (the latest public post of the type, the first term of the taxonomy, the home page). The page is printed already made from the SAVED
	 * templates by the template engine of the plugin (so it is right without the script), and the script makes it again, with the same rules, while a
	 * template is typed. When the screen was not opened from the menu, or the site has no public page of that kind yet, the box says so.
	 *
	 * @param string               $context              Context key: global, home, or group:slug.
	 * @param array<string, mixed> $contexts             The real pages the previews are made from, by context.
	 * @param array<string, mixed> $data                 The settings document.
	 * @param string               $title_field          Setting key (or path joined with bars) of the template of the title of this context.
	 * @param string               $description_field    Setting key (or path joined with bars) of the template of the description of this context.
	 * @param string               $title_fallback       Setting key of the template that is used when this one is empty; empty for none.
	 * @param string               $description_fallback Setting key of the template that is used when this one is empty; empty for none.
	 */
	private function preview_box( string $context, array $contexts, array $data, string $title_field, string $description_field, string $title_fallback, string $description_fallback ): void {
		$real = $contexts[ $context ] ?? null;

		if ( null === $real ) {
			echo '<div class="magneroseo-snippet is-empty">';
			Ui::state(
				'empty',
				$this->preview_available() ? __( 'No page to preview yet', 'magnero-seo' ) : __( 'The preview is made from a real page', 'magnero-seo' ),
				$this->preview_available() ? __( 'The site has no public page of this kind. The preview appears as soon as there is one.', 'magnero-seo' ) : __( 'Open this screen from the menu to see the title and the description that your templates make from a page of this site.', 'magnero-seo' ),
				$this->preview_available() ? '' : __( 'Open the preview', 'magnero-seo' ),
				$this->preview_available() ? '' : add_query_arg( 'magneroseo_preview', '1', $this->screen_url( 'titles' ) ),
				true
			);
			echo '</div>';

			return;
		}

		$separator = (string) $data['separator'];
		$values    = $real['values'];
		$title     = $this->first_template_text( array( $this->template_at( $data, $title_field ), $this->template_at( $data, $title_fallback ) ), $values, $separator );
		$text      = $this->first_template_text( array( $this->template_at( $data, $description_field ), $this->template_at( $data, $description_fallback ) ), $values, $separator );

		if ( '' === $title ) {
			$title = '' !== (string) $values['title'] ? (string) $values['title'] : (string) $values['site_title'];
		}

		$title_input = $this->input_id( $title_field );
		$title_back  = '' === $title_fallback ? '' : $this->name( $title_fallback );
		$desc_input  = $this->input_id( $description_field );
		$desc_back   = '' === $description_fallback ? '' : $this->name( $description_fallback );

		$summary_source = __( 'Made from this site and its tagline. The templates apply as you type; nothing is saved until you save the form.', 'magnero-seo' );

		if ( '' !== (string) $real['sample'] ) {
			$summary_source = sprintf(
				/* translators: %s: the title of the real page the preview is made from */
				__( 'Made from the page "%s". The templates apply as you type; nothing is saved until you save the form.', 'magnero-seo' ),
				(string) $real['sample']
			);
		}

		Ui::snippet(
			(string) $real['url'],
			$title,
			$text,
			$summary_source,
			array(
				'data-magneroseo-preview'              => $context,
				'data-magneroseo-title-input'          => $title_input,
				'data-magneroseo-title-fallback'       => $title_back,
				'data-magneroseo-description-input'    => $desc_input,
				'data-magneroseo-description-fallback' => $desc_back,
			)
		);
	}

	/**
	 * The text a template makes: the first template of the list that makes any text, as the resolver of the plugin decides it.
	 *
	 * @param string[]              $templates Templates in order of precedence.
	 * @param array<string, string> $values    Token values.
	 * @param string                $separator Title separator.
	 */
	private function first_template_text( array $templates, array $values, string $separator ): string {
		foreach ( $templates as $template ) {
			if ( '' === $template ) {
				continue;
			}

			$rendered = TemplateEngine::render( $template, $values, $separator, $this->settings->get()->acf_tokens() );

			if ( '' !== $rendered ) {
				return $rendered;
			}
		}

		return '';
	}

	/**
	 * A stored template: a setting key (title_template) or a path (post_types|post|title_template); an empty text for none.
	 *
	 * @param array<string, mixed> $data The settings document.
	 * @param string               $path Setting key, or a path whose parts are joined with a bar.
	 */
	private function template_at( array $data, string $path ): string {
		if ( '' === $path ) {
			return '';
		}

		$value = $data;

		foreach ( explode( '|', $path ) as $part ) {
			$value = is_array( $value ) && isset( $value[ $part ] ) ? $value[ $part ] : '';
		}

		return is_string( $value ) ? $value : '';
	}

	/**
	 * A setting path as the parts of a name joined with a bar (the reader template_at() takes).
	 *
	 * @param string ...$path Path segments below the option name.
	 */
	private function path( string ...$path ): string {
		return implode( '|', $path );
	}

	/**
	 * The element id of the field that holds a template (its name, as the fields print it), for a key or a path.
	 *
	 * @param string $path Setting key, or a path whose parts are joined with a bar.
	 */
	private function input_id( string $path ): string {
		return $this->name( ...explode( '|', $path ) );
	}

	/**
	 * Whether the real pages of the previews were looked up for this request (the Titles screen was opened from the menu).
	 */
	private function preview_available(): bool {
		return null !== $this->previews;
	}

	/**
	 * The real pages the previews are made from: the home page, and for each post type its latest public post and for each taxonomy its busiest term. They
	 * are only looked up while the Titles screen is the page (a handful of small queries), for somebody who may change the settings, and each one is made
	 * with the very builders the head output uses (ObjectContexts), so that a title, an excerpt or an author name is what the page would really have. A
	 * kind of content that has no public page yet has no entry; "global" is the first page that was found.
	 *
	 * @param bool $active Whether the Titles screen is the page that was asked for.
	 * @return array<string, array{values: array<string, string>, url: string, sample: string}>
	 */
	private function preview_contexts( bool $active ): array {
		if ( ! $active || ! current_user_can( 'manage_options' ) ) {
			return array();
		}

		if ( null !== $this->previews ) {
			return $this->previews;
		}

		$settings = $this->settings->get();
		$site     = Text::from_html( (string) get_bloginfo( 'name' ) );

		$common = array(
			'site_title'  => $site,
			'locale'      => get_locale(),
			'site_public' => (bool) get_option( 'blog_public' ),
		);

		$tagline  = Text::truncate( Text::from_html( (string) get_bloginfo( 'description' ) ), ObjectContexts::SUMMARY_LENGTH );
		$previews = array(
			'home' => array(
				'values' => array(
					'title'      => $site,
					'site_title' => $site,
					'page'       => '',
					'excerpt'    => $tagline,
					'term'       => '',
					'author'     => '',
				),
				'url'    => home_url( '/' ),
				'sample' => '',
			),
		);

		foreach ( $this->support->post_types() as $type ) {
			$post = $this->sample_post( $type );

			if ( null === $post ) {
				continue;
			}

			$context = ObjectContexts::singular( $post, $settings, $common, 1, '', null, false, false, $this->custom_fields_provider );

			$previews[ 'post_types:' . $type ] = array(
				'values' => $this->preview_values( $context ),
				'url'    => (string) $context->url,
				'sample' => $context->title,
			);

			if ( ! isset( $previews['global'] ) ) {
				$previews['global'] = $previews[ 'post_types:' . $type ];
			}
		}

		foreach ( $this->support->taxonomies() as $taxonomy ) {
			$term = $this->sample_term( $taxonomy );

			if ( null === $term ) {
				continue;
			}

			$link    = get_term_link( $term );
			$context = ObjectContexts::term( $term, $common, 1, '', is_string( $link ) ? $link : null );

			$previews[ 'taxonomies:' . $taxonomy ] = array(
				'values' => $this->preview_values( $context ),
				'url'    => (string) $context->url,
				'sample' => $context->title,
			);
		}

		$this->previews = $previews;

		return $this->previews;
	}

	/**
	 * The token values of a context, as the resolver of the plugin gets them.
	 *
	 * @param Context $context The context of a real page.
	 * @return array<string, string>
	 */
	private function preview_values( Context $context ): array {
		$values = array(
			'title'      => $context->title,
			'site_title' => $context->site_title,
			'page'       => $context->page_text,
			'excerpt'    => $context->is_restricted() ? '' : $context->excerpt,
			'term'       => $context->term,
			'author'     => $context->is_restricted() ? '' : $context->author,
		);

		// The plain text of the mapped fields of this page, when the reader gave any (a public page only): the variables of the mappings, and no other key.
		if ( ! $context->is_restricted() ) {
			foreach ( Variables::only_names( array_keys( $context->custom ) ) as $name ) {
				$values[ $name ] = $context->custom[ $name ];
			}
		}

		return $values;
	}

	/**
	 * The latest public post of a type that has no password, or null when there is none. The query keeps the filters of WordPress (a filter may add a post that is not what was asked for), so the
	 * answer is checked again: only a published post of that very type without a password is a sample, and a preview never shows anything else.
	 *
	 * @param string $type Post type.
	 */
	private function sample_post( string $type ): ?WP_Post {
		$found = get_posts(
			array(
				'post_type'              => $type,
				'post_status'            => 'publish',
				'numberposts'            => 1,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'has_password'           => false,
				'no_found_rows'          => true,
				'suppress_filters'       => false,
				'update_post_term_cache' => false,
			)
		);

		foreach ( $found as $post ) {
			if ( $post instanceof WP_Post && $type === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password ) {
				return $post;
			}
		}

		return null;
	}

	/**
	 * The busiest term of a taxonomy (one that has public posts), or null when there is none.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	private function sample_term( string $taxonomy ): ?WP_Term {
		$found = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'number'     => 1,
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);

		return is_array( $found ) && isset( $found[0] ) && $found[0] instanceof WP_Term ? $found[0] : null;
	}

	/**
	 * Prints the sitemap settings, the builder of the HTML sitemap shortcode and the sitemap choice of every post type and taxonomy (with what each one holds, read
	 * while this screen is the page).
	 *
	 * @param Settings             $settings The current settings.
	 * @param array<string, mixed> $data     The settings document.
	 * @param bool                 $active   Whether this screen is the page that was asked for.
	 */
	private function render_sitemaps( Settings $settings, array $data, bool $active ): void {
		$this->screen_open( 'sitemaps' );

		$this->section_open( 'sitemaps', 'settings', $this->section_label( 'settings' ) );
		echo '<div class="magneroseo-card"><p>' . esc_html__( 'These settings apply while the Sitemap module is on. Content is listed only when it is public and its own indexing settings allow it. Which post types and taxonomies are listed is chosen under Content types.', 'magnero-seo' ) . '</p><table class="form-table" role="presentation">';

		$this->address_row( $settings );
		$this->status_row( $settings );
		// The "Google Search Console" row (SitemapGooglePanel): prints nothing for a person who may not manage the connections or while the connection service is not there.
		do_action( 'magneroseo_sitemap_gsc_row' ); // SitemapGooglePanel::ROW_HOOK, written out so the prefix is visible to the checkers.
		$this->checkbox_row( 'sitemap_robots_line', __( 'robots.txt', 'magnero-seo' ), (bool) $data['sitemap_robots_line'], __( 'Name the sitemap in robots.txt.', 'magnero-seo' ), __( 'The line is added to the robots.txt that WordPress generates. A robots.txt file that exists in the site folder is served as it is and is not changed; add the sitemap address to it yourself.', 'magnero-seo' ) );
		$this->number_row( 'sitemap_urls_per_file', __( 'Addresses per file', 'magnero-seo' ), $data['sitemap_urls_per_file'], Settings::SITEMAP_URLS_PER_FILE_MIN, Settings::SITEMAP_URLS_PER_FILE_MAX, Settings::SITEMAP_URLS_PER_FILE_DEFAULT, __( 'The most page addresses one sitemap file holds; a larger sitemap is split into several files.', 'magnero-seo' ) );
		$this->text_row(
			'sitemap_exclude_posts',
			__( 'Excluded posts', 'magnero-seo' ),
			implode( ', ', $settings->sitemap_excluded_posts() ),
			'text',
			sprintf(
				/* translators: %d: the most IDs the list takes */
				__( 'IDs of posts, pages or other content to keep out of the sitemap, separated by commas, for example 12, 48, 305. Up to %d IDs; empty keeps nothing out.', 'magnero-seo' ),
				Settings::SITEMAP_EXCLUDE_LIMITS['sitemap_exclude_posts']
			)
		);
		$this->text_row(
			'sitemap_exclude_terms',
			__( 'Excluded terms', 'magnero-seo' ),
			implode( ', ', $settings->sitemap_excluded_terms() ),
			'text',
			sprintf(
				/* translators: %d: the most IDs the list takes */
				__( 'IDs of categories, tags or other terms to keep out of the sitemap, separated by commas. Up to %d IDs; empty keeps nothing out.', 'magnero-seo' ),
				Settings::SITEMAP_EXCLUDE_LIMITS['sitemap_exclude_terms']
			)
		);

		echo '</table></div>';
		$this->section_close();

		$facts = $active ? $this->sitemap_facts( $settings ) : array();

		// One entry of the vertical navigation for each part of the sitemap, as the original has: the content types, the taxonomies, the authors, the HTML map and the images (its pictures), and the
		// special sitemaps (news, video, podcast), which are on a screen of their own. Every control of the settings document stays where it was, in the one form, with the same name.
		$this->section_open( 'sitemaps', 'types', $this->section_label( 'types' ) );

		if ( $active ) {
			echo '<p class="description">' . esc_html__( 'Published is the number of public items of the type that exist. What the sitemap really lists is decided by the usual indexing and privacy rules: content that is private or set to noindex is not listed.', 'magnero-seo' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'The number of items of each type is read when you open this screen from the menu.', 'magnero-seo' ) . ' <a class="magneroseo-link" href="' . esc_url( add_query_arg( 'magneroseo_inventory', '1', $this->screen_url( 'sitemaps' ) ) ) . '">' . esc_html__( 'Open the inventory', 'magnero-seo' ) . '</a></p>';
		}

		$this->render_type_table( 'post_types', __( 'Post types', 'magnero-seo' ), $this->support->post_types(), array( 'sitemap', 'inventory' ), $data['post_types'], $facts, false );
		echo '<p class="description">' . esc_html__( 'Sitemap: Exclude keeps the type out of the sitemap; Default and Include leave it in. Either way the usual indexing and privacy rules still apply, so content that is not public or is set to noindex is not listed.', 'magnero-seo' ) . '</p>';
		$this->section_close();

		$this->section_open( 'sitemaps', 'taxonomies', $this->section_label( 'taxonomies' ) );
		$this->render_type_table( 'taxonomies', __( 'Taxonomies', 'magnero-seo' ), $this->support->taxonomies(), array( 'sitemap', 'inventory' ), $data['taxonomies'], $facts, false );
		echo '<p class="description">' . esc_html__( 'Sitemap: Exclude keeps the type out of the sitemap; Default and Include leave it in. Either way the usual indexing and privacy rules still apply, so content that is not public or is set to noindex is not listed.', 'magnero-seo' ) . '</p>';
		$this->section_close();

		$this->section_open( 'sitemaps', 'authors', $this->section_label( 'authors' ) );
		echo '<div class="magneroseo-card"><table class="form-table" role="presentation">';
		$this->checkbox_row( 'sitemap_authors', __( 'Authors', 'magnero-seo' ), (bool) $data['sitemap_authors'], __( 'List the author pages.', 'magnero-seo' ), __( 'An author is listed only when the author archives are not set to noindex (see Authors in the titles and meta settings), the public profile of the author is safe to list and the author has published posts that visitors can see. This setting changes neither the noindex choice nor any privacy rule.', 'magnero-seo' ) );
		echo '</table></div>';
		$this->section_close();

		$this->section_open( 'sitemaps', 'html', $this->section_label( 'html' ) );
		$this->render_html_map( $settings );
		$this->section_close();

		$this->section_open( 'sitemaps', 'images', $this->section_label( 'images' ) );
		echo '<div class="magneroseo-card"><table class="form-table" role="presentation">';
		$this->checkbox_row( 'sitemap_images', __( 'Images', 'magnero-seo' ), (bool) $data['sitemap_images'], __( 'List the images of each page.', 'magnero-seo' ), __( 'Only public images that can be listed are used.', 'magnero-seo' ) );
		$this->number_row( 'sitemap_images_per_url', __( 'Images per page', 'magnero-seo' ), $data['sitemap_images_per_url'], Settings::SITEMAP_IMAGES_PER_URL_MIN, Settings::SITEMAP_IMAGES_PER_URL_MAX, Settings::SITEMAP_IMAGES_PER_URL_DEFAULT, __( 'The most images listed for one page; 0 lists none.', 'magnero-seo' ) );
		echo '</table></div>';
		$this->section_close();

		// The news, video and podcast outputs of the original are the screen "News, video & podcast" (their own switches and settings): the section says so and leads there.
		$this->render_pointer_section( 'sitemaps', 'special', $this->screen_lede( 'special-sitemaps' ), 'special-sitemaps' );

		$this->screen_close();
	}

	/**
	 * What each post type and taxonomy holds and whether the sitemap can list it, read for the Sitemap screen only: the number of published items (WordPress's own cached
	 * counts) and one sentence from the settings of the type. The sentence follows the rules the sitemap itself applies (a type that is excluded or set to noindex is not
	 * listed); it does not count what the sitemap lists, which would take the sources the XML files are made from.
	 *
	 * @param Settings $settings The current settings.
	 * @return array<string, array{count: string, note: string}> By group and slug ("post_types:post").
	 */
	private function sitemap_facts( Settings $settings ): array {
		$facts = array();

		foreach ( $this->support->post_types() as $slug ) {
			$counts = wp_count_posts( $slug );

			$facts[ 'post_types:' . $slug ] = array(
				'count' => number_format_i18n( (int) ( $counts->publish ?? 0 ) ),
				'note'  => $this->inventory_note( $settings->post_type_sitemap( $slug ), $settings->post_type_noindex( $slug ) ),
			);
		}

		foreach ( $this->support->taxonomies() as $slug ) {
			$total = wp_count_terms(
				array(
					'taxonomy'   => $slug,
					'hide_empty' => false,
				)
			);

			$facts[ 'taxonomies:' . $slug ] = array(
				'count' => is_wp_error( $total ) ? '' : number_format_i18n( (int) $total ),
				'note'  => $this->inventory_note( $settings->taxonomy_sitemap( $slug ), $settings->taxonomy_noindex( $slug ) ),
			);
		}

		return $facts;
	}

	/**
	 * The sentence that says whether a type can be in the sitemap, from its two settings.
	 *
	 * @param bool|null $choice  The sitemap choice of the type: false is Exclude, anything else leaves it in.
	 * @param bool      $noindex Whether the type is set to noindex.
	 */
	private function inventory_note( ?bool $choice, bool $noindex ): string {
		if ( false === $choice ) {
			return __( 'Left out by your choice.', 'magnero-seo' );
		}

		if ( $noindex ) {
			return __( 'Not listed: the type is set to noindex.', 'magnero-seo' );
		}

		return __( 'Listed when public and indexable.', 'magnero-seo' );
	}

	/**
	 * Prints the card of the HTML sitemap: what the shortcode needs to be shown, and a builder that writes the shortcode with the attributes the service accepts
	 * (the source, the number of links on a page and the name of the map). The builder fields have no name, so the settings form never posts them; the
	 * shortcode is text for a Shortcode block, and nothing about it is stored here. The limits and the patterns are the ones of the HTML sitemap service itself.
	 *
	 * @param Settings $settings The current settings.
	 */
	private function render_html_map( Settings $settings ): void {
		$ours    = shortcode_exists( HtmlOutput::TAG );
		$shown   = $settings->sitemap_enabled() && (bool) get_option( 'blog_public' ) && $this->inspector->owns_frontend();
		$sources = array(
			HtmlCursor::ALL => __( 'Every source', 'magnero-seo' ),
		);

		foreach ( $this->support->post_types() as $slug ) {
			$sources[ 'posts:' . $slug ] = $this->type_label( 'post_types', $slug );
		}

		foreach ( $this->support->taxonomies() as $slug ) {
			$sources[ 'taxonomies:' . $slug ] = $this->type_label( 'taxonomies', $slug );
		}

		if ( $settings->sitemap_authors() ) {
			$sources['users'] = __( 'Authors', 'magnero-seo' );
		}

		echo '<div class="magneroseo-card magneroseo-html-map"><header><h3>' . esc_html__( 'HTML sitemap', 'magnero-seo' );
		Ui::tip( __( 'A page of links to the same public content as the XML sitemap, for visitors. Put the shortcode in a Shortcode block of a published page or post. It lists only what the XML sitemap would list.', 'magnero-seo' ), __( 'HTML sitemap', 'magnero-seo' ), 'magneroseo-html-map-about' );
		echo '</h3><span class="magneroseo-badge ' . esc_attr( $shown ? 'is-success' : 'is-neutral' ) . '">' . esc_html( $shown ? __( 'Can be shown', 'magnero-seo' ) : __( 'Not shown', 'magnero-seo' ) ) . '</span></header>';

		if ( ! $shown ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The shortcode shows nothing while the Sitemap module is off, the site is hidden from search engines or another SEO plugin is in charge.', 'magnero-seo' ) . '</p>';
		}

		if ( ! $ours ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The shortcode is not registered on this request, so a page that holds it shows the shortcode as text.', 'magnero-seo' ) . '</p>';
		}

		echo '<div class="magneroseo-shortcode" data-magneroseo-shortcode="' . esc_attr( HtmlOutput::TAG ) . '">';
		echo '<div class="magneroseo-shortcode-fields">';
		echo '<div class="magneroseo-field"><label for="magneroseo-html-source">' . esc_html__( 'Source', 'magnero-seo' ) . '</label><select id="magneroseo-html-source" data-magneroseo-shortcode-attr="source" data-default="' . esc_attr( HtmlCursor::ALL ) . '">';

		foreach ( $sources as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>';
		}

		echo '</select></div>';
		echo '<div class="magneroseo-field"><label for="magneroseo-html-per-page">' . esc_html__( 'Links on a page', 'magnero-seo' ) . '</label><input type="number" class="small-text" id="magneroseo-html-per-page" min="1" max="' . esc_attr( (string) HtmlCursor::MAX_PER_PAGE ) . '" step="1" value="' . esc_attr( (string) HtmlCursor::DEFAULT_PER_PAGE ) . '" data-magneroseo-shortcode-attr="per_page" data-default="' . esc_attr( (string) HtmlCursor::DEFAULT_PER_PAGE ) . '" /><p class="magneroseo-field-hint">' . esc_html(
			sprintf(
				/* translators: 1: the fewest links on a page, 2: the most links on a page */
				__( 'A whole number from %1$d to %2$d.', 'magnero-seo' ),
				1,
				HtmlCursor::MAX_PER_PAGE
			)
		) . '</p></div>';
		echo '<div class="magneroseo-field"><label for="magneroseo-html-instance">' . esc_html__( 'Name of the map', 'magnero-seo' ) . '</label><input type="text" class="regular-text" id="magneroseo-html-instance" maxlength="32" value="' . esc_attr( HtmlCursor::DEFAULT_INSTANCE ) . '" data-magneroseo-shortcode-attr="instance" data-default="' . esc_attr( HtmlCursor::DEFAULT_INSTANCE ) . '" pattern="[a-z][a-z0-9_\-]{0,31}" spellcheck="false" autocomplete="off" /><p class="magneroseo-field-hint">' . esc_html__( 'Lower case letters, digits, hyphens and underscores, starting with a letter. Give every map on one page its own name.', 'magnero-seo' ) . '</p></div>';
		echo '</div>';
		echo '<p class="magneroseo-field-label">' . esc_html__( 'Shortcode', 'magnero-seo' ) . '</p>';
		Ui::code( '[' . HtmlOutput::TAG . ']', __( 'Shortcode of the HTML sitemap', 'magnero-seo' ), 'magneroseo-html-shortcode' );
		echo '<p class="magneroseo-actions"><button type="button" class="button button-small" data-magneroseo-copy="magneroseo-html-shortcode" hidden>' . esc_html__( 'Copy the shortcode', 'magnero-seo' ) . '</button></p>';
		echo '</div></div>';
	}

	/**
	 * Prints the Schema screen: the site identity settings (fields of the settings form) and, when a panel was given, the advanced schema content (the
	 * types, the templates and their entries, whose controls belong to forms of their own that are printed after the settings form).
	 *
	 * @param Settings $settings The current settings.
	 * @param bool     $active   Whether this screen is the page that was asked for.
	 */
	private function render_schema( Settings $settings, bool $active = false ): void {
		$this->screen_open( 'schema' );

		// The sections of the original screen, in its order: the library and the templates (the panel prints them as sections of this screen when it was given), then the site identity. Without the panel the
		// identity is the whole screen and needs no section of its own.
		if ( null !== $this->schema_panel ) {
			$this->schema_panel->render( $active );
			$this->section_open( 'schema', 'identity', __( 'Site identity', 'magnero-seo' ) );
		}

		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'Site identity', 'magnero-seo' );
		Ui::tip( __( 'Who is behind this site, for structured data. What is entered here is stored as it is: nothing is taken from an account or an author profile. An Organization without a public name is named after the site title.', 'magnero-seo' ), __( 'Site identity', 'magnero-seo' ), 'magneroseo-site-identity-about' );
		echo '</h3><table class="form-table" role="presentation">';

		$this->select_row(
			'schema_site_type',
			__( 'Identity type', 'magnero-seo' ),
			$settings->schema_site_type(),
			array(
				'none'         => __( 'Disabled', 'magnero-seo' ),
				'Organization' => __( 'Organization', 'magnero-seo' ),
				'Person'       => __( 'Person', 'magnero-seo' ),
			)
		);
		$this->text_row(
			'schema_site_name',
			__( 'Public name', 'magnero-seo' ),
			$settings->schema_site_name(),
			'text',
			__( 'The name of the organization or person as visitors should know it, written out in full. It may contain any character, such as @; HTML tags are removed when it is saved. Empty states no name, except that an Organization is then named after the site title. The name and the logo are kept when the type is Disabled.', 'magnero-seo' )
		);
		$this->media_row(
			'schema_site_logo_id',
			__( 'Logo image ID', 'magnero-seo' ),
			(string) $settings->schema_site_logo_id(),
			'id',
			__( 'The logo image, chosen from the Media Library. Without the picker, open the image in the Media Library and read the number after post= in the address bar. Empty or 0 means no logo. The ID is kept whichever type is chosen.', 'magnero-seo' )
		);

		echo '</table></div>';

		if ( null === $this->schema_panel ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Other schema types and a template library are planned and not ready for use yet.', 'magnero-seo' ) . '</p>';
		} else {
			$this->section_close();
		}

		$this->screen_close();
	}

	/**
	 * Prints the Redirects screen: the rules (the panel), what the module is doing (its switch is on the Modules screen, so that no
	 * control is posted twice) and the one text area that holds the other sites a redirect may lead to.
	 *
	 * @param Settings $settings   The current settings.
	 * @param bool     $active     Whether this screen is the page that was asked for.
	 * @param bool     $with_hosts Whether the list of the other sites a redirect may lead to is printed: it is a field of the settings form, a security setting that
	 *                             only administrators change, so a page printed for anybody else leaves it out.
	 */
	private function render_redirects( Settings $settings, bool $active, bool $with_hosts ): void {
		$this->screen_open( 'redirects' );

		$reason = $this->modules->status()['redirects']['reason'] ?? '';

		$this->redirect_panel->render_rules( $active, $settings->redirects_enabled() );

		$this->section_open( 'redirects', 'status', $this->section_label( 'status' ) );
		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Redirects', 'magnero-seo' );
		Ui::tip( __( 'While the Redirects module is on, a visit to an address that has a stored redirect rule is sent to the address of that rule, or answered as gone. A visit that matches no rule is left alone.', 'magnero-seo' ), __( 'Redirects', 'magnero-seo' ), 'magneroseo-redirects-module-about' );
		echo '</h3><span class="magneroseo-badge ' . esc_attr( $this->state_class( $reason ) ) . '" data-magneroseo-module-badge="redirects">' . esc_html( $this->module_state( $reason ) ) . '</span></header>';
		echo '<p>' . esc_html__( 'The switch is on the Modules screen. A change applies from the next page view.', 'magnero-seo' ) . ( $this->can_open( 'modules' ) ? ' <a class="magneroseo-link" href="' . esc_url( $this->screen_url( 'modules' ) ) . '">' . esc_html__( 'Open Modules', 'magnero-seo' ) . '</a>' : '' ) . '</p>';

		if ( array() !== $this->inspector->conflicts() ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Another SEO plugin is active on this site, so Magnero SEO sends no redirect for now.', 'magnero-seo' ) . '</p>';
		}

		echo '<p class="magneroseo-note">' . esc_html__( 'Importing redirect rules from another SEO plugin or from a settings file is on the Tools & data screen. It shows a preview first and writes nothing until you confirm exactly that preview; a rule that duplicates a stored rule with another definition, or that starts a loop or too long a chain, is left out, and a stored rule is never replaced. Switching the module on creates no rule and watches no address.', 'magnero-seo' ) . '</p></div>';
		$this->section_close();

		if ( ! $with_hosts ) {
			$this->screen_close();

			return;
		}

		$this->section_open( 'redirects', 'hosts', $this->section_label( 'hosts' ) );
		echo '<div class="magneroseo-card"><p>' . esc_html__( 'Addresses on this site do not need to be added to this list. A redirect to another site is sent only when the host name of that site is on this list. An empty list means that no redirect to another site is sent.', 'magnero-seo' ) . '</p><table class="form-table" role="presentation">';

		$this->textarea_row(
			'redirects_allowed_hosts',
			__( 'Allowed sites', 'magnero-seo' ),
			implode( "\n", $settings->redirects_allowed_hosts() ),
			8,
			sprintf(
				/* translators: 1: the most host names the list takes, 2: the most bytes of the whole text */
				__( 'One host name per line, for example www.example.org. Write the name only: no http://, port, path, wildcard or pattern. Capitals are saved as lower case. Up to %1$d host names and %2$d bytes in all; a longer list is refused, never cut short.', 'magnero-seo' ),
				Settings::REDIRECT_HOSTS_MAX,
				Settings::REDIRECT_HOSTS_FORM_MAX_BYTES
			)
		);

		echo '</table></div>';
		$this->section_close();

		$this->screen_close();
	}

	/**
	 * Prints the 404 monitor screen. It has no field of the settings form, so it sits outside it, and its forms are plain forms.
	 *
	 * @param bool $active Whether this screen is the page that was asked for.
	 */
	private function render_notfound( bool $active ): void {
		$this->screen_open( '404' );

		$reason = $this->modules->status()['notfound']['reason'] ?? '';

		$this->notfound_panel->render( $active, $this->module_state( $reason ), $this->state_class( $reason ) );
		$this->screen_close();
	}

	/**
	 * Prints the Local SEO screen. Its forms post to admin-post.php, so it sits outside the settings form. Only the screen that is the page
	 * reads the stored locations; any other page of the document says where they are.
	 *
	 * @param bool $active Whether this screen is the page that was asked for.
	 */
	private function render_local( bool $active ): void {
		$this->screen_open( 'local' );

		if ( $active ) {
			$this->local_panel->render();
		} else {
			echo '<div class="magneroseo-card"><p>' . esc_html__( 'The locations are listed when you open this screen from the menu.', 'magnero-seo' ) . ' <a class="magneroseo-link" href="' . esc_url( $this->local_panel->screen_url() ) . '">' . esc_html__( 'Open Local SEO', 'magnero-seo' ) . '</a></p></div>';
		}

		$this->screen_close();
	}

	/**
	 * Prints the shop SEO screen. Its forms post to admin-post.php, so it sits outside the settings form. Only the screen that is the page reads the shop
	 * plugins and the stored preferences; any other page of the document says where they are.
	 *
	 * @param bool $active Whether this screen is the page that was asked for.
	 */
	private function render_commerce( bool $active ): void {
		$this->screen_open( 'commerce' );

		if ( $active ) {
			$this->commerce_panel->render();
		} else {
			echo '<div class="magneroseo-card"><p>' . esc_html__( 'The shop settings are shown when you open this screen from the menu.', 'magnero-seo' ) . ' <a class="magneroseo-link" href="' . esc_url( $this->commerce_panel->screen_url() ) . '">' . esc_html__( 'Open the shop screen', 'magnero-seo' ) . '</a></p></div>';
		}

		$this->screen_close();
	}

	/**
	 * Prints the Roles & access screen: the role policy as a table. Its form posts to admin-post.php, so it sits outside the settings form, and the policy
	 * is read by the screen itself.
	 */
	private function render_roles(): void {
		$this->screen_open( 'roles' );
		$this->roles_panel->render();
		$this->screen_close();
	}

	/**
	 * Prints the setup guide. Its forms post to admin-post.php, so it sits outside the settings form. Only the screen that is the page reads its progress.
	 *
	 * @param bool $active Whether this screen is the page that was asked for.
	 */
	private function render_setup( bool $active ): void {
		$this->screen_open( 'setup' );
		$this->setup_panel->render( $active );
		$this->screen_close();
	}

	/**
	 * Prints a screen that has a panel of its own (the content analysis, the links, the audit, the connections, the analytics). Its forms post to admin-post.php,
	 * so it sits outside the settings form, and only the screen that is the page reads its data: any other page of the document says where it is. A ready screen
	 * whose panel was not given says so instead of showing controls that would do nothing.
	 *
	 * @param string $id     Screen id.
	 * @param bool   $active Whether this screen is the page that was asked for.
	 */
	private function render_panel( string $id, bool $active ): void {
		$this->screen_open( $id );

		if ( ! isset( $this->bodies[ $id ] ) ) {
			echo '<div class="magneroseo-card"><p>' . esc_html__( 'This screen is not connected on this site.', 'magnero-seo' ) . '</p></div>';
		} elseif ( $active ) {
			( $this->bodies[ $id ] )();
		} else {
			echo '<div class="magneroseo-card"><p>' . esc_html__( 'What this screen holds is shown when you open it from the menu.', 'magnero-seo' ) . ' <a class="magneroseo-link" href="' . esc_url( $this->screen_url( $id ) ) . '">';
			/* translators: %s: name of a screen */
			echo esc_html( sprintf( __( 'Open %s', 'magnero-seo' ), $this->screen_label( $id ) ) ) . '</a></p></div>';
		}

		$this->screen_close();
	}

	/**
	 * Prints the data check. It has a form of its own, so it sits outside the settings form.
	 *
	 * @param bool $active Whether the Tools & data screen is the page that was asked for.
	 */
	private function render_tools( bool $active ): void {
		$this->screen_open( 'tools' );

		echo '<div class="magneroseo-card magneroseo-data">';

		$this->data->render( $active );

		echo '</div>';

		// The controls of the portability family sit inside the card above (DataPanel prints them after the data check). When they are not there, the missing dependency is said in words: never a mock, never "coming soon".
		$reason = $this->portability_note();

		if ( '' !== $reason ) {
			echo '<p class="magneroseo-note">' . esc_html( $reason ) . '</p>';
		}

		$this->screen_close();
	}

	/**
	 * What the Data screen says about the import, export, bulk editing and revision controls when they are not on it: the dependency that is missing, in words. Empty while they are.
	 */
	private function portability_note(): string {
		return match ( $this->portability_reason ) {
			'multisite' => __( 'Import from other SEO plugins, the settings file, CSV files, bulk editing and field revisions are not offered on a multisite network: nothing about them has been checked there, and nothing is promised.', 'magnero-seo' ),
			'unavailable' => __( 'Import from other SEO plugins, the settings file, CSV files, bulk editing and field revisions could not be prepared on this request, so their controls are not shown. Nothing was changed; load the page again to try again.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * Prints the help screen: what is ready, what is planned, and what is not connected.
	 */
	private function render_help(): void {
		$this->screen_open( 'help' );

		// The modules that each screen holds, with what the registry says about each now: the help names no state it cannot read.
		$held = array();

		foreach ( array_keys( $this->modules->status() ) as $module ) {
			$held[ $this->module_screen( (string) $module ) ][] = (string) $module;
		}

		echo '<h3 class="magneroseo-section-title">' . esc_html__( 'Ready to use', 'magnero-seo' ) . '</h3><div class="magneroseo-cards">';

		foreach ( $this->navigation->ready_ids() as $id ) {
			if ( 'help' === $id || ! $this->can_open( $id ) ) {
				continue;
			}

			echo '<article class="magneroseo-card magneroseo-help-card"><header><h3><a href="' . esc_url( $this->screen_url( $id ) ) . '">' . esc_html( $this->screen_label( $id ) ) . '</a></h3></header>';
			echo '<p>' . esc_html( $this->screen_lede( $id ) ) . '</p>';

			foreach ( $held[ $id ] ?? array() as $module ) {
				$reason = $this->modules->status()[ $module ]['reason'] ?? '';

				echo '<p class="magneroseo-small">' . esc_html( $this->module_label( $module ) ) . ': <span class="magneroseo-badge ' . esc_attr( $this->state_class( $reason ) ) . '">' . esc_html( $this->module_state( $reason ) ) . '</span></p>';
			}

			echo '</article>';
		}

		echo '</div>';

		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'When a screen says something is missing', 'magnero-seo' ) . '</h3><ul class="magneroseo-list">';

		foreach ( $this->help_ways() as $way ) {
			if ( $this->can_open( $way['screen'] ) ) {
				echo '<li>' . esc_html( $way['text'] ) . ' <a class="magneroseo-link" href="' . esc_url( $this->screen_url( $way['screen'] ) ) . '">' . esc_html( $this->screen_label( $way['screen'] ) ) . '</a></li>';
			}
		}

		echo '</ul></div>';

		$planned = array_values( array_filter( $this->navigation->planned_ids(), fn ( string $id ): bool => $this->can_open( $id ) ) );

		if ( array() !== $planned ) {
			echo '<div class="magneroseo-card"><h3>' . esc_html__( 'Planned', 'magnero-seo' ) . '</h3><p>' . esc_html__( 'These screens are in the menu so that you can see where they will be. None of them is ready for use, and none of them is connected to anything.', 'magnero-seo' ) . '</p><ul class="magneroseo-list">';

			foreach ( $planned as $id ) {
				echo '<li><a href="' . esc_url( $this->screen_url( $id ) ) . '">' . esc_html( $this->screen_label( $id ) ) . '</a></li>';
			}

			echo '</ul></div>';
		}

		// What can leave the site: fixed sentences that follow the source (the exact requests are in the readme of the plugin); nothing is read or measured here, and nothing says a service works.
		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'What can leave your site', 'magnero-seo' ) . '</h3><p>' . esc_html__( 'Nothing is sent to another server by default. Each optional service is off until an administrator switches it on; the readme of the plugin lists the exact requests.', 'magnero-seo' ) . '</p>';
		echo '<details class="magneroseo-details"><summary>' . esc_html__( 'Optional services and what they send', 'magnero-seo' ) . '</summary><ul class="magneroseo-list">';
		echo '<li>' . esc_html__( 'Google reports: your own Google account (direct) or, only if an administrator selects it, a central service that receives signed requests with your site address, the property and the query; Google secrets then stay on the platform. Disconnecting the direct connection does not revoke the central one, and resetting the saved central pin does not revoke a Google account.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'URL Inspection and the keyword watchlist: a public page address or a phrase you chose, sent to Google (direct) or queued for the central service. PageSpeed: a public address and your own API key, sent to Google PageSpeed Insights.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'AI suggestions: after you preview and consent to the exact request, a bounded part of a page goes to the Anthropic API with your own key. An attachment image is sent only for its alternative text, only if you switched on the separate image option, and only after you consent to that exact image and request.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'Notifications: counts and fixed words, never page addresses or personal data, by email through your site or to your own Slack webhook.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'Visitor measurement and ad tags: only after a visitor consents, their browser loads the Google Analytics 4, Matomo, Microsoft Clarity, Google AdSense or Google Ads script, and that provider may set its own cookies. The plugin sets no cookie of its own.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'IndexNow and the link checker send public addresses to search engines or to the sites your content links to.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'Reading stored results sends nothing. These features have not been run against real accounts yet.', 'magnero-seo' ) . '</li>';
		echo '</ul></details></div>';

		// What a person who asks for help should be able to tell: these are facts of this site and this install, nothing is measured.
		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'About this install', 'magnero-seo' ) . '</h3><dl class="magneroseo-facts">';
		echo '<div><dt>' . esc_html__( 'Magnero SEO', 'magnero-seo' ) . '</dt><dd id="magneroseo-help-version">' . esc_html( defined( 'MAGNERO_SEO_VERSION' ) ? (string) MAGNERO_SEO_VERSION : '—' ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'WordPress', 'magnero-seo' ) . '</dt><dd>' . esc_html( (string) get_bloginfo( 'version' ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'PHP', 'magnero-seo' ) . '</dt><dd>' . esc_html( PHP_VERSION ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Multisite', 'magnero-seo' ) . '</dt><dd>' . esc_html( is_multisite() ? __( 'Yes', 'magnero-seo' ) : __( 'No', 'magnero-seo' ) ) . '</dd></div>';
		echo '</dl></div>';

		$this->screen_close();
	}

	/**
	 * The ways out of the states that screens report, each a sentence and the screen that holds the answer.
	 *
	 * @return array<int, array{text: string, screen: string}>
	 */
	private function help_ways(): array {
		return array(
			array(
				'text'   => __( 'A screen says you are not allowed: who may do what is decided on', 'magnero-seo' ),
				'screen' => 'roles',
			),
			array(
				'text'   => __( 'A screen says an account is not connected: the connections are on', 'magnero-seo' ),
				'screen' => 'connections',
			),
			array(
				'text'   => __( 'A module is off or did not start: every module and its state are on', 'magnero-seo' ),
				'screen' => 'modules',
			),
			array(
				'text'   => __( 'Stored data is reported as newer or damaged: the data check is on', 'magnero-seo' ),
				'screen' => 'tools',
			),
		);
	}

	/**
	 * Prints the save bar at the end of the form: what the form is doing and the button. A blocked document cannot be
	 * saved, so the button is off and the bar says so; the script then never claims that a change could be saved.
	 *
	 * @param bool $blocked Whether saving is disabled.
	 */
	private function render_savebar( bool $blocked ): void {
		echo '<div class="magneroseo-savebar" data-magneroseo-savebar><p class="magneroseo-save-status" id="magneroseo-save-status" role="status">'
			. esc_html( $blocked ? __( 'Saving is disabled until the problem at the top of the page is resolved.', 'magnero-seo' ) : __( 'No unsaved changes.', 'magnero-seo' ) )
			. '</p><div class="magneroseo-save-actions" data-magneroseo-actions>';

		submit_button( __( 'Save changes', 'magnero-seo' ), 'primary', 'magneroseo-save', false, $blocked ? array( 'disabled' => 'disabled' ) : null );

		echo '</div></div>';
	}

	/**
	 * Saving is refused while the stored settings are in a form this version must not rewrite; say so.
	 */
	private function render_blocked(): void {
		$blocked = $this->settings->blocker();

		if ( null === $blocked ) {
			return;
		}

		echo '<div class="notice notice-error"><p>' . esc_html( VersionMessages::message( $blocked ) ) . ' ' . esc_html__( 'Saving these settings is disabled until that is resolved.', 'magnero-seo' ) . '</p></div>';
	}

	/**
	 * Warns when another SEO plugin owns the head output.
	 */
	private function render_conflicts(): void {
		$conflicts = $this->inspector->conflicts();

		if ( array() === $conflicts ) {
			return;
		}

		$labels = array_map( static fn ( array $conflict ): string => $conflict['label'], $conflicts );

		echo '<div class="notice notice-warning"><p>'
			. esc_html(
				sprintf(
				/* translators: %s: names of other SEO plugins */
					__( 'Magnero SEO is not printing any title, canonical, robots or social tags on the site because another SEO plugin is active: %s. Settings and SEO fields can still be edited here.', 'magnero-seo' ),
					implode( ', ', $labels )
				)
			)
			. '</p></div>';
	}

	/**
	 * Prints a select row.
	 *
	 * @param string                $key     Setting key.
	 * @param string                $label   Row label.
	 * @param mixed                 $current Current value.
	 * @param array<string, string> $choices Value to label map.
	 */
	private function select_row( string $key, string $label, mixed $current, array $choices ): void {
		$name = $this->name( $key );

		echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><select id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">';

		foreach ( $choices as $value => $choice_label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $current, (string) $value, false ) . '>' . esc_html( $choice_label ) . '</option>';
		}

		echo '</select></td></tr>';
	}

	/**
	 * Prints a text input row.
	 *
	 * @param string $key    Setting key.
	 * @param string $label  Row label.
	 * @param mixed  $value  Current value.
	 * @param string $type   Input type: text or url.
	 * @param string $help   Plain note under the input, empty for none.
	 * @param bool   $tokens Whether the bar of template tokens is printed under the input (the field holds a template).
	 */
	private function text_row( string $key, string $label, mixed $value, string $type = 'text', string $help = '', bool $tokens = false ): void {
		$name = $this->name( $key );

		echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><input type="' . esc_attr( $type ) . '" class="large-text" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" />';

		if ( $tokens ) {
			Ui::token_bar( $name, $this->template_tokens() );
		}

		echo ( '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>' ) . '</td></tr>';
	}

	/**
	 * Prints the row of a description template as a text area (three lines, as the original design has it) with the bar of template tokens under it. It is the very field the text input was: the same
	 * name, id and stored value, read by the same bar of tokens and the same preview (they find it by its id), and judged by the same settings schema. Only the box is taller.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Row label.
	 * @param mixed  $value Current value.
	 */
	private function template_area_row( string $key, string $label, mixed $value ): void {
		$name = $this->name( $key );

		echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><textarea class="large-text" rows="3" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">' . esc_textarea( (string) $value ) . '</textarea>';
		Ui::token_bar( $name, $this->template_tokens() );
		echo '</td></tr>';
	}

	/**
	 * Prints the row of a field that holds an image: the field itself (a Media Library ID or an address, the one writer of the setting, always on the page)
	 * with the picture that it stands for and the buttons that open the media library (the script shows them, and only where the library is loaded). An ID
	 * that is not an image of this site's Media Library is said, not hidden.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Row label.
	 * @param string $value Current value: an attachment ID or an address; empty for none.
	 * @param string $kind  id or url: what the field holds.
	 * @param string $help  Plain note under the field.
	 */
	private function media_row( string $key, string $label, string $value, string $kind, string $help ): void {
		$name = $this->name( $key );

		echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td>';
		Ui::media_picker( $name, $name, $value, $kind );
		echo '<p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * Prints a whole number input row, with the range it takes under the input. The browser limits are a convenience; what
	 * is saved is decided by the server, which refuses a value outside the range and keeps the stored settings.
	 *
	 * @param string $key      Setting key.
	 * @param string $label    Row label.
	 * @param mixed  $value    Current value.
	 * @param int    $min      Smallest value.
	 * @param int    $max      Largest value.
	 * @param int    $fallback Value used when the field is left empty.
	 * @param string $help     Plain note under the input.
	 */
	private function number_row( string $key, string $label, mixed $value, int $min, int $max, int $fallback, string $help ): void {
		$name = $this->name( $key );

		echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><input type="number" class="small-text" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" min="' . esc_attr( (string) $min ) . '" max="' . esc_attr( (string) $max ) . '" step="1" />'
			. '<p class="description">' . esc_html( $help ) . ' '
			. esc_html(
				sprintf(
					/* translators: 1: smallest value, 2: largest value, 3: value used when the field is empty */
					__( 'A whole number from %1$d to %2$d; empty uses %3$d.', 'magnero-seo' ),
					$min,
					$max,
					$fallback
				)
			)
			. '</p></td></tr>';
	}

	/**
	 * Prints a text area row. The text is posted as it stands, and what is saved is decided by the server, which refuses what it
	 * cannot read exactly (the browser is given no length limit, so that a long paste is never cut short silently).
	 *
	 * @param string $key   Setting key.
	 * @param string $label Row label.
	 * @param string $value Current text.
	 * @param int    $rows  Visible lines.
	 * @param string $help  Plain note under the text area.
	 */
	private function textarea_row( string $key, string $label, string $value, int $rows, string $help ): void {
		$name = $this->name( $key );

		echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><textarea class="large-text code" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" rows="' . esc_attr( (string) $rows ) . '" spellcheck="false" autocomplete="off" autocapitalize="none">' . esc_textarea( $value ) . '</textarea>'
			. '<p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * Prints the address of the sitemap index, only while this site really serves it: the sitemap switch is on, the site is
	 * visible to search engines and no other SEO plugin owns the output (the conditions of the sitemap output itself).
	 * Nothing is queried for it; the address comes from the home URL.
	 *
	 * @param Settings $settings Current settings.
	 */
	private function address_row( Settings $settings ): void {
		global $wp_rewrite;

		$url = '';

		if ( $settings->sitemap_enabled() && (bool) get_option( 'blog_public' ) && $this->inspector->owns_frontend() ) {
			try {
				$url = Route::index()->url( home_url( '/' ), $wp_rewrite instanceof WP_Rewrite && $wp_rewrite->using_permalinks() );
			} catch ( InvalidArgumentException ) {
				$url = '';
			}
		}

		echo '<tr><th scope="row">' . esc_html__( 'Sitemap address', 'magnero-seo' ) . '</th><td>';

		if ( '' === $url ) {
			echo '<p class="description">' . esc_html__( 'The address is shown here while the sitemap is on, the site is visible to search engines and no other SEO plugin is in charge.', 'magnero-seo' ) . '</p>';
		} else {
			echo '<a id="magneroseo-sitemap-url" href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a> <button type="button" class="button button-small" data-magneroseo-copy="magneroseo-sitemap-url" hidden>' . esc_html__( 'Copy the address', 'magnero-seo' ) . '</button>';
		}

		echo '</td></tr>';
	}

	/**
	 * Prints what the sitemap is doing on this site, in words and without any request to the network (Diagnosis): who serves the
	 * sitemap (and what happens to the sitemap of WordPress), what robots.txt does about it, and where the lists of its files are
	 * kept. Nothing is posted and nothing is changed; the facts are the settings, two options and the folders next to WordPress.
	 *
	 * @param Settings $settings Current settings.
	 */
	private function status_row( Settings $settings ): void {
		// WordPress answers with its raw flag, which is null (not false) until the object cache is set up (seen on 7.1.3); Diagnosis
		// asks for a bool, and "not set up yet" is "no persistent object cache".
		$codes = Diagnosis::of(
			$settings->sitemap_enabled(),
			(bool) get_option( 'blog_public' ),
			$this->inspector->owns_frontend(),
			$settings->sitemap_robots_line(),
			RobotsFile::exists(),
			(bool) wp_using_ext_object_cache()
		);
		$lines = array( $this->sitemap_status_text( $codes['serving'] ) );

		foreach ( array( $codes['robots'], $codes['cache'] ) as $code ) {
			if ( null !== $code ) {
				$lines[] = $this->sitemap_status_text( $code );
			}
		}

		echo '<tr><th scope="row">' . esc_html__( 'Status', 'magnero-seo' ) . '</th><td>';

		foreach ( $lines as $line ) {
			echo '<p class="description">' . esc_html( $line ) . '</p>';
		}

		echo '</td></tr>';
	}

	/**
	 * The words for one code of Diagnosis. An unknown code gives an empty text.
	 *
	 * @param string $code A code of Diagnosis.
	 */
	private function sitemap_status_text( string $code ): string {
		return match ( $code ) {
			Diagnosis::SERVING => __( 'Magnero SEO is serving the sitemap of this site. The sitemap of WordPress is switched off while it does, so the site has one sitemap and no second set of addresses.', 'magnero-seo' ),
			Diagnosis::MODULE_OFF => __( 'The Sitemap module is off. Magnero SEO serves no sitemap and leaves the sitemap of WordPress exactly as it is.', 'magnero-seo' ),
			Diagnosis::SITE_HIDDEN => __( 'This site asks search engines to stay away (Settings, Reading), so neither Magnero SEO nor WordPress serves a sitemap.', 'magnero-seo' ),
			Diagnosis::OTHER_PLUGIN => __( 'Another SEO plugin is in charge of this site, so Magnero SEO serves no sitemap and changes nothing about the sitemap of WordPress or of that plugin.', 'magnero-seo' ),
			Diagnosis::ROBOTS_ADDED => __( 'robots.txt: the sitemap address is added to the robots.txt that WordPress generates. Open /robots.txt in a browser to see the text that visitors really get.', 'magnero-seo' ),
			Diagnosis::ROBOTS_OPTED_OUT => __( 'robots.txt: the sitemap address is not added there because the robots.txt setting below is off.', 'magnero-seo' ),
			Diagnosis::ROBOTS_FILE => __( 'robots.txt: a robots.txt file exists next to WordPress. The web server serves it as it is, so the sitemap address is not added to it; add the line yourself. This check looks only in the folder of WordPress and the one above it.', 'magnero-seo' ),
			Diagnosis::CACHE_SHARED => __( 'File lists: the lists of the sitemap files are kept in the persistent object cache of this site and worked out again when content, terms, users or settings change.', 'magnero-seo' ),
			Diagnosis::CACHE_REQUEST => __( 'File lists: this site has no persistent object cache, so every sitemap request reads the content again. A persistent object cache (for example Redis) lets the lists be kept between requests.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * Prints a checkbox row; a hidden zero is posted when the box is unchecked.
	 *
	 * @param string $key     Setting key.
	 * @param string $label   Row label.
	 * @param bool   $checked Whether the box is checked.
	 * @param string $text    Text beside the checkbox.
	 * @param string $note    Plain note under the checkbox, empty for none.
	 * @param string $module  Module id when the note says what the module is doing: that sentence is then marked, so that the script
	 *                        can replace it when a switch of the overview changes the module. Empty for any other note.
	 * @param string $more    A further sentence of the same note, which the script leaves alone.
	 */
	private function checkbox_row( string $key, string $label, bool $checked, string $text, string $note = '', string $module = '', string $more = '' ): void {
		$name = $this->name( $key );

		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><input type="hidden" name="' . esc_attr( $name ) . '" value="0" />'
			. '<label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . ' /> ' . esc_html( $text ) . '</label>'
			. ( '' === $note ? '' : '<p class="description">' . ( '' === $module ? esc_html( $note ) : '<span data-magneroseo-runtime="' . esc_attr( $module ) . '">' . esc_html( $note ) . '</span>' ) . ( '' === $more ? '' : ' ' . esc_html( $more ) ) . '</p>' )
			. '</td></tr>';
	}

	/**
	 * What the module is doing in this request, in words for the administrator who may read this page.
	 *
	 * @param string $id Module id: metadata, redirects, schema, sitemap or social.
	 */
	private function module_status( string $id ): string {
		return match ( $this->modules->status()[ $id ]['reason'] ?? '' ) {
			Registry::REGISTERED => __( 'Active on the site.', 'magnero-seo' ),
			Registry::DISABLED => __( 'Switched off.', 'magnero-seo' ),
			Registry::REGISTRATION_FAILED => __( 'Could not start; the rest of Magnero SEO keeps working.', 'magnero-seo' ),
			default => __( 'Not running.', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the sitemap table of the post types or of the taxonomies: the sitemap choice of each one (the one control of that setting) and, when asked, what it holds
	 * and whether the sitemap can list it. The templates and the search visibility of the same entries are on the Titles screen, in the panel of each type, and
	 * every control is printed once, because a control that is posted twice would override the other.
	 *
	 * @param string                              $group   Settings group: post_types or taxonomies.
	 * @param string                              $heading Section heading.
	 * @param string[]                            $slugs   Supported slugs.
	 * @param string[]                            $columns Columns to print: sitemap and inventory.
	 * @param array<string, array<string, mixed>> $entries Stored entries keyed by slug.
	 * @param array<string, array<string, mixed>> $facts   What each type holds, by group and slug ("post_types:post"): the number and a sentence; empty when it was not read.
	 * @param bool                                $visible Whether the heading is printed; the table has it as its name for assistive technology either way (a section that is named by it prints no second heading).
	 */
	private function render_type_table( string $group, string $heading, array $slugs, array $columns, array $entries, array $facts = array(), bool $visible = true ): void {
		if ( array() === $slugs ) {
			return;
		}

		echo '<div class="magneroseo-card">' . ( $visible ? '<h4>' . esc_html( $heading ) . '</h4>' : '' );
		Ui::table_open( $heading );
		echo '<thead><tr><th>' . esc_html__( 'Type', 'magnero-seo' ) . '</th>';

		if ( in_array( 'sitemap', $columns, true ) ) {
			echo '<th>' . esc_html__( 'Sitemap', 'magnero-seo' ) . '</th>';
		}

		if ( in_array( 'inventory', $columns, true ) ) {
			echo '<th>' . esc_html__( 'Published', 'magnero-seo' ) . '</th><th>' . esc_html__( 'In the sitemap', 'magnero-seo' ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $slugs as $slug ) {
			$entry = $entries[ $slug ] ?? array();
			$fact  = $facts[ $group . ':' . $slug ] ?? null;

			echo '<tr><td><strong>' . esc_html( $this->type_label( $group, $slug ) ) . '</strong> <code>' . esc_html( $slug ) . '</code></td>';

			if ( in_array( 'sitemap', $columns, true ) ) {
				$this->sitemap_choice_cell( $entry['sitemap'] ?? null, $group, $slug );
			}

			if ( in_array( 'inventory', $columns, true ) ) {
				echo '<td>' . ( null === $fact || '' === $fact['count'] ? '<span class="magneroseo-muted">' . esc_html__( 'Not read', 'magnero-seo' ) . '</span>' : esc_html( $fact['count'] ) ) . '</td>';
				echo '<td>' . ( null === $fact ? '<span class="magneroseo-muted">' . esc_html__( 'Not read', 'magnero-seo' ) . '</span>' : esc_html( $fact['note'] ) ) . '</td>';
			}

			echo '</tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '</div>';
	}

	/**
	 * Prints the cell with the sitemap choice of a post type or taxonomy: Default (nothing chosen, posted as an empty
	 * value that the sanitiser reads as unset), Include (1) or Exclude (0).
	 *
	 * @param mixed  $choice Stored choice: true, false or null (unset).
	 * @param string $group  Settings group: post_types or taxonomies.
	 * @param string $slug   Post type or taxonomy slug.
	 */
	private function sitemap_choice_cell( mixed $choice, string $group, string $slug ): void {
		$name = $this->name( $group, $slug, 'sitemap' );
		$id   = 'magneroseo-' . $group . '-' . $slug . '-sitemap';

		// Strict comparisons, as for noindex: unset (null) and an explicit false are different choices.
		echo '<td><label class="screen-reader-text" for="' . esc_attr( $id ) . '">'
			. esc_html(
				sprintf(
					/* translators: %s: post type or taxonomy slug */
					__( 'Sitemap choice for %s', 'magnero-seo' ),
					$slug
				)
			) . '</label>'
			. '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">'
			. '<option value=""' . ( is_bool( $choice ) ? '' : ' selected="selected"' ) . '>' . esc_html__( 'Default', 'magnero-seo' ) . '</option>'
			. '<option value="1"' . ( true === $choice ? ' selected="selected"' : '' ) . '>' . esc_html__( 'Include', 'magnero-seo' ) . '</option>'
			. '<option value="0"' . ( false === $choice ? ' selected="selected"' : '' ) . '>' . esc_html__( 'Exclude', 'magnero-seo' ) . '</option>'
			. '</select></td>';
	}

	/**
	 * Posts back, as hidden fields, everything stored for a post type or taxonomy that has no row in the table (it is not
	 * registered or not supported at the moment), so that saving the form does not drop it. Only what is stored is posted:
	 * the known templates, the noindex choice and the sitemap choice, and not a field for an entry that has none. Nothing
	 * here can be edited, and nothing is added that was not stored.
	 *
	 * @param string                  $group   Settings group: post_types or taxonomies.
	 * @param string[]                $slugs   Supported slugs, which have a row.
	 * @param array<array-key, mixed> $entries Stored entries keyed by slug.
	 */
	private function render_kept_entries( string $group, array $slugs, array $entries ): void {
		foreach ( $entries as $key => $entry ) {
			// A slug of digits only is an integer array key.
			$slug = (string) $key;

			if ( in_array( $slug, $slugs, true ) || ! is_array( $entry ) ) {
				continue;
			}

			foreach ( array( 'title_template', 'description_template' ) as $field ) {
				$text = $entry[ $field ] ?? null;

				if ( is_string( $text ) && '' !== $text ) {
					$this->hidden( $text, $group, $slug, $field );
				}
			}

			foreach ( array( 'noindex', 'sitemap' ) as $field ) {
				$this->hidden_flag( $entry[ $field ] ?? null, $group, $slug, $field );
			}
		}
	}

	/**
	 * Prints a hidden input.
	 *
	 * @param string $value   Value to post.
	 * @param string ...$path Setting path below the option name.
	 */
	private function hidden( string $value, string ...$path ): void {
		echo '<input type="hidden" name="' . esc_attr( $this->name( ...$path ) ) . '" value="' . esc_attr( $value ) . '" />';
	}

	/**
	 * Prints a hidden input for a stored flag: 1 for true and 0 for false. An unset flag (null) prints nothing, which the
	 * sanitiser reads as unset as well.
	 *
	 * @param mixed  $flag    Stored flag.
	 * @param string ...$path Setting path below the option name.
	 */
	private function hidden_flag( mixed $flag, string ...$path ): void {
		if ( is_bool( $flag ) ) {
			$this->hidden( $flag ? '1' : '0', ...$path );
		}
	}

	/**
	 * The input name of a setting path, for example magneroseo_settings[title_template].
	 *
	 * @param string ...$path Path segments below the option name.
	 */
	private function name( string ...$path ): string {
		return SettingsRepository::OPTION . '[' . implode( '][', $path ) . ']';
	}
}
