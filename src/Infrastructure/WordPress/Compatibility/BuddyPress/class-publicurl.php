<?php
/**
 * The own public URL of a proven BuddyPress route, and the typed pagination of the request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress;

use DomainException;
use MagneroSEO\Domain\Url;

/**
 * Builds the address a BuddyPress page declares for itself, from explicit, object bound BuddyPress URL builders, and reads the typed pagination of the request. It is a reader of a supplied Frame: it proves nothing about
 * visibility (that is VisibilityReader's, read again by Projection around it) and it keeps no state, no memo and no raw request value.
 *
 * Provenance. The address comes from the documented BuddyPress builders for exactly the object the Frame names: the directory helpers (bp_get_members_directory_permalink(), bp_get_groups_directory_url() and
 * bp_get_activity_directory_permalink(): they delegate to the rewrites builder, which writes pretty or plain URLs from typed component inputs), bp_members_get_user_url() with the member's ID and structured path chunks (the
 * URL slug values single_item_component and single_item_action) and bp_get_group_url() with the group's ID and the path chunks of bp_groups_get_path_chunks(). The slug values are the ACTUAL URL values: the member
 * component and action slugs come from bp_rewrites_get_slug() (it maps a customized slug and answers the default word otherwise), the group action slugs from bp_groups_get_path_chunks(); a literal of this class is
 * never put into an address as if it were the site's slug. An ordinary directory (no type) that is the front page of the site (bp_is_directory_homepage(), strict boolean) declares the site root, trailingslashit( bp_get_root_url() ),
 * which must be exactly the home root (see root()); the member and group chains below keep the real directory address as their parent, they are never rooted at home. A registered TYPE directory (Frame::is_typed()) is never that:
 * its address is bp_get_member_type_directory_permalink() or bp_get_group_type_directory_permalink() for the validated registered name (type_url()), and it is never normalized to the ordinary directory
 * address or to the root, front page or not (directory_state()). Every path segment of every accepted address must also be free of a literal or percent encoded dot segment, an encoded separator,
 * backslash or control character and a malformed escape (DirectoryType::escapes_safe(), decoded once; a legitimately percent encoded UTF-8 segment passes). The member's default component is left out of the address when BuddyPress's own canonical stack does: the current component is the default one
 * (bp_is_current_component() on buddypress()->default_component, a real boolean) and there is no action.
 * BuddyPress synthesizes the default component and its default sub screen (activity "just-me", profile "public") AFTER it recorded its canonical stack, so a member ROOT request reads as that default screen from
 * bp_current_action(); such a frame is told from an explicit default screen route only by the ORIGINAL route (origin_route()). That is the one extension of the read contract: the main WP_Query's parsed query
 * vars under the LIVE members rewrite keys single_item, single_item_component and single_item_action (WordPress's own parse of the request: never REQUEST_URI, the raw query, a cookie or a session; the main query is
 * the global wp_the_query and must be the very object of the global wp_query), bp_core_get_query_parser(), bp_members_get_user_slug() for the frame's member and, for the legacy parser only, buddypress()->unfiltered_uri
 * (BP Classic 1.4.1's raw path chunks, bound by exact position to the members directory chunks and the member). It applies to a member frame at a component's default sub screen (activity "just-me", profile "public"):
 * the member root and the default component alone are the member root (as BuddyPress's own canonical stack drops the default component without an action), another component alone is that component's own address
 * (no action), an explicit default screen action keeps the chunks below. Component and action are bounded plain route parts that must match the frame's own (custom slugs included). A missing, malformed, array,
 * foreign or mismatching evidence, a secondary main query or an unbindable legacy list is a DomainException (no address is guessed); the legacy parser in plain routing keeps the previous explicit route. The evidence
 * is read fresh on every call and is part of default_state().
 * It never uses bp_get_canonical_url() (it mutates and caches the BuddyPress stack and can keep a stale same-origin
 * URL), primary_link, HTTP_HOST or REQUEST_URI, it never clears a BuddyPress global to force a recomputation and it changes no redirect.
 *
 * Validation. Whatever a builder (or a filter on it) returns is accepted only as follows. It is an absolute http(s) URL by Domain\Url (no credentials, no control or markup characters, at most Url::MAX_LENGTH), has no
 * fragment, no dot segment, at most MAX_SEGMENTS path segments and MAX_QUERY_KEYS query pairs, is on exactly the origin of home_url( '/' ) (scheme, host compared in lower case without any prefix trick, and the effective
 * port: absent is 80 for http and 443 for https) and its path is the home path or below it at a segment boundary. And it carries the identity of the object by CHAIN: a member or group address must be exactly its
 * object bound root (the same builder, the same ID, no chunks) plus the structured route, and that root must be exactly the directory address of its component plus one slug. In pretty routing this is segment
 * equality (the root's segments are a prefix, the extra segments are exactly the expected ones, no query); in plain routing every address is on the home path and its query is compared as an exact map, independent of
 * the order of the arguments, built from the LIVE rewrite_ids map of the component (the actual normalized keys, never source literals, a value's position or a parent's own keys): the directory is {directory: 1}, the
 * object's root adds exactly one single_item key with a bounded plain nonempty slug, and the route adds exactly one key per semantic chunk (member single_item_component and single_item_action, group
 * single_item_action, a single activity's member component and item ID). A missing, malformed or colliding live key is refused; a wrong key, value, extra or missing argument never passes. So "/members/bob/activity/" never
 * describes the captured member alice because its suffix matches, a child of another directory or another object never passes, and a value under a wrong key never counts. Anything else is "url", never repaired and never
 * replaced by another address.
 *
 * Pagination. The core collection templates paginate with one typed argument each, with the default names: upage (members directory), grpage (groups directory), acpage (activity streams: the activity directory, a
 * member's activity pages, a group's home and activity stream) and mlpage (a group's members list), by GET. This class reads that one argument from the GET input of a GET or HEAD request, never the body, cookies, nonces or
 * a merged request array: it must be absent, or plain decimal digits without a sign, fraction, exponent or leading zero, within MAX_PAGE_DIGITS. A present but malformed value (an empty text, zero, a leading zero, an
 * array, a huge number) is "paging", never page one; so is a query input over MAX_QUERY_KEYS keys. Page one is the address itself; page N adds only that argument (add_query_arg), as BuddyPress's own pagination links do,
 * so page two never collapses into page one. The routing arguments of plain permalinks are taken from the built page one URL and not guessed: a request key that the built URL carries must carry exactly its value (a
 * different value is "url"). The only other generated core link parameter that is accepted is the groups directory's num=20 (the page size the template assigns itself, an exact default); every other query key that is not a
 * tracking key of IGNORED_KEYS makes the view "filtered": a search, scope, type, sort or any other filter the class does not know (a conservative policy, not compatibility with custom query arguments, a customized page
 * size or a customized pagination argument). Only the key names, the routing values, the default values and the typed digits are read; the values of every other key are never read, kept or passed on. A path based
 * page ("page" action) and a front template other than the activity stream of a group's home are explicit coverage, not guessed.
 *
 * Every refusal is a DomainException with a finite code: "frame", "helper", "shape", "method", "coverage", "paging", "url", "error". No code holds text of the input.
 */
