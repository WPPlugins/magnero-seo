<?php
/**
 * The stored results of URL Inspection and of PageSpeed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * The versioned document of the last result of each inspected or measured address, in two bounded lists: URL Inspection (at most Limits::MAX_INSPECTIONS entries) and PageSpeed (at most
 * Limits::MAX_PAGESPEED). An entry says which object it is for (a post, a term or a configured address, by id), the address it was asked about, the time it was observed, the identity it
 * was observed under (the digest of the site, authorization and property for an inspection; of the site and the binding of the key for PageSpeed) and the typed result. Its key is a digest
 * of the identity and the address (and, for PageSpeed, the strategy and the category), so an entry is found only by asking for exactly that, and only while the identity is still the current one:
 * an entry of another identity (a disconnected authorization, another property, a key that was replaced) is not found, not listed and not shown (it is removed by the retention, never by a lookup).
 * There is no "newest result as a fallback" of another identity or another address.
 *
 * Every entry is read strictly: the key has to be the key of its own identity and address (a stored entry that is not what the builders write is not an entry and makes the document
 * unreadable, so it is never silently repaired), and the bounds hold twice (the number of entries and the bytes of the row). Nothing here is a secret. It is derived data: it can be asked
 * for again from Google.
 *
 * Provenance. A URL Inspection entry written after the grant identity existed carries it as a seventh field "g" (Identity::grant(): the digest of the service, the site, the client, the
 * authorization and the scope, no property), so that every inspection one authorization made, under whatever property, can be removed when that authorization is disconnected (without_grant()),
 * and nothing of another authorization or of PageSpeed. The version of the document stays 1: an entry of the first spelling (six fields, no "g") is still read as it always was and is kept as
 * it is, and a writer that has no grant to give writes the first spelling. Such an entry is "unattributed" (a digest has no inverse); it is removed only by an exact match with a target
 * identity that the disconnected grant itself still makes (Identity::targets()), counted when it stays, and left to the retention otherwise. A measurement never carries "g" (PageSpeed
 * is not bound to an authorization of Google), and a document with a "g" in a measurement is not a Results.
 *
 * Publication epoch. The document also carries a whole number, the epoch, that only grows. A publisher of a Search Console result reads the epoch of the row BEFORE its last look at the connection and
 * publishes with publish_inspection(), which accepts the write only while the row still has exactly that epoch; the cleanup of a disconnected grant (without_grant_fenced()) removes the entries of the grant
 * and raises the epoch in the very same document, so one compare-and-swap row decides the order: a publication that is stored first is removed by the cleanup that comes after it, and a publication that
 * comes after the cleanup finds another epoch and is refused with the closed word "fenced" (it is never stored and never reported as stored). The epoch is raised even when nothing was removed, so that a
 * publisher that saw the row absent is fenced too. A document of the first spelling (four fields, no "epoch") has the epoch 0 and is read as it always was; the epoch is written, as a fifth field, only
 * once it is raised (a whole number from 1 to Limits::EPOCH_MAX), and a document with any other fifth field, or with an epoch beyond the bound, is not a Results. The bound is never wrapped around: at it
 * the fence is "exhausted" (the entries are removed and the cleanup says that the order of a late publication is no longer proven). A measurement is not guarded by the epoch (PageSpeed is not
 * bound to an authorization), and every change of the document that is not a cleanup (a measurement, a retention sweep, a clearing by kind) keeps the epoch it finds. A cleanup of an old grant can
 * fence a publisher of a newer grant that read the same epoch: that publisher is refused, its entries (and every other entry of the document) stay, and nothing is asked of Google again by it.
 *
 * VERSION 2 (central Google tools): a third list, "central" (at most Limits::MAX_CENTRAL_INSPECTIONS records of CentralToolResult, oldest provider fetched_at first), beside the unchanged direct lists. A version 1
 * document is read by the old rule and moved to version 2 in memory (empty central list); reading writes nothing and only the first real change writes version 2. A central record holds the WHOLE identity
 * (CentralToolIdentity: binding, epoch, revision, pin revision) and is found only by equality with it: never by the digest alone, never by the 16-character direct identities, never as a fallback of another backend or
 * address. The grant cleanup (without_grant*()) removes direct entries only and leaves the central list (the epoch fence it raises applies to central publication too); the retention, clearing ("central" or "all") and
 * the bounds apply to it. Every construction passes the central list on, so no path can lose it silently.
 */
