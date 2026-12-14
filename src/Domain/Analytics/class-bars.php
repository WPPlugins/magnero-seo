<?php
/**
 * The bars of a simple chart.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics;

/**
 * Turns one metric of a table into the bars of a plain bar chart: a label, the value and a width from 1 to 100 per cent of the largest value. The
 * bars are computed only from the rows of the table, in their order, and only the first ten rows are drawn; a metric that is all zero draws no
 * bar. Nothing is estimated, smoothed or filled in, and the table next to the chart always has every row.
 */
final class Bars {

	/**
	 * Most bars of a chart.
	 */
	public const MAX = 10;

	/**
	 * The bars of one metric.
	 *
	 * @param Table  $table  The table.
	 * @param string $metric The metric name; none when the table has no such metric.
	 * @return list<array{label: string, value: float, width: int}>
	 */
	public static function of( Table $table, string $metric ): array {
		$column = array_search( $metric, $table->metrics, true );

		if ( false === $column ) {
			return array();
		}

		$bars = array();
		$max  = 0.0;

		foreach ( array_slice( $table->rows, 0, self::MAX ) as $row ) {
			$value = $row['values'][ $column ] ?? 0.0;
			$max   = max( $max, $value );

			$bars[] = array(
				'label' => array() === $row['keys'] ? $metric : implode( ' · ', $row['keys'] ),
				'value' => $value,
				'width' => 0,
			);
		}

		if ( $max <= 0.0 ) {
			return array();
		}

		return array_map(
			static fn ( array $bar ): array => array(
				'label' => $bar['label'],
				'value' => $bar['value'],
				'width' => $bar['value'] > 0.0 ? max( 1, (int) round( $bar['value'] / $max * 100 ) ) : 0,
			),
			$bars
		);
	}
}
