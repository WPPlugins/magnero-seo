<?php
/**
 * The rows of a report as the API returned them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics;

/**
 * A report as a plain table: the dimension names, the metric names and the rows, each row the dimension values and the metric values in that order.
 * It is built only from an API response (from_search(), from_ga4()) or from a stored copy of one (from_array()), never from site data, and it is read
 * strictly: a response whose headers, row shapes or numbers are not exactly what the request asked for is not a table, and the caller treats it as
 * "malformed" instead of showing a part of it. The bounds are kept on the way in as well (at most 100 rows, two dimensions, four metrics, 300
 * characters a value), so nothing larger can be stored or printed.
 */
final class Table {

	/**
	 * Most rows kept.
	 */
	public const MAX_ROWS = 100;

	/**
	 * Longest dimension value kept, in characters.
	 */
	public const MAX_VALUE = 300;

	/**
	 * The fixed note words: the row "(other)" folded away data, or Google withheld rows below a privacy threshold.
	 */
	public const NOTES = array( 'other_row', 'thresholded' );

	/**
	 * The metrics of a Search Console row, in the order of its values.
	 */
	public const SEARCH_METRICS = array( 'clicks', 'impressions', 'ctr', 'position' );

	/**
	 * Creates the table.
	 *
	 * @param string[]                                             $dimensions The dimension names.
	 * @param string[]                                             $metrics    The metric names.
	 * @param list<array{keys: list<string>, values: list<float>}> $rows       The rows.
	 * @param int|null                                             $total      The number of rows the whole result has, null when the API did not say.
	 * @param string[]                                             $notes      The note words that apply.
	 */
	private function __construct(
		public readonly array $dimensions,
		public readonly array $metrics,
		public readonly array $rows,
		public readonly ?int $total,
		public readonly array $notes,
	) {
	}

	/**
	 * The table of a Search Console response.
	 *
	 * @param array<array-key, mixed> $body  The decoded body.
	 * @param SearchQuery             $query The query that was sent.
	 */
	public static function from_search( array $body, SearchQuery $query ): ?self {
		$list = $body['rows'] ?? array();
		$rows = array();

		if ( ! is_array( $list ) || count( $list ) > min( $query->limit, self::MAX_ROWS ) ) {
			return null;
		}

		foreach ( $list as $row ) {
			if ( ! is_array( $row ) ) {
				return null;
			}

			$read = self::row( $row['keys'] ?? array(), array_map( static fn ( string $metric ): mixed => $row[ $metric ] ?? null, self::SEARCH_METRICS ), count( $query->dimensions ) );

			if ( null === $read ) {
				return null;
			}

			$rows[] = $read;
		}

		return new self( $query->dimensions, self::SEARCH_METRICS, $rows, null, array() );
	}

	/**
	 * The table of an Analytics Data API response.
	 *
	 * @param array<array-key, mixed> $body  The decoded body.
	 * @param Ga4Query                $query The query that was sent.
	 */
	public static function from_ga4( array $body, Ga4Query $query ): ?self {
		$list    = $body['rows'] ?? array();
		$headers = array(
			self::header_names( $body['dimensionHeaders'] ?? array() ),
			self::header_names( $body['metricHeaders'] ?? array() ),
		);

		if ( $headers[0] !== $query->dimensions || $headers[1] !== $query->metrics || ! is_array( $list ) || count( $list ) > min( $query->limit, self::MAX_ROWS ) ) {
			return null;
		}

		$rows = array();

		foreach ( $list as $row ) {
			$keys   = is_array( $row ) ? self::values( $row['dimensionValues'] ?? array() ) : null;
			$values = is_array( $row ) ? self::values( $row['metricValues'] ?? array() ) : null;
			$read   = null === $keys || null === $values ? null : self::row( $keys, array_map( static fn ( string $value ): mixed => is_numeric( $value ) ? (float) $value : null, $values ), count( $query->dimensions ) );

			if ( null === $read || count( $read['values'] ) !== count( $query->metrics ) ) {
				return null;
			}

			$rows[] = $read;
		}

		$count    = $body['rowCount'] ?? null;
		$metadata = is_array( $body['metadata'] ?? null ) ? $body['metadata'] : array();
		$notes    = array();

		if ( true === ( $metadata['dataLossFromOtherRow'] ?? false ) ) {
			$notes[] = 'other_row';
		}

		if ( true === ( $metadata['subjectToThresholding'] ?? false ) ) {
			$notes[] = 'thresholded';
		}

		return new self( $query->dimensions, $query->metrics, $rows, is_int( $count ) && $count >= 0 ? $count : null, $notes );
	}

