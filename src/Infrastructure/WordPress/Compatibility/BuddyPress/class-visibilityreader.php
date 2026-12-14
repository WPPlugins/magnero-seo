<?php
/**
 * Reads the anonymous visibility of a captured BuddyPress route.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress;

use DomainException;
use Throwable;
use WP_User;
use wpdb;

/**
 * Step two of the BuddyPress virtual contexts: for a Frame that Request captured, it proves, from BuddyPress's and WordPress's own anonymous answers and from a few bounded local metadata reads, whether an
 * anonymous visitor may see the route, and says it as a Visibility. Without proof there is no "public": every doubt is "restricted" or "unavailable", and unavailable never falls back to the metadata of a
 * native post. It supplies facts only; it is not head output, not canonical routing and not complete BuddyPress SEO, and no runtime or version support is claimed (upstream master as inspected by the
 * coordinator on 25 October 2026; nothing here was run).
 *
 * The read: the supplied frame must be a community frame; the current blog must be the frame's blog; a FRESH capture (Request::capture()) must have exactly the supplied identity (state, blog, parser, locale,
 * kind, component, action class and literal, variable count, navigation digest, object, member and group IDs: the cache token) before any fact is read, and a second fresh capture must still have it after
 * every fact. The current blog is checked again after every callback into WordPress or BuddyPress. A mismatch, a thrown error or a different blog makes the result "unavailable"; never another page's result.
 * Nothing is memoized: every call reads again, and a public result must be re-read before any later text or URL read.
 *
 * Gates (every one that applies, all required; any restricted gate wins over a later unavailable one only in the order below):
 *  1. The route shape. Only these shapes can be public: a directory of members, groups or activity (the home of the directory, or "page" with exactly one numeric variable), or a members or groups TYPE
 *     directory (Frame::is_typed(): a registered type with a directory, in the exact form Request proved; it needs the gates of its component and no more, and no registered word makes it an editing route); a member's profile home or "public"
 *     (members AND profile AND xprofile gates), a member's activity home or "just-me" (members AND activity gates) and the member root (members gate); a group's home (groups), its "activity" subpage (groups AND activity)
 *     and its "members" subpage (groups AND members); one single activity item. Personal, account, editing, managing, registration and activation routes are restricted ("private_route"); every other
 *     component, subpage (forum included), pagination of a subpage or action is "coverage"; an action of the class "other" (possibly a token) is "route". "restricts_hint() false" is never proof.
 *  2. Community visibility, per relevant component: the saved option "_bp_community_visibility" (read with bp_get_option(): the entry of the component, else "global", else the BuddyPress default "anyone";
 *     a malformed structure or entry is "shape") and bp_get_community_visibility( component ) (the effective answer, which also covers the legacy parser) must both be "anyone". "members" in either
 *     restricts ("component_gate"): a helper or a filter can never loosen a saved restriction.
 *  3. Anonymous capability: user_can( 0, 'bp_view', array( 'bp_component' => component ) ), in the captured current blog, never current_user_can() and never bp_user_can() (it can switch blogs). It is
 *     additional to the content rules below. It is relied on only while BuddyPress's mapper bp_map_meta_caps() exists and is registered on "map_meta_cap" at priority 10; otherwise "helper".
 *  4. A member: get_userdata() by the exact ID must be a WP_User of that ID; user_status must be exactly zero ("0" or 0); a spam or deleted flag, when present, exactly zero; bp_is_user_active() must answer a
 *     real true. A flagged or inactive account is restricted ("member_inactive"); a missing one is "missing"; another stored form is "shape". The object is reduced to these checks and discarded.
 *  5. A group: one bounded read of the group's id and status; status exactly "public" ("private" and "hidden" are "group_not_public" whatever the session; absent is "missing"; another value "shape").
 *     No name or description is read, and groups_get_group() is not used.
 *  6. A single activity item: one bounded read of the item's id, user_id, item_id, component, type, hide_sitewide and is_spam. Strictly: digits for the numbers, "0" or "1" for the flags (spam or hidden
 *     sitewide is "activity_hidden"), the type exactly "activity_update" (BuddyPress core's update) and the component "activity" or "groups"; anything else is "coverage" or "shape". The author must be
 *     a valid member (gate 4) and equal the frame's displayed member when the frame has one (members gate added; otherwise "mismatch"). For "groups", item_id must be a strictly public group (gate 5),
 *     equal the frame's group when it has one, and the groups gates are added; for "activity", the frame must have no group. No activity object is built, so no content or dynamic action is generated;
 *     primary_link, action and content are never read; no parent is followed. Alias URLs and redirects are not proof of a canonical page and stay for routing.
 *
 * The bounded local reads are the only SQL here, and it is read-only: "SELECT <allowlisted columns> FROM %i WHERE id = %d LIMIT 1", prepared by WordPress ($wpdb->prepare() with an identifier and an
 * integer; no request text is ever interpolated, the integer comes from the validated frame). The table is BuddyPress's own table_name of the active component, accepted only when it is a plain identifier
 * and exactly the base prefix or the current blog's prefix plus "bp_activity" or "bp_groups". No discovery, no scan, no loop, no write, no body or name column. wpdb error display is suppressed during the
 * read and restored; a database error, an empty or wrong answer becomes a finite reason and no database text leaves this class. The vendor helpers used (get_userdata, bp_get_option, bp_is_user_active,
 * bp_get_community_visibility, user_can and the WordPress meta capability filters) may read and fill WordPress's or BuddyPress's own local caches and options; this class writes nothing explicitly, fetches
 * nothing, schedules nothing, calls neither switch_to_blog() nor wp_set_current_user() itself, and registers no hook. That is NOT an atomicity or side-effect-free claim: arbitrary vendor and third party
 * callbacks behind those helpers can do anything, and BuddyPress reads its options with get_blog_option( root blog ), which switches blogs when the root is not the current one. This slice is therefore
 * ROOT BLOG ONLY: before every helper that can reach BuddyPress options (bp_get_option, bp_get_community_visibility, user_can, bp_is_active, get_userdata, bp_is_user_active, Request::capture()) and after it,
 * bp_get_root_blog_id() must be a strict positive integer equal to the captured current blog, else "scope". Foreign-root and multiblog installs are open coverage, not supported. The database object is
 * captured locally; the global must still be that same object, with the same prefixes, table and blog scope, after prepare() and immediately before the query and after it; suppression is restored only
 * on that same local object. Final frame equality does not prove that every mutable privacy fact stayed unchanged across arbitrary callbacks: the result is not an atomic or durable permit, and a consumer
 * of public text or URLs must read the visibility again. There is no loop and no retry. Third party privacy extensions (membership gates, hidden members, private groups of other plugins,
 * forum or bbPress rules) cannot be claimed compatible from these core rules.
 *
 * Every Throwable becomes "unavailable" ("error"); no exception, query or object text is kept. read() does not throw. A reader has no state: its constructor is the default one.
 */
