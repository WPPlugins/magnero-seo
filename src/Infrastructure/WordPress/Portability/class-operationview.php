<?php
/**
 * What a person may see of an operation: the one projection every answer of the portability family goes through.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Portability\Bundle;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\CsvTable;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Loss;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Domain\Portability\SettingsDiff;
use MagneroSEO\Infrastructure\Queue\Clock;

/**
 * The stored operation is the RAW journal: every item holds the exact values before and after of every field it touched, and its request summary was written by a
 * planner that this class does not control (and, for an operation that was stored earlier, by an earlier build). Who may read it is not the same question as who owns the
 * operation. The owner (and an administrator) manage an operation, but the values of one post are only theirs to read while they may still edit that very post (or term, or
 * the settings, or the rules): somebody who lost that right since the preview must not read the old and new SEO text of the object through the list of their operations,
 * through the details, through the answer to a confirmation, through a refusal that carries the operation along, or through the preview of a rollback.
 *
 * So no answer of this family is ever made from an Operation directly. Every answer (a read, a preview, a success, a partial run, a refusal, a failure, a list, the check of
 * a rollback) is made here, from the raw operation and the person who asks:
 *
 *  - FINAL AUTHORITY. The right of the person on the operation itself (it is theirs to manage: the owner or an administrator; and the kind of operation is one they may run)
 *    and the right on every object are asked NOW, after the hookable reads of this class (the clock, the lookup of the objects) and after the summary of the request was
 *    prepared, and the question about the operation is the LAST hookable call before anything is copied out: what is assembled afterwards is plain data that no hook can
 *    change. A person who has lost the right on the operation by then gets an explicit refusal (a result: status "refused", code "not_permitted", no operation, nothing
 *    of its header, request, items, digest or revision; a list entry or a nested operation: the empty projection of denied()), never a healthy answer that carries the
 *    operation. These are separate questions asked one after the other, not one atomic decision: PHP cannot lock a person's rights, and a right that is taken away in
 *    the instant between the last question and the end of this method is not seen (the answer is as current as its last question, and no more is claimed);
 *  - an item the person may write is "full": its target, object, state, code, the fields with their values before and after, the losses and the source;
 *  - an item whose object no longer exists is "gone": the same words without a value (there is no object left to ask a right about, and nothing of its text is shown),
 *    only while the person still holds the right on the operation;
 *  - every other item is "hidden": nothing of it is named, not its object, not its fields, not its state. It is only counted, in "hidden", and left out of "counts" (which
 *    are made from the visible items alone).
 *
 * THE REQUEST SUMMARY is never copied: it is rebuilt from an explicit, bounded schema of the operations this family makes (import, redirects, csv, bulk, bundle, restore):
 * the words, the numbers, the cursors and the counters that the screens and the tools need (the operation, its scope, the mode, the targets, the taxonomy, the cursor, the
 * identifier of the waiting upload, the counters of the scan, the refusals counted by word). Every value is checked against its form; a key that is not in the schema is
 * dropped, whoever stored it. The PRIVATE request of a bulk "set" (the stored operation) keeps the canonical value of the field for the next part of its job, and so may the
 * request of an operation of an earlier build or an unknown key: NONE of it is ever published, "value" included, in any answer (an operation, a result, a list entry, a
 * refusal, a "continue"), and nothing is rewritten (the stored bytes and the digest are not touched, only what is shown is). What is bound to an object is shown only while
 * the person may see that object: the object of a restore and the fields it did not restore, and the lines of a bulk edit that name an object (an object the person may not
 * edit is never named, whatever the word); the settings preview (the settings that would change, with an excerpt of the value before and after) is shown only while the
 * person may see the settings item that carries those same values in full (or, for a plan that has no item, while the person holds the settings entitlement now). The
 * summary of a request that is not of a kind this build knows is empty. The part of a stored redirect CSV file (the op "redirectcsv" of the kind redirects) is shown as the identifier of its
 * upload, its plain file name, the place of the part, the size of the file and of what the file lost, the physical lines of the records it took (at most 100, each beyond the one before, or
 * none when the list is not exactly that) and its counters (rules, planned, unchanged, unchecked, skipped, losses by word; there is no "rows" counter): never a rule definition, a document,
 * an option name, a path or the request itself. A terminal part with nothing to write is projected the same way by plan() and is neither continuable nor stored.
 *
 *  - PLAN RESULTS. A plan that was refused, or that has nothing to store but a cursor, is not an operation and has no identity, digest or revision (nothing is stored for it);
 *    plan() rebuilds its request and its cursor with the SAME schema, for the kind, the provider, the person and the items of the plan, and asks the right to run the kind
 *    before and after. A plan without items proves no access to any object: what is bound to an object (the object of a restore, the settings preview of a person without
 *    the settings entitlement) is left out, and a line that names an object is shown only when the right on that very object is held now.
 *
 * THE NEXT PART. "next" is the cursor (numbers only). "can.next" and "proceed" tell whether the NEXT part of a bulk "set" can be previewed from this operation now (it is of that
 * kind, finished, has a cursor, and what it stored is adequate: BulkPlanner::continuation()), the fixed word of BulkPlanner::REASONS why not, and how many objects the next part would
 * leave behind unresolved, in two separate numbers that are added once: "proceed.items", the items the person may see that were not written (a conflict, a block, a failure, an
 * uncertain write, a skipped object, or one that is still pending or claimed), and "proceed.refused", the objects that were looked at and refused when the part was planned (an ordinary
 * part and a SCAN-ONLY one alike; they are never items and the next part never looks at them again), and "proceed.unresolved", their sum: continuing past either needs an acknowledgment.
 * The refused number is read from the validated summary only (BulkPlanner::summary_of(): the counts of an ordinary part when its summary is exactly what the planner writes, the marker
 * of a scan-only part when it is exactly what scan_request() accepts; zero when there is none, and then "proceed.reason" says why the part cannot continue). A SCAN-ONLY part (an
 * operation with no item whose request carries exactly the marker that BulkPlanner::scan_request() accepts) is labelled by "proceed.scan" with its counts (looked at, left as they
 * were, refused: numbers only, never from an unvalidated request), and nothing in it is written. That is availability only: the value
 * the operation set, its before and after values and its request stay where they were (the value is private to the operation and to the facade that makes the next part), and the
 * flag is not permission: the facade asks the rights again when the part is previewed.
 *
 * The same "can.next" and "proceed" are told for an operation of the kind import, redirects or csv (a part of a source import, of a redirect import or of an uploaded file), judged by
 * ImportContinuation instead: its own words (ImportContinuation::REASONS), its own validated summary (the numbers of that family: a source import counts the objects that were refused, the
 * objects the person may not edit and the objects that were too large; the redirects the rows and rules that were skipped; a CSV file the rows that were refused), and the same two
 * separate numbers added once. For these three kinds "proceed.looked_at" is in the unit of the family and is not the sum of "unchanged" and "refused": objects walked for a source import
 * (the ones the source holds nothing for are among them), records converted into rules for the redirects (the raw entries that the reader dropped are in "refused" only, which may then
 * be larger than "looked_at"), and rows of the file for a CSV file (planned, unchanged and refused rows). A caller reads "kind" to name the unit and never adds the numbers across
 * kinds. An operation of any other kind keeps the words and the numbers of the bulk "set" reader, as before.
 *
 * Nothing here changes the journal, takes a right away from anybody or touches a promise of rollback: an operation whose owner lost the right on an object still holds that
 * object's rollback; only the reading is closed. The header (the id, the kind, the status, the counts of what is visible, the digest and the revision a confirmation needs)
 * names no object. Nothing here writes, queues, caches or cleans up anything.
 */
