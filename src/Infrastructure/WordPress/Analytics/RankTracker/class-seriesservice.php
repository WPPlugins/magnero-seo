<?php
/**
 * The rank tracker: the daily series of the watched keywords, their backfill, refresh, retention and reading.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker;

use Closure;
use DateTimeImmutable;
use MagneroSEO\Domain\Analytics\Bounds;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\RankTracker\SeriesPlan;
use MagneroSEO\Domain\Analytics\RankTracker\SeriesState;
use MagneroSEO\Domain\Analytics\RankTracker\SeriesStore;
use MagneroSEO\Domain\Analytics\RankTracker\SeriesTrend;
use MagneroSEO\Domain\Analytics\Reports;
use Throwable;

/**
 * What the keyword rank tracker does, in one place and with every outside thing injected (the reports port, the watchlist, the stored state, the table, the clock, the rights, the scheduler), so the same code runs on
 * the site and in a test with a list in memory.
 *
 * The keywords are the ones of the watchlist; the tracker adds history to them, it does not own a second list. A keyword is TRACKED when it is a plain keyword: web search type and no page, device or country scope (the
 * report of the port filters by one query only; a scoped keyword keeps the older window snapshots of the watchlist and says that it has no daily series). The watchlist is bounded only by the technical maximum (Limits::MAX_WATCHED_KEYWORDS, the same for every
 * site); the plan is the control panel's decision and nothing here reads it.
 *
 * tick() is one bounded run (the cron callback and "run now"): it asks, in this order, whether the watchlist is on and readable, whether the table is there, whether any person who added a watched keyword still holds
 * the reports right, and whether the connection is ready; only then, with the scheduled-read permit open, it reads. Each unit is one request of the reports port: first the refresh of keywords whose newest day is older
 * than the reference day (ONE bulk request for many keywords, then one request for each keyword the bulk read could not settle), then the backfill of keywords whose 16 months are not complete (newest window first). It
 * stops at TICK_REQUESTS requests or TICK_SECONDS seconds, at the day's budget (DAY_BUDGET requests, counted in the state), and at the first failure that no other keyword can fix (not connected, no right, quota, a
 * pending central answer); a failure of one keyword makes only that keyword wait (the state's backoff). It schedules its next run itself: soon while work is left, the next UTC morning when it is done.
 *
 * What is NEVER done: no report is sent without a ready connection and a person who may read reports; nothing is stored from a pending, failed or stale answer; no day is turned into a position that Search Console did
 * not report; no figure is rounded beyond four decimals; no query text, site address or person is written to the table; nothing is persisted on the central panel.
 */
final class SeriesService {

	/**
	 * Requests of one run, and its seconds.
	 */
	public const TICK_REQUESTS = 15;
	public const TICK_SECONDS  = 30;

	/**
	 * Requests of one UTC day: a refresh of 500 keywords is a few bulk pages; a whole backfill of 500 keywords is 3,000 requests, which this budget spreads over the days.
	 */
	public const DAY_BUDGET = 900;

	/**
	 * The fewest stale keywords for which one bulk read is tried before reading them one by one.
	 */
	public const BULK_MIN = 3;

	/**
	 * Failures that no other keyword can fix: the run stops.
	 */
	private const STOPPING = array( 'forbidden', 'disabled', 'not_configured', 'not_connected', 'auth_expired', 'reauthorize', 'no_property', 'quota', 'blocked', 'locked', 'upgrade_required', 'keyword_limit', 'permission', 'unavailable', 'client', 'stale', 'busy', 'mapping_missing', 'google_disabled', 'needs_reconnect' );

	/**
	 * The words of the end of a run.
	 */
	public const WORD_DONE      = 'done';
	public const WORD_IDLE      = 'idle';
	public const WORD_OFF       = 'off';
	public const WORD_NO_AUTH   = 'no_authority';
	public const WORD_NOT_READY = 'not_ready';
	public const WORD_NO_TABLE  = 'no_table';
	public const WORD_BUDGET    = 'budget';
	public const WORD_PENDING   = 'pending';

