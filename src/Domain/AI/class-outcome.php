<?php
/**
 * What one run of the gateway ended in.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The result of one call through the gateway, as plain data: a status word, a detail word, the answer (only when the provider answered something that could be read), the call of the ledger and the tokens that were held
 * for it. The status words:
 *  - OK: the provider answered with a completed message and its usage; the answer holds the text (still only data) and the ledger call is settled.
 *  - DISABLED: the settings do not allow a call (the word says which: disabled, no_model, no_key, no_budget, key_missing, key_changed). Nothing was sent.
 *  - LOCKED: the secret store cannot be opened (the word says why). Nothing was sent.
 *  - STALE: something changed while the call was being made ready (the model, the settings or the key). Nothing was spent.
 *  - BUDGET: the budget has no room (the word says which cap) or the count of the provider says that the call is larger than the worst case that was reserved. Nothing was sent that costs tokens.
 *  - PROVIDER: no usable answer: the count could not be had, or the provider answered with an error, a refusal, an incomplete or unreadable answer, or none. The answer (when there is one) holds the state and the fixed
 *    word, and the ledger call says what it was counted as: settled (the usage is known), unknown (it may have been billed: held and never zero), or released (nothing was sent).
 */
final class Outcome {

	/**
	 * The statuses.
	 */
	public const OK       = 'ok';
	public const DISABLED = 'disabled';
	public const LOCKED   = 'locked';
	public const STALE    = 'stale';
	public const BUDGET   = 'budget';
	public const PROVIDER = 'provider';

	/**
	 * Creates the outcome.
	 *
	 * @param string      $status   One of the statuses.
	 * @param string      $word     A fixed word that says more, empty for none.
	 * @param Answer|null $answer   The answer of the provider, null when there is none.
	 * @param int         $call     The identifier of the ledger call, 0 when none was made.
	 * @param int         $reserved The tokens that were held for the call when it ended, 0 for none.
	 * @param int         $counted  The input tokens the provider counted, 0 when it did not.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $word = '',
		public readonly ?Answer $answer = null,
		public readonly int $call = 0,
		public readonly int $reserved = 0,
		public readonly int $counted = 0,
	) {
	}

	/**
	 * Whether the call ended with a completed message.
	 */
	public function ok(): bool {
		return self::OK === $this->status && null !== $this->answer && Answer::OK === $this->answer->state;
	}
}
