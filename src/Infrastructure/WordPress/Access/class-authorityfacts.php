<?php
/**
 * Fresh, proven facts about a person's rights: read from the database in this call, bounded, and told apart from "could not be read".
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Access;

use Throwable;
use WP_User;
use wpdb;

/**
 * What the final authority check of a write needs to know and the caches of a long request may not: whether an option row exists and what it holds, whether a user exists, which
 * capabilities row the user has on the current site and which role definitions the current site has. Every fact is read by ONE bounded statement of its own, by the exact bytes of its
 * name, and the answer is one of three words: PRESENT, ABSENT (the database answered and there is nothing) or UNAVAILABLE (it did not answer provably, or what it answered is not
 * something that can be judged: more than one row, a NULL or an over-long value, a text that is not what it should be).
 *
 * Why an empty list is never "absent". WordPress answers a statement that failed, and one that never ran (the database is not ready, a "query" filter emptied the statement), with an
 * empty list, and a failed reconnect leaves the text of the error empty. Every statement here therefore starts from a one-row table and joins the table that is asked to it with a LEFT JOIN, so
 * that a statement that ran always answers at least one row, either the rows that were asked for or one row without an ID. The answer is accepted only when it is exactly that (an error text,
 * an empty list, more than two rows, a row of another name or owner, a cell of the wrong kind, a text that is not as long as it says are all UNAVAILABLE), and wpdb::flush() runs first so that
 * a statement that never ran can not be answered with the rows of the statement before it. The text is moved only when it is at most the bound (the database sends NULL and the length
 * otherwise), so nothing is decoded that was not bounded first, and a serialized text is unserialized with no class allowed.
 *
 * What prove_user() proves, and what it does not. The rights of a person are decided by WordPress's own functions (user_can(), map_meta_cap(), the "user_has_cap" filter) over the user, the
 * capabilities row of the user, the role definitions and the post, which WordPress holds in caches (the user, the user meta and the roles of the request). This class does not replace or
 * empty any of them and invents no permission: it reads the same facts from the database and compares them with the ones WordPress holds, and says "proven" only when they are the same. A person
 * whose caches are behind, whose role definitions come from a global or from a plugin that adds roles in memory, or whose facts can not be read is UNAVAILABLE, never allowed, never denied for a
 * reason that was not proven. On a network of sites (multisite) the facts of a network administrator are not read here, so the answer is UNAVAILABLE there; that is stated, not hidden. What a
 * plugin does inside the capability filters is arbitrary PHP and is not proven, and nothing here is atomic with the statement that a later write runs.
 *
 * The intended site. Every public probe takes an optional AuthorityContext, and with none (null, the default) everything above is exactly as it always was (the ambient database object, the current site, the
 * refusal on a network of sites). With a context the probe works only for the site the context captured: the database object, the tables and the prefix are the captured ones (never the ambient ones), the
 * statement is prepared from validated identifiers and values, and the context must hold between the preparation, the flush, the query, the decoding and the return. A statement counts only when the database
 * proves that THIS one ran (no error and its last_query is the prepared text, after a flush) and its answer has exactly the shape above; an empty, dropped, replaced, malformed, over-long, duplicate or NULL
 * answer, a context that moved and anything that throws are UNAVAILABLE (reason "context" or "read" of prove_user()), never ABSENT and never a grant. In that mode prove_user() also requires that the user
 * object WordPress holds is the requested person of the captured blog and keys its capabilities by the captured prefix, and that the roles object WordPress holds is the roles of the captured blog and keys
 * them by the captured prefix; it never asks WordPress for another site, switches a site or changes a user or role object. The refusal on a network of sites stays until a separate proof of a network
 * administrator exists. Nothing here is a permission, and the filters of WordPress are neither proven nor atomic with a check that follows.
 */
final class AuthorityFacts {

	/**
	 * The words of an answer: the database answered and the fact is there, the database answered and it is not there, or it is not known.
	 */
	public const PRESENT     = 'present';
	public const ABSENT      = 'absent';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * What prove_user() answers besides ABSENT (no such user) and UNAVAILABLE: the facts WordPress holds for the person are the facts of the database.
	 */
	public const PROVEN = 'proven';

	/**
	 * The most bytes of an option row, of a capabilities row and of the roles of the site that are moved and judged.
	 */
	public const OPTION_BYTES = 65536;
	public const CAPS_BYTES   = 65536;
	public const ROLES_BYTES  = 524288;