	/**
	 * Creates the service.
	 *
	 * @param SeriesStore         $store     The table.
	 * @param SeriesCollector     $collector The reads.
	 * @param Closure             $reports   function (): Reports, the reports port (called only inside a run).
	 * @param Closure             $keywords  function (): list<array{id: int, query: string, enabled: bool, tracked: bool, created_by: int, label: string}>|null, the watchlist; null when it is off or cannot be read.
	 * @param Closure             $read      function (): mixed, the stored state (null for none).
	 * @param Closure             $write     function ( array $document ): bool, stores the state.
	 * @param Closure             $clock     function (): int, the Unix time.
	 * @param ScheduledReadPermit $permit    The permit of the scheduled run.
	 * @param Closure             $may_read  function ( int $user ): bool, whether that person holds the reports right now.
	 * @param Closure             $ready     function (): bool, whether Search Console is connected with a property.
	 * @param Closure             $schedule  function ( int $delay ): void, asks for the next run.
	 * @param Closure             $ensure    function (): bool, makes sure the table is there.
	 */
	public function __construct(
		private readonly SeriesStore $store,
		private readonly SeriesCollector $collector,
		private readonly Closure $reports,
		private readonly Closure $keywords,
		private readonly Closure $read,
		private readonly Closure $write,
		private readonly Closure $clock,
		private readonly ScheduledReadPermit $permit,
		private readonly Closure $may_read,
		private readonly Closure $ready,
		private readonly Closure $schedule,
		private readonly Closure $ensure,
	) {
	}

	/**
	 * A keyword was added to the watchlist: ask for a run soon (nothing is read or sent here).
	 */
	public function added(): void {
		$this->ask( 5 );
	}

	/**
	 * A keyword left the watchlist: its points go with it, and its entry leaves the state.
	 *
	 * @param int $id The keyword id.
	 */
	public function removed( int $id ): void {
		if ( $id < 1 || ! $this->table() ) {
			return;
		}

		$this->store->delete_keyword( $id );

		$state = $this->state();

		if ( in_array( $id, $state->ids(), true ) ) {
			$this->save( $state->reconcile( array_values( array_diff( $state->ids(), array( $id ) ) ) ) );
		}
	}

	/**
	 * One bounded run (see the class). Never throws.
	 *
	 * @return array{ran: bool, word: string, requests: int, units: int}
	 */
	public function tick(): array {
		try {
			return $this->run();
		} catch ( Throwable ) {
			$this->ask( 3600 );

			return self::report( false, 'failed', 0, 0 );
		}
	}

	/**
	 * What the screen shows: the technical maximum, the keywords of a slice with their latest position, the 7 and 28 day change and the sparkline, and where each keyword's history stands. Reads the stored
	 * state and the table only: nothing is asked of Google.
	 *
	 * @param int $offset The first keyword of the slice.
	 * @param int $per    The keywords of the slice.
	 * @return array{ready: bool, limit: int, total: int, tracked: int, end: string, windows: int, rows: list<array<string, mixed>>}
	 */
	public function overview( int $offset = 0, int $per = 50 ): array {
		$now      = ( $this->clock )();
		$today    = Bounds::today( $now );
		$end      = SeriesPlan::end_day( $today );
		$list     = $this->keyword_list();
		$tracked  = count( array_filter( $list, static fn ( array $one ): bool => $one['tracked'] ) );
		$windows  = count( SeriesPlan::backfill_windows( $today ) );
		$slice    = array_slice( $list, max( 0, $offset ), max( 1, $per ) );
		$ids      = array();
		$state    = $this->state();
		$rows     = array();
		$has_data = $this->table();

		foreach ( $slice as $one ) {
			if ( $one['tracked'] ) {
				$ids[] = $one['id'];
			}
		}

		$points = $has_data && array() !== $ids ? $this->store->points_of( $ids, ( new DateTimeImmutable( $end . ' 00:00:00 UTC' ) )->modify( '-' . ( 2 * SeriesTrend::LONG - 1 ) . ' days' )->format( 'Y-m-d' ), $end ) : array();

		foreach ( $slice as $one ) {
			$entry = $state->item( $one['id'] );
			$read  = $one['tracked'] ? SeriesTrend::of( $points[ $one['id'] ] ?? array(), $end ) : null;

			$rows[] = array(
				'id'      => $one['id'],
				'query'   => $one['query'],
				'label'   => $one['label'],
				'enabled' => $one['enabled'],
				'tracked' => $one['tracked'],
				'trend'   => $read,
				'done'    => min( $windows, $entry['w'] ),
				'failing' => $entry['e'] > 0,
				'fetched' => $entry['f'],
			);
		}

		return array(
			'ready'   => $has_data,
			'limit'   => Limits::MAX_WATCHED_KEYWORDS,
			'total'   => count( $list ),
			'tracked' => $tracked,
			'end'     => $end,
			'windows' => $windows,
			'rows'    => $rows,
		);
	}

