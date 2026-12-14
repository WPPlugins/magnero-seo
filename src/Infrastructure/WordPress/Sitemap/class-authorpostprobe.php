<?php
/**
 * The one post that makes an author archive eligible, read with a measured row instead of an unmeasured one.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use MagneroSEO\Infrastructure\WordPress\Multilingual\OperationFrame;
use MagneroSEO\Infrastructure\WordPress\Multilingual\QueryScope;
use stdClass;
use WP_Post;
use WP_Query;
use wpdb;

/**
 * Finds, through the normal WP_Query pipeline of WordPress, at most one published, password free post of an author in a list
 * of post types, and hands the loading of that one row to PostRows, which measures its raw size on the database server before
 * a body reaches PHP. The answer is the complete WP_Post of the row that was measured (the "raw" filter, as a queried post
 * has it) or null when the query finds none. It exists for AuthorEligibility: the policy asks a bounded query for the ID of a
 * candidate and then loads the whole stored post, and that second load is the one read of a body that nothing measures. This
 * class is the reader the policy can be given instead (see AuthorEligibility::eligible(), "candidate_reader"); it does not
 * decide anything itself. Whether the post really is a post of that author, published, free of a password and of one of the
 * types is the business of the policy and stays one piece of code: a trusted filter that makes the query find another post
 * makes the policy refuse it, as it does on the default path, and no second candidate is looked for.
 *
 * One call builds one empty WP_Query object, attaches four temporary callbacks and runs query() as any caller does, so that
 * pre_get_posts, posts_where, posts_join, the other clause filters, posts_request and the rest run as they run for every other
 * query, and a trusted filter that narrows the posts (a WHERE or JOIN clause, a pre_get_posts that leaves a post out, a date
 * or search or include variable) keeps working. What differs is limited to that one object. It is recognised by identity, never
 * by its post type or a query variable, so every other query (one that a callback runs in the middle of this one included) goes
 * through every callback of this class with its inputs returned as they came. The callbacks sit at the last priority of their
 * hooks:
 *
 *  - pre_get_posts puts update_post_term_cache back to false for the object (and for nothing else): a plugin that translates
 *    posts may turn that cache hint on for every query of a translated post type, and the one row is read by PostRows, which
 *    never fills a cache (see term_cache_callback() for the bounds of this one normalisation).
 *  - posts_clauses_request checks the final clauses and keeps them: the projection is exactly the qualified ID of the posts
 *    table (with DISTINCT in front of it or without), the limit exactly "LIMIT 0, 1", and every clause is a text. JOIN, WHERE,
 *    GROUP BY and ORDER BY are the strings of the filters; nothing is suppressed, repaired or rewritten.
 *  - posts_request rebuilds the complete request from those clauses exactly as WP_Query builds it and requires the request to
 *    be that text, so a replaced request or a late change cannot hide a projection that is not the ID.
 *  - posts_pre_query answers for WordPress: it requires that no earlier callback already decided the result (that is refused,
 *    never taken as a measured row), that the two stages above ran for this object and that the query variables still are the
 *    ones that were made, builds the complete SELECT from the same clauses with the 23 core columns of the posts table named and
 *    qualified one by one (no wildcard, no column a join or a plugin added; the DISTINCT, JOIN, WHERE, GROUP BY, ORDER BY and
 *    LIMIT are the accepted ones), gives it to PostRows, keeps the one post it returns and returns the scanned ID to WordPress.
 *    WordPress then runs no SELECT of its own, returns before posts_results and the_posts (its "ids" branch) and never calls
 *    get_post(): the row of the post is read once, by PostRows, and is not put into any cache.
 *
 * The query is fixed: the author (as a number), the post types that were given (WordPress writes them back sorted, and
 * that sorted list of exactly those types is what is accepted), post_status "publish", no password, "ids",
 * one post of the first page, no sorting asked for, no row count, no sticky posts, no cache of results, no post meta, term, menu
 * item or term meta cache, and the filters on. Those query variables are checked when the clauses are known, again before
 * anything is read and once more when the query has returned; a changed one fails the call with SourceError::QUERY_FAILED
 * before one body is read. The sorting is the one thing that is left to trusted filters. What the current visitor may see plays
 * no part: the status asked for is always "publish", and no permission variable is allowed.
 *
 * A refusal (and any SourceError of PostRows) is not thrown inside WordPress, which does not undo the stack of the filters it is
 * running when a callback throws (the current filter, the nesting of the hook): it is kept, the filter answers with an empty list
 * (so no statement is sent and no row loaded) and the error is raised after the callbacks are gone. Whatever another callback
 * throws reaches the caller as it is, and the callbacks are removed whatever way the call ends.
 *
 * Concrete limits, none of them a promise of more:
 *
 *  - A single site only: on a multisite network the call is refused (QUERY_FAILED) before any hook or statement, and nothing is
 *    claimed for a network.
 *  - The text of the request is rebuilt as WordPress 7.1.3 builds it (spaces and tabs included); another WordPress that builds
 *    it differently makes every call fail closed until this class is read against that source.
 *  - A callback of posts_request that changes the request is not supported: the call fails before any row is loaded.
 *  - PostRows measures and loads the row in two statements that run the SELECT twice (three times with the guard), and the
 *    SELECT asks for one row without a sorting. A trusted filter that makes the rows come in another order from one run to the
 *    next, or a change between the statements, fails the call closed (never a partial answer).
 *  - Another callback at the very last priority that is added after this class has attached its own, during the query, is not
 *    isolated, and a callback that allocates memory of its own is outside what the budget measures.
 *  - The statements of WordPress for any query (the options it reads, the last-changed value of the posts cache) are not hidden.
 *
 * Nothing is kept between two calls, and no global query, post, user, role, option or cache is set or reset here.
 */