	/**
	 * The deepest nesting a decoded fact may have (the roles of a site are three levels): the "max_depth" that unserialize() enforces while it builds the value, and the bound of plain(). A text
	 * that nests deeper is not decodable (decoded() answers null), and every caller takes that for "not proven" (UNAVAILABLE), never for an empty fact.
	 */
	private const DEPTH = 6;

	/**
	 * The statements of the three probes (the placeholders are filled by wpdb::prepare() from values and identifiers only), the same text for the ambient and for the scoped mode.
	 */
	private const OPTION_SQL = 'SELECT o.option_id AS row_id, o.option_name AS row_key, LENGTH(o.option_value) AS value_bytes, IF(LENGTH(o.option_value) <= %d, o.option_value, NULL) AS row_text FROM (SELECT 1 AS probe) AS p LEFT JOIN %i AS o ON o.option_name = %s AND o.option_name = CAST(%s AS BINARY) ORDER BY o.option_id ASC LIMIT 2';
	private const USER_SQL   = 'SELECT u.ID AS row_id FROM (SELECT 1 AS probe) AS p LEFT JOIN %i AS u ON u.ID = %d LIMIT 2';
	private const CAPS_SQL   = 'SELECT m.umeta_id AS row_id, m.meta_key AS row_key, LENGTH(m.meta_value) AS value_bytes, IF(LENGTH(m.meta_value) <= %d, m.meta_value, NULL) AS row_text FROM (SELECT 1 AS probe) AS p LEFT JOIN %i AS m ON m.user_id = %d AND m.meta_key = %s AND m.meta_key = CAST(%s AS BINARY) ORDER BY m.umeta_id ASC LIMIT 2';

	/**
	 * An option row by its exact name.
	 *
	 * @param string                $name      The option name.
	 * @param int                   $max_bytes The most bytes of the value that are moved.
	 * @param AuthorityContext|null $context   The intended site: the row is read from the options table the context captured, and only while it holds. None keeps the ambient database object and site.
	 * @return array{state: string, value: string} PRESENT with the text, ABSENT, or UNAVAILABLE (not proven, a NULL value, a text over the bound).
	 */
	public static function option( string $name, int $max_bytes, ?AuthorityContext $context = null ): array {
		global $wpdb;

		if ( '' === $name || $max_bytes < 1 ) {
			return self::answer( self::UNAVAILABLE );
		}

		if ( null !== $context ) {
			return self::scoped_option( $name, $max_bytes, $context );
		}

		$wpdb->flush();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The final check of a write must read the stored option itself: the option cache of a long request can be behind, and get_option() can not tell a missing row from a failed read. One row by its exact name, a value only up to the bound. The statement is prepared: OPTION_SQL is a constant literal with %d/%i/%s placeholders (the sniff does not resolve self:: constants).
		$found = $wpdb->get_results( $wpdb->prepare( self::OPTION_SQL, $max_bytes, $wpdb->options, $name, $name ), ARRAY_A );

		return self::single( $found, $name, $max_bytes );
	}

	/**
	 * Whether a user exists, by the ID.
	 *
	 * @param int                   $user_id The user ID.
	 * @param AuthorityContext|null $context The intended site: the row is read from the users table the context captured, and only while it holds. None keeps the ambient database object.
	 * @return string PRESENT, ABSENT or UNAVAILABLE.
	 */
	public static function user( int $user_id, ?AuthorityContext $context = null ): string {
		global $wpdb;

		if ( $user_id < 1 ) {
			return self::ABSENT;
		}

		if ( null !== $context ) {
			return self::scoped_user( $user_id, $context );
		}

		$wpdb->flush();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Whether the user row exists, read from the table itself: the user cache of a long request can be behind, and get_userdata() can not tell a missing user from a failed read. The statement is prepared: USER_SQL is a constant literal with %i/%d placeholders (the sniff does not resolve self:: constants).
		$found = $wpdb->get_results( $wpdb->prepare( self::USER_SQL, $wpdb->users, $user_id ), ARRAY_A );

		return self::user_answer( $found, $user_id, $wpdb->last_error );
	}

