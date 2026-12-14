<?php
/**
 * Wires the plugin together once.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO;

use MagneroSEO\Domain\AI\Applier;
use MagneroSEO\Infrastructure\WordPress\AI\BatchApprovals;

use ArrayObject;
use Closure;
use Generator;
use LogicException;
use MagneroSEO\Admin\AdminAssets;
use MagneroSEO\Admin\AdminNavigation;
use MagneroSEO\Admin\AdsensePanel;
use MagneroSEO\Admin\AnalyticsPanel;
use MagneroSEO\Admin\BrokerConnectionPanel;
use MagneroSEO\Admin\BrokerLinkPanel;
use MagneroSEO\Admin\BrokerSitePanel;
use MagneroSEO\Admin\CommercePanel;
use MagneroSEO\Admin\ConnectionsPanel;
use MagneroSEO\Admin\DataPanel;
use MagneroSEO\Admin\IndexNowPanel;
use MagneroSEO\Admin\LocalPanel;
use MagneroSEO\Admin\ManualSetupCard;
use MagneroSEO\Admin\McpPanel;
use MagneroSEO\Admin\Metabox;
use MagneroSEO\Admin\ModuleControl;
use MagneroSEO\Admin\NotFoundPanel;
use MagneroSEO\Admin\PlatformConnectionPanel;
use MagneroSEO\Admin\PostListEditor;
use MagneroSEO\Admin\PostListIntegration;
use MagneroSEO\Admin\RedirectCsvPanel;
use MagneroSEO\Admin\RedirectPanel;
use MagneroSEO\Admin\RolesPanel;
use MagneroSEO\Admin\SchemaEditor;
use MagneroSEO\Admin\SchemaPanel;
use MagneroSEO\Admin\SettingsPage;
use MagneroSEO\Admin\SitemapGooglePanel;
use MagneroSEO\Admin\Setup\CodesSection;
use MagneroSEO\Admin\Setup\GoogleStep;
use MagneroSEO\Admin\SetupPanel;
use MagneroSEO\Admin\TechnicalPanel;
use MagneroSEO\Admin\TrackingPanel;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Migration\Checkpoint;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Redirects\MatchResult;
use MagneroSEO\Domain\Schema\Advanced\TemplateDocument;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Sitemap\Route;
use MagneroSEO\Infrastructure\Queue\StorageNames;
use MagneroSEO\Infrastructure\Queue\SystemClock;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Administration;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Analysis\AnalysisFactory;
use MagneroSEO\Infrastructure\WordPress\Analysis\AuditService;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates as AnalysisGates;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\LinkEditNames;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\PolicyNames;
use MagneroSEO\Infrastructure\WordPress\CLI\Registrar as CliRegistrar;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommerceDigestRead;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommerceManagement;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommercePolicyRead;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommercePrefsStore;
use MagneroSEO\Infrastructure\WordPress\Commerce\Dependencies;
use MagneroSEO\Infrastructure\WordPress\Commerce\EddDownloads;
use MagneroSEO\Infrastructure\WordPress\Commerce\Functions;
use MagneroSEO\Infrastructure\WordPress\Commerce\InventoryReader;
use MagneroSEO\Infrastructure\WordPress\Commerce\PageIds;
use MagneroSEO\Infrastructure\WordPress\Commerce\PageRobots;
use MagneroSEO\Infrastructure\WordPress\Commerce\ProductSchemaOutput;
use MagneroSEO\Infrastructure\WordPress\Commerce\ShopPageDefaults;
use MagneroSEO\Infrastructure\WordPress\Commerce\WooCompatibility;
use MagneroSEO\Infrastructure\WordPress\Commerce\WooProducts;
use MagneroSEO\Infrastructure\WordPress\Compatibility\AmpBridge;
use MagneroSEO\Infrastructure\WordPress\Compatibility\WebStories\Bridge as WebStoriesBridge;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\SiteCodeOwner;
use MagneroSEO\Infrastructure\WordPress\Connections\Services as ConnectionServices;
use MagneroSEO\Infrastructure\WordPress\ContextFactory;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Provider as AcfProvider;
use MagneroSEO\Infrastructure\WordPress\Crawler\Management as CrawlerManagement;
use MagneroSEO\Infrastructure\WordPress\CronHooks;
use MagneroSEO\Infrastructure\WordPress\Diagnostics\Management as DiagnosticsManagement;
use MagneroSEO\Infrastructure\WordPress\Editor\EditorComposition;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;
use MagneroSEO\Infrastructure\WordPress\IndexNow\Services as IndexNowServices;
use MagneroSEO\Infrastructure\WordPress\Integration\BootRegistration;
use MagneroSEO\Infrastructure\WordPress\Integration\CommerceRobotsHooks;
use MagneroSEO\Infrastructure\WordPress\Integration\CommerceRobotsRoute;
use MagneroSEO\Infrastructure\WordPress\Integration\CommerceSchemaHooks;
use MagneroSEO\Infrastructure\WordPress\Integration\CommerceSchemaRoute;
use MagneroSEO\Infrastructure\WordPress\Integration\ConnectionsComposition;
use MagneroSEO\Infrastructure\WordPress\Integration\CrawlerComposition;
use MagneroSEO\Infrastructure\WordPress\Integration\DiagnosticsComposition;
use MagneroSEO\Infrastructure\WordPress\Integration\FamilyComposition;
use MagneroSEO\Infrastructure\WordPress\Integration\HeadHooks;
use MagneroSEO\Infrastructure\WordPress\Integration\HeadRoute;
use MagneroSEO\Infrastructure\WordPress\Integration\IndexStatusComposition;
use MagneroSEO\Infrastructure\WordPress\Integration\MultilingualComposition;
use MagneroSEO\Infrastructure\WordPress\Integration\PortabilityComposition;
use MagneroSEO\Infrastructure\WordPress\Integration\RankTrackerComposition;
use MagneroSEO\Infrastructure\WordPress\Integration\SchemaHooks;
use MagneroSEO\Infrastructure\WordPress\Integration\SchemaRoute;
use MagneroSEO\Infrastructure\WordPress\Integration\SiteGraphs;
use MagneroSEO\Infrastructure\WordPress\Integration\SitemapHooks;
use MagneroSEO\Infrastructure\WordPress\Integration\SitemapRoute;
use MagneroSEO\Infrastructure\WordPress\Integration\SpecialSitemapsComposition;
use MagneroSEO\Infrastructure\WordPress\Integration\SpecialSitemapsHooks;
use MagneroSEO\Infrastructure\WordPress\Integration\SpecialSitemapsRoute;
use MagneroSEO\Infrastructure\WordPress\Integration\TechnicalComposition;
use MagneroSEO\Infrastructure\WordPress\Local\LocalBlocks;
use MagneroSEO\Infrastructure\WordPress\Local\LocalHeadOutput;
use MagneroSEO\Infrastructure\WordPress\Local\LocalPrefsStore;
use MagneroSEO\Infrastructure\WordPress\Local\LocalShortcodes;
use MagneroSEO\Infrastructure\WordPress\Local\LocationManagement;
use MagneroSEO\Infrastructure\WordPress\Local\LocationRepository;
use MagneroSEO\Infrastructure\WordPress\MCP\Abilities as McpAbilities;
use MagneroSEO\Infrastructure\WordPress\MCP\AuditStore as McpAuditStore;
use MagneroSEO\Infrastructure\WordPress\MCP\ModuleOff as McpModuleOff;
use MagneroSEO\Infrastructure\WordPress\MCP\PrefsStore as McpPrefsStore;
use MagneroSEO\Infrastructure\WordPress\MCP\Services as McpServices;
use MagneroSEO\Infrastructure\WordPress\MediaCatalog;
use MagneroSEO\Infrastructure\WordPress\MetaRegistration;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\MigrationService;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use MagneroSEO\Infrastructure\WordPress\Multilingual\OperationFrame;
use MagneroSEO\Infrastructure\WordPress\NotFound\Cleanup as NotFoundCleanup;
use MagneroSEO\Infrastructure\WordPress\NotFound\HttpRecorder as NotFoundRecorder;
use MagneroSEO\Infrastructure\WordPress\NotFound\Management as NotFoundManagement;
use MagneroSEO\Infrastructure\WordPress\NotFound\Schedule as NotFoundSchedule;
use MagneroSEO\Infrastructure\WordPress\NotFound\SettingsStore as NotFoundSettings;
use MagneroSEO\Infrastructure\WordPress\NotFound\Store as NotFoundStore;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\OptionState;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformService;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformServices;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Portability\Services as PortabilityServices;
use MagneroSEO\Infrastructure\WordPress\Presentation\Management as PresentationManagement;
use MagneroSEO\Infrastructure\WordPress\Presentation\PresentationComposition;
use MagneroSEO\Infrastructure\WordPress\Redirects\AutoChanges;
use MagneroSEO\Infrastructure\WordPress\Redirects\HttpOutput as RedirectsHttpOutput;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management as RedirectsManagement;
use MagneroSEO\Infrastructure\WordPress\Redirects\Repository as RedirectsRepository;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaInstaller;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaResult;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaVersionStore;
use MagneroSEO\Infrastructure\WordPress\RestController;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\AdvancedGraph;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\CompositionState;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\EntryShortcode;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Management as SchemaManagement;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PageFactsReader;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PostCandidates;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PostDocuments;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Propagation;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PropagationEvents;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PropagationHandler;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PropagationQueue;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PropagationStore;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Propagator;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Rights as SchemaRights;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\TemplateEffects;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\TemplateStore;
use MagneroSEO\Infrastructure\WordPress\Schema\PageOptions;
use MagneroSEO\Infrastructure\WordPress\SchemaHeadOutput;
use MagneroSEO\Infrastructure\WordPress\Setup\Guide;
use MagneroSEO\Infrastructure\WordPress\Setup\ProgressStore;
use MagneroSEO\Infrastructure\WordPress\Setup\RepositoryPort;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\HtmlOutput;
use MagneroSEO\Infrastructure\WordPress\Sitemap\HttpOutput;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ModificationStateRead;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ModificationStore;
use MagneroSEO\Infrastructure\WordPress\PageCache\Purger;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ModificationTracker;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ObjectCachePlans;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ArchiveSource;
use MagneroSEO\Infrastructure\WordPress\Sitemap\PostSource;
use MagneroSEO\Infrastructure\WordPress\Sitemap\StoredPostRead;
use MagneroSEO\Infrastructure\WordPress\Sitemap\StylesheetAddress;
use MagneroSEO\Infrastructure\WordPress\Sitemap\TermSource;
use MagneroSEO\Infrastructure\WordPress\Sitemap\UserSource;
use MagneroSEO\Infrastructure\WordPress\SocialImageDiagnostics;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Management as SpecialManagement;
use MagneroSEO\Infrastructure\WordPress\Technical\Management as TechnicalManagement;
use MagneroSEO\Infrastructure\WordPress\Updates\PluginUpdater;
use MagneroSEO\Modules\CommerceModule;
use MagneroSEO\Modules\IndexNowModule;
use MagneroSEO\Modules\LocalModule;
use MagneroSEO\Modules\McpModule;
use MagneroSEO\Modules\NotFoundModule;
use MagneroSEO\Modules\RedirectModule;
use MagneroSEO\Modules\Registry;
use MagneroSEO\Modules\RoutedHeadModule;
use MagneroSEO\Modules\RoutedSchemaModule;
use MagneroSEO\Modules\RoutedSitemapModule;
use MagneroSEO\Modules\RoutedSpecialSitemapsModule;
use Throwable;

/**
 * Wires the plugin together once. Services are built here with explicit dependencies; each one only
 * registers WordPress hooks, and the services themselves read no stored state when they are constructed. What the composition reads is the stored settings document (once) and the stored switch
 * of each module that has one of its own (the local and shop preferences, the MCP, IndexNow, 404 monitor, link checker, diagnostics, public SEO output, special sitemaps, technical and family
 * rows): the module registry is built from those switches and booted once by the registration, so a changed choice takes effect on the next WordPress request.
 *
 * Building and registering are separate steps. compose() builds one independent graph of objects (the same objects, in the same order, that boot() always built) and a dormant registration
 * (BootRegistration) that holds everything boot() used to register; it registers nothing, publishes nothing and never touches the booted instance, so two graphs can exist side by side
 * without a second set of hooks. boot() stays the startup facade: it takes the graph of the current site from current() (the provider SiteGraphs, which composes it), publishes the instance and then runs the registration of that one graph once. What compose() reads is the
 * stored preferences and the explicit module switches (each read is followed by a check that WordPress is still on the site the gate was made for); it is not free of reads. The connections facade
 * and the Google tools belong to the graph (ConnectionsComposition), so two graphs share neither. Routing every callback to the graph of its own site is still to be done, except for three families: the title, robots, metadata and social
 * callbacks are ONE shared set (HeadHooks, installed by the first registration before the modules boot) that asks current() for the graph of the site WordPress is on each time it runs, through that graph's head_route(); the
 * "metadata" and "social" modules of every graph are RoutedHeadModule entries that only stand for those shared callbacks, and a graph that was never booted activates just those two modules when its first head callback needs
 * them. The schema family is routed the same way, by a second shared set: the JSON-LD script of wp_head (priority 3) and the advanced entry shortcode are ONE SchemaHooks (installed beside HeadHooks), which reserves the shortcode even
 * while the first site's schema module is off (inert: the module off gives empty output) and asks current() for the graph of the site WordPress is on through that graph's schema_route(); the "schema" module of every graph is a
 * RoutedSchemaModule entry that only stands for those callbacks, and each graph owns ONE CompositionState that its advanced runtime, schema output, local output and shop output share (the static Composition is not used by this composition).
 * The standard sitemap family is the third: the XML request (template_redirect), the core sitemap switch, the robots.txt line, the nine meta hooks that move the kept lists and the HTML shortcode are ONE SitemapHooks (installed beside the
 * other two), which reserves all twelve bindings even while the first site's sitemap module is off (inert) and asks current() for the graph of the site WordPress is on through that graph's sitemap_route(); the "sitemap" module of every
 * graph is a RoutedSitemapModule entry that only stands for those callbacks, and each graph's plan keeper is pinned to a freshly captured origin of that graph. A foreign handler of the HTML shortcode tag is preserved and does not disable
 * the other bindings. The news, video and podcast outputs are the fourth: the request (template_redirect, priority 0) and the robots.txt lines of the special indexes are ONE SpecialSitemapsHooks (installed beside SitemapHooks),
 * which reserves both bindings even while the first site's special sitemaps module is off (inert) and asks current() for the graph of the site WordPress is on through that graph's special_sitemaps_route(); the
 * "special-sitemaps" module of every graph is a RoutedSpecialSitemapsModule entry that only stands for those callbacks (it keeps the stored switch of the family), the generic sitemap index and the diagnostics ask the very same
 * hooks for the locations of the special files through ONE deferred closure, and the standalone Output::register() and SpecialDiscovery::register() are not used by this composition. The admin and MCP transports of the family are
 * not routed, and nothing here proves the native behaviour of the routed outputs. The shop's own pages are routed by two more shared sets, both reserved even while the first site's commerce switch is off (inert): the
 * wp_robots callback at priority 101 is ONE CommerceRobotsHooks (through that graph's commerce_robots_route()), and the Product script of wp_head (priority 4) with the three replacement filters of WooCommerce (product and
 * review) and Easy Digital Downloads (priority PHP_INT_MAX, two accepted arguments) are ONE CommerceSchemaHooks (through that graph's commerce_schema_route(), over the ProductSchemaOutput that shares the graph's CompositionState); the
 * commerce module of every graph is made not to register those standalone outputs. The change hooks of the commerce module (the action "magneroseo_commerce_changed") stay registered by the first graph only. The other
 * events that call the plan keeper (the modification tracker and the multilingual listeners), the local callbacks themselves (their own scripts and shortcodes), the AMP and Web Stories bridges, the maps, redirects and every other
 * family are not routed: boot() on a second site of a network still returns the first graph.
 * The base services (settings, access, data protection, migration,
 * diagnostics, the REST routes and the admin screens) are registered whatever the modules are doing. The data
 * migration is a service that nothing starts by itself: the admin form and the REST route call it on request. The
 * media library catalog of the social images is built only while the social module is on; without it nothing looks at
 * an image. The schema module has a catalog of its own for the image of an article, built only while the schema module is on,
 * and a reader of the per page schema choices and breadcrumb ancestors that is only an object until the schema module prints a page. The sitemap module gets a source factory (post types, then taxonomies, then the authors) that is called only when a valid
 * sitemap address is served: at boot no source is made and no query is sent.
 *
 * The lastmod of the sitemap entries of posts is kept by a base service, the ModificationTracker, which is registered here whatever the
 * sitemap switch says, so that a switch that is turned on later does not publish a stale date. It only hooks the writes that change a published
 * post (the save of a post, with the post before and after; the SEO document, announced by MetaRepository after a write that succeeded and
 * changed it; the featured image) and writes one small derived post meta row for a published post that had a meaningful change. It reads
 * nothing on the front end, schedules nothing, scans no posts and outputs nothing: the sitemap stays off while its switch is off. The post
 * sources of the XML output read those rows in the same bounded meta scope as the SEO document (ModificationStore); a row that is missing,
 * damaged or in the future means the modification time that WordPress keeps. Every record written makes the keeper of the sitemap windows
 * forget what it kept. The tracker is also given a reader of the nodes the schema templates make a page print and a reader of the facts a shop product page states
 * (both are part of the fingerprint of a post), and listens to the shop's change action. What no event of a post announces reaches the dates through the propagation of
 * schema changes (Propagator): the storage of the template library announces each commit it stored (the library before and after), a term about to be deleted and a
 * switch of the schema module are announced by their events, and one bounded job of the shared queue (the same job document, lock and cron event as the other background
 * work) walks the posts a change can reach and tells the tracker, with the time of the change as the date and a proof that the page really changed; a post whose output is the
 * same gets no date. Nothing of it is read, hooked or scheduled until an event announces a task.
 *
 * The redirect module gets an output over the repository of the rules, and nothing of it is read or hooked while its switch is off:
 * the registry has no default that keeps a module off, so the boot always hands it the stored switch under the id "redirects" (off
 * unless the stored value is exactly true), and a module that is not registered has no callback at all, so no clock, no setting and no
 * table is touched on a request. The repository is only an object here: its factory reads nothing, creates and changes no table, and
 * the rules are read (never written, apart from the hit counter of an answered request) only when the module is on and a plain page
 * view is judged, after the schema marker was found current. The output reads the switch and the list of external hosts again, from
 * the stored settings, each time it needs them, so the module only ever acts on what is stored. Switching the module on creates no
 * rule and starts no watching of addresses.
 *
 * The 404 monitor module has settings of its own (the option "magneroseo_notfound_settings", a small versioned document apart from the site settings:
 * the switch is off by default and the registry gets it under the id "notfound"). Its settings store is a base service (registered whatever the
 * switch says, so that every way the switch can change schedules or clears the cleanup event); the recorder, the cleanup callback and the repair
 * of the schedule are hooked by the module only while it is on, and the plugin deactivation clears every scheduled event of the product (deactivate()). The management
 * services of the redirect rules and of the 404 log (the same capability, manage_options, for every transport) are built for the admin screens only.
 *
 * The Local SEO module keeps its two JSON documents (the locations and the preferences, whose switch is off by default) in options of their own;
 * boot reads only the switch, through the preferences store, and the registry gets it under the id "local".
 *
 * Who may do what is decided by one gate (Gate, over the role policy and the WordPress capabilities; PolicyStore is only an object here, the policy is a
 * non-autoloaded option that is read when somebody who is not an administrator asks, never on the front end). Every transport takes its permission from it: the
 * management services of the redirect rules, the 404 log, the locations and the shop settings each get the closure of their permission, and the panel that
 * prints their screen gets the same closure, so a form and its service cannot disagree. Access (the REST permissions) gets the gate too. No WordPress role or
 * capability is created or changed here. The setup guide and the Roles & access screen are admin-post forms of their own; their progress and policy are
 * options that nothing reads on the front end.
 *
 * The shop (Commerce) module has preferences of its own (the option "magneroseo_commerce_prefs", off by default; the registry gets the switch under the id
 * "commerce"). Its objects are only built here: no shop function is called and no option is read except the one switch, and the outputs re-check it.
 * Its one shared piece is ShopPageDefaults (the cart, checkout and account pages that are noindex by default): the same object is given to the context
 * factory of the head output, to every post source of the XML and the HTML sitemap and to the keeper of the sitemap windows (as part of its signature),
 * so the head, the sitemaps and their kept lists agree and a changed preference or shop page never serves a stale list. It is only an object here. It is given the closure
 * of this graph's own gate (bound and on its site, asked on every call): its two answers then read the shop pages guarded (PageIds::ids_routed(), never the kept IDs), and an answer that cannot be
 * proved (another site, a failed read, a re-entry) is one fixed RuntimeException, never "no noindex" or an empty signature; a module that is off still answers false and empty. The consumers keep their own handling of it.
 *
 * The MCP server (a module of its own, switch off by default, read-only until the second switch is on) gets the same services the admin screens use, as
 * closures that are called only by a tool that already passed its permission checks: the analysis through its door (AnalysisFactory::actions(), never the
 * internal services), the connections, and the management services of the redirect rules, the 404 log, the locations and the shop, each behind a handle
 * (Lazy) that builds it on first use and shares it with its admin screen. The same handles are public (connections(), redirects(), notfound(), local(),
 * commerce()) for any other transport; asking is never permission, because every operation of a service asks its own closure.
 *
 * The HTML sitemap (the shortcode "magneroseo_sitemap") is reserved by the shared SitemapHooks, not by the module, and it is the one exception to "while the sitemap module is off nothing of it is hooked": its tag is reserved
 * at registration whatever the switch says (unless another plugin already owns that tag, which is left alone), so that a page that holds the literal shortcode text never shows it to a visitor while the sitemap is off. That
 * registration is inert: it is a plain entry of the shortcode table, and the callback answers an empty text before it reads a source, a query or a label whenever the route of the site is not ready (the sitemap switch is off,
 * the shared bindings are missing), the site is not public or another full SEO plugin owns the front end. The graph's HtmlOutput::register() is no longer called here. The same source factory serves both outputs; the XML output
 * calls it as before and the HTML output also gives it the observer of the labels.
 *
 * IndexNow (its own module, id "indexnow", off by default) keeps its five stored rows (the switch, the encrypted key, the queue, the history and a lock) and its
 * one cron hook under the registered names. Its services sit behind a handle (Lazy) that is built only when somebody asks: the module that hooks the key file, the
 * watcher of the saves and the cron callback (only while its switch, the one autoloaded row read here, is on), the admin section, and the MCP tools after their
 * own permission check; a request on which the module is off builds none of them. The judge that decides which pages may be announced is given the very
 * page defaults and redirect rules the head and the sitemaps ask, so IndexNow announces exactly what they publish. Switching it on queues nothing and sends nothing.
 *
 * Link editing (LNK-05 and LNK-06: preview, confirmation, batches, rollback and the automatic link rules) is built by the same AnalysisFactory, which is given the names of its three
 * stored rows from the register of owned data (the rules, the ledger and the journal of a post): they are the only storage it has, and nothing in it names a row by itself. It adds no
 * cron hook (its batches are jobs of the shared queue), its screen is a part of the Links screen, its tools are among the analysis tools and they all go through the one
 * door (Actions). The one front end hook it has, the output-time linking, is registered here on every request and does nothing unless the saved rules switch it on (off by default).
 *
 * The analysis policy (which rules are on, their weights, how the text is chosen and whether a save asks for a new analysis) is stored in the one option the register of owned data names for it
 * (OwnedData::OPTION_ANALYSIS_POLICY), which the same factory is given; the policy is read when it is first asked for and the factory reads the defaults, which have the automatic analysis OFF,
 * while nothing is stored. The listeners of the re-analysis on save and of the link cleanup (AnalysisFactory::register_events()) are registered here on every request and build nothing until a
 * save that the policy allows asks for a deferred, bounded cron event of one post for the signed-in person; with the default policy a save asks for nothing. The editor sidebar saves the keyphrases
 * of a post through the same door (Actions), conditionally on the exact stored document it read.
 *
 * The advanced schema (typed entries of a post, the template library, the one graph of a page) is ONE runtime over objects that read nothing when they are built: the storage of
 * the documents of the posts and of the templates, the reader of the facts of a page and the graph, which the page output, the editor box, the template screen and the tools all
 * share (the services of the editor, the templates and the tools are one object behind a handle, built when the first of them asks). The shop and the local business outputs are given
 * to the graph only while their own module is on, and only the schema head output, which the schema module registers while its switch is on, prints it; the shortcode of an entry
 * is registered by the same module. The editor box and the template screen are hooked on admin requests whatever the switch says. The rights are those of the role gate: the
 * settings permission for the templates, the content permission and the WordPress right on the post for a post.
 *
 * Three further modules are connected through one composition each (Infrastructure\WordPress\Integration), which names their stored rows from the register of owned data and gets back what is
 * registered here. Every one of them is off by default, has its own stored switch (one small autoloaded row, read once at boot to give the registry its choice, under the ids "technical", "crawler"
 * and "special-sitemaps"; none of them is a setting of the five-module settings document or of its REST route) and builds nothing expensive while it is off:
 *  - the technical module (advanced robots directives, previous and next page links, image text, attachment pages, verification tags, feeds): six outputs that hook only what the stored choices ask
 *    for once the registry registers the module. Its screen and the editor boxes of the directives of a post and a term are hooked on every admin request, whatever the switch says, over the ONE
 *    management service that the MCP tools use too (the very object, behind a handle, built on first use);
 *  - the link checker: its module hooks only the callback of its cron event while it is on, so no request to any server is ever made by a page view, a save, the activation or a switch; its section
 *    of the links screen is printed after the link and image scan and its tools take the same management service. The cron event is cleared by the checker when it is switched off or
 *    cancelled and by the deactivation and the uninstall through the registered hook name; the shared redirect management is the handle of the redirect rules;
 *  - the news sitemap, the video sitemap and the podcast feed: the module hooks only the callback that answers the addresses of the files while one of the three outputs is on; the screen and the
 *    editor box of a post are base services of every admin request, so that an author can prepare the data while every output is off. The generic sitemap index lists the addresses of the eligible
 *    news and video FILES (the sitemap protocol does not allow an index inside an index) after its own entries, and the robots.txt gets the Sitemap line of each special INDEX that has files through
 *    ONE filter that is hooked only while the module is registered, whether the generic sitemap module is on or off (the public bridge, SpecialDiscovery: no administrator is impersonated and
 *    the podcast feed is never named as a sitemap).
 *
 * The diagnostics (the virtual robots.txt rules, the live HTTP phase of the site audit and the visible breadcrumb) are one more module of the same kind, under the id "diagnostics" (DiagnosticsComposition): off
 * by default, one small autoloaded row for its switch, a second explicit opt-in to requests, and a module that hooks only the "robots_txt" callback, the tick callback of the SHARED queue event (no cron event
 * of its own, so switching it off never clears the shared one) and the breadcrumb shortcode, block and function. Its section replaces the card of the checks that are not run on the audit screen (it is hooked
 * on every admin request, whatever the switch says), over the ONE management service that the MCP tools use too.
 *
 * The public SEO output (id "presentation": the head of a page of this site as REST data, the separately authorized preview route, the block bindings source and the script of the block editor) is one more
 * composition (PresentationComposition) over the very objects built above: the contexts and the resolver of the head, the shared schema graph and the stored advanced robots directives, asked for an explicit
 * page. Its one stored row (the four switches, tiny, the one autoloaded row of the family) is named by the register of owned data and read once at boot to give the registry its choice; while the master
 * switch is off none of the three outputs is hooked. Its screen (a base service, hooked on every admin request) and the MCP tools share ONE management service behind a handle (Lazy). It requests no address,
 * renders no page, caches nothing on the server and writes nothing but its own four switches.
 *
 * The three Local SEO blocks (LocalBlocks: the business info, the hours and the locations) are given to the Local SEO module as its optional third argument: they print the same facts and the same HTML as
 * the shortcodes, hold only the choice of the location and of the parts, exist only while the module is registered and follow the same shortcode and block preference.
 *
 * The portability family (imports from other SEO plugins, the settings file, CSV, the bulk editor, the field revisions and the journal of their operations) is connected through one more composition
 * (PortabilityComposition) and gives the boot nothing to read: ONE facade (Portability\Services) sits behind a handle that is built when somebody asks, over the very objects of this boot (the object support
 * and rights, the gate, the redirect repository, the marker of the schema of the redirect tables and the one service of the typed schema entries that the advanced schema owns). The listeners that record the field
 * revisions and keep the private journals out of the core export are four cheap trampolines that build nothing until the first successful write or the first row of an export, and that register the real listeners
 * exactly once (a front end request without a write builds no facade). The controls of the Data screen are built on admin requests only and handed to DataPanel (the data check keeps its own form and its own registration), and
 * the MCP tools take the same facade through a closure that only a tool that already passed the Guard calls. A multisite network gets none of it, and the Data screen says why.
 *
 * The WP-CLI commands (Infrastructure\WordPress\CLI: sitemap, analysis, import, export and redirects under "wp magnero-seo") are hooked here once and only in a genuine WP-CLI run: a cheap constant test comes first,
 * so a web request, an MCP call or a cron run neither loads nor hooks anything of them, and Registrar::available() is the real rule. The hook is made after the module registry booted and adds the commands on the WP-CLI
 * action "cli_init". The registrar is given the gate, a closure of the settings, a closure of the status of the registry, the plugin inspector, the very sitemap source factory and plan keeper that the sitemap output uses,
 * the analysis factory with its gates, and the closure of the portability composition (null on a multisite network, where the commands answer "unavailable"). Every one of them is an object made above or a closure that only
 * a command calls when it runs, so registering resolves no service, reads nothing and starts nothing. The commands act as the user WP-CLI set from --user (nobody is refused, never an administrator by default), on the
 * site WP-CLI loaded, and the rights asked by the services stay authoritative.
 *
 * The Google tools (URL Inspection, the keyword watchlist and PageSpeed) are connected through one more composition (GoogleToolsComposition) and are the optional part of the ONE connections facade, not a second one:
 * the graph's ConnectionsComposition owns that composition before anything can ask for that facade, and the facade is built with the registered names of the six rows and the cron hook (from the register of owned data) and with the two closures
 * of the rights they ask (the role policy for a named person, the right of WordPress on a supported object for a named person: nobody is replaced by an administrator). The admin request hooks the form target of
 * their panel once and the Analytics screen prints it after the reports, outside the settings form; the tools of the MCP server are part of the connections family and resolve through its handler to that facade
 * (unavailable when it does not exist). ONE callback is added to the registered cron hook on every request and does nothing else: no event is scheduled, nothing is read and nothing is built until an event fires, and the
 * run then asks the rights of the person each job was made by. Boot, a page view, a dashboard and a status read run no worker, refresh no token, ask Google nothing and write no default, cache or queue.
 *
 * Four further families are connected through ONE composition (FamilyComposition) that names their eleven stored rows and the one cron hook from the register of owned data and gets back what is registered here: the AI
 * suggestions (id "ai"), the AI visibility family (id "ai-visibility": the llms.txt guide and the brand sampling), the notifications (id "notifications", with the cron hook of their run) and the visitor measurement
 * (id "tracking"). Every one of them is off by default and has its own stored switch (one small autoloaded row, read once at boot to give the registry its choice, off unless the stored document says exactly so; the
 * key, the drafts, the ledger, the outbox, the history and the samples are NEVER autoloaded), and builds nothing while it is off: the module hooks at most one callback (the llms.txt address, the cron callback of
 * the notifications, the enqueue of the one front end script) and the AI module hooks nothing. Their services sit behind handles that are built when the module registers while it is on, when an admin screen asks on an
 * admin request or when a tool that already passed the Guard asks, and are shared by all of them, so the screen, the switch of the overview, the MCP tools and the cron callback see the same service state. Switching one on
 * never grants a consent, sends a message, spends a token or starts a measurement. The way an approved AI suggestion is written is the NullApplier ON PURPOSE: no write is wired, and nothing is ever called applied until a
 * separate, journalled and idempotent adapter exists. The AI sections and the notifications are tabs of the Connections screen, the visitor measurement is a section of the Analytics screen (all over the connections
 * permission, administrators only), their switches are on the overview through ModuleControl, and their tools are in the MCP catalog (families "ai", "ai-visibility", "notifications" and "tracking").
 *
 * The modification tracker is given a reader of the digest of the schema document of a post (see MeaningfulChange): it answers an empty digest while the schema switch is off, so
 * a document that no page prints never moves a lastmod. The template library is a site wide state that no per post event announces: its commits are announced by its own storage
 * to the propagation of schema changes, which carries them to the dates of the pages they changed in bounded background batches (see above), with the time of the commit as the
 * date; the nodes of the shop and local business modules and the core graph are not part of that digest.
 *
 * The two custom tables of the redirect and 404 modules have a lifecycle that is wired here and nowhere else. Activation
 * (activate(), registered by the main plugin file) creates and verifies them with the schema installer. WordPress does not run
 * the activation hook again when the plugin is updated, so every admin request of a user who may activate plugins also asks
 * check_schema(): it reads the one schema marker row and does nothing when that row says "current"; otherwise (no marker, an
 * older version) it runs the same installer once, and a newer or unreadable marker is refused by the installer without a
 * change. Nothing here runs on the front end, on a REST request or in an AJAX call, nothing is retried within a request, and
 * nothing is ever dropped (only the opted-in uninstall removes the tables). A multisite network gets no tables: the plugin
 * refuses to delete anything there, so it does not create what it could not remove. The outcome is never swallowed: it is
 * kept for schema_result(), handed to the action "magneroseo_redirect_schema_result" (except the plain "marker is current" case)
 * and, on an admin request, a failure is shown as an error notice that names the status and the codes of the installer.
 * A failed activation is retried by the next admin request in the same way, so it never stays silent. While a failure lasts,
 * each such request repeats the attempt (one installer pass, no loop).
 */
