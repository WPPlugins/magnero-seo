<?php
/**
 * The notifications module: email and Slack summaries and alerts about the SEO state of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Notifications\Services;

/**
 * The notifications module (id "notifications"): registered only while its own switch is on (off by default; the bootstrap hands the registry the stored switch, which Services::enabled() reads from one autoloaded row,
 * off unless exactly true). register() hooks exactly ONE thing and builds nothing before it: the callback of the cron event of the run (one bounded run per tick: it plans what is due and sends what is ready). While the module
 * is off nothing is hooked, nothing is planned and nothing is sent; the switch itself clears the cron event when it is turned off, and the plugin deactivation and the uninstall clear it by its registered name.
 *
 * The services sit behind a handle that builds them on first use, so a request on which the module is off never builds them. Switching the module on, or any channel on, sends nothing by itself: a message needs a
 * recipient that was confirmed (or a stored webhook), a delivery that was planned for it, and a run that checks again at the moment of sending. Nothing is scheduled at boot: the first run is asked for by a change of the
 * settings, and every run asks for the next while something can happen.
 */
final class NotificationsModule implements Module {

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
		return 'notifications';
	}

	/**
	 * The module needs no other module: its facts are read from stored data, whatever the module that made them is doing.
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
