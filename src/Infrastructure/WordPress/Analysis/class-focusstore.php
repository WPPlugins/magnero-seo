<?php
/**
 * The focus keyphrases and cornerstone mark of posts, in one meta document each.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use Closure;
use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\Focus;
use MagneroSEO\Domain\Analysis\FocusState;
use MagneroSEO\Domain\Analysis\Keyphrase;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Rows;
use Throwable;

/**
 * Reads, writes and clears the focus document of a post (Focus), and finds the other posts that share a focus keyphrase (ANA-08: scan_sharing(), a keyset scan in bounded steps
 * that decides who may be counted before the cap and says when it did not look at everything).
 * It does not authorise anything: the caller has checked who may edit the post. A document of a newer version, or one that is
 * not a focus document at all, is never overwritten or deleted (save() answers BLOCKED).
 *
 * After a change that was really written (the compare-and-swap of the row succeeded: a document that was saved or cleared), save() fires the action
 * "magneroseo_document_written" once, with the document name ("focus"), the post ID and the normalised focus before and after (see announce()), for the
 * revision history. It is fired AFTER the write, never inside the callback of the compare-and-swap (that callback may run again), and never for a save that
 * changed nothing, was blocked, was refused or failed.
 *
 * Two ways to save. save() is the older one: the callers that have no basis (the screens, the tools) write the keyphrases they were given over whatever valid document is stored, each
 * write a compare-and-swap on the exact bytes it read just then. save_from() is for an edit that was made on a document it read earlier (the sidebar of the block editor): the stored row is
 * read fresh and exactly (fresh()), the edit must hold on THAT read (FocusExpectation), and the commit is then pinned to that very row, its number and its exact bytes, so that a document
 * that was changed, removed, recreated or doubled in the meantime is a conflict (or a damaged state) and is never overwritten. fresh() is also the read that tells an absent, a current, a corrupt,
 * a future and an unavailable document apart (FocusState), so that none of the last three is ever shown as "no keyphrases".
 */
final class FocusStore {

	public const SAVED   = 'saved';
	public const CLEARED = 'cleared';
	public const BLOCKED = 'blocked';
	public const FAILED  = 'failed';

	/**
	 * More answers of save_from(): the edit's basis is no longer the stored document (CONFLICT), what was asked for is what is stored (UNCHANGED), the right of the person was refused when asked
	 * again right before the write (DENIED), and the database or the right could not be proven (UNAVAILABLE: nothing was written, the same request may be asked again).
	 */
	public const UNCHANGED   = 'unchanged';
	public const CONFLICT    = 'conflict';
	public const DENIED      = 'denied';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * Most posts sharing a keyphrase that sharing() reports.
	 */
	public const MAX_SHARING = 25;

	/**
	 * The limits of the search for posts that share a keyphrase (scan_sharing()): documents per page, pages (queries), documents looked at in all, and the longest text of a
	 * document that can be a focus document. They are separate limits and each one that stops a search makes the answer "incomplete".
	 */
	public const PAGE_ROWS       = 50;
	public const MAX_QUERIES     = 8;
	public const MAX_SCANNED     = 400;
	public const MAX_VALUE_BYTES = 4096;

	/**
	 * The most bytes of the text of one focus document that get_exact() reads.
	 */
	public const EXACT_BYTES = 65536;

	/**
	 * Creates the store.
	 *
	 * @param MetaDocuments $documents Meta document access.
	 * @param string        $key       Meta key of the focus document (from StorageNames).
	 */
	public function __construct( private readonly MetaDocuments $documents, private readonly string $key ) {
	}

	/**
	 * The focus of a post, null when it has none or its document is not a focus document this build reads.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $turkish Whether the Turkish rule for I applies.
	 */
	public function get( int $post_id, bool $turkish ): ?Focus {
		$read = $this->documents->read( $post_id, $this->key );

		return null === $read['value'] ? null : Focus::from_document( $read['value'], $turkish );
	}

	/**
	 * The state of the stored document of a post (a Document constant); several rows count as invalid.
	 *
	 * @param int $post_id Post id.
	 */
	public function state( int $post_id ): string {
		$read = $this->documents->read( $post_id, $this->key );

		if ( $read['count'] > 1 ) {
			return Document::INVALID;
		}

		return Document::decode( $read['value'], Focus::VERSION )['state'];
	}

