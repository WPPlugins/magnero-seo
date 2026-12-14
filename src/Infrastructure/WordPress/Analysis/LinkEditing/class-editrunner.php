<?php
/**
 * Runs the bounded batches of an operation: the apply, the rollback and the recovery of what an interruption left half done.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\LinkEditing\Claim;
use MagneroSEO\Domain\Analysis\LinkEditing\Code;
use MagneroSEO\Domain\Analysis\LinkEditing\EditRequest;
use MagneroSEO\Domain\Analysis\LinkEditing\Fingerprint;
use MagneroSEO\Domain\Analysis\LinkEditing\Journal;
use MagneroSEO\Domain\Analysis\LinkEditing\Ledger;
use MagneroSEO\Domain\Analysis\LinkEditing\ObjectRow;
use MagneroSEO\Domain\Analysis\LinkEditing\Operation;
use MagneroSEO\Domain\Analysis\LinkEditing\RuleSet;
use MagneroSEO\Infrastructure\Queue\Budget;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkService;
use Throwable;
use WP_Post;

/**
 * One call of step() is one bounded batch of one run of one operation. It is called by the queue handler (the system, under the queue lock) and by the screen's
 * "run the next batch" (under the same lock), and it never trusts what it was called with: every decision is made on the fresh ledger.
 *
 * The protocol of an apply batch, for the rows it takes:
 *
 *  1. CLAIM (one compare-and-swap of the ledger): the operation must still be APPLYING with this very run token; the next rows that are PENDING become WRITING, each
 *     with the claim of this batch (the run token followed by 128 random bits, see Claim), and their tries grow. A cancelled, replaced or finished run finds the token
 *     or the status different and claims nothing: a stale queued job can never claim a row after a cancel.
 *  2. For each claimed row, in turn: the batch must still be inside its lease and the ledger must still hold this run (a cancel that came meanwhile stops the batch; the
 *     rows not yet written go back, or are marked cancelled); the post is read fresh; its body must have exactly the planned fingerprint; its plan is BUILT AGAIN with the same
 *     code (rights of the person the run is made for, target eligibility, text) and must give exactly the planned fingerprints; then the journal entry (the exact changed
 *     fragments) is stored FIRST, then the body is written by ContentWriter: it reads the clock again right before its statement (a batch whose lease is over, for whatever
 *     reason, writes nothing), and the statement is conditional on the exact stored bytes AND on one stored text that names this operation with this run followed by the row of
 *     this post held by this batch's claim: the guard that matters is asked by the database, after every step that runs the hooks of other plugins (the journal, the baseline
 *     revision), in the statement that writes. The request is resolved again for every post (rules, target and its eligibility, rights), never taken from an earlier
 *     post of the batch. And once more, as the FINAL GUARD that ContentWriter requires from its caller and runs after the journal and the baseline revision and right before
 *     the lease check and the statement: the person is still the current user, the site is still the one of the operation, the person still exists and still holds the content
 *     permission and the right to edit that post, and the request resolved again (rules, settings, target) gives exactly the approved patch for exactly the text that is about
 *     to be replaced. A guard that refuses writes nothing: the row is BLOCKED (the person, the site, the post or the target is not allowed any more) or in CONFLICT (another
 *     result) with the same words as the check before the journal. A row whose write did not happen is never recorded as applied; its journal entry is taken back while this
 *     batch still holds the row, unless the stored body already is the written one.
 *  3. COMMIT (one compare-and-swap): a row gets its outcome only if it is still held with the claim token of THIS batch and is still in the held state. The state alone proves
 *     nothing: a recovery or a newer run may have settled the row and claimed it again, and a result that comes late is dropped.
 *  4. FINISH: when nothing is pending or in flight, the operation becomes COMPLETED (or ROLLED_BACK) and its run token is cleared.
 *
 * An interruption between the write and the commit leaves the row WRITING with its journal entry. RECOVERY (the first thing every step does, and what a person can ask for by
 * itself) settles a row only GRACE seconds after its claim (a batch that is still inside its lease may be about to write); it first replaces the claim of the row (which fences
 * an old batch in the database), then compares the fingerprint of the stored body; the written one means applied (the events of the save are announced once more and the
 * link graph is refreshed), the planned one means not written (back to pending, up to ObjectRow::MAX_TRIES claims), anything else means somebody else changed the post and
 * the row is a conflict. The rollback is the same protocol in the other direction, with the
 * journal as the source of the original bytes, and only ever writes a post whose body is still exactly the written one. Its final guard (the same one ContentWriter requires) asks
 * again, after the baseline revision, whether the person is still the current user on the same site, still holds the content permission and the right to edit the post, and
 * whether the same journal entry of this operation still gives exactly the same stored body and the same restored body; it does NOT ask whether the target of a link is still
 * eligible (a rollback is allowed after a destination became noindex). A rollback that is refused leaves the journal entry in place and the row failed or in conflict with the
 * word that says why (undo_forbidden, owner_gone, wrong_site, undo_conflict ...); the next rollback request makes such a row pending again (the permission may have been
 * restored), and a row is never recorded as taken back unless the body was proven restored.
 *
 * The bounded protocol, and what it does not promise. The queue lock is an expiring lock (120 seconds), not a fence; what stops a stale batch is the data. (1) A batch writes only
 * before its lease ends (LEASE seconds from the time its rows were claimed): it asks the clock before the journal entry and once more inside the writer, right before the
 * statement, so a batch held up for any length of time inside a hook of another plugin finds its lease over and writes nothing. (2) The statement asks the database whether the
 * ledger still holds this operation under this run with this post held by this claim; a cancel, a resume, a finish, a release, a recovery or a newer batch changes that, each in
 * one statement of its own, and a statement that starts afterwards changes nothing. (3) A recovery judges a row only GRACE seconds after its claim time, replaces the claim first,
 * and only then reads the body. What is NOT excluded: a write statement that was already executing in the database when the ledger changed. Whether its sub-query then sees the
 * change depends on the engine and the isolation level (a statement reads its own snapshot); the exposure is the time of one statement, and a recovery meets it only when that
 * statement was blocked on a row lock for longer than GRACE minus LEASE seconds (90 seconds, more than the default lock wait timeout of 50 seconds). Nothing of this has been run
 * against a database with concurrent connections; it is a design to be proved there, not a proven exact-atomic guarantee.
 *
 * What the final guard does and does not promise. (1) The right of the person is asked through Gates::work_on_proven(), twice for a post at most: early (so that nothing is planned for a person who
 * lost the right) and LAST, after the plan (or, for a rollback, the journal entry and the bodies) was validated and before the final look at the context, because the steps in between run the code of
 * other plugins. It decides on facts read from the database in that call: the
 * user, the capabilities of the user on this site and the definitions of the roles the user holds are read by bounded statements that prove they ran and are compared with the ones WordPress
 * holds (nothing is flushed, replaced or invented), and only then do WordPress's own functions (user_can, map_meta_cap, user_has_cap) and the product's own rule (Authorizer, over a role policy
 * read from its row) decide. When that proof can not be made (the database did not answer provably, a cache is behind, the role definitions come from a global, the site is a network of
 * sites, the gates were built without the proven question) the answer is UNPROVEN: no write, no refusal of the person, the row is asked again, and there is no fall back to the ordinary
 * answer. (2) It is not atomic with the statement: a role, a policy or a user that changes on another connection after the guard answered and before the statement runs is not seen. (3) What
 * the checks call (the capability filters and the "user_has_cap" and "map_meta_cap" hooks, the gates' closures, the planner's services, TargetPolicy) is arbitrary PHP of other plugins and is
 * not sandboxed or proven; the post is read the way WordPress reads it after its cache was cleaned (get_post() answers null for a post that is gone and for a read that failed alike, which is
 * a missing post here, as it was before the guard). (4) Nothing runs between the guard and the statement but the lease check and the preparation of the statement. No part of this has been run.
 */
final class EditRunner {

	public const APPLY    = 'apply';
	public const ROLLBACK = 'rollback';

	/**
	 * The shared, read-only decision of a rollback of one post.
	 *
	 * @var UndoCheck
	 */
	private readonly UndoCheck $undo_check;

	/**
	 * Seconds a batch may keep writing after it claimed its rows (less than the 120 seconds of the queue lock).
	 */
	public const LEASE = 90;

