<?php
/**
 * One page of the terms of one taxonomy for the sitemap, measured on the database server before any description reaches PHP.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use stdClass;
use WP_Term;
use wpdb;

/**
 * Reads the terms of the complete term SELECT that a normal WordPress term query runs, as the longest ascending prefix of its
 * rows that fits a memory budget, with the sizes taken by the database and not by PHP: the description of a term (which has
 * no length limit) is never moved into PHP to find out that it does not fit.
 *
 * The statement is trusted code and never user input: the SELECT that WordPress itself would run for the terms of one page
 * of the sitemap, built by the owner of the query from the normal filters. This class wraps it as a derived table and does
 * not parse, correct or repair it. What its owner has to guarantee (the answer is checked against what can be seen of
 * it, never against more):
 *
 *  - one SELECT, the same for the same store, with exactly the nine core columns of a term by name (an explicit projection,
 *    every name once: term_id, name, slug and term_group of the terms table, term_taxonomy_id, taxonomy, description,
 *    parent and count of the term taxonomy table) and nothing else, so that a term that is shared between taxonomies in a
 *    legacy store comes with the row of the taxonomy that was asked for;
 *  - its rows are the ones of that taxonomy after the cursor (a term_id greater than it), in ascending term_id order, and
 *    it does not stop short of the limit that is asked for while that many rows exist, for it is the only thing that tells
 *    where the terms end;
 *  - no SQL_CALC_FOUND_ROWS, no trailing semicolon and no OFFSET.
 *
 * A wildcard, custom or wider projection, a column that was added to a table, another order or another shape is outside
 * that contract and nothing is promised for it. A row that does not carry exactly the nine core columns is refused when it
 * is loaded, but that is after it has arrived: no size is measured for a column the contract does not name.
 *
 * Two statements are run, no more, and none when the cursor is the largest integer:
 *
 *  1. The measuring statement reads, for at most $limit rows of the SELECT, only the term_id, whether the taxonomy of the row
 *     is the one asked for (a flag, not the text) and the raw size of the row. The raw size is the byte length of the four
 *     variable text columns (name, slug, taxonomy and description, an empty value for NULL) plus a fixed 2048 bytes for the
 *     object and its keys. The numbers of a row are columns of a fixed size and are part of that share.
 *  2. The loading statement reads the rows of the prefix that was chosen from those sizes, by their term_id, and repeats the
 *     budget in the same statement as an aggregate: the rows come back only while the sum of the same raw sizes of the
 *     chosen term_ids is still within the budget. A term whose description grew after it was measured therefore never
 *     brings its text to PHP; the call fails instead.
 *
 * The prefix is the longest run of rows, from the first, whose sizes add up to the budget at most (compared as the budget
 * minus the sum, so nothing overflows). The first row that does not fit ends it and is not counted as scanned: the next
 * call starts after the last row of the prefix. A first row that alone is above the budget cannot be served and fails
 * (SourceError::MEMORY_BUDGET): it is never dropped and its text never cut. The budget is about the raw columns and the
 * share above, not a promise about the peak memory of PHP: whoever calls keeps a cautious share of what PHP has left.
 *
 * "exhausted" is true only when the SELECT gave fewer rows than the limit and every one of them is in the prefix. A prefix
 * of exactly the limit says false even when nothing follows; the next call then answers with an empty page and true.
 *
 * Every answer is checked, and anything that is not exactly what was asked fails closed with a SourceError whose message is
 * fixed: a database error or a malformed answer (QUERY_FAILED); the guard keeping the chosen rows back because they grew
 * after they were measured, or because every one of them is gone, like a first row that is too big (MEMORY_BUDGET); the rows
 * of the prefix not being the ones that were measured, a row missing, added, repeated or moved, a term_id that is not
 * greater than the cursor and the row before it, a row of another taxonomy, or more rows than the limit (ORDER_BROKEN). The
 * two statements are not one transaction: a change between them (a term that was deleted or moved to another taxonomy, say)
 * fails the call and never gives a partial page, but a row that changed its text without changing the size sum is not seen,
 * and a store without consistent reads inside one statement is not claimed to be safe. Neither the SQL, a name, a
 * description, an identifier nor the database message is in an exception; the database object keeps its own rules for
 * printing or logging an error, and this class neither silences nor repeats them.
 *
 * Each term is built from its row as WordPress builds a queried term: sanitize_term() with the "raw" context and a WP_Term of
 * that. No get_term(), no cache is filled, no term meta, post or attachment is read, no filter of get_term runs, and nothing
 * is kept between two calls: the only state is the database handle it was given. The statements themselves are not
 * registered with any WP_Term_Query hook.
 */
