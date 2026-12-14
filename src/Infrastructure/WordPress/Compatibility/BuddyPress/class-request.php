<?php
/**
 * The BuddyPress route of the current request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress;

use DomainException;
use Throwable;
use WP_Query;

/**
 * Reads the BuddyPress route of this request, read-only, and says it as a Frame. It is step one of the BuddyPress virtual contexts: a route identity, NOT a visibility verdict and NOT working BuddyPress
 * support. Nothing here says that a route is public, indexable or visible, and no runtime or version support is claimed.
 *
 * Every call to capture() reads the live route again: the route is mutable until the request ends, so no snapshot is kept in a static or anywhere else, and a consumer that needs the current answer
 * calls capture() again. Two captures in one request that disagree are a signal for the consumer, not something this class hides.
 *
 * What it reads (a closed list; a function that is missing makes the frame "unknown", never "idle"):
 *  - always: the function buddypress() (the only test of presence; it is a cheap sign, not proof that BuddyPress works), the actions "wp" and "bp_init" (readiness), WordPress's get_current_blog_id(),
 *    get_locale(), is_admin(), wp_doing_ajax(), wp_doing_cron(), is_feed(), is_embed(), is_robots(), is_trackback(), is_preview(), and the constants REST_REQUEST and XMLRPC_REQUEST;
 *  - for a request that is not excluded: BuddyPress's is_buddypress();
 *  - for a BuddyPress page: bp_core_get_query_parser(), bp_current_component(), bp_current_action(), bp_action_variables(), bp_is_user(), bp_displayed_user_id(), bp_is_members_directory(), and, for each
 *    optional component, bp_is_group(), bp_get_current_group_id(), bp_is_groups_directory(), bp_is_single_activity() and bp_is_activity_directory(); bp_is_active() tells whether an optional component is
 *    switched off, so that a missing helper of a component that is off is "false", while a missing helper of a component that is on (or that cannot be told) is "unknown".
 *
 *  - for a members or groups directory only: DirectoryType, i.e. the current member type or group directory type, and, only when it is not empty, the registered type object and the type base (see that class). An
 *    empty current type is the ordinary directory. A non empty one is a TYPE directory only when it is registered, has a directory, has safe bounded slugs and the route has exactly the
 *    shape of its component (members: no action, no variable; groups: the type base as the action and exactly the directory slug as the one variable); otherwise the frame is "unknown" ("route", "shape", "limit"
 *    or "helper"), never the ordinary directory. The Frame then keeps only the digest of the validated type. The action and the variables are first read as BOUNDED SHAPES only (the plain alphabet or a safe
 *    percent escaped segment within the bound); the plain alphabet is then required for every route that is not a proven type directory (strict()), so a registered type base or slug with safe escapes reaches the
 *    registered comparison and no other route trusts an escape.
 *
 * What it never does: read a member, a group or an activity item (only the numeric ID BuddyPress itself already resolved for the route), their names, profiles, avatars, text or counts; query the database,
 * enumerate members, groups or activity; write, schedule, fetch or redirect; read the query string, the body, a cookie, a nonce or the logged in member; take a canonical URL or a title from BuddyPress.
 *
 * Readiness: the route is told only after the main WP_Query exists and both "wp" and "bp_init" have run; before that the frame is "pending". Admin, AJAX, cron, XML-RPC, REST, feed, embed, robots, trackback
 * and preview requests are "idle" without reading anything from BuddyPress.
 *
 * Every answer of a BuddyPress function is checked strictly: a predicate must answer a real boolean, an ID a real positive integer, the component, the action and each variable a text of a plain alphabet
 * within its bound. Only BuddyPress's documented "no value" answers are normalized: false (or an empty text) is the empty current component, an empty text is the empty current action, and false is the empty
 * list of variables; any other boolean, null or array is a wrong shape. The ID of a single activity item is read as plain decimal digits (no sign, exponent, fraction or leading zero), although BuddyPress itself
 * only tests the action with is_numeric(). A value past a bound is never cut: the frame is "unknown" ("limit"). Any Throwable from WordPress or BuddyPress, readiness probes included, makes the frame
 * "unknown" ("error"), never "idle"; the whole body, from the presence test on, runs inside the one catch, so capture() does not throw. No raw action or variable leaves capture(): Frame keeps only classes, a
 * count and a digest, and the reason codes carry no route text.
 *
 * Precedence of the route kinds: single activity, group, member, then the directories (members, groups, activity). A single activity may legitimately coexist with a displayed member (BuddyPress checks the
 * activity's owner against the displayed member for the member permalink) and with a group: then the kind is "activity" and the member and group IDs are kept separately, without reading the activity. A group
 * together with a member (and no single activity), or a directory together with anything else, or two directories, is a "collision" (unknown). A BuddyPress page that none of them claims is the kind "other"
 * with a known component (registration, activation, group creation, the activity "p" redirect router, and such); a component outside Frame::COMPONENTS is "unknown" ("component"). No kind is ever declared
 * public, and personal, account and edit routes carry no exception: they are the same identity, and Frame::restricts_hint() marks them.
 *
 * Rewrite and legacy parsers are told apart (Frame::PARSER_*) and part of the identity; any other answer, or a BuddyPress without the function, is unknown.
 *
 * Still unproven here: the anonymous visibility of any route (bp_get_community_visibility() and the member, group and activity APIs are for step two), and whether every upstream release answers these
 * helpers the same way; see docs/implementation/buddypress-request-frame-20261025.md.
 */
