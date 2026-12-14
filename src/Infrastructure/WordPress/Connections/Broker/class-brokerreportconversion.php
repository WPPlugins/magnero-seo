<?php
/**
 * The conversion of a checked broker report into the product's own table.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use MagneroSEO\Domain\Analytics\Table;

/**
 * Pure: no storage, no clock, no network. It takes the BrokerOutcome of a report that the typed reader has already checked (provenance, echo, row shape, total, notes) and makes the Domain Analytics Table of it, or nothing.
 *
 * The result is ALL of the page or null. The broker accepts wider reports than the product shows (three dimensions, 250 rows, 2048 characters), and that difference is never a licence to cut: a result with more dimensions or metrics
 * than the query asked for, more rows than the local bound or the query's own row limit allows, a text longer than Table::MAX_VALUE, a row that does not carry exactly the requested dimensions and metrics, or anything Table::from_array()
 * does not accept is refused whole. No row is skipped, no text shortened, no missing value defaulted to zero. After the conversion every row key is compared with the broker's text, so a change made by the table's own reader (it
 * shortens a long text and replaces control characters) can never go unnoticed. Numbers are the ones Table keeps (rounded to six decimals by the table's own rule, which is the rule of the direct reports too).
 *
 * Search Console rows {keys, clicks, impressions, ctr, position} become {keys, values: [clicks, impressions, ctr, position]} under the metric names Table::SEARCH_METRICS; Analytics rows {dimensions, metrics} become {keys, values} under the
 * requested dimension and metric names, in the requested order. The total is kept as the broker stated it (null when it stated none, always for Search Console) and the notes are its fixed words. "truncated" is not a member of the local
 * table or outcome and is not turned into a total or a complete inventory.
 */
final class BrokerReportConversion {

	/**
	 * The table of a ready or stale report, or null when the whole result cannot be shown as it is.
	 *
	 * @param BrokerOutcome        $outcome  The checked outcome of a report (ready or stale, with its payload).
	 * @param string               $provider "gsc" or "ga4".
	 * @param array<string, mixed> $query    The to_array() of the local typed query that was asked.
	 */
	public static function table( BrokerOutcome $outcome, string $provider, array $query ): ?Table {
		$payload    = $outcome->payload;
		$ga4        = BrokerProvider::GA4 === $provider;
		$dimensions = $query['dimensions'] ?? null;
		$metrics    = $ga4 ? ( $query['metrics'] ?? null ) : Table::SEARCH_METRICS;
		$limit      = $query['limit'] ?? null;

		if ( BrokerOutcome::REPORT !== $outcome->kind || ! $outcome->has_data() || null === $payload || ! BrokerProvider::is_known( $provider ) || ! is_array( $dimensions ) || ! is_array( $metrics ) || ! is_int( $limit ) ) {
			return null;
		}

		$list = $payload['rows'];

		if ( count( $list ) > min( $limit, Table::MAX_ROWS ) || count( $dimensions ) > 2 ) {
			return null;
		}

		$rows  = array();
		$texts = array();

		foreach ( $list as $row ) {
			$keys   = $ga4 ? ( $row['dimensions'] ?? null ) : ( $row['keys'] ?? null );
			$values = $ga4 ? ( $row['metrics'] ?? null ) : array( $row['clicks'] ?? null, $row['impressions'] ?? null, $row['ctr'] ?? null, $row['position'] ?? null );

			if ( ! is_array( $keys ) || ! is_array( $values ) || count( $keys ) !== count( $dimensions ) || count( $values ) !== count( $metrics ) ) {
				return null;
			}

			foreach ( $keys as $key ) {
				if ( ! is_string( $key ) || mb_strlen( $key, 'UTF-8' ) > Table::MAX_VALUE ) {
					return null;
				}
			}

			foreach ( $values as $value ) {
				if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) || $value < 0 ) {
					return null;
				}
			}

			$texts[] = array_values( $keys );
			$rows[]  = array(
				'keys'   => array_values( $keys ),
				'values' => array_values( $values ),
			);
		}

		$table = Table::from_array(
			array(
				'dimensions' => array_values( $dimensions ),
				'metrics'    => array_values( $metrics ),
				'rows'       => $rows,
				'total'      => $payload['total'],
				'notes'      => $payload['notes'],
			)
		);

		if ( null === $table || count( $table->rows ) !== count( $texts ) ) {
			return null;
		}

		foreach ( $table->rows as $index => $row ) {
			if ( $row['keys'] !== $texts[ $index ] ) {
				return null;
			}
		}

		return $table;
	}
}
