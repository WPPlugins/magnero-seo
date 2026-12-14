<?php
/**
 * The terms of one taxonomy for the sitemap: the normal WordPress term query, bound to the measured, bounded reader.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\Route;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use MagneroSEO\Infrastructure\WordPress\Multilingual\OperationFrame;
use MagneroSEO\Infrastructure\WordPress\Multilingual\QueryScope;
use stdClass;
use WP_Term;
use WP_Term_Query;
use wpdb;

/**
 * Runs the terms of one taxonomy through the normal WP_Term_Query pipeline of WordPress and hands the loading of the rows to
 * TermRows, which measures the size of every row on the database server before a name or a description reaches PHP. The
 * terms that come back are the queried rows, complete and with the "raw" filter, as a normal query returns them, and nothing
 * is cached for them.
 *
 * Why not simply get_terms(): the query of WordPress finds the term_ids by its own SELECT and then calls
 * _prime_term_caches() for them, which loads every full row, descriptions included, into the cache and into PHP in one read
 * (also with cache_results and update_term_meta_cache off), and a hierarchical query is not limited by SQL at all. The terms
 * are therefore taken by the short-circuit of the query (terms_pre_query), which runs before that.
 *
 * One call builds one WP_Term_Query object, attaches five temporary callbacks and runs query() on it as get_terms() does, and
 * then runs the "get_terms" filter on the result with the arguments get_terms() gives it (the terms, the taxonomies of the
 * query variables, the query variables and the query object). The object is built here, and the wrapper function is not
 * called, because only then does the call know which object is its own: it is what the callbacks and the answer are bound to.
 * The checks of the wrapper that matter (the taxonomy exists) are made before the call; the legacy argument forms and the
 * suppress_filter argument of get_terms() are not supported and not used, so no filter is skipped. Everything else is the
 * normal lifecycle: pre_get_terms, get_terms_args, list_terms_exclusions, get_terms_orderby, get_terms_fields, terms_clauses
 * and the filter of the result all run, so a trusted filter that narrows the terms (a WHERE or JOIN clause, a DISTINCT, a
 * pre_get_terms that excludes a term, a result filter that drops one) keeps working. What differs is limited to that one
 * object. The callbacks:
 *
 *  - pre_get_terms (last priority) is the first filter of the query that has the query object. For the query of this call it
 *    checks the query variables as they are after every earlier callback (and after the filter of the defaults) and fails the
 *    call if they are not the ones that were made, before WordPress has read any of them; the call is then open.
 *  - Between that and the SELECT WordPress may branch on the variables: a child_of or a parent makes it read the term
 *    hierarchy, a childless reads the hierarchy of every taxonomy, an exclude_tree runs a query of its own for the whole branch,
 *    and the hierarchy, when its option is not stored, is built by a query of its own that loads every term and is then written
 *    to the options table. The variables that the callbacks of get_terms_args leave are put into the query object right after
 *    that filter, and no hook that has the query object runs before those branches. The call therefore does not try to tell
 *    the invocation of that filter that is its own from the ones of other queries (the filter has no query object, and a
 *    query that another callback runs in the middle, which may even throw and be caught, makes any count of invocations
 *    wrong). It reads the variables from its own query object instead, which holds what WordPress will act on: while the call
 *    is open, the variables of its query are checked again, from the query object, whenever another query starts
 *    (pre_get_terms of any other query, which is where every query of WordPress that loads terms begins) and whenever the
 *    option with the hierarchy of the taxonomy is about to be read (pre_option_{taxonomy}_children, at the first priority, so
 *    that a read is refused before any other callback counts it). A variable that was changed, the mark that was taken away
 *    included, fails the call there, before a query of the hierarchy or of the branch is sent and before that option is read.
 *  - get_terms_args (last priority) checks the final variables of the invocation that carries the mark of the call (an object
 *    that the variables of this query carry), so that a change that leaves the mark in place is refused before the branches
 *    read it, whatever the hierarchy option holds. An invocation that does not carry the mark (every other query, and this
 *    one when a callback took the mark away) goes through unchanged and is covered by the checks above.
 *  - terms_clauses (last priority) checks the final clauses and gives the keyset condition and the explicit projection (see
 *    below). It does not receive the query object either; a query that does not carry the mark of the call (every unrelated
 *    query, and one that a callback runs in the middle of this one) goes through the callback with its inputs returned as they
 *    came.
 *  - terms_pre_query (last priority) hands the request to TermRows, keeps the term_ids that were scanned and whether the
 *    SELECT has nothing after them, and returns the complete WP_Term list. It is bound to the query object, and it fails the
 *    call, before any SQL of the query runs, when the stages above did not all happen for this object (a mark that was taken
 *    away, say). WordPress then runs no SELECT of its own, primes no cache, loads no description and calls get_term() for no
 *    term (they are objects already).
 *
 * The query is fixed: the taxonomy that was asked for, hide_empty off (the count column of a term is not proof of what is
 * visible, so no row is filtered by it), hierarchical off, no child_of, no parent, no childless, no pad_counts, no object_ids,
 * no meta query, no exclude_tree, all fields, ordered by term_id ascending, the limit that was asked for and no offset, and no
 * cache: cache_results and update_term_meta_cache are off. The query variables that matter are checked at the stages above,
 * and again when the clauses are known and before anything is read; the clauses must be the default ones (the fields
 * "t.term_id", the order clause "ORDER BY t.term_id" with the order "ASC" that WordPress writes after it, the limit exactly
 * "LIMIT <limit>", the taxonomy condition and the core join present, DISTINCT empty or exactly DISTINCT). The WHERE and JOIN
 * strings of the filters are passed on as they are, and the WHERE is put in parentheses before the keyset condition (the term_id
 * is greater than the cursor) is added, as a prepared piece, so that no filter can leave it out. The default field list is
 * replaced by the nine core columns of the term, named and qualified one by one, so that a column that a join or a plugin added
 * can never bring a text that TermRows has not measured. A filter that changes the limit, the order, the fields, a variable
 * that counts, reads the hierarchy or removes the limit (parent, child_of, hierarchical, childless, exclude_tree), a
 * short-circuit that ran before, or the complete request, fails the call (QUERY_FAILED) before a row is read; nothing is
 * clamped, skipped or repaired. Variables that only narrow the WHERE (include, exclude, name, slug, search, term_taxonomy_id,
 * name__like, description__like) are allowed. TermRows still checks the IDs it gets (greater than the cursor, ascending, none
 * repeated, all of the taxonomy), so a clause that lets a repeated, out-of-order or foreign row through fails there
 * (ORDER_BROKEN) and nothing is sorted, repaired or de-duplicated here.
 *
 * What was scanned is decided before the filter of the result runs. That filter may drop terms, and so the terms of the answer
 * can be fewer than the IDs that were scanned, even none: the scanned IDs and the exhausted flag are the raw ones and the
 * cursor can always move on. The terms of the answer must still be WP_Term objects with integer IDs of the requested taxonomy,
 * strictly ascending and all among the scanned IDs, or the call fails (ORDER_BROKEN for an ID that was not scanned, repeated
 * or out of order; QUERY_FAILED for a shape that is not that). The array that comes back may have any keys (array_filter()
 * keeps them), and the answer is the list of its values in the order they have; that is the only thing done to it.
 *
 * Concrete limits, none of them a promise of more:
 *
 *  - The text of the request is rebuilt as WordPress 7.1.3 builds it ("$this->request" of WP_Term_Query::get_terms(), a line
 *    break, three tabs and a space between the parts). A WordPress that builds it with other whitespace makes every call fail
 *    closed until this class is read against that source; no other version is claimed.
 *  - A callback of one of the hooks above that is added at the very last (or, for the option, first) priority after this class
 *    has attached its own, during the query, is not isolated: what it changes is caught by the checks above only where they
 *    look, and this class is not a defence against a hostile hook. A branch of WordPress that neither starts a query nor reads
 *    the hierarchy option of the taxonomy of the call (the read of the hierarchy option of another taxonomy, which a changed
 *    taxonomy list would add, is one bounded read of the options table; the build of that hierarchy is a query and is
 *    refused) is not intercepted either, and the clauses and the request checks still apply to it.
 *  - A callback that allocates memory of its own (pre_get_terms, the filter of the result and the like) is outside what the
 *    budget measures, and the budget is not a promise about the peak memory of PHP or of the whole request.
 *  - The filters get_term and get_{taxonomy} that WordPress runs for every term it builds are not run for the terms of
 *    TermRows (a normal query that primes its terms runs them through get_term()); the terms are the stored rows.
 *  - Whether a term is public, has content, has a canonical address or whose descendants have content is not decided here:
 *    the rows are those of the normal query with hide_empty off, and the eligibility of every one is the business of the code
 *    that reads them. The count column is not used to filter or to prove anything.
 *  - A call is not free of statements: WordPress reads a few options for any query, and TermRows runs two statements.
 *
 * Nothing is kept between two calls and no global query, post, term cache or hook other than the five callbacks is touched;
 * the callbacks are removed, each by its own reference, when the query ends, whatever way it ends (before the filter of the
 * result runs, so that no callback of that filter can meet them).
 */
