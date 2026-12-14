<?php
/**
 * The strict reading of a Search Console or Analytics report answer of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Reads "data" of POST /v1/installations/{uuid}/google/reports/{gsc|ga4} for the request that was sent under a pinned binding, and returns a BrokerOutcome only when everything agrees: the frame (provenance
 * equal to the pinned target for every state, the times, the failure code), the echo ("query" equal to BrokerReportRequest::expected(), member order aside), and, for ready and stale, the rows. Anything that does
 * not is a MISMATCH (another query, nothing of it returned) or MALFORMED (nothing of it used).
 *
 * Rows are checked as the broker's own parser produced them (apps/api GoogleReportParser at 885505e) and never repaired: at most the requested number of rows; Search Console rows {keys, clicks, impressions, ctr, position}
 * with exactly as many key texts as requested dimensions and four finite, non-negative numbers (ctr at most 1); Analytics rows {dimensions, metrics} with exactly the requested number of texts and numbers, in the requested
 * order; each text valid UTF-8, at most 2048 characters, no control, format or separator character; numbers are JSON numbers up to 1e15, never numeric text. A real 0 is a value; a missing or null number is a malformed
 * row. total is null where the provider stated none (always for Search Console), else a non-negative integer that agrees with the page (at least offset + rows when there are rows, 0 for an empty first page);
 * "truncated" must be what the contract derives (a full page when there is no total, else total above offset + rows) and means top rows only, never a complete inventory; notes are the fixed words other_row and
 * thresholded. A report is never truncated, padded or converted to fit a product table here: a result that does not fit the product's own limits is that conversion's problem, not a reason to cut it.
 */
final class BrokerReportReader {

	private const NOTES = array( 'other_row', 'thresholded' );

	/**
	 * Reads the answer.
	 *
	 * @param int                 $http    The HTTP status (2xx).
	 * @param string              $text    The body.
	 * @param BrokerBinding       $binding The pinned target.
	 * @param BrokerReportRequest $request The request that was sent.
	 * @param int                 $now     Unix time of the request.
	 */
	public static function read( int $http, string $text, BrokerBinding $binding, BrokerReportRequest $request, int $now ): BrokerReply {
		$data = BrokerReader::envelope( $text );

		if ( null === $data ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_envelope', 0, $http );
		}

		$frame = BrokerReader::frame( $http, $data, BrokerOutcome::REPORT, $binding, $now );

		if ( $frame instanceof BrokerReply ) {
			return $frame;
		}

		if ( ! BrokerShape::same( $data['query'], $request->expected() ) ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'query_mismatch', 0, $http );
		}

		$has     = BrokerOutcome::READY === $frame['state'] || BrokerOutcome::STALE === $frame['state'];
		$payload = null;

		if ( $has ) {
			$payload = self::payload( $data, $request );
		} elseif ( null !== $data['rows'] || null !== $data['truncated'] || null !== $data['total'] || null !== $data['notes'] ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_result', 0, $http );
		}

		if ( $has && null === $payload ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_result', 0, $http );
		}