	/**
	 * Saves the focus of a post; an empty focus clears the document.
	 *
	 * @param int   $post_id Post id.
	 * @param Focus $focus   The validated focus.
	 * @param bool  $turkish Whether the Turkish rule for I made the key.
	 * @return string SAVED, CLEARED, BLOCKED or FAILED.
	 */
	public function save( int $post_id, Focus $focus, bool $turkish ): string {
		$state = $this->state( $post_id );

		if ( Document::NEWER === $state || Document::INVALID === $state ) {
			return self::BLOCKED;
		}

		$document = $focus->to_document( $turkish );

		// The state read above is the cached view: the exact stored text decides, so keyphrases of another version or a damaged
		// document are never replaced or removed because a cache was behind.
		if ( null === $document ) {
			$removed = null;
			$cleared = $focus->is_empty() && $this->documents->delete(
				$post_id,
				$this->key,
				static function ( string $current ) use ( &$removed ): bool {
					$removed = $current;

					return Document::CURRENT === Document::decode( $current, Focus::VERSION )['state'];
				}
			);

			if ( ! $cleared ) {
				return self::FAILED;
			}

			// A row that was there, was allowed to go and is gone is a change; a post that had no row changed nothing.
			if ( null !== $removed ) {
				$this->announce( $post_id, $removed, null, $turkish );
			}

			return self::CLEARED;
		}

		// The callback may run more than once (a lost race reads the row again): the text of its LAST run is the one the committed write was based on.
		$seen   = null;
		$status = $this->documents->update(
			$post_id,
			$this->key,
			static function ( ?string $current ) use ( $document, &$seen ): string|false {
				$seen = $current;

				return in_array( Document::decode( $current, Focus::VERSION )['state'], array( Document::NEWER, Document::INVALID ), true ) ? false : $document;
			}
		);

		if ( MetaDocuments::WRITTEN === $status ) {
			$this->announce( $post_id, $seen, $focus, $turkish );
		}

		return match ( $status ) {
			MetaDocuments::WRITTEN, MetaDocuments::UNCHANGED => self::SAVED,
			MetaDocuments::REFUSED, MetaDocuments::CORRUPT => self::BLOCKED,
			default => self::FAILED,
		};
	}

	/**
	 * Reads the row of the focus document of a post from the database, never from the meta cache, by one bounded, proven statement (MetaRepository::exact_rows(), matched on the bytes of the
	 * key), and says what it is: ABSENT, CURRENT, CORRUPT, FUTURE or UNAVAILABLE (FocusState). Reading writes nothing, repairs nothing and migrates nothing: a document of an older shape that this
	 * build reads is CURRENT as it is stored.
	 *
	 * A database that did not answer provably is UNAVAILABLE, never ABSENT. More than one row, a value that is SQL NULL or longer than the bound, text that is not a focus document, and a
	 * document of this version whose fields do not read as a focus are CORRUPT; a document of a later version is FUTURE. The row's number and exact text are kept for every state that has exactly
	 * one text row, so that a save can be pinned to them.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $turkish Whether the Turkish rule for I applies (it only decides which additional keyphrases are repeats).
	 */
	public function fresh( int $post_id, bool $turkish ): FocusBasis {
		$rows = $post_id > 0 ? MetaRepository::exact_rows( 'post', $post_id, $this->key, MetaDocuments::MAX_ROW_BYTES ) : null;

		// The database did not answer provably: nothing is known, and "no row" is never assumed.
		if ( null === $rows ) {
			return new FocusBasis( FocusState::UNAVAILABLE, 0, null, null, FocusState::reason( FocusState::UNAVAILABLE ) );
		}

		if ( array() === $rows ) {
			return new FocusBasis( FocusState::ABSENT );
		}

		// One document per post: several rows of exactly this key are a damaged state that is reported and left alone.
		if ( count( $rows ) > 1 ) {
			return new FocusBasis( FocusState::CORRUPT, 0, null, null, FocusState::reason( FocusState::CORRUPT ) );
		}

		// A SQL NULL has no bytes to compare and a text beyond the bound is not a document of this key: neither is decoded.
		if ( MetaRepository::ROW_TEXT !== $rows[0]['kind'] ) {
			return new FocusBasis( FocusState::CORRUPT, 0, null, null, FocusState::reason( FocusState::CORRUPT ) );
		}

		$read = FocusState::of_text( $rows[0]['value'], $turkish );

		return new FocusBasis( $read['state'], $rows[0]['meta_id'], $rows[0]['value'], $read['focus'], FocusState::reason( $read['state'] ) );
	}

