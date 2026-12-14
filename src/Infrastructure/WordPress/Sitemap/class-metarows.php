<?php
/**
 * The stored rows of one exact meta key of posts, of terms or of users, measured on the database server before any value reaches PHP.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use wpdb;

/**
 * Reads, for a list of posts, the stored value of the FIRST row (the lowest meta_id; the umeta_id for users) of one exact meta key, as the longest
 * ascending prefix of the posts whose values fit a memory budget, with the sizes taken by the database and not by PHP: a
 * value is never moved into PHP to find out that it does not fit, and nothing else of the post's meta is read at all (the
 * meta API of WordPress loads every key of a post the first time one of them is asked for; this class does not).
 *
 * The key is matched on its bytes: the statement carries the collation aware "meta_key = %s" (so the index is used) and
 * "meta_key = CAST( %s AS BINARY )" next to it, exactly as Rows does, so that a look-alike key of the same post (another
 * case, a trailing space) is never taken for it. Of several rows of the key the first by meta_id is the one that counts,
 * which is what the meta cache of WordPress keeps first and so what get_post_meta() answers. A row whose value is NULL is a
 * post without a value, as it is for the meta API.
 *
 * Two statements are run, no more, and none for an empty list of posts:
 *
 *  1. The measuring statement reads, for the posts of the list, only the meta_id, the byte length of the value and whether it
 *     is NULL of the first row of the key. The cost of a row is its byte length plus a fixed 256 bytes for the value and
 *     its place in an array; a post without a row (or with a NULL value) costs nothing.
 *  2. The loading statement reads the values of the rows of the prefix that was chosen, by their meta_ids, and repeats the
 *     budget in the same statement as an aggregate: the values come back only while the sum of the same costs of the chosen
 *     rows is still within the budget. A value that grew after it was measured therefore never reaches PHP; the call
 *     fails instead.
 *
 * The prefix is the longest run of posts, from the first, whose costs add up to the budget at most (compared as the budget
 * minus the sum, so nothing overflows). The first post whose row does not fit ends it and is not covered: the caller asks
 * for it in the next call. A first post whose row alone is above the budget cannot be served and fails
 * (SourceError::MEMORY_BUDGET): it is never skipped, truncated or answered as if it had no row.
 *
 * Every answer is checked and anything that is not exactly what was asked fails closed with a SourceError whose message is
 * fixed: a database error or a malformed answer (QUERY_FAILED); a first row that does not fit, or chosen rows that no longer
 * fit when they are loaded (MEMORY_BUDGET); a row missing, added, repeated or moved between the statements, or a value that
 * became NULL (ORDER_BROKEN). The two statements are not one transaction: a change between them fails the call and never
 * gives a partial answer. Neither the SQL, a key, a value nor the database message is in an exception.
 *
 * The same algorithm serves three mappings of WordPress and no others: the post meta table with its post_id and meta_id
 * columns (the default, new MetaRows( $database )), the term meta table with its term_id and meta_id columns
 * (MetaRows::for_terms( $database )) and the user meta table with its user_id and umeta_id columns
 * (MetaRows::for_users( $database )). All are fixed here and nothing a caller supplies is ever used as a table or a column
 * name; the table is the one the database handle names when read() runs (so a prefix other than the usual one works), and
 * the answer of a term or user reader has term or user IDs as its keys. Everything below says "posts" and means the objects
 * of the chosen mapping, and "meta_id" means the column that identifies a row of its table (umeta_id for users): every
 * statement of the user mapping measures, joins, loads and sums by umeta_id and never names a column that table does not
 * have. For users nothing of the user meta cache is read or primed, no get_user_meta() is asked and no WP_User is built
 * (which would start the capabilities): only the rows of the one exact key that was asked for are read, and a large foreign
 * key of the same user is never touched.
 *
 * What it does not do: it keeps nothing between two calls but the database handle and its site frame (below), fills no cache, reads no
 * option and no hook, and does not apply the filters or the defaults of the meta API; that is the business of MetaScope.
 *
 * The site frame: the first valid acquisition of the frame (the first call of frame(), or the first read() of a list that is not empty) captures the
 * MetaSiteFrame of the mapping (the global database object, the blog ID and the table names of its kind) and keeps it for the life of the reader. Every
 * later acquisition checks that the current frame is exactly that one and never binds another, so a reader that moved to another site fails closed
 * (SourceError::ORDER_BROKEN) and never answers with the rows of the wrong site; it is not switched back and nothing is restored. A read() checks the
 * frame before every statement is made and before every statement is run, after each of them, and before the answer is returned; the argument checks
 * and the answer for an empty list come before the frame is asked for anything. The constructor reads no environment, so a reader made with it is pinned when it is
 * first used (or when a caller asks for frame() explicitly), not when it is made; a caller that must bind the reader to the site it is composed in makes it with
 * pinned() for the posts, which acquires the frame at once. A statement that was already sent in the site where it was sent
 * cannot be taken back when the frame moves right after it.
 *
 * A pinned reader whose acquisition failed is closed for good: frame() then raises the fixed ORDER_BROKEN every time, whatever the environment is later, and read() fails the same
 * way for a list that is not empty. Nothing reopens, rebinds or resets it, and no caller can choose its origin. Only pinned() closes a reader; a reader of the constructor or of
 * for_terms() and for_users() that failed to acquire its frame is still unbound and may acquire one at its next use.
 */
