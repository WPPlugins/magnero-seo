<?php
/**
 * The users for the sitemap: the normal WordPress user query, bound to the measured, bounded reader of the raw rows.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use stdClass;
use WP_User_Query;
use wpdb;

/**
 * Runs the users of the site through the normal WP_User_Query pipeline of WordPress (pre_get_users, the query variables, the
 * clauses, pre_user_query and users_pre_query) and hands the loading of the rows to UserRows, which measures the size of every
 * row on the database server before a login, an address or a name reaches PHP. What comes back are the IDs that were scanned and
 * the complete stored rows, as plain stdClass objects with the ten core columns: never a WP_User.
 *
 * This is only the bounding of the query. Who may be an author (published posts, a public name), the metadata of a user, the
 * caches, the author URL, the source, the XML and every wiring to WordPress output are not decided here and not touched.
 *
 * Why not get_users(): with fields "all" or "all_with_meta" the query of WordPress loads every user into the cache (cache_users())
 * and builds a WP_User for each, which starts its capabilities and, through the meta API, reads and caches the whole user meta of
 * the user. The short-circuit of the query (users_pre_query) does not stop that: WordPress runs the same tail on whatever the
 * filter returned, and an array of fields also gets an "id" alias on every row. So the query here uses the plain scalar field
 * "id" for its whole life: the filter returns the scanned IDs, which is exactly what a normal "id" query returns, the tail of
 * WordPress then does nothing with them, and the complete rows are kept next to the query by this class (they are not what
 * WP_User_Query holds). Nothing here calls WP_User, get_userdata(), cache_users() or any function that primes the user cache or
 * the user meta cache.
 *
 * One call builds one WP_User_Query object with no query (so that nothing runs yet), attaches three temporary callbacks that are
 * bound to that very object, and then calls prepare_query() with the variables and query() on it, as get_users() does through
 * the constructor, and checks that the final results of the object are the scanned IDs. The wrapper function is not called,
 * because only then does the call know which object is its own. A query that is not that object (an unrelated one, or one that
 * a trusted callback runs in the middle of this one) goes through the callbacks untouched. Each callback is attached at the very
 * last priority, so the filters of other code have run before. The callbacks:
 *
 *  - pre_get_users checks the query variables as they are after every earlier callback and before WordPress reads any of them
 *    (the capability variables, for one, make WordPress change the roles object of the site, and "who" runs a deprecation). A
 *    variable that is not the one that was made fails the call there (SourceError::QUERY_FAILED): this is the one refusal raised
 *    inside the filter, because the branches that follow must not run.
 *  - pre_user_query checks the variables again and takes the final clauses: the fields are exactly "<users>.ID" or exactly that
 *    with DISTINCT in front, the FROM starts with the users table of the database handle (the joins that trusted code added after
 *    it are kept), the WHERE starts with the word and has a body, the ORDER BY is exactly "ORDER BY ID ASC" and the limit
 *    exactly "LIMIT 0, <limit>". Anything else is a refusal.
 *  - users_pre_query (the last one of its hook) requires that no earlier callback already decided the result (it is null), that
 *    the stages above all happened for this object and that the variables and the clauses are the ones that were checked, builds
 *    the complete SELECT and hands it to UserRows, keeps the rows, the scanned IDs and whether the SELECT is exhausted, and returns
 *    the scanned IDs. WordPress then sends no SELECT of its own, asks no cache, and loads nothing.
 *
 * From the first refusal after pre_get_users on, the call does not throw inside WordPress: the SourceError is kept, the filter
 * answers with an empty list (so no SELECT of any kind is sent, and no row is loaded), and the error is raised when the query
 * of WordPress has returned. WordPress does not undo the stack of the filters that it is running when a callback throws (the
 * current filter, the nesting of the hook), and this way it is not left that way by a refusal that comes from this class.
 *
 * The query is fixed: fields "id", the limit that was asked for as "number", ordered by "ID" ascending, no offset, the first
 * page, no total (count_total off, so no SQL_CALC_FOUND_ROWS and no second statement), no result cache (cache_results off), the
 * current blog, and none of the variables that make WordPress read or join more than the call allows: "who", has_published_posts
 * (a SQL subquery of the posts table in core, outside this foundation), role, role__in, role__not_in, capability,
 * capability__in, capability__not_in (which change the roles object of the site), a meta query or meta key, value, compare, type.
 * Variables that only narrow the WHERE (include, exclude, search and its columns, nicename, login and their lists, a date query)
 * are allowed: a trusted earlier filter may set them, and so may it add a WHERE or a JOIN or a DISTINCT. Nothing is clamped,
 * skipped or repaired: a changed order, limit, offset, page, count, cache, field list, shape of the clauses, or a short-circuit
 * that ran before, fails the call before any row is loaded.
 *
 * The complete SELECT that UserRows gets names the ten core columns, each qualified with the users table, one by one (no
 * wildcard and no column that a join or a plugin added), keeps the DISTINCT and the FROM with its joins, puts the WHERE of
 * WordPress in parentheses (on lines of its own, so that a trailing comment of a filter cannot swallow the closing one and an OR
 * cannot reach beyond it), adds the condition that the ID is greater than the cursor after the parentheses as a prepared number,
 * and ends with ORDER BY on the ID ascending and the limit. This is built after the zero offset and the limit of the query of
 * WordPress were checked: it is the same page by key instead of by offset, never the repair of a changed one. Only numbers go
 * through prepare(); the clauses of trusted code are never a format. UserRows still checks the rows (after the cursor, ascending,
 * none repeated, the ten columns), so a clause that lets a repeated or out-of-order row through fails there (ORDER_BROKEN).
 *
 * Concrete limits, none of them a promise of more:
 *
 *  - A single site only: on a multisite network the call is refused (QUERY_FAILED) before any hook or statement; the users of
 *    a network, the roles of its sites and their capabilities are a later decision. Nothing is claimed for another version than
 *    WordPress 7.1.3 with PHP 8.3, which the clauses and the order of the filters were read from.
 *  - Between pre_get_users and pre_user_query WordPress runs the filter of the search columns (user_search_columns) and builds
 *    its meta query; a callback there that changes a variable is seen only where this class looks again (pre_user_query and
 *    users_pre_query). It is not a defence against a hostile hook: a callback of the three hooks above that is added at the very
 *    last priority after this class attached its own, during the query, is not isolated.
 *  - What the core reads for any query (a few options) and what the trusted callbacks allocate is outside the budget of
 *    UserRows, and the budget is not a promise about the peak memory of PHP or of the whole request.
 *  - Whether a user has public posts or a safe public name is not decided here: the rows are those of the normal query, and the
 *    eligibility of every one of them is the business of the code that reads them.
 *  - A call is not free of statements: WordPress reads a few options for any query, and UserRows runs two statements.
 *
 * Nothing is kept between two calls and no global query, post, user, cache, option or hook other than the three callbacks is
 * touched; the callbacks are removed, each by its own reference, when the query ends, whatever way it ends.
 */