final class OperationView {

	private const FULL   = 'full';
	private const GONE   = 'gone';
	private const HIDDEN = 'hidden';

	/**
	 * The operations (the "op" of a request) each kind of operation makes: the settings of a source and the settings file are both of the kind "settings".
	 */
	private const KIND_OPS = array(
		Operation::KIND_IMPORT    => array( 'import' ),
		Operation::KIND_REDIRECTS => array( 'redirects', 'redirectcsv' ),
		Operation::KIND_CSV       => array( 'csv' ),
		Operation::KIND_BULK      => array( 'bulk' ),
		Operation::KIND_SETTINGS  => array( 'import', 'bundle' ),
		Operation::KIND_RESTORE   => array( 'restore' ),
	);

	/**
	 * The scopes of each operation.
	 */
	private const SCOPES = array(
		'import'      => array( Provider::SCOPE_POSTS, Provider::SCOPE_TERMS, Provider::SCOPE_SETTINGS ),
		'redirects'   => array( Provider::SCOPE_REDIRECTS ),
		'redirectcsv' => array( Provider::SCOPE_REDIRECTS ),
		'csv'         => array( 'csv' ),
		'bulk'        => array( 'edits', 'set' ),
		'bundle'      => array( 'bundle' ),
		'restore'     => array( Item::OBJECT_POST, Item::OBJECT_TERM ),
	);

	/**
	 * The counters of the summary of each operation: whole numbers, flags, and the counts by word.
	 */
	private const STATS = array(
		'import'      => array(
			'ints'  => array( 'scanned', 'with_data', 'objects', 'unchanged', 'forbidden', 'refused', 'too_large', 'converted' ),
			'flags' => array( 'scan_limit' ),
			'maps'  => array( 'losses' ),
		),
		'redirects'   => array(
			'ints'  => array( 'rows', 'rules', 'planned', 'unchanged', 'unchecked', 'skipped' ),
			'flags' => array( 'read_failed' ),
			'maps'  => array( 'losses' ),
		),
		'redirectcsv' => array(
			'ints'  => array( 'rules', 'planned', 'unchanged', 'unchecked', 'skipped' ),
			'flags' => array(),
			'maps'  => array( 'losses' ),
		),
		'csv'         => array(
			'ints'  => array( 'file_rows', 'looked_at', 'planned', 'unchanged', 'refused', 'file_errors' ),
			'flags' => array(),
			'maps'  => array( 'by_code' ),
		),
		'bulk'        => array(
			'ints'  => array( 'objects', 'looked_at', 'planned', 'unchanged', 'refused' ),
			'flags' => array(),
			'maps'  => array( 'by_code' ),
		),
	);

	/**
	 * What a section of a settings file can be marked.
	 */
	private const SECTION_STATUSES = array( 'absent', 'skipped', 'ok', 'unchanged', 'kept', 'changed' );

	/**
	 * The most entries of each list of the summary that is shown.
	 */
	private const LIST_MAX = 50;

	/**
	 * The most characters of an excerpt of one setting value of the settings preview.
	 */
	private const EXCERPT_MAX = 200;

	/**
	 * Creates the view.
	 *
	 * @param Rights $rights The questions about who may write what.
	 * @param Clock  $clock  The clock.
	 */
	public function __construct(
		private readonly Rights $rights,
		private readonly Clock $clock,
	) {
	}

	/**
	 * The projection of an operation for a person. When the person no longer holds the right on the operation at the end of the projection, the empty projection of denied()
	 * is answered (a list entry must stay an array): it names nothing of the operation.
	 *
	 * @param Operation $op         The raw operation.
	 * @param int       $viewer     The user who asks.
	 * @param bool      $with_items Whether the visible items are listed (a list of operations leaves them out).
	 * @return array<string, mixed>
	 */
	public function of( Operation $op, int $viewer, bool $with_items = true ): array {
		$built = $this->build( $op, $viewer, $with_items );

		return null === $built ? self::denied() : $built['projection'];
	}

	/**
	 * The projection of what the engine answered. An answer that carries an operation whose right the person has lost is a refusal that carries nothing of it.
	 *
	 * @param EngineResult $result The answer of the engine (it carries the raw operation).
	 * @param int          $viewer The user who asks.
	 * @return array<string, mixed>
	 */
	public function result( EngineResult $result, int $viewer ): array {
		$operation = null;

		if ( null !== $result->operation ) {
			$built = $this->build( $result->operation, $viewer, true );

			// The right on the operation is gone at the final look: what the call did is not told here (this answer claims neither that it worked nor that it did not), and
			// nothing of the operation, its counters, its history entry or its warnings is given.
			if ( null === $built ) {
				return array(
					'status'    => EngineResult::REFUSED,
					'code'      => Code::NOT_PERMITTED,
					'message'   => Code::message( Code::NOT_PERMITTED ),
					'events'    => 0,
					'history'   => EngineResult::HISTORY_NONE,
					'warnings'  => array(),
					'operation' => null,
					'withheld'  => true,
				);
			}

			$operation = $built['projection'];
		}

		$warnings = array();

		if ( EngineResult::HISTORY_FAILED === $result->history ) {
			$warnings[] = $this->word_of( Code::HISTORY_LOST );
		}

		if ( $result->events > 0 ) {
			$warnings[] = $this->word_of( Code::ANNOUNCEMENT );
		}

		return array(
			'status'    => $result->status,
			'code'      => $result->code,
			'message'   => Code::message( $result->code ),
			'events'    => $result->events,
			'history'   => $result->history,
			'warnings'  => $warnings,
			'operation' => $operation,
		);
	}

