<?php
/**
 * The stored facts of the terms of one taxonomy that decide whether an archive page of a term has anything to show: a
 * bounded, minimal adjacency map with the content of every branch propagated to its ancestors.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use wpdb;

/**
 * Reads, for ONE call, the fixed numeric facts of every term of a taxonomy and turns them into one answer for each term: does
 * its archive have public content, directly or through a descendant. The term_taxonomy.count column is never used: it counts
 * what the term was attached to (private, draft and password posts included, the other taxonomy-less objects too), so a
 * term with a misleading count would be listed or left out for the wrong reason.
 *
 * What is read: only numbers and one boolean per term of the requested taxonomy: term_id, term_taxonomy_id, parent and
 * "has_public_content". No name, slug or description of a term, no post title, body or meta and no relationship row is
 * moved into PHP. The boolean is computed by the database for every term: a correlated EXISTS with LIMIT 1 over the term
 * relationships and the posts table, restricted to posts that are published, have an empty password and are of a post type
 * that is registered, publicly viewable (is_post_type_viewable()), not the media library and associated with this taxonomy
 * (the object types of the taxonomy). It is a read of stored visibility FACTS, not a WP_Query: no filter of WordPress is
 * suppressed and no claim is made that another plugin's own archive query would list the same posts. It is ordinary
 * SQL of the kind every WordPress version supports: no recursive query, no window function, no new database requirement.
 *
 * The hierarchy is the term_taxonomy.parent column itself. It is NOT the "{taxonomy}_children" option (never read, built or
 * written here): a stale or missing option cannot hide a branch. A term whose only public posts are on a descendant, however
 * deep, is a term with public content; the content flag is propagated up the chain of parents in O(nodes) by propagate(), a
 * pure function that also checks the graph: every term_id and term_taxonomy_id is a positive integer that occurs once, every
 * parent is 0 or a term of the same taxonomy, no term is its own ancestor. A graph that is not like that is not repaired
 * and no parent is dropped or guessed: the call fails (ORDER_BROKEN).
 *
 * Memory: the whole graph of the taxonomy is held at once (that is what the propagation needs), so it is bounded by an
 * explicit budget. Each node is counted as NODE_BYTES (the raw row, the maps and the bookkeeping of the checks together,
 * a conservative round number), so at most budget / NODE_BYTES nodes are accepted. The count is measured on the database
 * server first (SELECT COUNT(*)) and a taxonomy above the limit fails before one node is fetched (MEMORY_BUDGET). The
 * statement that loads the nodes repeats the bound in the same statement (a derived table counts the terms of the taxonomy
 * and the rows are returned only while that count is within the limit), so a taxonomy that grew after it was measured never
 * brings more rows than the limit to PHP: the call fails instead (MEMORY_BUDGET). A graph above the budget is never cut
 * to a prefix and never answered with fewer parents: the callers can diagnose the refusal and raise the budget.
 *
 * Errors are fixed SourceError reasons without a query, a table name, a value or a database message: QUERY_FAILED for a
 * database error or an answer that is not made of the expected cells, ORDER_BROKEN for a graph that is not sound or for
 * rows above the limit, MEMORY_BUDGET for the budget. Nothing is cached or kept between two calls; the only state of an
 * object is the database handle. The table names are the ones of the database object (prefix, multisite), never "wp_".
 *
 * Limits, none of them a promise of more: the two statements are not one transaction (the second one is what is used, and
 * its own bound holds whatever the first one saw); the budget is a count of nodes, not a promise about the peak memory of
 * PHP or about what another plugin allocates while the statements run; the correlated EXISTS is as fast as the indexes of
 * the relationship table make it.
 */
final class TermArchiveFacts {

	/**
	 * The bytes counted for every node of the graph: the raw cells of its row, the maps of the checks and the answer.
	 */
	public const NODE_BYTES = 1024;

	/**
	 * The fixed text of the refusal of a taxonomy name that is not one.
	 */
	private const INVALID_TAXONOMY = 'The taxonomy of the term archive facts must be a name of 1 to 32 characters of a-z, 0-9, underscore and hyphen.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of the term archive facts must be a whole number of at least 1.';

	/**
	 * Creates the reader.
	 *
	 * @param wpdb $database The database to ask; its prepare() makes the values of the statements and get_results() runs them.
	 */
	public function __construct( private readonly wpdb $database ) {
	}