	/**
	 * The capabilities row of a user on the current site, by the exact key of the site's prefix.
	 *
	 * @param int                   $user_id The user ID.
	 * @param AuthorityContext|null $context The intended site: the key is the captured prefix's and the row is read from the user meta table the context captured, only while it holds. None keeps the ambient site.
	 * @return array{state: string, caps: array<string, bool>} PRESENT with the flags (role names and capabilities), ABSENT (no row: no capability at all), or UNAVAILABLE (not proven, more than one row, a NULL or over-long value, a value that is not an array of flags).
	 */
	public static function capabilities( int $user_id, ?AuthorityContext $context = null ): array {
		global $wpdb;

		if ( $user_id < 1 ) {
			return self::caps_answer( self::UNAVAILABLE );
		}

		if ( null !== $context ) {
			return self::scoped_capabilities( $user_id, $context );
		}

		$key = $wpdb->get_blog_prefix() . 'capabilities';

		$wpdb->flush();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The capabilities row of the user on this site, read from the table itself by the exact key: the user meta cache of a long request can be behind. At most two rows (two is already "more than one"), a value only up to the bound. The statement is prepared: CAPS_SQL is a constant literal with %d/%i/%s placeholders (the sniff does not resolve self:: constants).
		$found = $wpdb->get_results( $wpdb->prepare( self::CAPS_SQL, self::CAPS_BYTES, $wpdb->usermeta, $user_id, $key, $key ), ARRAY_A );

		return self::caps_result( self::single( $found, $key, self::CAPS_BYTES ) );
	}

	/**
	 * The role definitions of the current site: the option "<prefix>user_roles", by its exact name.
	 *
	 * @param AuthorityContext|null $context The intended site: the option is the captured prefix's and is read from the options table the context captured, only while it holds. None keeps the ambient site.
	 * @return array{state: string, roles: array<string, array<string, bool>>} PRESENT with the capabilities of each role, ABSENT (no row: no role), or UNAVAILABLE (not proven, a NULL or over-long value, a value that is not roles).
	 */
	public static function roles( ?AuthorityContext $context = null ): array {
		global $wpdb;

		if ( null !== $context ) {
			return self::scoped_roles( $context );
		}

		return self::roles_result( self::option( $wpdb->get_blog_prefix() . 'user_roles', self::ROLES_BYTES ) );
	}

	/**
	 * Whether the facts that WordPress holds for a person (the user, the capabilities of the user on this site and the definitions of the roles the user holds) are the facts of the database
	 * right now. It is the proof the final check of a write needs before it lets WordPress's own functions decide: they are asked only about a person whose facts are proven. Nothing is
	 * replaced, emptied or invented: the database is read and compared.
	 *
	 * @param int                   $user_id The user ID.
	 * @param AuthorityContext|null $context The intended site: the same context carries the user, capabilities and roles probes and every native observation, which count only while it holds. None keeps the ambient site.
	 * @return array{state: string, reason: string} PROVEN; ABSENT (the database says there is no such user); or UNAVAILABLE with the word of the reason: read, multisite, context (scoped mode only), stale_user, caps, roles, stale_caps, stale_roles or stale_definition.
	 */
	public static function prove_user( int $user_id, ?AuthorityContext $context = null ): array {
		if ( $user_id < 1 ) {
			return self::proof( self::ABSENT, 'no_user' );
		}

		if ( null !== $context ) {
			return self::scoped_proof( $user_id, $context );
		}

		if ( is_multisite() ) {
			return self::proof( self::UNAVAILABLE, 'multisite' );
		}

		$present = self::user( $user_id );

		if ( self::UNAVAILABLE === $present ) {
			return self::proof( self::UNAVAILABLE, 'read' );
		}

		if ( self::ABSENT === $present ) {
			return self::proof( self::ABSENT, 'no_user' );
		}

		$native = get_userdata( $user_id );

		// The user exists in the database and WordPress does not know it: its user cache is behind.
		if ( ! $native instanceof WP_User ) {
			return self::proof( self::UNAVAILABLE, 'stale_user' );
		}

		$caps = self::capabilities( $user_id );

		if ( self::UNAVAILABLE === $caps['state'] ) {
			return self::proof( self::UNAVAILABLE, 'caps' );
		}

		$roles = self::roles();

		if ( self::UNAVAILABLE === $roles['state'] ) {
			return self::proof( self::UNAVAILABLE, 'roles' );
		}

		return self::compare( $native, $caps['caps'], $roles['roles'], null, null );
	}

