<?php
/**
 * The previews, the drafts and the batches of the AI suggestions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

use MagneroSEO\Domain\Portability\Canon;

/**
 * The versioned document that keeps the three things a suggestion goes through, each as plain data, in one row (the numbers come from ONE counter, so an identifier is never used by two of them):
 *
 *  - A PREVIEW is the state before any content has left the site: who asked, for which object and kind, the digest of the exact payload (both request bodies), the digest of the content, the worst-case ceiling of the
 *    tokens, and when it expires (Limits::PREVIEW_TTL). It holds NO content and no text of a request: the payload is made again from the stored object when it is shown or run, and only a payload with the same digest is ever
 *    sent. The CONSENT of a person to this payload and this ceiling is recorded on the preview (the person and the time) and is good for ONE call: the preview is SPENT by it, whatever the call ends in, so a consent can never
 *    pay for a second call, a retry or a second suggestion.
 *  - A DRAFT is what a call produced and the validator accepted: the suggestion, what it was made from (the digests of the content and of the payload, the model, the version of the prompts, the revision of the settings),
 *    the usage the answer reported and the ledger call it was paid from. It is PENDING until a person approves it SEPARATELY (a second consent, to the write of this suggestion into this object), and then ends APPLIED, or
 *    UNCHANGED (the approved value already exists, with no content write), REJECTED (a person said no) or STALE (what it was made from is gone: the content changed, or the model or the prompts did). A draft that was approved while the way to write it is not wired stays PENDING, never "applied".
 *    Between PENDING and APPLIED a draft is APPLYING: the approval CLAIMS it by compare-and-swap BEFORE the write (its "apply" row is then {status: "applying", op, at, user}, "op" being the operation identifier, the idempotency
 *    key of the write, chosen before the call), so that nothing else can take it while the object may be written: a rejection is refused, a second approval writes nothing, and it is never swept, dropped to make room or
 *    hidden by the retention. A write that is known not to have happened gives the claim back (PENDING again); a write that ended APPLIED is recorded by compare-and-swap on the same operation; any other end keeps the claim
 *    until it is reconciled (see Applier).
 *  - A BATCH is a list of previews of ONE kind made for several objects at once, with one digest over the digests of all of them and one ceiling over all of them, so that a person consents once to the whole payload and
 *    the whole cost and the run takes the previews in order, a few at a time (Limits::BATCH_PER_RUN). What a batch got before it stopped (the quota ended, a call failed) stays: drafts that were made are kept, and nothing
 *    is written because a batch ran.
 *
 * The document is bounded in its count (Limits::PREVIEWS_MAX, DRAFTS_MAX, BATCHES_MAX) and in its bytes (Limits::DRAFTS_BYTES): when it is full, the oldest rows that nothing waits for are dropped first (spent previews,
 * then drafts that are applied, unchanged, rejected or stale, then terminal batches; previews referenced by a retained batch stay until its envelope is removed), and a draft that is still pending or a preview
 * that is still open is never dropped to make room; when nothing can be dropped the new row is refused ("full"). Previews and batches that expired and drafts older than the days of the settings are dropped too, pending
 * drafts included (a suggestion nobody looked at is not kept for ever), but never a draft that is being written (APPLYING). What is past its time is also HIDDEN by live(), the view every read of the facade uses with the
 * clock and the days of the settings as they are now, so that nothing past its time is listed, read or approved just because no new preview swept it yet.
 *
 * Stored form, in this order: version, revision, next_id, previews, drafts, batches. Versions 1 and 2 remain readable without writes; version 3 adds bounded generation jobs and cancellation.
 *
 * @phpstan-type Preview array{id: int, user: int, kind: string, otype: string, oid: int, at: int, ex: int, digest: string, content: string, ceiling: int, consent: int|null, state: string, draft: int, word: string}
 * @phpstan-type Basis array{content: string, model: string, prompt: string, settings: int, payload: string}
 * @phpstan-type Apply array{status: string, op: string, at: int, user: int}
 * @phpstan-type Draft array{id: int, kind: string, otype: string, oid: int, user: int, at: int, state: string, basis: Basis, suggestion: array{kind: string, values: array<string, mixed>, flags: list<string>}, usage: array{input: int, output: int, call: int}, apply: Apply|null}
 * @phpstan-type Batch array{id: int, user: int, kind: string, items: list<int>, digest: string, ceiling: int, at: int, ex: int, cancelled: bool}
 */
