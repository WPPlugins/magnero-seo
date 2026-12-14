<?php
/**
 * The sparse, timestamped history of what the watchlist observed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * The versioned document of the snapshots: for each watched item (by id and by the digest of its scope) a list of immutable snapshots, oldest first. A snapshot is written only when a
 * refresh read the item (sparse: there is no snapshot for a day nobody asked about, and never a filled-in one), and says exactly what it observed: the time of the observation, the
 * identity of the connection it was read under (the digest of the site, authorization and property: a snapshot is shown only while that is still the current identity, so a disconnect,
 * a new consent or another property makes every old snapshot inaccessible without deleting it), the Pacific Time window and its length in days, the state ("data" or "no_data") and, for
 * data, the clicks, impressions, click-through rate and average position. No data keeps every figure null: it is never a position of 0.
 *
 * Bounds: at most Limits::MAX_HISTORY_PER_ITEM snapshots for an item, Limits::MAX_HISTORY_TOTAL in all, none older than Limits::HISTORY_DAYS days (the oldest go first). The revision grows by
 * one with every change; a stored value that is not exactly what to_array() writes is not a History: from_stored() answers null and the caller keeps what is stored and refuses to replace it.
 * It is derived data (it can be read again from Search Console within the provider's own retention), not authored data.
 *
 * Provenance. A snapshot written after the grant identity existed carries it as a twelfth field "g" (Identity::grant(): the digest of the service, the site, the client, the authorization and
 * the scope, no property), so that every snapshot one authorization made, under whatever property, can be removed when that authorization is disconnected (without_grant()), and nothing of another
 * authorization. The version of the document stays 1: a snapshot of the first spelling (eleven fields, no "g") is still read as it always was and is kept as it is, and a writer that has no grant to
 * give writes the first spelling. Such a snapshot is "unattributed" (a digest has no inverse): it is removed only by an exact match with a target identity that the disconnected grant itself still
 * makes (Identity::targets()), counted when it stays, and left to the retention otherwise. The watched items themselves (the authored definitions) are never touched here.
 *
 * Publication epoch. The document also carries a whole number, the epoch, that only grows. The publisher of a snapshot reads the epoch of the row BEFORE its last look at the connection and publishes
 * with publish_snapshot(), which accepts the write only while the row still has exactly that epoch; the cleanup of a disconnected grant (without_grant_fenced()) removes the snapshots of the grant
 * and raises the epoch in the very same document, so one compare-and-swap row decides the order: a snapshot that is stored first is removed by the cleanup that comes after it, and one that comes after
 * the cleanup finds another epoch and is refused with the closed word "fenced" (never stored, never reported as stored). The epoch is raised even when nothing was removed, so that a publisher that
 * saw the row absent is fenced too. A document of the first spelling (three fields, no "epoch") has the epoch 0 and is read as it always was; the epoch is written, as a fourth field, only once it
 * is raised (a whole number from 1 to Limits::EPOCH_MAX), and a document with any other fourth field, or an epoch beyond the bound, is not a History. The bound is never wrapped around: at it the fence
 * is "exhausted". Every change that is not a cleanup (a snapshot, a retention sweep, a clearing, the removal of a watched item) keeps the epoch it finds. A cleanup of an old grant can fence a
 * publisher of a newer grant that read the same epoch: that snapshot is refused and nothing else is removed.
 *
 * VERSION 2 (central Google tools): a second list, "central", of compact series beside the unchanged direct ones. A version 1 document is read by the old rule and moved to version 2 in memory (no central series);
 * reading writes nothing and only the first real change writes version 2. A central series keeps the WHOLE identity (CentralToolIdentity), its digest, the item's scope and the canonical watch request ONCE, and each
 * snapshot only its operation UUID, the provider's fetched_at and fresh_until, the frozen window with its lag and the figures as checked (int, float or null, never rounded or made 0): a series is found only by equality
 * with the identity (never by digest alone, never by a direct identity, never as a fallback of another backend). The full receipt is never copied per snapshot. The grant cleanup removes direct snapshots only (the epoch
 * fence it raises applies to central publication too); the retention ("aged", "retained", "without_item", "cleared") and the bounds (MAX_CENTRAL_SERIES, MAX_CENTRAL_SNAPS, MAX_HISTORY_PER_ITEM) apply to it. Every
 * construction passes the central series on, so no path can lose them silently.
 */
