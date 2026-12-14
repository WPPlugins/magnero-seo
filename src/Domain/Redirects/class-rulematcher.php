<?php
/**
 * Applies redirect match rules to one request, fail closed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use InvalidArgumentException;

/**
 * Decides, for one request path and query, whether a MatchRule applies and what the answer is. It is pure: it reads only its
 * arguments, keeps nothing between calls, and uses no WordPress function, database, HTTP function or global state (the PHP
 * error handler is replaced for the length of one PCRE call and put back). It never logs: no input, pattern or target leaves it.
 *
 * The request: the path has to be valid for Rule (origin-form, ASCII path bytes, valid escapes, no dot segment, at most 2048
 * bytes) and is compared in its canonical form (hex digits in upper case, ASCII unreserved escapes decoded); the query is the
 * query string without the leading question mark and has to pass MatchRule::valid_query() (at most 2048 bytes). An invalid path
 * or query is an invalid_input result, whatever the rules are; no rule is tried.
 *
 * One rule (evaluate): a disabled rule is no match. The query is judged first because it is cheap, then the path by the match
 * type, then the destination is built (the target as it is, or the template with the captures put in, literally) and handed to
 * MatchResult::matched(), which has Rule check it. A destination that Rule refuses is an invalid_input result with the reason
 * "destination": this matcher never swaps in another destination. A PCRE failure of a regex rule is a regex_error result, never
 * a no match: the immediate preg_last_error() is read after every preg_match() and after the references of a template are put
 * in, and a backtrack, recursion or JIT stack limit is reason regex_limit, any other error (an expression that no longer
 * compiles, an internal error) regex_failed. The checks of the request (path and query) read bytes, so no PCRE error can let an
 * invalid request through.
 *
 * Several rules (first_match and first_selection): the rules come in the order the caller keeps them (the database id order), and
 * only enabled rules count. first_selection() gives the same answer and the original position of the rule that decided it. The
 * most specific kind goes first: an exact path with an exact query mode, then the other exact rules, then starts_with
 * and ends_with together (the longer source first), then contains (the longer source first), then regex. Rules of the same kind and
 * length keep the order they came in. The first rule that matches is the answer, and so is the first invalid_input or regex_error:
 * after one of those no later rule is tried, so a failed regex can never lead to another redirect. At most MAX_REGEX_RULES enabled
 * regex rules may be in the list; with more, the answer is regex_error with the reason regex_budget when the matching gets to the
 * regex rules, and nothing before them is affected.
 *
 * The PCRE time boundary is the work limit in every expression (MatchRule::LIMIT_MATCH), the byte caps (pattern 512, path and
 * query 2048) and the cap on regex rules, not the clock: nothing here claims a wall-clock timeout.
 *
 * @phpstan-type Pair array{name: string, value: string, raw: string}
 */
final class RuleMatcher {

	/**
	 * The most enabled regex rules one request may run. The limit is on the work a request can spend on regex rules (at most
	 * this many expressions, each stopped by the PCRE match limit), not on time: a sample of runaway patterns measured on PHP
	 * 8.3.33 with PCRE 10.46 stopped at the match limit in well under a millisecond each, but no general time bound follows
	 * from a few measured patterns and none is claimed.
	 */
	public const MAX_REGEX_RULES = 100;

	/**
	 * Decides one rule for one request.
	 *
	 * @param MatchRule $rule          The rule.
	 * @param mixed     $request_path  The path of the request, any type, without its query.
	 * @param mixed     $request_query The query string of the request without the question mark, any type.
	 */
	public static function evaluate( MatchRule $rule, mixed $request_path, mixed $request_query = '' ): MatchResult {
		$request = self::request( $request_path, $request_query );

		return $request instanceof MatchResult ? $request : self::decide( $rule, $request['path'], $request['query'] );
	}

	/**
	 * Decides a list of rules for one request: the first rule that applies, by specificity and then by the order given.
	 *
	 * This is first_selection() without the position of the rule: the answer is exactly the result of that call, from the same
	 * decision (see decide_list()); no Selection value is built for it.
	 *
	 * @param mixed $rules         A list of MatchRule in the order the caller keeps them.
	 * @param mixed $request_path  The path of the request, any type, without its query.
	 * @param mixed $request_query The query string of the request without the question mark, any type.
	 * @throws InvalidArgumentException When the rules are not an array of MatchRule; the message is fixed.
	 */
	public static function first_match( mixed $rules, mixed $request_path, mixed $request_query = '' ): MatchResult {
		return self::decide_list( $rules, $request_path, $request_query )[0];
	}

