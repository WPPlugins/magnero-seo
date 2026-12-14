<?php
/**
 * Approves a reviewed selection of AI drafts through one guarded journalled operation.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI;

use MagneroSEO\Domain\AI\{ApplyResult, Approval, BatchApproval, Content, ContentSource, Drafts, Kind, Limits, Prompts, Result, Settings};
use MagneroSEO\Domain\Portability\{Code, Item, Operation};
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Portability\{AiBatchPlanner, AiPlanner, Engine, EngineResult, RevisionRecorder, Rights};
use Throwable;

/**
 * One call is one decision about the WHOLE reviewed selection. A new selection (every row pending) is planned completely, becomes ONE real engine operation, is claimed for that exact operation by ONE draft-store
 * compare-and-swap and only then confirmed. A selection that already holds claims never creates an operation: the operation is found from the claims, the incoming selection must equal the stored one exactly, and the
 * generic engine resumes or reads it back. A draft is recorded as applied only from a fresh journal that proves it (applied, completed, no undo, current rights, read-back holds), and all results of a completed
 * operation are folded into the draft document by ONE compare-and-swap. Only definite no-write items give their claim back; everything uncertain keeps its claim. Nothing here calls a provider, writes content
 * itself or trusts a client value for an operation, a state or a count; the actor is always the context user.
 *
 * The data of every answer is a bounded receipt: a valid operation identifier, whether content was written (yes, no, uncertain), whether the proven results are recorded, the applied, unchanged, pending and uncertain counts, the "processed" count (the result rows THIS call recorded for certain: a repeat that only reads the journal back is 0 although "applied" stays the total) and
 * the fixed audit warning words. Never a journal, a value or a text.
 *
 * @phpstan-import-type Draft from Drafts
 */
final class BatchApprovals {

	private const MAX = 2147483647;

	/**
	 * Shares the engine, planners, stores and live checks of the write guard.
	 *
	 * @param Engine         $engine   The operation engine.
	 * @param AiBatchPlanner $planner  The whole-selection planner and binder.
	 * @param AiPlanner      $single   The one-draft planner (read-back).
	 * @param Store          $settings The AI settings.
	 * @param Store          $drafts   The draft document.
	 * @param Rights         $rights   Live actor and object rights.
	 * @param Context        $context  The time and the person.
	 * @param ContentSource  $content  Current object eligibility.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Store<Drafts> $drafts
	 */
	public function __construct(
		private readonly Engine $engine,
		private readonly AiBatchPlanner $planner,
		private readonly AiPlanner $single,
		private readonly Store $settings,
		private readonly Store $drafts,
		private readonly Rights $rights,
		private readonly Context $context,
		private readonly ContentSource $content,
	) {
	}

	/**
	 * Approves exactly the reviewed selection, or says why not. The actor is never an input.
	 *
	 * @param mixed $items   One to twenty {draft, digest} pairs.
	 * @param bool  $confirm Whether the person explicitly confirmed the whole selection.
	 */
	public function approve( mixed $items, bool $confirm ): Result {
		$op = '';

		try {
			return $this->run( $items, $confirm, $op );
		} catch ( Throwable ) {
			// Content may have been written: say so, never "nothing changed".
			$data = array();

			if ( null !== Operation::slot_of( $op ) ) {
				$data['operation'] = $op;
			}

			$data['written'] = '' === $op ? 'no' : 'uncertain';

			return new Result( Result::FAILED, 'needs_reconciliation', 0, $data );
		}
	}

	/**
	 * The exact original selection of an interrupted or finished batch approval, for a person who must see the WHOLE group before they check it. A pure read: it never creates, confirms, resumes, claims, releases or
	 * writes anything, and it never calls a provider. Only an answer OK carries data: the operation and the original {draft, digest} rows of the journal (no text, no value, no secret). Every doubt (missing, expired,
	 * changed, rejected, foreign or released-by-others drafts, a journal that is not bound, a right that is gone, any failure) is a closed refusal without items. A live lease is NOT a refusal here: the approval itself answers busy.
	 * A real single-draft operation answers UNAVAILABLE "not_batch" so that the caller may keep its single-draft controls; a batch journal that cannot be read is never confused with it.
	 *
	 * @param mixed $operation The operation identifier the draft claims name.
	 */
	public function recovery_selection( mixed $operation ): Result {
		try {
			return $this->recovery( $operation );
		} catch ( Throwable ) {
			return new Result( Result::FAILED, 'unavailable' );
		}
	}

