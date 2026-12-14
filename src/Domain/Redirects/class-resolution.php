<?php
/**
 * The typed outcome of simulating one request through the redirect rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use InvalidArgumentException;

/**
 * What Resolver answers for one simulated request: a bounded trace of the responses the rules would give, and how the trace ended.
 * It is a pure, immutable value; it holds no WordPress object, no network result and no input that was rejected. It simulates
 * requests; it does not redirect, does not look anything up on the network and does not prove anything about all inputs a regex
 * rule could ever see.
 *
 * The trace (hops) is a list of at most 20 hops, one for every response a rule gave, in order. A hop is an array with these keys, in
 * this order: number (1 for the first hop), status (301, 302, 307, 308 or 410, kept per hop and never merged), scope (internal: the
 * Location leads to another request of the same site; external: it leads to another origin and the simulation stops there; gone: a
 * 410, with an empty Location), path (the canonical path of the request that got this response), query (its raw query bytes) and
 * location (the raw Location of the response exactly as the matcher built it, fragment included; empty for a 410). Only hops whose
 * request and Location are valid are in the trace.
 *
 * - no_match: no rule applies to the initial request. There are no hops.
 * - completed: the trace has one or more internal hops and the request it ends on (path, query) matches no rule.
 * - gone: the last hop is a 410. Every hop before it is internal.
 * - external: the last hop leads to another origin (another scheme, host or port, with the default ports 80 and 443 normalized).
 *   Nothing is looked up there. Every hop before it is internal.
 * - loop: a hop led back to a request that had already been made. The request is the pair of canonical path and raw query; the
 *   fragment is not a part of it. loop_start is the number of hops after which that request was first made (0 for the initial one)
 *   and loop_length is the number of hops in the cycle, so loop_start plus loop_length is the number of hops.
 * - step_limit: the trace holds max_hops hops and the request it ends on (path, query) would get yet another response, whatever
 *   kind: a 410 or an external redirect that would be hop max_hops + 1 is a step limit too.
 * - regex_error: a regex rule could not be run to an answer while the request (path, query) was decided; reason is the fixed word
 *   of RuleMatcher (regex_limit, regex_failed or regex_budget). This is not a no match.
 * - invalid_input: the simulation was refused or stopped on something that is not valid. The reason is one of the REASON_* words for
 *   the arguments (rules, rule_cap, origin, path, query, bound), which carry nothing, or for a state in the middle of a chain
 *   (state: a Location that leads to a request that is not valid; destination: the destination a rule produced is not valid), which
 *   carry the origin, the hops so far and the request (path, query) that gave the answer.
 *
 * Every reason is a fixed word. Nothing here takes a message from the input. The origin is the canonical origin of the site:
 * lower case scheme and host, no default port, no trailing slash, as Resolver::normalize_origin() writes it.
 *
 * @phpstan-type Hop array{number: int, status: int, scope: string, path: string, query: string, location: string}
 */
final class Resolution {

	public const NO_MATCH      = 'no_match';
	public const COMPLETED     = 'completed';
	public const GONE          = 'gone';
	public const EXTERNAL      = 'external';
	public const LOOP          = 'loop';
	public const STEP_LIMIT    = 'step_limit';
	public const REGEX_ERROR   = 'regex_error';
	public const INVALID_INPUT = 'invalid_input';

	public const REASON_NONE        = '';
	public const REASON_RULES       = 'rules';
	public const REASON_RULE_CAP    = 'rule_cap';
	public const REASON_ORIGIN      = 'origin';
	public const REASON_PATH        = 'path';
	public const REASON_QUERY       = 'query';
	public const REASON_BOUND       = 'bound';
	public const REASON_STATE       = 'state';
	public const REASON_DESTINATION = 'destination';

	public const SCOPE_INTERNAL = 'internal';
	public const SCOPE_EXTERNAL = 'external';
	public const SCOPE_GONE     = 'gone';

	/**
	 * The keys of a hop, in order.
	 */
	private const HOP_KEYS = array( 'number', 'status', 'scope', 'path', 'query', 'location' );

