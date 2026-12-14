<?php
/**
 * The answer of an IndexNow call.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

/**
 * The answer of one call of the IndexNow management as plain data for any transport (the screen, a tool): a fixed code, a short fixed detail word,
 * the revision the caller must base its next change on and a small bag of counters and fixed words. It never holds an input value, a key, an
 * address, a page ID list, a response body or a message of the other server.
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
	 * The module is switched off; nothing was sent, queued or served.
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
	 * The key store cannot be opened (no server key, another key, damaged, newer, no cipher; the detail says which). Nothing was changed.
	 */
	public const LOCKED = 'locked';

	/**
	 * There is no key yet.
	 */
	public const NO_KEY = 'no_key';

	/**
	 * The home address cannot be used (not https, not a plain host name); the detail says why.
	 */
	public const ORIGIN = 'origin';

	/**
	 * Nothing to do (nothing waits, nothing is due).
	 */
	public const NOTHING = 'nothing';

	/**
	 * Another run or another change holds what the call needs right now.
	 */
	public const BUSY = 'busy';

	/**
	 * The call needed the other server and it did not say yes (the key file is not reachable, the service answered with a failure). It can also mean
	 * that a local read of the eligibility of the pages failed (the detail judge_unavailable). When pages were being queued, nothing was queued. When
	 * a run was sending, no further request is made after the failure and the pages that are not settled stay queued; pages an earlier request of the
	 * same run already submitted stay submitted and counted (a request that was sent is never undone).
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The write did not end with the data stored as given, or something else went wrong.
	 */
	public const FAILED = 'failed';

	/**
	 * Creates the answer.
	 *
	 * @param string                    $code     One of the codes above.
	 * @param string                    $detail   A short fixed word that says more (a field name, a state), empty for none.
	 * @param int                       $revision The revision to base the next change on, 0 for none.
	 * @param array<string, int|string> $data     Counters and fixed words, nothing else.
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
	 * @return array{code: string, detail: string, revision: int, data: array<string, int|string>}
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
