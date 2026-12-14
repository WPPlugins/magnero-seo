<?php
/**
 * The posts of one type for the sitemap: the normal WordPress post query, bound to the measured, bounded reader.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\Route;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BbPressPublication;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use MagneroSEO\Infrastructure\WordPress\Multilingual\OperationFrame;
use MagneroSEO\Infrastructure\WordPress\Multilingual\QueryScope;
use WP_Post;
use WP_Query;
use wpdb;

/**
 * Runs the posts of one post type through the normal WP_Query pipeline of WordPress and hands the loading of the rows to
 * PostRows, which measures the size of every row on the database server before a body reaches PHP. The posts that come back
 * are the queried rows, complete and with the "raw" filter, exactly as a normal query returns them, and nothing is cached
 * for them.
 *
 * One call builds one WP_Query object, attaches six temporary callbacks and runs get_posts() as any caller does:
 * pre_get_posts, posts_where, posts_join, the other clause filters, posts_request, posts_results and the_posts all run as
 * they run for every other query, so a trusted filter that narrows the posts (a WHERE or JOIN clause, a pre_get_posts that
 * leaves a post out) keeps working. What differs is limited to that one object. It is recognised by identity, never by its
 * post type or a query variable, so every other query (one that a callback runs in the middle of this one included) goes
 * through every callback of this class with its inputs returned as they came, and a nested call of posts() has its own
 * object and its own state. The callbacks sit at the last priority of their hooks:
 *
 *  - pre_get_posts puts update_post_term_cache back to false for the object (and for nothing else): a plugin that translates posts
 *    may turn that cache hint on for every query of a translated post type, and the rows are read by PostRows, which never fills
 *    a cache (see term_cache_callback() for the bounds of this one normalisation).
 *  - posts_where adds the keyset condition (the ID is greater than the cursor) as a prepared piece of the core table.
 *  - posts_clauses_request checks the final clauses and replaces the default "posts.*" with the 23 core columns of the posts
 *    table, named and qualified one by one, so that a column that a join or a plugin added can never bring a text that
 *    PostRows has not measured.
 *  - posts_request rebuilds the complete request from those clauses exactly as WP_Query builds it and requires the request
 *    to be that text.
 *  - posts_pre_query hands the request to PostRows, keeps the IDs that were scanned and whether the SELECT has nothing after
 *    them, and returns the complete WP_Post list. WordPress then does not run its own SELECT and does not fetch the posts
 *    again one by one (they are objects, so get_post() takes them as they are).
 *  - split_the_query says no for the object, so that the query is never split into an ID SELECT and a per-row fetch.
 *
 * The query is fixed: the post type that was asked for, post_status "publish" (for the bbPress topic type alone also the closed status of bbPress,
 * and only while BbPressPublication confirms it as a registered public status: the value is then the list "publish" and that status, decided once per call
 * and held by the same checks as every other variable; it never makes a post public, the eligibility of every row is still decided by the code that reads
 * it), no password, ordered by ID ascending, one
 * page of the limit that was asked for starting at row 0, no row count, no sticky posts, "all" fields and the filters on, and
 * no cache: cache_results, update_post_meta_cache, update_post_term_cache, update_menu_item_cache and lazy_load_term_meta
 * are all off. The query variables that matter (those, and that no password, "perm" or "offset" was added) are checked when
 * the clauses are known and again before anything is read. Fields, order and limit are checked in the clauses: the fields must
 * be the default, the order exactly "ID ASC" and the limit exactly "LIMIT 0, <limit>". DISTINCT, GROUP BY, JOIN and WHERE are
 * the strings of the filters and are passed on as they are; they cannot make the query shorter than it says without being
 * seen, because the only thing that tells the end of the posts is a page that is shorter than the limit, and a filter that
 * changes the limit, the order, the fields, a query variable that counts or the complete request fails the call (QUERY_FAILED)
 * before one body is read. PostRows still checks the IDs it gets (greater than the cursor, ascending, none repeated), so a
 * clause that lets a repeated or out-of-order row through fails there (ORDER_BROKEN) and nothing is sorted, repaired or
 * de-duplicated here.
 *
 * What was scanned is decided before posts_results and the_posts run. Those filters may drop posts, and so the posts of the
 * answer can be fewer than the IDs that were scanned, even none: the scanned IDs and the exhausted flag are the raw ones and
 * the cursor can always move on. The posts of the answer must still be a list of WP_Post objects with integer IDs of the
 * requested post type, strictly ascending and all among the scanned IDs, or the call fails (ORDER_BROKEN for an ID that was
 * not scanned, repeated or out of order; QUERY_FAILED for a shape that is not that).
 *
 * Concrete limits, none of them a promise of more:
 *
 *  - A callback of posts_request that changes the request is not supported. It is still called, but the request that comes
 *    out of it is not the one the clauses build and the call fails before any row is loaded. A filter that needs a custom
 *    SELECT has to use the clause filters instead.
 *  - The text of the request is rebuilt as WordPress 7.1.3 builds it ("$old_request" of WP_Query::get_posts(), spaces and
 *    tabs included). A WordPress that builds it with other whitespace makes every call fail closed until this class is read
 *    against that source; no other version is claimed.
 *  - Another callback at the very last priority that is added after this class has attached its own, during the query, is not
 *    isolated: what it changes is caught by the checks above only where they look (the request that was validated, the query
 *    variables, the clauses, the posts that come back), and this class is not a defence against a hostile hook.
 *  - A callback that allocates memory of its own (posts_results, the_posts, pre_get_posts and the like) is outside what the
 *    budget measures, and the budget is not a promise about the peak memory of PHP or of the whole request.
 *  - Whether a post is public, indexable or has a canonical address is not decided here: the rows are those of the normal
 *    query, and the eligibility of every one is the business of the code that reads them.
 *  - A call is not free of statements: WordPress reads a few options and the last-changed value of the posts cache for any
 *    query, and PostRows runs two statements. The rows are never read by get_post().
 *
 * With a multilingual layer in use (a LanguageService was given and a provider is in use) the query takes the scope of the stored choice (QueryScope): the "lang" argument of Polylang is one more
 * query variable (which the checks above accept only as given; the one normal transformation that is allowed is "all" taken out by Polylang's own post query, and a request language that is gone is
 * accepted only when the provider says authoritatively that the post type is not translated, see QueryScope::allows(): a type that is translated, unknown or not answered is a refusal), and the scope
 * of WPML is open for the length of the query only (the provider closes it again whatever way the query ends). It is read after the arguments, the limit, the cursor and the largest integer were judged. A scope that cannot be applied (the
 * provider gives no usable argument, Polylang has no language for the request, the scope or the provider changed while the query was made, the bracket cannot be opened) fails the call closed
 * (QUERY_FAILED), never with the rows of another scope. Without a layer in use the call is exactly what it was: no argument, no bracket, no question for the provider.
 *
 * Nothing is kept between two calls and no global query, post or hook other than the five callbacks is touched; the
 * callbacks are removed, each by its own reference, when the call ends, whatever way it ends.
 */