	/**
	 * The comparison of the last steps of prove_user(), the same algorithm for the ambient and for the scoped mode: the capabilities, the roles and the definitions of the roles of the user as WordPress holds them
	 * against the ones of the database. In the scoped mode the roles object of WordPress must also be the one of the captured blog and prefix, and the context must hold after each native observation and at the end.
	 *
	 * @param WP_User                            $native  The user as WordPress holds it.
	 * @param array<string, bool>                $caps    The flags of the capabilities row of the database.
	 * @param array<string, array<string, bool>> $roles   The roles of the database.
	 * @param AuthorityContext|null              $context The intended site, null for the ambient mode.
	 * @param array<string, mixed>|null          $frame   The captured site of the context, null for the ambient mode.
	 * @return array{state: string, reason: string}
	 */
	private static function compare( WP_User $native, array $caps, array $roles, ?AuthorityContext $context, ?array $frame ): array {
		// In the scoped mode every native observation is followed by a check that the site has not moved, before anything else is read or decided; in the ambient mode this is never true.
		$moved = static fn (): bool => null !== $context && ! $context->holds();

		// The capabilities of the user as WordPress holds them are the ones of the row.
		$native_caps = self::property( $native, 'caps' );

		if ( $moved() ) {
			return self::proof( self::UNAVAILABLE, 'context' );
		}

		if ( self::flags( $native_caps ) !== $caps ) {
			return self::proof( self::UNAVAILABLE, 'stale_caps' );
		}

		// The roles of the user are the keys of its capabilities that are roles of this site, whatever their value (as WP_User::get_role_caps() takes them); WordPress holds the same list.
		$held = array_values( array_filter( array_map( 'strval', array_keys( $caps ) ), static fn ( string $key ): bool => isset( $roles[ $key ] ) ) );
		$have = self::property( $native, 'roles' );

		if ( $moved() ) {
			return self::proof( self::UNAVAILABLE, 'context' );
		}

		if ( ! is_array( $have ) ) {
			return self::proof( self::UNAVAILABLE, 'stale_roles' );
		}

		// A role name that is an object turns into a text by code of its own: the site is checked once more after it.
		$have = array_values( array_map( 'strval', $have ) );

		if ( $moved() ) {
			return self::proof( self::UNAVAILABLE, 'context' );
		}

		sort( $held );
		sort( $have );

		if ( $held !== $have ) {
			return self::proof( self::UNAVAILABLE, 'stale_roles' );
		}

		// The definition of each role the user holds, as WordPress holds it (its role singleton, from the global of the roles or from the option), is the one of the database.
		$wordpress = wp_roles();

		// The roles object of another site is not a fact of the intended one, and neither is one that was observed after the site moved: no getter of it is called then.
		if ( $moved() ) {
			return self::proof( self::UNAVAILABLE, 'context' );
		}

		if ( null !== $context ) {
			$matched = self::native_roles_match( $wordpress, $frame );

			if ( $moved() ) {
				return self::proof( self::UNAVAILABLE, 'context' );
			}

			if ( ! $matched ) {
				return self::proof( self::UNAVAILABLE, 'stale_definition' );
			}
		}

		foreach ( $held as $role ) {
			$object = $wordpress->get_role( $role );

			if ( $moved() ) {
				return self::proof( self::UNAVAILABLE, 'context' );
			}

			$definition = null === $object ? null : self::property( $object, 'capabilities' );

			if ( $moved() ) {
				return self::proof( self::UNAVAILABLE, 'context' );
			}

			if ( null === $object || self::flags( $definition ) !== $roles[ $role ] ) {
				return self::proof( self::UNAVAILABLE, 'stale_definition' );
			}
		}

		if ( $moved() ) {
			return self::proof( self::UNAVAILABLE, 'context' );
		}

		return self::proof( self::PROVEN, '' );
	}