final class UserQuery {

	/**
	 * The most rows one call may scan.
	 */
	private const MAX_LIMIT = 500;

	/**
	 * The priority of every callback: the last one, so the filters of other code have run before.
	 */
	private const LATE = PHP_INT_MAX;

	/**
	 * The query variable that carries the object that marks the query of one call.
	 */
	public const SCOPE = 'magneroseo_sitemap_scope';

	/**
	 * The variables that are an empty text in the query: the roles, the capabilities, the meta key, value and comparison, and
	 * "who".
	 */
	private const EMPTY_TEXTS = array(
		'role',
		'capability',
		'meta_key',
		'meta_value',
		'meta_compare',
		'who',
	);

	/**
	 * The variables that are an empty list in the query.
	 */
	private const EMPTY_LISTS = array(
		'role__in',
		'role__not_in',
		'capability__in',
		'capability__not_in',
	);

	/**
	 * The variables that WordPress does not set by itself and that must be empty, or missing, if they are there: a meta query and
	 * the types of the meta key and value.
	 */
	private const BLANK_VARIABLES = array(
		'meta_query',
		'meta_type',
		'meta_compare_key',
		'meta_type_key',
	);

	/**
	 * The fixed text of the refusal of a negative cursor.
	 */
	private const INVALID_CURSOR = 'The cursor of the sitemap users must be a whole number of at least 0.';

	/**
	 * The fixed text of the refusal of a limit outside 1 to 500.
	 */
	private const INVALID_LIMIT = 'The limit of the sitemap users must be a whole number from 1 to 500.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of the sitemap users must be a whole number of at least 1.';

	/**
	 * The fixed text of the refusal of a database that is not the one WP_User_Query asks.
	 */
	private const INVALID_DATABASE = 'The database of the sitemap users must be the one WordPress queries use.';

