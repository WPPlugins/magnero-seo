<?php
/**
 * Where the audit entry of a change is written.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

/**
 * The one operation the Runner needs from the audit store, as a seam so that a test can make the entry fail or throw. AuditStore is the real one.
 */
interface AuditSink {

	/**
	 * Appends one entry.
	 *
	 * @param string $at     UTC time, "Y-m-d\TH:i:s\Z".
	 * @param string $tool   The tool name.
	 * @param int    $user   The user ID.
	 * @param int    $blog   The site (blog) ID.
	 * @param string $status AuditLog::OK or AuditLog::FAILED.
	 * @param int    $count  Records touched.
	 * @return bool Whether the entry is stored.
	 */
	public function append( string $at, string $tool, int $user, int $blog, string $status, int $count ): bool;
}