final class VisibilityReader {

	/**
	 * Reads the anonymous visibility of a frame. Does not throw.
	 *
	 * @param Frame $frame The captured frame.
	 */
	public static function read( Frame $frame ): Visibility {
		$token = $frame->cache_token();

		if ( ! $frame->is_community() || null === $token ) {
			return Visibility::unavailable( 'frame', $frame );
		}

		$blog = $frame->blog_id();

		try {
			self::stable( $blog );

			if ( ! self::same( $token, Request::capture() ) ) {
				return Visibility::unavailable( 'changed', $frame );
			}

			self::stable( $blog );

			$reason = '';

			try {
				self::facts( $frame );
			} catch ( DomainException $failure ) {
				$reason = $failure->getMessage();
			}

			self::stable( $blog );

			if ( ! self::same( $token, Request::capture() ) ) {
				return Visibility::unavailable( 'changed', $frame );
			}

			self::stable( $blog );

			return '' === $reason ? Visibility::proven( $frame ) : Visibility::from_reason( $reason, $frame );
		} catch ( DomainException $failure ) {
			return Visibility::from_reason( $failure->getMessage(), $frame );
		} catch ( Throwable ) {
			return Visibility::unavailable( 'error', $frame );
		}
	}

	/**
	 * Throws a DomainException with the reason code unless every gate of the route is proven. Returns when the route is public.
	 *
	 * @param Frame $frame The community frame.
	 * @throws DomainException With the reason code of the first gate that is not proven ('private_route' or 'coverage' here; the steps it calls raise their own).
	 */
	private static function facts( Frame $frame ): void {
		$blog = $frame->blog_id();

		switch ( $frame->kind() ) {
			case Frame::KIND_DIRECTORY:
				self::gates( self::directory_components( $frame ), $blog );
				return;
			case Frame::KIND_MEMBER:
				self::gates( self::member_components( $frame ), $blog );
				self::account( $frame->member_id(), $blog );
				return;
			case Frame::KIND_GROUP:
				self::gates( self::group_components( $frame ), $blog );
				self::group( $frame->object_id(), $blog );
				return;
			case Frame::KIND_ACTIVITY:
				self::activity( $frame, $blog );
				return;
			default:
				if ( self::is_private( $frame ) ) {
					throw new DomainException( 'private_route' );
				}

				throw new DomainException( 'coverage' );
		}
	}