	/**
	 * Saves the focus of a post only while the stored document still is the one the edits were made on, and pins the write to exactly that document. An empty focus clears the document.
	 *
	 * What happens, in this order, each step on the fresh exact read of the row (fresh()) and nothing decided on an earlier read:
	 *
	 *  1. The row is read. A read that is not proven is UNAVAILABLE; a corrupt or a future document is BLOCKED (note: corrupt_document, newer_version); neither is written.
	 *  2. The expectation (FocusExpectation: the editor's token and/or the keyphrases it read) must hold on THAT read, else CONFLICT (stale_basis). The read is the basis from here on and is never
	 *     replaced by another one: nothing below runs on a different row.
	 *  3. A save that asks for what the row already holds (or an empty focus where nothing is stored) is UNCHANGED: nothing is written and nothing is announced.
	 *  4. The right of the person is asked once more, right before the statement ($permitted: '' for allowed, 'forbidden', or anything else for "could not be proven"): DENIED (rights_forbidden) or
	 *     UNAVAILABLE (rights_unavailable), nothing written.
	 *  5. The commit is ONE conditional statement on that basis: a row that was read is replaced (or deleted, for an empty focus) by its meta_id, its exact key and its exact bytes, so a row that was
	 *     changed, deleted, deleted and created again (another number) or whose object is another is never touched; with no row, the first row is added (the table has no unique index on the key: see
	 *     MetaDocuments::update(), which looks at the rows right after the insert, takes THIS attempt's row back when a competitor inserted too and never touches the competitor's), and a row that
	 *     is there by the time of the insert is the other writer's and ends in CONFLICT, whatever it holds. The callback of that insert pins "no row" on EVERY run, so a lost race is read again on
	 *     the fresh row and never turns into an overwrite.
	 *  6. The rows are read back, provably. SAVED or CLEARED only when the one row is the one that was written, with the bytes that were written. A statement that changed nothing is told apart by looking
	 *     again: the row changed or vanished (CONFLICT, changed_meanwhile), a second row appeared (BLOCKED, duplicate_rows), the row is as it was read and the database refused (FAILED, write_failed), or the
	 *     row holds the very bytes this write meant to store (FAILED, outcome_ambiguous: it may be somebody's identical write, so it is neither claimed nor announced). A read-back that is not proven is FAILED
	 *     (readback_unavailable), because whether the statement changed the row is not known.
	 *
	 * After SAVED or CLEARED, and only then, the action "magneroseo_document_written" is fired once (see announce()), with the exact text the commit was pinned to as "before". Nothing is retried here:
	 * a CONFLICT is an answer the person decides on. Like every write of this class, no core meta action is fired for a replaced or a deleted row, and a first row goes through add_metadata().
	 *
	 * @param int              $post_id   Post id.
	 * @param Focus            $focus     The validated focus to store.
	 * @param bool             $turkish   Whether the Turkish rule for I made the key.
	 * @param FocusExpectation $expect    What the edits were made on.
	 * @param Closure|null     $permitted Receives nothing and answers '' (the person may still do it), 'forbidden' or anything else for "not proven"; null asks nothing.
	 * @return array{status: string, note: string} The status (SAVED, CLEARED, UNCHANGED, CONFLICT, BLOCKED, DENIED, UNAVAILABLE or FAILED) and a fixed word that says what is known (empty for a good one).
	 *
	 * @phpstan-param (Closure(): string)|null $permitted
	 */
	public function save_from( int $post_id, Focus $focus, bool $turkish, FocusExpectation $expect, ?Closure $permitted = null ): array {
		$basis = $this->fresh( $post_id, $turkish );

		if ( FocusState::UNAVAILABLE === $basis->state ) {
			return self::answer( self::UNAVAILABLE, 'read_unavailable' );
		}

		if ( ! $basis->writable() ) {
			return self::answer( self::BLOCKED, $basis->reason );
		}

		if ( ! $expect->holds( $basis ) ) {
			return self::answer( self::CONFLICT, 'stale_basis' );
		}

		$document = $focus->to_document( $turkish );

		// A focus that has something to store but cannot be encoded is not written (an empty one has no document, on purpose).
		if ( null === $document && ! $focus->is_empty() ) {
			return self::answer( self::FAILED, 'not_storable' );
		}

		if ( null === $document ? FocusState::ABSENT === $basis->state : $document === $basis->raw ) {
			return self::answer( self::UNCHANGED );
		}

		$right = self::right( $permitted );

		if ( '' !== $right ) {
			return 'forbidden' === $right ? self::answer( self::DENIED, 'rights_forbidden' ) : self::answer( self::UNAVAILABLE, 'rights_unavailable' );
		}

		return $basis->has_row() ? $this->change_from( $post_id, $basis, $focus, $document, $turkish ) : $this->create_from( $post_id, $focus, $document, $turkish );
	}

