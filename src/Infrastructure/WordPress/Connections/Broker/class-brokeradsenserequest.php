<?php
/**
 * The exact JSON body of the AdSense earnings route of the central Google broker, and the ranges the screen asks for.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Pure builders for CONTRACT.md "AdSense earnings" (AD-1). The body is exactly {"start_date","end_date"}: two real calendar days, the first not after the last, at most 92 days from the first to the last (both counted).
 * Nothing is repaired, cut or defaulted. The bytes are compact JSON with the members in the contract's order. The route never carries an account: the broker uses the AdSense account this site has mapped, and no request
 * can name another.
 *
 * The three ranges the product asks for (7, 28 and 90 days) end on the day before today (UTC): AdSense reports a day only when it is over, and the broker refuses a last day after today.
 */
final class BrokerAdsenseRequest {

	/**
	 * The ranges of the screen, in days.
	 */
	public const RANGES = array( 7, 28, 90 );

	/**
	 * The most days one request may span (the broker's own bound).
	 */
	public const MAX_SPAN = 92;

	/**
	 * The exact body of a request, or null when a day is not a real day, the first is after the last, or the span is above MAX_SPAN.
	 *
	 * @param string $start The first day, "YYYY-MM-DD".
	 * @param string $end   The last day, "YYYY-MM-DD".
	 */
	public static function body( string $start, string $end ): ?string {
		$span = BrokerShape::span( $start, $end );

		if ( null === $span || $span > self::MAX_SPAN ) {
			return null;
		}

		$text = wp_json_encode(
			array(
				'start_date' => $start,
				'end_date'   => $end,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		return is_string( $text ) ? $text : null;
	}

	/**
	 * The first and the last day of a range of the screen: the last is yesterday (UTC), the first is days - 1 earlier. Null for a number of days that is not one of RANGES.
	 *
	 * @param int $days The number of days: one of RANGES.
	 * @param int $now  Unix seconds.
	 * @return array{start_date: string, end_date: string}|null
	 */
	public static function range( int $days, int $now ): ?array {
		if ( ! in_array( $days, self::RANGES, true ) || $now < 1000000000 ) {
			return null;
		}

		return array(
			'start_date' => gmdate( 'Y-m-d', $now - ( $days * 86400 ) ),
			'end_date'   => gmdate( 'Y-m-d', $now - 86400 ),
		);
	}
}
