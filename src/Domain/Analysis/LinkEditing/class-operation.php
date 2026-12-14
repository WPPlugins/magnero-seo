<?php
/**
 * One operation of the ledger: a previewed, running or finished link change over a bounded list of posts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Document;

/**
 * The header and the rows of one operation. An operation is created by a preview (status PREVIEW, with an expiry), becomes APPLYING when a person
 * confirms exactly that preview, ends COMPLETED (every post is settled, some of them possibly with a conflict or a block), CANCELLED (stopped by a
 * person; what was already written stays written and can be rolled back) or goes ROLLING_BACK and ROLLED_BACK. RELEASING is the explicit give-up of the rollback:
 * it is entered by a compare-and-swap BEFORE any journal entry is removed, every other action (confirm, resume, roll back, run) refuses an operation in it, and a release that
 * was interrupted is finished by asking for it again. The "revision" grows with every
 * change of the stored operation, and a confirmation names the revision and the digest it saw, so a confirmation of an outdated or a different
 * preview is refused. The "run" is a random token of the current run (an apply or a rollback): the queue job of an older run carries an older token
 * and can never claim another post. "actor" is the user the writes of the run are made for; their rights are asked again before each post.
 *
 * "blog" is the ID of the site the operation belongs to (get_current_blog_id() when the preview was made): the rows and the journals of a post only mean something on
 * that site, and a run, a rollback or a release refuses an operation that is read on another one (a database copied to another site, a network switch).
 *
 * Stored form, in this order: id, ru run (16 hex digits or empty; it stands right after the id, see run_text()), k kind, s status, ac actor, ow owner, cr created, up updated,
 * ex expires, rv revision, dg digest (32 hex digits), rq request summary, o rows, bl site (blog) ID (0 for an operation made before sites were told apart).
 */
final class Operation {

	public const PREVIEW      = 'preview';
	public const APPLYING     = 'applying';
	public const COMPLETED    = 'completed';
	public const CANCELLED    = 'cancelled';
	public const ROLLING_BACK = 'rolling_back';
	public const ROLLED_BACK  = 'rolled_back';
	public const RELEASING    = 'releasing';
	public const STATUSES     = array( self::PREVIEW, self::APPLYING, self::COMPLETED, self::CANCELLED, self::ROLLING_BACK, self::ROLLED_BACK, self::RELEASING );

