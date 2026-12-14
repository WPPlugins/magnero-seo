<?php
/**
 * The engine of the portability family: bounded, journalled, resumable and reversible operations.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\LinkEditing\Claim;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Infrastructure\Queue\Clock;
use Throwable;

/**
 * One engine for every kind of operation (a provider import, a redirect import, a CSV import, a bulk edit, a settings import). It knows the life of an
 * operation, not the targets: what a target is, how it is read and how it is written compare-and-swap is the job of its Target.
 *
 * The life of an operation, and the promise of each step:
 *
 *  - PREVIEW. create() stores a bounded plan (at most 100 items, at most 256 KiB with every before and after value) in a free slot, or refuses with a
 *    reason; nothing is written to any target. Planning is the caller's; the engine refuses a plan that does not fit and never cuts one to make it fit.
 *    create() refuses a plan with no item, for every caller; the only operations that have none are the SCAN-ONLY part of a bulk "set" (create_scan(): a plan that the bulk planner
 *    marked with its strict scan marker, nothing else) and the SCAN-ONLY part of a source import, a redirect import or a CSV file (create_import_scan(): a plan that ImportContinuation
 *    marked and judged, nothing else); both write nothing and are confirmed or cancelled like any preview.
 *  - APPLY. confirm() names the operation, its digest and its revision (a confirmation of another or an outdated preview is refused) and takes the run
 *    with a compare-and-swap that sets a random run token and a lease. A run works in batches of Capacity::BATCH items:
 *      1. every item of the batch is validated AGAINST ITS TARGET (the values after are exactly what the schema stores, the object may be written, the
 *         person may write it) before anything is journalled; an item that fails is settled as blocked and never claimed;
 *      2. the claim: one compare-and-swap writes the intent to the journal (the items are "claimed", each with a claim token: the run and 128 random bits)
 *         and renews the lease. The journal already holds every value before and after of the item at this moment, because the plan does;
 *      3. the writes, one per item, each ONE conditional statement on the exact stored bytes that also requires the slot to still hold this run and this
 *         claim (FencedSql), or, for a target that writes through a service it does not own, a check of the lease right before the call (stated in the
 *         class comment of that target);
 *      4. the settlement: one compare-and-swap records the outcome of every item and renews the lease.
 *    A run that was cancelled or taken over writes nothing after the change of the slot is committed. A run that used up its time (RUN_BUDGET) releases
 *    its run and says PARTIAL; resume() continues it.
 *  - INTERRUPTION. A process that dies between 3 and 4 leaves the items claimed: the write may have happened. resume() takes the run over (only when
 *    the lease is over), and then, for each item claimed longer than GRACE ago, asks its target to judge it from the stored values alone: the values after
 *    are there (the write happened: it is recorded as applied), the values before are there (it did not: the item is planned again, or, in a rollback run,
 *    skipped), or the stored values say neither (a mix of the old, the new and other values, or a document that cannot be read or written safely now: the
 *    item is kept UNCERTAIN). An uncertain item is never counted as applied, never applied again (a mixed object must not have a newer value of an editor
 *    written over), keeps its before and after values in the journal and KEEPS the promise of rollback; the rollback then decides field by field from the
 *    values it reads at that time. An item claimed more recently than GRACE ago is not judged: the resume is refused as busy.
 *  - ROLLBACK. rollback() takes the run, recovers claimed items first, and takes back, item by item, exactly the fields that still hold the value this
 *    operation wrote (a field that already holds the value before needs nothing); a field that holds anything else (an editor changed it since) is left
 *    and reported. Every item ends done, partial (some fields were left), conflict, skipped (the object is gone) or failed (a technical failure, or an
 *    object the person may not write now, which a new rollback tries again).
 *  - CANCEL. A preview is dropped. A running operation is stopped with a compare-and-swap that clears the run (the fence of every later write closes);
 *    what was written stays written and can be taken back; items not yet started are skipped; items that were claimed stay claimed, so that a later
 *    rollback (or the next recovery) can judge them. Cancelling never releases.
 *  - RELEASE. gives up the rollback of a finished or cancelled operation on purpose, with ONE compare-and-swap, only while no run holds the operation (no
 *    run token and no lease, so the fence of every earlier statement is closed) and no claim is younger than GRACE. The items that promised a rollback end
 *    "released" (never counted as applied or as taken back), an item that was claimed and never judged ends uncertain, the operation ends RELEASED, and
 *    nothing of its items promises anything or is claimed any more, so its slot can be reused by the next admission (Operation::is_evictable()).
 *
 * Rights. A person is asked for the kind of operation and for the owner/administrator rule at every call (load()), and for the right on every single
 * object right BEFORE that object is written or taken back, not once for a whole batch: the first write of a batch runs the hooks of other plugins, and
 * what the person may do can change before the next one. An object the person may no longer write is settled with the reason and is never written. The
 * rights are also asked BEFORE any state of a target is read for a preview of a rollback.
 *
 * Honest limits, the same ones as in FencedSql: the in-statement fence is one condition of one statement and is not proven on the real database; the
 * writes of a target that goes through another service are fenced by one check right before the call; a run only judges an item GRACE seconds after its
 * claim; and the operation document, the targets and the announcement of a change are not one transaction: after a crash between the write and its
 * announcement the change stands and the revision recorder and the sitemap tracker did not hear about it.
 */
final class Engine {

	/**
	 * What stored() says about the slot of an identifier.
	 */
	public const STORED_FOUND      = 'found';
	public const STORED_MISSING    = 'missing';
	public const STORED_UNREADABLE = 'unreadable';
	public const STORED_FOREIGN    = 'foreign';

	/**
	 * Creates the engine.
	 *
	 * @param SlotStore    $slots   The slots.
	 * @param HistoryStore $history The history.
	 * @param Targets      $targets The targets.
	 * @param Rights       $rights  Who may do what.
	 * @param Clock        $clock   The clock.
	 * @param int          $blog    The ID of the site (blog) this engine works on.
	 * @param string       $site    The short hash of the home address of this site.
	 */
	public function __construct(
		private readonly SlotStore $slots,
		private readonly HistoryStore $history,
		private readonly Targets $targets,
		private readonly Rights $rights,
		private readonly Clock $clock,
		private readonly int $blog,
		private readonly string $site,
	) {
	}

	/**
	 * The short hash that identifies a site by its home address (12 hex digits).
	 *
	 * @param string $home The home address.
	 */
	public static function site_hash( string $home ): string {
		return substr( hash( 'sha256', $home ), 0, 12 );
	}

	/**
	 * Stores a new preview.
	 *
	 * @param string                    $kind     One of Operation::KINDS.
	 * @param string                    $provider The provider ID, empty for none.
	 * @param int                       $user     The user who asks.
	 * @param array<int, Item>          $items    The planned items (indexes 1..n, in order).
	 * @param array<string, mixed>      $request  The summary of the request.
	 * @param array<string, mixed>|null $next     The cursor of the next part, null for none.
	 *
	 * @phpstan-param list<Item> $items
	 */
	public function create( string $kind, string $provider, int $user, array $items, array $request, ?array $next ): EngineResult {
		if ( ! in_array( $kind, Operation::KINDS, true ) ) {
			return EngineResult::refused( Code::INVALID_REQUEST );
		}

		if ( ! $this->rights->may_run( $kind, $user ) ) {
			return EngineResult::refused( Code::NOT_PERMITTED );
		}

		if ( array() === $items ) {
			return EngineResult::refused( Code::NOTHING_TO_DO );
		}

		if ( count( $items ) > Capacity::OBJECTS ) {
			return EngineResult::refused( Code::CAPACITY );
		}

		foreach ( array_values( $items ) as $position => $item ) {
			if ( $item->index !== $position + 1 || $item->size() > Capacity::ITEM_BYTES ) {
				return EngineResult::refused( Code::CAPACITY );
			}
		}

		$now    = $this->clock->now();
		$blog   = $this->blog;
		$site   = $this->site;
		$stored = $this->slots->admit(
			static fn ( int $slot ): Operation => Operation::preview( Operation::new_id( $slot ), $kind, $provider, $user, $items, $now, $blog, $site, $request, $next ),
			$now
		);

		if ( SlotStore::APPLIED === $stored['status'] ) {
			return EngineResult::ok( $stored['operation'] );
		}

		return EngineResult::refused( '' === $stored['code'] ? Code::STORE_FAILED : $stored['code'] );
	}