final class SourceQuery {

	/**
	 * The most rows one call may scan.
	 */
	private const MAX_LIMIT = 500;

	/**
	 * The priority of every callback: the last one, so the filters of other code have run before.
	 */
	private const LATE = PHP_INT_MAX;

	/**
	 * What WP_Query puts between the parts of its request after a line break: five tabs and a space.
	 */
	private const LINE = "\n\t\t\t\t\t ";

	/**
	 * The seven clauses of a query, as WP_Query names them.
	 */
	private const CLAUSES = array(
		'where',
		'groupby',
		'join',
		'orderby',
		'distinct',
		'fields',
		'limits',
	);

	/**
	 * The columns of the posts table, in the order of the table: 14 of variable text, 4 dates and 5 numbers.
	 */
	private const CORE_COLUMNS = array(
		'ID',
		'post_author',
		'post_date',
		'post_date_gmt',
		'post_content',
		'post_title',
		'post_excerpt',
		'post_status',
		'comment_status',
		'ping_status',
		'post_password',
		'post_name',
		'to_ping',
		'pinged',
		'post_modified',
		'post_modified_gmt',
		'post_content_filtered',
		'post_parent',
		'guid',
		'menu_order',
		'post_type',
		'post_mime_type',
		'comment_count',
	);

	/**
	 * The fixed text of the refusal of a post type that is not a sitemap post type.
	 */
	private const INVALID_TYPE = 'The post type of the sitemap posts must be a registered, viewable post type other than attachment.';

