<?php
/**
 * One post of an operation: its state, its fingerprints and what is known about what happened to it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\MCP\Schema;

/**
 * The record of one post in the ledger. It carries no text of the post: the fingerprint of the body that was planned (before), the fingerprint
 * of the body that the planned changes make (after), how many changes there are, a code for what happened, and for a rollback the same in the
 * other direction. The changed fragments themselves (what a rollback needs) are in the journal of the post.
 *
 * State of the apply: PENDING (planned, nothing written), WRITING (claimed by a running batch; the write may or may not have reached the database,
 * which recovery decides by the fingerprint of the stored body), APPLIED, CONFLICT (the post changed since the preview, nothing written), BLOCKED (a
 * right or a rule stopped the write), FAILED (the write did not happen for a technical reason) and SKIPPED (nothing to do, with the reason).
 * State of the rollback of an applied post ("undo"): none, UNDOING (claimed), UNDONE, CONFLICT (the post changed since the apply, it was left as it
 * is) and FAILED.
 */
final class ObjectRow {

	public const PENDING  = 'pending';
	public const WRITING  = 'writing';
	public const APPLIED  = 'applied';
	public const CONFLICT = 'conflict';
	public const BLOCKED  = 'blocked';
	public const FAILED   = 'failed';
	public const SKIPPED  = 'skipped';
	public const STATES   = array( self::PENDING, self::WRITING, self::APPLIED, self::CONFLICT, self::BLOCKED, self::FAILED, self::SKIPPED );

	public const UNDO_NONE     = '';
	public const UNDO_WORKING  = 'undoing';
	public const UNDO_DONE     = 'undone';
	public const UNDO_CONFLICT = 'conflict';
	public const UNDO_FAILED   = 'failed';
	public const UNDO_STATES   = array( self::UNDO_NONE, self::UNDO_WORKING, self::UNDO_DONE, self::UNDO_CONFLICT, self::UNDO_FAILED );

	/**
	 * Most reasons that are counted for one post (the rest are summed in the last one).
	 */
	public const MAX_SKIPS = 4;

	/**
	 * Most targets of one post.
	 */
	public const MAX_TARGETS = 8;

	/**
	 * Most times a row is claimed by batches in one run.
	 */
	public const MAX_TRIES = 3;

	/**
	 * Creates the row; planned(), skipped() and from_array() are the way in.
	 *
	 * @param int                $post      The post.
	 * @param string             $state     One of STATES.
	 * @param string             $code      What happened, a Code word, empty for none.
	 * @param int                $edits     Changes planned for the post.
	 * @param string             $before    Fingerprint of the body that was planned, empty for a post that was not planned.
	 * @param string             $after     Fingerprint of the body the changes make, empty for a post that was not planned.
	 * @param string             $undo      One of UNDO_STATES.
	 * @param string             $undo_code What happened to the rollback of the post, a Code word, empty for none.
	 * @param array<string, int> $skips     Occurrences that were not changed and why: reason => count, at most MAX_SKIPS reasons.
	 * @param array<int, int>    $targets   The posts that the new links point to.
	 * @param int                $time      Unix time of the last change of the row.
	 * @param int                $tries     How many times a batch claimed the row for the current run (a row is claimed at most MAX_TRIES times, so an interruption that repeats cannot loop for ever).
	 * @param string             $claim     The token of the batch that holds the row (a Claim: forty-eight hex digits, the run it belongs to and 128 random bits) while it is WRITING or its rollback is UNDOING, empty otherwise. The state alone is not proof of who holds a row: only the batch that claimed it, or a recovery that saw this very token, may settle it.
	 */
	public function __construct(
		public readonly int $post,
		public readonly string $state,
		public readonly string $code,
		public readonly int $edits,
		public readonly string $before,
		public readonly string $after,
		public readonly string $undo,
		public readonly string $undo_code,
		public readonly array $skips,
		public readonly array $targets,
		public readonly int $time,
		public readonly int $tries = 0,
		public readonly string $claim = '',
	) {
	}

	/**
	 * A post with changes planned.
	 *
	 * @param int                $post    The post.
	 * @param int                $edits   Changes planned.
	 * @param string             $before  Fingerprint of the body that was planned.
	 * @param string             $after   Fingerprint of the body the changes make.
	 * @param array<string, int> $skips   Occurrences that were not changed and why.
	 * @param array<int, int>    $targets The posts the new links point to.
	 * @param int                $time    Unix time.
	 */
	public static function planned( int $post, int $edits, string $before, string $after, array $skips, array $targets, int $time ): self {
		return new self( $post, self::PENDING, '', $edits, $before, $after, self::UNDO_NONE, '', self::bounded( $skips ), array_slice( array_values( array_unique( $targets ) ), 0, self::MAX_TARGETS ), $time );
	}

	/**
	 * A post that is not edited, with the reason.
	 *
	 * @param int                $post  The post.
	 * @param string             $code  The reason, a Code word.
	 * @param array<string, int> $skips Occurrences that were not changed and why.
	 * @param int                $time  Unix time.
	 */
	public static function skipped( int $post, string $code, array $skips, int $time ): self {
		return new self( $post, self::SKIPPED, $code, 0, '', '', self::UNDO_NONE, '', self::bounded( $skips ), array(), $time );
	}

	/**
	 * A copy with some fields changed.
	 *
	 * @param array<string, mixed> $changes Property name => new value.
	 */
	public function with( array $changes ): self {
		return new self( ...array_merge( get_object_vars( $this ), $changes ) );
	}

