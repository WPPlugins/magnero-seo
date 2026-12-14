<?php
/**
 * The bounded cache of the reports fetched through the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use MagneroSEO\Domain\Analytics\Bounds;
use MagneroSEO\Domain\Analytics\Ga4Query;
use MagneroSEO\Domain\Analytics\Outcome;
use MagneroSEO\Domain\Analytics\SearchQuery;
use MagneroSEO\Domain\Analytics\Table;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;
use Throwable;

/**
 * Derived report data over an injected Documents storage (the registered row OwnedData::OPTION_ANALYTICS_BROKER_CACHE, framed by the composition): {version, entries}. The constructor reads nothing; the store has no name of its own, no fallback row,
 * no old-namespace read (the direct ReportCache and its row are never read or written) and no transient, table or scheduler. It makes no request and asks no clock.
 *
 * An entry is one typed Domain Analytics Table (read strictly, never a response body, a pending or a failed outcome, a truncated table or invented zeros), the exact canonical supported query it answers, the provider time the data was fetched
 * (fetched_at) and the time until which the provider treats it as fresh (fresh_until), and the full safe identity of the target it was fetched for: the whole BrokerBinding as plain data (installation frame with the key fingerprint, provider, account,
 * product, mapping, connection, revision and property) with the epoch, the revision and the pin revision of the BrokerStore state it was made under (BrokerStore::scope()). get() answers an entry only for exactly that identity and exactly that query:
 * another mapping, property, key, account, pin revision or query reads nothing, and there is no fallback to an earlier generation.
 *
 * Bounds: at most twelve entries, a table of at most 32 KiB of weight (the limits of the direct cache) and a document of at most 512 KiB. A result that does not fit is NOT stored and says so ("oversized"); it is never truncated and its query is
 * never changed. Entries this build cannot read (a newer entry shape) are carried through as the same decoded structured data (the document is written again in canonical JSON, so the preservation is of that data, not of the original per-entry raw bytes) and count against the bounds; they are never interpreted, repaired or dropped to make room, so a full cache of them refuses a new entry ("full"). A
 * document of a newer version or one that is damaged is never replaced. A write is a compare and swap on the exact bytes that were read, tried at most twice; a lost race says "stale" and is never a claim of durable success, and the caller's
 * "current" closure (the live state, permission, module and pin check, which the caller owns) is asked after the fresh read and immediately before the write, so a result whose state moved while it was fetched is not published.
 *
 * Nothing here is wired: no composition, provider, screen or MCP tool uses it yet, and nothing has been run.
 */
final class BrokerReportCache {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * Most entries kept.
	 */
	public const MAX_ENTRIES = 12;

	/**
	 * Heaviest table kept, by its weight (about the bytes it takes when stored).
	 */
	public const MAX_WEIGHT = 32768;

	/**
	 * The most bytes of the stored document this store reads or writes.
	 */
	public const MAX_BYTES = 524288;

	/**
	 * The longest time a provider may call data fresh, in seconds.
	 */
	public const MAX_LIFETIME = 604800;

	private const EARLIEST = 946684800;

	private const LATEST = 4102444800;

	private const DEFAULT_STATE = 'default';

	private const PRESENT_STATE = 'present';

	private const INVALID_STATE = 'invalid';

	private const NEWER_STATE = 'newer';

	private const UNAVAILABLE_STATE = 'unavailable';

	/**
	 * Creates the cache.
	 *
	 * @param Documents $docs The storage of the registered row, framed by the composition.
	 */
	public function __construct( private readonly Documents $docs ) {
	}

