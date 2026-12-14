<?php
/**
 * The stored state of the platform connection: one bounded, strictly versioned, non-autoloaded option written by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Platform;

use MagneroSEO\Infrastructure\WordPress\Access\DocumentStore;
use MagneroSEO\Infrastructure\WordPress\Access\JsonDocument;

/**
 * One document in the option OPTION (never autoloaded, at most JsonDocument::MAX_BYTES), written like the other documents of the plugin: from a fresh read, replacing the
 * row only while it still holds the bytes that were read. It is read on the setup screens, in one cron event, on the one pairing proof request and when an administrator
 * acts, never while a page is served to a visitor.
 *
 * Version 1, every member always present (a missing or additional member, a wrong type or an out-of-range value makes the whole document UNREADABLE; nothing is repaired):
 *
 *   v         1
 *   instance  32 hex digits or null (made once, on the first explicit connect)
 *   site      canonical site address the connection is bound to, or null
 *   product   product slug or null
 *   key       null or {public: base64url 32 bytes, sealed: sealed private key}
 *   pairing   null or {id, challenge, user_code, portal_url, expires_at, interval, next_poll_at, created_at, by, sealed_secret}
 *   grant     null or {installation_id, token, license_id, plan, issued_at, expires_at, sites, used, verified_at}
 *   renew     {next_at, failures, lock, lock_until, last}
 *   denied    '' or a reason code, and denied_at (0 when none)
 *
 * The private key and the polling secret are sealed (PlatformCrypto) with a key made from the salts of the site and the installation id, so a copy of the row
 * on another site, or after the salts changed, can never be opened: the state is then reported as unreadable and only an explicit reset replaces it. The signed
 * grant is kept raw (it holds no secret; it is verified again every time it is used). Nothing here is written for a visitor.
 */
final class PlatformState {

	public const OPTION = 'magneroseo_platform';

	public const VERSION = 1;

	public const SAVED      = 'saved';
	public const STALE      = 'stale';
	public const FAILED     = 'failed';
	public const ABSENT     = 'absent';
	public const READ       = 'read';
	public const UNREADABLE = 'unreadable';

	private const HEX32 = '/^[0-9a-f]{32}$/D';
	private const UUID  = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
	private const CODE  = '/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/D';
	private const ID    = '/^[A-Za-z0-9._:-]{1,64}$/D';

	/**
	 * The storage.
	 *
	 * @var DocumentStore
	 */
	private DocumentStore $storage;

	/**
	 * Creates the store.
	 *
	 * @param DocumentStore|null $document The storage; the option when null.
	 */
	public function __construct( ?DocumentStore $document = null ) {
		$this->storage = $document ?? new JsonDocument( self::OPTION );
	}

	/**
	 * The document of a connection that was never started or was reset.
	 *
	 * @return array<string, mixed>
	 */
	public static function blank(): array {
		return array(
			'v'         => self::VERSION,
			'instance'  => null,
			'site'      => null,
			'product'   => null,
			'key'       => null,
			'pairing'   => null,
			'grant'     => null,
			'renew'     => array(
				'next_at'    => 0,
				'failures'   => 0,
				'lock'       => '',
				'lock_until' => 0,
				'last'       => '',
			),
			'denied'    => '',
			'denied_at' => 0,
		);
	}

	/**
	 * What is stored, read from the row itself.
	 *
	 * @return array{state: string, doc: array<string, mixed>, raw: string|null} state is ABSENT (nothing stored: doc is blank), READ or UNREADABLE (doc is blank, raw is the stored text).
	 */
	public function read(): array {
		$read = $this->storage->fresh();

		if ( JsonDocument::ABSENT === $read['status'] ) {
			return array(
				'state' => self::ABSENT,
				'doc'   => self::blank(),
				'raw'   => null,
			);
		}

		$doc = JsonDocument::PRESENT === $read['status'] ? self::valid( $read['document'] ) : null;

		if ( null === $doc ) {
			return array(
				'state' => self::UNREADABLE,
				'doc'   => self::blank(),
				'raw'   => $read['raw'],
			);
		}

		return array(
			'state' => self::READ,
			'doc'   => $doc,
			'raw'   => $read['raw'],
		);
	}

	/**
	 * Writes a document, based on the raw text read() gave.
	 *
	 * @param array<string, mixed> $doc The document.
	 * @param string|null          $raw The raw text read() gave; null when nothing was stored.
	 * @return string SAVED, STALE or FAILED.
	 */
	public function write( array $doc, ?string $raw ): string {
		if ( null === self::valid( $doc ) ) {
			return self::FAILED;
		}

		return match ( $this->storage->write( $doc, $raw ) ) {
			JsonDocument::SAVED => self::SAVED,
			JsonDocument::STALE => self::STALE,
			default => self::FAILED,
		};
	}

	/**
	 * The raw text a document is stored as (to base a second write on the first without another read); null when it cannot be written.
	 *
	 * @param array<string, mixed> $doc The document.
	 */
	public static function raw_of( array $doc ): ?string {
		return JsonDocument::encode( $doc );
	}

