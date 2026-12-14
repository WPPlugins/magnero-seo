<?php
/**
 * The strict, pure reading of the answer of the AdSense earnings route of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Reads "data" of POST /v1/installations/{uuid}/google/adsense/earnings (CONTRACT.md "AdSense earnings", AD-1) for the request that was sent, and answers a BrokerReply: OK with a BrokerLinkData of the kind EARNINGS, MISMATCH
 * (an answer for another installation or another range: nothing of it is returned) or MALFORMED (nothing of it is used). No WordPress call, no storage, no network, no secret; nothing is repaired, trimmed or defaulted.
 *
 * The ten members of "data" are exactly: status, installation_id, account, query, currency, rows, totals, fetched_at, fresh_until, failure_code. "pending" is HTTP 202 and nothing else (every other state is 200). For
 * "ready" and "stale" the currency is a three-letter ISO code (never guessed, never text of Google's), the rows are the days of the range in strictly ascending order {date, earnings, page_views, clicks, rpm} (at
 * most 92; zero rows is a valid answer; the numbers are JSON numbers, earnings and rpm up to 1e15 and never negative, page views and clicks whole), the totals have the four members, and both times are present with the
 * first not after the second and not in the future. For "pending" and "failed" these are all null, and a "failed" answer carries a failure code (the closed words of the report failures, read by BrokerOutcome).
 *
 * The fields of the BrokerLinkData: status, account, currency (string|null), rows (list), totals (array|null), fetched_at and fresh_until (Unix seconds or null), failure (the code, or the empty text).
 */
final class BrokerAdsenseReader {

	public const EARNINGS = 'adsense_earnings';

	public const PENDING = 'pending';
	public const READY   = 'ready';
	public const STALE   = 'stale';
	public const FAILED  = 'failed';

	/**
	 * Seconds a time of the broker may be ahead of this site's clock.
	 */
	private const SKEW = 300;

	private const STATES = array( self::PENDING, self::READY, self::STALE, self::FAILED );

	private const KEYS = array( 'status', 'installation_id', 'account', 'query', 'currency', 'rows', 'totals', 'fetched_at', 'fresh_until', 'failure_code' );

	/**
	 * An AdSense account name: the only account text that is ever shown or kept.
	 */
	public const ACCOUNT = '/^accounts\/pub-[0-9]{8,24}$/D';

	/**
	 * Reads the answer.
	 *
	 * @param int    $http         The HTTP status (2xx).
	 * @param string $text         The body.
	 * @param string $installation The installation id the request was made for.
	 * @param string $start        The first day that was asked for.
	 * @param string $end          The last day that was asked for.
	 * @param int    $now          Unix time of the request.
	 */
	public static function read( int $http, string $text, string $installation, string $start, string $end, int $now ): BrokerReply {
		$data = BrokerReader::envelope( $text );

		if ( null === $data ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_envelope', 0, $http );
		}

		$parts = self::parts( $http, $data, $now );

		if ( null === $parts ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_earnings', 0, $http );
		}

		if ( $data['installation_id'] !== $installation ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'installation_mismatch', 0, $http );
		}

		$query = $data['query'];

