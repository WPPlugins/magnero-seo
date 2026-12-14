<?php
/**
 * One page of the raw user rows for the sitemap, measured on the database server before any text reaches PHP.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use stdClass;
use wpdb;

/**
 * Reads the rows of the complete user SELECT of its caller, as the longest ascending prefix of its rows that fits a memory
 * budget, with the sizes taken by the database and not by PHP, and returns them as they are stored: plain stdClass rows with
 * the ten core columns, never a WP_User. A WP_User is not built here because building one starts its capabilities, which
 * read the whole user meta of the user (the meta API of WordPress fills the user meta cache with every key of the user the
 * first time one is asked for); the foundation under an author sitemap must not do that, so nothing of that kind is called
 * and the user meta table is not read at all.
 *
 * The statement is trusted code and never user input: the SELECT that the owner of the query built for the users of one
 * page, over the table the database handle names. This class wraps it as a derived table and does not parse, correct or
 * repair it. What its owner has to guarantee (the answer is checked against what can be seen of it, never against more):
 *
 *  - one SELECT, the same for the same store, with exactly the ten core columns of a user of a single site by name (an
 *    explicit projection, every name once: ID, user_login, user_pass, user_nicename, user_email, user_url, user_registered,
 *    user_activation_key, user_status and display_name) and nothing else: no wildcard, no column that was added to the table
 *    and no computed field;
 *  - its rows are the ones after the cursor (an ID greater than it), unique and in ascending ID order, and it does not stop
 *    short of the limit that is asked for while that many rows exist, for it is the only thing that tells where the users
 *    end;
 *  - no SQL_CALC_FOUND_ROWS, no trailing semicolon and no OFFSET.
 *
 * Anything else is outside that contract and nothing is promised for it. The loading statement names the ten columns itself,
 * so a wider SELECT does not bring more than the ten cells to PHP; a SELECT without one of them fails on the database. This
 * is a foundation for one site: nothing here claims to work for the users of a multisite network.
 *
 * Two statements are run, no more, and none when the cursor is the largest integer:
 *
 *  1. The measuring statement reads, for at most $limit rows of the SELECT, only the ID and the raw size of the row. The raw
 *     size is the byte length, taken by the database with OCTET_LENGTH, of the eight variable columns (user_login,
 *     user_pass, user_nicename, user_email, user_url, user_registered, user_activation_key and display_name, an empty value
 *     for NULL) plus a fixed 2048 bytes for the object and its keys. The ID and the user_status are numbers of a fixed size
 *     and are part of that share.
 *  2. The loading statement reads the ten columns of the rows of the prefix that was chosen from those sizes, by their ID,
 *     and repeats the budget in the same statement as an aggregate: the rows come back only while the sum of the same raw
 *     sizes of the chosen IDs is still within the budget. A user whose text grew after it was measured therefore never
 *     brings that text to PHP; the call fails instead.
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
 * fixed: a database error or a malformed answer, a row that is not an object of exactly the ten columns, a cell that is not
 * a text or a whole number (QUERY_FAILED); the guard keeping the chosen rows back because they grew after they were
 * measured, or because every one of them is gone, like a first row that is too big (MEMORY_BUDGET); the rows of the prefix
 * not being the ones that were measured, a row missing, added, repeated or moved, an ID that is not greater than the cursor
 * and the row before it, or more rows than the limit (ORDER_BROKEN). The two statements are not one transaction: a change
 * between them (a user that was deleted, say) fails the call and never gives a partial page, but a row that changed its text
 * without changing the size sum is not seen, and a store without consistent reads inside one statement is not claimed to be
 * safe. Neither the SQL, a login, a password hash, an address, a name, an identifier nor the database message is in an
 * exception, and no row is logged or reported by this class; the database object keeps its own rules for printing or
 * logging an error, and this class neither silences nor repeats them.
 *
 * Nothing is built from a row: no WP_User, no get_userdata(), no capability, no user meta, no filter of WordPress runs, no
 * cache is read or filled, no option, current user, request or clock is looked at, and nothing is kept between two calls:
 * the only state is the database handle it was given. Cells are returned as the database gives them (with WordPress they are
 * texts, the ID and the status the digits of a number). The statements themselves are not registered with any hook.
 *
 * The shared numeric rules are those of TermRows (whole() and fitting()), which this class uses and does not repeat.
 */
