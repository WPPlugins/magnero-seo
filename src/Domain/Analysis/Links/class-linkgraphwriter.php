<?php
/**
 * Writes the graph changes of one source post so that a scan that stops, repeats or is overtaken cannot leave a stray entry behind.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

use Closure;
use Throwable;

/**
 * The link graph is spread over documents that are written one at a time (the incoming list of every target and the record of the
 * source), and no write can span two of them. This class makes a change of one source safe anyway, with the only primitive the store has,
 * a compare-and-swap on one document:
 *
 *  1. CLAIM. Before any target is touched, the source's own document is changed in one write: its claim number moves on and its journal
 *     lists every post whose incoming list is about to change, added to the posts an earlier attempt left in the journal. From here on,
 *     whatever happens (a failed write, a crash, a scan that is overtaken), the record of the source names every post that may hold an
 *     entry of it that the record's links do not account for, so a later scan or forget of that source can take such an entry back.
 *  2. WRITE. Each target is changed by a callback that first reads the source's document again, fresh from the store, and applies the change
 *     only while the claim number is still the one this run wrote. The store applies a change with a compare-and-swap on the text it read
 *     before it called the callback, so the check and the write cannot be separated by another writer.
 *  3. COMMIT. The record of the source is changed in one write that only applies while the claim number is still ours: its links are those of
 *     the scan, the journal is empty and the claim number moves on. A run that stopped before this keeps its journal.
 *
 * A run that finds a journal (an earlier attempt that stopped, failed or is still going) is a RECOVERY: it makes every post of the journal and
 * every post it writes match the new links, and it moves the revision of every document of those posts that exists, even when the document
 * would not otherwise change. That change of text is what makes a write that an overtaken run had already decided on fail its compare-and-swap;
 * the overtaken run then reads the source again, sees the claim number has moved and stops with SUPERSEDED. A write that is not yet decided
 * stops at the claim check. A write that was made before the recovery began is in the journal, so the recovery takes it back. A document that
 * does not exist when a recovery looks at it cannot hold an entry; the entry of a source is only ever written into a document that exists
 * (the empty one is created first, without the entry), so a run that creates it after the recovery looked meets the claim check next.
 *
 * A claim is held by its number AND by a token the run chose for itself (LinksDocument::$claim_token): the number is a counter that starts again
 * when a document is deleted and made anew, the token is never chosen twice, so a run that stalled cannot mistake the claim of another run for its own.
 *
 * Damaged state fails closed. A document of a newer version and a damaged one (text this build does not read, or more than one row of the key) are
 * never changed by this class and never taken for "none": a source whose document is damaged stops the run before, between or after any of its writes
 * (`source_damaged`), a target whose document is damaged is not changed and keeps its place in the journal (`target_damaged`), and the bytes stay as
 * they are. What this cannot do: the journal of a source lives in the source's own document, so entries that a run wrote before its source's document
 * was damaged or deleted are no longer on record; they are rebuilt away by the next full scan (a new generation starts every list again).
 *
 * Limits, on purpose: the journal never has more than LinksDocument::MAX_JOURNAL posts; when it would, the posts of the old journal are
 * cleaned first (in the same call), and when that cannot be completed the call fails with JOURNAL_FULL and the journal keeps what is left, so
 * every retry makes progress and nothing is dropped. A post is changed only when its document is readable; a document of a newer version is
 * never written, and a source whose document cannot be changed is reported, not worked around.
 */
final class LinkGraphWriter {

	/**
	 * Reason: another scan or forget of the same source changed its record first, or a newer scan generation began; nothing outdated was stored.
	 */
	public const SUPERSEDED = 'superseded';

	/**
	 * Reason: earlier incomplete scans of the source left more posts in its journal than can be recorded, and they could not all be cleaned now.
	 */
	public const JOURNAL_FULL = 'journal_full';

	/**
	 * Reason: the claim number of the source is at the top of its range; nothing is written rather than a number being used twice.
	 */
	public const CLAIM_EXHAUSTED = 'claim_exhausted';

	/**
	 * Reason: the document of the source is damaged, so nothing more is written and the document is left as it is.
	 */
	public const SOURCE_DAMAGED = 'source_damaged';