	/**
	 * Stores the preview of a SCAN-ONLY part of a bulk "set": a bounded look at the objects of a list that found nothing to write, with no item, journalled so that the job can go on
	 * from the server after it. This is the ONE exception to "an operation has at least one item" (create() still refuses an empty plan for every caller, whatever it holds), and it
	 * is not a generic way to store an empty operation: the plan has to be exactly what the bulk planner makes of a scan (no item, a cursor, and the strict marker that
	 * BulkPlanner::scan_request() accepts: counts that add up, the summary that says the same, a cursor beyond the start, the value kept and valid), and nothing else qualifies. The
	 * operation is stored the way every preview is (Operation::preview(): its own identifier, digest, revision and expiry, in a free slot of the ledger, or the oldest slot that
	 * promises nothing, or LEDGER_FULL), owned by the person who asks, of the kind "bulk", with no provider. It writes no content and claims no object as applied: confirm() of it
	 * (the same confirmation as for any preview: identifier, digest and revision) finds nothing pending and ends it COMPLETED with no write, which is what lets the job go on from it,
	 * and cancel() drops it; no item exists, so nothing promises a rollback, a rollback and a release are refused as "nothing to do", and, like every operation that promises
	 * nothing, a finished scan can be dropped to make room for a new admission.
	 *
	 * @param int  $user The user who asks (the owner of the scan).
	 * @param Plan $plan The plan of the scan: ok, with no item, the request of the scan and its cursor.
	 */
	public function create_scan( int $user, Plan $plan ): EngineResult {
		if ( ! $this->rights->may_run( Operation::KIND_BULK, $user ) ) {
			return EngineResult::refused( Code::NOT_PERMITTED );
		}

		if ( ! $plan->is_ok() || array() !== $plan->items || null === $plan->next || null === BulkPlanner::scan_request( $plan->request, $plan->next ) ) {
			return EngineResult::refused( Code::INVALID_REQUEST );
		}

		$now     = $this->clock->now();
		$blog    = $this->blog;
		$site    = $this->site;
		$request = $plan->request;
		$next    = $plan->next;
		$stored  = $this->slots->admit(
			static fn ( int $slot ): Operation => Operation::preview( Operation::new_id( $slot ), Operation::KIND_BULK, '', $user, array(), $now, $blog, $site, $request, $next ),
			$now
		);

		if ( SlotStore::APPLIED === $stored['status'] ) {
			return EngineResult::ok( $stored['operation'] );
		}

		return EngineResult::refused( '' === $stored['code'] ? Code::STORE_FAILED : $stored['code'] );
	}

	/**
	 * Stores the preview of a SCAN-ONLY part of a source import, a redirect import or a CSV file: a bounded look at a stretch of the source that found nothing to write, with no item,
	 * journalled so that the job can go on from the server after it. Like create_scan() for a bulk "set" it is an exception to "an operation has at least one item" and not a generic way
	 * to store an empty operation: create() still refuses an empty plan for every caller, and this method accepts only the plan that ImportContinuation::scan_request() accepts for the kind
	 * and the provider it is given (the request of the family exactly as its planner writes it, the strict marker, counts that add up, a cursor beyond the start, no item), and nothing
	 * else. The operation is stored the way every preview is (Operation::preview(): its own identifier, digest, revision and expiry, in a free slot of the ledger, or the oldest slot that
	 * promises nothing, or LEDGER_FULL), owned by the person who asks, of the kind it is given, with the provider it is given. It writes no content and claims no object as applied:
	 * confirm() of it (the same confirmation as for any preview) finds nothing pending and ends it COMPLETED with no write, which is what lets the job go on from it, and cancel() drops it;
	 * no item exists, so nothing promises a rollback, and, like every operation that promises nothing, a finished scan can be dropped to make room for a new admission.
	 *
	 * @param int    $user     The user who asks (the owner of the scan).
	 * @param string $kind     Operation::KIND_IMPORT, Operation::KIND_REDIRECTS or Operation::KIND_CSV.
	 * @param string $provider The provider of the job (a source), empty for a CSV file.
	 * @param Plan   $plan     The plan of the scan: ok, with no item, the request of the scan and its cursor.
	 */
	public function create_import_scan( int $user, string $kind, string $provider, Plan $plan ): EngineResult {
		if ( ! in_array( $kind, array( Operation::KIND_IMPORT, Operation::KIND_REDIRECTS, Operation::KIND_CSV ), true ) ) {
			return EngineResult::refused( Code::INVALID_REQUEST );
		}

		if ( ! $this->rights->may_run( $kind, $user ) ) {
			return EngineResult::refused( Code::NOT_PERMITTED );
		}

		if ( ! $plan->is_ok() || array() !== $plan->items || null === $plan->next || null === ImportContinuation::scan_request( $kind, $provider, $plan->request, $plan->next ) ) {
			return EngineResult::refused( Code::INVALID_REQUEST );
		}

		$now     = $this->clock->now();
		$blog    = $this->blog;
		$site    = $this->site;
		$request = $plan->request;
		$next    = $plan->next;
		$stored  = $this->slots->admit(
			static fn ( int $slot ): Operation => Operation::preview( Operation::new_id( $slot ), $kind, $provider, $user, array(), $now, $blog, $site, $request, $next ),
			$now
		);

		if ( SlotStore::APPLIED === $stored['status'] ) {
			return EngineResult::ok( $stored['operation'] );
		}

		return EngineResult::refused( '' === $stored['code'] ? Code::STORE_FAILED : $stored['code'] );
	}

	/**
	 * Confirms exactly one preview and runs it.
	 *
	 * @param string $id       The operation id.
	 * @param string $digest   The digest of the preview the person saw.
	 * @param int    $revision The revision of the preview the person saw.
	 * @param int    $user     The user who confirms (the writes are made for this person).
	 */
	public function confirm( string $id, string $digest, int $revision, int $user ): EngineResult {
		[$op, $refusal] = $this->load( $id, $user );

		if ( null !== $refusal || null === $op ) {
			return $refusal ?? EngineResult::refused( Code::NOT_FOUND );
		}

		if ( Operation::PREVIEW !== $op->status ) {
			return EngineResult::refused( Code::WRONG_STATUS, $op );
		}

		$now = $this->clock->now();

		if ( $op->expires < $now ) {
			return EngineResult::refused( Code::PREVIEW_EXPIRED, $op );
		}

		if ( ! hash_equals( $op->digest, $digest ) || Operation::digest_of( $op->kind, $op->provider, $op->request, $op->items ) !== $op->digest ) {
			return EngineResult::refused( Code::DIGEST_MISMATCH, $op );
		}

		if ( $revision !== $op->revision ) {
			return EngineResult::refused( Code::REVISION_MISMATCH, $op );
		}

		$run   = Operation::new_run();
		$taken = $this->slots->update(
			$id,
			static function ( Operation $current ) use ( $op, $user, $run, $now ): Operation|string {
				if ( Operation::PREVIEW !== $current->status || $current->revision !== $op->revision ) {
					return Code::REVISION_MISMATCH;
				}

				return $current->changed(
					array(
						'status'  => Operation::APPLYING,
						'actor'   => $user,
						'expires' => 0,
						'run'     => $run,
						'lease'   => $now + Capacity::LEASE,
						'code'    => '',
					),
					$now
				);
			}
		);

		if ( SlotStore::APPLIED !== $taken['status'] ) {
			return EngineResult::refused( '' === $taken['code'] ? Code::STORE_FAILED : $taken['code'], $taken['operation'] );
		}

		return $this->run_apply( $id, $run, $user );
	}

