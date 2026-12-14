<?php
/**
 * The row adapter of the private modification record: one exact row of one key, changed in the site it was captured in.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use MagneroSEO\Domain\Sitemap\ModificationRecord;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use Throwable;
use wpdb;

/**
 * Reads and changes the post meta row of ModificationStore::KEY, and nothing else: the key is fixed, so this is not a metadata writer. It has the surface of the three closures of ModificationStore
 * (update(), read() and duplicates(), with the status words of MetaDocuments::update()) but, unlike MetaDocuments and Rows, it does not follow the ambient global database object or the ambient meta table:
 * every call captures the origin once (the clone of the AuthorityContext it was given: the database object, the blog, the prefix) and the posts and post meta tables (exactly the prefix and "posts" or
 * "postmeta", plain, at most 64 characters), keeps them in local variables and never rebinds them. Before and after EVERY call that leaves this class (a read, prepare(), flush(), a query, a cache call, an
 * action, the callback) the whole origin and both tables are proven again, and the first refusal, drift or Throwable ends the call: no later statement, no retry, no cleanup is sent into another site. What was
 * already done when the proof failed is not undone and is answered as unknown (FAILED), never as a conflict or a success.
 *
 * The statements. Every mutation is one prepared statement of literal text, %i, %d and %s only, sent through the captured database object on the captured post meta table (never Rows::replace_meta(), delete_meta() or the
 * meta API, which follow the ambient context). The result is flushed immediately before it is sent. What the statement answered is captured at once: the rows affected (a whole number), last_error (must be empty), last_query (must be
 * exactly the prepared text, so a "query" filter that rewrote or dropped it is not an answer) and insert_id; the origin is proven after that. Only a proven exact answer counts, and an affected count alone never does: it is
 * always followed by a fresh exact read of the row. The exact read is MetaRepository::exact_rows() (read only, the key matched on bytes, bounded to ModificationRecord::MAX_BYTES, at most two rows, a statement that is
 * proven to have run), fenced by the proof above on both sides. Absence is only the positive empty answer of that read.
 *
 * update(). Every attempt (at most $tries, 1 to 3) starts from a fresh exact read: not proven is FAILED, more than one row is CORRUPT, a SQL NULL or a text over the bound is CORRUPT, else the row is null or an exact text. The
 * callback runs between two proofs of the origin; it is the pure recipe of ModificationRecord (no clock, no hash and no decision is made here) and it may run again on a fresh text. false is REFUSED. null or the same text is UNCHANGED
 * only after a fresh read proved the same row (the same meta_id and text, or still none); a row that changed meanwhile is a competing change and the attempt is made again. A new text has to be a string of at most 128 bytes that
 * ModificationRecord::decode() accepts, else it is REFUSED and nothing is written.
 *
 * With a row: one UPDATE of that meta_id, post and exact key bytes AND the exact old bytes. Affected 1 is not yet success: a fresh read must show that one row with the new text (then the post meta cache is cleared and WRITTEN); a row that
 * is not that (removed, replaced, changed by someone after our write) is a known competition and the attempt is made again, more than one row is CORRUPT, an unproven read FAILED. Affected 0 is asked again by a fresh read: the very
 * row with the very text means the database refused (FAILED, not a conflict); a changed or removed row is the clean conflict (the next attempt), duplicates are CORRUPT, an unproven read is FAILED. A false return, an
 * error or a drift never claims a lost compare-and-swap. After the attempts are used up on proven competing changes the answer is CONFLICT.
 *
 * Without a row: one INSERT of the post, the exact key and the text, no replace and no unique assumption (post meta has none). It has to answer affected 1 and a positive whole insert_id, captured at once; else nothing of it is
 * known (FAILED, no cleanup: a row this class can not name is not touched). Then the cache is cleared and the rows are read again. This attempt's row is looked for by its number: a list shorter than two that lacks it proves it
 * gone (a clean conflict, the next attempt); two other rows are not proof, so its number is asked for explicitly. One row that is ours with exactly the inserted text is a unique write: the action "added_post_meta" is sent (see
 * below), the row is proven again and only then is the answer WRITTEN. One row that is not exactly ours is FAILED and left. With a second row, and only when our row still holds exactly the inserted bytes, our row is deleted by its
 * number, post, key and inserted text (never another writer's row and never a changed one) and asked for by its number: gone (and at most one other row) is a clean conflict, a row that was changed or that is still there is
 * CORRUPT, a delete that said it worked while the row is read is FAILED, an unproven read is FAILED. This is the take-back of MetaDocuments, on the captured site.
 *
 * Compatibility, stated and not hidden. The direct statements run the WordPress "query" filter and the database object's own hooks, which are not disabled here. This private path deliberately does not run the generic
 * add_metadata() prefilters and pre-insert actions ("add_post_metadata", "add_post_meta", "sanitize_meta()" filters, the value slashing of the meta API) because those APIs follow the ambient context; the product has no
 * public writer of this key. After a unique insert it does send "added_post_meta" with the inserted meta_id, the post, the key and the new text, so listeners of that action still see the row; a listener that throws makes the call FAILED, and one that
 * changes the row makes the call FAILED or CORRUPT (the proof after the action). A replacement keeps the earlier direct compare-and-swap behaviour: it sends no meta action, as before. Nothing here claims that all of the WordPress
 * metadata API behaves as before.
 *
 * Cache. After every proven mutation (affected 1) the post meta cache of that post is deleted with wp_cache_delete(), the origin proven before and after. A false return is an ordinary cache miss and not a confirmed clear; a
 * Throwable or a drift is FAILED. The sitemap's own forget_confirmed() stays the consumer's obligation.
 *
 * read() is diagnostic only: the same exact read with count and value for ModificationStore::record_of(). An unknown, malformed (not a text within the bound) or invalid-argument answer is 0 and null, which is NOT proof of
 * absence and must never be used as an acknowledgement. It writes, caches and hooks nothing. duplicates() asks one bounded statement (at most 500 positive whole IDs, no query for an empty list or an invalid input) for the posts
 * with more than one row of the key, on the captured table, and answers the complete list (IDs that were asked for, each once, ascending) or null.
 *
 * One call at a time per instance: a call that arrives while another one runs on this instance (from the callback, a hook or a database object) answers FAILED, 0 and null, or null at once and poisons the running call for good,
 * which looks at the poison again after every outside call; the latch and the poison are cleared in finally. Calls with a key other than ModificationStore::KEY, a post below 1 or tries outside 1 to 3 send nothing.
 *
 * Known limits: nothing here is a transaction or a lock; a switch away and back that happens invisibly inside one outside call, a database object that lies consistently (and leaves the right last_query), and a "query" filter
 * that returns the right text and a wrong effect are not seen. exact_rows() reads through the global database object, which the proof around it holds equal to the captured one. This is not the final outbox receipt.
 *
 * @phpstan-type Frame array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string}
 * @phpstan-type Site array{frame: Frame, tables: array{posts: string, meta: string}}
 * @phpstan-type Row array{meta_id: int, object_id: int, kind: string, value: string}
 */