	/**
	 * Reason: the document of a target is damaged, so the link was not registered in it; the target stays in the journal of the source.
	 */
	public const TARGET_DAMAGED = 'target_damaged';

	private const HELD           = 'held';
	private const LOST           = 'lost';
	private const SOURCE_BLOCKED = 'source_blocked';
	private const UNKNOWN        = 'unknown';

	/**
	 * Makes the token of a claim.
	 *
	 * @var Closure
	 * @phpstan-var Closure(): string
	 */
	private readonly Closure $tokens;

	/**
	 * Creates the writer.
	 *
	 * @param LinkStore    $store  The stored documents.
	 * @param Closure|null $tokens Makes a token for a claim (LinksDocument::TOKEN_PATTERN); the default is random. A test passes one that counts.
	 *
	 * @phpstan-param (Closure(): string)|null $tokens
	 */
	public function __construct( private readonly LinkStore $store, ?Closure $tokens = null ) {
		$this->tokens = $tokens ?? static fn (): string => bin2hex( random_bytes( 8 ) );
	}

	/**
	 * The document of a post as it is stored right now: a fresh read of the exact row, never the cache.
	 *
	 * @param int $post_id Post id.
	 * @return array{status: string, document: LinksDocument|null} UNCHANGED when it could be read (the document is null when there is none), BLOCKED for a document of a newer version, DAMAGED for a damaged one (null as well, but NOT "none": a caller must not start a record there), FAILED when the store could not say.
	 */
	public function fresh( int $post_id ): array {
		$seen = null;

		$status = $this->store->update(
			$post_id,
			static function ( ?LinksDocument $document ) use ( &$seen ): ?LinksDocument {
				$seen = $document;

				return null;
			}
		);

		return array(
			'status'   => $status,
			'document' => LinkStore::UNCHANGED === $status ? $seen : null,
		);
	}

	/**
	 * Runs the change of one source.
	 *
	 * @param int      $source     Source post id.
	 * @param int      $generation Scan generation the entries belong to.
	 * @param callable $plan       Receives the stored document of the source (null when there is none) and returns the posts to change: post id => the anchor to register the source with, or null to take the source out of its list. Every post of the journal must be among them.
	 * @param callable $finish     Receives the document of the source when its changes are to be recorded (null when there is none) and returns the document to store, or null for no change.
	 * @return array{status: string, reason: string, failed: array<int, int>} A LinkStore status (UPDATED, UNCHANGED, BLOCKED or FAILED); the reason when it is not a success (source_blocked, source_failed, target_blocked, target_failed, superseded, journal_full); the ids of the posts that were not changed.
	 *
	 * @phpstan-param callable(LinksDocument|null): array<int, string|null> $plan
	 * @phpstan-param callable(LinksDocument|null): (LinksDocument|null) $finish
	 */
	public function run( int $source, int $generation, callable $plan, callable $finish ): array {
		// A journal that outgrew its limit is cleaned first, once; the plan is then made again from what is stored.
		return $this->attempt( $source, $generation, $plan, $finish, true ) ?? $this->attempt( $source, $generation, $plan, $finish, false ) ?? self::outcome( LinkStore::FAILED, self::JOURNAL_FULL );
	}

