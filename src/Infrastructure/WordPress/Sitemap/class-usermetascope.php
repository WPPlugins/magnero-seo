<?php
/**
 * A scope in which the single reads of a few exact user meta keys are answered from bounded rows, and in which the complete raw user rows that were measured stand in the user cache.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use stdClass;
use Throwable;
use wpdb;

/**
 * The user counterpart of MetaScope and TermMetaScope, and a foundation only: it is not an author source, not an eligibility
 * rule, not XML and not wired into any setting, module or screen. It lets WordPress code that reads users and their meta the normal
 * way (get_userdata(), get_the_author_meta(), get_object_subtype( 'user', $id ), get_user_meta( $id, $key, true )) run over a
 * batch of users that UserRows already measured WITHOUT the meta API loading every key of every user: the rows of the wanted keys
 * are read first by MetaRows::for_users() (the reader of the user meta table, measured on the database server, within a budget), and
 * for the time of one run() call a filter answers from them.
 *
 * Why a user needs more than a term or a post. Building a WP_User (which get_userdata() does, and which get_the_author_meta() and
 * the default of a registered user meta key (get_object_subtype()) do through it) reads the capabilities of the user for the current
 * site with get_user_meta( $id, '{prefix}capabilities', true ), and the meta API of core then loads EVERY key of the user into the
 * user meta cache, a foreign megabyte-sized value of the same user included. So this scope always reads the capability key of the
 * current site as well, whatever the caller listed (a caller that lists it too does not make a second read), and the raw user row
 * that was measured is lent to the user cache for the call so that WP_User does not read the row (or anything else of the user)
 * again.
 *
 * What prepare() takes: the global database of a single site, a list of at most 500 COMPLETE raw user rows (plain stdClass objects
 * with exactly the ten core columns that UserRows returns: every text cell a string, the ID a positive whole number, the status a
 * whole number of at least 0; IDs strictly ascending), a list of 0 to 16 distinct exact meta keys (1 to 255 bytes; an empty list is
 * valid, for the capability key is always read) and a budget of at least 1 byte per key. Everything is checked before any
 * statement, hook or cache is touched; a refusal is an InvalidArgumentException with a fixed text that names nothing of the input.
 * The rows are measured already (UserRows reads them within its own budget); this class neither measures them again nor promises
 * anything about the memory of the whole process.
 *
 * What prepare() does: one MetaRows::for_users() reading per distinct key (the given keys and, when it is not among them, the
 * capability key of the current blog, so at most 17 readings of two statements each; the number is finite, there is no unlimited
 * key list). Each key gets the whole budget by itself, and the scope covers the longest prefix of the rows that every reading
 * covers; a first value that alone does not fit is a failure of MetaRows (MEMORY_BUDGET) and is never skipped or cut. The stored
 * texts are kept as they are. No WP_User is built, no user meta is read in full, no meta cache is filled or short-circuited, no
 * alias cache (login, e-mail, slug) is primed, and no option, role, current user or global query is touched.
 *
 * What run() does, for the covered users only:
 *
 *  1. It checks that the store is still the one that was prepared: the same global database object, a single site, the same
 *     current blog, the same users table and user meta table, and the same capability key of that blog. Otherwise it fails with
 *     the fixed SourceError ORDER_BROKEN before anything is changed.
 *  2. It looks at the user cache of each covered ID. An entry that is a valid raw row of that very ID (a stdClass with the ten core
 *     columns, texts as texts, the ID the one asked for; extra columns are allowed) is a foreign entry and is left as it is: it is
 *     never replaced or deleted and is not this call's. An entry that is anything else (not an object, another ID, missing
 *     columns) fails the call with the fixed SourceError ORDER_BROKEN, so that no different user is ever loaded silently. Nothing is
 *     written in this step.
 *  3. For the IDs that have no entry, ONE statement, scalar and bounded (the IDs only, at most 500 of them, on the exact users
 *     table, no wildcard, no count, no text of any row), proves that every one of them still exists. A user that is gone, a
 *     statement that fails or an answer that is not exactly those IDs fails the call with the fixed SourceError ORDER_BROKEN or
 *     QUERY_FAILED; no user that does not exist is ever put into the cache.
 *  4. It adds the complete measured raw row of each of those IDs to the user cache, as core itself stores it (the group "users",
 *     the ID as the key): nothing else, no WP_User, no cache_users(), no get_userdata(), no login, e-mail or slug alias, no user
 *     meta. The entries added by this call are the ones this call owns. A cache that refuses an addition
 *     (wp_suspend_cache_addition(), a driver that says no, an entry that appeared meanwhile) or does not give the entry back fails
 *     the call with the fixed SourceError QUERY_FAILED, never answered by letting core read the row or anything else unmeasured;
 *     what was added by then is taken away again.
 *  5. It installs ONE closure on "get_user_metadata" at the very last priority, runs the body, and in a finally removes that closure
 *     by its own reference and removes the entries it owns (below), whatever way the body ends (an exception included).
 *
 * The filter answers only a single read (get_user_meta( $id, $key, true )) of one of the scoped keys for one of the covered users
 * that no earlier filter answered. A non-null value that an earlier callback returned (false, a list, an object, anything) is
 * returned as it is and nothing is answered here. The answer is a one element list holding the value, because core unwraps a list
 * that a filter returns for a single read once (it takes its first element); so an array value (the stored capabilities) comes
 * out as the array, exactly as the cache path of core returns it. The value is the first row of the exact key by umeta_id, passed
 * through maybe_unserialize() as core does, and only when such a read is answered. A user without a row of the key (or whose row
 * holds NULL, which the meta API treats as no value) gets what core gives for a missing value: the default of
 * get_metadata_default( 'user', $id, $key, true ), with every filter and registered default of WordPress. Nothing is hardcoded: a
 * missing capability row is NOT an empty array here, it is the default of WordPress, which for an unregistered key is the empty
 * text that WP_User turns into no capabilities. Another key, another user, a user that is not covered, a read of all the values, a
 * read that is not single: every one of them falls through to core unchanged, and what core does for it (it loads the whole user
 * meta of the user into the user meta cache, as it always does) is outside the byte budget and outside this class. That includes
 * the keys that WP_User reads for a field it does not hold itself (description, first_name, nickname and the like: get_the_author_meta(
 * 'description' ) is such a read), so a caller that needs them list them in the keys.
 *
 * What it does not provide: metadata_exists() parity. Core's metadata_exists() calls this same get_user_metadata filter as a
 * single read (single = true) and casts what comes back to a boolean, so for a covered user and a scoped key it says true whether
 * or not a row exists (the answer for a missing or NULL value is the one element list of the default, which is not empty), and
 * nothing here can tell the two questions apart (no backtrace inspection, no fallback to the whole user meta). The same holds for
 * WP_User::__isset() on a scoped key, which reaches metadata_exists(); the value it then returns is still the right one. The scope
 * is for single get_user_meta() reads, their defaults, the capabilities and ordinary WP_User behaviour; the native fixture records
 * the metadata_exists() answers as an observation next to a control.
 *
 * A default may re-enter the scope: a default registered for the "user" subtype makes get_object_subtype() build a WP_User, and
 * that reads the capability key through this very filter, which answers it from the measured rows (so nothing else of the user is
 * loaded; the lent raw row is what lets the subtype lookup find the user without reading it). The one case that cannot be answered
 * is a read of the very value that is being computed (a default of a scoped key that, through its own callbacks, reads the same
 * scoped key of the same user): the earlier non-null answer is preserved as always, and otherwise the filter refuses with the fixed
 * SourceError QUERY_FAILED. It never falls through to core there, for core would load the whole user meta, and never recurses
 * without end. This is a deliberate refusal of the bounded scope, not a value.
 *
 * Ownership of the cache entries. A user cache entry is removed at the end of run() only when it is one of this call's own
 * additions and it still is exactly what was added: a stdClass whose properties are, in the same order, the same values of the same
 * types as the detached snapshot of the measured row that this scope keeps (the cache of core clones objects, so identity says
 * nothing, and a snapshot that no caller can reach is compared, so even a change in place of a stored object is seen). An entry that a callback
 * replaced or changed meanwhile is left alone. A replacement that is identical to what was added cannot be told from it and is
 * removed with it; that costs nothing but one read of the row by core later. Entries that were there before are never touched. A
 * scope that runs inside another, for the same users or for others, treats the entries of the outer one as foreign (it neither
 * replaces nor removes them) and removes only its own closure and its own entries, never a callback of another scope.
 *
 * Limits, none of them a promise of more: only the values of the exact scoped keys are bounded; what any other callback of
 * WordPress or of another plugin reads or allocates while the scope runs is outside the budget. The raw rows are the caller's
 * (UserRows measured them) and are not measured again. A persistent object cache that stores the lent row serializes it, which the
 * budget does not count, and no object cache driver is claimed. The scope is for one site and is not claimed for a multisite
 * network. It is about the product's own loading, not about the peak memory of PHP.
 *
 * The lifetime of the site. A scope that covers a user holds the immutable MetaSiteFrame (the users kind) that its reader
 * captured at its first read, and the identity of the store that prepare() judged (the single site, the blog, the two tables
 * and the capability key). Both are checked around every read of the meta rows in prepare(), and in run() before anything is
 * lent, after the filter is installed and before the body, around each cache read, statement and addition of the lend, around
 * the default and the unserialize of an answer, and after the body returned normally. A different or unknown origin is the fixed
 * SourceError ORDER_BROKEN and never a retry, a switch of the site or a flush. The filter answers a read only while the origin
 * is the prepared one: a read that arrives under another origin gets the incoming value back, without the retained values, the
 * default or the cache, so that a valid scope of that other origin that is nested around it can answer; the value of an answer
 * that was computed while the origin moved is never returned (the fixed ORDER_BROKEN is thrown instead). The cleanup never
 * reads or deletes the cache of another origin: after a change of the origin it leaves the lent entries where they are (they may
 * remain in the cache of the origin they were lent to; that is a limit) and it removes its closure by its own reference whatever
 * happened. A failure of the cleanup never replaces an exception of the body. An exception of the environment is never shown
 * (its message is not carried). This is a proof at the boundaries that this class passes, not a sandbox: a body or a callback
 * that moves the site away and restores it entirely between two checks, an invisible switch, two sites behind one database
 * object and what a call to code outside this class did before the next check cannot be seen, and nothing is rolled back.
 */
