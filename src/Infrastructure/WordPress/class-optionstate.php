<?php
/**
 * Option backed migration state store.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Migration\Checkpoint;
use MagneroSEO\Domain\Migration\Report;
use MagneroSEO\Domain\Migration\StateStore;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Versioning;

/**
 * The migration checkpoint and the verified data version, each in its own non-autoloaded option. Only the
 * migration (which holds the lock) writes them; every write is read back, because update_option() reports false
 * for "unchanged" as well as for a failure.
 *
 * Neither value is ever written over something this build cannot read. blocker() names a data version that is
 * newer (for instance 77) or not a version, and a checkpoint that is newer or not a checkpoint of this version;
 * save() and save_finished() refuse while it does, and the migration also refuses before it starts. Absence is
 * the only "nothing there": Checkpoint::from_stored() reads an unrecognised value as fresh, so load() alone would
 * have let a run replace a newer one.
 *
 * This is not a transaction. The two options are separate rows; save_finished() writes them one after the other,
 * reads each back, and when a write fails puts both back to what they held and reads that back too. That covers
 * a failed write, which is what the tests exercise. It does not cover the process dying between the two writes
 * (a kill, a fatal error, a lost connection): then one option may have moved and the other not, and nothing
 * here can undo that. That case is unsupported and has never been tried: no test stops a process between the
 * two writes, in memory or against a real WordPress. The design's way out is to run the migration again (it
 * decides from the data and skips what is already current, then writes the finished state again), but that is
 * an intent, not a verified guarantee; until then status() can show a version beside an unfinished checkpoint.
 */
final class OptionState implements StateStore {

	/**
	 * The reason code when the persisted state is not this build's to overwrite, else null.
	 */
	public function blocker(): ?string {
		$version = Checkpoint::inspect_data_version( get_option( OwnedData::OPTION_DATA_VERSION, null ), Versioning::DATA_VERSION );

		if ( Checkpoint::STATE_NEWER === $version ) {
			return Report::CODE_DATA_VERSION_NEWER;
		}

		if ( Checkpoint::STATE_INVALID === $version ) {
			return Report::CODE_DATA_VERSION_INVALID;
		}

		$checkpoint = Checkpoint::inspect( get_option( OwnedData::OPTION_MIGRATION_CHECKPOINT, null ) );

		if ( Checkpoint::STATE_NEWER === $checkpoint ) {
			return Report::CODE_CHECKPOINT_NEWER;
		}

		if ( Checkpoint::STATE_INVALID === $checkpoint ) {
			return Report::CODE_CHECKPOINT_INVALID;
		}

		return null;
	}

	/**
	 * The saved checkpoint, or a fresh one when none is saved.
	 */
	public function load(): Checkpoint {
		return Checkpoint::from_stored( get_option( OwnedData::OPTION_MIGRATION_CHECKPOINT, null ) );
	}

	/**
	 * Persists the checkpoint unless a blocker exists.
	 *
	 * @param Checkpoint $checkpoint Checkpoint to persist.
	 */
	public function save( Checkpoint $checkpoint ): bool {
		// Something newer (or unreadable) may have stored its state since the run began: it is not ours to replace.
		if ( $this->blocker() !== null ) {
			return false;
		}

		return $this->write( OwnedData::OPTION_MIGRATION_CHECKPOINT, $checkpoint->to_array() );
	}

	/**
	 * The verified data version, or null when there is none or it is unreadable.
	 */
	public function version(): ?int {
		$stored = get_option( OwnedData::OPTION_DATA_VERSION, null );

		// Only a readable version that is not newer counts; WordPress hands integers back as text.
		if ( ! in_array( Checkpoint::inspect_data_version( $stored, Versioning::DATA_VERSION ), array( Checkpoint::STATE_CURRENT, Checkpoint::STATE_OLDER ), true ) ) {
			return null;
		}

		$number = (int) $stored;

		return $number > 0 ? $number : null;
	}

	/**
	 * Version first, then the checkpoint, each read back. Refused while blocker() reports anything. If either
	 * write fails, both options are put back and the restore is read back; see the class comment for what that
	 * does and does not promise.
	 *
	 * @param Checkpoint $checkpoint Checkpoint of the finished pass.
	 * @param int        $version    Data version the pass verified.
	 */
	public function save_finished( Checkpoint $checkpoint, int $version ): string {
		if ( $this->blocker() !== null ) {
			return self::NOT_SAVED;
		}

		$previous_version    = get_option( OwnedData::OPTION_DATA_VERSION, null );
		$previous_checkpoint = get_option( OwnedData::OPTION_MIGRATION_CHECKPOINT, null );

		if ( $this->write( OwnedData::OPTION_DATA_VERSION, $version ) && $this->save( $checkpoint ) ) {
			return self::SAVED;
		}

		$this->restore( OwnedData::OPTION_DATA_VERSION, $previous_version );
		$this->restore( OwnedData::OPTION_MIGRATION_CHECKPOINT, $previous_checkpoint );

		// Believe the stored values, not the calls that just tried to put them back.
		$restored = get_option( OwnedData::OPTION_DATA_VERSION, null ) === $previous_version
			&& get_option( OwnedData::OPTION_MIGRATION_CHECKPOINT, null ) === $previous_checkpoint;

		return $restored ? self::NOT_SAVED : self::UNRESTORED;
	}

	/**
	 * Stores a value and reads it back. The version is an int in PHP and a string once WordPress returns it.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value to store.
	 */
	private function write( string $name, mixed $value ): bool {
		update_option( $name, $value, false );

		$stored = get_option( $name, null );

		return is_int( $value ) ? (string) $stored === (string) $value : $stored === $value;
	}

	/**
	 * Puts an option back to its earlier value, or removes it when it did not exist. The caller reads the result.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $previous Earlier value, null when the option did not exist.
	 */
	private function restore( string $name, mixed $previous ): void {
		if ( null === $previous ) {
			delete_option( $name );

			return;
		}

		update_option( $name, $previous, false );
	}
}