	/**
	 * Builds a resolution; use the named constructors.
	 *
	 * @param string          $kind        One of the kind constants.
	 * @param string          $reason      One of the reason constants, empty unless the kind is regex_error or invalid_input.
	 * @param string          $origin      The canonical origin, empty for an invalid argument.
	 * @param string          $path        The canonical path of the request the simulation stopped on.
	 * @param string          $query       The raw query of that request.
	 * @param array<int, Hop> $hops        The trace.
	 * @param int             $max_hops    The hop bound used, 0 for an invalid argument.
	 * @param int             $loop_start  For a loop: the number of hops after which the repeated request was first made.
	 * @param int             $loop_length For a loop: the number of hops in the cycle.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $reason,
		public readonly string $origin,
		public readonly string $path,
		public readonly string $query,
		public readonly array $hops,
		public readonly int $max_hops,
		public readonly int $loop_start,
		public readonly int $loop_length
	) {
	}

	/**
	 * No rule applies to the initial request.
	 *
	 * @param string $origin   The canonical origin.
	 * @param string $path     The canonical path of the initial request.
	 * @param string $query    The raw query of the initial request.
	 * @param int    $max_hops The hop bound, 1 to 20.
	 * @throws InvalidArgumentException When a part is not valid; the message is fixed.
	 */
	public static function no_match( string $origin, string $path, string $query, int $max_hops ): self {
		self::check_origin( $origin );
		self::check_bound( $max_hops );
		self::check_state( $path, $query );

		return new self( self::NO_MATCH, self::REASON_NONE, $origin, $path, $query, array(), $max_hops, 0, 0 );
	}

	/**
	 * The chain ended on a request that no rule applies to.
	 *
	 * @param string                           $origin   The canonical origin.
	 * @param array<int, array<string, mixed>> $hops     One or more internal hops.
	 * @param string                           $path     The canonical path of the request the chain ended on.
	 * @param string                           $query    The raw query of that request.
	 * @param int                              $max_hops The hop bound, 1 to 20.
	 * @throws InvalidArgumentException When a part is not valid; the message is fixed.
	 */
	public static function completed( string $origin, array $hops, string $path, string $query, int $max_hops ): self {
		self::check_origin( $origin );
		self::check_bound( $max_hops );
		self::check_state( $path, $query );

		$checked = self::checked_hops( $hops, $max_hops );

		if ( array() === $checked || self::last_scope( $checked ) !== self::SCOPE_INTERNAL || ! self::all_internal( $checked ) ) {
			throw new InvalidArgumentException( 'A completed chain has one or more internal hops.' );
		}

		return new self( self::COMPLETED, self::REASON_NONE, $origin, $path, $query, $checked, $max_hops, 0, 0 );
	}

	/**
	 * The chain ended on a 410.
	 *
	 * @param string                           $origin   The canonical origin.
	 * @param array<int, array<string, mixed>> $hops     Internal hops and then one hop with the scope gone.
	 * @param int                              $max_hops The hop bound, 1 to 20.
	 * @throws InvalidArgumentException When a part is not valid; the message is fixed.
	 */
	public static function gone( string $origin, array $hops, int $max_hops ): self {
		return self::terminal( self::GONE, self::SCOPE_GONE, $origin, $hops, $max_hops );
	}

	/**
	 * The chain ended on a Location of another origin.
	 *
	 * @param string                           $origin   The canonical origin.
	 * @param array<int, array<string, mixed>> $hops     Internal hops and then one hop with the scope external.
	 * @param int                              $max_hops The hop bound, 1 to 20.
	 * @throws InvalidArgumentException When a part is not valid; the message is fixed.
	 */
	public static function external( string $origin, array $hops, int $max_hops ): self {
		return self::terminal( self::EXTERNAL, self::SCOPE_EXTERNAL, $origin, $hops, $max_hops );
	}

	/**
	 * A hop led back to a request that had already been made.
	 *
	 * @param string                           $origin     The canonical origin.
	 * @param array<int, array<string, mixed>> $hops       One or more internal hops.
	 * @param string                           $path       The canonical path of the repeated request.
	 * @param string                           $query      The raw query of the repeated request.
	 * @param int                              $loop_start The number of hops after which the repeated request was first made, from 0 to one less than the number of hops.
	 * @param int                              $max_hops   The hop bound, 1 to 20.
	 * @throws InvalidArgumentException When a part is not valid; the message is fixed.
	 */
	public static function loop( string $origin, array $hops, string $path, string $query, int $loop_start, int $max_hops ): self {
		self::check_origin( $origin );
		self::check_bound( $max_hops );
		self::check_state( $path, $query );

		$checked = self::checked_hops( $hops, $max_hops );

		if ( array() === $checked || ! self::all_internal( $checked ) || $loop_start < 0 || $loop_start >= count( $checked ) ) {
			throw new InvalidArgumentException( 'A loop has one or more internal hops and starts at a request that one of them led back to.' );
		}

		return new self( self::LOOP, self::REASON_NONE, $origin, $path, $query, $checked, $max_hops, $loop_start, count( $checked ) - $loop_start );
	}