	/**
	 * The whole stored series of one keyword for the detail chart (up to the 16 months), oldest first, with its reading.
	 *
	 * @param int $id The keyword id.
	 * @return array{keyword: array<string, mixed>, points: list<array{day: string, position: float, clicks: int, impressions: int}>, trend: array<string, mixed>, end: string, floor: string}|null Null when the keyword is not a tracked one.
	 */
	public function detail( int $id ): ?array {
		$found = null;

		foreach ( $this->keyword_list() as $one ) {
			if ( $one['id'] === $id && $one['tracked'] ) {
				$found = $one;
			}
		}

		if ( null === $found || ! $this->table() ) {
			return null;
		}

		$today  = Bounds::today( ( $this->clock )() );
		$end    = SeriesPlan::end_day( $today );
		$floor  = SeriesPlan::floor_day( $today );
		$points = $this->store->points_of( array( $id ), $floor, $end )[ $id ] ?? array();

		return array(
			'keyword' => $found,
			'points'  => $points,
			'trend'   => SeriesTrend::of( $points, $end ),
			'end'     => $end,
			'floor'   => $floor,
		);
	}

	/**
	 * Clears the stored daily points and resets the work state (called when the Search Console connection or property changes).
	 */
	public function reset(): void {
		if ( $this->table() ) {
			$this->store->delete_except( array() );
		}

		$this->save( SeriesState::defaults() );
	}

	/**
	 * Asks for a run soon, for example when the screen shows keywords whose history is not read yet. Nothing is read or sent.
	 */
	public function wake(): void {
		$state = $this->state();
		$today = Bounds::today( ( $this->clock )() );
		$look  = $state->outlook( $today, ( $this->clock )(), count( SeriesPlan::backfill_windows( $today ) ) );

		if ( $look['ready'] ) {
			$this->ask( 30 );
		}
	}