	/**
	 * The ids of the other PUBLIC posts (published, without a password, of a public type) that have the same focus keyphrase under the same rule, at most MAX_SHARING of them.
	 *
	 * Kept for the callers of version 1: it asks scan_sharing() with the public rule and returns only the ids that it found. What it can NOT say is whether the search reached the
	 * end of the candidates (a caller that has to know asks scan_sharing()); its answer is never padded with posts that only look alike, and it holds no draft, private or
	 * protected post, so what it returns may be shown to anybody.
	 *
	 * @param int   $post_id Post id (left out of the answer).
	 * @param Focus $focus   The focus.
	 * @param bool  $turkish Whether the Turkish rule for I applies.
	 * @return list<int>
	 */
	public function sharing( int $post_id, Focus $focus, bool $turkish ): array {
		return $this->scan_sharing( $post_id, $focus, $turkish )['ids'];
	}

	/**
	 * Looks for the other posts that have the same focus keyphrase under the same rule, in bounded steps, and says whether it looked at all of them (ANA-08).
	 *
	 * The documents are read in ascending order of their row number, one page of PAGE_ROWS at a time (a keyset: "the rows after the last one seen"), so no page depends on how
	 * many rows came before it and nothing is read twice. The candidates are found by the text of the stored key (a lookup on the exact key of the meta and a LIKE on the key
	 * fragment, which the collation of the database may widen), and every candidate is checked again in PHP on the exact stored key, so look-alike text and a key of another
	 * rule never count. Rows are only taken while their text is at most MAX_VALUE_BYTES (a focus document is a few hundred bytes; a longer text is not one).
	 *
	 * Who may see a post is decided BEFORE it counts towards the result cap: the page of candidates that match is looked up once (the status, the password and the type of the
	 * posts, no content), and the closure decides for each; without a closure the public rule applies (published, no password, a public type). The closure must not rely on
	 * anything that is not in those four facts: the caller applies the rights of a person on the ids this method returns.
	 *
	 * The three scan limits are separate and reported as such: at most MAX_QUERIES queries, at most MAX_SCANNED rows and at most MAX_SHARING results. "complete" is true only
	 * when the candidates were read to their end with nothing unreadable: a search that stopped on a limit, a failed query, a post with more than one focus row (its answer
	 * cannot be known, so it is left out of the result) or a candidate that could not be decoded says "incomplete", and a caller never says "no other page" from it.
	 *
	 * @param int          $post_id Post id (left out of the answer).
	 * @param Focus        $focus   The focus.
	 * @param bool         $turkish Whether the Turkish rule for I applies.
	 * @param Closure|null $visible Receives array{id: int, status: string, password: bool, type: string} and returns whether that post may be counted; null for the public rule.
	 * @return array{ids: list<int>, complete: bool, capped: bool, scanned: int, queries: int, unreadable: int}
	 *
	 * @phpstan-param (Closure(array{id: int, status: string, password: bool, type: string}): bool)|null $visible
	 */
	public function scan_sharing( int $post_id, Focus $focus, bool $turkish, ?Closure $visible = null ): array {
		global $wpdb;

		$answer   = array(
			'ids'        => array(),
			'complete'   => true,
			'capped'     => false,
			'scanned'    => 0,
			'queries'    => 0,
			'unreadable' => 0,
		);
		$fragment = $focus->search_fragment( $turkish );

		if ( null === $fragment || null === $focus->primary ) {
			return $answer;
		}

		$wanted  = Focus::key_of( $focus->primary, $turkish );
		$like    = '%' . $wpdb->esc_like( $fragment ) . '%';
		$after   = 0;
		$seen    = array();
		$doubled = array();
		$found   = array();
		$done    = false;

		while ( $answer['queries'] < self::MAX_QUERIES && $answer['scanned'] < self::MAX_SCANNED ) {
			++$answer['queries'];

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded page of the focus documents after a row number, found by the key text; the meta API cannot search a value, and WP_Query would join the whole post table for it.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, post_id, meta_value FROM %i WHERE meta_key = %s AND meta_key = CAST(%s AS BINARY) AND meta_id > %d AND post_id <> %d AND LENGTH(meta_value) <= %d AND meta_value LIKE %s ORDER BY meta_id ASC LIMIT %d', $wpdb->postmeta, $this->key, $this->key, $after, $post_id, self::MAX_VALUE_BYTES, $like, self::PAGE_ROWS ), ARRAY_A );

			if ( ! is_array( $rows ) ) {
				// A failed query is not "nothing found".
				$answer['complete'] = false;

				break;
			}

			$matched = array();

			foreach ( $rows as $row ) {
				$after = max( $after, (int) ( $row['meta_id'] ?? 0 ) );

				++$answer['scanned'];

				$other = Focus::from_document( $row['meta_value'] ?? null, $turkish );

				if ( null === $other ) {
					// The text carries the key but is not a document this build reads (a later version, a damaged one): it may or may not share the keyphrase.
					++$answer['unreadable'];

					continue;
				}

				if ( null === $other->primary || Focus::key_of( $other->primary, $turkish ) !== $wanted ) {
					continue;
				}

				$other_id = (int) ( $row['post_id'] ?? 0 );

				if ( $other_id < 1 ) {
					++$answer['unreadable'];

					continue;
				}

				if ( isset( $seen[ $other_id ] ) ) {
					$doubled[ $other_id ] = true;

					continue;
				}

				$seen[ $other_id ] = true;
				$matched[]         = $other_id;
			}

			foreach ( $this->visible_ids( $matched, $visible ) as $visible_id ) {
				$found[] = $visible_id;
			}

			if ( count( $found ) >= self::MAX_SHARING ) {
				$answer['capped'] = true;

				break;
			}

			if ( count( $rows ) < self::PAGE_ROWS ) {
				$done = true;

				break;
			}
		}

		$found                = array_values( array_filter( $found, static fn ( int $id ): bool => ! isset( $doubled[ $id ] ) ) );
		$answer['ids']        = array_slice( $found, 0, self::MAX_SHARING );
		$answer['unreadable'] = $answer['unreadable'] + count( $doubled );
		$answer['complete']   = $answer['complete'] && $done && ! $answer['capped'] && 0 === $answer['unreadable'];

		return $answer;
	}