	/**
	 * The key of an entry: 32 hexadecimal characters of the SHA-256 of the namespace of the binding, the epoch, the revision, the pin revision and the canonical query. Null for a scope or a query that is not valid.
	 *
	 * @param array<string, mixed> $scope The answer of BrokerStore::scope().
	 * @param array<string, mixed> $query The to_array() of the query of the provider.
	 */
	public static function key( array $scope, array $query ): ?string {
		$identity = self::identity( $scope );
		$canon    = null === $identity ? null : self::query( $identity['binding']->provider, $query );
		$json     = null === $canon ? null : JsonOption::encode( $canon );

		if ( null === $identity || null === $json ) {
			return null;
		}

		return substr(
			hash(
				'sha256',
				implode(
					"\n",
					array(
						'magneroseo-broker-report-v1',
						$identity['binding']->namespace_id(),
						$identity['epoch'],
						(string) $identity['revision'],
						(string) $identity['pin_revision'],
						$json,
					)
				)
			),
			0,
			32
		);
	}

	/**
	 * The stored report of exactly this identity and this query, from the options cache; null when there is none or it is not valid. No clock is asked: the caller decides from fresh_until whether it is still fresh.
	 *
	 * @param array<string, mixed> $scope The answer of BrokerStore::scope().
	 * @param array<string, mixed> $query The to_array() of the query of the provider.
	 * @return array{fetched_at: int, fresh_until: int, query: array<string, mixed>, table: Table}|null
	 */
	public function get( array $scope, array $query ): ?array {
		$key      = self::key( $scope, $query );
		$identity = self::identity( $scope );
		$read     = $this->load( false );

		if ( null === $key || null === $identity || ( self::DEFAULT_STATE !== $read['status'] && self::PRESENT_STATE !== $read['status'] ) || ! isset( $read['entries'][ $key ] ) ) {
			return null;
		}

		$entry = self::entry( $read['entries'][ $key ] );
		$canon = self::query( $identity['binding']->provider, $query );

		$same = null !== $entry && null !== $canon
			&& BrokerShape::same( $entry['binding'], $identity['binding']->to_array() )
			&& $entry['epoch'] === $identity['epoch']
			&& $entry['revision'] === $identity['revision']
			&& $entry['pin_revision'] === $identity['pin_revision']
			&& BrokerShape::same( $entry['query'], $canon );

		if ( ! $same || null === $entry ) {
			return null;
		}

		return array(
			'fetched_at'  => $entry['fetched_at'],
			'fresh_until' => $entry['fresh_until'],
			'query'       => $entry['query'],
			'table'       => $entry['table'],
		);
	}

	/**
	 * The stored report of exactly this identity found without naming its query: the one slot of $key when a key is given, otherwise the newest readable entry (by fetched_at; the first in stored order on a tie). Only the stored
	 * entries of this exact scope are candidates: the same full binding (compared member by member), epoch, revision and pin revision. A candidate must also pass the strict entry reader and its canonical key, recomputed from the
	 * scope and its own stored query (key()), must equal the slot it sits in, so a re-keyed, copied or corrupt entry cannot stand in for another one. An entry of another identity, of another shape or under a wrong slot is skipped, never
	 * answered, never changed and never reported. A key that is not 32 lowercase hexadecimal characters, an invalid scope or a row that is not readable answers null. The scan is bounded by MAX_ENTRIES (load() refuses a document that
	 * holds more). Read only: no network, token, queue, clock, write, repair or fallback to another namespace or to the direct cache, and no part of the document except the one validated entry leaves this method.
	 *
	 * @param array<string, mixed> $scope The answer of BrokerStore::scope().
	 * @param string|null          $key   The slot to read, or null for the newest entry of the scope.
	 * @return array{key: string, fetched_at: int, fresh_until: int, query: array<string, mixed>, table: Table}|null
	 */
	public function find( array $scope, ?string $key = null ): ?array {
		$identity = self::identity( $scope );

		if ( null === $identity || ( null !== $key && 1 !== preg_match( '/^[0-9a-f]{32}$/D', $key ) ) ) {
			return null;
		}

		$read = $this->load( false );

		if ( self::DEFAULT_STATE !== $read['status'] && self::PRESENT_STATE !== $read['status'] ) {
			return null;
		}

		$best = null;

		foreach ( array_slice( $read['entries'], 0, self::MAX_ENTRIES, true ) as $name => $stored ) {
			if ( null !== $key && $name !== $key ) {
				continue;
			}

			$entry = self::entry( $stored );

			$same = null !== $entry
				&& BrokerShape::same( $entry['binding'], $identity['binding']->to_array() )
				&& $entry['epoch'] === $identity['epoch']
				&& $entry['revision'] === $identity['revision']
				&& $entry['pin_revision'] === $identity['pin_revision']
				&& self::key( $scope, $entry['query'] ) === $name;

			if ( $same && null !== $entry && ( null === $best || $entry['fetched_at'] > $best['fetched_at'] ) ) {
				$best = array(
					'key'         => (string) $name,
					'fetched_at'  => $entry['fetched_at'],
					'fresh_until' => $entry['fresh_until'],
					'query'       => $entry['query'],
					'table'       => $entry['table'],
				);
			}
		}

		return $best;
	}

