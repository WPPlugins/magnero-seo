<?php
/**
 * The meta row that keeps the field revisions of one post or term: read exactly, changed only by compare-and-swap on the exact bytes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Domain\Portability\RevisionLog;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * One row per object, under the key Names::META_REVISIONS, in the meta table of the object (post meta or term meta): the canonical JSON text of a RevisionLog. It is
 * written by the product only, and it goes with the object when WordPress deletes the object (the core removes every meta row of a deleted post or term), so there is
 * nothing to clean up on a schedule and no retention job. Bounded by the log itself (count, bytes, age).
 *
 *  - read() asks the database for the exact rows of the key of the object (a verified read: a database that could not be asked is "error", never "no revisions"),
 *    and says "blocked" for two rows or for a document that is of a newer version, damaged or not exactly a document of this build (it is never replaced).
 *  - append() adds one entry with a compare-and-swap on the exact bytes that were read (Rows::replace_meta: the meta ID, the object, the key and the bytes are all
 *    in the condition; an affected row is the proof), or adds the first row with RevisionRows::insert_first(): one statement that also requires that the object
 *    exists and has no row of the key yet, followed by a verified look (the row is there with exactly these bytes and is the only row of the key; a second row of
 *    the same moment is taken back by its own meta ID and bytes, never another writer's row; what is not proven is reported as not recorded and is never tried
 *    again). A lost race reads again (at most three tries). It never throws and it reports failure as a word: the caller decides what a failure means (see
 *    RevisionRecorder). There is no lock and no unique index: two requests that add the first row at the same moment can both take their own row back and record
 *    neither (reported). Only this first-row path changed in the typed-history task; the stored form of the SEO history (version 1) did not.
 */
final class RevisionStore {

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
	 * The revisions of an object as they are stored right now.
	 *
	 * @param string $type Object type: post or term.
	 * @param int    $id   Post or term ID.
	 * @return array{status: string, log: RevisionLog|null, raw: string|null, meta_id: int}
	 */
	public function read( string $type, int $id ): array {
		$rows = VerifiedReads::meta_rows_of_object( $type, $id, Names::META_REVISIONS );

		if ( null === $rows ) {
			return array(
				'status'  => self::ERROR,
				'log'     => null,
				'raw'     => null,
				'meta_id' => 0,
			);
		}

		if ( array() === $rows ) {
			return array(
				'status'  => self::OK,
				'log'     => RevisionLog::empty(),
				'raw'     => null,
				'meta_id' => 0,
			);
		}

		$log = 1 === count( $rows ) ? RevisionLog::from_document( $rows[0]['meta_value'] ) : null;

		if ( null === $log ) {
			return array(
				'status'  => self::BLOCKED,
				'log'     => null,
				'raw'     => null,
				'meta_id' => 0,
			);
		}

		return array(
			'status'  => self::OK,
			'log'     => $log,
			'raw'     => $rows[0]['meta_value'],
			'meta_id' => $rows[0]['meta_id'],
		);
	}

	/**
	 * Adds one entry to the revisions of an object.
	 *
	 * @param string                                                                                                                   $type Object type: post or term.
	 * @param int                                                                                                                      $id   Post or term ID.
	 * @param array{t: int, a: int, s: string, o: string, c: list<array{f: string, b: string|bool|null, a: string|bool|null, m: int}>} $made The entry from RevisionLog::make().
	 * @return string RECORDED or FAILED.
	 */
	public function append( string $type, int $id, array $made ): string {
		for ( $try = 0; $try < 3; ++$try ) {
			$read = $this->read( $type, $id );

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
				if ( Rows::replace_meta( $type, $read['meta_id'], $id, Names::META_REVISIONS, $read['raw'], $text ) ) {
					return self::RECORDED;
				}

				continue;
			}

			// The first row: one statement, then a verified look at what the table holds (RevisionRows). "Inserted" is not "recorded", and what is not proven is never
			// tried again here (a second insert could duplicate the row the first one may have made).
			$first = RevisionRows::insert_first( $type, $id, Names::META_REVISIONS, $text );

			if ( RevisionRows::RECORDED === $first ) {
				return self::RECORDED;
			}

			if ( RevisionRows::CONFLICT !== $first ) {
				return self::FAILED;
			}
		}

		return self::FAILED;
	}
}
