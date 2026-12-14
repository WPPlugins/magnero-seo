<?php
/**
 * One operation of the portability family: a previewed, running or finished change over a bounded list of objects, with its whole journal.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Analysis\Document;

/**
 * The header and the items of one operation, stored as the one versioned JSON document of its slot (never more than Capacity::JOURNAL_BYTES, the
 * before and after values of every item included, and at most Capacity::OBJECTS items). An operation is made by a preview (PREVIEW, with an expiry) and
 * becomes APPLYING when a person confirms exactly that preview (its identifier, its digest and its revision). It ends COMPLETED (every item is settled,
 * some of them possibly as a conflict or a block), or CANCELLED (stopped by a person; what was written stays written and can be taken back), and goes
 * ROLLING_BACK and ROLLED_BACK. RELEASED is the explicit give-up of the rollback by a person: ONE compare-and-swap moves a finished or cancelled operation
 * there, only while its run is closed (no run token, no lease, so no statement of an earlier run can match the fence any more) and no claim is younger
 * than Capacity::GRACE; the items that promised a rollback end as "released" (a written item stays applied, an item that may have been written and was
 * never judged ends uncertain), none of them is counted as applied or as taken back, and every other action refuses an operation in it. Cancelling does
 * NOT release: a cancelled operation keeps its journal and its claims until a person rolls it back or releases it.
 *
 * "revision" grows with every change of the stored operation; a confirmation names the revision and the digest it saw, so a confirmation of an
 * outdated or different preview is refused. "run" is the random token of the current run (an apply or a rollback; 16 hex digits, or empty while no run
 * holds the operation) and "lease" the Unix time its owner must renew before. A run that lost its lease, or whose operation was cancelled or taken
 * over, writes nothing: the statement that writes a target asks the database for the head text of this operation with this run (run_text()) and for the
 * claim of the item (Item::claim_text()), and the head text is only ever stored while that run holds the operation.
 *
 * "blog" is the ID of the site the operation belongs to and "site" a short hash of its home address: the items only mean something on that site, and
 * a run, a rollback or a release refuses an operation that is read on another one (a database copied to another site, a network switch).
 *
 * Stored form, in this order: v version, id, ru run (16 hex digits or empty; it stands right after the id, see run_text()), k kind, s status, p provider,
 * ac actor, ow owner, cr created, up updated, ex expires, rv revision, dg digest, ls lease, bl blog, sh site hash, rq request summary, nx the cursor of
 * the next part (or null), cd the last reason word, it items.
 */
final class Operation {

	public const VERSION = 1;

	public const PREVIEW      = 'preview';
	public const APPLYING     = 'applying';
	public const COMPLETED    = 'completed';
	public const CANCELLED    = 'cancelled';
	public const ROLLING_BACK = 'rolling_back';
	public const ROLLED_BACK  = 'rolled_back';
	public const RELEASED     = 'released';
	public const STATUSES     = array( self::PREVIEW, self::APPLYING, self::COMPLETED, self::CANCELLED, self::ROLLING_BACK, self::ROLLED_BACK, self::RELEASED );

	public const KIND_IMPORT    = 'import';
	public const KIND_REDIRECTS = 'redirects';
	public const KIND_CSV       = 'csv';
	public const KIND_BULK      = 'bulk';
	public const KIND_SETTINGS  = 'settings';
	public const KIND_RESTORE   = 'restore';
	public const KIND_AI        = 'ai';
	public const KINDS          = array( self::KIND_IMPORT, self::KIND_REDIRECTS, self::KIND_CSV, self::KIND_BULK, self::KIND_SETTINGS, self::KIND_RESTORE, self::KIND_AI );