	/**
	 * The trace is full and the request it ends on would get yet another response.
	 *
	 * @param string                           $origin   The canonical origin.
	 * @param array<int, array<string, mixed>> $hops     Exactly max_hops internal hops.
	 * @param string                           $path     The canonical path of the request that would get another response.
	 * @param string                           $query    The raw query of that request.
	 * @param int                              $max_hops The hop bound, 1 to 20.
	 * @throws InvalidArgumentException When a part is not valid; the message is fixed.
	 */
	public static function step_limit( string $origin, array $hops, string $path, string $query, int $max_hops ): self {
		self::check_origin( $origin );
		self::check_bound( $max_hops );
		self::check_state( $path, $query );

		$checked = self::checked_hops( $hops, $max_hops );

		if ( count( $checked ) !== $max_hops || ! self::all_internal( $checked ) ) {
			throw new InvalidArgumentException( 'A step limit has exactly max_hops internal hops.' );
		}

		return new self( self::STEP_LIMIT, self::REASON_NONE, $origin, $path, $query, $checked, $max_hops, 0, 0 );
	}

	/**
	 * A regex rule could not be run to an answer.
	 *
	 * @param string                           $reason   REASON_REGEX_LIMIT, REASON_REGEX_FAILED or REASON_REGEX_BUDGET of MatchResult.
	 * @param string                           $origin   The canonical origin.
	 * @param array<int, array<string, mixed>> $hops     Internal hops, none for the initial request.
	 * @param string                           $path     The canonical path of the request that was being decided.
	 * @param string                           $query    The raw query of that request.
	 * @param int                              $max_hops The hop bound, 1 to 20.
	 * @throws InvalidArgumentException When a part is not valid; the message is fixed.
	 */
	public static function regex_error( string $reason, string $origin, array $hops, string $path, string $query, int $max_hops ): self {
		if ( ! in_array( $reason, array( MatchResult::REASON_REGEX_LIMIT, MatchResult::REASON_REGEX_FAILED, MatchResult::REASON_REGEX_BUDGET ), true ) ) {
			throw new InvalidArgumentException( 'The reason of a regex error is regex_limit, regex_failed or regex_budget.' );
		}

		self::check_origin( $origin );
		self::check_bound( $max_hops );
		self::check_state( $path, $query );

		$checked = self::checked_hops( $hops, $max_hops );

		if ( ! self::all_internal( $checked ) ) {
			throw new InvalidArgumentException( 'The hops before a regex error are internal.' );
		}

		return new self( self::REGEX_ERROR, $reason, $origin, $path, $query, $checked, $max_hops, 0, 0 );
	}

	/**
	 * An argument is not valid, or a state in the middle of a chain is not.
	 *
	 * For an argument reason (rules, rule_cap, origin, path, query, bound) nothing else is given. For the state reasons (state,
	 * destination) the origin, the hops so far and the request that gave the answer are given.
	 *
	 * @param string                           $reason   One of the REASON_* words of an argument or a state.
	 * @param string                           $origin   The canonical origin, state reasons only.
	 * @param array<int, array<string, mixed>> $hops     Internal hops, state reasons only.
	 * @param string                           $path     The canonical path of the request that gave the answer, state reasons only.
	 * @param string                           $query    The raw query of that request, state reasons only.
	 * @param int                              $max_hops The hop bound 1 to 20, state reasons only.
	 * @throws InvalidArgumentException When the reason is unknown or the parts do not fit it; the message is fixed.
	 */
	public static function invalid_input( string $reason, string $origin = '', array $hops = array(), string $path = '', string $query = '', int $max_hops = 0 ): self {
		if ( in_array( $reason, array( self::REASON_RULES, self::REASON_RULE_CAP, self::REASON_ORIGIN, self::REASON_PATH, self::REASON_QUERY, self::REASON_BOUND ), true ) ) {
			if ( '' !== $origin || array() !== $hops || '' !== $path || '' !== $query || 0 !== $max_hops ) {
				throw new InvalidArgumentException( 'An invalid argument carries nothing but its reason.' );
			}

			return new self( self::INVALID_INPUT, $reason, '', '', '', array(), 0, 0, 0 );
		}

		if ( ! in_array( $reason, array( self::REASON_STATE, self::REASON_DESTINATION ), true ) ) {
			throw new InvalidArgumentException( 'The reason of invalid input is rules, rule_cap, origin, path, query, bound, state or destination.' );
		}

		self::check_origin( $origin );
		self::check_bound( $max_hops );
		self::check_state( $path, $query );

		$checked = self::checked_hops( $hops, $max_hops );

		if ( ! self::all_internal( $checked ) ) {
			throw new InvalidArgumentException( 'The hops before an invalid state are internal.' );
		}

		return new self( self::INVALID_INPUT, $reason, $origin, $path, $query, $checked, $max_hops, 0, 0 );
	}