	/**
	 * Whether a fresh capture has exactly the identity of the supplied frame.
	 *
	 * @param string $token The cache token of the supplied frame.
	 * @param Frame  $fresh The fresh capture.
	 */
	private static function same( string $token, Frame $fresh ): bool {
		return $fresh->is_community() && $token === $fresh->cache_token();
	}

	/**
	 * The current blog must be the frame's blog.
	 *
	 * @param int $blog The frame's blog.
	 * @throws DomainException With the reason code 'scope' when the current blog is not the frame's blog.
	 */
	private static function scope( int $blog ): void {
		if ( get_current_blog_id() !== $blog ) {
			throw new DomainException( 'scope' );
		}
	}

	/**
	 * The current blog must be the frame's blog AND BuddyPress's root blog (strict positive integer): this slice is root blog only. BuddyPress reads its options with get_blog_option( root blog ), which
	 * switches blogs when the root is another one; a foreign or multiblog root is therefore "scope" (open coverage), never read.
	 *
	 * @param int $blog The frame's blog.
	 * @throws DomainException With the reason code 'helper' when bp_get_root_blog_id() is not available, or 'scope' when the current blog is not the frame's blog, or the root blog is not a positive integer equal to it.
	 */
	private static function stable( int $blog ): void {
		self::scope( $blog );

		if ( ! function_exists( 'bp_get_root_blog_id' ) ) {
			throw new DomainException( 'helper' );
		}

		$root = bp_get_root_blog_id();

		if ( ! is_int( $root ) || $root < 1 || $root !== $blog ) {
			throw new DomainException( 'scope' );
		}

		self::scope( $blog );
	}

	/**
	 * The database object, the prefixes and the scope must be exactly what the read started with: the blog scope is checked first (stable() calls the filtered bp_get_root_blog_id()), and only AFTER that
	 * callback are the global object and the prefixes compared, so no vendor callback runs after the final identity check.
	 *
	 * @param wpdb   $db     The local database object of this read.
	 * @param string $base   Its base prefix at the start.
	 * @param string $prefix Its prefix for the frame's blog at the start.
	 * @param int    $blog   The frame's blog.
	 * @throws DomainException With the reason code 'scope' when the database object, the prefixes or the scope are not exactly what the read started with.
	 */
	private static function database( wpdb $db, string $base, string $prefix, int $blog ): void {
		global $wpdb;

		self::stable( $blog );

		if ( $wpdb !== $db || $db->base_prefix !== $base || $db->get_blog_prefix( $blog ) !== $prefix ) {
			throw new DomainException( 'scope' );
		}
	}

	/**
	 * Whether a route that is not covered is a private one: a personal, account, editing or managing route. Callers throw "private_route" for it and their own literal reason otherwise.
	 *
	 * @param Frame $frame The frame.
	 */
	private static function is_private( Frame $frame ): bool {
		return in_array( $frame->component(), Frame::ACCOUNT_COMPONENTS, true ) || in_array( $frame->action_class(), array( Frame::ACTION_EDIT, Frame::ACTION_MANAGE, Frame::ACTION_ACCOUNT ), true );
	}