	/**
	 * A document that is exactly version 1, or null.
	 *
	 * @param mixed $doc Whatever was stored.
	 * @return array<string, mixed>|null
	 */
	public static function valid( mixed $doc ): ?array {
		if ( ! is_array( $doc ) || array_keys( $doc ) !== array_keys( self::blank() ) || self::VERSION !== $doc['v'] ) {
			return null;
		}

		$instance = $doc['instance'];
		$site     = $doc['site'];
		$product  = $doc['product'];

		if ( ( null !== $instance && ( ! is_string( $instance ) || 1 !== preg_match( self::HEX32, $instance ) ) )
			|| ( null !== $site && ( ! is_string( $site ) || '' === $site || strlen( $site ) > PlatformSite::MAX_LENGTH ) )
			|| ( null !== $product && ( ! is_string( $product ) || 1 !== preg_match( self::ID, $product ) ) )
			|| ! self::key_valid( $doc['key'] ) || ! self::pairing_valid( $doc['pairing'] ) || ! self::grant_valid( $doc['grant'] ) || ! self::renew_valid( $doc['renew'] )
			|| ! is_string( $doc['denied'] ) || 1 !== preg_match( '/^[a-z_]{0,32}$/D', $doc['denied'] ) || ! self::time( $doc['denied_at'] ) ) {
			return null;
		}

		// A key, a pairing or a grant only exists on an installation that has an id, a site and a product.
		if ( ( null !== $doc['key'] || null !== $doc['pairing'] || null !== $doc['grant'] ) && ( null === $instance || null === $site || null === $product ) ) {
			return null;
		}

		if ( ( null !== $doc['pairing'] || null !== $doc['grant'] ) && null === $doc['key'] ) {
			return null;
		}

		return $doc;
	}

	/**
	 * Whether a value is a timestamp of this state.
	 *
	 * @param mixed $value The value.
	 */
	private static function time( mixed $value ): bool {
		return is_int( $value ) && $value >= 0 && $value <= 4102444800;
	}

	/**
	 * Whether the key member is well formed.
	 *
	 * @param mixed $key The member.
	 */
	private static function key_valid( mixed $key ): bool {
		return null === $key || ( is_array( $key ) && array( 'public', 'sealed' ) === array_keys( $key )
			&& is_string( $key['public'] ) && null !== PlatformCrypto::decode_exact( $key['public'], 32 )
			&& is_string( $key['sealed'] ) && 1 === preg_match( '/^[A-Za-z0-9_-]{40,200}$/D', $key['sealed'] ) );
	}

	/**
	 * Whether the pairing member is well formed.
	 *
	 * @param mixed $pairing The member.
	 */
	private static function pairing_valid( mixed $pairing ): bool {
		if ( null === $pairing ) {
			return true;
		}

		return is_array( $pairing ) && array( 'id', 'challenge', 'user_code', 'portal_url', 'expires_at', 'interval', 'next_poll_at', 'created_at', 'by', 'sealed_secret' ) === array_keys( $pairing )
			&& is_string( $pairing['id'] ) && 1 === preg_match( self::UUID, $pairing['id'] )
			&& is_string( $pairing['challenge'] ) && null !== PlatformCrypto::decode_exact( $pairing['challenge'], 32 )
			&& is_string( $pairing['user_code'] ) && 1 === preg_match( self::CODE, $pairing['user_code'] )
			&& is_string( $pairing['portal_url'] ) && '' !== $pairing['portal_url'] && strlen( $pairing['portal_url'] ) <= 512
			&& self::time( $pairing['expires_at'] ) && self::time( $pairing['next_poll_at'] ) && self::time( $pairing['created_at'] )
			&& is_int( $pairing['interval'] ) && $pairing['interval'] >= 1 && $pairing['interval'] <= 60
			&& is_int( $pairing['by'] ) && $pairing['by'] >= 0
			&& is_string( $pairing['sealed_secret'] ) && 1 === preg_match( '/^[A-Za-z0-9_-]{40,200}$/D', $pairing['sealed_secret'] );
	}

	/**
	 * Whether the grant member is well formed (the token itself is judged by the verifier whenever it is used).
	 *
	 * @param mixed $grant The member.
	 */
	private static function grant_valid( mixed $grant ): bool {
		if ( null === $grant ) {
			return true;
		}

		return is_array( $grant ) && array( 'installation_id', 'token', 'license_id', 'plan', 'issued_at', 'expires_at', 'sites', 'used', 'verified_at' ) === array_keys( $grant )
			&& is_string( $grant['installation_id'] ) && 1 === preg_match( self::UUID, $grant['installation_id'] )
			&& is_string( $grant['token'] ) && strlen( $grant['token'] ) <= 4096 && 1 === preg_match( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $grant['token'] )
			&& is_string( $grant['license_id'] ) && 1 === preg_match( self::ID, $grant['license_id'] )
			&& is_string( $grant['plan'] ) && 1 === preg_match( self::ID, $grant['plan'] )
			&& self::time( $grant['issued_at'] ) && self::time( $grant['expires_at'] ) && self::time( $grant['verified_at'] ) && $grant['expires_at'] > $grant['issued_at']
			&& is_int( $grant['sites'] ) && $grant['sites'] >= 1 && $grant['sites'] <= 2147483647
			&& is_int( $grant['used'] ) && $grant['used'] >= 0 && $grant['used'] <= $grant['sites'];
	}

	/**
	 * Whether the renewal member is well formed.
	 *
	 * @param mixed $renew The member.
	 */
	private static function renew_valid( mixed $renew ): bool {
		return is_array( $renew ) && array( 'next_at', 'failures', 'lock', 'lock_until', 'last' ) === array_keys( $renew )
			&& self::time( $renew['next_at'] ) && is_int( $renew['failures'] ) && $renew['failures'] >= 0 && $renew['failures'] <= 1000
			&& is_string( $renew['lock'] ) && 1 === preg_match( '/^(?:[0-9a-f]{32})?$/D', $renew['lock'] ) && self::time( $renew['lock_until'] )
			&& is_string( $renew['last'] ) && 1 === preg_match( '/^[a-z_]{0,32}$/D', $renew['last'] );
	}
}
