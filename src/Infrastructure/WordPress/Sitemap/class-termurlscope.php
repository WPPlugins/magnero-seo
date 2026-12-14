<?php
/**
 * A scope in which get_term_link() builds the address of one term with its normal hooks, while the full rows of the ancestors
 * it asks for come only from measured, bounded reads.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use WP_Term;
use wpdb;

/**
 * The address of a term of a taxonomy whose permalinks are hierarchical (the rewrite argument "hierarchical") contains the
 * slugs of all its ancestors. WordPress builds it by get_term_link(): get_ancestors() walks the parents with get_term() (the
 * term itself first, then each parent), and get_term_link() then calls get_term() for every ancestor again. Each get_term() of
 * a term that is not in the "terms" object cache reads the FULL row of the term (SELECT t.*, tt.*, the description included,
 * which has no length limit) and every row that shares the term ID; run cold for a whole sitemap this is an unbounded read
 * the product's budgets do not see.
 *
 * What this scope does, and nothing else: while run() executes the body, the real hooks and the real functions run as always
 * (pre_term_link, get_term, get_{taxonomy}, get_ancestors, tag_link or category_link, term_link all see the values they would
 * see), and the rows get_term() is about to need are lent to the cold "terms" cache for the duration of the call, each one a
 * complete raw term that was measured:
 *
 *  - The term itself is the raw term the caller holds (it was measured by the reader that made it). Before it is lent, a small
 *    statement (term_taxonomy_id and taxonomy of at most two rows of the term taxonomy table, no name, no description) proves
 *    that it is the one actual row of its ID: exactly one row has this ID and its term_taxonomy_id and taxonomy are the held
 *    term's. An ID that is shared between taxonomies (a legacy store), no row, or another identity is refused with the fixed
 *    SourceError ORDER_BROKEN: no cache semantic is invented for it.
 *  - A parent is read by TermRows with an explicit SELECT of the nine core columns, filtered by the taxonomy and the ID, within
 *    what is left of the budget (the raw size as TermRows counts it: the text columns and a fixed share per row, with its own
 *    guard in the second statement against a row that grew after it was measured), proved the same way, and then lent. The
 *    budget is for ONE call of run(): all the ancestors that call has to read together. A parent that does not fit is the
 *    fixed SourceError MEMORY_BUDGET (and exceeded() says so afterwards); it is never skipped, shortened or left for core to read.
 *  - The terms are kept ahead of core: a parent is lent BEFORE core's next full-row lookup. Core reads the parent of the term
 *    that get_term() returns, after "get_term" and "get_{taxonomy}" (the last filter of get_term()) have run, and a callback of
 *    those filters may have changed that parent (or the parent's own parent, and so on, or put another term in place of the
 *    term). The filter "get_term" runs for every term core looks up, so an observer at the very first priority of "get_term"
 *    notes whether the call is one of this scope's (the term that is looked up is the term itself or a term of the chain this scope
 *    already knows, of this taxonomy), and an observer at the very last priority of "get_{taxonomy}", the last filter of the same
 *    get_term() call, takes what that call is about to return, whatever it is (the term as every earlier callback left it, another
 *    term, a WP_Error), and lends the row of the parent core will look up next before it returns. The filter "get_ancestors"
 *    runs after the walk and before get_term_link() looks every ancestor up again; an observer at its last priority takes the
 *    final list of IDs (a callback may have added some) and lends the rows of all that are not known yet. Calls that are not
 *    part of the chain (another term, another taxonomy, a lookup that a callback makes) are not followed, not charged to the
 *    budget and not failed: nothing is read for them.
 *  - The two observers of one get_term() call are paired by the depth of the PHP call stack, counted as the number of live frames of
 *    the function get_term() (debug_backtrace() without arguments, at most TRACE_LIMIT frames), and not by the hook stack
 *    of WordPress ($wp_current_filter, which core does not pop when a callback throws: a get_term() that a callback runs inside
 *    the walk, throws and catches shifts every later depth by one and hands the note of one call to another) and not by counting
 *    invocations. The PHP stack unwinds when an exception is caught, so the first and the second observer of the same get_term()
 *    call are at the same depth, a nested call (a callback that looks up another term, owned or not) is deeper and pairs its own,
 *    and a note that an interrupted call left behind is overwritten by the next call at its depth and consumed only by the second
 *    observer of a call whose first observer has just written it. A stack that hits the limit cannot be counted: the call fails
 *    with QUERY_FAILED (fixed) instead of being guessed. The depth is public runtime state; no Reflection, no private state of
 *    core and no argument of a frame is used.
 *  - Nothing that is already warm is changed: a term that is in the cache when it is needed stays as it is (if it is of this
 *    taxonomy, core uses it and no row is read, and it joins the chain); a cached entry that is not an object of this
 *    taxonomy would make core read the row from the database (core ignores a cached entry of another taxonomy), so the
 *    scope fails with QUERY_FAILED instead of altering it. A cache that refuses the addition (wp_suspend_cache_addition(), a
 *    driver that says no) fails the same way, before core can read the row, with nothing left behind.
 *  - When run() ends, whatever way (a callback that throws included), the three callbacks are removed, each by its own
 *    reference, and every entry this scope added is removed again, but only if the cache still holds exactly what was added: a
 *    term object whose properties are, in the same order, the same values of the same types (compared as values, because
 *    the object cache clones what it stores). An entry that another callback replaced with something that differs is left
 *    alone. A replacement that is identical to what was added cannot be told from it and is removed with it; that costs one
 *    read of the row by core later.
 *
 * A taxonomy whose permalinks are not hierarchical (or that has no rewrite at all) needs no row but the term it is given:
 * core makes no get_term() call, so run() just runs the body, installing and lending nothing.
 *
 * Malformed answers fail closed, as fixed SourceErrors, never as a silent omission and never as unbounded work: a parent that
 * is not a whole number, an ancestor that is not a positive whole number, an ID that is not a row of this taxonomy, a walk
 * that returns another kind of object that carries a parent. Not followed, and so read by core as it always reads: a lookup that a callback of the very first priority of "get_term"
 * that was added before this scope's observer makes of a term of the chain (it runs before the note is made), and the parent that
 * a callback of "get_{taxonomy}" at the very last priority, added after this scope's, puts in place of what the call returns. What this scope cannot read is outside it: the budget bounds the
 * rows THIS scope loads, not what a callback of get_term, get_ancestors, pre_term_link or term_link allocates or reads of its own
 * (a callback that reads a term that is not part of the chain, or that reads one before the first observer runs, reads it as
 * WordPress does), not the ordinary reads core does for any request, and not the peak memory of PHP. A persistent object cache
 * that stores a lent term serializes its full row, description included, which the budget does not count. No object cache driver,
 * WordPress version other than 7.1.3 or memory limit is claimed.
 *
 * No Reflection and no private state of core is used, no cache group is flushed, no filter is removed or reordered, no taxonomy
 * object or rewrite rule is changed, and no partial object is made: every term lent is a complete raw term.
 */