	/**
	 * One round of run(): read the source, plan, and write.
	 *
	 * @param int      $source     Source post id.
	 * @param int      $generation Scan generation.
	 * @param callable $plan       See run().
	 * @param callable $finish     See run().
	 * @param bool     $may_clean  Whether a journal that would be too long is cleaned (then null is returned so that the caller plans again) or refused.
	 * @return array{status: string, reason: string, failed: array<int, int>}|null The outcome, null when the journal was cleaned and the plan is to be made again.
	 *
	 * @phpstan-param callable(LinksDocument|null): array<int, string|null> $plan
	 * @phpstan-param callable(LinksDocument|null): (LinksDocument|null) $finish
	 */
	private function attempt( int $source, int $generation, callable $plan, callable $finish, bool $may_clean ): ?array {
		$read = $this->fresh( $source );

		if ( LinkStore::BLOCKED === $read['status'] ) {
			return self::outcome( LinkStore::BLOCKED, 'source_blocked' );
		}

		if ( LinkStore::DAMAGED === $read['status'] ) {
			return self::outcome( LinkStore::BLOCKED, self::SOURCE_DAMAGED );
		}

		if ( LinkStore::FAILED === $read['status'] ) {
			return self::outcome( LinkStore::FAILED, 'source_failed' );
		}

		$first = $read['document'];

		if ( null !== $first && $first->claims_exhausted() ) {
			return self::outcome( LinkStore::FAILED, self::CLAIM_EXHAUSTED );
		}

		// A scan of an older generation than the one that registered the source's links cannot store its result, links or not.
		if ( null !== $first && $generation > 0 && $first->edges_generation > $generation ) {
			return self::outcome( LinkStore::FAILED, self::SUPERSEDED );
		}

		$claim0  = null === $first ? 0 : $first->claim;
		$token0  = null === $first ? '' : $first->claim_token;
		$pending = null === $first ? array() : $first->journal;
		$writes  = $plan( $first );

		// Whatever the plan says, a post of the journal is made right again: taken out when the plan has no link to it.
		foreach ( $pending as $target ) {
			if ( ! array_key_exists( $target, $writes ) ) {
				$writes[ $target ] = null;
			}
		}

		if ( array() === $writes ) {
			return $this->commit( $source, $generation, $claim0, $token0, $claim0, $finish, false );
		}

		$journal = array_values( array_unique( array_merge( $pending, array_keys( $writes ) ) ) );

		if ( count( $journal ) <= LinksDocument::MAX_JOURNAL ) {
			return $this->execute( $source, $generation, $first, $writes, $journal, $finish );
		}

		return $may_clean && null !== $first ? $this->clean( $source, $generation, $first ) : self::outcome( LinkStore::FAILED, self::JOURNAL_FULL );
	}

	/**
	 * The claim, the writes to the targets and the commit.
	 *
	 * @param int                     $source     Source post id.
	 * @param int                     $generation Scan generation.
	 * @param LinksDocument|null      $first      The stored document of the source.
	 * @param array<int, string|null> $writes     The posts to change.
	 * @param array<int, int>         $journal    The journal to record: the old one and every post to change.
	 * @param callable                $finish     Produces the document to store when the changes are recorded.
	 * @return array{status: string, reason: string, failed: array<int, int>}
	 */
	private function execute( int $source, int $generation, ?LinksDocument $first, array $writes, array $journal, callable $finish ): array {
		$claim0   = null === $first ? 0 : $first->claim;
		$token0   = null === $first ? '' : $first->claim_token;
		$claim    = LinksDocument::next_claim( $claim0 );
		$token    = $this->new_token();
		$recovery = null !== $first && array() !== $first->journal;
		$targets  = array_keys( $writes );

		if ( null === $token ) {
			return self::outcome( LinkStore::FAILED, 'source_failed', $targets );
		}

		$refused = $this->claim( $source, $generation, $claim0, $token0, $claim, $token, $journal, $targets );

		if ( null !== $refused ) {
			return $refused;
		}

		$failed  = array();
		$blocked = false;
		$damaged = false;

		foreach ( $targets as $position => $target ) {
			$status = $this->write_target( $source, $claim, $token, $target, $writes[ $target ], $generation, $recovery );

			if ( self::LOST === $status || self::SOURCE_BLOCKED === $status || self::SOURCE_DAMAGED === $status ) {
				return self::stopped( $status, array_merge( $failed, array_slice( $targets, $position ) ) );
			}

			if ( LinkStore::BLOCKED === $status || LinkStore::FAILED === $status || LinkStore::DAMAGED === $status ) {
				$failed[] = $target;
				$blocked  = $blocked || LinkStore::BLOCKED === $status;
				$damaged  = $damaged || LinkStore::DAMAGED === $status;
			}
		}

		if ( array() !== $failed ) {
			if ( $damaged ) {
				return self::outcome( LinkStore::BLOCKED, self::TARGET_DAMAGED, $failed );
			}

			return self::outcome( $blocked ? LinkStore::BLOCKED : LinkStore::FAILED, $blocked ? 'target_blocked' : 'target_failed', $failed );
		}

		return $this->commit( $source, $generation, $claim, $token, LinksDocument::next_claim( $claim ), $finish, true );
	}