	/**
	 * Decides a list of rules for one request and says which rule decided it: the answer of first_match() and, when a single rule
	 * decided it, the original zero-based position of that rule in the list handed in (the keys of the array are not used; see
	 * Selection for which results have a position). The position is taken from the rule the matcher was running, never inferred
	 * from the result, so two rules that give the same status, destination and captures are told apart.
	 *
	 * The order is the one ordered() writes, and only that one: the most specific kind first, then the caller's order.
	 *
	 * @param mixed $rules         A list of MatchRule in the order the caller keeps them.
	 * @param mixed $request_path  The path of the request, any type, without its query.
	 * @param mixed $request_query The query string of the request without the question mark, any type.
	 * @throws InvalidArgumentException When the rules are not an array of MatchRule; the message is fixed.
	 */
	public static function first_selection( mixed $rules, mixed $request_path, mixed $request_query = '' ): Selection {
		$decision = self::decide_list( $rules, $request_path, $request_query );

		return Selection::of( $decision[0], $decision[1] );
	}

	/**
	 * The reason word for a PCRE error code from preg_last_error(): regex_limit for the backtrack, recursion and JIT stack
	 * limits, regex_failed for everything else (an internal error, a bad UTF-8 error, an unknown code, no code at all).
	 *
	 * @param int $preg_error The value of preg_last_error().
	 */
	public static function error_reason( int $preg_error ): string {
		return in_array( $preg_error, array( PREG_BACKTRACK_LIMIT_ERROR, PREG_RECURSION_LIMIT_ERROR, PREG_JIT_STACKLIMIT_ERROR ), true ) ? MatchResult::REASON_REGEX_LIMIT : MatchResult::REASON_REGEX_FAILED;
	}

	/**
	 * The one decision of a list of rules for one request: the result and the original position of the rule that decided it. Both
	 * first_match() and first_selection() are this call, so the order (ordered()) and the fail-closed behaviour are written once.
	 *
	 * @param mixed $rules         A list of MatchRule in the order the caller keeps them.
	 * @param mixed $request_path  The path of the request, any type, without its query.
	 * @param mixed $request_query The query string of the request without the question mark, any type.
	 * @return array{0: MatchResult, 1: int|null} The result, and the position of the rule that decided it or null.
	 * @throws InvalidArgumentException When the rules are not an array of MatchRule; the message is fixed.
	 */
	private static function decide_list( mixed $rules, mixed $request_path, mixed $request_query ): array {
		if ( ! is_array( $rules ) ) {
			throw new InvalidArgumentException( 'The rules are a list of match rules.' );
		}

		foreach ( $rules as $rule ) {
			if ( ! $rule instanceof MatchRule ) {
				throw new InvalidArgumentException( 'The rules are a list of match rules.' );
			}
		}

		$request = self::request( $request_path, $request_query );

		if ( $request instanceof MatchResult ) {
			return array( $request, null );
		}

		$ordered     = self::ordered( array_values( $rules ) );
		$regex_rules = count(
			array_filter(
				$ordered,
				static fn ( array $entry ): bool => MatchRule::REGEX === $entry[1]->match_type
			)
		);

		foreach ( $ordered as $entry ) {
			if ( MatchRule::REGEX === $entry[1]->match_type && $regex_rules > self::MAX_REGEX_RULES ) {
				return array( MatchResult::regex_error( MatchResult::REASON_REGEX_BUDGET ), null );
			}

			$result = self::decide( $entry[1], $request['path'], $request['query'] );

			if ( MatchResult::NO_MATCH !== $result->kind ) {
				return array( $result, $entry[0] );
			}
		}

		return array( MatchResult::no_match(), null );
	}

	/**
	 * The canonical request path and the checked query, or an invalid_input result.
	 *
	 * @param mixed $path  Request path.
	 * @param mixed $query Request query.
	 * @return array{path: string, query: string}|MatchResult
	 */
	private static function request( mixed $path, mixed $query ): array|MatchResult {
		$canonical = Rule::normalize_source( $path );

		if ( null === $canonical ) {
			return MatchResult::invalid_input( MatchResult::REASON_REQUEST_PATH );
		}

		$checked = MatchRule::valid_query( $query );

		if ( null === $checked ) {
			return MatchResult::invalid_input( MatchResult::REASON_REQUEST_QUERY );
		}

		return array(
			'path'  => $canonical,
			'query' => $checked,
		);
	}

