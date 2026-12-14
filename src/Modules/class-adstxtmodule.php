<?php
/**
 * The ads.txt module: the file that tells ad buyers who may sell the ads of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\AdsTxt\Services;

/**
 * The ads.txt module (id "ads-txt"): registered only while its own switch is on (off by default; the bootstrap hands the registry the stored switch, which Services::enabled() reads from one autoloaded row, off unless
 * exactly true). register() hooks exactly ONE thing and builds nothing before it: the template redirect callback that answers "/ads.txt" at the root of the site, and answers nothing else (see Output). While the module
 * is off nothing is hooked, nothing is built and the address is whatever WordPress (or the server) makes of it.
 *
 * The services sit behind a handle that builds them on first use, so a request on which the module is off never builds them. The module needs no other module: the AdSense publisher ID it puts in the file is read from
 * the settings of the visitor measurement, which are read whether or not that module is on.
 */
final class AdsTxtModule implements Module {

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
		return 'ads-txt';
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
	 * Hooks the callback of the file's address. Nothing else.
	 */
	public function register(): void {
		$services = $this->services->get();

		if ( ! $services instanceof Services ) {
			return;
		}

		$services->output->register();
	}
}