final class Results implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION        = 2;
	public const LEGACY_VERSION = 1;

	/**
	 * The kinds of object an entry can be for.
	 */
	public const KINDS = array( 'post', 'term', 'url' );

	/**
	 * Creates the value. Every construction passes the central bucket on: there is no default for it, so no path can drop it silently.
	 *
	 * @param int                                                                                                                        $revision    The revision.
	 * @param list<array{k: string, i: string, o: array{kind: string, id: int}, u: string, t: int, r: array<string, mixed>, g?: string}> $inspections The inspections, oldest first.
	 * @param list<array{k: string, i: string, o: array{kind: string, id: int}, u: string, t: int, r: array<string, mixed>, g?: string}> $pagespeed   The measurements, oldest first.
	 * @param list<array<string, mixed>>                                                                                                 $central     The central inspections (CentralToolResult records), oldest first.
	 * @param int                                                                                                                        $epoch       The publication epoch (0 for a document that never had a cleanup).
	 */
	private function __construct(
		private readonly int $revision,
		private readonly array $inspections,
		private readonly array $pagespeed,
		private readonly array $central,
		private readonly int $epoch = 0,
	) {
	}

	/**
	 * The results of a site that inspected and measured nothing.
	 */
	public static function defaults(): self {
		return new self( 0, array(), array(), array() );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		// Version 1 (read by exactly the old rule, two spellings: four fields, epoch 0, or the epoch as the fifth) is moved IN MEMORY to version 2 with an empty central bucket; reading writes nothing. Version 2 has the
		// central bucket as a member (always written) and, as before, the epoch last only once a cleanup raised it (never 0).
		$legacy = array(
			Shape::exact( $document, array( 'version', 'revision', 'inspections', 'pagespeed' ) ),
			Shape::exact( $document, array( 'version', 'revision', 'inspections', 'pagespeed', 'epoch' ) ),
		);
		$modern = array(
			Shape::exact( $document, array( 'version', 'revision', 'inspections', 'pagespeed', 'central' ) ),
			Shape::exact( $document, array( 'version', 'revision', 'inspections', 'pagespeed', 'central', 'epoch' ) ),
		);
		$old    = $legacy[0] || $legacy[1];
		$fenced = $legacy[1] || $modern[1];

		if ( ( ! $old && ! $modern[0] && ! $modern[1] ) || ( $old ? self::LEGACY_VERSION : self::VERSION ) !== $document['version'] || ! Shape::whole( $document['revision'], 0, 2147483647 ) || ( $fenced && ! Shape::whole( $document['epoch'], 1, Limits::EPOCH_MAX ) ) ) {
			return null;
		}

		$inspections = self::read_list( $document['inspections'], Limits::MAX_INSPECTIONS, false );
		$pagespeed   = self::read_list( $document['pagespeed'], Limits::MAX_PAGESPEED, true );
		$central     = $old ? array() : self::read_central( $document['central'] );

		return null === $inspections || null === $pagespeed || null === $central ? null : new self( $document['revision'], $inspections, $pagespeed, $central, $fenced ? (int) $document['epoch'] : 0 );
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
			'version'     => self::VERSION,
			'revision'    => $this->revision,
			'inspections' => $this->inspections,
			'pagespeed'   => $this->pagespeed,
			'central'     => $this->central,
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
	 * The stored inspection with exactly this key and this identity; null when there is none.
	 *
	 * @param string $key    The key (Identity::inspection_key()).
	 * @param string $target The identity of the connection now (Identity::target()).
	 * @return array{key: string, object: array{kind: string, id: int}, url: string, at: int, result: InspectionResult}|null
	 */
	public function inspection( string $key, string $target ): ?array {
		foreach ( $this->inspections as $entry ) {
			if ( $entry['k'] === $key && $entry['i'] === $target ) {
				$result = InspectionResult::from_array( $entry['r'] );

				return null === $result ? null : array(
					'key'    => $entry['k'],
					'object' => $entry['o'],
					'url'    => $entry['u'],
					'at'     => $entry['t'],
					'result' => $result,
				);
			}
		}

		return null;
	}

	/**
	 * The stored inspections of this identity, newest first.
	 *
	 * @param string $target The identity of the connection now (Identity::target()).
	 * @return list<array{key: string, object: array{kind: string, id: int}, url: string, at: int, result: InspectionResult}>
	 */
	public function inspections( string $target ): array {
		$list = array();

		foreach ( array_reverse( $this->inspections ) as $entry ) {
			$result = $entry['i'] === $target ? InspectionResult::from_array( $entry['r'] ) : null;

			if ( null !== $result ) {
				$list[] = array(
					'key'    => $entry['k'],
					'object' => $entry['o'],
					'url'    => $entry['u'],
					'at'     => $entry['t'],
					'result' => $result,
				);
			}
		}

		return $list;
	}

	/**
	 * The stored measurement with exactly this key and this identity; null when there is none.
	 *
	 * @param string $key    The key (Identity::pagespeed_key()).
	 * @param string $target The identity of the key now (Identity::key_target()).
	 * @return array{key: string, object: array{kind: string, id: int}, url: string, at: int, result: PageSpeedResult}|null
	 */
	public function measurement( string $key, string $target ): ?array {
		foreach ( $this->pagespeed as $entry ) {
			if ( $entry['k'] === $key && $entry['i'] === $target ) {
				$result = PageSpeedResult::from_array( $entry['r'] );

				return null === $result ? null : array(
					'key'    => $entry['k'],
					'object' => $entry['o'],
					'url'    => $entry['u'],
					'at'     => $entry['t'],
					'result' => $result,
				);
			}
		}

		return null;
	}

	/**
	 * The stored measurements of this identity, newest first.
	 *
	 * @param string $target The identity of the key now (Identity::key_target()).
	 * @return list<array{key: string, object: array{kind: string, id: int}, url: string, at: int, result: PageSpeedResult}>
	 */
	public function measurements( string $target ): array {
		$list = array();

		foreach ( array_reverse( $this->pagespeed ) as $entry ) {
			$result = $entry['i'] === $target ? PageSpeedResult::from_array( $entry['r'] ) : null;

			if ( null !== $result ) {
				$list[] = array(
					'key'    => $entry['k'],
					'object' => $entry['o'],
					'url'    => $entry['u'],
					'at'     => $entry['t'],
					'result' => $result,
				);
			}
		}

		return $list;
	}

	/**
	 * The stored central inspection of exactly this identity (equal to the stored one member by member, never by digest alone) and this address; null when there is none. A local read: nothing is written, requested or
	 * repaired, and another identity, address or backend is never a fallback. "fresh_until" is the provider's: whether it is old is judged from it by the caller.
	 *
	 * @param array<string, mixed> $ident The identity now (CentralToolIdentity).
	 * @param string               $url   The inspected address.
	 * @return array{key: string, object: array{kind: string, id: int}, url: string, operation_id: string, fetched_at: int, fresh_until: int, result: InspectionResult}|null
	 */
	public function central_inspection( array $ident, string $url ): ?array {
		foreach ( $this->central as $entry ) {
			if ( $entry['x'] === $ident && $entry['u'] === $url ) {
				return self::central_view( $entry );
			}
		}

		return null;
	}

	/**
	 * The stored central inspections of exactly this identity, newest fetched first.
	 *
	 * @param array<string, mixed> $ident The identity now (CentralToolIdentity).
	 * @return list<array{key: string, object: array{kind: string, id: int}, url: string, operation_id: string, fetched_at: int, fresh_until: int, result: InspectionResult}>
	 */
	public function central_inspections( array $ident ): array {
		$list = array();

		foreach ( array_reverse( $this->central ) as $entry ) {
			$view = $entry['x'] === $ident ? self::central_view( $entry ) : null;

			if ( null !== $view ) {
				$list[] = $view;
			}
		}

		return $list;
	}

	/**
	 * With a central inspection (CentralToolResult::inspection()) stored, or the closed word of why not. A result is the tuple (operation_id, fetched_at) of a whole identity and address (the operation UUID is reused
	 * by the broker for a refreshed result, so it is not unique): the same tuple with the very same data is nothing to write (the same object comes back); the same provider fetched_at with other data, or under another
	 * identity, is "conflict" and never overwritten; a strictly LATER fetched_at replaces the entry (same UUID or another), an older one is "stale_observation"; a record that the strict reader refuses is "invalid", one
	 * older than the retention (or beyond the bound, so it would not be kept) is "expired". Nothing is stamped with a time of now, and the direct buckets are untouched.
	 *
	 * @param array<string, mixed> $record The CentralToolResult::inspection() record.
	 * @param int                  $now    The time, for the retention.
	 * @return self|string The document, or "invalid", "conflict", "stale_observation" or "expired".
	 */
	public function with_central_inspection( array $record, int $now ): self|string {
		$read = CentralToolResult::read_inspection( $record );

		if ( null === $read ) {
			return 'invalid';
		}

		$entries = array();

		foreach ( $this->central as $entry ) {
			if ( $entry['k'] !== $read['k'] ) {
				$entries[] = $entry;

				continue;
			}

			// The operation UUID is NOT an attempt or result id: the broker reuses the same operation for a newer refreshed result of the same request. A result is the tuple (operation_id, fetched_at) under
			// the same whole identity and address: the very same tuple with the very same data is nothing to write, the same time with other data (or under another identity) contradicts it, and a strictly
			// LATER provider fetched_at replaces the entry whether the UUID is the same or another; an older one never does.
			if ( $entry === $read ) {
				return $this;
			}

			if ( $entry['x'] !== $read['x'] || $entry['fa'] === $read['fa'] ) {
				return 'conflict';
			}

			if ( $read['fa'] < $entry['fa'] ) {
				return 'stale_observation';
			}
		}

		$entries[] = $read;
		$kept      = self::central_bounded( $entries, $now );

		return in_array( $read, $kept, true ) ? new self( $this->revision + 1, $this->inspections, $this->pagespeed, $kept, $this->epoch ) : 'expired';
	}

	/**
	 * With a central inspection published under the publication epoch: the change of with_central_inspection(), only while the document has exactly the epoch the publisher read before its last look; any other (or none)
	 * is "fenced" and nothing changes. The same fence as the direct publication (a cleanup of any grant raises it, so it also fences a central publisher that read the older epoch). Pure; no claim of atomicity with the queue row.
	 *
	 * @param int|null             $epoch  The epoch the publisher read from the row.
	 * @param array<string, mixed> $record The CentralToolResult::inspection() record.
	 * @param int                  $now    The time, for the retention.
	 * @return self|string The document, or "fenced", "invalid", "conflict", "stale_observation" or "expired".
	 */
	public function publish_central_inspection( ?int $epoch, array $record, int $now ): self|string {
		return null === $epoch || $epoch !== $this->epoch ? 'fenced' : $this->with_central_inspection( $record, $now );
	}

	/**
	 * With an inspection stored (an entry of the same key is replaced). The bounds are kept: none older than the retention, at most MAX_INSPECTIONS (the oldest go first).
	 *
	 * @param string                       $target The identity of the connection (Identity::target()).
	 * @param array{kind: string, id: int} $owner  The object the address belongs to.
	 * @param string                       $url    The inspected address (the normalized form).
	 * @param int                          $at     The time it was observed.
	 * @param InspectionResult             $result The result.
	 * @param int                          $now    The time, for the retention.
	 * @param string|null                  $grant  The grant identity the result was observed under (Identity::grant()); none writes the entry in its first spelling (no "g"), and so does anything that is not sixteen hexadecimal characters.
	 */
	public function with_inspection( string $target, array $owner, string $url, int $at, InspectionResult $result, int $now, ?string $grant = null ): self {
		$key     = Identity::inspection_key( $target, $url );
		$entries = array_values( array_filter( $this->inspections, static fn ( array $entry ): bool => $entry['k'] !== $key ) );

		$entry = array(
			'k' => $key,
			'i' => $target,
			'o' => $owner,
			'u' => $url,
			't' => $at,
			'r' => $result->to_array(),
		);

		if ( Shape::hex( $grant, 16 ) ) {
			$entry['g'] = (string) $grant;
		}

		$entries[] = $entry;

		return new self( $this->revision + 1, self::bounded( $entries, Limits::MAX_INSPECTIONS, $now ), self::bounded( $this->pagespeed, Limits::MAX_PAGESPEED, $now ), $this->central, $this->epoch );
	}

	/**
	 * With an inspection published under a publication epoch: the very change of with_inspection(), but only while this document has exactly the epoch the publisher read before its last look at the
	 * connection. Any other epoch (a cleanup of a disconnected grant raised it meanwhile, or the publisher could not read the epoch at all) is refused with the closed word "fenced", and nothing is
	 * changed. Pure: the epoch is a value the publisher captured before the compare-and-swap, never read from another store inside it.
	 *
	 * @param int|null                     $epoch  The epoch the publisher read from the row before its last look (null: it could not read one).
	 * @param string                       $target The identity of the connection (Identity::target()).
	 * @param array{kind: string, id: int} $owner  The object the address belongs to.
	 * @param string                       $url    The inspected address (the normalized form).
	 * @param int                          $at     The time it was observed.
	 * @param InspectionResult             $result The result.
	 * @param int                          $now    The time, for the retention.
	 * @param string|null                  $grant  The grant identity the result was observed under (Identity::grant()).
	 * @return self|string The document with the inspection, or the closed word of the refusal.
	 */
	public function publish_inspection( ?int $epoch, string $target, array $owner, string $url, int $at, InspectionResult $result, int $now, ?string $grant = null ): self|string {
		return null === $epoch || $epoch !== $this->epoch ? 'fenced' : $this->with_inspection( $target, $owner, $url, $at, $result, $now, $grant );
	}

	/**
	 * Without the inspections that one grant made: the entries that carry its grant identity, and the entries of the first spelling (no grant identity) whose target identity is exactly one that
	 * the grant itself makes for a property it named (Identity::targets()). Nothing else is touched: not an entry of another grant, not a measurement, and not an entry that has no grant identity
	 * and whose target is not one of those (it cannot be attributed to this grant or to another, so it stays and is COUNTED). The document is the same object when nothing was removed, so that
	 * no write is made for it. Pure.
	 *
	 * @param string             $grant   The grant identity (Identity::grant()).
	 * @param array<int, string> $targets The target identities the grant itself makes for the properties it named (Identity::targets()).
	 * @return array{results: self, removed: int, unattributed: int} The document without them, how many inspections were removed and how many entries without a grant identity are still there.
	 *
	 * @phpstan-param list<string> $targets
	 */
	public function without_grant( string $grant, array $targets ): array {
		$kept         = array();
		$removed      = 0;
		$unattributed = 0;

		foreach ( $this->inspections as $entry ) {
			$own = $entry['g'] ?? null;

			if ( ( null !== $own && $own === $grant ) || ( null === $own && in_array( $entry['i'], $targets, true ) ) ) {
				++$removed;

				continue;
			}

			if ( null === $own ) {
				++$unattributed;
			}

			$kept[] = $entry;
		}

		return array(
			'results'      => 0 === $removed ? $this : new self( $this->revision + 1, $kept, $this->pagespeed, $this->central, $this->epoch ),
			'removed'      => $removed,
			'unattributed' => $unattributed,
		);
	}

	/**
	 * Without the inspections that one grant made (exactly as without_grant() decides which) AND with the publication epoch raised by one in the same document, whether or not an entry was removed:
	 * the removal and the fence are one change of one row, so a publisher that read the old epoch is refused by the same compare-and-swap that this change wins, and one that published first is removed
	 * by it. The epoch stops at Limits::EPOCH_MAX and is never wrapped around or reset: there the entries are still removed, the document is the same object when none was, and the answer says
	 * "exhausted", so that the cleanup cannot claim that a late publication is fenced. A measurement is not touched. Pure.
	 *
	 * @param string             $grant   The grant identity (Identity::grant()).
	 * @param array<int, string> $targets The target identities the grant itself makes for the properties it named (Identity::targets()).
	 * @return array{results: self, removed: int, unattributed: int, fence: string} The document, how many inspections were removed, how many entries without a grant identity stay, and the fence ("raised" or "exhausted").
	 *
	 * @phpstan-param list<string> $targets
	 */
	public function without_grant_fenced( string $grant, array $targets ): array {
		$out    = $this->without_grant( $grant, $targets );
		$base   = $out['results'];
		$raised = $this->epoch < Limits::EPOCH_MAX;

		return array(
			'results'      => $raised ? new self( $base->revision + ( $base === $this ? 1 : 0 ), $base->inspections, $base->pagespeed, $base->central, $this->epoch + 1 ) : $base,
			'removed'      => $out['removed'],
			'unattributed' => $out['unattributed'],
			'fence'        => $raised ? 'raised' : 'exhausted',
		);
	}

	/**
	 * With a measurement stored (an entry of the same key is replaced). The bounds are kept: none older than the retention, at most MAX_PAGESPEED (the oldest go first).
	 *
	 * @param string                       $target The identity of the key (Identity::key_target()).
	 * @param array{kind: string, id: int} $owner  The object the address belongs to.
	 * @param string                       $url    The measured address (the normalized form).
	 * @param int                          $at     The time it was observed.
	 * @param PageSpeedResult              $result The result.
	 * @param int                          $now    The time, for the retention.
	 */
	public function with_measurement( string $target, array $owner, string $url, int $at, PageSpeedResult $result, int $now ): self {
		$key     = Identity::pagespeed_key( $target, $result->strategy, $result->category, $url );
		$entries = array_values( array_filter( $this->pagespeed, static fn ( array $entry ): bool => $entry['k'] !== $key ) );

		$entries[] = array(
			'k' => $key,
			'i' => $target,
			'o' => $owner,
			'u' => $url,
			't' => $at,
			'r' => $result->to_array(),
		);

		return new self( $this->revision + 1, self::bounded( $this->inspections, Limits::MAX_INSPECTIONS, $now ), self::bounded( $entries, Limits::MAX_PAGESPEED, $now ), $this->central, $this->epoch );
	}

	/**
	 * Without the entries older than the retention (the same document when there is none).
	 *
	 * @param int $now The time.
	 */
	public function pruned( int $now ): self {
		$inspections = self::bounded( $this->inspections, Limits::MAX_INSPECTIONS, $now );
		$pagespeed   = self::bounded( $this->pagespeed, Limits::MAX_PAGESPEED, $now );
		$central     = self::central_bounded( $this->central, $now );

		return $inspections === $this->inspections && $pagespeed === $this->pagespeed && $central === $this->central ? $this : new self( $this->revision + 1, $inspections, $pagespeed, $central, $this->epoch );
	}

	/**
	 * The first second at which an entry is older than the retention: the oldest time of any entry plus the retention days plus one second (an entry is kept while its time is at least "now" minus the
	 * retention, so it is dropped from the second after its time plus the retention). Null when there is no entry. Pure: no clock.
	 */
	public function next_expiry(): ?int {
		$first = null;

		foreach ( array( $this->inspections, $this->pagespeed ) as $entries ) {
			foreach ( $entries as $entry ) {
				if ( null === $first || $entry['t'] < $first ) {
					$first = $entry['t'];
				}
			}
		}

		// A central entry ages by the provider's own fetched_at.
		foreach ( $this->central as $entry ) {
			if ( null === $first || $entry['fa'] < $first ) {
				$first = $entry['fa'];
			}
		}

		return null === $first ? null : $first + Limits::RESULT_DAYS * 86400 + 1;
	}

	/**
	 * Without the stored results of one kind or of both. "inspection" and "pagespeed" keep their old meaning (the direct inspections, the measurements); "central" clears only the central inspections; "all" clears all three.
	 *
	 * @param string $what "inspection", "pagespeed", "central" or "all".
	 */
	public function cleared( string $what ): self {
		$inspections = in_array( $what, array( 'inspection', 'all' ), true ) ? array() : $this->inspections;
		$pagespeed   = in_array( $what, array( 'pagespeed', 'all' ), true ) ? array() : $this->pagespeed;
		$central     = in_array( $what, array( 'central', 'all' ), true ) ? array() : $this->central;

		return $inspections === $this->inspections && $pagespeed === $this->pagespeed && $central === $this->central ? $this : new self( $this->revision + 1, $inspections, $pagespeed, $central, $this->epoch );
	}

	/**
	 * The entries without the ones older than the retention and without the oldest beyond the bound.
	 *
	 * @param list<array{k: string, i: string, o: array{kind: string, id: int}, u: string, t: int, r: array<string, mixed>, g?: string}> $entries The entries.
	 * @param int                                                                                                                        $max     The most entries.
	 * @param int                                                                                                                        $now     The time.
	 * @return list<array{k: string, i: string, o: array{kind: string, id: int}, u: string, t: int, r: array<string, mixed>, g?: string}>
	 */
	private static function bounded( array $entries, int $max, int $now ): array {
		$oldest = $now - Limits::RESULT_DAYS * 86400;
		$kept   = array_values( array_filter( $entries, static fn ( array $entry ): bool => $entry['t'] >= $oldest ) );

		usort( $kept, static fn ( array $a, array $b ): int => $a['t'] <=> $b['t'] );

		return array_slice( $kept, -$max );
	}

	/**
	 * The central entries without the ones older than the retention (by the provider's fetched_at) and without the oldest beyond MAX_CENTRAL_INSPECTIONS, oldest first.
	 *
	 * @param list<array<string, mixed>> $entries The entries.
	 * @param int                        $now     The time.
	 * @return list<array<string, mixed>>
	 */
	private static function central_bounded( array $entries, int $now ): array {
		$oldest = $now - Limits::RESULT_DAYS * 86400;
		$kept   = array_values( array_filter( $entries, static fn ( array $entry ): bool => $entry['fa'] >= $oldest ) );

		usort( $kept, static fn ( array $a, array $b ): int => $a['fa'] <=> $b['fa'] );

		return array_slice( $kept, -Limits::MAX_CENTRAL_INSPECTIONS );
	}

	/**
	 * The view of a stored central entry.
	 *
	 * @param array<string, mixed> $entry The entry.
	 * @return array{key: string, object: array{kind: string, id: int}, url: string, operation_id: string, fetched_at: int, fresh_until: int, result: InspectionResult}|null
	 */
	private static function central_view( array $entry ): ?array {
		$result = InspectionResult::from_array( $entry['r'] );

		return null === $result ? null : array(
			'key'          => $entry['k'],
			'object'       => $entry['o'],
			'url'          => $entry['u'],
			'operation_id' => $entry['op'],
			'fetched_at'   => $entry['fa'],
			'fresh_until'  => $entry['fu'],
			'result'       => $result,
		);
	}

	/**
	 * Reads the stored central bucket; null when it is not exactly what with_central_inspection() writes (a list within the bound, oldest first by fetched_at, each key once, every record strict).
	 *
	 * @param mixed $stored The stored list.
	 * @return list<array<string, mixed>>|null
	 */
	private static function read_central( mixed $stored ): ?array {
		if ( ! is_array( $stored ) || ! array_is_list( $stored ) || count( $stored ) > Limits::MAX_CENTRAL_INSPECTIONS ) {
			return null;
		}

		$clean = array();
		$keys  = array();
		$prior = 0;

		foreach ( $stored as $entry ) {
			$read = CentralToolResult::read_inspection( $entry );

			if ( null === $read || $read['fa'] < $prior || isset( $keys[ $read['k'] ] ) ) {
				return null;
			}

			$prior              = $read['fa'];
			$keys[ $read['k'] ] = true;
			$clean[]            = $read;
		}

		return $clean;
	}

	/**
	 * Reads a stored list of entries; null when it is not exactly what the builders write.
	 *
	 * @param mixed $stored     The stored list.
	 * @param int   $max        The most entries.
	 * @param bool  $pagespeed  Whether the entries are measurements (otherwise inspections).
	 * @return list<array{k: string, i: string, o: array{kind: string, id: int}, u: string, t: int, r: array<string, mixed>, g?: string}>|null
	 */
	private static function read_list( mixed $stored, int $max, bool $pagespeed ): ?array {
		if ( ! is_array( $stored ) || ! array_is_list( $stored ) || count( $stored ) > $max ) {
			return null;
		}

		$clean = array();
		$keys  = array();
		$prior = 0;

		foreach ( $stored as $entry ) {
			$read = self::read_entry( $entry, $pagespeed );

			// Oldest first, and each key once.
			if ( null === $read || $read['t'] < $prior || isset( $keys[ $read['k'] ] ) ) {
				return null;
			}

			$prior              = $read['t'];
			$keys[ $read['k'] ] = true;
			$clean[]            = $read;
		}

		return $clean;
	}

	/**
	 * Reads one stored entry.
	 *
	 * @param mixed $entry     The entry.
	 * @param bool  $pagespeed Whether it is a measurement.
	 * @return array{k: string, i: string, o: array{kind: string, id: int}, u: string, t: int, r: array<string, mixed>, g?: string}|null
	 */
	private static function read_entry( mixed $entry, bool $pagespeed ): ?array {
		// Two spellings, and only these: the first (six fields) and, for an inspection, the one with the grant identity "g" as the seventh. A measurement is never bound to a grant.
		$first = Shape::exact( $entry, array( 'k', 'i', 'o', 'u', 't', 'r' ) );
		$grant = ! $pagespeed && Shape::exact( $entry, array( 'k', 'i', 'o', 'u', 't', 'r', 'g' ) );

		if ( ( ! $first && ! $grant ) || ! Shape::hex( $entry['k'], 32 ) || ! Shape::hex( $entry['i'], 16 ) || ! is_string( $entry['u'] ) || ! Shape::whole( $entry['t'], 946684800, 4102444800 ) || ! is_array( $entry['r'] ) || ( $grant && ! Shape::hex( $entry['g'], 16 ) ) ) {
			return null;
		}

		$object = $entry['o'];
		$judged = UrlPolicy::inspect( $entry['u'] );

		if ( ! Shape::exact( $object, array( 'kind', 'id' ) ) || ! Shape::word( $object['kind'], self::KINDS ) || ! Shape::whole( $object['id'], 1, 9007199254740991 ) || ! $judged['ok'] || $judged['url'] !== $entry['u'] ) {
			return null;
		}

		if ( $pagespeed ) {
			$result = PageSpeedResult::from_array( $entry['r'] );
			$key    = null === $result ? '' : Identity::pagespeed_key( $entry['i'], $result->strategy, $result->category, $entry['u'] );
		} else {
			$result = InspectionResult::from_array( $entry['r'] );
			$key    = Identity::inspection_key( $entry['i'], $entry['u'] );
		}

		if ( null === $result || $key !== $entry['k'] ) {
			return null;
		}

		$read = array(
			'k' => $entry['k'],
			'i' => $entry['i'],
			'o' => array(
				'kind' => (string) $object['kind'],
				'id'   => (int) $object['id'],
			),
			'u' => $entry['u'],
			't' => $entry['t'],
			'r' => $result->to_array(),
		);

		if ( $grant ) {
			$read['g'] = (string) $entry['g'];
		}

		return $read;
	}
}
