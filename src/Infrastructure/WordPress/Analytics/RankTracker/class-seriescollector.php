<?php
/**
 * Reads the daily series of keywords from Search Console through the reports port.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker;

use DateTimeImmutable;
use MagneroSEO\Domain\Analytics\Bounds;
use MagneroSEO\Domain\Analytics\Outcome;
use MagneroSEO\Domain\Analytics\RankTracker\SeriesRows;
use MagneroSEO\Domain\Analytics\Reports;
use MagneroSEO\Domain\Analytics\SearchQuery;

/**
 * The two reads of the tracker, both ordinary Search Console search analytics queries of the reports port, so they go the way every report goes: the direct connection with the site's own OAuth client, or the
 * central one through the signed report route of the broker (the same SearchQuery body, the same bounds, mapped property only). Nothing here builds a request body of its own, names a host or touches a token.
 *
 *  - keyword(): one keyword, one window of at most 92 days: dimensions ["date"], one filter query = the keyword, web search type, final data, one page of at most 92 rows. Six of these read 16 months of one keyword.
 *  - bulk(): many keywords at once, one window of a few days: dimensions ["query", "date"], no filter, up to ten pages of 100 rows (the most the bounds allow), the rows matched to the tracked keywords by query text.
 *    A keyword that does not appear is NOT "not ranking": the bulk read only has the top rows, so the caller reads such a keyword by itself.
 *
 * An answer is a point list only when the outcome is fresh data or a true empty answer. A pending answer (the central route accepted the request and has no table yet), a failure and a stale table (an older copy
 * returned because the fetch failed) are NOT data and never become points: they come back as their own status so the tracker stops or waits, and nothing is stored.
 */
final class SeriesCollector {

	public const OK      = 'ok';
	public const PENDING = 'pending';
	public const ERROR   = 'error';

	/**
	 * Rows of one page of the bulk read (the most a report page holds).
	 */
	public const PAGE_ROWS = 100;

	/**
	 * Reads one keyword over one window.
	 *
	 * @param Reports                           $reports The reports port.
	 * @param string                            $query   The keyword (the normalized query text).
	 * @param array{start: string, end: string} $window  The window.
	 * @param bool                              $refresh Whether to ask Search Console even when a stored table of the same request is fresh (a refresh of recent days does; the immutable older windows do not).
	 * @param DateTimeImmutable                 $today   Today, at midnight UTC.
	 * @return array{status: string, points: list<array{day: string, position: float, clicks: int, impressions: int}>, error: string, requests: int}
	 */
	public function keyword( Reports $reports, string $query, array $window, bool $refresh, DateTimeImmutable $today ): array {
		$made = SearchQuery::from_input(
			array(
				'start'            => $window['start'],
				'end'              => $window['end'],
				'dimensions'       => array( 'date' ),
				'filter_dimension' => 'query',
				'filter_operator'  => 'equals',
				'filter_value'     => $query,
				'limit'            => Bounds::MAX_DAYS,
				'page'             => 1,
			),
			$today
		);

		if ( null === $made['query'] ) {
			return self::failed( 'invalid_query', 0 );
		}

		$outcome = $reports->search( $made['query'], $refresh );
		$checked = self::checked( $outcome );

		if ( self::OK !== $checked['status'] ) {
			return self::failed( $checked['error'], $checked['requests'], $checked['status'] );
		}

		$points = null === $outcome->table ? array() : SeriesRows::by_day( $outcome->table );

		return null === $points ? self::failed( 'malformed', $checked['requests'] ) : array(
			'status'   => self::OK,
			'points'   => $points,
			'error'    => '',
			'requests' => $checked['requests'],
		);
	}

