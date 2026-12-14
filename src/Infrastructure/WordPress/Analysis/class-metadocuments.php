<?php
/**
 * JSON documents in post meta, written one exact row at a time.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Rows;
use Throwable;

/**
 * Reads and writes one JSON document per post and key. The row of the exact key is found on bytes (MetaRepository::exact_rows()),
 * never by the collation-insensitive "key and object" lookup of update_post_meta(), so a look-alike key of the same post is never
 * rewritten and never stands in for ours.
 *
 * Two views, on purpose. read() is the cached view of the meta API: one cache fill per post, so a list page costs no query per row,
 * and it is only for display and cheap early answers. Every change (update(), delete()) decides on a fresh exact read of the row
 * and replaces it with a compare-and-swap on its exact stored text, so a cache that is behind can cost a refused write, never an
 * overwrite of a document a newer version stored. More than one row of the key is a damaged state that is reported (CORRUPT or a
 * count above one) and left alone, never read as a document.
 *
 * What a fresh read proves. WordPress answers a statement that failed, and one that never ran, with an empty list, so an empty list from
 * Rows is not "no row". MetaRepository::exact_rows() asks with a statement that answers at least one row whenever it ran; an answer that is
 * not exactly that is not proven. update() then answers FAILED (nothing is written, nothing is read as absent, nothing is inserted) and
 * delete() answers false (the post is not known to be without a row). The read is bounded before anything is decided on it: at most two rows,
 * and a text only up to MAX_ROW_BYTES. A row whose value is SQL NULL (it has no bytes a compare-and-swap could hold) or whose text is longer than
 * the bound is damaged: CORRUPT, left alone, never given to a callback. A text a callback returns that is longer than the bound is never
 * written (FAILED), so a document this class wrote can always be read back by it.
 *
 * Known limit: post meta has no unique index, so two requests that add the first row of a post at the same moment can both insert.
 * Each of them looks again right after its insert and one that sees two rows takes its own row back, by its meta_id and the exact bytes it
 * just read (never the other's and never a row that changed), and reads the rows again. Only a row that is proven gone lets it retry
 * (CONFLICT, at most $tries attempts in all), so normally one document remains and in the worst interleaving none (two writers can both see
 * two rows and both take their own back; the next run writes it). Whatever is not proven is left exactly as it is and said so, never as a
 * readable document, never as a clean conflict and never retried: the duplicate is still there (the delete was refused, the row was changed)
 * is CORRUPT; the delete said it worked but the row is still read, the rows can not be read again, the insert gave no row number, a listener
 * threw after the insert, or the row read back is not the text that was inserted, is FAILED (this attempt's row may remain, and this class
 * can not look for a row it can not name or prove). This class is a low-level writer of one row, not a journal of several documents: it
 * has no transaction, it does not repair a duplicate and it does not delete a row it did not insert itself.
 */
final class MetaDocuments {

	public const WRITTEN   = 'written';
	public const UNCHANGED = 'unchanged';
	public const CONFLICT  = 'conflict';
	public const CORRUPT   = 'corrupt';
	public const REFUSED   = 'refused';
	public const FAILED    = 'failed';

	/**
	 * The most bytes of a document's text that are read and written. The largest document of this class is 262144 bytes (the analysis result); a longer text in the row is a damaged row.
	 */
	public const MAX_ROW_BYTES = 1048576;

	/**
	 * The cached stored text of a document and how many rows the key has on the post (for display and early answers, never to decide a write).
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @return array{count: int, value: string|null} The number of rows and the text of the only row (null when there is none or more than one).
	 */
	public function read( int $post_id, string $key ): array {
		$values = $post_id > 0 ? get_post_meta( $post_id, $key, false ) : array();
		$count  = is_array( $values ) ? count( $values ) : 0;

		return array(
			'count' => $count,
			'value' => 1 === $count && is_string( $values[0] ) ? $values[0] : null,
		);
	}

