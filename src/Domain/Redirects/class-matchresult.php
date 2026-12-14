<?php
/**
 * The typed outcome of matching one request against redirect rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use InvalidArgumentException;

/**
 * What RuleMatcher answers for one request: no match, a match, invalid input or a regex budget/runtime error. It is a pure,
 * immutable value; it holds no WordPress object, no request and no input that failed.
 *
 * - no_match: no enabled rule applies. Nothing else is carried.
 * - match: a rule applies. It carries the status (301, 302, 307, 308 or 410), the destination (the target, with the regex
 *   captures put in; empty for 410), the captures (the whole match and at most 99 groups, empty text for a group that did
 *   not take part; empty for the other match types), the query policy of the rule, the raw query bytes that go on to the
 *   destination (empty unless the policy passes some) and the location, which is the destination with those bytes merged in.
 *   The destination and the location are both checked with Rule before a match can exist, so a match never carries an
 *   address that Rule would refuse as a target. They are shapes, not permissions: the WordPress adapter still has to use
 *   wp_safe_redirect() and to decide which hosts are allowed.
 * - invalid_input: the request path or query, or the destination a rule would produce, is not valid. The reason is one of
 *   REASON_REQUEST_PATH, REASON_REQUEST_QUERY and REASON_DESTINATION. Nothing of the input is kept.
 * - regex_error: a regex rule could not be run to an answer (REASON_REGEX_LIMIT for a PCRE backtrack, recursion or JIT stack
 *   limit, REASON_REGEX_FAILED for any other PCRE error, REASON_REGEX_BUDGET for more regex rules than one request may run).
 *   This is not a no match and no other rule is tried after it: the caller does not redirect and has no fallback destination.
 *
 * Every reason is a fixed word. Nothing here takes an error message from PCRE or from the input.
 */
final class MatchResult {

	public const NO_MATCH      = 'no_match';
	public const MATCHED       = 'match';
	public const INVALID_INPUT = 'invalid_input';
	public const REGEX_ERROR   = 'regex_error';

	public const REASON_NONE          = '';
	public const REASON_REQUEST_PATH  = 'request_path';
	public const REASON_REQUEST_QUERY = 'request_query';
	public const REASON_DESTINATION   = 'destination';
	public const REASON_REGEX_LIMIT   = 'regex_limit';
	public const REASON_REGEX_FAILED  = 'regex_failed';
	public const REASON_REGEX_BUDGET  = 'regex_budget';

	/**
	 * The most captures a match carries: the whole match and the groups 1 to 99.
	 */
	public const MAX_CAPTURES = 100;

	/**
	 * Builds a result; use the named constructors.
	 *
	 * @param string   $kind            One of the kind constants.
	 * @param string   $reason          One of the reason constants, empty unless the kind is invalid_input or regex_error.
	 * @param int      $status          The status of a match, 0 for every other kind.
	 * @param string   $destination     The destination of a match, empty for every other kind and for 410.
	 * @param string   $location        The destination with the forwarded query merged in, empty like the destination.
	 * @param string[] $captures        The captures of a match.
	 * @param string   $query_policy    A query mode of MatchRule for a match, empty for every other kind.
	 * @param string   $forwarded_query The raw query bytes that go on to the destination.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $reason,
		public readonly int $status,
		public readonly string $destination,
		public readonly string $location,
		public readonly array $captures,
		public readonly string $query_policy,
		public readonly string $forwarded_query
	) {
	}

	/**
	 * No enabled rule applies.
	 */
	public static function no_match(): self {
		return new self( self::NO_MATCH, self::REASON_NONE, 0, '', '', array(), '', '' );
	}

