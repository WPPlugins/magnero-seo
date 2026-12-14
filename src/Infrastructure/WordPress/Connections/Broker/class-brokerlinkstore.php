<?php
/**
 * The Google connection of a person that is in progress: one short-lived record per WordPress user.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformCrypto;

/**
 * The "pending record" of the one-click connection (CONTRACT.md §1 to §6), kept in the user transient OwnedData::GOOGLE_CONNECT_TRANSIENT_PREFIX . {user id} (so it expires by itself, one connection per person, and a
 * second start replaces the first). It holds, and only holds: the WordPress user, an HMAC of that user's login session token (so another browser session of the same user cannot use it), the installation the attempt was
 * made for, the attempt id, the binding secret SEALED with the site's secret salt (PlatformCrypto::seal(), purpose "google-binding", bound to the installation id: the plain secret is never stored, and a database
 * copy without the salts of wp-config.php does not open it), the transaction id, the state, the masked account label and granted services the broker stated, the property listing for the picker and the time it stops
 * being valid. It holds no Google token (the plugin never has one), no password and no customer data, and it is dropped when the connection completes, is cancelled or ends in a refusal.
 *
 * Reading refuses (and drops) a record that is expired, that is not exactly this shape, that names another user than the transient it was found under or that was started in another login session. The storage, the
 * salt, the clock and the session are seams (closures): the defaults are the transient functions, wp_salt( 'auth' ) and time(); the constructor reads and writes nothing.
 *
 * @phpstan-type Record array{user: int, session: string, installation: string, attempt: string, sealed: string, tx: string|null, state: string, label: string|null, services: array{search_console: bool, analytics: bool}|null, properties: array{search_console: list<array<string, mixed>>, analytics: list<array<string, mixed>>}|null, suggested: array{search_console: string|null, analytics: string|null}|null, unavailable: array{search_console: string|null, analytics: string|null}|null, current: array{revision: int|null, search_console: string|null, analytics: string|null}|null, adsense: array{items: list<array{id: string, label: string}>, suggested: string|null, unavailable: string|null, current: string|null}|null, return: string, expires: int}
 */
final class BrokerLinkStore {

	/**
	 * Seconds a started connection stays valid (the broker's own transaction lives as long).
	 */
	public const START_TTL = 600;

	/**
	 * Seconds the choice of the properties stays open after the account is connected.
	 */
	public const PICK_TTL = 1800;

	public const STARTED   = 'started';
	public const READY     = 'ready';
	public const CONNECTED = 'connected';
	public const DENIED    = 'denied';
	public const EXPIRED   = 'expired';
	public const FAILED    = 'failed';

	/**
	 * Most properties of one service the record keeps for the picker (the matching ones come first).
	 */
	public const MAX_KEPT = 200;

	private const PURPOSE = 'google_binding';

	private const STATES = array( self::STARTED, self::READY, self::CONNECTED, self::DENIED, self::EXPIRED, self::FAILED );

	private const NO_ATTEMPT = '00000000-0000-4000-8000-000000000000';

	private const KEYS = array( 'user', 'session', 'installation', 'attempt', 'sealed', 'tx', 'state', 'label', 'services', 'properties', 'suggested', 'unavailable', 'current', 'adsense', 'return', 'expires' );

	/**
	 * The storage: function ( string $name ): mixed.
	 *
	 * @var Closure
	 */
	private Closure $get;

	/**
	 * The storage: function ( string $name, array $value, int $ttl ): bool.
	 *
	 * @var Closure
	 */
	private Closure $put;

	/**
	 * The storage: function ( string $name ): bool.
	 *
	 * @var Closure
	 */
	private Closure $drop;

	/**
	 * Creates the store; reads and writes nothing.
	 *
	 * @param Closure      $salt function (): string, the secret salt of the site.
	 * @param Closure|null $get  function ( string $name ): mixed; get_transient() when null.
	 * @param Closure|null $put  function ( string $name, array $value, int $ttl ): bool; set_transient() when null.
	 * @param Closure|null $drop function ( string $name ): bool; delete_transient() when null.
	 */
	public function __construct( private readonly Closure $salt, ?Closure $get = null, ?Closure $put = null, ?Closure $drop = null ) {
		$this->get  = $get ?? static fn ( string $name ): mixed => get_transient( $name );
		$this->put  = $put ?? static fn ( string $name, array $value, int $ttl ): bool => set_transient( $name, $value, $ttl );
		$this->drop = $drop ?? static fn ( string $name ): bool => delete_transient( $name );
	}