	/**
	 * Changes the document of a post with a compare-and-swap: the callback gets the exact stored text (null when there is none) and
	 * returns the new text, null for no change, or false to refuse (a document that is not this build's to change). When another
	 * writer changed the row meanwhile, the callback runs again on the fresh text, at most $tries times. The callback may run more
	 * than once, so it must have no effect of its own.
	 *
	 * Every attempt starts from a fresh exact read. A read that is not proven is FAILED. A statement that did not replace the row and left it
	 * exactly as it was read is the database's refusal, not a conflict with another writer, so it is FAILED at the next attempt instead of being
	 * asked again; only a row that is proven to differ from what was read (changed, removed, added to) is asked again, and when the attempts are
	 * used up on such changes the answer is CONFLICT.
	 *
	 * @param int      $post_id Post id.
	 * @param string   $key     Meta key.
	 * @param callable $change  Receives ?string, returns string|null|false.
	 * @param int      $tries   Most attempts.
	 * @return string WRITTEN, UNCHANGED, REFUSED, CONFLICT, CORRUPT or FAILED.
	 */
	public function update( int $post_id, string $key, callable $change, int $tries = 3 ): string {
		if ( $post_id < 1 ) {
			return self::FAILED;
		}

		$refused = null;

		for ( $try = 0; $try < $tries; ++$try ) {
			$rows = MetaRepository::exact_rows( 'post', $post_id, $key, self::MAX_ROW_BYTES );

			// The database did not answer provably: absent is never assumed, so nothing is decided, inserted or replaced.
			if ( null === $rows ) {
				return self::FAILED;
			}

			if ( count( $rows ) > 1 ) {
				return self::CORRUPT;
			}

			$row = $rows[0] ?? null;

			// A SQL NULL has no exact text to compare and a text beyond the bound is not a document of this class: left as it is.
			if ( null !== $row && MetaRepository::ROW_TEXT !== $row['kind'] ) {
				return self::CORRUPT;
			}

			$current = null === $row ? null : $row['value'];

			// The statement of the attempt before found this very row unchanged and still did not replace it: nobody else changed it, the database refused. Asking again is not a conflict.
			if ( null !== $refused && null !== $row && $refused['meta_id'] === $row['meta_id'] && $refused['text'] === $current ) {
				return self::FAILED;
			}

			$refused = null;
			$next    = $change( $current );

			if ( false === $next ) {
				return self::REFUSED;
			}

			if ( null === $next || $next === $current ) {
				return self::UNCHANGED;
			}

			// Only a text this class can read back is written.
			if ( ! is_string( $next ) || strlen( $next ) > self::MAX_ROW_BYTES ) {
				return self::FAILED;
			}

			if ( null === $row ) {
				$status = $this->insert( $post_id, $key, $next );

				if ( self::CONFLICT !== $status ) {
					return $status;
				}

				continue;
			}

			if ( Rows::replace_meta( 'post', $row['meta_id'], $post_id, $key, $row['value'], $next ) ) {
				return self::WRITTEN;
			}

			$refused = array(
				'meta_id' => $row['meta_id'],
				'text'    => $row['value'],
			);
		}

		// The attempts are used up. When the last statement was refused, ask once more what the row is: unchanged is the database's refusal and a read that is not proven is no answer (both FAILED); a row that is
		// proven to differ from what was read is the conflict.
		if ( null !== $refused ) {
			$rows = MetaRepository::exact_rows( 'post', $post_id, $key, self::MAX_ROW_BYTES );

			if ( null === $rows || ( 1 === count( $rows ) && $refused['meta_id'] === $rows[0]['meta_id'] && MetaRepository::ROW_TEXT === $rows[0]['kind'] && $refused['text'] === $rows[0]['value'] ) ) {
				return self::FAILED;
			}
		}

		return self::CONFLICT;
	}

	/**
	 * Deletes the document of a post when it has exactly one row; a document that changed meanwhile is left.
	 *
	 * @param int           $post_id Post id.
	 * @param string        $key     Meta key.
	 * @param callable|null $allowed Receives the exact stored text, returns whether this build may remove it (false leaves it).
	 * @return bool Whether the post has no row of the key afterwards. A read that is not proven (the database did not answer), a row that is not text within the bound and a row that was not deleted are all false.
	 */
	public function delete( int $post_id, string $key, ?callable $allowed = null ): bool {
		// Not a post: there is no row to leave behind.
		if ( $post_id < 1 ) {
			return true;
		}

		$rows = MetaRepository::exact_rows( 'post', $post_id, $key, self::MAX_ROW_BYTES );

		// Not known to be without a row is not "without a row".
		if ( null === $rows ) {
			return false;
		}

		if ( array() === $rows ) {
			return true;
		}

		if ( 1 !== count( $rows ) || MetaRepository::ROW_TEXT !== $rows[0]['kind'] || ( null !== $allowed && true !== $allowed( $rows[0]['value'] ) ) ) {
			return false;
		}

		return Rows::delete_meta( 'post', $rows[0]['meta_id'], $post_id, $key, $rows[0]['value'] );
	}