	/**
	 * Creates the operation; preview() and from_array() are the way in.
	 *
	 * @param string                $id       Thirty-two lower-case hex digits.
	 * @param string                $kind     One of EditRequest::KINDS.
	 * @param string                $status   One of STATUSES.
	 * @param int                   $actor    The user the writes of the current run are made for.
	 * @param int                   $owner    The user who asked for the preview.
	 * @param int                   $created  Unix time of the preview.
	 * @param int                   $updated  Unix time of the last change.
	 * @param int                   $expires  Unix time after which an unconfirmed preview is gone; 0 once it was confirmed.
	 * @param int                   $revision Number of changes of the stored operation, from 1.
	 * @param string                $digest   The first 32 digits of the fingerprint of the plan.
	 * @param string                $run      Sixteen hex digits of the current run, empty when none is running.
	 * @param array<string, mixed>  $request  The summary of the request (EditRequest::summary()).
	 * @param array<int, ObjectRow> $rows     The posts.
	 * @param int                   $blog     The ID of the site the operation belongs to, 0 when it was not told.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $kind,
		public readonly string $status,
		public readonly int $actor,
		public readonly int $owner,
		public readonly int $created,
		public readonly int $updated,
		public readonly int $expires,
		public readonly int $revision,
		public readonly string $digest,
		public readonly string $run,
		public readonly array $request,
		public readonly array $rows,
		public readonly int $blog = 0,
	) {
	}

	/**
	 * A new preview.
	 *
	 * @param string                $id      The id (thirty-two hex digits).
	 * @param EditRequest           $request The request.
	 * @param int                   $owner   The user who asked.
	 * @param array<int, ObjectRow> $rows    The posts.
	 * @param string                $digest  The digest of the plan.
	 * @param int                   $now     Unix time.
	 * @param int                   $blog    The ID of the site the preview is made on.
	 */
	public static function preview( string $id, EditRequest $request, int $owner, array $rows, string $digest, int $now, int $blog = 0 ): self {
		return new self( $id, $request->kind, self::PREVIEW, $owner, $owner, $now, $now, $now + Capacity::PREVIEW_TTL, 1, $digest, '', $request->summary(), array_values( $rows ), $blog );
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
	 * A copy with one row replaced (the revision grows by one).
	 *
	 * @param ObjectRow $row The row; the post it names must be in the operation.
	 * @param int       $now Unix time.
	 */
	public function with_row( ObjectRow $row, int $now ): self {
		return $this->with_rows( array( $row ), $now );
	}

	/**
	 * A copy with some rows replaced (the revision grows by one).
	 *
	 * @param array<int, ObjectRow> $rows The rows; each names a post of the operation.
	 * @param int                   $now  Unix time.
	 */
	public function with_rows( array $rows, int $now ): self {
		$by_post = array();

		foreach ( $rows as $row ) {
			$by_post[ $row->post ] = $row;
		}

		$all = array();

		foreach ( $this->rows as $existing ) {
			$all[] = $by_post[ $existing->post ] ?? $existing;
		}

		return $this->changed( array( 'rows' => $all ), $now );
	}

	/**
	 * The row of a post, null when the operation has none.
	 *
	 * @param int $post The post.
	 */
	public function find( int $post ): ?ObjectRow {
		foreach ( $this->rows as $row ) {
			if ( $row->post === $post ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * The request, null when the stored summary is not readable.
	 */
	public function request(): ?EditRequest {
		return EditRequest::from_summary( $this->request );
	}

	/**
	 * Whether a run of the operation is in progress: an apply or a rollback.
	 */
	public function is_running(): bool {
		return self::APPLYING === $this->status || self::ROLLING_BACK === $this->status;
	}

	/**
	 * How many posts hold a promise of rollback: written and not taken back, or possibly written.
	 */
	public function promised(): int {
		$count = 0;

		foreach ( $this->rows as $row ) {
			if ( $row->promises_rollback() ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Whether any post is waiting for the apply.
	 */
	public function has_pending(): bool {
		foreach ( $this->rows as $row ) {
			if ( ObjectRow::PENDING === $row->state ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether any post is claimed by a batch that has not said how it ended (a write that may have happened).
	 */
	public function has_in_flight(): bool {
		foreach ( $this->rows as $row ) {
			if ( ObjectRow::WRITING === $row->state || ObjectRow::UNDO_WORKING === $row->undo ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether any applied post is waiting for the rollback (written, not taken back, and not claimed).
	 */
	public function has_undoable(): bool {
		foreach ( $this->rows as $row ) {
			if ( ObjectRow::APPLIED === $row->state && ObjectRow::UNDO_NONE === $row->undo ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the ledger may drop the operation to make room: nothing is running, no rollback is promised, and a preview has run out of time.
	 *
	 * @param int $now Unix time.
	 */
	public function is_evictable( int $now ): bool {
		if ( self::PREVIEW === $this->status ) {
			return $this->expires < $now;
		}

		return ! $this->is_running() && 0 === $this->promised();
	}

	/**
	 * How many posts are in each state, how many changes are written, and how many rollbacks have each outcome.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		$counts = array(
			'objects'       => count( $this->rows ),
			'pending'       => 0,
			'writing'       => 0,
			'applied'       => 0,
			'conflict'      => 0,
			'blocked'       => 0,
			'failed'        => 0,
			'skipped'       => 0,
			'edits'         => 0,
			'undoing'       => 0,
			'undone'        => 0,
			'undo_conflict' => 0,
			'undo_failed'   => 0,
		);

		foreach ( $this->rows as $row ) {
			++$counts[ $row->state ];

			if ( ObjectRow::APPLIED === $row->state ) {
				$counts['edits'] += $row->edits;
			}

			if ( ObjectRow::UNDO_WORKING === $row->undo ) {
				++$counts['undoing'];
			} elseif ( ObjectRow::UNDO_DONE === $row->undo ) {
				++$counts['undone'];
			} elseif ( ObjectRow::UNDO_CONFLICT === $row->undo ) {
				++$counts['undo_conflict'];
			} elseif ( ObjectRow::UNDO_FAILED === $row->undo ) {
				++$counts['undo_failed'];
			}
		}

		return $counts;
	}

	/**
	 * The stored form.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		// The id and the run stand side by side at the head of the operation (run_text()): the statement that writes a post body asks the database for exactly that text.
		return array(
			'id' => $this->id,
			'ru' => $this->run,
			'k'  => $this->kind,
			's'  => $this->status,
			'ac' => $this->actor,
			'ow' => $this->owner,
			'cr' => $this->created,
			'up' => $this->updated,
			'ex' => $this->expires,
			'rv' => $this->revision,
			'dg' => $this->digest,
			'rq' => $this->request,
			'o'  => array_map( static fn ( ObjectRow $row ): array => $row->to_array(), $this->rows ),
			'bl' => $this->blog,
		);
	}

	/**
	 * The text an operation that is in a run has at its head in the stored ledger: its id and its run side by side, as to_array() and the compact JSON writer of the ledger make
	 * them. Quotes inside any stored string are escaped, so no text of a request can make this up; it can only be the head of the operation with that id and that run. This is the
	 * contract between the stored form and the statement that writes a post body (ContentWriter), and a test of the stored document pins it.
	 *
	 * @param string $id  The operation id.
	 * @param string $run The run token.
	 */
	public static function run_text( string $id, string $run ): string {
		return '"id":"' . $id . '","ru":"' . $run . '"';
	}

	/**
	 * An operation read from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw Decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$id     = $raw['id'] ?? null;
		$kind   = $raw['k'] ?? null;
		$status = $raw['s'] ?? null;
		$digest = $raw['dg'] ?? null;
		$run    = $raw['ru'] ?? null;
		$rows   = $raw['o'] ?? null;
		$number = array();

		foreach ( array( 'ac', 'ow', 'cr', 'up', 'ex', 'rv', 'bl' ) as $key ) {
			$number[ $key ] = Document::int( $raw[ $key ] ?? ( 'bl' === $key ? 0 : null ) );
		}

		if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $id ) || ! in_array( $kind, EditRequest::KINDS, true ) || ! in_array( $status, self::STATUSES, true ) ) {
			return null;
		}

		if ( ! is_string( $digest ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $digest ) || ! is_string( $run ) || 1 !== preg_match( '/^(?:[0-9a-f]{16})?$/D', $run ) ) {
			return null;
		}

		if ( in_array( null, $number, true ) || (int) $number['rv'] < 1 || ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > Capacity::OBJECTS || ! is_array( $raw['rq'] ?? null ) || null === EditRequest::from_summary( $raw['rq'] ) ) {
			return null;
		}

		$list = array();
		$seen = array();

		foreach ( $rows as $entry ) {
			$row = ObjectRow::from_array( $entry );

			if ( null === $row || isset( $seen[ $row->post ] ) ) {
				return null;
			}

			$seen[ $row->post ] = true;
			$list[]             = $row;
		}

		return new self( $id, $kind, $status, (int) $number['ac'], (int) $number['ow'], (int) $number['cr'], (int) $number['up'], (int) $number['ex'], (int) $number['rv'], $digest, $run, $raw['rq'], $list, (int) $number['bl'] );
	}
}