final class Request {

	/**
	 * Captures the current route. Does not throw (every probe is inside the catch) and reads nothing but what the class comment lists.
	 */
	public static function capture(): Frame {
		global $wp_query;

		$blog_id = 0;

		try {
			if ( ! function_exists( 'buddypress' ) ) {
				return Frame::absent();
			}

			if ( ! $wp_query instanceof WP_Query || did_action( 'wp' ) < 1 || did_action( 'bp_init' ) < 1 ) {
				return Frame::pending();
			}

			$blog_id = self::blog_id();

			if ( self::excluded() || ! self::flag( 'is_buddypress' ) ) {
				return Frame::idle( $blog_id );
			}

			return self::route( $blog_id );
		} catch ( DomainException $failure ) {
			return Frame::unknown( $failure->getMessage(), $blog_id );
		} catch ( Throwable ) {
			return Frame::unknown( 'error', $blog_id );
		}
	}

	/**
	 * Tells the route of a request that BuddyPress itself says is one of its pages.
	 *
	 * @param int $blog_id The current blog.
	 * @throws DomainException With the reason code 'shape', 'collision', 'component' or 'route' of the first proof of the route that fails (the steps it calls raise their own).
	 */
	private static function route( int $blog_id ): Frame {
		$parser = self::call( 'bp_core_get_query_parser' );

		if ( ! is_string( $parser ) || ! in_array( $parser, array( Frame::PARSER_REWRITES, Frame::PARSER_LEGACY ), true ) ) {
			throw new DomainException( 'shape' );
		}

		$locale = get_locale();

		if ( ! is_string( $locale ) || 1 !== preg_match( '/\A[A-Za-z0-9_-]{1,' . Frame::LOCALE_BYTES . '}\z/', $locale ) ) {
			throw new DomainException( 'shape' );
		}

		$component = self::component();
		$action    = self::action();
		$variables = self::variables();

		$single   = self::component_flag( 'activity', 'bp_is_single_activity' );
		$group    = self::component_flag( 'groups', 'bp_is_group' );
		$member   = self::flag( 'bp_is_user' );
		$members  = self::flag( 'bp_is_members_directory' );
		$groups   = self::component_flag( 'groups', 'bp_is_groups_directory' );
		$activity = self::component_flag( 'activity', 'bp_is_activity_directory' );

		$directories = count( array_filter( array( $members, $groups, $activity ) ) );

		if ( $directories > 1 || ( 1 === $directories && ( $single || $group || $member ) ) || ( ! $single && $group && $member ) ) {
			throw new DomainException( 'collision' );
		}

		if ( '' === $component || ! in_array( $component, Frame::COMPONENTS, true ) ) {
			throw new DomainException( '' === $component ? 'route' : 'component' );
		}

		// Only a members or groups directory can be a type directory (the collision test above leaves no other kind in that case); every other route keeps the plain alphabet of its action and variables.
		$may_type = 1 === $directories && in_array( $component, array( 'members', 'groups' ), true );

		if ( ! $may_type ) {
			self::strict( $action, $variables );
		}

		$member_id = $member ? self::positive_id( self::call( 'bp_displayed_user_id' ) ) : 0;
		$group_id  = $group ? self::positive_id( self::call( 'bp_get_current_group_id' ) ) : 0;
		$kind      = Frame::KIND_OTHER;
		$object_id = 0;

		if ( $single ) {
			$kind      = Frame::KIND_ACTIVITY;
			$object_id = self::activity_id( $action );
		} elseif ( $group ) {
			$kind      = Frame::KIND_GROUP;
			$object_id = $group_id;
		} elseif ( $member ) {
			$kind      = Frame::KIND_MEMBER;
			$object_id = $member_id;
		} elseif ( 1 === $directories ) {
			$kind = Frame::KIND_DIRECTORY;
		}

		$type = null;

		if ( $may_type ) {
			// A current type is a type directory only when it is a registered one with a directory and the route has exactly its form (the registered words, compared as they are); anything else of a typed directory is a
			// refusal, never the ordinary directory. An ordinary directory keeps the plain alphabet.
			$type = DirectoryType::capture( $component, $action, $variables );

			if ( null === $type ) {
				self::strict( $action, $variables );
			}
		}

		$frame = Frame::community( $kind, $blog_id, $parser, $locale, $component, $action, $variables, $object_id, $member_id, $group_id, null === $type ? '' : $type['digest'] );

		if ( $frame->is_unknown() ) {
			throw new DomainException( 'route' );
		}

		return $frame;
	}