	/**
	 * Adds the first row of the key, reads the rows back and, when a second row appeared at the same moment, takes THIS attempt's row back (by its meta_id and the exact text this attempt inserted, never
	 * another row and never a row that another writer changed since) and asks for it again by its number. What is read decides, a read that is not proven decides nothing, and the answer of the delete is
	 * checked against it. Only the first two rows of the key are read, so this attempt's row can be behind two others: a list that lacks it proves its absence only when it is shorter than two; otherwise the
	 * row is asked for by its own number (MetaRepository::exact_rows() with a meta_id), before and after the delete.
	 *
	 * CONFLICT is answered only when nothing of this attempt remains (its row was proven taken back or gone, by number) and at most one other row stands, so the caller may try again. A duplicate that is still
	 * there because the delete was refused, because the row holds other bytes than the ones inserted (changed by another writer, which is kept) or because other rows are doubled is CORRUPT (damaged, left
	 * alone, never retried here). Everything that is neither proven gone nor proven still there is FAILED and is not retried: an insert that gave no row number or is not known to have been refused, a
	 * listener that threw after the insert, a readback that is not proven (before or after the take-back, or the one that counts the other rows), a delete that said it worked while the row is still read, and
	 * a single row that is not the text that was inserted. A clean conflict is therefore claimed only when the conditional delete (or its absence) and the read by number agree that nothing of this attempt
	 * remains. This class can not look for a row it can not name or prove, and it never inserts again after an own row that may remain.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @param string $value   Document text, at most MAX_ROW_BYTES.
	 * @return string WRITTEN, CONFLICT (nothing of this attempt remains), CORRUPT (duplicate rows remain) or FAILED.
	 */
	private function insert( int $post_id, string $key, string $value ): string {
		// Unique is off on purpose: the exact lookup of the caller is the check, and the meta API's own one would also see look-alike keys. A listener that throws after the row was inserted leaves a row this
		// class has no number for: it can not be looked for or taken back, so it is not retried.
		try {
			$meta_id = add_metadata( 'post', $post_id, $key, wp_slash( $value ), false );
		} catch ( Throwable ) {
			return self::FAILED;
		}

		if ( ! is_int( $meta_id ) || $meta_id < 1 ) {
			return self::FAILED;
		}

		$rows = MetaRepository::exact_rows( 'post', $post_id, $key, self::MAX_ROW_BYTES );

		// The rows can not be read back provably: this attempt's row may be there, so no conflict and no success is claimed.
		if ( null === $rows ) {
			return self::FAILED;
		}

		$own = self::row_of( $rows, $meta_id );

		if ( null === $own ) {
			// Fewer than two rows were read, so the list is all there is, and this attempt's row is not in it (somebody removed it): nothing of it remains.
			if ( count( $rows ) < 2 ) {
				return self::CONFLICT;
			}

			// Two other rows were read and the list stops there: this attempt's row may be behind them. Its presence or absence is asked by its own number (bounded and proven, whatever the number of rows), never by the list.
			$mine = MetaRepository::exact_rows( 'post', $post_id, $key, self::MAX_ROW_BYTES, $meta_id );

			if ( null === $mine ) {
				return self::FAILED;
			}

			// Gone, and two other rows are doubled: a damaged state that is reported, not repaired.
			if ( array() === $mine ) {
				return self::CORRUPT;
			}

			$own = $mine[0];
		}

		if ( 1 === count( $rows ) ) {
			// Exact readback: the one row is the text that was inserted. Anything else is a row that may remain with other bytes: not a document that was written.
			return MetaRepository::ROW_TEXT === $own['kind'] && $value === $own['value'] ? self::WRITTEN : self::FAILED;
		}

		// Only the row this attempt inserted, holding exactly the text it inserted, is deleted. A row that holds other bytes was changed since (by another writer): it is not this attempt's to take back and is
		// left exactly as it is. The delete is conditioned on the inserted text, never on the text that was just read.
		$removed = MetaRepository::ROW_TEXT === $own['kind'] && $value === $own['value'] && Rows::delete_meta( 'post', $meta_id, $post_id, $key, $value );
		$mine    = MetaRepository::exact_rows( 'post', $post_id, $key, self::MAX_ROW_BYTES, $meta_id );

		// Whether this attempt's row is still there is not known: no clean take-back is claimed, no conflict, no retry.
		if ( null === $mine ) {
			return self::FAILED;
		}

		if ( array() !== $mine ) {
			// The row is still there. The delete said it worked and the row is read nevertheless: the answers contradict each other (a lagging reader, a row put back), so it is not claimed as a damaged duplicate
			// either. A delete that took nothing (refused, or the row holds other bytes) leaves the row and the duplicate: damaged, as reported.
			return $removed ? self::FAILED : self::CORRUPT;
		}

		// This attempt's row is proven gone. Whether other rows are doubled is asked once more; a read that is not proven there is no clean answer either.
		$rows = MetaRepository::exact_rows( 'post', $post_id, $key, self::MAX_ROW_BYTES );

		if ( null === $rows ) {
			return self::FAILED;
		}

		return count( $rows ) > 1 ? self::CORRUPT : self::CONFLICT;
	}

	/**
	 * The row with this meta_id among the rows that were read, or null.
	 *
	 * @param array<int, array<string, mixed>> $rows    The rows of the key of one post.
	 * @param int                              $meta_id The meta_id.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param array<int, array{meta_id: int, object_id: int, kind: string, value: string}> $rows
	 * @phpstan-return array{meta_id: int, object_id: int, kind: string, value: string}|null
	 */
	private static function row_of( array $rows, int $meta_id ): ?array {
		foreach ( $rows as $row ) {
			if ( $row['meta_id'] === $meta_id ) {
				return $row;
			}
		}

		return null;
	}
}