	/**
	 * Reads the facts of every term of the taxonomy.
	 *
	 * @param string $taxonomy The taxonomy: a name of 1 to 32 characters of a-z, 0-9, underscore and hyphen.
	 * @param int    $budget   The budget in bytes, at least 1; see the class.
	 * @return array<int, array{term_taxonomy_id: int, content: bool}> By term_id, ascending: the term_taxonomy_id of the term and whether its archive has public content (its own or a descendant's). Empty when the taxonomy has no term.
	 * @throws InvalidArgumentException When the taxonomy is not a name or the budget is below 1; checked in that order, before anything is asked of the database.
	 * @throws SourceError MEMORY_BUDGET when the terms of the taxonomy are more than the budget holds; QUERY_FAILED when the database fails or an answer is not made of the expected cells; ORDER_BROKEN when the graph is not sound.
	 */
	public function read( string $taxonomy, int $budget ): array {
		self::check( $taxonomy, $budget );

		$capacity = self::capacity( $budget );
		$total    = $this->count( $taxonomy );

		self::fit( $total, $capacity );

		if ( 0 === $total ) {
			return array();
		}

		return self::propagate( $this->nodes( $taxonomy, $capacity ) );
	}

	/**
	 * How many nodes a budget holds, a pure function.
	 *
	 * @param int $budget The budget in bytes.
	 */
	public static function capacity( int $budget ): int {
		return intdiv( max( 0, $budget ), self::NODE_BYTES );
	}

	/**
	 * A whole number of at least 0 from a cell of the database: an integer, or the digits of one without sign, space or
	 * leading zero that fit an integer. Null for anything else, a pure function.
	 *
	 * @param mixed $value The cell.
	 */
	public static function whole( mixed $value ): ?int {
		return TermRows::whole( $value );
	}