final class UserMetaScope {

	/**
	 * The most users one scope may be asked about (the limit of MetaRows and UserRows).
	 */
	private const MAX_USERS = 500;

	/**
	 * The most keys a caller may list; the capability key of the current blog comes on top of them, so at most 17 readings are made.
	 */
	private const MAX_KEYS = 16;

	/**
	 * The longest meta key the table can hold, in bytes (the limit of MetaRows).
	 */
	private const MAX_KEY_BYTES = 255;

	/**
	 * The group of the raw user rows of the object cache of core.
	 */
	private const USER_GROUP = 'users';

	/**
	 * The fixed text of the refusal of a list of users that is not a list of complete raw user rows in strictly ascending positive order.
	 */
	private const INVALID_USERS = 'The users of a user meta scope must be a list of at most 500 complete raw user rows with strictly ascending positive IDs.';

	/**
	 * The fixed text of the refusal of keys that are not a list of at most 16 distinct texts.
	 */
	private const INVALID_KEYS = 'The keys of a user meta scope must be a list of at most 16 distinct texts of 1 to 255 bytes.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of a user meta scope must be a whole number of at least 1.';

	/**
	 * The fixed text of the refusal of a database that is not the global one of a single site.
	 */
	private const INVALID_SITE = 'A user meta scope needs the global database of a single site.';