final class TermUrlScope {

	/**
	 * The most frames of the PHP stack that are read to find the depth of a get_term() call; a stack of this many frames or more cannot
	 * be counted and fails the call.
	 */
	private const TRACE_LIMIT = 256;

	/**
	 * The fixed text of the refusal of a term that is not a complete raw term.
	 */
	private const INVALID_TERM = 'The term of a term URL scope must be a complete raw term with positive IDs.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of a term URL scope must be a whole number of at least 1.';

	/**
	 * The terms the walk of the current run knows, by ID: the term itself, the parents this scope lent and the ones that were warm.
	 *
	 * @var array<int, true>
	 */
	private array $chain = array();

	/**
	 * The properties of what this scope added to the cache in the current run, by ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $lent = array();

	/**
	 * The notes of the first observer, by depth of the PHP stack in frames of get_term(): the ID of the term of the call when it is one
	 * of the chain, 0 when it is not.
	 *
	 * @var array<int, int>
	 */
	private array $notes = array();

	/**
	 * What is left of the budget in the current run.
	 *
	 * @var int
	 */
	private int $left = 0;

	/**
	 * Whether the last run failed because a parent did not fit the budget.
	 *
	 * @var bool
	 */
	private bool $exceeded = false;

	/**
	 * Creates the scope; use prepare().
	 *
	 * @param wpdb    $database The database the rows and the identity of a term are read with.
	 * @param WP_Term $term     The complete raw term whose address is built.
	 * @param int     $budget   The most raw bytes the rows of the parents of one run may take.
	 */
	private function __construct(
		private readonly wpdb $database,
		private readonly WP_Term $term,
		private readonly int $budget,
	) {
	}

