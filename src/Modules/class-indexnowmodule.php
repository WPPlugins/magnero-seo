<?php
/**
 * The IndexNow module: tells search engines which public pages changed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\IndexNow\Services;

/**
 * The IndexNow module (id "indexnow"): registered only while its own switch is on (off by default; the bootstrap hands the registry the stored
 * switch, off unless exactly true). register() hooks exactly three things and builds nothing before it: the key file route (template_redirect, the
 * protocol's file that proves the site owns its host), the watcher of the saves (it queues only the IDs of published pages that changed in a way a
 * search engine can see) and the callback of the cron event of the run (one bounded batch per tick). While the module is off nothing is hooked, no
 * key file is served, no change is noticed and no run happens; the switch itself clears the cron event when it is turned off, and the plugin
 * deactivation and the uninstall clear it by its registered name.
 *
 * The services sit behind a handle that builds them on first use, so a request on which the module is off never builds them. Switching the module on
 * queues nothing and sends nothing.
 */
final class IndexNowModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param Lazy   $services  The handle of the services.
	 * @param string $tick_hook The registered cron hook of the run.
	 *
	 * @phpstan-param Lazy<Services> $services
	 */
	public function __construct( private readonly Lazy $services, private readonly string $tick_hook ) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'indexnow';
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
	 * Hooks the key file route, the watcher and the callback of the cron event. Nothing else.
	 */
	public function register(): void {
		$services = $this->services->get();

		if ( ! $services instanceof Services ) {
			return;
		}

		$services->route->register();
		$services->watcher->register();

		add_action( $this->tick_hook, array( $services->worker, 'tick' ) );
	}
}