	/**
	 * The current blog, as a positive integer.
	 *
	 * @throws DomainException With the reason code 'shape' when the current blog is not a positive integer.
	 */
	private static function blog_id(): int {
		$blog_id = get_current_blog_id();

		if ( ! is_int( $blog_id ) || $blog_id < 1 ) {
			throw new DomainException( 'shape' );
		}

		return $blog_id;
	}

	/**
	 * Whether the request is one that is never a BuddyPress page for this purpose, decided without reading anything from BuddyPress: admin, AJAX, cron, XML-RPC, REST, feed, embed, robots, trackback and preview.
	 */
	private static function excluded(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return true;
		}

		return is_feed() || is_embed() || is_robots() || is_trackback() || is_preview();
	}

	/**
	 * The result of a function that must exist; a missing function is "helper".
	 *
	 * @param string $function The function name.
	 * @throws DomainException With the reason code 'helper' when the function does not exist.
	 */
	private static function call( string $function ): mixed {
		if ( ! function_exists( $function ) ) {
			throw new DomainException( 'helper' );
		}

		return $function();
	}

	/**
	 * A predicate that must exist and answer a real boolean.
	 *
	 * @param string $function The function name.
	 * @throws DomainException With the reason code 'shape' when the answer is not a real boolean.
	 */
	private static function flag( string $function ): bool {
		$answer = self::call( $function );

		if ( ! is_bool( $answer ) ) {
			throw new DomainException( 'shape' );
		}

		return $answer;
	}

	/**
	 * A predicate of an optional component. While the component is switched off the helper may not exist and the answer is false; while it is on, or cannot be told, the helper must exist.
	 *
	 * @param string $component The optional component.
	 * @param string $function  The helper.
	 * @throws DomainException With the reason code 'helper' when the helper must exist and does not, or 'shape' when the answer of bp_is_active() is not a real boolean.
	 */
	private static function component_flag( string $component, string $function ): bool {
		if ( function_exists( $function ) ) {
			return self::flag( $function );
		}

		if ( ! function_exists( 'bp_is_active' ) ) {
			throw new DomainException( 'helper' );
		}

		$active = bp_is_active( $component );

		if ( ! is_bool( $active ) ) {
			throw new DomainException( 'shape' );
		}

		if ( $active ) {
			throw new DomainException( 'helper' );
		}

		return false;
	}

	/**
	 * A positive integer ID, strictly: a real integer within the digit bound.
	 *
	 * @param mixed $value The answer of a function.
	 * @throws DomainException With the reason code 'shape' when the value is not a positive integer, or 'limit' when it has more digits than the bound.
	 */
	private static function positive_id( mixed $value ): int {
		if ( ! is_int( $value ) || $value < 1 ) {
			throw new DomainException( 'shape' );
		}

		if ( strlen( (string) $value ) > Frame::ID_DIGITS ) {
			throw new DomainException( 'limit' );
		}

		return $value;
	}

	/**
	 * The ID of a single activity item: BuddyPress keeps it as the current action, as digits.
	 *
	 * @param string $action The current action.
	 * @throws DomainException With the reason code 'route' when the action is not the digits of an ID, or 'limit' when the digits are past the bound.
	 */
	private static function activity_id( string $action ): int {
		if ( 1 !== preg_match( '/\A[1-9][0-9]*\z/', $action ) ) {
			throw new DomainException( 'route' );
		}

		return self::positive_id( strlen( $action ) > Frame::ID_DIGITS ? PHP_INT_MAX : (int) $action );
	}

	/**
	 * The current component: a plain slug within its bound. BuddyPress's no value answers are the empty text.
	 *
	 * @throws DomainException With the reason code 'limit' when the component is past its bound, or 'shape' when it is not a plain slug (or the answer is not a text).
	 */
	private static function component(): string {
		$component = self::text( self::call( 'bp_current_component' ), true );

		if ( '' !== $component && ! Frame::plain_component( $component ) ) {
			throw new DomainException( strlen( $component ) > Frame::COMPONENT_BYTES ? 'limit' : 'shape' );
		}

		return $component;
	}

	/**
	 * The current action: a bounded part, or empty. This is a SHAPE check only (the plain alphabet, or a safe percent escaped segment, within the bound); route() then requires the plain alphabet (strict()) for
	 * every route that is not a proven registered type directory.
	 *
	 * @throws DomainException With the reason code 'limit' when the action is past its bound, or 'shape' when it is not within the alphabet (or the answer is not a text).
	 */
	private static function action(): string {
		$action = self::text( self::call( 'bp_current_action' ), false );

		if ( '' !== $action && ! Frame::plain_part( $action ) && ! DirectoryType::safe_segment( $action ) ) {
			throw new DomainException( strlen( $action ) > Frame::PART_BYTES ? 'limit' : 'shape' );
		}

		return $action;
	}

	/**
	 * The plain alphabet check of the action and the variables, for every route that is not a proven registered type directory: a part with a percent escape (or any other character outside the plain alphabet) is "shape",
	 * a part past its bound "limit", exactly as before types were supported. No percent escaped value is trusted for an ordinary route.
	 *
	 * @param string            $action    The action.
	 * @param array<int, mixed> $variables The variables.
	 * @throws DomainException With the reason code 'limit' for a part past its bound, or 'shape' for any other part that is not of the plain alphabet.
	 */
	private static function strict( string $action, array $variables ): void {
		foreach ( array_merge( array( $action ), $variables ) as $index => $part ) {
			if ( ! is_string( $part ) || ! Frame::plain_part( $part, 0 === $index ) ) {
				throw new DomainException( is_string( $part ) && strlen( $part ) > Frame::PART_BYTES ? 'limit' : 'shape' );
			}
		}
	}

	/**
	 * The action variables: a list of bounded parts (shape only, see action()) and their number; false is the empty list.
	 *
	 * @return array<int, string>
	 * @throws DomainException With the reason code 'shape' when the answer is not a list of texts or a part is not of the allowed alphabet, or 'limit' when there are too many parts or a part is past its bound.
	 */
	private static function variables(): array {
		$variables = self::call( 'bp_action_variables' );

		if ( false === $variables ) {
			return array();
		}

		if ( ! is_array( $variables ) || ! array_is_list( $variables ) ) {
			throw new DomainException( 'shape' );
		}

		if ( count( $variables ) > Frame::MAX_VARIABLES ) {
			throw new DomainException( 'limit' );
		}

		foreach ( $variables as $variable ) {
			if ( ! is_string( $variable ) ) {
				throw new DomainException( 'shape' );
			}

			if ( ! Frame::plain_part( $variable ) && ! DirectoryType::safe_segment( $variable ) ) {
				throw new DomainException( strlen( $variable ) > Frame::PART_BYTES ? 'limit' : 'shape' );
			}
		}

		return $variables;
	}

	/**
	 * A text answer. An empty text is "no value"; so is false, but only where BuddyPress documents it (the current component); null and every other non text is a wrong shape.
	 *
	 * @param mixed $value    The answer of a function.
	 * @param bool  $false_ok Whether false is the documented "no value".
	 * @throws DomainException With the reason code 'shape' when the value is neither a text nor a documented "no value".
	 */
	private static function text( mixed $value, bool $false_ok ): string {
		if ( '' === $value || ( $false_ok && false === $value ) ) {
			return '';
		}

		if ( ! is_string( $value ) ) {
			throw new DomainException( 'shape' );
		}

		return $value;
	}
}