	/**
	 * Makes the scope of one term. Nothing is read, hooked or cached.
	 *
	 * @param wpdb    $database The database of WordPress.
	 * @param WP_Term $term     The term: complete and raw (as WP_Term_Query or TermRows return it), with positive integer IDs.
	 * @param int     $budget   The most raw bytes the rows of the parents that one run() has to read may take, at least 1.
	 * @return self The scope.
	 * @throws InvalidArgumentException When the term is not complete and raw or the budget is below 1; checked in that order.
	 */
	public static function prepare( wpdb $database, WP_Term $term, int $budget ): self {
		$refusal = self::refusal( $term, $budget );

		if ( null !== $refusal ) {
			$error = new InvalidArgumentException( $refusal );

			throw $error;
		}

		return new self( $database, $term, $budget );
	}

	/**
	 * Whether the last run() failed with MEMORY_BUDGET because a parent did not fit the budget (and not for another reason).
	 */
	public function exceeded(): bool {
		return $this->exceeded;
	}

	/**
	 * Runs the body with the observers installed and the rows of the walk lent, and removes everything again whatever way the
	 * body ends.
	 *
	 * @param callable $body The code that builds the address (get_term_link() and what is built on it); what it returns is not used (it keeps its results itself).
	 * @throws SourceError MEMORY_BUDGET when a parent does not fit what is left of the budget; ORDER_BROKEN when an ID is not a row of this taxonomy or is not the one actual row of its ID; QUERY_FAILED when a database statement fails, the cache will not hold a row or an object of another taxonomy sits where a row is needed, or a parent or ancestor list is malformed.
	 */
	public function run( callable $body ): void {
		$this->exceeded = false;

		$taxonomy = get_taxonomy( $this->term->taxonomy );

		if ( false === $taxonomy || empty( $taxonomy->rewrite['hierarchical'] ) ) {
			$body();

			return;
		}

		$this->chain = array();
		$this->lent  = array();
		$this->notes = array();
		$this->left  = $this->budget;

		$noting = $this->noting();
		$taking = $this->taking();
		$listed = $this->listing();
		$hook   = 'get_' . $this->term->taxonomy;

		try {
			$this->admit( $this->term->term_id, $this->term );

			add_filter( 'get_term', $noting, PHP_INT_MIN, 2 );
			add_filter( $hook, $taking, PHP_INT_MAX, 2 );
			add_filter( 'get_ancestors', $listed, PHP_INT_MAX, 4 );

			$body();
		} finally {
			remove_filter( 'get_term', $noting, PHP_INT_MIN );
			remove_filter( $hook, $taking, PHP_INT_MAX );
			remove_filter( 'get_ancestors', $listed, PHP_INT_MAX );

			$this->release();
		}
	}

	/**
	 * The bytes a row costs against the budget, as TermRows counts them: the four text columns and a fixed share per row, a
	 * pure function.
	 *
	 * @param string $name        The name.
	 * @param string $slug        The slug.
	 * @param string $taxonomy    The taxonomy.
	 * @param string $description The description.
	 */
	public static function cost( string $name, string $slug, string $taxonomy, string $description ): int {
		return TermRows::ROW_OVERHEAD + strlen( $name ) + strlen( $slug ) + strlen( $taxonomy ) + strlen( $description );
	}

	/**
	 * The parent that core asks for next after it looked up a term, a pure function. Core stops the walk when the term it
	 * got back has an empty parent (and for a WP_Error, a non-object and an object without a parent that is the same), and
	 * otherwise looks up that parent.
	 *
	 * @param mixed $term What get_term() is about to return.
	 * @return int|null 0 when the walk ends here, the ID of the parent when core looks it up next, null when the parent is not a positive whole number.
	 */
	public static function next_parent( mixed $term ): ?int {
		if ( ! is_object( $term ) ) {
			return 0;
		}

		$parent = $term->parent ?? 0;

		if ( empty( $parent ) ) {
			return 0;
		}

		return is_int( $parent ) && $parent > 0 ? $parent : null;
	}