	/**
	 * Whether no rule applied to the initial request.
	 */
	public function is_no_match(): bool {
		return self::NO_MATCH === $this->kind;
	}

	/**
	 * Whether the chain ended on a request that no rule applies to.
	 */
	public function is_completed(): bool {
		return self::COMPLETED === $this->kind;
	}

	/**
	 * Whether the chain ended on a 410.
	 */
	public function is_gone(): bool {
		return self::GONE === $this->kind;
	}

	/**
	 * Whether the chain ended on a Location of another origin.
	 */
	public function is_external(): bool {
		return self::EXTERNAL === $this->kind;
	}

	/**
	 * Whether the chain led back to a request it had already made.
	 */
	public function is_loop(): bool {
		return self::LOOP === $this->kind;
	}

	/**
	 * Whether the hop bound stopped the chain.
	 */
	public function is_step_limit(): bool {
		return self::STEP_LIMIT === $this->kind;
	}

	/**
	 * Whether a regex rule could not be run to an answer.
	 */
	public function is_regex_error(): bool {
		return self::REGEX_ERROR === $this->kind;
	}

	/**
	 * Whether an argument or a state was not valid.
	 */
	public function is_invalid_input(): bool {
		return self::INVALID_INPUT === $this->kind;
	}

	/**
	 * How many hops the trace has: the number of responses the rules gave, a 410 or an external redirect included.
	 */
	public function hop_count(): int {
		return count( $this->hops );
	}

	/**
	 * The first hop, or null when the trace is empty.
	 *
	 * @return Hop|null
	 */
	public function first_hop(): ?array {
		return $this->hops[0] ?? null;
	}

	/**
	 * The last hop (the response that ended the chain for gone and external), or null when the trace is empty.
	 *
	 * @return Hop|null
	 */
	public function last_hop(): ?array {
		return array() === $this->hops ? null : $this->hops[ count( $this->hops ) - 1 ];
	}

	/**
	 * Builds a resolution that ends on its last hop: a 410 or an external redirect.
	 *
	 * @param string                           $kind     GONE or EXTERNAL.
	 * @param string                           $scope    The scope the last hop must have.
	 * @param string                           $origin   The canonical origin.
	 * @param array<int, array<string, mixed>> $hops     The hops.
	 * @param int                              $max_hops The hop bound.
	 * @throws InvalidArgumentException When a part is not valid; the message is fixed.
	 */
	private static function terminal( string $kind, string $scope, string $origin, array $hops, int $max_hops ): self {
		self::check_origin( $origin );
		self::check_bound( $max_hops );

		$checked = self::checked_hops( $hops, $max_hops );
		$count   = count( $checked );

		if ( 0 === $count || self::last_scope( $checked ) !== $scope || ! self::all_internal( array_slice( $checked, 0, $count - 1 ) ) ) {
			throw new InvalidArgumentException( 'A chain that ends on a 410 or on another origin has internal hops and then that one last hop.' );
		}

		$last = $checked[ $count - 1 ];

		return new self( $kind, self::REASON_NONE, $origin, $last['path'], $last['query'], $checked, $max_hops, 0, 0 );
	}

	/**
	 * Refuses an origin that is not canonical.
	 *
	 * @param string $origin The origin.
	 * @throws InvalidArgumentException When it is not what Resolver::normalize_origin() writes; the message is fixed.
	 */
	private static function check_origin( string $origin ): void {
		if ( Resolver::normalize_origin( $origin ) !== $origin ) {
			throw new InvalidArgumentException( 'The origin of a resolution is canonical: lower case scheme and host, no default port, no path.' );
		}
	}

	/**
	 * Refuses a hop bound outside 1 to 20.
	 *
	 * @param int $max_hops The bound.
	 * @throws InvalidArgumentException When it is outside the range; the message is fixed.
	 */
	private static function check_bound( int $max_hops ): void {
		if ( $max_hops < Resolver::MIN_HOPS || $max_hops > Resolver::MAX_HOPS ) {
			throw new InvalidArgumentException( 'The hop bound of a resolution is 1 to 20.' );
		}
	}

