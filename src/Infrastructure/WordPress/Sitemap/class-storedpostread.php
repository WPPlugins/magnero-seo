<?php
/**
 * One post of the posts table as a positively observed, bounded read: the row, or the proof that there is none.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use stdClass;
use Throwable;
use WP_Post;
use wpdb;

/**
 * Reads the stored row of ONE post by its exact ID with one bounded statement, and tells apart what get_post() and WP_Post::get_instance() cannot: a post that is positively not there (ABSENT), a post that is
 * there and complete (PRESENT) and everything that is not known (UNAVAILABLE). WordPress answers a cache miss with get_row() and gives false both for "no such row" and for a read that failed; here only a
 * statement that is proven to have run, and that returned no row at all, is ABSENT. This is complete positive row evidence for a later snapshot. It is not a durable receipt, it does not say whether a post may be
 * shown, and nothing is written, cached or hooked.
 *
 * What read() answers: exactly {status: string, post: WP_Post|null}. PRESENT has a complete WP_Post (the 23 core columns, raw, with filter "raw"), ABSENT and UNAVAILABLE have null. An independent
 * call with an ID that is not a positive integer is UNAVAILABLE and nothing is asked of the origin or the database and the latch is untouched: it is never taken for a known deletion. A call that arrives while
 * another one runs poisons the running one even when its ID is invalid. Beyond that validated post nothing is returned, logged or kept: no raw or unvalidated row (a refused row never leaves the class), no SQL text, no database error, no exception.
 * Unpublished posts, private posts, attachments and every other type or status are PRESENT; whether to use them is the policy of the caller, which can exclude them with evidence.
 *
 * The statement. The origin (an AuthorityContext, of which the object keeps its own clone) gives the pinned database object, blog and prefix. The posts table must be exactly the captured prefix followed by
 * "posts", a plain name of at most 64 characters: only the conventional WordPress table is read, a different one is unknown. The statement is prepared from literal text with %i, %d only (no SELECT *, no filter of
 * a query hook, no WP_Query): an explicit projection of the 23 core columns in the core order, over a derived table that adds row_bytes, the server's own count of 4096 plus the byte length of each of the 14 text
 * columns (NULL counting as empty). The outer SELECT hands over each of those 14 columns only when row_bytes is within MAX_ROW_BYTES and sends NULL otherwise, so a post that is too large never moves its text
 * into PHP; the nine columns of fixed width (ID, the four dates and the four numbers) are sent regardless. At most two rows are asked for: a second row can only be a statement that is lying. The same bound is
 * used everywhere; a text is never cut.
 *
 * What counts as an answer. The statement is prepared in full, the result buffers of the database object are flushed immediately before get_results(), and the answer counts only when it is a list of at most two
 * rows, last_error is empty and last_query is exactly the prepared text (a statement that a hook dropped leaves neither text nor rows after the flush, so an empty answer of a dropped statement is not an
 * absence). The origin and the posts table are proven again before the answer is looked at, even an empty one. Only the empty list, with all of that proof, is ABSENT. Two rows, a row of another shape, a
 * foreign ID, a row above the bound and a failed or unknown answer are UNAVAILABLE, never absent.
 *
 * The row. Exactly the 24 expected keys (the 23 core columns and row_bytes) and nothing else, in any order. ID is the requested one; row_bytes is a canonical whole number from 4096 to MAX_ROW_BYTES and must equal
 * 4096 plus the byte length of the 14 texts as PHP counts them; every text is a string (an SQL NULL is unknown, it is the sign of an oversized row); the four dates are strings and keep their stored spelling,
 * the zero date included; ID, post_author, post_parent and comment_count are canonical whole numbers of at least 0 and menu_order a canonical signed whole number, each within PHP_INT_MAX (nothing is clamped
 * or cast from a float, null, bool or array); post_type and post_status are not empty. The WP_Post is the one that get_post() makes of a row of the database without its cache: sanitize_post( "raw" ) only
 * casts ID, post_parent and menu_order to integers and marks the object raw, so that is done here directly, the other columns as the database gave them. No get_post(), sanitize_post(), cache, hook, metadata, term
 * or user is touched, and the WP_Post constructor only copies the properties.
 *
 * The order. A latch is set before the first call that leaves this class (the origin included); a read() that arrives while another one runs (from an origin callback or a database hook, on this instance) is
 * UNAVAILABLE and poisons the running call for good, which looks at the poison again after every outside call. The whole origin and the posts table are proven (the origin last, after the table was read again; no atomicity is claimed) before and after prepare() (whose answer must also be a non-blank string), before and after
 * flush(), after the query and before the answer, and the first refusal or Throwable ends the call with no later statement. The database, the table and the captured site are kept in local variables of one
 * call and are never rebound. The latch and the poison are cleared in finally, for the next independent call.
 *
 * Known limits, as everywhere around the context: one statement is atomic only as far as the store is consistent inside a statement; a switch away and back that happens invisibly inside one outside call, a
 * database object that lies consistently (a caching replacement that leaves the right last_query), and a post that is changed right after the statement are not seen here. Nothing of the metadata, the
 * template, the advanced schema or the stability of a whole snapshot is proven by this read.
 */