	/**
	 * The fixed text of the refusal of a negative cursor.
	 */
	private const INVALID_CURSOR = 'The cursor of the sitemap posts must be a whole number of at least 0.';

	/**
	 * The fixed text of the refusal of a limit outside 1 to 500.
	 */
	private const INVALID_LIMIT = 'The limit of the sitemap posts must be a whole number from 1 to 500.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of the sitemap posts must be a whole number of at least 1.';

	/**
	 * The fixed text of the refusal of a database that is not the one WP_Query asks.
	 */
	private const INVALID_DATABASE = 'The database of the sitemap posts must be the one WordPress queries use.';

	/**
	 * Creates the source.
	 *
	 * @param wpdb                 $database The database of WordPress. It has to be the global one, for that is the one WP_Query asks; PostRows reads through it too.
	 * @param LanguageService|null $language The multilingual layer, null for none: then the query is exactly the one it always was. With a provider in use the query takes the scope of the stored choice (see QueryScope) for as long as it runs.
	 * @param OperationFrame|null  $frame    The language of the operation (see OperationFrame), null for none: then the scope is read from the service by each call, as before. An inactive frame makes the query unscoped without asking the layer; an active one is verified before the query and again when it is over, and a frame that is unstable, has no service or no longer holds fails the call closed (SourceError QUERY_FAILED) before any query.
	 */
	public function __construct( private readonly wpdb $database, private readonly ?LanguageService $language = null, private readonly ?OperationFrame $frame = null ) {
	}

	/**
	 * Reads the next posts of one post type: the longest ascending prefix of the posts after the cursor that PostRows finds
	 * within the budget, at most $limit of them, through the normal query of WordPress.
	 *
	 * Returns the IDs that were scanned (every row of the prefix, in the order of the SELECT, before posts_results and
	 * the_posts), the posts that are left after those filters (a subset of the scanned ones, in the same order, possibly none)
	 * and whether the SELECT has nothing after the scanned rows. An empty answer that is the end has no scanned ID. A cursor of
	 * the largest integer is such an answer, and nothing is asked of WordPress or the database for it.
	 *
	 * @param string $post_type The post type: a registered, viewable post type other than attachment, written as Route::is_subtype() wants a subtype.
	 * @param int    $after_id  The last row that was scanned before this call, at least 0; the rows are the ones after it.
	 * @param int    $limit     The most rows to scan, 1 to 500.
	 * @param int    $budget    The most raw bytes the scanned rows may take, at least 1, as PostRows counts them.
	 * @return array{scanned_ids: int[], posts: WP_Post[], exhausted: bool}
	 * @throws InvalidArgumentException When the post type, the cursor, the limit, the budget or the database is not valid; checked in that order, before any query, hook or statement.
	 * @throws SourceError QUERY_FAILED when the query is not the one this class supports (a changed order, limit, field list, query variable or request, an earlier short-circuit, a missing callback) or the posts that come back are not a valid list of them; ORDER_BROKEN and MEMORY_BUDGET as PostRows raises them, and ORDER_BROKEN for posts that are not among the scanned ones. Whatever a callback of another plugin throws reaches the caller as it is.
	 */
	public function posts( string $post_type, int $after_id, int $limit, int $budget ): array {
		$this->check( $post_type, $after_id, $limit, $budget );

		if ( PHP_INT_MAX === $after_id ) {
			// No identifier is greater than the largest integer, so there is nothing to ask.
			return self::result( array(), array(), true );
		}

		$cursor = $this->cursor( $after_id );
		$status = BbPressPublication::query_status( $post_type );

		// The scope of the language layer, only now: the arguments, the limit, the cursor and the largest integer were judged before, so a call that is refused or answered without a query asks the layer nothing.
		$scope = new QueryScope( $this->language, $this->frame );
		$lang  = $scope->args();
		$query = new WP_Query();

		$run = array(
			'clauses'   => null,
			'request'   => null,
			'ids'       => null,
			'exhausted' => false,
		);

		$hooks = array(
			'pre_get_posts'         => array( $this->term_cache_callback( $query ), 1 ),
			'posts_where'           => array( $this->where_callback( $query, $cursor ), 2 ),
			'posts_clauses_request' => array( $this->clauses_callback( $query, $post_type, $status, $limit, $cursor, $scope, $run ), 2 ),
			'posts_request'         => array( $this->request_callback( $query, $run ), 2 ),
			'posts_pre_query'       => array( $this->read_callback( $query, new PostRows( $this->database ), $post_type, $status, $after_id, $limit, $budget, $scope, $run ), 2 ),
			'split_the_query'       => array( $this->split_callback( $query ), 2 ),
		);

		$added = array();
		$found = null;

		try {
			foreach ( $hooks as $name => $hook ) {
				add_filter( $name, $hook[0], self::LATE, $hook[1] );

				$added[ $name ] = $hook[0];
			}

			// The scope is open for the length of this one query only; the argument of the scope is an added variable, the others are the fixed ones.
			$found = $scope->run( static fn (): mixed => $query->query( self::arguments( $post_type, $status, $limit ) + $lang ) );
		} finally {
			foreach ( $added as $name => $callback ) {
				remove_filter( $name, $callback, self::LATE );
			}
		}

		return $this->answer( $found, $run, $post_type );
	}