	/**
	 * Decides one rule for a checked request.
	 *
	 * @param MatchRule $rule  The rule.
	 * @param string    $path  Canonical request path.
	 * @param string    $query Checked request query.
	 */
	private static function decide( MatchRule $rule, string $path, string $query ): MatchResult {
		if ( ! $rule->enabled ) {
			return MatchResult::no_match();
		}

		$forwarded = self::forwarded_query( $rule, $query );

		if ( null === $forwarded ) {
			return MatchResult::no_match();
		}

		$captures = self::path_captures( $rule, $path );

		if ( $captures instanceof MatchResult ) {
			return $captures;
		}

		if ( null === $captures ) {
			return MatchResult::no_match();
		}

		$destination = MatchRule::REGEX === $rule->match_type ? self::expand( $rule->target, $captures ) : $rule->target;

		// A PCRE failure while the references are put in is a regex_error: there is no destination to hand on.
		if ( $destination instanceof MatchResult ) {
			return $destination;
		}

		try {
			return MatchResult::matched( $rule->status, $destination, $captures, $rule->query_mode, Rule::GONE === $rule->status ? '' : $forwarded );
		} catch ( InvalidArgumentException ) {
			return MatchResult::invalid_input( MatchResult::REASON_DESTINATION );
		}
	}

	/**
	 * Whether the path matches and what it captured: null for no match, the captures (the whole match and the groups for a regex
	 * rule, none for the other types) for a match, a regex_error result when PCRE failed.
	 *
	 * @param MatchRule $rule The rule.
	 * @param string    $path Canonical request path.
	 * @return string[]|MatchResult|null
	 */
	private static function path_captures( MatchRule $rule, string $path ): array|MatchResult|null {
		if ( MatchRule::REGEX === $rule->match_type ) {
			return self::run_pattern( $rule->pattern, $path, $rule->groups );
		}

		$subject = $rule->ignore_case ? strtolower( $path ) : $path;
		$needle  = $rule->ignore_case ? strtolower( $rule->source_path ) : $rule->source_path;

		$found = match ( $rule->match_type ) {
			MatchRule::EXACT       => $subject === $needle,
			MatchRule::CONTAINS    => str_contains( $subject, $needle ),
			MatchRule::STARTS_WITH => str_starts_with( $subject, $needle ),
			default                => str_ends_with( $subject, $needle ),
		};

		return $found ? array() : null;
	}

	/**
	 * Runs a compiled expression on the subject and reads the PCRE error at once.
	 *
	 * @param string $expression The full expression of a regex rule.
	 * @param string $subject    Canonical request path.
	 * @param int    $groups     Capturing groups of the pattern.
	 * @return string[]|MatchResult|null Null for no match, the captures for a match, a regex_error result for any failure.
	 */
	private static function run_pattern( string $expression, string $subject, int $groups ): array|MatchResult|null {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Swallows the E_WARNING PHP raises for an expression that no longer compiles (stale stored data), for the length of one call and restored in finally: the warning would put the pattern into a log.
		set_error_handler( static fn (): bool => true );

		try {
			$matches = array();
			$result  = preg_match( $expression, $subject, $matches, PREG_UNMATCHED_AS_NULL );
			$error   = preg_last_error();
		} finally {
			restore_error_handler();
		}

		if ( false === $result || PREG_NO_ERROR !== $error ) {
			return MatchResult::regex_error( self::error_reason( $error ) );
		}

		if ( 0 === $result ) {
			return null;
		}

		$captures = array();
		$last     = min( $groups, MatchRule::MAX_GROUP_REFERENCE );

		for ( $index = 0; $index <= $last; ++$index ) {
			$captures[] = (string) ( $matches[ $index ] ?? '' );
		}

		return $captures;
	}

	/**
	 * The template with its references put in: "$$" is "$", "$n" and "${n}" are the captures by number, written as they are
	 * (never decoded, never read as a replacement pattern), and every other "$" stays. The numbers were checked when the rule was
	 * made; a number that is not there now (stale data) comes out as empty text. A template without a dollar sign is returned as
	 * it is, with no PCRE call. When PCRE fails on a template that has one, the answer is a regex_error result, never an empty
	 * or a half-written destination.
	 *
	 * @param string   $template A regex target template.
	 * @param string[] $captures The captures of the match.
	 */
	private static function expand( string $template, array $captures ): string|MatchResult {
		if ( ! str_contains( $template, '$' ) ) {
			return $template;
		}

		$expanded = preg_replace_callback(
			MatchRule::TEMPLATE_TOKEN,
			static function ( array $token ) use ( $captures ): string {
				if ( '$' === $token[1] ) {
					return '$';
				}

				return $captures[ (int) ( $token[3] ?? $token[2] ?? '' ) ] ?? '';
			},
			$template
		);
		$error    = preg_last_error();

		if ( null === $expanded || PREG_NO_ERROR !== $error ) {
			return MatchResult::regex_error( self::error_reason( $error ) );
		}

		return $expanded;
	}

