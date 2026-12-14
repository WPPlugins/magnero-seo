<?php
/**
 * The strict, pure reading of the answers of the connect and account routes of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Functions over the status line and the body text of the six routes of CONTRACT.md §1 to §6 and §8: no WordPress call, no storage, no network, no secret. Each one reads the "data" of the envelope with the very members
 * of the contract (BrokerShape::has_exactly(), nothing repaired, trimmed or defaulted) and answers a BrokerReply: OK with a BrokerLinkData, or MALFORMED with a stable code word. Errors of the broker (a status that is not a
 * success) are read by BrokerReader::error() before these functions are called. No token, label of a Google account beyond the masked text the broker states, header or message is returned or kept.
 */
final class BrokerLinkReader {

	/**
	 * Most properties of one service the listing may carry (a longer list is a malformed answer, never a cut one).
	 */
	public const MAX_PROPERTIES = 500;

	private const STATES = array( 'pending', 'ready', 'denied', 'expired', 'failed', 'finalized' );

	/**
	 * The answer to the start of an authorization (HTTP 200 or 201).
	 *
	 * @param int    $http The HTTP status.
	 * @param string $text The body.
	 */
	public static function authorization( int $http, string $text ): BrokerReply {
		$data = self::data( $http, array( 200, 201 ), $text );

		if ( $data instanceof BrokerReply ) {
			return $data;
		}

		$id      = BrokerShape::uuid( $data['transaction_id'] ?? null );
		$launch  = BrokerShape::text( $data['launch_url'] ?? null, 1024 );
		$expires = BrokerShape::time( $data['expires_at'] ?? null );

		if ( ! BrokerShape::has_exactly( $data, array( 'transaction_id', 'launch_url', 'expires_at' ) ) || null === $id || null === $launch || null === $expires ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_authorization', 0, $http );
		}

		return BrokerReply::success(
			new BrokerLinkData(
				BrokerLinkData::AUTHORIZATION,
				array(
					'transaction_id' => $id,
					'launch_url'     => $launch,
					'expires_at'     => $expires,
				)
			),
			$http
		);
	}

