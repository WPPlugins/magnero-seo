<?php
/**
 * The AI visibility module: the llms.txt guide and the brand sampling.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\AIVisibility\Services;

/**
 * The AI visibility module (id "ai-visibility"): registered only while its own switch is on (off by default; the bootstrap hands the registry the stored switch, which Services::enabled() reads from one autoloaded
 * row, off unless exactly true). register() hooks exactly ONE thing and builds nothing before it: the template redirect callback that answers "/llms.txt" at the root of the site while the guide is switched on and has a
 * group, and answers nothing else (see LlmsOutput). The brand sampling has no hook: a sample is a call that an administrator starts and consents to. While the module is off nothing is hooked, nothing is built and the
 * address is whatever WordPress makes of it.
 *
 * The services sit behind a handle that builds them on first use, so a request on which the module is off never builds them. The module needs the AI family only for the sampling, and only when a sample is asked for: the
 * guide neither calls a model nor needs a key, a model or a budget.
 */
final class AiVisibilityModule implements Module {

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
		return 'ai-visibility';
	}

	/**
	 * The module needs no other module: its guide is made from stored data, whatever module made it.
	 *
	 * @return string[]
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * Hooks the callback of the guide's address. Nothing else.
	 */
	public function register(): void {
		$services = $this->services->get();

		if ( ! $services instanceof Services ) {
			return;
		}

		$services->output->register();
	}
}