	/**
	 * The token of a new claim, null when none could be made (a source of randomness that fails, or a token of the wrong shape).
	 */
	private function new_token(): ?string {
		try {
			$token = ( $this->tokens )();
		} catch ( Throwable ) {
			return null;
		}

		return 1 === preg_match( LinksDocument::TOKEN_PATTERN, $token ) ? $token : null;
	}

	/**
	 * Whether a stored record has the claim a run expects: the number and the token, a record that is not there counting as 0 and no token.
	 *
	 * @param LinksDocument|null $document The stored document of the source.
	 * @param int                $claim    The claim number.
	 * @param string             $token    The claim token.
	 */
	private static function holds( ?LinksDocument $document, int $claim, string $token ): bool {
		return ( null === $document ? 0 : $document->claim ) === $claim && ( null === $document ? '' : $document->claim_token ) === $token;
	}

	/**
	 * The outcome of a run that stopped because of what it found in the document of its source.
	 *
	 * @param string          $verdict LOST, SOURCE_BLOCKED or SOURCE_DAMAGED.
	 * @param array<int, int> $rest    The posts that were not changed.
	 * @return array{status: string, reason: string, failed: array<int, int>}
	 */
	private static function stopped( string $verdict, array $rest ): array {
		return match ( $verdict ) {
			self::LOST => self::outcome( LinkStore::FAILED, self::SUPERSEDED, $rest ),
			self::SOURCE_DAMAGED => self::outcome( LinkStore::BLOCKED, self::SOURCE_DAMAGED, $rest ),
			default => self::outcome( LinkStore::BLOCKED, 'source_blocked', $rest ),
		};
	}

	/**
	 * Writes the claim into the record of the source: the one write that tells every later run which posts may be affected.
	 *
	 * @param int             $source     Source post id.
	 * @param int             $generation Scan generation.
	 * @param int             $expected   The claim number the record must still have.
	 * @param string          $expected_token The claim token the record must still have.
	 * @param int             $claim      The new claim number.
	 * @param string          $token      The token of the new claim.
	 * @param array<int, int> $journal    The journal to record.
	 * @param array<int, int> $targets    The posts that are not changed when the claim is refused.
	 * @return array{status: string, reason: string, failed: array<int, int>}|null The outcome when the claim was refused, null when it is ours.
	 */
	private function claim( int $source, int $generation, int $expected, string $expected_token, int $claim, string $token, array $journal, array $targets ): ?array {
		$lost = false;

		$status = $this->store->update(
			$source,
			static function ( ?LinksDocument $document ) use ( $expected, $expected_token, $claim, $token, $journal, $generation, &$lost ): ?LinksDocument {
				$lost = false;

				if ( ! self::holds( $document, $expected, $expected_token ) || ( null !== $document && $generation > 0 && $document->edges_generation > $generation ) ) {
					$lost = true;

					return null;
				}

				return ( $document ?? LinksDocument::blank( $generation ) )->with_claim( $claim, $journal, $token );
			}
		);

		return self::source_refusal( $status, $lost, $targets );
	}

	/**
	 * Records the changes in the source's document, while the claim number is still the expected one.
	 *
	 * @param int      $source     Source post id.
	 * @param int      $generation Scan generation (0 for a forget, which is not a scan).
	 * @param int      $expected   The claim number the record must still have.
	 * @param string   $expected_token The claim token the record must still have.
	 * @param int      $claim      The claim number to store.
	 * @param callable $finish     Produces the document to store.
	 * @param bool     $always     Whether the document is written even when it would not differ from the stored one apart from the claim (after a claim it always differs).
	 * @return array{status: string, reason: string, failed: array<int, int>}
	 *
	 * @phpstan-param callable(LinksDocument|null): (LinksDocument|null) $finish
	 */
	private function commit( int $source, int $generation, int $expected, string $expected_token, int $claim, callable $finish, bool $always ): array {
		$lost = false;

		$status = $this->store->update(
			$source,
			static function ( ?LinksDocument $document ) use ( $generation, $expected, $expected_token, $claim, $finish, $always, &$lost ): ?LinksDocument {
				$lost = false;

				if ( ! self::holds( $document, $expected, $expected_token ) || ( null !== $document && $generation > 0 && $document->edges_generation > $generation ) ) {
					$lost = true;

					return null;
				}

				$next = $finish( $document );

				if ( null === $next || ( ! $always && null !== $document && $next->to_document() === $document->to_document() ) ) {
					return null;
				}

				return $next->settled( $claim );
			}
		);

		return self::source_refusal( $status, $lost, array() ) ?? self::outcome( $status );
	}