	/**
	 * Starts a connection: replaces whatever the user had with a record in the state STARTED. False when the secret cannot be sealed or the row cannot be written.
	 *
	 * @param int    $user         The WordPress user (positive).
	 * @param string $session      The login session token of that user now.
	 * @param string $installation The installation id the attempt is made for.
	 * @param string $attempt      The attempt id (a lowercase UUID).
	 * @param string $secret       The binding secret (base64url of 32 bytes); sealed before it is kept.
	 * @param string $screen       The return address that was sent to the broker.
	 * @param int    $now          Unix seconds.
	 */
	public function start( int $user, string $session, string $installation, string $attempt, #[\SensitiveParameter] string $secret, string $screen, int $now ): bool {
		if ( $user < 1 || '' === $session || strlen( $this->salt() ) < 16 ) {
			return false;
		}

		$sealed = PlatformCrypto::seal( $secret, self::PURPOSE, $this->salt(), self::instance( $installation ) );

		if ( null === $sealed ) {
			return false;
		}

		$record = array(
			'user'         => $user,
			'session'      => $this->session_hash( $session ),
			'installation' => $installation,
			'attempt'      => $attempt,
			'sealed'       => $sealed,
			'tx'           => null,
			'state'        => self::STARTED,
			'label'        => null,
			'services'     => null,
			'properties'   => null,
			'suggested'    => null,
			'unavailable'  => null,
			'current'      => null,
			'adsense'      => null,
			'return'       => $screen,
			'expires'      => $now + self::START_TTL,
		);

		return null !== self::checked( $record ) && $this->write( $user, $record, self::START_TTL );
	}

	/**
	 * Opens a record in the state CONNECTED without a secret or a transaction: the choice of properties of a site that is already connected (the "Change" of the card).
	 *
	 * @param int    $user         The WordPress user.
	 * @param string $session      The login session token of that user now.
	 * @param string $installation The installation id.
	 * @param int    $now          Unix seconds.
	 */
	public function picker( int $user, string $session, string $installation, int $now ): bool {
		if ( $user < 1 || '' === $session || strlen( $this->salt() ) < 16 ) {
			return false;
		}

		$record = array(
			'user'         => $user,
			'session'      => $this->session_hash( $session ),
			'installation' => $installation,
			'attempt'      => self::NO_ATTEMPT,
			'sealed'       => '',
			'tx'           => null,
			'state'        => self::CONNECTED,
			'label'        => null,
			'services'     => null,
			'properties'   => null,
			'suggested'    => null,
			'unavailable'  => null,
			'current'      => null,
			'adsense'      => null,
			'return'       => '',
			'expires'      => $now + self::PICK_TTL,
		);

		return null !== self::checked( $record ) && $this->write( $user, $record, self::PICK_TTL );
	}

	/**
	 * The record of a user, or null: none, expired, damaged, of another user or of another login session (a record that cannot be used is dropped).
	 *
	 * @param int    $user    The WordPress user.
	 * @param string $session The login session token of that user now.
	 * @param int    $now     Unix seconds.
	 * @return Record|null
	 */
	public function get( int $user, string $session, int $now ): ?array {
		if ( $user < 1 ) {
			return null;
		}

		$raw = ( $this->get )( $this->name( $user ) );

		if ( false === $raw || null === $raw ) {
			return null;
		}

		$record = self::checked( $raw );

		if ( null === $record || $record['user'] !== $user || $record['expires'] <= $now || '' === $session || ! hash_equals( $record['session'], $this->session_hash( $session ) ) ) {
			// A record of this name that cannot be used is of no use to anyone: it is dropped, so an old or foreign one never lingers.
			if ( null === $record || $record['user'] !== $user || $record['expires'] <= $now ) {
				$this->forget( $user );
			}

			return null;
		}

		return $record;
	}