	/**
	 * Checks the graph of the nodes and answers for every one of them whether its archive has public content: its own flag or
	 * the flag of any term below it. A pure function; the nodes are not changed.
	 *
	 * @param array<int, array{id: int, term_taxonomy_id: int, parent: int, content: bool}> $nodes The nodes, in the order of the database (ascending term_id).
	 * @return array<int, array{term_taxonomy_id: int, content: bool}> By term_id in the order given.
	 * @throws SourceError ORDER_BROKEN when an ID or a term_taxonomy_id is not a positive integer or occurs twice, a parent is negative, is not 0 and is not a node, or the parents lead back to a node (a node is its own ancestor).
	 */
	public static function propagate( array $nodes ): array {
		$parents  = array();
		$taxonomy = array();
		$flags    = array();

		foreach ( $nodes as $node ) {
			$id = $node['id'];
			$tt = $node['term_taxonomy_id'];

			if ( $id < 1 || $tt < 1 || $node['parent'] < 0 || isset( $parents[ $id ] ) || isset( $taxonomy[ $tt ] ) ) {
				throw SourceError::order_broken();
			}

			$parents[ $id ]  = $node['parent'];
			$taxonomy[ $tt ] = true;
			$flags[ $id ]    = $node['content'];
		}

		foreach ( $parents as $parent ) {
			if ( 0 !== $parent && ! isset( $parents[ $parent ] ) ) {
				throw SourceError::order_broken();
			}
		}

		self::reject_cycles( $parents );

		$answer = $flags;

		foreach ( $nodes as $node ) {
			if ( ! $node['content'] ) {
				continue;
			}

			$up = $parents[ $node['id'] ];

			// A node that already says "content" has been, or will be, walked up on its own turn; the walk stops there, so every edge is walked once at most.
			while ( 0 !== $up && ! $answer[ $up ] ) {
				$answer[ $up ] = true;
				$up            = $parents[ $up ];
			}
		}

		$facts = array();

		foreach ( $nodes as $node ) {
			$facts[ $node['id'] ] = array(
				'term_taxonomy_id' => $node['term_taxonomy_id'],
				'content'          => $answer[ $node['id'] ],
			);
		}

		return $facts;
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine, a pure function.
	 *
	 * @param string $taxonomy The taxonomy.
	 * @param int    $budget   The budget.
	 */
	public static function refusal( string $taxonomy, int $budget ): ?string {
		if ( 1 !== preg_match( '/^[a-z0-9_-]{1,32}$/D', $taxonomy ) ) {
			return self::INVALID_TAXONOMY;
		}

		return $budget < 1 ? self::INVALID_BUDGET : null;
	}

	/**
	 * Refuses what the caller got wrong, with a fixed text.
	 *
	 * @param string $taxonomy The taxonomy.
	 * @param int    $budget   The budget.
	 * @throws InvalidArgumentException When the taxonomy is not a name or the budget is below 1.
	 */
	private static function check( string $taxonomy, int $budget ): void {
		$refusal = self::refusal( $taxonomy, $budget );

		if ( null === $refusal ) {
			return;
		}

		$error = new InvalidArgumentException( $refusal );

		throw $error;
	}

	/**
	 * Fails before any node is fetched when the taxonomy has more terms than the budget holds.
	 *
	 * @param int $total    The number of terms of the taxonomy, as measured.
	 * @param int $capacity The most nodes the budget holds.
	 * @throws SourceError MEMORY_BUDGET when there are more.
	 */
	private static function fit( int $total, int $capacity ): void {
		if ( $total > $capacity ) {
			throw SourceError::memory_budget();
		}
	}

	/**
	 * Fails when the chains of parents lead back to a node: each node has one parent, so a walk up from any node either ends
	 * at 0, reaches a node that was walked before, or comes back to a node of its own walk, which is a cycle. Every node is
	 * walked once.
	 *
	 * @param array<int, int> $parents The parent of every node, by ID; every parent is 0 or a key.
	 * @throws SourceError ORDER_BROKEN when there is a cycle.
	 */
	private static function reject_cycles( array $parents ): void {
		$done = array();

		foreach ( array_keys( $parents ) as $start ) {
			if ( isset( $done[ $start ] ) ) {
				continue;
			}

			$walk = array();
			$node = $start;

			while ( 0 !== $node && ! isset( $done[ $node ] ) ) {
				if ( isset( $walk[ $node ] ) ) {
					throw SourceError::order_broken();
				}

				$walk[ $node ] = true;
				$node          = $parents[ $node ];
			}

			foreach ( array_keys( $walk ) as $visited ) {
				$done[ $visited ] = true;
			}
		}
	}

	/**
	 * Measures how many terms the taxonomy has, on the database server.
	 *
	 * @param string $taxonomy The taxonomy.
	 * @throws SourceError QUERY_FAILED when the statement cannot be made or fails or its answer is not one whole number.
	 */
	private function count( string $taxonomy ): int {
		$query = $this->prepared( 'SELECT COUNT(*) FROM ' . $this->table( 'term_taxonomy' ) . ' WHERE taxonomy = %s', $taxonomy );
		$found = $this->settled( $this->database->get_results( $query, ARRAY_N ) );

		if ( 1 !== count( $found ) || ! is_array( $found[0] ) || array( 0 ) !== array_keys( $found[0] ) ) {
			throw SourceError::query_failed();
		}

		$total = self::whole( $found[0][0] );

		if ( null === $total ) {
			throw SourceError::query_failed();
		}

		return $total;
	}

	/**
	 * Loads the nodes of the taxonomy in one statement that repeats the bound: the rows come back only while the number of
	 * terms of the taxonomy, counted again in the same statement, is within the capacity.
	 *
	 * @param string $taxonomy The taxonomy.
	 * @param int    $capacity The most nodes, at least 1 (the count that was measured is at least 1 and within it).
	 * @return array<int, array{id: int, term_taxonomy_id: int, parent: int, content: bool}> The nodes in the order of the statement, ascending by term_id.
	 * @throws SourceError MEMORY_BUDGET when nothing comes back (the taxonomy grew above the capacity, or its terms are gone); QUERY_FAILED when the statement cannot be made or fails or a cell is not what it has to be; ORDER_BROKEN when there are more rows than the capacity or the IDs are not ascending.
	 */
	private function nodes( string $taxonomy, int $capacity ): array {
		$content = $this->content( $taxonomy );
		$head    = 'SELECT node.term_id, node.term_taxonomy_id, node.parent, ' . $content . ' ';
		$tail    = $this->prepared(
			'FROM ' . $this->table( 'term_taxonomy' ) . ' AS node CROSS JOIN ( SELECT COUNT(*) AS node_total FROM ' . $this->table( 'term_taxonomy' ) . ' WHERE taxonomy = %s ) AS bound WHERE node.taxonomy = %s AND bound.node_total <= %d ORDER BY node.term_id ASC',
			$taxonomy,
			$taxonomy,
			$capacity
		);
		$found   = $this->settled( $this->database->get_results( $head . $tail, ARRAY_N ) );

		if ( array() === $found ) {
			// The bound of the statement keeps every row back when the taxonomy grew after it was counted; a taxonomy that lost all its terms leaves nothing either.
			throw SourceError::memory_budget();
		}

		if ( count( $found ) > $capacity ) {
			throw SourceError::order_broken();
		}

		$nodes = array();
		$last  = 0;

		foreach ( $found as $row ) {
			if ( ! is_array( $row ) || ! array_is_list( $row ) || 4 !== count( $row ) ) {
				throw SourceError::query_failed();
			}

			$id      = self::whole( $row[0] );
			$tt      = self::whole( $row[1] );
			$parent  = self::whole( $row[2] );
			$flag    = self::whole( $row[3] );
			$flagged = null !== $flag && $flag <= 1;

			if ( null === $id || null === $tt || null === $parent || ! $flagged ) {
				throw SourceError::query_failed();
			}

			if ( $id <= $last ) {
				throw SourceError::order_broken();
			}

			$last    = $id;
			$nodes[] = array(
				'id'               => $id,
				'term_taxonomy_id' => $tt,
				'parent'           => $parent,
				'content'          => 1 === $flag,
			);
		}

		return $nodes;
	}

	/**
	 * The expression of the statement that says whether a term has public content of its own: 1 or 0 for the row of the alias
	 * "node". A taxonomy with no listable post type is the constant 0, and the relationship table is not asked.
	 *
	 * @param string $taxonomy The taxonomy.
	 * @throws SourceError QUERY_FAILED when the statement cannot be made.
	 */
	private function content( string $taxonomy ): string {
		$types = self::post_types( $taxonomy );

		if ( array() === $types ) {
			return '0 AS has_public_content';
		}

		$marks = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		return $this->prepared(
			'CASE WHEN EXISTS ( SELECT 1 FROM ' . $this->table( 'term_relationships' ) . ' AS rel INNER JOIN ' . $this->table( 'posts' ) . ' AS post ON post.ID = rel.object_id WHERE rel.term_taxonomy_id = node.term_taxonomy_id AND post.post_status = %s AND post.post_password = %s AND post.post_type IN (' . $marks . ') LIMIT 1 ) THEN 1 ELSE 0 END AS has_public_content',
			'publish',
			'',
			...$types
		);
	}

	/**
	 * The post types whose published posts make the archive of a term of the taxonomy public: the object types of the
	 * taxonomy that are registered, publicly viewable and not the media library.
	 *
	 * @param string $taxonomy The taxonomy.
	 * @return string[] A list, sorted, without repeats.
	 */
	private static function post_types( string $taxonomy ): array {
		$object = get_taxonomy( $taxonomy );
		$types  = array();

		if ( false === $object ) {
			return $types;
		}

		foreach ( (array) $object->object_type as $type ) {
			if ( is_string( $type ) && 'attachment' !== $type && post_type_exists( $type ) && is_post_type_viewable( $type ) ) {
				$types[] = $type;
			}
		}

		$types = array_values( array_unique( $types ) );

		sort( $types );

		return $types;
	}

	/**
	 * The name of a table of the database object, as a quoted identifier for a statement.
	 *
	 * @param string $name The property of the database object: term_taxonomy, term_relationships or posts.
	 * @throws SourceError QUERY_FAILED when the database has no such table name.
	 */
	private function table( string $name ): string {
		$table = $this->database->$name ?? '';

		if ( ! is_string( $table ) || '' === $table || 1 !== preg_match( '/^[A-Za-z0-9_$]{1,64}$/D', $table ) ) {
			throw SourceError::query_failed();
		}

		return '`' . $table . '`';
	}

	/**
	 * Fills the placeholders of a piece of a statement with values. Only pieces made of literal text, identifiers that were
	 * checked and placeholders go through here.
	 *
	 * @param string     $format    Piece of SQL with %d and %s placeholders only.
	 * @param int|string ...$values One value for each placeholder.
	 * @throws SourceError QUERY_FAILED when the database does not give a statement back.
	 */
	private function prepared( string $format, int|string ...$values ): string {
		$statement = $this->database->prepare( $format, ...$values );

		if ( ! is_string( $statement ) ) {
			throw SourceError::query_failed();
		}

		return $statement;
	}

	/**
	 * The list of rows of an answer, after the database was asked whether it failed. WordPress answers a failed statement
	 * with an empty list and says so only in last_error.
	 *
	 * @param mixed $found What get_results() returned.
	 * @return array<array-key, mixed> A list.
	 * @throws SourceError QUERY_FAILED when the database reports an error or the answer is not a list.
	 */
	private function settled( mixed $found ): array {
		if ( '' !== $this->database->last_error || ! is_array( $found ) || ! array_is_list( $found ) ) {
			throw SourceError::query_failed();
		}

		return $found;
	}
}