	/**
	 * The projection of the answer of Engine::rollback_preview(): the header of the operation with the visible items, and what a rollback would do to each (field names and
	 * words, never a value).
	 *
	 * What the engine listed is judged again here against the EXACT operation and the final rights of the person: an index that the operation does not have, an item that
	 * does not promise a rollback, a state or a word that is not one of the engine's, and an item that the person may not see at the final look are not published, and
	 * "hidden" is made again from the same decisions (the items that promise a rollback and that the person may not see), so that the list and the count cannot disagree. An
	 * item whose object is gone at the final look is shown as gone, with no field. The decisions are the ones of the projection of the header: no second set of reads is made.
	 *
	 * @param array $preview What the engine answered.
	 * @param int   $viewer  The user who asks.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param array{status: string, code: string, operation: Operation|null, hidden: int, items: list<array{index: int, state: string, code: string, fields: list<array{field: string, result: string}>}>} $preview
	 */
	public function rollback_preview( array $preview, int $viewer ): array {
		$refused = array(
			'status'    => EngineResult::REFUSED,
			'code'      => Code::NOT_PERMITTED,
			'message'   => Code::message( Code::NOT_PERMITTED ),
			'hidden'    => 0,
			'items'     => array(),
			'operation' => null,
		);

		// The engine had no operation to give (not found, not this site's, not the person's): its word, and no item is published without an operation to judge it against.
		if ( null === $preview['operation'] ) {
			return array(
				'status'    => $preview['status'],
				'code'      => $preview['code'],
				'message'   => Code::message( $preview['code'] ),
				'hidden'    => 0,
				'items'     => array(),
				'operation' => null,
			);
		}

		$op    = $preview['operation'];
		$built = $this->build( $op, $viewer, false );

		if ( null === $built ) {
			return $refused;
		}

		$listed = array();

		foreach ( $preview['items'] as $row ) {
			$index = $row['index'] ?? null;

			if ( is_int( $index ) && ! isset( $listed[ $index ] ) ) {
				$listed[ $index ] = $row;
			}
		}

		$items  = array();
		$hidden = 0;

		foreach ( $op->items as $item ) {
			if ( ! $item->promises_rollback() ) {
				continue;
			}

			$decision = $built['decisions'][ $item->index ] ?? self::HIDDEN;
			$row      = $listed[ $item->index ] ?? null;

			if ( self::HIDDEN === $decision || null === $row ) {
				++$hidden;

				continue;
			}

			$items[] = self::GONE === $decision ? self::rollback_row( $item->index, 'gone', Code::OBJECT_MISSING, array() ) : self::rollback_row( $item->index, $row['state'] ?? '', $row['code'] ?? '', $row['fields'] ?? array() );
		}

		return array(
			'status'    => $preview['status'],
			'code'      => $preview['code'],
			'message'   => Code::message( $preview['code'] ),
			'hidden'    => $hidden,
			'items'     => $items,
			'operation' => $built['projection'],
		);
	}

	/**
	 * The request and the cursor of a PLAN that does not become an operation: one that was refused, and one that has nothing to store but a place to continue from. They are
	 * made with the same schema as the request of a stored operation (see the class comment), never copied from the plan: no unknown key, no value of a field, no desired,
	 * before or after value, no object that the person may not see. Nothing is stored for a plan, so there is no id, digest or revision to give, and none is made up.
	 *
	 * What it judges: the kind (one of Operation::KINDS) and the provider (empty, or a known source; a provider that is not one gives an empty summary and no cursor); the
	 * right of the person to run the kind, asked first, then the right on every item of the plan, then the schema (which asks the right on the objects it names), then the
	 * right to run the kind again as the last hookable call. A plan without items proves access to no object: the parts that are bound to an object are left out for it, and
	 * the settings preview is shown only for the kind "settings" and only while the person holds the settings entitlement now (one question on a settings item that names
	 * nothing but the site).
	 *
	 * @param string $kind     An Operation kind.
	 * @param string $provider A Provider identifier, empty for none.
	 * @param int    $viewer   The user who asks.
	 * @param Plan   $plan     The plan, as the planner made it (raw).
	 * @return array{request: array<string, mixed>, next: array<string, int>|null}|null Null when the person may not run the kind (at the first or the last look): the caller answers a refusal that carries neither the request nor the cursor.
	 */
	public function plan( string $kind, string $provider, int $viewer, Plan $plan ): ?array {
		if ( $viewer < 1 || ! in_array( $kind, Operation::KINDS, true ) || ! $this->rights->may_run( $kind, $viewer ) ) {
			return null;
		}

		$known     = '' === $provider || Provider::is_known( $provider );
		$decisions = $this->decide( $plan->items, $viewer );
		$settings  = self::sees_settings( $plan->items, $decisions ) || ( Operation::KIND_SETTINGS === $kind && $this->holds_settings( $viewer ) );
		$request   = $known ? $this->schema( $kind, $plan->request, $plan->items, $decisions, $settings, $viewer ) : array();
		$cursor    = $plan->next ?? ( is_array( $plan->request['next'] ?? null ) ? $plan->request['next'] : null );
		$next      = $known ? self::cursor( $cursor ) : null;

		if ( ! $this->rights->may_run( $kind, $viewer ) ) {
			return null;
		}

		return array(
			'request' => $request,
			'next'    => $next,
		);
	}

	/**
	 * Whether the person holds the settings entitlement right now: the question the engine asks about a settings item (an item that names the site), asked on one that names
	 * nothing else.
	 *
	 * @param int $viewer The user who asks.
	 */
	private function holds_settings( int $viewer ): bool {
		$shell = Item::make( 1, Item::TARGET_OPTION, Item::OBJECT_SITE, 0, '', array(), '', 0, 0, array(), '', array() );

		return '' === $this->rights->refusal( $shell, $viewer );
	}