final class TermQuery {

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
	 * What WP_Term_Query puts between the parts of its request after a line break: three tabs and a space.
	 */
	private const LINE = "\n\t\t\t ";

	/**
	 * The seven clauses of a term query, as WP_Term_Query names them.
	 */
	public const CLAUSES = array(
		'fields',
		'join',
		'where',
		'distinct',
		'orderby',
		'order',
		'limits',
	);

	/**
	 * The nine core columns of a term, each qualified with the alias of its table (t for terms, tt for term taxonomy).
	 */
	public const PROJECTION = 't.term_id, t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.taxonomy, tt.description, tt.parent, tt.count';

	/**
	 * The variables that make WordPress read more than the query says if they are set: the branch of a term, the objects of
	 * a term, a meta query.
	 */
	private const EMPTY_VARIABLES = array(
		'exclude_tree',
		'object_ids',
		'meta_query',
		'meta_key',
		'meta_value',
		'meta_type',
		'meta_compare',
	);

	/**
	 * The fixed text of the refusal of a taxonomy that is not a sitemap taxonomy.
	 */
	private const INVALID_TAXONOMY = 'The taxonomy of the sitemap terms must be a registered, publicly viewable taxonomy.';

	/**
	 * The fixed text of the refusal of a negative cursor.
	 */
	private const INVALID_CURSOR = 'The cursor of the sitemap terms must be a whole number of at least 0.';