	/**
	 * The run.
	 *
	 * @return array{ran: bool, word: string, requests: int, units: int}
	 */
	private function run(): array {
		$list = $this->list_or_null();

		if ( null === $list ) {
			return self::report( false, self::WORD_OFF, 0, 0 );
		}

		if ( ! $this->table() ) {
			$this->ask( 3600 );

			return self::report( false, self::WORD_NO_TABLE, 0, 0 );
		}

		$now    = ( $this->clock )();
		$today  = Bounds::today( $now );
		$day    = $today->format( 'Y-m-d' );
		$active = array();
		$every  = array();

		foreach ( $list as $one ) {
			if ( $one['tracked'] ) {
				$every[] = $one['id'];

				if ( $one['enabled'] ) {
					$active[ $one['id'] ] = $one;
				}
			}
		}

		// What left the watchlist (or became scoped) leaves the table, and the retention drops what Search Console no longer keeps.
		$this->store->delete_except( $every );
		$this->store->prune_before( SeriesPlan::floor_day( $today ) );

		$state = $this->state()->reconcile( $every );

		if ( array() === $active ) {
			$this->save( $state );
			$this->ask( 86400 );

			return self::report( false, self::WORD_IDLE, 0, 0 );
		}

		if ( ! $this->authorised( $active ) ) {
			$this->save( $state );
			$this->ask( 86400 );

			return self::report( false, self::WORD_NO_AUTH, 0, 0 );
		}

		if ( true !== ( $this->ready )() ) {
			$this->save( $state );
			$this->ask( 86400 );

			return self::report( false, self::WORD_NOT_READY, 0, 0 );
		}

		$started  = $now;
		$requests = 0;
		$units    = 0;
		$word     = self::WORD_DONE;
		$bulked   = false;
		$windows  = SeriesPlan::backfill_windows( $today );
		$end      = SeriesPlan::end_day( $today );

		$reports = ( $this->reports )();

		if ( ! $reports instanceof Reports ) {
			return self::report( false, self::WORD_NOT_READY, 0, 0 );
		}

		$active_ids = array_keys( $active );

		$this->permit->during(
			function () use ( $reports, $active, $active_ids, $today, $day, $windows, $end, $started, &$state, &$requests, &$units, &$word, &$bulked ): void {
				while ( $units < self::TICK_REQUESTS && $requests < self::TICK_REQUESTS && ( $this->clock )() - $started < self::TICK_SECONDS ) {
					$left = self::DAY_BUDGET - $state->spent( $day );

					if ( $left <= 0 ) {
						$word = self::WORD_BUDGET;

						return;
					}

					$now   = ( $this->clock )();
					$stale = $state->stale( $today, $now, $active_ids );

					if ( ! $bulked && ! $state->bulked( $day ) && count( $stale ) >= self::BULK_MIN ) {
						$bulked = true;
						$pages  = min( self::TICK_REQUESTS - $requests, $left );
						$word   = $this->bulk( $reports, $active, $stale, $state, $today, $day, $end, $now, $requests, $pages );

						++$units;

						if ( '' !== $word ) {
							return;
						}

						if ( $state->spent( $day ) >= self::DAY_BUDGET ) {
							$word = self::WORD_BUDGET;

							return;
						}

						$word = self::WORD_DONE;

						continue;
					}

					if ( array() !== $stale ) {
						$id   = $stale[0];
						$step = $this->unit( $reports, $active[ $id ]['query'], SeriesPlan::refresh_window( $today, $state->item( $id )['f'] ), true, $id, $state, $today, $day, $now, $requests );
					} else {
						$id = $state->next_backfill( count( $windows ), $now, $active_ids );

						if ( null === $id ) {
							return;
						}

						$index = $state->item( $id )['w'];
						$step  = $this->unit( $reports, $active[ $id ]['query'], $windows[ $index ] ?? null, false, $id, $state, $today, $day, $now, $requests, 0 === $index );
					}

					++$units;

					if ( '' !== $step ) {
						$word = $step;

						return;
					}

					if ( $state->spent( $day ) >= self::DAY_BUDGET ) {
						$word = self::WORD_BUDGET;

						return;
					}
				}
			}
		);

		$this->save( $state );
		$this->plan_next( $state, $today, ( $this->clock )(), $word, count( $windows ), $active_ids );

		return self::report( true, $word, $requests, $units );
	}

	/**
	 * One request for one keyword and what follows from its answer. The state is changed through the reference.
	 *
	 * @param Reports                                $reports  The port.
	 * @param string                                 $query    The keyword.
	 * @param array{start: string, end: string}|null $window   The window (null: nothing to read).
	 * @param bool                                   $refresh  Whether this is a refresh (asks even when a copy is fresh) or a backfill.
	 * @param int                                    $id       The keyword id.
	 * @param SeriesState                            $state    The state.
	 * @param DateTimeImmutable                      $today    Today.
	 * @param string                                 $day      Today as text.
	 * @param int                                    $now      The time.
	 * @param int                                    $requests The requests of the run so far.
	 * @param bool                                   $first    Whether this is the first (newest) backfill window: it sets the newest read day.
	 * @return string A word when the run must stop, "" to go on.
	 */
	private function unit( Reports $reports, string $query, ?array $window, bool $refresh, int $id, SeriesState &$state, DateTimeImmutable $today, string $day, int $now, int &$requests, bool $first = false ): string {
		if ( null === $window ) {
			// Nothing to read (the keyword is up to date, or it has no window left): it is settled so the loop cannot meet it again.
			$state = $state->with_item(
				$id,
				$refresh ? array(
					'f' => SeriesPlan::end_day( $today ),
					'a' => $now,
					'e' => 0,
				) : array(
					'w' => 64,
					'a' => $now,
					'e' => 0,
				)
			);

			return '';
		}

		$read      = $this->collector->keyword( $reports, $query, $window, $refresh, $today );
		$requests += $read['requests'];
		$state     = $state->with_spent( $day, $read['requests'] );

		if ( SeriesCollector::OK !== $read['status'] ) {
			if ( SeriesCollector::PENDING === $read['status'] ) {
				return self::WORD_PENDING;
			}

			$entry = $state->item( $id );
			$state = $state->with_item(
				$id,
				array(
					'a' => $now,
					'e' => min( 1000, $entry['e'] + 1 ),
				)
			);

			return in_array( $read['error'], self::STOPPING, true ) ? $read['error'] : '';
		}

		$written = $this->store->upsert( $id, $read['points'] );

		if ( array() !== $read['points'] && $written < 1 ) {
			$entry = $state->item( $id );
			$state = $state->with_item(
				$id,
				array(
					'a' => $now,
					'e' => min( 1000, $entry['e'] + 1 ),
				)
			);

			return '';
		}

		$entry  = $state->item( $id );
		$fields = array(
			'a' => $now,
			'e' => 0,
		);

		if ( $refresh ) {
			$fields['f'] = $window['end'];
		} else {
			$fields['w'] = $entry['w'] + 1;

			if ( $first && $entry['f'] < $window['end'] ) {
				$fields['f'] = $window['end'];
			}
		}

		$state = $state->with_item( $id, $fields );

		return '';
	}