	/**
	 * Checks that the action class of a route can be a browsing one; throws the private or route reason otherwise.
	 *
	 * @param Frame $frame The frame.
	 * @throws DomainException With the reason code 'private_route' for a private action class, or 'route' for any other that cannot be a browsing one.
	 */
	private static function browsing( Frame $frame ): void {
		if ( in_array( $frame->action_class(), array( Frame::ACTION_HOME, Frame::ACTION_VIEW ), true ) ) {
			return;
		}

		if ( self::is_private( $frame ) ) {
			throw new DomainException( 'private_route' );
		}

		throw new DomainException( 'route' );
	}

	/**
	 * The components a directory needs, or an exception.
	 *
	 * @param Frame $frame The frame.
	 *
	 * @return array<int, string>
	 * @throws DomainException With the reason code 'coverage' when the route is not a directory the slice covers.
	 */
	private static function directory_components( Frame $frame ): array {
		self::browsing( $frame );

		$home  = Frame::ACTION_HOME === $frame->action_class();
		$pages = 'page' === $frame->action_literal() && 1 === $frame->variable_count();
		// A members or groups type directory: the Request capture proved its registration and its exact route form (the fresh captures of read() prove them again, the type digest is part of the token), and its action
		// class is "view" whatever its registered words are. It needs the very gates of its ordinary directory and nothing else; it is never an editing, managing or account route.
		$typed = $frame->is_typed() && in_array( $frame->component(), array( 'members', 'groups' ), true );

		if ( ! in_array( $frame->component(), Frame::DIRECTORY_COMPONENTS, true ) || ! ( $home || $pages || $typed ) ) {
			throw new DomainException( 'coverage' );
		}

		return array( $frame->component() );
	}

	/**
	 * The components a member route needs, or an exception.
	 *
	 * @param Frame $frame The frame.
	 *
	 * @return array<int, string>
	 * @throws DomainException With the reason code 'coverage' when the route is not a member route the slice covers.
	 */
	private static function member_components( Frame $frame ): array {
		self::browsing( $frame );

		$home    = Frame::ACTION_HOME === $frame->action_class();
		$literal = $frame->action_literal();

		if ( 0 !== $frame->variable_count() ) {
			throw new DomainException( 'coverage' );
		}

		switch ( $frame->component() ) {
			case 'members':
				if ( $home ) {
					return array( 'members' );
				}
				break;
			case 'profile':
			case 'xprofile':
				if ( $home || 'public' === $literal ) {
					return array( 'members', 'profile', 'xprofile' );
				}
				break;
			case 'activity':
				if ( $home || 'just-me' === $literal ) {
					return array( 'members', 'activity' );
				}
				break;
		}

		throw new DomainException( 'coverage' );
	}

	/**
	 * The components a group route needs, or an exception.
	 *
	 * @param Frame $frame The frame.
	 *
	 * @return array<int, string>
	 * @throws DomainException With the reason code 'coverage' when the route is not a group route the slice covers.
	 */
	private static function group_components( Frame $frame ): array {
		self::browsing( $frame );

		if ( 'groups' !== $frame->component() || 0 !== $frame->variable_count() ) {
			throw new DomainException( 'coverage' );
		}

		if ( Frame::ACTION_HOME === $frame->action_class() || 'home' === $frame->action_literal() ) {
			return array( 'groups' );
		}

		if ( 'activity' === $frame->action_literal() ) {
			return array( 'groups', 'activity' );
		}

		if ( 'members' === $frame->action_literal() ) {
			return array( 'groups', 'members' );
		}

		throw new DomainException( 'coverage' );
	}

