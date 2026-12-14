<?php
/**
 * The answer of a management call of the advanced schema.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\Issue;

/**
 * The answer of a management call as plain data for any transport (the editor, the template screen, an MCP tool): a fixed code, the refusing issues
 * (path, fixed code, fixed sentence; none holds the input), the revision of the stored document after a write (or the one the caller has to retry
 * with after a stale answer) and the data of a read or of a preview.
 *
 * Codes: OK (the change was made and read back), UNCHANGED (the change leaves the stored document as it is: nothing was written, nothing is announced),
 * FORBIDDEN (not allowed: nothing was read for the caller and nothing was changed), INVALID (the input was refused: the issues say why), NOT_FOUND (no
 * such post, entry or template), STALE (the stored document is not the one the change was based on: nothing was written, and the revision of the
 * stored one is given back), BLOCKED (the stored document is of a newer version or damaged and is never replaced), OVER_CAPACITY (the change would take
 * the document over its limits: nothing is cut) and FAILED (the write did not end with the document stored as given).
 */
final class Result {

	public const OK            = 'ok';
	public const UNCHANGED     = 'unchanged';
	public const FORBIDDEN     = 'forbidden';
	public const INVALID       = 'invalid';
	public const NOT_FOUND     = 'not_found';
	public const STALE         = 'stale';
	public const BLOCKED       = 'blocked';
	public const OVER_CAPACITY = 'over_capacity';
	public const FAILED        = 'failed';

	/**
	 * Creates the answer.
	 *
	 * @param string               $code     One of the codes above.
	 * @param array<int, Issue>    $issues   The reasons of a refusal.
	 * @param string               $revision The revision of the document (after a write, or to retry with after a stale answer), empty for none.
	 * @param array<string, mixed> $data     What a read or a preview returns.
	 */
	public function __construct(
		public readonly string $code,
		public readonly array $issues = array(),
		public readonly string $revision = '',
		public readonly array $data = array(),
	) {
	}

	/**
	 * Whether the call ended well: the change was made, or it would change nothing.
	 */
	public function ok(): bool {
		return self::OK === $this->code || self::UNCHANGED === $this->code;
	}

	/**
	 * The answer as plain data.
	 *
	 * @return array{code: string, issues: array<int, array{path: string, code: string, message: string}>, revision: string, data: array<string, mixed>}
	 */
	public function to_array(): array {
		return array(
			'code'     => $this->code,
			'issues'   => array_map( static fn ( Issue $issue ): array => $issue->to_array(), array_values( $this->issues ) ),
			'revision' => $this->revision,
			'data'     => $this->data,
		);
	}
}