	/**
	 * Creates the scope; use prepare().
	 *
	 * @param wpdb                                  $database       The database the scope was prepared with.
	 * @param string                                $users_table    The users table as the database named it when the scope was prepared.
	 * @param string                                $usermeta_table The user meta table as the database named it then.
	 * @param int                                   $blog_id        The current blog then.
	 * @param string                                $cap_key        The capability key of that blog.
	 * @param string[]                              $keys           The scoped keys: the given ones and the capability key.
	 * @param array<string, array<int, string>>     $values         The stored text of the first row of each key, by key and user ID, for the covered users.
	 * @param array<int, array<string, int|string>> $rows           The detached snapshot of the complete raw row of each covered user, by ID, with the ten core columns in the order of the table.
	 * @param MetaSiteFrame|null                    $frame          The origin the rows were read under; null only for a scope that covers no user, a scope with rows and no frame is refused by run().
	 */
	private function __construct(
		private readonly wpdb $database,
		private readonly string $users_table,
		private readonly string $usermeta_table,
		private readonly int $blog_id,
		private readonly string $cap_key,
		private readonly array $keys,
		private readonly array $values,
		private readonly array $rows,
		private readonly ?MetaSiteFrame $frame = null,
	) {
	}

	/**
	 * Reads the rows of the keys for the longest prefix of the users that fits the budget and makes the scope of them.
	 *
	 * Each key gets its own reading with the whole budget (see MetaRows::read(): two statements, none for no users), and the
	 * scope covers the longest prefix that every key covers. A first user whose value does not fit is a failure of MetaRows
	 * (MEMORY_BUDGET), so the scope covers at least one user when it was given any. Everything is checked before any statement,
	 * hook or cache is touched, in the order users, keys, budget, database and site.
	 *
	 * @param wpdb       $database The global database of a single site; the same object that WordPress holds.
	 * @param stdClass[] $users    The users: a list of at most 500 complete raw user rows (as UserRows returns them) with strictly ascending positive IDs.
	 * @param string[]   $keys     The exact meta keys: a list of 0 to 16 distinct texts of 1 to 255 bytes; the capability key of the current blog is always read as well.
	 * @param int        $budget   The most bytes the values of each key may take for the prefix (their length and 256 per row), at least 1.
	 * @return self The scope.
	 * @throws InvalidArgumentException|SourceError InvalidArgumentException When the users, the keys, the budget or the database are not valid; nothing was asked of the database then. SourceError: MEMORY_BUDGET, QUERY_FAILED or ORDER_BROKEN as MetaRows::read() raises them; ORDER_BROKEN as well when the origin of the readings is unknown, is not the users origin of this database or is not the prepared site any more after a reading.
	 */
	public static function prepare( wpdb $database, array $users, array $keys, int $budget ): self {
		$refusal = self::refusal( $users, $keys, $budget );

		if ( null !== $refusal ) {
			$error = new InvalidArgumentException( $refusal );

			throw $error;
		}

		$site = self::site( $database );

		if ( null === $site ) {
			$error = new InvalidArgumentException( self::INVALID_SITE );

			throw $error;
		}

		$rows = array();

		foreach ( $users as $user ) {
			$snapshot = self::snapshot_of( $user );

			if ( null !== $snapshot ) {
				$rows[ (int) $snapshot['ID'] ] = $snapshot;
			}
		}

		$scoped = in_array( $site['cap_key'], $keys, true ) ? $keys : array_merge( $keys, array( $site['cap_key'] ) );
		$ids    = array_keys( $rows );
		$values = array();
		$frame  = null;

		if ( array() !== $ids ) {
			$reader = MetaRows::for_users( $database );
			$frame  = $reader->frame();

			if ( ! $frame->uses( $database, MetaSiteFrame::USERS ) ) {
				throw SourceError::order_broken();
			}

			// The site that was judged above is the site of the frame, and it is checked again around each reading.
			self::stable( $frame, $database, $site );

			foreach ( $scoped as $key ) {
				// Each reading asks only about the users that every earlier key covers: the prefix of a list that fits is the prefix of the shorter one.
				$read = $reader->read( $key, $ids, $budget );

				self::stable( $frame, $database, $site );

				$values[ $key ] = $read['values'];
				$ids            = array_slice( $ids, 0, $read['covered'] );
			}
		}

		$covered = array_flip( $ids );

		foreach ( $values as $key => $stored ) {
			$values[ $key ] = array_intersect_key( $stored, $covered );
		}

		return new self( $database, $site['users_table'], $site['usermeta_table'], $site['blog_id'], $site['cap_key'], $scoped, $values, array_intersect_key( $rows, $covered ), $frame );
	}