	/**
	 * Proves a single activity item.
	 *
	 * @param Frame $frame The frame.
	 * @param int   $blog  The frame's blog.
	 * @throws DomainException With the reason code 'private_route', 'route', 'shape', 'activity_hidden', 'coverage' or 'mismatch' of the first proof of the activity item that fails.
	 */
	private static function activity( Frame $frame, int $blog ): void {
		if ( 'activity' !== $frame->component() || Frame::ACTION_VIEW !== $frame->action_class() || 0 !== $frame->variable_count() ) {
			if ( self::is_private( $frame ) ) {
				throw new DomainException( 'private_route' );
			}

			throw new DomainException( 'route' );
		}

		$row = self::fetch( 'activity', 'bp_activity', 'SELECT id, user_id, item_id, component, type, hide_sitewide, is_spam FROM %i WHERE id = %d LIMIT 1', $frame->object_id(), $blog, array( 'id', 'user_id', 'item_id', 'component', 'type', 'hide_sitewide', 'is_spam' ) );

		$id      = self::number( $row['id'] );
		$user_id = self::number( $row['user_id'] );
		$item_id = self::number( $row['item_id'] );
		$spam    = self::flag( $row['is_spam'] );
		$hidden  = self::flag( $row['hide_sitewide'] );

		if ( $id !== $frame->object_id() || $user_id < 1 ) {
			throw new DomainException( 'shape' );
		}

		if ( $spam || $hidden ) {
			throw new DomainException( 'activity_hidden' );
		}

		if ( ! is_string( $row['type'] ) || ! is_string( $row['component'] ) || 1 !== preg_match( '/\A[a-z_]{1,75}\z/', $row['type'] ) || 1 !== preg_match( '/\A[a-z_]{1,75}\z/', $row['component'] ) ) {
			throw new DomainException( 'shape' );
		}

		if ( 'activity_update' !== $row['type'] || ! in_array( $row['component'], array( 'activity', 'groups' ), true ) ) {
			throw new DomainException( 'coverage' );
		}

		$grouped    = 'groups' === $row['component'];
		$components = array( 'activity', 'members' );

		// BuddyPress's single activity screen rejects an author that is not the displayed member, so a displayed member that is absent (zero) is no evidence for the member permalink: it never matches a positive author.
		if ( ( $grouped && $item_id < 1 ) || ( $grouped && 0 !== $frame->group_id() && $frame->group_id() !== $item_id ) || ( ! $grouped && 0 !== $frame->group_id() ) || $frame->member_id() !== $user_id ) {
			throw new DomainException( 'mismatch' );
		}

		if ( $grouped ) {
			$components[] = 'groups';
		}

		self::gates( $components, $blog );
		self::account( $user_id, $blog );

		if ( $grouped ) {
			self::group( $item_id, $blog );
		}
	}

	/**
	 * Proves the community visibility and the anonymous capability of every component, in order; the first failure throws.
	 *
	 * @param array<int, string> $components The components.
	 * @param int                $blog       The frame's blog.
	 * @throws DomainException With the reason code 'helper', 'shape', 'component_gate' or 'capability' of the first gate that fails.
	 */
	private static function gates( array $components, int $blog ): void {
		if ( ! function_exists( 'bp_get_community_visibility' ) || ! function_exists( 'bp_get_option' ) || ! function_exists( 'user_can' ) || ! function_exists( 'bp_map_meta_caps' ) || ! function_exists( 'has_filter' ) ) {
			throw new DomainException( 'helper' );
		}

		if ( 10 !== has_filter( 'map_meta_cap', 'bp_map_meta_caps' ) ) {
			throw new DomainException( 'helper' );
		}

		self::stable( $blog );

		$saved = bp_get_option( '_bp_community_visibility', null );
		self::stable( $blog );

		if ( null !== $saved && ! is_array( $saved ) ) {
			throw new DomainException( 'shape' );
		}

		foreach ( array_values( array_unique( $components ) ) as $component ) {
			if ( 'members' === self::saved_value( $saved, $component ) ) {
				throw new DomainException( 'component_gate' );
			}

			self::stable( $blog );

			$effective = bp_get_community_visibility( $component );
			self::stable( $blog );

			if ( 'members' === $effective ) {
				throw new DomainException( 'component_gate' );
			}

			if ( 'anyone' !== $effective ) {
				throw new DomainException( 'shape' );
			}

			$can = user_can( 0, 'bp_view', array( 'bp_component' => $component ) );
			self::stable( $blog );

			if ( ! is_bool( $can ) ) {
				throw new DomainException( 'shape' );
			}

			if ( ! $can ) {
				throw new DomainException( 'capability' );
			}
		}
	}

