<?php
/**
 * The answer of a management call.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Local;

use MagneroSEO\Domain\Issue;

/**
 * The answer of a management call as plain data for any transport: a fixed code (ok, forbidden, invalid, not_found, stale, blocked,
 * failed), the refusing issues (path, code, fixed message; none holds the input), the ID and the revision after a write.
 */
final class ManagementResult {

	/**
	 * The change was made.
	 */
	public const OK = 'ok';

	/**
	 * The caller is not allowed; nothing was read for it and nothing was changed.
	 */
	public const FORBIDDEN = 'forbidden';

	/**
	 * The input was refused; the issues say why. Nothing was changed.
	 */
	public const INVALID = 'invalid';

	/**
	 * No location has the ID. Nothing was changed.
	 */
	public const NOT_FOUND = 'not_found';

	/**
	 * The stored data is not the data the change was based on (the revision differs or somebody wrote in between). Nothing was changed.
	 */
	public const STALE = 'stale';

	/**
	 * The stored data is of a newer version or damaged, and is never replaced. Nothing was changed.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * The write did not end with the data stored as given.
	 */
	public const FAILED = 'failed';

	/**
	 * Creates the answer.
	 *
	 * @param string  $code     One of the codes above.
	 * @param Issue[] $issues   The reasons of a refusal.
	 * @param int     $id       The ID of the location created or changed, 0 for none.
	 * @param string  $revision The revision of the stored list after a write, an empty string for none.
	 */
	public function __construct(
		public readonly string $code,
		public readonly array $issues = array(),
		public readonly int $id = 0,
		public readonly string $revision = '',
	) {
	}

	/**
	 * Whether the change was made.
	 */
	public function ok(): bool {
		return self::OK === $this->code;
	}

	/**
	 * The answer as plain data.
	 *
	 * @return array{code: string, issues: array<int, array{path: string, code: string, message: string}>, id: int, revision: string}
	 */
	public function to_array(): array {
		return array(
			'code'     => $this->code,
			'issues'   => array_map( static fn ( Issue $issue ): array => $issue->to_array(), $this->issues ),
			'id'       => $this->id,
			'revision' => $this->revision,
		);
	}
}