	/**
	 * The bulk refresh of the stale keywords: one query-and-date read over the short window they all need. A keyword whose rows came back gets them; when the read was complete (the last page was not full: every
	 * row of the window is in hand) a keyword that did not appear has no data in the window and is settled with none; when it was cut short the rest stay stale and are read one by one.
	 *
	 * @param Reports                          $reports   The port.
	 * @param array<int, array<string, mixed>> $active    The active keywords by id.
	 * @param array<int, int>                  $stale     The stale ids.
	 * @param SeriesState                      $state     The state (changed through the reference).
	 * @param DateTimeImmutable                $today     Today.
	 * @param string                           $day       Today as text.
	 * @param string                           $end       The reference day.
	 * @param int                              $now       The time.
	 * @param int                              $requests  The requests of the run so far.
	 * @param int                              $max_pages Maximum bulk pages allowed by the tick and daily budgets.
	 * @return string A word when the run must stop, "" to go on.
	 *
	 * @phpstan-param list<int> $stale
	 */
	private function bulk( Reports $reports, array $active, array $stale, SeriesState &$state, DateTimeImmutable $today, string $day, string $end, int $now, int &$requests, int $max_pages ): string {
		$oldest = $end;

		foreach ( $stale as $id ) {
			$fetched = $state->item( $id )['f'];
			$oldest  = '' !== $fetched && $fetched < $oldest ? $fetched : $oldest;
		}

		$window = SeriesPlan::refresh_window( $today, $oldest );

		if ( null === $window ) {
			return '';
		}

		$read      = $this->collector->bulk( $reports, $window, $today, $max_pages );
		$requests += $read['requests'];
		$state     = $state->with_spent( $day, $read['requests'] );

		if ( SeriesCollector::OK !== $read['status'] ) {
			if ( SeriesCollector::PENDING === $read['status'] ) {
				return self::WORD_PENDING;
			}

			// A bulk read that failed only costs the shortcut: the keywords are read one by one on the next turns, unless the failure is one no keyword can fix.
			return in_array( $read['error'], self::STOPPING, true ) ? $read['error'] : '';
		}

		// One bulk read a day: whatever it did not settle is read one by one from now on, not by another bulk read.
		$state = $state->with_bulk( $day );

		foreach ( $stale as $id ) {
			$text = $active[ $id ]['query'];

			if ( isset( $read['by_query'][ $text ] ) ) {
				$points = $read['by_query'][ $text ];

				if ( array() !== $points && $this->store->upsert( $id, $points ) < 1 ) {
					continue;
				}

				if ( ! $read['complete'] && ! in_array( $window['end'], array_column( $points, 'day' ), true ) ) {
					continue;
				}
			} elseif ( ! $read['complete'] ) {
				continue;
			}

			$state = $state->with_item(
				$id,
				array(
					'f' => $window['end'],
					'a' => $now,
					'e' => 0,
				)
			);
		}

		return '';
	}