final class Bootstrap {

	/**
	 * Context of a schema pass that the plugin activation started.
	 */
	public const CONTEXT_ACTIVATION = 'activation';

	/**
	 * Context of a schema pass that the admin version check started.
	 */
	public const CONTEXT_UPGRADE = 'upgrade';

	/**
	 * The most sites whose schedule a network deactivation clears one by one.
	 */
	private const DEACTIVATION_SITES = 1000;

	/**
	 * Status of an upgrade check that found the marker current: nothing was read beyond the marker and nothing was changed.
	 */
	public const SCHEMA_CURRENT = 'current';

	/**
	 * Status of a pass that did not run on purpose (multisite).
	 */
	public const SCHEMA_SKIPPED = 'skipped';

	/**
	 * Status of a pass that ended in an exception; no message of it is kept.
	 */
	public const SCHEMA_FAILED = 'failed';

	/**
	 * Name of the action that receives every outcome of a schema pass (see the class comment). ensure_schema() fires it
	 * with this same text written out as a literal, because WordPress.NamingConventions.PrefixAllGlobals (Plugin Check)
	 * reads the prefix of a fired hook from the source and flags a constant as a dynamic name; the native lifecycle
	 * fixture listens through this constant, so a literal that drifted from it leaves that listener empty and fails it.
	 */
	public const SCHEMA_RESULT_ACTION = 'magneroseo_redirect_schema_result';