final class ModificationRows {

	/**
	 * The statuses are those of ModificationStore (and so of MetaDocuments::update()).
	 */
	public const WRITTEN   = ModificationStore::WRITTEN;
	public const UNCHANGED = ModificationStore::UNCHANGED;
	public const REFUSED   = ModificationStore::REFUSED;
	public const CONFLICT  = ModificationStore::CONFLICT;
	public const CORRUPT   = ModificationStore::CORRUPT;
	public const FAILED    = ModificationStore::FAILED;

	/**
	 * The most attempts of one update().
	 */
	private const MAX_TRIES = 3;

	/**
	 * The pattern of a table name: 1 to 64 letters, digits and underscores.
	 */
	private const PLAIN = '/\A[A-Za-z0-9_]{1,64}\z/D';

	/**
	 * This object's own copy of the origin that every outside call is proven against.
	 *
	 * @var AuthorityContext
	 */
	private AuthorityContext $origin;

	/**
	 * Whether a call is running on this instance.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Whether a call arrived while the running one was outside of this class. Sticky until the running call ends.
	 *
	 * @var bool
	 */
	private bool $poisoned = false;

	/**
	 * Creates the adapter. Observes no environment and sends no statement.
	 *
	 * @param AuthorityContext $origin The origin of every call (a clone is kept).
	 */
	public function __construct( AuthorityContext $origin ) {
		$this->origin = clone $origin;
	}