final class TermRows {

	/**
	 * The most rows one call may read.
	 */
	public const MAX_LIMIT = 500;

	/**
	 * Bytes counted for every row on top of its text.
	 */
	public const ROW_OVERHEAD = 2048;

	/**
	 * The columns of variable length: their byte length is what the budget measures.
	 */
	public const TEXT_COLUMNS = array(
		'name',
		'slug',
		'taxonomy',
		'description',
	);

	/**
	 * The core columns of a fixed size: the numbers.
	 */
	public const FIXED_COLUMNS = array(
		'term_id',
		'term_group',
		'term_taxonomy_id',
		'parent',
		'count',
	);

	/**
	 * The fixed text of the refusal of an empty SELECT.
	 */
	private const INVALID_SQL = 'The SELECT of the term rows must not be empty.';

	/**
	 * The fixed text of the refusal of a taxonomy name that is not one.
	 */
	private const INVALID_TAXONOMY = 'The taxonomy of the term rows must be a name of 1 to 32 characters of a-z, 0-9, underscore and hyphen.';

	/**
	 * The fixed text of the refusal of a negative cursor.
	 */
	private const INVALID_CURSOR = 'The cursor of the term rows must be a whole number of at least 0.';

	/**
	 * The fixed text of the refusal of a limit outside 1 to 500.
	 */
	private const INVALID_LIMIT = 'The limit of the term rows must be a whole number from 1 to 500.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of the term rows must be a whole number of at least 1.';

	/**
	 * Creates the reader.
	 *
	 * @param wpdb $database The database to ask; its prepare() makes the values of the statements and get_results() runs them.
	 */
	public function __construct( private readonly wpdb $database ) {
	}

	/**
	 * Reads the next terms of the SELECT: the longest ascending prefix of the rows after the cursor, at most $limit of them,
	 * whose raw size fits the budget.
	 *
	 * Returns the term_ids of the rows that were scanned (every row of the prefix, in the order of the SELECT, none else) with
	 * a WP_Term for each of them, in the same order, and whether the SELECT has nothing after them. There is no row to scan
	 * only when the SELECT gives none (an empty page that is the end) or the cursor is the largest integer (the same, and the
	 * database is not asked).
	 *
	 * @param string $sql      The complete term SELECT, see the contract of the class.
	 * @param string $taxonomy The taxonomy of every row, a name of 1 to 32 characters of a-z, 0-9, underscore and hyphen.
	 * @param int    $after_id The last term_id that was scanned before this call, at least 0; the rows of the SELECT are after it.
	 * @param int    $limit    The most rows to read, 1 to 500.
	 * @param int    $budget   The most raw bytes the prefix may take (the text columns and 2048 per row), at least 1.
	 * @return array{scanned_ids: int[], terms: WP_Term[], exhausted: bool}
	 * @throws InvalidArgumentException When the SELECT is empty, the taxonomy is not a name, the cursor is negative, the limit is not 1 to 500 or the budget is below 1; checked in that order, before anything is asked of the database.
	 * @throws SourceError              QUERY_FAILED when the database fails or the answer is not made of the expected cells; ORDER_BROKEN when the rows are not the ones that were asked for; MEMORY_BUDGET when the first row alone does not fit or the chosen rows no longer fit when they are loaded.
	 */
	public function read( string $sql, string $taxonomy, int $after_id, int $limit, int $budget ): array {
		$refusal = self::refusal( $sql, $taxonomy, $after_id, $limit, $budget );

		if ( null !== $refusal ) {
			$error = new InvalidArgumentException( $refusal );

			throw $error;
		}

		if ( PHP_INT_MAX === $after_id ) {
			// No identifier is greater than the largest integer, so there is nothing to ask.
			return self::result( array(), array(), true );
		}

		$rows = $this->measure( $sql, $taxonomy, $limit, $after_id );

		if ( array() === $rows ) {
			return self::result( array(), array(), true );
		}

		$ids = self::prefix( $rows, $budget );

		return self::result( $ids, $this->load( $sql, $taxonomy, $ids, $budget ), count( $ids ) === count( $rows ) && count( $rows ) < $limit );
	}