	/**
	 * Seconds after which a row that was claimed and never settled is taken for abandoned by a recovery: the lease plus a margin (90 seconds) that is longer than the default lock
	 * wait timeout of the database, so a statement that started inside the lease can not still be waiting for a lock when a recovery judges the row.
	 */
	public const GRACE = 180;

	/**
	 * Most in-flight rows one recovery settles.
	 */
	private const RECOVER_MAX = 25;

	/**
	 * Creates the runner.
	 *
	 * @param LedgerStore   $ledgers    The ledger.
	 * @param RuleStore     $rule_store The saved rules.
	 * @param JournalStore  $journals   The journals of the posts.
	 * @param Planner       $planner    Builds the plan of a post.
	 * @param ContentWriter $writer     Writes a body.
	 * @param LinkService   $links      The link service (the graph is refreshed after a post changed).
	 * @param Gates         $gates      Who may do what.
	 * @param Clock         $clock      The clock.
	 */
	public function __construct(
		private readonly LedgerStore $ledgers,
		private readonly RuleStore $rule_store,
		private readonly JournalStore $journals,
		private readonly Planner $planner,
		private readonly ContentWriter $writer,
		private readonly LinkService $links,
		private readonly Gates $gates,
		private readonly Clock $clock,
	) {
		$this->undo_check = new UndoCheck( $gates, $journals );
	}

	/**
	 * What taking one post of an operation back would do, decided exactly the way a rollback batch decides it, without writing. The caller runs it as the person the rollback
	 * is for.
	 *
	 * @param Operation $op  The operation.
	 * @param ObjectRow $row The row of the post.
	 * @return array{status: string, undo: string, code: string, content: string, restored: string}
	 */
	public function assess_undo( Operation $op, ObjectRow $row ): array {
		return $this->undo_check->assess( $op, $row );
	}

	/**
	 * Runs one bounded batch.
	 *
	 * @param string $op_id  The operation.
	 * @param string $run    The run token the caller was started with.
	 * @param string $mode   APPLY or ROLLBACK.
	 * @param Budget $budget What the batch may spend.
	 * @return array{handled: int, done: bool, counters: array<string, int>, error: string} How many rows were settled, whether the run has nothing more to do (finished, stopped or replaced), counter increments and a Code word when the batch failed.
	 */
	public function step( string $op_id, string $run, string $mode, Budget $budget ): array {
		$counters = array();
		$ledger   = $this->ledgers->read();

		if ( null === $ledger ) {
			return $this->answer( 0, false, $counters, Code::LEDGER_BLOCKED );
		}

		$op = $ledger->find( $op_id );

		if ( null === $op ) {
			return $this->answer( 0, true, array( 'gone' => 1 ) );
		}

		// The rows and the journals of an operation only mean something on the site it was made on.
		if ( 0 !== $op->blog && get_current_blog_id() !== $op->blog ) {
			return $this->answer( 0, false, $counters, Code::WRONG_SITE );
		}

		if ( ! $this->is_current( $op, $run, $mode ) ) {
			return $this->answer( 0, true, array( 'stale' => 1 ) );
		}

		$waiting = 0;
		$handled = $this->recover_rows( $op, $counters, $waiting );
		$op      = $this->fresh( $op_id );

		if ( null === $op || ! $this->is_current( $op, $run, $mode ) ) {
			return $this->answer( $handled, true, $counters );
		}

		$token = Claim::for_run( $run );
		$claim = $this->claim( $op_id, $run, $mode, $budget->items(), $token );

		if ( 'error' === $claim['status'] ) {
			return $this->answer( $handled, false, $counters, $claim['code'] );
		}

		if ( 'stale' === $claim['status'] ) {
			return $this->answer( $handled, true, $counters );
		}

		$handled += $claim['converted'];

		if ( $claim['converted'] > 0 ) {
			$counters['failed'] = ( $counters['failed'] ?? 0 ) + $claim['converted'];
		}

		if ( 'empty' === $claim['status'] || array() === $claim['ids'] || null === $claim['op'] ) {
			$ended = $this->finish( $op_id, $run, $mode );

			// Rows that were claimed by a batch that is not known to be dead are waited for, not guessed about; the queue tries again later.
			return $ended || $waiting < 1 || $handled > 0 ? $this->answer( $handled, $ended, $counters ) : $this->answer( $handled, false, $counters, Code::BUSY );
		}

		$op      = $claim['op'];
		$ids     = $claim['ids'];
		$changes = array();
		$claims  = array();
		$settled = 0;
		$first   = $op->find( $ids[0] );

		// The lease runs from the moment the rows were claimed (the time of their rows), not from the moment the batch got round to them.
		$leased = ( null === $first ? $this->clock->now() : $first->time ) + self::LEASE;

		foreach ( $ids as $position => $post_id ) {
			$claims[ $post_id ] = $token;
			$room               = $budget->has_room( $settled ) && $this->clock->now() < $leased;
			$current            = $room && $this->still_current( $op_id, $run, $mode );

			if ( ! $current ) {
				// While the operation is still running (this run, or a run that replaced it) the rows wait again; an operation that was stopped leaves them cancelled.
				$goes_on = $this->running_mode( $op_id, $mode );

				foreach ( array_slice( $ids, $position ) as $left ) {
					$claims[ $left ]  = $token;
					$held             = $op->find( $left );
					$changes[ $left ] = $this->released( $mode, $goes_on, null === $held ? 0 : $held->tries );
				}

				break;
			}

			$row = $op->find( $post_id );

			if ( null === $row ) {
				continue;
			}

			$change = self::APPLY === $mode ? $this->apply_one( $op, $row, $leased, $counters ) : $this->undo_one( $op, $row, $leased, $counters );

			if ( null !== $change ) {
				$changes[ $post_id ] = $change;
			}

			++$settled;
		}

		$this->commit( $op_id, $mode, $changes, $claims );

		$ended = $this->finish( $op_id, $run, $mode );

		return $this->answer( $handled + $settled, $ended, $counters );
	}

	/**
	 * Settles the rows an interruption left in flight, without writing anything new. Safe to repeat.
	 *
	 * @param string $op_id The operation.
	 * @return array{handled: int, counters: array<string, int>, error: string}
	 */
	public function recover( string $op_id ): array {
		$op = $this->fresh( $op_id );

		if ( null === $op ) {
			return array(
				'handled'  => 0,
				'counters' => array(),
				'error'    => Code::UNKNOWN,
			);
		}

		if ( 0 !== $op->blog && get_current_blog_id() !== $op->blog ) {
			return array(
				'handled'  => 0,
				'counters' => array(),
				'error'    => Code::WRONG_SITE,
			);
		}

		$counters = array();
		$waiting  = 0;
		$handled  = $this->recover_rows( $op, $counters, $waiting );

		if ( $waiting > 0 ) {
			$counters['waiting'] = $waiting;
		}

		return array(
			'handled'  => $handled,
			'counters' => $counters,
			'error'    => '',
		);
	}

	/**
	 * The answer of a step.
	 *
	 * @param int                $handled  Rows settled.
	 * @param bool               $done     Whether the run has nothing more to do.
	 * @param array<string, int> $counters Counter increments.
	 * @param string             $error    A Code word, empty for none.
	 * @return array{handled: int, done: bool, counters: array<string, int>, error: string}
	 */
	private function answer( int $handled, bool $done, array $counters, string $error = '' ): array {
		return array(
			'handled'  => $handled,
			'done'     => $done,
			'counters' => $counters,
			'error'    => $error,
		);
	}

	/**
	 * Whether the operation is in the run the caller belongs to.
	 *
	 * @param Operation $op   The operation.
	 * @param string    $run  The run token.
	 * @param string    $mode APPLY or ROLLBACK.
	 */
	private function is_current( Operation $op, string $run, string $mode ): bool {
		$wanted = self::APPLY === $mode ? Operation::APPLYING : Operation::ROLLING_BACK;

		return '' !== $run && $op->status === $wanted && $op->run === $run;
	}

	/**
	 * The operation as stored right now.
	 *
	 * @param string $op_id The operation.
	 */
	private function fresh( string $op_id ): ?Operation {
		$ledger = $this->ledgers->read();

		return null === $ledger ? null : $ledger->find( $op_id );
	}

