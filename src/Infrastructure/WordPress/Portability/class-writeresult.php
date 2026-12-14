<?php
/**
 * What one target answered to a write, a rollback or a recovery.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;

/**
 * A status word, the reason word of the family (Code) when there is one, the ID of the row that was written (meta ID or rule ID), the hash of the
 * exact stored row after the write, the fields with the result of a rollback, and whether the events of the write (the announcement of the change)
 * ran without an error. Immutable; the named constructors are the way in.
 *
 * The words, by call:
 *  - apply: WRITTEN, UNCHANGED (the target already holds the values: nothing was written), CONFLICT (the stored values are not the planned ones, or the
 *    write found the row changed: nothing was written), BLOCKED (the object or its document cannot be written), FAILED (a technical failure: the write
 *    did not happen and can be tried again), FENCED (the operation was cancelled or taken over: nothing was written), EXPIRED (the lease was over: nothing
 *    was written);
 *  - rollback: RESTORED (every field is back), PARTIAL (some fields are back, the others were changed by somebody and left alone), CONFLICT (no field
 *    could be taken back for that reason), UNCHANGED (nothing to take back: the fields already hold the values before), BLOCKED, FAILED, FENCED, EXPIRED;
 *  - recover: WRITTEN (the stored values are the written ones), NOT_WRITTEN (they are the ones before), AMBIGUOUS (they are neither), BLOCKED, FAILED.
 */
final class WriteResult {

	public const WRITTEN     = 'written';
	public const UNCHANGED   = 'unchanged';
	public const CONFLICT    = 'conflict';
	public const BLOCKED     = 'blocked';
	public const FAILED      = 'failed';
	public const FENCED      = 'fenced';
	public const EXPIRED     = 'expired';
	public const RESTORED    = 'restored';
	public const PARTIAL     = 'partial';
	public const NOT_WRITTEN = 'not_written';
	public const AMBIGUOUS   = 'ambiguous';

	/**
	 * Creates the result; the named constructors are the way in.
	 *
	 * @param string                  $status   One of the status constants.
	 * @param string                  $code     A Code word, empty for none.
	 * @param int                     $ref      The meta ID or rule ID that was written, 0 for none.
	 * @param string                  $row_hash Hash of the exact stored row after the write, empty for none.
	 * @param array<int, FieldChange> $fields   The fields with their undo results (rollback only), empty otherwise.
	 * @param bool                    $events   Whether the events of the write ran without an error (only meaningful for a write).
	 *
	 * @phpstan-param list<FieldChange> $fields
	 */
	private function __construct(
		public readonly string $status,
		public readonly string $code,
		public readonly int $ref,
		public readonly string $row_hash,
		public readonly array $fields,
		public readonly bool $events,
	) {
	}

	/**
	 * A result without row or fields.
	 *
	 * @param string $status One of the status constants.
	 * @param string $code   A Code word, empty for none.
	 */
	public static function of( string $status, string $code = '' ): self {
		return new self( $status, $code, 0, '', array(), false );
	}

	/**
	 * The answer for a document or a row that cannot be read or written now. A read that failed (Code::READ_FAILED) is a technical failure when the caller
	 * is about to write (the write did not happen and can be tried again) and a block when the caller is judging an earlier write (recover: it is never
	 * counted as resolved); every other reason is a block.
	 *
	 * @param string $code  A Code word.
	 * @param bool   $retry Whether a failed read is a technical failure that can be tried again (apply and rollback), not a block (recover).
	 */
	public static function unreadable( string $code, bool $retry ): self {
		return $retry && Code::READ_FAILED === $code ? self::of( self::FAILED, $code ) : self::of( self::BLOCKED, $code );
	}

	/**
	 * A write that happened.
	 *
	 * @param int    $ref      The meta ID or rule ID that was written.
	 * @param string $row_hash Hash of the exact stored row after the write.
	 * @param bool   $events   Whether the events ran without an error.
	 * @param string $code     A Code word that is a note on a write that stands (for example a second row that could not be taken back), empty for none.
	 */
	public static function written( int $ref, string $row_hash, bool $events, string $code = '' ): self {
		return new self( self::WRITTEN, $code, $ref, $row_hash, array(), $events );
	}

	/**
	 * A rollback that settled some or all fields.
	 *
	 * @param string                  $status   RESTORED, PARTIAL, CONFLICT or UNCHANGED.
	 * @param string                  $code     A Code word, empty for none.
	 * @param array<int, FieldChange> $fields   The fields with their undo results.
	 * @param string                  $row_hash Hash of the exact stored row after the rollback, empty for none.
	 * @param bool                    $events   Whether the events ran without an error.
	 *
	 * @phpstan-param list<FieldChange> $fields
	 */
	public static function rolled_back( string $status, string $code, array $fields, string $row_hash, bool $events ): self {
		return new self( $status, $code, 0, $row_hash, $fields, $events );
	}

	/**
	 * Whether the call ended in a state where the stored values are exactly the ones asked for (written, restored or already current).
	 */
	public function is_done(): bool {
		return in_array( $this->status, array( self::WRITTEN, self::RESTORED, self::UNCHANGED ), true );
	}
}
