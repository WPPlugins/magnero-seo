<?php
/**
 * The tracking module: visitor measurement and ad tags (GA4, Matomo, Clarity, AdSense, Google Ads) that start only after an explicit consent.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Tracking\Services;

/**
 * The tracking module (id "tracking"): registered only while its own switch is on (off by default; the bootstrap hands the registry the stored switch, which Services::enabled() reads from one autoloaded row, off unless
 * exactly true). register() hooks exactly ONE thing and builds nothing before it: the enqueue of the front end scripts, which gives a page that may carry it the one script and its closed bootstrap, and gives every other
 * request nothing. While the module is off nothing is hooked and nothing is printed.
 *
 * The services sit behind a handle that builds them on first use, so a request on which the module is off never builds them. Switching the module on switches no provider on, and a provider that is switched on asks nothing
 * of any other server by itself: the script of the browser requests a provider's code only after the consent source of the visitor's own browser holds an explicit allow of that provider's category (see ClientOutput and
 * assets/tracking/consent.js).
 */
final class TrackingModule implements Module {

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
		return 'tracking';
	}

	/**
	 * The module needs no other module: what it knows of the shop it is handed by the composition, whatever module that is.
	 *
	 * @return string[]
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * Hooks the enqueue of the front end scripts. Nothing else.
	 */
	public function register(): void {
		$services = $this->services->get();

		if ( ! $services instanceof Services ) {
			return;
		}

		$services->output->register();
	}
}