	/**
	 * Changes the incoming list of one target, only while the claim is still ours.
	 *
	 * @param int         $source     Source post id.
	 * @param int         $claim      The claim number this run wrote.
	 * @param string      $token      The claim token this run wrote.
	 * @param int         $target     Target post id.
	 * @param string|null $anchor     The anchor to register the source with, null to take it out.
	 * @param int         $generation Scan generation.
	 * @param bool        $recovery   Whether this is a recovery (the revision of the document moves on whatever else changes).
	 * @return string LOST when the claim is no longer ours, SOURCE_BLOCKED when the record of the source became a document of a newer version, SOURCE_DAMAGED when it became damaged, a LinkStore status otherwise: UPDATED or UNCHANGED when it is done, BLOCKED, DAMAGED or FAILED when it is not.
	 */
	private function write_target( int $source, int $claim, string $token, int $target, ?string $anchor, int $generation, bool $recovery ): string {
		for ( $round = 0; $round < 2; ++$round ) {
			$verdict   = self::HELD;
			$created   = false;
			$exhausted = false;

			$status = $this->store->update(
				$target,
				function ( ?LinksDocument $document ) use ( $source, $claim, $token, $anchor, $generation, $recovery, &$verdict, &$created, &$exhausted ): ?LinksDocument {
					$verdict   = $this->holds_claim( $source, $claim, $token );
					$created   = false;
					$exhausted = false;

					if ( self::HELD !== $verdict ) {
						return null;
					}

					// A scan of an older generation never resets a list that a newer one rebuilt (taking an entry out leaves the generation alone).
					if ( null !== $anchor && null !== $document && $document->generation > $generation ) {
						$verdict = self::LOST;

						return null;
					}

					if ( null === $document ) {
						$created = null !== $anchor;

						// An entry is only ever written into a document that exists: the empty one is created first, carrying nothing of the source.
						return $created ? LinksDocument::blank( $generation ) : null;
					}

					// A clean-up that cannot move the revision on cannot fence a stale write: it is refused, not done without the fence.
					if ( $recovery && $document->revisions_exhausted() ) {
						$exhausted = true;

						return null;
					}

					$next = null === $anchor ? $document->without_inbound( $source ) : $document->with_inbound( $source, $anchor, $generation );
					$next = $recovery ? $next->with_next_revision() : $next;

					return $next === $document ? null : $next;
				}
			);

			if ( self::LOST === $verdict || self::SOURCE_BLOCKED === $verdict || self::SOURCE_DAMAGED === $verdict ) {
				return $verdict;
			}

			if ( $exhausted || self::UNKNOWN === $verdict || LinkStore::BLOCKED === $status || LinkStore::DAMAGED === $status || LinkStore::FAILED === $status ) {
				return $exhausted || self::UNKNOWN === $verdict ? LinkStore::FAILED : $status;
			}

			if ( ! $created ) {
				return $status;
			}
		}

		return LinkStore::FAILED;
	}

	/**
	 * Whether the record of the source still has the claim number this run wrote, read fresh.
	 *
	 * @param int    $source Source post id.
	 * @param int    $claim  The claim number this run wrote.
	 * @param string $token  The claim token this run wrote.
	 * @return string HELD when the claim is ours, LOST when it is not (a record that is not there is not ours either), SOURCE_BLOCKED when the record became a document of a newer version, SOURCE_DAMAGED when it became damaged, UNKNOWN when the store could not say.
	 */
	private function holds_claim( int $source, int $claim, string $token ): string {
		$read = $this->fresh( $source );

		if ( LinkStore::BLOCKED === $read['status'] ) {
			return self::SOURCE_BLOCKED;
		}

		if ( LinkStore::DAMAGED === $read['status'] ) {
			return self::SOURCE_DAMAGED;
		}

		if ( LinkStore::UNCHANGED !== $read['status'] ) {
			return self::UNKNOWN;
		}

		return null !== $read['document'] && self::holds( $read['document'], $claim, $token ) ? self::HELD : self::LOST;
	}