	/**
	 * Continues an apply or a rollback whose run stopped (it used up its time, it was interrupted, or its lease is over).
	 *
	 * @param string $id   The operation id.
	 * @param int    $user The user who resumes (the writes are made for this person from now on).
	 */
	public function resume( string $id, int $user ): EngineResult {
		[$op, $refusal] = $this->load( $id, $user );

		if ( null !== $refusal || null === $op ) {
			return $refusal ?? EngineResult::refused( Code::NOT_FOUND );
		}

		if ( Operation::APPLYING !== $op->status && Operation::ROLLING_BACK !== $op->status ) {
			return EngineResult::refused( Code::WRONG_STATUS, $op );
		}

		$taken = $this->take_over( $id, $user, array( $op->status ), $op->status, Operation::APPLYING === $op->status );

		if ( null === $taken['run'] ) {
			return EngineResult::refused( $taken['code'], $taken['operation'] ?? $op );
		}

		return $this->continue_run( $id, $taken['run'], $user, $op->status );
	}

	/**
	 * Takes back what a finished (or cancelled) operation wrote.
	 *
	 * @param string $id   The operation id.
	 * @param int    $user The user who rolls back (the writes are made for this person).
	 */
	public function rollback( string $id, int $user ): EngineResult {
		[$op, $refusal] = $this->load( $id, $user );

		if ( null !== $refusal || null === $op ) {
			return $refusal ?? EngineResult::refused( Code::NOT_FOUND );
		}

		if ( ! in_array( $op->status, array( Operation::COMPLETED, Operation::CANCELLED, Operation::ROLLING_BACK ), true ) ) {
			return EngineResult::refused( Code::WRONG_STATUS, $op );
		}

		if ( 0 === $op->promised() && ! $op->has_claimed() ) {
			return EngineResult::refused( Code::NOTHING_TO_DO, $op );
		}

		$taken = $this->take_over( $id, $user, array( Operation::COMPLETED, Operation::CANCELLED, Operation::ROLLING_BACK ), Operation::ROLLING_BACK, false );

		if ( null === $taken['run'] ) {
			return EngineResult::refused( $taken['code'], $taken['operation'] ?? $op );
		}

		return $this->continue_run( $id, $taken['run'], $user, Operation::ROLLING_BACK );
	}

	/**
	 * Stops an operation: a preview is dropped, a run is stopped (what it wrote stays written and can be taken back).
	 *
	 * @param string $id   The operation id.
	 * @param int    $user The user who cancels.
	 */
	public function cancel( string $id, int $user ): EngineResult {
		[$op, $refusal] = $this->load( $id, $user );

		if ( null !== $refusal || null === $op ) {
			return $refusal ?? EngineResult::refused( Code::NOT_FOUND );
		}

		if ( Operation::PREVIEW === $op->status ) {
			$text = $op->to_document();

			if ( null !== $text && $this->slots->drop( $id, $text ) ) {
				return EngineResult::ok( null );
			}

			return EngineResult::refused( Code::REVISION_MISMATCH, $op );
		}

		if ( ! $op->is_running() ) {
			return EngineResult::refused( Code::WRONG_STATUS, $op );
		}

		$now     = $this->clock->now();
		$stopped = $this->slots->update(
			$id,
			static function ( Operation $current ) use ( $now ): Operation|string {
				if ( ! $current->is_running() ) {
					return Code::WRONG_STATUS;
				}

				$items = array();

				foreach ( $current->items as $item ) {
					if ( Operation::APPLYING === $current->status && Item::PENDING === $item->state ) {
						$items[] = $item->settled( Item::SKIPPED, Code::CANCELLED, 0, '', $now );
					}
				}

				return $current->with_items(
					$items,
					$now,
					array(
						'status' => Operation::CANCELLED,
						'run'    => '',
						'lease'  => 0,
						'code'   => Code::CANCELLED,
					)
				);
			}
		);

		if ( SlotStore::APPLIED !== $stopped['status'] ) {
			return EngineResult::refused( '' === $stopped['code'] ? Code::STORE_FAILED : $stopped['code'], $stopped['operation'] );
		}

		return EngineResult::ok( $stopped['operation'] )->with_history( $this->record( $stopped['operation'] ) );
	}

	/**
	 * Gives up the rollback of a finished or cancelled operation on purpose, with ONE compare-and-swap (see the class comment). Refused while a run holds
	 * the operation, while a claim is younger than the grace (a write of an earlier run may still be executing: the same rule as a recovery), and when
	 * there is nothing to give up. The history entry that records it may fail without undoing the release: the answer says so (EngineResult::$history).
	 *
	 * @param string $id   The operation id.
	 * @param int    $user The user who releases.
	 */
	public function release( string $id, int $user ): EngineResult {
		[$op, $refusal] = $this->load( $id, $user );

		if ( null !== $refusal || null === $op ) {
			return $refusal ?? EngineResult::refused( Code::NOT_FOUND );
		}

		if ( ! in_array( $op->status, array( Operation::COMPLETED, Operation::CANCELLED ), true ) ) {
			return EngineResult::refused( Code::WRONG_STATUS, $op );
		}

		$now      = $this->clock->now();
		$released = $this->slots->update(
			$id,
			static function ( Operation $current ) use ( $now ): Operation|string {
				if ( ! in_array( $current->status, array( Operation::COMPLETED, Operation::CANCELLED ), true ) ) {
					return Code::WRONG_STATUS;
				}

				// The fence is closed: a finished or cancelled operation has no run token and no lease, so the statement of no earlier run can match the slot any more.
				if ( '' !== $current->run || $current->is_leased( $now ) ) {
					return Code::BUSY;
				}

				$items = array();

				foreach ( $current->items as $item ) {
					if ( ! $item->promises_rollback() ) {
						continue;
					}

					// A claim that is younger than the grace may belong to a statement that is still executing: it is judged by a recovery, not dropped here.
					if ( ( Item::CLAIMED === $item->state || Item::UNDO_CLAIMED === $item->undo ) && $now - $item->at < Capacity::GRACE ) {
						return Code::CLAIM_TOO_RECENT;
					}

					$items[] = $item->released( $now );
				}

				if ( array() === $items ) {
					return Code::NOTHING_TO_DO;
				}

				return $current->with_items(
					$items,
					$now,
					array(
						'status' => Operation::RELEASED,
						'code'   => Code::RELEASED,
					)
				);
			}
		);

		if ( SlotStore::APPLIED !== $released['status'] ) {
			return EngineResult::refused( '' === $released['code'] ? Code::STORE_FAILED : $released['code'], $released['operation'] );
		}

		return EngineResult::ok( $released['operation'] )->with_history( $this->record( $released['operation'] ) );
	}

	/**
	 * One operation as it is stored, for a person who may see it.
	 *
	 * @param string $id   The operation id.
	 * @param int    $user The user who asks.
	 */
	public function find( string $id, int $user ): EngineResult {
		[$op, $refusal] = $this->load( $id, $user );

		if ( null !== $refusal || null === $op ) {
			return $refusal ?? EngineResult::refused( Code::NOT_FOUND );
		}

		return EngineResult::ok( $op );
	}

	/**
	 * One operation exactly as its slot keeps it, with NO right asked and nothing filtered: what a caller that already holds the identifier of an operation (the AI applier: the draft that was claimed names it) needs to
	 * say what became of that operation, which is a different question from whether a person may see it. The state is "found" (the slot holds exactly this operation, of this site), "missing" (no such operation: the
	 * slot is empty or holds another one, so it was dropped or never existed), "unreadable" (the slot holds a document this build cannot read: a newer version or a damaged one) or "foreign" (it belongs to another site).
	 * A caller never reads "missing" as "nothing was written": a dropped operation proves nothing. It writes nothing.
	 *
	 * @param string $id The operation id.
	 * @return array{state: string, operation: Operation|null}
	 */
	public function stored( string $id ): array {
		$read = $this->slots->read( $id );

		if ( Document::ABSENT === $read['state'] ) {
			return array(
				'state'     => self::STORED_MISSING,
				'operation' => null,
			);
		}

		$op = $read['operation'];

		if ( null === $op ) {
			return array(
				'state'     => self::STORED_UNREADABLE,
				'operation' => null,
			);
		}

		if ( $op->blog !== $this->blog || $op->site !== $this->site ) {
			return array(
				'state'     => self::STORED_FOREIGN,
				'operation' => null,
			);
		}

		return array(
			'state'     => self::STORED_FOUND,
			'operation' => $op,
		);
	}