	/**
	 * A rule applies.
	 *
	 * @param int      $status          One of Rule::STATUSES.
	 * @param string   $destination     The expanded target; empty for 410 and a valid redirect target (Rule) otherwise.
	 * @param string[] $captures        A list of at most 100 strings.
	 * @param string   $query_policy    One of the query modes of MatchRule.
	 * @param string   $forwarded_query Raw query bytes (MatchRule::valid_query()); empty for a 410 and for the modes that pass none.
	 * @throws InvalidArgumentException When a part is not valid or the location Rule would refuse; the message is fixed.
	 */
	public static function matched( int $status, string $destination, array $captures, string $query_policy, string $forwarded_query = '' ): self {
		if ( ! in_array( $status, Rule::STATUSES, true ) ) {
			throw new InvalidArgumentException( 'The status of a match is 301, 302, 307, 308 or 410.' );
		}

		if ( ! in_array( $query_policy, MatchRule::QUERY_MODES, true ) ) {
			throw new InvalidArgumentException( 'The query policy of a match is one of the query modes of a match rule.' );
		}

		if ( ! array_is_list( $captures ) || count( $captures ) > self::MAX_CAPTURES ) {
			throw new InvalidArgumentException( 'The captures of a match are a list of at most 100 strings.' );
		}

		foreach ( $captures as $capture ) {
			if ( ! is_string( $capture ) ) {
				throw new InvalidArgumentException( 'The captures of a match are a list of at most 100 strings.' );
			}
		}

		$passes = in_array( $query_policy, array( MatchRule::QUERY_IGNORE_AND_PASS, MatchRule::QUERY_IGNORE_EXCEPT_UTM ), true );

		if ( '' !== $forwarded_query && ( ! $passes || Rule::GONE === $status || MatchRule::valid_query( $forwarded_query ) !== $forwarded_query ) ) {
			throw new InvalidArgumentException( 'Only a redirect with a passing query policy carries a valid raw query.' );
		}

		$location = self::merge( $destination, $forwarded_query );

		// Rule is the judge of both: the destination as the rule's target and the location as the address that is sent.
		self::check_target( $destination, $status );
		self::check_target( $location, $status );

		return new self( self::MATCHED, self::REASON_NONE, $status, $destination, $location, $captures, $query_policy, $forwarded_query );
	}

	/**
	 * The request, or the destination a rule would produce, is not valid.
	 *
	 * @param string $reason REASON_REQUEST_PATH, REASON_REQUEST_QUERY or REASON_DESTINATION.
	 * @throws InvalidArgumentException When the reason is not one of those.
	 */
	public static function invalid_input( string $reason ): self {
		if ( ! in_array( $reason, array( self::REASON_REQUEST_PATH, self::REASON_REQUEST_QUERY, self::REASON_DESTINATION ), true ) ) {
			throw new InvalidArgumentException( 'The reason of invalid input is request_path, request_query or destination.' );
		}

		return new self( self::INVALID_INPUT, $reason, 0, '', '', array(), '', '' );
	}

	/**
	 * A regex rule could not be run to an answer.
	 *
	 * @param string $reason REASON_REGEX_LIMIT, REASON_REGEX_FAILED or REASON_REGEX_BUDGET.
	 * @throws InvalidArgumentException When the reason is not one of those.
	 */
	public static function regex_error( string $reason ): self {
		if ( ! in_array( $reason, array( self::REASON_REGEX_LIMIT, self::REASON_REGEX_FAILED, self::REASON_REGEX_BUDGET ), true ) ) {
			throw new InvalidArgumentException( 'The reason of a regex error is regex_limit, regex_failed or regex_budget.' );
		}

		return new self( self::REGEX_ERROR, $reason, 0, '', '', array(), '', '' );
	}

	/**
	 * Whether a rule applies.
	 */
	public function is_match(): bool {
		return self::MATCHED === $this->kind;
	}

	/**
	 * Whether the answer is "gone" (a 410 match).
	 */
	public function is_gone(): bool {
		return self::MATCHED === $this->kind && Rule::GONE === $this->status;
	}

	/**
	 * Whether the answer is a redirect: a match with a status other than 410.
	 */
	public function is_redirect(): bool {
		return self::MATCHED === $this->kind && Rule::GONE !== $this->status;
	}

	/**
	 * Merges raw query bytes into a destination: before its fragment, with "?" when it has no query yet and with "&" when it
	 * has one (not doubled when the destination already ends in "?" or "&"). Nothing is parsed, decoded or reordered, and
	 * an empty query changes nothing.
	 *
	 * @param string $destination A destination.
	 * @param string $query       Raw query bytes, without the leading question mark.
	 */
	private static function merge( string $destination, string $query ): string {
		if ( '' === $query ) {
			return $destination;
		}

		$mark     = strpos( $destination, '#' );
		$base     = false === $mark ? $destination : substr( $destination, 0, $mark );
		$fragment = false === $mark ? '' : substr( $destination, $mark );

		if ( ! str_contains( $base, '?' ) ) {
			$joiner = '?';
		} elseif ( str_ends_with( $base, '?' ) || str_ends_with( $base, '&' ) ) {
			$joiner = '';
		} else {
			$joiner = '&';
		}

		return $base . $joiner . $query . $fragment;
	}

	/**
	 * Refuses a target that Rule would refuse for this status: a 410 has an empty target, every other status needs a valid one.
	 *
	 * @param string $target Destination or location.
	 * @param int    $status A status of Rule::STATUSES.
	 * @throws InvalidArgumentException When Rule refuses it; the message is fixed.
	 */
	private static function check_target( string $target, int $status ): void {
		try {
			Rule::create( '/', $target, $status );
		} catch ( InvalidArgumentException ) {
			throw new InvalidArgumentException( 'The destination of a match is empty for 410 and an address Rule accepts as a target otherwise.' );
		}
	}
}