	/**
	 * The focus of a post, read from its own row by an exact, bounded read (at most two rows are looked at and a text of at most 64 KiB is taken), without filling the meta cache
	 * of the post: for the background run and the explicit analysis of one post, where a post with a megabyte of builder meta must not be loaded to read one small document.
	 * Null when the post has none, has more than one row of the key, or a text that is not a focus document of this build; get() is the cached view for screens.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $turkish Whether the Turkish rule for I applies.
	 */
	public function get_exact( int $post_id, bool $turkish ): ?Focus {
		$rows = $post_id > 0 ? MetaRepository::exact_rows( 'post', $post_id, $this->key, self::EXACT_BYTES ) : null;

		if ( null === $rows || 1 !== count( $rows ) || MetaRepository::ROW_TEXT !== $rows[0]['kind'] ) {
			return null;
		}

		return Focus::from_document( $rows[0]['value'], $turkish );
	}

	/**
	 * Whether the stored key of the post's focus is the one the current rule makes (or there is no focus keyphrase to key): read by the exact, bounded read, so that asking does not
	 * load the meta of the post. False means refresh_key() has work to do. A document that cannot be read as a focus of this build counts as current (it is never touched).
	 *
	 * @param int  $post_id Post id.
	 * @param bool $turkish Whether the Turkish rule for I applies now.
	 */
	public function key_current( int $post_id, bool $turkish ): bool {
		$rows = $post_id > 0 ? MetaRepository::exact_rows( 'post', $post_id, $this->key, self::EXACT_BYTES ) : null;

		if ( null === $rows || 1 !== count( $rows ) || MetaRepository::ROW_TEXT !== $rows[0]['kind'] ) {
			return true;
		}

		$focus = Focus::from_document( $rows[0]['value'], $turkish );

		if ( null === $focus || null === $focus->primary ) {
			return true;
		}

		return str_contains( $rows[0]['value'], '"k":"' . Focus::key_of( $focus->primary, $turkish ) . '"' );
	}

