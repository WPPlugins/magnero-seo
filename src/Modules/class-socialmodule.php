<?php
/**
 * The social module: Open Graph and Twitter card output.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;

/**
 * Adapter of the social half of the front end output (Open Graph and Twitter card tags) to the module registry. It
 * does not depend on the metadata module: the canonical and privacy decisions it relies on live in the shared
 * resolver, a base service. Constructing it does nothing; the registry calls register() once, only when the module
 * is on.
 */
final class SocialModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param HeadOutput $head The shared head output.
	 */
	public function __construct( private readonly HeadOutput $head ) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'social';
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
	 * Hooks the social half of the head output and nothing else.
	 */
	public function register(): void {
		$this->head->register_social();
	}
}
