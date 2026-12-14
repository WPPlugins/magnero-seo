<?php
/**
 * The queue handler of link editing.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\LinkEditing\Operation;
use MagneroSEO\Infrastructure\Queue\Batch;
use MagneroSEO\Infrastructure\Queue\Budget;
use MagneroSEO\Infrastructure\Queue\Handler;
use MagneroSEO\Infrastructure\Queue\Job;

/**
 * The worker of the job type "link-edit". A job carries exactly three small parameters: the operation (thirty-two hex digits), the run token (sixteen hex digits) and the
 * mode (apply or rollback). It carries no post, no address and no text; everything it does is read from the ledger of the operation, and every batch is one call of
 * EditRunner::step() with the token it was started with, so a job that outlived a cancel or a resume (a newer token) ends at once without writing anything.
 *
 * A job without these parameters can not be started: the generic "start a job" door (a type and no parameters) is refused here, so that the only way to run a link edit is
 * to confirm a stored preview.
 *
 * Counters: applied, conflict, blocked, failed, skipped (posts of an apply), undone, undo_conflict, undo_failed (posts of a rollback), recovered (rows settled after an
 * interruption), events_failed (posts that were written but whose save events raised an error), graph_failed (posts whose link graph could not be refreshed), waiting
 * (rows left alone because their claim is too young), gone and stale (a run that found its operation missing or replaced).
 */
final class LinkEditHandler implements Handler {

	public const TYPE = 'link-edit';

	/**
	 * Creates the handler.
	 *
	 * @param EditRunner  $runner  Runs one batch.
	 * @param LedgerStore $ledgers The ledger (read, for the size of the job).
	 */
	public function __construct(
		private readonly EditRunner $runner,
		private readonly LedgerStore $ledgers,
	) {
	}

	/**
	 * The job type.
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * Exactly the operation, the run token and the mode.
	 *
	 * @param array<string, int|bool|string> $params Requested parameters.
	 * @return array<string, int|bool|string>|null
	 */
	public function params( array $params ): ?array {
		$op   = $params['op'] ?? null;
		$run  = $params['run'] ?? null;
		$mode = $params['mode'] ?? null;

		if ( 3 !== count( $params ) || ! is_string( $op ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $op ) || ! is_string( $run ) || 1 !== preg_match( '/^[0-9a-f]{16}$/D', $run ) ) {
			return null;
		}

		if ( EditRunner::APPLY !== $mode && EditRunner::ROLLBACK !== $mode ) {
			return null;
		}

		return array(
			'op'   => $op,
			'run'  => $run,
			'mode' => $mode,
		);
	}

	/**
	 * The size of the job: the posts of the operation.
	 *
	 * @param array<string, int|bool|string> $params Normalised parameters.
	 * @return array{cursor: int, stage: string, total: int|null}
	 */
	public function begin( array $params ): array {
		$ledger = $this->ledgers->read();
		$op     = null === $ledger ? null : $ledger->find( (string) $params['op'] );

		return array(
			'cursor' => 0,
			'stage'  => (string) $params['mode'],
			'total'  => $op instanceof Operation ? count( $op->rows ) : null,
		);
	}

	/**
	 * One bounded batch of the run.
	 *
	 * @param Job    $job    The job.
	 * @param Budget $budget What this batch may spend.
	 */
	public function process( Job $job, Budget $budget ): Batch {
		$result = $this->runner->step( (string) ( $job->params['op'] ?? '' ), (string) ( $job->params['run'] ?? '' ), (string) ( $job->params['mode'] ?? '' ), $budget );

		if ( '' !== $result['error'] ) {
			return Batch::failed( $result['error'] );
		}

		return Batch::ok( $result['done'], $job->cursor + $result['handled'], $job->stage, $result['handled'], $result['counters'] );
	}
}
