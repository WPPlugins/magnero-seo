<?php
/**
 * The price of a product as an offer or a range of offers.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

use MagneroSEO\Domain\Url;

/**
 * One immutable price: an Offer (one price) or an AggregateOffer (lowest and highest of several), with currency (three capitals),
 * availability (InStock, OutOfStock, BackOrder or empty), optional address and sale end date (Y-m-d). Created only by single() and
 * range(), which return null for anything not exact. A price is a plain decimal text from "0" (at most four decimals) or an integer;
 * a float is refused. Equal low and high make one Offer. Pure and stateless.
 */
final class Offer {

	/**
	 * The offer is one price.
	 */
	public const SINGLE = 'Offer';

	/**
	 * The offer is a range of prices.
	 */
	public const RANGE = 'AggregateOffer';

	/**
	 * The accepted availabilities.
	 */
	public const AVAILABILITIES = array( 'InStock', 'OutOfStock', 'BackOrder' );

	/**
	 * Most prices one range may cover: a source that has more does not give a range (nothing is cut to fit it, see range()).
	 */
	public const MAX_PRICES = 100;

	/**
	 * Creates the offer from values the factories already accepted.
	 *
	 * @param string $kind         SINGLE or RANGE.
	 * @param string $price        The price, or the lowest price of a range.
	 * @param string $high_price   The highest price of a range, an empty string for a single offer.
	 * @param int    $count        How many prices a range covers, 1 for a single offer.
	 * @param string $currency     The three capital letters of the currency.
	 * @param string $availability One of AVAILABILITIES, or an empty string.
	 * @param string $url          The address of the offer, or an empty string.
	 * @param string $valid_until  The last day of the price (Y-m-d), or an empty string.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $price,
		public readonly string $high_price,
		public readonly int $count,
		public readonly string $currency,
		public readonly string $availability,
		public readonly string $url,
		public readonly string $valid_until,
	) {
	}

	/**
	 * One price.
	 *
	 * @param mixed $price        The price: a plain decimal text, or an integer.
	 * @param mixed $currency     Three capital letters.
	 * @param mixed $availability InStock, OutOfStock, BackOrder, or an empty text for unknown.
	 * @param mixed $url          An absolute http(s) address, or an empty text.
	 * @param mixed $valid_until  A date written Y-m-d, or an empty text.
	 */
	public static function single( mixed $price, mixed $currency, mixed $availability = '', mixed $url = '', mixed $valid_until = '' ): ?self {
		$amount = self::amount( $price );
		$rest   = self::rest( $currency, $availability, $url, $valid_until );

		if ( null === $amount || null === $rest ) {
			return null;
		}

		return new self( self::SINGLE, $amount, '', 1, $rest['currency'], $rest['availability'], $rest['url'], $rest['valid_until'] );
	}

	/**
	 * A range of prices: the lowest, the highest and how many prices there are.
	 *
	 * @param mixed $low          The lowest price.
	 * @param mixed $high         The highest price.
	 * @param mixed $count        How many prices the range covers, a whole number from 1 to MAX_PRICES (a range that covers more prices than that is not made: nothing is cut to fit it).
	 * @param mixed $currency     Three capital letters.
	 * @param mixed $availability InStock, OutOfStock, BackOrder, or an empty text for unknown.
	 * @param mixed $url          An absolute http(s) address, or an empty text.
	 */
	public static function range( mixed $low, mixed $high, mixed $count, mixed $currency, mixed $availability = '', mixed $url = '' ): ?self {
		$lowest  = self::amount( $low );
		$highest = self::amount( $high );
		$rest    = self::rest( $currency, $availability, $url, '' );

		if ( null === $lowest || null === $highest || null === $rest || ! is_int( $count ) || $count < 1 || $count > self::MAX_PRICES || Price::compare( $lowest, $highest ) > 0 ) {
			return null;
		}

		if ( $lowest === $highest || 1 === $count ) {
			return $lowest === $highest ? new self( self::SINGLE, $lowest, '', 1, $rest['currency'], $rest['availability'], $rest['url'], '' ) : null;
		}

		return new self( self::RANGE, $lowest, $highest, $count, $rest['currency'], $rest['availability'], $rest['url'], '' );
	}

	/**
	 * Whether the offer is a range.
	 */
	public function is_range(): bool {
		return self::RANGE === $this->kind;
	}

	/**
	 * A price: a plain decimal text, or an integer from zero up (see Price).
	 *
	 * @param mixed $price Candidate, any type.
	 */
	private static function amount( mixed $price ): ?string {
		return Price::read( $price );
	}

	/**
	 * The parts every offer has besides its price, or null when one is not acceptable.
	 *
	 * @param mixed $currency     Three capital letters.
	 * @param mixed $availability One of AVAILABILITIES, or an empty text.
	 * @param mixed $url          An absolute http(s) address, or an empty text.
	 * @param mixed $valid_until  A date written Y-m-d, or an empty text.
	 * @return array{currency: string, availability: string, url: string, valid_until: string}|null
	 */
	private static function rest( mixed $currency, mixed $availability, mixed $url, mixed $valid_until ): ?array {
		if ( ! is_string( $currency ) || preg_match( '/\A[A-Z]{3}\z/', $currency ) !== 1 ) {
			return null;
		}

		if ( ! is_string( $availability ) || ( '' !== $availability && ! in_array( $availability, self::AVAILABILITIES, true ) ) ) {
			return null;
		}

		$clean_url = '';

		if ( null !== $url && '' !== $url ) {
			$sanitized = Url::sanitize( $url );

			if ( null === $sanitized ) {
				return null;
			}

			$clean_url = $sanitized;
		}

		if ( null !== $valid_until && '' !== $valid_until && ! self::is_date( $valid_until ) ) {
			return null;
		}

		return array(
			'currency'     => $currency,
			'availability' => $availability,
			'url'          => $clean_url,
			'valid_until'  => is_string( $valid_until ) ? $valid_until : '',
		);
	}

	/**
	 * Whether a value is a real calendar date written Y-m-d.
	 *
	 * @param mixed $value Candidate, any type.
	 */
	private static function is_date( mixed $value ): bool {
		return is_string( $value ) && preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $found ) === 1 && checkdate( (int) $found[2], (int) $found[3], (int) $found[1] );
	}
}
