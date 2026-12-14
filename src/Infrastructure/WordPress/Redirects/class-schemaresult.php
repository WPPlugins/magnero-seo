<?php
/**
 * Result of one redirect/404 schema install or verification.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

/**
 * Result of one install() or verify() call. It carries codes only: no SQL text, no database error message and no
 * stored value. Entries read "<table>:<what>[:<name>]" with the table key (redirects, not_found) or "marker:<what>".
 *
 * The status is the first thing to read:
 *  - verified: every column and index was read back and matches the declaration, and the marker is current;
 *  - refused: the stored marker is newer than this build or not a version; nothing was created, changed or written;
 *  - incomplete: a table is missing or differs in a way that was not (or could not be) repaired; the marker was
 *    not advanced;
 *  - marker_failed: the tables verified but the marker could not be recorded.
 */
final class SchemaResult {

	public const VERIFIED      = 'verified';
	public const REFUSED       = 'refused';
	public const INCOMPLETE    = 'incomplete';
	public const MARKER_FAILED = 'marker_failed';

	/**
	 * Builds a result.
	 *
	 * @param string   $status       One of the status constants.
	 * @param string   $marker       Marker state before the call (a Checkpoint STATE_* value).
	 * @param string[] $changes      What the call created or changed: "<table>:table_created", "<table>:column_added:<name>", "<table>:index_added:<name>", "<table>:index_replaced:<name>", "marker:recorded".
	 * @param string[] $problems     What is not as declared after the call: "<table>:table_missing", ":column_missing:<name>", ":column_mismatch:<name>", ":index_missing:<name>", ":index_mismatch:<name>", ":ddl_failed:<what>", ":inspect_failed", "marker:<state>", "marker:write_failed", "names:invalid" (a failed CREATE TABLE is a problem, a failed ALTER is only an observation: the read-back decides).
	 * @param string[] $observations "<table>:extra_column:<name>" and ":extra_index:<name>" (the declaration does not know them; they are reported, never dropped) and "<table>:ddl_failed:<change>:<name>" (a repair statement the database refused).
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $marker,
		public readonly array $changes,
		public readonly array $problems,
		public readonly array $observations
	) {
	}

	/**
	 * Whether the tables are verified and the marker is current.
	 */
	public function ok(): bool {
		return self::VERIFIED === $this->status;
	}

	/**
	 * The result as a plain array, for a report.
	 *
	 * @return array{status: string, marker: string, changes: list<string>, problems: list<string>, observations: list<string>}
	 */
	public function to_array(): array {
		return array(
			'status'       => $this->status,
			'marker'       => $this->marker,
			'changes'      => $this->changes,
			'problems'     => $this->problems,
			'observations' => $this->observations,
		);
	}
}
