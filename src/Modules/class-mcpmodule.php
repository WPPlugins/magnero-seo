<?php
/**
 * The MCP module: the abilities and the one MCP server of the plugin.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\WordPress\MCP\Abilities;

/**
 * Adapter of the MCP bridge to the module registry. It needs no other module. Construction does nothing; register() only hooks the three registrations
 * of the Abilities API and the MCP Adapter, so while the module is off nothing is hooked, read or registered. The module's switch is the "enabled"
 * choice of the MCP preferences (off by default); the bootstrap hands it to the registry as the override for the id "mcp", and every ability asks the
 * stored switch again itself, so a registry that disagrees with the stored value still serves nothing.
 */
final class McpModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param Abilities $abilities The bridge to the Abilities API and the adapter.
	 */
	public function __construct( private readonly Abilities $abilities ) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'mcp';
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
	 * Hooks the registrations of the abilities and of the server. Nothing else.
	 */
	public function register(): void {
		$this->abilities->register();
	}
}