	/**
	 * Creates the operation; preview() and from_document() are the way in.
	 *
	 * @param string                    $id       Thirty-two lower-case hex digits; the first two are the slot.
	 * @param string                    $kind     One of KINDS.
	 * @param string                    $status   One of STATUSES.
	 * @param string                    $provider The provider ID, empty for none.
	 * @param int                       $actor    The user the writes of the current run are made for.
	 * @param int                       $owner    The user who asked for the preview.
	 * @param int                       $created  Unix time of the preview.
	 * @param int                       $updated  Unix time of the last change.
	 * @param int                       $expires  Unix time after which an unconfirmed preview is gone; 0 once it was confirmed.
	 * @param int                       $revision Number of changes of the stored operation, from 1.
	 * @param string                    $digest   The digest of the plan (32 hex digits).
	 * @param string                    $run      Sixteen hex digits of the current run, empty when none holds the operation.
	 * @param int                       $lease    Unix time the owner of the run must renew before; 0 when no run holds the operation.
	 * @param int                       $blog     The ID of the site the operation belongs to.
	 * @param string                    $site     The short hash of the home address of that site (up to 12 hex digits).
	 * @param array<string, mixed>      $request  The summary of the request: what was asked for, and the counts of what was found. It is the PRIVATE request of the stored operation: the one
	 *                                            exception to "no value of a field" is a bulk "set", which keeps, bounded and in the canonical form its field's module made, the value
	 *                                            it sets (and its type, subtype, field, mode and start) so that the server can make the next part from it without asking for the
	 *                                            value again (BulkPlanner::continuation()). No PUBLIC projection of an operation (OperationView) copies that value or any key it does
	 *                                            not name: every answer is rebuilt from a schema, whoever stored what.
	 * @param array<string, mixed>|null $next The cursor of the next part when the job is larger than one operation.
	 * @param string                    $code     The last reason word, empty for none.
	 * @param array<int, Item>          $items    The items. An operation has at least one, with ONE exception that the stored form permits and nothing else may make: the SCAN-ONLY part of a bulk
	 *                                            "set" (a bounded look at objects that found nothing to write), which has none and whose request carries the strict scan marker that
	 *                                            BulkPlanner::scan_request() accepts; it writes nothing, nothing in it promises a rollback and it is confirmed or cancelled like any preview.
	 *
	 * @phpstan-param list<Item> $items
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $kind,
		public readonly string $status,
		public readonly string $provider,
		public readonly int $actor,
		public readonly int $owner,
		public readonly int $created,
		public readonly int $updated,
		public readonly int $expires,
		public readonly int $revision,
		public readonly string $digest,
		public readonly string $run,
		public readonly int $lease,
		public readonly int $blog,
		public readonly string $site,
		public readonly array $request,
		public readonly ?array $next,
		public readonly string $code,
		public readonly array $items,
	) {
	}

	/**
	 * A new preview.
	 *
	 * @param string                    $id       The id (thirty-two hex digits, the first two the slot).
	 * @param string                    $kind     One of KINDS.
	 * @param string                    $provider The provider ID, empty for none.
	 * @param int                       $owner    The user who asked.
	 * @param array<int, Item>          $items    The items.
	 * @param int                       $now      Unix time.
	 * @param int                       $blog     The ID of the site the preview is made on.
	 * @param string                    $site     The short hash of the home address of that site.
	 * @param array<string, mixed>      $request  The summary of the request.
	 * @param array<string, mixed>|null $next     The cursor of the next part, null for none.
	 *
	 * @phpstan-param list<Item> $items
	 */
	public static function preview( string $id, string $kind, string $provider, int $owner, array $items, int $now, int $blog, string $site, array $request, ?array $next ): self {
		return new self(
			$id,
			$kind,
			self::PREVIEW,
			$provider,
			$owner,
			$owner,
			$now,
			$now,
			$now + Capacity::PREVIEW_TTL,
			1,
			self::digest_of( $kind, $provider, $request, $items ),
			'',
			0,
			$blog,
			$site,
			$request,
			$next,
			'',
			array_values( $items )
		);
	}

	/**
	 * The digest of a plan: the first 32 hex digits of the SHA-256 of the kind, the provider, the request and the target, the object and the field
	 * values of every item. A confirmation names it, so a confirmation of a different plan is refused.
	 *
	 * @param string               $kind     One of KINDS.
	 * @param string               $provider The provider ID.
	 * @param array<string, mixed> $request  The summary of the request.
	 * @param array<int, Item>     $items    The items.
	 *
	 * @phpstan-param list<Item> $items
	 */
	public static function digest_of( string $kind, string $provider, array $request, array $items ): string {
		$plan = array();

		foreach ( $items as $item ) {
			$plan[] = array(
				$item->target,
				$item->object_type,
				$item->object_id,
				$item->key,
				array_map( static fn ( FieldChange $field ): array => array( $field->field, $field->before, $field->after ), $item->fields ),
			);
		}

		return Canon::hash( array( $kind, $provider, $request, $plan ) );
	}