	/**
	 * Drops a preview that nobody confirmed, for the person it belongs to (or an administrator): ONLY while the slot still holds exactly the stored text of that preview, so a preview that was confirmed in the meantime (its
	 * text changed) or that is not a preview at all is left as it is. Unlike cancel() it never stops a run: a status other than "preview" is never touched.
	 *
	 * @param string $id   The operation id.
	 * @param int    $user The user who asks.
	 * @return bool Whether the preview was dropped.
	 */
	public function discard_preview( string $id, int $user ): bool {
		[$op, $refusal] = $this->load( $id, $user );

		if ( null !== $refusal || null === $op || Operation::PREVIEW !== $op->status ) {
			return false;
		}

		$text = $op->to_document();

		return null !== $text && $this->slots->drop( $id, $text );
	}

	/**
	 * The operations a person may see (their own; an administrator sees all), newest first, of this site only.
	 *
	 * @param int $user The user who asks.
	 * @return list<Operation>
	 */
	public function operations( int $user ): array {
		$list = array();

		foreach ( $this->slots->operations() as $op ) {
			if ( $op->blog === $this->blog && $op->site === $this->site && $this->rights->may_manage( $op->owner, $user ) && $this->rights->may_run( $op->kind, $user ) ) {
				$list[] = $op;
			}
		}

		// The rows that were collected first were judged before the checks of the rows after them ran (the hooks of other plugins run in every check): the right is asked
		// once more for every collected row, and the list is only what still passes. The projection (OperationView) asks it a last time and fails closed. These are
		// separate questions asked one after the other, not one atomic decision.
		return array_values( array_filter( $list, fn ( Operation $op ): bool => $this->rights->may_manage( $op->owner, $user ) && $this->rights->may_run( $op->kind, $user ) ) );
	}

	/**
	 * What a rollback would do right now, item by item, without changing anything: for every item that promises a rollback, the fields that would go back
	 * ("restore"), the ones that already hold the value before ("already"), and the ones that an editor changed since ("conflict"). The right of the person on
	 * the very object is asked BEFORE anything of its target is read: an object the person may not write now is not read and not listed, it is counted in
	 * "hidden" (nothing of it, no ID, no field, no state, is named); an object that no longer exists is listed as "gone" without a read. What the answer
	 * names for an item is its index, its state, a code word and the names of its fields, never a value. The right on the object is asked AGAIN after the read of its
	 * target, and the right on the operation itself after the last item: a person who lost either meanwhile gets nothing of what was read (the object is counted in
	 * "hidden", or the whole answer is a refusal without the operation). The facade projection (OperationView) filters the listed items against the exact operation
	 * and asks the rights a last time.
	 *
	 * @param string $id   The operation id.
	 * @param int    $user The user who asks.
	 * @return array{status: string, code: string, operation: Operation|null, hidden: int, items: list<array{index: int, state: string, code: string, fields: list<array{field: string, result: string}>}>}
	 */
	public function rollback_preview( string $id, int $user ): array {
		[$op, $refusal] = $this->load( $id, $user );

		if ( null !== $refusal || null === $op ) {
			return array(
				'status'    => EngineResult::REFUSED,
				'code'      => null === $refusal ? Code::NOT_FOUND : $refusal->code,
				'operation' => null,
				'hidden'    => 0,
				'items'     => array(),
			);
		}

		$items  = array();
		$hidden = 0;

		foreach ( $op->items as $item ) {
			if ( ! $item->promises_rollback() ) {
				continue;
			}

			$problem = $this->rights->refusal( $item, $user );

			if ( Code::OBJECT_MISSING === $problem ) {
				$items[] = array(
					'index'  => $item->index,
					'state'  => 'gone',
					'code'   => Code::OBJECT_MISSING,
					'fields' => array(),
				);

				continue;
			}

			if ( '' !== $problem ) {
				++$hidden;

				continue;
			}

			$target = $this->targets->for_item( $op, $item, true );
			$view   = array(
				'index'  => $item->index,
				'state'  => 'restore',
				'code'   => '',
				'fields' => array(),
			);

			if ( null === $target ) {
				$view['state'] = 'blocked';
				$view['code']  = Code::UNAVAILABLE;
				$items[]       = $view;

				continue;
			}

			$snapshot = $target->snapshot( $item );

			// The right is asked AGAIN after the read of the target (the read runs the hooks of other plugins, and what a person may do can change meanwhile): nothing of
			// what was read is published for an object the person may not write any more (it is counted in "hidden"), and an object that is gone meanwhile is listed as gone.
			$problem = $this->rights->refusal( $item, $user );

			if ( Code::OBJECT_MISSING === $problem ) {
				$items[] = array(
					'index'  => $item->index,
					'state'  => 'gone',
					'code'   => Code::OBJECT_MISSING,
					'fields' => array(),
				);

				continue;
			}

			if ( '' !== $problem ) {
				++$hidden;

				continue;
			}

			if ( 'ok' !== $snapshot['status'] ) {
				$view['state'] = 'blocked';
				$view['code']  = $snapshot['code'];
				$items[]       = $view;

				continue;
			}

			$restore  = 0;
			$conflict = 0;

			foreach ( $item->fields as $field ) {
				if ( ! $field->changes() ) {
					continue;
				}

				$current = $snapshot['values'][ $field->field ] ?? null;
				$result  = match ( true ) {
					FieldChange::UNDO_RESTORED === $field->undo => 'already',
					Canon::same( $current, $field->after ) => 'restore',
					Canon::same( $current, $field->before ) => 'already',
					default => 'conflict',
				};

				if ( 'restore' === $result ) {
					++$restore;
				} elseif ( 'conflict' === $result ) {
					++$conflict;
				}

				$view['fields'][] = array(
					'field'  => $field->field,
					'result' => $result,
				);
			}

			if ( $conflict > 0 ) {
				$view['state'] = $restore > 0 ? 'partial' : 'conflict';
				$view['code']  = Code::FIELD_CONFLICT;
			} elseif ( 0 === $restore ) {
				$view['state'] = 'already';
			}

			if ( Item::UNCERTAIN === $item->state && '' === $view['code'] ) {
				$view['code'] = Code::AMBIGUOUS;
			}

			$items[] = $view;
		}

		// The right on the operation itself is asked once more after every read above: a person who lost it meanwhile gets a refusal and nothing of the operation or of what
		// was read (the projection asks it a last time, see OperationView). Separate questions asked one after the other, not one atomic decision.
		if ( ! $this->rights->may_manage( $op->owner, $user ) || ! $this->rights->may_run( $op->kind, $user ) ) {
			return array(
				'status'    => EngineResult::REFUSED,
				'code'      => Code::NOT_PERMITTED,
				'operation' => null,
				'hidden'    => 0,
				'items'     => array(),
			);
		}

		return array(
			'status'    => EngineResult::OK,
			'code'      => '',
			'operation' => $op,
			'hidden'    => $hidden,
			'items'     => $items,
		);
	}

	/**
	 * Reads an operation and checks that it is on this site and that the person may act on it.
	 *
	 * @param string $id   The operation id.
	 * @param int    $user The user who asks.
	 * @return array{0: Operation|null, 1: EngineResult|null} The operation, or a refusal.
	 */
	private function load( string $id, int $user ): array {
		if ( null === Operation::slot_of( $id ) ) {
			return array( null, EngineResult::refused( Code::NOT_FOUND ) );
		}

		$read = $this->slots->read( $id );

		if ( Document::ABSENT === $read['state'] ) {
			return array( null, EngineResult::refused( Code::NOT_FOUND ) );
		}

		$op = $read['operation'];

		if ( null === $op ) {
			return array( null, EngineResult::refused( Code::LEDGER_BLOCKED ) );
		}

		if ( $op->blog !== $this->blog || $op->site !== $this->site ) {
			return array( null, EngineResult::refused( Code::WRONG_BLOG ) );
		}

		if ( ! $this->rights->may_manage( $op->owner, $user ) || ! $this->rights->may_run( $op->kind, $user ) ) {
			return array( null, EngineResult::refused( Code::NOT_PERMITTED ) );
		}

		return array( $op, null );
	}

