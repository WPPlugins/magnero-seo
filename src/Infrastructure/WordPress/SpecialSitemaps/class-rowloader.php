<?php
/**
 * Loads the rows of a list of posts within a memory budget.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use MagneroSEO\Infrastructure\WordPress\Sitemap\PostRows;
use RuntimeException;
use WP_Post;
use wpdb;

/**
 * Turns a strictly ascending list of post IDs (from Candidates) into the posts themselves, through PostRows, and hands them on in chunks: the rows are
 * measured on the database server before any body reaches PHP, only the longest ascending prefix that fits the budget is loaded for one chunk, the chunk is
 * given to the caller's callback, and it is let go (the loader keeps no reference) before the next chunk is read. So the memory the product holds for the
 * rows of a batch is one chunk of at most the budget, never the sum of every chunk of the batch; the callback must keep nothing but what it needs of a post
 * (its verdict, a small value) and never the posts themselves if the bound is to hold. A post that was deleted since the IDs were listed is simply not in
 * any chunk, and each() answers which IDs were loaded so the caller can count the rest. The statement is one SELECT of the 23 core columns of the posts
 * table with an explicit projection, rows after a cursor, ascending by ID and limited, which is exactly the contract of PostRows. No post is read by
 * get_post() (so no cache is filled and no filter of get_post runs) and no meta or term is read.
 *
 * A first row that alone is above the budget cannot be served and fails with the fixed SourceError MEMORY_BUDGET (it is never cut or dropped); the other
 * failures are the SourceErrors PostRows raises, unchanged.
 *
 * Inside a routed operation a copy made by with_guard() proves the operation at the entry of each(), around the preparation of every SELECT (a call of its own, made and proved BEFORE PostRows is asked to read it),
 * around every read of PostRows, around every call of the consumer of a chunk, and once more before the list of loaded IDs is handed on. So a consumer that leaves the site stops the next chunk, and a read that was made
 * after the operation lost its site is never consumed. The latch of each() of that copy is set before the guard is asked and released when the call ends, so a call that is reached again by itself while it runs (through
 * the guard, the database or the consumer) is refused with a fixed text before anything is asked. Without a guard none of this applies. What PostRows or the consumer does inside one call is not seen, and nothing here
 * undoes it.
 */
final class RowLoader {

	/**
	 * The fixed text of the refusal of a call that is reached again while it runs.
	 */
	private const REENTERED = 'The special row loader is already running.';

