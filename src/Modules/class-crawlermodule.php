<?php
/**
 * The link checker module: finds broken links in the content of the site, bounded and polite.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Crawler\Services;

/**
 * The link checker module (id "crawler"): registered only while its own switch is on (off by default; the bootstrap hands the registry the stored switch,
 * off unless exactly true, read with Services::is_enabled()). register() hooks exactly one thing and builds nothing before it: the callback of the cron
 * event of the run, which sends nothing unless somebody with permission queued links to check. There is no front end hook, no save hook, no hook of a
 * page view and no hook of the activation: no request to another server is ever made because a page was shown, a post was saved, the plugin was
 * activated or the module was switched on. While the module is off nothing is hooked and no run happens; the switch itself clears the cron event when it
 * is turned off (the queue, the results and the robots library are kept), and the plugin deactivation and the uninstall clear the event by its registered name.
 *
 * The services sit behind a handle that builds them on first use, so a request on which the module is off never builds them.
 */
final class CrawlerModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param Lazy   $services  The handle of the services.
	 * @param string $tick_hook The registered cron hook of the run.
	 * @phpstan-param Lazy<Services> $services
	 */
	public function __construct( private readonly Lazy $services, private readonly string $tick_hook ) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'crawler';
	}

	/**
	 * The module needs no other module. (Creating a redirect from a broken link needs the redirect management; that is asked for only when somebody uses
	 * the action, and it is refused while the redirects module is not running.)
	 *
	 * @return string[]
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * Hooks the callback of the cron event. Nothing else.
	 */
	public function register(): void {
		$services = $this->services->get();

		if ( ! $services instanceof Services ) {
			return;
		}

		add_action( $this->tick_hook, array( $services->worker, 'tick' ) );
	}
}