	/**
	 * Takes the run of an operation whose run stopped, with a compare-and-swap that sets a new run token and a lease, only while no live lease holds it.
	 *
	 * @param string             $id           The operation id.
	 * @param int                $user         The user the writes are made for from now on.
	 * @param array<int, string> $from         The statuses the operation may be taken over from.
	 * @param string             $to           The status of the run (applying or rolling back).
	 * @param bool               $retry_failed Whether the items that failed for a technical reason are planned again (an apply, not a rollback).
	 * @return array{run: string|null, code: string, operation: Operation|null}
	 *
	 * @phpstan-param list<string> $from
	 */
	private function take_over( string $id, int $user, array $from, string $to, bool $retry_failed ): array {
		$run   = Operation::new_run();
		$now   = $this->clock->now();
		$taken = $this->slots->update(
			$id,
			static function ( Operation $current ) use ( $from, $to, $user, $run, $now, $retry_failed ): Operation|string {
				if ( ! in_array( $current->status, $from, true ) ) {
					return Code::WRONG_STATUS;
				}

				if ( $current->is_leased( $now ) ) {
					return Code::BUSY;
				}

				$items = array();

				if ( $retry_failed ) {
					foreach ( $current->items as $item ) {
						if ( Item::FAILED === $item->state ) {
							$items[] = $item->settled( Item::PENDING, '', 0, '', $now );
						}
					}
				}

				return $current->with_items(
					$items,
					$now,
					array(
						'status'  => $to,
						'actor'   => $user,
						'expires' => 0,
						'run'     => $run,
						'lease'   => $now + Capacity::LEASE,
						'code'    => '',
					)
				);
			}
		);

		if ( SlotStore::APPLIED !== $taken['status'] ) {
			return array(
				'run'       => null,
				'code'      => '' === $taken['code'] ? Code::STORE_FAILED : $taken['code'],
				'operation' => $taken['operation'],
			);
		}

		return array(
			'run'       => $run,
			'code'      => '',
			'operation' => $taken['operation'],
		);
	}

	/**
	 * Recovers what the run before this one left claimed, and goes on with the apply or the rollback.
	 *
	 * @param string $id     The operation id.
	 * @param string $run    The run token of this run.
	 * @param int    $user   The user the writes are made for.
	 * @param string $status Operation::APPLYING or Operation::ROLLING_BACK.
	 */
	private function continue_run( string $id, string $run, int $user, string $status ): EngineResult {
		$stopped = $this->recover( $id, $run, $status );

		if ( null !== $stopped ) {
			return $stopped;
		}

		return Operation::APPLYING === $status ? $this->run_apply( $id, $run, $user ) : $this->run_rollback( $id, $run, $user );
	}

	/**
	 * Judges the items that an earlier run claimed and never settled, from the stored values alone; the items claimed for a rollback are simply planned
	 * again (a rollback decides field by field from the stored values, so doing it twice is safe).
	 *
	 * What a judgement settles an apply-claimed item in (nothing is ever resolved by a guess, and nothing is written here):
	 *  - the values after are there: APPLIED (recovered written), with the row and its hash;
	 *  - the values before are there: PENDING (planned again) in an apply, SKIPPED in a rollback (it was never written: there is nothing to take back);
	 *  - the stored values say neither (a mix of old, new and other values), or the item cannot be judged because its document cannot be read or written
	 *    safely now (a block, a failed read, a target that is not wired): UNCERTAIN, with the reason word. The item keeps its before and after values and
	 *    the promise of rollback, is never counted as applied, and is never applied again;
	 *  - the judgement itself failed for a technical reason: the item stays claimed and the next resume looks again.
	 *
	 * @param string $id     The operation id.
	 * @param string $run    The run token of the run that holds the operation.
	 * @param string $status Operation::APPLYING or Operation::ROLLING_BACK (the status of this run).
	 * @return EngineResult|null A result when the run must stop (an item was claimed too recently to judge, or nothing could be stored), null to go on.
	 */
	private function recover( string $id, string $run, string $status ): ?EngineResult {
		$read = $this->slots->read( $id );
		$op   = $read['operation'];
		$stop = $this->still_mine( $op, $run );

		if ( null === $op || '' !== $stop ) {
			return EngineResult::failed( '' === $stop ? Code::NOT_FOUND : $stop, $op );
		}

		if ( ! $op->has_claimed() ) {
			return null;
		}

		$now     = $this->clock->now();
		$rolling = Operation::ROLLING_BACK === $status;
		$specs   = array();

		foreach ( $op->items as $item ) {
			$apply_claimed = Item::CLAIMED === $item->state;
			$undo_claimed  = Item::UNDO_CLAIMED === $item->undo;

			if ( ! $apply_claimed && ! $undo_claimed ) {
				continue;
			}

			// A batch that claimed this item may still be inside its write statement: it is only judged once the lease it held and a margin have passed.
			if ( $now - $item->at < Capacity::GRACE ) {
				$this->release_run( $id, $run );

				return EngineResult::refused( Code::BUSY, $this->slots->read( $id )['operation'] );
			}

			if ( $undo_claimed ) {
				$specs[ $item->index ] = array( 'undo', '', 0, '' );

				continue;
			}

			$target = $this->targets->for_item( $op, $item, false );

			if ( null === $target ) {
				$specs[ $item->index ] = array( Item::UNCERTAIN, Code::UNAVAILABLE, 0, '' );

				continue;
			}

			try {
				$judged = $target->recover( $item );
			} catch ( Throwable ) {
				$judged = WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED );
			}

			$specs[ $item->index ] = match ( $judged->status ) {
				WriteResult::WRITTEN => array( Item::APPLIED, Code::RECOVERED_WRITTEN, $judged->ref, $judged->row_hash ),
				WriteResult::NOT_WRITTEN => array( $rolling ? Item::SKIPPED : Item::PENDING, Code::RECOVERED_UNDONE, 0, '' ),
				WriteResult::AMBIGUOUS => array( Item::UNCERTAIN, Code::AMBIGUOUS, 0, '' ),
				WriteResult::BLOCKED => array( Item::UNCERTAIN, '' === $judged->code ? Code::BLOCKED_DOCUMENT : $judged->code, 0, '' ),
				default => array( Item::CLAIMED, Code::WRITE_FAILED, 0, '' ),
			};
		}

		$settled = $this->slots->update(
			$id,
			static function ( Operation $current ) use ( $run, $specs, $now ): Operation|string {
				if ( $run !== $current->run ) {
					return Code::LOST_LEASE;
				}

				$items = array();

				foreach ( $specs as $index => $spec ) {
					$item = $current->item( $index );

					if ( null === $item ) {
						return Code::WRONG_STATUS;
					}

					if ( 'undo' === $spec[0] ) {
						$items[] = $item->with(
							array(
								'claim' => '',
								'undo'  => Item::UNDO_NONE,
								'at'    => $now,
							)
						);
					} elseif ( Item::CLAIMED === $spec[0] ) {
						// The judgement failed for a technical reason: the item stays claimed and the next resume looks again.
						continue;
					} else {
						$items[] = $item->settled( $spec[0], $spec[1], $spec[2], $spec[3], $now );
					}
				}

				return $current->with_items( $items, $now, array( 'lease' => $now + Capacity::LEASE ) );
			}
		);

		if ( SlotStore::APPLIED !== $settled['status'] && SlotStore::UNCHANGED !== $settled['status'] ) {
			return EngineResult::failed( '' === $settled['code'] ? Code::STORE_FAILED : $settled['code'], $settled['operation'] );
		}

		$left = $settled['operation'];

		if ( null !== $left && $left->has_claimed() ) {
			$this->release_run( $id, $run );

			return EngineResult::failed( Code::STORE_FAILED, $left );
		}