	/**
	 * Changes members of the record (the member names of KEYS except user, session and installation) and extends its life to $ttl seconds from now.
	 *
	 * @param int                  $user    The WordPress user.
	 * @param string               $session The login session token of that user now.
	 * @param array<string, mixed> $changes The new members.
	 * @param int                  $now     Unix seconds.
	 * @param int                  $ttl     Seconds from now the record stays valid (at most PICK_TTL).
	 */
	public function change( int $user, string $session, array $changes, int $now, int $ttl ): bool {
		$record = $this->get( $user, $session, $now );

		if ( null === $record ) {
			return false;
		}

		$ttl    = max( 1, min( self::PICK_TTL, $ttl ) );
		$record = array_merge( $record, array_diff_key( $changes, array_flip( array( 'user', 'session', 'installation' ) ) ), array( 'expires' => $now + $ttl ) );

		return null !== self::checked( $record ) && $this->write( $user, $record, $ttl );
	}

	/**
	 * Opens the binding secret of a record; null when it was dropped (a record that is no longer STARTED or READY has none) or cannot be opened (another installation or other salts).
	 *
	 * @param array{installation: string, sealed: string} $record The record from get().
	 */
	public function secret( array $record ): ?string {
		if ( '' === $record['sealed'] ) {
			return null;
		}

		$plain = PlatformCrypto::open( $record['sealed'], self::PURPOSE, $this->salt(), self::instance( $record['installation'] ) );

		return null !== $plain && 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/D', $plain ) ? $plain : null;
	}

	/**
	 * The "instance" the sealing is bound to: PlatformCrypto wants 32 lowercase hexadecimal characters, so it is derived from the installation id (another installation opens nothing of this one).
	 *
	 * @param string $installation The installation id.
	 */
	private static function instance( string $installation ): string {
		return substr( hash( 'sha256', 'magneroseo-google-binding|' . $installation ), 0, 32 );
	}

	/**
	 * Drops the record of a user.
	 *
	 * @param int $user The WordPress user.
	 */
	public function forget( int $user ): void {
		if ( $user >= 1 ) {
			( $this->drop )( $this->name( $user ) );
		}
	}

	/**
	 * The transient name of a user.
	 *
	 * @param int $user The WordPress user.
	 */
	public function name( int $user ): string {
		return OwnedData::GOOGLE_CONNECT_TRANSIENT_PREFIX . $user;
	}

	/**
	 * The HMAC of a login session token (hexadecimal), so that the token itself is never stored.
	 *
	 * @param string $session The token.
	 */
	public function session_hash( #[\SensitiveParameter] string $session ): string {
		return hash_hmac( 'sha256', $session, 'magneroseo-google-session|' . $this->salt() );
	}

	/**
	 * Writes a record.
	 *
	 * @param int                  $user   The WordPress user.
	 * @param array<string, mixed> $record The record.
	 * @param int                  $ttl    Seconds the row lives.
	 */
	private function write( int $user, array $record, int $ttl ): bool {
		return $user >= 1 && true === ( $this->put )( $this->name( $user ), $record, $ttl );
	}

	/**
	 * The secret salt of the site.
	 */
	private function salt(): string {
		$salt = ( $this->salt )();

		return is_string( $salt ) ? $salt : '';
	}

	/**
	 * A stored value when it is exactly a record, else null. Every member is judged and none is repaired.
	 *
	 * @param mixed $raw The stored value.
	 * @return Record|null
	 */
	private static function checked( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! BrokerShape::has_exactly( $raw, self::KEYS ) ) {
			return null;
		}

		$services = $raw['services'];
		$props    = $raw['properties'];
		$picked   = $raw['suggested'];
		$gone     = $raw['unavailable'];
		$now      = $raw['current'];
		$reasons  = array( null, 'not_granted', 'google_error' );