	/**
	 * Stores a fetched table for exactly this identity and query. The answer says whether it was stored and why not: "cache_write" is Outcome::CACHE_STORED or Outcome::CACHE_NOT_STORED, "reason" one of "stored", "invalid" (the scope, query,
	 * table or times are not what a stored report must be), "oversized" (the table or the document does not fit; nothing was cut), "full" (only entries this build cannot read are left to make room), "newer", "unreadable" (the row is damaged or
	 * cannot be read), "not_current" (the caller's check said the state moved), "stale" (two lost races) or "failed".
	 *
	 * @param array<string, mixed> $scope       The answer of BrokerStore::scope().
	 * @param array<string, mixed> $query       The to_array() of the query of the provider.
	 * @param Table                $table       The typed result of a fetch that succeeded (never a pending or failed one).
	 * @param int                  $fetched_at  The provider time the data was fetched, Unix seconds.
	 * @param int                  $fresh_until The time until which the provider treats it as fresh, Unix seconds, not before $fetched_at and at most MAX_LIFETIME later.
	 * @param Closure              $current     The caller's live check that the state, the right to write reports, the module and the pin are still the ones the fetch was made under; true to go on.
	 * @return array{cache_write: string, reason: string}
	 */
	public function put( array $scope, array $query, Table $table, int $fetched_at, int $fresh_until, Closure $current ): array {
		$key      = self::key( $scope, $query );
		$identity = self::identity( $scope );
		$canon    = null === $identity ? null : self::query( $identity['binding']->provider, $query );

		$valid = null !== $key && null !== $identity && null !== $canon
			&& $fetched_at >= self::EARLIEST && $fresh_until >= $fetched_at && $fresh_until <= self::LATEST && $fresh_until - $fetched_at <= self::MAX_LIFETIME
			&& self::fits_query( $identity['binding']->provider, $canon, $table )
			&& null !== Table::from_array( $table->to_array() );

		if ( ! $valid || null === $key || null === $identity || null === $canon ) {
			return self::not_stored( 'invalid' );
		}

		if ( self::weight( $table ) > self::MAX_WEIGHT ) {
			return self::not_stored( 'oversized' );
		}

		$entry = array(
			'binding'      => $identity['binding']->to_array(),
			'epoch'        => $identity['epoch'],
			'revision'     => $identity['revision'],
			'pin_revision' => $identity['pin_revision'],
			'fetched_at'   => $fetched_at,
			'fresh_until'  => $fresh_until,
			'query'        => $canon,
			'table'        => $table->to_array(),
		);

		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$read = $this->load( true );

			if ( self::NEWER_STATE === $read['status'] ) {
				return self::not_stored( 'newer' );
			}

			if ( self::DEFAULT_STATE !== $read['status'] && self::PRESENT_STATE !== $read['status'] ) {
				return self::not_stored( 'unreadable' );
			}

			$entries = $read['entries'];

			unset( $entries[ $key ] );

			$entries = array( $key => $entry ) + $entries;
			$fitted  = self::fit( $entries, $key );

			if ( is_string( $fitted ) ) {
				return self::not_stored( $fitted );
			}

			if ( ! self::allowed( $current ) ) {
				return self::not_stored( 'not_current' );
			}

			$written = $this->docs->write(
				array(
					'version' => self::VERSION,
					'entries' => $fitted,
				),
				$read['raw']
			);

			if ( Documents::SAVED === $written ) {
				return array(
					'cache_write' => Outcome::CACHE_STORED,
					'reason'      => 'stored',
				);
			}

			if ( Documents::STALE !== $written ) {
				return self::not_stored( 'failed' );
			}
		}