	/**
	 * The projection of an operation and the decision about each of its items, or null when the person has no right on the operation at the final look.
	 *
	 * The order is the point: the hookable reads first (the clock), then the right on the operation (an early refusal that spares the reads of the objects), then the right
	 * on every object, then the summary of the request (which asks the right on the objects it names), then the right on the operation AGAIN as the last hookable call;
	 * everything after it is plain assembly of data that was already decided.
	 *
	 * @param Operation $op         The raw operation.
	 * @param int       $viewer     The user who asks.
	 * @param bool      $with_items Whether the visible items are listed.
	 * @return array{projection: array<string, mixed>, decisions: array<int, string>}|null
	 */
	private function build( Operation $op, int $viewer, bool $with_items ): ?array {
		$now = $this->clock->now();

		if ( ! $this->entitled( $op, $viewer ) ) {
			return null;
		}

		$decisions = $this->decide( $op->items, $viewer );
		$request   = $this->schema( $op->kind, $op->request, $op->items, $decisions, self::sees_settings( $op->items, $decisions ), $viewer );

		if ( ! $this->entitled( $op, $viewer ) ) {
			return null;
		}

		$visible = array();
		$shown   = array();
		$hidden  = 0;

		foreach ( $op->items as $item ) {
			$decision = $decisions[ $item->index ] ?? self::HIDDEN;

			if ( self::FULL === $decision ) {
				$visible[] = $item;
				$shown[]   = $this->item( $item, true );
			} elseif ( self::GONE === $decision ) {
				$visible[] = $item;
				$shown[]   = $this->item( $item, false );
			} else {
				++$hidden;
			}
		}

		// What the person may know about the next part of a bulk "set", of a source import, of a redirect import and of a CSV file ("can.next" and "proceed": BulkPlanner::continuation()
		// or ImportContinuation::continuation(), the one strict reader of what the operation stored, says whether it can continue now and, if not, the fixed word why). The counts are three numbers that agree: the objects THEY may see that were not written ("items"), the objects that
		// were looked at and refused when the part was planned, which are never items (BulkPlanner::summary_of(), the validated summary, zero when there is none: "refused"), and their sum,
		// each object counted once ("unresolved"). No cursor beyond the one of "next", and nothing of the value, the request or any object the person may not see: the value is only ever
		// read by the facade that makes the part, and never copied into an answer.
		$counts  = Operation::count_items( $visible );
		$import  = ImportContinuation::handles( $op );
		$part    = $import ? ImportContinuation::continuation( $op ) : BulkPlanner::continuation( $op );
		$scan    = $import ? ImportContinuation::scan_of( $op ) : BulkPlanner::scan_of( $op );
		$summary = $import ? ImportContinuation::summary_of( $op ) : BulkPlanner::summary_of( $op );
		$items   = $counts['pending'] + $counts['claimed'] + $counts['uncertain'] + $counts['conflict'] + $counts['blocked'] + $counts['failed'] + $counts['skipped'];
		$refused = $summary['refused'] ?? 0;

		return array(
			'projection' => array(
				'id'       => $op->id,
				'kind'     => $op->kind,
				'status'   => $op->status,
				'provider' => $op->provider,
				'mine'     => $op->owner === $viewer,
				'created'  => $op->created,
				'updated'  => $op->updated,
				'expires'  => $op->expires,
				'revision' => $op->revision,
				'digest'   => $op->digest,
				'code'     => $op->code,
				'message'  => Code::message( $op->code ),
				'request'  => $request,
				'next'     => self::cursor( $op->next ),
				'running'  => $op->is_running(),
				'counts'   => $counts,
				'hidden'   => $hidden,
				'can'      => array(
					'confirm'  => Operation::PREVIEW === $op->status && $op->expires >= $now,
					'resume'   => $op->is_running() && ! $op->is_leased( $now ),
					'cancel'   => Operation::PREVIEW === $op->status || $op->is_running(),
					'rollback' => in_array( $op->status, array( Operation::COMPLETED, Operation::CANCELLED, Operation::ROLLING_BACK ), true ) && ( $op->promised() > 0 || $op->has_claimed() ),
					'release'  => in_array( $op->status, array( Operation::COMPLETED, Operation::CANCELLED ), true ) && $op->promised() > 0,
					'next'     => $part['ok'],
				),
				'proceed'  => array(
					'available'  => $part['ok'],
					'reason'     => $part['reason'],
					'unresolved' => $items + $refused,
					'items'      => $items,
					'refused'    => $refused,
					'scan'       => null !== $scan,
					'looked_at'  => $summary['looked_at'] ?? 0,
					'unchanged'  => $summary['unchanged'] ?? 0,
				),
				'items'    => $with_items ? $shown : array(),
			),
			'decisions'  => $decisions,
		);
	}

	/**
	 * Whether the person holds the right on the operation itself right now: it is theirs to manage (the owner, or an administrator) and the kind of operation is one they may run. The rights are read live,
	 * so asking again after a read is a new question (build() asks twice on purpose), not a repeat of the first answer.
	 *
	 * @param Operation $op     The operation.
	 * @param int       $viewer The user who asks.
	 *
	 * @phpstan-impure
	 */
	private function entitled( Operation $op, int $viewer ): bool {
		return $viewer > 0 && $this->rights->may_manage( $op->owner, $viewer ) && $this->rights->may_run( $op->kind, $viewer );
	}

	/**
	 * What the person may see of each item right now: "full" (the right is held), "gone" (the object does not exist any more) or "hidden" (every other reason).
	 *
	 * @param array<int, Item> $items  The items (of an operation, or of a plan).
	 * @param int              $viewer The user who asks.
	 * @return array<int, string> The decision by item index.
	 *
	 * @phpstan-param list<Item> $items
	 */
	private function decide( array $items, int $viewer ): array {
		$decisions = array();

		foreach ( $items as $item ) {
			$problem = $this->rights->refusal( $item, $viewer );

			if ( '' === $problem ) {
				$decisions[ $item->index ] = self::FULL;
			} elseif ( Code::OBJECT_MISSING === $problem ) {
				$decisions[ $item->index ] = self::GONE;
			} else {
				$decisions[ $item->index ] = self::HIDDEN;
			}
		}

		return $decisions;
	}

