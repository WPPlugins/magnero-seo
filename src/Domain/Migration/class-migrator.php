<?php
/**
 * Batch migration over the stages.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Migration;

use Closure;
use MagneroSEO\Domain\Versioning;
use Throwable;

/**
 * Walks the stages in order, at most one batch of records per call, and converts what a defined older
 * format allows. Nothing else happens:
 *
 *  - The batch size is validated on entry (1 to 100); a bad one is refused before the lock is touched.
 *  - One live owner at a time: a second call while a lock is live reads and writes nothing.
 *  - Decisions are a function of the stored value, so a record that is already current is skipped and a
 *    re-run after an interruption never converts (or damages) anything twice.
 *  - Every write is compare-and-swap. If a user changed the record in between, it is read again and
 *    decided again, a few times; it is never overwritten with a stale conversion.
 *  - Blocked documents (newer/unknown/damaged) are counted and left untouched; the pass then ends as
 *    "blocked" and the data version is not recorded.
 *  - The lock is verified against the store before every record decision (each retry included) and before the
 *    checkpoint is saved: a run that lost its lease stops instead of writing on.
 *  - A stored data version or checkpoint that is newer than this build, or not one this build can read, is
 *    never overwritten: the call is refused before any record is touched (reason code, nothing written, lock
 *    released), and the same check runs again right before anything is saved, so a newer marker written while
 *    the run was going is left alone too. That includes a v1 checkpoint with a key this build does not know and
 *    one that names a stage this migration does not have. Absent state is a fresh start; a finished pass
 *    starts a new one.
 *  - The checkpoint is saved once at the end of a call that did not fail. A failed write, a lost lock, an
 *    unsaved checkpoint or an exception stop the call without saving anything, so neither the checkpoint nor
 *    the version moves past work that is not durable; the next call resumes from the last saved checkpoint.
 *    A finished clean pass writes version and checkpoint one after the other with read-back and compensation
 *    (StateStore::save_finished). That is not a transaction: see StateStore for the one case it cannot cover.
 */
final class Migrator {

	public const MIN_BATCH = 1;

	public const MAX_BATCH = 100;

	/**
	 * Times a record that changed under a write is read and decided again before the call gives up.
	 */
	private const RETRIES = 3;

	private const KIND_CURRENT = 'current';

	private const KIND_MIGRATED = 'migrated';

	private const KIND_BLOCKED = 'blocked';

	private const KIND_FAILED = 'failed';

	/**
	 * Creates the migrator.
	 *
	 * @param Lock       $lock   Single owner lock.
	 * @param StateStore $state  Store of the progress and the verified version.
	 * @param Stage[]    $stages In migration order.
	 * @param Closure    $clock  Returns the Unix time in seconds.
	 */
	public function __construct(
		private readonly Lock $lock,
		private readonly StateStore $state,
		private readonly array $stages,
		private readonly Closure $clock,
	) {
	}

	/**
	 * Runs one batch of the migration under the lock.
	 *
	 * @param int $batch Maximum number of records to process, 1 to 100.
	 */
	public function run( int $batch ): Report {
		if ( $batch < self::MIN_BATCH || $batch > self::MAX_BATCH ) {
			return Report::stopped( Report::REJECTED, Report::CODE_INVALID_BATCH );
		}

		try {
			if ( ! $this->lock->acquire( ( $this->clock )() ) ) {
				return Report::stopped( Report::LOCKED, Report::CODE_LOCKED );
			}

			// Under the lock, before anything is read: state that is not this build's is never touched.
			$unsupported = $this->unsupported_state();

			if ( null !== $unsupported ) {
				return Report::stopped( Report::REJECTED, $unsupported );
			}

			return $this->pass( $batch );
		} catch ( Throwable $error ) {
			return Report::stopped( Report::FAILED, Report::CODE_EXCEPTION, $error::class . '@' . basename( $error->getFile() ) . ':' . $error->getLine() );
		} finally {
			$this->lock->release();
		}
	}