	/**
	 * The fixed text of the refusal of a limit outside 1 to 500.
	 */
	private const INVALID_LIMIT = 'The limit of the sitemap terms must be a whole number from 1 to 500.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of the sitemap terms must be a whole number of at least 1.';

	/**
	 * The fixed text of the refusal of a database that is not the one WP_Term_Query asks.
	 */
	private const INVALID_DATABASE = 'The database of the sitemap terms must be the one WordPress queries use.';

	/**
	 * Creates the source.
	 *
	 * @param wpdb                 $database The database of WordPress. It has to be the global one, for that is the one WP_Term_Query asks; TermRows reads through it too.
	 * @param LanguageService|null $language The multilingual layer, null for none: then the query is exactly the one it always was. With a provider in use the query (and the filter of its result) takes the scope of the stored choice (see QueryScope) for as long as it runs.
	 * @param OperationFrame|null  $frame    The language of the operation (see OperationFrame), null for none: then the scope is read from the service by each call, as before. An inactive frame makes the query unscoped without asking the layer; an active one is verified before the query and again after each of the two runs of the scope (the query and the filter of its result), and a frame that is unstable, has no service or no longer holds fails the call closed (SourceError QUERY_FAILED) before any query.
	 */
	public function __construct( private readonly wpdb $database, private readonly ?LanguageService $language = null, private readonly ?OperationFrame $frame = null ) {
	}

