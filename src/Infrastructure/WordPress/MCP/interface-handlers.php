<?php
/**
 * The handlers of the families, which tools are wired and the rights the Guard asks.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\MCP\Tool;

/**
 * What the Runner, the Guard and the bridge need from the services: whether the parts a tool needs are wired into the site, the handler of a family and the
 * rights the Guard asks. Services is the real one; a test hands in handlers that answer a fixed outcome and rights that are recorded.
 */
interface Handlers {

	/**
	 * Whether the parts a tool needs are wired.
	 *
	 * @param Tool $tool The tool.
	 */
	public function wired( Tool $tool ): bool;

	/**
	 * The handler of a family, null when there is none.
	 *
	 * @param string $family One of the Tool::FAMILY constants.
	 */
	public function handler( string $family ): ?Handler;

	/**
	 * The questions about who may do what that the Guard asks.
	 */
	public function rights(): Rights;
}
