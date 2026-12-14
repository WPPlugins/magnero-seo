<?php
/**
 * The redirect module: the front end redirects and 410 answers of the stored rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\WordPress\Redirects\AutoChanges;
use MagneroSEO\Infrastructure\WordPress\Redirects\HttpOutput;

/**
 * Adapter of the redirect HTTP output to the module registry. It depends on no other module: the ownership of the front end lives in
 * a shared base service, the rules in the repository the output was built over. Constructing it does nothing; the registry calls
 * register() once, only when the module is on, and register() only hooks the output (HttpOutput::register()) and, when the bootstrap
 * handed them over, the hooks of the automatic redirects (AutoChanges::register()): while the module is off nothing of the redirects is
 * hooked, read or answered, and the automatic redirects, which have an opt-in of their own that is off by default, hook nothing either.
 *
 * Which switch turns the module on, and the rest of the wiring (the repository, the stored opt-in, the external host allowlist),
 * belong to the bootstrap and the settings, which this class does not touch. The registry has no default that keeps a module off (a
 * module without a switch is registered), so the bootstrap has to hand over the stored switch under the id "redirects"; the output
 * has a switch of its own, which is off when it is absent, so a registered module whose output was given no switch still redirects
 * nothing.
 */
final class RedirectModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param HttpOutput       $output The redirect output.
	 * @param AutoChanges|null $auto   The hooks of the automatic redirects; null leaves them unhooked (the module then behaves exactly as it did before them).
	 */
	public function __construct( private readonly HttpOutput $output, private readonly ?AutoChanges $auto = null ) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'redirects';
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
	 * Hooks the redirect output and, when they were handed over, the hooks of the automatic redirects. Nothing else.
	 */
	public function register(): void {
		$this->output->register();

		if ( null !== $this->auto ) {
			$this->auto->register();
		}
	}
}
