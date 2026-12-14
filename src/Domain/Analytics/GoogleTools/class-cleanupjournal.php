<?php
/**
 * The record of the disconnected connections whose cleanup is not finished.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\Service;

/**
 * The versioned document that keeps, for as long as something is left, the identity of a Google authorization that was taken away from the site (disconnected, discarded with its secret store, or
 * replaced by a newer consent), so that the cleanup of what came from exactly that authorization can be repeated later, by an authorized person, without asking anybody for the identity and without
 * reconnecting. It exists because the identity is lost with the configuration: a digest on a stored result has no inverse, and nothing else names the old authorization after the change.
 *
 * An entry holds only what the cleanup needs and nothing that opens anything: the service, the site, the fingerprint of the client (never the client ID), the authorization (16 hexadecimal characters),
 * the scope Google granted, the target identities the connection made for the properties it named (digests, no property), a state, the time it was recorded and, for each part of the cleanup, the fixed
 * word of what came of it. No token, no secret, no account name, no address and no raw property is in it. Its key is the grant identity (Identity::grant()), so one authorization has one entry however
 * many times it is captured.
 *
 *  - "prepared": the identity was captured from the configuration and recorded BEFORE the change that takes it away. It says nothing yet about that change: the change may not have been made (it failed, or
 *    the process stopped), and then the authorization is still the connection's. A prepared entry is never cleaned on its own word: it is settled by looking at the configuration read fresh (still names the
 *    authorization: the entry is dropped and nothing is cleaned; no longer names it: it is disconnected);
 *  - "disconnected": the configuration no longer names the authorization, so the cleanup of what it made may be made (after one more look at the configuration, outside every compare-and-swap).
 *
 * The parts are the closed list of the service (token, cache, and for Search Console queue, history and results) and each has a word of Result::CLEANUP_WORDS, or "pending" while nothing was made. An entry
 * whose every part is "ok" is removed. An entry whose parts are only "ok" and "unattributed" (older data that has no provenance stays and is counted, a retry cannot attribute it) stays as the honest
 * record, and is dropped when the longest retention of the family (the history, plus one day) has passed, because the older data it could not attribute is then gone by its own age. A full record
 * (Limits::CLEANUP_ENTRIES) REFUSES a new entry with the word "full": no entry is ever evicted to make room, so a disconnected authorization is never forgotten silently.
 *
 * Bounds and strictness: version 1, at most Limits::CLEANUP_ENTRIES entries, at most Limits::CLEANUP_TARGETS targets of an entry, at most Limits::CLEANUP_BYTES stored (the storage), the entry keys exactly
 * in the order written here, every identity re-derived and compared (the key has to be the grant identity of the entry's own parts), every word of the closed lists. A stored value that is not exactly what
 * to_array() writes is not a CleanupJournal and is never replaced. It is working data: it is never exported and nothing here is a secret.
 *
 * @phpstan-type Entry array{id: string, s: string, n: int, c: string, a: string, x: string, tg: list<string>, st: string, t: int, ps: array<string, string>}
 */
