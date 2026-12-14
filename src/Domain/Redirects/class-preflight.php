<?php
/**
 * The audit of the chain of redirect rules that a first answer starts, run before that answer is applied.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use Closure;
use Throwable;

/**
 * Follows, for one front end request that a rule already answers, the location of that answer through the rules the redirect adapter
 * would meet on the next GET or HEAD requests, and says whether the first answer may be applied. It looks for a chain that loops or
 * that is longer than the hop bound, which is what a single-hop guard cannot see (A to B to A, a cycle of three, a chain that only
 * differs in a fragment or in the spelling of an escape, a path or a query that keeps growing). It is pure: it uses no WordPress
 * function, no global, no clock, no database and no network of its own, keeps nothing between two calls, writes nothing and logs
 * nothing. The only way to the rules is the lookup closure it is given, and the time is an argument: the same exact UTC time is given to
 * every lookup, so the whole audit sees one moment and a rule that is not in force at it is no candidate at any hop.
 *
 * The lookup has the contract of Repository::match(): it is called with the raw path, the raw query and the UTC time and gives an
 * array with "status" (the word "ok" for a current answer), "result" (a MatchResult) and "rule_id" (the id of the row that decided it).
 * A lookup that says anything else, that throws, or whose answer has another shape is a refusal. The id of a later rule is the one the
 * lookup reports and must be a positive int: no identity is ever inferred from the destination or from a repeated target.
 *
 * The first answer is given as it was already read: the request, its MatchResult (a redirect, or a 410) and the id of its rule. The
 * audit does not look it up again. A 410 is a first answer that needs no lookup at all.
 *
 * Which locations are followed is Request::follow(): only a location the adapter would read on the next request (the same origin,
 * under the home path, not an endpoint of WordPress, no special query name). Another scheme, host or port, a path outside the home
 * path and an excluded endpoint end the audit as terminals (no rule of this site is looked at there; the last two say only that this
 * adapter does not run there, nothing about the rest of WordPress). A location that cannot be read is a refusal, never a guess.
 *
 * A request is the pair of its canonical path (the escapes of letters, digits and "-._~" decoded and the hex digits upper case, as
 * Rule defines it) and its exact raw query, without the fragment. Two requests are the same only when both are byte for byte the
 * same: "?a=1&b=2" and "?b=2&a=1", "?a=1" and "?a=%31", "/a" and "/A" are different requests, so a loop through them takes more
 * hops before it shows up, exactly as in the accepted Resolver. The request that the first answer was given for is the first one
 * visited. A location that leads to a request already visited is a loop and is refused before it is looked up.
 *
 * The bound is the one of the accepted Resolver (10, one hop being one matched response, the first answer included, a 410 and an
 * external redirect included), with the same edges: a chain of ten responses that ends in no match, in a 410, in another origin, in a
 * path outside the home or in an excluded endpoint is allowed; the eleventh response, whatever it is (a redirect, a 410, an external
 * redirect), is refused (step_limit), and so is a chain that never repeats a request (a regex that keeps lengthening the path, a
 * pass-through of the query that keeps adding a parameter). The loop is checked before the bound. So at most ten lookups are made
 * here, and at most eleven for the request counting the one that found the first answer: the eleventh only tells whether the chain
 * goes on (no match is the end of it, any match is one hop too many); there is never a truncated winner.
 *
 * Every lookup keeps its own bound (for the repository: at most two SELECT statements and at most 509 rows, and at most 100 regex rules each
 * stopped by the PCRE work limit). The cost of one request is therefore at most eleven times that, which is a bound on the number of
 * statements, rows and regex runs, and not a bound on wall-clock time: the speed of the database, the size of the candidate rules and the
 * load of the server are not looked at here.
 *
 * A request ends the audit as allowed when the chain ends: no_match (a lookup that says no rule applies, which is also what a rule
 * that is disabled or not in force at that time gives), gone (a 410 as the first or a later answer: the first response stays the
 * first redirect and only the first rule is counted as hit, the audit never replaces or collapses a chain), other_origin,
 * outside_home or excluded. It refuses with loop, step_limit, invalid_location (a location that cannot be read), lookup (any lookup
 * that does not give a current no-match or match: a status that is not "ok", a schema, database, corrupt or candidate-budget answer, an
 * invalid request or destination, a regex error or budget, a malformed answer or id, an exception, in ANY inspected hop; no later
 * rule is tried as a fallback) or invalid_input (the arguments of the call are not what they must be: a first answer that is not a
 * match, an id that is not a positive int, a time that is not an exact UTC text). Every word is fixed; no path, no query, no location
 * and no text of the lookup is ever kept in the verdict, only the numbers and the ids of the rules.
 *
 * What the audit is not. It is a snapshot of the rules at the moment of its reads, not a transaction: a rule may be created, changed,
 * disabled or deleted after a read, and the browser, a cache, another plugin or WordPress itself may do something else at any of the
 * addresses, so "allowed" means that no loop and no overlong chain was found in the rules that were read, not that the chain will work
 * or that the destination exists. It does not run the redirect, the canonical redirect, the allowlist of external hosts or any other
 * rule of the adapter at a later hop, and it claims nothing about a later hop being sent by this adapter.
 *
 * @phpstan-type Verdict array{allowed: bool, outcome: string, hops: int, lookups: int, rule_ids: int[]}
 */