	/**
	 * The booted instance, null before boot().
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * The one provider of the unregistered graph of the current site that this request owns, null until current() is first asked.
	 *
	 * @var SiteGraphs|null
	 */
	private static ?SiteGraphs $site_graphs = null;

	/**
	 * The one shared set of head callbacks this request owns (title, robots, metadata, social), null until the registration of the first graph installs it: compose() never makes it.
	 *
	 * @var HeadHooks|null
	 */
	private static ?HeadHooks $head_hooks = null;

	/**
	 * The one shared set of schema callbacks this request owns (the JSON-LD script of the head and the advanced entry shortcode), null until the registration of the first graph installs it: compose() never makes it.
	 *
	 * @var SchemaHooks|null
	 */
	private static ?SchemaHooks $schema_hooks = null;

	/**
	 * The one shared set of sitemap callbacks this request owns (the XML request, the core sitemap switch, the robots.txt line, the nine plan invalidation meta hooks and the HTML shortcode), null until the registration of the first graph installs it: compose() never makes it.
	 *
	 * @var SitemapHooks|null
	 */
	private static ?SitemapHooks $sitemap_hooks = null;

	/**
	 * The one shared set of special sitemap callbacks this request owns (the news, video and podcast request at template_redirect, the robots.txt lines of the special indexes and the locations the generic index and the diagnostics ask for), null until the registration of the first graph installs it: compose() never makes it.
	 *
	 * @var SpecialSitemapsHooks|null
	 */
	private static ?SpecialSitemapsHooks $special_hooks = null;

	/**
	 * The one shared wp_robots callback of the shop's own pages this request owns, null until the registration of the first graph installs it: compose() never makes it. It is reserved whatever the commerce switch of the first graph says.
	 *
	 * @var CommerceRobotsHooks|null
	 */
	private static ?CommerceRobotsHooks $commerce_robots_hooks = null;

	/**
	 * The one shared set of shop schema callbacks this request owns (the Product script of the head at priority 4 and the three replacement filters of WooCommerce and Easy Digital Downloads), null until the registration of the first graph installs it: compose() never makes it. It is reserved whatever the commerce switch of the first graph says.
	 *
	 * @var CommerceSchemaHooks|null
	 */
	private static ?CommerceSchemaHooks $commerce_schema_hooks = null;

	/**
	 * The report of the last schema pass of this request, null while none ran.
	 *
	 * @var array{context: string, status: string, reason: string, marker: string, changes: list<string>, problems: list<string>, observations: list<string>}|null
	 */
	private static ?array $schema_report = null;

	/**
	 * The cron hooks that could not be cleared by the last deactivation of this request, with the reason.
	 *
	 * @var array<string, string>
	 */
	private static array $deactivation_problems = array();

	/**
	 * Holds the services built by compose(); the constructor is private so only compose() creates a graph.
	 *
	 * @param SettingsRepository     $settings          Settings repository.
	 * @param MetaRepository         $post_meta         Post meta repository.
	 * @param MetaRepository         $term_meta         Term meta repository.
	 * @param ObjectSupport          $support           Post type and taxonomy support list.
	 * @param Access                 $access            Capability checks.
	 * @param PluginInspector        $inspector         Detector of other SEO plugins.
	 * @param HeadOutput             $head              Front end head output.
	 * @param MetaRegistration       $meta_registration Registrar of the per object meta.
	 * @param MigrationService       $migration         Data migration service.
	 * @param Registry               $modules           Registry of the front end modules, registered by the registration of the graph.
	 * @param AnalysisFactory        $analysis          The factory of the queue and of the analysis, link and audit services and their panels (nothing of it is read or scheduled until it is used).
	 * @param Gate                   $gate              The one gate every transport asks (the lazy connections facade is built with its closures).
	 * @param array                  $handles           The management services that are built on first use (redirect rules, 404 log, locations, shop settings, IndexNow, advanced schema, technical module, link checker, news / video / podcast outputs, the portability facade, the public SEO output): the admin screens and a transport share each one.
	 * @param ConnectionsComposition $connections       The connections facade and the Google tools of this graph (the facade is built on the first call of connections()).
	 * @param BootRegistration       $registration      The dormant registration of this graph, run once by boot().
	 * @param HeadRoute              $head_route        The route the shared head callbacks use to reach this graph's head output and its two routed modules (see head_route()).
	 * @param SchemaRoute            $schema_route      The route the shared schema callbacks use to reach this graph's schema output, its entry shortcode and its routed "schema" module (see schema_route()).
	 * @param SitemapRoute           $sitemap_route     The route the shared sitemap callbacks use to reach this graph's XML output, HTML output, plan keeper and routed "sitemap" module (see sitemap_route()).
	 * @param SpecialSitemapsRoute   $special_route     The route the shared special sitemap callbacks use to reach this graph's news, video and podcast output, its discovery and its routed "special-sitemaps" module (see special_sitemaps_route()).
	 * @param CommerceRobotsRoute    $commerce_route    The route the shared wp_robots callback of the shop's own pages uses to reach this graph's PageRobots (see commerce_robots_route()).
	 * @param CommerceSchemaRoute    $shop_schema_route The route the shared shop schema callbacks (the Product script and the three replacement filters) use to reach this graph's ProductSchemaOutput (see commerce_schema_route()).
	 *
	 * @phpstan-param array{redirects: Lazy<RedirectsManagement>, notfound: Lazy<NotFoundManagement>, local: Lazy<LocationManagement>, commerce: Lazy<CommerceManagement>, indexnow: Lazy<IndexNowServices>, schema: Lazy<SchemaManagement>, technical: Lazy<TechnicalManagement>, crawler: Lazy<CrawlerManagement>, special: Lazy<SpecialManagement>, portability: Lazy<PortabilityServices>, diagnostics: Lazy<DiagnosticsManagement>, presentation: Lazy<PresentationManagement>} $handles
	 */
	private function __construct(
		public readonly SettingsRepository $settings,
		public readonly MetaRepository $post_meta,
		public readonly MetaRepository $term_meta,
		public readonly ObjectSupport $support,
		public readonly Access $access,
		public readonly PluginInspector $inspector,
		public readonly HeadOutput $head,
		public readonly MetaRegistration $meta_registration,
		public readonly MigrationService $migration,
		public readonly Registry $modules,
		public readonly AnalysisFactory $analysis,
		private readonly Gate $gate,
		private readonly array $handles,
		private readonly ConnectionsComposition $connections,
		private readonly BootRegistration $registration,
		private readonly HeadRoute $head_route,
		private readonly SchemaRoute $schema_route,
		private readonly SitemapRoute $sitemap_route,
		private readonly SpecialSitemapsRoute $special_route,
		private readonly CommerceRobotsRoute $commerce_route,
		private readonly CommerceSchemaRoute $shop_schema_route,
	) {
	}

	/**
	 * Idempotent: the second call returns without registering anything again. This is the startup facade: its first call takes the graph of the current site from current() (the graph an earlier current() made is the
	 * one it registers; otherwise current() composes it), publishes it as the instance BEFORE its registration and then runs the registration of that graph, once.
	 * It does not make the graph of another site of a network: whatever site calls it after the first call gets the first graph. Only the title, robots, metadata and social callbacks (through HeadHooks) the schema script and entry shortcode (through SchemaHooks) the standard XML/HTML sitemap callbacks (through SitemapHooks), the shop's wp_robots callback (through CommerceRobotsHooks) and the shop's Product script and three replacement filters (through CommerceSchemaHooks) are routed to the graph of the site they run on (see the class comment); every other callback family, the commerce change hooks included, is still bound to the first graph.
	 *
	 * @throws LogicException When the graph of the current site is unavailable (see current()), or WordPress is not on the site the graph was composed for, before or after its registration.
	 */
	public static function boot(): self {
		if ( null !== self::$instance ) {
			return self::$instance;
		}

		$graph = self::current();

		self::$instance = $graph;

		$graph->register_graph();

		return $graph;
	}

	/**
	 * The unregistered graph of the site that WordPress is on now, selected by the provider this request owns (SiteGraphs, made on the first call with its default factory compose() and its default limit): the
	 * same observed site frame gets the same graph again, another frame gets another one. It registers no hook, shortcode, route or screen, reads and sets no booted instance and routes no callback itself (the shared head callbacks of HeadHooks, the shared schema callbacks of SchemaHooks and the shared sitemap callbacks of SitemapHooks call it when they run, and every other family is not routed); a graph asked for
	 * before boot() is the one boot() later registers once. Building it reads stored preferences and module switches (see compose()).
	 *
	 * @throws LogicException With the fixed message of the provider when the site cannot be observed, the provider is full or busy, the factory fails or the graph does not belong to the observed site.
	 */
	public static function current(): self {
		$graphs = self::$site_graphs;

		if ( null === $graphs ) {
			$graphs            = new SiteGraphs();
			self::$site_graphs = $graphs;
		}

		return $graphs->get();
	}

	/**
	 * Whether this graph's own gate is bound and WordPress is on the site it was made for right now. It only observes the environment: it grants no right, reads no row and switches nothing.
	 */
	public function in_current_site(): bool {
		return $this->gate->is_bound() && $this->gate->in_site();
	}

	/**
	 * The route of this graph for the shared head callbacks: its own head output and its own registry, under its own gate. The callbacks ask it of current() each time they run. It registers and activates
	 * nothing by itself (HeadRoute::ready() activates one of the two routed modules on request); handing it out is not permission and routes nothing else.
	 */
	public function head_route(): HeadRoute {
		return $this->head_route;
	}

	/**
	 * The route of this graph for the shared schema callbacks: its own schema head output, its own advanced entry shortcode and its own registry, under its own gate. The callbacks ask it of current() each time they run.
	 * It registers and activates nothing by itself (SchemaRoute::ready() activates the one "schema" module on request); handing it out is not permission and routes nothing else.
	 */
	public function schema_route(): SchemaRoute {
		return $this->schema_route;
	}

	/**
	 * The route of this graph for the shared sitemap callbacks: its own XML output, its own HTML output, its own plan keeper (pinned to this graph's origin) and its own registry, under its own gate. The callbacks ask it of current() each time they run.
	 * It registers and activates nothing by itself (SitemapRoute::ready() activates the one "sitemap" module on request); handing it out is not permission and routes nothing else.
	 */
	public function sitemap_route(): SitemapRoute {
		return $this->sitemap_route;
	}

	/**
	 * The route of this graph for the shared special sitemap callbacks: its own news, video and podcast output, its own discovery and its own registry, under its own gate. The callbacks ask it of current() each time they run.
	 * It registers and activates nothing by itself (SpecialSitemapsRoute::ready() activates the one "special-sitemaps" module on request); handing it out is not permission and routes nothing else.
	 */
	public function special_sitemaps_route(): SpecialSitemapsRoute {
		return $this->special_route;
	}

	/**
	 * The route of this graph for the shared shop robots callback: its own PageRobots, under its own gate. The callback asks it of current() each time it runs. It registers and activates nothing (no module, no
	 * registry: its readiness is only the proof of the shared wp_robots binding and of the origin, never a claim about the shop schema callbacks or the change hooks); handing it out is not permission and routes nothing else.
	 */
	public function commerce_robots_route(): CommerceRobotsRoute {
		return $this->commerce_route;
	}

	/**
	 * The route of this graph for the shared shop schema callbacks: its own ProductSchemaOutput (the object that shares this graph's CompositionState), under its own gate. The callbacks ask it of current() each time they run.
	 * It registers and activates nothing (no module, no registry: its readiness is only the proof of the four shared bindings and of the origin, never a claim about the change hooks); handing it out is not permission and routes nothing else.
	 */
	public function commerce_schema_route(): CommerceSchemaRoute {
		return $this->shop_schema_route;
	}