	/**
	 * Refuses what the caller got wrong, with a fixed text.
	 *
	 * @param string $post_type The post type.
	 * @param int    $after_id  The cursor.
	 * @param int    $limit     The limit.
	 * @param int    $budget    The budget.
	 * @throws InvalidArgumentException When one of them, or the database, is not valid.
	 */
	private function check( string $post_type, int $after_id, int $limit, int $budget ): void {
		$refusal = $this->refusal( $post_type, $after_id, $limit, $budget );

		if ( null === $refusal ) {
			return;
		}

		$error = new InvalidArgumentException( $refusal );

		throw $error;
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine.
	 *
	 * @param string $post_type The post type.
	 * @param int    $after_id  The cursor.
	 * @param int    $limit     The limit.
	 * @param int    $budget    The budget.
	 */
	private function refusal( string $post_type, int $after_id, int $limit, int $budget ): ?string {
		global $wpdb;

		if ( ! Route::is_subtype( $post_type ) || 'attachment' === $post_type || ! post_type_exists( $post_type ) || ! is_post_type_viewable( $post_type ) ) {
			return self::INVALID_TYPE;
		}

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
	 * The query variables of the query, which are the same for every call of the same post type and limit.
	 *
	 * @param string                    $post_type The post type.
	 * @param string|array<int, string> $status    The post status: "publish", or for the bbPress topic type "publish" and the confirmed closed status (BbPressPublication::query_status()).
	 * @param int                       $limit     The limit.
	 * @return array<string, mixed>
	 */
	private static function arguments( string $post_type, string|array $status, int $limit ): array {
		return array(
			'post_type'              => $post_type,
			'post_status'            => $status,
			'has_password'           => false,
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'posts_per_page'         => $limit,
			'paged'                  => 1,
			'no_found_rows'          => true,
			'cache_results'          => false,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'update_menu_item_cache' => false,
			'lazy_load_term_meta'    => false,
			'ignore_sticky_posts'    => true,
			'fields'                 => 'all',
			'suppress_filters'       => false,
		);
	}

	/**
	 * The keyset condition: a piece of WHERE that keeps the posts after the cursor, with the cursor as a prepared number.
	 *
	 * @param int $after_id The cursor.
	 * @throws SourceError QUERY_FAILED when the database does not give a statement back.
	 */
	private function cursor( int $after_id ): string {
		$condition = $this->database->prepare( ' AND ' . $this->database->posts . '.ID > %d', $after_id );

		if ( ! is_string( $condition ) ) {
			throw SourceError::query_failed();
		}

		return $condition;
	}

	/**
	 * The callback of posts_where: the keyset condition, for the query of this call only.
	 *
	 * @param WP_Query $query  The query of this call.
	 * @param string   $cursor The keyset condition.
	 */
	private function where_callback( WP_Query $query, string $cursor ): Closure {
		return function ( mixed $where, mixed $current = null ) use ( $query, $cursor ): mixed {
			if ( $current !== $query || ! is_string( $where ) ) {
				return $where;
			}

			return $where . $cursor;
		};
	}

	/**
	 * The callback of posts_clauses_request: checks the final clauses of the query of this call and gives it the explicit
	 * projection of the core columns instead of the default one. The clauses it saw are kept for the request.
	 *
	 * @param WP_Query                  $query     The query of this call.
	 * @param string                    $post_type The post type.
	 * @param string|array<int, string> $status    The post status of this call.
	 * @param int                       $limit     The limit.
	 * @param string                    $cursor    The keyset condition.
	 * @param QueryScope                $scope     The language scope of this call.
	 * @param array<string, mixed>      $run       The state of this call.
	 */
	private function clauses_callback( WP_Query $query, string $post_type, string|array $status, int $limit, string $cursor, QueryScope $scope, array &$run ): Closure {
		return function ( mixed $pieces, mixed $current = null ) use ( $query, $post_type, $status, $limit, $cursor, $scope, &$run ): mixed {
			if ( $current !== $query ) {
				return $pieces;
			}

			$clauses        = $this->supported( $query, $pieces, $post_type, $status, $limit, $cursor, $scope );
			$run['clauses'] = $clauses;

			return array_merge( (array) $pieces, $clauses );
		};
	}

	/**
	 * The callback of posts_request: the request of the query of this call has to be the one its clauses build.
	 *
	 * @param WP_Query             $query The query of this call.
	 * @param array<string, mixed> $run   The state of this call.
	 */
	private function request_callback( WP_Query $query, array &$run ): Closure {
		return function ( mixed $request, mixed $current = null ) use ( $query, &$run ): mixed {
			if ( $current !== $query ) {
				return $request;
			}

			$clauses = $run['clauses'];

			if ( ! is_array( $clauses ) || $this->core_request( $clauses ) !== $request ) {
				throw SourceError::query_failed();
			}

			$run['request'] = $request;

			return $request;
		};
	}

	/**
	 * The callback of posts_pre_query: reads the posts of the query of this call with PostRows instead of the SELECT of
	 * WordPress. Nothing that another callback has already decided is accepted: not a short-circuit, not a request that is not
	 * the validated one, not a query variable that changed since the clauses were checked.
	 *
	 * @param WP_Query                  $query     The query of this call.
	 * @param PostRows                  $rows      The reader.
	 * @param string                    $post_type The post type.
	 * @param string|array<int, string> $status    The post status of this call.
	 * @param int                       $after_id  The cursor.
	 * @param int                       $limit     The limit.
	 * @param int                       $budget    The budget.
	 * @param QueryScope                $scope     The language scope of this call.
	 * @param array<string, mixed>      $run       The state of this call.
	 */
	private function read_callback( WP_Query $query, PostRows $rows, string $post_type, string|array $status, int $after_id, int $limit, int $budget, QueryScope $scope, array &$run ): Closure {
		return function ( mixed $posts, mixed $current = null ) use ( $query, $rows, $post_type, $status, $after_id, $limit, $budget, $scope, &$run ): mixed {
			if ( $current !== $query ) {
				return $posts;
			}

			$request = $run['request'];

			if ( null !== $posts || null !== $run['ids'] || ! is_string( $request ) || $request !== $query->request || ! $this->variables_hold( $query, $post_type, $status, $limit, $scope ) ) {
				throw SourceError::query_failed();
			}

			$read = $rows->read( $request, $after_id, $limit, $budget );

			$run['ids']       = $read['scanned_ids'];
			$run['exhausted'] = $read['exhausted'];

			return $read['posts'];
		};
	}

	/**
	 * The callback of pre_get_posts, at the last priority: turns the hint to warm the cache of the terms of the posts off again for the query of this call. A plugin that translates posts may turn it on
	 * for every query of a translated post type (Polylang does, PLL_Translated_Post::pre_get_posts(), to save one query per post of a menu), and the query of this call must not be refused for it: the
	 * rows are read by PostRows, which never fills a post or a term cache, so the hint has no work to do here.
	 *
	 * This is a bounded behaviour of its own, and it is the ONLY normalisation: the object is recognised by identity (a query that is not this one is returned as it came, nothing else is read or
	 * written), the one variable is update_post_term_cache and the value is the false that the fixed query has, and the callback runs at the last priority of its hook, so a callback of another
	 * plugin that turned the same hint on earlier at the same stage is covered as well (a later change of any other variable, or of this one after this stage, is refused as before). Every other
	 * variable, the clauses, the request, the columns and the budgets are checked exactly as without it, and no hook of any plugin is removed or skipped.
	 *
	 * @param WP_Query $query The query of this call.
	 */
	private function term_cache_callback( WP_Query $query ): Closure {
		return static function ( mixed $current ) use ( $query ): void {
			if ( $current === $query ) {
				$query->query_vars['update_post_term_cache'] = false;
			}
		};
	}

	/**
	 * The callback of split_the_query: the query of this call is never split into an ID SELECT and a fetch of every row.
	 *
	 * @param WP_Query $query The query of this call.
	 */
	private function split_callback( WP_Query $query ): Closure {
		return function ( mixed $split, mixed $current = null ) use ( $query ): mixed {
			return $current === $query ? false : $split;
		};
	}

	/**
	 * The final clauses of the query of this call, as strings, when they are what this class supports; with the explicit
	 * projection of the core columns in place of the default fields.
	 *
	 * @param WP_Query                  $query     The query of this call.
	 * @param mixed                     $pieces    What the clause filters gave.
	 * @param string                    $post_type The post type.
	 * @param string|array<int, string> $status    The post status of this call.
	 * @param int                       $limit     The limit.
	 * @param string                    $cursor    The keyset condition.
	 * @param QueryScope                $scope     The language scope of this call.
	 * @return array<string, string> The seven clauses.
	 * @throws SourceError QUERY_FAILED when the clauses are not an array of strings, a query variable is not what it was made, the fields are not the default ones, the order is not "ID ASC", the limit is not the one asked for or the keyset condition is gone.
	 */
	private function supported( WP_Query $query, mixed $pieces, string $post_type, string|array $status, int $limit, string $cursor, QueryScope $scope ): array {
		if ( ! is_array( $pieces ) || ! $this->variables_hold( $query, $post_type, $status, $limit, $scope ) ) {
			throw SourceError::query_failed();
		}

		$clauses = array();

		foreach ( self::CLAUSES as $name ) {
			$value = $pieces[ $name ] ?? '';

			if ( ! is_string( $value ) ) {
				throw SourceError::query_failed();
			}

			$clauses[ $name ] = $value;
		}

		$posts = $this->database->posts;

		if ( $posts . '.*' !== $clauses['fields'] || $posts . '.ID ASC' !== $clauses['orderby'] || 'LIMIT 0, ' . $limit !== $clauses['limits'] || ! str_contains( $clauses['where'], $cursor ) ) {
			throw SourceError::query_failed();
		}

		$clauses['fields'] = $this->projection();

		return $clauses;
	}

	/**
	 * Whether the query variables of the query are the ones that were made for this call and nothing was added that changes
	 * what the query is allowed to see (a password, a permission, an offset).
	 *
	 * @param WP_Query                  $query     The query of this call.
	 * @param string                    $post_type The post type.
	 * @param string|array<int, string> $status    The post status of this call: the query must still hold exactly this value, so no other status can have been added or taken out.
	 * @param int                       $limit     The limit.
	 * @param QueryScope                $scope     The language scope of this call: its arguments are still there as they were given (see QueryScope::allows(): "all" may have been taken out by Polylang's own post query, and a request language only when the provider says that the type is not translated).
	 */
	private function variables_hold( WP_Query $query, string $post_type, string|array $status, int $limit, QueryScope $scope ): bool {
		$variables = $query->query_vars;

		if ( ! $scope->allows( $variables, array( $post_type ) ) ) {
			return false;
		}

		$expected = array_merge( self::arguments( $post_type, $status, $limit ), array( 'nopaging' => false ) );

		foreach ( $expected as $name => $value ) {
			if ( ! array_key_exists( $name, $variables ) || $value !== $variables[ $name ] ) {
				return false;
			}
		}

		foreach ( array( 'post_password', 'perm', 'offset' ) as $name ) {
			if ( isset( $variables[ $name ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The projection of the 23 core columns, each named and qualified with the posts table, in the order of the table.
	 */
	private function projection(): string {
		$columns = array();

		foreach ( self::CORE_COLUMNS as $column ) {
			$columns[] = $this->database->posts . '.' . $column;
		}

		return implode( ', ', $columns );
	}

	/**
	 * The complete request exactly as WP_Query::get_posts() builds it from its clauses when no row count is asked: the
	 * "$old_request" of WordPress 7.1.3, with its line breaks, tabs and spaces, and with GROUP BY and ORDER BY written only
	 * when their clause is not empty.
	 *
	 * @param array<string, string> $clauses The seven clauses.
	 */
	private function core_request( array $clauses ): string {
		$groupby = empty( $clauses['groupby'] ) ? '' : 'GROUP BY ' . $clauses['groupby'];
		$orderby = empty( $clauses['orderby'] ) ? '' : 'ORDER BY ' . $clauses['orderby'];

		return 'SELECT  ' . $clauses['distinct'] . ' ' . $clauses['fields']
			. self::LINE . 'FROM ' . $this->database->posts . ' ' . $clauses['join']
			. self::LINE . 'WHERE 1=1 ' . $clauses['where']
			. self::LINE . $groupby
			. self::LINE . $orderby
			. self::LINE . $clauses['limits'];
	}

	/**
	 * The answer of a call, after the query has run: checks that the reader was used once and that the posts that WordPress
	 * returned are a valid choice among the scanned rows.
	 *
	 * @param mixed                $found     What WP_Query::query() returned.
	 * @param array<string, mixed> $run       The state of this call.
	 * @param string               $post_type The post type.
	 * @return array{scanned_ids: int[], posts: WP_Post[], exhausted: bool}
	 * @throws SourceError QUERY_FAILED when the reader was not used, or what came back is not a list of WP_Post objects with integer IDs of the post type; ORDER_BROKEN when an ID was not scanned, is repeated or is out of order.
	 */
	private function answer( mixed $found, array $run, string $post_type ): array {
		$ids = $run['ids'];

		if ( ! is_array( $ids ) || ! is_bool( $run['exhausted'] ) || ! is_array( $found ) || ! array_is_list( $found ) ) {
			throw SourceError::query_failed();
		}

		$scanned = array_flip( $ids );
		$last    = 0;
		$posts   = array();

		foreach ( $found as $post ) {
			if ( ! $post instanceof WP_Post || ! is_int( $post->ID ) || $post_type !== $post->post_type ) {
				throw SourceError::query_failed();
			}

			if ( ! isset( $scanned[ $post->ID ] ) || $post->ID <= $last ) {
				throw SourceError::order_broken();
			}

			$last    = $post->ID;
			$posts[] = $post;
		}

		return self::result( $ids, $posts, $run['exhausted'] );
	}

	/**
	 * The answer of posts().
	 *
	 * @param int[]     $ids       The scanned IDs.
	 * @param WP_Post[] $posts     The posts that are left.
	 * @param bool      $exhausted Whether the SELECT has nothing after the scanned rows.
	 * @return array{scanned_ids: int[], posts: WP_Post[], exhausted: bool}
	 */
	private static function result( array $ids, array $posts, bool $exhausted ): array {
		return array(
			'scanned_ids' => $ids,
			'posts'       => $posts,
			'exhausted'   => $exhausted,
		);
	}
}