final class Drafts implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 3;

	/**
	 * The states of a preview.
	 */
	public const OPEN      = 'open';
	public const CONSENTED = 'consented';
	public const SPENT     = 'spent';
	public const PREVIEWS  = array( self::OPEN, self::CONSENTED, self::SPENT );

	/**
	 * The states of a draft.
	 */
	public const PENDING   = 'pending';
	public const APPLYING  = 'applying';
	public const APPLIED   = 'applied';
	public const UNCHANGED = 'unchanged';
	public const REJECTED  = 'rejected';
	public const STALE     = 'stale';
	public const DRAFTS    = array( self::PENDING, self::APPLYING, self::APPLIED, self::UNCHANGED, self::REJECTED, self::STALE );

	/**
	 * The word of the "apply" row of a claim (a draft that is being written).
	 */
	public const CLAIM = 'applying';

	/**
	 * The keys of each kind of row, in the order they are stored.
	 */
	private const PREVIEW_KEYS = array( 'id', 'user', 'kind', 'otype', 'oid', 'at', 'ex', 'digest', 'content', 'ceiling', 'consent', 'state', 'draft', 'word' );
	private const DRAFT_KEYS   = array( 'id', 'kind', 'otype', 'oid', 'user', 'at', 'state', 'basis', 'suggestion', 'usage', 'apply' );
	private const BASIS_KEYS   = array( 'content', 'model', 'prompt', 'settings', 'payload' );
	private const APPLY_KEYS   = array( 'status', 'op', 'at', 'user' );
	private const BATCH_KEYS   = array( 'id', 'user', 'kind', 'items', 'digest', 'ceiling', 'at', 'ex', 'cancelled' );

	/**
	 * Creates the value; defaults() and from_stored() are the way in.
	 *
	 * @param int   $revision The revision.
	 * @param int   $next_id  The identifier the next row gets.
	 * @param array $previews The previews, oldest first.
	 * @param array $drafts   The drafts, oldest first.
	 * @param array $batches  The batches, oldest first.
	 *
	 * @phpstan-param list<Preview> $previews
	 * @phpstan-param list<Draft> $drafts
	 * @phpstan-param list<Batch> $batches
	 */
	private function __construct(
		private readonly int $revision,
		private readonly int $next_id,
		private readonly array $previews,
		private readonly array $drafts,
		private readonly array $batches,
	) {
	}

	/**
	 * The document of a site that has no row yet.
	 */
	public static function defaults(): self {
		return new self( 0, 1, array(), array(), array() );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( ! Shape::exact( $document, array( 'version', 'revision', 'next_id', 'previews', 'drafts', 'batches' ) ) || 'current' !== self::version_state( $document ) ) {
			return null;
		}

		if ( ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! Shape::whole( $document['next_id'], 1, 2147483647 ) || ! Shape::list_of( $document['previews'], $document['version'] < 3 ? 20 : Limits::PREVIEWS_MAX ) || ! Shape::list_of( $document['drafts'], Limits::DRAFTS_MAX ) || ! Shape::list_of( $document['batches'], Limits::BATCHES_MAX ) ) {
			return null;
		}

		$previews = array();
		$drafts   = array();
		$batches  = array();
		$ids      = array();

		foreach ( $document['previews'] as $row ) {
			$read = self::read_preview( $row, $document['next_id'] );

			if ( null === $read || isset( $ids[ $read['id'] ] ) ) {
				return null;
			}

			$ids[ $read['id'] ] = true;
			$previews[]         = $read;
		}

		foreach ( $document['drafts'] as $row ) {
			$read = self::read_draft( $row, $document['next_id'] );

			if ( null === $read || isset( $ids[ $read['id'] ] ) || ( 1 === $document['version'] && self::UNCHANGED === $read['state'] ) ) {
				return null;
			}

			$ids[ $read['id'] ] = true;
			$drafts[]           = $read;
		}

		foreach ( $document['batches'] as $row ) {
			$read = self::read_batch( $row, $document['next_id'], $document['version'] );

			if ( null === $read || isset( $ids[ $read['id'] ] ) ) {
				return null;
			}

			$ids[ $read['id'] ] = true;
			$batches[]          = $read;
		}

		return new self( $document['revision'], $document['next_id'], $previews, $drafts, $batches );
	}

	/**
	 * Accepts the original document for read-through migration; future versions stay closed.
	 *
	 * @param array<array-key, mixed> $document Decoded stored document.
	 */
	public static function version_state( array $document ): string {
		return in_array( $document['version'] ?? null, array( 1, 2 ), true ) ? 'current' : Shape::version_state( $document, self::VERSION );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'next_id'  => $this->next_id,
			'previews' => $this->previews,
			'drafts'   => $this->drafts,
			'batches'  => $this->batches,
		);
	}

	/**
	 * The revision.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The identifier the next row gets.
	 */
	public function next_id(): int {
		return $this->next_id;
	}

	/**
	 * The previews, oldest first.
	 *
	 * @return list<Preview>
	 */
	public function previews(): array {
		return $this->previews;
	}

	/**
	 * The drafts, oldest first.
	 *
	 * @return list<Draft>
	 */
	public function drafts(): array {
		return $this->drafts;
	}

	/**
	 * The batches, oldest first.
	 *
	 * @return list<Batch>
	 */
	public function batches(): array {
		return $this->batches;
	}

	/**
	 * One preview, null when there is none with the identifier.
	 *
	 * @param int $id The identifier.
	 * @return Preview|null
	 */
	public function preview( int $id ): ?array {
		foreach ( $this->previews as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * One draft, null when there is none with the identifier.
	 *
	 * @param int $id The identifier.
	 * @return Draft|null
	 */
	public function draft( int $id ): ?array {
		foreach ( $this->drafts as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * One batch, null when there is none with the identifier.
	 *
	 * @param int $id The identifier.
	 * @return Batch|null
	 */
	public function batch( int $id ): ?array {
		foreach ( $this->batches as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * How many previews, drafts (by state) and batches there are.
	 *
	 * @return array{previews: int, drafts: array<string, int>, batches: int}
	 */
	public function counts(): array {
		$drafts = array_fill_keys( self::DRAFTS, 0 );

		foreach ( $this->drafts as $row ) {
			++$drafts[ $row['state'] ];
		}

		return array(
			'previews' => count( $this->previews ),
			'drafts'   => $drafts,
			'batches'  => count( $this->batches ),
		);
	}

	/**
	 * The document without what is past its time: the previews that expired, the drafts older than the days of the settings and the batches that expired. Nothing that was written to an object is touched, and a draft that
	 * is being written (APPLYING) is never dropped. The same document when there is nothing to drop; otherwise the next revision, to be written.
	 *
	 * @param int $now  The Unix time.
	 * @param int $days The days a draft is kept.
	 */
	public function swept( int $now, int $days ): self {
		$kept = $this->kept( $now, $days );

		if ( count( $kept['previews'] ) === count( $this->previews ) && count( $kept['drafts'] ) === count( $this->drafts ) && count( $kept['batches'] ) === count( $this->batches ) ) {
			return $this;
		}

		return new self( $this->revision + 1, $this->next_id, $kept['previews'], $kept['drafts'], $kept['batches'] );
	}

	/**
	 * The document as every READ sees it: without what is past its time at this moment, by the same rule as swept() (same boundary, same exemptions), but with the revision of what is stored, because it is a view and is never
	 * written. The same document when nothing is past its time.
	 *
	 * @param int $now  The Unix time (the clock of the caller).
	 * @param int $days The days a draft is kept (the settings as they are now).
	 */
	public function live( int $now, int $days ): self {
		$kept = $this->kept( $now, $days );

		if ( count( $kept['previews'] ) === count( $this->previews ) && count( $kept['drafts'] ) === count( $this->drafts ) && count( $kept['batches'] ) === count( $this->batches ) ) {
			return $this;
		}

		return new self( $this->revision, $this->next_id, $kept['previews'], $kept['drafts'], $kept['batches'] );
	}

	/**
	 * Whether a draft is past its retention: made "days" days ago or earlier. A draft that is being written (APPLYING) never is: its write may have happened, so it has to stay where it can be reconciled.
	 *
	 * @param array $draft A stored draft.
	 * @param int   $now   The Unix time.
	 * @param int   $days  The days a draft is kept.
	 *
	 * @phpstan-param Draft $draft
	 */
	public static function expired( array $draft, int $now, int $days ): bool {
		return self::APPLYING !== $draft['state'] && $draft['at'] <= $now - $days * 86400;
	}

	/**
	 * What is not past its time: the one rule of swept() and of live().
	 *
	 * @param int $now  The Unix time.
	 * @param int $days The days a draft is kept.
	 * @return array{previews: list<Preview>, drafts: list<Draft>, batches: list<Batch>}
	 */
	private function kept( int $now, int $days ): array {
		// A preview whose call is running outlives its expiry for twice the lease of the ledger: the call ends by writing its outcome on it.
		return array(
			'previews' => array_values( array_filter( $this->previews, static fn ( array $row ): bool => $row['ex'] > $now || ( self::SPENT === $row['state'] && 'running' === $row['word'] && $row['ex'] + 2 * Limits::LEASE > $now ) ) ),
			'drafts'   => array_values( array_filter( $this->drafts, static fn ( array $row ): bool => ! self::expired( $row, $now, $days ) ) ),
			'batches'  => array_values( array_filter( $this->batches, static fn ( array $row ): bool => $row['ex'] > $now ) ),
		);
	}

	/**
	 * The document with a new preview, which gets the next identifier. "full" when the document cannot take it (see the class comment).
	 *
	 * @param int    $user    The person who asked.
	 * @param string $kind    The kind.
	 * @param string $otype   The type of the object ("post" or "attachment").
	 * @param int    $oid     The object.
	 * @param string $digest  The digest of the payload.
	 * @param string $content The digest of the content.
	 * @param int    $ceiling The worst-case tokens of the call.
	 * @param int    $now     The Unix time.
	 * @return array{doc: self, id: int}|string
	 */
	public function with_preview( int $user, string $kind, string $otype, int $oid, string $digest, string $content, int $ceiling, int $now ): array|string {
		if ( $this->revision >= 2147483647 || $this->next_id >= 2147483647 ) {
			return 'invalid';
		}

		$row = array(
			'id'      => $this->next_id,
			'user'    => $user,
			'kind'    => $kind,
			'otype'   => $otype,
			'oid'     => $oid,
			'at'      => $now,
			'ex'      => $now + Limits::PREVIEW_TTL,
			'digest'  => $digest,
			'content' => $content,
			'ceiling' => $ceiling,
			'consent' => null,
			'state'   => self::OPEN,
			'draft'   => 0,
			'word'    => '',
		);

		if ( null === self::read_preview( $row, $this->next_id + 1 ) ) {
			return 'invalid';
		}

		$base = new self( $this->revision + 1, $this->next_id + 1, array_merge( $this->previews, array( $row ) ), $this->drafts, $this->batches );
		$fit  = $base->fitted( $row['id'] );

		return null === $fit ? 'full' : array(
			'doc' => $fit,
			'id'  => $row['id'],
		);
	}

	/**
	 * The document with the consent of a person recorded on an open preview that has not expired. Null when there is no such preview.
	 *
	 * @param int $id   The preview.
	 * @param int $user The person who consents (it has to be the one who asked).
	 * @param int $now  The Unix time.
	 */
	public function with_consent( int $id, int $user, int $now ): ?self {
		$row = $this->preview( $id );

		if ( null === $row || self::OPEN !== $row['state'] || $row['user'] !== $user || $row['ex'] <= $now ) {
			return null;
		}

		$row['consent'] = $now;
		$row['state']   = self::CONSENTED;

		return $this->with_row( 'previews', $row );
	}

	/**
	 * The document with a preview spent: its consent has paid for the call, whatever the call ended in. The draft the call made (0 for none) and the fixed word of what happened ("" when it made a draft) are kept. Null when
	 * the preview is not one that was consented to.
	 *
	 * @param int    $id    The preview.
	 * @param int    $draft The draft it produced, 0 for none.
	 * @param string $word  A fixed word, empty when a draft was made.
	 */
	public function with_spent( int $id, int $draft, string $word ): ?self {
		$row = $this->preview( $id );

		if ( null === $row || self::CONSENTED !== $row['state'] || ! Shape::token( '' === $word ? 'x' : $word, 40 ) ) {
			return null;
		}

		$row['state'] = self::SPENT;
		$row['draft'] = $draft;
		$row['word']  = $word;

		return $this->with_row( 'previews', $row );
	}

	/**
	 * The document with the end of a call written on a preview that was claimed (spent with the word "running"): the draft it produced (0 for none) and the fixed word of what happened (empty when a draft was made).
	 * Null when the preview is not one that is running.
	 *
	 * @param int    $id    The preview.
	 * @param int    $draft The draft it produced, 0 for none.
	 * @param string $word  A fixed word, empty when a draft was made.
	 */
	public function with_outcome( int $id, int $draft, string $word ): ?self {
		$row = $this->preview( $id );

		if ( null === $row || self::SPENT !== $row['state'] || 'running' !== $row['word'] || ! Shape::token( '' === $word ? 'x' : $word, 40 ) ) {
			return null;
		}

		$row['draft'] = $draft;
		$row['word']  = $word;

		return $this->with_row( 'previews', $row );
	}

	/**
	 * The document with a new draft, which gets the next identifier. "full" when the document cannot take it, "invalid" when it is not a draft.
	 *
	 * @param int        $user    The person who consented to the call.
	 * @param array      $preview The preview it came from.
	 * @param array      $basis   What it was made from.
	 * @param Suggestion $made    The suggestion.
	 * @param int        $input   The input tokens the answer reported.
	 * @param int        $output  The output tokens the answer reported.
	 * @param int        $call    The call of the ledger it was paid from.
	 * @param int        $now     The Unix time.
	 * @return array{doc: self, id: int}|string
	 *
	 * @phpstan-param Preview $preview
	 * @phpstan-param Basis $basis
	 */
	public function with_draft( int $user, array $preview, array $basis, Suggestion $made, int $input, int $output, int $call, int $now ): array|string {
		$row = array(
			'id'         => $this->next_id,
			'kind'       => $preview['kind'],
			'otype'      => $preview['otype'],
			'oid'        => $preview['oid'],
			'user'       => $user,
			'at'         => $now,
			'state'      => self::PENDING,
			'basis'      => $basis,
			'suggestion' => $made->to_array(),
			'usage'      => array(
				'input'  => $input,
				'output' => $output,
				'call'   => $call,
			),
			'apply'      => null,
		);

		if ( null === self::read_draft( $row, $this->next_id + 1 ) ) {
			return 'invalid';
		}

		$base = new self( $this->revision + 1, $this->next_id + 1, $this->previews, array_merge( $this->drafts, array( $row ) ), $this->batches );
		$fit  = $base->fitted( $row['id'] );

		return null === $fit ? 'full' : array(
			'doc' => $fit,
			'id'  => $row['id'],
		);
	}

	/**
	 * The document with a pending draft rejected or stale. Only a PENDING draft can move: a draft that is being written (APPLYING) cannot be taken from the write by a rejection or by a change of what it was made from, and a
	 * draft is never APPLIED by this method (that is with_applied(), which needs the claim).
	 *
	 * @param int    $id    The draft.
	 * @param string $state REJECTED or STALE.
	 */
	public function with_draft_state( int $id, string $state ): ?self {
		$row = $this->draft( $id );

		if ( null === $row || self::PENDING !== $row['state'] || ! in_array( $state, array( self::REJECTED, self::STALE ), true ) ) {
			return null;
		}

		$row['state'] = $state;
		$row['apply'] = null;

		return $this->with_row( 'drafts', $row );
	}

	/**
	 * The document with a pending draft CLAIMED for a write: it is APPLYING, and its "apply" row is the claim {status: "applying", op, at, user}. Null when the draft is not pending, or the operation is not 32 hexadecimal
	 * characters, or the person is not a person. The claim is made BEFORE the applier is called, by the compare-and-swap of the store, so that of two approvals only one gets it.
	 *
	 * @param int    $id   The draft.
	 * @param int    $user The person who approved it.
	 * @param string $op   The operation identifier, the idempotency key of the write (32 hexadecimal characters), chosen before the call.
	 * @param int    $now  The Unix time.
	 */
	public function with_claim( int $id, int $user, string $op, int $now ): ?self {
		$row = $this->draft( $id );

		if ( null === $row || self::PENDING !== $row['state'] || $user < 1 || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $op ) ) {
			return null;
		}

		$row['state'] = self::APPLYING;
		$row['apply'] = array(
			'status' => self::CLAIM,
			'op'     => $op,
			'at'     => $now,
			'user'   => $user,
		);

		return $this->with_row( 'drafts', $row );
	}

	/**
	 * The document with the claim of a draft that is being written taken again by a person who reconciles it: the SAME operation, the time of the claim and the person renewed. Null when the draft is not APPLYING, the
	 * operation is not the one of its claim, or the claim is still inside its lease (the attempt that holds it may still be writing), so that of two approvals that find a claim past its lease only one resumes it.
	 *
	 * @param int    $id    The draft.
	 * @param string $op    The operation identifier of the claim.
	 * @param int    $user  The person who approves it now.
	 * @param int    $now   The Unix time.
	 * @param int    $lease The seconds a claim holds the write (Limits::APPLY_LEASE).
	 */
	public function with_reclaim( int $id, string $op, int $user, int $now, int $lease ): ?self {
		$row = $this->draft( $id );

		if ( null === $row || self::APPLYING !== $row['state'] || null === $row['apply'] || $row['apply']['op'] !== $op || $row['apply']['at'] + $lease > $now || $user < 1 ) {
			return null;
		}

		$row['apply'] = array(
			'status' => self::CLAIM,
			'op'     => $op,
			'at'     => $now,
			'user'   => $user,
		);

		return $this->with_row( 'drafts', $row );
	}

	/**
	 * The document with the claim of a draft given back: it is PENDING again with no claim. Only for a write that is KNOWN not to have happened (the applier said so). Null when the draft is not APPLYING or its claim is
	 * not the one with this operation.
	 *
	 * @param int    $id The draft.
	 * @param string $op The operation identifier of the claim.
	 */
	public function with_release( int $id, string $op ): ?self {
		$row = $this->draft( $id );

		if ( null === $row || self::APPLYING !== $row['state'] || null === $row['apply'] || $row['apply']['op'] !== $op ) {
			return null;
		}

		$row['state'] = self::PENDING;
		$row['apply'] = null;

		return $this->with_row( 'drafts', $row );
	}

	/**
	 * The document with a draft that is being written recorded as APPLIED, with the result of the write. Null when the draft is not APPLYING, its claim is not the one with this operation, or the result is not a result of
	 * the write that is stored (its status is the word of a write, never the word of a claim).
	 *
	 * @param int    $id    The draft.
	 * @param string $op    The operation identifier of the claim.
	 * @param array  $apply The result of the write: the word, the operation that holds the journal, the time and the person.
	 *
	 * @phpstan-param Apply $apply
	 */
	public function with_applied( int $id, string $op, array $apply ): ?self {
		$row  = $this->draft( $id );
		$done = self::read_apply( $apply );

		if ( null === $row || self::APPLYING !== $row['state'] || null === $row['apply'] || $row['apply']['op'] !== $op || null === $done || in_array( $done['status'], array( self::CLAIM, ApplyResult::UNCHANGED ), true ) ) {
			return null;
		}

		$row['state'] = self::APPLIED;
		$row['apply'] = $done;

		return $this->with_row( 'drafts', $row );
	}

	/**
	 * Settles an exact claim as already matching, without recording a content write.
	 *
	 * @param int    $id Draft identifier.
	 * @param string $op Operation holding the claim.
	 * @param array  $apply Proven no-write result with the same operation and actor.
	 * @phpstan-param Apply $apply
	 */
	public function with_unchanged( int $id, string $op, array $apply ): ?self {
		if ( $this->revision >= 2147483647 ) {
			return null;
		}
		$row  = $this->draft( $id );
		$done = self::read_apply( $apply );
		if ( null === $row || self::APPLYING !== $row['state'] || null === $row['apply'] || $row['apply']['op'] !== $op || null === $done || ApplyResult::UNCHANGED !== $done['status'] || $done['op'] !== $op || $done['user'] !== $row['apply']['user'] || $done['at'] < $row['apply']['at'] ) {
			return null;
		}
		$row['state'] = self::UNCHANGED;
		$row['apply'] = $done;
		return $this->with_row( 'drafts', $row );
	}

	/**
	 * The document with a new batch of previews that exist, are open, are of one kind, belong to one person and have not expired, with the digest over theirs. "invalid" when it is not such a batch, "full" when the
	 * document cannot take it.
	 *
	 * @param array $items The previews.
	 * @param int   $now   The Unix time.
	 * @return array{doc: self, id: int}|string
	 *
	 * @phpstan-param list<int> $items
	 */
	public function with_batch( array $items, int $now ): array|string {
		if ( $this->revision >= 2147483647 || $this->next_id >= 2147483647 || ! Shape::list_of( $items, Limits::GENERATION_ITEMS ) || array() === $items || count( array_unique( $items, SORT_REGULAR ) ) !== count( $items ) || ! Shape::whole( $now, 0, 4102444800 - Limits::GENERATION_TTL ) ) {
			return 'invalid';
		}

		foreach ( $this->batches as $existing ) {
			if ( array_intersect( $items, $existing['items'] ) ) {
				return 'invalid';
			}
		}

		$user    = 0;
		$kind    = '';
		$ceiling = 0;
		$digests = array();

		foreach ( $items as $id ) {
			$row = is_int( $id ) ? $this->preview( $id ) : null;

			if ( null === $row || self::OPEN !== $row['state'] || $row['ex'] <= $now || ( '' !== $kind && ( $row['kind'] !== $kind || $row['user'] !== $user ) ) ) {
				return 'invalid';
			}

			$user = $row['user'];
			$kind = $row['kind'];
			if ( $ceiling > PHP_INT_MAX - $row['ceiling'] ) {
				return 'invalid';
			}

			$ceiling  += $row['ceiling'];
			$digests[] = $row['digest'];
		}

		$row      = array(
			'id'        => $this->next_id,
			'user'      => $user,
			'kind'      => $kind,
			'items'     => array_values( $items ),
			'digest'    => self::batch_digest( $digests ),
			'ceiling'   => $ceiling,
			'at'        => $now,
			'ex'        => $now + Limits::GENERATION_TTL,
			'cancelled' => false,
		);
		$previews = $this->previews;
		foreach ( $previews as $at => $preview ) {
			if ( in_array( $preview['id'], $items, true ) ) {
				$previews[ $at ]['ex'] = $row['ex'];
			}
		}
		$base = new self( $this->revision + 1, $this->next_id + 1, $previews, $this->drafts, array_merge( $this->batches, array( $row ) ) );
		$fit  = $base->fitted( $row['id'] );

		return null === $fit ? 'full' : array(
			'doc' => $fit,
			'id'  => $row['id'],
		);
	}

	/**
	 * The digest of a batch: SHA-256 of the digests of its previews in order, as 64 hexadecimal characters.
	 *
	 * @param array $digests The digests of the payloads.
	 *
	 * @phpstan-param list<string> $digests
	 */
	public static function batch_digest( array $digests ): string {
		return hash( 'sha256', (string) Canon::encode( $digests ) );
	}

	/**
	 * The document with the consent of the person recorded on every open preview of a batch (one consent to the whole payload and the whole cost). Null when the batch is gone or expired, was made by another person, or a
	 * preview of it is not open any more.
	 *
	 * @param int $id   The batch.
	 * @param int $user The person who consents.
	 * @param int $now  The Unix time.
	 */
	public function with_batch_consent( int $id, int $user, int $now ): ?self {
		$batch = $this->batch( $id );

		if ( null === $batch || ! $this->batch_bound( $batch ) || $batch['cancelled'] || $batch['user'] !== $user || $batch['ex'] <= $now || $this->revision > 2147483647 - count( $batch['items'] ) ) {
			return null;
		}

		$next = $this;

		foreach ( $batch['items'] as $item ) {
			$next = $next->with_consent( $item, $user, $now );

			if ( null === $next ) {
				return null;
			}
		}

		return $next;
	}

	/**
	 * Cancels only work that has not claimed a call; running calls and outcomes stay intact.
	 *
	 * @param int $id   The batch identifier.
	 * @param int $user The owner cancelling it.
	 */
	public function with_batch_cancel( int $id, int $user ): ?self {
		$batch = $this->batch( $id );
		if ( null === $batch || $batch['user'] !== $user || ! $this->batch_bound( $batch ) ) {
			return null;
		}
		if ( $batch['cancelled'] ) {
			return $this;
		}
		if ( $this->revision >= 2147483647 ) {
			return null;
		}
		$previews = $this->previews;
		foreach ( $previews as $at => $row ) {
			if ( in_array( $row['id'], $batch['items'], true ) && self::SPENT !== $row['state'] ) {
				$previews[ $at ]['state'] = self::SPENT;
				$previews[ $at ]['word']  = 'cancelled';
				$previews[ $at ]['draft'] = 0;
			}
		}
		$batches = $this->batches;
		foreach ( $batches as $at => $row ) {
			if ( $row['id'] === $id ) {
				$batches[ $at ]['cancelled'] = true;
			}
		}
		return new self( $this->revision + 1, $this->next_id, $previews, $this->drafts, $batches );
	}

	/**
	 * The document with one row replaced (the revision grows by one).
	 *
	 * @param string $name 'previews' or 'drafts'.
	 * @param array  $row  The new row (a Preview or a Draft).
	 *
	 * @phpstan-param Preview|Draft $row
	 */
	private function with_row( string $name, array $row ): self {
		$previews = $this->previews;
		$drafts   = $this->drafts;

		if ( 'previews' === $name ) {
			foreach ( $previews as $at => $found ) {
				if ( $found['id'] === $row['id'] ) {
					$previews[ $at ] = $row;
				}
			}
		} else {
			foreach ( $drafts as $at => $found ) {
				if ( $found['id'] === $row['id'] ) {
					$drafts[ $at ] = $row;
				}
			}
		}

		return new self( $this->revision + 1, $this->next_id, $previews, $drafts, $this->batches );
	}

	/**
	 * The document made to fit its bounds by dropping what nothing waits for (see the class comment), keeping the row that was just added; null when it cannot be made to fit.
	 *
	 * @param int $keep The identifier of the row that was just added and has to stay.
	 */
	private function fitted( int $keep ): ?self {
		$doc = $this;

		for ( $guard = 0; $guard < 400; ++$guard ) {
			if ( count( $doc->previews ) <= Limits::PREVIEWS_MAX && count( $doc->drafts ) <= Limits::DRAFTS_MAX && count( $doc->batches ) <= Limits::BATCHES_MAX && $doc->size() <= Limits::DRAFTS_BYTES ) {
				return $doc;
			}

			$next = $doc->dropped( $keep );

			if ( null === $next ) {
				return null;
			}

			$doc = $next;
		}

		return null;
	}

	/**
	 * The document without its first droppable row, null when there is none. Spent previews go first, then drafts that are applied, rejected or stale, then batches, and never a row that still waits (a pending draft, a
	 * draft that is being written, an open preview or a running one).
	 *
	 * @param int $keep The identifier of the row that has to stay.
	 */
	private function dropped( int $keep ): ?self {
		foreach ( $this->previews as $at => $row ) {
			if ( self::SPENT === $row['state'] && 'running' !== $row['word'] && $row['id'] !== $keep && ! $this->referenced( $row['id'] ) ) {
				$previews = $this->previews;

				unset( $previews[ $at ] );

				return new self( $this->revision, $this->next_id, array_values( $previews ), $this->drafts, $this->batches );
			}
		}

		foreach ( $this->drafts as $at => $row ) {
			if ( self::PENDING !== $row['state'] && self::APPLYING !== $row['state'] && $row['id'] !== $keep ) {
				$drafts = $this->drafts;

				unset( $drafts[ $at ] );

				return new self( $this->revision, $this->next_id, $this->previews, array_values( $drafts ), $this->batches );
			}
		}

		foreach ( $this->batches as $at => $row ) {
			if ( $row['id'] !== $keep && ! $this->batch_waiting( $row ) ) {
				$batches = $this->batches;

				unset( $batches[ $at ] );

				return new self( $this->revision, $this->next_id, $this->previews, $this->drafts, array_values( $batches ) );
			}
		}

		return null;
	}

	/**
	 * Whether present members belong to this owner and kind and no other batch shares them.
	 * Missing historical members remain visible to the caller as incomplete work.
	 *
	 * @param array $batch The batch.
	 * @phpstan-param Batch $batch
	 */
	private function batch_bound( array $batch ): bool {
		foreach ( $batch['items'] as $id ) {
			$row = $this->preview( $id );
			if ( null !== $row && ( $row['user'] !== $batch['user'] || $row['kind'] !== $batch['kind'] ) ) {
				return false;
			}
		}
		foreach ( $this->batches as $other ) {
			if ( $other['id'] !== $batch['id'] && array_intersect( $batch['items'], $other['items'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a retained batch still needs this preview to explain its progress.
	 *
	 * @param int $id The preview identifier.
	 */
	private function referenced( int $id ): bool {
		foreach ( $this->batches as $batch ) {
			if ( in_array( $id, $batch['items'], true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether dropping this batch would hide waiting or unaccounted-for work.
	 *
	 * @param array $batch The batch.
	 * @phpstan-param Batch $batch
	 */
	private function batch_waiting( array $batch ): bool {
		foreach ( $batch['items'] as $id ) {
			$row = $this->preview( $id );
			if ( null === $row || self::SPENT !== $row['state'] || 'running' === $row['word'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The size of the stored text of the document, in bytes (a document that cannot be written is counted as too large).
	 */
	private function size(): int {
		$text = Canon::encode( $this->to_array() );

		return null === $text ? PHP_INT_MAX : strlen( $text );
	}

	/**
	 * Reads a preview strictly.
	 *
	 * @param mixed $row     The stored row.
	 * @param int   $next_id The identifier the next row gets: every row is older.
	 * @return Preview|null
	 */
	private static function read_preview( mixed $row, int $next_id ): ?array {
		if ( ! Shape::exact( $row, self::PREVIEW_KEYS ) || ! Shape::whole( $row['id'], 1, $next_id - 1 ) || ! Shape::whole( $row['user'], 1, 2147483647 ) || ! Kind::is( $row['kind'] ) || ! Shape::word( $row['otype'], array( 'post', 'attachment' ) ) || Kind::object_type( $row['kind'] ) !== $row['otype'] ) {
			return null;
		}

		if ( ! Shape::whole( $row['oid'], 1, 2147483647 ) || ! Shape::whole( $row['at'], 0, 4102444800 ) || ! Shape::whole( $row['ex'], 0, 4102444800 ) || ! Shape::hex( $row['digest'], 64 ) || ! Shape::hex( $row['content'], 64 ) || ! Shape::whole( $row['ceiling'], 1, PHP_INT_MAX ) ) {
			return null;
		}

		if ( ! ( null === $row['consent'] || Shape::whole( $row['consent'], 0, 4102444800 ) ) || ! Shape::word( $row['state'], self::PREVIEWS ) || ! Shape::whole( $row['draft'], 0, 2147483647 ) || ! is_string( $row['word'] ) || ( '' !== $row['word'] && ! Shape::token( $row['word'], 40 ) ) ) {
			return null;
		}

		if ( ( null === $row['consent'] ) !== ( self::OPEN === $row['state'] ) && self::SPENT !== $row['state'] ) {
			return null;
		}

		return array(
			'id'      => $row['id'],
			'user'    => $row['user'],
			'kind'    => $row['kind'],
			'otype'   => $row['otype'],
			'oid'     => $row['oid'],
			'at'      => $row['at'],
			'ex'      => $row['ex'],
			'digest'  => $row['digest'],
			'content' => $row['content'],
			'ceiling' => $row['ceiling'],
			'consent' => $row['consent'],
			'state'   => $row['state'],
			'draft'   => $row['draft'],
			'word'    => $row['word'],
		);
	}

	/**
	 * Reads a draft strictly.
	 *
	 * @param mixed $row     The stored row.
	 * @param int   $next_id The identifier the next row gets: every row is older.
	 * @return Draft|null
	 */
	private static function read_draft( mixed $row, int $next_id ): ?array {
		if ( ! Shape::exact( $row, self::DRAFT_KEYS ) || ! Shape::whole( $row['id'], 1, $next_id - 1 ) || ! Kind::is( $row['kind'] ) || ! Shape::word( $row['otype'], array( 'post', 'attachment' ) ) || Kind::object_type( $row['kind'] ) !== $row['otype'] ) {
			return null;
		}

		if ( ! Shape::whole( $row['oid'], 1, 2147483647 ) || ! Shape::whole( $row['user'], 1, 2147483647 ) || ! Shape::whole( $row['at'], 0, 4102444800 ) || ! Shape::word( $row['state'], self::DRAFTS ) ) {
			return null;
		}

		$basis = $row['basis'];
		$usage = $row['usage'];

		if ( ! Shape::exact( $basis, self::BASIS_KEYS ) || ! Shape::hex( $basis['content'], 64 ) || ! Models::has( $basis['model'] ) || ! is_string( $basis['prompt'] ) || 1 !== preg_match( '/^p[0-9]{1,4}$/D', $basis['prompt'] ) || ! Shape::whole( $basis['settings'], 0, 2147483647 ) || ! Shape::hex( $basis['payload'], 64 ) ) {
			return null;
		}

		if ( ! Shape::exact( $usage, array( 'input', 'output', 'call' ) ) || ! Shape::whole( $usage['input'], 0, PHP_INT_MAX ) || ! Shape::whole( $usage['output'], 0, PHP_INT_MAX ) || ! Shape::whole( $usage['call'], 0, 2147483647 ) ) {
			return null;
		}

		$made = Suggestion::from_stored( $row['suggestion'] );

		if ( null === $made || $made->kind !== $row['kind'] ) {
			return null;
		}

		$apply = self::read_apply( $row['apply'] );

		// Claims and settled write/no-write results have an apply row. An unchanged result is never proof of a content write.
		$has_apply = in_array( $row['state'], array( self::APPLIED, self::APPLYING, self::UNCHANGED ), true );

		if ( ( null !== $row['apply'] ) !== $has_apply || ( null !== $row['apply'] && null === $apply ) ) {
			return null;
		}

		if ( null !== $apply && ( self::APPLYING === $row['state'] ) !== ( self::CLAIM === $apply['status'] ) ) {
			return null;
		}

		if ( null !== $apply && ApplyResult::UNCHANGED === $apply['status'] && self::UNCHANGED !== $row['state'] ) {
			return null;
		}

		if ( self::APPLYING === $row['state'] && null !== $apply && ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $apply['op'] ) || $apply['user'] < 1 ) ) {
			return null;
		}

		if ( self::UNCHANGED === $row['state'] && ( null === $apply || ApplyResult::UNCHANGED !== $apply['status'] || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $apply['op'] ) || $apply['user'] < 1 ) ) {
			return null;
		}

		return array(
			'id'         => $row['id'],
			'kind'       => $row['kind'],
			'otype'      => $row['otype'],
			'oid'        => $row['oid'],
			'user'       => $row['user'],
			'at'         => $row['at'],
			'state'      => $row['state'],
			'basis'      => array(
				'content'  => $basis['content'],
				'model'    => $basis['model'],
				'prompt'   => $basis['prompt'],
				'settings' => $basis['settings'],
				'payload'  => $basis['payload'],
			),
			'suggestion' => $made->to_array(),
			'usage'      => array(
				'input'  => $usage['input'],
				'output' => $usage['output'],
				'call'   => $usage['call'],
			),
			'apply'      => $apply,
		);
	}

	/**
	 * Reads the result of the write of a draft strictly: null for none, or a result.
	 *
	 * @param mixed $row The stored value.
	 * @return Apply|null
	 */
	private static function read_apply( mixed $row ): ?array {
		if ( ! Shape::exact( $row, self::APPLY_KEYS ) || ! Shape::token( $row['status'], 20 ) || ! is_string( $row['op'] ) || 1 !== preg_match( '/^[0-9a-f]{0,32}$/D', $row['op'] ) || ! Shape::whole( $row['at'], 0, 4102444800 ) || ! Shape::whole( $row['user'], 0, 2147483647 ) ) {
			return null;
		}

		return array(
			'status' => $row['status'],
			'op'     => $row['op'],
			'at'     => $row['at'],
			'user'   => $row['user'],
		);
	}

	/**
	 * Reads a batch strictly.
	 *
	 * @param mixed $row     The stored row.
	 * @param int   $next_id The identifier the next row gets: every row is older.
	 * @param int   $version The original stored version.
	 * @return Batch|null
	 */
	private static function read_batch( mixed $row, int $next_id, int $version ): ?array {
		$keys = $version < 3 ? array_slice( self::BATCH_KEYS, 0, -1 ) : self::BATCH_KEYS;
		if ( ! Shape::exact( $row, $keys ) || ! Shape::whole( $row['id'], 1, $next_id - 1 ) || ! Shape::whole( $row['user'], 1, 2147483647 ) || ! Kind::is( $row['kind'] ) || ! Shape::list_of( $row['items'], $version < 3 ? 20 : Limits::GENERATION_ITEMS ) || array() === $row['items'] || count( array_unique( $row['items'], SORT_REGULAR ) ) !== count( $row['items'] ) || ( $version >= 3 && ! is_bool( $row['cancelled'] ) ) ) {
			return null;
		}

		foreach ( $row['items'] as $item ) {
			if ( ! Shape::whole( $item, 1, 2147483647 ) ) {
				return null;
			}
		}

		if ( ! Shape::hex( $row['digest'], 64 ) || ! Shape::whole( $row['ceiling'], 1, PHP_INT_MAX ) || ! Shape::whole( $row['at'], 0, 4102444800 ) || ! Shape::whole( $row['ex'], 0, 4102444800 ) ) {
			return null;
		}

		return array(
			'id'        => $row['id'],
			'user'      => $row['user'],
			'kind'      => $row['kind'],
			'items'     => $row['items'],
			'digest'    => $row['digest'],
			'ceiling'   => $row['ceiling'],
			'at'        => $row['at'],
			'ex'        => $row['ex'],
			'cancelled' => $version < 3 ? false : $row['cancelled'],
		);
	}
}
