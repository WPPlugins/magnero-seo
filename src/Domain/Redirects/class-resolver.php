<?php
/**
 * Simulates a request through the redirect rules and diagnoses the rules that match one concrete request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use InvalidArgumentException;

/**
 * Two admin-side simulations over RuleMatcher, both pure: they read only their arguments, keep nothing between calls, and use no
 * WordPress function, database, HTTP function, network lookup or global state. Nothing here redirects, exits or writes. They answer
 * for the concrete request they are given. They are not a proof about every path a regex rule could ever see, and they claim no
 * universal loop detection.
 *
 * The method resolve() follows what the rules would do for one initial request (a canonical path and a raw query) on a site with an explicit
 * origin. RuleMatcher::first_match() is the one authority for every request in the chain: its order (the most specific kind first,
 * then the caller's order), its enabled and disabled handling and its fail-closed behaviour are used as they are, with no copy of
 * its sorting. Each match is one hop. A 410 ends the chain (gone). A Location of another origin ends it too (external) and is not
 * looked up. A root-relative Location, or an absolute one of the same origin, is the next request: its path (canonical, so "%41"
 * and "A" are the same path) and its raw query, without the fragment, which is not sent to a server. An absolute Location without
 * a path means "/". The fragment is found first (the first "#"), then the query (the first "?" before it), so a "?" in a query or
 * in a fragment is never mistaken for the structure. A next request has to be valid for Rule and MatchRule (so a dot segment
 * stays invalid). When no rule applies to a request, the chain is completed, or it is a no match when it was the initial request.
 *
 * The origin is "http" or "https", then a host (ASCII labels as Rule takes them, or an IPv6 literal in brackets) and an optional
 * port, with no credentials, and optionally one "/"; nothing else. Rule judges its shape and only accepts on a real regex match, so
 * if PCRE itself fails on the host, even a valid origin is refused (invalid input, origin): it fails closed, it is never accepted. Scheme and host compare without case, a default port (80 for
 * http, 443 for https) is the same as none, another scheme or port is another origin. An IPv6 literal is compared as text (lower
 * case): two spellings of one address are two origins here.
 *
 * A loop is a request, the pair of canonical path and exact raw query, that repeats. A change in the order or the encoding of the
 * query is another request, so it can take extra hops before a repeat shows up; a chain that never repeats a request (a regex that
 * keeps lengthening the path, a pass-through that keeps adding a parameter) is stopped by the hop bound, never by a guess. The bound is an
 * integer from 1 to 20, 10 by default; one hop is one response a rule gave, so a chain of N redirects needs a bound of N, and
 * a 410 or an external redirect that would be hop bound + 1 is a step limit too. Anything else for the bound is refused.
 *
 * The method inspect_conflicts() answers, for one concrete request, which enabled rules match it at once, and which result is the authoritative
 * one (the answer of RuleMatcher::first_match() over all the rules). It is observed overlap for this request, not a proof about the
 * intersection of rule languages: another request can overlap differently, and the same rules can overlap in no other request.
 * The authoritative result is never changed or replaced by the diagnosis. If a regex rule that is not the authoritative one fails
 * (a PCRE limit or error) it is listed as not judged and the diagnosis is incomplete; no winner is invented.
 *
 * Bounds. MAX_SIMULATION_RULES (1000) is the cap of this admin simulation on the number of rules handed in; it is not a claim that
 * a production repository has to scan that many rules. Over it, resolve() refuses the call (invalid input, rule_cap) and
 * inspect_conflicts() answers that the diagnosis is incomplete (rule_cap) and judges nothing, so it never suggests that there is no
 * conflict. One RuleMatcher::first_match() call runs at most RuleMatcher::MAX_REGEX_RULES (100) regex rules, each stopped by the PCRE
 * match limit. resolve() makes at most max_hops + 1 such calls (the last one finds out whether the chain goes on), so at most 21
 * times the regex work of one production matcher call for the bound 20 (11 times for the default bound 10), and its trace has at
 * most max_hops hops. inspect_conflicts() makes one such call and then judges every enabled rule once more, but at most
 * MAX_REGEX_RULES regex rules (the others, in the caller's order, are not judged), so at most twice the regex work of one
 * production matcher call, plus one cheap pass over at most 1000 non-regex rules.
 *
 * Every refusal is a fixed word; no input is kept in any result.
 *
 * @phpstan-type Conflicts array{complete: bool, reason: string, selected: MatchResult|null, matching: array<int, int>, unjudged: array<int, int>}
 */
final class Resolver {

	/**
	 * The fewest and the most hops a simulation may follow, and the default.
	 */
	public const MIN_HOPS         = 1;
	public const MAX_HOPS         = 20;
	public const DEFAULT_MAX_HOPS = 10;