final class UserRows {

	/**
	 * The most rows one call may read.
	 */
	public const MAX_LIMIT = 500;

	/**
	 * Bytes counted for every row on top of its text.
	 */
	public const ROW_OVERHEAD = 2048;

	/**
	 * The ten core columns of a user of a single site, in the order the loading statement names them.
	 */
	public const CORE_COLUMNS = array(
		'ID',
		'user_login',
		'user_pass',
		'user_nicename',
		'user_email',
		'user_url',
		'user_registered',
		'user_activation_key',
		'user_status',
		'display_name',
	);

	/**
	 * The columns of variable length: their byte length is what the budget measures.
	 */
	public const TEXT_COLUMNS = array(
		'user_login',
		'user_pass',
		'user_nicename',
		'user_email',
		'user_url',
		'user_registered',
		'user_activation_key',
		'display_name',
	);

	/**
	 * The fixed text of the refusal of an empty SELECT.
	 */
	private const INVALID_SQL = 'The SELECT of the user rows must not be empty.';

	/**
	 * The fixed text of the refusal of a negative cursor.
	 */
	private const INVALID_CURSOR = 'The cursor of the user rows must be a whole number of at least 0.';

	/**
	 * The fixed text of the refusal of a limit outside 1 to 500.
	 */
	private const INVALID_LIMIT = 'The limit of the user rows must be a whole number from 1 to 500.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of the user rows must be a whole number of at least 1.';

	/**
	 * Creates the reader.
	 *
	 * @param wpdb $database The database to ask; its prepare() makes the values of the statements and get_results() runs them.
	 */
	public function __construct( private readonly wpdb $database ) {
	}

	/**
	 * Reads the next users of the SELECT: the longest ascending prefix of the rows after the cursor, at most $limit of them,
	 * whose raw size fits the budget.
	 *
	 * Returns the IDs of the rows that were scanned (every row of the prefix, in the order of the SELECT, none else) with the
	 * complete raw row of each of them, in the same order, and whether the SELECT has nothing after them. There is no row to
	 * scan only when the SELECT gives none (an empty page that is the end) or the cursor is the largest integer (the same,
	 * and the database is not asked).
	 *
	 * @param string $sql      The complete user SELECT, see the contract of the class.
	 * @param int    $after_id The last ID that was scanned before this call, at least 0; the rows of the SELECT are after it.
	 * @param int    $limit    The most rows to read, 1 to 500.
	 * @param int    $budget   The most raw bytes the prefix may take (the eight text columns and 2048 per row), at least 1.
	 * @return array{scanned_ids: int[], rows: stdClass[], exhausted: bool}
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

		return self::flow( $this->prepared( ... ), $this->answer( ... ), $sql, $after_id, $limit, $budget );
	}

	/**
	 * The SQL of the raw size of a row: the byte length of each variable column of the derived table with this alias, NULL
	 * counting as empty. The share per row is not in it; the caller adds it.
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
	 * The two statements and the checks of their answers, with the database reduced to the two closures it is asked through,
	 * so that nothing in here needs WordPress.
	 *
	 * @param Closure $prepare  Fills the placeholders of a piece of a statement: ( string $format, int|string ...$values ): string.
	 * @param Closure $run      Runs a statement: ( string $statement, bool $objects ): ?array; the rows (as objects, or as arrays with the names of the columns as keys) or null when the database failed.
	 * @param string  $sql      The SELECT.
	 * @param int     $after_id The cursor, 0 to the largest integer less one.
	 * @param int     $limit    The limit, 1 to 500.
	 * @param int     $budget   The budget, at least 1.
	 * @return array{scanned_ids: int[], rows: stdClass[], exhausted: bool}
	 * @throws SourceError As read() does.
	 */
	private static function flow( Closure $prepare, Closure $run, string $sql, int $after_id, int $limit, int $budget ): array {
		$rows = self::measure( $prepare, $run, $sql, $limit, $after_id );

		if ( array() === $rows ) {
			return self::result( array(), array(), true );
		}

		$ids = self::prefix( $rows, $budget );

		return self::result( $ids, self::load( $prepare, $run, $sql, $ids, $budget ), count( $ids ) === count( $rows ) && count( $rows ) < $limit );
	}