	/**
	 * Whether the stored operation still belongs to the run.
	 *
	 * @param string $op_id The operation.
	 * @param string $run   The run token.
	 * @param string $mode  APPLY or ROLLBACK.
	 */
	private function still_current( string $op_id, string $run, string $mode ): bool {
		$op = $this->fresh( $op_id );

		return null !== $op && $this->is_current( $op, $run, $mode );
	}

	/**
	 * Whether the stored operation is still running in a mode, whichever run that is.
	 *
	 * @param string $op_id The operation.
	 * @param string $mode  APPLY or ROLLBACK.
	 */
	private function running_mode( string $op_id, string $mode ): bool {
		$op      = $this->fresh( $op_id );
		$running = self::APPLY === $mode ? Operation::APPLYING : Operation::ROLLING_BACK;

		return null !== $op && $running === $op->status;
	}

	/**
	 * What a row goes back to when a batch stops before it: waiting again while the run goes on, or "cancelled" when the run was stopped.
	 *
	 * @param string $mode         APPLY or ROLLBACK.
	 * @param bool   $keep_waiting Whether the run goes on (only the budget or the lease ran out).
	 * @param int    $tries        The tries of the row as claimed; a row that was never attempted gets its claim back, so that a slow batch can not use up the tries of rows it did not reach.
	 * @return array<string, mixed>
	 */
	private function released( string $mode, bool $keep_waiting, int $tries ): array {
		if ( self::ROLLBACK === $mode ) {
			return array(
				'undo'  => ObjectRow::UNDO_NONE,
				'tries' => max( 0, $tries - 1 ),
			);
		}

		return $keep_waiting ? array(
			'state' => ObjectRow::PENDING,
			'tries' => max( 0, $tries - 1 ),
		) : array(
			'state' => ObjectRow::SKIPPED,
			'code'  => Code::CANCELLED,
		);
	}

	/**
	 * Claims the next rows of the run, in one compare-and-swap of the ledger.
	 *
	 * @param string $op_id The operation.
	 * @param string $run   The run token.
	 * @param string $mode  APPLY or ROLLBACK.
	 * @param int    $limit Most rows.
	 * @param string $token The claim token of this batch (a Claim made for the run).
	 * @return array{status: string, ids: array<int, int>, op: Operation|null, code: string, converted: int} claimed, empty, stale or error; the ids of the rows claimed, the operation with them claimed, and how many rows that ran out of tries were ended.
	 */
	private function claim( string $op_id, string $run, string $mode, int $limit, string $token ): array {
		$now       = $this->clock->now();
		$ids       = array();
		$claimed   = null;
		$converted = 0;

		$result = $this->ledgers->update(
			function ( Ledger $ledger ) use ( $op_id, $run, $mode, $limit, $token, $now, &$ids, &$claimed, &$converted ): Ledger|string|null {
				$ids       = array();
				$claimed   = null;
				$converted = 0;
				$op        = $ledger->find( $op_id );

				if ( null === $op ) {
					return Code::UNKNOWN;
				}

				if ( ! $this->is_current( $op, $run, $mode ) ) {
					return Code::STALE;
				}

				$rows = array();

				foreach ( $op->rows as $row ) {
					if ( count( $ids ) + $converted >= $limit ) {
						break;
					}

					if ( self::APPLY === $mode && ObjectRow::PENDING === $row->state ) {
						if ( $row->tries >= ObjectRow::MAX_TRIES ) {
							$rows[] = $row->with(
								array(
									'state' => ObjectRow::FAILED,
									'code'  => Code::RETRY_LIMIT,
									'claim' => '',
									'time'  => $now,
								)
							);
							++$converted;

							continue;
						}

						$rows[] = $row->with(
							array(
								'state' => ObjectRow::WRITING,
								'tries' => $row->tries + 1,
								'claim' => $token,
								'time'  => $now,
							)
						);
						$ids[]  = $row->post;
					} elseif ( self::ROLLBACK === $mode && ObjectRow::APPLIED === $row->state && ObjectRow::UNDO_NONE === $row->undo ) {
						if ( $row->tries >= ObjectRow::MAX_TRIES ) {
							$rows[] = $row->with(
								array(
									'undo'      => ObjectRow::UNDO_FAILED,
									'undo_code' => Code::RETRY_LIMIT,
									'claim'     => '',
									'time'      => $now,
								)
							);
							++$converted;

							continue;
						}

						$rows[] = $row->with(
							array(
								'undo'  => ObjectRow::UNDO_WORKING,
								'tries' => $row->tries + 1,
								'claim' => $token,
								'time'  => $now,
							)
						);
						$ids[]  = $row->post;
					}
				}

				if ( array() === $rows ) {
					return null;
				}

				$claimed = $op->with_rows( $rows, $now );

				return $ledger->with( $claimed );
			}
		);

		$status = $result['status'];

		if ( LedgerStore::APPLIED === $status ) {
			return $this->claimed( 'claimed', $ids, $claimed, '', $converted );
		}

		if ( LedgerStore::UNCHANGED === $status ) {
			return $this->claimed( 'empty', array(), null, '', 0 );
		}

		if ( LedgerStore::REFUSED === $status && ( Code::STALE === $result['code'] || Code::UNKNOWN === $result['code'] ) ) {
			return $this->claimed( 'stale', array(), null, '', 0 );
		}

		return $this->claimed( 'error', array(), null, '' === $result['code'] ? Code::STORE_FAILED : $result['code'], 0 );
	}

	/**
	 * The answer of a claim.
	 *
	 * @param string          $status    claimed, empty, stale or error.
	 * @param array<int, int> $ids       The rows claimed.
	 * @param Operation|null  $op        The operation with the rows claimed.
	 * @param string          $code      A Code word for an error.
	 * @param int             $converted Rows that ran out of tries and were ended.
	 * @return array{status: string, ids: array<int, int>, op: Operation|null, code: string, converted: int}
	 */
	private function claimed( string $status, array $ids, ?Operation $op, string $code, int $converted ): array {
		return array(
			'status'    => $status,
			'ids'       => $ids,
			'op'        => $op,
			'code'      => $code,
			'converted' => $converted,
		);
	}

	/**
	 * Records the outcomes of the rows a batch (or a recovery) held, in one compare-and-swap. A row is changed only if it is still in the held state AND still carries the claim
	 * the caller saw: a row that was settled by a recovery, released, or claimed again by another batch is left exactly as it is, and the late result is dropped.
	 *
	 * @param string                           $op_id   The operation.
	 * @param string                           $mode    APPLY or ROLLBACK.
	 * @param array<int, array<string, mixed>> $changes The fields to change of each row, by post ID.
	 * @param array<int, string>               $claims  The claim token each row was seen with, by post ID.
	 */
	private function commit( string $op_id, string $mode, array $changes, array $claims ): void {
		if ( array() === $changes ) {
			return;
		}

		$now = $this->clock->now();

		$this->ledgers->update(
			static function ( Ledger $ledger ) use ( $op_id, $mode, $changes, $claims, $now ): Ledger|string|null {
				$op = $ledger->find( $op_id );

				if ( null === $op ) {
					return Code::UNKNOWN;
				}

				$rows = array();

				foreach ( $changes as $post_id => $fields ) {
					$row = $op->find( $post_id );

					if ( null === $row || ( $claims[ $post_id ] ?? null ) !== $row->claim || '' === $row->claim ) {
						continue;
					}

					$held = self::APPLY === $mode ? ObjectRow::WRITING === $row->state : ObjectRow::UNDO_WORKING === $row->undo;

					if ( $held ) {
						$rows[] = $row->with(
							array_merge(
								$fields,
								array(
									'claim' => '',
									'time'  => $now,
								)
							)
						);
					}
				}

				return array() === $rows ? null : $ledger->with( $op->with_rows( $rows, $now ) );
			}
		);
	}