	/**
	 * How many of the users that were given to prepare() are covered, counted from the first: the scope answers for those and
	 * for no other. Equal to the number of users when everything fits.
	 */
	public function covered(): int {
		return count( $this->rows );
	}

	/**
	 * Runs the body with the raw rows lent to the user cache and the filter installed, and takes both away again whatever way the
	 * body ends. With no covered user nothing is checked, lent or installed and the body just runs.
	 *
	 * @param callable $body The code that reads the users and their meta; what it returns is not used (it keeps its results itself).
	 * @throws SourceError|Throwable SourceError: ORDER_BROKEN before the body runs when the store or its origin is not the prepared one, a cached entry is not the raw row of its user or a user is gone, and after the body returned normally and again after the cleanup of a normal run when the origin is not the prepared one any more; QUERY_FAILED when the proof cannot be read or the cache refuses to hold a row. The own closure is removed by its own reference and the entries that this call added in the prepared origin that still are exactly what was added are removed, but nothing is promised beyond that: after the origin moved the entries that were lent stay in the cache they were lent to (they may remain there), a hook registry or a cache driver that throws cannot be undone, and what a call that already took effect outside this class did is not rolled back. Throwable: an exception of the body is thrown as it is, never replaced by one of these.
	 */
	public function run( callable $body ): void {
		if ( array() === $this->rows ) {
			$body();

			return;
		}

		// Judged before anything is lent or installed: a call that is refused here has nothing to clean up and makes no call of cleanup.
		$this->check_store();

		$owned  = array();
		$busy   = array();
		$answer = $this->answering( $busy );

		try {
			$this->lend( $owned );

			add_filter( 'get_user_metadata', $answer, PHP_INT_MAX, 4 );

			$this->check_store();

			$body();

			$this->check_store();
		} catch ( Throwable $thrown ) {
			$this->finish( $answer, $owned, true );

			throw $thrown;
		}

		$this->finish( $answer, $owned, false );

		// The cleanup is an outside boundary too: a run does not return normally in an origin that is not the prepared one. A failure of the cleanup itself was thrown above and is not replaced by this.
		$this->check_store();
	}

