<?php
/**
 * Writes an approved AI draft through its exact prepared operation journal.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI;

use MagneroSEO\Domain\AI\ApplyResult;
use MagneroSEO\Domain\AI\Approval;
use MagneroSEO\Domain\AI\Drafts;
use MagneroSEO\Domain\AI\PreparedApplier;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Infrastructure\WordPress\Portability\AiBasis;
use MagneroSEO\Infrastructure\WordPress\Portability\AiPlanner;
use MagneroSEO\Infrastructure\WordPress\Portability\Engine;
use MagneroSEO\Infrastructure\WordPress\Portability\EngineResult;
use MagneroSEO\Infrastructure\WordPress\Portability\Rights;
use MagneroSEO\Infrastructure\WordPress\Portability\RevisionRecorder;
use Throwable;

/**
 * Preparation stores no content. The draft CAS selects one full preview ID, and every later call uses only that ID.
 * Missing, foreign, damaged or uncertain journals never cause replacement writes. The target's live guard remains mandatory.
 *
 * @phpstan-import-type Draft from Drafts
 */
final class PortabilityApplier implements PreparedApplier {

	/**
	 * Shares the same engine, validator and live stores as the write guard.
	 *
	 * @param Engine    $engine  The operation engine.
	 * @param AiPlanner $planner The exact item and request planner.
	 * @param AiBasis   $basis   Fresh first-write checks.
	 * @param Store     $drafts  Persisted draft claims.
	 * @param Rights    $rights  Live actor and object rights.
	 *
	 * @phpstan-param Store<Drafts> $drafts
	 */
	public function __construct(
		private readonly Engine $engine,
		private readonly AiPlanner $planner,
		private readonly AiBasis $basis,
		private readonly Store $drafts,
		private readonly Rights $rights,
	) {
	}

	/**
	 * Whether a real target and planner exist for the kind.
	 *
	 * @param string $kind Suggestion kind.
	 */
	public function can_apply( string $kind ): bool {
		return $this->planner->wires( $kind );
	}

	/**
	 * Reconciliation never allocates another operation or repeats a terminal item's write.
	 *
	 * @param string $kind Suggestion kind.
	 */
	public function is_idempotent( string $kind ): bool {
		return $this->can_apply( $kind );
	}

	/**
	 * Stores a real preview before the facade's draft CAS, without writing content.
	 *
	 * @param array $draft Reviewed pending draft.
	 * @param int   $user  Approving actor.
	 * @return string|ApplyResult
	 *
	 * @phpstan-param Draft $draft
	 */
	public function prepare( array $draft, int $user ): string|ApplyResult {
		try {
			if ( ! $this->can_apply( $draft['kind'] ) ) {
				return new ApplyResult( ApplyResult::UNAVAILABLE, '', 'kind' );
			}

			$stored = $this->drafts->read( true )['doc']?->draft( $draft['id'] );

			if ( null === $stored || Drafts::PENDING !== $stored['state'] || ! hash_equals( Approval::digest( $stored ), Approval::digest( $draft ) ) || ! $this->rights->may_run( Operation::KIND_AI, $user ) ) {
				return new ApplyResult( ApplyResult::BLOCKED, '', 'draft' );
			}

			$stale = $this->basis->stale( $stored, $user );

			if ( '' !== $stale ) {
				return new ApplyResult( ApplyResult::CONFLICT, '', $stale );
			}

			$plan = $this->planner->plan( $stored, $user );

			if ( null === $plan['item'] ) {
				return new ApplyResult( $plan['unchanged'] ? ApplyResult::CONFLICT : ApplyResult::BLOCKED, '', $plan['unchanged'] ? 'already_current' : $plan['code'] );
			}

			$made = $this->engine->create( Operation::KIND_AI, '', $user, array( $plan['item'] ), AiPlanner::request( $stored, Approval::digest( $stored ), $user ), null );

			return EngineResult::OK === $made->status && null !== $made->operation
				? $made->operation->id
				: new ApplyResult( ApplyResult::BLOCKED, '', $made->code );
		} catch ( Throwable ) {
			// Preparation cannot write content: an unacknowledged preview expires without a draft claim.
			return new ApplyResult( ApplyResult::BLOCKED, '', 'preparation_failed' );
		}
	}

	/**
	 * Cleans up only the actor's own still-unconfirmed AI preview.
	 *
	 * @param string $op   Preview identifier.
	 * @param int    $user Approving actor.
	 */
	public function discard( string $op, int $user ): void {
		try {
			$found = $this->engine->find( $op, $user );
			$held  = $found->operation;

			if ( EngineResult::OK === $found->status && null !== $held && Operation::KIND_AI === $held->kind && $held->owner === $user && Operation::PREVIEW === $held->status ) {
				$this->engine->discard_preview( $op, $user );
			}
		} catch ( Throwable ) {
			// Cleanup failure cannot cancel a run or turn a lost claim into a second write.
			return;
		}
	}