	/**
	 * Changes the row of the key of a post with a compare-and-swap on its exact stored text (see the class comment).
	 *
	 * @param int      $post_id Post ID, at least 1 (FAILED otherwise, as MetaDocuments does).
	 * @param string   $key     Only ModificationStore::KEY (REFUSED otherwise, nothing is sent).
	 * @param callable $change  Pure: receives the exact stored text (null for none) and returns the new text, null or false.
	 * @param int      $tries   Most attempts, 1 to 3 (REFUSED otherwise).
	 * @return string WRITTEN, UNCHANGED, REFUSED, CONFLICT, CORRUPT or FAILED.
	 */
	public function update( int $post_id, string $key, callable $change, int $tries = 3 ): string {
		// A nested call poisons the running one whatever its arguments are.
		if ( $this->busy ) {
			$this->poisoned = true;

			return self::FAILED;
		}

		if ( $post_id < 1 ) {
			return self::FAILED;
		}

		if ( ModificationStore::KEY !== $key || $tries < 1 || $tries > self::MAX_TRIES ) {
			return self::REFUSED;
		}

		$this->busy     = true;
		$this->poisoned = false;

		try {
			return $this->change( $post_id, $change, $tries );
		} catch ( Throwable ) {
			return self::FAILED;
		} finally {
			$this->busy     = false;
			$this->poisoned = false;
		}
	}

	/**
	 * The number of rows and the text of the only row, for diagnostics. Never a proof of absence and never an acknowledgement: unknown and malformed are 0 and null.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Only ModificationStore::KEY.
	 * @return array{count: int, value: string|null}
	 */
	public function read( int $post_id, string $key ): array {
		if ( $this->busy ) {
			$this->poisoned = true;

			return self::unknown();
		}

		if ( $post_id < 1 || ModificationStore::KEY !== $key ) {
			return self::unknown();
		}

		$this->busy     = true;
		$this->poisoned = false;

		try {
			return $this->peek( $post_id );
		} catch ( Throwable ) {
			return self::unknown();
		} finally {
			$this->busy     = false;
			$this->poisoned = false;
		}
	}