	/**
	 * Takes the source out of every incoming list its journal names, so that a journal that outgrew its limit can be used again. What cannot be
	 * cleaned stays in the journal, with the posts its links still account for.
	 *
	 * @param int           $source     Source post id.
	 * @param int           $generation Scan generation.
	 * @param LinksDocument $first      The stored document of the source.
	 * @return array{status: string, reason: string, failed: array<int, int>}|null Null when the journal was cleaned and the caller plans again, the outcome of the call otherwise.
	 */
	private function clean( int $source, int $generation, LinksDocument $first ): ?array {
		$claim   = LinksDocument::next_claim( $first->claim );
		$targets = $first->journal;
		$token   = $this->new_token();

		if ( null === $token ) {
			return self::outcome( LinkStore::FAILED, 'source_failed', $targets );
		}

		$refused = $this->claim( $source, $generation, $first->claim, $first->claim_token, $claim, $token, $targets, $targets );

		if ( null !== $refused ) {
			return $refused;
		}

		$registered = array();

		foreach ( $first->edges as $edge ) {
			if ( Edge::INTERNAL === $edge->kind && $edge->target > 0 ) {
				$registered[ $edge->target ] = true;
			}
		}

		$left   = array();
		$undone = array();

		foreach ( $targets as $position => $target ) {
			$status = $this->write_target( $source, $claim, $token, $target, null, $generation, true );

			if ( self::LOST === $status || self::SOURCE_BLOCKED === $status || self::SOURCE_DAMAGED === $status ) {
				return self::stopped( $status, array_merge( $undone, array_slice( $targets, $position ) ) );
			}

			$done = LinkStore::UPDATED === $status || LinkStore::UNCHANGED === $status;

			if ( ! $done ) {
				$undone[] = $target;
			}

			// A post the record still counts among the registered ones stays in the journal even when it was cleaned, so that the next scan registers it again.
			if ( ! $done || isset( $registered[ $target ] ) ) {
				$left[] = $target;
			}
		}

		$lost   = false;
		$status = $this->store->update(
			$source,
			static function ( ?LinksDocument $document ) use ( $claim, $token, $left, &$lost ): ?LinksDocument {
				$lost = false;

				if ( null === $document || ! self::holds( $document, $claim, $token ) ) {
					$lost = true;

					return null;
				}

				return $document->with_claim( LinksDocument::next_claim( $claim ), $left, $token );
			}
		);

		$refusal = self::source_refusal( $status, $lost, $undone );

		if ( null !== $refusal ) {
			return $refusal;
		}

		return array() === $undone ? null : self::outcome( LinkStore::FAILED, self::JOURNAL_FULL, $undone );
	}

	/**
	 * The outcome of a write to the source's document that did not go through, null when it did.
	 *
	 * @param string          $status  The LinkStore status of the write.
	 * @param bool            $lost    Whether the claim number was no longer the expected one.
	 * @param array<int, int> $failed  The posts that were not changed.
	 * @return array{status: string, reason: string, failed: array<int, int>}|null
	 */
	private static function source_refusal( string $status, bool $lost, array $failed ): ?array {
		if ( $lost ) {
			return self::outcome( LinkStore::FAILED, self::SUPERSEDED, $failed );
		}

		if ( LinkStore::BLOCKED === $status ) {
			return self::outcome( LinkStore::BLOCKED, 'source_blocked', $failed );
		}

		if ( LinkStore::DAMAGED === $status ) {
			return self::outcome( LinkStore::BLOCKED, self::SOURCE_DAMAGED, $failed );
		}

		return LinkStore::FAILED === $status ? self::outcome( LinkStore::FAILED, 'source_failed', $failed ) : null;
	}

	/**
	 * The result array of run().
	 *
	 * @param string          $status A LinkStore status.
	 * @param string          $reason Reason code, empty on success.
	 * @param array<int, int> $failed Posts that were not changed.
	 * @return array{status: string, reason: string, failed: array<int, int>}
	 */
	private static function outcome( string $status, string $reason = '', array $failed = array() ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
			'failed' => $failed,
		);
	}
}
