<?php
/**
 * A feature that the module registry can switch on and off.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Contracts;

/**
 * A feature that the module registry can switch on and off. The registry reads id() and dependencies() once,
 * when it is created, and calls register() at most once, in dependency order.
 *
 * Ids are 1 to 64 ASCII characters: lowercase letters and digits in groups separated by single hyphens, starting
 * with a letter. A module names at most 64 different modules it needs; a module that is not part of the registry
 * is a missing dependency, which the registry reports instead of failing.
 */
interface Module {

	/**
	 * The stable id of the module, for example "metadata".
	 */
	public function id(): string;

	/**
	 * The ids of the modules that must be registered before this one.
	 *
	 * @return string[]
	 */
	public function dependencies(): array;

	/**
	 * Attaches the module to the rest of the plugin. The registry treats anything thrown here as a failed
	 * registration of this module only; what a failed call already changed is not rolled back.
	 */
	public function register(): void;
}
