<?php
/**
 * Where the series of each tracked keyword stands: how much of its history is read, and the day's request budget.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\RankTracker;

use DateTimeImmutable;

/**
 * The small versioned document of the rank tracker's work, one entry per tracked keyword id: "w" the number of backfill windows already read (the windows of SeriesPlan::backfill_windows(), newest first),
 * "f" the newest day any read reached ("YYYY-MM-DD", empty before the first read), "a" the Unix time of the last attempt and "e" the failures in a row (a successful read sets it to 0). The document holds
 * no figure of a report: the points live in the series table.
 *
 * It also counts the requests of the day (the UTC day, so the count starts again by itself when the day changes) so that a backfill of hundreds of keywords stays inside a fixed daily budget and cannot starve the
 * daily refresh: the next unit is chosen refresh first (a keyword whose newest day is older than the reference day), then backfill (a keyword whose history is not complete), by keyword id, and a keyword that
 * just failed waits (BACKOFF_BASE seconds, doubling, at most BACKOFF_CAP) while the others go on.
 *
 * The document is read strictly: anything that is not exactly what to_array() writes is not a state, and the tracker then starts from the defaults for the keywords that are on the list (the points in the
 * table are not touched; the next reads re-fetch what the state no longer says).
 */
final class SeriesState {

	public const VERSION = 1;

	/**
	 * The most keywords the document holds (the Pro limit, with room).
	 */
	public const MAX_ITEMS = 600;

	/**
	 * The first wait after a failure, in seconds, and the longest wait.
	 */
	public const BACKOFF_BASE = 900;
	public const BACKOFF_CAP  = 21600;

	/**
	 * Creates the state; use defaults() or from_stored().
	 *
	 * @param array<int, array{w: int, f: string, a: int, e: int}> $items The entries by keyword id.
	 * @param string                                               $day   The UTC day the count belongs to, empty for none.
	 * @param int                                                  $used  The requests counted for that day.
	 * @param string                                               $bulk  The UTC day a bulk read of the keywords that are behind was last made, empty for none.
	 */
	private function __construct( private readonly array $items, private readonly string $day, private readonly int $used, private readonly string $bulk = '' ) {
	}

	/**
	 * The empty state.
	 */
	public static function defaults(): self {
		return new self( array(), '', 0, '' );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( array( 'v', 'items', 'day', 'used', 'bulk' ) !== array_keys( $document ) || self::VERSION !== $document['v'] || ! is_array( $document['items'] ) || count( $document['items'] ) > self::MAX_ITEMS ) {
			return null;
		}

		$day  = $document['day'];
		$used = $document['used'];
		$bulk = $document['bulk'];

		if ( ! is_string( $day ) || ( '' !== $day && ! SeriesRows::is_day( $day ) ) || ! is_int( $used ) || $used < 0 || $used > 1000000 || ! is_string( $bulk ) || ( '' !== $bulk && ! SeriesRows::is_day( $bulk ) ) ) {
			return null;
		}

		$items = array();

		foreach ( $document['items'] as $id => $entry ) {
			if ( ! is_int( $id ) || $id < 1 || ! is_array( $entry ) || array( 'w', 'f', 'a', 'e' ) !== array_keys( $entry ) ) {
				return null;
			}

			$fetched = $entry['f'];

			if ( ! is_int( $entry['w'] ) || $entry['w'] < 0 || $entry['w'] > 64 || ! is_string( $fetched ) || ( '' !== $fetched && ! SeriesRows::is_day( $fetched ) ) || ! is_int( $entry['a'] ) || $entry['a'] < 0 || ! is_int( $entry['e'] ) || $entry['e'] < 0 || $entry['e'] > 1000 ) {
				return null;
			}

			$items[ $id ] = array(
				'w' => $entry['w'],
				'f' => $fetched,
				'a' => $entry['a'],
				'e' => $entry['e'],
			);
		}

		ksort( $items );

		return new self( $items, $day, $used, $bulk );
	}

	/**
	 * The document as it is stored.
	 *
	 * @return array{v: int, items: array<int, array{w: int, f: string, a: int, e: int}>, day: string, used: int, bulk: string}
	 */
	public function to_array(): array {
		return array(
			'v'     => self::VERSION,
			'items' => $this->items,
			'day'   => $this->day,
			'used'  => $this->used,
			'bulk'  => $this->bulk,
		);
	}

	/**
	 * The entry of a keyword (the empty entry when it has none yet).
	 *
	 * @param int $id The keyword id.
	 * @return array{w: int, f: string, a: int, e: int}
	 */
	public function item( int $id ): array {
		return $this->items[ $id ] ?? array(
			'w' => 0,
			'f' => '',
			'a' => 0,
			'e' => 0,
		);
	}

	/**
	 * The ids the state holds an entry for.
	 *
	 * @return list<int>
	 */
	public function ids(): array {
		return array_keys( $this->items );
	}