	/**
	 * Creates the source.
	 *
	 * @param wpdb $database The database of WordPress. It has to be the global one, for that is the one WP_User_Query asks; UserRows reads through it too.
	 */
	public function __construct( private readonly wpdb $database ) {
	}

	/**
	 * Reads the next users: the longest ascending prefix of the users after the cursor that UserRows finds within the budget, at
	 * most $limit of them, through the normal query of WordPress.
	 *
	 * Returns the IDs that were scanned (every row of the prefix, in the order of the SELECT) with the complete raw row of each
	 * of them, in the same order, and whether the SELECT has nothing after them. An empty answer that is the end has no scanned
	 * ID. A cursor of the largest integer is such an answer, and nothing is asked of WordPress or the database for it.
	 *
	 * @param int $after_id The last ID that was scanned before this call, at least 0; the rows are the ones after it.
	 * @param int $limit    The most rows to scan, 1 to 500.
	 * @param int $budget   The most raw bytes the scanned rows may take, at least 1, as UserRows counts them.
	 * @return array{scanned_ids: int[], rows: stdClass[], exhausted: bool}
	 * @throws InvalidArgumentException When the cursor, the limit, the budget or the database is not valid; checked in that order, before any query, hook or statement.
	 * @throws SourceError QUERY_FAILED when the site is a multisite network, or the query is not the one this class supports (a changed variable, order, limit, offset, field list, clause, an earlier short-circuit, a stage that did not happen), or the results of the query are not the scanned IDs; ORDER_BROKEN and MEMORY_BUDGET as UserRows raises them. Whatever a callback of another plugin throws reaches the caller as it is.
	 */
	public function read( int $after_id, int $limit, int $budget ): array {
		$refusal = $this->refusal( $after_id, $limit, $budget );

		if ( null !== $refusal ) {
			$error = new InvalidArgumentException( $refusal );

			throw $error;
		}

		$blog_id = $this->site();

		if ( PHP_INT_MAX === $after_id ) {
			// No identifier is greater than the largest integer, so there is nothing to ask.
			return self::result( array(), array(), true );
		}

		$scope = new stdClass();
		$query = new WP_User_Query();

		$numbers = array(
			'after_id' => $after_id,
			'limit'    => $limit,
			'budget'   => $budget,
			'blog_id'  => $blog_id,
		);

		$texts = array(
			'users'  => $this->database->users,
			'cursor' => $this->number( $after_id ),
			'size'   => $this->number( $limit ),
		);

		$run = array(
			'phase'     => null,
			'clauses'   => null,
			'ids'       => null,
			'rows'      => null,
			'exhausted' => false,
			'error'     => null,
		);

		// Hook name, callback, accepted arguments: all of them at the last priority.
		$hooks = array(
			array( 'pre_get_users', $this->open_callback( $query, $scope, $numbers, $run ), 1 ),
			array( 'pre_user_query', $this->clauses_callback( $query, $scope, $numbers, $texts, $run ), 1 ),
			array( 'users_pre_query', $this->read_callback( $query, new UserRows( $this->database ), $scope, $numbers, $texts, $run ), 2 ),
		);

		$added = array();

		try {
			foreach ( $hooks as $hook ) {
				add_filter( $hook[0], $hook[1], self::LATE, $hook[2] );

				$added[] = $hook;
			}

			$query->prepare_query( self::arguments( $limit, $blog_id, $scope ) );
			$query->query();
		} finally {
			foreach ( $added as $hook ) {
				remove_filter( $hook[0], $hook[1], self::LATE );
			}
		}

		return $this->answer( $query, $run );
	}

	/**
	 * The query variables of the query of one call, which are the same for every call of the same limit and blog. Every variable
	 * that WordPress would act on beyond the page is in it with its empty value, and the mark of the call; the others are left at
	 * their defaults.
	 *
	 * @param int      $limit   The limit.
	 * @param int      $blog_id The current blog.
	 * @param stdClass $scope   The object that marks the query of this call.
	 * @return array<string, mixed>
	 */
	public static function arguments( int $limit, int $blog_id, stdClass $scope ): array {
		$variables = array(
			'blog_id'             => $blog_id,
			'orderby'             => 'ID',
			'order'               => 'ASC',
			'offset'              => 0,
			'number'              => $limit,
			'paged'               => 1,
			'count_total'         => false,
			'fields'              => 'id',
			'has_published_posts' => null,
			'cache_results'       => false,
			self::SCOPE           => $scope,
		);

		foreach ( self::EMPTY_TEXTS as $name ) {
			$variables[ $name ] = '';
		}

		foreach ( self::EMPTY_LISTS as $name ) {
			$variables[ $name ] = array();
		}

		return $variables;
	}

