<?php
/**
 * Link editing as a service: preview, confirm, run, resume, cancel, roll back, release, and the automatic link rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\LinkEditing\Capacity;
use MagneroSEO\Domain\Analysis\LinkEditing\Code;
use MagneroSEO\Domain\Analysis\LinkEditing\EditRequest;
use MagneroSEO\Domain\Analysis\LinkEditing\Journal;
use MagneroSEO\Domain\Analysis\LinkEditing\Ledger;
use MagneroSEO\Domain\Analysis\LinkEditing\ObjectRow;
use MagneroSEO\Domain\Analysis\LinkEditing\Operation;
use MagneroSEO\Domain\Analysis\LinkEditing\Rule;
use MagneroSEO\Domain\Analysis\LinkEditing\RuleSet;
use MagneroSEO\Infrastructure\Queue\Budget;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\Queue\QueueService;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;

/**
 * What the screen, the tools and the queue talk to for changing links in stored post text. It is the INTERNAL service: the permission of the person who asks
 * (the content permission, site-wide work for the rules, owning the operation) is asked by the door of the requests (Actions), the same for every transport; what
 * is asked here, always, is the right of the person the writes are made for on every single post and every single target (the planner and the runner do it).
 *
 * The life of an operation, and what each step can not do:
 *
 *  - preview: reads, plans, and (unless it is a dry run) stores the rows and the digest as an operation with an expiry. It writes no post and no journal and starts no
 *    job. The preview is built by the server from the request; nothing a caller sends can stand in for it;
 *  - apply: only for a stored, unexpired preview, and only with the digest and the revision the preview gave. The operation becomes APPLYING under a new random run
 *    token, and one queue job of the type "link-edit" is started with that token. Only one operation runs at a time (the queue allows one active job of a type);
 *  - the batches (EditRunner) write the posts one by one, each by an exact compare-and-swap of the body, each with its journal entry;
 *  - cancel: stops future writes at once (the run token is cleared, so a queued job of that run can claim nothing), marks the posts that were not written as cancelled and
 *    keeps everything already written, with its journal, so that it can be rolled back;
 *  - resume: for a run that stopped without finishing (the job failed, cron did not run): a new run token, a new job, from the rows that are still pending;
 *  - rollback: a new run over the posts that were written and not taken back; each is taken back only if its body is still exactly what was written;
 *  - release: the explicit, confirmed end of the promise of a rollback (the journal entries are removed; no post, no revision and no other plugin's data is touched).
 *
 * Retention, in words a person can read: a preview lives 24 hours. The ledger keeps at most eight operations. Previews that ran out of time and finished operations
 * that hold no rollback are dropped first, oldest first, when room is needed. An operation that still holds a rollback is never dropped to make room: when the eight
 * places are taken by such operations, a new preview is refused (ledger full) until one is rolled back or released on purpose.
 */
final class LinkEditService {

	public const JOB_TYPE = 'link-edit';