	/**
	 * The proof of prove_user() for the intended site of a context. Everything runs inside one guard: whatever throws (the database object, a native getter, a filter) is the fixed "context", with no text.
	 *
	 * @param int              $user_id The user ID, at least 1.
	 * @param AuthorityContext $context The intended site.
	 * @return array{state: string, reason: string}
	 */
	private static function scoped_proof( int $user_id, AuthorityContext $context ): array {
		try {
			// The refusal on a network of sites stays until a separate proof of a network administrator exists.
			if ( is_multisite() ) {
				return self::proof( self::UNAVAILABLE, 'multisite' );
			}

			$frame = $context->enter();

			if ( null === $frame ) {
				return self::proof( self::UNAVAILABLE, 'context' );
			}

			$present = self::user( $user_id, $context );

			if ( self::UNAVAILABLE === $present ) {
				return self::proof( self::UNAVAILABLE, 'read' );
			}

			if ( self::ABSENT === $present ) {
				return self::proof( self::ABSENT, 'no_user' );
			}

			$native = get_userdata( $user_id );

			// A user object that was read in another site, or that a callback replaced, is not a fact of the intended one.
			if ( ! $context->holds() ) {
				return self::proof( self::UNAVAILABLE, 'context' );
			}

			$matched = $native instanceof WP_User && self::native_user_matches( $native, $user_id, $frame );

			// The getters of the native user are code outside of this class: nothing else is read after the site moved while they ran.
			if ( ! $context->holds() ) {
				return self::proof( self::UNAVAILABLE, 'context' );
			}

			if ( ! $native instanceof WP_User || ! $matched ) {
				return self::proof( self::UNAVAILABLE, 'stale_user' );
			}

			$caps = self::capabilities( $user_id, $context );

			if ( self::UNAVAILABLE === $caps['state'] ) {
				return self::proof( self::UNAVAILABLE, 'caps' );
			}

			$roles = self::roles( $context );

			if ( self::UNAVAILABLE === $roles['state'] ) {
				return self::proof( self::UNAVAILABLE, 'roles' );
			}

			return self::compare( $native, $caps['caps'], $roles['roles'], $context, $frame );
		} catch ( Throwable ) {
			return self::proof( self::UNAVAILABLE, 'context' );
		}
	}

	/**
	 * Whether the user object WordPress holds is the requested person of the captured blog: its canonical ID, the site it was made for and the key of its capabilities row. A missing getter, field or a malformed one is
	 * "no". Nothing is asked of another site and nothing is changed.
	 *
	 * @param mixed                $native  The user object.
	 * @param int                  $user_id The requested user ID.
	 * @param array<string, mixed> $frame   The captured site.
	 */
	private static function native_user_matches( mixed $native, int $user_id, array $frame ): bool {
		if ( ! is_object( $native ) || ! method_exists( $native, 'get_site_id' ) ) {
			return false;
		}

		$prefix = $frame['prefix'] ?? null;

		return is_string( $prefix ) && self::whole( self::property( $native, 'ID' ) ) === $user_id && $native->get_site_id() === ( $frame['blog'] ?? null ) && self::property( $native, 'cap_key' ) === $prefix . 'capabilities';
	}

	/**
	 * Whether the roles object WordPress holds is the roles of the captured blog: its site and the key of its option. A missing getter, field or a malformed one is "no".
	 *
	 * @param mixed                     $wordpress The roles object.
	 * @param array<string, mixed>|null $frame     The captured site.
	 */
	private static function native_roles_match( mixed $wordpress, ?array $frame ): bool {
		if ( null === $frame || ! is_object( $wordpress ) || ! method_exists( $wordpress, 'get_site_id' ) || ! method_exists( $wordpress, 'get_role' ) ) {
			return false;
		}

		$prefix = $frame['prefix'] ?? null;

		return is_string( $prefix ) && $wordpress->get_site_id() === ( $frame['blog'] ?? null ) && self::property( $wordpress, 'role_key' ) === $prefix . 'user_roles';
	}

	/**
	 * A property of a native object, null when it is missing.
	 *
	 * @param object $object The object.
	 * @param string $name   The property.
	 */
	private static function property( object $object, string $name ): mixed {
		return isset( $object->{$name} ) ? $object->{$name} : null;
	}

	/**
	 * The option probe for the captured site.
	 *
	 * @param string           $name      The option name, not empty.
	 * @param int              $max_bytes The bound, at least 1.
	 * @param AuthorityContext $context   The intended site.
	 * @return array{state: string, value: string}
	 */
	private static function scoped_option( string $name, int $max_bytes, AuthorityContext $context ): array {
		try {
			$frame = $context->enter();
			$found = null === $frame ? null : self::scoped_rows( $context, $frame, self::OPTION_SQL, array( $max_bytes, $frame['options'], $name, $name ) );

			if ( null === $frame || null === $found ) {
				return self::answer( self::UNAVAILABLE );
			}

			$read = self::single( $found, $name, $max_bytes, $frame['db'] );

			return $context->holds() ? $read : self::answer( self::UNAVAILABLE );
		} catch ( Throwable ) {
			return self::answer( self::UNAVAILABLE );
		}
	}