final class Preflight {

	/**
	 * The most responses of rules a chain may have, the first one included: the hop bound of the accepted Resolver.
	 */
	public const MAX_HOPS = Resolver::DEFAULT_MAX_HOPS;

	/**
	 * The status word of a current answer of the lookup (the status "ok" of Repository::match()).
	 */
	public const LOOKUP_OK = 'ok';

	/**
	 * The outcomes of an allowed chain: how it ends.
	 */
	public const ENDS_NO_MATCH     = 'no_match';
	public const ENDS_GONE         = 'gone';
	public const ENDS_OTHER_ORIGIN = 'other_origin';
	public const ENDS_OUTSIDE_HOME = 'outside_home';
	public const ENDS_EXCLUDED     = 'excluded';

	/**
	 * The outcomes of a refused chain: why.
	 */
	public const REFUSED_LOOP     = 'loop';
	public const REFUSED_STEPS    = 'step_limit';
	public const REFUSED_LOCATION = 'invalid_location';
	public const REFUSED_LOOKUP   = 'lookup';
	public const REFUSED_INPUT    = 'invalid_input';

	/**
	 * What follow() of a location that does not lead to a request of this adapter means for the audit: the end of the chain.
	 */
	private const ENDS = array(
		Request::FOLLOW_OTHER_ORIGIN => self::ENDS_OTHER_ORIGIN,
		Request::FOLLOW_OUTSIDE_HOME => self::ENDS_OUTSIDE_HOME,
		Request::FOLLOW_EXCLUDED     => self::ENDS_EXCLUDED,
	);

