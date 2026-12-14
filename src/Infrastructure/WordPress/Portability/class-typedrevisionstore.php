<?php
/**
 * The post meta row that keeps the typed revisions of one post (focus and schema): read exactly, changed only by compare-and-swap on the exact bytes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Domain\Portability\TypedRevisionLog;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * One row per post, under the key Names::META_TYPED_REVISIONS: the canonical JSON text of a TypedRevisionLog. It is written by the product only, and it goes with
 * the post when WordPress deletes the post (the core removes every meta row of a deleted post), so there is nothing to clean up on a schedule. Bounded by the log
 * itself (count, bytes, age). It is the same kind of store as RevisionStore and a different row: the SEO history and the typed history never read or replace
 * each other.
 *
 *  - read() asks the database for the exact rows of the key of the post (a verified read: a database that could not be asked is "error", never "no revisions"),
 *    and says "blocked" for two rows, for a document of a newer version and for one that is damaged or not exactly a document of this build (never replaced);
 *    the word of why is in "code" (Code::DUPLICATE_ROWS, FUTURE_DOCUMENT or CORRUPT_DOCUMENT).
 *  - append() adds one entry with a compare-and-swap on the exact bytes that were read (Rows::replace_meta: the meta ID, the object, the key and the bytes are all
 *    in the condition; an affected row is the proof), or adds the first row with RevisionRows::insert_first(): one statement that also requires that the post exists
 *    and has no row of the key yet, followed by a verified look (the row is there with exactly these bytes and is the only row of the key; a second row of the same
 *    moment is taken back by its own meta ID and bytes, never another writer's row; what is not proven is reported as not recorded and is never tried again). A
 *    lost race reads again (at most three tries). It never throws and it reports failure as a word: the caller decides what a failure means (see RevisionRecorder).
 *    There is no lock and no unique index: two requests that add the first row at the same moment can both take their own row back and record neither (reported).
 */
final class TypedRevisionStore {

	public const OK       = 'ok';
	public const BLOCKED  = 'blocked';
	public const ERROR    = 'error';
	public const RECORDED = 'recorded';
	public const FAILED   = 'failed';

	/**
	 * Creates the store.
	 *
	 * @param Clock $clock The clock.
	 */
	public function __construct( private readonly Clock $clock ) {
	}

	/**
	 * The typed revisions of a post as they are stored right now.
	 *
	 * @param int $id Post ID.
	 * @return array{status: string, code: string, log: TypedRevisionLog|null, raw: string|null, meta_id: int}
	 */
	public function read( int $id ): array {
		$rows = VerifiedReads::meta_rows_of_object( 'post', $id, Names::META_TYPED_REVISIONS );

		if ( null === $rows ) {
			return $this->answer( self::ERROR, Code::READ_FAILED, null, null, 0 );
		}

		if ( array() === $rows ) {
			return $this->answer( self::OK, '', TypedRevisionLog::empty(), null, 0 );
		}

		if ( count( $rows ) > 1 ) {
			return $this->answer( self::BLOCKED, Code::DUPLICATE_ROWS, null, null, 0 );
		}

		$inspected = TypedRevisionLog::inspect( $rows[0]['meta_value'] );

		if ( TypedRevisionLog::OK !== $inspected['state'] || null === $inspected['log'] ) {
			return $this->answer( self::BLOCKED, TypedRevisionLog::NEWER === $inspected['state'] ? Code::FUTURE_DOCUMENT : Code::CORRUPT_DOCUMENT, null, null, 0 );
		}

		return $this->answer( self::OK, '', $inspected['log'], $rows[0]['meta_value'], $rows[0]['meta_id'] );
	}

	/**
	 * Adds one entry to the typed revisions of a post.
	 *
	 * @param int                  $id   Post ID.
	 * @param array<string, mixed> $made The entry from TypedRevisionLog::make().
	 * @return string RECORDED or FAILED.
	 *
	 * @phpstan-param array{t: int, a: int, s: string, o: string, d: string, c: list<array{f: string, b: mixed, a: mixed, m: int}>} $made
	 */
	public function append( int $id, array $made ): string {
		for ( $try = 0; $try < 3; ++$try ) {
			$read = $this->read( $id );

			if ( self::OK !== $read['status'] || null === $read['log'] ) {
				return self::FAILED;
			}

			$next = $read['log']->with_entry( $made, $this->clock->now() );
			$text = null === $next ? null : $next->to_document();

			if ( null === $text ) {
				return self::FAILED;
			}

			if ( null !== $read['raw'] ) {
				// A compare-and-swap on the meta ID and the exact old bytes: an affected row is the proof, and a later change of somebody else does not undo it.
				if ( Rows::replace_meta( 'post', $read['meta_id'], $id, Names::META_TYPED_REVISIONS, $read['raw'], $text ) ) {
					return self::RECORDED;
				}

				continue;
			}

			// The first row: one statement, then a verified look at what the table holds (RevisionRows). "Inserted" is not "recorded", and what is not proven is never
			// tried again here (a second insert could duplicate the row the first one may have made).
			$first = RevisionRows::insert_first( 'post', $id, Names::META_TYPED_REVISIONS, $text );

			if ( RevisionRows::RECORDED === $first ) {
				return self::RECORDED;
			}

			if ( RevisionRows::CONFLICT !== $first ) {
				return self::FAILED;
			}
		}

		return self::FAILED;
	}

	/**
	 * One answer of read().
	 *
	 * @param string                $status  OK, BLOCKED or ERROR.
	 * @param string                $code    A Code word, empty for none.
	 * @param TypedRevisionLog|null $log     The log.
	 * @param string|null           $raw     The exact stored text, null for none.
	 * @param int                   $meta_id The meta ID of the row, 0 for none.
	 * @return array{status: string, code: string, log: TypedRevisionLog|null, raw: string|null, meta_id: int}
	 */
	private function answer( string $status, string $code, ?TypedRevisionLog $log, ?string $raw, int $meta_id ): array {
		return array(
			'status'  => $status,
			'code'    => $code,
			'log'     => $log,
			'raw'     => $raw,
			'meta_id' => $meta_id,
		);
	}
}