	/**
	 * The most rules the admin simulation takes. This is a cap of the simulation, not a requirement on a production repository.
	 */
	public const MAX_SIMULATION_RULES = 1000;

	/**
	 * Follows one initial request through the rules.
	 *
	 * @param mixed $rules    A list of MatchRule in the order the caller keeps them, at most MAX_SIMULATION_RULES.
	 * @param mixed $origin   The origin of the site, such as "https://example.com" (see normalize_origin()).
	 * @param mixed $path     The path of the initial request, any type, without its query.
	 * @param mixed $query    The raw query of the initial request without the question mark, any type.
	 * @param mixed $max_hops The most hops to follow, an integer from 1 to 20.
	 */
	public static function resolve( mixed $rules, mixed $origin, mixed $path, mixed $query = '', mixed $max_hops = self::DEFAULT_MAX_HOPS ): Resolution {
		if ( ! is_array( $rules ) ) {
			return Resolution::invalid_input( Resolution::REASON_RULES );
		}

		if ( count( $rules ) > self::MAX_SIMULATION_RULES ) {
			return Resolution::invalid_input( Resolution::REASON_RULE_CAP );
		}

		$list = self::rule_list( $rules );

		if ( null === $list ) {
			return Resolution::invalid_input( Resolution::REASON_RULES );
		}

		$site      = self::normalize_origin( $origin );
		$canonical = Rule::normalize_source( $path );
		$checked   = MatchRule::valid_query( $query );

		if ( null === $site ) {
			return Resolution::invalid_input( Resolution::REASON_ORIGIN );
		}

		if ( null === $canonical ) {
			return Resolution::invalid_input( Resolution::REASON_PATH );
		}

		if ( null === $checked ) {
			return Resolution::invalid_input( Resolution::REASON_QUERY );
		}

		if ( ! is_int( $max_hops ) || $max_hops < self::MIN_HOPS || $max_hops > self::MAX_HOPS ) {
			return Resolution::invalid_input( Resolution::REASON_BOUND );
		}

		return self::follow( $list, $site, $canonical, $checked, $max_hops );
	}

	/**
	 * Which enabled rules match one concrete request, and the authoritative result.
	 *
	 * The answer is an array with these keys: complete (true when every enabled rule was judged and the answer is exact for this
	 * request), reason (empty when complete; otherwise a fixed word: rules, path or query for an argument that is not valid,
	 * rule_cap for more than MAX_SIMULATION_RULES rules, or regex_limit, regex_failed or regex_budget for a regex rule that was
	 * not judged), selected (the MatchResult of RuleMatcher::first_match() over all the rules, as it is; null when nothing was
	 * judged), matching (the positions in the list handed in, from 0, ascending, of the enabled rules that match the request: a
	 * rule whose destination Rule refuses for this request still matches and is listed, as it is what the matcher stops at; array
	 * keys are not used) and unjudged (the positions of the enabled rules that could not be judged, ascending: a regex rule that
	 * failed in PCRE, and the enabled regex rules after the first MatchRule MAX_REGEX_RULES in the caller's order). Rules that are
	 * disabled or do not match are in no list. When the answer is not complete it must never be read as "no other conflicts".
	 *
	 * @param mixed $rules A list of MatchRule in the order the caller keeps them.
	 * @param mixed $path  The path of the request, any type, without its query.
	 * @param mixed $query The raw query of the request without the question mark, any type.
	 * @return Conflicts
	 */
	public static function inspect_conflicts( mixed $rules, mixed $path, mixed $query = '' ): array {
		if ( ! is_array( $rules ) ) {
			return self::refused( Resolution::REASON_RULES );
		}

		if ( count( $rules ) > self::MAX_SIMULATION_RULES ) {
			return self::refused( Resolution::REASON_RULE_CAP );
		}

		$list = self::rule_list( $rules );

		if ( null === $list ) {
			return self::refused( Resolution::REASON_RULES );
		}

		$canonical = Rule::normalize_source( $path );
		$checked   = MatchRule::valid_query( $query );

		if ( null === $canonical ) {
			return self::refused( Resolution::REASON_PATH );
		}

		if ( null === $checked ) {
			return self::refused( Resolution::REASON_QUERY );
		}

		$selected = RuleMatcher::first_match( $list, $canonical, $checked );
		$matching = array();
		$unjudged = array();
		$reason   = '';
		$regex    = 0;

		foreach ( $list as $position => $rule ) {
			if ( ! $rule->enabled ) {
				continue;
			}

			if ( MatchRule::REGEX === $rule->match_type && ++$regex > RuleMatcher::MAX_REGEX_RULES ) {
				$unjudged[] = $position;
				$reason     = '' === $reason ? MatchResult::REASON_REGEX_BUDGET : $reason;

				continue;
			}

			$result = RuleMatcher::evaluate( $rule, $canonical, $checked );

			if ( MatchResult::REGEX_ERROR === $result->kind ) {
				$unjudged[] = $position;
				$reason     = '' === $reason ? $result->reason : $reason;
			} elseif ( MatchResult::NO_MATCH !== $result->kind ) {
				// A match, or a rule whose destination Rule refuses for this request: either way the rule applies to the request.
				$matching[] = $position;
			}
		}

		if ( '' === $reason && MatchResult::REGEX_ERROR === $selected->kind ) {
			$reason = $selected->reason;
		}

		return array(
			'complete' => '' === $reason,
			'reason'   => $reason,
			'selected' => $selected,
			'matching' => $matching,
			'unjudged' => $unjudged,
		);
	}