	/**
	 * Builds one independent graph of the plugin for the site that is current now, and a dormant registration of everything boot() registers on WordPress. Nothing is registered, hooked, reserved, bound to a callback or scheduled
	 * here, no admin panel is built and the booted instance is neither read nor replaced, so a second graph can exist beside the first without any duplicate hook. The graph owns its connections facade and its Google tools
	 * (ConnectionsComposition): that facade state is graph-owned; the statics of the schema pass and of the deactivation and the WordPress globals are not removed by it.
	 *
	 * It is not free of reads, as the construction of boot() never was: the stored preferences and the explicit module switches are read, each one through a check that WordPress is still on the site of the gate
	 * (a site that changed makes the NEXT explicit read refuse). What the check does not see is the context inside an external factory call or inside one compound read, an away-and-back switch that nobody can observe, the post
	 * and term tables, and the atomicity of any callback: those limits are not closed here.
	 *
	 * @throws LogicException When the gate was made for another site, or WordPress left its site while the graph was being composed.
	 */
	public static function compose(): self {
		global $wpdb;

		$settings  = new SettingsRepository();
		$post_meta = MetaRepository::for_posts();
		$term_meta = MetaRepository::for_terms();
		$support   = new ObjectSupport();
		$gate      = Gate::for_site();

		self::require_site( $gate );

		$policy    = $gate->policy();
		$access    = new Access( $support, $gate );
		$inspector = new PluginInspector();

		// The Google tools (URL Inspection, the keyword watchlist and PageSpeed): their registered names, the rights they ask and the callback of their cron hook. Only objects and closures are made here. The
		// composition of the graph owns them BEFORE anything can ask for the connections facade (the admin screens, an MCP tool and the cron callback all ask it later), so that the one facade gets the names and the
		// closures of the tools, or no tools at all when the names are not valid. The facade of the tools is the optional part of that one connections facade: no second vault, token or transport.
		// The plan of the site (Free or Pro) is the control panel's decision: the broker answers it and the screens show that answer. The watchlist is bounded only by a plan-independent technical maximum.
		$connections = ConnectionsComposition::for_site( $gate, $access, $support );
		$google      = $connections->google();

		// The rank tracker (the daily series of the watched keywords): only its composition is made here; it hooks its cron callback and the two actions of the watchlist below and builds nothing until one of them fires.
		$rank = RankTrackerComposition::for_site( $connections );

		// The shop module's pages (the door to the shop plugins, their IDs of the cart, checkout and account pages and the stored preferences) are only
		// objects here; their one shared product is the page defaults that the head context, the sitemaps and the sitemap keeper are given.
		$commerce_api   = new Functions();
		$commerce_deps  = new Dependencies( $commerce_api );
		$commerce_pages = new PageIds( $commerce_api, $commerce_deps );
		$commerce_prefs = new CommercePrefsStore( OwnedData::OPTION_COMMERCE_PREFS );

		// The shared defaults ask this graph's own gate each time they answer (never a bool taken here), so a site that is left makes them refuse instead of serving another site's shop pages.
		$page_defaults = new ShopPageDefaults( $commerce_prefs->prefs( ... ), $commerce_pages, static fn (): bool => $gate->is_bound() && $gate->in_site() );

		// The product sources of the two shop plugins: only objects (the shop module's outputs and the digest of the shop facts below read them, and nothing is called on a shop function until a product is asked for).
		$commerce_sources = array( new WooProducts( $commerce_api ), new EddDownloads( $commerce_api ) );

		// The five switches come from the stored settings; the registry registers a module only when its switch is on. The
		// catalog of the social images exists only while the social switch is on: no catalog, no image work.
		$preferences = self::read_in_site( $gate, $settings->get( ... ) );
		$acf         = AcfProvider::wordpress();

		// The multilingual layer: ONE service and ONE context helper for the whole boot, over the one stored switch of its preferences. Nothing asks a provider or detects a plugin here (the plugins
		// of the languages may load before or after this one); the only read is the stored switch, when the listener below is decided.
		$multilingual = MultilingualComposition::for_site();
		$language     = $multilingual->service;
		$contexts     = new ContextFactory( $page_defaults, $acf, $multilingual->context );

		$images = $preferences->social_enabled() ? new MediaCatalog() : null;
		$head   = new HeadOutput( $settings, $post_meta, $term_meta, $contexts, $inspector, $images );

		// The redirect rules are asked by the redirect output, IndexNow, the link editing and the news, video and podcast outputs through one repository (only an object: no
		// marker, no table and no rule is read here) and one closure that says whether a rule of the product claims a path, so they all judge a page by the very same rules.
		$redirect_repository = RedirectsRepository::for_current_site();
		$redirect_claims     = static function ( string $path ) use ( $settings, $redirect_repository ): bool {
			if ( ! $settings->get()->redirects_enabled() ) {
				return false;
			}

			$answer = $redirect_repository->match( $path, '', gmdate( 'Y-m-d H:i:s' ) );

			return RedirectsRepository::OK === $answer['status'] && null !== $answer['result'] && MatchResult::MATCHED === $answer['result']->kind;
		};

		// The technical module and the news, video and podcast outputs: one composition each (see the class comment). Only objects are built here; the one read of the boot is the stored
		// switch of each, below, and every output hooks only what the stored choices ask for once its module is registered.
		$technical = TechnicalComposition::for_site( $gate, $access, $head, $settings, $post_meta, $term_meta, $support );
		$special   = SpecialSitemapsComposition::for_site( $gate, $access, $settings, $inspector, $support, $page_defaults, $redirect_claims );

		// The ONE deferred adapter of the addresses of the special files, given to both users of them (the generic sitemap index below and the diagnostics): it asks the shared special sitemap callbacks (SpecialSitemapsHooks) of the
		// request when it is called, never when it is made, so it names the files of the graph of the site WordPress is on then and not those of the graph that composed first. Before the registration of the first graph has
		// installed the shared callbacks it gives an empty list, and so does every refusal of them.
		$special_locations = static function ( string $kind, string $home_url, bool $pretty ): array {
			$hooks = self::$special_hooks;

			return null === $hooks ? array() : $hooks->locations( $kind, $home_url, $pretty );
		};

		// The storage of the advanced schema is only an object here (nothing is read until a page, a screen or a tool asks). The modification tracker reads the
		// schema document of a post through it as one observation (ModificationStateRead), and only while the schema switch is on: a document that no page prints is no change of a page.
		$schema_documents = new PostDocuments();

		// The keeper of the kept sitemap lists is pinned to THIS graph's origin: a newly captured AuthorityContext between two proofs of the gate, so that the origin is the site the gate was made for and a later first
		// use never pins whatever site WordPress happens to be on. The keeper clones the origin and reads no environment when it is made.
		self::require_site( $gate );

		$plans_origin = AuthorityContext::pinned();

		self::require_site( $gate );

		$plans   = ObjectCachePlans::for_site( $page_defaults, $plans_origin );
		$stamps  = ModificationStore::for_origin( $plans_origin );
		$sitemap = new HttpOutput( $settings, $inspector, self::xml_sources_factory( $page_defaults, $stamps, $language ), null, $plans, $special_locations, $language, $multilingual->home );
		$sitemap = $sitemap->with_styles( ( new StylesheetAddress( dirname( __DIR__ ) . '/magnero-seo.php', MAGNERO_SEO_VERSION ) )->href( ... ) );
		$html    = new HtmlOutput( $settings, $inspector, self::html_sources_factory( $page_defaults, $language ), $language );

		// What the product remembers about languages (the plan of each language of the sitemaps) is dropped through the very plan keeper above when Polylang changes its languages or saves an object.
		// The module is only an object here: it is registered below, before the modules boot.
		$multilingual_module = $multilingual->module( $plans->forget( ... ) );

		// The redirect output asks the stored settings for its switch and its list of external hosts each time it needs them (it
		// reads nothing at construction), and the repository is only built above: no marker, no table and no rule is read.
		$redirects = RedirectsHttpOutput::for_repository(
			$redirect_repository,
			$inspector,
			static fn (): bool => $settings->get()->redirects_enabled(),
			null,
			null,
			static fn (): array => $settings->get()->redirects_allowed_hosts()
		);

		// The 404 monitor: the recorder, the cleanup callback and the schedule are only objects here. Its stored switch (one autoloaded option of
		// its own) is the only thing read at boot, and the store is a base service: it hooks the option actions that keep the schedule in step.
		$notfound_schedule = new NotFoundSchedule();
		$notfound_settings = new NotFoundSettings( $notfound_schedule );
		$notfound_store    = NotFoundStore::for_current_site();
		$notfound_recorder = new NotFoundRecorder( $inspector, $notfound_settings, $notfound_store );
		$notfound_cleanup  = new NotFoundCleanup( $notfound_store, $notfound_settings );

		// The graph-owned state of the schema composition: ONE per graph, made from a newly pinned origin while this graph's gate is still proven (before and after it is made), and handed to the advanced runtime,
		// the schema head output, the local output and the shop output below, so that what one graph's head printed can never silence another graph's contributor, also on the same site. It reads no environment
		// when it is made; the static Composition is no longer used by this composition.
		self::require_site( $gate );

		$composition = new CompositionState( AuthorityContext::pinned() );

		self::require_site( $gate );

		// The Local SEO module: the locations are never read at boot, the preferences store is asked for its switch once (it decides the registry
		// entry and whether the media catalog of the logo exists), and the output and the shortcodes only hook what the module registers.
		$local_locations  = new LocationRepository( OwnedData::OPTION_LOCAL_LOCATIONS );
		$local_prefs      = new LocalPrefsStore( OwnedData::OPTION_LOCAL_PREFS );
		$local_enabled    = self::read_in_site( $gate, $local_prefs->enabled( ... ) );
		$local_output     = new LocalHeadOutput( $settings, $head, $local_locations, $local_prefs, $local_enabled ? new MediaCatalog() : null, $composition );
		$local_shortcodes = new LocalShortcodes( $local_locations, $local_prefs );

		// The three Local SEO blocks (info, hours, locations) and the routes of their editor: the same facts and the same HTML as the shortcodes, a block holds only the choice of the
		// location and of the parts. Only an object here (nothing is read, hooked or registered); LocalModule::register() registers it, so while the module is off no block exists.
		$local_blocks = LocalBlocks::for_site( $local_locations, $local_prefs, $gate->closure( Permission::LOCAL ), dirname( __DIR__ ) . '/magnero-seo.php', MAGNERO_SEO_VERSION );

		// The shop module: its product sources are only objects here (the one read is the switch of the preferences, built above with the page
		// defaults); the outputs re-check the switch and hook only what the module registers.
		$commerce_schema = new ProductSchemaOutput( $settings, $head, $commerce_prefs, $commerce_sources, $composition );
		$commerce_robots = new PageRobots( $head, $commerce_prefs, $commerce_pages, $post_meta );

		// The advanced schema: ONE runtime for the page output, the editor box, the template screen and the tools. The shop and the local business outputs take part in its
		// one graph only while their own module is on (the same stored switches the registry below is given, read once); each of them still asks all its own gates when it
		// is asked for its nodes, and the graph is printed only by the schema head output, which the module registers only while the schema switch is on. The objects here
		// read nothing: the documents are read when a page, a screen or a tool asks. The services of the editor, the templates and the tools are ONE object behind a
		// handle, built when the first of them asks, with the rights of the role gate (the settings permission for the templates, the content permission and the
		// WordPress right on the post for a post).
		$commerce_enabled = self::read_in_site( $gate, $commerce_prefs->enabled( ... ) );

		/**
		 * The box the propagation of schema changes is put in once it is built (it needs the tracker, which needs the runtime, which needs the template storage that announces its commits to it): the
		 * listener of the storage asks for it when a commit happens, long after boot() returned.
		 *
		 * @var ArrayObject<string, Propagator> $propagation_box
		 */
		$propagation_box = new ArrayObject();

		// A commit of the template library moves the output of pages that nobody saved, so the storage itself announces every write it stored (the library before, the library after, the time): a
		// commit that happens before the propagation exists, which no request can do, is announced to nobody.
		$schema_commit = static function ( TemplateDocument $before, TemplateDocument $after, int $at ) use ( $propagation_box ): void {
			$propagator = $propagation_box['propagator'] ?? null;

			if ( $propagator instanceof Propagator ) {
				$propagator->announce_library( $before, $after, $at );
			}
		};

		$schema_templates    = new TemplateStore( $schema_commit );
		$schema_contributors = array();

		if ( $commerce_enabled ) {
			$schema_contributors[] = $commerce_schema;
		}

		if ( $local_enabled ) {
			$schema_contributors[] = $local_output;
		}

		$schema_graph      = new AdvancedGraph( $schema_documents, $schema_templates, new PageFactsReader( $settings, $acf ), $schema_contributors, null, $composition );
		$schema_rights     = SchemaRights::for_site( $gate, $access );
		$schema_management = new Lazy( static fn (): SchemaManagement => SchemaManagement::over( $schema_documents, $schema_templates, $schema_graph, $schema_rights, self::propagator_of( $propagation_box ), static fn (): array => $settings->fresh()['settings']->acf_tokens() ) );

		// What the modification tracker reads besides the post: the digest of the nodes the templates make a page print (through the very runtime the previews use; an empty text while the schema
		// switch is off or no template can change a page) and the digest of the facts a shop product page states. They are readers that cost nothing until an event asks; the tracker is a base
		// service that is registered below, whatever the sitemap switch says.
		$schema_effects  = new TemplateEffects( $schema_templates, $schema_graph, $settings );
		$commerce_policy = CommercePolicyRead::for_site( $plans_origin );
		$commerce_digest = new CommerceDigestRead( $commerce_policy, $commerce_sources, $commerce_api, $plans_origin );
		$state_read      = ModificationStateRead::for_site( new StoredPostRead( $plans_origin ), $schema_documents, $schema_effects, $commerce_policy, $commerce_digest->reader(), $commerce_api, $plans_origin );
		$tracker         = new ModificationTracker( $stamps, $state_read->reader(), $plans->forget( ... ) );

		// The schema module has a catalog of its own, independent of the social one: no catalog, no image work for an article. Its choices of the owner of a page and its
		// breadcrumb ancestors are read through the same two meta repositories as the head; its advanced runtime is the one above.
		$schema = new SchemaHeadOutput( $settings, $head, $contexts, $preferences->schema_enabled() ? new MediaCatalog() : null, new PageOptions( $post_meta, $term_meta ), $schema_graph, $composition );

		// The state was handed to the advanced runtime, the schema head output, the local output and the shop output: the graph is proven for its own site once more after the injection.
		self::require_site( $gate );

		// The public SEO output (the head of a page as REST data for a headless front end, and the block bindings source): ONE composition over the objects above, which names its one stored row (the
		// tiny autoloaded switches, read once at boot to give the registry its choice under the id "presentation") from the register of owned data. The projection is composed from the very same
		// decisions the head uses (the contexts, the resolver, the shared schema graph and the stored advanced robots directives), asked for an explicit page: nothing is requested, rendered,
		// cached or written, and while the switch is off none of its outputs is hooked. Its one management service sits behind a handle shared by its screen and the MCP tools.
		$presentation = PresentationComposition::for_site( $gate, $access, $support, $settings, $post_meta, $term_meta, $inspector, $schema, $page_defaults, $technical->store, OwnedData::OPTION_PRESENTATION_SETTINGS, $acf, $multilingual->context );

		// The management services of the redirect rules, the 404 log, the locations and the shop settings, each one built on its first use and kept: the admin
		// screens below and a transport that asks after its own permission check get the same object, and a request that never asks builds none of them. Each one
		// is given the closure of its permission, so the form, the screen and the transport cannot disagree.
		$can_rules           = $gate->closure( Permission::REDIRECTS );
		$can_local           = $gate->closure( Permission::LOCAL );
		$rules_management    = new Lazy( static fn (): RedirectsManagement => RedirectsManagement::for_current_site( $can_rules ) );
		$notfound_management = new Lazy( static fn (): NotFoundManagement => new NotFoundManagement( $notfound_store, $notfound_settings, $rules_management->get(), $can_rules, $notfound_schedule ) );
		$local_management    = new Lazy( static fn (): LocationManagement => new LocationManagement( $local_locations, $local_prefs, $can_local, new MediaCatalog() ) );
		$commerce_inventory  = new Lazy( static fn (): InventoryReader => new InventoryReader( $post_meta ) );
		$commerce_management = new Lazy( static fn (): CommerceManagement => new CommerceManagement( $commerce_prefs, $commerce_deps, $commerce_pages, $commerce_inventory->get(), $commerce_sources, $can_local ) );
		$handles             = array(
			'redirects' => $rules_management,
			'notfound'  => $notfound_management,
			'local'     => $local_management,
			'commerce'  => $commerce_management,
			'schema'    => $schema_management,
		);

		// IndexNow: the services are built on first use (see the class comment), and the judge is given the same page defaults and the same redirect rules the head and
		// the sitemaps ask. Only the connections permission (an administrator, never delegated) changes anything; the key file and the cron callback are hooked by the module.
		$can_connect = $gate->closure( Permission::CONNECTIONS );

		// The queue and the analysis, link and audit modules: one factory owns the construction of their services and of their three panels, so nothing is
		// built twice and no constructor tree is repeated here. It is only an object (no option is read, nothing is scheduled); the one thing it hooks, below,
		// is the callback of its cron event, which creates no work: a job exists only after somebody with permission started one. One gate answers every
		// question: the results are open to the reports or the content permission, work on one post needs the content permission AND the person's own right
		// to edit that post (the object right is asked first, always; the permission is only added to it), and everything that changes the state of the whole
		// site (start, cancel, retry or run a job, clear the queue, ignore a finding for everybody) needs the security permission, which only an administrator
		// holds. The links of a post are matched against the own redirect rules only while the redirects are on.
		$analysis_gates  = new AnalysisGates(
			$gate->closure( Permission::CONTENT ),
			static fn (): bool => $gate->allows( Permission::REPORTS ) || $gate->allows( Permission::CONTENT ),
			static fn ( int $user_id, int $post_id ): bool => $access->user_can_edit_post_with( $user_id, $post_id, Permission::CONTENT ),
			$gate->closure( Permission::SECURITY ),
			static fn ( int $user_id, int $post_id ): array => $access->user_can_edit_post_with_proven( $user_id, $post_id, Permission::CONTENT )
		);
		$analysis_names  = new StorageNames(
			OwnedData::OPTION_QUEUE_JOBS,
			OwnedData::OPTION_QUEUE_LOCK,
			OwnedData::OPTION_LINKS_STATE,
			OwnedData::OPTION_AUDIT_STATE,
			OwnedData::OPTION_AUDIT_IGNORED,
			OwnedData::META_FOCUS,
			OwnedData::META_ANALYSIS,
			OwnedData::META_LINKS,
			OwnedData::META_AUDIT,
			OwnedData::CRON_QUEUE_TICK,
			OwnedData::CRON_ANALYZE_POST
		);
		$link_edit_names = new LinkEditNames( OwnedData::OPTION_LINK_EDIT_RULES, OwnedData::OPTION_LINK_EDIT_LEDGER, OwnedData::META_LINK_EDIT );

		// The analysis policy is given the one stored row it has (the register of owned data names it, so an uninstall removes exactly that row): without the name the analysis would run with the
		// defaults for ever and every change of the policy would answer "unavailable". Nothing is read here: the row is read when the policy is first asked for (a save, a screen, an analysis).
		$analysis_policy = new PolicyNames( OwnedData::OPTION_ANALYSIS_POLICY );
		$analysis        = new AnalysisFactory( $settings, $post_meta, $support, $inspector, $analysis_names, new AdminNavigation(), $analysis_gates, $redirect_claims, $page_defaults, $link_edit_names, $analysis_policy, language: $language );

		// The propagation of schema changes to the sitemap dates: the work (the tasks, the proof of what a commit of the template library changed, the walk over the posts it reaches) and the one job of
		// the shared queue that gives it time, built over the names of that queue like the live phase of the audit (no second job document, lock or cron event). Only objects are made here: nothing
		// is read, scheduled or hooked until register() below. The box is what the template storage and the management service of the schema ask for it.
		$propagation_work = new Propagation( new PropagationStore(), $schema_templates, $schema_effects, new PostCandidates( $wpdb ), $tracker, $settings );
		$propagator       = new Propagator( $propagation_work, new PropagationQueue( $analysis_names, new PropagationHandler( $propagation_work ) ) );

		$propagation_box['propagator'] = $propagator;

		$indexnow_options = array(
			'config'  => OwnedData::OPTION_INDEXNOW_CONFIG,
			'key'     => OwnedData::OPTION_INDEXNOW_KEY,
			'queue'   => OwnedData::OPTION_INDEXNOW_QUEUE,
			'history' => OwnedData::OPTION_INDEXNOW_HISTORY,
			'lock'    => OwnedData::OPTION_INDEXNOW_LOCK,
		);
		$indexnow         = new Lazy( static fn (): IndexNowServices => IndexNowServices::for_site( $indexnow_options, OwnedData::CRON_INDEXNOW_TICK, $can_connect, $settings, $post_meta, $support, $page_defaults, $redirect_claims ) );

		$handles['indexnow'] = $indexnow;

		// The link checker: its services sit behind one handle (built when its module registers while it is on, when the links screen asks on an admin request, or when a tool that already
		// passed its permission checks asks), and it is given the very handle of the redirect rules that the rule screen uses. The other two compositions are handed to the same map: their
		// management services are the objects that their screens, their editor boxes and the tools share.
		$crawler = CrawlerComposition::for_site( $gate, $access, $support, $rules_management, $settings );

		// The diagnostics (the virtual robots.txt rules, the live HTTP phase of the site audit, the visible breadcrumb): one composition over objects that exist already. It adds no cron event (the live
		// phase runs on the shared event and job document of the queue, through the names the analysis factory was given), and its host rate is the row the link checker owns. Only the stored switch is
		// read at boot, below; the services are built when the module registers while it is on, when the audit screen asks on an admin request, or when a tool that passed its checks asks.
		$diagnostics = DiagnosticsComposition::for_site( $gate, $access, $settings, $post_meta, $support, $inspector, $page_defaults, $contexts, new PageOptions( $post_meta, $term_meta ), $analysis_names, static fn (): AuditService => $analysis->audit(), $special_locations );

		// The portability family: ONE facade behind a handle, over the very objects built above (the redirect repository, the marker of the schema of the redirect tables and the one service of the typed
		// schema entries of a post, which the handle of the advanced schema owns). Only objects are made here: nothing is read, hooked or queried until register() below, which adds four cheap listeners.
		$portability = PortabilityComposition::for_site( $gate, $access, $support, $redirect_repository, new SchemaVersionStore(), new SystemClock(), $schema_management, $settings, $analysis->content_locale() );

		$handles['portability'] = $portability->handle();

		// The AI suggestions, the AI visibility family (the llms.txt guide and the brand sampling), the notifications and the visitor measurement: ONE composition (see the class comment) over the objects above. Only
		// objects are made here; the one read of the boot is the stored switch of each, below, and every one of them is off until an administrator switches it on. The shop's page defaults are handed to the
		// llms.txt guide and to the front end output of the measurement, so a cart, a checkout and an account page are named in no guide and carry no script. The audit service is asked only when the notification
		// services are built.
		$families = FamilyComposition::for_site( $gate, $access, $settings, $inspector, $wpdb, static fn (): AuditService => $analysis->audit(), $notfound_store, $notfound_settings, dirname( __DIR__ ) . '/magnero-seo.php', MAGNERO_SEO_VERSION, $page_defaults, static fn (): ?Applier => $portability->applier(), static fn (): ?BatchApprovals => $portability->batch(), $analysis->content_locale() );

		$handles['technical']    = new Lazy( $technical->mcp() );
		$handles['crawler']      = new Lazy( $crawler->mcp() );
		$handles['special']      = new Lazy( $special->mcp() );
		$handles['diagnostics']  = new Lazy( $diagnostics->mcp() );
		$handles['presentation'] = new Lazy( $presentation->mcp() );

		$meta_registration = new MetaRegistration( $support, $access, $post_meta, $term_meta, $settings );
		$migration         = new MigrationService( new OptionState() );

		// The MCP server (the tools an AI assistant may call, over the WordPress Abilities API and the official MCP Adapter): off until somebody turns it on, and then
		// read-only until the second switch is on. The services behind the tools are the very ones the admin screens use, each reached through its own handle and
		// built only when a tool that already passed its permission checks asks (never at boot, never for a refused caller): the analysis through its door
		// (Actions), the connections lazily, the management services of the redirect rules, the 404 log, the locations and the shop through the handles above.
		// Only the switch is read here, once, to give the registry its choice.
		$mcp_prefs = new McpPrefsStore( OwnedData::OPTION_MCP_PREFS );
		$mcp_audit = new McpAuditStore( OwnedData::OPTION_MCP_AUDIT );

		/**
		 * The box the module registry is put in once it is built: the MCP services ask for it through a closure, and the registry holds the module that holds them.
		 *
		 * @var ArrayObject<string, Registry> $registry
		 */
		$registry = new ArrayObject();

		// The registry holds the MCP module that holds these services, so it is built after them and put in the box right after; a tool only runs long
		// after boot() returned.
		$registry_of = static function () use ( $registry ): Registry {
			$booted = $registry['modules'] ?? null;

			return $booted instanceof Registry ? $booted : throw new LogicException( 'The module registry was asked for before it was built.' );
		};

		// The social image diagnostics of one object: the same service the REST route builds, over the real context factory and the one catalog of the boot; built only when the
		// diagnostics tool asks for it after the Guard passed.
		$social_image_diagnostics = static fn (): SocialImageDiagnostics => new SocialImageDiagnostics( $access, $settings, $post_meta, $term_meta, $registry_of, $images, $contexts );
		$mcp                      = new McpServices(
			$settings,
			$post_meta,
			$term_meta,
			$support,
			$access,
			$gate,
			$inspector,
			$migration,
			$registry_of,
			$mcp_prefs,
			static fn (): AnalysisFactory => $analysis,
			static fn (): ConnectionServices => $connections->get(),
			static fn (): RedirectsManagement => $rules_management->get(),
			static fn (): NotFoundManagement => $notfound_management->get(),
			static fn (): LocationManagement => $local_management->get(),
			static fn (): CommerceManagement => $commerce_management->get(),
			static fn (): IndexNowServices => $indexnow->get(),
			static fn (): SchemaManagement => $schema_management->get(),
			$technical->mcp(),
			$crawler->mcp(),
			$special->mcp(),
			$portability->mcp(),
			$diagnostics->mcp(),
			$presentation->mcp(),
			$families->ai_mcp(),
			$families->visibility_mcp(),
			$families->notifications_mcp(),
			$families->tracking_mcp(),
			$social_image_diagnostics
		);

		// The metadata and the social module of this graph only stand for the shared head callbacks (HeadHooks, one set for the whole request, installed by the registration below): they are registered
		// when those callbacks really exist and this graph is on its own site, and register nothing themselves. The closure reads the shared instance when it is asked, never when it is made.
		// The site is asked again after the shared hooks answered, so a site that changed while they were asked is not reported as ready.
		$head_bindings_ready = static fn (): bool => $gate->is_bound() && $gate->in_site() && null !== self::$head_hooks && self::$head_hooks->is_registered() && $gate->is_bound() && $gate->in_site();

		// The schema module of this graph only stands for the shared schema callbacks (SchemaHooks, one set for the whole request, installed by the registration below, with the shortcode reserved even while the first
		// site's module is off): registered when they really exist and this graph is on its own site, it registers nothing itself. The entry shortcode is the graph's own object, reached only through its route.
		$schema_bindings_ready = static fn (): bool => $gate->is_bound() && $gate->in_site() && null !== self::$schema_hooks && self::$schema_hooks->is_registered() && $gate->is_bound() && $gate->in_site();
		$schema_entry          = new EntryShortcode( $schema_documents );

		// The sitemap module of this graph only stands for the shared sitemap callbacks (SitemapHooks, one set for the whole request, installed by the registration below, with all twelve bindings reserved even while the first
		// site's module is off): registered when the twelve bindings really exist and this graph is on its own site, it registers nothing itself. A foreign handler of the HTML shortcode does not make the bindings unready. The
		// closure reads the shared instance when it is asked, never when it is made.
		$sitemap_bindings_ready = static fn (): bool => $gate->is_bound() && $gate->in_site() && null !== self::$sitemap_hooks && self::$sitemap_hooks->is_registered() && $gate->is_bound() && $gate->in_site();

		// The special sitemaps module of this graph only stands for the shared special sitemap callbacks (SpecialSitemapsHooks, one set for the whole request, installed by the registration below, with both bindings reserved
		// even while the first site's module is off): registered when the two bindings really exist and this graph is on its own site, it registers nothing itself. The closure reads the shared instance when it is
		// asked, never when it is made.
		$special_bindings_ready = static fn (): bool => $gate->is_bound() && $gate->in_site() && null !== self::$special_hooks && self::$special_hooks->is_registered() && $gate->is_bound() && $gate->in_site();

		// The shop robots route of this graph only stands for the ONE shared wp_robots callback (CommerceRobotsHooks, installed by the registration below even while this graph's commerce switch is off): ready when that
		// single binding really exists and this graph is on its own site. It is NOT a claim that the shop schema callbacks or the change hooks of this graph are registered, and it activates no module. The closure reads the shared instance when it is asked, never when it is made.
		$commerce_robots_bindings_ready = static fn (): bool => $gate->is_bound() && $gate->in_site() && null !== self::$commerce_robots_hooks && self::$commerce_robots_hooks->is_registered() && $gate->is_bound() && $gate->in_site();

		// The shop schema route of this graph only stands for the FOUR shared shop schema callbacks (CommerceSchemaHooks: the Product script of wp_head at priority 4 and the three replacement filters, installed by the
		// registration below even while this graph's commerce switch is off): ready when all four bindings really exist and this graph is on its own site. It is NOT a claim that the change hooks of this graph are registered,
		// and it activates no module. The closure reads the shared instance when it is asked, never when it is made.
		$commerce_schema_bindings_ready = static fn (): bool => $gate->is_bound() && $gate->in_site() && null !== self::$commerce_schema_hooks && self::$commerce_schema_hooks->is_registered() && $gate->is_bound() && $gate->in_site();

		// Every module is given its stored switch, the redirect and the 404 monitor ones included: the registry takes a module without a switch for
		// an enabled one, so nothing here may rely on a default. The link checker, the technical module and the news, video and podcast outputs have a switch of their own
		// (one small autoloaded row each, off by default), not a setting of the settings document.
		$modules = new Registry(
			array( new CommerceModule( $commerce_schema, $commerce_robots, register_robots: false, register_schema: false ), $crawler->module, $diagnostics->module, new IndexNowModule( $indexnow, OwnedData::CRON_INDEXNOW_TICK ), new LocalModule( $local_output, $local_shortcodes, $local_blocks ), new McpModule( new McpAbilities( $mcp, $mcp_prefs, $mcp_audit ) ), new RoutedHeadModule( 'metadata', $head_bindings_ready ), new NotFoundModule( $notfound_recorder, $notfound_cleanup, $notfound_schedule ), $presentation->module, new RedirectModule( $redirects, AutoChanges::for_current_site( OwnedData::OPTION_REDIRECT_AUTO_SETTINGS, OwnedData::META_REDIRECT_ORIGINS ) ), new RoutedSchemaModule( $schema_bindings_ready ), new RoutedSitemapModule( $sitemap_bindings_ready ), new RoutedHeadModule( 'social', $head_bindings_ready ), new RoutedSpecialSitemapsModule( $special_bindings_ready ), $technical->module, ...$families->modules ),
			array(
				'commerce'         => $commerce_enabled,
				'crawler'          => self::read_in_site( $gate, CrawlerComposition::enabled( ... ) ),
				'diagnostics'      => self::read_in_site( $gate, DiagnosticsComposition::enabled( ... ) ),
				'indexnow'         => self::read_in_site( $gate, static fn (): bool => IndexNowServices::config_store( OwnedData::OPTION_INDEXNOW_CONFIG )->enabled() ),
				'local'            => $local_enabled,
				'mcp'              => self::read_in_site( $gate, $mcp_prefs->enabled( ... ) ),
				'metadata'         => $preferences->metadata_enabled(),
				'notfound'         => self::read_in_site( $gate, static fn (): bool => $notfound_settings->get()->enabled() ),
				'presentation'     => self::read_in_site( $gate, $presentation->enabled( ... ) ),
				'redirects'        => $preferences->redirects_enabled(),
				'schema'           => $preferences->schema_enabled(),
				'sitemap'          => $preferences->sitemap_enabled(),
				'social'           => $preferences->social_enabled(),
				'special-sitemaps' => self::read_in_site( $gate, $special->enabled( ... ) ),
				'technical'        => self::read_in_site( $gate, static fn (): bool => $technical->store->enabled() ),
				...self::read_in_site( $gate, $families->enabled( ... ) ),
			)
		);

		$registry['modules'] = $modules;

		// The route the shared head callbacks use to reach THIS graph: its own head output and its own registry (only the two routed modules are ever activated through it), under its own gate.
		$head_route = new HeadRoute( $head, $modules, $gate, $head_bindings_ready );

		// The route the shared schema callbacks use to reach THIS graph: its own schema head output, its own entry shortcode and its own registry (only the "schema" module is ever activated through it), under its own gate.
		$schema_route = new SchemaRoute( $schema, $schema_entry, $modules, $gate, $schema_bindings_ready );

		// The route the shared sitemap callbacks use to reach THIS graph: its own XML output, HTML output and plan keeper (pinned above) and its own registry (only the "sitemap" module is ever activated through it), under its own gate.
		$sitemap_route = new SitemapRoute( $sitemap, $html, $plans, $modules, $gate, $sitemap_bindings_ready );

		// The route the shared special sitemap callbacks use to reach THIS graph: its own news, video and podcast output, its own discovery and its own registry (only the "special-sitemaps" module is ever activated through it), under its own gate.
		$special_route = new SpecialSitemapsRoute( $special, $modules, $gate, $special_bindings_ready );

		// The route the shared shop robots callback uses to reach THIS graph: its own PageRobots (the very object built above, never a new one), under its own gate. No registry is involved and nothing is activated through it.
		$commerce_route = new CommerceRobotsRoute( $commerce_robots, $gate, $commerce_robots_bindings_ready );

		// The route the shared shop schema callbacks use to reach THIS graph: its own ProductSchemaOutput (the very object built above, which shares this graph's CompositionState, never a new one), under its own gate. No registry is involved and nothing is activated through it.
		$commerce_schema_route = new CommerceSchemaRoute( $commerce_schema, $gate, $commerce_schema_bindings_ready );

		// The registration of this graph, kept dormant: it is exactly what boot() always registered after it published the instance, in the same order and over the very same objects, and it runs only when
		// the graph's registration is asked for (see register_graph()). Making the closure registers nothing, builds no panel and publishes nothing.
		$register = static function () use (
			$settings,
			$tracker,
			$propagator,
			$notfound_settings,
			$meta_registration,
			$portability,
			$multilingual,
			$multilingual_module,
			$modules,
			$head,
			$schema,
			$presentation,
			$special,
			$gate,
			$inspector,
			$page_defaults,
			$stamps,
			$plans,
			$analysis,
			$analysis_gates,
			$google,
			$rank,
			$post_meta,
			$term_meta,
			$support,
			$access,
			$migration,
			$images,
			$contexts,
			$schema_management,
			$handles,
			$technical,
			$crawler,
			$families,
			$rules_management,
			$can_rules,
			$notfound_management,
			$local_locations,
			$local_prefs,
			$local_management,
			$can_local,
			$commerce_prefs,
			$commerce_deps,
			$commerce_sources,
			$commerce_pages,
			$commerce_inventory,
			$commerce_management,
			$policy,
			$connections,
			$can_connect,
			$indexnow,
			$mcp_prefs,
			$mcp_audit,
			$mcp,
			$diagnostics,
			$acf
		): void {
			$settings->register();

			// A base service, whatever the sitemap switch says: it keeps the modification record of published posts in step with their meaningful changes, so that a
			// switch that is turned on later does not publish a stale lastmod. It only hooks (see the class comment); it outputs nothing.
			$tracker->register();

			// The page cache purger: collects the SEO rows a request changed without a post save and purges the cache plugins once on shutdown. It only hooks, and only for the product's own rows.
			Purger::register();

			// The propagation of schema changes: its events (a post that got or lost a term a template depends on, a term that is about to be deleted, a change of the schema switch) are hooked on every
			// request, because any of them can come from any request, and what they watch is decided by the stored library and switch when one arrives; its tick is added to the shared event of the queue.
			// Neither creates work: a task exists only after an event announced one.
			$propagator->register();

			( new PropagationEvents( $propagator ) )->register();

			$notfound_settings->register();
			$meta_registration->register();

			// The listeners of the portability family, a base service whatever any switch says: the recorder of the field revisions and the skip filters of the core export are registered
			// exactly once, by the first successful write or the first row of an export (the trampolines added here build nothing before that), early enough for the editor, the REST fields, the
			// MCP tools and every service that fires the actions of the SEO documents. A multisite network gets none of them.
			$portability->register();

			// The listeners that keep the remembered plans of the languages current, a base service that does not depend on the sitemap switch or on the registry: only the stored switch of the
			// multilingual preferences decides (off, missing, unreadable or of a newer version: nothing is hooked). While it is on the listeners are registered even if no provider is loaded yet;
			// the module itself asks the provider when an action fires and does nothing unless Polylang is the one in use. No provider is asked here.
			if ( $multilingual->enabled() ) {
				$multilingual_module->register();
			}

			// The ONE set of head callbacks of the request (title, robots, metadata, social and the markers of the head passes), installed before any module registers so that the routed modules find it: its
			// resolver asks for the graph of the site that WordPress is on when a callback runs, not for this graph. A second graph registered later finds the same instance and adds nothing.
			if ( null === self::$head_hooks ) {
				self::$head_hooks = new HeadHooks( static fn (): HeadRoute => self::current()->head_route() );
			}

			self::$head_hooks->register();

			// The ONE set of schema callbacks of the request (the JSON-LD script of the head at priority 3 and the advanced entry shortcode), installed beside the head callbacks and before any module registers so that the routed
			// "schema" module finds it: its resolver asks for the graph of the site that WordPress is on when a callback runs, not for this graph. The shortcode is reserved here even when this graph's schema module is off
			// (an inert reservation: with the module off every callback gives an empty own output), so that the graph of a later site whose module is on is served by the same callbacks. A second graph registered later finds the
			// same instance and adds nothing.
			if ( null === self::$schema_hooks ) {
				self::$schema_hooks = new SchemaHooks( static fn (): SchemaRoute => self::current()->schema_route() );
			}

			self::$schema_hooks->register();

			// The ONE set of sitemap callbacks of the request (the XML request at template_redirect priority 0, the core sitemap switch, the robots.txt line, the nine plan invalidation meta hooks and the HTML shortcode),
			// installed beside the others and before any module registers so that the routed "sitemap" module finds it: its resolver asks for the graph of the site that WordPress is on when a callback runs, not for this
			// graph. All twelve bindings are reserved here even when this graph's sitemap module is off (an inert reservation: with the module off every callback gives the incoming value or nothing), so that the graph of a
			// later site whose module is on is served by the same callbacks. The HTML shortcode is reserved by the same object only if nobody else holds the tag (a foreign handler stays and does not disable any of the twelve
			// bindings, which are independent of the shortcode; this reservation replaces the former standalone reservation of the HtmlOutput of this graph). A second graph registered later finds the same instance and adds nothing.
			if ( null === self::$sitemap_hooks ) {
				self::$sitemap_hooks = new SitemapHooks( static fn (): SitemapRoute => self::current()->sitemap_route() );
			}

			self::$sitemap_hooks->register();

			// The ONE set of special sitemap callbacks of the request (the news, video and podcast request at template_redirect priority 0 and the robots.txt lines of the special indexes), installed beside the sitemap
			// callbacks and before any module registers so that the routed "special-sitemaps" module finds it: its resolver asks for the graph of the site that WordPress is on when a callback runs, not for this graph. Both
			// bindings are reserved here even when this graph's module is off (an inert reservation: with the module off every callback gives the incoming value or nothing), so that the graph of a later site whose module is on
			// is served by the same callbacks; the locations the generic index and the diagnostics ask for go through the same instance. A second graph registered later finds the same instance and adds nothing.
			if ( null === self::$special_hooks ) {
				self::$special_hooks = new SpecialSitemapsHooks( static fn (): SpecialSitemapsRoute => self::current()->special_sitemaps_route() );
			}

			self::$special_hooks->register();

			// The ONE shop robots callback of the request (wp_robots at priority 101, one accepted argument), installed beside the others and before the modules boot. It is reserved here even when this graph's commerce
			// switch is off (an inert reservation: PageRobots checks its own switch and the shared indexing policy on every call), so that the graph of a later site whose switch is on is served by the same callback; the commerce
			// module of this graph is made not to register its own robots filter. Its resolver asks for the graph of the site that WordPress is on when the callback runs. The change hooks are NOT routed by this: they
			// stay registered by the commerce module of the first graph only. A second graph registered later finds the same instance and adds nothing.
			if ( null === self::$commerce_robots_hooks ) {
				self::$commerce_robots_hooks = new CommerceRobotsHooks( static fn (): CommerceRobotsRoute => self::current()->commerce_robots_route() );
			}

			self::$commerce_robots_hooks->register();

			// The ONE set of shop schema callbacks of the request (the Product script at wp_head priority 4 and the three replacement filters woocommerce_structured_data_product, woocommerce_structured_data_review and
			// edd_generate_download_structured_data at priority PHP_INT_MAX with two accepted arguments), installed beside the others and before the modules boot. All four are reserved here even when this graph's commerce
			// switch is off (an inert reservation: the ProductSchemaOutput checks its own switches and the shared schema switch on every call), so that the graph of a later site whose switch is on is served by the same
			// callbacks; the commerce module of this graph is made not to register the standalone ones. Its resolver asks for the graph of the site that WordPress is on when a callback runs, and every graph's output shares that
			// graph's CompositionState. The change hooks are NOT routed by this: they stay registered by the commerce module of the first graph only. A second graph registered later finds the same instance and adds nothing.
			if ( null === self::$commerce_schema_hooks ) {
				self::$commerce_schema_hooks = new CommerceSchemaHooks( static fn (): CommerceSchemaRoute => self::current()->commerce_schema_route() );
			}

			self::$commerce_schema_hooks->register();

			$modules->boot();

			// The bridge to the official AMP plugin's Reader templates, built with the very head and schema outputs above and the same settings repository: it
			// adds no module and no switch, and decides again from the live state in every callback. Without the AMP plugin (no amp_is_request()) register()
			// hooks nothing, probes nothing, reads nothing and loads no asset.
			( new AmpBridge( $settings, $head, $schema ) )->register();

			// The bridge to the Web Stories plugin's two DOM sanitizer stages (its own pipeline and the official AMP plugin's), built with the same settings repository, the very head output above (its
			// resolution is the one decision no module switch changes) and the one shared projection service: it adds no module and no switch, and the presentation module's switch plays no part. register() hooks one "plugins_loaded" callback (the plugin may load after this one) that looks
			// at one constant; without the Web Stories plugin nothing else is hooked, read or probed, and the two sanitizer classes are never loaded (their parent classes belong to the plugins).
			( new WebStoriesBridge( $settings, $head, $presentation->projection() ) )->register();

			// The WP-CLI commands ("wp magnero-seo ..."), hooked once and only in a genuine WP-CLI run. The cheap constant test comes first so that a web request, an MCP call or a cron
			// run does not even load the registrar; available() is the real rule (the constant, the command line interface of PHP, no HTTP request method and the class of WP-CLI). It is
			// hooked here, after the registry booted, and the registrar adds its commands on the WP-CLI action "cli_init" (at once if that action already ran). Every argument is an object made
			// above or a closure that a command calls only when it runs, so registering resolves no service, reads nothing, queues nothing and starts no job: the sitemap sources, the plan
			// keeper, the analysis factory with its gates and the portability closure are the very ones the outputs, the screens and the MCP tools use (the closure is null on a multisite
			// network, where the commands answer "unavailable"). The acting user is the one WP-CLI sets from --user and the site is the one it loaded: nothing here picks a user or a site.
			if ( defined( 'WP_CLI' ) && true === constant( 'WP_CLI' ) && CliRegistrar::available() ) {
				CliRegistrar::for_site(
					$gate,
					static fn (): Settings => $settings->get(),
					static fn (): array => $modules->status(),
					$inspector,
					static fn ( Settings $current ): iterable => self::sitemap_sources( $current, null, $page_defaults, $stamps ),
					$plans,
					static fn (): AnalysisFactory => $analysis,
					$analysis_gates,
					$portability->mcp() ?? static fn (): ?PortabilityServices => null
				)->hook();
			}

			// The callbacks of the queue's cron event and of the event of one post: they create no work (see above) and no event is scheduled by a page view.
			$analysis->register_cron();

			// The listeners of the re-analysis on save (a save of a post, a change of the meta rows the analysis depends on, the save hooks of Elementor) and of the link cleanup (a post that stops
			// being published, a post that is deleted), on EVERY request because a save can come from any of them (the editor, the REST API, an import, a command). They only hook closures that build
			// nothing: the ones that ask for an analysis read the stored policy first and do nothing while it does not allow an automatic analysis, which is the default, and then only ask for a
			// deferred, bounded event of one post for the signed-in person (see PostEvents). The cleanup asks no policy and renders nothing.
			$analysis->register_events();

			// The ONE callback of the cron hook of the Google tools, on every request: it only adds a hook. No event is scheduled, nothing is read and the facade is not built until the event fires, and then the
			// run asks the rights of the person each job was made by (nobody is substituted for the cron run, which has no current person).
			$google->register_cron();

			// The rank tracker's cron callback and its two listeners of the watchlist (a keyword added or removed), on every request: three hooks and nothing else (no row read, no event scheduled, nothing built).
			$rank->register();

			// The account connection (pairing with a Magnero account and the signed license): ONLY its two hooks, on every request: the public proof route of the pairing (it signs the saved challenge of this
			// site's own pending pairing and nothing else) and the callback of the renewal event. Registering reads no option, builds nothing and sends nothing; the service is made by the first request that reaches
			// a hook, so a page view never reads or writes the connection and never calls the platform. Its form targets are the ones of the setup guide, hooked below on admin requests only.
			$platform = new PlatformServices( $gate->closure( Permission::SETTINGS ) );

			$platform->register();

			// The updates of the plugin from the platform (the Update URI of the plugin header): ONLY three filters, on every request because WordPress checks for updates in the admin, in WP-Cron and in WP-CLI. Registering reads
			// no option, builds nothing and sends nothing; the platform is asked only when WordPress runs the update check or the details dialog, and a downloaded package is verified by signature before it is installed.
			// The WordPress.org package is built without the updater (the directory forbids self-updates), so a missing class means no registration at all; the autoloader returns quietly for a class whose file is absent.
			if ( class_exists( PluginUpdater::class ) ) {
				PluginUpdater::register( dirname( __DIR__ ) . '/magnero-seo.php' );
			}

			// The compatibility declaration for WooCommerce (high-performance order storage): ONE hook on WooCommerce's own before_woocommerce_init, on every request and whatever the commerce switch says, because it
			// is a statement about the whole plugin. Nothing happens unless WooCommerce is active and asks.
			( new WooCompatibility( dirname( __DIR__ ) . '/magnero-seo.php' ) )->register();

			// Link editing's one front end hook, the output-time linking: it changes what is sent to a visitor and never what is stored, and it does nothing unless its owner
			// switched it on in the saved rules (off by default, so a page view reads at most the one row of the rules, never writes, schedules or scans).
			$analysis->register_render();

			( new RestController( $settings, $post_meta, $term_meta, $support, $access, $inspector, $migration, $modules, $images, $contexts ) )->register();

			// The sidebar of the block editor (Magnero SEO in the toolbar of the post editor): ONE route ("editor/{id}") and the editor assets, over the very objects above and the two handles of the advanced schema
			// and the technical module. It is registered on every request (a REST request is not an admin request) and only hooks: the service behind the route is built by the first request that reaches it, and
			// the three classic boxes it replaces only ask it, in the block editor, whether its assets were really enqueued (see Editor\EditorComposition).
			EditorComposition::for_site( $settings, $post_meta, $support, $access, $analysis, $schema_management, $handles['technical'], $modules )->register();

			// The "Google index" surfaces: two routes and the script of the box of the block editor (the last stored URL Inspection verdict of the post, with "Inspect now"), hooked on every request like the sidebar, and
			// (below, on admin requests) the sortable column of the post lists. Both read the stored inspection results through the Google tools services (built only when a surface needs them) and ask Google nothing by themselves.
			$index_status = IndexStatusComposition::for_site( $google, $support, $access );

			$index_status->register();

			// The adapter behind the switches in the headers of the technical, link checker, news, video and podcast cards of the overview: ONE route (GET and PATCH of "module-switches") over the very
			// management services of those modules (the three handles above, the objects their screens and tools use), so it holds no flag of its own and cannot disagree with them. Registering only hooks the
			// route; it reads nothing and starts nothing, and the services are asked (and built) only when an administrator's request reaches the route or the overview is printed.
			$module_control = new ModuleControl(
				$technical->mcp(),
				$crawler->mcp(),
				$special->mcp(),
				null,
				$families->control( FamilyComposition::AI ),
				$families->control( FamilyComposition::AI_VISIBILITY ),
				$families->control( FamilyComposition::NOTIFICATIONS ),
				$families->control( FamilyComposition::TRACKING ),
				static fn (): NotFoundManagement => $notfound_management->get(),
				static fn (): LocationManagement => $local_management->get(),
				static fn (): CommerceManagement => $commerce_management->get(),
				static fn (): McpPrefsStore => $mcp_prefs,
				$gate->closure( Permission::SECRETS ),
				static fn () => $indexnow->get()->management,
				$diagnostics->mcp(),
				$presentation->mcp()
			);

			$module_control->register();

			// The tools that write a setting tell the client when that setting belongs to a module that is switched off (the answer gets "module_off" and "warnings"): the one reader of the state of a module is the
			// adapter of the overview, and the four modules of the settings document are read from that document. A state that cannot be known (no right, an unusable row) is "unknown", never "off".
			McpModuleOff::provide(
				static function ( string $module ) use ( $module_control, $settings ): ?bool {
					if ( in_array( $module, ModuleControl::FAMILIES, true ) ) {
						$state = $module_control->state_of( $module );

						return in_array( $state['status'], array( 'forbidden', 'unavailable', 'blocked' ), true ) ? null : $state['enabled'];
					}

					$document = $settings->fresh()['settings'] ?? null;

					if ( ! $document instanceof Settings ) {
						return null;
					}

					return match ( $module ) {
						'metadata' => $document->metadata_enabled(),
						'social' => $document->social_enabled(),
						'schema' => $document->schema_enabled(),
						'sitemap' => $document->sitemap_enabled(),
						'redirects' => $document->redirects_enabled(),
						default => null,
					};
				}
			);

			if ( is_admin() ) {
				// WordPress does not run the activation hook on an update: the marker of the schema is checked here instead.
				add_action( 'admin_init', array( self::class, 'check_schema' ) );

				// The management service and the panel of one screen are given the same closure of the same permission (the handles above), so the form and the service
				// ask the gate the same question: the rules and the 404 log follow the redirects permission, the locations and the shop settings the local one.
				$rules = $rules_management->get();

				// The redirect rule file layer is given the same lazy facade resolver the tools and the Data screen use (null on a multisite network, where there is no child and the rules
				// work as before). Building the child reads nothing: it asks the facade only when the Redirects screen prints or one of its own forms is posted.
				$csv_services   = $portability->mcp();
				$redirect_panel = new RedirectPanel( $rules, $can_rules, null === $csv_services ? null : new RedirectCsvPanel( $csv_services ) );
				$notfound_panel = new NotFoundPanel( $notfound_management->get(), null, $can_rules );

				$local_panel = new LocalPanel( $local_locations, $local_prefs, $settings, $inspector, $modules, $local_management->get(), $can_local );

				$commerce_panel = new CommercePanel( $commerce_prefs, $commerce_deps, $commerce_sources, $commerce_pages, $commerce_inventory->get(), $settings, $inspector, $modules, $commerce_management->get(), $can_local, ( new AdminAssets( dirname( __DIR__ ) . '/magnero-seo.php', MAGNERO_SEO_VERSION ) )->enqueue_commerce_editor( ... ) );

				// The policy and the setup guide: administrators only (the permissions of the policy and of the site settings), and the guide changes the
				// settings only through the settings repository.
				$roles_panel = new RolesPanel( new Administration( $policy, $gate->closure( Permission::POLICY ) ), $gate );

				// The preflight of the guide reads the title and the theme logo of this site; its Google status reads the snapshot of the one connections facade, only when the screen prints it (nothing is sent).
				// The Google step of the wizard works over the same lazy connections facade as the Connections screen (no second OAuth flow or token store): nothing of it is built until the step is
				// printed or one of its forms is posted, and Google's callback hands a consent back to it only when the consumed record names the wizard.
				// The optional Magnero service step offers the connection of the site to the online service; no step of the guide and no SEO feature depends on it or on a plan.
				$platform_service = static fn (): PlatformService => $platform->service();

				// The third choice of the report source of the step ("Verification codes") prints the very forms of the technical panel (the codes) and of the visitor measurement panel (the GA4 ID), asked for only when the step is
				// printed: the panels are made further below (by then the variables hold them), so no second owner, form target or storage exists for either value.
				$technical_panel = null;
				$family_panels   = null;
				$codes_section   = new CodesSection(
					static function () use ( &$technical_panel ): ?TechnicalPanel {
						return $technical_panel;
					},
					static function () use ( &$family_panels ): ?TrackingPanel {
						return $family_panels['tracking'] ?? null;
					}
				);

				$google_step = new GoogleStep( static fn (): ConnectionServices => $connections->get(), $gate, null, null, $codes_section );
				$setup_panel = new SetupPanel( new Guide( new ProgressStore(), new RepositoryPort( $settings ), $gate->closure( Permission::SETTINGS ), null, null, Guide::local_facts( ... ) ), $inspector, $gate, static fn (): ?array => $connections->get()->management->snapshot(), null, $google_step, new PlatformConnectionPanel( $platform_service ) );

				$redirect_panel->register();
				$notfound_panel->register();
				$local_panel->register();
				$commerce_panel->register();
				$roles_panel->register();
				$setup_panel->register();

				// The form targets of the three analysis panels (their services and panels come from the factory), and the connections and the analytics: built only
				// here, on an admin request (or by a transport that asks connections() after its own permission check), never on the front end. The connections are
				// administrator work in every handler (the connections permission is never granted); the reports follow the reports permission through the closure
				// that the report service asks.
				$analysis->register_admin();

				// The AI sections and the notifications are tabs of the Connections screen, and the visitor measurement is a section of the Analytics screen: each over the very services the tools and the switches of the
				// overview use, with the connections permission (administrators only) as its capability. Their form targets are hooked on every admin request, whatever the switches say, because the switch is a control of
				// the section itself; nothing prints, sends or schedules until a person submits a form of one of them.
				$family_panels = $families->panels();

				$connection_services = $connections->get();
				// The card of the report source takes the broker management of the very same facade and the same connections permission (no second services, state or token factory); it exists only when the facade has the broker parts.
				// The one-click Google connection (its form target and its return handler are hooked with the card's) takes the same graph's broker parts and the same connections permission.
				// "Add this site to Search Console" saves the verification token through the technical panel's own owner of the verification codes (the panel exists by the time its form is handled, so the owner is asked only then).
				$site_owner   = static function () use ( &$technical_panel ): ?SiteCodeOwner {
					return $technical_panel?->code_owner();
				};
				$site_panel   = null === $connection_services->broker?->site ? null : new BrokerSitePanel( $connection_services->broker->site, $can_connect, $site_owner );
				$link_panel   = null === $connection_services->broker?->linking ? null : new BrokerLinkPanel( $connection_services->broker->linking, $can_connect, null, $site_panel );
				$broker_panel = null === $connection_services->broker ? null : new BrokerConnectionPanel( $connection_services->broker->management, $can_connect, $link_panel );
				// The manual setup card prints the verification form of the technical panel and the GA4 target form of the visitor measurement panel: the very panels whose form targets are hooked in this method, so
				// each value keeps its one owner, form target, nonce, revision and service (no second storage). The technical panel is made further below, where the technical module (and its editor boxes) was always
				// hooked, so the card asks for it only when it is printed: by then the variable holds the panel.
				$manual_card       = new ManualSetupCard(
					static function () use ( &$technical_panel ): ?TechnicalPanel {
						return $technical_panel;
					},
					$family_panels['tracking'],
					null !== $broker_panel
				);
				$connections_panel = new ConnectionsPanel( $connection_services->management, $can_connect, new IndexNowPanel( $indexnow->get()->management, $can_connect ), $family_panels['ai'], $family_panels['notifications'], $google_step->callback_return( ... ), $broker_panel, $manual_card );
				// The "AdSense earnings" card of the Overview takes the same graph's central AdSense service (none when the central broker parts do not exist).
				$analytics_panel = new AnalyticsPanel( $connection_services->reports, null === $connection_services->broker?->adsense ? null : new AdsensePanel( $connection_services->broker->adsense ) );

				$connections_panel->register();
				$analytics_panel->register();
				// The "Google Search Console" row of the Sitemap screen (the submission of the sitemap index and the automatic one), over the same graph's broker parts and the connections right.
				( new SitemapGooglePanel( $connection_services->broker?->sitemaps, SitemapGooglePanel::address_from( $settings, $inspector ), $can_connect ) )->register();
				$family_panels['tracking']?->register();

				// The Google tools panel: its form target is hooked once, here, and it is printed by the Analytics screen below (the screen the reports permission opens), outside the settings form; its settings, key,
				// schedules and addresses are shown and accepted only for the connections permission. Null when the tools do not exist on this request (the screen then says why).
				$google_panel = $google->register_admin( $analytics_panel );

				// The daily positions of the watched keywords print inside the watchlist drawer of that panel (its action), for the reports permission, from the tracker's own stored series.
				$rank->register_admin( $gate->closure( Permission::REPORTS ), static fn (): string => $analytics_panel->screen_url() );

				// The MCP screen: the switches, the status of the adapter, the tools that are wired and the log of the changes. Administrators only (the secrets
				// permission, which no role holds); the services are only asked which parts are wired.
				$mcp_panel = new McpPanel( $mcp_prefs, $mcp_audit, $mcp, $gate->closure( Permission::SECRETS ) );

				$mcp_panel->register();

				// The advanced schema: the box of the typed entries in the editor and the template screen, both over the ONE management object the page output and the tools
				// use. They are hooked whatever the schema switch says (an editor may prepare entries while the module is off; nothing is printed until it is on).
				$schema_services = $schema_management->get();
				$schema_panel    = new SchemaPanel( $schema_services, $settings, $gate->closure( Permission::SETTINGS ) );

				( new SchemaEditor( $support, $schema_services, $settings ) )->register();
				$schema_panel->register();

				// The technical module, the link checker and the news, video and podcast outputs: the screens, the sections and the editor boxes are hooked on every admin request whatever the
				// switches say, so that the choices that switch a module on (and the data of a post or of an object) can be prepared while it is off. Each one is a form of its own that posts to
				// admin-post.php, outside the settings form, over the ONE management service that its tools use too; nothing on a screen runs until somebody submits a form of it.
				$technical_panel = $technical->register_admin();
				$crawler_panel   = $crawler->register_admin();
				$special_panel   = $special->register_admin();
				$links_panel     = $analysis->links_panel();

				// The diagnostics section replaces the card of the checks that are not run on the audit screen (AuditPanel::LIVE_ACTION); its form target is hooked on every admin request, whatever the
				// switch of the module says, because the switch is a control of the section itself. It prints nothing and sends nothing until the audit screen (or the general settings) is the page and a form is submitted.
				$diagnostics_panel = $diagnostics->register_admin();

				// The public SEO output: its form target is hooked on every admin request, whatever the master switch says (the switches are the controls of the screen itself), over the ONE management
				// service that the MCP tools use too. The screen prints only when it is the page and reads the stored settings and the state of the site; nothing is requested or rendered for it.
				$presentation_panel = $presentation->register_admin();

				// What prints the screens that have a panel of their own, called only for the screen that is the page: they read their own data. The link checker is a section of the links screen,
				// printed after the link and image scan and the link editing (its notices, forms and nonces are its own).
				$analytics_body = $google->body( $analytics_panel, $google_panel );
				$tracking_panel = $family_panels['tracking'];
				$bodies         = array(
					'content'          => $analysis->analysis_panel()->render( ... ),
					'links'            => static function () use ( $links_panel, $crawler_panel ): void {
						$links_panel->render();
						$crawler_panel->render();
					},
					'audit'            => $analysis->audit_panel()->render( ... ),
					'analytics'        => static function () use ( $analytics_body, $tracking_panel ): void {
						$analytics_body();
						$tracking_panel?->render();
					},
					'connections'      => $connections_panel->render( ... ),
					'mcp'              => $mcp_panel->render( ... ),
					'technical'        => $technical_panel->render( ... ),
					'special-sitemaps' => $special_panel->render( ... ),
					'presentation'     => $presentation_panel->render( ... ),
				);

				// The Data screen: the data check keeps its own form and its single registration; the controls of the portability family (import, the settings file, CSV, the bulk editor, the field
				// revisions and the journal of the operations) are handed to the same DataPanel, which hooks their form targets and prints them after the data check. They are built over the ONE facade
				// and are null on a multisite network or when the facade cannot be built; the screen then says which (unavailable()). Nothing runs until somebody submits one of their forms.
				$portability_panel = $portability->panel();
				$data              = new DataPanel( $migration, $portability_panel );

				$data->register();
				// The SEO columns, the row action and the bulk action of the post lists: over the same facade handle (built only when the list of a supported type opens), nothing on a multisite network.
				( new PostListIntegration( $support, $handles['portability'], $portability->supported() ) )->register();
				// The "Google index" column of the post lists (sortable): the last stored URL Inspection verdict of each post, for the reports permission, from one stored read per page.
				$index_status->register_admin();
				// The hidden SEO editor of the post list, the target of that row action and bulk action for a person who is not an administrator: no menu entry, the same facade handle, nothing on a multisite network.
				( new PostListEditor( $support, $handles['portability'], $portability->supported() ) )->register();
				// The general settings print forms of the technical module, the diagnostics and the llms.txt guide in their sections: the very panels registered above, so each form keeps its one form target.
				( new SettingsPage( $settings, $support, $inspector, $data, $modules, $redirect_panel, $notfound_panel, $local_panel, $commerce_panel, $gate, $roles_panel, $setup_panel, $bodies, $schema_panel, $portability->unavailable(), $module_control, null, $acf, $technical_panel, $diagnostics_panel, $family_panels['ai'] ) )->register();
				( new Metabox( $support, $access, $post_meta, $term_meta, $acf ) )->register();
			}
		};

		$registration = new BootRegistration( $register );

		// A graph is never handed out for a site that WordPress has already left.
		self::require_site( $gate );

		return new self( $settings, $post_meta, $term_meta, $support, $access, $inspector, $head, $meta_registration, $migration, $modules, $analysis, $gate, $handles, $connections, $registration, $head_route, $schema_route, $sitemap_route, $special_route, $commerce_route, $commerce_schema_route );
	}