	/**
	 * The ids among those given that the rule lets through: one query for the status, the password and the type of the posts (nothing else of them is read), then the closure.
	 *
	 * @param array<int, int> $ids     Candidate post ids (at most PAGE_ROWS).
	 * @param Closure|null    $visible The rule, null for the public one.
	 * @return list<int> The ids that pass, in the order given.
	 *
	 * @phpstan-param list<int> $ids
	 */
	private function visible_ids( array $ids, ?Closure $visible ): array {
		global $wpdb;

		if ( array() === $ids ) {
			return array();
		}

		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One read of the status, the password and the type of at most a page of posts, by their IDs; the table is an identifier placeholder and every ID a number placeholder built from the count, and no content is read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, post_status, post_password, post_type FROM %i WHERE ID IN (' . $marks . ')', ...array_merge( array( $wpdb->posts ), $ids ) ), ARRAY_A );
		$by   = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by[ (int) ( $row['ID'] ?? 0 ) ] = array(
				'id'       => (int) ( $row['ID'] ?? 0 ),
				'status'   => (string) ( $row['post_status'] ?? '' ),
				'password' => '' !== (string) ( $row['post_password'] ?? '' ),
				'type'     => (string) ( $row['post_type'] ?? '' ),
			);
		}

		$passed = array();

		foreach ( $ids as $id ) {
			$facts = $by[ $id ] ?? null;

			if ( null === $facts ) {
				continue;
			}

			$ok = null === $visible ? ( 'publish' === $facts['status'] && ! $facts['password'] && is_post_type_viewable( $facts['type'] ) ) : true === $visible( $facts );

			if ( $ok ) {
				$passed[] = $id;
			}
		}

