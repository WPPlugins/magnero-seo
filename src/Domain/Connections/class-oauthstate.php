<?php
/**
 * The state of a consent in progress.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * The anti-forgery state of the Google consent flow. The random state travels only in the address the browser is sent to and back; the site keeps
 * its SHA-256 only, with the person it was issued to, the site, the service, the callback address of the request and the time it stops being
 * valid. It can be used once (the caller removes the record in the same compare-and-swap that accepts it), by the same person on the same site,
 * for the same service, within ten minutes. One consent is in progress per site: starting another replaces the record, so the older state no
 * longer opens anything.
 *
 * The record may also say where the person started the consent (its origin): one word of a closed list, written by the site when the consent is started
 * and read back only from the record the callback consumed. The callback address itself is the same for every origin and carries no return address. A
 * consent started on the Connections screen writes no origin, so its record is exactly what it always was.
 */
final class OAuthState {

	/**
	 * Seconds a consent in progress stays valid.
	 */
	public const TTL = 600;

	/**
	 * The origin of a consent started on the Connections screen (the record carries no origin word).
	 */
	public const ORIGIN_CONNECTIONS = 'connections';

	/**
	 * The origin of a consent started on the Google step of the setup wizard.
	 */
	public const ORIGIN_SETUP = 'setup';

	/**
	 * Why a callback is refused: no consent is in progress.
	 */
	public const NONE = 'none';

	/**
	 * Why a callback is refused: it came too late.
	 */
	public const EXPIRED = 'expired';

	/**
	 * Why a callback is refused: it came from another person.
	 */
	public const USER = 'user';

	/**
	 * Why a callback is refused: it came to another site of the network.
	 */
	public const SITE = 'site';

	/**
	 * Why a callback is refused: the state is not the one that was issued.
	 */
	public const MISMATCH = 'mismatch';

	/**
	 * Whether a text has the shape of a state (48 lowercase hexadecimal characters).
	 *
	 * @param string $state The text.
	 */
	public static function is_state( string $state ): bool {
		return 1 === preg_match( '/^[0-9a-f]{48}$/D', $state );
	}

	/**
	 * Whether a text is a callback address Google accepts: https, or http on localhost.
	 *
	 * @param string $redirect The address.
	 */
	public static function is_redirect( string $redirect ): bool {
		return 1 === preg_match( '#^(?:https://[a-z0-9.-]{1,253}|http://localhost)(?::[0-9]{1,5})?/[\x21-\x7e]{0,300}$#D', $redirect );
	}

	/**
	 * Whether a word is an origin of the closed list.
	 *
	 * @param string $origin The word.
	 */
	public static function is_origin( string $origin ): bool {
		return in_array( $origin, array( self::ORIGIN_CONNECTIONS, self::ORIGIN_SETUP ), true );
	}

	/**
	 * The origin of a record: the word it carries, or the Connections screen for a record without one.
	 *
	 * @param array{state: string, user: int, site: int, service: string, redirect: string, expires: int, origin?: string} $pending The record.
	 */
	public static function origin_of( array $pending ): string {
		return $pending['origin'] ?? self::ORIGIN_CONNECTIONS;
	}

	/**
	 * The record of a consent that is started now.
	 *
	 * @param string $service  The service id.
	 * @param int    $user     The ID of the person.
	 * @param int    $site     The ID of the site.
	 * @param string $redirect The callback address of this request.
	 * @param int    $now      The time.
	 * @param string $state    The random state that goes to the browser.
	 * @param string $origin   Where the consent was started (an origin of the closed list); the Connections screen writes no origin word.
	 * @return array{state: string, user: int, site: int, service: string, redirect: string, expires: int, origin?: string}
	 */
	public static function issue( string $service, int $user, int $site, string $redirect, int $now, #[\SensitiveParameter] string $state, string $origin = self::ORIGIN_CONNECTIONS ): array {
		$record = array(
			'state'    => hash( 'sha256', $state ),
			'user'     => $user,
			'site'     => $site,
			'service'  => $service,
			'redirect' => $redirect,
			'expires'  => $now + self::TTL,
		);

		if ( self::ORIGIN_SETUP === $origin ) {
			$record['origin'] = self::ORIGIN_SETUP;
		}

		return $record;
	}

	/**
	 * Judges a callback against the record.
	 *
	 * @param array{state: string, user: int, site: int, service: string, redirect: string, expires: int, origin?: string}|null $pending The stored record, null for none.
	 * @param string                                                                                                            $state   The state the callback carries.
	 * @param int                                                                                                               $user    The person who comes back.
	 * @param int                                                                                                               $site    The site the callback came to.
	 * @param int                                                                                                               $now     The time.
	 * @return string An empty text when the callback is the one that was issued, otherwise NONE, EXPIRED, USER, SITE or MISMATCH.
	 */
	public static function verify( ?array $pending, #[\SensitiveParameter] string $state, int $user, int $site, int $now ): string {
		if ( null === $pending ) {
			return self::NONE;
		}

		// The state is compared first and in constant time, so no other reason is told to somebody who does not hold it.
		if ( ! self::is_state( $state ) || ! hash_equals( $pending['state'], hash( 'sha256', $state ) ) ) {
			return self::MISMATCH;
		}

		return match ( true ) {
			$pending['expires'] <= $now => self::EXPIRED,
			$pending['user'] !== $user => self::USER,
			$pending['site'] !== $site => self::SITE,
			default => '',
		};
	}

	/**
	 * Reads a stored record; null when it is not exactly what issue() writes (without an origin word, or with the one origin word that is ever written).
	 *
	 * @param array<array-key, mixed> $record The decoded record.
	 * @return array{state: string, user: int, site: int, service: string, redirect: string, expires: int, origin?: string}|null
	 */
	public static function read( array $record ): ?array {
		$keys  = array( 'state', 'user', 'site', 'service', 'redirect', 'expires' );
		$setup = array_keys( $record ) === array( ...$keys, 'origin' ) && self::ORIGIN_SETUP === $record['origin'];

		if ( ! $setup && array_keys( $record ) !== $keys ) {
			return null;
		}

		$valid = is_string( $record['state'] ) && 1 === preg_match( '/^[0-9a-f]{64}$/D', $record['state'] )
			&& is_int( $record['user'] ) && $record['user'] > 0
			&& is_int( $record['site'] ) && $record['site'] > 0
			&& is_string( $record['service'] ) && Service::is_known( $record['service'] )
			&& is_string( $record['redirect'] ) && self::is_redirect( $record['redirect'] )
			&& is_int( $record['expires'] ) && $record['expires'] > 0;

		if ( ! $valid ) {
			return null;
		}

		$read = array(
			'state'    => (string) $record['state'],
			'user'     => (int) $record['user'],
			'site'     => (int) $record['site'],
			'service'  => (string) $record['service'],
			'redirect' => (string) $record['redirect'],
			'expires'  => (int) $record['expires'],
		);

		if ( $setup ) {
			$read['origin'] = self::ORIGIN_SETUP;
		}

		return $read;
	}
}