	/**
	 * The user probe for the captured site.
	 *
	 * @param int              $user_id The user ID, at least 1.
	 * @param AuthorityContext $context The intended site.
	 */
	private static function scoped_user( int $user_id, AuthorityContext $context ): string {
		try {
			$frame = $context->enter();
			$found = null === $frame ? null : self::scoped_rows( $context, $frame, self::USER_SQL, array( $frame['users'], $user_id ) );

			if ( null === $frame || null === $found ) {
				return self::UNAVAILABLE;
			}

			$state = self::user_answer( $found, $user_id, $frame['db']->last_error );

			return $context->holds() ? $state : self::UNAVAILABLE;
		} catch ( Throwable ) {
			return self::UNAVAILABLE;
		}
	}

	/**
	 * The capabilities probe for the captured site: the key is the captured prefix's.
	 *
	 * @param int              $user_id The user ID, at least 1.
	 * @param AuthorityContext $context The intended site.
	 * @return array{state: string, caps: array<string, bool>}
	 */
	private static function scoped_capabilities( int $user_id, AuthorityContext $context ): array {
		try {
			$frame = $context->enter();
			$key   = null === $frame ? '' : $frame['prefix'] . 'capabilities';
			$found = null === $frame ? null : self::scoped_rows( $context, $frame, self::CAPS_SQL, array( self::CAPS_BYTES, $frame['usermeta'], $user_id, $key, $key ) );

			if ( null === $frame || null === $found ) {
				return self::caps_answer( self::UNAVAILABLE );
			}

			$result = self::caps_result( self::single( $found, $key, self::CAPS_BYTES, $frame['db'] ) );

			return $context->holds() ? $result : self::caps_answer( self::UNAVAILABLE );
		} catch ( Throwable ) {
			return self::caps_answer( self::UNAVAILABLE );
		}
	}

	/**
	 * The roles probe for the captured site: the option is the captured prefix's.
	 *
	 * @param AuthorityContext $context The intended site.
	 * @return array{state: string, roles: array<string, array<string, bool>>}
	 */
	private static function scoped_roles( AuthorityContext $context ): array {
		try {
			$frame = $context->enter();

			if ( null === $frame ) {
				return self::roles_result( self::answer( self::UNAVAILABLE ) );
			}

			$result = self::roles_result( self::option( $frame['prefix'] . 'user_roles', self::ROLES_BYTES, $context ) );

			return $context->holds() ? $result : self::roles_result( self::answer( self::UNAVAILABLE ) );
		} catch ( Throwable ) {
			return self::roles_result( self::answer( self::UNAVAILABLE ) );
		}
	}

	/**
	 * One statement of a scoped probe, proven to have run for the captured site: prepared from values and from the identifiers of the captured frame, the result buffers flushed, the context held between each step,
	 * and the answer counted only when the database proves that THIS statement ran (no error, last_query exactly the prepared text).
	 *
	 * @param AuthorityContext       $context The intended site.
	 * @param array<string, mixed>   $frame   What the context entered with.
	 * @param string                 $format  The statement with %d, %s and %i placeholders only.
	 * @param array<int, int|string> $values  One value or identifier for each placeholder.
	 * @return array<array-key, mixed>|null The rows, null when it cannot be proven that the statement ran for this site.
	 */
	private static function scoped_rows( AuthorityContext $context, array $frame, string $format, array $values ): ?array {
		$database = $frame['db'] ?? null;

		if ( ! $database instanceof wpdb ) {
			return null;
		}

		$query = $database->prepare( $format, ...$values );

		if ( ! is_string( $query ) || ! $context->holds() ) {
			return null;
		}

		// A statement that is dropped before it runs must leave no text and no rows to be mistaken for.
		$database->flush();

		if ( ! $context->holds() ) {
			return null;
		}

		$found = $database->get_results( $query, ARRAY_A );

		if ( ! is_array( $found ) || $query !== $database->last_query || '' !== $database->last_error || ! $context->holds() ) {
			return null;
		}

		return $found;
	}

