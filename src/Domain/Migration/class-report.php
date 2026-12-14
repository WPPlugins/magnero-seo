<?php
/**
 * Result of one migration call.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Migration;

/**
 * Result of one migration call. Counts are those of this call; stage and cursor are where the saved
 * checkpoint stands afterwards. It carries codes and numbers only, never stored content.
 */
final class Report {

	/**
	 * The pass walked every stage and nothing is blocked: the data version was recorded.
	 */
	public const COMPLETE = 'complete';

	/**
	 * Progress was saved; call again to continue.
	 */
	public const PARTIAL = 'partial';

	/**
	 * The pass walked every stage but at least one document is blocked, so the version was not recorded.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * A write, a save or the lock failed; the checkpoint and the version were not advanced.
	 */
	public const FAILED = 'failed';

	/**
	 * Another live run holds the lock; nothing was read or written.
	 */
	public const LOCKED = 'locked';

	/**
	 * The request was refused before any work (bad batch size, unsupported site layout).
	 */
	public const REJECTED = 'rejected';

	public const CODE_INVALID_BATCH = 'invalid_batch';

	public const CODE_LOCKED = 'locked';

	public const CODE_MULTISITE = 'multisite_unsupported';

	public const CODE_WRITE_FAILED = 'write_failed';

	public const CODE_CONFLICT = 'conflict';

	public const CODE_LOCK_LOST = 'lock_lost';

	public const CODE_STATE_NOT_SAVED = 'state_not_saved';

	public const CODE_EXCEPTION = 'exception';

	public const CODE_NO_OWNER = 'no_owner';

	/**
	 * The stored data version is newer than this build knows (for instance 77): nothing is read, written or overwritten.
	 */
	public const CODE_DATA_VERSION_NEWER = 'data_version_newer';

	/**
	 * The stored data version is not a version this build can read (not a plain whole number).
	 */
	public const CODE_DATA_VERSION_INVALID = 'data_version_invalid';

	/**
	 * The stored checkpoint was written by a newer version, so it is not this build's to overwrite.
	 */
	public const CODE_CHECKPOINT_NEWER = 'checkpoint_newer';

	/**
	 * The stored checkpoint is not a checkpoint of this version (unknown shape, damaged values, not a document).
	 */
	public const CODE_CHECKPOINT_INVALID = 'checkpoint_invalid';

	/**
	 * The stored checkpoint is a well-formed v1 document, but it names a stage this migration does not have: it is
	 * not this build's to read as "fresh" and overwrite.
	 */
	public const CODE_CHECKPOINT_UNKNOWN_STAGE = 'checkpoint_unknown_stage';

	/**
	 * A write of the finished state failed and what had been written could not be verified as put back: the
	 * persisted version and checkpoint may disagree. Running the migration again is the way out (it decides from the data); the report says nothing more than that the state could not be verified.
	 */
	public const CODE_STATE_UNRESTORED = 'state_unrestored';

	/**
	 * Creates a report.
	 *
	 * @param string             $status   One of the status constants.
	 * @param string             $code     Reason code, empty when there is none.
	 * @param string             $stage    Stage where the saved checkpoint stands.
	 * @param int                $cursor   Cursor where the saved checkpoint stands.
	 * @param int                $migrated Documents converted in this call.
	 * @param int                $current  Documents found already current in this call.
	 * @param int                $blocked  Documents left untouched in this call.
	 * @param array<string, int> $codes    Blocked documents of this call per reason code.
	 * @param string             $detail   Class and location of an unexpected exception (never its message).
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $code,
		public readonly string $stage,
		public readonly int $cursor,
		public readonly int $migrated,
		public readonly int $current,
		public readonly int $blocked,
		public readonly array $codes,
		public readonly string $detail = '',
	) {
	}

	/**
	 * A report for a call that did no work.
	 *
	 * @param string $status One of the status constants.
	 * @param string $code   Reason code.
	 * @param string $detail Class and location of an unexpected exception.
	 */
	public static function stopped( string $status, string $code, string $detail = '' ): self {
		return new self( $status, $code, '', 0, 0, 0, 0, array(), $detail );
	}

	/**
	 * Whether the call failed, was locked out or was refused.
	 */
	public function is_failure(): bool {
		return in_array( $this->status, array( self::FAILED, self::LOCKED, self::REJECTED ), true );
	}

	/**
	 * The report as an array; the detail only when there is one.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$report = array(
			'status'   => $this->status,
			'code'     => $this->code,
			'stage'    => $this->stage,
			'cursor'   => $this->cursor,
			'migrated' => $this->migrated,
			'current'  => $this->current,
			'blocked'  => $this->blocked,
			'codes'    => $this->codes,
		);

		if ( '' !== $this->detail ) {
			$report['detail'] = $this->detail;
		}

		return $report;
	}
}