	/**
	 * Audits the chain that the first answer of a request starts (see the class comment).
	 *
	 * @param Request     $request  The request the first answer was given for.
	 * @param MatchResult $first    The first answer, as it was read: a match (a redirect, or a 410).
	 * @param int         $first_id The id of the rule of the first answer, a positive int.
	 * @param string      $now      The current time as an exact UTC "Y-m-d H:i:s" text; every lookup gets exactly this time.
	 * @param Closure     $lookup   Given the raw path, the raw query and the time, gives the answer of Repository::match().
	 * @return Verdict The verdict: allowed, the outcome word, the hops (matched responses, the first included), the lookups made here (not counting the one that found the first answer) and the ids of the rules of the hops in order, the first id first.
	 */
	public static function check( Request $request, MatchResult $first, int $first_id, string $now, Closure $lookup ): array {
		if ( $first_id < 1 || ! Schedule::is_timestamp( $now ) || ! $first->is_match() ) {
			return self::verdict( false, self::REFUSED_INPUT, 0, array() );
		}

		$ids = array( $first_id );

		if ( $first->is_gone() ) {
			return self::verdict( true, self::ENDS_GONE, 0, $ids );
		}

		$visited  = array( self::key( $request ) => true );
		$location = $first->location;
		$lookups  = 0;

		while ( true ) {
			$following = $request->follow( $location );
			$next      = $following['request'];

			if ( isset( self::ENDS[ $following['kind'] ] ) ) {
				return self::verdict( true, self::ENDS[ $following['kind'] ], $lookups, $ids );
			}

			if ( null === $next ) {
				return self::verdict( false, self::REFUSED_LOCATION, $lookups, $ids );
			}

			$key = self::key( $next );

			// A request that was already visited is a loop, and it is not looked up again; this comes before the bound, as in the Resolver.
			if ( isset( $visited[ $key ] ) ) {
				return self::verdict( false, self::REFUSED_LOOP, $lookups, $ids );
			}

			$visited[ $key ] = true;

			++$lookups;

			$read = self::read_answer( self::ask( $lookup, $next, $now ) );

			if ( null === $read ) {
				return self::verdict( false, self::REFUSED_LOOKUP, $lookups, $ids );
			}

			$result = $read['result'];

			if ( ! $result->is_match() ) {
				return self::verdict( true, self::ENDS_NO_MATCH, $lookups, $ids );
			}

			// Every hop beyond the bound is refused, whatever it is: the one lookup after the last allowed hop only tells whether the chain goes on.
			if ( count( $ids ) >= self::MAX_HOPS ) {
				return self::verdict( false, self::REFUSED_STEPS, $lookups, $ids );
			}

			$ids[] = $read['id'];

			if ( $result->is_gone() ) {
				return self::verdict( true, self::ENDS_GONE, $lookups, $ids );
			}

			$location = $result->location;
		}
	}

	/**
	 * The identity of a request for the audit: the canonical path and the exact raw query.
	 *
	 * @param Request $request The request.
	 */
	private static function key( Request $request ): string {
		return $request->canonical_path . '?' . $request->query;
	}

	/**
	 * Runs the lookup for a request; a lookup that throws, an Error included, gives null, which is a refusal (nothing is logged).
	 *
	 * @param Closure $lookup The lookup.
	 * @param Request $next   The request to look up.
	 * @param string  $now    The UTC time.
	 */
	private static function ask( Closure $lookup, Request $next, string $now ): mixed {
		try {
			return $lookup( $next->path, $next->query, $now );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Reads an answer of the lookup: null unless it is a current answer that is a match with a positive int rule id, or a no match.
	 *
	 * @param mixed $answer What the lookup gave.
	 * @return array{result: MatchResult, id: int}|null The id is 0 for a no match.
	 */
	private static function read_answer( mixed $answer ): ?array {
		if ( ! is_array( $answer ) || self::LOOKUP_OK !== ( $answer['status'] ?? null ) ) {
			return null;
		}

		$result = $answer['result'] ?? null;

		if ( ! $result instanceof MatchResult ) {
			return null;
		}

		if ( $result->is_match() ) {
			$id = $answer['rule_id'] ?? null;

			return is_int( $id ) && $id >= 1 ? array(
				'result' => $result,
				'id'     => $id,
			) : null;
		}

		return MatchResult::NO_MATCH === $result->kind ? array(
			'result' => $result,
			'id'     => 0,
		) : null;
	}

	/**
	 * The verdict of an audit.
	 *
	 * @param bool   $allowed Whether the first answer may be applied.
	 * @param string $outcome The outcome word.
	 * @param int    $lookups The lookups made.
	 * @param int[]  $ids     The ids of the rules of the hops, in order.
	 * @return Verdict
	 */
	private static function verdict( bool $allowed, string $outcome, int $lookups, array $ids ): array {
		return array(
			'allowed'  => $allowed,
			'outcome'  => $outcome,
			'hops'     => count( $ids ),
			'lookups'  => $lookups,
			'rule_ids' => $ids,
		);
	}
}