	/**
	 * The answer of a user statement: the one row, or the proof row without an ID, or "not proven".
	 *
	 * @param mixed  $found   What get_results() gave.
	 * @param int    $user_id The user ID that was asked for.
	 * @param string $error   The last error of the database object.
	 * @return string PRESENT, ABSENT or UNAVAILABLE.
	 */
	private static function user_answer( mixed $found, int $user_id, string $error ): string {
		if ( '' !== $error || ! is_array( $found ) || 1 !== count( $found ) || ! isset( $found[0] ) || ! is_array( $found[0] ) || array( 'row_id' ) !== array_keys( $found[0] ) ) {
			return self::UNAVAILABLE;
		}

		if ( null === $found[0]['row_id'] ) {
			return self::ABSENT;
		}

		return self::whole( $found[0]['row_id'] ) === $user_id ? self::PRESENT : self::UNAVAILABLE;
	}

	/**
	 * The answer of capabilities() from the read of its row.
	 *
	 * @param array{state: string, value: string} $read The answer of single().
	 * @return array{state: string, caps: array<string, bool>}
	 */
	private static function caps_result( array $read ): array {
		if ( self::ABSENT === $read['state'] ) {
			return self::caps_answer( self::ABSENT );
		}

		if ( self::PRESENT !== $read['state'] ) {
			return self::caps_answer( self::UNAVAILABLE );
		}

		$flags = self::flags( self::decoded( $read['value'] ) );

		return null === $flags ? self::caps_answer( self::UNAVAILABLE ) : self::caps_answer( self::PRESENT, $flags );
	}

	/**
	 * The answer of roles() from the read of its option.
	 *
	 * @param array{state: string, value: string} $read The answer of option().
	 * @return array{state: string, roles: array<string, array<string, bool>>}
	 */
	private static function roles_result( array $read ): array {
		if ( self::ABSENT === $read['state'] ) {
			return array(
				'state' => self::ABSENT,
				'roles' => array(),
			);
		}

		$decoded = self::PRESENT === $read['state'] ? self::decoded( $read['value'] ) : null;
		$roles   = array();

		if ( null === $decoded ) {
			return array(
				'state' => self::UNAVAILABLE,
				'roles' => array(),
			);
		}

		foreach ( $decoded as $role => $definition ) {
			$flags = is_array( $definition ) && isset( $definition['capabilities'] ) ? self::flags( $definition['capabilities'] ) : null;

			if ( null === $flags ) {
				return array(
					'state' => self::UNAVAILABLE,
					'roles' => array(),
				);
			}

			$roles[ (string) $role ] = $flags;
		}

		return array(
			'state' => self::PRESENT,
			'roles' => $roles,
		);
	}

	/**
	 * The answer of an option or meta statement that asks for at most one row: the row, or nothing, or "not proven".
	 *
	 * @param mixed     $found     What get_results() gave.
	 * @param string    $key       The exact name that was asked for.
	 * @param int       $max_bytes The bound of the value.
	 * @param wpdb|null $database  The database object whose last error counts; none takes the global one.
	 * @return array{state: string, value: string}
	 */
	private static function single( mixed $found, string $key, int $max_bytes, ?wpdb $database = null ): array {
		global $wpdb;

		$source = $database ?? $wpdb;

		if ( '' !== $source->last_error || ! is_array( $found ) || array() === $found || count( $found ) > 2 ) {
			return self::answer( self::UNAVAILABLE );
		}

		$row = $found[0] ?? null;

		if ( ! is_array( $row ) || array( 'row_id', 'row_key', 'value_bytes', 'row_text' ) !== array_keys( $row ) ) {
			return self::answer( self::UNAVAILABLE );
		}

		// The proof row of a statement that ran and found nothing: the only row, without an ID.
		if ( null === $row['row_id'] ) {
			return 1 === count( $found ) ? self::answer( self::ABSENT ) : self::answer( self::UNAVAILABLE );
		}

		// A second row of the same exact name is not something that can be judged.
		if ( count( $found ) > 1 || null === self::whole( $row['row_id'] ) || $row['row_key'] !== $key ) {
			return self::answer( self::UNAVAILABLE );
		}

		$bytes = self::whole( $row['value_bytes'] );

		// A NULL value (no length), a value over the bound (sent as NULL), or a text that is not as long as it says: nothing to judge.
		if ( null === $bytes || $bytes > $max_bytes || ! is_string( $row['row_text'] ) || strlen( $row['row_text'] ) !== $bytes ) {
			return self::answer( self::UNAVAILABLE );
		}

		return self::answer( self::PRESENT, $row['row_text'] );
	}