	/**
	 * Whether the query variables are the ones that were made for this call and nothing was changed that changes what the query is
	 * allowed to read: every variable that was set has its value (the same type), the meta query and the types are empty or
	 * missing, and the mark is still the object of this call. The variables that only narrow the WHERE are not looked at.
	 *
	 * @param array<mixed> $variables The query variables, as WordPress holds them.
	 * @param int          $limit     The limit.
	 * @param int          $blog_id   The current blog.
	 * @param stdClass     $scope     The object that marks the query of this call.
	 */
	public static function variables_hold( array $variables, int $limit, int $blog_id, stdClass $scope ): bool {
		foreach ( self::arguments( $limit, $blog_id, $scope ) as $name => $value ) {
			if ( ! array_key_exists( $name, $variables ) || $value !== $variables[ $name ] ) {
				return false;
			}
		}

		foreach ( self::BLANK_VARIABLES as $name ) {
			if ( array_key_exists( $name, $variables ) && null !== $variables[ $name ] && '' !== $variables[ $name ] && array() !== $variables[ $name ] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The parts of the clauses that the complete SELECT is built from, when the five clauses of a user query are what this class
	 * supports, null when they are not. Nothing is added to them here.
	 *
	 * The parts are: "distinct" ("DISTINCT " or empty), "joins" (what follows the users table in the FROM, empty or starting with
	 * a space, a line break or a comma) and "where" (the body of the WHERE, after the word). The fields, the ORDER BY and the limit
	 * are only checked: they are fixed.
	 *
	 * @param array<string, mixed> $clauses What the query holds: "fields", "from", "where", "orderby" and "limit" (the five strings of WP_User_Query, any other key is ignored).
	 * @param string               $users   The name of the users table, as WordPress writes it.
	 * @param int                  $limit   The limit.
	 * @return array{distinct: string, joins: string, where: string}|null
	 */
	public static function supported_clauses( array $clauses, string $users, int $limit ): ?array {
		$fields  = $clauses['fields'] ?? null;
		$from    = $clauses['from'] ?? null;
		$where   = $clauses['where'] ?? null;
		$orderby = $clauses['orderby'] ?? null;
		$page    = $clauses['limit'] ?? null;

		if ( ! is_string( $fields ) || ! is_string( $from ) || ! is_string( $where ) || ! is_string( $orderby ) || ! is_string( $page ) || '' === $users ) {
			return null;
		}

		$distinct = $users . '.ID' === $fields ? '' : ( 'DISTINCT ' . $users . '.ID' === $fields ? 'DISTINCT ' : null );
		$start    = 'FROM ' . $users;
		$joins    = str_starts_with( $from, $start ) ? substr( $from, strlen( $start ) ) : null;
		$body     = str_starts_with( $where, 'WHERE ' ) ? substr( $where, 6 ) : null;
		$exact    = 'ORDER BY ID ASC' === $orderby && 'LIMIT 0, ' . $limit === $page;

		if ( null === $distinct || null === $joins || null === $body || ! $exact ) {
			return null;
		}

		if ( '' !== $joins && 1 !== preg_match( '/^[\s,]/', $joins ) ) {
			// The table name goes on ("wp_users2"): another table, not the users table with something joined to it.
			return null;
		}

		if ( '' === trim( $body ) ) {
			return null;
		}

		return array(
			'distinct' => $distinct,
			'joins'    => $joins,
			'where'    => $body,
		);
	}

	/**
	 * The complete SELECT of the users after a cursor, built from the supported parts of the clauses: the ten core columns of the
	 * users table by name, the DISTINCT and the joins of the query, its WHERE in parentheses and then the keyset condition, the
	 * order by the ID and the limit. The numbers are given as the prepared text of a whole number.
	 *
	 * @param array{distinct: string, joins: string, where: string} $parts  What supported_clauses() gave.
	 * @param string                                                $users  The name of the users table.
	 * @param string                                                $cursor The cursor, as the digits that prepare() wrote.
	 * @param string                                                $size   The limit, as the digits that prepare() wrote.
	 */
	public static function select( array $parts, string $users, string $cursor, string $size ): string {
		$columns = array();

		foreach ( UserRows::CORE_COLUMNS as $column ) {
			$columns[] = $users . '.' . $column;
		}

		return 'SELECT ' . $parts['distinct'] . implode( ', ', $columns )
			. "\nFROM " . $users . $parts['joins']
			. "\nWHERE ( " . $parts['where'] . "\n) AND " . $users . '.ID > ' . $cursor
			. "\nORDER BY " . $users . '.ID ASC'
			. "\nLIMIT " . $size;
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine.
	 *
	 * @param int $after_id The cursor.
	 * @param int $limit    The limit.
	 * @param int $budget   The budget.
	 */
	private function refusal( int $after_id, int $limit, int $budget ): ?string {
		global $wpdb;

		if ( $after_id < 0 ) {
			return self::INVALID_CURSOR;
		}

		if ( $limit < 1 || $limit > self::MAX_LIMIT ) {
			return self::INVALID_LIMIT;
		}

		if ( $budget < 1 ) {
			return self::INVALID_BUDGET;
		}

		return $wpdb === $this->database ? null : self::INVALID_DATABASE;
	}

	/**
	 * The current blog of a single site; a multisite network is refused, for what is built here is a foundation for one site.
	 *
	 * @throws SourceError QUERY_FAILED when the site is a multisite network or has no positive blog ID.
	 */
	private function site(): int {
		$blog_id = get_current_blog_id();

		if ( is_multisite() || $blog_id < 1 ) {
			throw SourceError::query_failed();
		}

		return $blog_id;
	}

	/**
	 * A whole number as the digits that the prepare() of the database writes for it.
	 *
	 * @param int $value The number.
	 * @throws SourceError QUERY_FAILED when the database does not give a statement back.
	 */
	private function number( int $value ): string {
		$digits = $this->database->prepare( '%d', $value );

		if ( ! is_string( $digits ) ) {
			throw SourceError::query_failed();
		}

		return $digits;
	}

	/**
	 * The five clauses that the query object holds, as the names that supported_clauses() reads.
	 *
	 * @param WP_User_Query $query The query.
	 * @return array<string, mixed>
	 */
	private static function clauses_of( WP_User_Query $query ): array {
		return array(
			'fields'  => $query->query_fields,
			'from'    => $query->query_from,
			'where'   => $query->query_where,
			'orderby' => $query->query_orderby,
			'limit'   => $query->query_limit,
		);
	}

	/**
	 * The callback of pre_get_users: for the query of this call, checks the query variables before WordPress reads any of them
	 * and opens the call; any other query goes through. It throws, as the one refusal that does, because what follows in
	 * WordPress branches on the variables.
	 *
	 * @param WP_User_Query        $query   The query of this call.
	 * @param stdClass             $scope   The object that marks the query of this call.
	 * @param array<string, int>   $numbers The cursor ("after_id"), the "limit", the "budget" and the "blog_id" of this call.
	 * @param array<string, mixed> $run     The state of this call.
	 */
	private function open_callback( WP_User_Query $query, stdClass $scope, array $numbers, array &$run ): Closure {
		return function ( mixed $current = null ) use ( $query, $scope, $numbers, &$run ): void {
			if ( $current !== $query ) {
				return;
			}

			if ( null !== $run['phase'] || ! self::variables_hold( $query->query_vars, $numbers['limit'], $numbers['blog_id'], $scope ) ) {
				throw SourceError::query_failed();
			}

			$run['phase'] = 'open';
		};
	}

	/**
	 * The callback of pre_user_query: checks the variables and the final clauses of the query of this call and keeps the parts the
	 * SELECT is built from. A refusal is kept, not thrown (see the class); any other query goes through.
	 *
	 * @param WP_User_Query         $query   The query of this call.
	 * @param stdClass              $scope   The object that marks the query of this call.
	 * @param array<string, int>    $numbers The cursor ("after_id"), the "limit", the "budget" and the "blog_id" of this call.
	 * @param array<string, string> $texts   The name of the "users" table and the "cursor" and the limit ("size") as digits.
	 * @param array<string, mixed>  $run     The state of this call.
	 */
	private function clauses_callback( WP_User_Query $query, stdClass $scope, array $numbers, array $texts, array &$run ): Closure {
		return function ( mixed $current = null ) use ( $query, $scope, $numbers, $texts, &$run ): void {
			if ( $current !== $query ) {
				return;
			}

			$parts = self::supported_clauses( self::clauses_of( $query ), $texts['users'], $numbers['limit'] );

			if ( null === $parts || 'open' !== $run['phase'] || ! self::variables_hold( $query->query_vars, $numbers['limit'], $numbers['blog_id'], $scope ) ) {
				$run['error'] = $run['error'] ?? SourceError::query_failed();

				return;
			}

			$run['clauses'] = $parts;
			$run['phase']   = 'clauses';
		};
	}

	/**
	 * The callback of users_pre_query: reads the users of the query of this call with UserRows instead of the SELECT of WordPress.
	 * Nothing that another callback has already decided is accepted: not a short-circuit, not a stage that did not happen for this
	 * object, not clauses or variables that changed since they were checked. A refusal, and any SourceError of the reader, is kept
	 * and the filter answers with an empty list, so that WordPress sends nothing (see the class). Any other query goes through.
	 *
	 * @param WP_User_Query         $query   The query of this call.
	 * @param UserRows              $rows    The reader.
	 * @param stdClass              $scope   The object that marks the query of this call.
	 * @param array<string, int>    $numbers The cursor ("after_id"), the "limit", the "budget" and the "blog_id" of this call.
	 * @param array<string, string> $texts   The name of the "users" table and the "cursor" and the limit ("size") as digits.
	 * @param array<string, mixed>  $run     The state of this call.
	 */
	private function read_callback( WP_User_Query $query, UserRows $rows, stdClass $scope, array $numbers, array $texts, array &$run ): Closure {
		return function ( mixed $results, mixed $current = null ) use ( $query, $rows, $scope, $numbers, $texts, &$run ): mixed {
			if ( $current !== $query ) {
				return $results;
			}

			$parts = self::supported_clauses( self::clauses_of( $query ), $texts['users'], $numbers['limit'] );

			if ( null !== $run['error'] || null !== $results || null !== $run['ids'] || 'clauses' !== $run['phase'] || null === $parts || $parts !== $run['clauses'] || ! self::variables_hold( $query->query_vars, $numbers['limit'], $numbers['blog_id'], $scope ) ) {
				$run['error'] = $run['error'] ?? SourceError::query_failed();

				return array();
			}

			$run['phase'] = 'read';

			try {
				$read = $rows->read( self::select( $parts, $texts['users'], $texts['cursor'], $texts['size'] ), $numbers['after_id'], $numbers['limit'], $numbers['budget'] );
			} catch ( SourceError $error ) {
				$run['error'] = $error;

				return array();
			}

			$run['ids']       = $read['scanned_ids'];
			$run['rows']      = $read['rows'];
			$run['exhausted'] = $read['exhausted'];

			return $read['scanned_ids'];
		};
	}

	/**
	 * The answer of a call, after the query has run and the callbacks are gone: raises the error that a callback kept, checks that
	 * the reader was used once and that what the query holds as its results are exactly the scanned IDs.
	 *
	 * @param WP_User_Query        $query The query of this call.
	 * @param array<string, mixed> $run   The state of this call.
	 * @return array{scanned_ids: int[], rows: stdClass[], exhausted: bool}
	 * @throws SourceError As the reader or a check of the stages raised it; QUERY_FAILED when the reader was not used or the results are not the scanned IDs.
	 */
	private function answer( WP_User_Query $query, array $run ): array {
		if ( $run['error'] instanceof SourceError ) {
			throw $run['error'];
		}

		$ids  = $run['ids'];
		$rows = $run['rows'];

		if ( ! is_array( $ids ) || ! is_array( $rows ) || ! is_bool( $run['exhausted'] ) || 'read' !== $run['phase'] || $query->get_results() !== $ids ) {
			throw SourceError::query_failed();
		}

		return self::result( $ids, $rows, $run['exhausted'] );
	}

	/**
	 * The answer of read().
	 *
	 * @param int[]      $ids       The scanned IDs.
	 * @param stdClass[] $rows      Their rows.
	 * @param bool       $exhausted Whether the SELECT has nothing after them.
	 * @return array{scanned_ids: int[], rows: stdClass[], exhausted: bool}
	 */
	private static function result( array $ids, array $rows, bool $exhausted ): array {
		return array(
			'scanned_ids' => $ids,
			'rows'        => $rows,
			'exhausted'   => $exhausted,
		);
	}
}