final class StoredPostRead {

	/**
	 * The post is stored and its row is complete.
	 */
	public const PRESENT = 'present';

	/**
	 * The statement ran, was proven, and found no row for the ID.
	 */
	public const ABSENT = 'absent';

	/**
	 * Nothing is known: a refusal, a failure, a malformed, foreign, duplicate or oversized answer.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The most bytes of one row (4096 and the 14 texts) whose texts are transferred.
	 */
	private const MAX_ROW_BYTES = 4194304;

	/**
	 * Bytes counted for every row on top of its text.
	 */
	private const ROW_OVERHEAD = 4096;

	/**
	 * The most rows the statement may give; a second one is a statement that lies.
	 */
	private const MAX_ROWS = 2;

	/**
	 * The pattern of the table name and the prefix: 1 to 64 letters, digits and underscores.
	 */
	private const PLAIN = '/\A[A-Za-z0-9_]{1,64}\z/D';

	/**
	 * The 23 core columns of the posts table in the order of the projection.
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
	 * The 14 columns of variable length: their byte length is what the bound measures.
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
	 * The four dates, strings that keep their stored spelling.
	 */
	private const DATE_COLUMNS = array( 'post_date', 'post_date_gmt', 'post_modified', 'post_modified_gmt' );

	/**
	 * The columns that are canonical whole numbers of at least 0 besides ID.
	 */
	private const COUNT_COLUMNS = array( 'post_author', 'post_parent', 'comment_count' );

	/**
	 * This object's own copy of the origin that every outside call is proven against.
	 *
	 * @var AuthorityContext
	 */
	private AuthorityContext $origin;

	/**
	 * Whether a read is running on this instance.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Whether a read arrived while the running one was outside of this class. Sticky until the running call ends.
	 *
	 * @var bool
	 */
	private bool $poisoned = false;

	/**
	 * Creates the reader. Observes no environment and sends no statement.
	 *
	 * @param AuthorityContext $origin The origin of every read (a clone is kept).
	 */
	public function __construct( AuthorityContext $origin ) {
		$this->origin = clone $origin;
	}

	/**
	 * The stored post with this ID, as it was observed now (see the class comment).
	 *
	 * @param int $post_id The ID of the post, at least 1.
	 * @return array{status: string, post: WP_Post|null}
	 */
	public function read( int $post_id ): array {
		// A nested call poisons the running one whatever its ID is, an invalid one included.
		if ( $this->busy ) {
			$this->poisoned = true;

			return self::answer( self::UNAVAILABLE, null );
		}

		// An independent invalid ID asks nothing of the origin or the database and leaves the latch alone.
		if ( $post_id < 1 ) {
			return self::answer( self::UNAVAILABLE, null );
		}

		$this->busy     = true;
		$this->poisoned = false;

		try {
			return $this->observe( $post_id );
		} catch ( Throwable ) {
			return self::answer( self::UNAVAILABLE, null );
		} finally {
			$this->busy     = false;
			$this->poisoned = false;
		}
	}

	/**
	 * The one statement, fenced by the origin and the table. The latch is already set.
	 *
	 * @param int $post_id The ID, at least 1.
	 * @return array{status: string, post: WP_Post|null}
	 *
	 * @phpstan-impure
	 */
	private function observe( int $post_id ): array {
		$none  = self::answer( self::UNAVAILABLE, null );
		$frame = $this->origin->enter();

		if ( null === $frame || $this->poisoned ) {
			return $none;
		}

		$database = $frame['db'];
		$table    = self::table( $database, $frame['prefix'] );

		if ( null === $table || ! $this->holds( $frame, $table ) ) {
			return $none;
		}

		$statement = $database->prepare( self::format(), ...self::values( $table, $post_id ) );

		if ( ! is_string( $statement ) || '' === trim( $statement ) || ! $this->holds( $frame, $table ) ) {
			return $none;
		}

		// Nothing of an earlier statement may be left for this one to be mistaken for: a statement that a hook drops before it runs then leaves no text to match and no rows.
		$database->flush();

		if ( ! $this->holds( $frame, $table ) ) {
			return $none;
		}

		$rows  = $database->get_results( $statement, ARRAY_A );
		$error = $database->last_error;
		$query = $database->last_query;

		// The origin and the table are proven before even an empty answer is read.
		if ( ! $this->holds( $frame, $table ) ) {
			return $none;
		}

		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > self::MAX_ROWS || '' !== $error || $statement !== $query ) {
			return $none;
		}