	/**
	 * Refuses a request that Rule and MatchRule would not take: a canonical path and a valid raw query.
	 *
	 * @param string $path  The path.
	 * @param string $query The query.
	 * @throws InvalidArgumentException When it is not valid; the message is fixed.
	 */
	private static function check_state( string $path, string $query ): void {
		if ( ! self::state_is_valid( $path, $query ) ) {
			throw new InvalidArgumentException( 'A request of a resolution has a canonical path and a valid raw query.' );
		}
	}

	/**
	 * Whether a path is canonical and a query is valid.
	 *
	 * @param string $path  The path.
	 * @param string $query The query.
	 */
	private static function state_is_valid( string $path, string $query ): bool {
		return Rule::normalize_source( $path ) === $path && MatchRule::valid_query( $query ) === $query;
	}

	/**
	 * Checks a trace and returns it with the types the hops have.
	 *
	 * @param array<int, array<string, mixed>> $hops     The hops as given.
	 * @param int                              $max_hops The hop bound.
	 * @return array<int, Hop>
	 * @throws InvalidArgumentException When the trace is not a list of at most max_hops valid hops; the message is fixed.
	 */
	private static function checked_hops( array $hops, int $max_hops ): array {
		if ( ! array_is_list( $hops ) || count( $hops ) > $max_hops ) {
			throw new InvalidArgumentException( 'The hops of a resolution are a list of at most max_hops valid hops.' );
		}

		$checked = array();

		foreach ( $hops as $index => $hop ) {
			if ( ! is_array( $hop ) || array_keys( $hop ) !== self::HOP_KEYS ) {
				throw new InvalidArgumentException( 'The hops of a resolution are a list of at most max_hops valid hops.' );
			}

			$status   = $hop['status'];
			$scope    = $hop['scope'];
			$path     = $hop['path'];
			$query    = $hop['query'];
			$location = $hop['location'];

			if ( $hop['number'] !== $index + 1 || ! is_int( $status ) || ! is_string( $scope ) || ! is_string( $path ) || ! is_string( $query ) || ! is_string( $location ) ) {
				throw new InvalidArgumentException( 'The hops of a resolution are a list of at most max_hops valid hops.' );
			}

			if ( ! self::state_is_valid( $path, $query ) || ! self::response_is_valid( $status, $scope, $location ) ) {
				throw new InvalidArgumentException( 'The hops of a resolution are a list of at most max_hops valid hops.' );
			}

			$checked[] = array(
				'number'   => $index + 1,
				'status'   => $status,
				'scope'    => $scope,
				'path'     => $path,
				'query'    => $query,
				'location' => $location,
			);
		}

		return $checked;
	}

	/**
	 * Whether a status, a scope and a Location fit together: a 410 is the scope gone and has no Location, every other status has a
	 * Location that Rule accepts as a target, and the scope external has an absolute one.
	 *
	 * @param int    $status   The status of the hop.
	 * @param string $scope    The scope of the hop.
	 * @param string $location The Location of the hop.
	 */
	private static function response_is_valid( int $status, string $scope, string $location ): bool {
		if ( ! in_array( $status, Rule::STATUSES, true ) || ! in_array( $scope, array( self::SCOPE_INTERNAL, self::SCOPE_EXTERNAL, self::SCOPE_GONE ), true ) ) {
			return false;
		}

		if ( Rule::GONE === $status || self::SCOPE_GONE === $scope ) {
			return Rule::GONE === $status && self::SCOPE_GONE === $scope && '' === $location;
		}

		if ( self::SCOPE_EXTERNAL === $scope && str_starts_with( $location, '/' ) ) {
			return false;
		}

		try {
			Rule::create( '/', $location, $status );
		} catch ( InvalidArgumentException ) {
			return false;
		}

		return true;
	}

	/**
	 * The scope of the last hop.
	 *
	 * @param array<int, Hop> $hops A checked trace.
	 */
	private static function last_scope( array $hops ): string {
		return array() === $hops ? '' : $hops[ count( $hops ) - 1 ]['scope'];
	}

	/**
	 * Whether every hop of a checked trace is internal.
	 *
	 * @param array<int, Hop> $hops A checked trace.
	 */
	private static function all_internal( array $hops ): bool {
		foreach ( $hops as $hop ) {
			if ( self::SCOPE_INTERNAL !== $hop['scope'] ) {
				return false;
			}
		}

		return true;
	}
}