	/**
	 * The state of exactly the given keywords: an entry that is not on the list is dropped, a keyword without an entry gets the empty one.
	 *
	 * @param array<int, int> $ids The tracked keyword ids.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function reconcile( array $ids ): self {
		$items = array();

		foreach ( $ids as $id ) {
			$items[ $id ] = $this->item( $id );
		}

		ksort( $items );

		return $items === $this->items ? $this : new self( $items, $this->day, $this->used, $this->bulk );
	}

	/**
	 * With fields of one keyword changed.
	 *
	 * @param int                       $id     The keyword id.
	 * @param array<string, int|string> $fields The fields "w", "f", "a" or "e".
	 */
	public function with_item( int $id, array $fields ): self {
		$items        = $this->items;
		$items[ $id ] = array_merge( $this->item( $id ), array_intersect_key( $fields, array_flip( array( 'w', 'f', 'a', 'e' ) ) ) );

		ksort( $items );

		return new self( $items, $this->day, $this->used, $this->bulk );
	}

	/**
	 * The requests counted for a day (0 for another day than the counted one).
	 *
	 * @param string $day The UTC day.
	 */
	public function spent( string $day ): int {
		return $day === $this->day ? $this->used : 0;
	}

	/**
	 * With a request counted for a day.
	 *
	 * @param string $day   The UTC day.
	 * @param int    $count The requests to add.
	 */
	public function with_spent( string $day, int $count ): self {
		return new self( $this->items, $day, $this->spent( $day ) + max( 0, $count ), $this->bulk );
	}

	/**
	 * Whether a bulk read of the keywords that are behind was already made on a day (it is made once a day: when it was cut short, the keywords it did not settle are read one by one, not by another bulk read).
	 *
	 * @param string $day The UTC day.
	 */
	public function bulked( string $day ): bool {
		return '' !== $day && $day === $this->bulk;
	}

	/**
	 * With a bulk read recorded for a day.
	 *
	 * @param string $day The UTC day.
	 */
	public function with_bulk( string $day ): self {
		return new self( $this->items, $this->day, $this->used, $day );
	}

	/**
	 * The keywords whose newest read day is older than the reference day and that are not waiting after a failure (the keywords that need the daily refresh), by id.
	 *
	 * @param DateTimeImmutable  $today Today, at midnight UTC.
	 * @param int                $now   The Unix time.
	 * @param list<int>|null     $only  Optional allowlist of active keyword ids; null for all items.
	 * @return list<int>
	 */
	public function stale( DateTimeImmutable $today, int $now, ?array $only = null ): array {
		$end     = SeriesPlan::end_day( $today );
		$ids     = array();
		$allowed = null === $only ? null : array_flip( $only );

		foreach ( $this->items as $id => $entry ) {
			if ( null !== $allowed && ! isset( $allowed[ $id ] ) ) {
				continue;
			}

			if ( '' !== $entry['f'] && $entry['f'] < $end && ! self::waiting( $entry, $now ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * The next keyword whose history is not complete and that is not waiting after a failure, by id.
	 *
	 * @param int            $windows The windows of a whole backfill.
	 * @param int            $now     The Unix time.
	 * @param list<int>|null $only    Optional allowlist of active keyword ids; null for all items.
	 */
	public function next_backfill( int $windows, int $now, ?array $only = null ): ?int {
		$allowed = null === $only ? null : array_flip( $only );

		foreach ( $this->items as $id => $entry ) {
			if ( null !== $allowed && ! isset( $allowed[ $id ] ) ) {
				continue;
			}

			if ( $entry['w'] < $windows && ! self::waiting( $entry, $now ) ) {
				return $id;
			}
		}

		return null;
	}

	/**
	 * Whether work is left for the keywords that are not waiting (a refresh or a backfill), and when the next waiting one is ready again (0 for none).
	 *
	 * @param DateTimeImmutable $today   Today, at midnight UTC.
	 * @param int               $now     The Unix time.
	 * @param int               $windows The windows of a whole backfill.
	 * @param list<int>|null    $only    Optional allowlist of active keyword ids; null for all items.
	 * @return array{ready: bool, retry_at: int}
	 */
	public function outlook( DateTimeImmutable $today, int $now, int $windows, ?array $only = null ): array {
		$end      = SeriesPlan::end_day( $today );
		$ready    = false;
		$retry_at = 0;
		$allowed  = null === $only ? null : array_flip( $only );

		foreach ( $this->items as $id => $entry ) {
			if ( null !== $allowed && ! isset( $allowed[ $id ] ) ) {
				continue;
			}

			if ( ! ( $entry['w'] < $windows || ( '' !== $entry['f'] && $entry['f'] < $end ) ) ) {
				continue;
			}

			if ( self::waiting( $entry, $now ) ) {
				$at       = $entry['a'] + self::wait_of( $entry['e'] );
				$retry_at = 0 === $retry_at ? $at : min( $retry_at, $at );

				continue;
			}

			$ready = true;
		}

		return array(
			'ready'    => $ready,
			'retry_at' => $retry_at,
		);
	}

	/**
	 * Whether an entry is waiting after a failure.
	 *
	 * @param array{w: int, f: string, a: int, e: int} $entry The entry.
	 * @param int                                      $now   The Unix time.
	 */
	private static function waiting( array $entry, int $now ): bool {
		return $entry['e'] > 0 && $now < $entry['a'] + self::wait_of( $entry['e'] );
	}

	/**
	 * The seconds to wait after a number of failures in a row.
	 *
	 * @param int $failures The failures.
	 */
	private static function wait_of( int $failures ): int {
		return min( self::BACKOFF_CAP, self::BACKOFF_BASE * ( 2 ** max( 0, min( 10, $failures - 1 ) ) ) );
	}
}