	/**
	 * Ends a run: removes the closure by its own reference, whatever the origin is now, and takes away the entries this call
	 * still owns in the origin that was prepared. The two steps are attempted independently: a failure of the first never keeps
	 * the second from being tried. When an exception is on its way out ($failing), neither failure is shown, so that the exception
	 * the caller must see is the one it already has; otherwise the first failure of the two is thrown after both were tried (a
	 * hook registry or a cache driver that throws is not something this class can undo).
	 *
	 * @param Closure          $answer  The closure that was installed.
	 * @param array<int, true> $owned   The IDs this call added.
	 * @param bool             $failing Whether an exception is on its way out.
	 * @throws Throwable The first failure of the removal of the closure and of the release of the entries, only when no exception is on its way out ($failing is false); the failure is thrown as it was raised.
	 */
	private function finish( Closure $answer, array $owned, bool $failing ): void {
		$problem = null;

		try {
			remove_filter( 'get_user_metadata', $answer, PHP_INT_MAX );
		} catch ( Throwable $hook_failure ) {
			$problem = $hook_failure;
		}

		try {
			$this->release( $owned );
		} catch ( Throwable $cache_failure ) {
			$problem ??= $cache_failure;
		}

		if ( ! $failing && null !== $problem ) {
			throw $problem;
		}
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine. A pure function of its arguments.
	 *
	 * @param mixed[] $users  The users.
	 * @param mixed[] $keys   The keys.
	 * @param int     $budget The budget.
	 */
	private static function refusal( array $users, array $keys, int $budget ): ?string {
		if ( count( $users ) > self::MAX_USERS || ! array_is_list( $users ) ) {
			return self::INVALID_USERS;
		}

		$previous = 0;

		foreach ( $users as $user ) {
			$snapshot = self::snapshot_of( $user );

			if ( null === $snapshot || (int) $snapshot['ID'] <= $previous ) {
				return self::INVALID_USERS;
			}

			$previous = (int) $snapshot['ID'];
		}

		if ( count( $keys ) > self::MAX_KEYS || ! array_is_list( $keys ) ) {
			return self::INVALID_KEYS;
		}

		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || '' === $key || strlen( $key ) > self::MAX_KEY_BYTES ) {
				return self::INVALID_KEYS;
			}
		}