final class AuthorPostProbe {

	/**
	 * The name of the query variable that marks the query of one call with an object that belongs to it. It identifies the probe
	 * for a test or a trusted callback that wants to see it, and authorises nothing.
	 */
	public const SCOPE = 'magnero_seo_sitemap_author_post_probe';

	/**
	 * The most post types one call may be given.
	 */
	public const MAX_TYPES = 64;

	/**
	 * The priority of every callback: the last one, so the filters of other code have run before.
	 */
	private const LATE = PHP_INT_MAX;

	/**
	 * What WP_Query puts between the parts of its request after a line break: five tabs and a space.
	 */
	private const LINE = "\n\t\t\t\t\t ";

	/**
	 * The clauses of a query that are kept, as WP_Query names them (the fields are checked and not kept).
	 */
	private const CLAUSES = array(
		'where',
		'groupby',
		'join',
		'orderby',
		'distinct',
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
	 * The fixed text of the refusal of an author that is not a positive whole number.
	 */
	private const INVALID_AUTHOR = 'The author of the author post probe must be a whole number of at least 1.';

	/**
	 * The fixed text of the refusal of post types that are not a list of registered, viewable post types.
	 */
	private const INVALID_TYPES = 'The post types of the author post probe must be a list of 1 to 64 different registered, viewable post types.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of the author post probe must be a whole number of at least 1.';

	/**
	 * The fixed text of the refusal of a database that is not the one WP_Query asks.
	 */
	private const INVALID_DATABASE = 'The database of the author post probe must be the one WordPress queries use.';

	/**
	 * Creates the probe.
	 *
	 * @param wpdb                 $database The database of WordPress. It has to be the global one, for that is the one WP_Query asks; PostRows reads through it too.
	 * @param LanguageService|null $language The multilingual layer, null for none: then the query is exactly the one it always was. With a provider in use the query takes the scope of the stored choice (see QueryScope) for as long as it runs.
	 * @param OperationFrame|null  $frame    The language of the operation (see OperationFrame), null for none: then the scope is read from the service by each call, as before. An inactive frame makes the query unscoped without asking the layer; an active one is verified before the query and again when it is over, and a frame that is unstable, has no service or no longer holds fails the call closed (SourceError QUERY_FAILED) before any query.
	 */
	public function __construct( private readonly wpdb $database, private readonly ?LanguageService $language = null, private readonly ?OperationFrame $frame = null ) {
	}

	/**
	 * Reads the one post that the normal query of WordPress finds for an author: published, free of a password and of one of
	 * the post types, through the filters of WordPress, with the raw size of its row measured before it is loaded.
	 *
	 * @param int      $author_id The author: a whole number of at least 1.
	 * @param string[] $types     The post types the archive lists, as AuthorEligibility::types() gives them: a list of 1 to 64 different, registered, publicly viewable post types.
	 * @param int      $budget    The most raw bytes the row may take (the text columns and 4096), at least 1, as PostRows counts them.
	 * @return WP_Post|null The complete post of the row that was measured, null when the query finds none.
	 * @throws InvalidArgumentException When the author, the types, the budget or the database is not valid; checked in that order, before any query, hook or statement.
	 * @throws SourceError QUERY_FAILED when the site is a multisite network (refused after the arguments, before any query, hook or statement), or the query is not the one this class supports (a changed variable, field list, limit or request, an earlier short-circuit, a missing callback) or what came back is not the scanned ID; MEMORY_BUDGET when the row alone is above the budget or grew after it was measured; ORDER_BROKEN as PostRows raises it. Whatever a callback of another plugin throws reaches the caller as it is.
	 */
	public function read( int $author_id, array $types, int $budget ): ?WP_Post {
		$this->check( $author_id, $types, $budget );
		$this->single_site();

		// The scope of the language layer, only now: the arguments, the budget and the network were judged before, so a refused call asks the layer nothing.
		$language_scope = new QueryScope( $this->language, $this->frame );
		$lang           = $language_scope->args();
		$scope          = new stdClass();
		$query          = new WP_Query();

		$run = array(
			'phase'   => null,
			'clauses' => null,
			'request' => null,
			'ids'     => null,
			'post'    => null,
			'error'   => null,
		);

		$hooks = array(
			'pre_get_posts'         => array( $this->term_cache_callback( $query ), 1 ),
			'posts_clauses_request' => array( $this->clauses_callback( $query, $author_id, $types, $scope, $language_scope, $run ), 2 ),
			'posts_request'         => array( $this->request_callback( $query, $run ), 2 ),
			'posts_pre_query'       => array( $this->read_callback( $query, new PostRows( $this->database ), $author_id, $types, $scope, $budget, $language_scope, $run ), 2 ),
		);

		$added = array();
		$found = null;

		try {
			foreach ( $hooks as $name => $hook ) {
				add_filter( $name, $hook[0], self::LATE, $hook[1] );

				$added[ $name ] = $hook[0];
			}

			// The scope is open for the length of this one query only; the argument of the scope is an added variable, the others are the fixed ones.
			$found = $language_scope->run( static fn (): mixed => $query->query( self::arguments( $author_id, $types, $scope ) + $lang ) );
		} finally {
			foreach ( $added as $name => $callback ) {
				remove_filter( $name, $callback, self::LATE );
			}
		}

		return $this->answer( $found, $query, $run, $author_id, $types, $scope, $language_scope );
	}

	/**
	 * The fixed text of the refusal of the arguments that can be judged without WordPress (the author, the shape of the list of
	 * types and the budget), null when they are fine. Whether the types are registered and viewable is asked of WordPress.
	 *
	 * @param int          $author_id The author.
	 * @param array<mixed> $types     The post types.
	 * @param int          $budget    The budget.
	 */
	public static function shape_refusal( int $author_id, array $types, int $budget ): ?string {
		if ( $author_id < 1 ) {
			return self::INVALID_AUTHOR;
		}

		if ( array() === $types || count( $types ) > self::MAX_TYPES || ! array_is_list( $types ) ) {
			return self::INVALID_TYPES;
		}

		$seen = array();

		foreach ( $types as $type ) {
			if ( ! is_string( $type ) || '' === $type || isset( $seen[ $type ] ) ) {
				return self::INVALID_TYPES;
			}

			$seen[ $type ] = true;
		}

		return $budget < 1 ? self::INVALID_BUDGET : null;
	}

	/**
	 * The query variables of the query of one call, which are the same for every call of the same author, types and scope
	 * object.
	 *
	 * @param int      $author_id The author.
	 * @param string[] $types     The post types.
	 * @param stdClass $scope     The object that marks the query of this call.
	 * @return array<string, mixed>
	 */
	public static function arguments( int $author_id, array $types, stdClass $scope ): array {
		return array(
			'author'                 => $author_id,
			'post_type'              => $types,
			'post_status'            => 'publish',
			'has_password'           => false,
			'fields'                 => 'ids',
			'posts_per_page'         => 1,
			'paged'                  => 1,
			'orderby'                => 'none',
			'no_found_rows'          => true,
			'ignore_sticky_posts'    => true,
			'cache_results'          => false,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'update_menu_item_cache' => false,
			'lazy_load_term_meta'    => false,
			'suppress_filters'       => false,
			self::SCOPE              => $scope,
		);
	}

	/**
	 * Whether the query variables are the ones that were made for this call, as WordPress holds them when it builds the clauses
	 * (it turns the author into the text of its number, adds the "nopaging" variable and writes the list of post types again,
	 * sorted with sort(), as WordPress 7.1.3 does in WP_Query::parse_query()), and nothing was added that changes what the query
	 * is allowed to see (a password, a permission, an offset). The list of post types has to be exactly the given types in that
	 * sorted order: the same texts, each once, nothing added, nothing left out, no other order and no other shape. The sorting
	 * and the variables that only narrow the WHERE are not looked at: a trusted filter may set them.
	 *
	 * The argument of the language scope is not looked at here (see holds()).
	 *
	 * @param array<mixed> $variables The query variables.
	 * @param int          $author_id The author.
	 * @param string[]     $types     The post types.
	 * @param stdClass     $scope     The object that marks the query of this call.
	 */
	public static function variables_hold( array $variables, int $author_id, array $types, stdClass $scope ): bool {
		$expected = array_merge( self::arguments( $author_id, $types, $scope ), array( 'nopaging' => false ) );

		// WordPress writes the author as the text of its number and the list of types sorted; the sorting is left to the filters.
		$expected['author'] = (string) $author_id;

		$sorted = $types;

		sort( $sorted );

		$expected['post_type'] = $sorted;

		unset( $expected['orderby'] );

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
	 * Whether the query variables are the ones that were made for this call (see variables_hold()) and the argument of the language scope is still there: as it was given, or "all" taken out by
	 * Polylang's own post query, or a request language that is gone when the provider says that EVERY post type of the list is not translated (QueryScope::allows(); one that is translated or unknown,
	 * or a mixed list, is a refusal).
	 *
	 * @param array<mixed> $variables      The query variables.
	 * @param int          $author_id      The author.
	 * @param string[]     $types          The post types.
	 * @param stdClass     $scope          The object that marks the query of this call.
	 * @param QueryScope   $language_scope The language scope of this call.
	 */
	private function holds( array $variables, int $author_id, array $types, stdClass $scope, QueryScope $language_scope ): bool {
		return $language_scope->allows( $variables, array_values( $types ) ) && self::variables_hold( $variables, $author_id, $types, $scope );
	}

	/**
	 * The clauses that the request and the complete SELECT are built from, when the clauses of the query are what this class
	 * supports, null when they are not: an array whose projection is exactly the qualified ID of the posts table, whose limit is
	 * exactly "LIMIT 0, 1", whose DISTINCT is empty or the word, and in which every clause is a text. Nothing is changed.
	 *
	 * @param mixed  $pieces What the clause filters gave.
	 * @param string $posts  The name of the posts table.
	 * @return array<string, string>|null The six clauses without the projection, null for any other shape.
	 */
	public static function supported_clauses( mixed $pieces, string $posts ): ?array {
		if ( ! is_array( $pieces ) ) {
			return null;
		}

		$clauses = array();

		foreach ( array_merge( self::CLAUSES, array( 'fields' ) ) as $name ) {
			$value = $pieces[ $name ] ?? '';

			if ( ! is_string( $value ) ) {
				return null;
			}

			$clauses[ $name ] = $value;
		}

		if ( $posts . '.ID' !== $clauses['fields'] || 'LIMIT 0, 1' !== $clauses['limits'] || ( '' !== $clauses['distinct'] && 1 !== preg_match( '/^\s*DISTINCT\s*$/Di', $clauses['distinct'] ) ) ) {
			return null;
		}

		unset( $clauses['fields'] );

		return $clauses;
	}

	/**
	 * The request exactly as WP_Query::get_posts() builds it from the clauses of an "ids" query without a row count: the
	 * "$old_request" of WordPress 7.1.3, with its line breaks, tabs and spaces (two spaces after the word when DISTINCT is
	 * empty), and with GROUP BY and ORDER BY written only when their clause is not empty().
	 *
	 * @param array<string, string> $clauses The six clauses of supported_clauses().
	 * @param string                $posts   The name of the posts table.
	 */
	public static function core_request( array $clauses, string $posts ): string {
		return self::request( $clauses, $posts, $clauses['distinct'], $posts . '.ID' );
	}

	/**
	 * The complete SELECT of the post: the accepted clauses (the DISTINCT as the word or nothing, the JOIN, WHERE, GROUP BY,
	 * ORDER BY and LIMIT as they are) with the 23 core columns of the posts table named and qualified one by one in place of
	 * the ID.
	 *
	 * @param array<string, string> $clauses The six clauses of supported_clauses().
	 * @param string                $posts   The name of the posts table.
	 */
	public static function complete_select( array $clauses, string $posts ): string {
		return self::request( $clauses, $posts, '' === $clauses['distinct'] ? '' : 'DISTINCT', self::projection( $posts ) );
	}

	/**
	 * The projection of the 23 core columns, each named and qualified with the posts table, in the order of the table.
	 *
	 * @param string $posts The name of the posts table.
	 */
	public static function projection( string $posts ): string {
		$columns = array();

		foreach ( self::CORE_COLUMNS as $column ) {
			$columns[] = $posts . '.' . $column;
		}

		return implode( ', ', $columns );
	}

	/**
	 * Refuses what the caller got wrong, with a fixed text.
	 *
	 * @param int          $author_id The author.
	 * @param array<mixed> $types     The post types.
	 * @param int          $budget    The budget.
	 * @throws InvalidArgumentException When one of them, or the database, is not valid.
	 */
	private function check( int $author_id, array $types, int $budget ): void {
		$refusal = $this->refusal( $author_id, $types, $budget );

		if ( null === $refusal ) {
			return;
		}

		$error = new InvalidArgumentException( $refusal );

		throw $error;
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine.
	 *
	 * @param int          $author_id The author.
	 * @param array<mixed> $types     The post types.
	 * @param int          $budget    The budget.
	 */
	private function refusal( int $author_id, array $types, int $budget ): ?string {
		global $wpdb;

		if ( $author_id < 1 ) {
			return self::INVALID_AUTHOR;
		}

		if ( null !== self::shape_refusal( $author_id, $types, 1 ) ) {
			return self::INVALID_TYPES;
		}

		foreach ( $types as $type ) {
			if ( ! post_type_exists( (string) $type ) || ! is_post_type_viewable( (string) $type ) ) {
				return self::INVALID_TYPES;
			}
		}

		if ( $budget < 1 ) {
			return self::INVALID_BUDGET;
		}

		return $wpdb === $this->database ? null : self::INVALID_DATABASE;
	}

	/**
	 * Refuses a site that is not a single one: a multisite network, or a current blog without a positive ID. What is built here
	 * is for one site, and nothing is claimed for a network.
	 *
	 * @throws SourceError QUERY_FAILED when the site is a multisite network or has no positive blog ID.
	 */
	private function single_site(): void {
		if ( is_multisite() || get_current_blog_id() < 1 ) {
			throw SourceError::query_failed();
		}
	}

	/**
	 * The callback of pre_get_posts, at the last priority: turns the hint to warm the cache of the terms of the posts off again for the query of this call. A plugin that translates posts may turn it
	 * on for every query of a translated post type (Polylang does, PLL_Translated_Post::pre_get_posts(), to save one query per post of a menu), and the query of this call must not be refused for it:
	 * the one row is read by PostRows, which never fills a post or a term cache, so the hint has no work to do here.
	 *
	 * This is a bounded behaviour of its own, and it is the ONLY normalisation: the object is recognised by identity (a query that is not this one is returned as it came, nothing else is read or
	 * written), the one variable is update_post_term_cache and the value is the false that the fixed query has, and the callback runs at the last priority of its hook, so a callback of another
	 * plugin that turned the same hint on earlier at the same stage is covered as well (a later change of any other variable, or of this one after this stage, is refused as before). Every other
	 * variable, the clauses, the request, the columns and the budget are checked exactly as without it, and no hook of any plugin is removed or skipped.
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
	 * The callback of posts_clauses_request: checks the variables and the final clauses of the query of this call and keeps the
	 * clauses. A refusal is kept, not thrown (see the class); any other query goes through.
	 *
	 * @param WP_Query             $query          The query of this call.
	 * @param int                  $author_id      The author.
	 * @param string[]             $types          The post types.
	 * @param stdClass             $scope          The object that marks the query of this call.
	 * @param QueryScope           $language_scope The language scope of this call.
	 * @param array<string, mixed> $run            The state of this call.
	 */
	private function clauses_callback( WP_Query $query, int $author_id, array $types, stdClass $scope, QueryScope $language_scope, array &$run ): Closure {
		return function ( mixed $pieces, mixed $current = null ) use ( $query, $author_id, $types, $scope, $language_scope, &$run ): mixed {
			if ( $current !== $query ) {
				return $pieces;
			}

			$clauses = self::supported_clauses( $pieces, $this->database->posts );

			if ( null === $clauses || null !== $run['phase'] || null !== $run['error'] || ! $this->holds( $query->query_vars, $author_id, $types, $scope, $language_scope ) ) {
				$run['error'] = $run['error'] ?? SourceError::query_failed();

				return $pieces;
			}

			$run['clauses'] = $clauses;
			$run['phase']   = 'clauses';

			return $pieces;
		};
	}

	/**
	 * The callback of posts_request: the request of the query of this call has to be the one its clauses build. A refusal is
	 * kept, not thrown; any other query goes through.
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

			if ( null !== $run['error'] || 'clauses' !== $run['phase'] || ! is_array( $clauses ) || self::core_request( $clauses, $this->database->posts ) !== $request ) {
				$run['error'] = $run['error'] ?? SourceError::query_failed();

				return $request;
			}

			$run['request'] = $request;
			$run['phase']   = 'request';

			return $request;
		};
	}

	/**
	 * The callback of posts_pre_query: reads the post of the query of this call with PostRows instead of the SELECT of
	 * WordPress. Nothing that another callback has already decided is accepted: not a short-circuit, not a stage that did not
	 * happen for this object, not a request that is not the validated one, not a query variable that changed since the clauses
	 * were checked. A refusal, and any SourceError of the reader, is kept and the filter answers with an empty list, so that
	 * WordPress sends nothing (see the class). Any other query goes through.
	 *
	 * @param WP_Query             $query          The query of this call.
	 * @param PostRows             $rows           The reader.
	 * @param int                  $author_id      The author.
	 * @param string[]             $types          The post types.
	 * @param stdClass             $scope          The object that marks the query of this call.
	 * @param int                  $budget         The budget.
	 * @param QueryScope           $language_scope The language scope of this call.
	 * @param array<string, mixed> $run            The state of this call.
	 */
	private function read_callback( WP_Query $query, PostRows $rows, int $author_id, array $types, stdClass $scope, int $budget, QueryScope $language_scope, array &$run ): Closure {
		return function ( mixed $posts, mixed $current = null ) use ( $query, $rows, $author_id, $types, $scope, $budget, $language_scope, &$run ): mixed {
			if ( $current !== $query ) {
				return $posts;
			}

			$request = $run['request'];
			$clauses = $run['clauses'];

			if ( null !== $run['error'] || null !== $posts || null !== $run['ids'] || 'request' !== $run['phase'] || ! is_string( $request ) || $request !== $query->request || ! is_array( $clauses ) || ! $this->holds( $query->query_vars, $author_id, $types, $scope, $language_scope ) ) {
				return self::refuse( $query, $run, SourceError::query_failed() );
			}

			$run['phase'] = 'read';

			try {
				$read = $rows->read( self::complete_select( $clauses, $this->database->posts ), 0, 1, $budget );
			} catch ( SourceError $error ) {
				return self::refuse( $query, $run, $error );
			} catch ( InvalidArgumentException ) {
				return self::refuse( $query, $run, SourceError::query_failed() );
			}

			$ids    = $read['scanned_ids'];
			$loaded = $read['posts'];

			if ( count( $ids ) > 1 || count( $loaded ) !== count( $ids ) || ( array() !== $ids && $loaded[0]->ID !== $ids[0] ) ) {
				return self::refuse( $query, $run, SourceError::query_failed() );
			}

			$run['ids']  = $ids;
			$run['post'] = $loaded[0] ?? null;

			return $ids;
		};
	}

	/**
	 * The answer of the filter when the call is refused: keeps the error (the first one stays) and makes sure that WordPress,
	 * which goes on with the empty list, takes its "ids" branch without a cache of results (nothing is written for a refused
	 * call) and without the filters that run on posts. Only the query object of this call is touched.
	 *
	 * @param WP_Query             $query The query of this call.
	 * @param array<string, mixed> $run   The state of this call.
	 * @param SourceError          $error The reason.
	 * @return int[] An empty list.
	 */
	private static function refuse( WP_Query $query, array &$run, SourceError $error ): array {
		$run['error'] = $run['error'] ?? $error;

		$query->query_vars['fields']        = 'ids';
		$query->query_vars['cache_results'] = false;
		$query->query_vars['no_found_rows'] = true;

		return array();
	}

	/**
	 * The answer of a call, after the query has run and the callbacks are gone: raises the error that a callback kept, checks that
	 * the reader was used once and that what WordPress returned is exactly the scanned IDs (no row that was not scanned, nothing
	 * turned into another type), and that the query variables are still the ones of the call.
	 *
	 * @param mixed                $found          What WP_Query::query() returned.
	 * @param WP_Query             $query          The query of this call.
	 * @param array<string, mixed> $run            The state of this call.
	 * @param int                  $author_id      The author.
	 * @param string[]             $types          The post types.
	 * @param stdClass             $scope          The object that marks the query of this call.
	 * @param QueryScope           $language_scope The language scope of this call.
	 * @throws SourceError As the reader or a check of the stages raised it; QUERY_FAILED when the reader was not used, what came back is not the scanned ID or a variable changed.
	 */
	private function answer( mixed $found, WP_Query $query, array $run, int $author_id, array $types, stdClass $scope, QueryScope $language_scope ): ?WP_Post {
		if ( $run['error'] instanceof SourceError ) {
			throw $run['error'];
		}

		$ids  = $run['ids'];
		$post = $run['post'];

		if ( ! is_array( $ids ) || 'read' !== $run['phase'] || $found !== $ids || $query->request !== $run['request'] || ! $this->holds( $query->query_vars, $author_id, $types, $scope, $language_scope ) ) {
			throw SourceError::query_failed();
		}

		if ( array() === $ids ) {
			return null;
		}

		if ( ! $post instanceof WP_Post ) {
			throw SourceError::query_failed();
		}

		return $post;
	}

	/**
	 * The text of a request: the parts of WP_Query::get_posts() with the DISTINCT and the projection that are given.
	 *
	 * @param array<string, string> $clauses  The six clauses of supported_clauses().
	 * @param string                $posts    The name of the posts table.
	 * @param string                $distinct What goes after the word SELECT and its spaces.
	 * @param string                $fields   The projection.
	 */
	private static function request( array $clauses, string $posts, string $distinct, string $fields ): string {
		$groupby = empty( $clauses['groupby'] ) ? '' : 'GROUP BY ' . $clauses['groupby'];
		$orderby = empty( $clauses['orderby'] ) ? '' : 'ORDER BY ' . $clauses['orderby'];

		return 'SELECT  ' . $distinct . ' ' . $fields
			. self::LINE . 'FROM ' . $posts . ' ' . $clauses['join']
			. self::LINE . 'WHERE 1=1 ' . $clauses['where']
			. self::LINE . $groupby
			. self::LINE . $orderby
			. self::LINE . $clauses['limits'];
	}
}