	/**
	 * The saved community visibility of a component: its own entry, else the saved global one, else BuddyPress's default "anyone". A malformed entry throws.
	 *
	 * @param array<mixed>|null $saved     The saved option, or null when there is none.
	 * @param string            $component The component.
	 * @throws DomainException With the reason code 'shape' for a malformed entry.
	 */
	private static function saved_value( ?array $saved, string $component ): string {
		if ( null === $saved ) {
			return 'anyone';
		}

		foreach ( array( $component, 'global' ) as $key ) {
			if ( ! array_key_exists( $key, $saved ) ) {
				continue;
			}

			if ( ! in_array( $saved[ $key ], array( 'anyone', 'members' ), true ) ) {
				throw new DomainException( 'shape' );
			}

			return $saved[ $key ];
		}

		return 'anyone';
	}

	/**
	 * Proves a member account by its exact ID. The account object stays inside this method.
	 *
	 * @param int $user_id The member ID.
	 * @param int $blog    The frame's blog.
	 * @throws DomainException With the reason code 'shape', 'helper', 'missing' or 'member_inactive' of the first proof of the account that fails.
	 */
	private static function account( int $user_id, int $blog ): void {
		if ( $user_id < 1 ) {
			throw new DomainException( 'shape' );
		}

		if ( ! function_exists( 'get_userdata' ) || ! function_exists( 'bp_is_user_active' ) ) {
			throw new DomainException( 'helper' );
		}

		self::stable( $blog );

		$user = get_userdata( $user_id );
		self::stable( $blog );

		if ( false === $user ) {
			throw new DomainException( 'missing' );
		}

		if ( ! $user instanceof WP_User || ! is_int( $user->ID ) || $user->ID !== $user_id ) {
			throw new DomainException( 'shape' );
		}

		self::zero( $user->user_status );

		foreach ( array( 'spam', 'deleted' ) as $field ) {
			if ( isset( $user->$field ) ) {
				self::zero( $user->$field );
			}
		}

		unset( $user );

		self::stable( $blog );

		$active = bp_is_user_active( $user_id );
		self::stable( $blog );

		if ( ! is_bool( $active ) ) {
			throw new DomainException( 'shape' );
		}

		if ( ! $active ) {
			throw new DomainException( 'member_inactive' );
		}
	}

	/**
	 * An account flag must be exactly zero (a stored "0" or 0); another whole number restricts, any other form is a wrong shape.
	 *
	 * @param mixed $value The stored value.
	 * @throws DomainException With the reason code 'member_inactive' for another whole number, or 'shape' for any other form.
	 */
	private static function zero( mixed $value ): void {
		if ( '0' === $value || 0 === $value ) {
			return;
		}

		if ( is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/\A-?[0-9]{1,10}\z/', $value ) ) ) {
			throw new DomainException( 'member_inactive' );
		}

		throw new DomainException( 'shape' );
	}

	/**
	 * Proves that a group is strictly public, from its raw status.
	 *
	 * @param int $group_id The group ID.
	 * @param int $blog     The frame's blog.
	 * @throws DomainException With the reason code 'group_not_public' for a private or hidden group, or 'shape' for any other status or a malformed row.
	 */
	private static function group( int $group_id, int $blog ): void {
		$row = self::fetch( 'groups', 'bp_groups', 'SELECT id, status FROM %i WHERE id = %d LIMIT 1', $group_id, $blog, array( 'id', 'status' ) );

		if ( self::number( $row['id'] ) !== $group_id || ! is_string( $row['status'] ) ) {
			throw new DomainException( 'shape' );
		}

		if ( 'public' === $row['status'] ) {
			return;
		}

		throw new DomainException( in_array( $row['status'], array( 'private', 'hidden' ), true ) ? 'group_not_public' : 'shape' );
	}