	/**
	 * The IDs of a list of ancestors as core uses them, a pure function: a list of positive whole numbers (the keys are not
	 * looked at, core only iterates the values).
	 *
	 * @param mixed $found What get_ancestors() is about to return.
	 * @return int[]|null The IDs in the order given, null when it is not an array of positive whole numbers.
	 */
	public static function ancestor_ids( mixed $found ): ?array {
		if ( ! is_array( $found ) ) {
			return null;
		}

		$ids = array();

		foreach ( $found as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				return null;
			}

			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine.
	 *
	 * @param WP_Term $term   The term.
	 * @param int     $budget The budget.
	 */
	private static function refusal( WP_Term $term, int $budget ): ?string {
		if ( ! self::complete( $term ) ) {
			return self::INVALID_TERM;
		}

		return $budget < 1 ? self::INVALID_BUDGET : null;
	}

	/**
	 * Whether the term has the shape of a complete raw term of a term query: whole number IDs, texts for the taxonomy, the name,
	 * the slug and the description, a whole number parent and the "raw" filter.
	 *
	 * @param WP_Term $term The term.
	 */
	private static function complete( WP_Term $term ): bool {
		return is_int( $term->term_id )
			&& $term->term_id > 0
			&& is_int( $term->term_taxonomy_id )
			&& $term->term_taxonomy_id > 0
			&& is_string( $term->taxonomy )
			&& '' !== $term->taxonomy
			&& is_string( $term->name )
			&& is_string( $term->slug )
			&& is_string( $term->description )
			&& is_int( $term->parent )
			&& 'raw' === $term->filter;
	}

	/**
	 * The first observer, at the first priority of "get_term": notes, at the depth of this get_term() call, whether the term that is
	 * looked up is one of the chain. The term is given back as it came.
	 */
	private function noting(): Closure {
		return function ( mixed $term = null ): mixed {
			$depth = $this->live_depth();
			$owned = 0;

			if ( $this->in_chain( $term ) ) {
				$owned = $term->term_id;
			}

			// A note that an interrupted call left at this depth is overwritten here.
			$this->notes[ $depth ] = $owned;

			return $term;
		};
	}

	/**
	 * The second observer, at the last priority of "get_{taxonomy}": for a call the first observer noted as one of the chain, lends the
	 * parent of what the call is about to return before core looks it up. The term is given back as it came.
	 */
	private function taking(): Closure {
		return function ( mixed $term = null ): mixed {
			$depth = $this->live_depth();
			$owned = $this->notes[ $depth ] ?? 0;

			unset( $this->notes[ $depth ] );

			if ( $owned > 0 ) {
				$this->follow( $term );
			}

			return $term;
		};
	}

	/**
	 * The observer of "get_ancestors", at its last priority: for the walk of this term, lends the rows of the final list of
	 * ancestors before get_term_link() looks each of them up. The list is given back as it came.
	 */
	private function listing(): Closure {
		return function ( mixed $ancestors, mixed $object_id = 0, mixed $object_type = '', mixed $resource_type = '' ): mixed {
			if ( $object_type !== $this->term->taxonomy || 'taxonomy' !== $resource_type || ! is_int( $object_id ) || ! isset( $this->chain[ $object_id ] ) ) {
				return $ancestors;
			}

			$ids = self::ancestor_ids( $ancestors );

			if ( null === $ids ) {
				throw SourceError::query_failed();
			}

			foreach ( $ids as $id ) {
				$this->admit( $id, null );
			}

			return $ancestors;
		};
	}

	/**
	 * How many live frames of the function get_term() the PHP stack has right now: the depth of the get_term() call that a filter is
	 * running in. A frame is live until its function returns or the exception that leaves it is caught, so unlike the hook stack of
	 * WordPress the number is right after a callback threw and was caught.
	 *
	 * @throws SourceError QUERY_FAILED when the stack has TRACE_LIMIT frames or more, so that the number cannot be counted.
	 */
	private function live_depth(): int {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Production use, not debugging: the public PHP call stack without arguments (so no value of a frame is read or kept) gives the depth of the live get_term() frames, which pairs the two observers of one lookup even after a caught exception, and it is bounded.
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, self::TRACE_LIMIT );

		if ( ! self::complete_trace( $trace, self::TRACE_LIMIT ) ) {
			throw SourceError::query_failed();
		}

		return self::lookup_frames( $trace );
	}