final class PublicUrl {

	/**
	 * Most path segments of an accepted address.
	 */
	public const MAX_SEGMENTS = 16;

	/**
	 * Most query pairs of an accepted address, and most GET keys that are looked at (more is "paging").
	 */
	public const MAX_QUERY_KEYS = 16;

	/**
	 * Most digits of a page number.
	 */
	public const MAX_PAGE_DIGITS = 6;

	/**
	 * The campaign and click tracking keys that never change what a page shows: they neither make a view filtered nor reach any address.
	 */
	public const IGNORED_KEYS = array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'fbclid', 'gclid' );

	/**
	 * The default pagination argument of each core collection template, by the component of the collection.
	 */
	private const PAGE_ARGUMENTS = array(
		'members'  => 'upage',
		'groups'   => 'grpage',
		'activity' => 'acpage',
	);

	/**
	 * The page one URL of a route, validated, or a DomainException.
	 *
	 * @param Frame $frame The community frame the address is for.
	 *
	 * @throws DomainException With a finite code ("frame" for a frame that is not a community one, "coverage" for a route this class does not cover, else the code of the failed builder or validation) when no valid address can be told.
	 */
	public static function base( Frame $frame ): string {
		if ( ! $frame->is_community() ) {
			throw new DomainException( 'frame' );
		}

		switch ( $frame->kind() ) {
			case Frame::KIND_DIRECTORY:
				if ( $frame->is_typed() ) {
					// A registered type directory has its own address: never the ordinary directory's, never the site root, front page or not.
					return self::type_url( $frame );
				}

				if ( Frame::ACTION_HOME !== $frame->action_class() ) {
					// A path based page is neither proven as a canonical form here nor guessed.
					throw new DomainException( 'coverage' );
				}

				// An ordinary directory that is the site's front page declares the site root, as BuddyPress's own canonical does (front directory, no action, no type: trailingslashit( bp_get_root_url() )). The
				// object chains below (member and group parents) keep the real directory address: only this branch changes.
				if ( self::directory_front( $frame ) ) {
					return self::root();
				}

				return self::directory_address( $frame->component() );
			case Frame::KIND_MEMBER:
				return self::member_url( $frame );
			case Frame::KIND_GROUP:
				return self::group_url( $frame );
			case Frame::KIND_ACTIVITY:
				return self::activity_url( $frame );
			default:
				throw new DomainException( 'coverage' );
		}
	}

	/**
	 * The name of the typed pagination argument of a route, or an empty text when the route has no pagination this slice knows: the directories paginate with their own argument, a member's activity pages and a group's
	 * home and activity stream with acpage, a group's members list with mlpage, and nothing else does.
	 *
	 * @param Frame $frame The community frame.
	 */
	public static function argument( Frame $frame ): string {
		switch ( $frame->kind() ) {
			case Frame::KIND_DIRECTORY:
				return self::PAGE_ARGUMENTS[ $frame->component() ] ?? '';
			case Frame::KIND_MEMBER:
				return 'activity' === $frame->component() ? self::PAGE_ARGUMENTS['activity'] : '';
			case Frame::KIND_GROUP:
				if ( 'members' === $frame->action_literal() ) {
					return 'mlpage';
				}

				return Frame::ACTION_HOME === $frame->action_class() || in_array( $frame->action_literal(), array( 'home', 'activity' ), true ) ? self::PAGE_ARGUMENTS['activity'] : '';
			default:
				return '';
		}
	}

	/**
	 * The generated link parameters of a route that are exact core defaults and so never make a view filtered: the groups directory's own page size, num=20 (its template assigns it itself and adds it to every pagination
	 * link). Nothing else is a default here: no sort, order or type is assumed.
	 *
	 * @param Frame $frame The community frame.
	 *
	 * @return array<string, string>
	 */
	public static function defaults( Frame $frame ): array {
		return Frame::KIND_DIRECTORY === $frame->kind() && 'groups' === $frame->component() ? array( 'num' => '20' ) : array();
	}

	/**
	 * The URL of page N of a route: page one is the base itself, any other page adds only the typed argument.
	 *
	 * @param string $base     The validated page one URL.
	 * @param string $argument The pagination argument of the route (argument()).
	 * @param int    $page     The page, 1-based.
	 *
	 * @throws DomainException "coverage" when a later page is asked for a route with no pagination argument, "url" when the result is not an acceptable address.
	 */
	public static function with_page( string $base, string $argument, int $page ): string {
		if ( $page <= 1 ) {
			return $base;
		}

		if ( '' === $argument ) {
			throw new DomainException( 'coverage' );
		}

		$url = add_query_arg( $argument, (string) $page, $base );

		if ( ! is_string( $url ) || null === Url::sanitize( $url ) || str_contains( $url, '#' ) ) {
			throw new DomainException( 'url' );
		}

		return $url;
	}

	/**
	 * The typed pagination and filter state of the current GET or HEAD request, as plain values: the page and whether the view is filtered. A malformed page or an over-limit query is a DomainException ("paging"); another
	 * method is "method"; a routing key with another value than the built address is "url".
	 *
	 * @param string                $base     The validated page one URL of the route (its query arguments are the routing arguments that never count as a filter).
	 * @param string                $argument The pagination argument of the route, or an empty text.
	 * @param array<string, string> $defaults The generated core link parameters that are exact defaults (see defaults()).
	 *
	 * @return array{page: int, filtered: bool}
	 *
	 * @throws DomainException "method" for another request method, "paging" for a malformed page or an over-limit query, "url" for a routing key with another value than the built address.
	 */
	public static function request( string $base, string $argument, array $defaults = array() ): array {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			throw new DomainException( 'method' );
		}

		$routing  = self::arguments( $base );
		$page     = 1;
		$filtered = false;
		$count    = 0;

		if ( '' !== $argument && array_key_exists( $argument, $routing ) ) {
			throw new DomainException( 'url' );
		}

		foreach ( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ) as $name => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only public render navigation: nothing is changed, only key names, routing values and one digit text are looked at.
			++$count;

			if ( $count > self::MAX_QUERY_KEYS ) {
				throw new DomainException( 'paging' );
			}

			$key = (string) $name;

			if ( '' !== $argument && $argument === $key ) {
				$page = self::page( $value );

				continue;
			}

			// A routing key of the built address (plain permalinks) must carry exactly the routing value of that address: a different value is another route, never silently accepted.
			if ( array_key_exists( $key, $routing ) ) {
				if ( $value !== $routing[ $key ] ) {
					throw new DomainException( 'url' );
				}

				continue;
			}

			// An exact core default (a generated link parameter that says nothing the address does not) or a tracking key neither filters nor changes the page.
			if ( array_key_exists( $key, $defaults ) && $value === $defaults[ $key ] ) {
				continue;
			}

			if ( ! in_array( $key, self::IGNORED_KEYS, true ) ) {
				$filtered = true;
			}
		}

		return array(
			'page'     => $page,
			'filtered' => $filtered,
		);
	}

	/**
	 * The query arguments of an address, as PHP names and decodes them in GET (so a key with a dot or space compares the same on both sides): the routing arguments of plain permalinks, empty for pretty routing.
	 *
	 * @param string $url The address.
	 *
	 * @return array<string, mixed>
	 */
	public static function arguments( string $url ): array {
		$query = wp_parse_url( $url, PHP_URL_QUERY );

		if ( ! is_string( $query ) || '' === $query ) {
			return array();
		}

		$args = array();

		parse_str( $query, $args );

		$named = array();

		foreach ( $args as $key => $value ) {
			$named[ (string) $key ] = $value;
		}

		return $named;
	}

	/**
	 * The member's default component of this request as a validated pair: the slug text BuddyPress keeps in buddypress()->default_component and whether the current component is that one (bp_is_current_component(), a real
	 * boolean; it maps component IDs and customized slugs the way BuddyPress does), as "slug:1" or "slug:0". An empty text when the route does not use it or when BuddyPress cannot tell (the address builder then refuses if
	 * it needed it). It is a live input: a caller that uses an address built from it keeps this pair in its before and after checks.
	 *
	 * @param Frame $frame The community frame.
	 */
	public static function default_state( Frame $frame ): string {
		if ( Frame::KIND_MEMBER !== $frame->kind() ) {
			return '';
		}

		try {
			return self::default_component() . ':' . ( self::is_default_current() ? '1' : '0' ) . ( self::needs_origin( $frame ) ? ':' . self::origin_route( $frame ) : '' );
		} catch ( DomainException ) {
			return '';
		}
	}

	/**
	 * The semantic state of a directory route that its address rests on, as an internal snapshot text "component:front:type" ("members:1:" when the ordinary directory is the front page, "members:0:" when not;
	 * the trailing part is the digest of the registered type of a type directory, empty for the ordinary directory). It is empty for a route that is not a directory. It is read from BuddyPress's own helpers, fresh,
	 * and is strict: a missing helper ("helper"), an answer of the wrong shape ("shape"), a type that is not the registered one of the frame ("changed") or an unproven type ("route", "limit") is a DomainException,
	 * never a permissive default. A type directory never reads the front page flag: its address never depends on it. It is a live input: a caller that uses an address built from it keeps this snapshot in its before
	 * and after checks (a callback may change it while the address stays equal). The snapshot is internal: never output, log or send it.
	 *
	 * @param Frame $frame The community frame.
	 */
	public static function directory_state( Frame $frame ): string {
		if ( Frame::KIND_DIRECTORY !== $frame->kind() ) {
			return '';
		}

		$facts = self::directory_facts( $frame );

		return $frame->component() . ':' . ( $facts['front'] ? '1' : '0' ) . ':' . $facts['type'];
	}

	/**
	 * The fresh semantic facts of a directory frame: the digest of its registered type read again (empty for an ordinary directory) and, for an ordinary directory only, whether it is the WordPress front page
	 * (bp_is_directory_homepage(), a real boolean). The type read must be exactly the frame's type (an ordinary directory that has gained a type, a type that is gone or another one is "changed"). A
	 * DomainException otherwise: see directory_state().
	 *
	 * @param Frame $frame The directory frame.
	 *
	 * @return array{front: bool, type: string}
	 *
	 * @throws DomainException "coverage" for a component that is not a directory one, "changed" when the registered type differs from the frame's, "shape" when the front page answer is not a boolean, or the code of a missing helper.
	 */
	private static function directory_facts( Frame $frame ): array {
		$component = $frame->component();

		if ( ! in_array( $component, Frame::DIRECTORY_COMPONENTS, true ) ) {
			throw new DomainException( 'coverage' );
		}

		$type   = 'activity' === $component ? null : DirectoryType::read( $component );
		$digest = null === $type ? '' : $type['digest'];

		if ( $digest !== $frame->type() ) {
			throw new DomainException( 'changed' );
		}

		if ( '' !== $digest ) {
			return array(
				'front' => false,
				'type'  => $digest,
			);
		}

		$front = self::helper( 'bp_is_directory_homepage', $component );

		if ( ! is_bool( $front ) ) {
			throw new DomainException( 'shape' );
		}

		return array(
			'front' => $front,
			'type'  => '',
		);
	}

	/**
	 * Whether the ordinary directory of the frame is the WordPress front page: see directory_facts(). A type directory is never reported as the front page.
	 *
	 * @param Frame $frame The directory frame.
	 */
	private static function directory_front( Frame $frame ): bool {
		return self::directory_facts( $frame )['front'];
	}

	/**
	 * The validated page one address of a type directory: BuddyPress's explicit type permalink helper for the registered type name, own origin and home path, and exactly the directory address plus the type route.
	 * Pretty routing (no query on the address): the directory's path segments are a prefix and the extra segments are exactly the type base and the directory slug, and the directory has no query either. Plain
	 * routing (a query on the address): the same path, and the arguments are, as a map independent of their order, EXACTLY the component's live directory key with the value "1" and its live directory type key with the
	 * registered directory slug (buddypress()->members or ->groups, rewrite_ids['directory'] and ['directory_type']; two distinct, plain, bounded keys), while the directory address itself carries exactly the directory
	 * key and "1". Another key, value or number of arguments, a missing or malformed live key, a mix of pretty and plain or a different path is "url". The address is never the ordinary directory's, never the
	 * site root, and never repaired or replaced.
	 *
	 * @param Frame $frame The type directory frame.
	 *
	 * @throws DomainException "changed" when the registered type is not the frame's, "url" when the address is not exactly the directory address plus the type route, else the code of the failed builder or validation.
	 */
	private static function type_url( Frame $frame ): string {
		$component = $frame->component();
		$type      = DirectoryType::read( $component );

		if ( null === $type || $type['digest'] !== $frame->type() ) {
			throw new DomainException( 'changed' );
		}

		$parent = self::plain( self::directory_url( $component ) );
		$url    = self::plain( self::text( self::helper( 'members' === $component ? 'bp_get_member_type_directory_permalink' : 'bp_get_group_type_directory_permalink', $type['name'] ) ) );
		$above  = self::origin( $parent );
		$child  = self::origin( $url );

		if ( null === $above || null === $child || ( '' === $child['query'] ) !== ( '' === $above['query'] ) ) {
			throw new DomainException( 'url' );
		}

		if ( '' === $child['query'] ) {
			self::within( $url, $parent, 2, array( $type['base'], $type['slug'] ) );

			return $url;
		}

		$keys = self::type_keys( $component );

		// Plain permalinks are written on the home URL: both addresses must be exactly on the home path, not merely on the same path below it.
		self::plain_path( $child['path'] );
		self::plain_path( $above['path'] );

		$expected = array(
			$keys['directory'] => '1',
			$keys['type']      => $type['slug'],
		);

		if ( $child['path'] !== $above['path'] || ! self::same_map( self::arguments( $url ), $expected ) || ! self::same_map( self::arguments( $parent ), array( $keys['directory'] => '1' ) ) ) {
			throw new DomainException( 'url' );
		}

		return $url;
	}

	/**
	 * Whether two query argument maps are the same set of keys with strictly equal text values, in any order.
	 *
	 * @param array<string, mixed> $have The arguments of an address.
	 * @param array<string, mixed> $want The expected arguments.
	 */
	private static function same_map( array $have, array $want ): bool {
		ksort( $have );
		ksort( $want );

		return $have === $want;
	}

	/**
	 * The live query keys BuddyPress's plain permalinks use for the directory and the directory type of a component: the "directory" and "directory_type" entries of the component's rewrite IDs (see rewrite_keys()).
	 *
	 * @param string $component The directory component: members or groups.
	 *
	 * @return array{directory: string, type: string}
	 */
	private static function type_keys( string $component ): array {
		$keys = self::rewrite_keys( $component, array( 'directory', 'directory_type' ) );

		return array(
			'directory' => $keys['directory'],
			'type'      => $keys['directory_type'],
		);
	}

	/**
	 * The live query keys of the plain permalinks of a component for the given semantic names: BuddyPress's plain branch of bp_rewrites_get_url() adds directory=1 and then, for each entry of the component's
	 * rewrite_ids, qv[rewrite_ids[name]] = value (the semantic names are directory, directory_type, single_item, single_item_component, single_item_action; which ones a component has is its own map). The keys are
	 * the ACTUAL ones of the live map (normalized by BP_Component), never source literals such as bp_* names, never guessed from a value or an order. Every asked name must exist as a plain, bounded key and the asked
	 * keys must be pairwise distinct; a missing, malformed or colliding key is a DomainException ("helper" when the map cannot be read, "shape" otherwise).
	 *
	 * @param string             $component The component: members or groups.
	 * @param array<int, string> $names     The semantic names asked for.
	 *
	 * @return array<string, string> The live key by semantic name.
	 *
	 * @throws DomainException "helper" when the rewrite map cannot be read, "shape" for a missing, malformed or colliding key.
	 */
	private static function rewrite_keys( string $component, array $names ): array {
		if ( ! function_exists( 'buddypress' ) ) {
			throw new DomainException( 'helper' );
		}

		$bp     = buddypress();
		$holder = is_object( $bp ) && isset( $bp->{$component} ) ? $bp->{$component} : null;
		$ids    = is_object( $holder ) && isset( $holder->rewrite_ids ) ? $holder->rewrite_ids : null;

		if ( ! is_array( $ids ) ) {
			throw new DomainException( 'helper' );
		}

		$keys = array();

		foreach ( $names as $name ) {
			$key = $ids[ $name ] ?? null;

			if ( ! is_string( $key ) || 1 !== preg_match( '/\A[A-Za-z0-9_]{1,64}\z/', $key ) || in_array( $key, $keys, true ) ) {
				throw new DomainException( 'shape' );
			}

			$keys[ $name ] = $key;
		}

		return $keys;
	}

	/**
	 * The validated address of the ordinary directory of a component. Pretty routing (no query) is the helper's address as it is. Plain routing is exactly the home path and, as a map independent of order, exactly the
	 * component's live directory key with the value "1" (rewrite_keys()); any other key, value, number of arguments or another path is "url".
	 *
	 * @param string $component The directory component: members, groups or activity.
	 *
	 * @throws DomainException "url" for an address that is not exactly the directory's, else the code of the failed builder or validation.
	 */
	private static function directory_address( string $component ): string {
		$url   = self::plain( self::directory_url( $component ) );
		$parts = self::origin( $url );

		if ( null === $parts ) {
			throw new DomainException( 'url' );
		}

		if ( '' !== $parts['query'] ) {
			self::plain_path( $parts['path'] );

			if ( ! self::same_map( self::arguments( $url ), array( self::directory_key( $component ) => '1' ) ) ) {
				throw new DomainException( 'url' );
			}
		}

		return $url;
	}

	/**
	 * The live directory key of a component: members and groups have it in their rewrite IDs; the activity component has it too (rewrite_keys() refuses a component whose map lacks it).
	 *
	 * @param string $component The directory component.
	 */
	private static function directory_key( string $component ): string {
		return self::rewrite_keys( $component, array( 'directory' ) )['directory'];
	}

	/**
	 * Requires the path of a plain routing address to be exactly the home path (plain permalinks add their query to the home URL), else "url".
	 *
	 * @param string $path The path of the address.
	 *
	 * @throws DomainException "url" when the path is not the home path.
	 */
	private static function plain_path( string $path ): void {
		$home = self::origin( home_url( '/' ) );

		if ( null === $home || trailingslashit( $path ) !== trailingslashit( $home['path'] ) ) {
			throw new DomainException( 'url' );
		}
	}

	/**
	 * The validated address of the end of an object chain, keyed by the live rewrite map of the component. Pretty routing: the segment chain (see within()), the route values in the order of the chunks. Plain
	 * routing: all three addresses are on the home path and carry exactly these argument sets, each compared as a map independent of the order of the query: the parent is {directory: "1"}, the object's root is the parent
	 * plus {single_item: one bounded plain nonempty slug} and the end is the root plus exactly one entry for every chunk, under the live key of its semantic name. The keys come from the component's live
	 * rewrite_ids (rewrite_keys(), never source literals or the position of a value); an unknown, missing or colliding key, a wrong key, value, extra or missing argument, an array value or another path is "url" or
	 * "shape". Values are compared as BuddyPress wrote them into the address (BP_Component normalizes the keys; the values here are the slugs and the object ID of the explicit object bound builders).
	 *
	 * @param string                $component The component whose rewrite_ids map the plain keys: members or groups.
	 * @param string                $directory The validated address of the directory of the component.
	 * @param string                $root      The unvalidated object bound root (the builder with the object's ID and no chunks).
	 * @param string|null           $end       The unvalidated address with the structured route, null when the route is the root itself.
	 * @param array<string, string> $chunks    The semantic route chunks the end adds to the root (single_item_component, single_item_action), in URL order.
	 *
	 * @throws DomainException "url" when an address is not the expected chain, "shape" or "helper" for a missing, malformed or colliding live key, else the code of the failed validation.
	 */
	private static function chain_keyed( string $component, string $directory, string $root, ?string $end, array $chunks ): string {
		$directory = self::plain( $directory );
		$root      = self::plain( $root );
		$above     = self::origin( $directory );
		$middle    = self::origin( $root );

		if ( null === $above || null === $middle || ( '' === $above['query'] ) !== ( '' === $middle['query'] ) ) {
			throw new DomainException( 'url' );
		}

		if ( null === $end && array() !== $chunks ) {
			throw new DomainException( 'url' );
		}

		$end = null === $end ? null : self::plain( $end );

		if ( '' === $above['query'] ) {
			self::within( $root, $directory, 1, null );

			if ( null !== $end ) {
				self::within( $end, $root, count( $chunks ), array_values( $chunks ) );
			}

			return $end ?? $root;
		}

		$keys = self::rewrite_keys( $component, array_merge( array( 'directory', 'single_item' ), array_keys( $chunks ) ) );
		$want = array( $keys['directory'] => '1' );

		self::plain_path( $above['path'] );

		if ( $middle['path'] !== $above['path'] || ! self::same_map( self::arguments( $directory ), $want ) ) {
			throw new DomainException( 'url' );
		}

		$item = self::arguments( $root )[ $keys['single_item'] ] ?? null;

		if ( ! is_string( $item ) || ! Frame::plain_part( $item ) ) {
			throw new DomainException( 'url' );
		}

		$want[ $keys['single_item'] ] = $item;

		if ( ! self::same_map( self::arguments( $root ), $want ) ) {
			throw new DomainException( 'url' );
		}

		if ( null === $end ) {
			return $root;
		}

		$last = self::origin( $end );

		if ( null === $last || $last['path'] !== $above['path'] ) {
			throw new DomainException( 'url' );
		}

		foreach ( $chunks as $name => $value ) {
			$want[ $keys[ $name ] ] = $value;
		}

		if ( ! self::same_map( self::arguments( $end ), $want ) ) {
			throw new DomainException( 'url' );
		}

		return $end;
	}

	/**
	 * The validated site root of a front page directory: trailingslashit( bp_get_root_url() ), which must be exactly the home root (the origin and the path of home_url( '/' ), no query, no fragment). Anything else is a
	 * DomainException ("helper", "url").
	 *
	 * @throws DomainException "helper" when the builder is missing, "url" when the address is not exactly the home root.
	 */
	private static function root(): string {
		$raw  = self::text( self::helper( 'bp_get_root_url' ) );
		$url  = self::plain( trailingslashit( $raw ) );
		$page = self::origin( $url );
		$home = self::origin( home_url( '/' ) );

		if ( null === $page || null === $home || '' !== $page['query'] || $page['scheme'] !== $home['scheme'] || $page['host'] !== $home['host'] || $page['port'] !== $home['port'] || trailingslashit( $page['path'] ) !== trailingslashit( $home['path'] ) ) {
			throw new DomainException( 'url' );
		}

		return $url;
	}

	/**
	 * The default component slug of the members component (BuddyPress keeps it in buddypress()->default_component: the front template, else the activity slug, else the profile slug; a constant may override it): a plain,
	 * bounded component text, or a DomainException ("helper" when it cannot be read, "shape" when it is not a plain slug).
	 *
	 * @throws DomainException "helper" when the default component cannot be read, "shape" when it is not a plain slug.
	 */
	private static function default_component(): string {
		if ( ! function_exists( 'buddypress' ) ) {
			throw new DomainException( 'helper' );
		}

		$bp      = buddypress();
		$default = is_object( $bp ) && isset( $bp->default_component ) ? $bp->default_component : null;

		if ( ! is_string( $default ) ) {
			throw new DomainException( 'helper' );
		}

		if ( ! Frame::plain_component( $default ) ) {
			throw new DomainException( 'shape' );
		}

		return $default;
	}

	/**
	 * Whether the current component is the member's default one, as BuddyPress's own predicate answers (a real boolean, or a DomainException).
	 *
	 * @throws DomainException "shape" when the answer is not a boolean, else the code of a missing helper or an unreadable default component.
	 */
	private static function is_default_current(): bool {
		$answer = self::helper( 'bp_is_current_component', self::default_component() );

		if ( ! is_bool( $answer ) ) {
			throw new DomainException( 'shape' );
		}

		return $answer;
	}

	/**
	 * The page number of a typed pagination value: plain decimal digits only, never a zero, never a leading zero, never an array.
	 *
	 * @param mixed $value The raw GET value.
	 *
	 * @throws DomainException "paging" when the value is not plain decimal digits within the bound.
	 */
	private static function page( mixed $value ): int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[1-9][0-9]{0,' . ( self::MAX_PAGE_DIGITS - 1 ) . '}\z/', $value ) ) {
			throw new DomainException( 'paging' );
		}

		return (int) $value;
	}

	/**
	 * The directory address of a component, as BuddyPress's own helper answers (unvalidated).
	 *
	 * @param string $component The directory component: members, groups or activity.
	 */
	private static function directory_url( string $component ): string {
		// The groups directory helper of current BuddyPress is bp_get_groups_directory_url() (no arguments for the root); the members and activity ones are the permalink helpers.
		$helper = match ( $component ) {
			'members' => 'bp_get_members_directory_permalink',
			'groups' => 'bp_get_groups_directory_url',
			'activity' => 'bp_get_activity_directory_permalink',
			default => '',
		};

		return self::text( self::helper( $helper ) );
	}

	/**
	 * The address of a member route (the member root, the profile pages, the member's activity pages): the member root, or the member root plus the structured route, chained to the members directory.
	 *
	 * @param Frame $frame The member frame.
	 */
	private static function member_url( Frame $frame ): string {
		$route = self::member_route( $frame );

		return self::chain_keyed( 'members', self::directory_address( 'members' ), self::text( self::helper( 'bp_members_get_user_url', $frame->member_id() ) ), array() === $route['chunks'] ? null : self::text( self::helper( 'bp_members_get_user_url', $frame->member_id(), $route['chunks'] ) ), $route['chunks'] );
	}

	/**
	 * The address of one single activity item: the author's member root plus the activity component and the item's ID as the action (BuddyPress's own member permalink of an item), chained to the members directory.
	 *
	 * @param Frame $frame The activity frame.
	 *
	 * @throws DomainException "frame" when the frame has no author or is not of the activity component, else the code of the failed builder or validation.
	 */
	private static function activity_url( Frame $frame ): string {
		if ( $frame->member_id() < 1 || 'activity' !== $frame->component() ) {
			throw new DomainException( 'frame' );
		}

		$slug   = self::slug( 'member_activity', 'activity' );
		$action = (string) $frame->object_id();
		$chunks = array(
			'single_item_component' => $slug,
			'single_item_action'    => $action,
		);

		return self::chain_keyed( 'members', self::directory_address( 'members' ), self::text( self::helper( 'bp_members_get_user_url', $frame->member_id() ) ), self::text( self::helper( 'bp_members_get_user_url', $frame->member_id(), $chunks ) ), $chunks );
	}

	/**
	 * The address of a group route (home, activity or members subpage): the group root, or the group root plus the structured route of bp_groups_get_path_chunks(), chained to the groups directory.
	 *
	 * @param Frame $frame The group frame.
	 *
	 * @throws DomainException "coverage" for a group route this class does not cover, "shape" for mapped chunks of another shape, else the code of the failed builder or validation.
	 */
	private static function group_url( Frame $frame ): string {
		$chunks = array();

		if ( Frame::ACTION_HOME !== $frame->action_class() && 'home' !== $frame->action_literal() ) {
			if ( ! in_array( $frame->action_literal(), array( 'activity', 'members' ), true ) || 0 !== $frame->variable_count() ) {
				throw new DomainException( 'coverage' );
			}

			$mapped = self::helper( 'bp_groups_get_path_chunks', array( $frame->action_literal() ) );

			// The mapped chunks hold the group action slug and nothing else (no variables): the slug is the URL value, plain, and it is what the address must carry.
			if ( ! is_array( $mapped ) || ! isset( $mapped['single_item_action'] ) || ! is_string( $mapped['single_item_action'] ) || ! Frame::plain_part( $mapped['single_item_action'] ) || array_diff( array_keys( $mapped ), array( 'single_item_action', 'single_item_action_variables' ) ) !== array() || ( isset( $mapped['single_item_action_variables'] ) && array() !== $mapped['single_item_action_variables'] ) ) {
				throw new DomainException( 'shape' );
			}

			$chunks = array( 'single_item_action' => $mapped['single_item_action'] );
		}

		return self::chain_keyed( 'groups', self::directory_address( 'groups' ), self::text( self::helper( 'bp_get_group_url', $frame->group_id() ) ), array() === $chunks ? null : self::text( self::helper( 'bp_get_group_url', $frame->group_id(), $chunks ) ), $chunks );
	}

	/**
	 * The structured route of a member address: the chunks for bp_members_get_user_url() and the URL values they add, in order. The component slug is left out when BuddyPress's canonical stack leaves it out (the current
	 * component is the default one and there is no action); every slug is the site's actual URL value.
	 *
	 * @param Frame $frame The member frame.
	 *
	 * @return array{chunks: array<string, string>}
	 *
	 * @throws DomainException "coverage" for a member route this class does not cover, else the code of the failed slug, default component or original route read.
	 */
	private static function member_route( Frame $frame ): array {
		$chunks = array();
		$home   = Frame::ACTION_HOME === $frame->action_class();

		$bare = false;

		// The default screen BuddyPress synthesized is not an explicit route: for the member root (or the default component alone) it is the root, for another component alone the component's own address (see origin_route()).
		if ( ! $home && self::needs_origin( $frame ) ) {
			$origin = self::origin_route( $frame );
			$home   = 'root' === $origin;
			$bare   = 'component' === $origin;
		}

		if ( 'members' === $frame->component() ) {
			// The member root itself; nothing else of the members component is covered.
			if ( ! $home ) {
				throw new DomainException( 'coverage' );
			}

			return array( 'chunks' => $chunks );
		}

		if ( ! in_array( $frame->component(), array( 'profile', 'xprofile', 'activity' ), true ) ) {
			throw new DomainException( 'coverage' );
		}

		$profile = 'activity' !== $frame->component();

		if ( ! ( $home && self::is_default_current() ) ) {
			$component                       = self::slug( $profile ? 'member_profile' : 'member_activity', $profile ? 'profile' : 'activity' );
			$chunks['single_item_component'] = $component;
		}

		if ( ! $home && ! $bare ) {
			$known = $profile ? array( 'public', 'member_profile_public' ) : array( 'just-me', 'member_activity_just_me' );

			if ( $frame->action_literal() !== $known[0] || 0 !== $frame->variable_count() ) {
				throw new DomainException( 'coverage' );
			}

			$action                       = self::slug( $known[1], $known[0] );
			$chunks['single_item_action'] = $action;
		}

		return array( 'chunks' => $chunks );
	}

	/**
	 * Whether a member frame is a component's default sub screen whose original route must be told: the action is the default sub screen of the component (activity "just-me", profile "public") without variables, of
	 * the default component or of another one. Only then can the action BuddyPress synthesized be mistaken for an explicit route; every other member route is explicit as it is.
	 *
	 * @param Frame $frame The community frame.
	 */
	private static function needs_origin( Frame $frame ): bool {
		if ( Frame::KIND_MEMBER !== $frame->kind() || Frame::ACTION_HOME === $frame->action_class() || 0 !== $frame->variable_count() ) {
			return false;
		}

		$known = match ( $frame->component() ) {
			'activity' => 'just-me',
			'profile', 'xprofile' => 'public',
			default => '',
		};

		return '' !== $known && $frame->action_literal() === $known;
	}

	/**
	 * The ORIGINAL route of the member request, as BuddyPress's own canonical stack saw it before it synthesized the default screen: "root" (the member root, or the default component alone: setup_canonical_stack()
	 * drops the default component when there is no action), "component" (another component alone: its own address without the action), "route" (the component with its explicit default screen action) or "legacy" (the
	 * legacy parser in plain routing, where the previous explicit route is kept). The rewrites parser is read from the parsed vars of the MAIN query (the global wp_the_query, which must be the very object of the global
	 * wp_query: a replaced or secondary global query is "changed", never read) under the live members keys; the legacy parser (BP Classic 1.4.1 source verified) from buddypress()->unfiltered_uri bound by exact position
	 * (origin_legacy()). The member must be exactly the frame's (the member slug helper's answer; bounded, no control character, no bad, nested or separator escape, compared decoded once); the component and action must be
	 * the frame's own (origin_decide()). Anything else, another member, a non text or array value, a missing key, list or main query is a DomainException ("helper", "changed", "shape", "url"). Root profiles need no
	 * other read: BuddyPress reparses the main query for the member prefixed request (bp_reset_query()), and the address chain of this class refuses a root profile address on its own.
	 *
	 * @param Frame $frame The member frame.
	 *
	 * @throws DomainException "coverage" for an unknown query parser, else the code of the failed helper, evidence read or decision ("helper", "changed", "shape", "url").
	 */
	private static function origin_route( Frame $frame ): string {
		$parser = self::helper( 'bp_core_get_query_parser' );

		if ( Frame::PARSER_LEGACY === $parser ) {
			$facts = self::origin_legacy( $frame );

			// Plain routing under the legacy parser has no path chunks to bind: the explicit route of before is kept.
			return null === $facts ? 'legacy' : self::origin_decide( $frame, $facts['component'], $facts['action'] );
		}

		if ( Frame::PARSER_REWRITES !== $parser ) {
			throw new DomainException( 'coverage' );
		}

		$facts = self::origin_rewrites( $frame );

		return self::origin_decide( $frame, $facts['component'], $facts['action'] );
	}

	/**
	 * The original component and action of a rewrites parser request: the parsed vars of the main query, after the member proof.
	 *
	 * @param Frame $frame The member frame.
	 *
	 * @return array{component: string, action: string}
	 *
	 * @throws DomainException "helper" for a missing key map or a main query that is not a WP_Query, "changed" for a replaced global query, "shape" or "url" for evidence that is malformed or not the frame's member.
	 */
	private static function origin_rewrites( Frame $frame ): array {
		$keys = self::rewrite_keys( 'members', array( 'single_item', 'single_item_component', 'single_item_action' ) );
		$main = $GLOBALS['wp_the_query'] ?? null;

		// WP_Query::get() is part of the class itself, so the instance proof is the whole proof; a replaced global that is not a WP_Query is refused.
		if ( ! $main instanceof \WP_Query ) {
			throw new DomainException( 'helper' );
		}

		// A secondary or replaced global query is another query's vars: refused, never read.
		if ( ( $GLOBALS['wp_query'] ?? null ) !== $main ) {
			throw new DomainException( 'changed' );
		}

		$item = $main->get( $keys['single_item'], null );
		$slug = self::helper( 'bp_members_get_user_slug', $frame->member_id() );

		if ( ! is_string( $item ) || ! is_string( $slug ) || ! self::origin_text( $item ) || ! self::origin_text( $slug ) ) {
			throw new DomainException( 'shape' );
		}

		if ( rawurldecode( $item ) !== rawurldecode( $slug ) ) {
			throw new DomainException( 'url' );
		}

		return array(
			'component' => self::origin_part( $main->get( $keys['single_item_component'], null ) ),
			'action'    => self::origin_part( $main->get( $keys['single_item_action'], null ) ),
		);
	}

	/**
	 * The original component and action of a legacy parser request (BP Classic's bp_core_set_uri_globals(), verified source 1.4.1): buddypress()->unfiltered_uri is the list of the path chunks of the request, raw
	 * (not decoded), without the site path. The list is bound by exact position to the validated members directory address (its path chunks below the home path) and the frame's member: directory chunks, then the
	 * member slug, then at most the component and the action, nothing else. It is never searched for a matching slug. Root profiles chunks (the member first, no directory) do not match the directory chain and are
	 * refused, as the unchanged address chain refuses a root profile address. Null under plain routing (the directory address has a query: the chunks cannot be bound). A missing or non list value, an
	 * over-long list, an unsafe, empty or over-long chunk, a directory or member mismatch, or more chunks than the route has is a DomainException ("helper", "shape", "url").
	 *
	 * @param Frame $frame The member frame.
	 *
	 * @return array{component: string, action: string}|null
	 *
	 * @throws DomainException "helper" for a missing list, "shape" for a malformed or over-long one, "url" for an address or member mismatch.
	 */
	private static function origin_legacy( Frame $frame ): ?array {
		$directory = self::origin( self::directory_address( 'members' ) );
		$home      = self::origin( home_url( '/' ) );

		if ( null === $directory || null === $home ) {
			throw new DomainException( 'url' );
		}

		if ( '' !== $directory['query'] ) {
			return null;
		}

		$bp   = function_exists( 'buddypress' ) ? buddypress() : null;
		$uri  = is_object( $bp ) && isset( $bp->unfiltered_uri ) ? $bp->unfiltered_uri : null;
		$slug = self::helper( 'bp_members_get_user_slug', $frame->member_id() );

		if ( ! is_array( $uri ) || ! array_is_list( $uri ) || count( $uri ) > self::MAX_SEGMENTS ) {
			throw new DomainException( null === $uri ? 'helper' : 'shape' );
		}

		foreach ( $uri as $chunk ) {
			if ( ! is_string( $chunk ) || ! self::origin_text( $chunk ) ) {
				throw new DomainException( 'shape' );
			}
		}

		if ( ! is_string( $slug ) || ! self::origin_text( $slug ) ) {
			throw new DomainException( 'shape' );
		}

		$prefix = array_slice( self::segments( $directory['path'] ), count( self::segments( $home['path'] ) ) );
		$count  = count( $prefix );

		if ( array_slice( $uri, 0, $count ) !== $prefix || ! isset( $uri[ $count ] ) || rawurldecode( $uri[ $count ] ) !== rawurldecode( $slug ) ) {
			throw new DomainException( 'url' );
		}

		$rest = array_slice( $uri, $count + 1 );

		if ( count( $rest ) > 2 ) {
			throw new DomainException( 'shape' );
		}

		return array(
			'component' => self::origin_part( $rest[0] ?? '' ),
			'action'    => self::origin_part( $rest[1] ?? '' ),
		);
	}

	/**
	 * What BuddyPress's own canonical stack made of the original component and action (setup_canonical_stack(): the component is dropped when it is the default one and there is no action): "root" for the member root
	 * and for the default component alone, "component" for another component alone (its own address, no action), "route" for the component with its explicit default screen action. Each of the component and the
	 * action must be the frame's own (the URL value of its slug or the default word); an action without a component, a missing component for a nondefault frame, or another value is a DomainException ("shape", "url").
	 *
	 * @param Frame  $frame     The member frame.
	 * @param string $component The original component, empty when it was not requested.
	 * @param string $action    The original action, empty when it was not requested.
	 *
	 * @throws DomainException "shape" for an action without a component, "url" for a component or action that is not the frame's own, else the code of a failed slug read.
	 */
	private static function origin_decide( Frame $frame, string $component, string $action ): string {
		$profile = 'activity' !== $frame->component();
		$known   = $profile ? array( 'profile', 'member_profile', 'public', 'member_profile_public' ) : array( 'activity', 'member_activity', 'just-me', 'member_activity_just_me' );
		$default = self::is_default_current();

		if ( '' === $component ) {
			if ( '' !== $action ) {
				throw new DomainException( 'shape' );
			}

			// The member root: BuddyPress assumed the default component, so the frame must be it.
			if ( ! $default ) {
				throw new DomainException( 'url' );
			}

			return 'root';
		}

		if ( self::slug( $known[1], $known[0] ) !== $component && $known[0] !== $component ) {
			throw new DomainException( 'url' );
		}

		if ( '' === $action ) {
			return $default ? 'root' : 'component';
		}

		if ( self::slug( $known[3], $known[2] ) !== $action && $known[2] !== $action ) {
			throw new DomainException( 'url' );
		}

		return 'route';
	}

	/**
	 * Whether a text of the original route evidence is one safe path segment: bounded, non empty, valid UTF-8 as it stands, with no literal "/", "\", "?" or "#", no ASCII or C1 control character and no line or
	 * paragraph separator (U+2028, U+2029), and with no bad, nested or separator escape and no dot segment (DirectoryType::escapes_safe(), decoded once). A clean percent encoded UTF-8 text still passes. No other
	 * Unicode analysis is done (look-alike characters and bidirectional marks are not judged).
	 *
	 * @param string $text The member slug or the parsed single item.
	 */
	private static function origin_text( string $text ): bool {
		return '' !== $text
			&& strlen( $text ) <= 255
			&& 1 === preg_match( '//u', $text )
			&& 1 !== preg_match( '/[\x00-\x1f\x7f\/\\\\?#]|[\x{0080}-\x{009F}\x{2028}\x{2029}]/u', $text )
			&& DirectoryType::escapes_safe( $text );
	}

	/**
	 * One component or action var of the original route: an empty text when it is absent or empty, else a bounded plain route part (Frame::plain_part()); a non text, array or odd value is "shape".
	 *
	 * @param mixed $value The parsed query var.
	 *
	 * @throws DomainException "shape" for a non text, array or odd value.
	 */
	private static function origin_part( mixed $value ): string {
		if ( null === $value || '' === $value ) {
			return '';
		}

		if ( ! is_string( $value ) || ! Frame::plain_part( $value ) ) {
			throw new DomainException( 'shape' );
		}

		return $value;
	}

	/**
	 * The actual URL value of a members component or action: bp_rewrites_get_slug() maps a customized slug and answers the default word otherwise. It must be a plain route part.
	 *
	 * @param string $rewrite_id   The rewrite ID BuddyPress keys the slug by (member_activity, member_profile_public and such).
	 * @param string $default_slug The default word.
	 *
	 * @throws DomainException "shape" when the slug is not a plain route part, else the code of a missing helper.
	 */
	private static function slug( string $rewrite_id, string $default_slug ): string {
		$slug = self::helper( 'bp_rewrites_get_slug', 'members', $rewrite_id, $default_slug );

		if ( ! is_string( $slug ) || ! Frame::plain_part( $slug ) ) {
			throw new DomainException( 'shape' );
		}

		return $slug;
	}

	/**
	 * The answer of a BuddyPress function that must exist.
	 *
	 * @param string $name    The function name.
	 * @param mixed  ...$args Its arguments.
	 *
	 * @throws DomainException "helper" when the function does not exist.
	 */
	private static function helper( string $name, mixed ...$args ): mixed {
		if ( '' === $name || ! function_exists( $name ) ) {
			throw new DomainException( 'helper' );
		}

		return $name( ...$args );
	}

	/**
	 * A builder's answer must be a text.
	 *
	 * @param mixed $answer The answer.
	 *
	 * @throws DomainException "url" when the answer is not a text.
	 */
	private static function text( mixed $answer ): string {
		if ( ! is_string( $answer ) ) {
			throw new DomainException( 'url' );
		}

		return $answer;
	}

	/**
	 * Proves, for PRETTY routing only, that an address is exactly a parent address plus a number of extra path segments (and, when given, exactly these ones, in order): neither has a query and the segments of the
	 * parent are a prefix of the child's. Anything with a query on either side (plain routing is proven by chain_keyed() and type_url() with the live rewrite keys, never here), another prefix, another number of
	 * extras or other extra values is a DomainException ("url").
	 *
	 * @param string                  $url      The address.
	 * @param string                  $ancestor The parent address.
	 * @param int                     $extra    How many route parts the address adds.
	 * @param array<int, string>|null $tail     The exact extra values in order, or null when only their number is known (a slug).
	 *
	 * @throws DomainException "url" when the address is not exactly the parent address plus the extra segments.
	 */
	private static function within( string $url, string $ancestor, int $extra, ?array $tail ): void {
		$child = self::origin( $url );
		$above = self::origin( $ancestor );

		if ( null === $child || null === $above || '' !== $child['query'] || '' !== $above['query'] ) {
			throw new DomainException( 'url' );
		}

		$have = self::segments( $child['path'] );
		$base = self::segments( $above['path'] );

		if ( array_slice( $have, 0, count( $base ) ) !== $base || count( $have ) - count( $base ) !== $extra || ( null !== $tail && array_slice( $have, count( $base ) ) !== $tail ) ) {
			throw new DomainException( 'url' );
		}
	}

	/**
	 * The path segments of a path, without the empty ones.
	 *
	 * @param string $path The path.
	 *
	 * @return array<int, string>
	 */
	private static function segments( string $path ): array {
		return array_values( array_filter( explode( '/', $path ), static fn ( string $part ): bool => '' !== $part ) );
	}

	/**
	 * The address when it is an acceptable own-origin address, else a DomainException ("url"): see the class comment (identity is proven by chain_keyed() and within(), not here).
	 *
	 * @param string $raw What a builder answered.
	 *
	 * @throws DomainException "url" when the address is not acceptable.
	 */
	private static function plain( string $raw ): string {
		$url = Url::sanitize( $raw );

		if ( null === $url || str_contains( $url, '#' ) ) {
			throw new DomainException( 'url' );
		}

		$page = self::origin( $url );
		$home = self::origin( home_url( '/' ) );

		if ( null === $page || null === $home || $page['scheme'] !== $home['scheme'] || $page['host'] !== $home['host'] || $page['port'] !== $home['port'] ) {
			throw new DomainException( 'url' );
		}

		$base = rtrim( $home['path'], '/' );

		if ( '' !== $base && $page['path'] !== $base && ! str_starts_with( $page['path'], $base . '/' ) ) {
			throw new DomainException( 'url' );
		}

		$segments = self::segments( $page['path'] );

		if ( count( $segments ) > self::MAX_SEGMENTS || count( self::arguments( $url ) ) > self::MAX_QUERY_KEYS ) {
			throw new DomainException( 'url' );
		}

		// Every segment is a dot free, unambiguous one: no literal or percent encoded dot segment, no encoded separator, backslash or control character, no malformed escape (decoded once, never repaired).
		foreach ( $segments as $segment ) {
			if ( ! DirectoryType::escapes_safe( $segment ) ) {
				throw new DomainException( 'url' );
			}
		}

		return $url;
	}

	/**
	 * The origin, the path and the query text of an absolute http(s) address without credentials, or null.
	 *
	 * @param string $url The address.
	 *
	 * @return array{scheme: string, host: string, port: int, path: string, query: string}|null
	 */
	private static function origin( string $url ): ?array {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) $parts['scheme'] );

		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return null;
		}

		return array(
			'scheme' => $scheme,
			'host'   => strtolower( (string) $parts['host'] ),
			'port'   => isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 ),
			'path'   => isset( $parts['path'] ) && '' !== $parts['path'] ? (string) $parts['path'] : '/',
			'query'  => isset( $parts['query'] ) ? (string) $parts['query'] : '',
		);
	}
}
