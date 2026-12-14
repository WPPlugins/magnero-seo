<?php
/**
 * The two providers of the central Google broker and their local service ids.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use MagneroSEO\Domain\Connections\Service;

/**
 * The broker speaks "gsc" and "ga4" in its paths, bodies and answers; the product speaks "search_console" and "ga4". The mapping is explicit and closed: a local service id is never
 * sent to the broker as it is, and a broker provider is never stored as a local service id. Anything else is not a provider (null), never a guess.
 */
final class BrokerProvider {

	/**
	 * Search Console.
	 */
	public const GSC = 'gsc';

	/**
	 * Google Analytics 4.
	 */
	public const GA4 = 'ga4';

	/**
	 * The local service id of each provider.
	 */
	private const SERVICES = array(
		self::GSC => Service::SEARCH_CONSOLE,
		self::GA4 => Service::GA4,
	);

	/**
	 * The providers, in the order the broker lists them.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array( self::GSC, self::GA4 );
	}

	/**
	 * Whether a text is a provider of the broker.
	 *
	 * @param mixed $provider The value.
	 */
	public static function is_known( mixed $provider ): bool {
		return is_string( $provider ) && isset( self::SERVICES[ $provider ] );
	}

	/**
	 * The provider of a local service id: "search_console" is "gsc" and "ga4" is "ga4".
	 *
	 * @param string $service The local service id.
	 */
	public static function from_service( string $service ): ?string {
		$provider = array_search( $service, self::SERVICES, true );

		return is_string( $provider ) ? $provider : null;
	}

	/**
	 * The local service id of a provider; null for anything that is not one.
	 *
	 * @param string $provider The provider.
	 */
	public static function service( string $provider ): ?string {
		return self::SERVICES[ $provider ] ?? null;
	}

	/**
	 * Whether a text has the shape of a property of the provider (the shape the product already accepts for the same service).
	 *
	 * @param string $provider The provider.
	 * @param string $property The property id.
	 */
	public static function is_property( string $provider, string $property ): bool {
		$service = self::service( $provider );

		return null !== $service && Service::is_property( $service, $property );
	}
}
