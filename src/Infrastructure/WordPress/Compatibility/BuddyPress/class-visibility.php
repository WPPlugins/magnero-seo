<?php
/**
 * The anonymous visibility facts of one BuddyPress route.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress;

/**
 * What VisibilityReader could prove about one captured BuddyPress route for an anonymous visitor: a state, one finite reason code and the Frame it was proven for, and nothing else. It is an immutable,
 * bounded value. It holds no object, no name, title, text, URL, email, account detail or flag, no raw navigation, no query and no database or exception text.
 *
 * The states:
 *  - "public": every applicable gate was proven for an anonymous visitor, for this frame, at this moment.
 *  - "restricted": there is proof that the route is not for an anonymous visitor (a members only gate, a denied anonymous capability, a private or hidden group, a spam or hidden activity, an inactive
 *    account, a personal, editing or managing route).
 *  - "unavailable": nothing can be told: the frame is not a community one, the route or its component is not covered by the known core rules, a helper is missing, a stored value has an unexpected shape,
 *    the object does not exist, the scope changed during the read, or something threw. Unavailable is NEVER public, and never a licence to fall back to the metadata of a native post.
 *
 * A public result is a fact about one moment, not a durable permission: a consumer that later reads text or a URL of the route must read the visibility again first, and it must use this value only for the
 * frame it names (frame()). It is not a cache key and does not authorize output by itself. Constructors are pure: they read nothing and call nothing.
 */
final class Visibility {

	/**
	 * The states.
	 */
	public const STATE_PUBLIC      = 'public';
	public const STATE_RESTRICTED  = 'restricted';
	public const STATE_UNAVAILABLE = 'unavailable';

	/**
	 * The reason of a public result.
	 */
	public const REASON_PROVEN = 'proven';

	/**
	 * The reasons of a restricted result.
	 *
	 * "component_gate": a relevant saved or effective community visibility is members only. "capability": anonymous "bp_view" is denied for a relevant component. "private_route": a personal, account, editing,
	 * managing or registration route. "member_inactive": the account is flagged (status, spam, deleted) or BuddyPress calls it inactive. "group_not_public": the group is private or hidden. "activity_hidden": the
	 * activity item is spam or hidden sitewide.
	 */
	public const RESTRICTED_REASONS = array( 'component_gate', 'capability', 'private_route', 'member_inactive', 'group_not_public', 'activity_hidden' );

	/**
	 * The reasons of an unavailable result.
	 *
	 * "frame": the frame is not a coherent community frame (absent, pending, idle, unknown). "changed": the route or the blog changed between the supplied frame, the fresh captures and the end of the read.
	 * "scope": the current blog is not the frame's blog around a callback. "coverage": a route, component, action or activity type the core rules here do not cover (third party, forum, comments, pagination of
	 * subpages and such). "route": a route shape that cannot be told exactly. "helper": a BuddyPress, WordPress or storage helper this read needs is missing or not registered. "shape": a stored or returned value
	 * has the wrong type or form. "missing": the account, group or activity row does not exist. "mismatch": the objects of the route do not agree with each other. "database": the bounded local read failed.
	 * "error": something threw.
	 */
	public const UNAVAILABLE_REASONS = array( 'frame', 'changed', 'scope', 'coverage', 'route', 'helper', 'shape', 'missing', 'mismatch', 'database', 'error' );

	/**
	 * Use the factories.
	 *
	 * @param string $state  The state.
	 * @param string $reason The reason code.
	 * @param Frame  $frame  The frame the result is about.
	 */
	private function __construct(
		private readonly string $state,
		private readonly string $reason,
		private readonly Frame $frame
	) {}

	/**
	 * A route proven public for an anonymous visitor.
	 *
	 * @param Frame $frame The frame the proof is about. Only a coherent, cacheable community frame without a restrictive route hint can be proven public; any other frame (absent, pending, idle, unknown, "other"
	 *                     kind, personal, editing, managing or account class) makes the result unavailable ("frame"), whatever the caller believes.
	 */
	public static function proven( Frame $frame ): self {
		if ( ! $frame->is_community() || null === $frame->cache_token() || $frame->restricts_hint() ) {
			return self::unavailable( 'frame', $frame );
		}

		return new self( self::STATE_PUBLIC, self::REASON_PROVEN, $frame );
	}

	/**
	 * A route proven not to be for an anonymous visitor.
	 *
	 * @param string $reason One of RESTRICTED_REASONS; any other text makes the result unavailable ("error"), never public.
	 * @param Frame  $frame  The frame the proof is about.
	 */
	public static function restricted( string $reason, Frame $frame ): self {
		if ( ! in_array( $reason, self::RESTRICTED_REASONS, true ) ) {
			return self::unavailable( 'error', $frame );
		}

		return new self( self::STATE_RESTRICTED, $reason, $frame );
	}

	/**
	 * A route about which nothing can be told.
	 *
	 * @param string $reason One of UNAVAILABLE_REASONS; any other text becomes "error".
	 * @param Frame  $frame  The frame the result is about.
	 */
	public static function unavailable( string $reason, Frame $frame ): self {
		return new self( self::STATE_UNAVAILABLE, in_array( $reason, self::UNAVAILABLE_REASONS, true ) ? $reason : 'error', $frame );
	}

	/**
	 * The result of a reason code of either list: a restricted reason is restricted, anything else is unavailable.
	 *
	 * @param string $reason The reason code.
	 * @param Frame  $frame  The frame.
	 */
	public static function from_reason( string $reason, Frame $frame ): self {
		return in_array( $reason, self::RESTRICTED_REASONS, true ) ? self::restricted( $reason, $frame ) : self::unavailable( $reason, $frame );
	}

	/**
	 * The state.
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * The finite reason code.
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * The frame the result is about (an immutable value).
	 */
	public function frame(): Frame {
		return $this->frame;
	}

	/**
	 * Whether the route was proven public for an anonymous visitor, for this frame, at the moment of the read.
	 */
	public function is_public(): bool {
		return self::STATE_PUBLIC === $this->state;
	}

	/**
	 * Whether the route was proven not public.
	 */
	public function is_restricted(): bool {
		return self::STATE_RESTRICTED === $this->state;
	}

	/**
	 * Whether nothing could be told.
	 */
	public function is_unavailable(): bool {
		return self::STATE_UNAVAILABLE === $this->state;
	}
}
