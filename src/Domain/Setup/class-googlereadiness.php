<?php
/**
 * How far Search Console and Google Analytics are from working, as the setup guide shows it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Setup;

use MagneroSEO\Domain\Connections\Config;
use MagneroSEO\Domain\Connections\Service;
use MagneroSEO\Domain\Connections\Vault;

/**
 * Turns what the connection management shows (ConnectionManagement::snapshot(), with no secret in it) into one state per Google service, for the setup guide.
 * Pure: the snapshot is handed in, nothing is read, written or sent, and no consent is started here.
 *
 * The states, in the order a site goes through them:
 *  - UNKNOWN: the state could not be read (no snapshot, the settings of the connections are unreadable or the stored module switch is). Never shown as connected.
 *  - OFF: the connections module is switched off.
 *  - ATTENTION: the secret store does not open, or the stored token does not belong to the stored connection.
 *  - SETUP: the OAuth client is not complete (no client ID, no stored secret for it, or a callback address Google would not accept): the owner must set it up.
 *  - CONSENT: the client is ready and the service was never authorized: only the owner's own consent on Google is missing.
 *  - RECONNECT: the service was authorized once and Google must be asked again.
 *  - CONNECTED: the stored connection is authorized and its token is paired with it. Only this state says "connected"; anything that is not proven is one of the others.
 *
 * "property" says whether a connected service has a property chosen; it is false for every other state.
 */
final class GoogleReadiness {

	public const UNKNOWN   = 'unknown';
	public const OFF       = 'off';
	public const ATTENTION = 'attention';
	public const SETUP     = 'setup_needed';
	public const CONSENT   = 'needs_consent';
	public const RECONNECT = 'reconnect';
	public const CONNECTED = 'connected';

	/**
	 * The state of each Google service.
	 *
	 * @param array<string, mixed>|null $snapshot What ConnectionManagement::snapshot() gave; null when it gave nothing (no permission, no service).
	 * @return array<string, array{state: string, property: bool}> By service id, in the order of Service::ids().
	 */
	public static function of( ?array $snapshot ): array {
		$states = array();

		foreach ( Service::ids() as $service ) {
			$state = self::state( $snapshot, $service );
			$slot  = is_array( $snapshot['services'][ $service ] ?? null ) ? $snapshot['services'][ $service ] : array();

			$states[ $service ] = array(
				'state'    => $state,
				'property' => self::CONNECTED === $state && is_array( $slot['property'] ?? null ),
			);
		}

		return $states;
	}

	/**
	 * Whether the owner can go on from the setup guide to the consent of the service: the client is ready and only the consent (a first one or a new one) is missing.
	 *
	 * @param string $state A state of of().
	 */
	public static function can_consent( string $state ): bool {
		return self::CONSENT === $state || self::RECONNECT === $state;
	}

	/**
	 * The state of one service.
	 *
	 * @param array<string, mixed>|null $snapshot The snapshot of the connections.
	 * @param string                    $service  The service id.
	 */
	private static function state( ?array $snapshot, string $service ): string {
		// "unreadable" is the word of ConfigStore::UNREADABLE; the Domain names it as data and does not reach into the store.
		if ( null === $snapshot || 'unreadable' === ( $snapshot['state'] ?? 'unreadable' ) || true !== ( $snapshot['prefs_readable'] ?? false ) ) {
			return self::UNKNOWN;
		}

		if ( true !== ( $snapshot['enabled'] ?? false ) ) {
			return self::OFF;
		}

		$vault = is_array( $snapshot['vault'] ?? null ) ? ( $snapshot['vault']['state'] ?? '' ) : '';

		if ( ! in_array( $vault, array( Vault::EMPTY, Vault::OPEN ), true ) ) {
			return self::ATTENTION;
		}

		$slot   = $snapshot['services'][ $service ] ?? null;
		$client = is_string( $snapshot['client_id'] ?? null ) && '' !== $snapshot['client_id'] && true === ( $snapshot['secret_stored'] ?? false ) && true === ( $snapshot['callback_ok'] ?? false );

		if ( ! is_array( $slot ) ) {
			return $client ? self::CONSENT : self::SETUP;
		}

		if ( false === ( $slot['paired'] ?? null ) ) {
			return self::ATTENTION;
		}

		if ( Config::CONNECTED === ( $slot['status'] ?? '' ) && true === ( $slot['paired'] ?? null ) ) {
			return self::CONNECTED;
		}

		if ( ! $client ) {
			return self::SETUP;
		}

		return Config::CONNECTED === ( $slot['status'] ?? '' ) ? self::ATTENTION : self::RECONNECT;
	}
}