	/**
	 * Creates the service.
	 *
	 * @param LedgerStore   $ledgers    The ledger.
	 * @param RuleStore     $rule_store The saved rules.
	 * @param JournalStore  $journals   The journals of the posts.
	 * @param Planner       $planner    Builds the preview.
	 * @param EditRunner    $runner     Runs the batches.
	 * @param QueueService  $queue      The queue.
	 * @param Gates         $gates      Who may do what.
	 * @param ObjectSupport $support    Supported post types.
	 * @param Clock         $clock      The clock.
	 */
	public function __construct(
		private readonly LedgerStore $ledgers,
		private readonly RuleStore $rule_store,
		private readonly JournalStore $journals,
		private readonly Planner $planner,
		private readonly EditRunner $runner,
		private readonly QueueService $queue,
		private readonly Gates $gates,
		private readonly ObjectSupport $support,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Builds the preview of a request for the current user and, unless it is a dry run, stores it.
	 *
	 * @param EditRequest $request The request.
	 * @param bool        $persist Whether to store the preview as an operation that can be confirmed (false: a dry run, nothing is stored and nothing can be confirmed).
	 */
	public function preview( EditRequest $request, bool $persist ): EditOutcome {
		$now   = $this->clock->now();
		$rules = $this->rule_store->read();

		if ( null === $rules && EditRequest::RULES === $request->kind ) {
			return EditOutcome::refused( Code::RULES_BLOCKED );
		}

		$plan = $this->planner->plan( $request, $rules ?? RuleSet::empty(), get_current_user_id(), $now );

		if ( $plan->is_refused() ) {
			return EditOutcome::refused( $plan->code, $plan->detail, null, $plan );
		}

		if ( ! $persist ) {
			return EditOutcome::ok( null, $plan );
		}

		$operation = Operation::preview( bin2hex( random_bytes( 16 ) ), $request, get_current_user_id(), $plan->rows, $plan->digest, $now, get_current_blog_id() );
		$stored    = $this->ledgers->update(
			static fn ( Ledger $ledger ): Ledger|string => $ledger->admitting( $operation, $now ) ?? Code::LEDGER_FULL
		);

		if ( LedgerStore::APPLIED !== $stored['status'] ) {
			return EditOutcome::refused( LedgerStore::CONFLICT === $stored['status'] ? Code::BUSY : $stored['code'], '', null, $plan );
		}

		return EditOutcome::ok( $operation, $plan );
	}

	/**
	 * Confirms a stored preview and starts it: only the preview that the digest and the revision name, only while it is unexpired, only when nothing else is running.
	 *
	 * @param string $id       The operation.
	 * @param string $digest   The digest the preview gave.
	 * @param int    $revision The revision the preview gave.
	 * @param int    $actor    The user the writes are made for (their rights are asked again for every post).
	 */
	public function apply( string $id, string $digest, int $revision, int $actor ): EditOutcome {
		if ( ! Actor::exists( $actor ) ) {
			return EditOutcome::refused( Code::OWNER_GONE );
		}

		if ( null !== $this->active_job( null ) ) {
			return EditOutcome::refused( Code::QUEUE_BUSY );
		}

		$now      = $this->clock->now();
		$run      = bin2hex( random_bytes( 8 ) );
		$original = null;

		$stored = $this->ledgers->update(
			static function ( Ledger $ledger ) use ( $id, $digest, $revision, $actor, $now, $run, &$original ): Ledger|string {
				$original = null;
				$op       = $ledger->find( $id );

				if ( null === $op ) {
					return Code::UNKNOWN;
				}

				if ( ! self::on_this_site( $op ) ) {
					return Code::WRONG_SITE;
				}

				if ( null !== $ledger->running() ) {
					return Code::QUEUE_BUSY;
				}

				if ( Operation::PREVIEW !== $op->status ) {
					return Code::BAD_STATE;
				}

				if ( $op->expires < $now ) {
					return Code::EXPIRED;
				}

				if ( ! hash_equals( $op->digest, $digest ) ) {
					return Code::BAD_DIGEST;
				}

				if ( $op->revision !== $revision ) {
					return Code::BAD_REVISION;
				}

				if ( ! $op->has_pending() ) {
					return Code::NO_OBJECTS;
				}

				$original = $op;

				return $ledger->with(
					$op->changed(
						array(
							'status'  => Operation::APPLYING,
							'actor'   => $actor,
							'run'     => $run,
							'expires' => 0,
						),
						$now
					)
				);
			}
		);

		if ( LedgerStore::APPLIED !== $stored['status'] || null === $stored['ledger'] ) {
			return EditOutcome::refused( $this->store_code( $stored ), '', $this->find( $id ) );
		}

		$started = $this->start_job( $id, $run, EditRunner::APPLY, $actor );

		if ( '' !== $started ) {
			if ( null !== $original ) {
				$this->revert_to_preview( $id, $run, $original );
			}

			return EditOutcome::refused( $started, '', $this->find( $id ) );
		}

		return EditOutcome::ok( $stored['ledger']->find( $id ) );
	}

	/**
	 * Runs the next bounded batch of an operation now (the same step the queue takes), or settles what an interruption left in flight when no run is going on.
	 * The caller holds the queue lock.
	 *
	 * @param string $id The operation.
	 */
	public function step( string $id ): EditOutcome {
		$op = $this->find( $id );

		if ( null === $op ) {
			return EditOutcome::refused( Code::UNKNOWN );
		}

		if ( ! $op->is_running() ) {
			$settled = $this->runner->recover( $id );

			return '' === $settled['error'] ? EditOutcome::ok( $this->find( $id ), null, array( 'handled' => $settled['handled'] ) + $settled['counters'] ) : EditOutcome::refused( $settled['error'], '', $op );
		}

		$mode   = Operation::APPLYING === $op->status ? EditRunner::APPLY : EditRunner::ROLLBACK;
		$result = $this->runner->step( $id, $op->run, $mode, new Budget( $this->clock ) );

		if ( '' !== $result['error'] ) {
			return EditOutcome::refused( $result['error'], '', $op );
		}

		return EditOutcome::ok( $this->find( $id ), null, array( 'handled' => $result['handled'] ) + $result['counters'] );
	}

	/**
	 * Stops an operation: a preview is discarded; an apply stops writing at once (posts not yet written are marked cancelled, written ones stay written and can be
	 * rolled back); a rollback stops (what it already took back stays taken back).
	 *
	 * @param string $id The operation.
	 */
	public function cancel( string $id ): EditOutcome {
		$now    = $this->clock->now();
		$stored = $this->ledgers->update(
			static function ( Ledger $ledger ) use ( $id, $now ): Ledger|string {
				$op = $ledger->find( $id );

				if ( null === $op ) {
					return Code::UNKNOWN;
				}

				if ( ! self::on_this_site( $op ) ) {
					return Code::WRONG_SITE;
				}

				if ( Operation::PREVIEW === $op->status ) {
					return $ledger->without( $id );
				}

				if ( Operation::APPLYING === $op->status ) {
					$rows = array();

					foreach ( $op->rows as $row ) {
						if ( ObjectRow::PENDING === $row->state ) {
							$rows[] = $row->with(
								array(
									'state' => ObjectRow::SKIPPED,
									'code'  => Code::CANCELLED,
									'time'  => $now,
								)
							);
						}
					}

					return $ledger->with(
						$op->with_rows( $rows, $now )->changed(
							array(
								'status' => Operation::CANCELLED,
								'run'    => '',
							),
							$now
						)
					);
				}

				if ( Operation::ROLLING_BACK === $op->status ) {
					return $ledger->with(
						$op->changed(
							array(
								'status' => Operation::COMPLETED,
								'run'    => '',
							),
							$now
						)
					);
				}

				return Code::BAD_STATE;
			}
		);

		if ( LedgerStore::APPLIED !== $stored['status'] ) {
			return EditOutcome::refused( $this->store_code( $stored ), '', $this->find( $id ) );
		}

		$job = $this->active_job( $id );

		if ( null !== $job ) {
			$this->queue->cancel( $job->id );
		}

		return EditOutcome::ok( $this->find( $id ) );
	}

	/**
	 * Continues a run that stopped without finishing: a new run token, a new job, from the rows that are still pending.
	 *
	 * @param string $id    The operation.
	 * @param int    $actor The user the writes are made for from now on.
	 */
	public function resume( string $id, int $actor ): EditOutcome {
		if ( ! Actor::exists( $actor ) ) {
			return EditOutcome::refused( Code::OWNER_GONE );
		}

		$now  = $this->clock->now();
		$run  = bin2hex( random_bytes( 8 ) );
		$mode = EditRunner::APPLY;

		$stored = $this->ledgers->update(
			static function ( Ledger $ledger ) use ( $id, $actor, $now, $run, &$mode ): Ledger|string {
				$op = $ledger->find( $id );

				if ( null === $op ) {
					return Code::UNKNOWN;
				}

				if ( ! self::on_this_site( $op ) ) {
					return Code::WRONG_SITE;
				}

				if ( ! $op->is_running() ) {
					return Code::BAD_STATE;
				}

				$mode = Operation::APPLYING === $op->status ? EditRunner::APPLY : EditRunner::ROLLBACK;

				return $ledger->with(
					$op->changed(
						array(
							'actor' => $actor,
							'run'   => $run,
						),
						$now
					)
				);
			}
		);

		if ( LedgerStore::APPLIED !== $stored['status'] ) {
			return EditOutcome::refused( $this->store_code( $stored ), '', $this->find( $id ) );
		}

		$old = $this->active_job( $id );

		if ( null !== $old ) {
			$this->queue->cancel( $old->id );
		}

		$started = $this->start_job( $id, $run, $mode, $actor );

		return '' === $started ? EditOutcome::ok( $this->find( $id ) ) : EditOutcome::refused( $started, '', $this->find( $id ) );
	}

	/**
	 * Starts the rollback of everything an operation wrote and nobody took back: a new run over the applied posts. Posts whose earlier rollback hit a conflict or failed are tried again.
	 *
	 * @param string $id    The operation.
	 * @param int    $actor The user the writes are made for.
	 */
	public function rollback( string $id, int $actor ): EditOutcome {
		if ( ! Actor::exists( $actor ) ) {
			return EditOutcome::refused( Code::OWNER_GONE );
		}

		if ( null !== $this->active_job( null ) ) {
			return EditOutcome::refused( Code::QUEUE_BUSY );
		}

		$now = $this->clock->now();
		$run = bin2hex( random_bytes( 8 ) );

		$stored = $this->ledgers->update(
			static function ( Ledger $ledger ) use ( $id, $actor, $now, $run ): Ledger|string {
				$op = $ledger->find( $id );

				if ( null === $op ) {
					return Code::UNKNOWN;
				}

				if ( ! self::on_this_site( $op ) ) {
					return Code::WRONG_SITE;
				}

				if ( null !== $ledger->running() ) {
					return Code::QUEUE_BUSY;
				}

				if ( ! in_array( $op->status, array( Operation::COMPLETED, Operation::CANCELLED, Operation::ROLLED_BACK ), true ) ) {
					return Code::BAD_STATE;
				}

				if ( 0 === $op->promised() ) {
					return Code::NO_OBJECTS;
				}

				$rows = array();

				foreach ( $op->rows as $row ) {
					if ( ObjectRow::APPLIED === $row->state && ObjectRow::UNDO_DONE !== $row->undo ) {
						$retry  = ObjectRow::UNDO_CONFLICT === $row->undo || ObjectRow::UNDO_FAILED === $row->undo;
						$rows[] = $row->with(
							array(
								'undo'      => $retry ? ObjectRow::UNDO_NONE : $row->undo,
								'undo_code' => $retry ? '' : $row->undo_code,
								'tries'     => 0,
								'time'      => $now,
							)
						);
					}
				}

				return $ledger->with(
					$op->with_rows( $rows, $now )->changed(
						array(
							'status' => Operation::ROLLING_BACK,
							'actor'  => $actor,
							'run'    => $run,
						),
						$now
					)
				);
			}
		);

		if ( LedgerStore::APPLIED !== $stored['status'] ) {
			return EditOutcome::refused( $this->store_code( $stored ), '', $this->find( $id ) );
		}

		$started = $this->start_job( $id, $run, EditRunner::ROLLBACK, $actor );

		return '' === $started ? EditOutcome::ok( $this->find( $id ) ) : EditOutcome::refused( $started, '', $this->find( $id ) );
	}

	/**
	 * Ends the promise of a rollback on purpose: the journal entries of the operation are removed and the operation leaves the ledger. No post, no revision and no other
	 * plugin's data is touched; the posts keep the links they have. Refused while a run is going on or a post is in doubt (recover first).
	 *
	 * In three steps, the first of which makes the others safe: (1) a compare-and-swap puts the operation in the status RELEASING, which every other action refuses (a rollback
	 * that is confirmed meanwhile finds it and is refused, and can not lose the journal it needs); (2) the journal entries are removed, post by post; (3) the operation is removed.
	 * A release that stops half way (a failed removal, a request that died) leaves the operation in RELEASING with the entries that are left, and asking for the release
	 * again finishes it: nothing is lost silently, and nothing is half given up while somebody can still ask for a rollback.
	 *
	 * @param string $id The operation.
	 */
	public function release( string $id ): EditOutcome {
		$now   = $this->clock->now();
		$taken = null;

		$reserved = $this->ledgers->update(
			static function ( Ledger $ledger ) use ( $id, $now, &$taken ): Ledger|string|null {
				$taken = null;
				$op    = $ledger->find( $id );

				if ( null === $op ) {
					return Code::UNKNOWN;
				}

				if ( ! self::on_this_site( $op ) ) {
					return Code::WRONG_SITE;
				}

				// A release that was interrupted goes on from where it stopped.
				if ( Operation::RELEASING === $op->status ) {
					$taken = $op;

					return null;
				}

				$finished = in_array( $op->status, array( Operation::COMPLETED, Operation::CANCELLED, Operation::ROLLED_BACK ), true );

				if ( ! $finished || $op->has_in_flight() ) {
					return Code::BAD_STATE;
				}

				$taken = $op->changed(
					array(
						'status' => Operation::RELEASING,
						'run'    => '',
					),
					$now
				);

				return $ledger->with( $taken );
			}
		);

		if ( ( LedgerStore::APPLIED !== $reserved['status'] && LedgerStore::UNCHANGED !== $reserved['status'] ) || ! $taken instanceof Operation ) {
			return EditOutcome::refused( $this->store_code( $reserved ), '', $this->find( $id ) );
		}

		foreach ( $taken->rows as $row ) {
			if ( ObjectRow::APPLIED === $row->state && ObjectRow::UNDO_DONE !== $row->undo ) {
				$gone = $this->journals->update(
					$row->post,
					static fn ( Journal $journal ): ?Journal => null === $journal->entry( $id ) ? null : $journal->without( $id )
				);

				if ( JournalStore::APPLIED !== $gone['status'] && JournalStore::UNCHANGED !== $gone['status'] ) {
					return EditOutcome::refused( Code::JOURNAL_FAILED, '', $taken );
				}
			}
		}

		$stored = $this->ledgers->update(
			static function ( Ledger $ledger ) use ( $id ): Ledger|string|null {
				$current = $ledger->find( $id );

				if ( null === $current ) {
					return null;
				}

				return Operation::RELEASING === $current->status ? $ledger->without( $id ) : Code::BAD_STATE;
			}
		);

		return LedgerStore::APPLIED === $stored['status'] || LedgerStore::UNCHANGED === $stored['status'] ? EditOutcome::ok( null, null, array( 'released' => $now ) ) : EditOutcome::refused( $this->store_code( $stored ), '', $taken );
	}

	/**
	 * What a confirmation of a stored preview would do, asked exactly the way apply() asks and without changing anything: the operation, the queue and the other operations,
	 * the digest, the revision, the expiry, and then for every post that is still waiting the very same plan a run would build (the request resolved again, the rights of the
	 * person on the post and on the target, the text) compared with the previewed fingerprints. Only what a run would really write is counted as writable.
	 *
	 * @param string $id       The operation.
	 * @param string $digest   The digest the preview gave.
	 * @param int    $revision The revision the preview gave.
	 * @param int    $actor    The user the writes would be made for.
	 */
	public function check_apply( string $id, string $digest, int $revision, int $actor ): EditOutcome {
		if ( ! Actor::exists( $actor ) ) {
			return EditOutcome::refused( Code::OWNER_GONE );
		}

		$ledger = $this->ledgers->read();

		if ( null === $ledger ) {
			return EditOutcome::refused( Code::LEDGER_BLOCKED );
		}

		$op = $ledger->find( $id );

		if ( null === $op ) {
			return EditOutcome::refused( Code::UNKNOWN );
		}

		if ( ! self::on_this_site( $op ) ) {
			return EditOutcome::refused( Code::WRONG_SITE, '', $op );
		}

		if ( null !== $ledger->running() || null !== $this->active_job( null ) ) {
			return EditOutcome::refused( Code::QUEUE_BUSY, '', $op );
		}

		$now  = $this->clock->now();
		$code = Operation::PREVIEW !== $op->status ? Code::BAD_STATE : ( $op->expires < $now ? Code::EXPIRED : ( ! hash_equals( $op->digest, $digest ) ? Code::BAD_DIGEST : ( $op->revision !== $revision ? Code::BAD_REVISION : ( $op->has_pending() ? '' : Code::NO_OBJECTS ) ) ) );

		if ( '' !== $code ) {
			return EditOutcome::refused( $code, '', $op );
		}

		$request = $op->request();
		$rules   = $this->rule_store->read();

		if ( null === $request || ( null === $rules && EditRequest::RULES === $request->kind ) ) {
			return EditOutcome::refused( null === $request ? Code::INVALID : Code::RULES_BLOCKED, '', $op );
		}

		$rules   = $rules ?? RuleSet::empty();
		$context = Actor::run_as( $actor, fn (): array => $this->planner->prepare( $request, $rules ) );

		if ( ! is_array( $context ) || '' !== $context['code'] ) {
			$failed = is_array( $context ) ? (string) $context['code'] : Code::INVALID;

			return EditOutcome::refused( Code::TARGET_INVALID === $failed ? Code::TARGET_NOT_ELIGIBLE : $failed, is_array( $context ) ? (string) $context['detail'] : '', $op );
		}

		$write = 0;
		$skips = array();

		Actor::run_as(
			$actor,
			function () use ( $op, $context, $now, &$write, &$skips ): void {
				foreach ( $op->rows as $row ) {
					if ( ObjectRow::PENDING !== $row->state ) {
						continue;
					}

					$one = $this->planner->plan_post( $context, $row->post, $now, false );

					if ( null !== $one['patch'] && $one['row']->before === $row->before && $one['row']->after === $row->after ) {
						++$write;

						continue;
					}

					$why           = null === $one['patch'] && Code::FORBIDDEN === $one['row']->code ? Code::FORBIDDEN_NOW : ( null === $one['patch'] ? $one['row']->code : Code::PLAN_CHANGED );
					$skips[ $why ] = ( $skips[ $why ] ?? 0 ) + 1;
				}
			}
		);

		return EditOutcome::ok(
			$op,
			null,
			array(
				'would_write' => $write,
				'would_skip'  => $skips,
			)
		);
	}

	/**
	 * What a rollback would do, asked the way rollback() and the batches ask and without changing anything: the operation, its site, the queue, the posts that hold a rollback, and
	 * for each of them exactly what a rollback batch asks (UndoCheck: the right of the person on that post, the journal and its entry on this site, whether the stored text is still
	 * exactly the written one, whether the patch reverts it to exactly the text that was before). A post that is already as it was before the change is reported as restored: a
	 * rollback records it as taken back and writes nothing.
	 *
	 * @param string $id    The operation.
	 * @param int    $actor The user the writes would be made for.
	 */
	public function check_rollback( string $id, int $actor ): EditOutcome {
		if ( ! Actor::exists( $actor ) ) {
			return EditOutcome::refused( Code::OWNER_GONE );
		}

		$ledger = $this->ledgers->read();

		if ( null === $ledger ) {
			return EditOutcome::refused( Code::LEDGER_BLOCKED );
		}

		$op = $ledger->find( $id );

		if ( null === $op ) {
			return EditOutcome::refused( Code::UNKNOWN );
		}

		if ( ! self::on_this_site( $op ) ) {
			return EditOutcome::refused( Code::WRONG_SITE, '', $op );
		}

		if ( null !== $ledger->running() || null !== $this->active_job( null ) ) {
			return EditOutcome::refused( Code::QUEUE_BUSY, '', $op );
		}

		if ( ! in_array( $op->status, array( Operation::COMPLETED, Operation::CANCELLED, Operation::ROLLED_BACK ), true ) ) {
			return EditOutcome::refused( Code::BAD_STATE, '', $op );
		}

		if ( 0 === $op->promised() ) {
			return EditOutcome::refused( Code::NO_OBJECTS, '', $op );
		}

		$would    = 0;
		$restored = 0;
		$skips    = array();

		// The very rows a rollback batch would take (the applied posts that were not taken back; a conflict or a failure of an earlier rollback is tried again), each asked the
		// very question the batch asks (EditRunner::assess_undo()), as the person the writes would be made for.
		Actor::run_as(
			$actor,
			function () use ( $op, &$would, &$restored, &$skips ): void {
				foreach ( $op->rows as $row ) {
					if ( ObjectRow::WRITING === $row->state ) {
						// A write that was not settled: a rollback run settles it first, and takes it back when it turns out to have been written.
						$skips[ Code::IN_FLIGHT ] = ( $skips[ Code::IN_FLIGHT ] ?? 0 ) + 1;

						continue;
					}

					if ( ObjectRow::APPLIED !== $row->state || ObjectRow::UNDO_DONE === $row->undo || ObjectRow::UNDO_WORKING === $row->undo ) {
						continue;
					}

					$check = $this->runner->assess_undo( $op, $row );

					if ( UndoCheck::READY === $check['status'] ) {
						++$would;
					} elseif ( UndoCheck::RESTORED === $check['status'] ) {
						++$restored;
					} else {
						$skips[ $check['code'] ] = ( $skips[ $check['code'] ] ?? 0 ) + 1;
					}
				}
			}
		);

		return EditOutcome::ok(
			$op,
			null,
			array(
				'would_roll_back'  => $would,
				'already_restored' => $restored,
				'would_skip'       => $skips,
			)
		);
	}

	/**
	 * The operation with an id, null when there is none (or the ledger is not readable).
	 *
	 * @param string $id The operation.
	 */
	public function find( string $id ): ?Operation {
		$ledger = $this->ledgers->read();
		$op     = null === $ledger ? null : $ledger->find( $id );

		return null !== $op && self::on_this_site( $op ) ? $op : null;
	}

	/**
	 * The operations that belong to this site, newest first; null when the ledger is of a newer version or damaged.
	 *
	 * @return array<int, Operation>|null
	 */
	public function operations(): ?array {
		$ledger = $this->ledgers->read();

		return null === $ledger ? null : array_values( array_filter( $ledger->operations(), static fn ( Operation $op ): bool => self::on_this_site( $op ) ) );
	}

	/**
	 * The ledger, null when it is of a newer version or damaged.
	 */
	public function ledger(): ?Ledger {
		return $this->ledgers->read();
	}

	/**
	 * Whether an operation belongs to the site this request is on: an operation of another site (a database copied elsewhere, a network switch) is neither shown nor acted on.
	 *
	 * @param Operation $op The operation.
	 */
	private static function on_this_site( Operation $op ): bool {
		return 0 === $op->blog || get_current_blog_id() === $op->blog;
	}

	/**
	 * What is shown of an operation: for every post its title and, for a preview that is still good, the exact fragments rebuilt from the text the post has now, with
	 * whether that text is still the previewed one. Nothing is stored or started by looking.
	 *
	 * @param Operation $op The operation.
	 * @return array<int, array{title: string, edit: string, fragments: array<int, array{prefix: string, before: string, after: string, suffix: string}>, current: bool}>
	 */
	public function view( Operation $op ): array {
		$now     = $this->clock->now();
		$show    = array();
		$context = null;

		if ( Operation::PREVIEW === $op->status && $op->expires >= $now && $op->has_pending() ) {
			$request = $op->request();
			$rules   = $this->rule_store->read();
			$context = null === $request || ( null === $rules && EditRequest::RULES === $request->kind ) ? null : $this->planner->prepare( $request, $rules ?? RuleSet::empty() );
		}

		foreach ( $op->rows as $row ) {
			$title = '';
			$edit  = '';

			// Every post is shown only to a person who has the content permission and the right to edit that very post, now: the list of an operation is not a way to read titles.
			if ( $this->gates->can_work_on( $row->post ) ) {
				$title = wp_strip_all_tags( get_the_title( $row->post ) );
				$link  = get_edit_post_link( $row->post, 'raw' );
				$edit  = is_string( $link ) ? $link : '';
			}

			$show[ $row->post ] = array(
				'title'     => $title,
				'edit'      => $edit,
				'fragments' => array(),
				'current'   => false,
			);

			if ( null !== $context && '' === $context['code'] && ObjectRow::PENDING === $row->state ) {
				$one = $this->planner->plan_post( $context, $row->post, $now, false );

				$show[ $row->post ]['current'] = null !== $one['patch'] && $one['row']->before === $row->before && $one['row']->after === $row->after;

				if ( $show[ $row->post ]['current'] ) {
					$show[ $row->post ]['fragments'] = $one['display']['fragments'];
				}
			}
		}

		return $show;
	}

	/**
	 * The rows of an operation that the current user may see: the posts they have the content permission for and may edit right now. The others are only counted, so that the
	 * total is honest and nothing about them (not even that a title exists) is shown.
	 *
	 * @param Operation $op The operation.
	 * @return array{rows: array<int, ObjectRow>, hidden: int}
	 */
	public function visible_rows( Operation $op ): array {
		$rows   = array();
		$hidden = 0;

		foreach ( $op->rows as $row ) {
			if ( $this->gates->can_work_on( $row->post ) ) {
				$rows[] = $row;
			} else {
				++$hidden;
			}
		}

		return array(
			'rows'   => $rows,
			'hidden' => $hidden,
		);
	}

	/**
	 * The saved rules, null when they are of a newer version or damaged.
	 */
	public function rules(): ?RuleSet {
		return $this->rule_store->read();
	}

	/**
	 * Saves one rule (a new one when no id is given).
	 *
	 * @param mixed  $input The fields: phrase, post_id, case, mode, max, enabled.
	 * @param string $id    The id of the rule to replace, empty for a new rule.
	 * @return array{ok: bool, code: string, errors: array<string, string>, rule: Rule|null}
	 */
	public function save_rule( mixed $input, string $id = '' ): array {
		if ( '' !== $id && 1 !== preg_match( '/^[0-9a-f]{8}$/D', $id ) ) {
			return $this->rule_answer( false, Code::RULE_UNKNOWN, array( 'id' => 'invalid' ), null );
		}

		$new    = '' === $id;
		$parsed = Rule::from_input( $input, $new ? bin2hex( random_bytes( 4 ) ) : $id );
		$rule   = $parsed['rule'];

		if ( null === $rule ) {
			return $this->rule_answer( false, Code::INVALID, $parsed['errors'], null );
		}

		$post = get_post( $rule->target );

		if ( ! $post instanceof WP_Post || ! $this->support->supports_post_type( (string) $post->post_type ) ) {
			return $this->rule_answer( false, Code::INVALID, array( 'post_id' => 'not_found' ), null );
		}

		$now    = $this->clock->now();
		$stored = $this->rule_store->update(
			static function ( RuleSet $set ) use ( $rule, $new, $now ): RuleSet|string {
				if ( ! $new && null === $set->find( $rule->id ) ) {
					return Code::RULE_UNKNOWN;
				}

				if ( null !== $set->twin_of( $rule ) ) {
					return Code::RULE_DUPLICATE;
				}

				return $set->with_rule( $rule, $now ) ?? Code::RULES_FULL;
			}
		);

		return RuleStore::APPLIED === $stored['status'] ? $this->rule_answer( true, '', array(), $rule ) : $this->rule_answer( false, $this->rule_code( $stored ), array(), null );
	}

	/**
	 * Replaces all rules with the given list (every entry may carry its id; an entry without one gets a new id).
	 *
	 * @param array<int, mixed> $items The rules: phrase, post_id, case, mode, max, enabled and optionally id.
	 * @return array{ok: bool, code: string, errors: array<string, string>, rule: Rule|null}
	 */
	public function replace_rules( array $items ): array {
		$rules  = array();
		$errors = array();
		$set    = RuleSet::empty();

		foreach ( array_values( $items ) as $index => $item ) {
			$id     = is_array( $item ) && isset( $item['id'] ) && is_string( $item['id'] ) && 1 === preg_match( '/^[0-9a-f]{8}$/D', $item['id'] ) ? $item['id'] : bin2hex( random_bytes( 4 ) );
			$parsed = Rule::from_input( $item, $id );
			$rule   = $parsed['rule'];

			if ( null === $rule ) {
				foreach ( $parsed['errors'] as $field => $word ) {
					$errors[ $index . '.' . $field ] = $word;
				}

				continue;
			}

			$post = get_post( $rule->target );

			if ( ! $post instanceof WP_Post || ! $this->support->supports_post_type( (string) $post->post_type ) ) {
				$errors[ $index . '.post_id' ] = 'not_found';

				continue;
			}

			$set = $set->with_rule( $rule, 0 ) ?? $set;

			if ( null !== $set->twin_of( $rule ) ) {
				$errors[ $index . '.phrase' ] = 'duplicate';
			}

			$rules[] = $rule;
		}

		if ( array() !== $errors || count( $rules ) > Capacity::RULES ) {
			return $this->rule_answer( false, Code::INVALID, array_slice( $errors, 0, 12, true ), null );
		}

		$now    = $this->clock->now();
		$stored = $this->rule_store->update(
			static fn ( RuleSet $current ): RuleSet|string => $current->with_rules( $rules, $now ) ?? Code::RULES_FULL
		);

		return RuleStore::APPLIED === $stored['status'] || RuleStore::UNCHANGED === $stored['status'] ? $this->rule_answer( true, '', array(), null ) : $this->rule_answer( false, $this->rule_code( $stored ), array(), null );
	}

	/**
	 * Removes one rule.
	 *
	 * @param string $id The rule.
	 * @return array{ok: bool, code: string, errors: array<string, string>, rule: Rule|null}
	 */
	public function delete_rule( string $id ): array {
		$now    = $this->clock->now();
		$stored = $this->rule_store->update(
			static fn ( RuleSet $set ): RuleSet|string => null === $set->find( $id ) ? Code::RULE_UNKNOWN : $set->without( $id, $now )
		);

		return RuleStore::APPLIED === $stored['status'] ? $this->rule_answer( true, '', array(), null ) : $this->rule_answer( false, $this->rule_code( $stored ), array(), null );
	}

	/**
	 * Saves the site-wide settings of the rules: whether output-time linking is on (default off), the most links it adds to one page and the most links to one target a post may have.
	 *
	 * @param bool $render     Whether output-time linking is on.
	 * @param int  $render_max Most links added to one page.
	 * @param int  $per_target Most links to one target in one post.
	 * @return array{ok: bool, code: string, errors: array<string, string>, rule: Rule|null}
	 */
	public function save_settings( bool $render, int $render_max, int $per_target ): array {
		$now    = $this->clock->now();
		$stored = $this->rule_store->update(
			static fn ( RuleSet $set ): RuleSet => $set->with_settings( $render, $render_max, $per_target, $now )
		);

		return RuleStore::APPLIED === $stored['status'] || RuleStore::UNCHANGED === $stored['status'] ? $this->rule_answer( true, '', array(), null ) : $this->rule_answer( false, $this->rule_code( $stored ), array(), null );
	}

	/**
	 * The active queue job of an operation (or of any operation when no id is given), null when there is none.
	 *
	 * @param string|null $op_id The operation, or null for any.
	 */
	public function active_job( ?string $op_id ): ?Job {
		foreach ( $this->queue->status()->jobs as $job ) {
			if ( self::JOB_TYPE === $job->type && $job->is_active() && ( null === $op_id || ( $job->params['op'] ?? '' ) === $op_id ) ) {
				return $job;
			}
		}

		return null;
	}

	/**
	 * Starts the queue job of a run.
	 *
	 * @param string $id    The operation.
	 * @param string $run   The run token.
	 * @param string $mode  EditRunner::APPLY or EditRunner::ROLLBACK.
	 * @param int    $actor The user.
	 * @return string A Code word when the job could not be started, empty when it was.
	 */
	private function start_job( string $id, string $run, string $mode, int $actor ): string {
		$started = $this->queue->start(
			self::JOB_TYPE,
			array(
				'op'   => $id,
				'run'  => $run,
				'mode' => $mode,
			),
			$actor
		);

		return match ( $started['status'] ) {
			QueueService::STARTED => '',
			QueueService::ALREADY => Code::QUEUE_BUSY,
			QueueService::BLOCKED => Code::QUEUE_BLOCKED,
			default => Code::QUEUE_FAILED,
		};
	}

	/**
	 * Puts an operation that could not be started back to the preview it was (only while its run token is still ours).
	 *
	 * @param string    $id       The operation.
	 * @param string    $run      The run token that was set.
	 * @param Operation $original The operation as it was before the apply.
	 */
	private function revert_to_preview( string $id, string $run, Operation $original ): void {
		$now = $this->clock->now();

		$this->ledgers->update(
			static function ( Ledger $ledger ) use ( $id, $run, $original, $now ): ?Ledger {
				$op = $ledger->find( $id );

				if ( null === $op || Operation::APPLYING !== $op->status || $op->run !== $run ) {
					return null;
				}

				return $ledger->with(
					$op->changed(
						array(
							'status'  => Operation::PREVIEW,
							'actor'   => $original->actor,
							'run'     => '',
							'expires' => $original->expires,
						),
						$now
					)
				);
			}
		);
	}

	/**
	 * The Code word of a ledger update that did not apply.
	 *
	 * @param array{status: string, ledger: Ledger|null, code: string} $stored The answer of the store.
	 */
	private function store_code( array $stored ): string {
		if ( LedgerStore::CONFLICT === $stored['status'] ) {
			return Code::BUSY;
		}

		return '' === $stored['code'] ? Code::STORE_FAILED : $stored['code'];
	}

	/**
	 * The Code word of a rule store update that did not apply.
	 *
	 * @param array{status: string, rules: RuleSet|null, code: string} $stored The answer of the store.
	 */
	private function rule_code( array $stored ): string {
		if ( RuleStore::CONFLICT === $stored['status'] ) {
			return Code::BUSY;
		}

		return '' === $stored['code'] ? Code::STORE_FAILED : $stored['code'];
	}

	/**
	 * The answer of a rule operation.
	 *
	 * @param bool                  $ok     Whether it worked.
	 * @param string                $code   A Code word.
	 * @param array<string, string> $errors The refused fields.
	 * @param Rule|null             $rule   The rule that was saved.
	 * @return array{ok: bool, code: string, errors: array<string, string>, rule: Rule|null}
	 */
	private function rule_answer( bool $ok, string $code, array $errors, ?Rule $rule ): array {
		return array(
			'ok'     => $ok,
			'code'   => $code,
			'errors' => $errors,
			'rule'   => $rule,
		);
	}
}