	/**
	 * Asks for the next run: soon while work is left, at the next UTC morning when everything is read, after the wait of a failing keyword, after a pending answer or the end of the budget.
	 *
	 * @param SeriesState       $state      The state after the run.
	 * @param DateTimeImmutable $today      Today.
	 * @param int               $now        The time.
	 * @param string            $word       The word the run ended with.
	 * @param int               $windows    The windows of a whole backfill.
	 * @param list<int>|null    $active_ids Optional allowlist of active keyword ids; null for all items.
	 */
	private function plan_next( SeriesState $state, DateTimeImmutable $today, int $now, string $word, int $windows, ?array $active_ids = null ): void {
		$tomorrow = $today->modify( '+1 day' )->getTimestamp() + 900;
		$morning  = max( 60, $tomorrow - $now );

		if ( self::WORD_BUDGET === $word ) {
			$this->ask( $morning );

			return;
		}

		if ( self::WORD_PENDING === $word ) {
			$this->ask( 120 );

			return;
		}

		if ( self::WORD_DONE !== $word ) {
			$this->ask( 3600 );

			return;
		}

		$look = $state->outlook( $today, $now, $windows, $active_ids );

		if ( $look['ready'] ) {
			$this->ask( 60 );

			return;
		}

		$this->ask( $look['retry_at'] > $now ? min( $morning, max( 60, $look['retry_at'] - $now ) ) : $morning );
	}

	/**
	 * Whether at least one person who added an active keyword holds the reports right now.
	 *
	 * @param array<int, array<string, mixed>> $active The active keywords.
	 */
	private function authorised( array $active ): bool {
		$seen = array();

		foreach ( $active as $one ) {
			$user = (int) $one['created_by'];

			if ( $user < 1 || isset( $seen[ $user ] ) ) {
				continue;
			}

			$seen[ $user ] = true;

			try {
				if ( true === ( $this->may_read )( $user ) ) {
					return true;
				}
			} catch ( Throwable ) {
				continue;
			}
		}

		return false;
	}

	/**
	 * The keywords of the watchlist, as the screen lists them (an empty list when it is off or unreadable).
	 *
	 * @return list<array{id: int, query: string, enabled: bool, tracked: bool, created_by: int, label: string}>
	 */
	private function keyword_list(): array {
		return $this->list_or_null() ?? array();
	}

	/**
	 * The keywords of the watchlist; null when it is off or cannot be read.
	 *
	 * @return list<array{id: int, query: string, enabled: bool, tracked: bool, created_by: int, label: string}>|null
	 */
	private function list_or_null(): ?array {
		try {
			$list = ( $this->keywords )();
		} catch ( Throwable ) {
			return null;
		}

		return is_array( $list ) ? $list : null;
	}

	/**
	 * Whether the table is there.
	 */
	private function table(): bool {
		try {
			return true === ( $this->ensure )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The stored state (the defaults for none or a document that is not a state).
	 */
	private function state(): SeriesState {
		$raw = ( $this->read )();

		return is_array( $raw ) ? ( SeriesState::from_stored( $raw ) ?? SeriesState::defaults() ) : SeriesState::defaults();
	}

	/**
	 * Stores the state.
	 *
	 * @param SeriesState $state The state.
	 */
	private function save( SeriesState $state ): void {
		( $this->write )( $state->to_array() );
	}

	/**
	 * Asks for the next run.
	 *
	 * @param int $delay Seconds.
	 */
	private function ask( int $delay ): void {
		try {
			( $this->schedule )( max( 1, $delay ) );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * The report of a run.
	 *
	 * @param bool   $ran      Whether a run was made.
	 * @param string $word     The word.
	 * @param int    $requests The requests that left.
	 * @param int    $units    The units tried.
	 * @return array{ran: bool, word: string, requests: int, units: int}
	 */
	private static function report( bool $ran, string $word, int $requests, int $units ): array {
		return array(
			'ran'      => $ran,
			'word'     => $word,
			'requests' => $requests,
			'units'    => $units,
		);
	}
}