		return BrokerReply::success(
			new BrokerOutcome( BrokerOutcome::REPORT, $frame['state'], $frame['provenance'], $request->expected(), $payload, $frame['fetched_at'], $frame['fresh_until'], $frame['failure'], null ),
			$http
		);
	}

	/**
	 * The checked result of a ready or stale report; null when anything about it is not what the contract says.
	 *
	 * @param array<array-key, mixed> $data    The "data" member.
	 * @param BrokerReportRequest     $request The request that was sent.
	 * @return array{rows: list<array<string, mixed>>, truncated: bool, total: int|null, notes: list<string>}|null
	 */
	private static function payload( array $data, BrokerReportRequest $request ): ?array {
		$rows = $data['rows'];

		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > $request->row_limit ) {
			return null;
		}

		$gsc     = BrokerProvider::GSC === $request->provider;
		$checked = array();

		foreach ( $rows as $row ) {
			$one = $gsc ? self::gsc_row( $row, count( $request->dimensions ) ) : self::ga4_row( $row, count( $request->dimensions ), count( $request->metrics ) );

			if ( null === $one ) {
				return null;
			}

			$checked[] = $one;
		}

		$count  = count( $checked );
		$offset = $request->offset();
		$total  = null === $data['total'] ? null : BrokerShape::whole( $data['total'] );
		$notes  = self::notes( $data['notes'] );

		if ( ( null !== $data['total'] && ( $gsc || null === $total ) ) || null === $notes || ( $gsc && array() !== $notes ) || ! is_bool( $data['truncated'] ) ) {
			return null;
		}

		if ( null !== $total && ( ( $count > 0 && $total < $offset + $count ) || ( 0 === $count && 0 === $offset && 0 !== $total ) ) ) {
			return null;
		}

		// The broker derives the flag: a full page when it has no total, else more rows than this page reached. A different flag is not this contract.
		if ( $data['truncated'] !== ( null === $total ? $count >= $request->row_limit : $total > $offset + $count ) ) {
			return null;
		}

		return array(
			'rows'      => $checked,
			'truncated' => $data['truncated'],
			'total'     => $total,
			'notes'     => $notes,
		);
	}

	/**
	 * A Search Console row: keys, clicks, impressions, ctr, position.
	 *
	 * @param mixed $row        The decoded row.
	 * @param int   $dimensions The number of requested dimensions.
	 * @return array{keys: list<string>, clicks: int|float, impressions: int|float, ctr: int|float, position: int|float}|null
	 */
	private static function gsc_row( mixed $row, int $dimensions ): ?array {
		if ( ! BrokerShape::has_exactly( $row, array( 'keys', 'clicks', 'impressions', 'ctr', 'position' ) ) ) {
			return null;
		}

		$keys        = self::texts( $row['keys'], $dimensions );
		$clicks      = BrokerShape::number( $row['clicks'] );
		$impressions = BrokerShape::number( $row['impressions'] );
		$ctr         = BrokerShape::number( $row['ctr'], 1.0 );
		$position    = BrokerShape::number( $row['position'] );

		if ( null === $keys || null === $clicks || null === $impressions || null === $ctr || null === $position ) {
			return null;
		}

		return array(
			'keys'        => $keys,
			'clicks'      => $clicks,
			'impressions' => $impressions,
			'ctr'         => $ctr,
			'position'    => $position,
		);
	}

	/**
	 * An Analytics row: dimensions and metrics, in the requested order and cardinality.
	 *
	 * @param mixed $row        The decoded row.
	 * @param int   $dimensions The number of requested dimensions.
	 * @param int   $metrics    The number of requested metrics.
	 * @return array{dimensions: list<string>, metrics: list<int|float>}|null
	 */
	private static function ga4_row( mixed $row, int $dimensions, int $metrics ): ?array {
		if ( ! BrokerShape::has_exactly( $row, array( 'dimensions', 'metrics' ) ) ) {
			return null;
		}

		$texts  = self::texts( $row['dimensions'], $dimensions );
		$values = $row['metrics'];

		if ( null === $texts || ! is_array( $values ) || ! array_is_list( $values ) || count( $values ) !== $metrics ) {
			return null;
		}

		$numbers = array();

		foreach ( $values as $value ) {
			$number = BrokerShape::number( $value );

			if ( null === $number ) {
				return null;
			}

			$numbers[] = $number;
		}

		return array(
			'dimensions' => $texts,
			'metrics'    => $numbers,
		);
	}

	/**
	 * Exactly $count dimension texts.
	 *
	 * @param mixed $values The decoded list.
	 * @param int   $count  The number of texts.
	 * @return list<string>|null
	 */
	private static function texts( mixed $values, int $count ): ?array {
		if ( ! is_array( $values ) || ! array_is_list( $values ) || count( $values ) !== $count ) {
			return null;
		}

		$texts = array();

		foreach ( $values as $value ) {
			$text = BrokerShape::text( $value, 2048, true );

			if ( null === $text ) {
				return null;
			}

			$texts[] = $text;
		}

		return $texts;
	}

	/**
	 * The notes: a list of the fixed words, each at most once.
	 *
	 * @param mixed $value The decoded member.
	 * @return list<string>|null
	 */
	private static function notes( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > count( self::NOTES ) ) {
			return null;
		}

		foreach ( $value as $note ) {
			if ( ! is_string( $note ) || ! in_array( $note, self::NOTES, true ) ) {
				return null;
			}
		}

		return count( $value ) === count( array_unique( $value ) ) ? $value : null;
	}
}
