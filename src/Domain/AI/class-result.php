<?php
/**
 * The answer of a call of the AI management.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The answer of one call of the management as plain data for any transport (the screen, a tool, a command): a fixed code, a short fixed detail word, the revision the caller must base its next change on, and a small bag
 * of counters, fixed words and lists. It never holds an input value, the key, the request, a message of the provider or the text of an answer that was not validated.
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
	 * The module is switched off or not ready (no model, no key, no budget, no post type); the detail says which. Nothing was sent.
	 */
	public const DISABLED = 'disabled';

	/**
	 * The input was refused; the detail names the field or the reason. Nothing was changed.
	 */
	public const INVALID = 'invalid';

	/**
	 * What the call was based on is not what is stored (the revision differs, somebody wrote in between, the content, the model or the prompts changed). Nothing was changed.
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
	 * The thing is not there (no such preview, draft, batch or object).
	 */
	public const NOT_FOUND = 'not_found';

	/**
	 * Nothing to do.
	 */
	public const NOTHING = 'nothing';

	/**
	 * The budget has no room for the call, or the call may not be paid for; the detail says which cap. Nothing was sent.
	 */
	public const BUDGET = 'budget';

	/**
	 * The call needs a consent that is missing, was given for another payload or has expired or been used. Nothing was sent.
	 */
	public const CONSENT = 'consent';

	/**
	 * The call needs something that is not there yet (the way to write a suggestion is not wired, the provider contract of the kind is not established); the detail says which.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The provider did not give an answer that can be used (an error, a refusal, an incomplete or unreadable answer, no answer at all); the detail says which. What the call cost is in the ledger, never taken for zero.
	 */
	public const PROVIDER = 'provider';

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