	/**
	 * The IDs of the longest prefix of the rows that fits the budget. The sum of what was taken is never added to: what is
	 * left of the budget is compared with the next cost, so no addition can overflow.
	 *
	 * @param array<int, array{id: int, cost: int|null}> $rows   The rows in the order given, each with its ID and its cost in bytes, null for a cost that no integer budget can hold.
	 * @param int                                        $budget The budget, at least 1.
	 * @return int[] The IDs of the first rows that fit, none when not even the first fits.
	 */
	public static function fitting( array $rows, int $budget ): array {
		$ids  = array();
		$left = $budget;

		foreach ( $rows as $row ) {
			if ( null === $row['cost'] || $row['cost'] > $left ) {
				break;
			}

			$left -= $row['cost'];
			$ids[] = $row['id'];
		}

		return $ids;
	}

	/**
	 * A whole number of at least 0 from a cell of the database: an integer, or the digits of one without sign, space or
	 * leading zero that fit an integer. The digits are compared with those of the largest integer before they are cast, so a
	 * long number never turns into another one. Null for anything else.
	 *
	 * @param mixed $value The cell.
	 */
	public static function whole( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}

		if ( ! is_string( $value ) || 1 !== preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) ) {
			return null;
		}

		$largest = (string) PHP_INT_MAX;

		if ( strlen( $value ) > strlen( $largest ) || ( strlen( $value ) === strlen( $largest ) && strcmp( $value, $largest ) > 0 ) ) {
			return null;
		}

		return (int) $value;
	}

	/**
	 * The SQL of the raw size of a row: the byte length of each variable text column of the derived table with this alias,
	 * NULL counting as empty. The share per row is not in it; the caller adds it.
	 *
	 * @param string $alias Name of the derived table the columns are read from.
	 */
	public static function text_bytes( string $alias ): string {
		$parts = array();

		foreach ( self::TEXT_COLUMNS as $column ) {
			$parts[] = 'COALESCE( OCTET_LENGTH( ' . $alias . '.' . $column . ' ), 0 )';
		}

		return implode( ' + ', $parts );
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine.
	 *
	 * @param string $sql      The SELECT.
	 * @param string $taxonomy The taxonomy.
	 * @param int    $after_id The cursor.
	 * @param int    $limit    The limit.
	 * @param int    $budget   The budget.
	 */
	private static function refusal( string $sql, string $taxonomy, int $after_id, int $limit, int $budget ): ?string {
		if ( '' === trim( $sql ) ) {
			return self::INVALID_SQL;
		}

		if ( 1 !== preg_match( '/^[a-z0-9_-]{1,32}$/D', $taxonomy ) ) {
			return self::INVALID_TAXONOMY;
		}

		if ( $after_id < 0 ) {
			return self::INVALID_CURSOR;
		}

		if ( $limit < 1 || $limit > self::MAX_LIMIT ) {
			return self::INVALID_LIMIT;
		}

		return $budget < 1 ? self::INVALID_BUDGET : null;
	}

	/**
	 * The measuring statement: the term_id, the taxonomy flag and the raw size of at most $limit rows of the SELECT, nothing
	 * else. Everything the database says is checked before any of it is used, the rows beyond the prefix included.
	 *
	 * @param string $sql      The SELECT.
	 * @param string $taxonomy The taxonomy every row has to be of.
	 * @param int    $limit    The most rows.
	 * @param int    $after_id The cursor.
	 * @return array<int, array{id: int, cost: int|null}> The rows in the order given, each with its term_id (greater than the cursor and than the row before) and its cost in bytes (the raw size and the share per row), null for a cost that no integer budget can hold.
	 * @throws SourceError When the database fails, a row is not made of the three cells, a cell is not a whole number, a row is not after the one before it, a row is of another taxonomy or there are more rows than the limit.
	 */
	private function measure( string $sql, string $taxonomy, int $limit, int $after_id ): array {
		$match = $this->prepared( 'CASE WHEN sized.taxonomy = %s THEN 1 ELSE 0 END', $taxonomy );
		$query = 'SELECT sized.term_id AS row_id, ( ' . $match . ' ) AS row_flag, ( ' . self::text_bytes( 'sized' ) . ' ) AS row_bytes FROM ( ' . $sql . $this->prepared( "\n) AS sized ORDER BY sized.term_id ASC LIMIT %d", $limit );
		$found = $this->settled( $this->database->get_results( $query, ARRAY_A ) );

		if ( ! array_is_list( $found ) ) {
			throw SourceError::query_failed();
		}

		if ( count( $found ) > $limit ) {
			throw SourceError::order_broken();
		}

		$rows = array();
		$last = $after_id;

		foreach ( $found as $row ) {
			if ( ! is_array( $row ) || array( 'row_id', 'row_flag', 'row_bytes' ) !== array_keys( $row ) ) {
				throw SourceError::query_failed();
			}

			$id    = self::whole( $row['row_id'] );
			$flag  = self::whole( $row['row_flag'] );
			$bytes = self::whole( $row['row_bytes'] );

			if ( null === $id || null === $flag || null === $bytes || $flag > 1 ) {
				throw SourceError::query_failed();
			}

			if ( $id <= $last || 1 !== $flag ) {
				throw SourceError::order_broken();
			}

			$last   = $id;
			$rows[] = array(
				'id'   => $id,
				'cost' => $bytes > PHP_INT_MAX - self::ROW_OVERHEAD ? null : $bytes + self::ROW_OVERHEAD,
			);
		}

		return $rows;
	}

	/**
	 * The IDs of the longest prefix of the rows that fits the budget; the first row has to fit.
	 *
	 * @param array<int, array{id: int, cost: int|null}> $rows   At least one row, as measure() gives them.
	 * @param int                                        $budget The budget, at least 1.
	 * @return int[] At least one ID.
	 * @throws SourceError MEMORY_BUDGET when the first row alone does not fit.
	 */
	private static function prefix( array $rows, int $budget ): array {
		$ids = self::fitting( $rows, $budget );

		if ( array() === $ids ) {
			throw SourceError::memory_budget();
		}

		return $ids;
	}

	/**
	 * The loading statement: the rows of the chosen IDs, in the same SELECT as the aggregate guard over the same IDs. Each
	 * row has to be exactly the next ID that was chosen, of the taxonomy and carry exactly the core columns before it becomes
	 * a term.
	 *
	 * @param string $sql      The SELECT.
	 * @param string $taxonomy The taxonomy every row has to be of.
	 * @param int[]  $ids      The chosen IDs, ascending, at least one and at most 500.
	 * @param int    $budget   The budget the guard repeats.
	 * @return WP_Term[] One term for each ID, in the same order.
	 * @throws SourceError MEMORY_BUDGET when nothing comes back (the guard kept the rows back, or they are gone); QUERY_FAILED when the database fails or a row is not an object with exactly the core columns; ORDER_BROKEN when the rows are not the chosen ones in the same order or one is of another taxonomy.
	 */
	private function load( string $sql, string $taxonomy, array $ids, int $budget ): array {
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$total = 'SELECT SUM( ' . self::text_bytes( 'measured' ) . ' + ' . self::ROW_OVERHEAD . ' ) AS total_bytes FROM ( ' . $sql . "\n) AS measured WHERE " . $this->prepared( 'measured.term_id IN (' . $marks . ')', ...$ids );
		$query = 'SELECT complete.* FROM ( ' . $sql . "\n) AS complete CROSS JOIN ( " . $total . ' ) AS budget WHERE ' . $this->prepared( 'complete.term_id IN (' . $marks . ') AND budget.total_bytes <= %d', ...array_merge( $ids, array( $budget ) ) ) . ' ORDER BY complete.term_id ASC';
		$found = $this->settled( $this->database->get_results( $query, OBJECT ) );

		if ( array() === $found ) {
			// The guard keeps every row back once the chosen rows are above the budget (they grew after they were measured); rows that are no longer in the SELECT leave nothing either. The prefix is not what was measured.
			throw SourceError::memory_budget();
		}

		if ( ! array_is_list( $found ) ) {
			throw SourceError::query_failed();
		}

		if ( count( $found ) !== count( $ids ) ) {
			throw SourceError::order_broken();
		}

		$terms = array();

		foreach ( $found as $position => $row ) {
			if ( ! $row instanceof stdClass || ! self::has_core_shape( $row ) ) {
				throw SourceError::query_failed();
			}

			$id = self::whole( $row->term_id );

			if ( null === $id || ! self::has_core_cells( $row ) ) {
				throw SourceError::query_failed();
			}

			if ( $ids[ $position ] !== $id || $taxonomy !== $row->taxonomy ) {
				throw SourceError::order_broken();
			}

			// What get_term() makes of a row of a query, without its cache: sanitize_term( "raw" ) casts the five numbers and sets the filter.
			$terms[] = new WP_Term( sanitize_term( $row, $taxonomy, 'raw' ) );
		}

		return $terms;
	}

	/**
	 * Fills the placeholders of a piece of a statement with values. Only pieces made of literal text and placeholders go
	 * through here; the SELECT of the caller is joined to them afterwards and is never a format.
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
	 * The list of rows of an answer, after the database was asked whether it failed. An error of the database, or an answer
	 * that is not a list of rows, is the same failure: WordPress answers a failed statement with an empty list and says so
	 * only in last_error.
	 *
	 * @param mixed $found What get_results() returned.
	 * @return array<array-key, mixed>
	 * @throws SourceError QUERY_FAILED when the database reports an error or the answer is not an array.
	 */
	private function settled( mixed $found ): array {
		if ( '' !== $this->database->last_error || ! is_array( $found ) ) {
			throw SourceError::query_failed();
		}

		return $found;
	}

	/**
	 * Whether a loaded row has exactly the nine core columns of a term, each once, in any order.
	 *
	 * @param stdClass $row The row.
	 */
	private static function has_core_shape( stdClass $row ): bool {
		$names = array_keys( get_object_vars( $row ) );
		$core  = array_merge( self::FIXED_COLUMNS, self::TEXT_COLUMNS );

		return count( $names ) === count( $core ) && array() === array_diff( $core, $names );
	}

	/**
	 * Whether the cells of a loaded row have the types the database gives: the four texts are strings and the numbers are
	 * integers or the digits of one (with a minus sign allowed, for the term_group column is signed).
	 *
	 * @param stdClass $row A row that has the core shape.
	 */
	private static function has_core_cells( stdClass $row ): bool {
		foreach ( self::TEXT_COLUMNS as $column ) {
			if ( ! is_string( $row->$column ) ) {
				return false;
			}
		}

		foreach ( self::FIXED_COLUMNS as $column ) {
			$cell = $row->$column;

			if ( ! is_int( $cell ) && ( ! is_string( $cell ) || 1 !== preg_match( '/^-?[0-9]{1,19}$/D', $cell ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The answer of read().
	 *
	 * @param int[]     $ids       The scanned IDs.
	 * @param WP_Term[] $terms     Their terms.
	 * @param bool      $exhausted Whether the SELECT has nothing after them.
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