		if ( count( array_unique( $keys ) ) !== count( $keys ) ) {
			return self::INVALID_KEYS;
		}

		return $budget < 1 ? self::INVALID_BUDGET : null;
	}

	/**
	 * The detached snapshot of a raw user row, null when it is not a complete one: a plain stdClass with exactly the ten core
	 * columns, each text cell a text, the ID a positive whole number and the status a whole number of at least 0. The cells are
	 * copied in the order of the table, so nothing a caller does to its object afterwards reaches the snapshot.
	 *
	 * @param mixed $user The row.
	 * @return array<string, int|string>|null
	 */
	private static function snapshot_of( mixed $user ): ?array {
		if ( ! $user instanceof stdClass || stdClass::class !== $user::class ) {
			return null;
		}

		$cells = get_object_vars( $user );

		if ( count( $cells ) !== count( UserRows::CORE_COLUMNS ) || ! self::raw_cells( $cells ) ) {
			return null;
		}

		$snapshot = array();

		foreach ( UserRows::CORE_COLUMNS as $column ) {
			$snapshot[ $column ] = $cells[ $column ];
		}

		return $snapshot;
	}

	/**
	 * Whether the cells have the kinds of a raw user row: the ten core columns are there (more are not judged here), the eight
	 * text columns hold texts, the ID is a positive whole number and the status a whole number of at least 0 (an integer or the
	 * canonical digits of one).
	 *
	 * @param array<array-key, mixed> $cells The properties of the row.
	 * @phpstan-assert-if-true array<string, int|string> $cells
	 */
	private static function raw_cells( array $cells ): bool {
		foreach ( UserRows::CORE_COLUMNS as $column ) {
			if ( ! array_key_exists( $column, $cells ) ) {
				return false;
			}
		}

		foreach ( UserRows::TEXT_COLUMNS as $column ) {
			if ( ! is_string( $cells[ $column ] ) ) {
				return false;
			}
		}

		$id = TermRows::whole( $cells['ID'] );

		return null !== $id && $id > 0 && null !== TermRows::whole( $cells['user_status'] );
	}

	/**
	 * What identifies the store a scope is made for: the global database of a single site with the names it gives to the two
	 * tables and the capability key of the current blog. Null when the database is not the global object of WordPress, the site
	 * is a multisite network, the blog has no positive ID, a table has no name, the capability key is not a valid meta key or the
	 * environment cannot be read (an exception of any of the reads is not carried: it is the same null). The raw values are
	 * required to be of the expected kinds before they are cast or joined (a table name that is not a text is not read as one),
	 * and the identity of the global database is judged again after the last read, because the prefix of the blog is asked of
	 * code that is not this class's.
	 *
	 * @phpstan-impure
	 *
	 * @param wpdb $database The database.
	 * @return array{users_table: string, usermeta_table: string, blog_id: int, cap_key: string}|null
	 */
	private static function site( wpdb $database ): ?array {
		global $wpdb;

		try {
			if ( $wpdb !== $database || is_multisite() ) {
				return null;
			}

			$blog_id        = get_current_blog_id();
			$users_table    = $database->users;
			$usermeta_table = $database->usermeta;

			if ( ! is_int( $blog_id ) || $blog_id < 1 || ! is_string( $users_table ) || '' === $users_table || ! is_string( $usermeta_table ) || '' === $usermeta_table ) {
				return null;
			}

			$prefix = $database->get_blog_prefix( $blog_id );

			if ( ! is_string( $prefix ) || $wpdb !== $database ) {
				return null;
			}
		} catch ( Throwable $unreadable ) {
			unset( $unreadable );

			return null;
		}

		$cap_key = $prefix . 'capabilities';

		if ( strlen( $cap_key ) > self::MAX_KEY_BYTES ) {
			return null;
		}

		return array(
			'users_table'    => $users_table,
			'usermeta_table' => $usermeta_table,
			'blog_id'        => $blog_id,
			'cap_key'        => $cap_key,
		);
	}

	/**
	 * Checks that the origin of a frame and the store that prepare() judged are both still the current ones. The frame is judged
	 * before the store is read and again after it was read: reading the store calls code that is not this class's (the prefix of
	 * the blog), and a frame that moved during that call must not be accepted because the facts read afterwards were equal.
	 *
	 * @param MetaSiteFrame             $frame    The origin of the readings.
	 * @param wpdb                      $database The database.
	 * @param array<string, int|string> $site     What site() said when prepare() judged it.
	 * @throws SourceError ORDER_BROKEN when either has changed or cannot be read.
	 */
	private static function stable( MetaSiteFrame $frame, wpdb $database, array $site ): void {
		$frame->check();

		$now = self::site( $database );

		$frame->check();

		if ( $now !== $site ) {
			throw SourceError::order_broken();
		}
	}

	/**
	 * Whether the origin and the store are still the ones the scope was prepared for, judged in the same order as stable(): the
	 * frame, then the store, then the frame again. A scope with rows and no frame is never in its store. The answer depends on
	 * the environment, so it is not a pure function of the scope.
	 *
	 * @phpstan-impure
	 */
	private function in_store(): bool {
		if ( null === $this->frame || ! $this->frame->holds() ) {
			return false;
		}

		$site = self::site( $this->database );

		if ( null === $site || ! $this->frame->holds() ) {
			return false;
		}

		return $site['users_table'] === $this->users_table && $site['usermeta_table'] === $this->usermeta_table && $site['blog_id'] === $this->blog_id && $site['cap_key'] === $this->cap_key;
	}

	/**
	 * Checks that the store is still the one the scope was prepared for.
	 *
	 * @throws SourceError ORDER_BROKEN when it is not, and when the scope has no frame.
	 */
	private function check_store(): void {
		if ( ! $this->in_store() ) {
			throw SourceError::order_broken();
		}
	}

	/**
	 * Lends the measured raw rows to the user cache: judges the entries that are there (nothing is written yet), proves that the
	 * users that have none still exist, and adds their rows, remembering each addition as this call's own.
	 *
	 * @param array<int, true> $owned Filled with the IDs this call added, as each one is added (so that a failure half way still lets the caller take them away).
	 * @throws SourceError ORDER_BROKEN when an entry is not the raw row of its user or a user is gone; QUERY_FAILED when the proof cannot be read or the cache refuses a row.
	 */
	private function lend( array &$owned ): void {
		$missing = array();

		foreach ( array_keys( $this->rows ) as $id ) {
			$this->check_store();

			$entry = wp_cache_get( $id, self::USER_GROUP );

			$this->check_store();

			if ( false === $entry ) {
				$missing[] = $id;

				continue;
			}

			if ( ! $this->is_raw_row_of( $entry, $id ) ) {
				throw SourceError::order_broken();
			}
		}

		if ( array() === $missing ) {
			return;
		}

		$this->prove( $missing );

		foreach ( $missing as $id ) {
			$this->check_store();

			if ( ! wp_cache_add( $id, (object) $this->rows[ $id ], self::USER_GROUP ) ) {
				// A refusal owns nothing, but the cache is another origin's when the origin moved during the call.
				$this->check_store();

				throw SourceError::query_failed();
			}

			// The addition is remembered before anything else is judged, so that a failure right here still lets the cleanup see it.
			$owned[ $id ] = true;

			$this->check_store();

			$held = $this->holds( $id );

			// The origin is judged before the answer of the cache is read as a failure of the cache: a readback made in another origin is a context failure.
			$this->check_store();

			if ( ! $held ) {
				throw SourceError::query_failed();
			}
		}
	}

	/**
	 * Takes away the entries this call added that still are exactly what was added, in the origin that was prepared and only
	 * there: once the origin is another one (or cannot be told) the cache is not this scope's to read or to change, nothing is
	 * deleted and the entries it lent stay where they are. An entry that a callback replaced or changed is left alone; the origin
	 * is checked before the cache is read and again after the entry was read, before it is deleted. It never throws a frame error:
	 * a cache that throws is the caller's to see (or, over an exception of the body, is dropped by finish()).
	 *
	 * @param array<int, true> $owned The IDs this call added.
	 */
	private function release( array $owned ): void {
		foreach ( array_keys( $owned ) as $id ) {
			if ( ! $this->in_store() ) {
				return;
			}

			if ( $this->holds( $id ) && $this->in_store() ) {
				wp_cache_delete( $id, self::USER_GROUP );
			}
		}
	}

	/**
	 * Proves with one scalar statement (the IDs of the users table, nothing else) that every one of the users still exists.
	 *
	 * @param int[] $ids The IDs, ascending, at least one and at most 500.
	 * @throws SourceError QUERY_FAILED when the statement cannot be made or fails or its answer is not made of whole numbers; ORDER_BROKEN when the IDs that exist are not exactly these or the origin is not the prepared one before the statement, after it was prepared and after it was answered.
	 */
	private function prove( array $ids ): void {
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		$this->check_store();

		$query = $this->database->prepare( 'SELECT ID FROM %i WHERE ID IN (' . $marks . ') ORDER BY ID ASC', ...array_merge( array( $this->users_table ), $ids ) );

		$this->check_store();

		if ( ! is_string( $query ) ) {
			throw SourceError::query_failed();
		}

		$found = $this->database->get_col( $query );

		$this->check_store();

		if ( '' !== $this->database->last_error || ! is_array( $found ) || ! array_is_list( $found ) ) {
			throw SourceError::query_failed();
		}

		if ( count( $found ) !== count( $ids ) ) {
			throw SourceError::order_broken();
		}

		foreach ( $found as $position => $cell ) {
			$id = TermRows::whole( $cell );

			if ( null === $id ) {
				throw SourceError::query_failed();
			}

			if ( $id !== $ids[ $position ] ) {
				throw SourceError::order_broken();
			}
		}
	}

	/**
	 * Whether a cache entry is a valid raw row of the user: a stdClass with the ten core columns (more are allowed), the texts as
	 * texts and the ID the one asked for.
	 *
	 * @param mixed $entry The entry.
	 * @param int   $id    The user.
	 */
	private function is_raw_row_of( mixed $entry, int $id ): bool {
		if ( ! $entry instanceof stdClass ) {
			return false;
		}

		$cells = get_object_vars( $entry );

		return self::raw_cells( $cells ) && TermRows::whole( $cells['ID'] ) === $id;
	}

	/**
	 * Whether the user cache holds exactly the row this scope added for the user: a stdClass whose properties are, in the same
	 * order, the same values of the same types as the snapshot. The cache is state that this class changes between two reads, so
	 * the answer is not a pure function of the argument.
	 *
	 * @phpstan-impure
	 *
	 * @param int $id User ID.
	 */
	private function holds( int $id ): bool {
		$entry = wp_cache_get( $id, self::USER_GROUP );

		return $entry instanceof stdClass && get_object_vars( $entry ) === $this->rows[ $id ];
	}

	/**
	 * The callback of "get_user_metadata": the answer for a single read of a scoped key of a covered user that no earlier filter
	 * answered.
	 *
	 * @param array<string, true> &$busy The reads whose default is being computed right now, by user ID and key.
	 */
	private function answering( array &$busy ): Closure {
		return function ( mixed $check, mixed $object_id = 0, mixed $meta_key = '', mixed $single = false ) use ( &$busy ): mixed {
			if ( null !== $check || ! $single || ! is_int( $object_id ) || ! is_string( $meta_key ) || ! isset( $this->rows[ $object_id ] ) || ! in_array( $meta_key, $this->keys, true ) ) {
				return $check;
			}

			if ( ! $this->in_store() ) {
				// Another origin (or none that can be told): the retained values, the default and the cache are not its to have, so a valid scope of that origin that is nested around this read can still answer it.
				return $check;
			}

			$guard = $object_id . ':' . $meta_key;

			if ( isset( $busy[ $guard ] ) ) {
				// The very value that is being computed: core would load the whole user meta here, and answering again would never end.
				throw SourceError::query_failed();
			}

			$stored = $this->values[ $meta_key ][ $object_id ] ?? null;

			if ( is_string( $stored ) ) {
				$value = maybe_unserialize( $stored );

				// A value that was unserialized while the origin moved is never returned.
				$this->check_store();

				return array( $value );
			}

			$busy[ $guard ] = true;

			try {
				$value = get_metadata_default( 'user', $object_id, $meta_key, true );
			} finally {
				unset( $busy[ $guard ] );
			}

			$this->check_store();

			return array( $value );
		};
	}
}