	/**
	 * How many frames of a PHP stack are calls of the function get_term() (not a method of that name), a pure function.
	 *
	 * @param array<int, mixed> $trace The frames as debug_backtrace() gives them.
	 */
	public static function lookup_frames( array $trace ): int {
		$frames = 0;

		foreach ( $trace as $frame ) {
			if ( is_array( $frame ) && 'get_term' === ( $frame['function'] ?? null ) && ! isset( $frame['class'] ) ) {
				++$frames;
			}
		}

		return $frames;
	}

	/**
	 * Whether a stack that was asked for with a limit is all of the stack: it has fewer frames than the limit, a pure function.
	 *
	 * @param array<int, mixed> $trace The frames.
	 * @param int               $limit The limit that was asked for.
	 */
	public static function complete_trace( array $trace, int $limit ): bool {
		return count( $trace ) < $limit;
	}

	/**
	 * Whether the value is a term of this taxonomy that is one of the chain of the walk.
	 *
	 * @phpstan-assert-if-true WP_Term $term
	 *
	 * @param mixed $term What a filter of get_term() was given.
	 */
	private function in_chain( mixed $term ): bool {
		return $term instanceof WP_Term && $this->term->taxonomy === $term->taxonomy && is_int( $term->term_id ) && isset( $this->chain[ $term->term_id ] );
	}

	/**
	 * Lends the parent core looks up next after the term it got back from get_term().
	 *
	 * @param mixed $term What get_term() is about to return.
	 * @throws SourceError QUERY_FAILED when the parent is not a positive whole number; what admit() raises.
	 */
	private function follow( mixed $term ): void {
		$parent = self::next_parent( $term );

		if ( null === $parent ) {
			throw SourceError::query_failed();
		}

		if ( $parent > 0 ) {
			$this->admit( $parent, null );
		}
	}

	/**
	 * Makes sure core finds a row of this taxonomy for the ID in the cache and adds the ID to the chain: it is left alone when it is
	 * warm and usable, otherwise the row (the held one, or one that is read within the budget) is proved and lent.
	 *
	 * @param int          $id   The term ID.
	 * @param WP_Term|null $held The raw term that is already held and measured, null to read the row.
	 * @throws SourceError MEMORY_BUDGET, ORDER_BROKEN or QUERY_FAILED; see run().
	 */
	private function admit( int $id, ?WP_Term $held ): void {
		if ( isset( $this->chain[ $id ] ) ) {
			return;
		}

		$entry = $this->entry( $id );

		if ( false !== $entry ) {
			// Core uses an entry of this taxonomy as it is; any other entry makes it read the row, which nothing here has measured.
			if ( ! is_object( $entry ) || ( $entry->taxonomy ?? null ) !== $this->term->taxonomy ) {
				throw SourceError::query_failed();
			}

			$this->chain[ $id ] = true;

			return;
		}

		$row = $held ?? $this->load( $id );

		$this->prove( $row );

		$added = get_object_vars( $row );
		$put   = wp_cache_add( $id, $row, 'terms' );

		if ( false === $this->entry( $id ) ) {
			if ( $put ) {
				wp_cache_delete( $id, 'terms' );
			}

			throw SourceError::query_failed();
		}

		$this->lent[ $id ]  = $added;
		$this->chain[ $id ] = true;
	}