	/**
	 * The posts of a list that have more than one row of the key (the contract of ModificationStore::duplicated()), asked of the captured site.
	 *
	 * @param array<array-key, mixed> $post_ids The posts, positive whole numbers, at most ModificationStore::MAX_POSTS.
	 * @return list<int>|null The complete answer, ascending, each ID asked for once; null when it is not proven.
	 */
	public function duplicates( array $post_ids ): ?array {
		if ( $this->busy ) {
			$this->poisoned = true;

			return null;
		}

		$ids = array_values( $post_ids );

		if ( array() === $ids ) {
			return array();
		}

		if ( count( $ids ) > ModificationStore::MAX_POSTS ) {
			return null;
		}

		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				return null;
			}
		}

		$this->busy     = true;
		$this->poisoned = false;

		try {
			return $this->duplicated( $ids );
		} catch ( Throwable ) {
			return null;
		} finally {
			$this->busy     = false;
			$this->poisoned = false;
		}
	}

	/**
	 * The attempts of update(). The latch is already set.
	 *
	 * @param int      $post_id Post ID, at least 1.
	 * @param callable $change  The pure callback.
	 * @param int      $tries   Most attempts, 1 to 3.
	 * @return string The status.
	 *
	 * @phpstan-impure
	 */
	private function change( int $post_id, callable $change, int $tries ): string {
		$site = $this->site();

		if ( null === $site ) {
			return self::FAILED;
		}

		for ( $try = 0; $try < $tries; ++$try ) {
			$rows = $this->rows( $site, $post_id );

			if ( null === $rows ) {
				return self::FAILED;
			}

			if ( count( $rows ) > 1 ) {
				return self::CORRUPT;
			}

			$row = $rows[0] ?? null;

			// A SQL NULL has no exact text to compare and a text over the bound is not a record: left as it is.
			if ( null !== $row && MetaRepository::ROW_TEXT !== $row['kind'] ) {
				return self::CORRUPT;
			}

			$current = null === $row ? null : $row['value'];

			if ( ! $this->holds( $site ) ) {
				return self::FAILED;
			}

			$next = $change( $current );

			if ( ! $this->holds( $site ) ) {
				return self::FAILED;
			}

			if ( false === $next ) {
				return self::REFUSED;
			}

			if ( null === $next || $next === $current ) {
				$status = $this->unchanged( $site, $post_id, $row );

				if ( self::CONFLICT !== $status ) {
					return $status;
				}

				continue;
			}

			// Only a record this version can read back is written, and nothing else.
			if ( ! is_string( $next ) || strlen( $next ) > ModificationRecord::MAX_BYTES || null === ModificationRecord::decode( $next ) ) {
				return self::REFUSED;
			}

			$status = null === $row ? $this->insert( $site, $post_id, $next ) : $this->replace( $site, $post_id, $row, $next );

			if ( self::CONFLICT !== $status ) {
				return $status;
			}
		}

		// The attempts are used up on changes that were proven.
		return self::CONFLICT;
	}

	/**
	 * Whether the row is still what the callback was given: UNCHANGED only on a fresh read of the same row (or still none), CONFLICT when it changed meanwhile.
	 *
	 * @param array      $site    The captured site.
	 * @param int        $post_id Post ID.
	 * @param array|null $row     The row the callback was given, null for none.
	 * @return string UNCHANGED, CONFLICT, CORRUPT or FAILED.
	 *
	 * @phpstan-param Site     $site
	 * @phpstan-param Row|null $row
	 * @phpstan-impure
	 */
	private function unchanged( array $site, int $post_id, ?array $row ): string {
		$rows = $this->rows( $site, $post_id );

		if ( null === $rows ) {
			return self::FAILED;
		}

		if ( count( $rows ) > 1 ) {
			return self::CORRUPT;
		}

		if ( null === $row ) {
			return array() === $rows ? self::UNCHANGED : self::CONFLICT;
		}

		return self::is_row( $rows, $row['meta_id'], $row['value'] ) ? self::UNCHANGED : self::CONFLICT;
	}

	/**
	 * Replaces the text of an existing row, on its exact bytes.
	 *
	 * @param array  $site    The captured site.
	 * @param int    $post_id Post ID.
	 * @param array  $row     The row that was read.
	 * @param string $next    The new text, already valid.
	 * @return string WRITTEN, CONFLICT (a proven change, ask again), CORRUPT or FAILED.
	 *
	 * @phpstan-param Site $site
	 * @phpstan-param Row  $row
	 * @phpstan-impure
	 */
	private function replace( array $site, int $post_id, array $row, string $next ): string {
		$db = $site['frame']['db'];

		if ( ! $this->holds( $site ) ) {
			return self::FAILED;
		}

		$statement = $db->prepare( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d AND post_id = %d AND meta_key = CAST(%s AS BINARY) AND meta_value = CAST(%s AS BINARY)', $site['tables']['meta'], $next, $row['meta_id'], $post_id, ModificationStore::KEY, $row['value'] );
		$sent      = $this->send( $site, $statement );

		if ( null === $sent || $sent['affected'] > 1 ) {
			return self::FAILED;
		}

		if ( 1 === $sent['affected'] && ! $this->forget( $site, $post_id ) ) {
			return self::FAILED;
		}

		$rows = $this->rows( $site, $post_id );

		if ( null === $rows ) {
			return self::FAILED;
		}

		if ( count( $rows ) > 1 ) {
			return self::CORRUPT;
		}

		if ( 1 === $sent['affected'] ) {
			if ( self::is_row( $rows, $row['meta_id'], $next ) ) {
				return self::WRITTEN;
			}

			// One row that is not text within the bound is a damaged row; anything else (removed, replaced, changed after our write) is a known competition.
			return 1 === count( $rows ) && MetaRepository::ROW_TEXT !== $rows[0]['kind'] ? self::CORRUPT : self::CONFLICT;
		}

		// Affected 0: the very row with the very text is the database's refusal, not a conflict with another writer.
		return self::is_row( $rows, $row['meta_id'], $row['value'] ) ? self::FAILED : self::CONFLICT;
	}

	/**
	 * Adds the first row, reads the rows back and, when a second one appeared, takes THIS attempt's row back (see the class comment).
	 *
	 * @param array  $site    The captured site.
	 * @param int    $post_id Post ID.
	 * @param string $next    The new text, already valid.
	 * @return string WRITTEN, CONFLICT (nothing of this attempt remains), CORRUPT or FAILED.
	 *
	 * @phpstan-param Site $site
	 * @phpstan-impure
	 */
	private function insert( array $site, int $post_id, string $next ): string {
		$db = $site['frame']['db'];

		if ( ! $this->holds( $site ) ) {
			return self::FAILED;
		}

		$statement = $db->prepare( 'INSERT INTO %i ( post_id, meta_key, meta_value ) VALUES ( %d, %s, %s )', $site['tables']['meta'], $post_id, ModificationStore::KEY, $next );
		$sent      = $this->send( $site, $statement );

		// No proven insert, or a row this class has no number for: it can not be looked for or taken back, so it is not retried.
		if ( null === $sent || 1 !== $sent['affected'] || $sent['insert_id'] < 1 ) {
			return self::FAILED;
		}

		$meta_id = $sent['insert_id'];

		if ( ! $this->forget( $site, $post_id ) ) {
			return self::FAILED;
		}

		$rows = $this->rows( $site, $post_id );

		if ( null === $rows ) {
			return self::FAILED;
		}

		$own = self::row_of( $rows, $meta_id );

		if ( null === $own ) {
			// Fewer than two rows were read, so the list is all there is: this attempt's row was removed and nothing of it remains.
			if ( count( $rows ) < 2 ) {
				return self::CONFLICT;
			}

			// Two other rows were read and the list stops there: the row may be behind them, so it is asked for by its own number.
			$mine = $this->rows( $site, $post_id, $meta_id );

			if ( null === $mine ) {
				return self::FAILED;
			}

			// Gone, and two other rows are doubled: a damaged state that is reported, not repaired.
			if ( array() === $mine ) {
				return self::CORRUPT;
			}

			$own = $mine[0];
		}

		$exact = MetaRepository::ROW_TEXT === $own['kind'] && $next === $own['value'];

		if ( 1 === count( $rows ) ) {
			// The one row is ours: only the exact inserted text is a write. Other bytes are a row someone changed, which stays.
			return $exact ? $this->announce( $site, $post_id, $meta_id, $next ) : self::FAILED;
		}

		// A duplicate: only our own row, holding exactly what was inserted, is taken back. A changed own row is another writer's now and the duplicate stays reported.
		return $exact ? $this->take_back( $site, $post_id, $meta_id, $next ) : self::CORRUPT;
	}

	/**
	 * Sends "added_post_meta" for the unique row this attempt inserted and proves the row again: a listener that changed it is not a write.
	 *
	 * @param array  $site    The captured site.
	 * @param int    $post_id Post ID.
	 * @param int    $meta_id The inserted row.
	 * @param string $next    The inserted text.
	 * @return string WRITTEN, CORRUPT or FAILED.
	 *
	 * @phpstan-param Site $site
	 * @phpstan-impure
	 */
	private function announce( array $site, int $post_id, int $meta_id, string $next ): string {
		if ( ! $this->holds( $site ) ) {
			return self::FAILED;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The core action of a post meta row that was added, kept for its listeners; this path does not run the generic add_metadata().
		do_action( 'added_post_meta', $meta_id, $post_id, ModificationStore::KEY, $next );

		if ( ! $this->holds( $site ) ) {
			return self::FAILED;
		}

		$rows = $this->rows( $site, $post_id );

		if ( null === $rows ) {
			return self::FAILED;
		}

		if ( count( $rows ) > 1 ) {
			return self::CORRUPT;
		}

		return self::is_row( $rows, $meta_id, $next ) ? self::WRITTEN : self::FAILED;
	}

	/**
	 * Deletes this attempt's row by its number, post, exact key and the text it inserted, and proves by its number that it is gone.
	 *
	 * @param array  $site    The captured site.
	 * @param int    $post_id Post ID.
	 * @param int    $meta_id The inserted row.
	 * @param string $next    The inserted text.
	 * @return string CONFLICT (our row is proven gone and at most one other stands), CORRUPT or FAILED.
	 *
	 * @phpstan-param Site $site
	 * @phpstan-impure
	 */
	private function take_back( array $site, int $post_id, int $meta_id, string $next ): string {
		$db = $site['frame']['db'];

		if ( ! $this->holds( $site ) ) {
			return self::FAILED;
		}

		$statement = $db->prepare( 'DELETE FROM %i WHERE meta_id = %d AND post_id = %d AND meta_key = CAST(%s AS BINARY) AND meta_value = CAST(%s AS BINARY)', $site['tables']['meta'], $meta_id, $post_id, ModificationStore::KEY, $next );
		$sent      = $this->send( $site, $statement );

		if ( null === $sent || $sent['affected'] > 1 || ( 1 === $sent['affected'] && ! $this->forget( $site, $post_id ) ) ) {
			return self::FAILED;
		}

		$mine = $this->rows( $site, $post_id, $meta_id );

		if ( null === $mine ) {
			return self::FAILED;
		}

		// The row is still read: after a delete that said it worked the answers contradict each other; after a delete that took nothing the duplicate is there.
		if ( array() !== $mine ) {
			return 1 === $sent['affected'] ? self::FAILED : self::CORRUPT;
		}

		$rows = $this->rows( $site, $post_id );

		if ( null === $rows ) {
			return self::FAILED;
		}

		return count( $rows ) > 1 ? self::CORRUPT : self::CONFLICT;
	}

	/**
	 * The diagnostic read. The latch is already set.
	 *
	 * @param int $post_id Post ID.
	 * @return array{count: int, value: string|null}
	 *
	 * @phpstan-impure
	 */
	private function peek( int $post_id ): array {
		$site = $this->site();
		$rows = null === $site ? null : $this->rows( $site, $post_id );

		if ( null === $rows ) {
			return self::unknown();
		}

		if ( count( $rows ) > 1 ) {
			return array(
				'count' => count( $rows ),
				'value' => null,
			);
		}

		if ( 1 === count( $rows ) && MetaRepository::ROW_TEXT === $rows[0]['kind'] ) {
			return array(
				'count' => 1,
				'value' => $rows[0]['value'],
			);
		}

		return array(
			'count' => 0,
			'value' => null,
		);
	}

	/**
	 * The one statement of duplicates(), fenced by the origin and the tables. The latch is already set.
	 *
	 * @param array $ids The posts, 1 to MAX_POSTS positive whole numbers.
	 * @return list<int>|null
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-impure
	 */
	private function duplicated( array $ids ): ?array {
		$site = $this->site();

		if ( null === $site ) {
			return null;
		}

		$db        = $site['frame']['db'];
		$marks     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$statement = $db->prepare(
			'SELECT %i AS object_id FROM %i WHERE %i IN (' . $marks . ') AND meta_key = %s AND meta_key = CAST( %s AS BINARY ) GROUP BY %i HAVING COUNT(*) > 1 ORDER BY %i ASC',
			...array_merge( array( 'post_id', $site['tables']['meta'], 'post_id' ), $ids, array( ModificationStore::KEY, ModificationStore::KEY, 'post_id', 'post_id' ) )
		);

		if ( ! is_string( $statement ) || '' === trim( $statement ) || ! $this->holds( $site ) ) {
			return null;
		}

		// A statement that a hook drops leaves no text to match: an empty answer of such a statement is not "no duplicates".
		$db->flush();

		if ( ! $this->holds( $site ) ) {
			return null;
		}

		$found = $db->get_results( $statement, ARRAY_A );
		$error = $db->last_error;
		$query = $db->last_query;

		if ( ! $this->holds( $site ) || '' !== $error || $statement !== $query || ! is_array( $found ) || ! array_is_list( $found ) || count( $found ) > count( $ids ) ) {
			return null;
		}

		$wanted = array_flip( $ids );
		$named  = array();
		$last   = 0;

		foreach ( $found as $row ) {
			$cell = is_array( $row ) && array( 'object_id' ) === array_keys( $row ) ? $row['object_id'] : null;

			if ( is_string( $cell ) && 1 === preg_match( '/\A[1-9][0-9]{0,17}\z/', $cell ) ) {
				$cell = (int) $cell;
			}

			// Known, asked for and strictly ascending: each ID once.
			if ( ! is_int( $cell ) || ! isset( $wanted[ $cell ] ) || $cell <= $last ) {
				return null;
			}

			$last    = $cell;
			$named[] = $cell;
		}

		return $named;
	}

	/**
	 * Sends one prepared mutation through the captured database object and captures what it answered at once.
	 *
	 * @param array $site      The captured site.
	 * @param mixed $statement What prepare() answered.
	 * @return array{affected: int, insert_id: int}|null The exact answer; null when anything is not proven (the statement may still have run).
	 *
	 * @phpstan-param Site $site
	 * @phpstan-impure
	 */
	private function send( array $site, mixed $statement ): ?array {
		if ( ! is_string( $statement ) || '' === trim( $statement ) || ! $this->holds( $site ) ) {
			return null;
		}

		$db = $site['frame']['db'];

		// The text of an earlier statement may not be left for this one to be mistaken for.
		$db->flush();

		if ( ! $this->holds( $site ) ) {
			return null;
		}

		$affected  = $db->query( $statement );
		$error     = $db->last_error;
		$query     = $db->last_query;
		$insert_id = $db->insert_id;

		if ( ! $this->holds( $site ) || ! is_int( $affected ) || $affected < 0 || '' !== $error || $statement !== $query || ! is_int( $insert_id ) ) {
			return null;
		}

		return array(
			'affected'  => $affected,
			'insert_id' => $insert_id,
		);
	}

	/**
	 * Deletes the post meta cache of the post after a proven mutation, the origin proven before and after. A false answer of the cache is an ordinary miss.
	 *
	 * @param array $site    The captured site.
	 * @param int   $post_id Post ID.
	 * @return bool False when the origin moved; a Throwable of the cache is the caller's FAILED.
	 *
	 * @phpstan-param Site $site
	 * @phpstan-impure
	 */
	private function forget( array $site, int $post_id ): bool {
		if ( ! $this->holds( $site ) ) {
			return false;
		}

		wp_cache_delete( $post_id, 'post_meta' );

		return $this->holds( $site );
	}

	/**
	 * The exact rows of the key of a post (or of one row by its number) through the read only exact read, fenced on both sides. Null when anything is not proven.
	 *
	 * @param array $site    The captured site.
	 * @param int   $post_id Post ID.
	 * @param int   $meta_id Only the row with this number (0: the first two rows).
	 * @return list<Row>|null
	 *
	 * @phpstan-param Site $site
	 * @phpstan-impure
	 */
	private function rows( array $site, int $post_id, int $meta_id = 0 ): ?array {
		if ( ! $this->holds( $site ) ) {
			return null;
		}

		$rows = MetaRepository::exact_rows( 'post', $post_id, ModificationStore::KEY, ModificationRecord::MAX_BYTES, $meta_id );

		return $this->holds( $site ) ? $rows : null;
	}

	/**
	 * The origin and the tables of this call, captured once: the origin must answer, and the posts and post meta tables must be the prefix of its site and "posts" or "postmeta".
	 *
	 * @return Site|null
	 *
	 * @phpstan-impure
	 */
	private function site(): ?array {
		if ( $this->poisoned ) {
			return null;
		}

		$frame  = $this->origin->enter();
		$tables = null === $frame ? null : self::tables( $frame['db'], $frame['prefix'] );

		if ( null === $frame || null === $tables ) {
			return null;
		}

		$site = array(
			'frame'  => $frame,
			'tables' => $tables,
		);

		return $this->holds( $site ) ? $site : null;
	}

	/**
	 * Whether the whole cloned origin still gives the captured site, the tables are still the captured ones and no call arrived meanwhile. Any Throwable is "no".
	 *
	 * @param array $site The captured site.
	 *
	 * @phpstan-param Site $site
	 * @phpstan-impure
	 */
	private function holds( array $site ): bool {
		if ( $this->poisoned ) {
			return false;
		}

		try {
			$now = $this->origin->enter();

			if ( null === $now || $now !== $site['frame'] || self::tables( $site['frame']['db'], $site['frame']['prefix'] ) !== $site['tables'] ) {
				return false;
			}

			// The table getters are code outside of this class that could have moved the origin: it is proven once more, last.
			if ( $this->origin->enter() !== $site['frame'] ) {
				return false;
			}
		} catch ( Throwable ) {
			return false;
		}

		return ! $this->is_poisoned();
	}

	/**
	 * Whether a call arrived meanwhile and poisoned this instance. Read again after code outside of this class ran.
	 */
	private function is_poisoned(): bool {
		return $this->poisoned;
	}

	/**
	 * The posts and post meta tables of a database object, only when they are the conventional ones: the prefix of the site and "posts" or "postmeta", plain and at most 64 characters.
	 *
	 * @param wpdb   $database The database object.
	 * @param string $prefix   The captured prefix of the site.
	 * @return array{posts: string, meta: string}|null
	 *
	 * @phpstan-impure
	 */
	private static function tables( wpdb $database, string $prefix ): ?array {
		$posts = $database->posts;
		$meta  = $database->postmeta;

		if ( ! is_string( $posts ) || ! is_string( $meta ) || $posts !== $prefix . 'posts' || $meta !== $prefix . 'postmeta' || 1 !== preg_match( self::PLAIN, $posts ) || 1 !== preg_match( self::PLAIN, $meta ) ) {
			return null;
		}

		return array(
			'posts' => $posts,
			'meta'  => $meta,
		);
	}

	/**
	 * Whether the rows that were read are exactly one text row with this number and text.
	 *
	 * @param array  $rows    The rows that were read.
	 * @param int    $meta_id The number.
	 * @param string $value   The exact text.
	 *
	 * @phpstan-param list<Row> $rows
	 */
	private static function is_row( array $rows, int $meta_id, string $value ): bool {
		return 1 === count( $rows ) && MetaRepository::ROW_TEXT === $rows[0]['kind'] && $meta_id === $rows[0]['meta_id'] && $value === $rows[0]['value'];
	}

	/**
	 * The row with this meta_id among the rows that were read, or null.
	 *
	 * @param array $rows    The rows that were read.
	 * @param int   $meta_id The number.
	 * @return Row|null
	 *
	 * @phpstan-param list<Row> $rows
	 */
	private static function row_of( array $rows, int $meta_id ): ?array {
		foreach ( $rows as $row ) {
			if ( $row['meta_id'] === $meta_id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * The diagnostic answer of an unknown or invalid read.
	 *
	 * @return array{count: int, value: string|null}
	 */
	private static function unknown(): array {
		return array(
			'count' => 0,
			'value' => null,
		);
	}
}
