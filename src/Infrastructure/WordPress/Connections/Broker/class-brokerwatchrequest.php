<?php
/**
 * The body of one keyword-watch request to the central Google broker, and the canonical request the broker must echo for it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * One watched keyword the way the broker reads it (apps/api WatchScope at 885505e): the exact query, optionally a page, a device and a country (all combined with AND and compared with "equals"), a search type
 * (web, image, video or news) and a number of days (7, 14, 28 or 90). The broker fixes everything else: dimension "query", finalized data, at most five rows from the first, and a window of whole America/Los_Angeles
 * calendar days that ends three days before the Pacific today. The window is the broker's decision and part of its answer ("request.window"); it is never sent.
 *
 * The query is normalized here exactly as the broker does (whitespace collapsed, lower case, 1 to 200 characters, no control, format, separator or angle bracket character) and the normalized text is what is sent, so that the
 * echo can be compared for equality; a text the broker would normalize differently (a rare case of another Unicode version) simply fails that comparison and is refused, never accepted as the same keyword. The device and the
 * country are written in capitals, the way the broker keeps them. The page is a plain http or https address of printable ASCII, at most 1000 characters: the broker is stricter than the product here (it must lie inside
 * the mapped property and on the paired site and be canonical) and answers 422 otherwise. It is never repaired here.
 */
final class BrokerWatchRequest {

	/**
	 * Most characters of the page address.
	 */
	public const MAX_PAGE = 1000;

	/**
	 * The search types.
	 */
	public const TYPES = array( 'web', 'image', 'video', 'news' );

	/**
	 * The windows in days.
	 */
	public const DAYS = array( 7, 14, 28, 90 );

	/**
	 * The devices.
	 */
	public const DEVICES = array( 'DESKTOP', 'MOBILE', 'TABLET' );

	/**
	 * Creates the request; use of().
	 *
	 * @param string      $query       The normalized keyword.
	 * @param string|null $page        The page address, or null.
	 * @param string|null $device      DESKTOP, MOBILE or TABLET, or null.
	 * @param string|null $country     A three-letter country code in capitals, or null.
	 * @param string      $search_type The search type.
	 * @param int         $days        The days of the window.
	 */
	private function __construct(
		public readonly string $query,
		public readonly ?string $page,
		public readonly ?string $device,
		public readonly ?string $country,
		public readonly string $search_type,
		public readonly int $days,
	) {
	}

	/**
	 * Makes a request; null for a keyword, page, device, country, search type or number of days the broker would refuse for its shape.
	 *
	 * @param string      $query       The keyword (it is normalized).
	 * @param string|null $page        The canonical page address, or null for no page filter.
	 * @param string|null $device      DESKTOP, MOBILE or TABLET (any case), or null for no device filter.
	 * @param string|null $country     A three-letter country code (any case), or null for no country filter.
	 * @param string      $search_type "web", "image", "video" or "news".
	 * @param int         $days        7, 14, 28 or 90.
	 */
	public static function of( string $query, ?string $page, ?string $device, ?string $country, string $search_type, int $days ): ?self {
		$keyword = BrokerShape::keyword( $query );
		$device  = null === $device ? null : strtoupper( $device );
		$country = null === $country ? null : strtoupper( $country );

		$valid = null !== $keyword
			&& ( null === $page || ( strlen( $page ) <= self::MAX_PAGE && 1 === preg_match( '#^https?://[\x21-\x7E]+$#D', $page ) ) )
			&& ( null === $device || in_array( $device, self::DEVICES, true ) )
			&& ( null === $country || 1 === preg_match( '/^[A-Z]{3}$/D', $country ) )
			&& in_array( $search_type, self::TYPES, true )
			&& in_array( $days, self::DAYS, true );

		return $valid ? new self( (string) $keyword, $page, $device, $country, $search_type, $days ) : null;
	}

	/**
	 * The operation (route) of the request.
	 */
	public function operation(): string {
		return BrokerRoute::WATCH;
	}

	/**
	 * The exact body bytes: query, search_type and days, and page, device and country only when they are given. Null when it cannot be encoded.
	 */
	public function body(): ?string {
		$body     = array( 'query' => $this->query );
		$optional = array(
			'page'    => $this->page,
			'device'  => $this->device,
			'country' => $this->country,
		);

		foreach ( $optional as $name => $value ) {
			if ( null !== $value ) {
				$body[ $name ] = $value;
			}
		}

		$body['search_type'] = $this->search_type;
		$body['days']        = $this->days;

		$text = wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return is_string( $text ) ? $text : null;
	}

	/**
	 * What the broker must echo as "request" of its answer apart from the window: kind, the property of the pinned binding, the query, page, device and country (null where none), the search type and the days.
	 * The window (start, end, time zone and lag) is checked for its own shape by the reader, because only the broker's clock decides which days it covers.
	 *
	 * @param BrokerBinding $binding The binding the request is sent under.
	 * @return array{kind: string, property_id: string, query: string, page: string|null, device: string|null, country: string|null, search_type: string, days: int}
	 */
	public function expected( BrokerBinding $binding ): array {
		return array(
			'kind'        => 'watch',
			'property_id' => $binding->property,
			'query'       => $this->query,
			'page'        => $this->page,
			'device'      => $this->device,
			'country'     => $this->country,
			'search_type' => $this->search_type,
			'days'        => $this->days,
		);
	}
}