final class MetaRows {

	/**
	 * The most posts one call may ask about.
	 */
	private const MAX_IDS = 500;

	/**
	 * Bytes counted for every row on top of its value.
	 */
	private const ROW_OVERHEAD = 256;

	/**
	 * The longest meta key the table can hold, in bytes.
	 */
	private const MAX_KEY_BYTES = 255;

	/**
	 * The fixed text of the refusal of a key that is empty or longer than the table holds.
	 */
	private const INVALID_KEY = 'The meta key of the sitemap meta rows must be a text of 1 to 255 bytes.';

	/**
	 * The fixed text of the refusal of a list of posts that is not strictly ascending, positive or at most 500 long.
	 */
	private const INVALID_IDS = 'The posts of the sitemap meta rows must be a list of at most 500 strictly ascending positive whole numbers.';

	/**
	 * The fixed text of the same refusal for the terms of the term meta mapping.
	 */
	private const INVALID_TERM_IDS = 'The terms of the sitemap meta rows must be a list of at most 500 strictly ascending positive whole numbers.';

	/**
	 * The fixed text of the same refusal for the users of the user meta mapping.
	 */
	private const INVALID_USER_IDS = 'The users of the sitemap meta rows must be a list of at most 500 strictly ascending positive whole numbers.';

	/**
	 * The column of the post meta table that holds the post.
	 */
	private const POST_COLUMN = 'post_id';

	/**
	 * The column of the term meta table that holds the term.
	 */
	private const TERM_COLUMN = 'term_id';

	/**
	 * The column of the user meta table that holds the user.
	 */
	private const USER_COLUMN = 'user_id';

	/**
	 * The column that identifies a row of the post meta table and of the term meta table.
	 */
	private const META_ID_COLUMN = 'meta_id';

	/**
	 * The column that identifies a row of the user meta table.
	 */
	private const USER_META_ID_COLUMN = 'umeta_id';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of the sitemap meta rows must be a whole number of at least 1.';

	/**
	 * Whether the rows are those of users (the user meta table); set by for_users() and by nothing else.
	 *
	 * @var bool
	 */
	private bool $users = false;

	/**
	 * The site frame of this reader: null until the first valid acquisition, never replaced afterwards. A clone that was made before it was bound binds its own; a clone made after it shares this immutable frame.
	 *
	 * @var MetaSiteFrame|null
	 */
	private ?MetaSiteFrame $site_frame = null;

	/**
	 * Whether this reader is closed for good: set only by pinned() when the acquisition of the frame failed, never cleared. A closed reader never acquires a frame.
	 *
	 * @var bool
	 */
	private bool $closed = false;