	/**
	 * Confirms or reconciles exactly the journal named by a persisted claim.
	 *
	 * @param array $draft Claimed draft.
	 * @param int   $user  Approving actor.
	 *
	 * @phpstan-param Draft $draft
	 */
	public function apply( array $draft, int $user ): ApplyResult {
		try {
			return $this->apply_stored( $draft, $user );
		} catch ( Throwable ) {
			return new ApplyResult( ApplyResult::FAILED, '', 'needs_reconciliation' );
		}
	}

	/**
	 * Reads the actual claim and never guesses from an in-memory caller value.
	 *
	 * @param array $draft Claimed draft.
	 * @param int   $user  Approving actor.
	 *
	 * @phpstan-param Draft $draft
	 */
	private function apply_stored( array $draft, int $user ): ApplyResult {
		$live  = $this->drafts->read( true )['doc']?->draft( $draft['id'] );
		$claim = $draft['apply']['op'] ?? '';

		if ( null === $live || Drafts::APPLYING !== $live['state'] || null === $live['apply'] || Drafts::CLAIM !== $live['apply']['status'] || $claim !== $live['apply']['op'] || $live['apply']['user'] !== $user || null === Operation::slot_of( $claim ) || ! hash_equals( Approval::digest( $live ), Approval::digest( $draft ) ) ) {
			return new ApplyResult( ApplyResult::FAILED, '', 'claim' );
		}

		$found = $this->engine->find( $claim, $user );
		$op    = $found->operation;

		if ( EngineResult::OK !== $found->status || null === $op || '' !== $this->planner->binds( $op, $live, Approval::digest( $live ) ) ) {
			return new ApplyResult( ApplyResult::FAILED, '', 'needs_reconciliation' );
		}

		$execution  = null;
		$rechecking = Operation::PREVIEW !== $op->status;
		$before     = RevisionRecorder::failures();

		if ( Operation::PREVIEW === $op->status ) {
			$stale = $this->basis->stale( $live, $user );

			if ( '' !== $stale ) {
				return $this->engine->discard_preview( $claim, $user )
					? new ApplyResult( ApplyResult::CONFLICT, '', $stale )
					: new ApplyResult( ApplyResult::FAILED, '', 'needs_reconciliation' );
			}

			$execution = $this->engine->confirm( $claim, $op->digest, $op->revision, $user );
		} elseif ( Operation::APPLYING === $op->status ) {
			$execution = $this->engine->resume( $claim, $user );
		}

		$after = $this->engine->find( $claim, $user );
		$op    = $after->operation;

		if ( EngineResult::OK !== $after->status || null === $op || '' !== $this->planner->binds( $op, $live, Approval::digest( $live ) ) ) {
			return new ApplyResult( ApplyResult::FAILED, '', 'needs_reconciliation' );
		}

		$item = $op->item( 1 );

		if ( null === $item || Item::UNDO_NONE !== $item->undo || Operation::ROLLING_BACK === $op->status || Operation::RELEASED === $op->status ) {
			return new ApplyResult( ApplyResult::FAILED, '', 'operation_changed' );
		}

		if ( Item::APPLIED === $item->state ) {
			if ( Operation::COMPLETED !== $op->status || '' !== $this->rights->refusal( $item, $user ) || 'holds' !== $this->planner->readback( $item ) ) {
				return new ApplyResult( ApplyResult::FAILED, '', 'readback' );
			}

			return new ApplyResult( ApplyResult::APPLIED, $claim, '', self::audit_warnings( $execution, $before, $rechecking ) );
		}

		return match ( $item->state ) {
			Item::CONFLICT, Item::SKIPPED => new ApplyResult( ApplyResult::CONFLICT, '', $item->code ),
			Item::BLOCKED => new ApplyResult( ApplyResult::BLOCKED, '', $item->code ),
			default => new ApplyResult( ApplyResult::FAILED, '', 'needs_reconciliation' ),
		};
	}
	/**
	 * Reports known call failures and admits that a recovered call's earlier audit results are unknown.
	 *
	 * @param EngineResult|null $execution The actual confirm/resume result, null for a completed journal read.
	 * @param int               $before    Revision failures before this call.
	 * @param bool              $rechecking Whether an earlier run may have written before this call.
	 * @return list<string>
	 */
	private static function audit_warnings( ?EngineResult $execution, int $before, bool $rechecking ): array {
		$warnings = array();

		if ( $rechecking || null === $execution || ! in_array( $execution->status, array( EngineResult::OK, EngineResult::PARTIAL ), true ) ) {
			$warnings[] = ApplyResult::AUDIT_UNVERIFIED;
		}

		if ( null !== $execution && EngineResult::HISTORY_FAILED === $execution->history ) {
			$warnings[] = ApplyResult::HISTORY_WARNING;
		}

		if ( null !== $execution && $execution->events > 0 ) {
			$warnings[] = ApplyResult::ANNOUNCEMENT_WARNING;
		}

		if ( RevisionRecorder::failures() > $before ) {
			$warnings[] = ApplyResult::REVISION_WARNING;
		}

		return $warnings;
	}
}
