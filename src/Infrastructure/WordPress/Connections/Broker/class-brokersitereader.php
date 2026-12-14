<?php
/**
 * The strict, pure reading of the answers of the "add this site to Search Console" routes of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Functions over the status line and the body text of the two routes of CONTRACT.md "Add this site to Search Console": no WordPress call, no storage, no network, no secret. Each reads the "data" of the envelope with the
 * very members of the contract (BrokerShape::has_exactly(), nothing repaired, trimmed or defaulted) and answers a BrokerReply: OK with a BrokerLinkData of the kind SITE_TOKEN or SITE_VERIFY, or MALFORMED / MISMATCH with a
 * stable code word. The answer is accepted only for the very address that was asked for. Errors of the broker (a status that is not a success) are read by BrokerReader::error() before these functions are called.
 *
 *   SITE_TOKEN   site, token (the value of the content attribute of the meta tag: letters, digits, "-" and "_", 16 to 128 characters)
 *   SITE_VERIFY  site, state ("added", "not_verified" or "verified_not_added"), reason (null for "added"; "token_not_found", "site_unreachable" or "other" for "not_verified"; "not_granted", "google_refused" or
 *                "google_unavailable" for "verified_not_added")
 */
final class BrokerSiteReader {

	public const SITE_TOKEN = 'site_token';

	public const SITE_VERIFY = 'site_verify';

	public const ADDED = 'added';

	public const NOT_VERIFIED = 'not_verified';

	public const VERIFIED_NOT_ADDED = 'verified_not_added';

	private const REASONS = array(
		self::ADDED              => array(),
		self::NOT_VERIFIED       => array( 'token_not_found', 'site_unreachable', 'other' ),
		self::VERIFIED_NOT_ADDED => array( 'not_granted', 'google_refused', 'google_unavailable' ),
	);

	/**
	 * The answer to the token request (HTTP 200).
	 *
	 * @param int    $http The HTTP status.
	 * @param string $text The body.
	 * @param string $site The address the request named.
	 */
	public static function token( int $http, string $text, string $site ): BrokerReply {
		$data = self::data( $http, $text );

		if ( $data instanceof BrokerReply ) {
			return $data;
		}

		if ( ! BrokerShape::has_exactly( $data, array( 'site', 'token' ) ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_site_token', 0, $http );
		}

		$stated = BrokerShape::text( $data['site'], BrokerSiteRequest::MAX_ADDRESS );
		$token  = $data['token'];

		if ( null === $stated || ! is_string( $token ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $token ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_site_token', 0, $http );
		}

		if ( $stated !== $site ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'site_mismatch', 0, $http );
		}

		return BrokerReply::success(
			new BrokerLinkData(
				self::SITE_TOKEN,
				array(
					'site'  => $stated,
					'token' => $token,
				)
			),
			$http
		);
	}

	/**
	 * The answer to the verification request (HTTP 200).
	 *
	 * @param int    $http The HTTP status.
	 * @param string $text The body.
	 * @param string $site The address the request named.
	 */
	public static function verify( int $http, string $text, string $site ): BrokerReply {
		$data = self::data( $http, $text );

		if ( $data instanceof BrokerReply ) {
			return $data;
		}

		if ( ! BrokerShape::has_exactly( $data, array( 'site', 'state', 'reason' ) ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_site_verify', 0, $http );
		}

		$stated = BrokerShape::text( $data['site'], BrokerSiteRequest::MAX_ADDRESS );
		$state  = $data['state'];
		$reason = $data['reason'];

		if ( null === $stated || ! is_string( $state ) || ! isset( self::REASONS[ $state ] ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_site_verify', 0, $http );
		}

		$fits = self::ADDED === $state ? null === $reason : is_string( $reason ) && in_array( $reason, self::REASONS[ $state ], true );

		if ( ! $fits ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_site_verify', 0, $http );
		}

		if ( $stated !== $site ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'site_mismatch', 0, $http );
		}

		return BrokerReply::success(
			new BrokerLinkData(
				self::SITE_VERIFY,
				array(
					'site'   => $stated,
					'state'  => $state,
					'reason' => $reason,
				)
			),
			$http
		);
	}

	/**
	 * The "data" member of a good answer (HTTP 200 only), or the reply that refuses it.
	 *
	 * @param int    $http The HTTP status.
	 * @param string $text The body.
	 * @return array<array-key, mixed>|BrokerReply
	 */
	private static function data( int $http, string $text ): array|BrokerReply {
		if ( 200 !== $http ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'unexpected_status', 0, $http );
		}

		$data = BrokerReader::envelope( $text );

		return null === $data ? BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_envelope', 0, $http ) : $data;
	}
}