	/**
	 * Creates the reader; for the posts unless $terms says otherwise. Nothing is asked, read or hooked here.
	 *
	 * @param wpdb $database The database to ask; its prepare() makes the statements and get_results() runs them.
	 * @param bool $terms    Whether the rows are those of terms (the term meta table); use for_terms() for that.
	 */
	public function __construct( private readonly wpdb $database, private readonly bool $terms = false ) {
	}

	/**
	 * Creates the reader of the rows of posts and binds it to the site that is current now: the same as new MetaRows( $database ), and its frame is acquired at once
	 * (only the environment is read, no statement is sent, and no cache, option or hook is touched). When the frame cannot be proven (an unknown or malformed database
	 * object, blog or table, a read that throws or moves, a database that is not the global one) the answer is not an exception but a reader that is closed for good: its
	 * frame() raises the fixed ORDER_BROKEN every time, also when the environment is sound again later, and it never binds another origin. Only a SourceError of the
	 * acquisition is taken; anything else a program raises goes through.
	 *
	 * @param wpdb $database The database to ask; it has to be the global one when the frame is proven.
	 *
	 * @phpstan-impure
	 */
	public static function pinned( wpdb $database ): self {
		$reader = new self( $database );

		try {
			$reader->frame();
		} catch ( SourceError ) {
			$reader->closed = true;
		}

		return $reader;
	}

	/**
	 * Creates the reader of the rows of terms: the term meta table and its term_id column of the database, whose answer has
	 * term IDs as keys. The same as new MetaRows( $database ) in everything else.
	 *
	 * @param wpdb $database The database to ask; its prepare() makes the statements and get_results() runs them.
	 */
	public static function for_terms( wpdb $database ): self {
		return new self( $database, true );
	}

	/**
	 * Creates the reader of the rows of users: the user meta table with its user_id and umeta_id columns of the database,
	 * whose answer has user IDs as keys. The same as new MetaRows( $database ) in everything else.
	 *
	 * @param wpdb $database The database to ask; its prepare() makes the statements and get_results() runs them.
	 */
	public static function for_users( wpdb $database ): self {
		$reader        = new self( $database );
		$reader->users = true;

		return $reader;
	}

	/**
	 * The site frame of this reader. The first valid acquisition captures it for the mapping of this reader (nothing else is read, and no statement is sent);
	 * afterwards it is the same frame every time, and only while the current frame is exactly it. A caller that must pin the reader before it reads anything asks
	 * for it explicitly.
	 *
	 * @throws SourceError ORDER_BROKEN when the frame cannot be proven, or is no longer the one the reader is bound to, and always for a reader that pinned() closed.
	 *
	 * @phpstan-impure
	 */
	public function frame(): MetaSiteFrame {
		if ( $this->closed ) {
			throw SourceError::order_broken();
		}

		$frame = $this->site_frame;

		if ( null === $frame ) {
			$frame = MetaSiteFrame::capture( $this->database, $this->users ? MetaSiteFrame::USERS : ( $this->terms ? MetaSiteFrame::TERMS : MetaSiteFrame::POSTS ) );

			$this->site_frame = $frame;

			return $frame;
		}

		$frame->check();

		return $frame;
	}

	/**
	 * Reads the first row of an exact meta key for the longest ascending prefix of the posts that fits the budget.
	 *
	 * Returns how many posts of the list are covered (the first ones, in the order given; every covered post has either its
	 * value in the answer or no row of the key, or a NULL value) and the raw stored text of each covered post that has a
	 * value, by post ID. A post that is not covered is not in the answer at all.
	 *
	 * @param string $key    The exact meta key, 1 to 255 bytes.
	 * @param int[]  $ids    The posts (the terms of a term reader): a list of positive IDs in strictly ascending order, at most 500; empty for none.
	 * @param int    $budget The most bytes the values of the prefix may take (their length and 256 per row), at least 1.
	 * @return array{covered: int, values: array<int, string>}
	 * @throws InvalidArgumentException When the key, the list or the budget is not valid; checked in that order, before anything is asked of the database.
	 * @throws SourceError              QUERY_FAILED when the database fails or the answer is not made of the expected cells; MEMORY_BUDGET when the row of the first post does not fit or the chosen rows no longer fit when they are loaded; ORDER_BROKEN when the rows are not the ones that were measured, or when the site frame of the reader cannot be proven or is not the one it is bound to (checked before and after every statement and before the answer is returned; for a list that is not empty only).
	 */
	public function read( string $key, array $ids, int $budget ): array {
		$refusal = $this->refusal( $key, $ids, $budget );

		if ( null !== $refusal ) {
			$error = new InvalidArgumentException( $refusal );

			throw $error;
		}

		if ( array() === $ids ) {
			return self::result( 0, array() );
		}

		$frame   = $this->frame();
		$mapping = $this->mapping();
		$result  = self::flow(
			fn ( string $format, int|string ...$values ): ?string => $this->prepared_in( $frame, $format, ...$values ),
			fn ( string $statement, bool $objects ): ?array => $this->answer_in( $frame, $statement, $objects ),
			$mapping,
			$key,
			$ids,
			$budget
		);

		$frame->check();

		return $result;
	}