		if ( ! BrokerShape::has_exactly( $query, array( 'start_date', 'end_date' ) ) || $query['start_date'] !== $start || $query['end_date'] !== $end ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'query_mismatch', 0, $http );
		}

		if ( in_array( $parts['state'], array( self::READY, self::STALE ), true ) && ! self::rows_fit( $parts['rows'], $start, $end ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_earnings', 0, $http );
		}

		return BrokerReply::success(
			new BrokerLinkData(
				self::EARNINGS,
				array(
					'status'      => $parts['state'],
					'account'     => $parts['account'],
					'currency'    => $parts['currency'],
					'rows'        => $parts['rows'],
					'totals'      => $parts['totals'],
					'fetched_at'  => $parts['fetched'],
					'fresh_until' => $parts['fresh'],
					'failure'     => $parts['failure'],
				)
			),
			$http
		);
	}

	/**
	 * Whether a kept result still has the very shape of a good one (what the site-side cache checks before it shows anything): the status, the account, the currency, the rows of the range, the totals and the times.
	 * The same checks as read(), on the decoded members of one result.
	 *
	 * @param mixed  $value The decoded value: status, account, currency, rows, totals, fetched_at, fresh_until (Unix seconds).
	 * @param string $start The first day of the range.
	 * @param string $end   The last day of the range.
	 * @param int    $now   Unix seconds.
	 * @return array{status: string, account: string, currency: string, rows: list<array<string, mixed>>, totals: array<string, mixed>, fetched_at: int, fresh_until: int}|null
	 */
	public static function kept( mixed $value, string $start, string $end, int $now ): ?array {
		if ( ! BrokerShape::has_exactly( $value, array( 'status', 'account', 'currency', 'rows', 'totals', 'fetched_at', 'fresh_until' ) ) ) {
			return null;
		}

		$state   = $value['status'];
		$account = $value['account'];
		$rows    = self::rows( $value['rows'] );
		$totals  = self::totals( $value['totals'] );

		if ( ! is_string( $state ) || ! in_array( $state, array( self::READY, self::STALE ), true )
			|| ! is_string( $account ) || 1 !== preg_match( self::ACCOUNT, $account )
			|| ! is_string( $value['currency'] ) || 1 !== preg_match( '/^[A-Z]{3}$/D', $value['currency'] )
			|| null === $rows || null === $totals || ! self::rows_fit( $rows, $start, $end )
			|| ! is_int( $value['fetched_at'] ) || ! is_int( $value['fresh_until'] ) || $value['fresh_until'] < $value['fetched_at'] || $value['fetched_at'] > $now + self::SKEW ) {
			return null;
		}

		return array(
			'status'      => $state,
			'account'     => $account,
			'currency'    => $value['currency'],
			'rows'        => $rows,
			'totals'      => $totals,
			'fetched_at'  => $value['fetched_at'],
			'fresh_until' => $value['fresh_until'],
		);
	}

	/**
	 * The members of one answer, judged; null when anything about the frame or the result is not what the contract says.
	 *
	 * @param int                     $http The HTTP status.
	 * @param array<array-key, mixed> $data The "data" member.
	 * @param int                     $now  Unix seconds.
	 * @return array{state: string, account: string, currency: string|null, rows: list<array<string, mixed>>, totals: array<string, mixed>|null, fetched: int|null, fresh: int|null, failure: string}|null
	 */
	private static function parts( int $http, array $data, int $now ): ?array {
		if ( ( 200 !== $http && 202 !== $http ) || ! BrokerShape::has_exactly( $data, self::KEYS ) ) {
			return null;
		}

		$state   = $data['status'];
		$account = $data['account'];

		if ( ! is_string( $state ) || ! in_array( $state, self::STATES, true ) || ( 202 === $http ) !== ( self::PENDING === $state )
			|| null === BrokerShape::uuid( $data['installation_id'] )
			|| ! is_string( $account ) || 1 !== preg_match( self::ACCOUNT, $account ) ) {
			return null;
		}

		$has     = self::READY === $state || self::STALE === $state;
		$fetched = BrokerShape::time( $data['fetched_at'] );
		$fresh   = BrokerShape::time( $data['fresh_until'] );

		if ( $has ? ( null === $fetched || null === $fresh || $fresh < $fetched || $fetched > $now + self::SKEW ) : ( null !== $data['fetched_at'] || null !== $data['fresh_until'] ) ) {
			return null;
		}

		$failure = BrokerShape::failure_code( $data['failure_code'] );

		if ( self::FAILED === $state ? null === $failure : null !== $data['failure_code'] ) {
			return null;
		}

		if ( ! $has ) {
			return null !== $data['currency'] || null !== $data['rows'] || null !== $data['totals'] ? null : array(
				'state'    => $state,
				'account'  => $account,
				'currency' => null,
				'rows'     => array(),
				'totals'   => null,
				'fetched'  => null,
				'fresh'    => null,
				'failure'  => (string) $failure,
			);
		}

		$currency = $data['currency'];
		$rows     = self::rows( $data['rows'] );
		$totals   = self::totals( $data['totals'] );

		if ( ! is_string( $currency ) || 1 !== preg_match( '/^[A-Z]{3}$/D', $currency ) || null === $rows || null === $totals ) {
			return null;
		}

		return array(
			'state'    => $state,
			'account'  => $account,
			'currency' => $currency,
			'rows'     => $rows,
			'totals'   => $totals,
			'fetched'  => $fetched,
			'fresh'    => $fresh,
			'failure'  => '',
		);
	}

	/**
	 * The rows: a list of at most MAX_SPAN items with exactly the five members, real days and the numbers the contract allows (the order and the range are judged by rows_fit()); null for anything else.
	 *
	 * @param mixed $value The decoded list.
	 * @return list<array{date: string, earnings: int|float, page_views: int, clicks: int, rpm: int|float}>|null
	 */
	private static function rows( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > BrokerAdsenseRequest::MAX_SPAN ) {
			return null;
		}

		$rows = array();

		foreach ( $value as $row ) {
			if ( ! BrokerShape::has_exactly( $row, array( 'date', 'earnings', 'page_views', 'clicks', 'rpm' ) ) ) {
				return null;
			}

			$date     = BrokerShape::date( $row['date'] );
			$earnings = BrokerShape::number( $row['earnings'] );
			$views    = BrokerShape::whole( $row['page_views'] );
			$clicks   = BrokerShape::whole( $row['clicks'] );
			$rpm      = BrokerShape::number( $row['rpm'] );

			if ( null === $date || null === $earnings || null === $views || null === $clicks || null === $rpm ) {
				return null;
			}

			$rows[] = array(
				'date'       => $date,
				'earnings'   => $earnings,
				'page_views' => $views,
				'clicks'     => $clicks,
				'rpm'        => $rpm,
			);
		}

		return $rows;
	}

	/**
	 * The totals: exactly the four members, the numbers the contract allows; null for anything else.
	 *
	 * @param mixed $value The decoded map.
	 * @return array{earnings: int|float, page_views: int, clicks: int, rpm: int|float}|null
	 */
	private static function totals( mixed $value ): ?array {
		if ( ! BrokerShape::has_exactly( $value, array( 'earnings', 'page_views', 'clicks', 'rpm' ) ) ) {
			return null;
		}

		$earnings = BrokerShape::number( $value['earnings'] );
		$views    = BrokerShape::whole( $value['page_views'] );
		$clicks   = BrokerShape::whole( $value['clicks'] );
		$rpm      = BrokerShape::number( $value['rpm'] );

		if ( null === $earnings || null === $views || null === $clicks || null === $rpm ) {
			return null;
		}

		return array(
			'earnings'   => $earnings,
			'page_views' => $views,
			'clicks'     => $clicks,
			'rpm'        => $rpm,
		);
	}

	/**
	 * Whether the days are inside the range, each once, in strictly ascending order.
	 *
	 * @param list<array<string, mixed>> $rows  The rows.
	 * @param string                     $start The first day.
	 * @param string                     $end   The last day.
	 */
	private static function rows_fit( array $rows, string $start, string $end ): bool {
		$last = '';

		foreach ( $rows as $row ) {
			$date = $row['date'] ?? null;

			// Days are "YYYY-MM-DD": the text order is the calendar order.
			if ( ! is_string( $date ) || $date < $start || $date > $end || $date <= $last ) {
				return false;
			}

			$last = $date;
		}

		return true;
	}
}