	/**
	 * The canonical origin of a site, or null when the text is not a valid origin: "http" or "https", a host (ASCII labels, or an
	 * IPv6 literal in brackets that Rule accepts) and an optional port 1 to 65535, with no credentials and no path, query or
	 * fragment, except one trailing "/". It is written with the scheme and the host in lower case and without a default port
	 * (80 for http, 443 for https), without the slash.
	 *
	 * @param mixed $origin The origin, any type.
	 */
	public static function normalize_origin( mixed $origin ): ?string {
		if ( ! is_string( $origin ) ) {
			return null;
		}

		$length = strlen( $origin );

		if ( $length < 1 || $length > Rule::MAX_LENGTH ) {
			return null;
		}

		$bare  = '/' === $origin[ $length - 1 ] ? substr( $origin, 0, -1 ) : $origin;
		$parts = self::split_absolute( $bare );

		if ( null === $parts || '' !== $parts['rest'] ) {
			return null;
		}

		// Rule judges the shape: scheme, host labels or IPv6 literal, port range, no credentials, no stray bytes.
		try {
			Rule::create( '/', $bare . '/', Rule::MOVED_PERMANENTLY );
		} catch ( InvalidArgumentException ) {
			return null;
		}

		return $parts['origin'];
	}

	/**
	 * Follows a chain of requests from a validated initial request.
	 *
	 * @param array<int, MatchRule> $rules     The rules.
	 * @param string                $origin    The canonical origin.
	 * @param string                $path      The canonical path of the initial request.
	 * @param string                $query     The raw query of the initial request.
	 * @param int                   $max_hops  The hop bound.
	 */
	private static function follow( array $rules, string $origin, string $path, string $query, int $max_hops ): Resolution {
		$seen = array( $path . '?' . $query => 0 );
		$hops = array();

		while ( true ) {
			$result = RuleMatcher::first_match( $rules, $path, $query );

			if ( MatchResult::REGEX_ERROR === $result->kind ) {
				return Resolution::regex_error( $result->reason, $origin, $hops, $path, $query, $max_hops );
			}

			if ( MatchResult::INVALID_INPUT === $result->kind ) {
				// The request was validated before the call, so this is the destination a rule produced.
				$reason = MatchResult::REASON_DESTINATION === $result->reason ? Resolution::REASON_DESTINATION : Resolution::REASON_STATE;

				return Resolution::invalid_input( $reason, $origin, $hops, $path, $query, $max_hops );
			}

			if ( MatchResult::NO_MATCH === $result->kind ) {
				return array() === $hops ? Resolution::no_match( $origin, $path, $query, $max_hops ) : Resolution::completed( $origin, $hops, $path, $query, $max_hops );
			}

			if ( count( $hops ) >= $max_hops ) {
				return Resolution::step_limit( $origin, $hops, $path, $query, $max_hops );
			}

			$hop = array(
				'number'   => count( $hops ) + 1,
				'status'   => $result->status,
				'scope'    => Resolution::SCOPE_INTERNAL,
				'path'     => $path,
				'query'    => $query,
				'location' => $result->location,
			);

			if ( $result->is_gone() ) {
				$hop['scope'] = Resolution::SCOPE_GONE;
				$hops[]       = $hop;

				return Resolution::gone( $origin, $hops, $max_hops );
			}

			$next = self::next_request( $result->location, $origin );

			if ( null === $next ) {
				return Resolution::invalid_input( Resolution::REASON_STATE, $origin, $hops, $path, $query, $max_hops );
			}

			if ( null === $next['path'] ) {
				$hop['scope'] = Resolution::SCOPE_EXTERNAL;
				$hops[]       = $hop;

				return Resolution::external( $origin, $hops, $max_hops );
			}

			$hops[] = $hop;
			$path   = $next['path'];
			$query  = $next['query'];
			$key    = $path . '?' . $query;

			if ( isset( $seen[ $key ] ) ) {
				return Resolution::loop( $origin, $hops, $path, $query, $seen[ $key ], $max_hops );
			}

			$seen[ $key ] = count( $hops );
		}
	}

