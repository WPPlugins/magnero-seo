<?php
/**
 * The bounded keyset queries that name the posts a special output may look at.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\Route as SitemapRoute;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\NewsWindow;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use RuntimeException;
use wpdb;

/**
 * Real, prepared, bounded statements that answer "which posts" and nothing else: they return the IDs (and for the date ordered ones the stored GMT
 * date text) of at most BATCH_ROWS posts, never a body, a meta value or a count of the whole site. Every statement names the posts table and the meta
 * table through identifier placeholders, every value through a placeholder, takes a keyset condition instead of an offset and ends in a LIMIT. A page
 * of IDs is then loaded by RowLoader (which measures the rows on the database server before a body reaches PHP) and its documents by the bounded
 * meta reader of the sitemap; a post that is not in a statement's answer is never loaded.
 *
 * What they select, always: published posts of the given post types without a password. Whether such a post is public, indexable and canonical is
 * decided later by the shared indexing policy; these statements only keep the number of rows that reach that decision small.
 *
 *  - with_meta_after(): the posts that HAVE a row of one of the given meta keys, ascending by ID after a cursor (EXISTS on the meta table, so a post with
 *    two rows is still one candidate). The video sitemap and its windows are made of these.
 *  - count_with_meta(): how many posts have such a row, one number, for the index of the video files and the status.
 *  - recent(): the posts whose GMT publication date is inside a window, newest first, keyset on (date, ID). The condition on the local date column
 *    is a safe superset (the local date is the GMT date plus an offset of at most 14 hours; one day of margin is taken) that lets the index on
 *    (type, status, date) answer without reading the older posts. The news sitemap is made of these.
 *  - duplicated(): of a list of posts, the ones that have MORE THAN ONE row of an exact meta key (matched on bytes, as Rows matches it). One statement for the
 *    whole batch. The bounded meta reader of the sitemap answers a single read with the FIRST row of a key and does not say that there were more, so the
 *    sources ask this about the keys they read and treat a post with two rows as unreadable, never as a unique valid document. The podcast feed is made of
 *    with_meta_after(): it walks the posts that have episode fields in the order of their IDs.
 *
 * A database error is a SourceError (QUERY_FAILED) with a fixed message: the statement and the database message never leave this class. So is an answer that
 * cannot be shown to belong to the statement: the buffer of the database is cleared before the statement and the answer counts only when the last query of the database
 * is that exact statement with no error (see rows()); a statement that was stopped or replaced on its way is never read as an empty answer or as the previous one.
 *
 * Inside a routed operation a copy made by with_guard() proves the operation at every explicit boundary of a call: at its entry, before and after the preparation of the statement, the flush of the result buffer and
 * the query, and once more before the answer is handed on, so an answer that was read after the operation lost its site is never published (a genuine empty answer included). Each public method has its own latch of
 * that copy, set before the guard is asked and released when the call ends, so a method that is reached again by itself while it runs (through the guard, a filter or the database) is refused with a fixed text before
 * anything is asked of the database. Without a guard nothing of this applies: the statements, the checks and the errors are the ones above. What happens inside one call of the database (a driver, a "query" filter) is not
 * seen, and nothing here undoes it; only the next explicit call is stopped.
 */
final class Candidates {

	/**
	 * The fixed text of the refusal of a method that is reached again while it runs.
	 */
	private const REENTERED = 'The special candidate read is already running.';

	/**
	 * The public methods that are running on a guarded copy, by name.
	 *
	 * @var array<string, true>
	 */
	private array $running = array();

	/**
	 * Creates the reader. Nothing is asked of the database, the environment or the guard here.
	 *
	 * @param wpdb                $database The database of WordPress.
	 * @param OperationGuard|null $guard    The proof of a routed operation; null for a reader that is used on its own.
	 */
	public function __construct( private readonly wpdb $database, private readonly ?OperationGuard $guard = null ) {
	}