		return self::not_stored( 'stale' );
	}

	/**
	 * Drops the oldest readable entries until the entries fit the count and the bytes of the document; the entry of $key is never the one dropped.
	 *
	 * @param array<string, mixed> $entries The raw entries, the new one first.
	 * @param string               $key     The key of the new entry.
	 * @return array<string, mixed>|string The entries to store, or the reason they cannot be made to fit ("oversized" or "full").
	 */
	private static function fit( array $entries, string $key ): array|string {
		while ( true ) {
			$json = JsonOption::encode(
				array(
					'version' => self::VERSION,
					'entries' => $entries,
				)
			);

			if ( null === $json ) {
				return 'failed';
			}

			if ( count( $entries ) <= self::MAX_ENTRIES && strlen( $json ) <= self::MAX_BYTES ) {
				return $entries;
			}

			$oldest = null;
			$at     = PHP_INT_MAX;

			foreach ( $entries as $name => $stored ) {
				$read = $name === $key ? null : self::entry( $stored );

				if ( null !== $read && $read['fetched_at'] < $at ) {
					$oldest = $name;
					$at     = $read['fetched_at'];
				}
			}

			if ( null === $oldest ) {
				return 1 === count( $entries ) ? 'oversized' : 'full';
			}

			unset( $entries[ $oldest ] );
		}
	}

	/**
	 * Reads the row and interprets it strictly. The entries are the raw decoded ones (an entry is judged by entry() only when it is used); a document with more entries than the bound, or over the byte bound, is not one this build wrote.
	 *
	 * @param bool $fresh Whether to read the row itself.
	 * @return array{status: string, entries: array<string, mixed>, raw: string|null}
	 */
	private function load( bool $fresh ): array {
		$read = $fresh ? $this->docs->fresh() : $this->docs->cached();

		if ( Documents::ABSENT === $read['status'] ) {
			return array(
				'status'  => self::DEFAULT_STATE,
				'entries' => array(),
				'raw'     => null,
			);
		}

		$document = $read['document'];

		if ( Documents::UNAVAILABLE === $read['status'] ) {
			return self::unreadable( self::UNAVAILABLE_STATE );
		}

		if ( Documents::PRESENT !== $read['status'] || null === $document || null === $read['raw'] || strlen( $read['raw'] ) > self::MAX_BYTES ) {
			return self::unreadable( self::INVALID_STATE );
		}

		if ( is_int( $document['version'] ?? null ) && $document['version'] > self::VERSION ) {
			return self::unreadable( self::NEWER_STATE );
		}

		$entries = $document['entries'] ?? null;

		if ( ! BrokerShape::has_exactly( $document, array( 'version', 'entries' ) ) || self::VERSION !== $document['version'] || ! is_array( $entries ) || count( $entries ) > self::MAX_ENTRIES ) {
			return self::unreadable( self::INVALID_STATE );
		}

		foreach ( array_keys( $entries ) as $name ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $name ) ) {
				return self::unreadable( self::INVALID_STATE );
			}
		}

		return array(
			'status'  => self::PRESENT_STATE,
			'entries' => $entries,
			'raw'     => $read['raw'],
		);
	}

	/**
	 * The shape of a read that cannot be used.
	 *
	 * @param string $status The state word.
	 * @return array{status: string, entries: array<string, mixed>, raw: string|null}
	 */
	private static function unreadable( string $status ): array {
		return array(
			'status'  => $status,
			'entries' => array(),
			'raw'     => null,
		);
	}

	/**
	 * The shape of a refusal.
	 *
	 * @param string $reason The reason word.
	 * @return array{cache_write: string, reason: string}
	 */
	private static function not_stored( string $reason ): array {
		return array(
			'cache_write' => Outcome::CACHE_NOT_STORED,
			'reason'      => $reason,
		);
	}

	/**
	 * The scope of BrokerStore::scope() when it is exactly that.
	 *
	 * @param array<array-key, mixed> $scope The scope.
	 * @return array{binding: BrokerBinding, epoch: string, revision: int, pin_revision: int}|null
	 */
	private static function identity( array $scope ): ?array {
		$binding = $scope['binding'] ?? null;
		$epoch   = $scope['epoch'] ?? null;
		$valid   = array( 'binding', 'epoch', 'revision', 'pin_revision' ) === array_keys( $scope )
			&& $binding instanceof BrokerBinding
			&& is_string( $epoch ) && 1 === preg_match( '/^[0-9a-f]{16}$/D', $epoch )
			&& null !== BrokerShape::positive( $scope['revision'] )
			&& null !== BrokerShape::positive( $scope['pin_revision'] );

		if ( ! $valid || ! $binding instanceof BrokerBinding || ! is_string( $epoch ) ) {
			return null;
		}

		return array(
			'binding'      => $binding,
			'epoch'        => $epoch,
			'revision'     => (int) $scope['revision'],
			'pin_revision' => (int) $scope['pin_revision'],
		);
	}

	/**
	 * The canonical form of a supported query of the provider, in the order to_array() writes it; null for anything else. It checks the names and bounds the query objects enforce (dates within the longest span, the dimensions, metrics and filters they
	 * know, the row and page bounds), so a stored query is one the product could have made.
	 *
	 * @param string                  $provider The provider.
	 * @param array<array-key, mixed> $query    The to_array() of the query.
	 * @return array<string, mixed>|null
	 */
	private static function query( string $provider, array $query ): ?array {
		$ga4   = BrokerProvider::GA4 === $provider;
		$names = $ga4 ? array( 'start', 'end', 'dimensions', 'metrics', 'filter', 'limit', 'page' ) : array( 'start', 'end', 'dimensions', 'filter', 'limit', 'page' );

		if ( ! BrokerProvider::is_known( $provider ) || ! BrokerShape::has_exactly( $query, $names ) ) {
			return null;
		}

		$start      = BrokerShape::date( $query['start'] );
		$end        = BrokerShape::date( $query['end'] );
		$span       = null === $start || null === $end ? null : BrokerShape::span( $start, $end );
		$dimensions = self::names( $query['dimensions'], $ga4 ? Ga4Query::DIMENSIONS : SearchQuery::DIMENSIONS, 0, Bounds::MAX_DIMENSIONS );
		$metrics    = $ga4 ? self::names( $query['metrics'], Ga4Query::METRICS, 1, Ga4Query::MAX_METRICS ) : array();
		$limit      = BrokerShape::positive( $query['limit'], Bounds::MAX_ROWS );
		$page       = BrokerShape::positive( $query['page'], Bounds::MAX_PAGES );
		$filter     = self::filter( $query['filter'], $ga4 );

		if ( null === $start || null === $end || null === $span || $span > Bounds::MAX_DAYS || null === $dimensions || null === $metrics || null === $limit || null === $page || false === $filter ) {
			return null;
		}

		$canon = array(
			'start'      => $start,
			'end'        => $end,
			'dimensions' => $dimensions,
		);

		if ( $ga4 ) {
			$canon['metrics'] = $metrics;
		}

		return $canon + array(
			'filter' => $filter,
			'limit'  => $limit,
			'page'   => $page,
		);
	}

	/**
	 * A list of distinct names, each one of the allowed ones, within the count; null otherwise.
	 *
	 * @param mixed $value   The value.
	 * @param array $allowed The allowed names.
	 * @param int   $min     The fewest names.
	 * @param int   $max     The most names.
	 * @return list<string>|null
	 *
	 * @phpstan-param list<string> $allowed
	 */
	private static function names( mixed $value, array $allowed, int $min, int $max ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < $min || count( $value ) > $max || count( array_unique( $value ) ) !== count( $value ) ) {
			return null;
		}

		foreach ( $value as $name ) {
			if ( ! is_string( $name ) || ! in_array( $name, $allowed, true ) ) {
				return null;
			}
		}

		return $value;
	}

	/**
	 * The filter of a query: null for none, the three members for one, false for anything else.
	 *
	 * @param mixed $filter The value.
	 * @param bool  $ga4    Whether the query is a Google Analytics one.
	 * @return array{dimension: string, operator: string, value: string}|array{dimension: string, match: string, value: string}|null|false
	 */
	private static function filter( mixed $filter, bool $ga4 ): array|null|false {
		if ( null === $filter ) {
			return null;
		}

		$how = $ga4 ? 'match' : 'operator';

		if ( ! BrokerShape::has_exactly( $filter, array( 'dimension', $how, 'value' ) ) ) {
			return false;
		}

		$dimension = $filter['dimension'];
		$mode      = $filter[ $how ];
		$value     = BrokerShape::text( $filter['value'], Bounds::MAX_FILTER );

		$valid = is_string( $dimension ) && in_array( $dimension, $ga4 ? Ga4Query::FILTER_DIMENSIONS : SearchQuery::FILTER_DIMENSIONS, true )
			&& is_string( $mode ) && in_array( $mode, $ga4 ? Ga4Query::MATCHES : SearchQuery::OPERATORS, true )
			&& null !== $value;

		if ( ! $valid || ! is_string( $dimension ) || ! is_string( $mode ) || null === $value ) {
			return false;
		}

		return $ga4
			? array(
				'dimension' => $dimension,
				'match'     => $mode,
				'value'     => $value,
			)
			: array(
				'dimension' => $dimension,
				'operator'  => $mode,
				'value'     => $value,
			);
	}

	/**
	 * Whether a table is the answer to the query: the dimensions the query asked for and the metrics of its provider, and no more rows than the query allows.
	 *
	 * @param string               $provider The provider.
	 * @param array<string, mixed> $query    The canonical query.
	 * @param Table                $table    The table.
	 */
	private static function fits_query( string $provider, array $query, Table $table ): bool {
		$metrics = BrokerProvider::GA4 === $provider ? ( $query['metrics'] ?? null ) : Table::SEARCH_METRICS;
		$limit   = $query['limit'] ?? 0;

		return $table->dimensions === ( $query['dimensions'] ?? null )
			&& $table->metrics === $metrics
			&& is_int( $limit ) && count( $table->rows ) <= min( $limit, Table::MAX_ROWS );
	}

	/**
	 * One stored entry, read strictly; null when it is not exactly what put() writes (an entry of another shape is kept as it is, never decoded further).
	 *
	 * @param mixed $stored The decoded entry.
	 * @return array{binding: array<string, mixed>, epoch: string, revision: int, pin_revision: int, fetched_at: int, fresh_until: int, query: array<string, mixed>, table: Table}|null
	 */
	private static function entry( mixed $stored ): ?array {
		if ( ! BrokerShape::has_exactly( $stored, array( 'binding', 'epoch', 'revision', 'pin_revision', 'fetched_at', 'fresh_until', 'query', 'table' ) ) ) {
			return null;
		}

		$binding  = self::binding( $stored['binding'] );
		$epoch    = $stored['epoch'];
		$revision = BrokerShape::positive( $stored['revision'] );
		$pin      = BrokerShape::positive( $stored['pin_revision'] );
		$fetched  = BrokerShape::whole( $stored['fetched_at'] );
		$fresh    = BrokerShape::whole( $stored['fresh_until'] );
		$query    = null === $binding || ! is_array( $stored['query'] ) ? null : self::query( (string) $binding['provider'], $stored['query'] );
		$table    = is_array( $stored['table'] ) ? Table::from_array( $stored['table'] ) : null;

		$valid = null !== $binding && null !== $query && null !== $table
			&& is_string( $epoch ) && 1 === preg_match( '/^[0-9a-f]{16}$/D', $epoch )
			&& null !== $revision && null !== $pin
			&& null !== $fetched && null !== $fresh && $fetched >= self::EARLIEST && $fresh >= $fetched && $fresh <= self::LATEST && $fresh - $fetched <= self::MAX_LIFETIME
			&& self::weight( $table ) <= self::MAX_WEIGHT && self::fits_query( (string) $binding['provider'], $query, $table );

		if ( ! $valid || null === $binding || null === $query || null === $table || ! is_string( $epoch ) || null === $revision || null === $pin || null === $fetched || null === $fresh ) {
			return null;
		}

		return array(
			'binding'      => $binding,
			'epoch'        => $epoch,
			'revision'     => $revision,
			'pin_revision' => $pin,
			'fetched_at'   => $fetched,
			'fresh_until'  => $fresh,
			'query'        => $query,
			'table'        => $table,
		);
	}

	/**
	 * The stored identity of a binding when it is exactly the 13 members BrokerBinding::to_array() writes, each one valid; null otherwise.
	 *
	 * @param mixed $value The decoded member.
	 * @return array<string, mixed>|null
	 */
	private static function binding( mixed $value ): ?array {
		$keys = array( 'backend', 'api_origin', 'blog_id', 'site_url', 'installation_id', 'key_fingerprint', 'provider', 'mapping_id', 'connection_id', 'connection_revision', 'property', 'account_id', 'product_id' );

		if ( ! BrokerShape::has_exactly( $value, $keys ) ) {
			return null;
		}

		$frame_ok = BrokerInstallation::BACKEND === $value['backend'] && is_string( $value['api_origin'] ) && is_int( $value['blog_id'] ) && is_string( $value['site_url'] ) && is_string( $value['installation_id'] ) && is_string( $value['key_fingerprint'] );
		$frame    = $frame_ok ? BrokerInstallation::of( (string) $value['api_origin'], (int) $value['blog_id'], (string) $value['site_url'], (string) $value['installation_id'], (string) $value['key_fingerprint'] ) : null;
		$provider = $value['provider'];
		$property = $value['property'];

		$valid = null !== $frame
			&& is_string( $provider ) && BrokerProvider::is_known( $provider )
			&& is_string( $property ) && BrokerProvider::is_property( $provider, $property )
			&& null !== BrokerShape::uuid( $value['mapping_id'] ) && null !== BrokerShape::uuid( $value['connection_id'] )
			&& null !== BrokerShape::uuid( $value['account_id'] ) && null !== BrokerShape::uuid( $value['product_id'] )
			&& null !== BrokerShape::positive( $value['connection_revision'] );

		return $valid ? $value : null;
	}

	/**
	 * The weight of a table: about the bytes it takes when stored (the measure of the direct cache).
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

	/**
	 * Whether the caller's closure says yes; a closure that throws or answers anything but true says no.
	 *
	 * @param Closure $current The caller's check.
	 */
	private static function allowed( Closure $current ): bool {
		try {
			return true === $current();
		} catch ( Throwable ) {
			return false;
		}
	}
}