final class CleanupJournal implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The states of an entry.
	 */
	public const PREPARED     = 'prepared';
	public const DISCONNECTED = 'disconnected';

	/**
	 * The word of a part that nothing was made for yet.
	 */
	public const PENDING = 'pending';

	/**
	 * The word of a refused new entry: the record is full.
	 */
	public const FULL = 'full';

	/**
	 * The parts of the cleanup of each service, in the order they are made.
	 */
	private const PARTS = array(
		Service::SEARCH_CONSOLE => array( 'token', 'cache', 'queue', 'history', 'results' ),
		Service::GA4            => array( 'token', 'cache' ),
	);

	/**
	 * The words of a part that a repeat of the cleanup can still improve: nothing was made yet, the secret store was locked or still held the token, a row could not be read or written, a write kept
	 * losing its race, the final check did not hold, or the part was not wired when it was made. "unattributed", "unidentified" and "exhausted" are not on the list: a repeat would say the same.
	 */
	private const RETRIABLE = array( self::PENDING, 'left', 'locked', 'newer', 'invalid', 'unavailable', 'conflict', 'failed', 'skipped', 'missing' );

	/**
	 * Creates the value.
	 *
	 * @param int                              $revision The revision.
	 * @param array<int, array<string, mixed>> $entries  The entries, in the order they were recorded.
	 *
	 * @phpstan-param list<Entry> $entries
	 */
	private function __construct(
		private readonly int $revision,
		private readonly array $entries,
	) {
	}

	/**
	 * The record of a site that has no unfinished cleanup.
	 */
	public static function defaults(): self {
		return new self( 0, array() );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( ! Shape::exact( $document, array( 'version', 'revision', 'entries' ) ) || self::VERSION !== $document['version'] || ! Shape::whole( $document['revision'], 0, 2147483647 ) ) {
			return null;
		}

		$list = $document['entries'];

		if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > Limits::CLEANUP_ENTRIES ) {
			return null;
		}

		$entries = array();
		$keys    = array();

		foreach ( $list as $one ) {
			$read = self::read_entry( $one );

			if ( null === $read || isset( $keys[ $read['id'] ] ) ) {
				return null;
			}

			$keys[ $read['id'] ] = true;
			$entries[]           = $read;
		}

		return new self( $document['revision'], $entries );
	}

	/**
	 * Which state a stored value is in by its version: "current", "newer" or "invalid".
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function state_of( array $document ): string {
		return Shape::version_state( $document, self::VERSION );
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
			'entries'  => $this->entries,
		);
	}

	/**
	 * The revision: grows by one with every change.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * Every word a part can have in this record: "pending" and the words of a cleanup.
	 *
	 * @return list<string>
	 */
	public static function words(): array {
		return array_merge( array( self::PENDING ), Result::CLEANUP_WORDS );
	}

	/**
	 * The parts of the cleanup of a service, in the order they are made; none for an unknown service.
	 *
	 * @param string $service The service id.
	 * @return list<string>
	 */
	public static function parts_of( string $service ): array {
		return self::PARTS[ $service ] ?? array();
	}

	/**
	 * Whether a repeat of the cleanup can still improve a part that has this word.
	 *
	 * @param string $word The word of the part.
	 */
	public static function retriable( string $word ): bool {
		return in_array( $word, self::RETRIABLE, true );
	}

	/**
	 * Whether every part is done ("ok"): the entry is then no longer needed.
	 *
	 * @param array<string, string> $parts The parts and their words.
	 */
	public static function complete( array $parts ): bool {
		foreach ( $parts as $word ) {
			if ( 'ok' !== $word ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Makes the entry of one captured identity, in the state "prepared" with every part pending; null when the identity is not what it must be (an unknown service, a client or an authorization that is not
	 * sixteen hexadecimal characters, a scope of another shape, a target that is not a digest, more targets than the bound, a time outside the years the family knows). The properties themselves are never
	 * kept: only the target identities the grant makes for them (Identity::targets()), and only for Search Console.
	 *
	 * @param array{service: string, site: int, client: string, authorization: string, scope: string} $grant   The parts of a report binding without its property.
	 * @param array<int, string>                                                                      $targets The target identities of the properties the connection named.
	 * @param int                                                                                     $now     The time.
	 * @return Entry|null
	 *
	 * @phpstan-param list<string> $targets
	 */
	public static function entry( array $grant, array $targets, int $now ): ?array {
		$id = Identity::grant( $grant );

		if ( null === $id || ! Shape::whole( $now, 946684800, 4102444800 ) ) {
			return null;
		}

		$kept = array();

		if ( Service::SEARCH_CONSOLE === $grant['service'] ) {
			foreach ( $targets as $target ) {
				if ( ! Shape::hex( $target, 16 ) ) {
					return null;
				}

				$kept[ $target ] = $target;
			}

			if ( count( $kept ) > Limits::CLEANUP_TARGETS ) {
				return null;
			}
		}

		$parts = array();

		foreach ( self::parts_of( $grant['service'] ) as $part ) {
			$parts[ $part ] = self::PENDING;
		}

		return array(
			'id' => $id,
			's'  => $grant['service'],
			'n'  => $grant['site'],
			'c'  => $grant['client'],
			'a'  => $grant['authorization'],
			'x'  => $grant['scope'],
			'tg' => array_values( $kept ),
			'st' => self::PREPARED,
			't'  => $now,
			'ps' => $parts,
		);
	}

	/**
	 * The entries, in the order they were recorded.
	 *
	 * @return list<Entry>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * The entry of one identity.
	 *
	 * @param string $id The grant identity.
	 * @return Entry|null
	 */
	public function find( string $id ): ?array {
		foreach ( $this->entries as $entry ) {
			if ( $entry['id'] === $id ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * What a screen or a tool may say about the entries, and nothing more: the service, the state, the time it was recorded and the words of the parts. No identity digest, no scope, no target.
	 *
	 * @return list<array{service: string, state: string, since: int, parts: array<string, string>}>
	 */
	public function summary(): array {
		$list = array();

		foreach ( $this->entries as $entry ) {
			$list[] = array(
				'service' => $entry['s'],
				'state'   => $entry['st'],
				'since'   => $entry['t'],
				'parts'   => $entry['ps'],
			);
		}

		return $list;
	}

	/**
	 * With the entries of captured identities recorded as "prepared". An identity that is already recorded (the same authorization captured again: a disconnect that was tried again) keeps the entry it
	 * has, with its state and its words: a prepared entry never goes back and a disconnected one is never made prepared again. The entries that have aged out (see the class) are dropped first, to make
	 * room. All or nothing: when the new entries do not fit, the answer is the closed word "full" and nothing is changed, and nothing that is recorded is ever evicted. The same document when there is
	 * nothing to add and nothing to drop, so that no write is made for it. Pure.
	 *
	 * @param array<int, array<string, mixed>> $entries The entries (see entry()).
	 * @param int                              $now     The time, for the entries that have aged out.
	 * @return self|string The document, or the closed word of the refusal ("full", or "invalid" for an entry that is not what entry() makes).
	 *
	 * @phpstan-param list<Entry> $entries
	 */
	public function with_prepared( array $entries, int $now ): self|string {
		$base  = $this->pruned( $now );
		$known = array();
		$added = array();

		foreach ( $base->entries as $entry ) {
			$known[ $entry['id'] ] = true;
		}

		foreach ( $entries as $entry ) {
			$read = self::read_entry( $entry );

			if ( null === $read ) {
				return 'invalid';
			}

			if ( ! isset( $known[ $read['id'] ] ) && ! isset( $added[ $read['id'] ] ) ) {
				$added[ $read['id'] ] = $read;
			}
		}

		if ( array() === $added ) {
			return $base;
		}

		if ( count( $base->entries ) + count( $added ) > Limits::CLEANUP_ENTRIES ) {
			return self::FULL;
		}

		return new self( $base->revision + ( $base === $this ? 1 : 0 ), array_merge( $base->entries, array_values( $added ) ) );
	}

	/**
	 * With the prepared entries of these identities made "disconnected": the change that takes the authorization away was made. An entry that is already disconnected, and an identity that is not recorded,
	 * are left as they are. The same document when nothing changed. Pure.
	 *
	 * @param array<int, string> $ids The grant identities.
	 *
	 * @phpstan-param list<string> $ids
	 */
	public function disconnected( array $ids ): self {
		$changed = false;
		$entries = array();

		foreach ( $this->entries as $entry ) {
			if ( self::PREPARED === $entry['st'] && in_array( $entry['id'], $ids, true ) ) {
				$entry['st'] = self::DISCONNECTED;
				$changed     = true;
			}

			$entries[] = $entry;
		}

		return $changed ? new self( $this->revision + 1, $entries ) : $this;
	}

	/**
	 * Without the PREPARED entries of these identities: the change that was to take the authorization away was not made, so it is still the connection's and nothing is to be cleaned. A disconnected entry
	 * is never removed by this (its cleanup is owed). The same document when nothing changed. Pure.
	 *
	 * @param array<int, string> $ids The grant identities.
	 *
	 * @phpstan-param list<string> $ids
	 */
	public function without_prepared( array $ids ): self {
		$entries = array_values( array_filter( $this->entries, static fn ( array $entry ): bool => ! ( self::PREPARED === $entry['st'] && in_array( $entry['id'], $ids, true ) ) ) );

		return count( $entries ) === count( $this->entries ) ? $this : new self( $this->revision + 1, $entries );
	}

	/**
	 * With what a cleanup came to, part by part, written into the entry of one identity (a part that is not in $words keeps its word): the entry is then disconnected (a cleanup is made only for an
	 * authorization the configuration no longer names), and it is REMOVED when every part is "ok". A word that is not one of the closed list, and a part the service does not have, are ignored. The same
	 * document when the identity is not recorded or nothing would change. Pure.
	 *
	 * @param string                $id    The grant identity.
	 * @param array<string, string> $words The words by part.
	 */
	public function with_parts( string $id, array $words ): self {
		$entries = array();
		$changed = false;

		foreach ( $this->entries as $entry ) {
			if ( $entry['id'] !== $id ) {
				$entries[] = $entry;

				continue;
			}

			$parts = $entry['ps'];

			foreach ( array_keys( $parts ) as $part ) {
				if ( isset( $words[ $part ] ) && in_array( $words[ $part ], self::words(), true ) ) {
					$parts[ $part ] = $words[ $part ];
				}
			}

			$next = array_merge(
				$entry,
				array(
					'st' => self::DISCONNECTED,
					'ps' => $parts,
				)
			);

			if ( self::complete( $parts ) ) {
				$changed = true;

				continue;
			}

			$changed   = $changed || $next !== $entry;
			$entries[] = $next;
		}

		return $changed ? new self( $this->revision + 1, $entries ) : $this;
	}

	/**
	 * Without the entries that only wait for older data without a provenance to age out and whose time has come: disconnected, every part "ok" or "unattributed", recorded longer ago than the longest
	 * retention of the family plus one day (Limits::CLEANUP_LEGACY_DAYS). An entry with any other word is kept however old it is. The same document when none is dropped. Pure: the time is given.
	 *
	 * @param int $now The time.
	 */
	public function pruned( int $now ): self {
		$horizon = Limits::CLEANUP_LEGACY_DAYS * 86400;
		$entries = array_values( array_filter( $this->entries, static fn ( array $entry ): bool => ! ( self::DISCONNECTED === $entry['st'] && self::only_legacy( $entry['ps'] ) && $entry['t'] + $horizon < $now ) ) );

		return count( $entries ) === count( $this->entries ) ? $this : new self( $this->revision + 1, $entries );
	}

	/**
	 * Whether every part is "ok" or "unattributed", and at least one is "unattributed".
	 *
	 * @param array<string, string> $parts The parts and their words.
	 */
	private static function only_legacy( array $parts ): bool {
		$legacy = false;

		foreach ( $parts as $word ) {
			if ( 'unattributed' === $word ) {
				$legacy = true;

				continue;
			}

			if ( 'ok' !== $word ) {
				return false;
			}
		}

		return $legacy;
	}

	/**
	 * Reads one entry; null when it is not exactly what entry() writes (a stored entry is never repaired).
	 *
	 * @param mixed $entry The entry.
	 * @return Entry|null
	 */
	private static function read_entry( mixed $entry ): ?array {
		if ( ! Shape::exact( $entry, array( 'id', 's', 'n', 'c', 'a', 'x', 'tg', 'st', 't', 'ps' ) ) ) {
			return null;
		}

		$service = $entry['s'];

		if ( ! is_string( $service ) || ! Service::is_known( $service ) || ! Shape::whole( $entry['n'], 0, 9007199254740991 ) || ! Shape::hex( $entry['c'], 16 ) || ! Shape::hex( $entry['a'], 16 ) || ! is_string( $entry['x'] ) ) {
			return null;
		}

		if ( ! Shape::word( $entry['st'], array( self::PREPARED, self::DISCONNECTED ) ) || ! Shape::whole( $entry['t'], 946684800, 4102444800 ) ) {
			return null;
		}

		// The key is the grant identity of the entry's own parts: an entry whose key says another authorization, or whose parts are not those of a grant, is not an entry.
		$id = Identity::grant(
			array(
				'service'       => $service,
				'site'          => (int) $entry['n'],
				'client'        => (string) $entry['c'],
				'authorization' => (string) $entry['a'],
				'scope'         => $entry['x'],
			)
		);

		if ( null === $id || $id !== $entry['id'] ) {
			return null;
		}

		$targets = $entry['tg'];

		if ( ! is_array( $targets ) || ! array_is_list( $targets ) || count( $targets ) > Limits::CLEANUP_TARGETS || ( Service::SEARCH_CONSOLE !== $service && array() !== $targets ) ) {
			return null;
		}

		$seen = array();

		foreach ( $targets as $target ) {
			if ( ! Shape::hex( $target, 16 ) || isset( $seen[ $target ] ) ) {
				return null;
			}

			$seen[ $target ] = true;
		}

		$parts = $entry['ps'];

		if ( ! Shape::exact( $parts, self::parts_of( $service ) ) ) {
			return null;
		}

		foreach ( $parts as $word ) {
			if ( ! Shape::word( $word, self::words() ) ) {
				return null;
			}
		}

		return array(
			'id' => $id,
			's'  => $service,
			'n'  => (int) $entry['n'],
			'c'  => (string) $entry['c'],
			'a'  => (string) $entry['a'],
			'x'  => $entry['x'],
			'tg' => array_values( array_map( 'strval', $targets ) ),
			'st' => (string) $entry['st'],
			't'  => (int) $entry['t'],
			'ps' => array_map( 'strval', $parts ),
		);
	}
}