	/**
	 * The same reader of the same database with another guard. Pure: the copy has its own latches and nothing is asked here.
	 *
	 * @param OperationGuard $guard The proof of the routed operation the copy works in.
	 */
	public function with_guard( OperationGuard $guard ): self {
		return new self( $this->database, $guard );
	}

	/**
	 * The posts that have a row of one of the meta keys, ascending by ID, after a cursor.
	 *
	 * @param array<int, string> $types The post types.
	 * @param array<int, string> $keys  The exact meta keys.
	 * @param int                $after The cursor: the last ID before this page, at least 0.
	 * @param int                $limit The most IDs, 1 to BATCH_ROWS.
	 * @return array<int, int> The IDs, strictly ascending, all greater than the cursor.
	 * @throws SourceError When the database fails or the answer is not what was asked for (and an InvalidArgumentException is thrown when a type, a key, the cursor or the limit is not valid).
	 */
	public function with_meta_after( array $types, array $keys, int $after, int $limit ): array {
		return $this->operate( 'with_meta_after', fn (): array => $this->ids_after( $types, $keys, $after, $limit ) );
	}

	/**
	 * The IDs of with_meta_after().
	 *
	 * @param array<int, string> $types The post types.
	 * @param array<int, string> $keys  The exact meta keys.
	 * @param int                $after The cursor.
	 * @param int                $limit The most IDs.
	 * @return array<int, int>
	 * @throws SourceError When the database fails or the answer is not what was asked for.
	 */
	private function ids_after( array $types, array $keys, int $after, int $limit ): array {
		self::check_types( $types );
		self::check_keys( $keys );
		self::check_limit( $limit );

		if ( $after < 0 ) {
			$error = new InvalidArgumentException( 'The cursor of the special candidates must be at least 0.' );

			throw $error;
		}

		$format = 'SELECT p.ID FROM %i p WHERE p.post_type IN (' . self::marks( count( $types ) ) . ") AND p.post_status = 'publish' AND p.post_password = '' AND p.ID > %d AND EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key IN (" . self::marks( count( $keys ) ) . ') ) ORDER BY p.ID ASC LIMIT %d';
		$args   = array_merge( array( $this->database->posts ), $types, array( $after, $this->database->postmeta ), $keys, array( $limit ) );
		$rows   = $this->rows( $format, $args );
		$ids    = array();
		$last   = $after;

		foreach ( $rows as $row ) {
			$id = self::whole( $row['ID'] ?? null );

			if ( null === $id || $id <= $last || count( $ids ) >= $limit ) {
				throw SourceError::order_broken();
			}

			$last  = $id;
			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * How many posts have a row of one of the meta keys.
	 *
	 * @param array<int, string> $types The post types.
	 * @param array<int, string> $keys  The exact meta keys.
	 * @throws SourceError When the database fails or the answer is not a number (and an InvalidArgumentException is thrown when a type or a key is not valid).
	 */
	public function count_with_meta( array $types, array $keys ): int {
		return $this->operate( 'count_with_meta', fn (): int => $this->count_of( $types, $keys ) );
	}

	/**
	 * The number of count_with_meta().
	 *
	 * @param array<int, string> $types The post types.
	 * @param array<int, string> $keys  The exact meta keys.
	 * @throws SourceError When the database fails or the answer is not a number.
	 */
	private function count_of( array $types, array $keys ): int {
		self::check_types( $types );
		self::check_keys( $keys );

		$format = 'SELECT COUNT(*) AS found FROM %i p WHERE p.post_type IN (' . self::marks( count( $types ) ) . ") AND p.post_status = 'publish' AND p.post_password = '' AND EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key IN (" . self::marks( count( $keys ) ) . ') )';
		$args   = array_merge( array( $this->database->posts ), $types, array( $this->database->postmeta ), $keys );
		$rows   = $this->rows( $format, $args );
		$found  = 1 === count( $rows ) ? self::whole( $rows[0]['found'] ?? null ) : null;

		if ( null === $found ) {
			throw SourceError::query_failed();
		}

		return $found;
	}

	/**
	 * The posts published inside a window, newest first.
	 *
	 * @param array<int, string>               $types  The post types.
	 * @param int                              $floor  The window's exclusive lower bound, Unix seconds UTC (a post at or before it is out).
	 * @param int                              $now    The window's inclusive upper bound, Unix seconds UTC.
	 * @param array{raw: string, id: int}|null $cursor The last row of the previous page (its stored GMT date text and ID), null for the first page.
	 * @param int                              $limit  The most rows, 1 to BATCH_ROWS.
	 * @return array<int, array{id: int, raw: string}> The rows, newest first (date, then ID, descending).
	 * @throws SourceError When the database fails or the answer is not what was asked for (and an InvalidArgumentException is thrown when a type or the limit is not valid).
	 */
	public function recent( array $types, int $floor, int $now, ?array $cursor, int $limit ): array {
		return $this->operate( 'recent', fn (): array => $this->recent_rows( $types, $floor, $now, $cursor, $limit ) );
	}

	/**
	 * The rows of recent().
	 *
	 * @param array<int, string>               $types  The post types.
	 * @param int                              $floor  The window's exclusive lower bound, Unix seconds UTC.
	 * @param int                              $now    The window's inclusive upper bound, Unix seconds UTC.
	 * @param array{raw: string, id: int}|null $cursor The last row of the previous page, null for the first page.
	 * @param int                              $limit  The most rows.
	 * @return array<int, array{id: int, raw: string}>
	 * @throws SourceError When the database fails or the answer is not what was asked for.
	 */
	private function recent_rows( array $types, int $floor, int $now, ?array $cursor, int $limit ): array {
		self::check_types( $types );
		self::check_limit( $limit );

		$format = 'SELECT p.ID, p.post_date_gmt FROM %i p WHERE p.post_type IN (' . self::marks( count( $types ) ) . ") AND p.post_status = 'publish' AND p.post_password = '' AND p.post_date_gmt > %s AND p.post_date_gmt <= %s AND p.post_date > %s";
		$args   = array_merge( array( $this->database->posts ), $types, array( NewsWindow::format_gmt( $floor ), NewsWindow::format_gmt( $now ), NewsWindow::format_gmt( $floor - 86400 ) ) );

		return $this->dated( $format, $args, $cursor, $limit );
	}

	/**
	 * The posts of a list that have more than one row of an exact meta key.
	 *
	 * @param array<int, int>    $ids  The post IDs, positive, at most the rows of a batch.
	 * @param array<int, string> $keys The exact meta keys, 1 to 4.
	 * @return array<int, array<string, bool>> For each post that has a duplicated key, by ID, the keys that are duplicated.
	 * @throws SourceError When the database fails or the answer is not what was asked for (and an InvalidArgumentException is thrown when an ID or a key is not valid).
	 */
	public function duplicated( array $ids, array $keys ): array {
		return $this->operate( 'duplicated', fn (): array => $this->duplicates_of( $ids, $keys ) );
	}

	/**
	 * The duplicated keys of duplicated().
	 *
	 * @param array<int, int>    $ids  The post IDs.
	 * @param array<int, string> $keys The exact meta keys.
	 * @return array<int, array<string, bool>>
	 * @throws SourceError When the database fails or the answer is not what was asked for.
	 */
	private function duplicates_of( array $ids, array $keys ): array {
		self::check_keys( $keys );

		if ( array() === $ids ) {
			return array();
		}

		if ( count( $ids ) > Limits::BATCH_ROWS ) {
			$error = new InvalidArgumentException( 'The IDs of the special duplicate check are at most 500.' );

			throw $error;
		}

		foreach ( $ids as $id ) {
			if ( $id < 1 ) {
				$error = new InvalidArgumentException( 'An ID of the special duplicate check is not valid.' );

				throw $error;
			}
		}

		$format = 'SELECT m.post_id, m.meta_key FROM %i m WHERE m.post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND m.meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), 'CAST(%s AS BINARY)' ) ) . ') GROUP BY m.post_id, m.meta_key HAVING COUNT(*) > 1';
		$args   = array_merge( array( $this->database->postmeta ), array_values( $ids ), array_values( $keys ) );
		$out    = array();

		foreach ( $this->rows( $format, $args ) as $row ) {
			$id  = self::whole( $row['post_id'] ?? null );
			$key = $row['meta_key'] ?? null;

			if ( null === $id || ! is_string( $key ) || ! in_array( $key, $keys, true ) ) {
				throw SourceError::query_failed();
			}

			$out[ $id ][ $key ] = true;
		}

		return $out;
	}

	/**
	 * Adds the keyset condition and the order of a newest-first statement, runs it and checks the answer.
	 *
	 * @param string                           $format The statement so far, without ORDER BY and LIMIT.
	 * @param array<int, int|string>           $args   The values of its placeholders.
	 * @param array{raw: string, id: int}|null $cursor The last row of the previous page, null for the first page.
	 * @param int                              $limit  The most rows.
	 * @return array<int, array{id: int, raw: string}>
	 * @throws SourceError When the database fails or a row is not made of an ID and a date text.
	 */
	private function dated( string $format, array $args, ?array $cursor, int $limit ): array {
		if ( null !== $cursor ) {
			$format .= ' AND ( p.post_date_gmt < %s OR ( p.post_date_gmt = %s AND p.ID < %d ) )';
			$args    = array_merge( $args, array( $cursor['raw'], $cursor['raw'], $cursor['id'] ) );
		}

		$format .= ' ORDER BY p.post_date_gmt DESC, p.ID DESC LIMIT %d';
		$args[]  = $limit;
		$rows    = $this->rows( $format, $args );
		$out     = array();

		if ( count( $rows ) > $limit ) {
			throw SourceError::order_broken();
		}

		foreach ( $rows as $row ) {
			$id   = self::whole( $row['ID'] ?? null );
			$date = $row['post_date_gmt'] ?? null;

			if ( null === $id || $id < 1 || ! is_string( $date ) ) {
				throw SourceError::query_failed();
			}

			$out[] = array(
				'id'  => $id,
				'raw' => $date,
			);
		}

		return $out;
	}

	/**
	 * Prepares and runs one statement and gives its rows.
	 *
	 * The wpdb::get_results() method answers from the result buffer whether or not the statement ran: a filter of "query" that returns an empty value makes wpdb::query() return
	 * before it clears that buffer, so the answer can be the one of a PREVIOUS statement (the same text included). The buffer is therefore cleared first (flush() leaves
	 * the last query null, the last result empty and the last error empty), and the answer is used only when the last query of the database is exactly the prepared text, the
	 * last error is empty and the answer is a list of rows. An empty list is a genuine empty answer only under those same conditions. The checks read what the wpdb object
	 * reports about itself: a missing or different last query is refused, even when a "query" filter only rewrote the statement into equivalent SQL (refused on purpose, not
	 * repaired). What cannot be detected is a replacement driver that FABRICATES an exactly matching last query and a plausible answer without running the statement.
	 *
	 * On a guarded copy the preparation, the flush and the query are three separate explicit calls, each made between two proofs of the guard (a refusal after the preparation stops the flush and the query, a refusal after
	 * the flush stops the query); the last query and the last error of the database are read only after the proof that follows the query.
	 *
	 * @param string                 $format A statement with placeholders only.
	 * @param array<int, int|string> $args   The values of the placeholders, in order.
	 * @return array<int, array<string, mixed>>
	 * @throws SourceError QUERY_FAILED when the statement cannot be made, did not run as the prepared text, the database reports an error or the answer is not a list of rows.
	 */
	private function rows( string $format, array $args ): array {
		$statement = $this->through( fn (): mixed => $this->database->prepare( $format, ...$args ) );

		if ( ! is_string( $statement ) || '' === $statement ) {
			throw SourceError::query_failed();
		}

		$this->through(
			function (): bool {
				$this->database->flush();

				return true;
			}
		);

		$found = $this->through( fn (): mixed => $this->database->get_results( $statement, ARRAY_A ) );

		if ( $statement !== $this->database->last_query || '' !== $this->database->last_error || ! is_array( $found ) || ! array_is_list( $found ) ) {
			throw SourceError::query_failed();
		}

		$rows = array();

		foreach ( $found as $row ) {
			if ( ! is_array( $row ) ) {
				throw SourceError::query_failed();
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Runs one public method: on a copy without a guard, just the method; on a guarded copy, with the latch of the method set BEFORE the guard is asked, the proof at the entry, the method, the proof before its answer is
	 * handed on, and the latch released however the method ends (a failure of the method is what the caller sees, with no proof after it).
	 *
	 * @template T
	 * @param string  $operation The name of the public method; its latch.
	 * @param Closure $body      The method.
	 * @return T What the method gave.
	 * @throws RuntimeException With a fixed text when the method is already running on this copy, or with the fixed text of the guard when a proof fails.
	 *
	 * @phpstan-param Closure(): T $body
	 */
	private function operate( string $operation, Closure $body ): mixed {
		$guard = $this->guard;

		if ( null === $guard ) {
			return $body();
		}

		if ( isset( $this->running[ $operation ] ) ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->running[ $operation ] = true;

		try {
			$guard->check();

			$value = $body();

			$guard->check();

			return $value;
		} finally {
			unset( $this->running[ $operation ] );
		}
	}

	/**
	 * Makes one explicit call: between the two proofs of the guard on a guarded copy, as it is on a copy without one.
	 *
	 * @template T
	 * @param Closure $read The call.
	 * @return T What the call gave.
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 *
	 * @phpstan-param Closure(): T $read
	 */
	private function through( Closure $read ): mixed {
		$guard = $this->guard;

		return null === $guard ? $read() : $guard->run( $read );
	}

	/**
	 * A whole number of at least 0 from a cell of the database: an integer, or the plain digits of one.
	 *
	 * @param mixed $value The cell.
	 */
	private static function whole( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}

		return is_string( $value ) && 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,17})\z/', $value ) ? (int) $value : null;
	}

	/**
	 * The placeholders of a list of texts.
	 *
	 * @param int $count How many.
	 */
	private static function marks( int $count ): string {
		return implode( ',', array_fill( 0, max( 1, $count ), '%s' ) );
	}

	/**
	 * Refuses a list of post types that is empty, too long or holds a key that is not a post type key.
	 *
	 * @param array<int, string> $types The post types.
	 * @throws InvalidArgumentException When the list is not valid.
	 */
	private static function check_types( array $types ): void {
		if ( array() === $types || count( $types ) > Limits::POST_TYPES ) {
			$error = new InvalidArgumentException( 'The post types of the special candidates must be a list of 1 to 20.' );

			throw $error;
		}

		foreach ( $types as $type ) {
			if ( ! SitemapRoute::is_subtype( $type ) ) {
				$error = new InvalidArgumentException( 'A post type of the special candidates is not a post type key.' );

				throw $error;
			}
		}
	}

	/**
	 * Refuses a list of meta keys that is empty, has more than four keys or holds an empty text.
	 *
	 * @param array<int, string> $keys The meta keys.
	 * @throws InvalidArgumentException When the list is not valid.
	 */
	private static function check_keys( array $keys ): void {
		if ( array() === $keys || count( $keys ) > 4 ) {
			$error = new InvalidArgumentException( 'The meta keys of the special candidates must be a list of 1 to 4.' );

			throw $error;
		}

		foreach ( $keys as $key ) {
			if ( '' === $key || strlen( $key ) > 191 ) {
				$error = new InvalidArgumentException( 'A meta key of the special candidates is not valid.' );

				throw $error;
			}
		}
	}

	/**
	 * Refuses a limit outside 1 to BATCH_ROWS.
	 *
	 * @param int $limit The limit.
	 * @throws InvalidArgumentException When it is outside.
	 */
	private static function check_limit( int $limit ): void {
		if ( $limit < 1 || $limit > Limits::BATCH_ROWS ) {
			$error = new InvalidArgumentException( 'The limit of the special candidates must be 1 to 500.' );

			throw $error;
		}
	}
}