	/**
	 * A copy with some fields changed; the revision grows by one and the time of the change is set.
	 *
	 * @param array<string, mixed> $changes Property name => new value.
	 * @param int                  $now     Unix time.
	 */
	public function changed( array $changes, int $now ): self {
		$bump = array(
			'revision' => $this->revision + 1,
			'updated'  => $now,
		);

		return new self( ...array_merge( get_object_vars( $this ), $changes, $bump ) );
	}

	/**
	 * A copy with some items replaced and, in the same change, some other fields changed (the revision grows by one).
	 *
	 * @param array<int, Item>     $items   The items; each one names an index of the operation.
	 * @param int                  $now     Unix time.
	 * @param array<string, mixed> $changes More property changes (the lease, the status, the run).
	 *
	 * @phpstan-param list<Item> $items
	 */
	public function with_items( array $items, int $now, array $changes = array() ): self {
		$by_index = array();

		foreach ( $items as $item ) {
			$by_index[ $item->index ] = $item;
		}

		$all = array();

		foreach ( $this->items as $existing ) {
			$all[] = $by_index[ $existing->index ] ?? $existing;
		}

		return $this->changed( array_merge( $changes, array( 'items' => $all ) ), $now );
	}

	/**
	 * The item with an index, null when the operation has none.
	 *
	 * @param int $index The index.
	 */
	public function item( int $index ): ?Item {
		foreach ( $this->items as $item ) {
			if ( $item->index === $index ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Whether a run of the operation is in progress: an apply or a rollback.
	 */
	public function is_running(): bool {
		return self::APPLYING === $this->status || self::ROLLING_BACK === $this->status;
	}

	/**
	 * Whether a run holds the operation right now: it has a run token and a lease that has not run out.
	 *
	 * @param int $now Unix time.
	 */
	public function is_leased( int $now ): bool {
		return '' !== $this->run && $this->lease > $now;
	}

	/**
	 * How many items hold a promise of rollback.
	 */
	public function promised(): int {
		$count = 0;

		foreach ( $this->items as $item ) {
			if ( $item->promises_rollback() ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Whether any item waits for the apply.
	 */
	public function has_pending(): bool {
		foreach ( $this->items as $item ) {
			if ( Item::PENDING === $item->state ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether any item is claimed by a batch that has not said how it ended (a write that may have happened), for the apply or the rollback.
	 */
	public function has_claimed(): bool {
		foreach ( $this->items as $item ) {
			if ( Item::CLAIMED === $item->state || Item::UNDO_CLAIMED === $item->undo ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether any item waits for the rollback (written or uncertain, not taken back, not given up, and not claimed).
	 */
	public function has_undoable(): bool {
		foreach ( $this->items as $item ) {
			if ( $item->is_undoable() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether any item is kept as uncertain: a write that may have happened and that no recovery could judge.
	 */
	public function has_uncertain(): bool {
		foreach ( $this->items as $item ) {
			if ( Item::UNCERTAIN === $item->state ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the slot may drop the operation to make room: nothing is running, no item holds a promise of rollback or a claim, and a preview has run
	 * out of time. A released operation is evictable by this very rule: its items ended "released", so none promises a rollback and none is claimed (an
	 * item that was claimed ended uncertain with its claim dropped), while an operation that was only cancelled keeps its claims and its promises and is
	 * therefore never evictable until a person rolls it back or releases it. An uncertain item that was not released still promises its rollback.
	 *
	 * @param int $now Unix time.
	 */
	public function is_evictable( int $now ): bool {
		if ( self::PREVIEW === $this->status ) {
			return $this->expires < $now;
		}

		return ! $this->is_running() && '' === $this->run && 0 === $this->promised() && ! $this->has_claimed();
	}

	/**
	 * Whether the operation is in a final state: nothing more will run unless somebody starts a rollback.
	 */
	public function is_settled(): bool {
		return in_array( $this->status, array( self::COMPLETED, self::CANCELLED, self::ROLLED_BACK, self::RELEASED ), true );
	}

	/**
	 * How many items are in each state, how many fields are written, and how many rollbacks have each outcome. "uncertain" items are counted apart: they are
	 * never counted as applied, and their fields are not counted as written (it is not known which write happened). "released" counts the items whose rollback
	 * was given up on purpose.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		return self::count_items( $this->items );
	}

	/**
	 * The same counts for any list of items (the items a person may see, see OperationView).
	 *
	 * @param array<int, Item> $items The items.
	 * @return array<string, int>
	 *
	 * @phpstan-param list<Item> $items
	 */
	public static function count_items( array $items ): array {
		$counts = array(
			'objects'       => count( $items ),
			'pending'       => 0,
			'claimed'       => 0,
			'applied'       => 0,
			'uncertain'     => 0,
			'conflict'      => 0,
			'blocked'       => 0,
			'failed'        => 0,
			'skipped'       => 0,
			'fields'        => 0,
			'losses'        => 0,
			'undoing'       => 0,
			'undone'        => 0,
			'undo_partial'  => 0,
			'undo_conflict' => 0,
			'undo_failed'   => 0,
			'released'      => 0,
		);

		foreach ( $items as $item ) {
			++$counts[ $item->state ];
			$counts['losses'] += count( $item->losses );

			if ( Item::APPLIED === $item->state ) {
				$counts['fields'] += count( $item->changed_fields() );
			}

			if ( Item::UNDO_CLAIMED === $item->undo ) {
				++$counts['undoing'];
			} elseif ( Item::UNDO_DONE === $item->undo ) {
				++$counts['undone'];
			} elseif ( Item::UNDO_PARTIAL === $item->undo ) {
				++$counts['undo_partial'];
			} elseif ( Item::UNDO_CONFLICT === $item->undo ) {
				++$counts['undo_conflict'];
			} elseif ( Item::UNDO_FAILED === $item->undo ) {
				++$counts['undo_failed'];
			} elseif ( Item::UNDO_RELEASED === $item->undo ) {
				++$counts['released'];
			}
		}

		return $counts;
	}

	/**
	 * The text an operation that is in a run has at its head in the stored document: its id and its run side by side, as to_array() and the compact JSON
	 * writer make them. Quotes inside any stored string are escaped, so no text of a request can make this up; it can only be the head of the operation
	 * with that id and that run. This is the contract between the stored form and the statement that writes a target.
	 *
	 * @param string $id  The operation id.
	 * @param string $run The run token.
	 */
	public static function run_text( string $id, string $run ): string {
		return '"id":"' . $id . '","ru":"' . $run . '"';
	}

	/**
	 * The slot number an identifier names (its first two hex digits), null for a text that is no identifier or names no slot.
	 *
	 * @param string $id The operation id.
	 */
	public static function slot_of( string $id ): ?int {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $id ) ) {
			return null;
		}

		$slot = (int) hexdec( substr( $id, 0, 2 ) );

		return $slot < Capacity::SLOTS ? $slot : null;
	}

	/**
	 * A new identifier for a slot: two hex digits of the slot and thirty random ones.
	 *
	 * @param int $slot The slot number.
	 */
	public static function new_id( int $slot ): string {
		return sprintf( '%02x', $slot ) . bin2hex( random_bytes( 15 ) );
	}

	/**
	 * A new run token: sixteen random hex digits.
	 */
	public static function new_run(): string {
		return bin2hex( random_bytes( 8 ) );
	}

	/**
	 * The stored form.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		// The id and the run stand side by side at the head of the operation (run_text()): the statement that writes a target asks the database for exactly that text.
		return array(
			'v'  => self::VERSION,
			'id' => $this->id,
			'ru' => $this->run,
			'k'  => $this->kind,
			's'  => $this->status,
			'p'  => $this->provider,
			'ac' => $this->actor,
			'ow' => $this->owner,
			'cr' => $this->created,
			'up' => $this->updated,
			'ex' => $this->expires,
			'rv' => $this->revision,
			'dg' => $this->digest,
			'ls' => $this->lease,
			'bl' => $this->blog,
			'sh' => $this->site,
			'rq' => $this->request,
			'nx' => $this->next,
			'cd' => $this->code,
			'it' => array_map( static fn ( Item $item ): array => $item->to_array(), $this->items ),
		);
	}

	/**
	 * The stored text, null when it would be bigger than Capacity::JOURNAL_BYTES.
	 */
	public function to_document(): ?string {
		$text = Document::encode( $this->to_array() );

		return null === $text || strlen( $text ) > Capacity::JOURNAL_BYTES ? null : $text;
	}

	/**
	 * What a stored slot text is: the operation, an empty slot (null text) as null with state ABSENT, or a document of a newer version or a damaged one.
	 *
	 * @param string|null $raw The stored text.
	 * @return array{state: string, operation: self|null}
	 */
	public static function read( ?string $raw ): array {
		$read = Document::decode( $raw, self::VERSION );

		if ( Document::ABSENT === $read['state'] ) {
			return array(
				'state'     => Document::ABSENT,
				'operation' => null,
			);
		}

		if ( Document::CURRENT !== $read['state'] ) {
			return array(
				'state'     => $read['state'],
				'operation' => null,
			);
		}

		$operation = self::from_array( $read['data'] );

		// A document that does not read back as exactly the same text (an unknown key, a nested field this build does not know, a value that would be changed
		// on its way through) was written by something else or by a newer build: it is not read as an operation and never replaced, so nothing in it is pruned silently.
		if ( null === $operation || ! is_string( $raw ) || $operation->to_document() !== $raw ) {
			return array(
				'state'     => Document::INVALID,
				'operation' => null,
			);
		}

		return array(
			'state'     => Document::CURRENT,
			'operation' => $operation,
		);
	}

	/**
	 * An operation read from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw The decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$id       = $raw['id'] ?? null;
		$run      = $raw['ru'] ?? null;
		$kind     = $raw['k'] ?? null;
		$status   = $raw['s'] ?? null;
		$provider = $raw['p'] ?? null;
		$digest   = $raw['dg'] ?? null;
		$site     = $raw['sh'] ?? null;
		$code     = $raw['cd'] ?? null;
		$request  = $raw['rq'] ?? null;
		$next     = $raw['nx'] ?? null;
		$list     = $raw['it'] ?? null;
		$number   = array();

		foreach ( array( 'ac', 'ow', 'cr', 'up', 'ex', 'rv', 'ls', 'bl' ) as $key ) {
			$number[ $key ] = Document::int( $raw[ $key ] ?? null );
		}

		if ( ! is_string( $id ) || null === self::slot_of( $id ) || ! is_string( $run ) || 1 !== preg_match( '/^(?:[0-9a-f]{16})?$/D', $run ) ) {
			return null;
		}

		if ( ! is_string( $kind ) || ! in_array( $kind, self::KINDS, true ) || ! is_string( $status ) || ! in_array( $status, self::STATUSES, true ) || ! is_string( $provider ) || 1 !== preg_match( '/^[a-z]{0,16}$/D', $provider ) ) {
			return null;
		}

		if ( ! Canon::is_hash( $digest ) || ! is_string( $site ) || 1 !== preg_match( '/^[0-9a-f]{0,12}$/D', $site ) || ! is_string( $code ) || ( '' !== $code && ! Code::is_known( $code ) ) ) {
			return null;
		}

		if ( in_array( null, $number, true ) || (int) $number['rv'] < 1 || ! is_array( $request ) || ( array() !== $request && array_is_list( $request ) ) || ( null !== $next && ( ! is_array( $next ) || ( array() !== $next && array_is_list( $next ) ) ) ) ) {
			return null;
		}

		if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > Capacity::OBJECTS ) {
			return null;
		}

		$items = array();
		$seen  = array();

		foreach ( $list as $entry ) {
			$item = Item::from_array( $entry );

			if ( null === $item || isset( $seen[ $item->index ] ) ) {
				return null;
			}

			$seen[ $item->index ] = true;
			$items[]              = $item;
		}

		return new self( $id, $kind, $status, $provider, (int) $number['ac'], (int) $number['ow'], (int) $number['cr'], (int) $number['up'], (int) $number['ex'], (int) $number['rv'], $digest, $run, (int) $number['ls'], (int) $number['bl'], $site, $request, $next, $code, $items );
	}
}