	/**
	 * Reads the next terms of one taxonomy: the longest ascending prefix of the terms after the cursor that TermRows finds
	 * within the budget, at most $limit of them, through the normal query of WordPress.
	 *
	 * Returns the IDs that were scanned (every row of the prefix, in the order of the SELECT, before the filter of the result),
	 * the terms that are left after that filter (a subset of the scanned ones, in the same order, possibly none) and whether the
	 * SELECT has nothing after the scanned rows. An empty answer that is the end has no scanned ID. A cursor of the largest
	 * integer is such an answer, and nothing is asked of WordPress or the database for it.
	 *
	 * @param string $taxonomy The taxonomy: a registered, publicly viewable taxonomy, written as Route::is_subtype() wants a subtype.
	 * @param int    $after_id The last term_id that was scanned before this call, at least 0; the rows are the ones after it.
	 * @param int    $limit    The most rows to scan, 1 to 500.
	 * @param int    $budget   The most raw bytes the scanned rows may take, at least 1, as TermRows counts them.
	 * @return array{scanned_ids: int[], terms: WP_Term[], exhausted: bool}
	 * @throws InvalidArgumentException When the taxonomy, the cursor, the limit, the budget or the database is not valid; checked in that order, before any query, hook or statement.
	 * @throws SourceError QUERY_FAILED when the query is not the one this class supports (a changed order, limit, field list, query variable or request, an earlier short-circuit, a missing mark) or the terms that come back are not a valid list of them; ORDER_BROKEN and MEMORY_BUDGET as TermRows raises them, and ORDER_BROKEN for terms that are not among the scanned ones. Whatever a callback of another plugin throws reaches the caller as it is.
	 */
	public function terms( string $taxonomy, int $after_id, int $limit, int $budget ): array {
		$this->check( $taxonomy, $after_id, $limit, $budget );

		if ( PHP_INT_MAX === $after_id ) {
			// No identifier is greater than the largest integer, so there is nothing to ask.
			return self::result( array(), array(), true );
		}

		$cursor = $this->cursor( $after_id );

		// The scope of the language layer, only now: the arguments, the limit, the cursor and the largest integer were judged before, so a call that is refused or answered without a query asks the layer nothing.
		$language_scope = new QueryScope( $this->language, $this->frame );
		$lang           = $language_scope->args();
		$scope          = new stdClass();
		$query          = new WP_Term_Query();

		$run = array(
			'phase'     => null,
			'clauses'   => null,
			'ids'       => null,
			'exhausted' => false,
		);

		$guard = $this->guard_callback( $query, $scope, $taxonomy, $limit, $lang, $run );

		// Hook name, callback, accepted arguments and priority: the filter of the option is the first of its hook, the others the last.
		$hooks = array(
			array( 'pre_get_terms', $this->early_callback( $query, $scope, $taxonomy, $limit, $lang, $guard, $run ), 1, self::LATE ),
			array( 'pre_option_' . $taxonomy . '_children', $guard, 1, PHP_INT_MIN ),
			array( 'get_terms_args', $this->arguments_callback( $scope, $taxonomy, $limit, $lang, $run ), 2, self::LATE ),
			array( 'terms_clauses', $this->clauses_callback( $scope, $taxonomy, $limit, $cursor, $lang, $run ), 3, self::LATE ),
			array( 'terms_pre_query', $this->read_callback( $query, new TermRows( $this->database ), $scope, $taxonomy, $after_id, $limit, $budget, $lang, $run ), 2, self::LATE ),
		);

		$added = array();
		$found = null;

		try {
			foreach ( $hooks as $hook ) {
				add_filter( $hook[0], $hook[1], $hook[3], $hook[2] );

				$added[] = $hook;
			}

			// The scope is open for the length of this one query only; the argument of the scope is an added variable, the others are the fixed ones.
			$found = $language_scope->run( static fn (): mixed => $query->query( self::arguments( $taxonomy, $limit, $scope ) + $lang ) );
		} finally {
			foreach ( $added as $hook ) {
				remove_filter( $hook[0], $hook[1], $hook[3] );
			}
		}

		// The filter of get_terms() in wp-includes/taxonomy.php, with the same four arguments from the same object; a result that is not an array (a count) is not filtered there and is refused by answer(). It runs in the scope of the
		// query as well (a provider that filters the result by the language of the request would otherwise take the terms of the other languages out of an all-languages answer), after the callbacks of this call were removed.
		$filtered = $language_scope->run(
			static function () use ( $found, $query ): mixed {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- get_terms is the WordPress core result filter of get_terms(); it keeps its core name and the same four arguments, so its name must not be prefixed.
				return is_array( $found ) ? apply_filters( 'get_terms', $found, $query->query_vars['taxonomy'] ?? null, $query->query_vars, $query ) : $found;
			}
		);

		return $this->answer( $filtered, $run, $taxonomy );
	}

