<?php
/**
 * The answer of a call of the visitor measurement management.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * The answer of one call of the management as plain data for any transport (the screen, a tool, a command): a fixed code, a short fixed detail word, the revision the caller must base its next change on, and a small bag
 * of counters, fixed words and lists. It never holds an input value, a secret, a visitor fact or a message of another server.
 */
final class Result {

	/**
	 * It was done.
	 */
	public const OK = 'ok';

	/**
	 * The caller is not allowed; nothing was read for it and nothing was changed.
	 */
	public const FORBIDDEN = 'forbidden';

	/**
	 * The input was refused; the detail names the field (or the reason, for a switch). Nothing was changed.
	 */
	public const INVALID = 'invalid';

	/**
	 * The stored document is not the one the change was based on (the revision differs, or somebody wrote in between). Nothing was changed.
	 */
	public const STALE = 'stale';

	/**
	 * The stored document is of a newer version or damaged and is never replaced. Nothing was changed.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * The provider has no stop of a running instance that is established, so it cannot be switched on (the detail is "unsupported_stop"). Nothing was changed.
	 */
	public const UNSUPPORTED = 'unsupported';

	/**
	 * Nothing to do (the choice is what is stored already).
	 */
	public const NOTHING = 'nothing';

	/**
	 * The write did not end with the data stored as given, or something else went wrong.
	 */
	public const FAILED = 'failed';

	/**
	 * Creates the answer.
	 *
	 * @param string               $code     One of the codes above.
	 * @param string               $detail   A short fixed word that says more (a field name, a state), empty for none.
	 * @param int                  $revision The revision to base the next change on, 0 for none.
	 * @param array<string, mixed> $data     Counters, fixed words and lists, nothing else.
	 */
	public function __construct(
		public readonly string $code,
		public readonly string $detail = '',
		public readonly int $revision = 0,
		public readonly array $data = array(),
	) {
	}

	/**
	 * Whether it was done.
	 */
	public function ok(): bool {
		return self::OK === $this->code;
	}

	/**
	 * The answer as plain data.
	 *
	 * @return array{code: string, detail: string, revision: int, data: array<string, mixed>}
	 */
	public function to_array(): array {
		return array(
			'code'     => $this->code,
			'detail'   => $this->detail,
			'revision' => $this->revision,
			'data'     => $this->data,
		);
	}
}
