<?php
/**
 * A bounded Google Analytics 4 report request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics;

use DateTimeImmutable;

/**
 * One runReport request to the Analytics Data API, built only from validated parts: a date range inside the bounds, up to two dimensions and one to
 * four metrics from fixed lists of documented API names, at most one string filter on a dimension, at most 100 rows a page and ten pages. The
 * property is not part of the query: it comes from the connection that was authorized (the address and the cache key carry it). Everything else
 * of the request is fixed here, so the body can never carry a field this class did not write.
 */
final class Ga4Query {

	/**
	 * The dimensions a query may group by (API names).
	 */
	public const DIMENSIONS = array( 'date', 'pagePath', 'pageTitle', 'landingPage', 'country', 'deviceCategory', 'sessionDefaultChannelGroup' );

	/**
	 * The metrics a query may ask for (API names).
	 */
	public const METRICS = array( 'sessions', 'activeUsers', 'screenPageViews', 'engagedSessions', 'newUsers', 'totalUsers', 'eventCount', 'keyEvents' );

	/**
	 * The dimensions a filter may test.
	 */
	public const FILTER_DIMENSIONS = array( 'pagePath', 'landingPage', 'country', 'deviceCategory' );

	/**
	 * The ways a filter matches a text.
	 */
	public const MATCHES = array( 'EXACT', 'CONTAINS', 'BEGINS_WITH' );

	/**
	 * Most metrics of a request.
	 */
	public const MAX_METRICS = 4;

	/**
	 * Default rows of a page.
	 */
	public const DEFAULT_ROWS = 25;

	/**
	 * Creates the query.
	 *
	 * @param string                                                      $start      The first day.
	 * @param string                                                      $end        The last day.
	 * @param string[]                                                    $dimensions What to group by.
	 * @param string[]                                                    $metrics    What to count.
	 * @param array{dimension: string, match: string, value: string}|null $filter     The filter.
	 * @param int                                                         $limit      Rows of a page.
	 * @param int                                                         $page       The page, from 1.
	 */
	private function __construct(
		public readonly string $start,
		public readonly string $end,
		public readonly array $dimensions,
		public readonly array $metrics,
		public readonly ?array $filter,
		public readonly int $limit,
		public readonly int $page,
	) {
	}

	/**
	 * Builds a query from posted or requested fields.
	 *
	 * @param array<array-key, mixed> $input The fields: start, end, dimensions, metrics, filter_dimension, filter_match, filter_value, limit, page.
	 * @param DateTimeImmutable       $today Today, at midnight UTC.
	 * @return array{query: self|null, issues: list<string>} The query, or null with the names of the fields that were refused.
	 */
	public static function from_input( array $input, DateTimeImmutable $today ): array {
		$issues  = array();
		$dates   = Bounds::dates( $input['start'] ?? null, $input['end'] ?? null, $today );
		$dims    = Bounds::names( $input['dimensions'] ?? null, self::DIMENSIONS, 0, Bounds::MAX_DIMENSIONS, array( 'date' ) );
		$metrics = Bounds::names( $input['metrics'] ?? null, self::METRICS, 1, self::MAX_METRICS, array( 'sessions', 'activeUsers', 'screenPageViews' ) );
		$limit   = Bounds::number( $input['limit'] ?? null, 1, Bounds::MAX_ROWS, self::DEFAULT_ROWS );
		$page    = Bounds::number( $input['page'] ?? null, 1, Bounds::MAX_PAGES, 1 );
		$filter  = self::filter( $input );

		foreach ( array(
			'dates'      => null === $dates,
			'dimensions' => null === $dims,
			'metrics'    => null === $metrics,
			'limit'      => null === $limit,
			'page'       => null === $page,
			'filter'     => false === $filter,
		) as $field => $refused ) {
			if ( $refused ) {
				$issues[] = $field;
			}
		}

		if ( array() !== $issues || null === $dates || null === $dims || null === $metrics || null === $limit || null === $page || false === $filter ) {
			return array(
				'query'  => null,
				'issues' => $issues,
			);
		}

		return array(
			'query'  => new self( $dates['start'], $dates['end'], $dims, $metrics, $filter, $limit, $page ),
			'issues' => array(),
		);
	}

	/**
	 * The body of the request, exactly the fields the product sends.
	 *
	 * @return array<string, mixed>
	 */
	public function to_body(): array {
		$body = array(
			'dateRanges'    => array(
				array(
					'startDate' => $this->start,
					'endDate'   => $this->end,
				),
			),
			'dimensions'    => array_map( static fn ( string $name ): array => array( 'name' => $name ), $this->dimensions ),
			'metrics'       => array_map( static fn ( string $name ): array => array( 'name' => $name ), $this->metrics ),
			'limit'         => (string) $this->limit,
			'offset'        => (string) ( ( $this->page - 1 ) * $this->limit ),
			'keepEmptyRows' => false,
			'orderBys'      => in_array( 'date', $this->dimensions, true )
				? array(
					array(
						'dimension' => array( 'dimensionName' => 'date' ),
						'desc'      => false,
					),
				)
				: array(
					array(
						'metric' => array( 'metricName' => $this->metrics[0] ),
						'desc'   => true,
					),
				),
		);

		if ( null !== $this->filter ) {
			$body['dimensionFilter'] = array(
				'filter' => array(
					'fieldName'    => $this->filter['dimension'],
					'stringFilter' => array(
						'matchType'     => $this->filter['match'],
						'value'         => $this->filter['value'],
						'caseSensitive' => false,
					),
				),
			);
		}

		return $body;
	}

	/**
	 * The query as plain data, the same for the same query: the basis of the cache key and of the form that shows it again.
	 *
	 * @return array{start: string, end: string, dimensions: list<string>, metrics: list<string>, filter: array{dimension: string, match: string, value: string}|null, limit: int, page: int}
	 */
	public function to_array(): array {
		return array(
			'start'      => $this->start,
			'end'        => $this->end,
			'dimensions' => $this->dimensions,
			'metrics'    => $this->metrics,
			'filter'     => $this->filter,
			'limit'      => $this->limit,
			'page'       => $this->page,
		);
	}

	/**
	 * The filter of the input: null for none, false when it is refused.
	 *
	 * @param array<array-key, mixed> $input The fields.
	 * @return array{dimension: string, match: string, value: string}|null|false
	 */
	private static function filter( array $input ): array|null|false {
		$dimension = $input['filter_dimension'] ?? '';
		$value     = $input['filter_value'] ?? '';

		if ( '' === $dimension && '' === $value ) {
			return null;
		}

		$match = $input['filter_match'] ?? 'CONTAINS';
		$text  = Bounds::text( $value );

		if ( ! is_string( $dimension ) || ! in_array( $dimension, self::FILTER_DIMENSIONS, true ) || ! is_string( $match ) || ! in_array( $match, self::MATCHES, true ) || null === $text ) {
			return false;
		}

		return array(
			'dimension' => $dimension,
			'match'     => $match,
			'value'     => $text,
		);
	}
}
