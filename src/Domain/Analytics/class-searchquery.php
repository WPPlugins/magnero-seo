<?php
/**
 * A bounded Search Console search analytics query.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics;

use DateTimeImmutable;

/**
 * One request to the Search Console search analytics, built only from validated parts: a date range inside the bounds, up to two dimensions from a
 * fixed list, at most one filter (equals, contains and their negations; no regular expression, which Google evaluates with its own engine and cost),
 * at most 100 rows a page and ten pages. The search type is always web and the data is the finalized data. Everything else about the request is
 * fixed here, so the body that is sent can never carry a field this class did not write.
 */
final class SearchQuery {

	/**
	 * The dimensions a query may group by.
	 */
	public const DIMENSIONS = array( 'query', 'page', 'country', 'device', 'date' );

	/**
	 * The dimensions a filter may test.
	 */
	public const FILTER_DIMENSIONS = array( 'query', 'page', 'country', 'device' );

	/**
	 * The filter operators; the first two are the only ones of country and device.
	 */
	public const OPERATORS = array( 'equals', 'notEquals', 'contains', 'notContains' );

	/**
	 * The values of the device filter.
	 */
	public const DEVICES = array( 'DESKTOP', 'MOBILE', 'TABLET' );

	/**
	 * Default rows of a page.
	 */
	public const DEFAULT_ROWS = 25;

	/**
	 * Creates the query.
	 *
	 * @param string                                                         $start      The first day.
	 * @param string                                                         $end        The last day.
	 * @param string[]                                                       $dimensions What to group by.
	 * @param array{dimension: string, operator: string, value: string}|null $filter     The filter.
	 * @param int                                                            $limit      Rows of a page.
	 * @param int                                                            $page       The page, from 1.
	 */
	private function __construct(
		public readonly string $start,
		public readonly string $end,
		public readonly array $dimensions,
		public readonly ?array $filter,
		public readonly int $limit,
		public readonly int $page,
	) {
	}

	/**
	 * Builds a query from posted or requested fields.
	 *
	 * @param array<array-key, mixed> $input The fields: start, end, dimensions, filter_dimension, filter_operator, filter_value, limit, page.
	 * @param DateTimeImmutable       $today Today, at midnight UTC.
	 * @return array{query: self|null, issues: list<string>} The query, or null with the names of the fields that were refused.
	 */
	public static function from_input( array $input, DateTimeImmutable $today ): array {
		$issues = array();
		$dates  = Bounds::dates( $input['start'] ?? null, $input['end'] ?? null, $today );
		$dims   = Bounds::names( $input['dimensions'] ?? null, self::DIMENSIONS, 0, Bounds::MAX_DIMENSIONS, array( 'query' ) );
		$limit  = Bounds::number( $input['limit'] ?? null, 1, Bounds::MAX_ROWS, self::DEFAULT_ROWS );
		$page   = Bounds::number( $input['page'] ?? null, 1, Bounds::MAX_PAGES, 1 );
		$filter = self::filter( $input );

		foreach ( array(
			'dates'      => null === $dates,
			'dimensions' => null === $dims,
			'limit'      => null === $limit,
			'page'       => null === $page,
			'filter'     => false === $filter,
		) as $field => $refused ) {
			if ( $refused ) {
				$issues[] = $field;
			}
		}

		if ( array() !== $issues || null === $dates || null === $dims || null === $limit || null === $page || false === $filter ) {
			return array(
				'query'  => null,
				'issues' => $issues,
			);
		}

		return array(
			'query'  => new self( $dates['start'], $dates['end'], $dims, $filter, $limit, $page ),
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
			'startDate'  => $this->start,
			'endDate'    => $this->end,
			'dimensions' => $this->dimensions,
			'type'       => 'web',
			'dataState'  => 'final',
			'rowLimit'   => $this->limit,
			'startRow'   => ( $this->page - 1 ) * $this->limit,
		);

		if ( null !== $this->filter ) {
			$body['dimensionFilterGroups'] = array(
				array(
					'groupType' => 'and',
					'filters'   => array(
						array(
							'dimension'  => $this->filter['dimension'],
							'operator'   => $this->filter['operator'],
							'expression' => $this->filter['value'],
						),
					),
				),
			);
		}

		return $body;
	}

	/**
	 * The query as plain data, the same for the same query: the basis of the cache key and of the form that shows it again.
	 *
	 * @return array{start: string, end: string, dimensions: list<string>, filter: array{dimension: string, operator: string, value: string}|null, limit: int, page: int}
	 */
	public function to_array(): array {
		return array(
			'start'      => $this->start,
			'end'        => $this->end,
			'dimensions' => $this->dimensions,
			'filter'     => $this->filter,
			'limit'      => $this->limit,
			'page'       => $this->page,
		);
	}

	/**
	 * The filter of the input: null for none, false when it is refused.
	 *
	 * @param array<array-key, mixed> $input The fields.
	 * @return array{dimension: string, operator: string, value: string}|null|false
	 */
	private static function filter( array $input ): array|null|false {
		$dimension = $input['filter_dimension'] ?? '';
		$value     = $input['filter_value'] ?? '';

		if ( '' === $dimension && '' === $value ) {
			return null;
		}

		$operator = $input['filter_operator'] ?? 'equals';
		$text     = Bounds::text( $value );

		if ( ! is_string( $dimension ) || ! in_array( $dimension, self::FILTER_DIMENSIONS, true ) || ! is_string( $operator ) || ! in_array( $operator, self::OPERATORS, true ) || null === $text ) {
			return false;
		}

		$fixed = in_array( $dimension, array( 'country', 'device' ), true );

		if ( $fixed && ! in_array( $operator, array( 'equals', 'notEquals' ), true ) ) {
			return false;
		}

		if ( 'country' === $dimension ) {
			$text = strtoupper( $text );
		}

		if ( ( 'country' === $dimension && 1 !== preg_match( '/^[A-Z]{3}$/D', $text ) ) || ( 'device' === $dimension && ! in_array( strtoupper( $text ), self::DEVICES, true ) ) ) {
			return false;
		}

		return array(
			'dimension' => $dimension,
			'operator'  => $operator,
			'value'     => 'device' === $dimension ? strtoupper( $text ) : $text,
		);
	}
}