	/**
	 * Ends the run when nothing is left to do: the operation becomes COMPLETED (an apply) or ROLLED_BACK / COMPLETED (a rollback) and the run token is cleared.
	 *
	 * @param string $op_id The operation.
	 * @param string $run   The run token.
	 * @param string $mode  APPLY or ROLLBACK.
	 * @return bool Whether the run is over: it ended now, or it was no longer the current run.
	 */
	private function finish( string $op_id, string $run, string $mode ): bool {
		$now   = $this->clock->now();
		$ended = false;

		$result = $this->ledgers->update(
			function ( Ledger $ledger ) use ( $op_id, $run, $mode, $now, &$ended ): ?Ledger {
				$ended = false;
				$op    = $ledger->find( $op_id );

				if ( null === $op || ! $this->is_current( $op, $run, $mode ) ) {
					$ended = true;

					return null;
				}

				foreach ( $op->rows as $row ) {
					$waiting = ObjectRow::PENDING === $row->state || ObjectRow::WRITING === $row->state || ObjectRow::UNDO_WORKING === $row->undo;
					$undoing = self::ROLLBACK === $mode && ObjectRow::APPLIED === $row->state && ObjectRow::UNDO_NONE === $row->undo;

					if ( $waiting || $undoing ) {
						return null;
					}
				}

				$ended  = true;
				$status = self::ROLLBACK === $mode && 0 === $op->promised() ? Operation::ROLLED_BACK : Operation::COMPLETED;

				return $ledger->with(
					$op->changed(
						array(
							'status' => $status,
							'run'    => '',
						),
						$now
					)
				);
			}
		);

		return $ended && ( LedgerStore::APPLIED === $result['status'] || LedgerStore::UNCHANGED === $result['status'] );
	}

	/**
	 * Resolves the request of an operation once for a batch, as the person the run is made for.
	 *
	 * @param Operation $op The operation.
	 * @return array<string, mixed>|string The resolved request, or a Code word when it can not be resolved any more (a target stopped being eligible, the rules are unreadable).
	 */
	private function context_for( Operation $op ): array|string {
		$request = $op->request();

		if ( null === $request || ! Actor::exists( $op->actor ) ) {
			return null === $request ? Code::INVALID : Code::OWNER_GONE;
		}

		$rules = $this->rule_store->read();

		if ( null === $rules ) {
			if ( EditRequest::RULES === $request->kind ) {
				return Code::RULES_BLOCKED;
			}

			$rules = RuleSet::empty();
		}

		$context = Actor::run_as( $op->actor, fn (): array => $this->planner->prepare( $request, $rules ) );

		if ( ! is_array( $context ) ) {
			return Code::INVALID;
		}

		return '' === $context['code'] ? $context : ( Code::TARGET_INVALID === $context['code'] ? Code::TARGET_NOT_ELIGIBLE : (string) $context['code'] );
	}

	/**
	 * Writes one post of an apply, or says why it was not written.
	 *
	 * @param Operation          $op       The operation.
	 * @param ObjectRow          $row      The row, as claimed.
	 * @param int                $deadline Unix time after which this batch must not write any more (its lease).
	 * @param array<string, int> $counters Counter increments, extended in place.
	 * @return array<string, mixed>|null The fields to change of the row; null to leave it claimed (an error after the write was attempted, or a run that was replaced: recovery decides).
	 */
	private function apply_one( Operation $op, ObjectRow $row, int $deadline, array &$counters ): ?array {
		if ( ! Actor::exists( $op->actor ) ) {
			return $this->outcome( ObjectRow::BLOCKED, Code::OWNER_GONE, $counters );
		}

		$attempted = false;
		$now       = $this->clock->now();

		try {
			return Actor::run_as(
				$op->actor,
				function () use ( $op, $row, $now, $deadline, &$counters, &$attempted ): ?array {
					return $this->write_one( $op, $row, $now, $deadline, $counters, $attempted );
				}
			);
		} catch ( Throwable ) {
			if ( $attempted ) {
				return null;
			}

			$this->forget_held( $row->post, $op->id, $row->claim, $row->after );

			return $this->outcome( ObjectRow::FAILED, Code::EXCEPTION, $counters );
		}
	}

	/**
	 * The body of apply_one(), run as the person the operation is for. The request is resolved again for THIS post (the rules, the target and its eligibility, the settings it
	 * depends on), never taken from an earlier post of the batch: the save events of an earlier write may have changed any of them, and the rights of the person on the source
	 * and on the target are asked again for every write.
	 *
	 * @param Operation          $op        The operation.
	 * @param ObjectRow          $row       The row.
	 * @param int                $now       Unix time.
	 * @param int                $deadline  Unix time after which this batch must not write any more.
	 * @param array<string, int> $counters  Counter increments, extended in place.
	 * @param bool               $attempted Set to true right before the body is written.
	 * @return array<string, mixed>|null The fields to change of the row; null to leave it claimed (the run was replaced while the write was on its way: the recovery of the new run settles it).
	 */
	private function write_one( Operation $op, ObjectRow $row, int $now, int $deadline, array &$counters, bool &$attempted ): ?array {
		$post_id = $row->post;

		clean_post_cache( $post_id );

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return $this->outcome( ObjectRow::BLOCKED, Code::NOT_FOUND, $counters );
		}

		if ( Fingerprint::of( (string) $post->post_content ) !== $row->before ) {
			return $this->outcome( ObjectRow::CONFLICT, Code::CONTENT_CHANGED, $counters );
		}

		$context = $this->context_for( $op );

		if ( is_string( $context ) ) {
			return $this->outcome( ObjectRow::BLOCKED, $context, $counters );
		}

		// The same check as the final guard makes later (Planner::confirm()): the post, the rights of the person, the target and the text give exactly the approved fingerprints.
		$approved = $this->planner->confirm( $context, $row, $now );

		if ( '' !== $approved['state'] ) {
			return $this->outcome( $approved['state'], $approved['code'], $counters );
		}

		$one   = $approved['one'];
		$patch = $one['patch'];

		if ( null === $patch ) {
			return $this->outcome( ObjectRow::CONFLICT, Code::PLAN_CHANGED, $counters );
		}

		if ( $this->clock->now() >= $deadline ) {
			return $this->released( self::APPLY, $this->running_mode( $op->id, self::APPLY ), $row->tries );
		}

		$saved = $this->journals->update(
			$post_id,
			static fn ( Journal $journal ): Journal|string => $journal->with_entry( $op->id, $row->before, $row->after, $patch, $now, (int) get_current_blog_id() ) ?? Code::JOURNAL_FULL
		);

		if ( JournalStore::APPLIED !== $saved['status'] && JournalStore::UNCHANGED !== $saved['status'] ) {
			return Code::JOURNAL_FULL === $saved['code'] ? $this->outcome( ObjectRow::BLOCKED, Code::JOURNAL_FULL, $counters ) : $this->outcome( ObjectRow::FAILED, Code::JOURNAL_FAILED, $counters );
		}

		// The fence: the writer reads the lease again right before its statement, and the statement itself requires that the ledger still holds this operation under this run
		// (a cancel, a resume or a finish removes it) AND that the row of this post is still held by the claim of this batch (a recovery, a release or a newer batch changes it).
		// Both are asked after every step that runs the hooks of other plugins (the journal, the baseline revision), in the statement that writes. Before that statement, and after those steps, the
		// writer runs the FINAL GUARD that is given here (it is required): the person, the site, the rights and the approved plan are checked once more (apply_guard()), and what it refuses
		// is written nowhere; the outcome the row gets for such a refusal is in $refusal.
		$refusal   = array(
			'state' => ObjectRow::CONFLICT,
			'code'  => Code::PLAN_CHANGED,
		);
		$attempted = true;
		$written   = $this->writer->write(
			$post_id,
			$one['content'],
			$one['after'],
			array(
				'option'    => $this->ledgers->option(),
				'operation' => $op->id,
				'run'       => $op->run,
				'claim'     => $row->claim,
				'deadline'  => $deadline,
			),
			function () use ( $op, $row, $one, &$refusal ): string {
				return $this->apply_guard( $op, $row, $one['content'], $one['after'], $refusal );
			}
		);

		if ( ContentWriter::WRITTEN === $written['status'] ) {
			$this->refresh_graph( $post_id, $counters );

			if ( ! $written['events'] ) {
				$counters['events_failed'] = ( $counters['events_failed'] ?? 0 ) + 1;
			}

			return $this->outcome( ObjectRow::APPLIED, $written['events'] ? '' : Code::EVENTS_FAILED, $counters );
		}