		return null;
	}

	/**
	 * The apply loop of one run: validate, claim, write, settle, in batches, until nothing is pending or the time of the run is used up.
	 *
	 * @param string $id   The operation id.
	 * @param string $run  The run token of this run.
	 * @param int    $user The user the writes are made for.
	 */
	private function run_apply( string $id, string $run, int $user ): EngineResult {
		$started = $this->clock->micro();
		$events  = 0;
		$tried   = array();

		while ( true ) {
			$op   = $this->slots->read( $id )['operation'];
			$stop = $this->still_mine( $op, $run );

			if ( null === $op || '' !== $stop ) {
				return EngineResult::failed( '' === $stop ? Code::NOT_FOUND : $stop, $op, $events );
			}

			$batch   = array();
			$objects = array();

			foreach ( $op->items as $item ) {
				if ( Item::PENDING === $item->state ) {
					// An AI dependency must see the preceding write's durable settlement, never another live claim in this batch.
					$object = $item->object_type . ':' . $item->object_id;
					if ( Operation::KIND_AI === $op->kind && isset( $objects[ $object ] ) ) {
						continue;
					}
					$objects[ $object ] = true;
					if ( ! isset( $tried[ $item->index ] ) ) {
						$batch[] = $item->index;
					}
				}

				if ( count( $batch ) >= Capacity::BATCH ) {
					break;
				}
			}

			if ( array() === $batch ) {
				if ( $op->has_pending() ) {
					// Items went back to pending inside this run (the lease ran out before their write): the next resume takes them.
					$this->release_run( $id, $run );

					return EngineResult::partial( $this->slots->read( $id )['operation'], $events );
				}

				return $this->finish_apply( $id, $run, $events );
			}

			if ( $this->clock->micro() - $started > Capacity::RUN_BUDGET ) {
				$this->release_run( $id, $run );

				return EngineResult::partial( $this->slots->read( $id )['operation'], $events );
			}

			$claimed = $this->claim_batch( $op, $run, $batch, $user );

			if ( null === $claimed['operation'] ) {
				return EngineResult::failed( $claimed['code'], $this->slots->read( $id )['operation'], $events );
			}

			$specs = array();
			$halt  = '';

			foreach ( $claimed['claims'] as $index => $claim ) {
				$tried[ $index ] = true;
				$item            = $claimed['operation']->item( $index );
				$target          = null === $item ? null : $this->targets->for_item( $claimed['operation'], $item, false );

				if ( null === $item || null === $target ) {
					$specs[ $index ] = array( Item::BLOCKED, Code::UNAVAILABLE, 0, '' );

					continue;
				}

				if ( '' !== $halt ) {
					$specs[ $index ] = array( Item::PENDING, $halt, 0, '' );

					continue;
				}

				// The rights of the person are asked again right before THIS write, not once for the batch: the writes before it ran the hooks of other plugins, and
				// what the person may do can have changed. A person who may not run this kind of operation any more stops the batch (the items go back to pending,
				// so that somebody who may can resume them); an object the person may not write is blocked with the reason and never written.
				if ( ! $this->rights->may_run( $claimed['operation']->kind, $user ) ) {
					$halt            = Code::NOT_PERMITTED;
					$specs[ $index ] = array( Item::PENDING, Code::NOT_PERMITTED, 0, '' );

					continue;
				}

				$problem = $this->rights->refusal( $item, $user );

				if ( '' !== $problem ) {
					$specs[ $index ] = array( Item::BLOCKED, $problem, 0, '' );

					continue;
				}

				$fence = array(
					'option'    => (string) $this->slots->option_of( $id ),
					'operation' => $id,
					'run'       => $run,
					'claim'     => $claim,
					'index'     => $index,
					'deadline'  => $claimed['operation']->lease,
				);

				try {
					$result = $target->apply( $item, $fence );
				} catch ( Throwable ) {
					$result = WriteResult::of( WriteResult::FAILED, Code::AMBIGUOUS );
				}

				if ( WriteResult::WRITTEN === $result->status && ! $result->events ) {
					++$events;
				}

				if ( WriteResult::FENCED === $result->status || WriteResult::EXPIRED === $result->status ) {
					$halt = WriteResult::FENCED === $result->status ? Code::FENCED : Code::LEASE_EXPIRED;
				}

				$specs[ $index ] = self::apply_spec( $result );
			}

			if ( array() === $specs ) {
				continue;
			}

			$settled = $this->settle_apply( $id, $run, $specs, $claimed['claims'] );

			if ( null === $settled['operation'] ) {
				// The writes happened and the settlement did not: the items stay claimed, and the next resume judges them from the stored values.
				return EngineResult::failed( $settled['code'], $this->slots->read( $id )['operation'], $events );
			}
		}
	}

	/**
	 * Validates the items of a batch against their targets and the person, then claims them with one compare-and-swap: the intent is in the journal before
	 * the first write. An item that fails validation is settled as blocked in the same step and never claimed.
	 *
	 * @param Operation       $op    The operation as read.
	 * @param string          $run   The run token.
	 * @param array<int, int> $batch The indexes of the pending items of the batch.
	 * @param int             $user  The user the writes are made for.
	 * @return array{operation: Operation|null, claims: array<int, string>, code: string}
	 *
	 * @phpstan-param list<int> $batch
	 */
	private function claim_batch( Operation $op, string $run, array $batch, int $user ): array {
		$invalid = array();
		$claims  = array();

		foreach ( $batch as $index ) {
			$item = $op->item( $index );

			if ( null === $item ) {
				return array(
					'operation' => null,
					'claims'    => array(),
					'code'      => Code::WRONG_STATUS,
				);
			}

			$target  = $this->targets->for_item( $op, $item, false );
			$problem = null === $target ? Code::UNAVAILABLE : $this->validate( $target, $item );

			// Defence in depth: the planner leaves a blocked field out of the item and an item that is blocked as a whole out of the plan; a plan that still
			// holds either one (a journal that was not made by the planner) is never claimed, whatever its target would say.
			if ( '' === $problem && ( '' !== $item->blocking_code() || $item->has_blocked_field() ) ) {
				$problem = '' !== $item->blocking_code() ? $item->blocking_code() : Code::INVALID_VALUE;
			}

			if ( '' === $problem ) {
				$problem = $this->rights->refusal( $item, $user );
			}

			if ( '' !== $problem ) {
				$invalid[ $index ] = $problem;

				continue;
			}

			$claims[ $index ] = Claim::for_run( $run );
		}

		$now     = $this->clock->now();
		$claimed = $this->slots->update(
			$op->id,
			static function ( Operation $current ) use ( $run, $batch, $invalid, $claims, $now ): Operation|string {
				if ( Operation::APPLYING !== $current->status || $run !== $current->run ) {
					return Code::LOST_LEASE;
				}

				$items = array();

				foreach ( $batch as $index ) {
					$item = $current->item( $index );

					if ( null === $item || Item::PENDING !== $item->state ) {
						return Code::WRONG_STATUS;
					}

					$items[] = isset( $invalid[ $index ] )
						? $item->settled( Item::BLOCKED, $invalid[ $index ], 0, '', $now )
						: $item->claimed( $claims[ $index ], $now );
				}

				return $current->with_items( $items, $now, array( 'lease' => $now + Capacity::LEASE ) );
			}
		);

		if ( SlotStore::APPLIED !== $claimed['status'] ) {
			return array(
				'operation' => null,
				'claims'    => array(),
				'code'      => '' === $claimed['code'] ? Code::STORE_FAILED : $claimed['code'],
			);
		}

		return array(
			'operation' => $claimed['operation'],
			'claims'    => $claims,
			'code'      => '',
		);
	}

	/**
	 * Records the outcome of every item of a batch with one compare-and-swap and renews the lease.
	 *
	 * @param string             $id     The operation id.
	 * @param string             $run    The run token.
	 * @param array              $specs  The outcome of each claimed item: state, code, ref, row hash.
	 * @param array<int, string> $claims The claim of each claimed item.
	 * @return array{operation: Operation|null, code: string}
	 *
	 * @phpstan-param array<int, array{0: string, 1: string, 2: int, 3: string}> $specs
	 */
	private function settle_apply( string $id, string $run, array $specs, array $claims ): array {
		$now     = $this->clock->now();
		$settled = $this->slots->update(
			$id,
			static function ( Operation $current ) use ( $run, $specs, $claims, $now ): Operation|string {
				if ( Operation::APPLYING !== $current->status || $run !== $current->run ) {
					return Code::LOST_LEASE;
				}

				$items = array();

				foreach ( $specs as $index => $spec ) {
					$item = $current->item( $index );

					if ( null === $item || ( isset( $claims[ $index ] ) && $item->claim !== $claims[ $index ] ) ) {
						return Code::WRONG_STATUS;
					}

					$items[] = $item->settled( $spec[0], $spec[1], $spec[2], $spec[3], $now );
				}

				return $current->with_items( $items, $now, array( 'lease' => $now + Capacity::LEASE ) );
			}
		);

		if ( SlotStore::APPLIED !== $settled['status'] ) {
			return array(
				'operation' => null,
				'code'      => '' === $settled['code'] ? Code::STORE_FAILED : $settled['code'],
			);
		}

		return array(
			'operation' => $settled['operation'],
			'code'      => '',
		);
	}

	/**
	 * The state an apply result settles an item in.
	 *
	 * @param WriteResult $result The answer of the target.
	 * @return array{0: string, 1: string, 2: int, 3: string} State, code, ref and row hash.
	 */
	private static function apply_spec( WriteResult $result ): array {
		return match ( $result->status ) {
			WriteResult::WRITTEN => array( Item::APPLIED, $result->code, $result->ref, $result->row_hash ),
			WriteResult::UNCHANGED => array( Item::SKIPPED, Code::ALREADY_CURRENT, 0, '' ),
			WriteResult::CONFLICT => array( Item::CONFLICT, '' === $result->code ? Code::OBJECT_CONFLICT : $result->code, 0, '' ),
			WriteResult::BLOCKED => array( Item::BLOCKED, '' === $result->code ? Code::BLOCKED_DOCUMENT : $result->code, 0, '' ),
			WriteResult::FAILED => array( Code::AMBIGUOUS === $result->code ? Item::UNCERTAIN : Item::FAILED, '' === $result->code ? Code::WRITE_FAILED : $result->code, 0, '' ),
			default => array( Item::PENDING, '' === $result->code ? Code::FENCED : $result->code, 0, '' ),
		};
	}

	/**
	 * The rollback loop of one run: validate, claim, take back, settle, in batches, until nothing can be taken back or the time of the run is used up.
	 *
	 * @param string $id   The operation id.
	 * @param string $run  The run token of this run.
	 * @param int    $user The user the writes are made for.
	 */
	private function run_rollback( string $id, string $run, int $user ): EngineResult {
		$started = $this->clock->micro();
		$events  = 0;
		$tried   = array();

		while ( true ) {
			$op   = $this->slots->read( $id )['operation'];
			$stop = $this->still_mine( $op, $run );

			if ( null === $op || '' !== $stop ) {
				return EngineResult::failed( '' === $stop ? Code::NOT_FOUND : $stop, $op, $events );
			}

			$batch = array();

			foreach ( $op->items as $item ) {
				if ( $item->is_undoable() && ! isset( $tried[ $item->index ] ) ) {
					$batch[] = $item->index;
				}

				if ( count( $batch ) >= Capacity::BATCH ) {
					break;
				}
			}

			if ( array() === $batch ) {
				return $this->finish_rollback( $id, $run, $events );
			}

			if ( $this->clock->micro() - $started > Capacity::RUN_BUDGET ) {
				$this->release_run( $id, $run );

				return EngineResult::partial( $this->slots->read( $id )['operation'], $events );
			}

			$claims   = array();
			$refusals = array();

			foreach ( $batch as $index ) {
				$tried[ $index ] = true;
				$item            = $op->item( $index );
				$problem         = null === $item ? Code::WRONG_STATUS : $this->rights->refusal( $item, $user );

				if ( '' !== $problem ) {
					$refusals[ $index ] = $problem;

					continue;
				}

				$claims[ $index ] = Claim::for_run( $run );
			}

			$now     = $this->clock->now();
			$claimed = $this->slots->update(
				$id,
				static function ( Operation $current ) use ( $run, $batch, $claims, $refusals, $now ): Operation|string {
					if ( Operation::ROLLING_BACK !== $current->status || $run !== $current->run ) {
						return Code::LOST_LEASE;
					}

					$items = array();

					foreach ( $batch as $index ) {
						$item = $current->item( $index );

						if ( null === $item || ! $item->is_undoable() ) {
							return Code::WRONG_STATUS;
						}

						if ( isset( $refusals[ $index ] ) ) {
							// An object the person may not write (or that is gone) is settled without a claim: a deleted object ends the promise, any other refusal keeps it.
							$gone    = Code::OBJECT_MISSING === $refusals[ $index ];
							$items[] = $item->undo_settled( $gone ? Item::UNDO_SKIPPED : Item::UNDO_FAILED, $refusals[ $index ], $item->fields, '', $now );

							continue;
						}

						$items[] = $item->undo_claimed( $claims[ $index ], $now );
					}

					return $current->with_items( $items, $now, array( 'lease' => $now + Capacity::LEASE ) );
				}
			);

			if ( SlotStore::APPLIED !== $claimed['status'] || null === $claimed['operation'] ) {
				return EngineResult::failed( '' === $claimed['code'] ? Code::STORE_FAILED : $claimed['code'], $this->slots->read( $id )['operation'], $events );
			}

			$specs = array();
			$halt  = '';

			foreach ( $claims as $index => $claim ) {
				$item   = $claimed['operation']->item( $index );
				$target = null === $item ? null : $this->targets->for_item( $claimed['operation'], $item, true );

				if ( null === $item || null === $target ) {
					$specs[ $index ] = array( Item::UNDO_FAILED, Code::UNAVAILABLE, null === $item ? array() : $item->fields, '' );

					continue;
				}

				if ( '' !== $halt ) {
					$specs[ $index ] = array( Item::UNDO_NONE, $halt, $item->fields, '' );

					continue;
				}

				// The rights are asked again right before THIS take-back (see run_apply()): an object the person may not write now is settled with the reason and
				// keeps its promise of rollback (an object that is gone ends it), and a person who may not run this kind of operation any more stops the batch.
				if ( ! $this->rights->may_run( $claimed['operation']->kind, $user ) ) {
					$halt            = Code::NOT_PERMITTED;
					$specs[ $index ] = array( Item::UNDO_NONE, Code::NOT_PERMITTED, $item->fields, '' );

					continue;
				}

				$problem = $this->rights->refusal( $item, $user );

				if ( '' !== $problem ) {
					$specs[ $index ] = array( Code::OBJECT_MISSING === $problem ? Item::UNDO_SKIPPED : Item::UNDO_FAILED, $problem, $item->fields, '' );

					continue;
				}

				$fence = array(
					'option'    => (string) $this->slots->option_of( $id ),
					'operation' => $id,
					'run'       => $run,
					'claim'     => $claim,
					'index'     => $index,
					'deadline'  => $claimed['operation']->lease,
				);

				try {
					$result = $target->rollback( $item, $fence );
				} catch ( Throwable ) {
					$result = WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED );
				}

				if ( ( WriteResult::RESTORED === $result->status || WriteResult::PARTIAL === $result->status ) && ! $result->events ) {
					++$events;
				}

				if ( WriteResult::FENCED === $result->status || WriteResult::EXPIRED === $result->status ) {
					$halt = WriteResult::FENCED === $result->status ? Code::FENCED : Code::LEASE_EXPIRED;
				}

				$specs[ $index ] = self::undo_spec( $result, $item );
			}

			if ( array() === $specs ) {
				continue;
			}

			$settled = $this->settle_rollback( $id, $run, $specs, $claims );

			if ( null === $settled['operation'] ) {
				return EngineResult::failed( $settled['code'], $this->slots->read( $id )['operation'], $events );
			}
		}
	}

	/**
	 * Records the outcome of every item of a rollback batch with one compare-and-swap and renews the lease.
	 *
	 * @param string             $id     The operation id.
	 * @param string             $run    The run token.
	 * @param array              $specs  The outcome of each claimed item: undo state, code, fields, row hash.
	 * @param array<int, string> $claims The claim of each claimed item.
	 * @return array{operation: Operation|null, code: string}
	 *
	 * @phpstan-param array<int, array{0: string, 1: string, 2: list<FieldChange>, 3: string}> $specs
	 */
	private function settle_rollback( string $id, string $run, array $specs, array $claims ): array {
		$now     = $this->clock->now();
		$settled = $this->slots->update(
			$id,
			static function ( Operation $current ) use ( $run, $specs, $claims, $now ): Operation|string {
				if ( Operation::ROLLING_BACK !== $current->status || $run !== $current->run ) {
					return Code::LOST_LEASE;
				}

				$items = array();

				foreach ( $specs as $index => $spec ) {
					$item = $current->item( $index );

					if ( null === $item || ( isset( $claims[ $index ] ) && $item->claim !== $claims[ $index ] ) ) {
						return Code::WRONG_STATUS;
					}

					$items[] = $item->undo_settled( $spec[0], $spec[1], $spec[2], $spec[3], $now );
				}

				return $current->with_items( $items, $now, array( 'lease' => $now + Capacity::LEASE ) );
			}
		);

		if ( SlotStore::APPLIED !== $settled['status'] ) {
			return array(
				'operation' => null,
				'code'      => '' === $settled['code'] ? Code::STORE_FAILED : $settled['code'],
			);
		}

		return array(
			'operation' => $settled['operation'],
			'code'      => '',
		);
	}

	/**
	 * The undo state a rollback result settles an item in.
	 *
	 * @param WriteResult $result The answer of the target.
	 * @param Item        $item   The item.
	 * @return array{0: string, 1: string, 2: list<FieldChange>, 3: string} Undo state, code, fields, row hash.
	 */
	private static function undo_spec( WriteResult $result, Item $item ): array {
		$fields = array() === $result->fields ? $item->fields : $result->fields;

		return match ( $result->status ) {
			WriteResult::RESTORED => array( Item::UNDO_DONE, '', $fields, $result->row_hash ),
			WriteResult::UNCHANGED => array( Item::UNDO_DONE, $result->code, $fields, $result->row_hash ),
			WriteResult::PARTIAL => array( Item::UNDO_PARTIAL, Code::FIELD_CONFLICT, $fields, $result->row_hash ),
			WriteResult::CONFLICT => array( Item::UNDO_CONFLICT, Code::FIELD_CONFLICT, $fields, '' ),
			WriteResult::BLOCKED => array( Code::OBJECT_MISSING === $result->code ? Item::UNDO_SKIPPED : Item::UNDO_FAILED, '' === $result->code ? Code::BLOCKED_DOCUMENT : $result->code, $item->fields, '' ),
			WriteResult::FAILED => array( Item::UNDO_FAILED, '' === $result->code ? Code::WRITE_FAILED : $result->code, $item->fields, '' ),
			default => array( Item::UNDO_NONE, '' === $result->code ? Code::FENCED : $result->code, $item->fields, '' ),
		};
	}

	/**
	 * Ends an apply: no item is pending or claimed, so the operation is COMPLETED and its run is released.
	 *
	 * @param string $id     The operation id.
	 * @param string $run    The run token.
	 * @param int    $events Writes whose announcement did not run to the end.
	 */
	private function finish_apply( string $id, string $run, int $events ): EngineResult {
		$now      = $this->clock->now();
		$finished = $this->slots->update(
			$id,
			static function ( Operation $current ) use ( $run, $now ): Operation|string {
				if ( Operation::APPLYING !== $current->status || $run !== $current->run ) {
					return Code::LOST_LEASE;
				}

				if ( $current->has_pending() || $current->has_claimed() ) {
					return Code::BUSY;
				}

				return $current->changed(
					array(
						'status' => Operation::COMPLETED,
						'run'    => '',
						'lease'  => 0,
					),
					$now
				);
			}
		);

		if ( SlotStore::APPLIED !== $finished['status'] ) {
			return EngineResult::failed( '' === $finished['code'] ? Code::STORE_FAILED : $finished['code'], $finished['operation'], $events );
		}

		return EngineResult::ok( $finished['operation'], $events )->with_history( $this->record( $finished['operation'] ) );
	}

	/**
	 * Ends a rollback: nothing is left to take back in this run. The operation is ROLLED_BACK when no item promises a rollback any more, COMPLETED when
	 * some still do (a technical failure that a new rollback tries again).
	 *
	 * @param string $id     The operation id.
	 * @param string $run    The run token.
	 * @param int    $events Writes whose announcement did not run to the end.
	 */
	private function finish_rollback( string $id, string $run, int $events ): EngineResult {
		$now      = $this->clock->now();
		$finished = $this->slots->update(
			$id,
			static function ( Operation $current ) use ( $run, $now ): Operation|string {
				if ( Operation::ROLLING_BACK !== $current->status || $run !== $current->run ) {
					return Code::LOST_LEASE;
				}

				if ( $current->has_claimed() ) {
					return Code::BUSY;
				}

				return $current->changed(
					array(
						'status' => 0 === $current->promised() ? Operation::ROLLED_BACK : Operation::COMPLETED,
						'run'    => '',
						'lease'  => 0,
					),
					$now
				);
			}
		);

		if ( SlotStore::APPLIED !== $finished['status'] ) {
			return EngineResult::failed( '' === $finished['code'] ? Code::STORE_FAILED : $finished['code'], $finished['operation'], $events );
		}

		return EngineResult::ok( $finished['operation'], $events )->with_history( $this->record( $finished['operation'] ) );
	}

	/**
	 * Gives the run back without finishing: the run token and the lease are cleared (only while this run still holds the operation), so the next
	 * resume can take it at once.
	 *
	 * @param string $id  The operation id.
	 * @param string $run The run token.
	 */
	private function release_run( string $id, string $run ): void {
		$now = $this->clock->now();

		$this->slots->update(
			$id,
			static function ( Operation $current ) use ( $run, $now ): ?Operation {
				if ( $run !== $current->run ) {
					return null;
				}

				return $current->changed(
					array(
						'run'   => '',
						'lease' => 0,
					),
					$now
				);
			}
		);
	}

	/**
	 * Whether a run still holds the operation: the empty text when it does, else the Code word of why it does not (cancelled, or taken over).
	 *
	 * @param Operation|null $op  The operation as read.
	 * @param string         $run The run token.
	 */
	private function still_mine( ?Operation $op, string $run ): string {
		if ( null === $op ) {
			return Code::NOT_FOUND;
		}

		if ( Operation::CANCELLED === $op->status ) {
			return Code::CANCELLED;
		}

		if ( ! $op->is_running() || $run !== $op->run || $op->blog !== $this->blog || $op->site !== $this->site ) {
			return Code::LOST_LEASE;
		}

		return '';
	}

	/**
	 * Asks a target whether an item can be written, and answers a Code word for a target that throws.
	 *
	 * @param Target $target The target.
	 * @param Item   $item   The item.
	 */
	private function validate( Target $target, Item $item ): string {
		try {
			return $target->validate( $item );
		} catch ( Throwable ) {
			return Code::WRITE_FAILED;
		}
	}

	/**
	 * Records the final state of an operation in the history, best effort: a history that cannot be written never fails an operation, never undoes or
	 * repeats a write and never touches the journal, but its failure is reported (EngineResult::$history) and never passed off as recorded.
	 *
	 * @param Operation|null $operation The operation.
	 * @return bool Whether the entry is stored.
	 */
	private function record( ?Operation $operation ): bool {
		if ( null === $operation ) {
			return false;
		}

		return $this->history->record( $operation, $this->clock->now() );
	}
}