	/**
	 * Whether the query fits the rule, and the raw bytes it hands on: null when it does not fit, otherwise the bytes to carry
	 * to the destination (empty unless the mode passes some).
	 *
	 * @param MatchRule $rule  The rule.
	 * @param string    $query Checked request query.
	 */
	private static function forwarded_query( MatchRule $rule, string $query ): ?string {
		if ( MatchRule::QUERY_IGNORE === $rule->query_mode ) {
			return '';
		}

		if ( MatchRule::QUERY_IGNORE_AND_PASS === $rule->query_mode ) {
			return $query;
		}

		$wanted = self::pairs( $rule->source_query );
		$given  = self::pairs( $query );

		if ( MatchRule::QUERY_EXACT === $rule->query_mode ) {
			// An empty configured query is the empty request query and nothing else: "&" and "&&" are not empty.
			if ( '' === $rule->source_query ) {
				return '' === $query ? '' : null;
			}

			return self::same_pairs( $wanted, $given ) ? '' : null;
		}

		$wanted = self::utm_pairs( $wanted );
		$given  = self::utm_pairs( $given );

		return self::same_pairs( $wanted, $given ) ? implode( '&', array_column( $given, 'raw' ) ) : null;
	}

	/**
	 * The name/value pairs of a query in the order they were written: segments split at "&", empty segments dropped, each cut
	 * at its first "=" and both halves decoded as application/x-www-form-urlencoded ("+" is a space, escapes are decoded; the
	 * escapes are valid because the query was checked). The raw segment is kept for passing on.
	 *
	 * @param string $query A checked query.
	 * @return array<int, Pair>
	 */
	private static function pairs( string $query ): array {
		$pairs = array();

		foreach ( explode( '&', $query ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}

			$equals  = strpos( $segment, '=' );
			$pairs[] = array(
				'name'  => urldecode( false === $equals ? $segment : substr( $segment, 0, $equals ) ),
				'value' => urldecode( false === $equals ? '' : substr( $segment, $equals + 1 ) ),
				'raw'   => $segment,
			);
		}

		return $pairs;
	}

	/**
	 * The pairs whose decoded name starts with "utm_" (ASCII case-insensitive), in their order.
	 *
	 * @param array<int, Pair> $pairs Pairs of a query.
	 * @return array<int, Pair>
	 */
	private static function utm_pairs( array $pairs ): array {
		return array_values(
			array_filter(
				$pairs,
				static fn ( array $pair ): bool => 0 === strncasecmp( $pair['name'], 'utm_', 4 )
			)
		);
	}

	/**
	 * Whether two lists hold the same pairs as multisets: the order does not matter, a repeated pair counts as often as it is
	 * repeated, and "a" and "a=" are the same pair.
	 *
	 * @param array<int, Pair> $first  Pairs.
	 * @param array<int, Pair> $second Pairs.
	 */
	private static function same_pairs( array $first, array $second ): bool {
		$signature = static fn ( array $pair ): string => strlen( $pair['name'] ) . ':' . $pair['name'] . $pair['value'];
		$first     = array_map( $signature, $first );
		$second    = array_map( $signature, $second );

		sort( $first, SORT_STRING );
		sort( $second, SORT_STRING );

		return $first === $second;
	}

	/**
	 * The enabled rules in the order they are tried, each with its original position in the list: the one place that orders
	 * rules.
	 *
	 * @param array<int, MatchRule> $rules The rules in the caller's order.
	 * @return array<int, array{0: int, 1: MatchRule}> The position and the rule, in the order they are tried.
	 */
	private static function ordered( array $rules ): array {
		$entries = array();

		foreach ( $rules as $index => $rule ) {
			if ( ! $rule->enabled ) {
				continue;
			}

			$length = in_array( $rule->match_type, array( MatchRule::STARTS_WITH, MatchRule::ENDS_WITH, MatchRule::CONTAINS ), true ) ? strlen( $rule->source_path ) : 0;
			$tier   = match ( $rule->match_type ) {
				MatchRule::EXACT       => MatchRule::QUERY_EXACT === $rule->query_mode ? 0 : 1,
				MatchRule::STARTS_WITH, MatchRule::ENDS_WITH => 2,
				MatchRule::CONTAINS    => 3,
				default                => 4,
			};

			$entries[] = array( $tier, -$length, $index, $rule );
		}

		usort(
			$entries,
			static fn ( array $a, array $b ): int => array( $a[0], $a[1], $a[2] ) <=> array( $b[0], $b[1], $b[2] )
		);

		return array_map( static fn ( array $entry ): array => array( $entry[2], $entry[3] ), $entries );
	}
}
