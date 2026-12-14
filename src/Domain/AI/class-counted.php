<?php
/**
 * What the provider answered to a request to count the input tokens.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The answer to one count request: the estimate of the input tokens the provider made (a whole number from 1; the count is an estimate and no promise about a bill) or a fixed word that says why there is none. It is
 * a disclosure of the content like the message request, and it is free of charge but under limits of its own, so a count that fails costs no tokens of the budget: the reservation that was made for the call is given
 * back and the costly call is NOT made ("count_failed"). A count that cannot be had is never replaced by a guess.
 */
final class Counted {

	/**
	 * Creates the value; the named constructors are the way in.
	 *
	 * @param int    $tokens The input tokens counted, 0 when there is none.
	 * @param string $word   An empty text for a count, a fixed word that says why there is none otherwise.
	 */
	private function __construct(
		public readonly int $tokens,
		public readonly string $word,
	) {
	}

	/**
	 * A count.
	 *
	 * @param int $tokens The input tokens, at least 1.
	 */
	public static function of( int $tokens ): self {
		return $tokens < 1 ? new self( 0, 'unexpected' ) : new self( $tokens, '' );
	}

	/**
	 * No count.
	 *
	 * @param string $word A fixed word: "error" (the provider answered with an error status), "timeout", "transport", "too_large", "not_json", "unexpected", "key" (nothing was sent: the key could not be opened) or "blocked".
	 */
	public static function none( string $word ): self {
		return new self( 0, $word );
	}

	/**
	 * Whether there is a count.
	 */
	public function ok(): bool {
		return $this->tokens > 0 && '' === $this->word;
	}
}