	/**
	 * The query variables of the query of one call, which are the same for every call of the same taxonomy and limit. The
	 * parent is not set, and the other variables of WordPress are left at their defaults.
	 *
	 * @param string   $taxonomy The taxonomy.
	 * @param int      $limit    The limit.
	 * @param stdClass $scope    The object that marks the query of this call.
	 * @return array<string, mixed>
	 */
	public static function arguments( string $taxonomy, int $limit, stdClass $scope ): array {
		return array(
			'taxonomy'               => array( $taxonomy ),
			'orderby'                => 'term_id',
			'order'                  => 'ASC',
			'hide_empty'             => false,
			'hierarchical'           => false,
			'child_of'               => 0,
			'childless'              => false,
			'pad_counts'             => false,
			'get'                    => '',
			'number'                 => $limit,
			'offset'                 => 0,
			'fields'                 => 'all',
			'cache_results'          => false,
			'update_term_meta_cache' => false,
			self::SCOPE              => $scope,
		);
	}

	/**
	 * Whether the query variables are the ones that were made for this call and nothing was changed that changes what the
	 * query is allowed to read: the keys that were set have their values (the same types), the parent is still unset, the
	 * branch, the objects and the meta query are still empty, and the mark is still the object of this call. The variables
	 * that only narrow the WHERE are not looked at.
	 *
	 * The arguments of the language scope (none without a layer in use) have to be there exactly as they were given: Polylang does not take its argument out of a term query (it reads "lang" and
	 * treats "all" as no filter), so nothing that is missing or changed is accepted (see QueryScope::holds()).
	 *
	 * @param array<mixed>          $variables The query variables, as WordPress holds them once the query is parsed.
	 * @param string                $taxonomy  The taxonomy.
	 * @param int                   $limit     The limit.
	 * @param stdClass              $scope     The object that marks the query of this call.
	 * @param array<string, string> $lang      The arguments of the language scope, empty for none.
	 */
	public static function variables_hold( array $variables, string $taxonomy, int $limit, stdClass $scope, array $lang = array() ): bool {
		if ( ! QueryScope::holds( $variables, $lang ) ) {
			return false;
		}

		foreach ( self::arguments( $taxonomy, $limit, $scope ) as $name => $value ) {
			if ( ! array_key_exists( $name, $variables ) || $value !== $variables[ $name ] ) {
				return false;
			}
		}

		if ( ! array_key_exists( 'parent', $variables ) || '' !== $variables['parent'] ) {
			return false;
		}

		foreach ( self::EMPTY_VARIABLES as $name ) {
			if ( ! empty( $variables[ $name ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The seven clauses as strings when the clauses of a term query are what this class supports, null when they are not.
	 * Nothing is added to them: the keyset condition and the projection are the business of the callback.
	 *
	 * @param mixed  $pieces        What the clause filters gave.
	 * @param string $taxonomy      The taxonomy.
	 * @param string $term_taxonomy The name of the term taxonomy table, as the join of WordPress writes it.
	 * @param int    $limit         The limit.
	 * @return array<string, string>|null
	 */
	public static function supported_clauses( mixed $pieces, string $taxonomy, string $term_taxonomy, int $limit ): ?array {
		if ( ! is_array( $pieces ) ) {
			return null;
		}

		$clauses = array();

		foreach ( self::CLAUSES as $name ) {
			$value = $pieces[ $name ] ?? '';

			if ( ! is_string( $value ) ) {
				return null;
			}

			$clauses[ $name ] = $value;
		}

		$join  = ' INNER JOIN ' . $term_taxonomy . ' AS tt ON t.term_id = tt.term_id';
		$exact = 't.term_id' === $clauses['fields'] && 'ORDER BY t.term_id' === $clauses['orderby'] && 'ASC' === $clauses['order'] && 'LIMIT ' . $limit === $clauses['limits'];
		$shape = in_array( $clauses['distinct'], array( '', 'DISTINCT' ), true ) && str_contains( $clauses['join'], $join ) && str_contains( $clauses['where'], "tt.taxonomy IN ('" . $taxonomy . "')" );

		return $exact && $shape ? $clauses : null;
	}

	/**
	 * The complete request exactly as WP_Term_Query::get_terms() builds it from its clauses: "$this->request" of WordPress
	 * 7.1.3, with its line breaks, tabs and spaces. The orderby clause already carries the words "ORDER BY" (WordPress puts
	 * them in front of the column before the clauses filter runs) and the order follows it. The WHERE and the ORDER BY are
	 * written only when their clause is not empty; the clauses of a supported query are never empty there.
	 *
	 * @param array<string, string> $clauses The seven clauses.
	 * @param string                $terms   The name of the terms table.
	 */
	public static function core_request( array $clauses, string $terms ): string {
		$where   = '' === $clauses['where'] ? '' : 'WHERE ' . $clauses['where'];
		$orderby = '' === $clauses['orderby'] ? '' : $clauses['orderby'] . ' ' . $clauses['order'];

		return 'SELECT ' . $clauses['distinct'] . ' ' . $clauses['fields']
			. self::LINE . 'FROM ' . $terms . ' AS t ' . $clauses['join']
			. self::LINE . $where
			. self::LINE . $orderby
			. self::LINE . $clauses['limits'];
	}

	/**
	 * Refuses what the caller got wrong, with a fixed text.
	 *
	 * @param string $taxonomy The taxonomy.
	 * @param int    $after_id The cursor.
	 * @param int    $limit    The limit.
	 * @param int    $budget   The budget.
	 * @throws InvalidArgumentException When one of them, or the database, is not valid.
	 */
	private function check( string $taxonomy, int $after_id, int $limit, int $budget ): void {
		$refusal = $this->refusal( $taxonomy, $after_id, $limit, $budget );

		if ( null === $refusal ) {
			return;
		}

		$error = new InvalidArgumentException( $refusal );

		throw $error;
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine.
	 *
	 * @param string $taxonomy The taxonomy.
	 * @param int    $after_id The cursor.
	 * @param int    $limit    The limit.
	 * @param int    $budget   The budget.
	 */
	private function refusal( string $taxonomy, int $after_id, int $limit, int $budget ): ?string {
		global $wpdb;

		if ( ! Route::is_subtype( $taxonomy ) || ! taxonomy_exists( $taxonomy ) || ! is_taxonomy_viewable( $taxonomy ) ) {
			return self::INVALID_TAXONOMY;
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
	 * The keyset condition: a piece of WHERE that keeps the terms after the cursor, with the cursor as a prepared number.
	 *
	 * @param int $after_id The cursor.
	 * @throws SourceError QUERY_FAILED when the database does not give a statement back.
	 */
	private function cursor( int $after_id ): string {
		$condition = $this->database->prepare( ' AND t.term_id > %d', $after_id );

		if ( ! is_string( $condition ) ) {
			throw SourceError::query_failed();
		}

		return $condition;
	}

	/**
	 * The guard of an open call: fails the call when the variables that its own query object holds are not the ones that were
	 * made. Used where WordPress is about to do something that the variables may have turned into more than the call allows
	 * (another query starts, the hierarchy option is read); a callback of a filter, it returns its first argument as it is.
	 *
	 * @param WP_Term_Query         $query    The query of this call.
	 * @param stdClass              $scope    The object that marks the query of this call.
	 * @param string                $taxonomy The taxonomy.
	 * @param int                   $limit    The limit.
	 * @param array<string, string> $lang     The arguments of the language scope, empty for none.
	 * @param array<string, mixed>  $run      The state of this call.
	 */
	private function guard_callback( WP_Term_Query $query, stdClass $scope, string $taxonomy, int $limit, array $lang, array &$run ): Closure {
		return function ( mixed $value = null ) use ( $query, $scope, $taxonomy, $limit, $lang, &$run ): mixed {
			if ( in_array( $run['phase'], array( 'open', 'request' ), true ) && ! self::variables_hold( $query->query_vars, $taxonomy, $limit, $scope, $lang ) ) {
				throw SourceError::query_failed();
			}

			return $value;
		};
	}

	/**
	 * The callback of pre_get_terms: for the query of this call, checks the query variables before WordPress reads any of them
	 * and opens the call; for any other query, which starts while the call is open, runs the guard.
	 *
	 * @param WP_Term_Query         $query    The query of this call.
	 * @param stdClass              $scope    The object that marks the query of this call.
	 * @param string                $taxonomy The taxonomy.
	 * @param int                   $limit    The limit.
	 * @param array<string, string> $lang     The arguments of the language scope, empty for none.
	 * @param Closure               $guard    The guard of an open call.
	 * @param array<string, mixed>  $run      The state of this call.
	 */
	private function early_callback( WP_Term_Query $query, stdClass $scope, string $taxonomy, int $limit, array $lang, Closure $guard, array &$run ): Closure {
		return function ( mixed $current = null ) use ( $query, $scope, $taxonomy, $limit, $lang, $guard, &$run ): void {
			if ( $current !== $query ) {
				$guard();

				return;
			}

			if ( null !== $run['phase'] || ! self::variables_hold( $query->query_vars, $taxonomy, $limit, $scope, $lang ) ) {
				throw SourceError::query_failed();
			}

			$run['phase'] = 'open';
		};
	}

	/**
	 * The callback of get_terms_args: the last filter before the variables are put into the query object. The invocation that
	 * carries the mark of this call must carry exactly the variables that were made, or the call fails before WordPress branches
	 * on one of them; any other invocation is given back as it came (the guard covers a call whose mark was taken away).
	 *
	 * @param stdClass              $scope    The object that marks the query of this call.
	 * @param string                $taxonomy The taxonomy.
	 * @param int                   $limit    The limit.
	 * @param array<string, string> $lang     The arguments of the language scope, empty for none.
	 * @param array<string, mixed>  $run      The state of this call.
	 */
	private function arguments_callback( stdClass $scope, string $taxonomy, int $limit, array $lang, array &$run ): Closure {
		return function ( mixed $variables, mixed $taxonomies = null ) use ( $scope, $taxonomy, $limit, $lang, &$run ): mixed {
			if ( ! is_array( $variables ) || ( $variables[ self::SCOPE ] ?? null ) !== $scope ) {
				return $variables;
			}

			if ( 'open' !== $run['phase'] || array( $taxonomy ) !== $taxonomies || ! self::variables_hold( $variables, $taxonomy, $limit, $scope, $lang ) ) {
				throw SourceError::query_failed();
			}

			return $variables;
		};
	}

	/**
	 * The callback of terms_clauses: checks the final clauses of the query that carries the mark of this call and gives it the
	 * keyset condition and the explicit projection of the core columns. The clauses it gave are kept for the request. Any other
	 * query is given back as it came.
	 *
	 * @param stdClass              $scope    The object that marks the query of this call.
	 * @param string                $taxonomy The taxonomy.
	 * @param int                   $limit    The limit.
	 * @param string                $cursor   The keyset condition.
	 * @param array<string, string> $lang     The arguments of the language scope, empty for none.
	 * @param array<string, mixed>  $run      The state of this call.
	 */
	private function clauses_callback( stdClass $scope, string $taxonomy, int $limit, string $cursor, array $lang, array &$run ): Closure {
		return function ( mixed $pieces, mixed $taxonomies = null, mixed $variables = null ) use ( $scope, $taxonomy, $limit, $cursor, $lang, &$run ): mixed {
			if ( ! is_array( $variables ) || ( $variables[ self::SCOPE ] ?? null ) !== $scope ) {
				return $pieces;
			}

			$clauses = self::supported_clauses( $pieces, $taxonomy, $this->database->term_taxonomy, $limit );

			if ( null === $clauses || 'open' !== $run['phase'] || array( $taxonomy ) !== $taxonomies || ! self::variables_hold( $variables, $taxonomy, $limit, $scope, $lang ) ) {
				throw SourceError::query_failed();
			}

			// The filters of other code have been through the WHERE; it is closed in parentheses so that the keyset condition applies to all of it.
			$clauses['where']  = '( ' . $clauses['where'] . ' )' . $cursor;
			$clauses['fields'] = self::PROJECTION;
			$run['clauses']    = $clauses;
			$run['phase']      = 'request';

			return array_merge( (array) $pieces, $clauses );
		};
	}

	/**
	 * The callback of terms_pre_query: reads the terms of the query of this call with TermRows instead of the SELECT of
	 * WordPress. Nothing that another callback has already decided is accepted: not a short-circuit, not clauses that this
	 * class never checked (the mark was taken away), not a request that is not the checked one, not a query variable that
	 * changed since the clauses were checked.
	 *
	 * @param WP_Term_Query         $query    The query of this call.
	 * @param TermRows              $rows     The reader.
	 * @param stdClass              $scope    The object that marks the query of this call.
	 * @param string                $taxonomy The taxonomy.
	 * @param int                   $after_id The cursor.
	 * @param int                   $limit    The limit.
	 * @param int                   $budget   The budget.
	 * @param array<string, string> $lang     The arguments of the language scope, empty for none.
	 * @param array<string, mixed>  $run      The state of this call.
	 */
	private function read_callback( WP_Term_Query $query, TermRows $rows, stdClass $scope, string $taxonomy, int $after_id, int $limit, int $budget, array $lang, array &$run ): Closure {
		return function ( mixed $terms, mixed $current = null ) use ( $query, $rows, $scope, $taxonomy, $after_id, $limit, $budget, $lang, &$run ): mixed {
			if ( $current !== $query ) {
				return $terms;
			}

			$clauses = $run['clauses'];

			if ( null !== $terms || null !== $run['ids'] || 'request' !== $run['phase'] || ! is_array( $clauses ) || ! is_string( $query->request ) || self::core_request( $clauses, $this->database->terms ) !== $query->request || ! self::variables_hold( $query->query_vars, $taxonomy, $limit, $scope, $lang ) ) {
				throw SourceError::query_failed();
			}

			$run['phase'] = 'read';

			$read = $rows->read( $query->request, $taxonomy, $after_id, $limit, $budget );

			$run['ids']       = $read['scanned_ids'];
			$run['exhausted'] = $read['exhausted'];

			return $read['terms'];
		};
	}

	/**
	 * The answer of a call, after the query and the filter of the result have run: checks that the reader was used once and
	 * that the terms that the filter returned are a valid choice among the scanned rows.
	 *
	 * @param mixed                $filtered What the "get_terms" filter returned.
	 * @param array<string, mixed> $run      The state of this call.
	 * @param string               $taxonomy The taxonomy.
	 * @return array{scanned_ids: int[], terms: WP_Term[], exhausted: bool}
	 * @throws SourceError QUERY_FAILED when the reader was not used, or what came back is not an array of WP_Term objects with integer IDs of the taxonomy; ORDER_BROKEN when an ID was not scanned, is repeated or is out of order.
	 */
	private function answer( mixed $filtered, array $run, string $taxonomy ): array {
		$ids = $run['ids'];

		if ( ! is_array( $ids ) || ! is_bool( $run['exhausted'] ) || ! is_array( $filtered ) ) {
			throw SourceError::query_failed();
		}

		$scanned = array_flip( $ids );
		$last    = 0;
		$terms   = array();

		foreach ( $filtered as $term ) {
			if ( ! $term instanceof WP_Term || ! is_int( $term->term_id ) || $taxonomy !== $term->taxonomy ) {
				throw SourceError::query_failed();
			}

			if ( ! isset( $scanned[ $term->term_id ] ) || $term->term_id <= $last ) {
				throw SourceError::order_broken();
			}

			$last    = $term->term_id;
			$terms[] = $term;
		}

		return self::result( $ids, $terms, $run['exhausted'] );
	}

	/**
	 * The answer of terms().
	 *
	 * @param int[]     $ids       The scanned IDs.
	 * @param WP_Term[] $terms     The terms that are left.
	 * @param bool      $exhausted Whether the SELECT has nothing after the scanned rows.
	 * @return array{scanned_ids: int[], terms: WP_Term[], exhausted: bool}
	 */
	private static function result( array $ids, array $terms, bool $exhausted ): array {
		return array(
			'scanned_ids' => $ids,
			'terms'       => $terms,
			'exhausted'   => $exhausted,
		);
	}
}