		$valid = is_int( $raw['user'] ) && $raw['user'] >= 1
			&& is_string( $raw['session'] ) && 1 === preg_match( '/^[0-9a-f]{64}$/D', $raw['session'] )
			&& null !== BrokerShape::uuid( $raw['installation'] ) && null !== BrokerShape::uuid( $raw['attempt'] )
			&& is_string( $raw['sealed'] ) && strlen( $raw['sealed'] ) <= 400
			&& ( null === $raw['tx'] || null !== BrokerShape::uuid( $raw['tx'] ) )
			&& is_string( $raw['state'] ) && in_array( $raw['state'], self::STATES, true )
			&& ( null === $raw['label'] || ( is_string( $raw['label'] ) && null !== BrokerShape::text( $raw['label'], 254 ) ) )
			&& ( null === $services || ( BrokerShape::has_exactly( $services, array( 'search_console', 'analytics' ) ) && is_bool( $services['search_console'] ) && is_bool( $services['analytics'] ) ) )
			&& ( null === $props || ( BrokerShape::has_exactly( $props, array( 'search_console', 'analytics' ) ) && is_array( $props['search_console'] ) && is_array( $props['analytics'] ) && count( $props['search_console'] ) <= self::MAX_KEPT && count( $props['analytics'] ) <= self::MAX_KEPT ) )
			&& ( null === $picked || ( BrokerShape::has_exactly( $picked, array( 'search_console', 'analytics' ) ) && ( null === $picked['search_console'] || null !== BrokerShape::text( $picked['search_console'], 512 ) ) && ( null === $picked['analytics'] || null !== BrokerShape::text( $picked['analytics'], 512 ) ) ) )
			&& ( null === $gone || ( BrokerShape::has_exactly( $gone, array( 'search_console', 'analytics' ) ) && in_array( $gone['search_console'], $reasons, true ) && in_array( $gone['analytics'], $reasons, true ) ) )
			&& ( null === $now || ( BrokerShape::has_exactly( $now, array( 'revision', 'search_console', 'analytics' ) ) && ( null === $now['revision'] || null !== BrokerShape::positive( $now['revision'], BrokerStore::MAX_REVISION ) ) && ( null === $now['search_console'] || null !== BrokerShape::text( $now['search_console'], 512 ) ) && ( null === $now['analytics'] || null !== BrokerShape::text( $now['analytics'], 512 ) ) ) )
			&& self::adsense_ok( $raw['adsense'] )
			&& is_string( $raw['return'] ) && strlen( $raw['return'] ) <= BrokerLinkRequest::MAX_RETURN_URL
			&& is_int( $raw['expires'] ) && $raw['expires'] > 0;

		/**
		 * The proven record: every member was judged above.
		 *
		 * @var Record $raw
		 */
		return $valid ? $raw : null;
	}

	/**
	 * Whether the AdSense part of a record is what BrokerLinkReader makes of a listing: null (the connection does not hold the AdSense permission, or nothing is listed yet), or the accounts (at most MAX_KEPT, each an AdSense
	 * account name once with a clean label), the suggested and the saved account (a name or null) and why the list is empty (null, "not_granted" or "google_error").
	 *
	 * @param mixed $part The stored member.
	 */
	private static function adsense_ok( mixed $part ): bool {
		if ( null === $part ) {
			return true;
		}

		if ( ! BrokerShape::has_exactly( $part, array( 'items', 'suggested', 'unavailable', 'current' ) ) || ! is_array( $part['items'] ) || ! array_is_list( $part['items'] ) || count( $part['items'] ) > self::MAX_KEPT
			|| ! in_array( $part['unavailable'], array( null, 'not_granted', 'google_error' ), true ) ) {
			return false;
		}

		foreach ( array( $part['suggested'], $part['current'] ) as $id ) {
			if ( null !== $id && ( ! is_string( $id ) || 1 !== preg_match( BrokerAdsenseReader::ACCOUNT, $id ) ) ) {
				return false;
			}
		}

		$seen = array();

		foreach ( $part['items'] as $item ) {
			if ( ! BrokerShape::has_exactly( $item, array( 'id', 'label' ) ) || ! is_string( $item['id'] ) || 1 !== preg_match( BrokerAdsenseReader::ACCOUNT, $item['id'] ) || isset( $seen[ $item['id'] ] )
				|| ! is_string( $item['label'] ) || null === BrokerShape::text( $item['label'], 512, true ) ) {
				return false;
			}

			$seen[ $item['id'] ] = true;
		}

		return true;
	}
}