		if ( array() === $rows ) {
			return $this->holds( $frame, $table ) ? self::answer( self::ABSENT, null ) : $none;
		}

		if ( 1 !== count( $rows ) ) {
			return $none;
		}

		$post = self::post( $rows[0], $post_id );

		if ( null === $post || ! $this->holds( $frame, $table ) ) {
			return $none;
		}

		return self::answer( self::PRESENT, $post );
	}

	/**
	 * Whether the whole cloned origin still gives the captured site, the posts table is still the one captured and no read arrived meanwhile. Any Throwable is "no".
	 *
	 * @param array  $frame The site captured at the start of the call.
	 * @param string $table The posts table captured at the start of the call.
	 * @phpstan-param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame
	 *
	 * @phpstan-impure
	 */
	private function holds( array $frame, string $table ): bool {
		if ( $this->poisoned ) {
			return false;
		}

		try {
			$now = $this->origin->enter();

			if ( null === $now || $now !== $frame || self::table( $frame['db'], $frame['prefix'] ) !== $table ) {
				return false;
			}

			// The table getter is code outside of this class that could have moved the origin: the origin is proven once more, after it, so that it is the last outside proof.
			if ( $this->origin->enter() !== $frame ) {
				return false;
			}
		} catch ( Throwable ) {
			return false;
		}

		return ! $this->poisoned_now();
	}

	/**
	 * Whether a nested read arrived while the running one was outside of this class. The origin and the table getter are code outside of this class that can call read() again and set the latch, so the
	 * latch is observed again at the end of every check and is never concluded from the value seen at its start. It is a fresh read of the property at each call and writes nothing, so it is not marked impure: its
	 * purpose is that the end of holds() asks a new expression, not the property that the test at the start of holds() narrowed.
	 */
	private function poisoned_now(): bool {
		return $this->poisoned;
	}

	/**
	 * The posts table of a database object, only when it is the conventional one: the prefix of the site and "posts", plain and at most 64 characters. Null for anything else.
	 *
	 * @param wpdb   $database The database object.
	 * @param string $prefix   The captured prefix of the site.
	 *
	 * @phpstan-impure
	 */
	private static function table( wpdb $database, string $prefix ): ?string {
		// The stub declares the name as a string, but the live object may not have it: it is observed as a raw value and judged below.
		$table = self::observed( $database, 'posts' );

		if ( ! is_string( $table ) || $table !== $prefix . 'posts' || 1 !== preg_match( self::PLAIN, $table ) ) {
			return null;
		}

		return $table;
	}

	/**
	 * The format of the statement, made of literal text and placeholders only: the identifiers of the columns come from the constants above, the table, the ID, the bound and the limits are placeholders.
	 */
	private static function format(): string {
		$outer = array();

		foreach ( self::CORE_COLUMNS as $column ) {
			$outer[] = in_array( $column, self::TEXT_COLUMNS, true )
				? 'CASE WHEN stored.row_bytes <= %d THEN stored.' . $column . ' ELSE NULL END AS ' . $column
				: 'stored.' . $column;
		}

		$sizes = array();

		foreach ( self::TEXT_COLUMNS as $column ) {
			$sizes[] = 'COALESCE( OCTET_LENGTH( p.' . $column . ' ), 0 )';
		}

		$inner = array();

		foreach ( self::CORE_COLUMNS as $column ) {
			$inner[] = 'p.' . $column;
		}

		return 'SELECT ' . implode( ', ', $outer ) . ', stored.row_bytes'
			. ' FROM ( SELECT ' . implode( ', ', $inner ) . ', ( %d + ' . implode( ' + ', $sizes ) . ' ) AS row_bytes FROM %i AS p WHERE p.ID = %d LIMIT %d ) AS stored LIMIT %d';
	}

	/**
	 * The values of the placeholders of format(), in the order they appear: the bound for each of the 14 texts, the share per row, the table, the ID and the two limits.
	 *
	 * @param string $table   The posts table.
	 * @param int    $post_id The ID.
	 * @return array<int, int|string>
	 */
	private static function values( string $table, int $post_id ): array {
		return array_merge(
			array_fill( 0, count( self::TEXT_COLUMNS ), self::MAX_ROW_BYTES ),
			array( self::ROW_OVERHEAD, $table, $post_id, self::MAX_ROWS, self::MAX_ROWS )
		);
	}

	/**
	 * The complete post of the one row, null when the row is not exactly what the statement was made to give (see the class comment). Nothing is indexed before the keys are proven.
	 *
	 * @param mixed $row     The row as the database gave it.
	 * @param int   $post_id The requested ID.
	 */
	private static function post( mixed $row, int $post_id ): ?WP_Post {
		if ( ! is_array( $row ) || count( $row ) !== count( self::CORE_COLUMNS ) + 1 || ! array_key_exists( 'row_bytes', $row ) ) {
			return null;
		}

		foreach ( self::CORE_COLUMNS as $column ) {
			if ( ! array_key_exists( $column, $row ) ) {
				return null;
			}
		}

		$id    = self::whole( $row['ID'] );
		$bytes = self::whole( $row['row_bytes'] );

		if ( $id !== $post_id || null === $bytes || $bytes < self::ROW_OVERHEAD || $bytes > self::MAX_ROW_BYTES ) {
			return null;
		}

		$counted = self::ROW_OVERHEAD;

		foreach ( self::TEXT_COLUMNS as $column ) {
			$text = $row[ $column ];

			if ( ! is_string( $text ) ) {
				return null;
			}

			$counted += strlen( $text );

			if ( $counted > self::MAX_ROW_BYTES ) {
				return null;
			}
		}

		if ( $counted !== $bytes || '' === $row['post_type'] || '' === $row['post_status'] ) {
			return null;
		}

		foreach ( self::DATE_COLUMNS as $column ) {
			if ( ! is_string( $row[ $column ] ) ) {
				return null;
			}
		}

		foreach ( self::COUNT_COLUMNS as $column ) {
			if ( null === self::whole( $row[ $column ] ) ) {
				return null;
			}
		}

		$order = self::signed( $row['menu_order'] );

		if ( null === $order ) {
			return null;
		}

		$object = new stdClass();

		foreach ( self::CORE_COLUMNS as $column ) {
			$object->$column = $row[ $column ];
		}

		// What sanitize_post( "raw" ) does to a row: the three integer columns are cast, nothing else changes, and the object is marked raw.
		$object->ID          = $id;
		$object->post_parent = (int) self::whole( $row['post_parent'] );
		$object->menu_order  = $order;
		$object->filter      = 'raw';

		return new WP_Post( $object );
	}

	/**
	 * A whole number of at least 0 from a cell of the database: an integer, or the digits of one without sign, space or leading zero that fit an integer. The digits are compared with those of the largest
	 * integer before they are cast, so a long number never turns into another one. Null for anything else.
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

		return self::fits( $value, (string) PHP_INT_MAX ) ? (int) $value : null;
	}

	/**
	 * A signed whole number from a cell of the database: an integer, or canonical decimal digits (no plus sign, no space, no leading zero, no minus zero) within the range of an integer. Null for anything else.
	 *
	 * @param mixed $value The cell.
	 */
	private static function signed( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}

		if ( ! is_string( $value ) || 1 !== preg_match( '/^(?:0|-?[1-9][0-9]*)$/D', $value ) ) {
			return null;
		}

		if ( '-' !== $value[0] ) {
			return self::fits( $value, (string) PHP_INT_MAX ) ? (int) $value : null;
		}

		$digits = substr( $value, 1 );

		if ( ! self::fits( $digits, substr( (string) PHP_INT_MIN, 1 ) ) ) {
			return null;
		}

		return substr( (string) PHP_INT_MIN, 1 ) === $digits ? PHP_INT_MIN : -( (int) $digits );
	}

	/**
	 * Whether canonical digits are not above the digits of a limit, compared as text so that nothing overflows.
	 *
	 * @param string $digits The digits, without leading zero.
	 * @param string $limit  The digits of the largest value allowed.
	 */
	private static function fits( string $digits, string $limit ): bool {
		return strlen( $digits ) < strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) <= 0 );
	}

	/**
	 * The answer of read().
	 *
	 * @param string       $status One of PRESENT, ABSENT, UNAVAILABLE.
	 * @param WP_Post|null $post   The post of a PRESENT answer, null otherwise.
	 * @return array{status: string, post: WP_Post|null}
	 */
	private static function answer( string $status, ?WP_Post $post ): array {
		return array(
			'status' => $status,
			'post'   => $post,
		);
	}

	/**
	 * One property of the live database object exactly as it is now: its value, or null when it is unset or null (the same isset() test as before, which also asks the magic method of the object). The
	 * declared type of the property is not trusted, only this observation.
	 *
	 * @param wpdb   $database The database object.
	 * @param string $name     The property name.
	 */
	private static function observed( wpdb $database, string $name ): mixed {
		return isset( $database->$name ) ? $database->$name : null;
	}
}