		// Nothing was written: the promise made by the journal entry is taken back, but only while this batch still holds the row (a recovery or a newer batch that took it over
		// decides about the entry itself and may already have stored its own), and not when the stored body already is the written one (a write of this very change landed).
		$this->forget_held( $post_id, $op->id, $row->claim, $row->after );

		if ( ContentWriter::EXPIRED === $written['status'] ) {
			// The lease ended while the batch was held up (a hook of another plugin): nothing was written, the row waits again (or is cancelled with the operation).
			return $this->released( self::APPLY, $this->running_mode( $op->id, self::APPLY ), $row->tries );
		}

		if ( ContentWriter::UNPROVEN === $written['status'] ) {
			// The right of the person could not be proven either way (no refusal of the person): nothing was written, and the row waits again (it is counted apart, as "unproven"), with
			// the try the claim counted, so that the limit of tries ends a row that can never be proven. The journal entry was taken back above, as for any write that did not happen.
			$counters['unproven'] = ( $counters['unproven'] ?? 0 ) + 1;

			return $this->retry_later( self::APPLY, $this->running_mode( $op->id, self::APPLY ), $row->tries );
		}

		if ( in_array( $written['status'], array( ContentWriter::FORBIDDEN, ContentWriter::CONTEXT, ContentWriter::CHANGED ), true ) ) {
			// The final guard refused, before the statement: nothing was written (no database error, no lease, no conflict of bytes), and the row says why, with the words of the check that
			// is made before the journal. The journal entry was taken back above, only because this batch still holds the row and the stored body is not the written one.
			return $this->outcome( $refusal['state'], $refusal['code'], $counters );
		}

		if ( ContentWriter::GUARD_FAILED === $written['status'] ) {
			// The guard broke its contract (it threw, or answered something that is no answer): it did not allow the write, so nothing was written.
			return $this->outcome( ObjectRow::FAILED, Code::EXCEPTION, $counters );
		}

		if ( ContentWriter::FENCED === $written['status'] ) {
			// The run was stopped or replaced, or this batch no longer holds the row: the row is left as the one that took it over decides (null), unless the operation was stopped.
			return $this->running_mode( $op->id, self::APPLY ) ? null : $this->outcome( ObjectRow::SKIPPED, Code::CANCELLED, $counters );
		}

		if ( ContentWriter::STALE === $written['status'] || ContentWriter::CONFLICT === $written['status'] ) {
			return $this->outcome( ObjectRow::CONFLICT, Code::CONTENT_CHANGED, $counters );
		}

