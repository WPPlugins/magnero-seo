<?php
/**
 * The measurement providers the product knows.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * The closed list of providers, by their fixed ids. Each provider has its own switch, its own typed target and its own consent category in the settings; a provider that is not in this list does not exist for the
 * family: there is no free script, no free markup and no provider that an administrator can name.
 */
final class Provider {

	/**
	 * Google Analytics 4 (the measurement identifier "G-…").
	 */
	public const GA4 = 'ga4';

	/**
	 * Matomo (a self-hosted origin over HTTPS and a site number).
	 */
	public const MATOMO = 'matomo';

	/**
	 * Microsoft Clarity (a project identifier).
	 */
	public const CLARITY = 'clarity';

	/**
	 * Google AdSense (the publisher identifier "ca-pub-…"): the auto ads script of the publisher.
	 */
	public const ADSENSE = 'adsense';

	/**
	 * Google Ads (the tag identifier "AW-…"): the Google tag (gtag.js) configured for a Google Ads account.
	 */
	public const GADS = 'gads';

	/**
	 * The ids, in the order every list of the family keeps.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::GA4, self::MATOMO, self::CLARITY, self::ADSENSE, self::GADS );
	}

	/**
	 * The ids the first stored version of the settings held (the document was written with exactly these three before AdSense and Google Ads were added; a document of that shape is still read, with the two newer providers off).
	 *
	 * @return list<string>
	 */
	public static function initial(): array {
		return array( self::GA4, self::MATOMO, self::CLARITY );
	}

	/**
	 * Whether a provider is one of the Google tags that are loaded by the one shared Google tag loader (gtag.js) when both are on: Google Analytics 4 and Google Ads.
	 *
	 * @param string $provider The id of the provider.
	 */
	public static function shares_gtag( string $provider ): bool {
		return self::GA4 === $provider || self::GADS === $provider;
	}

	/**
	 * Whether a value is the id of a provider.
	 *
	 * @param mixed $value The value.
	 */
	public static function is( mixed $value ): bool {
		return is_string( $value ) && in_array( $value, self::all(), true );
	}
}
