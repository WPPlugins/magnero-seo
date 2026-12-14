<?php
/**
 * Storage of the migration progress and the verified data version.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Migration;

/**
 * Where the migration keeps its progress and the data version it has verified.
 *
 * What this interface does not promise: a transaction. The checkpoint and the version are two separate
 * stored values; save_finished() writes them one after the other, verifies by reading back, and puts both back
 * when it cannot finish. That covers a failed write. It does not cover a process that dies between the two
 * writes, which can leave one moved and the other not; that case is unsupported and has not been tried (no
 * test stops a process between the writes). The design's way out is running the migration again, which decides
 * from the data and writes the finished state afresh; that is an intent, not a verified guarantee.
 */
interface StateStore {

	/**
	 * Nothing was moved, or whatever had moved was put back and read back as the earlier value.
	 */
	public const NOT_SAVED = 'not_saved';

	/**
	 * Both the checkpoint and the version are stored and read back as given.
	 */
	public const SAVED = 'saved';

	/**
	 * A write failed and the earlier values could not be verified as restored: the persisted version and
	 * checkpoint may disagree.
	 */
	public const UNRESTORED = 'unrestored';

	/**
	 * A reason code (see Report) when the persisted state is not this build's to read or overwrite: a data
	 * version that is newer or not a version, a checkpoint that is newer or not a checkpoint of this version.
	 * Null when both are absent or ordinary. Read only.
	 */
	public function blocker(): ?string;

	/**
	 * The saved checkpoint, or a fresh one when none is saved. Ask blocker() first: an unrecognised stored
	 * value also reads as fresh here, and must never be written over.
	 */
	public function load(): Checkpoint;

	/**
	 * Persists the checkpoint; true only when the saved value is read back as given, and never over a state
	 * that blocker() reports.
	 *
	 * @param Checkpoint $checkpoint Checkpoint to persist.
	 */
	public function save( Checkpoint $checkpoint ): bool;

	/**
	 * Persists the checkpoint of a finished, clean pass together with the data version it verified: version
	 * first, then the checkpoint, each read back. Refused (NOT_SAVED, nothing written) while blocker() reports
	 * anything, including a newer marker written since the run began. When a write fails, both values are put
	 * back and the restore is read back: NOT_SAVED when they match the earlier values again, UNRESTORED when
	 * they do not.
	 *
	 * @param Checkpoint $checkpoint Checkpoint of the finished pass.
	 * @param int        $version    Data version the pass verified.
	 * @return self::SAVED|self::NOT_SAVED|self::UNRESTORED
	 */
	public function save_finished( Checkpoint $checkpoint, int $version ): string;

	/**
	 * The data version a finished, clean pass recorded (an older one included), or null.
	 */
	public function version(): ?int;
}
