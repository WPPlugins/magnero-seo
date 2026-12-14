<?php
/**
 * The diagnostics module: the virtual robots.txt rules, the live phase of the site audit and the visible breadcrumb.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Diagnostics\Services;

/**
 * The diagnostics module (id "diagnostics"): registered only while its own switch is on (off by default; the bootstrap hands the registry the stored switch, off unless exactly
 * true, read with Services::is_enabled()). register() hooks exactly three things and builds nothing before it, and none of them sends, schedules or writes anything by itself:
 *
 *  - the "robots_txt" callback that adds the authored virtual rules to the robots.txt WordPress generates (it never writes a file; a physical robots.txt of the web server is
 *    served as it is and is never touched);
 *  - the callback of the shared queue's cron event that runs the live phase of the audit (it exists only after somebody with the site permission started a live run, and only
 *    while the explicit opt-in to requests is on; no cron event of its own is ever created, and switching the module off never clears the shared one);
 *  - the shortcode, the dynamic block and the PHP filter of the visible breadcrumb (they print nothing until their own switch is on).
 *
 * There is no front end hook that sends, no save hook, no hook of a page view and no hook of the activation: no request to any server is ever made because a page was shown, a
 * post was saved, the plugin was activated or the module was switched on. While the module is off none of the three is hooked and the stored rules, observations and results are
 * kept as they are. The services sit behind a handle that builds them on first use, so a request on which the module is off never builds them.
 */
final class DiagnosticsModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param Lazy $services The handle of the services.
	 *
	 * @phpstan-param Lazy<Services> $services
	 */
	public function __construct( private readonly Lazy $services ) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'diagnostics';
	}

	/**
	 * The module needs no other module (the structured data and the sitemap are read through their public contracts, whether or not their modules are on).
	 *
	 * @return string[]
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * Hooks the robots.txt callback, the tick of the live phase and the breadcrumb. Nothing else.
	 */
	public function register(): void {
		$services = $this->services->get();

		if ( ! $services instanceof Services ) {
			return;
		}

		$services->robots->register();
		$services->queue->register();
		$services->breadcrumbs->register();
	}
}