	/**
	 * The projection of an operation the person has no right on any more: every key of a projection, nothing of the operation.
	 *
	 * @return array<string, mixed>
	 */
	private static function denied(): array {
		return array(
			'denied'   => true,
			'id'       => '',
			'kind'     => '',
			'status'   => '',
			'provider' => '',
			'mine'     => false,
			'created'  => 0,
			'updated'  => 0,
			'expires'  => 0,
			'revision' => 0,
			'digest'   => '',
			'code'     => Code::NOT_PERMITTED,
			'message'  => Code::message( Code::NOT_PERMITTED ),
			'request'  => array(),
			'next'     => null,
			'running'  => false,
			'counts'   => Operation::count_items( array() ),
			'hidden'   => 0,
			'can'      => array(
				'confirm'  => false,
				'resume'   => false,
				'cancel'   => false,
				'rollback' => false,
				'release'  => false,
				'next'     => false,
			),
			'proceed'  => array(
				'available'  => false,
				'reason'     => '',
				'unresolved' => 0,
				'items'      => 0,
				'refused'    => 0,
				'scan'       => false,
				'looked_at'  => 0,
				'unchanged'  => 0,
			),
			'items'    => array(),
		);
	}

	/**
	 * The cursor of the next part: the numbers it can hold (the object ID it continues after, the position in the rows of a file), whatever else a stored document names.
	 *
	 * @param array<string, mixed>|null $next The stored cursor.
	 * @return array<string, int>|null
	 */
	private static function cursor( ?array $next ): ?array {
		if ( null === $next ) {
			return null;
		}

		$out = array();

		foreach ( array( 'after', 'offset' ) as $key ) {
			$value = self::count( $next[ $key ] ?? null );

			if ( null !== $value ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * The summary of a request, rebuilt from the schema of its operation (see the class comment). It is the ONE schema of this class: the stored request of an operation
	 * (build()) and the request of a plan that was refused or has nothing to store (plan()) are both made here, so no answer of the family has a second, looser copy of it.
	 * Empty for a request that is not of a kind this build knows.
	 *
	 * @param string               $kind      The kind of the operation (Operation::KINDS).
	 * @param array<string, mixed> $raw       The request as it was stored or planned (never copied).
	 * @param array<int, Item>     $items     The items of the operation or of the plan (what the object-bound parts are judged against; empty for a refused plan).
	 * @param array<int, string>   $decisions What the person may see of each item.
	 * @param bool                 $settings  Whether the person may see the settings (a settings item that is full, or the settings entitlement for a plan without items).
	 * @param int                  $viewer    The user who asks.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param list<Item> $items
	 */
	private function schema( string $kind, array $raw, array $items, array $decisions, bool $settings, int $viewer ): array {
		$name = $raw['op'] ?? null;

		if ( ! is_string( $name ) || ! in_array( $name, self::KIND_OPS[ $kind ] ?? array(), true ) ) {
			return array();
		}

		$out   = array( 'op' => $name );
		$scope = self::word( $raw['scope'] ?? null, self::SCOPES[ $name ] );
		$mode  = self::word( $raw['mode'] ?? null, Provider::MODES );

		if ( null !== $scope ) {
			$out['scope'] = $scope;
		}

		if ( null !== $mode ) {
			$out['mode'] = $mode;
		}

		$after = self::count( $raw['after'] ?? null );

		if ( null !== $after && in_array( $name, array( 'import', 'redirects', 'bulk' ), true ) ) {
			$out['after'] = $after;
		}

		switch ( $name ) {
			case 'import':
				if ( array_key_exists( 'targets', $raw ) ) {
					$out['targets'] = self::words( $raw['targets'], Provider::TARGETS );
				}

				if ( is_bool( $raw['accept'] ?? null ) ) {
					$out['accept'] = $raw['accept'];
				}

				if ( array_key_exists( 'taxonomy', $raw ) ) {
					$out['taxonomy'] = self::slug( $raw['taxonomy'] ) ?? '';
				}

				$out['stats'] = self::stats( $raw['stats'] ?? null, 'import' );

				return $out + self::settings_part( $raw, $settings );

			case 'redirects':
				$notes = array();

				foreach ( is_array( $raw['notes'] ?? null ) ? array_slice( $raw['notes'], 0, self::LIST_MAX ) : array() as $note ) {
					if ( is_string( $note ) && Code::is_known( $note ) ) {
						$notes[] = $note;
					}
				}

				$out['notes'] = $notes;
				$out['stats'] = self::stats( $raw['stats'] ?? null, 'redirects' );

				return $out;

			case 'redirectcsv':
				$upload = $raw['upload'] ?? null;
				$file   = $raw['file'] ?? null;

				if ( is_string( $upload ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $upload ) ) {
					$out['upload'] = $upload;
				}

				if ( is_string( $file ) && 1 === preg_match( '/^[A-Za-z0-9._\- ]{0,80}$/D', $file ) ) {
					$out['file'] = $file;
				}

				// Only whole numbers within the bounds of a file (never copied as they are): the place of the part, the file, and the records the file itself lost.
				foreach ( array( 'offset', 'next_row', 'file_rows', 'file_errors' ) as $key ) {
					$value = self::count( $raw[ $key ] ?? null );

					if ( null !== $value && $value <= Capacity::CSV_ROWS ) {
						$out[ $key ] = $value;
					}
				}

				$out['lines'] = self::lines( $raw['lines'] ?? null );
				$out['stats'] = self::stats( $raw['stats'] ?? null, 'redirectcsv' );

				return $out;

			case 'csv':
				$upload = $raw['upload'] ?? null;
				$offset = self::count( $raw['offset'] ?? null );
				$next   = self::count( $raw['next_row'] ?? null );
				$file   = $raw['file'] ?? null;

				if ( is_string( $upload ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $upload ) ) {
					$out['upload'] = $upload;
				}

				if ( null !== $offset ) {
					$out['offset'] = $offset;
				}

				if ( is_string( $file ) && 1 === preg_match( '/^[A-Za-z0-9._\- ]{0,80}$/D', $file ) ) {
					$out['file'] = $file;
				}

				if ( null !== $next ) {
					$out['next_row'] = $next;
				}

				$out['stats']  = self::stats( $raw['stats'] ?? null, 'csv' );
				$out['errors'] = self::csv_errors( $raw['errors'] ?? null );

				return $out;

			case 'bulk':
				$type = self::word( $raw['type'] ?? null, array( Item::OBJECT_POST, Item::OBJECT_TERM ) );

				if ( null !== $type ) {
					$out['type'] = $type;
				}

				$taxonomy = self::slug( $raw['taxonomy'] ?? null );
				$subtype  = self::slug( $raw['subtype'] ?? null );
				$field    = self::word( $raw['field'] ?? null, MetaSchema::FIELDS );

				if ( 'edits' === $scope && null !== $taxonomy ) {
					$out['taxonomy'] = $taxonomy;
				}

				if ( 'set' === $scope ) {
					if ( null !== $subtype ) {
						$out['subtype'] = $subtype;
					}

					if ( null !== $field ) {
						$out['field'] = $field;
					}
				}

				$out['stats']  = self::stats( $raw['stats'] ?? null, 'bulk' );
				$out['errors'] = $this->bulk_errors( $raw['errors'] ?? null, $type, 'set' === $scope ? $subtype : $taxonomy, $viewer );

				return $out;

			case 'bundle':
				$version = self::count( $raw['version'] ?? null );
				$part    = self::count( $raw['part'] ?? null );

				if ( null !== $version ) {
					$out['version'] = $version;
				}

				if ( null !== $part ) {
					$out['part'] = $part;
				}

				$out['sections'] = self::sections( $raw['sections'] ?? null );

				if ( is_array( $raw['redirects'] ?? null ) ) {
					$out['redirects'] = self::stats( $raw['redirects'], 'redirects' );
				}

				$out['ignored'] = self::ignored( $raw['ignored'] ?? null );

				return $out + self::settings_part( $raw, $settings );

			case 'restore':
				$taxonomy = self::slug( $raw['taxonomy'] ?? null );
				$object   = self::count( $raw['object'] ?? null );
				$revision = self::count( $raw['revision'] ?? null );
				$document = self::word( $raw['document'] ?? null, array( 'seo', 'focus', 'schema' ) );

				if ( null !== $taxonomy ) {
					$out['taxonomy'] = $taxonomy;
				}

				if ( null !== $revision ) {
					$out['revision'] = $revision;
				}

				if ( null !== $document ) {
					$out['document'] = $document;
				}

				// What names the object, and the fields of it that were not restored, are shown only while the person may see that object.
				if ( null !== $object && $object > 0 && self::names_visible_object( $items, $decisions, $object ) ) {
					$out['object']  = $object;
					$out['refused'] = self::refused( $raw['refused'] ?? null );
				}

				return $out;
		}
	}

	/**
	 * The part of a summary that is the settings preview (the settings that would change, with an excerpt of the value before and after, the number of settings left out of
	 * the list, and the settings that were kept): shown only while the person may see a settings item, which carries the same values in full (for a plan that has no item,
	 * while the person holds the settings entitlement now, see plan()). It is a field-by-field preview of the settings, not a copy of any document.
	 *
	 * @param array<string, mixed> $raw  The stored or planned summary.
	 * @param bool                 $sees Whether the person may see the settings.
	 * @return array<string, mixed>
	 */
	private static function settings_part( array $raw, bool $sees ): array {
		if ( ! $sees ) {
			return array();
		}

		$out     = array();
		$dropped = 0;
		$more    = self::count( $raw['more'] ?? null );

		if ( array_key_exists( 'changes', $raw ) ) {
			$made           = self::changes( $raw['changes'] );
			$out['changes'] = $made[0];
			$dropped        = $made[1];
		}

		if ( null !== $more || $dropped > 0 ) {
			$out['more'] = ( $more ?? 0 ) + $dropped;
		}

		if ( array_key_exists( 'kept', $raw ) ) {
			$kept = array();

			foreach ( is_array( $raw['kept'] ) ? array_slice( $raw['kept'], 0, 40 ) : array() as $path ) {
				if ( is_string( $path ) && 1 === preg_match( '/^[A-Za-z0-9_.\-]{1,160}$/D', $path ) ) {
					$kept[] = $path;
				}
			}

			$out['kept'] = $kept;
		}

		return $out;
	}

	/**
	 * Whether the person may see a settings item among the items: it is "full" (the settings right is held), so that the preview of the settings carries nothing that the item
	 * does not carry in full.
	 *
	 * @param array<int, Item>   $items     The items.
	 * @param array<int, string> $decisions What the person may see of each item.
	 *
	 * @phpstan-param list<Item> $items
	 */
	private static function sees_settings( array $items, array $decisions ): bool {
		foreach ( $items as $item ) {
			if ( Item::TARGET_OPTION === $item->target && self::FULL === ( $decisions[ $item->index ] ?? self::HIDDEN ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the person may see an object that an item names (it is "full", or "gone"). A plan without items proves nothing: no object is visible by it.
	 *
	 * @param array<int, Item>   $items     The items.
	 * @param array<int, string> $decisions What the person may see of each item.
	 * @param int                $object_id The object ID.
	 *
	 * @phpstan-param list<Item> $items
	 */
	private static function names_visible_object( array $items, array $decisions, int $object_id ): bool {
		foreach ( $items as $item ) {
			if ( $item->object_id === $object_id && self::HIDDEN !== ( $decisions[ $item->index ] ?? self::HIDDEN ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The lines of a bulk edit that name an object: an object the person may not edit is never named (whatever the word), and an object that does not exist is, as in the list of
	 * items. The right on each object is asked here (the shell of an item names the object; at most LIST_MAX are asked).
	 *
	 * @param mixed       $raw      The stored list.
	 * @param string|null $type     Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param string|null $taxonomy The taxonomy of the terms.
	 * @param int         $viewer   The user who asks.
	 * @return list<array{id: int, c: string, f: string}>
	 */
	private function bulk_errors( mixed $raw, ?string $type, ?string $taxonomy, int $viewer ): array {
		if ( ! is_array( $raw ) || null === $type ) {
			return array();
		}

		$out = array();

		foreach ( array_slice( $raw, 0, self::LIST_MAX ) as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}

			$id    = self::count( $error['id'] ?? null );
			$code  = $error['c'] ?? null;
			$field = $error['f'] ?? null;

			if ( null === $id || $id < 1 || ! is_string( $code ) || ! Code::is_known( $code ) || Code::FORBIDDEN === $code || ! is_string( $field ) || ( '' !== $field && ! in_array( $field, MetaSchema::FIELDS, true ) ) ) {
				continue;
			}

			$shell   = Item::make( 1, Item::TARGET_SEO, $type, $id, Item::OBJECT_TERM === $type ? (string) $taxonomy : '', array(), '', 0, 0, array(), '', array() );
			$problem = $this->rights->refusal( $shell, $viewer );

			if ( '' === $problem || Code::OBJECT_MISSING === $problem ) {
				$out[] = array(
					'id' => $id,
					'c'  => $code,
					'f'  => $field,
				);
			}
		}

		return $out;
	}

	/**
	 * The lines of a CSV file that were not used (the line, the word, the column): the lines of an object the person may not edit are counted (in the summary) and not listed.
	 *
	 * @param mixed $raw The stored list.
	 * @return list<array{l: int, c: string, f: string}>
	 */
	private static function csv_errors( mixed $raw ): array {
		$columns = array_merge( CsvTable::IDENTITY, CsvTable::INFO, MetaSchema::FIELDS );
		$out     = array();

		foreach ( is_array( $raw ) ? array_slice( $raw, 0, self::LIST_MAX ) : array() as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}

			$line  = self::count( $error['l'] ?? null );
			$code  = $error['c'] ?? null;
			$field = $error['f'] ?? null;

			if ( null === $line || $line < 1 || ! is_string( $code ) || ! Code::is_known( $code ) || Code::FORBIDDEN === $code || ! is_string( $field ) || ( '' !== $field && ! in_array( $field, $columns, true ) ) ) {
				continue;
			}

			$out[] = array(
				'l' => $line,
				'c' => $code,
				'f' => $field,
			);
		}

		return $out;
	}

	/**
	 * The fields of a restore that were not restored (the field, the word).
	 *
	 * @param mixed $raw The stored list.
	 * @return list<array{f: string, c: string}>
	 */
	private static function refused( mixed $raw ): array {
		$out = array();

		foreach ( is_array( $raw ) ? array_slice( $raw, 0, 40 ) : array() as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$name = $field['f'] ?? null;
			$code = $field['c'] ?? null;

			if ( is_string( $name ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $name ) && is_string( $code ) && Code::is_known( $code ) ) {
				$out[] = array(
					'f' => $name,
					'c' => $code,
				);
			}
		}

		return $out;
	}

	/**
	 * The notes of a settings file that were not copied (the word, the part it is about).
	 *
	 * @param mixed $raw The stored list.
	 * @return list<array{code: string, field: string}>
	 */
	private static function ignored( mixed $raw ): array {
		$out = array();

		foreach ( is_array( $raw ) ? array_slice( $raw, 0, 40 ) : array() as $note ) {
			if ( ! is_array( $note ) ) {
				continue;
			}

			$code  = $note['code'] ?? null;
			$field = $note['field'] ?? null;

			if ( is_string( $code ) && Code::is_known( $code ) && is_string( $field ) && 1 === preg_match( '/^[A-Za-z0-9_.:\-]{0,64}$/D', $field ) ) {
				$out[] = array(
					'code'  => $code,
					'field' => $field,
				);
			}
		}

		return $out;
	}

	/**
	 * The sections of a settings file and what became of each.
	 *
	 * @param mixed $raw The stored map.
	 * @return array<string, string>
	 */
	private static function sections( mixed $raw ): array {
		$out = array();

		foreach ( is_array( $raw ) ? $raw : array() as $section => $status ) {
			if ( is_string( $section ) && in_array( $section, Bundle::SECTIONS, true ) && is_string( $status ) && in_array( $status, self::SECTION_STATUSES, true ) ) {
				$out[ $section ] = $status;
			}
		}

		return $out;
	}

	/**
	 * The settings that would change, each with an excerpt of the value before and after. An entry whose form is not the one the preview makes (a path that is not a path of
	 * the settings, a value larger than an excerpt) is not shown and is counted in the number of settings left out.
	 *
	 * @param mixed $raw The stored list.
	 * @return array{0: list<array{f: string, b: mixed, a: mixed, t: bool}>, 1: int} The entries, and how many were left out.
	 */
	private static function changes( mixed $raw ): array {
		if ( ! is_array( $raw ) || ( array() !== $raw && ! array_is_list( $raw ) ) ) {
			return array( array(), 0 );
		}

		$out     = array();
		$dropped = 0;

		foreach ( array_slice( $raw, 0, SettingsDiff::MAX_CHANGES ) as $change ) {
			$path = is_array( $change ) ? ( $change['f'] ?? null ) : null;

			if ( ! is_string( $path ) || 1 !== preg_match( '/^[A-Za-z0-9_.\-]{1,160}$/D', $path ) || ! self::excerpt( $change['b'] ?? null ) || ! self::excerpt( $change['a'] ?? null ) ) {
				++$dropped;

				continue;
			}

			$out[] = array(
				'f' => $path,
				'b' => $change['b'] ?? null,
				'a' => $change['a'] ?? null,
				't' => true === ( $change['t'] ?? false ),
			);
		}

		return array( $out, $dropped + max( 0, count( $raw ) - SettingsDiff::MAX_CHANGES ) );
	}

	/**
	 * Whether a value is the size of an excerpt: a scalar, a short text, or a small structure.
	 *
	 * @param mixed $value The value.
	 */
	private static function excerpt( mixed $value ): bool {
		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return true;
		}

		if ( is_string( $value ) ) {
			return mb_strlen( $value, 'UTF-8' ) <= self::EXCERPT_MAX;
		}

		$text = is_array( $value ) ? wp_json_encode( $value ) : false;

		return is_string( $text ) && mb_strlen( $text, 'UTF-8' ) <= self::EXCERPT_MAX;
	}

	/**
	 * The physical lines of a redirect file that a part took, in file order: a list of at most Capacity::REDIRECTS_PER_OPERATION whole numbers, each one beyond the one before, from 2 to
	 * Capacity::CSV_BYTES + 1. A list that is not exactly that is left out whole (never cut to a prefix, which would say less than the part did).
	 *
	 * @param mixed $raw The stored list.
	 * @return list<int>
	 */
	private static function lines( mixed $raw ): array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > Capacity::REDIRECTS_PER_OPERATION ) {
			return array();
		}

		$out      = array();
		$previous = 1;

		foreach ( $raw as $line ) {
			if ( ! is_int( $line ) || $line <= $previous || $line > Capacity::CSV_BYTES + 1 ) {
				return array();
			}

			$previous = $line;
			$out[]    = $line;
		}

		return $out;
	}

	/**
	 * The counters of a summary: only the numbers, the flags and the counts by word that the schema of the operation names.
	 *
	 * @param mixed  $raw  The stored counters.
	 * @param string $name The operation.
	 * @return array<string, mixed>
	 */
	private static function stats( mixed $raw, string $name ): array {
		$shape = self::STATS[ $name ] ?? null;

		if ( ! is_array( $raw ) || null === $shape ) {
			return array();
		}

		$out = array();

		foreach ( $shape['ints'] as $key ) {
			$value = self::count( $raw[ $key ] ?? null );

			if ( null !== $value ) {
				$out[ $key ] = $value;
			}
		}

		foreach ( $shape['flags'] as $key ) {
			if ( is_bool( $raw[ $key ] ?? null ) ) {
				$out[ $key ] = $raw[ $key ];
			}
		}

		foreach ( $shape['maps'] as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				$out[ $key ] = self::codes( $raw[ $key ] );
			}
		}

		return $out;
	}

	/**
	 * A count by word: the words of the family and whole numbers, nothing else.
	 *
	 * @param mixed $raw The stored map.
	 * @return array<string, int>
	 */
	private static function codes( mixed $raw ): array {
		$out = array();

		foreach ( is_array( $raw ) ? $raw : array() as $word => $number ) {
			$count = self::count( $number );

			if ( is_string( $word ) && Code::is_known( $word ) && null !== $count && count( $out ) < 64 ) {
				$out[ $word ] = $count;
			}
		}

		return $out;
	}

	/**
	 * A whole number of a stored summary (never a float, a numeric text or a boolean).
	 *
	 * @param mixed $value The value.
	 */
	private static function count( mixed $value ): ?int {
		return is_int( $value ) && $value >= 0 && $value <= 2147483647 ? $value : null;
	}

	/**
	 * One of the words that are allowed.
	 *
	 * @param mixed              $value   The value.
	 * @param array<int, string> $allowed The words.
	 *
	 * @phpstan-param list<string> $allowed
	 */
	private static function word( mixed $value, array $allowed ): ?string {
		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : null;
	}

	/**
	 * The words of a list that are allowed, each once, in the order of the allowed list.
	 *
	 * @param mixed              $value   The value.
	 * @param array<int, string> $allowed The words.
	 * @return list<string>
	 *
	 * @phpstan-param list<string> $allowed
	 */
	private static function words( mixed $value, array $allowed ): array {
		$have = is_array( $value ) ? $value : array();

		return array_values( array_filter( $allowed, static fn ( string $word ): bool => in_array( $word, $have, true ) ) );
	}

	/**
	 * The slug of a post type or a taxonomy.
	 *
	 * @param mixed $value The value.
	 */
	private static function slug( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^[a-z0-9_\-]{0,32}$/D', $value ) ? $value : null;
	}

	/**
	 * What the engine listed for one item of a rollback preview, checked: the index, a state and a word of the engine, and the names of the fields with what a rollback
	 * would do to each (never a value).
	 *
	 * @param int   $index  The index of the item.
	 * @param mixed $state  The state the engine gave.
	 * @param mixed $code   The word the engine gave.
	 * @param mixed $fields The fields the engine listed.
	 * @return array{index: int, state: string, code: string, fields: list<array{field: string, result: string}>}
	 */
	private static function rollback_row( int $index, mixed $state, mixed $code, mixed $fields ): array {
		$list = array();

		foreach ( is_array( $fields ) ? array_slice( $fields, 0, Item::FIELDS_MAX ) : array() as $field ) {
			$name   = is_array( $field ) ? ( $field['field'] ?? null ) : null;
			$result = is_array( $field ) ? ( $field['result'] ?? null ) : null;

			if ( is_string( $name ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $name ) && is_string( $result ) && in_array( $result, array( 'restore', 'already', 'conflict' ), true ) ) {
				$list[] = array(
					'field'  => $name,
					'result' => $result,
				);
			}
		}

		return array(
			'index'  => $index,
			'state'  => is_string( $state ) && in_array( $state, array( 'restore', 'partial', 'conflict', 'already', 'blocked', 'gone' ), true ) ? $state : 'blocked',
			'code'   => is_string( $code ) && ( '' === $code || Code::is_known( $code ) ) ? $code : '',
			'fields' => $list,
		);
	}

	/**
	 * A code word with its fixed sentence.
	 *
	 * @param string $code A Code word.
	 * @return array{code: string, message: string}
	 */
	private function word_of( string $code ): array {
		return array(
			'code'    => $code,
			'message' => Code::message( $code ),
		);
	}

	/**
	 * One item.
	 *
	 * @param Item $item The item.
	 * @param bool $full Whether its values are shown (false: the object is gone, no value is shown).
	 * @return array<string, mixed>
	 */
	private function item( Item $item, bool $full ): array {
		$fields = array();
		$losses = array();

		if ( $full ) {
			foreach ( $item->fields as $field ) {
				$fields[] = array(
					'field'        => $field->field,
					'before'       => $field->before,
					'after'        => $field->after,
					'undo'         => $field->undo,
					'source_key'   => $field->source_key,
					'source_state' => $field->source_state,
				);
			}

			foreach ( $item->losses as $loss ) {
				$losses[] = self::loss( $loss );
			}
		}

		return array(
			'index'       => $item->index,
			'target'      => $item->target,
			'object_type' => $item->object_type,
			'object_id'   => $item->object_id,
			'key'         => $item->key,
			'state'       => $item->state,
			'undo'        => $item->undo,
			'code'        => $item->code,
			'message'     => Code::message( $item->code ),
			'visible'     => $full ? 'full' : 'gone',
			'fields'      => $fields,
			'losses'      => $losses,
			'source'      => $full ? array(
				'provider' => $item->source['p'],
				'object'   => $item->source['so'],
				'keys'     => $item->source['sk'],
			) : array(),
			'at'          => $item->at,
		);
	}

	/**
	 * One loss with its fixed sentence.
	 *
	 * @param Loss $loss The loss.
	 * @return array{code: string, field: string, detail: string, message: string, blocking: bool}
	 */
	private static function loss( Loss $loss ): array {
		return array(
			'code'     => $loss->code,
			'field'    => $loss->field,
			'detail'   => $loss->detail,
			'message'  => Code::message( $loss->code ),
			'blocking' => $loss->is_blocking(),
		);
	}
}
