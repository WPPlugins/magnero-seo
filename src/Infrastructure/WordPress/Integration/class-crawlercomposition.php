<?php
/**
 * Puts the link checker together: its five stored rows, its cron hook, its module, its one management service and its section of the links screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use MagneroSEO\Admin\CrawlerPanel;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Crawler\Management;
use MagneroSEO\Infrastructure\WordPress\Crawler\Rights;
use MagneroSEO\Infrastructure\WordPress\Crawler\Services;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management as RedirectsManagement;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Modules\CrawlerModule;

/**
 * The one place that connects the link checker to the plugin, so that the bootstrap names the objects it already has and gets back what it registers. The five stored rows (the configuration
 * with the switch, the queue, the results, the robots.txt library and the per host rate state) and the one cron hook of its run are named here from the register of owned data
 * (OwnedData), so that the uninstall and the deactivation remove exactly what is written and nothing in the link checker names a row or a hook itself.
 *
 *  - services: the whole of the checker behind ONE handle (Lazy), built when somebody asks (the module only while its switch is on, the admin screen on an admin request, a tool after its own
 *    permission check) and kept. Building it reads, writes, schedules and sends nothing: it only builds objects (the safe fetcher included, which resolves no name and opens no connection
 *    until a run asks for one). The shared redirect management is the very object of the redirect rules screen (the handle of the bootstrap), asked only when somebody creates a redirect
 *    from a broken link, and the switch "the redirects module is running" is the stored setting;
 *  - module: id "crawler", registered by the registry only while the one switch that is read at boot (Services::is_enabled(), one small autoloaded row, off by default) is on. It hooks exactly the
 *    callback of the cron event of the run, so while the checker is off nothing is hooked, nothing is scheduled and nothing is sent; a page view, a save, the activation and a switch of it
 *    never make a request to any server;
 *  - management: the ONE service behind the section of the links screen, the queue and the MCP tools. It asks who is asking at every call, and for every post or result a call names, for that one
 *    object. The rights are those of the role gate (Rights::for_site(): the permissions of the gate, the WordPress right on a post).
 *
 * The cron event of the run is cleared by the checker itself when it is switched off or its queue is emptied or cancelled, and by the deactivation and the uninstall through the registered hook
 * name (OwnedData::registry()['cron_events']); the stored rows are kept until an explicit, confirmed clear or an uninstall that is opted in to delete data.
 */
final class CrawlerComposition {

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param Lazy          $services The handle of the whole checker.
	 * @param CrawlerModule $module   The module of the registry (id "crawler").
	 *
	 * @phpstan-param Lazy<Services> $services
	 */
	private function __construct(
		private readonly Lazy $services,
		public readonly CrawlerModule $module,
	) {
	}

	/**
	 * Builds the parts for the running site. Nothing is read, written, scheduled, hooked or sent.
	 *
	 * @param Gate               $gate      The one gate every transport asks.
	 * @param Access             $access    The object rights (the WordPress right on a post).
	 * @param ObjectSupport      $support   The post types that carry Magnero SEO data.
	 * @param Lazy               $redirects The handle of the redirect rules management (the very object the rule screen uses).
	 * @param SettingsRepository $settings  The site settings (whether the redirects module is running).
	 *
	 * @phpstan-param Lazy<RedirectsManagement> $redirects
	 */
	public static function for_site( Gate $gate, Access $access, ObjectSupport $support, Lazy $redirects, SettingsRepository $settings ): self {
		$services = new Lazy(
			static fn (): Services => Services::for_site(
				array(
					'config'  => OwnedData::OPTION_CRAWLER_CONFIG,
					'queue'   => OwnedData::OPTION_CRAWLER_QUEUE,
					'results' => OwnedData::OPTION_CRAWLER_RESULTS,
					'robots'  => OwnedData::OPTION_CRAWLER_ROBOTS,
					'rates'   => OwnedData::OPTION_CRAWLER_RATES,
				),
				OwnedData::CRON_CRAWLER_TICK,
				Rights::for_site( $gate, $access ),
				$support,
				static fn (): RedirectsManagement => $redirects->get(),
				static fn (): bool => $settings->get()->redirects_enabled()
			)
		);

		return new self( $services, new CrawlerModule( $services, OwnedData::CRON_CRAWLER_TICK ) );
	}

	/**
	 * Whether the checker is switched on: what the bootstrap reads once, from one small autoloaded row, to give the module registry its choice. Nothing else of it is built for the answer.
	 */
	public static function enabled(): bool {
		return Services::is_enabled( OwnedData::OPTION_CRAWLER_CONFIG );
	}

	/**
	 * The one management service (the section of the links screen, the queue and the MCP tools share it), built on the first call and kept.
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
	 * Hooks the form target of the section and returns its panel; the links screen prints the section where it wants it (CrawlerPanel::render()). Called on admin requests only, whatever the
	 * switch of the checker says: the switch is a control of the section itself.
	 */
	public function register_admin(): CrawlerPanel {
		$panel = new CrawlerPanel( $this->management() );

		$panel->register();

		return $panel;
	}
}
