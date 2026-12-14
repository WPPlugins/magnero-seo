<?php
/**
 * The exact cookies a provider's own code is known to create.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * The names the browser script expires when a provider it started is stopped. Only EXACT names that are fixed by the provider and the configured target are listed (no pattern, no prefix, no list that is read from the
 * browser), and the script expires them only for a provider that it started itself on that page view. A site-wide sweep of cookies is never made here, and the product writes no cookie of its own, so there is no name of its
 * own to list. A provider whose cookie names carry a part that the product cannot know (Matomo adds a hash of the site address) lists none: its own stop call is its cleanup. Whether the browser really removed a cookie
 * (a cookie that was set for a wider domain, or that another tool of the site also owns, may survive) is a fact the script reads back and reports as such, never claims.
 */
final class Cleanup {

	/**
	 * The exact cookie names of a provider with a target.
	 *
	 * @param string $provider The id of the provider.
	 * @param string $target   The canonical target.
	 * @return list<string>
	 */
	public static function cookies( string $provider, string $target ): array {
		if ( Provider::GA4 === $provider && null !== Identifiers::ga4( $target ) ) {
			return array( '_ga', '_ga_' . substr( $target, 2 ) );
		}

		if ( Provider::GADS === $provider && null !== Identifiers::gads( $target ) ) {
			return array( '_gcl_au', '_gcl_aw', '_gcl_dc' );
		}

		if ( Provider::ADSENSE === $provider && null !== Identifiers::adsense( $target ) ) {
			return array( '__gads', '__gpi', '__eoi' );
		}

		return array();
	}
}
