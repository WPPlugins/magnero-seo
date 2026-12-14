<?php
/**
 * The consent categories a provider can be tied to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * The closed list of consent categories (the words of the WP Consent API) that a provider may ask for. A provider needs the explicit allow of the category it is tied to: "statistics" for the two counters, "marketing" for
 * the one that records sessions. The stricter choice is always open to the administrator (a counter may be tied to "marketing"); the looser one never is (nothing is tied to "functional" or "preferences", which would make a
 * measurement part of the cookies a site needs). Allowing one category never allows another: analytics consent does not become advertising consent.
 */
final class Category {

	/**
	 * Statistics.
	 */
	public const STATISTICS = 'statistics';

	/**
	 * Marketing.
	 */
	public const MARKETING = 'marketing';

	/**
	 * The categories a provider may be tied to.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::STATISTICS, self::MARKETING );
	}

	/**
	 * The category a provider is tied to until somebody chooses another: statistics for the two counters, marketing for the provider that records sessions.
	 *
	 * @param string $provider The id of the provider.
	 */
	public static function default_for( string $provider ): string {
		return Provider::CLARITY === $provider || self::advertising( $provider ) ? self::MARKETING : self::STATISTICS;
	}

	/**
	 * Whether a provider is an advertising product (Google AdSense, Google Ads): it can only ever be tied to "marketing", because analytics consent does not become advertising consent.
	 *
	 * @param string $provider The id of the provider.
	 */
	public static function advertising( string $provider ): bool {
		return Provider::ADSENSE === $provider || Provider::GADS === $provider;
	}

	/**
	 * The categories a provider may be tied to: both for a counter, "marketing" only for an advertising product.
	 *
	 * @param string $provider The id of the provider.
	 * @return list<string>
	 */
	public static function allowed_for( string $provider ): array {
		return self::advertising( $provider ) ? array( self::MARKETING ) : self::all();
	}
}
