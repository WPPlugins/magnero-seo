<?php
/**
 * The Google services the product can connect to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * The catalogue of the two Google services, as plain data: the id, the one read-only scope each asks for (the narrowest that lets it read a
 * report, never a write scope, never an account scope), how long a report stays fresh and the shape of a property id. Every service is
 * authorized on its own, so connecting Search Console never grants Analytics and the other way round.
 */
final class Service {

	/**
	 * The Search Console search analytics.
	 */
	public const SEARCH_CONSOLE = 'search_console';

	/**
	 * The Google Analytics 4 Data API.
	 */
	public const GA4 = 'ga4';

	/**
	 * The scope, the seconds a report stays fresh and the pattern of a property id of each service.
	 */
	private const DEFINITIONS = array(
		self::SEARCH_CONSOLE => array(
			'scope'    => 'https://www.googleapis.com/auth/webmasters.readonly',
			'ttl'      => 21600,
			'property' => '#^(?:sc-domain:[A-Za-z0-9.-]{1,253}|https?://[A-Za-z0-9.-]{1,253}(?::[0-9]{1,5})?/[^\s<>"\x00-\x1f\x7f]{0,400})$#D',
		),
		self::GA4            => array(
			'scope'    => 'https://www.googleapis.com/auth/analytics.readonly',
			'ttl'      => 3600,
			'property' => '#^properties/[0-9]{1,20}$#D',
		),
	);

	/**
	 * The ids of the services.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array( self::SEARCH_CONSOLE, self::GA4 );
	}

	/**
	 * Whether the id names a service.
	 *
	 * @param string $id The service id.
	 */
	public static function is_known( string $id ): bool {
		return isset( self::DEFINITIONS[ $id ] );
	}

	/**
	 * The one scope the service asks for; an empty text for an unknown id.
	 *
	 * @param string $id The service id.
	 */
	public static function scope( string $id ): string {
		return self::DEFINITIONS[ $id ]['scope'] ?? '';
	}

	/**
	 * Seconds a stored report of the service stays fresh; 0 for an unknown id.
	 *
	 * @param string $id The service id.
	 */
	public static function ttl( string $id ): int {
		return self::DEFINITIONS[ $id ]['ttl'] ?? 0;
	}

	/**
	 * Whether a text has the shape of a property id of the service.
	 *
	 * @param string $id       The service id.
	 * @param string $property The property id.
	 */
	public static function is_property( string $id, string $property ): bool {
		return isset( self::DEFINITIONS[ $id ] ) && 1 === preg_match( self::DEFINITIONS[ $id ]['property'], $property );
	}
}