	/**
	 * Reads the row of a parent: the nine core columns of the one row of this taxonomy with this ID, within what is left of the
	 * budget, and takes its size off the budget.
	 *
	 * @param int $id The term ID.
	 * @throws SourceError MEMORY_BUDGET when nothing is left or the row does not fit (exceeded() is true afterwards); ORDER_BROKEN when there is no row of this taxonomy with the ID; QUERY_FAILED when the statement cannot be made.
	 */
	private function load( int $id ): WP_Term {
		if ( $this->left < 1 ) {
			$this->exceeded = true;

			throw SourceError::memory_budget();
		}

		$query = $this->database->prepare( 'SELECT t.term_id, t.name, t.slug, t.term_group, tt.term_taxonomy_id, tt.taxonomy, tt.description, tt.parent, tt.count FROM %i AS t INNER JOIN %i AS tt ON t.term_id = tt.term_id WHERE tt.taxonomy = %s AND t.term_id = %d ORDER BY t.term_id ASC', (string) $this->database->terms, (string) $this->database->term_taxonomy, $this->term->taxonomy, $id );

		if ( ! is_string( $query ) ) {
			throw SourceError::query_failed();
		}

		$read = $this->read( $query, $id );

		if ( array() === $read['terms'] ) {
			throw SourceError::order_broken();
		}

		$row = $read['terms'][0];

		$this->left -= self::cost( $row->name, $row->slug, $row->taxonomy, $row->description );

		return $row;
	}

	/**
	 * Runs the reader, and notes that the budget was the reason when it fails for it.
	 *
	 * @param string $query The SELECT of one row.
	 * @param int    $id    The term ID of that row.
	 * @return array{scanned_ids: int[], terms: WP_Term[], exhausted: bool}
	 * @throws SourceError What TermRows raises, unchanged.
	 */
	private function read( string $query, int $id ): array {
		try {
			return ( new TermRows( $this->database ) )->read( $query, $this->term->taxonomy, $id - 1, 1, $this->left );
		} catch ( SourceError $error ) {
			$this->exceeded = SourceError::MEMORY_BUDGET === $error->reason;

			throw $error;
		}
	}

	/**
	 * Proves with one small statement (the identifiers and the taxonomy of at most two rows of the term taxonomy table, no name,
	 * no description) that the term is the only row of its ID and is what the table says.
	 *
	 * @param WP_Term $term The term.
	 * @throws SourceError QUERY_FAILED when the statement cannot be made or fails or its answer is not made of the two cells; ORDER_BROKEN when there is no row, more than one, or the row is not the term's.
	 */
	private function prove( WP_Term $term ): void {
		$table = (string) $this->database->term_taxonomy;

		if ( '' === $table ) {
			throw SourceError::query_failed();
		}

		$query = $this->database->prepare( 'SELECT term_taxonomy_id, taxonomy FROM %i WHERE term_id = %d LIMIT 2', $table, $term->term_id );

		if ( ! is_string( $query ) ) {
			throw SourceError::query_failed();
		}

		$found = $this->database->get_results( $query, ARRAY_A );

		if ( '' !== $this->database->last_error || ! is_array( $found ) || ! array_is_list( $found ) ) {
			throw SourceError::query_failed();
		}

		if ( 1 !== count( $found ) ) {
			throw SourceError::order_broken();
		}

		$row = $found[0];

		if ( array( 'term_taxonomy_id', 'taxonomy' ) !== array_keys( $row ) || ! is_string( $row['taxonomy'] ) ) {
			throw SourceError::query_failed();
		}

		if ( TermRows::whole( $row['term_taxonomy_id'] ) !== $term->term_taxonomy_id || $row['taxonomy'] !== $term->taxonomy ) {
			throw SourceError::order_broken();
		}
	}

	/**
	 * What the term cache holds for the ID right now (false when nothing). The cache is state that this class changes between
	 * two reads, so the answer is not a pure function of the argument.
	 *
	 * @phpstan-impure
	 *
	 * @param int $id Term ID.
	 */
	private function entry( int $id ): mixed {
		return wp_cache_get( $id, 'terms' );
	}

	/**
	 * Removes what this run added to the cache, each entry only while it still holds exactly what was added, and forgets the
	 * state of the run.
	 */
	private function release(): void {
		$lent = $this->lent;

		$this->lent  = array();
		$this->chain = array();
		$this->notes = array();

		foreach ( $lent as $id => $added ) {
			$entry = $this->entry( $id );

			if ( $entry instanceof WP_Term && get_object_vars( $entry ) === $added ) {
				wp_cache_delete( $id, 'terms' );
			}
		}
	}
}