final class History implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION        = 2;
	public const LEGACY_VERSION = 1;

	/**
	 * The states of a snapshot.
	 */
	public const DATA    = 'data';
	public const NO_DATA = 'no_data';

	/**
	 * The notes of a snapshot of no data.
	 */
	public const NOTES = array( 'no_rows', 'unmatched_rows' );

	/**
	 * Creates the value. Every construction passes the central series on: there is no default for them, so no path can drop them silently.
	 *
	 * @param int                                                                      $revision The revision.
	 * @param list<array{item: int, scope: string, snaps: list<array<string, mixed>>}> $series   The series, by item id ascending.
	 * @param list<array<string, mixed>>                                               $central  The central series (head: item, scope, identity, digest, canonical request; snapshots), by item and digest ascending.
	 * @param int                                                                      $epoch    The publication epoch (0 for a document that never had a cleanup).
	 */
	private function __construct(
		private readonly int $revision,
		private readonly array $series,
		private readonly array $central,
		private readonly int $epoch = 0,
	) {
	}

	/**
	 * The history of a site that observed nothing.
	 */
	public static function defaults(): self {
		return new self( 0, array(), array() );
	}

	/**
	 * Makes the snapshot of an observation.
	 *
	 * @param Observation $observation What was observed.
	 * @param WatchQuery  $query       The request it answered.
	 * @param string      $target      The identity of the connection it was read under (Identity::target()).
	 * @param int         $now         The time of the observation.
	 * @param string|null $grant       The grant identity it was read under (Identity::grant()); none, or anything that is not sixteen hexadecimal characters, writes the first spelling (no "g").
	 * @return array{t: int, i: string, ws: string, we: string, d: int, s: string, c: float|null, m: float|null, r: float|null, p: float|null, n: list<string>, g?: string}
	 */
	public static function snapshot( Observation $observation, WatchQuery $query, string $target, int $now, ?string $grant = null ): array {
		$snap = array(
			't'  => $now,
			'i'  => $target,
			'ws' => $query->start,
			'we' => $query->end,
			'd'  => $query->item->days,
			's'  => $observation->found ? self::DATA : self::NO_DATA,
			'c'  => $observation->clicks,
			'm'  => $observation->impressions,
			'r'  => $observation->ctr,
			'p'  => $observation->position,
			'n'  => $observation->notes,
		);

		if ( Shape::hex( $grant, 16 ) ) {
			$snap['g'] = (string) $grant;
		}

		return $snap;
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		// Version 1 (read by exactly the old rule, two spellings: three fields, epoch 0, or the epoch as the fourth) is moved IN MEMORY to version 2 with no central series; reading writes nothing. Version 2 has the
		// central series as a member (always written) and the epoch last only once a cleanup raised it (never 0).
		$legacy = array(
			Shape::exact( $document, array( 'version', 'revision', 'series' ) ),
			Shape::exact( $document, array( 'version', 'revision', 'series', 'epoch' ) ),
		);
		$modern = array(
			Shape::exact( $document, array( 'version', 'revision', 'series', 'central' ) ),
			Shape::exact( $document, array( 'version', 'revision', 'series', 'central', 'epoch' ) ),
		);
		$old    = $legacy[0] || $legacy[1];
		$fenced = $legacy[1] || $modern[1];

		if ( ( ! $old && ! $modern[0] && ! $modern[1] ) || ( $old ? self::LEGACY_VERSION : self::VERSION ) !== $document['version'] || ! Shape::whole( $document['revision'], 0, 2147483647 ) || ( $fenced && ! Shape::whole( $document['epoch'], 1, Limits::EPOCH_MAX ) ) ) {
			return null;
		}

		$central = $old ? array() : self::read_central( $document['central'] );

		if ( null === $central ) {
			return null;
		}

		$list = $document['series'];

		if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > Limits::MAX_WATCHED_KEYWORDS ) {
			return null;
		}

		$series = array();
		$total  = 0;
		$last   = 0;

		foreach ( $list as $one ) {
			if ( ! Shape::exact( $one, array( 'item', 'scope', 'snaps' ) ) || ! Shape::whole( $one['item'], 1, 2147483647 ) || $one['item'] <= $last || ! Shape::hex( $one['scope'], 16 ) || ! is_array( $one['snaps'] ) || ! array_is_list( $one['snaps'] ) || count( $one['snaps'] ) > Limits::MAX_HISTORY_PER_ITEM ) {
				return null;
			}

			$snaps = array();
			$prior = 0;

			foreach ( $one['snaps'] as $snap ) {
				$read = self::read_snap( $snap );

				// The snapshots are kept oldest first, each time once.
				if ( null === $read || $read['t'] <= $prior ) {
					return null;
				}

				$prior   = $read['t'];
				$snaps[] = $read;
			}

			$total += count( $snaps );
			$last   = $one['item'];

			$series[] = array(
				'item'  => $one['item'],
				'scope' => $one['scope'],
				'snaps' => $snaps,
			);
		}

		return $total <= Limits::MAX_HISTORY_TOTAL ? new self( $document['revision'], $series, $central, $fenced ? (int) $document['epoch'] : 0 ) : null;
	}

	/**
	 * Which state a stored value is in by its version: "current" for version 1 (read as it always was and moved to version 2 in memory; the row is not touched) and 2, "newer" for a larger whole number, "invalid" otherwise.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function state_of( array $document ): string {
		$stored = $document['version'] ?? null;

		if ( ! is_int( $stored ) ) {
			return 'invalid';
		}

		return self::VERSION === $stored || self::LEGACY_VERSION === $stored ? 'current' : ( $stored > self::VERSION ? 'newer' : 'invalid' );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$document = array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'series'   => $this->series,
			'central'  => $this->central,
		);

		if ( $this->epoch > 0 ) {
			$document['epoch'] = $this->epoch;
		}

		return $document;
	}

	/**
	 * The revision: grows by one with every change.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The publication epoch: 0 until a cleanup of a disconnected grant raised it, then a whole number that only grows (see the class).
	 */
	public function epoch(): int {
		return $this->epoch;
	}

	/**
	 * The snapshots of an item that were read under this identity and this scope, oldest first. Snapshots of another identity are not returned (they are not reachable).
	 *
	 * @param int    $item   The id of the item.
	 * @param string $scope  The digest of the item's scope.
	 * @param string $target The identity of the connection now (Identity::target()).
	 * @return list<array<string, mixed>>
	 */
	public function snaps( int $item, string $scope, string $target ): array {
		foreach ( $this->series as $one ) {
			if ( $one['item'] === $item && $one['scope'] === $scope ) {
				return array_values( array_filter( $one['snaps'], static fn ( array $snap ): bool => $snap['i'] === $target ) );
			}
		}

		return array();
	}

	/**
	 * The number of snapshots kept, of every identity.
	 */
	public function count(): int {
		$total = 0;

		foreach ( $this->series as $one ) {
			$total += count( $one['snaps'] );
		}

		foreach ( $this->central as $one ) {
			$total += count( $one['snaps'] );
		}

		return $total;
	}

	/**
	 * The central snapshots of an item that were read under exactly this identity (equal to the stored one member by member, never by digest alone) and this scope, oldest fetched first, each with the provider's times,
	 * the frozen window and the figures as they were checked. A local read: nothing is written or requested; another identity or backend is never a fallback.
	 *
	 * @param int                  $item  The id of the item.
	 * @param string               $scope The digest of the item's scope.
	 * @param array<string, mixed> $ident The identity now (CentralToolIdentity).
	 * @return list<array<string, mixed>>
	 */
	public function central_snaps( int $item, string $scope, array $ident ): array {
		foreach ( $this->central as $one ) {
			if ( $one['item'] === $item && $one['scope'] === $scope && $one['x'] === $ident ) {
				return $one['snaps'];
			}
		}

		return array();
	}

	/**
	 * With a central snapshot (CentralToolResult::snapshot()) added to the series of this item and identity, or the closed word of why not. The head of a series keeps the identity and the canonical request ONCE (a snapshot
	 * keeps only its operation UUID, the provider times, the frozen window and the figures). A snapshot is the tuple (operation_id, fetched_at): the very same one is nothing to write (the same object comes back); the same
	 * provider fetched_at with anything else, or the same UUID with another frozen window or lag, is "conflict" and never overwritten; the same UUID at another fetched_at is a refresh and is added in provider-time order; a request that differs from the series' is "conflict" too. A record that the strict readers refuse is "invalid"; one older than the
	 * retention or beyond the bounds, so that it would not be kept, is "expired". Nothing is stamped with a time of now. The direct series are untouched.
	 *
	 * @param int                  $item  The id of the item.
	 * @param string               $scope The digest of the item's scope (16 hexadecimal characters).
	 * @param array<string, mixed> $ident The identity (CentralToolIdentity).
	 * @param array<string, mixed> $input The canonical watch request (CentralToolOperation::input()).
	 * @param array<string, mixed> $snap  The snapshot (CentralToolResult::snapshot()).
	 * @param int                  $now   The time, for the retention.
	 * @return self|string The document, or "invalid", "conflict" or "expired".
	 */
	public function with_central_snapshot( int $item, string $scope, array $ident, array $input, array $snap, int $now ): self|string {
		$identity = CentralToolIdentity::from_array( $ident );
		$request  = CentralToolOperation::input( CentralToolOperation::WATCH, $input );

		if ( null === $identity || null === $request || $item < 1 || ! Shape::hex( $scope, 16 ) ) {
			return 'invalid';
		}

		$read = CentralToolResult::read_snap( $snap, (int) $request['days'] );

		if ( null === $read ) {
			return 'invalid';
		}

		$digest = CentralToolIdentity::digest( $identity );
		$list   = array();
		$placed = false;

		foreach ( $this->central as $one ) {
			if ( $one['item'] !== $item || $one['d'] !== $digest ) {
				$list[] = $one;

				continue;
			}

			$placed = true;

			if ( $one['scope'] === $scope && ( $one['x'] !== $identity || $one['input'] !== $request ) ) {
				return 'conflict';
			}

			$snaps = $one['scope'] === $scope ? $one['snaps'] : array();

			foreach ( $snaps as $old ) {
				if ( $old === $read ) {
					return $this;
				}

				// The operation UUID is NOT an attempt or result id (the broker reuses it for a refreshed result of the same request), so a snapshot is the tuple (operation_id, fetched_at): the same tuple with other
				// data, or another operation at the same provider time, contradicts the stored one; the same UUID at another fetched_at is a legitimate refresh but must keep the very same frozen window and lag.
				if ( $old['fa'] === $read['fa'] || ( $old['op'] === $read['op'] && ( $old['ws'] !== $read['ws'] || $old['we'] !== $read['we'] || $old['lag'] !== $read['lag'] ) ) ) {
					return 'conflict';
				}
			}

			$snaps[] = $read;
			$list[]  = array(
				'item'  => $item,
				'scope' => $scope,
				'x'     => $identity,
				'd'     => $digest,
				'input' => $request,
				'snaps' => $snaps,
			);
		}

		if ( ! $placed ) {
			$list[] = array(
				'item'  => $item,
				'scope' => $scope,
				'x'     => $identity,
				'd'     => $digest,
				'input' => $request,
				'snaps' => array( $read ),
			);
		}

		$kept = self::central_bounded( $list, $now );

		foreach ( $kept as $one ) {
			if ( $one['item'] === $item && $one['d'] === $digest && in_array( $read, $one['snaps'], true ) ) {
				return new self( $this->revision + 1, $this->series, $kept, $this->epoch );
			}
		}

		return 'expired';
	}

	/**
	 * With a central snapshot published under the publication epoch: the change of with_central_snapshot(), only while the document has exactly the epoch the publisher read before its last look; any other (or none) is
	 * "fenced" and nothing changes. The same fence as the direct publication (a cleanup of any grant raises it). Pure; no claim of atomicity with the queue row.
	 *
	 * @param int|null             $epoch The epoch the publisher read from the row.
	 * @param int                  $item  The id of the item.
	 * @param string               $scope The digest of the item's scope.
	 * @param array<string, mixed> $ident The identity (CentralToolIdentity).
	 * @param array<string, mixed> $input The canonical watch request.
	 * @param array<string, mixed> $snap  The snapshot (CentralToolResult::snapshot()).
	 * @param int                  $now   The time, for the retention.
	 * @return self|string The document, or "fenced", "invalid", "conflict" or "expired".
	 */
	public function publish_central_snapshot( ?int $epoch, int $item, string $scope, array $ident, array $input, array $snap, int $now ): self|string {
		return null === $epoch || $epoch !== $this->epoch ? 'fenced' : $this->with_central_snapshot( $item, $scope, $ident, $input, $snap, $now );
	}

	/**
	 * With a snapshot added to the series of an item (the series is made when there is none). A snapshot of the same time in the same series replaces the older one. The bounds are
	 * kept: none older than the retention, at most MAX_HISTORY_PER_ITEM for the item, MAX_HISTORY_TOTAL in all (the oldest go first).
	 *
	 * @param int                  $item  The id of the item.
	 * @param string               $scope The digest of the item's scope.
	 * @param array<string, mixed> $snap  The snapshot (see snapshot()).
	 * @param int                  $now   The time, for the retention.
	 */
	public function with_snapshot( int $item, string $scope, array $snap, int $now ): self {
		$read = self::read_snap( $snap );

		if ( null === $read ) {
			return $this;
		}

		$series = array();
		$found  = false;

		foreach ( $this->series as $one ) {
			if ( $one['item'] === $item ) {
				$found = true;

				if ( $one['scope'] !== $scope ) {
					// An item id never changes its scope; a series of another scope is a series of another item and is replaced, never extended.
					$one = array(
						'item'  => $item,
						'scope' => $scope,
						'snaps' => array(),
					);
				}

				$snaps = array_values( array_filter( $one['snaps'], static fn ( array $old ): bool => $old['t'] !== $read['t'] ) );

				$snaps[] = $read;

				$one['snaps'] = $snaps;
			}

			$series[] = $one;
		}

		if ( ! $found ) {
			$series[] = array(
				'item'  => $item,
				'scope' => $scope,
				'snaps' => array( $read ),
			);
		}

		return ( new self( $this->revision, $series, $this->central, $this->epoch ) )->bounded( $now );
	}

	/**
	 * With a snapshot published under a publication epoch: the very change of with_snapshot(), but only while this document has exactly the epoch the publisher read before its last look at the
	 * connection. Any other epoch (a cleanup of a disconnected grant raised it meanwhile, or the publisher could not read the epoch at all) is refused with the closed word "fenced", and nothing is
	 * changed. Pure: the epoch is a value the publisher captured before the compare-and-swap, never read from another store inside it.
	 *
	 * @param int|null             $epoch The epoch the publisher read from the row before its last look (null: it could not read one).
	 * @param int                  $item  The id of the item.
	 * @param string               $scope The digest of the item's scope.
	 * @param array<string, mixed> $snap  The snapshot (see snapshot()).
	 * @param int                  $now   The time, for the retention.
	 * @return self|string The document with the snapshot, or the closed word of the refusal.
	 */
	public function publish_snapshot( ?int $epoch, int $item, string $scope, array $snap, int $now ): self|string {
		return null === $epoch || $epoch !== $this->epoch ? 'fenced' : $this->with_snapshot( $item, $scope, $snap, $now );
	}

	/**
	 * Without any snapshot (the same document when there is none).
	 */
	public function cleared(): self {
		return array() === $this->series && array() === $this->central ? $this : new self( $this->revision + 1, array(), array(), $this->epoch );
	}

	/**
	 * Without the snapshots that one grant made: the ones that carry its grant identity, and the ones of the first spelling (no grant identity) whose target identity is exactly one that the
	 * grant itself makes for a property it named (Identity::targets()). A series that has no snapshot left is dropped with them (the watched item itself is an authored definition of another
	 * document and is not touched). Nothing else is removed: not a snapshot of another grant, and not one that has no grant identity and whose target is not one of those (it cannot be attributed
	 * to this grant or to another, so it stays and is COUNTED). The document is the same object when nothing was removed, so that no write is made for it. Pure.
	 *
	 * @param string             $grant   The grant identity (Identity::grant()).
	 * @param array<int, string> $targets The target identities the grant itself makes for the properties it named (Identity::targets()).
	 * @return array{history: self, removed: int, unattributed: int} The document without them, how many snapshots were removed and how many snapshots without a grant identity are still there.
	 *
	 * @phpstan-param list<string> $targets
	 */
	public function without_grant( string $grant, array $targets ): array {
		$series       = array();
		$removed      = 0;
		$unattributed = 0;

		foreach ( $this->series as $one ) {
			$snaps = array();

			foreach ( $one['snaps'] as $snap ) {
				$own = $snap['g'] ?? null;

				if ( ( null !== $own && $own === $grant ) || ( null === $own && in_array( $snap['i'], $targets, true ) ) ) {
					++$removed;

					continue;
				}

				if ( null === $own ) {
					++$unattributed;
				}

				$snaps[] = $snap;
			}

			if ( array() !== $snaps ) {
				$one['snaps'] = $snaps;
				$series[]     = $one;
			}
		}

		return array(
			'history'      => 0 === $removed ? $this : new self( $this->revision + 1, $series, $this->central, $this->epoch ),
			'removed'      => $removed,
			'unattributed' => $unattributed,
		);
	}

	/**
	 * Without the snapshots that one grant made (exactly as without_grant() decides which) AND with the publication epoch raised by one in the same document, whether or not a snapshot was removed: the
	 * removal and the fence are one change of one row, so a publisher that read the old epoch is refused by the same compare-and-swap that this change wins, and one that published first is removed by
	 * it. The epoch stops at Limits::EPOCH_MAX and is never wrapped around or reset: there the snapshots are still removed, the document is the same object when none was, and the answer says
	 * "exhausted", so that the cleanup cannot claim that a late publication is fenced. Pure.
	 *
	 * @param string             $grant   The grant identity (Identity::grant()).
	 * @param array<int, string> $targets The target identities the grant itself makes for the properties it named (Identity::targets()).
	 * @return array{history: self, removed: int, unattributed: int, fence: string} The document, how many snapshots were removed, how many snapshots without a grant identity stay, and the fence ("raised" or "exhausted").
	 *
	 * @phpstan-param list<string> $targets
	 */
	public function without_grant_fenced( string $grant, array $targets ): array {
		$out    = $this->without_grant( $grant, $targets );
		$base   = $out['history'];
		$raised = $this->epoch < Limits::EPOCH_MAX;

		return array(
			'history'      => $raised ? new self( $base->revision + ( $base === $this ? 1 : 0 ), $base->series, $base->central, $this->epoch + 1 ) : $base,
			'removed'      => $out['removed'],
			'unattributed' => $out['unattributed'],
			'fence'        => $raised ? 'raised' : 'exhausted',
		);
	}

	/**
	 * Without the series of an item (the item was removed).
	 *
	 * @param int $item The id of the item.
	 */
	public function without_item( int $item ): self {
		$series = array_values( array_filter( $this->series, static fn ( array $one ): bool => $one['item'] !== $item ) );

		$central = array_values( array_filter( $this->central, static fn ( array $one ): bool => $one['item'] !== $item ) );

		return count( $series ) === count( $this->series ) && count( $central ) === count( $this->central ) ? $this : new self( $this->revision + 1, $series, $central, $this->epoch );
	}

	/**
	 * Keeps only the series of the items that exist (by id and scope) and applies the bounds.
	 *
	 * @param array<int, string> $live The scope digest of every item that exists, by item id.
	 * @param int                $now  The time, for the retention.
	 */
	public function retained( array $live, int $now ): self {
		$series = array_values( array_filter( $this->series, static fn ( array $one ): bool => isset( $live[ $one['item'] ] ) && $live[ $one['item'] ] === $one['scope'] ) );
		$next   = ( new self( $this->revision, $series, array_values( array_filter( $this->central, static fn ( array $one ): bool => isset( $live[ $one['item'] ] ) && $live[ $one['item'] ] === $one['scope'] ) ), $this->epoch ) )->bounded( $now );

		// Nothing to drop: the same document, so that no write is made for it.
		return $next->series === $this->series && $next->central === $this->central ? $this : $next;
	}

	/**
	 * Without the snapshots older than the retention, and nothing else: no series is dropped for any other reason (it is NOT filtered by the watchlist, so a series that was added meanwhile is never
	 * erased), a series that has no snapshot left is dropped, and every snapshot that stays is kept exactly as it is (the grant identity "g" included). The same document when nothing is older, so that
	 * no write is made for it. Pure: no clock.
	 *
	 * @param int $now The time.
	 */
	public function aged( int $now ): self {
		$oldest = $now - Limits::HISTORY_DAYS * 86400;
		$series = array();

		foreach ( $this->series as $one ) {
			$snaps = array_values( array_filter( $one['snaps'], static fn ( array $snap ): bool => $snap['t'] >= $oldest ) );

			if ( array() !== $snaps ) {
				$one['snaps'] = $snaps;
				$series[]     = $one;
			}
		}

		// A central series ages by the provider's own fetched_at, with the same days.
		$central = self::central_bounded( $this->central, $now );

		return $series === $this->series && $central === $this->central ? $this : new self( $this->revision + 1, $series, $central, $this->epoch );
	}

	/**
	 * The first second at which a snapshot is older than the retention: the oldest time of any snapshot plus the retention days plus one second. Null when there is no snapshot. Pure: no clock.
	 */
	public function next_expiry(): ?int {
		$first = null;

		foreach ( $this->series as $one ) {
			foreach ( $one['snaps'] as $snap ) {
				if ( null === $first || $snap['t'] < $first ) {
					$first = $snap['t'];
				}
			}
		}

		foreach ( $this->central as $one ) {
			foreach ( $one['snaps'] as $snap ) {
				if ( null === $first || $snap['fa'] < $first ) {
					$first = $snap['fa'];
				}
			}
		}

		return null === $first ? null : $first + Limits::HISTORY_DAYS * 86400 + 1;
	}

	/**
	 * A copy with the bounds applied and the revision raised by one (the series are ordered, the snapshots too).
	 *
	 * @param int $now The time, for the retention.
	 */
	private function bounded( int $now ): self {
		$oldest = $now - Limits::HISTORY_DAYS * 86400;
		$series = array();

		foreach ( $this->series as $one ) {
			$snaps = array_values( array_filter( $one['snaps'], static fn ( array $snap ): bool => $snap['t'] >= $oldest ) );

			usort( $snaps, static fn ( array $a, array $b ): int => $a['t'] <=> $b['t'] );

			$snaps = array_slice( $snaps, -Limits::MAX_HISTORY_PER_ITEM );

			if ( array() !== $snaps ) {
				$one['snaps'] = $snaps;
				$series[]     = $one;
			}
		}

		usort( $series, static fn ( array $a, array $b ): int => $a['item'] <=> $b['item'] );

		// The whole is bounded too: the oldest snapshot of all goes first.
		$total = 0;

		foreach ( $series as $one ) {
			$total += count( $one['snaps'] );
		}

		while ( $total > Limits::MAX_HISTORY_TOTAL ) {
			$victim = null;

			foreach ( $series as $index => $one ) {
				if ( null === $victim || $one['snaps'][0]['t'] < $series[ $victim ]['snaps'][0]['t'] ) {
					$victim = $index;
				}
			}

			if ( null === $victim ) {
				break;
			}

			$series[ $victim ]['snaps'] = array_slice( $series[ $victim ]['snaps'], 1 );
			--$total;

			if ( array() === $series[ $victim ]['snaps'] ) {
				unset( $series[ $victim ] );

				$series = array_values( $series );
			}
		}

		return new self( $this->revision + 1, $series, self::central_bounded( $this->central, $now ), $this->epoch );
	}

	/**
	 * The central series with the bounds applied: snapshots older than HISTORY_DAYS (by the provider's fetched_at) dropped, at most MAX_HISTORY_PER_ITEM per series (the oldest go first), a series without a snapshot
	 * dropped, then the oldest snapshot of all while there are more than MAX_CENTRAL_SNAPS, and the series whose newest snapshot is oldest while there are more than MAX_CENTRAL_SERIES. Ordered by item and digest.
	 *
	 * @param list<array<string, mixed>> $series The central series.
	 * @param int                        $now    The time.
	 * @return list<array<string, mixed>>
	 */
	private static function central_bounded( array $series, int $now ): array {
		$oldest = $now - Limits::HISTORY_DAYS * 86400;
		$out    = array();

		foreach ( $series as $one ) {
			$snaps = array_values( array_filter( $one['snaps'], static fn ( array $snap ): bool => $snap['fa'] >= $oldest ) );

			usort( $snaps, static fn ( array $a, array $b ): int => $a['fa'] <=> $b['fa'] );

			$snaps = array_slice( $snaps, -Limits::MAX_HISTORY_PER_ITEM );

			if ( array() !== $snaps ) {
				$one['snaps'] = $snaps;
				$out[]        = $one;
			}
		}

		usort( $out, static fn ( array $a, array $b ): int => array( $a['item'], $a['d'] ) <=> array( $b['item'], $b['d'] ) );

		$total = 0;

		foreach ( $out as $one ) {
			$total += count( $one['snaps'] );
		}

		while ( $total > Limits::MAX_CENTRAL_SNAPS ) {
			$victim = null;

			foreach ( $out as $index => $one ) {
				if ( null === $victim || $one['snaps'][0]['fa'] < $out[ $victim ]['snaps'][0]['fa'] ) {
					$victim = $index;
				}
			}

			if ( null === $victim ) {
				break;
			}

			$out[ $victim ]['snaps'] = array_slice( $out[ $victim ]['snaps'], 1 );
			--$total;

			if ( array() === $out[ $victim ]['snaps'] ) {
				unset( $out[ $victim ] );

				$out = array_values( $out );
			}
		}

		$size = count( $out );

		while ( $size > Limits::MAX_CENTRAL_SERIES ) {
			$victim = 0;

			foreach ( $out as $index => $one ) {
				if ( $one['snaps'][ count( $one['snaps'] ) - 1 ]['fa'] < $out[ $victim ]['snaps'][ count( $out[ $victim ]['snaps'] ) - 1 ]['fa'] ) {
					$victim = $index;
				}
			}

			unset( $out[ $victim ] );

			$out  = array_values( $out );
			$size = count( $out );
		}

		return $out;
	}

	/**
	 * Reads the stored central series; null when they are not exactly what with_central_snapshot() writes: a list within MAX_CENTRAL_SERIES, ordered by item and digest without repeats, each head (item, scope, identity,
	 * its digest, canonical request) and every snapshot strict, snapshots strictly increasing by fetched_at (an operation UUID may repeat but keeps its frozen window and lag), and at most MAX_CENTRAL_SNAPS in all.
	 *
	 * @param mixed $stored The stored list.
	 * @return list<array<string, mixed>>|null
	 */
	private static function read_central( mixed $stored ): ?array {
		if ( ! is_array( $stored ) || ! array_is_list( $stored ) || count( $stored ) > Limits::MAX_CENTRAL_SERIES ) {
			return null;
		}

		$clean = array();
		$last  = array( 0, '' );
		$total = 0;

		foreach ( $stored as $one ) {
			if ( ! Shape::exact( $one, array( 'item', 'scope', 'x', 'd', 'input', 'snaps' ) ) || ! Shape::whole( $one['item'], 1, 2147483647 ) || ! Shape::hex( $one['scope'], 16 ) || ! is_array( $one['snaps'] ) || ! array_is_list( $one['snaps'] ) || array() === $one['snaps'] || count( $one['snaps'] ) > Limits::MAX_HISTORY_PER_ITEM ) {
				return null;
			}

			$ident   = CentralToolIdentity::from_array( $one['x'] );
			$request = CentralToolOperation::input( CentralToolOperation::WATCH, $one['input'] );

			if ( null === $ident || null === $request || CentralToolIdentity::digest( $ident ) !== $one['d'] || $last >= array( $one['item'], $one['d'] ) ) {
				return null;
			}

			$snaps = array();
			$prior = 0;
			$ops   = array();

			foreach ( $one['snaps'] as $snap ) {
				$read = CentralToolResult::read_snap( $snap, (int) $request['days'] );

				// Strictly increasing by provider time; an operation UUID may repeat across distinct fetched_at (a refresh) but then keeps the very same frozen window and lag.
				if ( null === $read || $read['fa'] <= $prior || ( isset( $ops[ $read['op'] ] ) && array( $read['ws'], $read['we'], $read['lag'] ) !== $ops[ $read['op'] ] ) ) {
					return null;
				}

				$prior              = $read['fa'];
				$ops[ $read['op'] ] = array( $read['ws'], $read['we'], $read['lag'] );
				$snaps[]            = $read;
			}

			$total += count( $snaps );
			$last   = array( $one['item'], $one['d'] );

			$clean[] = array(
				'item'  => $one['item'],
				'scope' => (string) $one['scope'],
				'x'     => $ident,
				'd'     => (string) $one['d'],
				'input' => $request,
				'snaps' => $snaps,
			);
		}

		return $total <= Limits::MAX_CENTRAL_SNAPS ? $clean : null;
	}

	/**
	 * Reads one snapshot; null when it is not exactly what snapshot() writes. A snapshot of data has every figure, one of no data has none.
	 *
	 * @param mixed $snap The snapshot.
	 * @return array{t: int, i: string, ws: string, we: string, d: int, s: string, c: float|null, m: float|null, r: float|null, p: float|null, n: list<string>, g?: string}|null
	 */
	private static function read_snap( mixed $snap ): ?array {
		// Two spellings, and only these: the first (eleven fields) and the one with the grant identity "g" as the twelfth.
		$first = Shape::exact( $snap, array( 't', 'i', 'ws', 'we', 'd', 's', 'c', 'm', 'r', 'p', 'n' ) );
		$grant = Shape::exact( $snap, array( 't', 'i', 'ws', 'we', 'd', 's', 'c', 'm', 'r', 'p', 'n', 'g' ) );

		if ( ( ! $first && ! $grant ) || ( $grant && ! Shape::hex( $snap['g'], 16 ) ) ) {
			return null;
		}

		$valid = Shape::whole( $snap['t'], 946684800, 4102444800 ) && Shape::hex( $snap['i'], 16 )
			&& is_string( $snap['ws'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $snap['ws'] ) && is_string( $snap['we'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $snap['we'] ) && $snap['ws'] <= $snap['we']
			&& is_int( $snap['d'] ) && in_array( $snap['d'], Limits::WATCH_DAYS, true )
			&& Shape::word( $snap['s'], array( self::DATA, self::NO_DATA ) )
			&& is_array( $snap['n'] ) && array_is_list( $snap['n'] ) && count( $snap['n'] ) <= 2;

		if ( ! $valid ) {
			return null;
		}

		$figures = array( $snap['c'], $snap['m'], $snap['r'], $snap['p'] );

		if ( self::DATA === $snap['s'] ) {
			foreach ( $figures as $figure ) {
				if ( ! is_float( $figure ) || ! is_finite( $figure ) || $figure < 0.0 ) {
					return null;
				}
			}

			if ( $snap['p'] <= 0.0 || array() !== $snap['n'] ) {
				return null;
			}
		} else {
			foreach ( $figures as $figure ) {
				if ( null !== $figure ) {
					return null;
				}
			}

			if ( 1 !== count( $snap['n'] ) || ! Shape::word( $snap['n'][0], self::NOTES ) ) {
				return null;
			}
		}

		$read = array(
			't'  => $snap['t'],
			'i'  => (string) $snap['i'],
			'ws' => (string) $snap['ws'],
			'we' => (string) $snap['we'],
			'd'  => $snap['d'],
			's'  => (string) $snap['s'],
			'c'  => $snap['c'],
			'm'  => $snap['m'],
			'r'  => $snap['r'],
			'p'  => $snap['p'],
			'n'  => array_values( array_map( 'strval', $snap['n'] ) ),
		);

		if ( $grant ) {
			$read['g'] = (string) $snap['g'];
		}

		return $read;
	}
}