	/**
	 * Runs the one registration of this graph (see boot()): the site is checked before the registration is taken and again after it returned. Neither check repairs anything: a registration that drifted off the site or threw
	 * is not retried and is not rolled back, the hooks it already added stay, and the graph does not claim that every module was registered. The fixed refusal says nothing but that the site is not the graph's.
	 *
	 * @throws LogicException When WordPress is not on the site of this graph before or after the registration.
	 */
	private function register_graph(): void {
		self::require_site( $this->gate );

		$this->registration->run();

		self::require_site( $this->gate );
	}

	/**
	 * Reads one value of the stored state and refuses the graph when WordPress is not on the site of the gate before the read or after it. It does not make the read atomic and does not see the context of what the
	 * read calls inside; it only keeps the NEXT explicit read from running on another site.
	 *
	 * @template T
	 *
	 * @param Gate    $gate The gate of the graph that is being composed.
	 * @param Closure $read The read.
	 * @return mixed
	 *
	 * @phpstan-param Closure(): T $read
	 * @phpstan-return T
	 *
	 * @throws LogicException When the gate is not usable on the current site.
	 */
	private static function read_in_site( Gate $gate, Closure $read ): mixed {
		self::require_site( $gate );

		$value = $read();

		self::require_site( $gate );

		return $value;
	}