	/**
	 * Reads a stored copy; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $stored The decoded copy.
	 */
	public static function from_array( array $stored ): ?self {
		if ( array_keys( $stored ) !== array( 'dimensions', 'metrics', 'rows', 'total', 'notes' ) ) {
			return null;
		}

		$dimensions = $stored['dimensions'];
		$metrics    = $stored['metrics'];
		$list       = $stored['rows'];
		$total      = $stored['total'];
		$notes      = $stored['notes'];

		if ( ! self::names( $dimensions, Bounds::MAX_DIMENSIONS, 0 ) || ! self::names( $metrics, Ga4Query::MAX_METRICS, 1 ) || ! is_array( $list ) || count( $list ) > self::MAX_ROWS || ! is_array( $notes ) || array() !== array_diff( $notes, self::NOTES ) || ( null !== $total && ! is_int( $total ) ) ) {
			return null;
		}

		$rows = array();

		foreach ( $list as $row ) {
			$read = is_array( $row ) && array( 'keys', 'values' ) === array_keys( $row ) && is_array( $row['values'] ) ? self::row( $row['keys'], $row['values'], count( $dimensions ) ) : null;

			if ( null === $read || count( $read['values'] ) !== count( $metrics ) ) {
				return null;
			}

			$rows[] = $read;
		}

		return new self( $dimensions, $metrics, $rows, $total, array_values( $notes ) );
	}

	/**
	 * The table as plain data, the form that is stored.
	 *
	 * @return array{dimensions: list<string>, metrics: list<string>, rows: list<array{keys: list<string>, values: list<float>}>, total: int|null, notes: list<string>}
	 */
	public function to_array(): array {
		return array(
			'dimensions' => $this->dimensions,
			'metrics'    => $this->metrics,
			'rows'       => $this->rows,
			'total'      => $this->total,
			'notes'      => $this->notes,
		);
	}

	/**
	 * Whether the table has no rows.
	 */
	public function is_empty(): bool {
		return array() === $this->rows;
	}

	/**
	 * One row: the dimension values and the metric values, each in its bounds; null when either is not what was asked for.
	 *
	 * @param mixed        $keys       The dimension values.
	 * @param array<mixed> $values     The metric values.
	 * @param int          $dimensions How many dimension values a row must have.
	 * @return array{keys: list<string>, values: list<float>}|null
	 */
	private static function row( mixed $keys, array $values, int $dimensions ): ?array {
		if ( ! is_array( $keys ) || count( $keys ) !== $dimensions ) {
			return null;
		}

		$clean = array();

		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || ! mb_check_encoding( $key, 'UTF-8' ) ) {
				return null;
			}

			$clean[] = mb_substr( (string) preg_replace( '/[\p{Cc}\p{Cf}]+/u', ' ', $key ), 0, self::MAX_VALUE, 'UTF-8' );
		}

		$numbers = array();

		foreach ( $values as $value ) {
			if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) || $value < 0 ) {
				return null;
			}

			$numbers[] = round( (float) $value, 6 );
		}

		return array(
			'keys'   => $clean,
			'values' => $numbers,
		);
	}

	/**
	 * The names of a list of header objects.
	 *
	 * @param mixed $headers The "dimensionHeaders" or "metricHeaders" of a response.
	 * @return list<string>|null
	 */
	private static function header_names( mixed $headers ): ?array {
		$names = array();

		foreach ( is_array( $headers ) ? $headers : array() as $header ) {
			if ( ! is_array( $header ) || ! is_string( $header['name'] ?? null ) ) {
				return null;
			}

			$names[] = $header['name'];
		}

		return $names;
	}

	/**
	 * The values of a list of value objects ({"value": "..."}); null when one is not.
	 *
	 * @param mixed $objects The "dimensionValues" or "metricValues" of a row.
	 * @return list<string>|null
	 */
	private static function values( mixed $objects ): ?array {
		$values = array();

		foreach ( is_array( $objects ) ? $objects : array() as $one ) {
			if ( ! is_array( $one ) || ! is_string( $one['value'] ?? null ) ) {
				return null;
			}

			$values[] = $one['value'];
		}

		return $values;
	}

	/**
	 * Whether a value is a list of 0 to $max plain names (at least $min).
	 *
	 * @param mixed $value The value.
	 * @param int   $max   The most names.
	 * @param int   $min   The fewest names.
	 * @phpstan-assert-if-true list<string> $value
	 */
	private static function names( mixed $value, int $max, int $min ): bool {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > $max || count( $value ) < $min ) {
			return false;
		}

		foreach ( $value as $name ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/^[A-Za-z]{1,40}$/D', $name ) ) {
				return false;
			}
		}

		return true;
	}
}
