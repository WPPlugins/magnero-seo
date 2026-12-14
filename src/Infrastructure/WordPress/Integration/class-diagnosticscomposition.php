<?php
/**
 * Puts the diagnostics together: its five stored rows, its module, its one management service and its section of the audit screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use MagneroSEO\Admin\DiagnosticsPanel;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\Queue\StorageNames;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\ContextFactory;
use MagneroSEO\Infrastructure\WordPress\Crawler\Rights;
use MagneroSEO\Infrastructure\WordPress\Diagnostics\Management;
use MagneroSEO\Infrastructure\WordPress\Diagnostics\Names;
use MagneroSEO\Infrastructure\WordPress\Diagnostics\Services;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Schema\PageOptions;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Modules\DiagnosticsModule;

/**
 * The one place that connects the diagnostics to the plugin, so that the bootstrap names the objects it already has and gets back what it registers. The five stored rows (the
 * configuration with the switches, the authored rules with their revisions, the live state, the observations and the sitemap digests) are named here from the register of owned
 * data (OwnedData), so that the uninstall removes exactly what is written and nothing in the diagnostics names a row itself. The diagnostics create no cron event: the live phase
 * runs on the shared event of the queue, whose name, job document and lock are the ones of the analysis, link and audit work (StorageNames, handed in), and the host rate is the
 * row the link checker already owns.
 *
 *  - services: the whole of the module behind ONE handle (Lazy), built when somebody asks (the module only while its switch is on, the admin screen on an admin request, a tool
 *    after its own permission check) and kept. Building it reads, writes, schedules and sends nothing: it only builds objects (the safe fetcher included, which resolves no name and
 *    opens no connection until a request asks for one);
 *  - module: id "diagnostics", registered by the registry only while the one switch that is read at boot (Services::is_enabled(), one small autoloaded row, off by default) is on.
 *    It hooks the robots.txt callback, the tick callback of the shared queue and the breadcrumb (shortcode, block, PHP filter), nothing that sends;
 *  - management: the ONE service behind the section of the audit screen and the MCP tools. It asks who is asking at every call. The rights are those of the role gate
 *    (Rights::for_site(): the permissions of the gate, the WordPress right on a post), plus the right "manage_options" for everything that changes the site.
 *
 * The section of the audit screen replaces the card of the checks that are not run (AuditPanel::LIVE_ACTION): it is hooked on admin requests whatever the switch of the module
 * says, because the switch is a control of the section itself, and it says "not run: the module is off" for every live check while it is.
 */
final class DiagnosticsComposition {

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param Lazy              $services The handle of the whole module.
	 * @param DiagnosticsModule $module   The module of the registry (id "diagnostics").
	 *
	 * @phpstan-param Lazy<Services> $services
	 */
	private function __construct(
		private readonly Lazy $services,
		public readonly DiagnosticsModule $module,
	) {
	}

	/**
	 * Builds the parts for the running site. Nothing is read, written, scheduled, hooked or sent.
	 *
	 * @param Gate               $gate         The one gate every transport asks.
	 * @param Access             $access       The object rights (the WordPress right on a post).
	 * @param SettingsRepository $settings     The site settings.
	 * @param MetaRepository     $post_meta    The stored SEO document of a post.
	 * @param ObjectSupport      $support      The post types that carry Magnero SEO data.
	 * @param PluginInspector    $inspector    Facts about other SEO plugins.
	 * @param PageDefaults|null  $defaults     The defaults of single pages that optional modules know, null for none.
	 * @param ContextFactory     $contexts     The describer of the main query (the one the head uses).
	 * @param PageOptions        $page_options The reader of the per page choice and of the ancestors of the trail (the one the structured data uses).
	 * @param StorageNames       $queue_names  The storage names of the shared queue.
	 * @param Closure            $audit        Returns the audit service (the one the audit screen uses).
	 * @param Closure|null       $special      Asks the public bridge of the news and video outputs for addresses (SpecialSitemapsComposition::index_locations()); null for none.
	 *
	 * @phpstan-param Closure(): \MagneroSEO\Infrastructure\WordPress\Analysis\AuditService $audit
	 * @phpstan-param (Closure(string, string, bool): array<int, string>)|null $special
	 */
	public static function for_site( Gate $gate, Access $access, SettingsRepository $settings, MetaRepository $post_meta, ObjectSupport $support, PluginInspector $inspector, ?PageDefaults $defaults, ContextFactory $contexts, PageOptions $page_options, StorageNames $queue_names, Closure $audit, ?Closure $special = null ): self {
		$services = new Lazy(
			static fn (): Services => Services::for_site(
				new Names( OwnedData::OPTION_DIAGNOSTICS_CONFIG, OwnedData::OPTION_DIAGNOSTICS_RULES, OwnedData::OPTION_DIAGNOSTICS_STATE, OwnedData::OPTION_DIAGNOSTICS_RESULTS, OwnedData::OPTION_DIAGNOSTICS_MEMBERSHIP ),
				OwnedData::OPTION_CRAWLER_RATES,
				$queue_names,
				$settings,
				$post_meta,
				$support,
				$inspector,
				$defaults,
				$contexts,
				$page_options,
				Rights::for_site( $gate, $access ),
				$audit,
				$special
			)
		);

		return new self( $services, new DiagnosticsModule( $services ) );
	}

	/**
	 * Whether the module is switched on: what the bootstrap reads once, from one small autoloaded row, to give the module registry its choice. Nothing else of it is built for the answer.
	 */
	public static function enabled(): bool {
		return Services::is_enabled( OwnedData::OPTION_DIAGNOSTICS_CONFIG );
	}

	/**
	 * The one management service (the section of the audit screen and the MCP tools share it), built on the first call and kept.
	 */
	public function management(): Management {
		return $this->services->get()->management;
	}

	/**
	 * The closure the MCP services are given: it answers the very management service of the section, and is called only by a tool that already passed its permission checks.
	 *
	 * @return Closure(): Management
	 */
	public function mcp(): Closure {
		return fn (): Management => $this->management();
	}

	/**
	 * Hooks the form target of the section and its place on the audit screen, and returns its panel. Called on admin requests only, whatever the switch of the module says: the
	 * switch is a control of the section itself.
	 */
	public function register_admin(): DiagnosticsPanel {
		$panel = new DiagnosticsPanel( $this->management() );

		$panel->register();

		return $panel;
	}
}