	/**
	 * Refuses a gate that is not bound to the current site.
	 *
	 * @param Gate $gate The gate of the graph that is being composed or registered.
	 *
	 * @throws LogicException When the gate is not bound or WordPress is not on its site.
	 */
	private static function require_site( Gate $gate ): void {
		if ( ! $gate->is_bound() || ! $gate->in_site() ) {
			throw new LogicException( 'The site composition is unavailable.' );
		}
	}

	/**
	 * The booted instance, or null before boot().
	 */
	public static function instance(): ?self {
		return self::$instance;
	}

	/**
	 * The services of the connections and of the analytics reports, built on the first call and kept: the facade of the optional services (the encrypted
	 * vault, the Google client, the report service). Nothing hooks anything here and nothing is read or requested by building it, but it is built only by
	 * who needs it: the admin screens and, later, a transport (an MCP tool) that has checked its caller's permission BEFORE asking. Asking is not
	 * permission: every operation of the facade still asks its own closure (the connections permission, which no role holds but an administrator, and
	 * the reports permission for the reports), and no front end request ever builds it. The queue and the analysis are reached through
	 * the property "analysis" the same way: a transport changes anything only through AnalysisFactory::actions(), never through the internal services.
	 */
	public function connections(): ConnectionServices {
		return $this->connections->get();
	}