	/**
	 * Where a Location leads for a site with this origin: another origin, or the next request.
	 *
	 * The fragment is cut at the first "#", the query starts at the first "?" before that, and the rest is the path (an absolute
	 * Location without a path means "/"). The path has to be canonical for Rule and the query valid for MatchRule.
	 *
	 * @param string $location A Location that Rule accepts as a target.
	 * @param string $origin   The canonical origin of the site.
	 * @return array{path: string|null, query: string}|null The next request; a null path for another origin; null when the next request is not valid.
	 */
	private static function next_request( string $location, string $origin ): ?array {
		$rest = $location;

		if ( ! str_starts_with( $location, '/' ) ) {
			$parts = self::split_absolute( $location );

			if ( null === $parts ) {
				return null;
			}

			if ( $parts['origin'] !== $origin ) {
				return array(
					'path'  => null,
					'query' => '',
				);
			}

			$rest = $parts['rest'];
		}

		$hash = strpos( $rest, '#' );

		if ( false !== $hash ) {
			$rest = substr( $rest, 0, $hash );
		}

		$mark     = strpos( $rest, '?' );
		$raw_path = false === $mark ? $rest : substr( $rest, 0, $mark );
		$path     = Rule::normalize_source( '' === $raw_path ? '/' : $raw_path );
		$query    = MatchRule::valid_query( false === $mark ? '' : substr( $rest, $mark + 1 ) );

		if ( null === $path || null === $query ) {
			return null;
		}

		return array(
			'path'  => $path,
			'query' => $query,
		);
	}

	/**
	 * Splits an absolute http(s) URL into its canonical origin and the rest (empty, or starting with "/", "?" or "#").
	 *
	 * It reads bytes only and judges nothing but the structure: the caller has Rule judge the URL as a target. The host is written
	 * in lower case and a default port is dropped.
	 *
	 * @param string $url An absolute URL.
	 * @return array{origin: string, rest: string}|null Null when it is not an absolute http(s) URL with a host.
	 */
	private static function split_absolute( string $url ): ?array {
		if ( 0 === strncasecmp( $url, 'https://', 8 ) ) {
			$scheme  = 'https';
			$default = 443;
			$tail    = substr( $url, 8 );
		} elseif ( 0 === strncasecmp( $url, 'http://', 7 ) ) {
			$scheme  = 'http';
			$default = 80;
			$tail    = substr( $url, 7 );
		} else {
			return null;
		}

		$end       = strcspn( $tail, '/?#' );
		$authority = substr( $tail, 0, $end );

		if ( '' === $authority ) {
			return null;
		}

		if ( '[' === $authority[0] ) {
			$close = strpos( $authority, ']' );

			if ( false === $close || $close < 2 ) {
				return null;
			}

			$host  = strtolower( substr( $authority, 0, $close + 1 ) );
			$after = substr( $authority, $close + 1 );

			if ( '' !== $after && ':' !== $after[0] ) {
				return null;
			}

			$port = '' === $after ? '' : substr( $after, 1 );
		} else {
			$colon = strpos( $authority, ':' );
			$host  = strtolower( false === $colon ? $authority : substr( $authority, 0, $colon ) );
			$port  = false === $colon ? '' : substr( $authority, $colon + 1 );
		}

		if ( '' === $host ) {
			return null;
		}

		$number = $default;

		if ( '' !== $port || str_ends_with( $authority, ':' ) ) {
			if ( '' === $port || strspn( $port, '0123456789' ) !== strlen( $port ) || strlen( $port ) > 5 || (int) $port < 1 || (int) $port > 65535 ) {
				return null;
			}

			$number = (int) $port;
		}

		return array(
			'origin' => $scheme . '://' . $host . ( $default === $number ? '' : ':' . $number ),
			'rest'   => substr( $tail, $end ),
		);
	}

	/**
	 * The rules as a list, in the order they were handed in (array keys do not count), or null when an entry is not a MatchRule.
	 *
	 * @param array<mixed> $rules The array handed in.
	 * @return array<int, MatchRule>|null
	 */
	private static function rule_list( array $rules ): ?array {
		$list = array();

		foreach ( $rules as $rule ) {
			if ( ! $rule instanceof MatchRule ) {
				return null;
			}

			$list[] = $rule;
		}

		return $list;
	}

	/**
	 * The answer of inspect_conflicts() for an argument that is not valid or a cap that was passed: nothing was judged.
	 *
	 * @param string $reason The fixed word.
	 * @return Conflicts
	 */
	private static function refused( string $reason ): array {
		return array(
			'complete' => false,
			'reason'   => $reason,
			'selected' => null,
			'matching' => array(),
			'unjudged' => array(),
		);
	}
}