	/**
	 * The measuring statement: the ID and the raw size of at most $limit rows of the SELECT, nothing else. Everything the
	 * database says is checked before any of it is used, the rows beyond the prefix included.
	 *
	 * @param Closure $prepare  Fills the placeholders of a piece of a statement.
	 * @param Closure $run      Runs a statement.
	 * @param string  $sql      The SELECT.
	 * @param int     $limit    The most rows.
	 * @param int     $after_id The cursor.
	 * @return array<int, array{id: int, cost: int|null}> The rows in the order given, each with its ID (greater than the cursor and than the row before) and its cost in bytes (the raw size and the share per row), null for a cost that no integer budget can hold.
	 * @throws SourceError When the database fails, a row is not made of the two cells, a cell is not a whole number, a row is not after the one before it or there are more rows than the limit.
	 */
	private static function measure( Closure $prepare, Closure $run, string $sql, int $limit, int $after_id ): array {
		$query = 'SELECT sized.ID AS row_id, ( ' . self::text_bytes( 'sized' ) . ' ) AS row_bytes FROM ( ' . $sql . self::piece( $prepare, "\n) AS sized ORDER BY sized.ID ASC LIMIT %d", $limit );
		$found = $run( $query, false );

		if ( ! is_array( $found ) || ! array_is_list( $found ) ) {
			throw SourceError::query_failed();
		}

		if ( count( $found ) > $limit ) {
			throw SourceError::order_broken();
		}

		$rows = array();
		$last = $after_id;

		foreach ( $found as $row ) {
			if ( ! is_array( $row ) || array( 'row_id', 'row_bytes' ) !== array_keys( $row ) ) {
				throw SourceError::query_failed();
			}

			$id    = TermRows::whole( $row['row_id'] );
			$bytes = TermRows::whole( $row['row_bytes'] );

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
	 * The IDs of the longest prefix of the rows that fits the budget; the first row has to fit.
	 *
	 * @param array<int, array{id: int, cost: int|null}> $rows   At least one row, as measure() gives them.
	 * @param int                                        $budget The budget, at least 1.
	 * @return int[] At least one ID.
	 * @throws SourceError MEMORY_BUDGET when the first row alone does not fit.
	 */
	private static function prefix( array $rows, int $budget ): array {
		$ids = TermRows::fitting( $rows, $budget );

		if ( array() === $ids ) {
			throw SourceError::memory_budget();
		}

		return $ids;
	}

	/**
	 * The loading statement: the ten columns of the chosen IDs, in the same SELECT as the aggregate guard over the same IDs.
	 * Each row has to be exactly the next ID that was chosen and carry exactly the ten columns before it is returned.
	 *
	 * @param Closure $prepare Fills the placeholders of a piece of a statement.
	 * @param Closure $run     Runs a statement.
	 * @param string  $sql     The SELECT.
	 * @param int[]   $ids     The chosen IDs, ascending, at least one and at most 500.
	 * @param int     $budget  The budget the guard repeats.
	 * @return stdClass[] One row for each ID, in the same order.
	 * @throws SourceError MEMORY_BUDGET when nothing comes back (the guard kept the rows back, or they are gone); QUERY_FAILED when the database fails or a row is not an object with exactly the ten columns of the right kind; ORDER_BROKEN when the rows are not the chosen ones in the same order.
	 */
	private static function load( Closure $prepare, Closure $run, string $sql, array $ids, int $budget ): array {
		$marks   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$columns = array();

		foreach ( self::CORE_COLUMNS as $column ) {
			$columns[] = 'complete.' . $column;
		}

		$total = 'SELECT SUM( ' . self::text_bytes( 'measured' ) . ' + ' . self::ROW_OVERHEAD . ' ) AS total_bytes FROM ( ' . $sql . "\n) AS measured WHERE " . self::piece( $prepare, 'measured.ID IN (' . $marks . ')', ...$ids );
		$query = 'SELECT ' . implode( ', ', $columns ) . ' FROM ( ' . $sql . "\n) AS complete CROSS JOIN ( " . $total . ' ) AS budget WHERE ' . self::piece( $prepare, 'complete.ID IN (' . $marks . ') AND budget.total_bytes <= %d', ...array_merge( $ids, array( $budget ) ) ) . ' ORDER BY complete.ID ASC';
		$found = $run( $query, true );

		if ( ! is_array( $found ) ) {
			throw SourceError::query_failed();
		}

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

		$users = array();

		foreach ( $found as $position => $row ) {
			if ( ! $row instanceof stdClass || ! self::has_core_shape( $row ) ) {
				throw SourceError::query_failed();
			}

			$id = TermRows::whole( $row->ID );

			if ( null === $id || ! self::has_core_cells( $row ) ) {
				throw SourceError::query_failed();
			}

			if ( $ids[ $position ] !== $id ) {
				throw SourceError::order_broken();
			}

			$users[] = $row;
		}

		return $users;
	}

	/**
	 * Whether a loaded row has exactly the ten core columns of a user, each once, in any order.
	 *
	 * @param stdClass $row The row.
	 */
	private static function has_core_shape( stdClass $row ): bool {
		$names = array_keys( get_object_vars( $row ) );

		return count( $names ) === count( self::CORE_COLUMNS ) && array() === array_diff( self::CORE_COLUMNS, $names );
	}

	/**
	 * Whether the cells of a loaded row have the kinds the database gives: the eight variable columns are texts and the
	 * status is an integer or the canonical digits of one (a minus sign allowed, for the column is signed). The ID is judged
	 * by the caller.
	 *
	 * @param stdClass $row A row that has the core shape.
	 */
	private static function has_core_cells( stdClass $row ): bool {
		foreach ( self::TEXT_COLUMNS as $column ) {
			if ( ! is_string( $row->$column ) ) {
				return false;
			}
		}

		$status = $row->user_status;

		if ( is_int( $status ) ) {
			return true;
		}

		// The digits have to survive a round trip through an integer: no sign but the minus, no leading zero, no negative zero and no number above the largest integer, which would be cut to it.
		return is_string( $status ) && 1 === preg_match( '/^-?(?:0|[1-9][0-9]*)$/D', $status ) && (string) (int) $status === $status;
	}

	/**
	 * Fills the placeholders of a piece of a statement with values. Only pieces made of literal text and placeholders go
	 * through here; the SELECT of the caller is joined to them afterwards and is never a format.
	 *
	 * @param Closure    $prepare   Fills the placeholders.
	 * @param string     $format    Piece of SQL with %d placeholders only.
	 * @param int|string ...$values One value for each placeholder.
	 * @throws SourceError QUERY_FAILED when no statement comes back.
	 */
	private static function piece( Closure $prepare, string $format, int|string ...$values ): string {
		$statement = $prepare( $format, ...$values );

		if ( ! is_string( $statement ) ) {
			throw SourceError::query_failed();
		}

		return $statement;
	}

	/**
	 * Fills the placeholders of a piece of a statement with the database handle.
	 *
	 * @param string     $format    Piece of SQL with %d placeholders only.
	 * @param int|string ...$values One value for each placeholder.
	 * @return string|null The statement, null when the database gives none.
	 */
	private function prepared( string $format, int|string ...$values ): ?string {
		$statement = $this->database->prepare( $format, ...$values );

		return is_string( $statement ) ? $statement : null;
	}

	/**
	 * Runs a statement with the database handle. A database error, or an answer that is not a list of rows, is the same
	 * failure: WordPress answers a failed statement with an empty list and says so only in last_error.
	 *
	 * @param string $statement The statement.
	 * @param bool   $objects   Whether the rows are objects (true) or arrays.
	 * @return array<array-key, mixed>|null The answer, null when the database reports an error or the answer is not an array.
	 */
	private function answer( string $statement, bool $objects ): ?array {
		$found = $this->database->get_results( $statement, $objects ? OBJECT : ARRAY_A );

		return '' === $this->database->last_error && is_array( $found ) ? $found : null;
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
