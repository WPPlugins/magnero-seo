<?php
/**
 * The journal of one post in its own meta: read fresh, changed one exact row at a time.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use Closure;
use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\LinkEditing\Code;
use MagneroSEO\Domain\Analysis\LinkEditing\Journal;
use MagneroSEO\Infrastructure\WordPress\Analysis\MetaDocuments;

/**
 * One row of the exact meta key per post (MetaDocuments finds it by bytes and changes it with a compare-and-swap, so a look-alike key is never touched).
 * A journal is read FRESH for every decision (the cached meta view is only for display), because a rollback or a recovery that acted on a stale journal would
 * be acting on a promise that may no longer stand. A row that holds no entry any more is deleted, only while it is still exactly an empty journal.
 */
final class JournalStore {

	public const APPLIED   = 'applied';
	public const UNCHANGED = 'unchanged';
	public const REFUSED   = 'refused';
	public const FAILED    = 'failed';

	/**
	 * Creates the store.
	 *
	 * @param MetaDocuments $documents Post meta documents.
	 * @param string        $key       Meta key (from LinkEditNames).
	 */
	public function __construct( private readonly MetaDocuments $documents, private readonly string $key ) {
	}

	/**
	 * The journal of a post as it is stored right now: an empty journal when there is none, null when the row is of a newer version, damaged or doubled.
	 *
	 * @param int $post_id Post ID.
	 */
	public function fresh( int $post_id ): ?Journal {
		$raw    = null;
		$status = $this->documents->update(
			$post_id,
			$this->key,
			static function ( ?string $stored ) use ( &$raw ): null {
				$raw = $stored;

				return null;
			}
		);

		if ( MetaDocuments::UNCHANGED !== $status ) {
			return null;
		}

		return Journal::from_document( $raw );
	}

	/**
	 * Changes the journal of a post.
	 *
	 * @param int     $post_id Post ID.
	 * @param Closure $change  Receives the fresh Journal and returns the new Journal, null for no change, or a Code word to refuse; it may run more than once, so it must have no effect of its own.
	 * @return array{status: string, code: string, journal: Journal|null} APPLIED (the new journal), UNCHANGED, REFUSED (the word) or FAILED (the row could not be read or written).
	 *
	 * @phpstan-param Closure(Journal): (Journal|string|null) $change
	 */
	public function update( int $post_id, Closure $change ): array {
		$result = null;
		$code   = '';

		$status = $this->documents->update(
			$post_id,
			$this->key,
			static function ( ?string $raw ) use ( $change, &$result, &$code ): string|false|null {
				$journal = Journal::from_document( $raw );
				$result  = null;

				if ( null === $journal ) {
					$code = Code::JOURNAL_FAILED;

					return false;
				}

				$next = $change( $journal );

				if ( is_string( $next ) ) {
					$code = $next;

					return false;
				}

				if ( null === $next ) {
					return null;
				}

				$text = $next->to_document();

				if ( null === $text ) {
					$code = Code::JOURNAL_FULL;

					return false;
				}

				$result = $next;

				return $text;
			}
		);

		if ( MetaDocuments::WRITTEN === $status ) {
			if ( $result instanceof Journal && $result->is_empty() ) {
				$this->documents->delete(
					$post_id,
					$this->key,
					static function ( string $stored ): bool {
						$journal = Journal::from_document( $stored );

						return null !== $journal && $journal->is_empty();
					}
				);
			}

			return $this->answer( self::APPLIED, '', $result );
		}

		if ( MetaDocuments::UNCHANGED === $status ) {
			return $this->answer( self::UNCHANGED, '', null );
		}

		if ( MetaDocuments::REFUSED === $status ) {
			return $this->answer( self::REFUSED, '' === $code ? Code::JOURNAL_FAILED : $code, null );
		}

		return $this->answer( self::FAILED, Code::JOURNAL_FAILED, null );
	}

	/**
	 * The answer of an update.
	 *
	 * @param string       $status One of the status constants.
	 * @param string       $code   A Code word, empty for none.
	 * @param Journal|null $journal The journal that was stored.
	 * @return array{status: string, code: string, journal: Journal|null}
	 */
	private function answer( string $status, string $code, ?Journal $journal ): array {
		return array(
			'status'  => $status,
			'code'    => $code,
			'journal' => $journal,
		);
	}
}
