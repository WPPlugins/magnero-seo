<?php
/**
 * The metadata module: title, robots, description and canonical output.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;

/**
 * Adapter of the metadata half of the front end output (document title, robots directives, meta description and
 * canonical link) to the module registry. It stands alone: the shared resolver is a base service, so it depends on no
 * other module. Constructing it does nothing; the registry calls register() once, only when the module is on.
 */
final class MetadataModule implements Module {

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
		return 'metadata';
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
	 * Hooks the metadata half of the head output and nothing else.
	 */
	public function register(): void {
		$this->head->register_metadata();
	}
}
