<?php
/**
 * One page of posts for the sitemap, measured on the database server before any body reaches PHP.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use stdClass;
use WP_Post;
use wpdb;

/**
 * Reads the posts of the complete post SELECT that a normal WordPress query runs, as the longest ascending prefix of its
 * rows that fits a memory budget, with the sizes taken by the database and not by PHP: the text of a post (its body above
 * all) is never moved into PHP to find out that it does not fit.
 *
 * The statement is trusted code and never user input: the SELECT that WordPress itself would run for the posts of one page
 * of the sitemap, built by the owner of the query from the normal filters. This class wraps it as a derived table and does
 * not parse, correct or repair it. What its owner has to guarantee (the answer is checked against what can be seen of
 * it, never against more):
 *
 *  - one SELECT, the same for the same store, with exactly the 23 core columns of the posts table by name (an explicit
 *    projection, every name once) and nothing else;
 *  - its rows are the ones after the cursor (an ID greater than it), in ascending ID order, and it does not stop short of
 *    the limit that is asked for while that many rows exist, for it is the only thing that tells where the posts end;
 *  - no SQL_CALC_FOUND_ROWS, no trailing semicolon and no OFFSET.
 *
 * A random, custom or wider projection, a column that was added to the table, another order or another shape is outside
 * that contract and nothing is promised for it. A row that does not carry exactly the 23 core columns is refused when it is
 * loaded, but that is after it has arrived: no size is measured for a column the contract does not name.
 *
 * Two statements are run, no more, and none when the cursor is the largest integer:
 *
 *  1. The measuring statement reads, for at most $limit rows of the SELECT, only the ID and the raw size of the row. The
 *     raw size is the byte length of the 14 variable text columns (post_title, post_content, post_excerpt,
 *     post_content_filtered, post_name, post_status, post_type, post_password, post_mime_type, guid, to_ping, pinged,
 *     comment_status and ping_status, an empty value for NULL) plus a fixed 4096 bytes for the object and its keys. The
 *     dates and the numbers of a row are columns of a fixed size and are part of that share.
 *  2. The loading statement reads the rows of the prefix that was chosen from those sizes, by their IDs, and repeats the
 *     budget in the same statement as an aggregate: the rows come back only while the sum of the same raw sizes of the
 *     chosen IDs is still within the budget. A post that grew after it was measured therefore never brings its text to PHP;
 *     the call fails instead.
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
 * after they were measured, like a first row that is too big (MEMORY_BUDGET); the rows of the prefix not being the ones
 * that were measured, a row missing, added, repeated or moved, an ID that is not greater than the cursor and the row before
 * it, or more rows than the limit (ORDER_BROKEN). The two statements are not one transaction: a change between them (a post
 * that was unpublished, say) fails the call and never gives a partial page, and a store without consistent reads inside one
 * statement is not claimed to be safe. Neither the SQL, a title, a body nor the database message is in an exception; the
 * database object keeps its own rules for printing or logging an error, and this class neither silences nor repeats them.
 *
 * Each post is built from its row as WordPress builds a queried post: sanitize_post() with the "raw" context and a WP_Post
 * of that. No get_post(), no cache is filled, no meta, term or user is read, and nothing is kept between two calls: the
 * only state is the database handle it was given. The statements themselves are not registered with any WP_Query hook.
 */
final class PostRows {

	/**
	 * The most rows one call may read.
	 */
	private const MAX_LIMIT = 500;

	/**
	 * Bytes counted for every row on top of its text.
	 */
	private const ROW_OVERHEAD = 4096;

	/**
	 * The columns of variable length: their byte length is what the budget measures.
	 */
	private const TEXT_COLUMNS = array(
		'post_title',
		'post_content',
		'post_excerpt',
		'post_content_filtered',
		'post_name',
		'post_status',
		'post_type',
		'post_password',
		'post_mime_type',
		'guid',
		'to_ping',
		'pinged',
		'comment_status',
		'ping_status',
	);

	/**
	 * The core columns of a fixed size: the numbers and the dates.
	 */
	private const FIXED_COLUMNS = array(
		'ID',
		'post_author',
		'post_date',
		'post_date_gmt',
		'post_modified',
		'post_modified_gmt',
		'post_parent',
		'menu_order',
		'comment_count',
	);

	/**
	 * The fixed text of the refusal of an empty SELECT.
	 */
	private const INVALID_SQL = 'The SELECT of the post rows must not be empty.';

	/**
	 * The fixed text of the refusal of a negative cursor.
	 */
	private const INVALID_CURSOR = 'The cursor of the post rows must be a whole number of at least 0.';