	/**
	 * The management service of the redirect rules, built on the first call and kept (the admin screen uses this same object). Building it reads and hooks nothing;
	 * every operation of it asks the redirects permission through the closure it was built with.
	 */
	public function redirects(): RedirectsManagement {
		return $this->handles['redirects']->get();
	}

	/**
	 * The management service of the 404 log, built on the first call and kept; every operation asks the redirects permission.
	 */
	public function notfound(): NotFoundManagement {
		return $this->handles['notfound']->get();
	}

	/**
	 * The management service of the business locations, built on the first call and kept; every operation asks the local permission.
	 */
	public function local(): LocationManagement {
		return $this->handles['local']->get();
	}

	/**
	 * The management service of the shop settings, built on the first call and kept; every operation asks the local permission.
	 */
	public function commerce(): CommerceManagement {
		return $this->handles['commerce']->get();
	}

	/**
	 * The IndexNow services, built on the first call and kept (the admin section, the module and the tools share this one object). Building them reads
	 * and hooks nothing; every operation of the management asks the connections permission through the closure it was built with.
	 */
	public function indexnow(): IndexNowServices {
		return $this->handles['indexnow']->get();
	}

	/**
	 * The services of the advanced schema (the entries of a post and the template library), built on the first call and kept: the editor box, the template screen
	 * and the tools share this one object, which is the one the page output was built over. Building it reads and hooks nothing; every operation of it asks the
	 * rights it was built with (the settings permission for the templates, the content permission and the WordPress right on the post for a post).
	 */
	public function schema(): SchemaManagement {
		return $this->handles['schema']->get();
	}

