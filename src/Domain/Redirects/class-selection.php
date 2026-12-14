<?php
/**
 * The answer of RuleMatcher and the position of the rule that gave it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use InvalidArgumentException;

/**
 * A MatchResult together with the original, zero-based position in the list of rules of the rule that decided it, or null when
 * no single rule decided it. It is a pure, immutable value; it holds no rule, no request and no input.
 *
 * The position is the place of the rule in the list the caller handed to RuleMatcher::first_selection(), counted in the order
 * the list has (the keys of the array are not used), and it comes from the decision itself: the matcher knows which rule it was
 * running when it stopped. It is never worked out afterwards by comparing results, which cannot tell two rules apart that give
 * the same status, destination and captures.
 *
 * Which results have a position:
 *  - a match (the rule that applies);
 *  - an invalid destination (invalid_input with the reason "destination": the rule whose target, with the captures put in,
 *    Rule refuses);
 *  - a regex error of one rule (regex_limit or regex_failed: the rule that could not be run).
 *
 * Which have none, because no single rule decided them: no match, an invalid request (request_path or request_query) and a
 * regex error of the whole set (regex_budget: more regex rules than one call may run).
 */
final class Selection {

	/**
	 * Builds a selection; use of().
	 *
	 * @param MatchResult $result   The answer.
	 * @param int|null    $position The original zero-based position of the rule that decided it, or null.
	 */
	private function __construct( public readonly MatchResult $result, public readonly ?int $position ) {
	}

	/**
	 * A selection of a result and, when a single rule decided it, that rule's position.
	 *
	 * @param MatchResult $result   The answer.
	 * @param int|null    $position The original zero-based position of the rule, or null when the result has no rule.
	 * @throws InvalidArgumentException When a result that needs a rule has none, or one that has none is given a position, or the
	 *                                  position is negative; the message is fixed.
	 */
	public static function of( MatchResult $result, ?int $position = null ): self {
		if ( null !== $position && $position < 0 ) {
			throw new InvalidArgumentException( 'The position of a selected rule is a zero-based list position.' );
		}

		if ( self::needs_rule( $result ) !== ( null !== $position ) ) {
			throw new InvalidArgumentException( 'A match, an invalid destination and a regex failure of one rule have the position of that rule; every other result has none.' );
		}

		return new self( $result, $position );
	}

	/**
	 * Whether a single rule decided the result (see the class comment).
	 */
	public function has_rule(): bool {
		return null !== $this->position;
	}

	/**
	 * Whether a result is one that a single rule decided.
	 *
	 * @param MatchResult $result The answer.
	 */
	private static function needs_rule( MatchResult $result ): bool {
		return match ( $result->kind ) {
			MatchResult::MATCHED       => true,
			MatchResult::INVALID_INPUT => MatchResult::REASON_DESTINATION === $result->reason,
			MatchResult::REGEX_ERROR   => MatchResult::REASON_REGEX_BUDGET !== $result->reason,
			default                    => false,
		};
	}
}