	/**
	 * The fixed text of the refusal of a limit outside 1 to 500.
	 */
	private const INVALID_LIMIT = 'The limit of the post rows must be a whole number from 1 to 500.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of the post rows must be a whole number of at least 1.';

	/**
	 * Creates the reader.
	 *
	 * @param wpdb $database The database to ask; its prepare() makes the numbers of the statements and get_results() runs them.
	 */
	public function __construct( private readonly wpdb $database ) {
	}

	/**
	 * Reads the next posts of the SELECT: the longest ascending prefix of the rows after the cursor, at most $limit of them,
	 * whose raw size fits the budget.
	 *
	 * Returns the IDs of the rows that were scanned (every row of the prefix, in the order of the SELECT, none else) with a
	 * WP_Post for each of them, in the same order, and whether the SELECT has nothing after them. There is no row to scan
	 * only when the SELECT gives none (an empty page that is the end) or the cursor is the largest integer (the same, and the
	 * database is not asked).
	 *
	 * @param string $sql      The complete post SELECT, see the contract of the class.
	 * @param int    $after_id The last row that was scanned before this call, at least 0; the rows of the SELECT are after it.
	 * @param int    $limit    The most rows to read, 1 to 500.
	 * @param int    $budget   The most raw bytes the prefix may take (the text columns and 4096 per row), at least 1.
	 * @return array{scanned_ids: int[], posts: WP_Post[], exhausted: bool}
	 * @throws InvalidArgumentException When the SELECT is empty, the cursor is negative, the limit is not 1 to 500 or the budget is below 1; checked in that order, before anything is asked of the database.
	 * @throws SourceError              QUERY_FAILED when the database fails or the answer is not made of the expected cells; ORDER_BROKEN when the rows are not the ones that were asked for; MEMORY_BUDGET when the first row alone does not fit or the chosen rows no longer fit when they are loaded.
	 */
	public function read( string $sql, int $after_id, int $limit, int $budget ): array {
		$refusal = self::refusal( $sql, $after_id, $limit, $budget );

		if ( null !== $refusal ) {
			$error = new InvalidArgumentException( $refusal );

			throw $error;
		}

		if ( PHP_INT_MAX === $after_id ) {
			// No identifier is greater than the largest integer, so there is nothing to ask.
			return self::result( array(), array(), true );
		}

		$rows = $this->measure( $sql, $limit, $after_id );

		if ( array() === $rows ) {
			return self::result( array(), array(), true );
		}

		$ids = self::prefix( $rows, $budget );

		return self::result( $ids, $this->load( $sql, $ids, $budget ), count( $ids ) === count( $rows ) && count( $rows ) < $limit );
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine.
	 *
	 * @param string $sql      The SELECT.
	 * @param int    $after_id The cursor.
	 * @param int    $limit    The limit.
	 * @param int    $budget   The budget.
	 */
	private static function refusal( string $sql, int $after_id, int $limit, int $budget ): ?string {
		if ( '' === trim( $sql ) ) {
			return self::INVALID_SQL;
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
	 * The measuring statement: the ID and the raw size of at most $limit rows of the SELECT, nothing else. Everything the
	 * database says is checked before any of it is used, the rows beyond the prefix included.
	 *
	 * @param string $sql      The SELECT.
	 * @param int    $limit    The most rows.
	 * @param int    $after_id The cursor.
	 * @return array<int, array{id: int, cost: int|null}> The rows in the order given, each with its ID (greater than the cursor and than the row before) and its cost in bytes (the raw size and the share per row), null for a cost that no integer budget can hold.
	 * @throws SourceError When the database fails, a row is not made of the two cells, a cell is not a whole number, a row is not after the one before it or there are more rows than the limit.
	 */
	private function measure( string $sql, int $limit, int $after_id ): array {
		$query = 'SELECT sized.ID AS post_id, ( ' . self::text_bytes( 'sized' ) . ' ) AS row_bytes FROM ( ' . $sql . $this->prepared( "\n) AS sized ORDER BY sized.ID ASC LIMIT %d", $limit );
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
			if ( ! is_array( $row ) || array( 'post_id', 'row_bytes' ) !== array_keys( $row ) ) {
				throw SourceError::query_failed();
			}

			$id    = self::whole( $row['post_id'] );
			$bytes = self::whole( $row['row_bytes'] );

			if ( null === $id || null === $bytes ) {
				throw SourceError::query_failed();
			}

			if ( $id <= $last ) {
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
	 * The IDs of the longest prefix of the rows that fits the budget. The sum of what was taken is never added to: what is
	 * left of the budget is compared with the next cost, so no addition can overflow.
	 *
	 * @param array<int, array{id: int, cost: int|null}> $rows   At least one row, as measure() gives them.
	 * @param int                                        $budget The budget, at least 1.
	 * @return int[] At least one ID.
	 * @throws SourceError MEMORY_BUDGET when the first row alone does not fit.
	 */
	private static function prefix( array $rows, int $budget ): array {
		$ids  = array();
		$left = $budget;

		foreach ( $rows as $row ) {
			if ( null === $row['cost'] || $row['cost'] > $left ) {
				break;
			}

			$left -= $row['cost'];
			$ids[] = $row['id'];
		}

		if ( array() === $ids ) {
			throw SourceError::memory_budget();
		}

		return $ids;
	}

	/**
	 * The loading statement: the rows of the chosen IDs, in the same SELECT as the aggregate guard over the same IDs. Each
	 * row has to be exactly the next ID that was chosen and carry exactly the core columns before it becomes a post.
	 *
	 * @param string $sql    The SELECT.
	 * @param int[]  $ids    The chosen IDs, ascending, at least one and at most 500.
	 * @param int    $budget The budget the guard repeats.
	 * @return WP_Post[] One post for each ID, in the same order.
	 * @throws SourceError MEMORY_BUDGET when nothing comes back (the guard kept the rows back, or they are gone); QUERY_FAILED when the database fails or a row is not an object with exactly the core columns and an ID; ORDER_BROKEN when the rows are not the chosen ones in the same order.
	 */
	private function load( string $sql, array $ids, int $budget ): array {
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$total = 'SELECT SUM( ' . self::text_bytes( 'measured' ) . ' + ' . self::ROW_OVERHEAD . ' ) AS total_bytes FROM ( ' . $sql . "\n) AS measured WHERE " . $this->prepared( 'measured.ID IN (' . $marks . ')', ...$ids );
		$query = 'SELECT complete.* FROM ( ' . $sql . "\n) AS complete CROSS JOIN ( " . $total . ' ) AS budget WHERE ' . $this->prepared( 'complete.ID IN (' . $marks . ') AND budget.total_bytes <= %d', ...array_merge( $ids, array( $budget ) ) ) . ' ORDER BY complete.ID ASC';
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

		$posts = array();

		foreach ( $found as $position => $row ) {
			if ( ! $row instanceof stdClass || ! self::has_core_shape( $row ) ) {
				throw SourceError::query_failed();
			}

			$id = self::whole( $row->ID );

			if ( null === $id ) {
				throw SourceError::query_failed();
			}

			if ( $ids[ $position ] !== $id ) {
				throw SourceError::order_broken();
			}

			// What get_post() makes of a row of a query, without its cache: sanitize_post( "raw" ) only casts the three integer columns.
			$posts[] = new WP_Post( sanitize_post( $row, 'raw' ) );
		}

		return $posts;
	}

	/**
	 * The SQL of the raw size of a row: the byte length of each variable text column of the table or the derived table with
	 * this alias, NULL counting as empty. The share per row is not in it; the caller adds it.
	 *
	 * @param string $alias Name of the table the columns are read from.
	 */
	private static function text_bytes( string $alias ): string {
		$parts = array();

		foreach ( self::TEXT_COLUMNS as $column ) {
			$parts[] = 'COALESCE( OCTET_LENGTH( ' . $alias . '.' . $column . ' ), 0 )';
		}

		return implode( ' + ', $parts );
	}

	/**
	 * Fills the placeholders of a piece of a statement with whole numbers. Only pieces made of literal text and numbers go
	 * through here; the SELECT of the caller is joined to them afterwards and is never a format.
	 *
	 * @param string $format    Piece of SQL with %d placeholders only.
	 * @param int    ...$values One number for each placeholder.
	 * @throws SourceError QUERY_FAILED when the database does not give a statement back.
	 */
	private function prepared( string $format, int ...$values ): string {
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
	 * A whole number of at least 0 from a cell of the database: an integer, or the digits of one without sign, space or
	 * leading zero that fit an integer. The digits are compared with those of the largest integer before they are cast, so a
	 * long number never turns into another one. Null for anything else.
	 *
	 * @param mixed $value The cell.
	 */
	private static function whole( mixed $value ): ?int {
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
	 * Whether a loaded row has exactly the 23 core columns of a post, each once, in any order.
	 *
	 * @param stdClass $row The row.
	 */
	private static function has_core_shape( stdClass $row ): bool {
		$names = array_keys( get_object_vars( $row ) );
		$core  = array_merge( self::FIXED_COLUMNS, self::TEXT_COLUMNS );

		return count( $names ) === count( $core ) && array() === array_diff( $core, $names );
	}

	/**
	 * The answer of read().
	 *
	 * @param int[]     $ids       The scanned IDs.
	 * @param WP_Post[] $posts     Their posts.
	 * @param bool      $exhausted Whether the SELECT has nothing after them.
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
