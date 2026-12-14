<?php
/**
 * The strict, pure reading of the answers of the sitemap routes of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Functions over the status line and the body text of the two routes of CONTRACT.md "Sitemap submission to Search Console": no WordPress call, no storage, no network, no secret. Each reads the "data" of the envelope with the
 * very members of the contract (BrokerShape::has_exactly(), nothing repaired, trimmed or defaulted) and answers a BrokerReply: OK with a BrokerLinkData of the kind SITEMAPS or SITEMAP_SUBMITTED, or MALFORMED / MISMATCH with a
 * stable code word. The answer is accepted only for the very Search Console property the request was made for (and, for a submission, the very address). Errors of the broker (a status that is not a success) are read by
 * BrokerReader::error() before these functions are called.
 *
 *   SITEMAPS           property, sitemaps (a list of at most 50 of {path, last_submitted (Unix seconds or null), last_downloaded (Unix seconds or null), pending, is_index, warnings, errors})
 *   SITEMAP_SUBMITTED  property, sitemap, submitted_at (Unix seconds)
 */
final class BrokerSitemapReader {

	public const SITEMAPS = 'sitemaps';

	public const SITEMAP_SUBMITTED = 'sitemap_submitted';

	/**
	 * Most entries of a listing.
	 */
	public const MAX_LISTED = 50;

	private const ITEM = array( 'path', 'last_submitted', 'last_downloaded', 'pending', 'is_index', 'warnings', 'errors' );

	/**
	 * The answer to the listing (HTTP 200).
	 *
	 * @param int    $http     The HTTP status.
	 * @param string $text     The body.
	 * @param string $property The Search Console property of the mapping the request was made under.
	 */
	public static function sitemaps( int $http, string $text, string $property ): BrokerReply {
		$data = self::data( $http, $text );

		if ( $data instanceof BrokerReply ) {
			return $data;
		}

		if ( ! BrokerShape::has_exactly( $data, array( 'property', 'sitemaps' ) ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_sitemaps', 0, $http );
		}

		$stated = BrokerShape::text( $data['property'], 512 );
		$items  = $data['sitemaps'];

		if ( null === $stated || ! is_array( $items ) || ! array_is_list( $items ) || count( $items ) > self::MAX_LISTED ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_sitemaps', 0, $http );
		}

		$list = array();

		foreach ( $items as $item ) {
			$read = self::item( $item );

			if ( null === $read ) {
				return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_sitemaps', 0, $http );
			}

			$list[] = $read;
		}

		if ( $stated !== $property ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'property_mismatch', 0, $http );
		}

		return BrokerReply::success(
			new BrokerLinkData(
				self::SITEMAPS,
				array(
					'property' => $stated,
					'sitemaps' => $list,
				)
			),
			$http
		);
	}

	/**
	 * The answer to the submission (HTTP 200).
	 *
	 * @param int    $http     The HTTP status.
	 * @param string $text     The body.
	 * @param string $property The Search Console property of the mapping the request was made under.
	 * @param string $sitemap  The address the request named.
	 */
	public static function submitted( int $http, string $text, string $property, string $sitemap ): BrokerReply {
		$data = self::data( $http, $text );

		if ( $data instanceof BrokerReply ) {
			return $data;
		}

		if ( ! BrokerShape::has_exactly( $data, array( 'property', 'sitemap', 'submitted_at' ) ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_sitemap_submitted', 0, $http );
		}

		$stated = BrokerShape::text( $data['property'], 512 );
		$named  = BrokerShape::text( $data['sitemap'], BrokerSitemapRequest::MAX_ADDRESS );
		$at     = BrokerShape::time( $data['submitted_at'] );

		if ( null === $stated || null === $named || null === $at ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_sitemap_submitted', 0, $http );
		}

		if ( $stated !== $property || $named !== $sitemap ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'sitemap_mismatch', 0, $http );
		}

		return BrokerReply::success(
			new BrokerLinkData(
				self::SITEMAP_SUBMITTED,
				array(
					'property'     => $stated,
					'sitemap'      => $named,
					'submitted_at' => $at,
				)
			),
			$http
		);
	}

	/**
	 * One entry of the listing, or null when it is not exactly the contract's.
	 *
	 * @param mixed $item The decoded entry.
	 * @return array{path: string, last_submitted: int|null, last_downloaded: int|null, pending: bool, is_index: bool, warnings: int, errors: int}|null
	 */
	private static function item( mixed $item ): ?array {
		if ( ! BrokerShape::has_exactly( $item, self::ITEM ) ) {
			return null;
		}

		$path     = BrokerShape::text( $item['path'], BrokerSitemapRequest::MAX_ADDRESS );
		$warnings = BrokerShape::whole( $item['warnings'], 1000000000 );
		$errors   = BrokerShape::whole( $item['errors'], 1000000000 );

		$submitted  = null === $item['last_submitted'] ? null : BrokerShape::time( $item['last_submitted'] );
		$downloaded = null === $item['last_downloaded'] ? null : BrokerShape::time( $item['last_downloaded'] );

		if (
			null === $path
			|| 1 !== preg_match( '#^https?://[^\s<>]+$#D', $path )
			|| null === $warnings
			|| null === $errors
			|| ( null !== $item['last_submitted'] && null === $submitted )
			|| ( null !== $item['last_downloaded'] && null === $downloaded )
			|| ! is_bool( $item['pending'] )
			|| ! is_bool( $item['is_index'] )
		) {
			return null;
		}

		return array(
			'path'            => $path,
			'last_submitted'  => $submitted,
			'last_downloaded' => $downloaded,
			'pending'         => $item['pending'],
			'is_index'        => $item['is_index'],
			'warnings'        => $warnings,
			'errors'          => $errors,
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