	/**
	 * The answer to the read of an authorization (HTTP 200). The transaction of the answer must be the one that was asked for.
	 *
	 * @param int    $http        The HTTP status.
	 * @param string $text        The body.
	 * @param string $transaction The transaction id the request named.
	 */
	public static function transaction( int $http, string $text, string $transaction ): BrokerReply {
		$data = self::data( $http, array( 200 ), $text );

		if ( $data instanceof BrokerReply ) {
			return $data;
		}

		if ( ! BrokerShape::has_exactly( $data, array( 'transaction_id', 'status', 'account_label', 'services', 'expires_at' ) ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_transaction', 0, $http );
		}

		$id       = BrokerShape::uuid( $data['transaction_id'] );
		$services = self::services( $data['services'] );
		$label    = self::label( $data['account_label'] );
		$expires  = BrokerShape::time( $data['expires_at'] );
		$state    = $data['status'];

		if ( null === $id || null === $services || false === $label || null === $expires || ! is_string( $state ) || ! in_array( $state, self::STATES, true ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_transaction', 0, $http );
		}

		if ( $id !== $transaction ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'transaction_mismatch', 0, $http );
		}

		return BrokerReply::success(
			new BrokerLinkData(
				BrokerLinkData::TRANSACTION,
				array(
					'transaction_id' => $id,
					'status'         => $state,
					'account_label'  => $label,
					'services'       => $services,
					'expires_at'     => $expires,
				)
			),
			$http
		);
	}

	/**
	 * The answer to the finalize of an authorization (HTTP 200 or 201).
	 *
	 * @param int    $http The HTTP status.
	 * @param string $text The body.
	 */
	public static function connection( int $http, string $text ): BrokerReply {
		$data = self::data( $http, array( 200, 201 ), $text );

		if ( $data instanceof BrokerReply ) {
			return $data;
		}

		if ( ! BrokerShape::has_exactly( $data, array( 'connection_id', 'status', 'services', 'account_label' ) ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_connection', 0, $http );
		}

		$id       = BrokerShape::uuid( $data['connection_id'] );
		$services = self::services( $data['services'] );
		$label    = self::label( $data['account_label'] );

		if ( null === $id || null === $services || false === $label || 'connected' !== $data['status'] ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_connection', 0, $http );
		}

		return BrokerReply::success(
			new BrokerLinkData(
				BrokerLinkData::CONNECTION,
				array(
					'connection_id' => $id,
					'status'        => 'connected',
					'account_label' => $label,
					'services'      => $services,
				)
			),
			$http
		);
	}

	/**
	 * The answer to the listing of the properties (HTTP 200).
	 *
	 * @param int    $http The HTTP status.
	 * @param string $text The body.
	 */
	public static function properties( int $http, string $text ): BrokerReply {
		$data = self::data( $http, array( 200 ), $text );

		if ( $data instanceof BrokerReply ) {
			return $data;
		}

		// The AdSense members (the list and the "adsense" of suggested, unavailable and current) are present only when the connection holds the AdSense permission (CONTRACT.md §5): they are read and taken out first, and the
		// rest is judged exactly as it always was, so an answer with one of them in the wrong place is still malformed.
		$adsense = null;

		if ( array_key_exists( 'adsense', $data ) ) {
			$adsense = self::split_adsense( $data );

			if ( null === $adsense ) {
				return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_properties', 0, $http );
			}
		}

		if ( ! BrokerShape::has_exactly( $data, array( 'search_console', 'analytics', 'suggested', 'unavailable', 'current' ) ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_properties', 0, $http );
		}

		$console     = self::items( $data['search_console'], array( 'id', 'label', 'permission', 'matches_site' ) );
		$analytics   = self::items( $data['analytics'], array( 'id', 'label', 'account_label', 'matches_site' ) );
		$suggested   = $data['suggested'];
		$unavailable = $data['unavailable'];
		$current     = $data['current'];

		if ( null === $console || null === $analytics
			|| ! BrokerShape::has_exactly( $suggested, array( 'search_console', 'analytics' ) )
			|| ! BrokerShape::has_exactly( $unavailable, array( 'search_console', 'analytics' ) )
			|| ! BrokerShape::has_exactly( $current, array( 'revision', 'search_console', 'analytics' ) ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_properties', 0, $http );
		}

		$pick_console   = self::nullable_id( $suggested['search_console'] );
		$pick_analytics = self::nullable_id( $suggested['analytics'] );
		$now_console    = self::nullable_id( $current['search_console'] );
		$now_analytics  = self::nullable_id( $current['analytics'] );
		$revision       = null === $current['revision'] ? null : BrokerShape::positive( $current['revision'], BrokerStore::MAX_REVISION );
		$gone_console   = self::reason( $unavailable['search_console'] );
		$gone_analytics = self::reason( $unavailable['analytics'] );

		if ( false === $pick_console || false === $pick_analytics || false === $now_console || false === $now_analytics || ( null !== $current['revision'] && null === $revision ) || false === $gone_console || false === $gone_analytics ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_properties', 0, $http );
		}

		return BrokerReply::success(
			new BrokerLinkData(
				BrokerLinkData::PROPERTIES,
				array(
					'search_console' => $console,
					'analytics'      => $analytics,
					'suggested'      => array(
						'search_console' => $pick_console,
						'analytics'      => $pick_analytics,
					),
					'unavailable'    => array(
						'search_console' => $gone_console,
						'analytics'      => $gone_analytics,
					),
					'current'        => array(
						'revision'       => $revision,
						'search_console' => $now_console,
						'analytics'      => $now_analytics,
					),
					// Null when the connection does not hold the AdSense permission; else the accounts, the suggested one, why the list is empty and the saved one.
					'adsense'        => $adsense,
				)
			),
			$http
		);
	}

	/**
	 * Takes the AdSense members out of a properties answer and reads them: the list of accounts and the "adsense" member of suggested, unavailable and current. Null when any of them is missing or is not what the contract
	 * says; on success the answer no longer has them, so the rest of it is judged as before.
	 *
	 * @param array<array-key, mixed> $data The "data" of the answer; the AdSense members are removed from it.
	 * @return array{items: list<array{id: string, label: string}>, suggested: string|null, unavailable: string|null, current: string|null}|null
	 */
	private static function split_adsense( array &$data ): ?array {
		$items = self::adsense_items( $data['adsense'] );

		unset( $data['adsense'] );

		$parts = array();

		foreach ( array( 'suggested', 'unavailable', 'current' ) as $member ) {
			$map = $data[ $member ] ?? null;

			if ( ! is_array( $map ) || ! array_key_exists( 'adsense', $map ) ) {
				return null;
			}

			$parts[ $member ] = $map['adsense'];

			unset( $map['adsense'] );

			$data[ $member ] = $map;
		}

		$suggested   = self::nullable_id( $parts['suggested'] );
		$current     = self::nullable_id( $parts['current'] );
		$unavailable = self::reason( $parts['unavailable'] );

		if ( null === $items || false === $suggested || false === $current || false === $unavailable ) {
			return null;
		}

		// A suggested or saved account is an AdSense account name, like every account of the list.
		foreach ( array( $suggested, $current ) as $account ) {
			if ( is_string( $account ) && 1 !== preg_match( BrokerAdsenseReader::ACCOUNT, $account ) ) {
				return null;
			}
		}

		return array(
			'items'       => $items,
			'suggested'   => $suggested,
			'unavailable' => $unavailable,
			'current'     => $current,
		);
	}

	/**
	 * The AdSense accounts of a listing: a list of at most MAX_PROPERTIES items with exactly an id (an AdSense account name, once each) and a label (a clean text); null for anything else.
	 *
	 * @param mixed $value The decoded list.
	 * @return list<array{id: string, label: string}>|null
	 */
	private static function adsense_items( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_PROPERTIES ) {
			return null;
		}

		$items = array();
		$seen  = array();

		foreach ( $value as $item ) {
			if ( ! BrokerShape::has_exactly( $item, array( 'id', 'label' ) ) ) {
				return null;
			}

			$id    = $item['id'];
			$label = BrokerShape::text( $item['label'], 512, true );

			if ( ! is_string( $id ) || 1 !== preg_match( BrokerAdsenseReader::ACCOUNT, $id ) || null === $label || isset( $seen[ $id ] ) ) {
				return null;
			}

			$seen[ $id ] = true;
			$items[]     = array(
				'id'    => $id,
				'label' => $label,
			);
		}

		return $items;
	}

	/**
	 * The answer to the save of the mapping (HTTP 200 or 201).
	 *
	 * @param int    $http The HTTP status.
	 * @param string $text The body.
	 */
	public static function mapping( int $http, string $text ): BrokerReply {
		$data = self::data( $http, array( 200, 201 ), $text );

		if ( $data instanceof BrokerReply ) {
			return $data;
		}

		// The answer carries "adsense" exactly when the save did (CONTRACT.md §6): an AdSense account name or null.
		$with = array_key_exists( 'adsense', $data );

		if ( ! BrokerShape::has_exactly( $data, $with ? array( 'mapping_id', 'revision', 'search_console', 'analytics', 'adsense' ) : array( 'mapping_id', 'revision', 'search_console', 'analytics' ) ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_mapping', 0, $http );
		}

		$id        = BrokerShape::uuid( $data['mapping_id'] );
		$revision  = BrokerShape::positive( $data['revision'], BrokerStore::MAX_REVISION );
		$console   = self::nullable_id( $data['search_console'] );
		$analytics = self::nullable_id( $data['analytics'] );
		$adsense   = $with ? self::nullable_id( $data['adsense'] ) : null;

		if ( null === $id || null === $revision || false === $console || false === $analytics || false === $adsense || ( is_string( $adsense ) && 1 !== preg_match( BrokerAdsenseReader::ACCOUNT, $adsense ) ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_mapping', 0, $http );
		}

		return BrokerReply::success(
			new BrokerLinkData(
				BrokerLinkData::MAPPING,
				array(
					'mapping_id'     => $id,
					'revision'       => $revision,
					'search_console' => $console,
					'analytics'      => $analytics,
				) + ( $with ? array( 'adsense' => $adsense ) : array() )
			),
			$http
		);
	}

	/**
	 * The answer to the removal of the link (HTTP 200).
	 *
	 * @param int    $http The HTTP status.
	 * @param string $text The body.
	 */
	public static function unlinked( int $http, string $text ): BrokerReply {
		$data = self::data( $http, array( 200 ), $text );

		if ( $data instanceof BrokerReply ) {
			return $data;
		}

		if ( ! BrokerShape::has_exactly( $data, array( 'status' ) ) || 'disconnected' !== $data['status'] ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_unlink', 0, $http );
		}

		return BrokerReply::success( new BrokerLinkData( BrokerLinkData::UNLINKED, array( 'status' => 'disconnected' ) ), $http );
	}

	/**
	 * The "data" member of a success envelope, or the reply that ends the reading.
	 *
	 * @param int             $http     The HTTP status.
	 * @param array<int, int> $accepted The statuses the route accepts.
	 * @param string          $text     The body.
	 * @return array<array-key, mixed>|BrokerReply
	 */
	private static function data( int $http, array $accepted, string $text ): array|BrokerReply {
		if ( ! in_array( $http, $accepted, true ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'unexpected_status', 0, $http );
		}

		$data = BrokerReader::envelope( $text );

		return null === $data ? BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_envelope', 0, $http ) : $data;
	}

	/**
	 * The services member: exactly two booleans.
	 *
	 * @param mixed $value The decoded value.
	 * @return array{search_console: bool, analytics: bool}|null
	 */
	private static function services( mixed $value ): ?array {
		if ( ! BrokerShape::has_exactly( $value, array( 'search_console', 'analytics' ) ) || ! is_bool( $value['search_console'] ) || ! is_bool( $value['analytics'] ) ) {
			return null;
		}

		return array(
			'search_console' => $value['search_console'],
			'analytics'      => $value['analytics'],
		);
	}

	/**
	 * The masked account label: a clean text or null; false for anything else.
	 *
	 * @param mixed $value The decoded value.
	 */
	private static function label( mixed $value ): string|false|null {
		if ( null === $value ) {
			return null;
		}

		$text = BrokerShape::text( $value, 254 );

		return null === $text ? false : $text;
	}

	/**
	 * A property id or null; false for anything else.
	 *
	 * @param mixed $value The decoded value.
	 */
	private static function nullable_id( mixed $value ): string|false|null {
		if ( null === $value ) {
			return null;
		}

		$text = BrokerShape::text( $value, 512 );

		return null === $text ? false : $text;
	}

	/**
	 * The reason a service could not be listed: null (it was), "not_granted" or "google_error"; false for anything else.
	 *
	 * @param mixed $value The decoded value.
	 */
	private static function reason( mixed $value ): string|false|null {
		if ( null === $value ) {
			return null;
		}

		return in_array( $value, array( 'not_granted', 'google_error' ), true ) ? (string) $value : false;
	}

	/**
	 * A list of property items with exactly these members; null for anything else (and for more than MAX_PROPERTIES items, or the same id twice).
	 *
	 * @param mixed              $value The decoded list.
	 * @param array<int, string> $keys  The member names of an item.
	 * @return list<array<string, mixed>>|null
	 */
	private static function items( mixed $value, array $keys ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_PROPERTIES ) {
			return null;
		}

		$items = array();
		$seen  = array();

		foreach ( $value as $item ) {
			if ( ! BrokerShape::has_exactly( $item, $keys ) ) {
				return null;
			}

			$id    = BrokerShape::text( $item['id'], 512 );
			$label = BrokerShape::text( $item['label'], 512, true );
			$match = $item['matches_site'];
			$extra = in_array( 'permission', $keys, true ) ? 'permission' : 'account_label';
			$more  = BrokerShape::text( $item[ $extra ], 512, true );

			if ( null === $id || null === $label || null === $more || ! is_bool( $match ) || isset( $seen[ $id ] ) ) {
				return null;
			}

			$seen[ $id ] = true;
			$items[]     = array(
				'id'           => $id,
				'label'        => $label,
				$extra         => $more,
				'matches_site' => $match,
			);
		}

		return $items;
	}
}