	/**
	 * The management of the technical module (the site settings and the advanced robots directives of a post or a term), built on the first call and kept: the screen, the editor boxes and the
	 * tools share this one object. Building it reads and hooks nothing; every operation of it asks the rights it was built with (the settings permission for the site, the content permission and
	 * the WordPress right on the object for a post or a term, an administrator for the verification codes).
	 */
	public function technical(): TechnicalManagement {
		return $this->handles['technical']->get();
	}

	/**
	 * The management of the link checker, built on the first call and kept: its section of the links screen, its queue and the tools share this one object. Building it reads, schedules and sends
	 * nothing; every operation of it asks who is asking.
	 */
	public function crawler(): CrawlerManagement {
		return $this->handles['crawler']->get();
	}

	/**
	 * The management of the news sitemap, the video sitemap and the podcast feed, built on the first call and kept: the screen, the box of the post editor and the tools share this one object.
	 * Building it reads and hooks nothing; every operation of it asks the rights it was built with, and reading its status publishes and sends nothing.
	 */
	public function special_sitemaps(): SpecialManagement {
		return $this->handles['special']->get();
	}

	/**
	 * The management of the diagnostics (the virtual robots.txt rules, the served-output checks, the live HTTP phase of the audit and the visible breadcrumb), built on the first call and kept: its
	 * section of the audit screen and the tools share this one object. Building it reads, schedules and sends nothing; every operation of it asks who is asking.
	 */
	public function diagnostics(): DiagnosticsManagement {
		return $this->handles['diagnostics']->get();
	}

	/**
	 * The management of the public SEO output (its four switches, its status and the projection of an address, a post or a term), built on the first call and kept: its screen and the tools share this
	 * one object. Building it reads, writes, hooks and requests nothing; every operation of it asks the rights it was built with (the settings permission, or the right on the post or term for a preview).
	 */
	public function presentation(): PresentationManagement {
		return $this->handles['presentation']->get();
	}

	/**
	 * The facade of the portability family (imports from other SEO plugins, the settings file, CSV, the bulk editor, the field revisions and the journal of their operations), built on the first call and kept:
	 * the Data screen, the revision recorder and the MCP tools share this one object. Building it reads, writes, hooks and schedules nothing (it is object construction); every method of it asks the rights of the
	 * user it is given, and a multisite network is refused by the Data screen and by the tools (see PortabilityComposition), not by this accessor.
	 */
	public function portability(): PortabilityServices {
		return $this->handles['portability']->get();
	}

	/**
	 * Activation hook: creates, repairs and verifies the redirect and 404 tables of this site. Never throws and
	 * never aborts the activation: whether it worked is in schema_result() and in the action that was fired.
	 *
	 * @param bool $network_wide Whether the plugin is activated for a whole network (WordPress passes it).
	 */
	public static function activate( bool $network_wide = false ): void {
		self::ensure_schema( self::CONTEXT_ACTIVATION, $network_wide || is_multisite() );
	}

	/**
	 * Deactivation hook: clears every scheduled event of the product, by exact hook name and with any arguments (the cleanup of the 404 log, the
	 * queue tick and the analysis of one post: CronHooks asks WordPress to remove the hooks as a whole and reads the stored schedule back, so an event
	 * that has arguments cannot hide), so that a plugin that is switched off, and perhaps deleted without its data, leaves no event behind that
	 * nothing answers. It changes no setting, keeps every row, table, job and result and never throws; nothing schedules an event again until the
	 * plugin is active and somebody with permission (or the 404 switch) asks for one. The hooks that could not be cleared are kept for
	 * deactivation_result() (the native lifecycle fixture reads it).
	 */
	public static function deactivate( bool $network_wide = false ): void {
		$cron     = new CronHooks();
		$hooks    = OwnedData::registry()['cron_events'];
		$problems = $cron->clear( $hooks );

		// A network deactivation switches the plugin off on every site, and every site has its own schedule: clear the others too, over at most DEACTIVATION_SITES sites (a bounded read, never an unbounded loop).
		if ( $network_wide && is_multisite() ) {
			$current = get_current_blog_id();
			$sites   = get_sites(
				array(
					'fields'        => 'ids',
					'number'        => self::DEACTIVATION_SITES,
					'no_found_rows' => true,
				)
			);

			foreach ( is_array( $sites ) ? $sites : array() as $site_id ) {
				$id = (int) $site_id;

				if ( $id < 1 || $id === $current ) {
					continue;
				}

				switch_to_blog( $id );

				try {
					$problems = array_merge( $problems, $cron->clear( $hooks ) );
				} finally {
					restore_current_blog();
				}
			}
		}

		self::$deactivation_problems = $problems;
	}

	/**
	 * The hooks that still had an event after the last deactivation of this request, each with the reason; empty when every hook was gone.
	 *
	 * @return array<string, string>
	 */
	public static function deactivation_result(): array {
		return self::$deactivation_problems;
	}

	/**
	 * Hook of admin_init: the bounded schema check that stands in for the activation hook on a plugin update. Only
	 * a user who may activate plugins starts it, never an AJAX call.
	 */
	public static function check_schema(): void {
		if ( wp_doing_ajax() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		self::ensure_schema( self::CONTEXT_UPGRADE, is_multisite() );
	}

	/**
	 * The report of the last schema pass of this request, null while none ran.
	 *
	 * @return array{context: string, status: string, reason: string, marker: string, changes: list<string>, problems: list<string>, observations: list<string>}|null
	 */
	public static function schema_result(): ?array {
		return self::$schema_report;
	}

	/**
	 * What one schema pass does and reports, with the two things it needs from outside as closures so the policy
	 * stands on its own.
	 *
	 * - multisite: nothing is created, the installer is not asked ("skipped", reason "multisite_unsupported").
	 * - upgrade context: the marker is read first; a current marker ends the pass ("current"), no installer call.
	 * - otherwise the installer runs once, whatever the marker says: it refuses a newer or unreadable marker without
	 *   a change, creates what is missing, reads everything back and records the marker only then. The installer's
	 *   status is the report's status; only "verified" means the tables are as declared.
	 * - an exception of either closure ends the pass as "failed" (reason "exception") without its message.
	 *
	 * @param string  $context      CONTEXT_ACTIVATION or CONTEXT_UPGRADE.
	 * @param bool    $multisite    Whether tables must not be created (multisite or network activation).
	 * @param Closure $marker_state Answers the marker state (a Checkpoint STATE_* value).
	 * @param Closure $install      Runs the installer and answers its SchemaResult.
	 * @return array{context: string, status: string, reason: string, marker: string, changes: list<string>, problems: list<string>, observations: list<string>}
	 */
	public static function schema_report( string $context, bool $multisite, Closure $marker_state, Closure $install ): array {
		$report = array(
			'context'      => $context,
			'status'       => self::SCHEMA_SKIPPED,
			'reason'       => 'multisite_unsupported',
			'marker'       => '',
			'changes'      => array(),
			'problems'     => array(),
			'observations' => array(),
		);

		if ( $multisite ) {
			return $report;
		}

		$report['reason'] = '';

		try {
			if ( self::CONTEXT_UPGRADE === $context ) {
				$state = $marker_state();

				if ( Checkpoint::STATE_CURRENT === $state ) {
					$report['status'] = self::SCHEMA_CURRENT;
					$report['marker'] = $state;

					return $report;
				}
			}

			$result = $install();
		} catch ( Throwable ) {
			$report['status'] = self::SCHEMA_FAILED;
			$report['reason'] = 'exception';

			return $report;
		}

		if ( ! $result instanceof SchemaResult ) {
			$report['status'] = self::SCHEMA_FAILED;
			$report['reason'] = 'no_result';

			return $report;
		}

		return array_merge( array( 'context' => $context ), $result->to_array(), array( 'reason' => '' ) );
	}

	/**
	 * Runs one schema pass for the current site and makes its outcome observable.
	 *
	 * @param string $context   CONTEXT_ACTIVATION or CONTEXT_UPGRADE.
	 * @param bool   $multisite Whether tables must not be created.
	 * @return array{context: string, status: string, reason: string, marker: string, changes: list<string>, problems: list<string>, observations: list<string>}
	 */
	private static function ensure_schema( string $context, bool $multisite ): array {
		$store  = new SchemaVersionStore();
		$report = self::schema_report(
			$context,
			$multisite,
			static fn (): string => $store->state(),
			static fn (): SchemaResult => SchemaInstaller::for_current_site()->install()
		);

		self::$schema_report = $report;

		$quiet = self::SCHEMA_CURRENT === $report['status'] || ( self::CONTEXT_UPGRADE === $context && self::SCHEMA_SKIPPED === $report['status'] );

		if ( ! $quiet ) {
			/**
			 * Fires after a schema pass of the redirect and 404 tables, with its report: context, status, reason,
			 * the marker state before the pass and the codes of what changed, what is not as declared and what was
			 * observed. Codes only: no SQL, no database message, no stored value. Only the status "verified" means
			 * the tables were read back as declared.
			 *
			 * @param array{context: string, status: string, reason: string, marker: string, changes: list<string>, problems: list<string>, observations: list<string>} $report
			 */
			do_action( 'magneroseo_redirect_schema_result', $report );
		}

		$failed = ! $quiet && ! in_array( $report['status'], array( SchemaResult::VERIFIED, self::SCHEMA_SKIPPED ), true );

		if ( $failed && self::CONTEXT_UPGRADE === $context ) {
			$codes = array_merge( array( $report['status'] ), '' === $report['reason'] ? array() : array( $report['reason'] ), $report['problems'] );
			$list = implode( ', ', $codes );

			add_action(
				'admin_notices',
				static function () use ( $list ): void {
					/* translators: %s: the status codes of the failed pass, separated by commas */
					echo '<div class="notice notice-error"><p>' . esc_html( sprintf( __( 'Magnero SEO could not finish preparing its redirect and 404 tables (%s). They are not ready; nothing was removed or overwritten, and the next admin page load tries again.', 'magnero-seo' ), $list ) ) . '</p></div>';
				}
			);
		}

		return $report;
	}

	/**
	 * The propagation of schema changes that is in its box, null while it is not (the services that ask are built long after boot() put it there; a service built without it simply has none).
	 *
	 * @param ArrayObject $box The box the propagation is put in.
	 *
	 * @phpstan-param ArrayObject<string, Propagator> $box
	 */
	private static function propagator_of( ArrayObject $box ): ?Propagator {
		$propagator = $box['propagator'] ?? null;

		return $propagator instanceof Propagator ? $propagator : null;
	}

	/**
	 * The sources of the sitemaps, first one per registered viewable post type other than attachment, in the order of the
	 * type names, then one per registered viewable taxonomy, in the order of the taxonomy names. A type or taxonomy the
	 * shared sitemap choice turns off (false) gets none; whether the rest of it is listed (the default, the indexing choice,
	 * the exclusions) is decided by its source, so the noindex choice of a taxonomy is no reason to skip it here: one term can
	 * still override it. The source of the author archives comes last, and only while the author sitemap is chosen and the
	 * author archives are not noindex (UserSource decides who is listed; this only decides whether the source exists). Only
	 * objects are made: no query is sent, no option is read and no cache or hook is touched while the list is walked.
	 *
	 * The optional observer of the labels is handed to every source as it is (the HTML sitemap learns the label of each entry it
	 * shows from it); without it, which is what the XML output calls, the sources are built exactly as they always were.
	 *
	 * The optional page defaults (the shop's cart, checkout and account pages that are noindex by default) are handed to every post source, which asks
	 * them by the post ID while it judges a post; without them the post sources are built exactly as they always were.
	 *
	 * The optional reader of the modification records (ModificationStore) is handed to every post source: the lastmod of an entry is then the date
	 * of the last meaningful change of the post when the product has seen one, else the modification time WordPress keeps. Only the XML output gives
	 * it; without it, which is what the HTML sitemap does (it prints no date), the post sources read nothing more than before.
	 *
	 * The optional language service and operation frame are handed, as the very same objects, to every source (post, term and author): without them, which is what the command line
	 * calls, the sources are built exactly as they always were.
	 *
	 * @param Settings               $settings The settings of the request.
	 * @param Closure|null           $labels   The observer of the labels of the returned entries, null for none.
	 * @param PageDefaults|null      $defaults The page defaults of the optional modules, null for none.
	 * @param ModificationStore|null $stamps   The reader of the modification records, null for none.
	 * @param LanguageService|null   $language The multilingual layer, null for none.
	 * @param OperationFrame|null    $frame    The language frame of the operation, null for none.
	 * @return Generator<int, ArchiveSource|PostSource|TermSource|UserSource>
	 */
	private static function sitemap_sources( Settings $settings, ?Closure $labels = null, ?PageDefaults $defaults = null, ?ModificationStore $stamps = null, ?LanguageService $language = null, ?OperationFrame $frame = null ): Generator {
		global $wpdb;

		$types = array();

		foreach ( get_post_types() as $type ) {
			if ( 'attachment' !== $type && Route::is_subtype( $type ) && is_post_type_viewable( $type ) && false !== $settings->post_type_sitemap( $type ) ) {
				$types[] = $type;
			}
		}

		sort( $types, SORT_STRING );

		foreach ( $types as $type ) {
			yield PostSource::for_type( $wpdb, $settings, $type, $labels, $defaults, $stamps, $language, $frame );
		}

		// The archive pages of the custom post types that have an archive: one more file next to the posts, for the XML sitemap and the command line. The HTML sitemap passes an observer of labels and has
		// no archive source: its page lists posts, terms and authors by their registered names, and an archive is a link every visitor already has.
		if ( null === $labels ) {
			yield new ArchiveSource( $wpdb, $settings, $frame );
		}

		$taxonomies = array();

		foreach ( get_taxonomies() as $taxonomy ) {
			if ( Route::is_subtype( $taxonomy ) && is_taxonomy_viewable( $taxonomy ) && false !== $settings->taxonomy_sitemap( $taxonomy ) ) {
				$taxonomies[] = $taxonomy;
			}
		}

		sort( $taxonomies, SORT_STRING );

		foreach ( $taxonomies as $taxonomy ) {
			yield TermSource::for_taxonomy( $wpdb, $settings, $taxonomy, $labels, $language, $frame );
		}

		// The author source's queries are not built for a multisite network (they refuse it), so no author sitemap is offered there: the other sources must still answer.
		if ( ! is_multisite() && $settings->sitemap_authors() && ! $settings->noindex_author_archives() ) {
			yield UserSource::for_users( $wpdb, $settings, $labels, $language, $frame );
		}
	}

	/**
	 * The factory of the sources of the XML sitemaps: called with the settings of the request and, when a language layer is in use, the operation frame of the answer. The reader of the modification
	 * records, the page defaults and the language service are the very objects given here. Only a closure is made: nothing is read or queried until it is called.
	 *
	 * @param PageDefaults|null $defaults The page defaults of the optional modules, null for none.
	 * @param ModificationStore $stamps   The reader of the modification records.
	 * @param LanguageService   $language The multilingual layer.
	 *
	 * @phpstan-return Closure(Settings, OperationFrame|null=): iterable<int, ArchiveSource|PostSource|TermSource|UserSource>
	 */
	private static function xml_sources_factory( ?PageDefaults $defaults, ModificationStore $stamps, LanguageService $language ): Closure {
		return static fn ( Settings $current, ?OperationFrame $frame = null ): iterable => self::sitemap_sources( $current, null, $defaults, $stamps, $language, $frame );
	}

	/**
	 * The factory of the sources of the HTML sitemap: called with the settings of the request, the observer of the labels and, when a language layer is in use, the operation frame of the render. The
	 * page defaults and the language service are the very objects given here; the HTML sitemap prints no date, so it is given no reader of the modification records.
	 *
	 * @param PageDefaults|null $defaults The page defaults of the optional modules, null for none.
	 * @param LanguageService   $language The multilingual layer.
	 *
	 * @phpstan-return Closure(Settings, Closure|null=, OperationFrame|null=): iterable<int, PostSource|TermSource|UserSource>
	 */
	private static function html_sources_factory( ?PageDefaults $defaults, LanguageService $language ): Closure {
		return static fn ( Settings $current, ?Closure $labels = null, ?OperationFrame $frame = null ): iterable => self::sitemap_sources( $current, $labels, $defaults, null, $language, $frame );
	}
}