	/**
	 * The text of a serialized array, unserialized with no class allowed, or null when it is not one (or holds anything that is not plain data).
	 *
	 * @param string $raw The stored text.
	 * @return array<array-key, mixed>|null
	 */
	private static function decoded( string $raw ): ?array {
		if ( ! is_serialized( $raw ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Swallows the E_WARNING PHP raises for a stored text that does not unserialize (or that nests deeper than the bound), for the length of one call and restored in finally: the warning would put stored text into a log.
		set_error_handler( static fn (): bool => true );

		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- A stored fact of WordPress itself is read as it is, with no class allowed (so nothing can be instantiated) and with a depth bound that PHP itself enforces while it builds the value, and the result is checked for anything that is not plain data.
			$value = unserialize(
				trim( $raw ),
				array(
					'allowed_classes' => false,
					'max_depth'       => self::DEPTH,
				)
			);
		} finally {
			restore_error_handler();
		}

		// A text that nests deeper than DEPTH makes unserialize() refuse it (a warning, swallowed above, and false): it is not decodable, so it is not a fact. It is never read as an empty array of
		// capabilities or as a role without grants, and plain() still checks what was built.
		return is_array( $value ) && self::plain( $value, 0 ) ? $value : null;
	}

	/**
	 * Whether a decoded value is plain data at every depth: scalars, null and arrays of those, not too deep.
	 *
	 * @param mixed $value The value.
	 * @param int   $depth The depth so far.
	 */
	private static function plain( mixed $value, int $depth ): bool {
		if ( is_array( $value ) ) {
			if ( $depth >= self::DEPTH ) {
				return false;
			}

			foreach ( $value as $item ) {
				if ( ! self::plain( $item, $depth + 1 ) ) {
					return false;
				}
			}

			return true;
		}

		return null === $value || is_scalar( $value );
	}

	/**
	 * The flags of a capabilities array as WordPress reads them (a capability is held when its value is not empty), sorted by name; null when it is not an array of flags.
	 *
	 * @param mixed $caps The capabilities.
	 * @return array<string, bool>|null
	 */
	private static function flags( mixed $caps ): ?array {
		if ( ! is_array( $caps ) ) {
			return null;
		}

		$flags = array();

		foreach ( $caps as $name => $value ) {
			if ( null !== $value && ! is_scalar( $value ) ) {
				return null;
			}

			$flags[ (string) $name ] = ! empty( $value );
		}

		ksort( $flags );

		return $flags;
	}

	/**
	 * A whole number from a cell, or null.
	 *
	 * @param mixed $cell The cell.
	 */
	private static function whole( mixed $cell ): ?int {
		if ( is_int( $cell ) ) {
			return $cell >= 0 ? $cell : null;
		}

		return is_string( $cell ) && 1 === preg_match( '/\A[0-9]{1,18}\z/', $cell ) ? (int) $cell : null;
	}

	/**
	 * The answer of option().
	 *
	 * @param string $state PRESENT, ABSENT or UNAVAILABLE.
	 * @param string $value The text of a PRESENT.
	 * @return array{state: string, value: string}
	 */
	private static function answer( string $state, string $value = '' ): array {
		return array(
			'state' => $state,
			'value' => $value,
		);
	}

	/**
	 * The answer of capabilities().
	 *
	 * @param string              $state PRESENT, ABSENT or UNAVAILABLE.
	 * @param array<string, bool> $caps  The flags of a PRESENT.
	 * @return array{state: string, caps: array<string, bool>}
	 */
	private static function caps_answer( string $state, array $caps = array() ): array {
		return array(
			'state' => $state,
			'caps'  => $caps,
		);
	}

	/**
	 * The answer of prove_user().
	 *
	 * @param string $state PROVEN, ABSENT or UNAVAILABLE.
	 * @param string $reason The word of the reason, empty for PROVEN.
	 * @return array{state: string, reason: string}
	 */
	private static function proof( string $state, string $reason ): array {
		return array(
			'state'  => $state,
			'reason' => $reason,
		);
	}
}
