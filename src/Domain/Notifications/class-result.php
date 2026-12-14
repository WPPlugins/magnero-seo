<?php
/**
 * The answer of a call of the notifications.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * The answer of one call of the management as plain data for any transport (the screen, a tool, a command): a fixed code, a short fixed detail word, the revision the caller must base its next change on, and a
 * small bag of counters, fixed words and lists. It never holds an input value, an address, a secret, a message text, a response body or a message of another server.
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
	 * The module is switched off; nothing was planned, sent or scheduled.
	 */
	public const DISABLED = 'disabled';

	/**
	 * The input was refused; the detail names the field. Nothing was changed.
	 */
	public const INVALID = 'invalid';

	/**
	 * The stored document is not the one the change was based on (the revision differs, or somebody wrote in between). Nothing was changed.
	 */
	public const STALE = 'stale';

	/**
	 * A stored document is of a newer version or damaged and is never replaced. Nothing was changed.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * The secret store cannot be opened (no server key, another key, damaged, newer, no cipher; the detail says which). Nothing was changed.
	 */
	public const LOCKED = 'locked';

	/**
	 * The thing is not there (no such recipient, delivery or webhook).
	 */
	public const NOT_FOUND = 'not_found';

	/**
	 * Nothing to do (nothing waits, nothing is due, nothing changed).
	 */
	public const NOTHING = 'nothing';

	/**
	 * Another run or another change holds what the call needs right now.
	 */
	public const BUSY = 'busy';

	/**
	 * The call needed something that is not there or not allowed yet (a channel that is off, a webhook that is not stored); the detail says which.
	 */
	public const UNAVAILABLE = 'unavailable';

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