	/**
	 * One bounded, read-only metadata row by exact ID: prepared by WordPress, one row at most, allowlisted columns only.
	 *
	 * @param string             $component The BuddyPress component that owns the table.
	 * @param string             $suffix    The table name without the prefix.
	 * @param string             $query     The query, a literal of this class with one identifier and one integer placeholder.
	 * @param int                $id        The positive ID from the validated frame.
	 * @param int                $blog      The frame's blog.
	 * @param array<int, string> $columns   The columns the query selects.
	 *
	 * @return array<string, mixed>
	 * @throws DomainException With the reason code 'helper', 'shape', 'coverage', 'database' or 'missing' of the first step of the read that fails.
	 */
	private static function fetch( string $component, string $suffix, string $query, int $id, int $blog, array $columns ): array {
		global $wpdb;

		$db = $wpdb;

		if ( ! $db instanceof wpdb || ! function_exists( 'buddypress' ) || ! function_exists( 'bp_is_active' ) || ! function_exists( 'bp_get_root_blog_id' ) || $id < 1 ) {
			throw new DomainException( 'helper' );
		}

		$base   = $db->base_prefix;
		$prefix = $db->get_blog_prefix( $blog );

		if ( ! is_string( $base ) || ! is_string( $prefix ) ) {
			throw new DomainException( 'shape' );
		}

		self::stable( $blog );

		$active = bp_is_active( $component );
		self::database( $db, $base, $prefix, $blog );

		if ( ! is_bool( $active ) ) {
			throw new DomainException( 'shape' );
		}

		if ( ! $active ) {
			throw new DomainException( 'coverage' );
		}

		$bp     = buddypress();
		$holder = is_object( $bp ) && isset( $bp->{$component} ) ? $bp->{$component} : null;
		$table  = is_object( $holder ) && isset( $holder->table_name ) ? $holder->table_name : null;
		self::database( $db, $base, $prefix, $blog );

		if ( ! is_string( $table ) || 1 !== preg_match( '/\A[A-Za-z0-9_]{1,64}\z/', $table ) || ! in_array( $table, array( $base . $suffix, $prefix . $suffix ), true ) ) {
			throw new DomainException( 'shape' );
		}

		$sql = $db->prepare( $query, $table, $id );
		self::database( $db, $base, $prefix, $blog );

		if ( ! is_string( $sql ) || '' === $sql ) {
			throw new DomainException( 'database' );
		}

		$previous = $db->suppress_errors( true );

		try {
			$row    = $db->get_row( $sql, ARRAY_A );
			$failed = '' !== (string) $db->last_error;
		} finally {
			$db->suppress_errors( (bool) $previous );
		}

		self::database( $db, $base, $prefix, $blog );

		if ( $failed ) {
			throw new DomainException( 'database' );
		}

		if ( null === $row ) {
			throw new DomainException( 'missing' );
		}

		if ( ! is_array( $row ) || count( $row ) !== count( $columns ) ) {
			throw new DomainException( 'shape' );
		}

		foreach ( $columns as $column ) {
			if ( ! array_key_exists( $column, $row ) ) {
				throw new DomainException( 'shape' );
			}
		}

		return $row;
	}

	/**
	 * A stored non negative whole number: canonical digits within the ID bound.
	 *
	 * @param mixed $value The stored value.
	 * @throws DomainException With the reason code 'shape' when the value is not canonical digits within the ID bound.
	 */
	private static function number( mixed $value ): int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A(?:0|[1-9][0-9]{0,' . ( Frame::ID_DIGITS - 1 ) . '})\z/', $value ) ) {
			throw new DomainException( 'shape' );
		}

		return (int) $value;
	}

	/**
	 * A stored zero or one flag: exactly "0" or "1".
	 *
	 * @param mixed $value The stored value.
	 * @throws DomainException With the reason code 'shape' when the value is not exactly "0" or "1".
	 */
	private static function flag( mixed $value ): bool {
		if ( '0' === $value ) {
			return false;
		}

		if ( '1' === $value ) {
			return true;
		}

		throw new DomainException( 'shape' );
	}
}
