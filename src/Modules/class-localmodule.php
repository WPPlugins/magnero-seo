<?php
/**
 * The local business module: structured data, shortcodes and blocks for the stored locations.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\WordPress\Local\LocalBlocks;
use MagneroSEO\Infrastructure\WordPress\Local\LocalHeadOutput;
use MagneroSEO\Infrastructure\WordPress\Local\LocalShortcodes;

/**
 * Adapter of the local business outputs (the LocalBusiness script, the public shortcodes and the blocks) to the module registry. It needs no other
 * module. Construction does nothing; register() only hooks the outputs, so nothing is hooked, registered, read or printed while the module is
 * off. The module's switch is LocalPrefs::$enabled (off by default); the bootstrap hands it to the registry as the override for the
 * id "local", and the outputs check it again themselves, so a registry without that override still prints and answers nothing.
 */
final class LocalModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param LocalHeadOutput  $output     The structured data output.
	 * @param LocalShortcodes  $shortcodes The public shortcodes.
	 * @param LocalBlocks|null $blocks     The public blocks and the routes of their editor; null for a site that builds none (the module then registers no block).
	 */
	public function __construct(
		private readonly LocalHeadOutput $output,
		private readonly LocalShortcodes $shortcodes,
		private readonly ?LocalBlocks $blocks = null,
	) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'local';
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
	 * Hooks the structured data output, registers the shortcodes and hooks the registration of the blocks and of the routes of their editor. Nothing else.
	 */
	public function register(): void {
		$this->output->register();
		$this->shortcodes->register();

		if ( null !== $this->blocks ) {
			$this->blocks->register();
		}
	}
}
