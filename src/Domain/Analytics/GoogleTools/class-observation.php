<?php
/**
 * What one read of Search Analytics said about one watched keyword.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * The typed result of a watchlist read: whether a row of exactly the watched query came back, and then its clicks, impressions, click-through rate and average position, each exactly
 * as Search Console gave it. When no row came back ("found" false) every figure is null: no data is no data, never a position of 0 and never "not ranking" (Search Analytics returns the
 * top rows only, withholds queries that are too rare or private, and does not guarantee every row, and none of that is told apart by an empty answer). The average position is the
 * average over the impressions of the selected report, never a universal live rank. An answer that has too many rows, a row that is not shaped as asked, or a figure that is not a plain
 * number is not an observation (null): the caller keeps it as a malformed answer.
 */
final class Observation {

	/**
	 * The largest figure a checked broker observation may carry (the broker reader's own bound).
	 */
	public const MAX_NUMBER = 1.0e15;

	/**
	 * Creates the value; use from_response().
	 *
	 * @param bool               $found       Whether a row of the watched query came back.
	 * @param int|float|null     $clicks      The clicks, null when no row came back (a float from from_response(), exactly the checked number from from_checked()).
	 * @param int|float|null     $impressions The impressions, null when no row came back.
	 * @param int|float|null     $ctr         The click-through rate, null when no row came back.
	 * @param int|float|null     $position    The average position, null when no row came back.
	 * @param array<int, string> $notes Fixed words: "no_rows" (the answer had none) or "unmatched_rows" (it had rows, none of the watched query).
	 *
	 * @phpstan-param list<string> $notes
	 */
	private function __construct(
		public readonly bool $found,
		public readonly int|float|null $clicks,
		public readonly int|float|null $impressions,
		public readonly int|float|null $ctr,
		public readonly int|float|null $position,
		public readonly array $notes,
	) {
	}

	/**
	 * Reads an observation that was ALREADY checked by the broker's strict reader (the six members of a watch result), without making up a Google response: exactly the keys found, clicks, impressions, ctr, position
	 * and notes in this order; found false has four null figures and exactly one known note; found true has four figures that are a whole number or a finite float (clicks and impressions of at least 0, ctr from 0 to 1, position of
	 * at least 0.000001) and no note. A figure is kept exactly as given (an int stays an int, nothing is rounded, coerced, defaulted or made 0); anything else is null (not an observation). from_response() is unchanged.
	 *
	 * @param mixed $payload The checked payload.
	 */
	public static function from_checked( mixed $payload ): ?self {
		if ( ! Shape::exact( $payload, array( 'found', 'clicks', 'impressions', 'ctr', 'position', 'notes' ) ) || ! is_bool( $payload['found'] ) || ! is_array( $payload['notes'] ) || ! array_is_list( $payload['notes'] ) ) {
			return null;
		}

		if ( ! $payload['found'] ) {
			$none = null === $payload['clicks'] && null === $payload['impressions'] && null === $payload['ctr'] && null === $payload['position'];

			return $none && ( array( 'no_rows' ) === $payload['notes'] || array( 'unmatched_rows' ) === $payload['notes'] ) ? self::none( $payload['notes'][0] ) : null;
		}

		// The upper bound is the broker reader's own (BrokerToolReader: every number at most 1e15); a finite 1e308 is not a persisted result.
		$valid = Shape::number( $payload['clicks'], 0.0 ) && $payload['clicks'] <= self::MAX_NUMBER
			&& Shape::number( $payload['impressions'], 0.0 ) && $payload['impressions'] <= self::MAX_NUMBER
			&& Shape::number( $payload['ctr'], 0.0 ) && $payload['ctr'] <= 1.0
			&& Shape::number( $payload['position'], 0.000001 ) && $payload['position'] <= self::MAX_NUMBER && array() === $payload['notes'];

		return $valid ? new self( true, $payload['clicks'], $payload['impressions'], $payload['ctr'], $payload['position'], array() ) : null;
	}

	/**
	 * Reads the answer of the API for a request.
	 *
	 * @param array<array-key, mixed> $body  The decoded body.
	 * @param WatchQuery              $query The request that was sent.
	 */
	public static function from_response( array $body, WatchQuery $query ): ?self {
		$rows = $body['rows'] ?? array();

		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > WatchQuery::ROWS ) {
			return null;
		}

		if ( array() === $rows ) {
			return self::none( 'no_rows' );
		}

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				return null;
			}

			$keys = $row['keys'] ?? null;

			if ( ! is_array( $keys ) || 1 !== count( $keys ) || ! array_is_list( $keys ) || ! is_string( $keys[0] ) ) {
				return null;
			}

			if ( mb_strtolower( $keys[0], 'UTF-8' ) !== $query->item->query ) {
				continue;
			}

			$clicks      = Shape::round( $row['clicks'] ?? null, 0.0 );
			$impressions = Shape::round( $row['impressions'] ?? null, 0.0 );
			$ctr         = Shape::round( $row['ctr'] ?? null, 0.0 );
			$position    = Shape::round( $row['position'] ?? null, 0.000001 );

			if ( null === $clicks || null === $impressions || null === $ctr || null === $position ) {
				return null;
			}

			return new self( true, $clicks, $impressions, $ctr, $position, array() );
		}

		return self::none( 'unmatched_rows' );
	}

	/**
	 * The observation of no data.
	 *
	 * @param string $note The fixed word.
	 */
	private static function none( string $note ): self {
		return new self( false, null, null, null, null, array( $note ) );
	}
}