		return $passed;
	}

	/**
	 * Rewrites the stored key of a post's focus under the current rule when it was made under the other one. Only the key can change.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $turkish Whether the Turkish rule for I applies now.
	 * @return bool Whether the document was rewritten.
	 */
	public function refresh_key( int $post_id, bool $turkish ): bool {
		$focus = $this->get( $post_id, $turkish );
		$read  = $this->documents->read( $post_id, $this->key );

		if ( null === $focus || null === $read['value'] || null === $focus->primary ) {
			return false;
		}

		$wanted = Focus::key_of( $focus->primary, $turkish );

		if ( str_contains( $read['value'], '"k":"' . $wanted . '"' ) ) {
			return false;
		}

		// Only the key can change, and only on the exact stored text: a document that changed meanwhile or is not this version's is left.
		$status = $this->documents->update(
			$post_id,
			$this->key,
			static function ( ?string $current ) use ( $turkish ): ?string {
				$stored = null === $current ? null : Focus::from_document( $current, $turkish );

				if ( null === $stored || null === $stored->primary || str_contains( (string) $current, '"k":"' . Focus::key_of( $stored->primary, $turkish ) . '"' ) ) {
					return null;
				}

				return $stored->to_document( $turkish );
			}
		);

		return MetaDocuments::WRITTEN === $status;
	}

	/**
	 * Whether any document of the key exists at all (used to tell "no keyphrases saved yet" from "none found").
	 */
	public function any_saved(): bool {
		return Rows::meta_exists( 'post', $this->key );
	}

	/**
	 * What the right of the person is right now, asked of the closure of save_from().
	 *
	 * @param Closure|null $permitted Receives nothing, answers '' (allowed), 'forbidden' or anything else.
	 * @return string '' when the person may still do it, 'forbidden' when they may not, 'unavailable' when it could not be proven (a closure that throws included).
	 *
	 * @phpstan-param (Closure(): string)|null $permitted
	 */
	private static function right( ?Closure $permitted ): string {
		if ( null === $permitted ) {
			return '';
		}

		try {
			$answer = $permitted();
		} catch ( Throwable ) {
			return 'unavailable';
		}

		if ( '' === $answer ) {
			return '';
		}

		return 'forbidden' === $answer ? 'forbidden' : 'unavailable';
	}

	/**
	 * Adds the first row of the document on a basis that said "no row". The callback of the insert pins that basis on EVERY run (it runs again after a lost race, on the fresh row): any row that is
	 * there by then is another writer's, whatever it holds, so it never returns a text to write over it, and the insert looks for a competing first row by itself (MetaDocuments::update()).
	 *
	 * @param int         $post_id  Post id.
	 * @param Focus       $focus    The focus that is stored.
	 * @param string|null $document The text to store (null: nothing to store, so nothing is added).
	 * @param bool        $turkish  Whether the Turkish rule for I made the key.
	 * @return array{status: string, note: string}
	 */
	private function create_from( int $post_id, Focus $focus, ?string $document, bool $turkish ): array {
		if ( null === $document ) {
			return self::answer( self::UNCHANGED );
		}

		$taken  = false;
		$status = $this->documents->update(
			$post_id,
			$this->key,
			static function ( ?string $current ) use ( $document, &$taken ): string|false {
				$taken = null !== $current;

				return $taken ? false : $document;
			}
		);

		if ( MetaDocuments::WRITTEN === $status ) {
			$this->announce( $post_id, null, $focus, $turkish );

			return self::answer( self::SAVED );
		}

		return match ( $status ) {
			MetaDocuments::REFUSED => $taken ? self::answer( self::CONFLICT, 'changed_meanwhile' ) : self::answer( self::FAILED, 'write_failed' ),
			MetaDocuments::CONFLICT => self::answer( self::CONFLICT, 'changed_meanwhile' ),
			MetaDocuments::CORRUPT => self::answer( self::BLOCKED, 'corrupt_document' ),
			default => self::answer( self::FAILED, 'write_failed' ),
		};
	}

	/**
	 * Replaces (or deletes, for an empty focus) the row that was read, in ONE statement that names its meta_id, its object, its exact key and its exact bytes, then reads the rows back, provably, and
	 * says what the statement came to (see save_from()). A statement that did not take is classified by what the rows say AFTER it, never by the answer of the statement alone.
	 *
	 * @param int         $post_id  Post id.
	 * @param FocusBasis  $basis    The fresh read the edit holds on (it has a row).
	 * @param Focus       $focus    The focus that is stored (the empty one for a clear).
	 * @param string|null $document The text to store, null to remove the row.
	 * @param bool        $turkish  Whether the Turkish rule for I made the key.
	 * @return array{status: string, note: string}
	 */
	private function change_from( int $post_id, FocusBasis $basis, Focus $focus, ?string $document, bool $turkish ): array {
		$raw  = (string) $basis->raw;
		$done = null === $document ? Rows::delete_meta( 'post', $basis->meta_id, $post_id, $this->key, $raw ) : Rows::replace_meta( 'post', $basis->meta_id, $post_id, $this->key, $raw, $document );
		$rows = MetaRepository::exact_rows( 'post', $post_id, $this->key, MetaDocuments::MAX_ROW_BYTES );

		// What the row holds now cannot be read provably: whether the statement changed it is not known, so nothing is claimed ("conflict", "gone", "saved") and nothing is announced.
		if ( null === $rows ) {
			return self::answer( self::FAILED, 'readback_unavailable' );
		}

		if ( ! $done ) {
			return self::refused( $rows, $basis, $document );
		}

		// An empty text is "no document": the announcement says there was none before.
		$before = '' === $raw ? null : $raw;

		if ( null === $document ) {
			// Deleted: no row of the key may be there now (one that is was added right after the delete, and what the post holds is not known).
			if ( array() !== $rows ) {
				return self::answer( self::FAILED, 'row_present_after_delete' );
			}

			$this->announce( $post_id, $before, null, $turkish );

			return self::answer( self::CLEARED );
		}

		$own = 1 === count( $rows ) ? $rows[0] : null;

		if ( null === $own || $own['meta_id'] !== $basis->meta_id || MetaRepository::ROW_TEXT !== $own['kind'] || $own['value'] !== $document ) {
			return self::answer( self::FAILED, count( $rows ) > 1 ? 'duplicate_present' : 'readback_differs' );
		}

		$this->announce( $post_id, $before, $focus, $turkish );

		return self::answer( self::SAVED );
	}

	/**
	 * What a statement that changed nothing means, from the rows read (provably) after it: a second row (damaged now), the row exactly as it was read (the database refused), the row holding the
	 * bytes this write meant to store (the outcome is ambiguous: not claimed), and anything else (no row, another number, other bytes) is a document that was changed under the statement.
	 *
	 * @param array<int, array<string, mixed>> $rows     The rows of the key of the post, read after the statement.
	 * @param FocusBasis                       $basis    The basis the statement was pinned to.
	 * @param string|null                      $document The text this write meant to store, null for a delete.
	 * @return array{status: string, note: string}
	 *
	 * @phpstan-param array<int, array{meta_id: int, object_id: int, kind: string, value: string}> $rows
	 */
	private static function refused( array $rows, FocusBasis $basis, ?string $document ): array {
		if ( count( $rows ) > 1 ) {
			return self::answer( self::BLOCKED, 'duplicate_rows' );
		}

		if ( 1 === count( $rows ) && $rows[0]['meta_id'] === $basis->meta_id && MetaRepository::ROW_TEXT === $rows[0]['kind'] ) {
			if ( $rows[0]['value'] === $basis->raw ) {
				return self::answer( self::FAILED, 'write_failed' );
			}

			// The statement said it changed nothing, yet the row holds the bytes this write meant to store: it may be this write or somebody's identical one. Not claimed, not announced.
			if ( null !== $document && $rows[0]['value'] === $document ) {
				return self::answer( self::FAILED, 'outcome_ambiguous' );
			}
		}

		return self::answer( self::CONFLICT, 'changed_meanwhile' );
	}

	/**
	 * The answer of save_from().
	 *
	 * @param string $status One of the status constants.
	 * @param string $note   A fixed word that says what is known, empty for none.
	 * @return array{status: string, note: string}
	 */
	private static function answer( string $status, string $note = '' ): array {
		return array(
			'status' => $status,
			'note'   => $note,
		);
	}

	/**
	 * Tells the listeners that the focus document of a post was really changed, after the write: the document name, the post ID and the normalised focus before and
	 * after, each as {primary: text or null, extra: list of texts, cornerstone: boolean}. The focus before is null when the text that was stored cannot be read as a
	 * focus of this build (so that nothing is said about what it held); a post that had no document held the empty focus. A listener that throws does not undo the
	 * write and does not stop the caller.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $before  The exact text that was stored when the write was made, null when there was none.
	 * @param Focus|null  $after   The focus that was written, null for a document that was removed.
	 * @param bool        $turkish Whether the Turkish rule for I applies.
	 */
	private function announce( int $post_id, ?string $before, ?Focus $after, bool $turkish ): void {
		try {
			if ( null === $before ) {
				$was = self::values( null );
			} else {
				$stored = Focus::from_document( $before, $turkish );
				$was    = null === $stored ? null : self::values( $stored );
			}

			/**
			 * Fires after the focus document of a post was changed by the product, stored and read back: the document name ("focus"), the post ID, the normalised
			 * focus before (null when the stored text could not be read as a focus) and after. Never fires for a save that changed nothing, was blocked or failed.
			 *
			 * @param string                    $document The document name, "focus".
			 * @param int                       $post_id  The post ID.
			 * @param array<string, mixed>|null $before   The focus before.
			 * @param array<string, mixed>      $after    The focus after.
			 */
			do_action( 'magneroseo_document_written', 'focus', $post_id, $was, self::values( $after ) );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * The normalised values of a focus: the three fields, typed (the empty focus when there is none).
	 *
	 * @param Focus|null $focus The focus.
	 * @return array{primary: string|null, extra: list<string>, cornerstone: bool}
	 */
	private static function values( ?Focus $focus ): array {
		return array(
			'primary'     => null === $focus || null === $focus->primary ? null : $focus->primary->text,
			'extra'       => null === $focus ? array() : array_values( array_map( static fn ( Keyphrase $phrase ): string => $phrase->text, $focus->extra ) ),
			'cornerstone' => null !== $focus && $focus->cornerstone,
		);
	}
}
