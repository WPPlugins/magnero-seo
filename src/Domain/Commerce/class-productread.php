<?php
/**
 * The typed outcome of reading one product from a shop plugin.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

use InvalidArgumentException;

/**
 * What one read of a product found: known (the facts, valid), excluded (the shop plugin or the post type is known not to offer this product, or the product has no valid name: for one closed reason) or
 * unavailable (nothing can be said, because the read could not be completed, so a caller must not treat it as an exclusion). The facts are only ever present with the status known. There is no raw error or diagnostic value beyond the typed
 * facts, and no constructor that turns a null into a success. Pure: no IO, no clock, no randomness; it only holds the immutable facts it is given.
 */
final class ProductRead {

	/**
	 * The statuses.
	 */
	public const KNOWN       = 'known';
	public const EXCLUDED    = 'excluded';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The reasons of an exclusion, and the one reason of an unavailable read.
	 */
	private const EXCLUDED_REASONS   = array( 'invalid_id', 'provider_missing', 'not_product', 'invalid_name' );
	private const UNAVAILABLE_REASON = 'unreadable';

	/**
	 * Creates the outcome; only the named constructors reach it.
	 *
	 * @param string            $status One of the statuses.
	 * @param string            $reason The reason of the status, empty for a known product.
	 * @param ProductFacts|null $facts  The facts of a known product, otherwise null.
	 */
	private function __construct(
		public readonly string $status,
		public readonly string $reason,
		public readonly ?ProductFacts $facts,
	) {
	}

	/**
	 * The product was read and has valid facts.
	 *
	 * @param ProductFacts $facts The facts.
	 */
	public static function known( ProductFacts $facts ): self {
		return new self( self::KNOWN, '', $facts );
	}

	/**
	 * The product is known not to be offered: a caller may treat it as a closed exclusion.
	 *
	 * @param string $reason invalid_id, provider_missing, not_product or invalid_name.
	 * @throws InvalidArgumentException For any other reason (the message never carries the input).
	 */
	public static function excluded( string $reason ): self {
		if ( ! in_array( $reason, self::EXCLUDED_REASONS, true ) ) {
			throw new InvalidArgumentException( 'The product exclusion reason is not allowed.' );
		}

		return new self( self::EXCLUDED, $reason, null );
	}

	/**
	 * Nothing can be said: the read failed or could not be proven, so a caller keeps the product and asks again later.
	 */
	public static function unavailable(): self {
		return new self( self::UNAVAILABLE, self::UNAVAILABLE_REASON, null );
	}
}
