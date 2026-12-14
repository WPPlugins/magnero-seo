<?php
/**
 * The work of one family of tools.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\MCP\Outcome;

/**
 * One handler does the work of the tools of one family. It is called only after the Guard allowed the call and the Validator accepted the input
 * against the schema of the tool, so it receives exactly the fields the schema lists, with the types the schema says. It delegates to the existing
 * validated services (never to an option, a query or an address) and answers with an Outcome. A handler must not write when $dry is true.
 */
interface Handler {

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name without the namespace.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run: validate and preview, change nothing.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome;
}
