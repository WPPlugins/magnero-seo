<?php
/**
 * The Search Analytics request that reads one watched keyword exactly.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Why this exists next to SearchQuery: the existing report query takes at most one filter and always asks for the web search type, and a watched keyword needs the exact query AND
 * its optional page, device and country together, and its own search type. So the watchlist has its own typed request, and nothing of the existing reports is changed. It maps onto the
 * Search Analytics query like this: dimensions ["query"]; type = the item's search type; dataState = "final" (only finalized data, never the fresh and still changing days);
 * dimensionFilterGroups = one "and" group of "equals" filters (query always; page, device and country only when the item has them); a window of whole days; at most five rows from row
 * zero (the filter names one query, so one row is expected). The sent body is made of these fields only.
 *
 * The days are the CALENDAR DAYS OF PACIFIC TIME (America/Los_Angeles), not UTC: Search Analytics defines a day that way. The window ends Limits::LAG_DAYS Pacific days before the
 * Pacific "today" (the newest days are not final yet and are left out on purpose; with the final data state they would be absent anyway), and covers the item's days back from there.
 * The window is a plain value of the request (start, end, days, lag, time zone) and is stored with every snapshot, so a later reader can tell whether two snapshots are comparable.
 */
final class WatchQuery {

	/**
	 * The time zone of the Search Analytics days.
	 */
	public const TIMEZONE = 'America/Los_Angeles';

	/**
	 * Most rows asked for.
	 */
	public const ROWS = 5;

	/**
	 * Creates the request; use for_item().
	 *
	 * @param WatchItem $item  The item.
	 * @param string    $start The first Pacific day, "YYYY-MM-DD".
	 * @param string    $end   The last Pacific day, "YYYY-MM-DD".
	 */
	private function __construct(
		public readonly WatchItem $item,
		public readonly string $start,
		public readonly string $end,
	) {
	}

	/**
	 * The request of an item at a time.
	 *
	 * @param WatchItem $item The item.
	 * @param int       $now  The Unix time.
	 */
	public static function for_item( WatchItem $item, int $now ): self {
		$window = self::window( $now, $item->days );

		return new self( $item, $window['start'], $window['end'] );
	}

	/**
	 * The window of a number of days at a time: the last Pacific day is LAG_DAYS Pacific days before the Pacific today.
	 *
	 * @param int $now  The Unix time.
	 * @param int $days The days of the window.
	 * @return array{start: string, end: string}
	 */
	public static function window( int $now, int $days ): array {
		$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( new DateTimeZone( self::TIMEZONE ) )->setTime( 0, 0 );
		$end   = $today->modify( '-' . Limits::LAG_DAYS . ' days' );
		$start = $end->modify( '-' . ( max( 1, $days ) - 1 ) . ' days' );

		return array(
			'start' => $start->format( 'Y-m-d' ),
			'end'   => $end->format( 'Y-m-d' ),
		);
	}

	/**
	 * The body of the request: exactly the fields the product sends.
	 *
	 * @return array<string, mixed>
	 */
	public function to_body(): array {
		$filters = array(
			array(
				'dimension'  => 'query',
				'operator'   => 'equals',
				'expression' => $this->item->query,
			),
		);

		if ( null !== $this->item->page ) {
			$filters[] = array(
				'dimension'  => 'page',
				'operator'   => 'equals',
				'expression' => $this->item->page,
			);
		}

		if ( null !== $this->item->device ) {
			$filters[] = array(
				'dimension'  => 'device',
				'operator'   => 'equals',
				'expression' => $this->item->device,
			);
		}

		if ( null !== $this->item->country ) {
			$filters[] = array(
				'dimension'  => 'country',
				'operator'   => 'equals',
				'expression' => $this->item->country,
			);
		}

		return array(
			'startDate'             => $this->start,
			'endDate'               => $this->end,
			'dimensions'            => array( 'query' ),
			'type'                  => $this->item->type,
			'dataState'             => 'final',
			'dimensionFilterGroups' => array(
				array(
					'groupType' => 'and',
					'filters'   => $filters,
				),
			),
			'rowLimit'              => self::ROWS,
			'startRow'              => 0,
		);
	}
}