	/**
	 * How many of the first costs fit the budget, a pure function: the length of the longest run of costs, from the first,
	 * that adds up to the budget at most. A cost that is null cannot be held by any integer budget and ends the run. What
	 * is left of the budget is compared with the next cost, so no addition can overflow.
	 *
	 * @param array<int, int|null> $costs  The cost of each post in order, 0 for a post that has no value.
	 * @param int                  $budget The budget.
	 */
	public static function covered( array $costs, int $budget ): int {
		$left  = $budget;
		$count = 0;

		foreach ( $costs as $cost ) {
			if ( null === $cost || $cost > $left ) {
				break;
			}

			$left -= $cost;

			++$count;
		}

		return $count;
	}

	/**
	 * The two statements and the checks of their answers, with the database reduced to the two closures it is asked through.
	 *
	 * @param Closure                                          $prepare Fills the placeholders of a statement: ( string $format, int|string ...$values ): ?string.
	 * @param Closure                                          $run     Runs a statement: ( string $statement, bool $objects ): ?array; the rows (as arrays with the names of the columns as keys when $objects is false) or null when the database failed.
	 * @param array{table: string, object: string, id: string} $mapping The table of the meta rows, its column of the object and its column that identifies a row, as the mapping fixes them.
	 * @param string                                           $key     The exact meta key.
	 * @param int[]                                            $ids     The posts, ascending, at least one.
	 * @param int                                              $budget  The budget.
	 * @return array{covered: int, values: array<int, string>}
	 * @throws SourceError As read() does.
	 */
	private static function flow( Closure $prepare, Closure $run, array $mapping, string $key, array $ids, int $budget ): array {
		$rows    = self::measure( $prepare, $run, $mapping, $key, $ids );
		$covered = self::fit( $ids, $rows, $budget );
		$chosen  = array();

		foreach ( array_slice( $ids, 0, $covered ) as $id ) {
			if ( isset( $rows[ $id ] ) && ! $rows[ $id ]['null'] ) {
				$chosen[ $id ] = $rows[ $id ]['meta_id'];
			}
		}

		return self::result( $covered, array() === $chosen ? array() : self::load( $prepare, $run, $mapping, $key, $chosen, $budget ) );
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine.
	 *
	 * @param string $key    The key.
	 * @param int[]  $ids    The posts.
	 * @param int    $budget The budget.
	 */
	private function refusal( string $key, array $ids, int $budget ): ?string {
		if ( '' === $key || strlen( $key ) > self::MAX_KEY_BYTES ) {
			return self::INVALID_KEY;
		}

		$invalid = $this->users ? self::INVALID_USER_IDS : ( $this->terms ? self::INVALID_TERM_IDS : self::INVALID_IDS );

		if ( count( $ids ) > self::MAX_IDS || ! array_is_list( $ids ) ) {
			return $invalid;
		}

		$previous = 0;

		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id <= $previous ) {
				return $invalid;
			}

			$previous = $id;
		}