	/**
	 * Walks the stages from the saved checkpoint for one batch.
	 *
	 * @param int $batch Maximum number of records to process.
	 */
	private function pass( int $batch ): Report {
		$names = $this->stage_names();
		$saved = $this->state->load();

		// A pass that finished or never started starts over; an unfinished one resumes where it stopped (its
		// stage is known: a checkpoint naming any other was refused before this point).
		$resume = $saved->is_started() && ! $saved->is_done();
		$base   = $resume ? $saved : Checkpoint::fresh();
		$index  = $resume ? (int) array_search( $saved->stage, $names, true ) : 0;
		$cursor = $resume ? $saved->cursor : 0;

		$budget   = $batch;
		$migrated = 0;
		$current  = 0;
		$blocked  = 0;
		$codes    = array();

		$stage_count = count( $this->stages );

		while ( $index < $stage_count && $budget > 0 ) {
			$stage   = $this->stages[ $index ];
			$records = $stage->next( $cursor, $budget );

			if ( array() === $records ) {
				++$index;
				$cursor = 0;

				continue;
			}

			foreach ( $records as $record ) {
				[$kind, $code] = $this->handle( $stage, $record );

				if ( self::KIND_FAILED === $kind ) {
					return $this->failure( $code, $saved, $migrated, $current, $blocked, $codes );
				}

				if ( self::KIND_MIGRATED === $kind ) {
					++$migrated;
				} elseif ( self::KIND_BLOCKED === $kind ) {
					++$blocked;
					$codes[ $code ] = ( $codes[ $code ] ?? 0 ) + 1;
				} else {
					++$current;
				}

				$cursor = $record->cursor;
				--$budget;
			}
		}

		ksort( $codes );

		$done  = $index >= count( $this->stages );
		$total = Checkpoint::at(
			$done ? Checkpoint::DONE : $this->stages[ $index ]->name(),
			$done ? 0 : $cursor,
			$base->migrated + $migrated,
			$base->current + $current,
			$base->blocked + $blocked,
			self::merge_codes( $base->codes, $codes ),
		);

		// Nothing durable is written on behalf of a lease that is gone.
		if ( ! $this->lock->owns( ( $this->clock )() ) ) {
			return $this->failure( Report::CODE_LOCK_LOST, $saved, $migrated, $current, $blocked, $codes );
		}

		// Something newer may have written its marker since this call began: its row is not ours to overwrite.
		$unsupported = $this->unsupported_state();

		if ( null !== $unsupported ) {
			return $this->failure( $unsupported, $saved, $migrated, $current, $blocked, $codes );
		}

		if ( $done && 0 === $total->blocked ) {
			$outcome = $this->state->save_finished( $total, Versioning::DATA_VERSION );

			if ( StateStore::UNRESTORED === $outcome ) {
				return $this->failure( Report::CODE_STATE_UNRESTORED, $saved, $migrated, $current, $blocked, $codes );
			}

			if ( StateStore::SAVED !== $outcome ) {
				return $this->failure( Report::CODE_STATE_NOT_SAVED, $saved, $migrated, $current, $blocked, $codes );
			}

			return new Report( Report::COMPLETE, '', $total->stage, $total->cursor, $migrated, $current, $blocked, $codes );
		}

		if ( ! $this->state->save( $total ) ) {
			return $this->failure( Report::CODE_STATE_NOT_SAVED, $saved, $migrated, $current, $blocked, $codes );
		}

		$status = $done ? Report::BLOCKED : Report::PARTIAL;

		return new Report( $status, '', $total->stage, $total->cursor, $migrated, $current, $blocked, $codes );
	}

	/**
	 * The reason the stored state is not this build's to run over, or null: whatever the store reports (a newer
	 * or unreadable data version or checkpoint) and a checkpoint that names a stage this migration does not have.
	 */
	private function unsupported_state(): ?string {
		$unsupported = $this->state->blocker();

		if ( null !== $unsupported ) {
			return $unsupported;
		}

		return $this->state->load()->names_unknown_stage( $this->stage_names() ) ? Report::CODE_CHECKPOINT_UNKNOWN_STAGE : null;
	}

	/**
	 * The names of the stages in migration order.
	 *
	 * @return string[]
	 */
	private function stage_names(): array {
		return array_map( static fn ( Stage $stage ): string => $stage->name(), $this->stages );
	}

	/**
	 * Decides and, when a defined conversion applies, writes one record.
	 *
	 * @param Stage  $stage  Stage the record belongs to.
	 * @param Record $record Record to decide on.
	 * @return array{0: string, 1: string} The kind of outcome and, for blocked and failed, the reason code.
	 */
	private function handle( Stage $stage, Record $record ): array {
		for ( $attempt = 0; $attempt <= self::RETRIES; $attempt++ ) {
			// Before every decision and every retry: a lock that is not ours any more ends the call.
			if ( ! $this->lock->owns( ( $this->clock )() ) ) {
				return array( self::KIND_FAILED, Report::CODE_LOCK_LOST );
			}

			$decision = $stage->evaluate( $record->value );

			if ( $decision->is_blocked() ) {
				return array( self::KIND_BLOCKED, $decision->code );
			}

			if ( ! $decision->needs_migration() ) {
				return array( self::KIND_CURRENT, '' );
			}

			$outcome = $stage->replace( $record, $decision->converted ?? array() );

			if ( Stage::APPLIED === $outcome ) {
				return array( self::KIND_MIGRATED, '' );
			}

			if ( Stage::FAILED === $outcome ) {
				return array( self::KIND_FAILED, Report::CODE_WRITE_FAILED );
			}

			// Changed under us: look at what is stored now and decide again.
			$fresh = $stage->find( $record->cursor );

			if ( null === $fresh ) {
				return array( self::KIND_CURRENT, '' );
			}

			$record = $fresh;
		}

		return array( self::KIND_FAILED, Report::CODE_CONFLICT );
	}

	/**
	 * The report of a stopped call: counts of the work done in memory, the position of the unchanged checkpoint.
	 *
	 * @param string             $code     Reason code.
	 * @param Checkpoint         $saved    Checkpoint as it was saved before the call.
	 * @param int                $migrated Documents converted in memory.
	 * @param int                $current  Documents found already current.
	 * @param int                $blocked  Documents found blocked.
	 * @param array<string, int> $codes    Blocked documents per reason code.
	 */
	private function failure( string $code, Checkpoint $saved, int $migrated, int $current, int $blocked, array $codes ): Report {
		ksort( $codes );

		return new Report( Report::FAILED, $code, $saved->stage, $saved->cursor, $migrated, $current, $blocked, $codes );
	}

	/**
	 * Adds up the per code counts of two maps.
	 *
	 * @param array<string, int> $first  Counts to start from.
	 * @param array<string, int> $second Counts to add.
	 * @return array<string, int>
	 */
	private static function merge_codes( array $first, array $second ): array {
		foreach ( $second as $code => $count ) {
			$first[ $code ] = ( $first[ $code ] ?? 0 ) + $count;
		}

		ksort( $first );

		return $first;
	}
}