	/**
	 * The columns of the posts table, in the order of the table: PostRows wants exactly these, by name, each once.
	 */
	private const COLUMNS = array(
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
	 * Whether each() is running on a guarded copy.
	 *
	 * @var bool
	 */
	private bool $running = false;

	/**
	 * Creates the loader. Nothing is asked of the database, the environment or the guard here.
	 *
	 * @param wpdb                $database The database of WordPress.
	 * @param PostRows            $rows     The measured, bounded reader of post rows.
	 * @param OperationGuard|null $guard    The proof of a routed operation; null for a loader that is used on its own.
	 */
	public function __construct(
		private readonly wpdb $database,
		private readonly PostRows $rows,
		private readonly ?OperationGuard $guard = null,
	) {
	}

	/**
	 * The same loader of the same database and the same reader of rows with another guard. Pure: the copy has its own latch and nothing is asked here.
	 *
	 * @param OperationGuard $guard The proof of the routed operation the copy works in.
	 */
	public function with_guard( OperationGuard $guard ): self {
		return new self( $this->database, $this->rows, $guard );
	}

	/**
	 * Loads the posts of a list of IDs chunk by chunk.
	 *
	 * @param array<int, int> $ids     The IDs: strictly ascending, positive, at most the number of rows of a batch.
	 * @param int             $budget  The most raw bytes one chunk (one read of PostRows) may take, at least 1.
	 * @param callable        $consume Called once for each chunk with its posts by ID, ascending; the chunk is released when it returns.
	 * @return array<int, int> The IDs that were loaded, ascending (an ID that is not among them has no post any more).
	 * @throws InvalidArgumentException When the IDs are not a short, strictly ascending list of positive numbers.
	 * @throws SourceError              QUERY_FAILED, ORDER_BROKEN or MEMORY_BUDGET as PostRows raises them.
	 * @throws RuntimeException         Only on a guarded copy: with the fixed text of the guard when a proof fails, and with a fixed text when the call is reached again while it runs.
	 *
	 * @phpstan-param callable(array<int, WP_Post>): void $consume
	 */
	public function each( array $ids, int $budget, callable $consume ): array {
		$guard = $this->guard;

		if ( null === $guard ) {
			return $this->walk( $ids, $budget, $consume, null );
		}

		if ( $this->running ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->running = true;

		try {
			$guard->check();

			$loaded = $this->walk( $ids, $budget, $consume, $guard );

			$guard->check();

			return $loaded;
		} finally {
			$this->running = false;
		}
	}

	/**
	 * The loading of each(): the same walk with or without the proof of a routed operation.
	 *
	 * @param array<int, int>     $ids     The IDs.
	 * @param int                 $budget  The most raw bytes one chunk may take.
	 * @param callable            $consume Called once for each chunk.
	 * @param OperationGuard|null $guard   The proof of the operation, null for none.
	 * @return array<int, int> The IDs that were loaded.
	 * @throws InvalidArgumentException When the IDs are not a short, strictly ascending list of positive numbers.
	 * @throws SourceError              QUERY_FAILED, ORDER_BROKEN or MEMORY_BUDGET as PostRows raises them.
	 *
	 * @phpstan-param callable(array<int, WP_Post>): void $consume
	 */
	private function walk( array $ids, int $budget, callable $consume, ?OperationGuard $guard ): array {
		$last = 0;

		foreach ( $ids as $id ) {
			if ( $id <= $last ) {
				$error = new InvalidArgumentException( 'The IDs of the special rows must be strictly ascending positive numbers.' );

				throw $error;
			}

			$last = $id;
		}

		if ( count( $ids ) > Limits::BATCH_ROWS ) {
			$error = new InvalidArgumentException( 'A batch of special rows is at most 500 IDs.' );

			throw $error;
		}

		$remaining = array_values( $ids );
		$cursor    = 0;
		$loaded    = array();

		while ( array() !== $remaining ) {
			// The preparation of the SELECT and the read of PostRows are two explicit calls, each between two proofs: a refusal after the preparation stops the read.
			$statement = self::through( $guard, fn (): string => $this->select( $remaining, $cursor ) );
			$read      = self::through( $guard, fn (): array => $this->rows->read( $statement, $cursor, count( $remaining ), $budget ) );

			unset( $statement );

			if ( array() === $read['scanned_ids'] ) {
				break;
			}

			$chunk = array();

			foreach ( $read['posts'] as $post ) {
				$chunk[ (int) $post->ID ] = $post;
				$loaded[]                 = (int) $post->ID;
			}

			$cursor    = $read['scanned_ids'][ count( $read['scanned_ids'] ) - 1 ];
			$remaining = array_values( array_filter( $remaining, static fn ( int $id ): bool => $id > $cursor ) );
			$exhausted = $read['exhausted'];

			unset( $read );

			self::through(
				$guard,
				static function () use ( $consume, $chunk ): bool {
					$consume( $chunk );

					return true;
				}
			);

			unset( $chunk );

			if ( $exhausted ) {
				break;
			}
		}

		return $loaded;
	}

	/**
	 * Makes one explicit call: between the two proofs of the guard when there is one, as it is without one.
	 *
	 * @template T
	 * @param OperationGuard|null $guard The proof of the operation, null for none.
	 * @param Closure             $read  The call.
	 * @return T What the call gave.
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 *
	 * @phpstan-param Closure(): T $read
	 */
	private static function through( ?OperationGuard $guard, Closure $read ): mixed {
		return null === $guard ? $read() : $guard->run( $read );
	}

	/**
	 * The SELECT of the posts of a list of IDs after a cursor.
	 *
	 * @param array<int, int> $ids    The IDs that are left, ascending.
	 * @param int             $cursor The last ID that was loaded, 0 for none.
	 * @throws SourceError QUERY_FAILED when the database does not give a statement back.
	 */
	private function select( array $ids, int $cursor ): string {
		$format    = 'SELECT p.' . implode( ', p.', self::COLUMNS ) . ' FROM %i p WHERE p.ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND p.ID > %d ORDER BY p.ID ASC LIMIT %d';
		$statement = $this->database->prepare( $format, ...array_merge( array( $this->database->posts ), $ids, array( $cursor, count( $ids ) ) ) );

		if ( ! is_string( $statement ) || '' === $statement ) {
			throw SourceError::query_failed();
		}

		return $statement;
	}
}
