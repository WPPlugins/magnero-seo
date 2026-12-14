<?php
/**
 * The bounded store of the last reports.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics;

use Closure;
use MagneroSEO\Domain\Analytics\Table;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\Connections\Service;

/**
 * The reports that were fetched last, in one non-autoloaded option, so that a page view shows the data that was asked for earlier instead of asking
 * Google again. An entry belongs to exactly one site, one service, one authorization, one property and one selection: its key is a hash of all of
 * them, and the entry repeats the authorization and the property, so an entry is shown only while those are still the connected ones. At most twelve
 * entries are kept (the oldest goes first), none heavier than 32 KB, and only a Table (read strictly) is ever stored, never a response body or a
 * token. A write is one compare-and-swap that is tried a second time on a conflict and otherwise given up (a cache may lose a write); a cache of
 * a newer version is left alone, a damaged one is replaced.
 */
final class ReportCache {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * Most entries kept.
	 */
	public const MAX_ENTRIES = 12;

	/**
	 * Heaviest entry kept, by the weight of its table.
	 */
	public const MAX_WEIGHT = 32768;

	/**
	 * Creates the cache.
	 *
	 * @param Documents $docs The storage of the option.
	 */
	public function __construct( private readonly Documents $docs ) {
	}

	/**
	 * The key of an entry: a hash of the site, the service, the authorization, the property and the selection.
	 *
	 * @param int                  $site          The ID of the site.
	 * @param string               $service       The service id.
	 * @param string               $authorization The authorization the property was chosen under.
	 * @param string               $property      The property.
	 * @param array<string, mixed> $query         The selection (the to_array() of the query).
	 */
	public static function key( int $site, string $service, string $authorization, string $property, array $query ): string {
		return substr( hash( 'sha256', implode( "\0", array( (string) $site, $service, $authorization, $property, http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) ) ) ), 0, 32 );
	}

	/**
	 * One entry, null when there is none or it is not valid.
	 *
	 * @param string $key The key.
	 * @return array{service: string, authorization: string, property: string, at: int, query: array<string, mixed>, table: Table}|null
	 */
	public function get( string $key ): ?array {
		return self::entries( $this->docs->cached() )[ $key ] ?? null;
	}

	/**
	 * The newest entry of a service for the connected authorization and property, with its key.
	 *
	 * @param string $service       The service id.
	 * @param string $authorization The connected authorization.
	 * @param string $property      The chosen property.
	 * @return array{key: string, service: string, authorization: string, property: string, at: int, query: array<string, mixed>, table: Table}|null
	 */
	public function latest( string $service, string $authorization, string $property ): ?array {
		$best = null;

		foreach ( self::entries( $this->docs->cached() ) as $key => $entry ) {
			if ( $entry['service'] === $service && $entry['authorization'] === $authorization && $entry['property'] === $property && ( null === $best || $entry['at'] > $best['at'] ) ) {
				$best = array_merge( array( 'key' => $key ), $entry );
			}
		}

		return $best;
	}

	/**
	 * Stores a report; false when it was not stored (too heavy, a newer cache, a lost race).
	 *
	 * @param string               $key           The key.
	 * @param string               $service       The service id.
	 * @param string               $authorization The authorization.
	 * @param string               $property      The property.
	 * @param array<string, mixed> $query         The selection.
	 * @param Table                $table         The report.
	 * @param int                  $at            The time it was fetched.
	 */
	public function put( string $key, string $service, string $authorization, string $property, array $query, Table $table, int $at ): bool {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $key ) || self::weight( $table ) > self::MAX_WEIGHT ) {
			return false;
		}

		return $this->change(
			static function ( array $entries ) use ( $key, $service, $authorization, $property, $query, $table, $at ): array {
				// The new entry goes first: reports fetched within the same second keep the order they came in (the sort is stable), so the newest
				// is never the one that is cut off, and an entry of the same key is replaced.
				unset( $entries[ $key ] );

				$entries = array(
					$key => array(
						'service'       => $service,
						'authorization' => $authorization,
						'property'      => $property,
						'at'            => $at,
						'query'         => $query,
						'table'         => $table,
					),
				) + $entries;

				uasort( $entries, static fn ( array $a, array $b ): int => $b['at'] <=> $a['at'] );

				return array_slice( $entries, 0, self::MAX_ENTRIES, true );
			}
		);
	}

	/**
	 * Drops every entry of a service.
	 *
	 * @param string $service The service id.
	 */
	public function forget_service( string $service ): void {
		$this->change( static fn ( array $entries ): array => array_filter( $entries, static fn ( array $entry ): bool => $entry['service'] !== $service ) );
	}

	/**
	 * Drops every entry.
	 */
	public function forget_all(): void {
		$this->change( static fn (): array => array() );
	}

	/**
	 * Drops the entries of ONE authorization of one service, and says what came of it: a CHECKED cleanup, for a disconnect that has to say whether the stored reports of that connection are gone
	 * (forget_service() and forget_all() answer nothing, and the permissive reader that they use would report "nothing to do" for a row it cannot read).
	 *
	 * The raw stored document is inspected strictly BEFORE anything is decided, and what is written is built from the RAW entries, never from the permissive reader of the other methods:
	 *
	 *  - no row ("absent" only when the storage asked and was told so): nothing to delete, "ok";
	 *  - a row the storage could not read: "unavailable"; one that is not the document of this build (damaged, not canonical, another shape): "invalid"; one of a newer version: "newer". None of them is
	 *    replaced, emptied or written to, and none is taken for an empty row;
	 *  - an entry is the connection's when its service and its authorization are exactly the given ones (its report, even a malformed one, is that connection's data and is removed with it);
	 *  - an entry that does not say which service and authorization it belongs to cannot be attributed: it is kept, counted ("unreadable") and the state is "unattributed", never "ok";
	 *  - every other entry (another authorization, another service) is kept exactly as it is, byte for byte of its own fields.
	 *
	 * The write is one compare-and-swap on the exact text that was read, tried a second time only when it lost the race ("stale") and only from a fresh read; a write that failed is "failed" and is not
	 * repeated, and a second lost race is "conflict" (nothing was written). Nothing here asks Google, a clock or any other store, and a read of the reports is not changed by it.
	 *
	 * @param string $service       The service id.
	 * @param string $authorization The authorization (16 hexadecimal characters).
	 * @return array{state: string, removed: int, unreadable: int} The state ("ok", "unattributed", "unavailable", "invalid", "newer", "failed" or "conflict"), the entries removed and the entries that could not be attributed and stay.
	 */
	public function forget_authorization( string $service, string $authorization ): array {
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$read = $this->docs->fresh();

			if ( Documents::ABSENT === $read['status'] ) {
				return self::cleanup( 'ok', 0, 0 );
			}

			if ( Documents::UNAVAILABLE === $read['status'] ) {
				return self::cleanup( 'unavailable', 0, 0 );
			}

			$document = $read['document'];

			if ( Documents::PRESENT !== $read['status'] || null === $document ) {
				return self::cleanup( 'invalid', 0, 0 );
			}

			if ( is_int( $document['version'] ?? null ) && $document['version'] > self::VERSION ) {
				return self::cleanup( 'newer', 0, 0 );
			}

			if ( array_keys( $document ) !== array( 'version', 'entries' ) || self::VERSION !== $document['version'] || ! is_array( $document['entries'] ) ) {
				return self::cleanup( 'invalid', 0, 0 );
			}

			$kept       = array();
			$removed    = 0;
			$unreadable = 0;

			foreach ( $document['entries'] as $key => $entry ) {
				$entry_service = is_array( $entry ) ? ( $entry['service'] ?? null ) : null;
				$entry_grant   = is_array( $entry ) ? ( $entry['authorization'] ?? null ) : null;

				if ( $entry_service === $service && $entry_grant === $authorization ) {
					++$removed;

					continue;
				}

				if ( ! is_string( $entry_service ) || ! is_string( $entry_grant ) || 1 !== preg_match( '/^[0-9a-f]{16}$/D', $entry_grant ) ) {
					++$unreadable;
				}

				$kept[ $key ] = $entry;
			}

			$state = 0 === $unreadable ? 'ok' : 'unattributed';

			if ( 0 === $removed ) {
				return self::cleanup( $state, 0, $unreadable );
			}

			$written = $this->docs->write(
				array(
					'version' => self::VERSION,
					'entries' => $kept,
				),
				$read['raw']
			);

			if ( Documents::SAVED === $written ) {
				return self::cleanup( $state, $removed, $unreadable );
			}

			if ( Documents::STALE !== $written ) {
				return self::cleanup( 'failed', 0, $unreadable );
			}
		}

		return self::cleanup( 'conflict', 0, 0 );
	}

	/**
	 * The answer of forget_authorization().
	 *
	 * @param string $state      The state word.
	 * @param int    $removed    The entries removed.
	 * @param int    $unreadable The entries that could not be attributed and stay.
	 * @return array{state: string, removed: int, unreadable: int}
	 */
	private static function cleanup( string $state, int $removed, int $unreadable ): array {
		return array(
			'state'      => $state,
			'removed'    => $removed,
			'unreadable' => $unreadable,
		);
	}

	/**
	 * Applies a change to the stored entries with a compare-and-swap, a second time on a conflict.
	 *
	 * @param Closure $change Takes the entries and returns the new ones.
	 * @phpstan-param Closure(array<string, array{service: string, authorization: string, property: string, at: int, query: array<string, mixed>, table: Table}>): array<string, array{service: string, authorization: string, property: string, at: int, query: array<string, mixed>, table: Table}> $change
	 */
	private function change( Closure $change ): bool {
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$read = $this->docs->fresh();

			if ( is_int( $read['document']['version'] ?? null ) && $read['document']['version'] > self::VERSION ) {
				return false;
			}

			$before  = self::entries( $read );
			$entries = $change( $before );

			// Nothing to change (a purge of an empty cache): no row is created or rewritten for it.
			if ( $entries === $before && ( Documents::ABSENT === $read['status'] || Documents::PRESENT === $read['status'] ) ) {
				return true;
			}

			$stored = array();

			foreach ( $entries as $key => $entry ) {
				$stored[ $key ] = array_merge( $entry, array( 'table' => $entry['table']->to_array() ) );
			}

			$written = $this->docs->write(
				array(
					'version' => self::VERSION,
					'entries' => $stored,
				),
				$read['raw']
			);

			if ( Documents::SAVED === $written ) {
				return true;
			}

			if ( Documents::STALE !== $written ) {
				return false;
			}
		}

		return false;
	}

	/**
	 * The valid entries of a stored read; an entry that is not valid is left out.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read What the storage said.
	 * @return array<string, array{service: string, authorization: string, property: string, at: int, query: array<string, mixed>, table: Table}>
	 */
	private static function entries( array $read ): array {
		$document = $read['document'];

		if ( Documents::PRESENT !== $read['status'] || null === $document || array_keys( $document ) !== array( 'version', 'entries' ) || self::VERSION !== $document['version'] || ! is_array( $document['entries'] ) ) {
			return array();
		}

		$clean = array();

		foreach ( array_slice( $document['entries'], 0, self::MAX_ENTRIES, true ) as $key => $entry ) {
			$read_entry = is_string( $key ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $key ) && is_array( $entry ) ? self::entry( $entry ) : null;

			if ( null !== $read_entry ) {
				$clean[ $key ] = $read_entry;
			}
		}

		return $clean;
	}

	/**
	 * One stored entry; null when it is not exactly what put() writes.
	 *
	 * @param array<array-key, mixed> $entry The decoded entry.
	 * @return array{service: string, authorization: string, property: string, at: int, query: array<string, mixed>, table: Table}|null
	 */
	private static function entry( array $entry ): ?array {
		if ( array_keys( $entry ) !== array( 'service', 'authorization', 'property', 'at', 'query', 'table' ) ) {
			return null;
		}

		$service = $entry['service'];
		$table   = is_array( $entry['table'] ) ? Table::from_array( $entry['table'] ) : null;

		$valid = is_string( $service ) && Service::is_known( $service )
			&& is_string( $entry['authorization'] ) && 1 === preg_match( '/^[0-9a-f]{16}$/D', $entry['authorization'] )
			&& is_string( $entry['property'] ) && Service::is_property( $service, $entry['property'] )
			&& is_int( $entry['at'] ) && $entry['at'] > 0
			&& is_array( $entry['query'] ) && null !== $table;

		if ( ! $valid || null === $table ) {
			return null;
		}

		/**
		 * The query is the to_array() of a validated query: names to scalars, lists and one small array.
		 *
		 * @var array<string, mixed> $query
		 */
		$query = $entry['query'];

		return array(
			'service'       => (string) $service,
			'authorization' => (string) $entry['authorization'],
			'property'      => (string) $entry['property'],
			'at'            => (int) $entry['at'],
			'query'         => $query,
			'table'         => $table,
		);
	}

	/**
	 * The weight of a table: about the bytes it takes when stored.
	 *
	 * @param Table $table The table.
	 */
	private static function weight( Table $table ): int {
		$weight = 128;

		foreach ( $table->rows as $row ) {
			$weight += 24 * count( $row['values'] );

			foreach ( $row['keys'] as $key ) {
				$weight += strlen( $key ) + 4;
			}
		}

		return $weight;
	}
}
