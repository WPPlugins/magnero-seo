<?php
/**
 * The site-side cache of the AdSense earnings the central Google broker answered.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use MagneroSEO\Domain\OwnedData;

/**
 * The last good earnings report of each range of the Analytics screen (7, 28 and 90 days), kept in a site transient of OwnedData::SITE_TRANSIENT_ADSENSE_EARNINGS: the registered word, "_" and 12 lowercase hexadecimal
 * characters of the hash of the installation id and the range, so that two sites of a network never share an entry. It exists so that showing the screen asks the broker nothing: the screen shows what is kept and the
 * person refreshes it with a button (the rule of every report screen). It holds only what the broker answered for the earnings and no token, header, Google error or account detail beyond the account name `accounts/pub-…`.
 *
 * Reading is strict: a stored value is shown only when it still has exactly the shape of a good answer (BrokerAdsenseReader::kept()), is for this installation and this range, and is not older than KEEP seconds; anything
 * else is "nothing kept" and nothing of it is repaired. A write replaces the entry whole. The stored value says which days it covers, so a range that moved on (the last day was yesterday when it was kept) is still
 * shown, labelled with its own days. The storage is a seam (a site transient by default), so a test needs no WordPress.
 */
final class BrokerAdsenseCache {

	/**
	 * Seconds an entry is kept (seven days; a transient that is gone is simply nothing kept).
	 */
	public const KEEP = 604800;

	/**
	 * The storage: function ( string $name ): mixed.
	 *
	 * @var Closure
	 */
	private Closure $get;

	/**
	 * The storage: function ( string $name, array $value, int $ttl ): bool.
	 *
	 * @var Closure
	 */
	private Closure $put;

	/**
	 * The storage: function ( string $name ): bool.
	 *
	 * @var Closure
	 */
	private Closure $delete;

	/**
	 * Creates the cache; reads and writes nothing.
	 *
	 * @param Closure|null $get    function ( string $name ): mixed; get_site_transient() when null.
	 * @param Closure|null $put    function ( string $name, array $value, int $ttl ): bool; set_site_transient() when null.
	 * @param Closure|null $delete function ( string $name ): bool; delete_site_transient() when null.
	 */
	public function __construct( ?Closure $get = null, ?Closure $put = null, ?Closure $delete = null ) {
		$this->get    = $get ?? static fn ( string $name ): mixed => get_site_transient( $name );
		$this->put    = $put ?? static fn ( string $name, array $value, int $ttl ): bool => set_site_transient( $name, $value, $ttl );
		$this->delete = $delete ?? static fn ( string $name ): bool => delete_site_transient( $name );
	}

	/**
	 * The name of the entry of an installation and a range: the registered word, "_" and 12 hexadecimal characters.
	 *
	 * @param string $installation The installation id.
	 * @param int    $days         The range in days.
	 */
	public static function name( string $installation, int $days ): string {
		return OwnedData::SITE_TRANSIENT_ADSENSE_EARNINGS . '_' . substr( hash( 'sha256', $installation . '|' . $days ), 0, 12 );
	}

	/**
	 * What is kept for a range, or null.
	 *
	 * @param string $installation The installation id.
	 * @param int    $days         The range in days.
	 * @param int    $now          Unix seconds.
	 * @return array{status: string, account: string, currency: string, rows: list<array<string, mixed>>, totals: array<string, mixed>, fetched_at: int, fresh_until: int, start_date: string, end_date: string}|null
	 */
	public function get( string $installation, int $days, int $now ): ?array {
		$raw = ( $this->get )( self::name( $installation, $days ) );

		if ( ! BrokerShape::has_exactly( $raw, array( 'installation', 'days', 'start_date', 'end_date', 'stored_at', 'result' ) ) ) {
			return null;
		}

		$start = $raw['start_date'];
		$end   = $raw['end_date'];

		if ( $raw['installation'] !== $installation || $raw['days'] !== $days || ! is_int( $raw['stored_at'] ) || $raw['stored_at'] + self::KEEP < $now
			|| ! is_string( $start ) || ! is_string( $end ) || null === BrokerShape::span( $start, $end ) || BrokerShape::span( $start, $end ) > BrokerAdsenseRequest::MAX_SPAN ) {
			return null;
		}

		$kept = BrokerAdsenseReader::kept( $raw['result'], $start, $end, $now );

		return null === $kept ? null : $kept + array(
			'start_date' => $start,
			'end_date'   => $end,
		);
	}

	/**
	 * Keeps a good answer (ready or stale) for a range, replacing what was kept. True when it was written.
	 *
	 * @param string               $installation The installation id.
	 * @param int                  $days         The range in days.
	 * @param string               $start        The first day of the answer.
	 * @param string               $end          The last day of the answer.
	 * @param array<string, mixed> $fields       The fields of the BrokerLinkData of the answer.
	 * @param int                  $now          Unix seconds.
	 */
	public function put( string $installation, int $days, string $start, string $end, array $fields, int $now ): bool {
		$result = array(
			'status'      => $fields['status'] ?? null,
			'account'     => $fields['account'] ?? null,
			'currency'    => $fields['currency'] ?? null,
			'rows'        => $fields['rows'] ?? null,
			'totals'      => $fields['totals'] ?? null,
			'fetched_at'  => $fields['fetched_at'] ?? null,
			'fresh_until' => $fields['fresh_until'] ?? null,
		);

		// Only a result that would be read back is written.
		if ( null === BrokerAdsenseReader::kept( $result, $start, $end, $now ) ) {
			return false;
		}

		return ( $this->put )(
			self::name( $installation, $days ),
			array(
				'installation' => $installation,
				'days'         => $days,
				'start_date'   => $start,
				'end_date'     => $end,
				'stored_at'    => $now,
				'result'       => $result,
			),
			self::KEEP
		);
	}

	/**
	 * Deletes every cached range for an installation (called on disconnect, AdSense account remap, or when the broker confirms no account or link).
	 *
	 * @param string $installation The installation id.
	 */
	public function clear( string $installation ): void {
		foreach ( BrokerAdsenseRequest::RANGES as $days ) {
			( $this->delete )( self::name( $installation, $days ) );
		}
	}
}