	/**
	 * Whether a rollback of this post is still promised: it was written and not taken back, or it may have been written.
	 */
	public function promises_rollback(): bool {
		return self::WRITING === $this->state || ( self::APPLIED === $this->state && self::UNDO_DONE !== $this->undo );
	}

	/**
	 * Whether the row has reached the end of the apply: nothing more will be written for it.
	 */
	public function is_settled(): bool {
		return self::PENDING !== $this->state && self::WRITING !== $this->state;
	}

	/**
	 * The stored form.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$row = array(
			'i' => $this->post,
			'z' => $this->claim,
			's' => $this->state,
			'c' => $this->code,
			'n' => $this->edits,
			'b' => $this->before,
			'a' => $this->after,
			'u' => $this->undo,
			'k' => $this->undo_code,
			'r' => $this->skips,
			'g' => $this->targets,
			't' => $this->time,
			'y' => $this->tries,
		);

		// The claim stands right after the post in the stored text, and only while a batch holds the row: the write of a post asks the database for exactly that text
		// (claim_text()), so a row that was settled, released or claimed again by another batch no longer matches (see ContentWriter).
		if ( '' === $this->claim ) {
			unset( $row['z'] );
		}

		if ( array() === $this->skips ) {
			unset( $row['r'] );
		}

		if ( array() === $this->targets ) {
			unset( $row['g'] );
		}

		return $row;
	}

	/**
	 * The text a row that is held by a claim has in the stored ledger: the post and the claim, side by side, as to_array() and the compact JSON writer of the ledger make them. This
	 * is the contract between the stored form and the statement that writes a post body (ContentWriter): it is built here, next to the code that decides the order of the keys, and
	 * a test of the stored document pins it.
	 *
	 * @param int    $post  The post.
	 * @param string $claim The claim (a Claim).
	 */
	public static function claim_text( int $post, string $claim ): string {
		return '"i":' . $post . ',"z":"' . $claim . '"';
	}

	/**
	 * A row read from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw Decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$post   = Document::int( $raw['i'] ?? null, 1, Schema::MAX_ID );
		$state  = $raw['s'] ?? null;
		$code   = $raw['c'] ?? null;
		$edits  = Document::int( $raw['n'] ?? null, 0, Capacity::EDITS );
		$before = $raw['b'] ?? null;
		$after  = $raw['a'] ?? null;
		$undo   = $raw['u'] ?? null;
		$undoc  = $raw['k'] ?? null;
		$time   = Document::int( $raw['t'] ?? null );
		$tries  = Document::int( $raw['y'] ?? 0, 0, 9 );
		$claim  = $raw['z'] ?? '';
		$skips  = self::stored_skips( $raw['r'] ?? array() );
		$tg     = self::stored_targets( $raw['g'] ?? array() );

		if ( null === $post || null === $edits || null === $time || null === $tries || null === $skips || null === $tg ) {
			return null;
		}

		if ( ! in_array( $state, self::STATES, true ) || ! in_array( $undo, self::UNDO_STATES, true ) || ! Code::is_valid( $code ) || ! Code::is_valid( $undoc ) ) {
			return null;
		}

		foreach ( array( $before, $after ) as $fingerprint ) {
			if ( '' !== $fingerprint && ! Fingerprint::is_valid( $fingerprint ) ) {
				return null;
			}
		}

		if ( ! is_string( $code ) || ! is_string( $before ) || ! is_string( $after ) || ! is_string( $undoc ) || ! is_string( $claim ) || ( '' !== $claim && ! Claim::is_valid( $claim ) ) ) {
			return null;
		}

		return new self( $post, $state, $code, $edits, $before, $after, $undo, $undoc, $skips, $tg, $time, $tries, $claim );
	}

	/**
	 * The skip counts reduced to at most MAX_SKIPS reasons; the smallest are summed under "other".
	 *
	 * @param array<string, int> $skips Reason => count.
	 * @return array<string, int>
	 */
	private static function bounded( array $skips ): array {
		$clean = array();

		foreach ( $skips as $reason => $count ) {
			if ( 1 === preg_match( '/^[a-z0-9_]{1,24}$/D', (string) $reason ) && $count > 0 ) {
				$clean[ (string) $reason ] = min( 100000, $count );
			}
		}

		arsort( $clean );

		if ( count( $clean ) <= self::MAX_SKIPS ) {
			return $clean;
		}

		$kept  = array_slice( $clean, 0, self::MAX_SKIPS - 1, true );
		$other = array_sum( array_slice( $clean, self::MAX_SKIPS - 1, null, true ) );

		$kept['other'] = $other;

		return $kept;
	}

	/**
	 * The skip counts of a stored row, null when they are not exactly that form.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array<string, int>|null
	 */
	private static function stored_skips( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && array_is_list( $raw ) ) || count( $raw ) > self::MAX_SKIPS ) {
			return null;
		}

		$skips = array();

		foreach ( $raw as $reason => $count ) {
			if ( ! is_string( $reason ) || 1 !== preg_match( '/^[a-z0-9_]{1,24}$/D', $reason ) || null === Document::int( $count, 1, 100000 ) ) {
				return null;
			}

			$skips[ $reason ] = $count;
		}

		return $skips;
	}

	/**
	 * The targets of a stored row, null when they are not exactly a short list of post IDs.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array<int, int>|null
	 */
	private static function stored_targets( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::MAX_TARGETS ) {
			return null;
		}

		foreach ( $raw as $id ) {
			if ( null === Document::int( $id, 1, Schema::MAX_ID ) ) {
				return null;
			}
		}

		return $raw;
	}
}