		return ContentWriter::NOT_FOUND === $written['status'] ? $this->outcome( ObjectRow::BLOCKED, Code::NOT_FOUND, $counters ) : $this->outcome( ObjectRow::FAILED, Code::DB_ERROR, $counters );
	}

	/**
	 * Takes back one applied post, or says why it was not taken back.
	 *
	 * @param Operation          $op       The operation.
	 * @param ObjectRow          $row      The row, as claimed.
	 * @param int                $deadline Unix time after which this batch must not write any more (its lease).
	 * @param array<string, int> $counters Counter increments, extended in place.
	 * @return array<string, mixed>|null The fields to change of the row; null to leave it claimed (an error: recovery decides by the fingerprint of the stored body).
	 */
	private function undo_one( Operation $op, ObjectRow $row, int $deadline, array &$counters ): ?array {
		if ( ! Actor::exists( $op->actor ) ) {
			return $this->undo_outcome( ObjectRow::UNDO_FAILED, Code::OWNER_GONE, $counters );
		}

		try {
			return Actor::run_as(
				$op->actor,
				function () use ( $op, $row, $deadline, &$counters ): ?array {
					return $this->undo_write( $op, $row, $deadline, $counters );
				}
			);
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The body of undo_one(), run as the person the rollback is for.
	 *
	 * @param Operation          $op       The operation.
	 * @param ObjectRow          $row      The row.
	 * @param int                $deadline Unix time after which this batch must not write any more.
	 * @param array<string, int> $counters Counter increments, extended in place.
	 * @return array<string, mixed>|null The fields to change of the row; null to leave it claimed (the run was replaced while the write was on its way).
	 */
	private function undo_write( Operation $op, ObjectRow $row, int $deadline, array &$counters ): ?array {
		$post_id = $row->post;
		$check   = $this->undo_check->assess( $op, $row );

		// What a batch decides here is exactly what the dry run of a rollback reports: both ask the same UndoCheck.
		if ( UndoCheck::READY !== $check['status'] ) {
			return $this->undo_outcome( $check['undo'], $check['code'], $counters );
		}

		$content = $check['content'];
		$before  = $check['restored'];

		if ( $this->clock->now() >= $deadline ) {
			return $this->released( self::ROLLBACK, $this->running_mode( $op->id, self::ROLLBACK ), $row->tries );
		}

		// The final guard of a rollback (undo_guard()) runs inside the writer after its baseline revision and right before the statement; what it refuses is written nowhere and the row
		// gets the undo state and the word it gives in $refusal (a row that failed or is in conflict is made pending again by the next rollback request, the journal entry is left in place).
		$refusal = array(
			'state' => ObjectRow::UNDO_CONFLICT,
			'code'  => Code::UNDO_CONFLICT,
		);
		$written = $this->writer->write(
			$post_id,
			$content,
			$before,
			array(
				'option'    => $this->ledgers->option(),
				'operation' => $op->id,
				'run'       => $op->run,
				'claim'     => $row->claim,
				'deadline'  => $deadline,
			),
			function () use ( $op, $row, $content, $before, &$refusal ): string {
				return $this->undo_guard( $op, $row, $content, $before, $refusal );
			}
		);

		if ( ContentWriter::EXPIRED === $written['status'] ) {
			return $this->released( self::ROLLBACK, $this->running_mode( $op->id, self::ROLLBACK ), $row->tries );
		}

		if ( ContentWriter::UNPROVEN === $written['status'] ) {
			// The right of the person could not be proven either way (no refusal of the person): nothing was written, the journal entry stays, and the row is asked again, with the try the claim
			// counted (so the limit of tries ends a row that can never be proven, and the next rollback request makes it pending again). It is counted apart, as "unproven".
			$counters['unproven'] = ( $counters['unproven'] ?? 0 ) + 1;

			return $this->retry_later( self::ROLLBACK, true, $row->tries );
		}

		if ( in_array( $written['status'], array( ContentWriter::FORBIDDEN, ContentWriter::CONTEXT, ContentWriter::CHANGED ), true ) ) {
			// The final guard refused, before the statement: nothing was written. The row is never recorded as taken back unless the guard proved the body restored (UNDO_DONE comes only
			// from the same check that decides it before the write), and the journal entry stays, so the rollback can be asked again when the person holds the right again.
			return $this->undo_outcome( $refusal['state'], $refusal['code'], $counters );
		}

		if ( ContentWriter::GUARD_FAILED === $written['status'] ) {
			return $this->undo_outcome( ObjectRow::UNDO_FAILED, Code::EXCEPTION, $counters );
		}

		if ( ContentWriter::FENCED === $written['status'] ) {
			// The run was stopped or replaced, or this batch no longer holds the row: it is left as the one that took it over decides (null), unless the rollback was stopped.
			return $this->running_mode( $op->id, self::ROLLBACK ) ? null : array(
				'undo'  => ObjectRow::UNDO_NONE,
				'tries' => max( 0, $row->tries - 1 ),
			);
		}

		if ( ContentWriter::WRITTEN === $written['status'] ) {
			$this->forget_entry( $post_id, $op->id );
			$this->refresh_graph( $post_id, $counters );

			return $this->undo_outcome( ObjectRow::UNDO_DONE, $written['events'] ? '' : Code::EVENTS_FAILED, $counters );
		}

		if ( ContentWriter::STALE === $written['status'] || ContentWriter::CONFLICT === $written['status'] ) {
			return $this->undo_outcome( ObjectRow::UNDO_CONFLICT, Code::UNDO_CONFLICT, $counters );
		}

		return $this->undo_outcome( ObjectRow::UNDO_FAILED, ContentWriter::NOT_FOUND === $written['status'] ? Code::NOT_FOUND : Code::DB_ERROR, $counters );
	}

	/**
	 * The final guard of an apply, run by ContentWriter after the journal and the baseline revision and right before the lease check and the statement, as the person the batch is for.
	 * It answers "" to let the write go on, or ContentWriter::FORBIDDEN, UNPROVEN, CONTEXT or CHANGED to refuse it, and sets in $refusal the outcome the row gets (the same words as the check that is
	 * made before the journal). In this order:
	 *
	 *  1. the context: the person is still the current user (a hook may have switched it), the site is the one of the operation, the person still exists;
	 *  2. the right, a first time (authority_verdict()): Gates::work_on_proven() on facts read from the database now (FORBIDDEN, or UNPROVEN when it can not be proven either way). This early
	 *     question is kept so that nothing of the request (its rules, its targets, the text of the post) is resolved or planned for a person who has lost the right, and so that a database that
	 *     does not answer ends the guard before the work of the steps below;
	 *  3. the request is resolved again (rules, settings, target) and the post is planned again with the code of the first check (Planner::confirm()): the result has to be exactly the
	 *     approved fingerprints and exactly the bytes the writer is about to replace and to write, else CHANGED; a patch that nobody approved is never applied;
	 *  4. the right, a second and LAST time, only after the plan was validated: step 3 runs the code of other plugins (the rules, the settings and the target policy, hooks of the post), which
	 *     may have changed a role, the role policy or the post since step 2, so the answer that counts is the one given after it (the post is read again from the database for it);
	 *  5. the context once more, because step 4 runs the code of other plugins (the capability filters).
	 *
	 * Two proven questions at most, each for the one post of the row; nothing here is repeated without a bound, the request is not planned again, and an answer is never reused for the next row.
	 * It never calls the writer, the journal or the baseline revision.
	 *
	 * @param Operation                          $op       The operation.
	 * @param ObjectRow                          $row      The row, as claimed.
	 * @param string                             $expected The body the writer is about to replace.
	 * @param string                             $content  The body the writer is about to write.
	 * @param array{state: string, code: string} $refusal  Set to the outcome of the row when the guard refuses.
	 * @return string "" or one of ContentWriter::FORBIDDEN, UNPROVEN, CONTEXT, CHANGED.
	 */
	private function apply_guard( Operation $op, ObjectRow $row, string $expected, string $content, array &$refusal ): string {
		$verdict = $this->context_verdict( $op, false, $refusal );

		if ( '' !== $verdict ) {
			return $verdict;
		}

		$verdict = $this->authority_verdict( $op, $row, false, $refusal );

		if ( '' !== $verdict ) {
			return $verdict;
		}

		$context = $this->context_for( $op );

		if ( is_string( $context ) ) {
			$refusal = self::refused( ObjectRow::BLOCKED, $context );

			return Code::OWNER_GONE === $context ? ContentWriter::CONTEXT : ContentWriter::CHANGED;
		}

		$approved = $this->planner->confirm( $context, $row, $this->clock->now() );

		if ( '' !== $approved['state'] ) {
			$refusal = self::refused( $approved['state'], $approved['code'] );

			if ( Code::FORBIDDEN_NOW === $approved['code'] ) {
				return ContentWriter::FORBIDDEN;
			}

			return in_array( $approved['code'], array( Code::NOT_FOUND, Code::UNSUPPORTED, Code::BAD_STATUS ), true ) ? ContentWriter::CONTEXT : ContentWriter::CHANGED;
		}

		if ( $approved['one']['content'] !== $expected || $approved['one']['after'] !== $content ) {
			$refusal = self::refused( ObjectRow::CONFLICT, Code::PLAN_CHANGED );

			return ContentWriter::CHANGED;
		}

		// The plan is valid and the writer's bytes are the planned ones: the right is asked LAST, after everything that ran the code of other plugins, and then the context is looked at once more.
		$verdict = $this->authority_verdict( $op, $row, false, $refusal );

		if ( '' !== $verdict ) {
			return $verdict;
		}

		return $this->context_verdict( $op, false, $refusal );
	}

	/**
	 * The final guard of a rollback, run by ContentWriter after its baseline revision and right before the lease check and the statement, as the person the rollback is for. It answers ""
	 * to let the write go on, or ContentWriter::FORBIDDEN, UNPROVEN, CONTEXT or CHANGED to refuse it, and sets in $refusal the undo state and the word the row gets. In this order: (1) the context (the person
	 * is still the current user, the site is the one of the operation, the person exists); (2) the right, a first time (authority_verdict(): Gates::work_on_proven() on facts read from the database now), so that
	 * the journal and the stored body of a post are not looked at for a person who has lost the right and a database that does not answer ends the guard early; (3) the same assessment that decided the
	 * rollback before the write (UndoCheck: the journal entry of THIS operation on THIS site, the stored body still exactly the written one, a patch that reverts it, a restored body with the fingerprint it
	 * had before), which has to give exactly the bodies the writer is about to replace and to write; (4) the right, a second and LAST time, only after that assessment succeeded: it runs the code of other
	 * plugins (the journal store, the post), which may have changed a role, the role policy or the post since (2), so the answer that counts is the one given after it; (5) the context once more. Two proven
	 * questions at most, for the one post of the row. It does not ask whether the targets of the links are eligible: a rollback is not blocked because a destination became noindex or was removed. A refusal
	 * of either question (FORBIDDEN, or UNPROVEN) happens before the statement and leaves the journal entry in place and the row retryable (see retry_later() and the next rollback request).
	 *
	 * @param Operation                          $op       The operation.
	 * @param ObjectRow                          $row      The row, as claimed.
	 * @param string                             $content  The body the writer is about to replace (the written one).
	 * @param string                             $restored The body the writer is about to write (the one before the change).
	 * @param array{state: string, code: string} $refusal  Set to the undo state and the word of the row when the guard refuses.
	 * @return string "" or one of ContentWriter::FORBIDDEN, UNPROVEN, CONTEXT, CHANGED.
	 */
	private function undo_guard( Operation $op, ObjectRow $row, string $content, string $restored, array &$refusal ): string {
		$verdict = $this->context_verdict( $op, true, $refusal );

		if ( '' !== $verdict ) {
			return $verdict;
		}

		$verdict = $this->authority_verdict( $op, $row, true, $refusal );

		if ( '' !== $verdict ) {
			return $verdict;
		}

		$check = $this->undo_check->assess( $op, $row );

		if ( UndoCheck::READY !== $check['status'] ) {
			$refusal = self::refused( $check['undo'], $check['code'] );

			if ( Code::UNDO_FORBIDDEN === $check['code'] ) {
				return ContentWriter::FORBIDDEN;
			}

			return in_array( $check['code'], array( Code::OWNER_GONE, Code::WRONG_SITE ), true ) ? ContentWriter::CONTEXT : ContentWriter::CHANGED;
		}

		if ( $check['content'] !== $content || $check['restored'] !== $restored ) {
			$refusal = self::refused( ObjectRow::UNDO_CONFLICT, Code::UNDO_CONFLICT );

			return ContentWriter::CHANGED;
		}

		// The assessment succeeded and the bodies are the writer's: the right is asked LAST, after everything that ran the code of other plugins, and then the context is looked at once more.
		$verdict = $this->authority_verdict( $op, $row, true, $refusal );

		if ( '' !== $verdict ) {
			return $verdict;
		}

		return $this->context_verdict( $op, true, $refusal );
	}

	/**
	 * Asks whether the person the batch is for still holds the right on the post of the row, from facts read from the database now (authority()), and says what a refusal gives the row. The post is
	 * read again from the database for the question (its cache is cleaned first): the right to edit it is asked from its author and status as they are now, not as an earlier step of the guard left them in
	 * the cache. The words of a FORBIDDEN are the ones of the check before the journal (BLOCKED/forbidden_now for an apply, UNDO_FAILED/undo_forbidden for a rollback); an UNPROVEN answer is no refusal of
	 * the person and its $refusal is not used: the row is asked again (retry_later()). Nothing is written; both answers come before the statement of the writer.
	 *
	 * @param Operation                          $op      The operation.
	 * @param ObjectRow                          $row     The row, as claimed.
	 * @param bool                               $undo    Whether this is a rollback.
	 * @param array{state: string, code: string} $refusal Set when the answer is not "".
	 * @return string "", ContentWriter::FORBIDDEN or ContentWriter::UNPROVEN.
	 */
	private function authority_verdict( Operation $op, ObjectRow $row, bool $undo, array &$refusal ): string {
		clean_post_cache( $row->post );

		$authority = $this->authority( $op->actor, $row->post );

		if ( '' !== $authority ) {
			$refusal = $undo ? self::refused( ObjectRow::UNDO_FAILED, Code::UNDO_FORBIDDEN ) : self::refused( ObjectRow::BLOCKED, Code::FORBIDDEN_NOW );
		}

		return $authority;
	}

	/**
	 * Whether the batch still runs in the context it was made for: on the site of the operation, as the person it is for (a hook may have switched the current user or the site), who
	 * still exists. The word of the refusal is the one the row gets: for an apply BLOCKED, for a rollback UNDO_FAILED (which the next rollback request makes pending again).
	 *
	 * @param Operation                          $op      The operation.
	 * @param bool                               $undo    Whether this is a rollback.
	 * @param array{state: string, code: string} $refusal Set when the answer is not "".
	 * @return string "" or ContentWriter::CONTEXT.
	 */
	private function context_verdict( Operation $op, bool $undo, array &$refusal ): string {
		$state = $undo ? ObjectRow::UNDO_FAILED : ObjectRow::BLOCKED;

		if ( 0 !== $op->blog && get_current_blog_id() !== $op->blog ) {
			$refusal = self::refused( $state, Code::WRONG_SITE );

			return ContentWriter::CONTEXT;
		}

		// There is no word of its own for "the current user is not the person the batch is for" in the codes of link editing: it is the right that can not be shown for that person.
		if ( get_current_user_id() !== $op->actor ) {
			$refusal = self::refused( $state, $undo ? Code::UNDO_FORBIDDEN : Code::FORBIDDEN_NOW );

			return ContentWriter::CONTEXT;
		}

		if ( ! Actor::exists( $op->actor ) ) {
			$refusal = self::refused( $state, Code::OWNER_GONE );

			return ContentWriter::CONTEXT;
		}

		return '';
	}

	/**
	 * Whether the person the batch is for still holds the content permission and the right to edit that very post, decided on facts that were read from the database in this call
	 * (Gates::work_on_proven(): the user, the capabilities of the user on this site and the definitions of its roles are proven to be the ones WordPress holds before WordPress's own functions
	 * decide, and the role policy is read from its row by a bounded statement that proves it ran). The answer is "" (the person holds the right), ContentWriter::FORBIDDEN (they do not) or
	 * ContentWriter::UNPROVEN (it could not be proven either way: the database did not answer provably, what WordPress holds is not what the database holds, the site is a network of sites, or
	 * the gates were built without the proven question, in which case there is no fall back to the ordinary, cache-bound answer). UNPROVEN is no refusal of the person: the row is asked again.
	 *
	 * @param int $actor   The person the batch is for.
	 * @param int $post_id The post.
	 * @return string "", ContentWriter::FORBIDDEN or ContentWriter::UNPROVEN.
	 */
	private function authority( int $actor, int $post_id ): string {
		$answer = $this->gates->work_on_proven( $actor, $post_id );

		if ( $answer['allowed'] ) {
			return '';
		}

		return 'unavailable' === $answer['reason'] ? ContentWriter::UNPROVEN : ContentWriter::FORBIDDEN;
	}

	/**
	 * What a row goes back to when its batch could not go on for a reason that may pass (the right could not be proven): pending again for an apply while the run goes on (cancelled with an
	 * operation that was stopped), "not taken back yet" for a rollback, and in both cases WITH the try the claim counted, so that a row that can never be proven is ended by the limit of
	 * tries (retry_limit; for a rollback the next rollback request makes it pending again) and not asked for ever. Nothing was written, and the journal entry of a rollback is left in place.
	 *
	 * @param string $mode         APPLY or ROLLBACK.
	 * @param bool   $keep_waiting Whether the run goes on.
	 * @param int    $tries        The tries of the row as claimed.
	 * @return array<string, mixed>
	 */
	private function retry_later( string $mode, bool $keep_waiting, int $tries ): array {
		if ( self::ROLLBACK === $mode ) {
			return array(
				'undo'  => ObjectRow::UNDO_NONE,
				'tries' => $tries,
			);
		}

		return $keep_waiting ? array(
			'state' => ObjectRow::PENDING,
			'tries' => $tries,
		) : array(
			'state' => ObjectRow::SKIPPED,
			'code'  => Code::CANCELLED,
		);
	}

	/**
	 * The outcome a guard refusal gives a row.
	 *
	 * @param string $state The state of the row (an apply) or its undo state (a rollback).
	 * @param string $code  The Code word.
	 * @return array{state: string, code: string}
	 */
	private static function refused( string $state, string $code ): array {
		return array(
			'state' => $state,
			'code'  => $code,
		);
	}

	/**
	 * Settles the rows that an interruption left in flight (claimed, possibly written), by the fingerprint of the stored body. A row whose claim is younger than GRACE seconds
	 * may still be in the hands of a batch that is alive (it has LEASE seconds): it is counted as waiting and left alone.
	 *
	 * In two phases, so that no batch that still holds a row can write it while it is being judged: first the claim of each abandoned row is replaced by the claim of this recovery,
	 * in one compare-and-swap of the ledger (the write of the old batch asks the database for its own claim and finds it gone, and so does its late commit); only then the stored
	 * body is read and the row settled, and the outcome is recorded under the claim of this recovery. A statement that was already executing in the database when the claim was
	 * replaced is the one thing this can not exclude (it can only be a statement of an old batch that was blocked in the database for more than GRACE minus LEASE seconds: a
	 * batch that is held up before its statement finds its lease over or its claim gone).
	 *
	 * @param Operation          $op       The operation as stored.
	 * @param array<string, int> $counters Counter increments, extended in place.
	 * @param int                $waiting  Set to how many in-flight rows were left alone because their claim is not old enough.
	 * @return int How many rows were settled.
	 */
	private function recover_rows( Operation $op, array &$counters, int &$waiting ): int {
		$waiting    = 0;
		$now        = $this->clock->now();
		$candidates = array();

		foreach ( $op->rows as $row ) {
			if ( ObjectRow::WRITING !== $row->state && ObjectRow::UNDO_WORKING !== $row->undo ) {
				continue;
			}

			if ( count( $candidates ) >= self::RECOVER_MAX ) {
				break;
			}

			if ( '' !== $row->claim && $now - $row->time < self::GRACE ) {
				++$waiting;

				continue;
			}

			$candidates[ $row->post ] = $row;
		}

		if ( array() === $candidates ) {
			return 0;
		}

		$token  = Claim::detached();
		$fenced = $this->fence( $op->id, $candidates, $token, $now );
		$apply  = array();
		$undo   = array();
		$claims = array();
		$done   = 0;

		$work = function () use ( $op, $fenced, $token, &$apply, &$undo, &$claims, &$done, &$counters ): void {
			foreach ( $fenced as $post_id => $row ) {
				$claims[ $post_id ] = $token;

				if ( ObjectRow::WRITING === $row->state ) {
					$apply[ $post_id ] = $this->recover_apply( $op, $row, $counters );
				} else {
					$undo[ $post_id ] = $this->recover_undo( $op, $row, $counters );
				}

				++$done;
				$counters['recovered'] = ( $counters['recovered'] ?? 0 ) + 1;
			}
		};

		if ( Actor::exists( $op->actor ) ) {
			Actor::run_as( $op->actor, $work );
		} else {
			$work();
		}

		$this->commit( $op->id, self::APPLY, $apply, $claims );
		$this->commit( $op->id, self::ROLLBACK, $undo, $claims );

		return $done;
	}

	/**
	 * Replaces the claim of abandoned rows by the claim of a recovery, in one compare-and-swap of the ledger. A row that was settled, released or claimed again since it was seen
	 * (its claim is not the one that was seen) is not taken.
	 *
	 * @param string                $op_id      The operation.
	 * @param array<int, ObjectRow> $candidates The rows as they were seen, by post ID.
	 * @param string                $token      The claim of the recovery.
	 * @param int                   $now        Unix time.
	 * @return array<int, ObjectRow> The rows that were taken, as they were seen, by post ID.
	 */
	private function fence( string $op_id, array $candidates, string $token, int $now ): array {
		$taken = array();

		$this->ledgers->update(
			static function ( Ledger $ledger ) use ( $op_id, $candidates, $token, $now, &$taken ): Ledger|string|null {
				$taken = array();
				$op    = $ledger->find( $op_id );

				if ( null === $op ) {
					return Code::UNKNOWN;
				}

				$rows = array();

				foreach ( $candidates as $post_id => $seen ) {
					$row = $op->find( $post_id );

					if ( null === $row || $row->claim !== $seen->claim || $row->state !== $seen->state || $row->undo !== $seen->undo ) {
						continue;
					}

					$rows[]            = $row->with(
						array(
							'claim' => $token,
							'time'  => $now,
						)
					);
					$taken[ $post_id ] = $seen;
				}

				return array() === $rows ? null : $ledger->with( $op->with_rows( $rows, $now ) );
			}
		);

		return $taken;
	}

	/**
	 * What became of an apply that was interrupted.
	 *
	 * @param Operation          $op       The operation.
	 * @param ObjectRow          $row      The row that is in flight.
	 * @param array<string, int> $counters Counter increments, extended in place.
	 * @return array<string, mixed> The fields to change.
	 */
	private function recover_apply( Operation $op, ObjectRow $row, array &$counters ): array {
		$post_id = $row->post;

		clean_post_cache( $post_id );

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			$this->forget_entry( $post_id, $op->id );

			return array(
				'state' => ObjectRow::BLOCKED,
				'code'  => Code::NOT_FOUND,
			);
		}

		$content = (string) $post->post_content;
		$stored  = Fingerprint::of( $content );

		if ( $stored === $row->after ) {
			$journal = $this->journals->fresh( $post_id );
			$entry   = null === $journal ? null : $journal->entry( $op->id );
			$before  = null === $entry ? null : $entry['p']->revert( $content );

			// The write reached the database; the announcement of the save and the refresh of the link graph may not have. They are made once more, so that caches, revisions, the
			// modification record and the link graph agree with the stored body.
			if ( null !== $before ) {
				$this->writer->announce( $post_id, $before );
			}

			$this->refresh_graph( $post_id, $counters );

			return array(
				'state' => ObjectRow::APPLIED,
				'code'  => Code::RECOVERED,
			);
		}

		// The stored body is not the written one, so nothing of this change is in the post: the promise of its journal entry is taken back.
		$this->forget_entry( $post_id, $op->id );

		if ( $stored === $row->before ) {
			return Operation::APPLYING === $op->status ? array( 'state' => ObjectRow::PENDING ) : array(
				'state' => ObjectRow::SKIPPED,
				'code'  => Code::CANCELLED,
			);
		}

		return array(
			'state' => ObjectRow::CONFLICT,
			'code'  => Code::CONTENT_CHANGED,
		);
	}

	/**
	 * What became of a rollback that was interrupted.
	 *
	 * @param Operation          $op       The operation.
	 * @param ObjectRow          $row      The row whose rollback is in flight.
	 * @param array<string, int> $counters Counter increments, extended in place.
	 * @return array<string, mixed> The fields to change.
	 */
	private function recover_undo( Operation $op, ObjectRow $row, array &$counters ): array {
		$post_id = $row->post;

		clean_post_cache( $post_id );

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return array(
				'undo'      => ObjectRow::UNDO_FAILED,
				'undo_code' => Code::NOT_FOUND,
			);
		}

		$content = (string) $post->post_content;
		$stored  = Fingerprint::of( $content );

		if ( $stored === $row->before ) {
			$journal = $this->journals->fresh( $post_id );
			$entry   = null === $journal ? null : $journal->entry( $op->id );
			$after   = null === $entry ? null : $entry['p']->apply( $content );

			// The take-back reached the database; its announcement and the refresh of the link graph may not have.
			if ( null !== $after ) {
				$this->writer->announce( $post_id, $after );
			}

			$this->forget_entry( $post_id, $op->id );
			$this->refresh_graph( $post_id, $counters );

			return array(
				'undo'      => ObjectRow::UNDO_DONE,
				'undo_code' => Code::RECOVERED,
			);
		}

		if ( $stored === $row->after ) {
			return array( 'undo' => ObjectRow::UNDO_NONE );
		}

		return array(
			'undo'      => ObjectRow::UNDO_CONFLICT,
			'undo_code' => Code::UNDO_CONFLICT,
		);
	}

	/**
	 * Takes the journal entry of an operation off a post (when it has one).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $op_id   The operation.
	 */
	private function forget_entry( int $post_id, string $op_id ): void {
		$this->journals->update(
			$post_id,
			static fn ( Journal $journal ): ?Journal => null === $journal->entry( $op_id ) ? null : $journal->without( $op_id )
		);
	}

	/**
	 * Takes the journal entry of an operation off a post after a write that did not happen, but only while the row of the post still carries the claim of the batch that
	 * stored it: a row that was taken over (the claim replaced by a recovery or a newer batch) is theirs, and a batch that wakes up late must not remove an entry that the
	 * newer batch stored for its own write. The check and the removal are two steps; to be wrong, a recovery and a whole newer batch would have to run in between.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $op_id   The operation.
	 * @param string $claim   The claim of the batch that stored the entry.
	 * @param string $after   The fingerprint of the body the change makes.
	 */
	private function forget_held( int $post_id, string $op_id, string $claim, string $after ): void {
		$op  = $this->fresh( $op_id );
		$row = null === $op ? null : $op->find( $post_id );

		if ( null === $row || '' === $claim || $row->claim !== $claim ) {
			return;
		}

		$this->forget_unwritten( $post_id, $op_id, $after );
	}

	/**
	 * Takes the journal entry of an operation off a post after a write that did not happen, unless the stored body already is the written one: two writers of the same change
	 * (a batch that outlived its lock and the batch that replaced it) share one entry, and the one whose statement lost must not remove what the one that won needs. The entry goes only
	 * when the stored body was READ and is not the written one; a post that can not be read (it is gone, or the database did not answer: get_post() does not tell which) leaves the entry
	 * where it is, because whether a write landed is then not known and the entry is what a rollback would need.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $op_id   The operation.
	 * @param string $after   The fingerprint of the body the change makes.
	 */
	private function forget_unwritten( int $post_id, string $op_id, string $after ): void {
		clean_post_cache( $post_id );

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post || Fingerprint::of( (string) $post->post_content ) === $after ) {
			return;
		}

		$this->forget_entry( $post_id, $op_id );
	}

	/**
	 * Lets the link graph see the post as it is now. Best effort, under the lock the batch already holds; a failure is only counted.
	 *
	 * @param int                $post_id  Post ID.
	 * @param array<string, int> $counters Counter increments, extended in place.
	 */
	private function refresh_graph( int $post_id, array &$counters ): void {
		try {
			$outcome = $this->links->scan_id( $post_id );

			if ( LinkOutcome::FAILED === $outcome->status || LinkOutcome::BLOCKED === $outcome->status ) {
				$counters['graph_failed'] = ( $counters['graph_failed'] ?? 0 ) + 1;
			}
		} catch ( Throwable ) {
			$counters['graph_failed'] = ( $counters['graph_failed'] ?? 0 ) + 1;
		}
	}

	/**
	 * The fields of an apply outcome, counted.
	 *
	 * @param string             $state    One of the ObjectRow states.
	 * @param string             $code     A Code word.
	 * @param array<string, int> $counters Counter increments, extended in place.
	 * @return array<string, mixed>
	 */
	private function outcome( string $state, string $code, array &$counters ): array {
		$counters[ $state ] = ( $counters[ $state ] ?? 0 ) + 1;

		return array(
			'state' => $state,
			'code'  => $code,
		);
	}

	/**
	 * The fields of a rollback outcome, counted.
	 *
	 * @param string             $undo     One of the ObjectRow undo states.
	 * @param string             $code     A Code word.
	 * @param array<string, int> $counters Counter increments, extended in place.
	 * @return array<string, mixed>
	 */
	private function undo_outcome( string $undo, string $code, array &$counters ): array {
		$name              = ObjectRow::UNDO_DONE === $undo ? 'undone' : ( ObjectRow::UNDO_CONFLICT === $undo ? 'undo_conflict' : 'undo_failed' );
		$counters[ $name ] = ( $counters[ $name ] ?? 0 ) + 1;

		return array(
			'undo'      => $undo,
			'undo_code' => $code,
		);
	}
}