	/**
	 * Reads the top rows of all keywords over one short window.
	 *
	 * @param Reports                           $reports   The reports port.
	 * @param array{start: string, end: string} $window    The window.
	 * @param DateTimeImmutable                 $today     Today, at midnight UTC.
	 * @param int                               $max_pages Maximum pages to read in this bulk call (clamped to Bounds::MAX_PAGES).
	 * @return array{status: string, by_query: array<string, list<array{day: string, position: float, clicks: int, impressions: int}>>, complete: bool, error: string, requests: int}
	 */
	public function bulk( Reports $reports, array $window, DateTimeImmutable $today, int $max_pages = Bounds::MAX_PAGES ): array {
		$by_query = array();
		$requests = 0;
		$limit    = max( 0, min( Bounds::MAX_PAGES, $max_pages ) );

		for ( $page = 1; $page <= $limit; ++$page ) {
			$made = SearchQuery::from_input(
				array(
					'start'      => $window['start'],
					'end'        => $window['end'],
					'dimensions' => array( 'query', 'date' ),
					'limit'      => self::PAGE_ROWS,
					'page'       => $page,
				),
				$today
			);

			if ( null === $made['query'] ) {
				return self::failed_bulk( 'invalid_query', $requests );
			}

			$outcome   = $reports->search( $made['query'], true );
			$checked   = self::checked( $outcome );
			$requests += $checked['requests'];

			if ( self::OK !== $checked['status'] ) {
				return self::failed_bulk( $checked['error'], $requests, $checked['status'] );
			}

			$table = $outcome->table;
			$found = null === $table ? array() : SeriesRows::by_query_and_day( $table );

			if ( null === $found ) {
				return self::failed_bulk( 'malformed', $requests );
			}

			foreach ( $found as $text => $points ) {
				$by_query[ $text ] = array_merge( $by_query[ $text ] ?? array(), $points );
			}

			if ( null === $table || count( $table->rows ) < self::PAGE_ROWS ) {
				return array(
					'status'   => self::OK,
					'by_query' => $by_query,
					'complete' => true,
					'error'    => '',
					'requests' => $requests,
				);
			}
		}

		return array(
			'status'   => self::OK,
			'by_query' => $by_query,
			'complete' => false,
			'error'    => '',
			'requests' => $requests,
		);
	}

	/**
	 * What an outcome of the port is for the tracker: fresh data or a true empty answer is OK; pending, a failure and a stale copy are not.
	 *
	 * @param Outcome $outcome The outcome.
	 * @return array{status: string, error: string, requests: int}
	 */
	private static function checked( Outcome $outcome ): array {
		$requests = $outcome->attempted ? 1 : 0;

		if ( $outcome->pending ) {
			return array(
				'status'   => self::PENDING,
				'error'    => 'pending',
				'requests' => $requests,
			);
		}

		if ( null === $outcome->table || $outcome->stale || '' !== $outcome->error ) {
			return array(
				'status'   => self::ERROR,
				'error'    => '' !== $outcome->error ? $outcome->error : 'unavailable',
				'requests' => $requests,
			);
		}

		return array(
			'status'   => self::OK,
			'error'    => '',
			'requests' => $requests,
		);
	}

	/**
	 * A failed read of one keyword.
	 *
	 * @param string $error    The fixed word.
	 * @param int    $requests The requests that left.
	 * @param string $status   The status (ERROR unless pending).
	 * @return array{status: string, points: list<array{day: string, position: float, clicks: int, impressions: int}>, error: string, requests: int}
	 */
	private static function failed( string $error, int $requests, string $status = self::ERROR ): array {
		return array(
			'status'   => $status,
			'points'   => array(),
			'error'    => $error,
			'requests' => $requests,
		);
	}

	/**
	 * A failed bulk read.
	 *
	 * @param string $error    The fixed word.
	 * @param int    $requests The requests that left.
	 * @param string $status   The status (ERROR unless pending).
	 * @return array{status: string, by_query: array<string, list<array{day: string, position: float, clicks: int, impressions: int}>>, complete: bool, error: string, requests: int}
	 */
	private static function failed_bulk( string $error, int $requests, string $status = self::ERROR ): array {
		return array(
			'status'   => $status,
			'by_query' => array(),
			'complete' => false,
			'error'    => $error,
			'requests' => $requests,
		);
	}
}