	/**
	 * The decision of recovery_selection().
	 *
	 * @param mixed $operation The candidate operation identifier.
	 */
	private function recovery( mixed $operation ): Result {
		$user = $this->context->user();

		if ( $user < 1 || ! $this->rights->may_run( Operation::KIND_AI, $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! is_string( $operation ) || null === Operation::slot_of( $operation ) ) {
			return new Result( Result::INVALID, 'operation' );
		}

		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings ) {
			return new Result( Result::BLOCKED, 'settings' );
		}

		if ( ! $settings->enabled() ) {
			return new Result( Result::DISABLED, 'disabled' );
		}

		$read = $this->drafts->read( true );
		$doc  = $read['doc'];

		if ( null === $doc ) {
			return new Result( Result::BLOCKED, $read['state'] );
		}

		$found = $this->engine->find( $operation, $user );
		$held  = $found->operation;

		if ( EngineResult::OK !== $found->status || null === $held ) {
			return match ( $found->code ) {
				Code::NOT_FOUND => new Result( Result::NOT_FOUND, 'operation' ),
				Code::NOT_PERMITTED => new Result( Result::FORBIDDEN ),
				default => new Result( Result::BLOCKED, 'operation' ),
			};
		}

		if ( Operation::KIND_AI !== $held->kind || $held->id !== $operation ) {
			return new Result( Result::BLOCKED, 'operation' );
		}

		$request = $held->request;

		if ( 'ai-batch' !== ( $request['op'] ?? null ) ) {
			// Only a real single-draft journal is "not a batch"; anything else is unreadable.
			$single = is_int( $request['draft'] ?? null ) ? $doc->draft( $request['draft'] ) : null;

			return 'ai' === ( $request['op'] ?? null ) && null !== $single && is_string( $request['digest'] ?? null ) && hash_equals( Approval::digest( $single ), $request['digest'] ) && '' === $this->single->binds( $held, $single, $request['digest'] )
				? new Result( Result::UNAVAILABLE, 'not_batch' )
				: new Result( Result::BLOCKED, 'operation' );
		}

		$selection = $this->planner->selection( $held );

		if ( null === $selection ) {
			return new Result( Result::BLOCKED, 'selection' );
		}

		if ( ! $this->rights->may_manage( $held->owner, $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( in_array( $held->status, array( Operation::ROLLING_BACK, Operation::ROLLED_BACK, Operation::RELEASED, Operation::CANCELLED ), true ) ) {
			return new Result( Result::STALE, 'operation_changed' );
		}

		foreach ( $held->items as $item ) {
			if ( Item::UNDO_NONE !== $item->undo ) {
				return new Result( Result::STALE, 'operation_changed' );
			}
		}

		if ( '' !== $this->planner->binds( $held, $doc ) ) {
			return new Result( Result::STALE, 'selection' );
		}

		$live   = $doc->live( $this->context->now(), $settings->days() );
		$active = 0;

		foreach ( $selection->items() as $position => $row ) {
			$draft = $live->draft( $row['draft'] );
			$item  = $held->items[ $position ] ?? null;

			if ( null === $draft || null === $item ) {
				return new Result( Result::NOT_FOUND, 'expired' );
			}

			if ( ! $this->rights->may_manage( $draft['user'], $user ) ) {
				return new Result( Result::FORBIDDEN );
			}

			$state = self::doc_state( $draft, $operation );

			if ( '' === $state ) {
				return new Result( Result::STALE, 'state' );
			}

			$readable = $this->content->read( $draft['kind'], $draft['oid'], $settings, $user );
			$word     = $this->eligibility( $draft, $readable instanceof Content, $settings );

			if ( '' !== $word ) {
				return new Result( Result::STALE, $word );
			}

			if ( 'pending' === $state ) {
				// Only a draft that was definitely given back by this journal (nothing written for it) belongs to the group as a pending member.
				if ( ! in_array( $item->state, array( Item::CONFLICT, Item::SKIPPED, Item::BLOCKED ), true ) || $item->may_have_written() ) {
					return new Result( Result::STALE, 'state' );
				}

				continue;
			}

			++$active;
		}

		if ( 0 === $active ) {
			return new Result( Result::NOTHING, 'state' );
		}

		if ( ! $this->rights_hold( $selection, $held, $doc, $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		// The last word: the rights as they are asked for the LAST time, after every read above. A revoked right gives no data.
		$last = $this->settings->read( true )['doc'];

		if ( null === $last || ! $last->enabled() || ! $this->rights->may_run( Operation::KIND_AI, $user ) || ! $this->rights->may_manage( $held->owner, $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		foreach ( $selection->items() as $row ) {
			$draft = $live->draft( $row['draft'] );

			if ( null === $draft || ! $this->rights->may_manage( $draft['user'], $user ) ) {
				return new Result( Result::FORBIDDEN );
			}
		}

		return new Result(
			Result::OK,
			'',
			0,
			array(
				'operation' => $operation,
				'items'     => $selection->items(),
				'count'     => count( $selection->items() ),
			)
		);
	}

	/**
	 * The whole decision. The operation identifier is handed back as soon as one exists.
	 *
	 * @param mixed  $items   Transport selection.
	 * @param bool   $confirm Explicit confirmation.
	 * @param string $op      The operation, once known.
	 */
	private function run( mixed $items, bool $confirm, string &$op ): Result {
		$user = $this->context->user();

		if ( $user < 1 || ! $this->rights->may_run( Operation::KIND_AI, $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$selection = BatchApproval::from_input( $items );

		if ( null === $selection ) {
			return new Result( Result::INVALID, 'items' );
		}

		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings ) {
			return new Result( Result::BLOCKED, 'settings' );
		}

		if ( ! $settings->enabled() ) {
			return new Result( Result::DISABLED, 'disabled' );
		}

		$read = $this->drafts->read( true );
		$doc  = $read['doc'];

		if ( null === $doc ) {
			return new Result( Result::BLOCKED, $read['state'] );
		}

		$now  = $this->context->now();
		$live = $doc->live( $now, $settings->days() );

		foreach ( $selection->items() as $row ) {
			$stored = $doc->draft( $row['draft'] );

			if ( null === $stored ) {
				return new Result( Result::NOT_FOUND, 'draft' );
			}

			if ( ! $this->rights->may_manage( $stored['user'], $user ) ) {
				return new Result( Result::FORBIDDEN );
			}
		}

		$seen   = array();
		$claims = 0;

		foreach ( $selection->items() as $row ) {
			$draft = $live->draft( $row['draft'] );

			if ( null === $draft ) {
				return new Result( Result::NOT_FOUND, 'expired' );
			}

			if ( ! hash_equals( $row['digest'], Approval::digest( $draft ) ) ) {
				return new Result( Result::STALE, 'digest' );
			}

			if ( ! in_array( $draft['state'], array( Drafts::PENDING, Drafts::APPLYING, Drafts::APPLIED, Drafts::UNCHANGED ), true ) ) {
				return new Result( Result::NOTHING, 'state' );
			}

			$seen[] = $draft;

			if ( Drafts::PENDING !== $draft['state'] ) {
				++$claims;
			}
		}

		return 0 === $claims
			? $this->create( $selection, $doc, $user, $settings, $now, $op )
			: $this->resume( $selection, $seen, $user, $settings, $now, $op );
	}

	/**
	 * A new selection: plan all, ONE operation, ONE claim update, then the shared confirmation and settlement.
	 *
	 * @param BatchApproval $selection The reviewed selection.
	 * @param Drafts        $doc       Fresh stored drafts.
	 * @param int           $user      The actor.
	 * @param Settings      $settings  Fresh settings.
	 * @param int           $now       The time.
	 * @param string        $op        The operation, once known.
	 */
	private function create( BatchApproval $selection, Drafts $doc, int $user, Settings $settings, int $now, string &$op ): Result {
		$count = count( $selection->items() );

		// Room for the claims AND for the results that follow them: nothing is written when the later results could not be recorded.
		if ( $doc->revision() > self::MAX - 2 * $count ) {
			return new Result( Result::BLOCKED, 'revision' );
		}

		$plan = $this->planner->plan( $selection, $doc, $user );

		if ( '' !== $plan['code'] ) {
			return self::refusal( $plan['code'] );
		}

		$made = $this->engine->create( Operation::KIND_AI, '', $user, $plan['items'], AiBatchPlanner::request( $selection, $user ), null );

		if ( EngineResult::OK !== $made->status || null === $made->operation ) {
			return new Result( Result::BLOCKED, Code::is_known( $made->code ) ? $made->code : 'preparation_failed' );
		}

		$op   = $made->operation->id;
		$days = $settings->days();
		$won  = $this->drafts->update(
			static function ( Drafts $found ) use ( $selection, $user, $op, $now, $days, $count ): ?Drafts {
				if ( $found->revision() > self::MAX - 2 * $count ) {
					return null;
				}

				foreach ( $selection->items() as $row ) {
					$draft = $found->draft( $row['draft'] );

					if ( null === $draft || Drafts::expired( $draft, $now, $days ) ) {
						return null;
					}
				}

				return $selection->claim( $found, $user, $op, $now );
			}
		);

		if ( Store::APPLIED !== $won['status'] || null === $won['doc'] ) {
			return $this->claim_lost( $won['status'], $selection, $user, $op, $count );
		}

		$fresh = $this->drafts->read( true )['doc'];

		if ( null === $fresh || ! $this->claims_exact( $selection, $fresh, $op, $user ) ) {
			return self::unsure( $op, $count );
		}

		return $this->drive( $selection, $op, $user, false, true );
	}

	/**
	 * A claim update that did not report success. Only a store that proved it did not write AND a fresh read that shows no claim of ours allow the cleanup of our own unconfirmed preview.
	 *
	 * @param string        $status    The store outcome.
	 * @param BatchApproval $selection The selection.
	 * @param int           $user      The actor.
	 * @param string        $op        Our preview.
	 * @param int           $count     Selection size.
	 */
	private function claim_lost( string $status, BatchApproval $selection, int $user, string $op, int $count ): Result {
		if ( ! in_array( $status, array( Store::UNCHANGED, Store::CONFLICT, Store::BLOCKED ), true ) ) {
			return self::unsure( $op, $count );
		}

		$fresh = $this->drafts->read( true )['doc'];

		if ( null === $fresh ) {
			return self::unsure( $op, $count );
		}

		$racing = false;

		foreach ( $selection->items() as $row ) {
			$draft = $fresh->draft( $row['draft'] );

			if ( null !== $draft && Drafts::PENDING !== $draft['state'] ) {
				$racing = true;
			}

			if ( null !== $draft && ( $draft['apply']['op'] ?? '' ) === $op ) {
				return self::unsure( $op, $count );
			}
		}

		// "Nothing was written" needs the positive proof of a conditional cleanup: an unproven one keeps the operation and says so.
		if ( ! $this->engine->discard_preview( $op, $user ) ) {
			return self::unsure( $op, $count );
		}

		$data = self::data( '', 'no', true, 0, $count, 0 );

		return $racing
			? new Result( Result::NOTHING, 'applying', 0, $data )
			: new Result( Result::STALE, 'selection', 0, $data );
	}

	/**
	 * A selection that already holds claims: same operation only.
	 *
	 * @param BatchApproval $selection The incoming FULL selection.
	 * @param array         $drafts    Its live drafts.
	 * @param int           $user      The actor.
	 * @param Settings      $settings  Fresh settings.
	 * @param int           $now       The time.
	 * @param string        $op        The operation, once known.
	 *
	 * @phpstan-param list<Draft> $drafts
	 */
	private function resume( BatchApproval $selection, array $drafts, int $user, Settings $settings, int $now, string &$op ): Result {
		$count = count( $drafts );
		$ids   = array();
		$mixed = false;

		foreach ( $drafts as $draft ) {
			if ( Drafts::PENDING === $draft['state'] ) {
				$mixed = true;
				continue;
			}

			$ids[ $draft['apply']['op'] ?? '' ] = true;
		}

		$id = (string) array_key_first( $ids );

		if ( 1 !== count( $ids ) || null === Operation::slot_of( $id ) ) {
			return self::unsure( '', $count );
		}

		$op     = $id;
		$stored = $this->engine->stored( $id );
		$held   = $stored['operation'];

		if ( Engine::STORED_FOUND !== $stored['state'] || null === $held ) {
			return self::unsure( $id, $count );
		}

		$bound = $this->planner->selection( $held );

		if ( null === $bound ) {
			return self::unsure( $id, $count );
		}

		if ( ! hash_equals( $bound->digest(), $selection->digest() ) ) {
			return new Result( Result::INVALID, 'selection' );
		}

		if ( ! $this->rights->may_manage( $held->owner, $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		foreach ( $drafts as $draft ) {
			$readable = $this->content->read( $draft['kind'], $draft['oid'], $settings, $user );
			$word     = $this->eligibility( $draft, $readable instanceof Content, $settings );

			if ( '' !== $word && Drafts::PENDING !== $draft['state'] ) {
				return new Result( Result::STALE, $word );
			}
		}

		$writing = ! $mixed && in_array( $held->status, array( Operation::PREVIEW, Operation::APPLYING ), true );

		if ( $writing ) {
			if ( $held->is_leased( $now ) ) {
				return new Result( Result::NOTHING, 'applying', 0, self::data( $id, 'uncertain', false, 0, 0, $count ) );
			}

			foreach ( $drafts as $draft ) {
				if ( Drafts::APPLYING === $draft['state'] && null !== $draft['apply'] && $draft['apply']['at'] + Limits::APPLY_LEASE > $now ) {
					return new Result( Result::NOTHING, 'applying', 0, self::data( $id, 'uncertain', false, 0, 0, $count ) );
				}
			}

			$taken = $this->drafts->update(
				static function ( Drafts $found ) use ( $selection, $id, $user, $now, $count ): ?Drafts {
					if ( $found->revision() > self::MAX - 2 * $count ) {
						return null;
					}

					foreach ( $selection->items() as $row ) {
						$draft = $found->draft( $row['draft'] );

						if ( null === $draft || ! hash_equals( $row['digest'], Approval::digest( $draft ) ) ) {
							return null;
						}

						$state = self::doc_state( $draft, $id );

						if ( in_array( $state, array( 'applied', 'unchanged' ), true ) ) {
							continue;
						}

						$found = 'claimed' === $state ? $found->with_reclaim( $row['draft'], $id, $user, $now, Limits::APPLY_LEASE ) : null;

						if ( null === $found ) {
							return null;
						}
					}

					return $found;
				}
			);

			if ( Store::APPLIED !== $taken['status'] || null === $taken['doc'] ) {
				return match ( $taken['status'] ) {
					Store::UNCHANGED, Store::CONFLICT => new Result( Result::NOTHING, 'applying', 0, self::data( $id, 'uncertain', false, 0, 0, $count ) ),
					Store::BLOCKED => new Result( Result::BLOCKED, $taken['state'] ),
					default => self::unsure( $id, $count ),
				};
			}

			$fresh = $this->drafts->read( true )['doc'];

			if ( null === $fresh || ! $this->claims_exact( $selection, $fresh, $id, $user, true ) ) {
				return self::unsure( $id, $count );
			}
		}

		return $this->drive( $selection, $id, $user, true, $writing );
	}

	/**
	 * Confirms or resumes the exact operation, when allowed, and settles from a fresh journal.
	 *
	 * @param BatchApproval $selection  The exact selection.
	 * @param string        $id         The real operation.
	 * @param int           $user       The actor.
	 * @param bool          $rechecking Whether an earlier attempt may already have written.
	 * @param bool          $writing    Whether this call may start or continue the run.
	 */
	private function drive( BatchApproval $selection, string $id, int $user, bool $rechecking, bool $writing ): Result {
		$count     = count( $selection->items() );
		$before    = RevisionRecorder::failures();
		$execution = null;
		$stored    = $this->engine->stored( $id );
		$op        = $stored['operation'];
		$doc       = $this->drafts->read( true )['doc'];

		if ( Engine::STORED_FOUND !== $stored['state'] || null === $op || null === $doc || ! $this->bound( $selection, $op, $doc ) ) {
			return self::unsure( $id, $count );
		}

		if ( $writing && Operation::COMPLETED !== $op->status ) {
			if ( ! $this->rights_hold( $selection, $op, $doc, $user ) ) {
				return new Result( Result::FORBIDDEN, '', 0, self::data( $id, Operation::PREVIEW === $op->status ? 'no' : 'uncertain', true, 0, $count, 0 ) );
			}

			$rechecking = $rechecking || Operation::PREVIEW !== $op->status;

			if ( Operation::PREVIEW === $op->status ) {
				$execution = $this->engine->confirm( $id, $op->digest, $op->revision, $user );
			} elseif ( Operation::APPLYING === $op->status ) {
				$execution = $this->engine->resume( $id, $user );
			}
		}

		$after = $this->engine->find( $id, $user );
		$op    = $after->operation;
		$doc   = $this->drafts->read( true )['doc'];

		if ( EngineResult::OK !== $after->status || null === $op || null === $doc || ! $this->bound( $selection, $op, $doc ) ) {
			return self::unsure( $id, $count );
		}

		if ( in_array( $op->status, array( Operation::ROLLING_BACK, Operation::ROLLED_BACK, Operation::RELEASED, Operation::CANCELLED ), true ) ) {
			return self::unsure( $id, $count, 'operation_changed' );
		}

		foreach ( $op->items as $item ) {
			if ( Item::UNDO_NONE !== $item->undo ) {
				return self::unsure( $id, $count, 'operation_changed' );
			}
		}

		$settled   = Operation::COMPLETED === $op->status;
		$current   = $settled && $this->current( $selection, $op, $doc, $user );
		$proven    = array();
		$unchanged = array();
		$release   = array();
		$pending   = 0;
		$uncertain = 0;
		$held      = false;

		foreach ( $selection->items() as $position => $row ) {
			$item  = $op->items[ $position ];
			$draft = $doc->draft( $row['draft'] );
			$state = null === $draft ? '' : self::doc_state( $draft, $id );

			if ( '' === $state ) {
				++$uncertain;
				continue;
			}

			if ( Item::APPLIED === $item->state ) {
				if ( ! AiPlanner::unchanged( $item ) && $current && in_array( $state, array( 'claimed', 'applied' ), true ) && '' === $this->rights->refusal( $item, $user ) && 'holds' === $this->single->readback( $item ) ) {
					$proven[] = $row['draft'];
				} else {
					++$uncertain;
				}
			} elseif ( Item::SKIPPED === $item->state && Code::ALREADY_CURRENT === $item->code && AiPlanner::unchanged( $item ) ) {
				if ( $current && in_array( $state, array( 'claimed', 'unchanged' ), true ) && '' === $this->rights->refusal( $item, $user ) && 'holds' === $this->single->readback( $item ) ) {
					$unchanged[] = $row['draft'];
				} else {
					++$uncertain;
				}
			} elseif ( in_array( $item->state, array( Item::CONFLICT, Item::SKIPPED, Item::BLOCKED ), true ) && ! $item->may_have_written() && in_array( $state, array( 'claimed', 'pending' ), true ) ) {
				++$pending;

				if ( $settled && 'claimed' === $state ) {
					// Without the current right nothing is released: every claim stays for a reconciler who has it.
					if ( $current ) {
						$release[] = $row['draft'];
					} else {
						$held = true;
					}
				}
			} elseif ( Item::PENDING === $item->state && in_array( $state, array( 'claimed', 'pending' ), true ) ) {
				++$pending;
			} else {
				++$uncertain;
			}
		}

		// Nothing is "stored" until record() positively acknowledged it: an uncertain run that has nothing proven or releasable never calls it.
		$stored_ok = false;
		$revision  = $doc->revision();
		$processed = 0;

		if ( $current && ( array() !== $proven || array() !== $release || array() !== $unchanged ) ) {
			$recorded  = $this->record( $selection, $op, $proven, $release, $user, $unchanged );
			$stored_ok = $recorded['recorded'];
			$revision  = $recorded['revision'] ?? $revision;
			$processed = $recorded['processed'];
		}

		$applied   = count( $proven );
		$warnings  = self::audit_warnings( $execution, $before, $rechecking );
		$can_write = false;
		foreach ( $op->items as $item ) {
			if ( ! AiPlanner::unchanged( $item ) ) {
				$can_write = true;
				break;
			}
		}
		// A failed readback is still a failure, but a wholly read-only bound plan cannot have written content.
		$written = $applied > 0 ? 'yes' : ( $can_write && ( $uncertain > 0 || $held || ( ! $settled && Operation::PREVIEW !== $op->status ) ) ? 'uncertain' : 'no' );
		$data    = self::data( $id, $written, $stored_ok, $applied, $pending, $uncertain, $warnings, $processed, count( $unchanged ) );

		if ( ( $applied > 0 || array() !== $unchanged ) && ! $stored_ok ) {
			return new Result( Result::FAILED, $applied > 0 ? 'applied_not_recorded' : 'unchanged_not_recorded', 0, $data );
		}

		if ( $applied + count( $unchanged ) === $count ) {
			return new Result( Result::OK, '', $revision, $data );
		}

		if ( ! $settled ) {
			return new Result( Result::FAILED, Operation::PREVIEW === $op->status ? 'not_confirmed' : 'needs_reconciliation', 0, $data );
		}

		if ( $uncertain > 0 || $held ) {
			return new Result( Result::FAILED, 'needs_reconciliation', 0, $data );
		}

		return $applied + count( $unchanged ) > 0
			? new Result( Result::FAILED, 'partial', 0, $data )
			: new Result( Result::STALE, 'conflict', 0, $data );
	}

	/**
	 * Folds every proven result and every definite release of a completed operation into the draft document with ONE compare-and-swap. A retry after a lost acknowledgement finds the rows already folded.
	 *
	 * @param BatchApproval $selection The exact selection.
	 * @param Operation     $op        The fresh completed operation.
	 * @param array         $proven    Drafts proven applied.
	 * @param array         $release   Drafts with a definite no-write item.
	 * @param int           $user      The actor.
	 * @param array         $unchanged Drafts proven already-current without a content write.
	 * @return array{recorded: bool, revision: int|null, processed: int}
	 *
	 * @phpstan-param list<int> $proven
	 * @phpstan-param list<int> $release
	 * @phpstan-param list<int> $unchanged
	 */
	private function record( BatchApproval $selection, Operation $op, array $proven, array $release, int $user, array $unchanged ): array {
		$id    = $op->id;
		$actor = $op->actor;
		$now   = $this->context->now();
		$mode  = 'bad';
		$rows  = 0;
		$done  = $this->drafts->update(
			static function ( Drafts $found ) use ( $selection, $id, $actor, $proven, $release, $unchanged, $now, $user, &$mode, &$rows ): ?Drafts {
				$mode    = 'bad';
				$rows    = 0;
				$changes = 0;
				$next    = $found;

				foreach ( $selection->items() as $row ) {
					$draft = $found->draft( $row['draft'] );

					if ( null === $draft || ! hash_equals( $row['digest'], Approval::digest( $draft ) ) ) {
						return null;
					}

					$state = self::doc_state( $draft, $id );

					$same = in_array( $row['draft'], $unchanged, true );
					if ( in_array( $row['draft'], $proven, true ) || $same ) {
						if ( ( $same ? 'unchanged' : 'applied' ) === $state ) {
							continue;
						}

						if ( 'claimed' !== $state || ( $draft['apply']['user'] ?? 0 ) !== $actor ) {
							return null;
						}

						$receipt = array(
							'status' => $same ? ApplyResult::UNCHANGED : ApplyResult::APPLIED,
							'op'     => $id,
							'at'     => $now,
							'user'   => $same ? $actor : $user,
						);
						$next    = $same
							? $next->with_unchanged( $row['draft'], $id, $receipt )
							: $next->with_applied( $row['draft'], $id, $receipt );
					} elseif ( in_array( $row['draft'], $release, true ) ) {
						if ( 'pending' === $state ) {
							continue;
						}

						if ( 'claimed' !== $state || ( $draft['apply']['user'] ?? 0 ) !== $actor ) {
							return null;
						}

						$next = $next->with_release( $row['draft'], $id );
					} else {
						continue;
					}

					if ( null === $next ) {
						return null;
					}

					++$changes;
				}

				if ( 0 === $changes ) {
					$mode = 'noop';

					return null;
				}

				if ( $found->revision() > self::MAX - $changes ) {
					return null;
				}

				$mode = 'write';
				$rows = $changes;

				return $next;
			}
		);

		$recorded = Store::APPLIED === $done['status'] || ( Store::UNCHANGED === $done['status'] && 'noop' === $mode );

		return array(
			'recorded'  => $recorded,
			'revision'  => null === $done['doc'] ? null : $done['doc']->revision(),
			'processed' => Store::APPLIED === $done['status'] && 'write' === $mode ? $rows : 0,
		);
	}

	/**
	 * Whether the stored operation is bound exactly to the selection and the fresh draft document.
	 *
	 * @param BatchApproval $selection The selection.
	 * @param Operation     $op        The stored operation.
	 * @param Drafts        $doc       Fresh drafts.
	 */
	private function bound( BatchApproval $selection, Operation $op, Drafts $doc ): bool {
		$stored = $this->planner->selection( $op );

		return null !== $stored && hash_equals( $stored->digest(), $selection->digest() ) && '' === $this->planner->binds( $op, $doc );
	}

	/**
	 * Whether every selected draft holds the exact claim of this operation for this actor.
	 *
	 * @param BatchApproval $selection The selection.
	 * @param Drafts        $doc       Fresh drafts.
	 * @param string        $id        The operation.
	 * @param int           $user      The actor.
	 * @param bool          $allow     Whether already applied rows of the operation are allowed (a resume).
	 */
	private function claims_exact( BatchApproval $selection, Drafts $doc, string $id, int $user, bool $allow = false ): bool {
		foreach ( $selection->items() as $row ) {
			$draft = $doc->draft( $row['draft'] );

			if ( null === $draft || ! hash_equals( $row['digest'], Approval::digest( $draft ) ) ) {
				return false;
			}

			$state = self::doc_state( $draft, $id );

			if ( ! ( 'claimed' === $state && ( $draft['apply']['user'] ?? 0 ) === $user ) && ! ( $allow && in_array( $state, array( 'applied', 'unchanged' ), true ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The proof AFTER the writes: the module is still on, and the actor may still run the AI, own the operation, manage every draft and read every object with the
	 * draft's model and prompt, as asked now. A journal that was written under rights or settings that are gone is never recorded as applied.
	 *
	 * @param BatchApproval $selection The selection.
	 * @param Operation     $op        The fresh operation.
	 * @param Drafts        $doc       Fresh drafts.
	 * @param int           $user      The actor.
	 */
	private function current( BatchApproval $selection, Operation $op, Drafts $doc, int $user ): bool {
		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings || ! $settings->enabled() || ! $this->rights->may_run( Operation::KIND_AI, $user ) || ! $this->rights->may_manage( $op->owner, $user ) ) {
			return false;
		}

		foreach ( $selection->items() as $row ) {
			$draft = $doc->draft( $row['draft'] );

			if ( null === $draft || ! $this->rights->may_manage( $draft['user'], $user ) ) {
				return false;
			}

			$readable = $this->content->read( $draft['kind'], $draft['oid'], $settings, $user );

			if ( '' !== $this->eligibility( $draft, $readable instanceof Content, $settings ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the actor and the objects may still be written now.
	 *
	 * @param BatchApproval $selection The selection.
	 * @param Operation     $op        The operation.
	 * @param Drafts        $doc       Fresh drafts.
	 * @param int           $user      The actor.
	 */
	private function rights_hold( BatchApproval $selection, Operation $op, Drafts $doc, int $user ): bool {
		if ( ! $this->rights->may_run( Operation::KIND_AI, $user ) || ! $this->rights->may_manage( $op->owner, $user ) ) {
			return false;
		}

		foreach ( $selection->items() as $position => $row ) {
			$draft = $doc->draft( $row['draft'] );
			$item  = $op->items[ $position ] ?? null;

			if ( null === $draft || null === $item || ! $this->rights->may_manage( $draft['user'], $user ) || '' !== $this->rights->refusal( $item, $user ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Why a claimed or applied draft may not be reconciled now, as a fixed word: the object cannot be read for the person, or the model or prompt are not the draft's. The content digest may differ, our own write is
	 * the likely reason.
	 *
	 * A draft of the alternative text of an image is also a use of the images: a closed choice of the images in the settings is its own word, before the reader is judged (the reader refuses it too, but a person is told why).
	 * It concerns the approval and the reconciliation of a write; the take-back of an applied text is the rollback of the journal, which this class does not do.
	 *
	 * @param array    $draft    A stored draft.
	 * @param bool     $eligible Whether the content reader gave content.
	 * @param Settings $settings The settings now.
	 *
	 * @phpstan-param Draft $draft
	 */
	private function eligibility( array $draft, bool $eligible, Settings $settings ): string {
		if ( Kind::needs_image( $draft['kind'] ) && ! $settings->images_enabled() ) {
			return 'images';
		}

		if ( ! $eligible ) {
			return 'content';
		}

		if ( $draft['basis']['model'] !== $settings->model() ) {
			return 'model';
		}

		return Prompts::version( $draft['kind'] ) === $draft['basis']['prompt'] ? '' : 'prompt';
	}

	/**
	 * The claim state of a draft for one operation: claimed, applied or unchanged by it, pending again, or none of these.
	 *
	 * @param array  $draft A stored draft.
	 * @param string $id    The operation.
	 *
	 * @phpstan-param Draft $draft
	 */
	private static function doc_state( array $draft, string $id ): string {
		$apply = $draft['apply'];

		if ( Drafts::PENDING === $draft['state'] && null === $apply ) {
			return 'pending';
		}

		if ( null === $apply || $apply['op'] !== $id ) {
			return '';
		}

		if ( Drafts::APPLYING === $draft['state'] && Drafts::CLAIM === $apply['status'] ) {
			return 'claimed';
		}

		if ( Drafts::UNCHANGED === $draft['state'] && ApplyResult::UNCHANGED === $apply['status'] ) {
			return 'unchanged';
		}
		return Drafts::APPLIED === $draft['state'] && ApplyResult::APPLIED === $apply['status'] ? 'applied' : '';
	}

	/**
	 * A planner refusal as a fixed answer; nothing was written and nothing was claimed.
	 *
	 * @param string $code The planner's fixed code.
	 */
	private static function refusal( string $code ): Result {
		return match ( $code ) {
			Code::FORBIDDEN => new Result( Result::FORBIDDEN ),
			Code::UNAVAILABLE => new Result( Result::UNAVAILABLE, 'applier_unavailable' ),
			Code::NO_CHANGE => new Result( Result::NOTHING, 'no_change' ),
			Code::READ_FAILED => new Result( Result::FAILED, 'read_failed' ),
			default => new Result( Result::STALE, Code::is_known( $code ) ? $code : 'selection' ),
		};
	}

	/**
	 * A receipt for work that cannot be judged: the claims and the journal stay as they are.
	 *
	 * @param string $op     The operation, empty when none is known.
	 * @param int    $count  Selection size.
	 * @param string $detail The fixed word.
	 */
	private static function unsure( string $op, int $count, string $detail = 'needs_reconciliation' ): Result {
		return new Result( Result::FAILED, $detail, 0, self::data( $op, 'uncertain', false, 0, 0, $count ) );
	}

	/**
	 * The bounded receipt.
	 *
	 * @param string       $op        The operation, omitted unless valid.
	 * @param string       $written   yes, no or uncertain.
	 * @param bool         $stored    Whether every proven result is recorded.
	 * @param int          $applied   Proven applied drafts.
	 * @param int          $pending   Definitely unwritten drafts.
	 * @param int          $uncertain Everything else.
	 * @param array<mixed> $warnings  Audit notices.
	 * @param int          $processed The result rows this call recorded for certain (0 for a read, a repeat or a record that was not acknowledged).
	 * @param int          $unchanged Proven same-value decisions, never content writes.
	 * @return array<string, mixed>
	 */
	private static function data( string $op, string $written, bool $stored, int $applied, int $pending, int $uncertain, array $warnings = array(), int $processed = 0, int $unchanged = 0 ): array {
		$data = array();

		if ( null !== Operation::slot_of( $op ) ) {
			$data['operation'] = $op;
		}

		$data['written']   = $written;
		$data['stored']    = $stored;
		$data['applied']   = $applied;
		$data['unchanged'] = $unchanged;
		$data['pending']   = $pending;
		$data['uncertain'] = $uncertain;
		$known             = ApplyResult::known_warnings( $warnings );

		if ( array() !== $known ) {
			$data['warnings'] = $known;
		}

		$data['processed'] = max( 0, min( Limits::BATCH_ITEMS, $processed ) );

		return $data;
	}

	/**
	 * Known call failures, and the admission that an earlier attempt's audit results are unknown (the single-draft applier's rule).
	 *
	 * @param EngineResult|null $execution  The confirm or resume result, null for a read of a finished journal.
	 * @param int               $before     Revision failures before this call.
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