		return $budget < 1 ? self::INVALID_BUDGET : null;
	}

	/**
	 * The measuring statement: for the posts of the list that have a row of the key, the meta_id of the first one, the byte
	 * length of its value and whether it is NULL, nothing else. Everything the database says is checked before any of it is
	 * used.
	 *
	 * @param Closure                                          $prepare Fills the placeholders of a statement.
	 * @param Closure                                          $run     Runs a statement.
	 * @param array{table: string, object: string, id: string} $mapping The table of the mapping, its column of the object and its column that identifies a row.
	 * @param string                                           $key     The exact meta key.
	 * @param int[]                                            $ids     The posts, ascending.
	 * @return array<int, array{meta_id: int, cost: int|null, null: bool}> The rows by post ID, in ascending order of the post; a cost that no integer budget can hold is null.
	 * @throws SourceError When the database fails, a row is not made of the four cells, a cell is not a whole number, a post is not one that was asked about or is repeated or out of order, or there are more rows than posts.
	 */
	private static function measure( Closure $prepare, Closure $run, array $mapping, string $key, array $ids ): array {
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		$query = self::piece(
			$prepare,
			'SELECT lowest.object_id AS object_id, lowest.meta_id AS meta_id, COALESCE( OCTET_LENGTH( picked.meta_value ), 0 ) AS value_bytes, ( picked.meta_value IS NULL ) AS value_null FROM ( SELECT %i AS object_id, MIN( %i ) AS meta_id FROM %i WHERE %i IN (' . $marks . ') AND meta_key = %s AND meta_key = CAST( %s AS BINARY ) GROUP BY %i ) AS lowest INNER JOIN %i AS picked ON picked.%i = lowest.meta_id ORDER BY lowest.object_id ASC',
			...array_merge( array( $mapping['object'], $mapping['id'], $mapping['table'], $mapping['object'] ), $ids, array( $key, $key, $mapping['object'], $mapping['table'], $mapping['id'] ) )
		);

		$found = $run( $query, false );

		if ( ! is_array( $found ) || ! array_is_list( $found ) ) {
			throw SourceError::query_failed();
		}

		if ( count( $found ) > count( $ids ) ) {
			throw SourceError::order_broken();
		}

		$wanted = array_flip( $ids );
		$rows   = array();
		$last   = 0;

		foreach ( $found as $row ) {
			if ( ! is_array( $row ) || array( 'object_id', 'meta_id', 'value_bytes', 'value_null' ) !== array_keys( $row ) ) {
				throw SourceError::query_failed();
			}

			$object_id = self::whole( $row['object_id'] );
			$meta_id   = self::whole( $row['meta_id'] );
			$bytes     = self::whole( $row['value_bytes'] );
			$null      = self::whole( $row['value_null'] );

			if ( null === $object_id || null === $meta_id || null === $bytes || null === $null || $null > 1 ) {
				throw SourceError::query_failed();
			}

			if ( $object_id <= $last || ! isset( $wanted[ $object_id ] ) ) {
				throw SourceError::order_broken();
			}

			$last = $object_id;

			$rows[ $object_id ] = array(
				'meta_id' => $meta_id,
				'cost'    => 1 === $null ? 0 : ( $bytes > PHP_INT_MAX - self::ROW_OVERHEAD ? null : $bytes + self::ROW_OVERHEAD ),
				'null'    => 1 === $null,
			);
		}

		return $rows;
	}

	/**
	 * How many of the posts, from the first, are covered by the budget. At least one: a first post whose row alone does not
	 * fit cannot be served.
	 *
	 * @param int[]                                                       $ids    The posts, ascending, at least one.
	 * @param array<int, array{meta_id: int, cost: int|null, null: bool}> $rows   What measure() found, by post ID.
	 * @param int                                                         $budget The budget.
	 * @throws SourceError MEMORY_BUDGET when the first post does not fit.
	 */
	private static function fit( array $ids, array $rows, int $budget ): int {
		$costs = array();

		foreach ( $ids as $id ) {
			$costs[] = isset( $rows[ $id ] ) ? $rows[ $id ]['cost'] : 0;
		}

		$covered = self::covered( $costs, $budget );

		if ( 0 === $covered ) {
			throw SourceError::memory_budget();
		}

		return $covered;
	}

	/**
	 * The loading statement: the values of the chosen rows, in the same SELECT as the aggregate guard over the same rows.
	 * Each row has to be exactly the next one that was chosen and carry exactly the three cells before its value is used.
	 *
	 * @param Closure                                          $prepare Fills the placeholders of a statement.
	 * @param Closure                                          $run     Runs a statement.
	 * @param array{table: string, object: string, id: string} $mapping The table of the mapping, its column of the object and its column that identifies a row.
	 * @param string                                           $key     The exact meta key.
	 * @param array<int, int>                                  $chosen  The chosen rows: the meta_id (the umeta_id for users) by post ID, in ascending order of the post, at least one.
	 * @param int                                              $budget  The budget the guard repeats.
	 * @return array<int, string> The stored text of each chosen row, by post ID.
	 * @throws SourceError MEMORY_BUDGET when nothing comes back (the guard kept the rows back, or they are gone); QUERY_FAILED when the database fails or a row is not made of the three cells; ORDER_BROKEN when the rows are not the chosen ones in the same order or a value became NULL.
	 */
	private static function load( Closure $prepare, Closure $run, array $mapping, string $key, array $chosen, int $budget ): array {
		$meta_ids = array_values( $chosen );
		$marks    = implode( ',', array_fill( 0, count( $meta_ids ), '%d' ) );
		$total    = 'SELECT COALESCE( SUM( COALESCE( OCTET_LENGTH( measured.meta_value ), 0 ) + ' . self::ROW_OVERHEAD . ' ), 0 ) AS total_bytes FROM %i AS measured WHERE measured.%i IN (' . $marks . ') AND measured.meta_key = CAST( %s AS BINARY )';

		$query = self::piece(
			$prepare,
			'SELECT complete.%i AS meta_id, complete.%i AS object_id, complete.meta_value AS meta_value FROM %i AS complete CROSS JOIN ( ' . $total . ' ) AS budget WHERE complete.%i IN (' . $marks . ') AND complete.meta_key = CAST( %s AS BINARY ) AND budget.total_bytes <= %d ORDER BY complete.%i ASC',
			...array_merge( array( $mapping['id'], $mapping['object'], $mapping['table'], $mapping['table'], $mapping['id'] ), $meta_ids, array( $key, $mapping['id'] ), $meta_ids, array( $key, $budget, $mapping['object'] ) )
		);

		$found = $run( $query, false );

		if ( ! is_array( $found ) ) {
			throw SourceError::query_failed();
		}

		if ( array() === $found ) {
			// The guard keeps every row back once the chosen rows are above the budget (they grew after they were measured); rows that are gone leave nothing either. The prefix is not what was measured.
			throw SourceError::memory_budget();
		}

		if ( ! array_is_list( $found ) ) {
			throw SourceError::query_failed();
		}

		if ( count( $found ) !== count( $chosen ) ) {
			throw SourceError::order_broken();
		}

		$values   = array();
		$position = 0;

		foreach ( $chosen as $object_id => $meta_id ) {
			$row = $found[ $position ];

			++$position;

			if ( ! is_array( $row ) || array( 'meta_id', 'object_id', 'meta_value' ) !== array_keys( $row ) ) {
				throw SourceError::query_failed();
			}

			if ( self::whole( $row['meta_id'] ) !== $meta_id || self::whole( $row['object_id'] ) !== $object_id || ! is_string( $row['meta_value'] ) ) {
				throw SourceError::order_broken();
			}

			$values[ $object_id ] = $row['meta_value'];
		}

		return $values;
	}

	/**
	 * The names of the mapping: the meta table as the database names it when this call runs (the user meta table of a user
	 * reader, the term meta table of a term reader, the post meta table otherwise), its column of the object and its column
	 * that identifies a row. Never a name that a caller gave.
	 *
	 * @return array{table: string, object: string, id: string}
	 * @throws SourceError QUERY_FAILED when the database does not name the table.
	 */
	private function mapping(): array {
		$table = (string) ( $this->users ? $this->database->usermeta : ( $this->terms ? $this->database->termmeta : $this->database->postmeta ) );

		if ( '' === $table ) {
			throw SourceError::query_failed();
		}

		return array_merge( array( 'table' => $table ), self::columns( $this->terms, $this->users ) );
	}

	/**
	 * The two columns of a mapping, fixed here: the column of the meta table that holds the object, and the one that
	 * identifies a row of the table. Users win over terms, which win over posts.
	 *
	 * @param bool $terms Whether the mapping is that of terms.
	 * @param bool $users Whether the mapping is that of users.
	 * @return array{object: string, id: string}
	 */
	private static function columns( bool $terms, bool $users ): array {
		return array(
			'object' => $users ? self::USER_COLUMN : ( $terms ? self::TERM_COLUMN : self::POST_COLUMN ),
			'id'     => $users ? self::USER_META_ID_COLUMN : self::META_ID_COLUMN,
		);
	}

	/**
	 * Fills the placeholders of a statement made of literal text and placeholders only: whole numbers, texts and table names.
	 *
	 * @param Closure    $prepare   Fills the placeholders.
	 * @param string     $format    Statement with %d, %s and %i placeholders only.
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
	 * Fills the placeholders of a statement with the database handle.
	 *
	 * @param string     $format    Statement with %d, %s and %i placeholders only.
	 * @param int|string ...$values One value for each placeholder.
	 * @return string|null The statement, null when the database gives none.
	 */
	private function prepared( string $format, int|string ...$values ): ?string {
		$statement = $this->database->prepare( $format, ...$values );

		return is_string( $statement ) ? $statement : null;
	}

	/**
	 * Fills the placeholders of a statement with the database handle, inside the site frame: the frame is checked before and after.
	 *
	 * @param MetaSiteFrame $frame     The frame of the reader.
	 * @param string        $format    Statement with %d, %s and %i placeholders only.
	 * @param int|string    ...$values One value for each placeholder.
	 * @return string|null The statement, null when the database gives none.
	 * @throws SourceError ORDER_BROKEN when the frame is not the current one before or after the call.
	 */
	private function prepared_in( MetaSiteFrame $frame, string $format, int|string ...$values ): ?string {
		$frame->check();

		$statement = $this->prepared( $format, ...$values );

		$frame->check();

		return $statement;
	}

	/**
	 * Runs a statement with the database handle, inside the site frame: the frame is checked before and after, and what the database answered is dropped when the frame moved.
	 *
	 * @param MetaSiteFrame $frame     The frame of the reader.
	 * @param string        $statement The statement.
	 * @param bool          $objects   Whether the rows are objects (true) or arrays with the names of the columns as keys.
	 * @return array<array-key, mixed>|null The answer, null when the database reports an error or the answer is not an array.
	 * @throws SourceError ORDER_BROKEN when the frame is not the current one before or after the call.
	 */
	private function answer_in( MetaSiteFrame $frame, string $statement, bool $objects ): ?array {
		$frame->check();

		$found = $this->answer( $statement, $objects );

		$frame->check();

		return $found;
	}

	/**
	 * Runs a statement with the database handle. An error of the database, or an answer that is not a list of rows, is the
	 * same failure: WordPress answers a failed statement with an empty list and says so only in last_error.
	 *
	 * @param string $statement The statement.
	 * @param bool   $objects   Whether the rows are objects (true) or arrays with the names of the columns as keys.
	 * @return array<array-key, mixed>|null The answer, null when the database reports an error or the answer is not an array.
	 */
	private function answer( string $statement, bool $objects ): ?array {
		$found = $this->database->get_results( $statement, $objects ? OBJECT : ARRAY_A );

		return '' === $this->database->last_error && is_array( $found ) ? $found : null;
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
	 * The answer of read().
	 *
	 * @param int                $covered How many posts of the list are covered.
	 * @param array<int, string> $values  The stored text of each covered post that has a value, by post ID.
	 * @return array{covered: int, values: array<int, string>}
	 */
	private static function result( int $covered, array $values ): array {
		return array(
			'covered' => $covered,
			'values'  => $values,
		);
	}
}
