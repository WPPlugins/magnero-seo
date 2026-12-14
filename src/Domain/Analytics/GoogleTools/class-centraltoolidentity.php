<?php
/**
 * The identity a central Google tool job (URL Inspection, keyword watch) was made under: the whole central binding plus the saved state it was read from.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

use MagneroSEO\Domain\Connections\Service;

/**
 * Pure strict validators and the canonical shape of the "ident" of a job whose backend is the central Google broker. It holds no WordPress or Infrastructure class (the caller hands in plain arrays: the
 * BrokerBinding::to_array() of the pinned binding and the three numbers of the saved state) and no secret: the key is present only as the fingerprint of its public half. Nothing is coerced, trimmed,
 * lower-cased, defaulted or cut: a value that is not exactly canonical is no identity (null / false), and the queue then refuses the document.
 *
 * The array is exactly these members in this order (the queue compares two identities as whole arrays, so the order is part of the identity):
 *
 *   backend ("central"), api_origin, blog_id, site_url, installation_id, key_fingerprint, provider ("gsc": the tools always read the Search Console mapping), mapping_id, connection_id, connection_revision,
 *   property, account_id, product_id          the BrokerBinding::to_array() members, in its own order;
 *   store_epoch, store_revision, pin_revision  the epoch (16 lowercase hexadecimal characters) and the revision of the saved broker state the binding was read from, and the revision of its saved pin
 *                                              (1 to the store revision): a state that was deleted, made again, re-paired or synchronized is another identity.
 *
 * A direct job keeps its old identity array (service, site, client, authorization, scope, property, key) unchanged; it is never squeezed into this one and this one is never squeezed into it. The two are told
 * apart by the member "backend", which a direct identity does not have. An identity is for inspection and watchlist jobs only: PageSpeed has its own key and stays direct.
 *
 * Bounds (the aggregate byte bound of the queue document is computed from them, see Limits::QUEUE_BYTES): api_origin 267 bytes, site_url 2048 bytes (printable ASCII), property 668 bytes, every other member a
 * fixed-size UUID, digest, word or whole number. A canonical identity is at most about 6,600 bytes of JSON.
 */
final class CentralToolIdentity {

	/**
	 * The backend member of every central identity.
	 */
	public const BACKEND = 'central';

	/**
	 * The one provider of the tools.
	 */
	public const PROVIDER = 'gsc';

	/**
	 * Most bytes of the canonical site address (the one bound of the platform site).
	 */
	public const MAX_SITE_URL = 2048;

	private const KEYS = array(
		'backend',
		'api_origin',
		'blog_id',
		'site_url',
		'installation_id',
		'key_fingerprint',
		'provider',
		'mapping_id',
		'connection_id',
		'connection_revision',
		'property',
		'account_id',
		'product_id',
		'store_epoch',
		'store_revision',
		'pin_revision',
	);

	private const BINDING_KEYS = array( 'backend', 'api_origin', 'blog_id', 'site_url', 'installation_id', 'key_fingerprint', 'provider', 'mapping_id', 'connection_id', 'connection_revision', 'property', 'account_id', 'product_id' );
	private const UUID         = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
	private const ORIGIN       = '#^(https?)://([a-z0-9.-]+)(?::([1-9][0-9]{0,4}))?$#D';
	private const SITE         = '#^(https?)://([a-z0-9.-]+|\[[0-9a-f:]+\])(?::([1-9][0-9]{0,4}))?((?:/[A-Za-z0-9._~%-]+)*)$#D';
	private const MAX_ORIGIN   = 267;
	private const MAX_WHOLE    = 2147483647;

	/**
	 * Whether a stored identity says it is a central one (it has the member "backend"). A marked value that is not a valid identity is invalid, never read as a direct one.
	 *
	 * @param mixed $value The stored identity.
	 */
	public static function is_marked( mixed $value ): bool {
		return is_array( $value ) && array_key_exists( 'backend', $value );
	}

	/**
	 * Whether a text is a lowercase UUID.
	 *
	 * @param mixed $value The value.
	 */
	public static function is_uuid( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::UUID, $value );
	}

	/**
	 * The canonical identity of a binding and the saved state it was read from; null when anything is not exactly canonical.
	 *
	 * @param array<array-key, mixed> $binding      The BrokerBinding::to_array() of the pinned Search Console binding (exactly its thirteen members, in its order).
	 * @param string                  $epoch        The epoch of the saved broker state (BrokerStore::scope()).
	 * @param int                     $revision     The revision of the saved broker state.
	 * @param int                     $pin_revision The revision of its saved pin.
	 * @return array<string, mixed>|null
	 */
	public static function of( array $binding, string $epoch, int $revision, int $pin_revision ): ?array {
		if ( array_keys( $binding ) !== self::BINDING_KEYS ) {
			return null;
		}

		return self::from_array(
			$binding + array(
				'store_epoch'    => $epoch,
				'store_revision' => $revision,
				'pin_revision'   => $pin_revision,
			)
		);
	}

	/**
	 * Reads an identity strictly: exactly the sixteen members in order, each canonical; the value that is returned is the very value that was given.
	 *
	 * @param mixed $value The value.
	 * @return array<string, mixed>|null
	 */
	public static function from_array( mixed $value ): ?array {
		if ( ! Shape::exact( $value, self::KEYS ) || self::BACKEND !== $value['backend'] || self::PROVIDER !== $value['provider'] ) {
			return null;
		}

		$valid = self::origin_ok( $value['api_origin'] )
			&& Shape::whole( $value['blog_id'], 1, self::MAX_WHOLE )
			&& self::site_ok( $value['site_url'] )
			&& self::is_uuid( $value['installation_id'] ) && Shape::hex( $value['key_fingerprint'], 64 )
			&& self::is_uuid( $value['mapping_id'] ) && self::is_uuid( $value['connection_id'] ) && Shape::whole( $value['connection_revision'], 1, self::MAX_WHOLE )
			&& is_string( $value['property'] ) && Service::is_property( Service::SEARCH_CONSOLE, $value['property'] )
			&& self::is_uuid( $value['account_id'] ) && self::is_uuid( $value['product_id'] )
			&& Shape::hex( $value['store_epoch'], 16 ) && Shape::whole( $value['store_revision'], 1, self::MAX_WHOLE )
			&& Shape::whole( $value['pin_revision'], 1, self::MAX_WHOLE ) && $value['pin_revision'] <= $value['store_revision'];

		return $valid ? $value : null;
	}

	/**
	 * Whether a text is a bare API origin in the structural form the platform configuration keeps: http or https, a host of valid lowercase DNS labels of at most 253 bytes (origin_host_ok(): the configuration's own
	 * rule, not the stricter site rule), an optional explicit port of 1 to 65535, and nothing else (no path, query, fragment or credentials). This is a shape check that mirrors the configuration's rules without
	 * depending on it; it is not proof that the origin is the configured one (the runner compares the whole identity with the live binding), and the local exception (http, a single label, digits and dots, any port)
	 * stays acceptable because the domain cannot know the environment.
	 *
	 * @param mixed $value The value.
	 */
	private static function origin_ok( mixed $value ): bool {
		return is_string( $value ) && strlen( $value ) <= self::MAX_ORIGIN && 1 === preg_match( self::ORIGIN, $value, $part )
			&& self::origin_host_ok( $part[2] ) && ( '' === ( $part[3] ?? '' ) || (int) $part[3] <= 65535 );
	}

	/**
	 * The structural rule of the host of a configured API origin (PlatformConfig::url()): at most 253 bytes and valid lowercase DNS labels, and nothing more. The configuration also accepts, when its local exception is
	 * on, a label that is all digits at the end and a host of digits and dots without IPv4 validation (for example http://api.123:8080), and refuses them otherwise; the domain cannot know the environment, so
	 * the stricter non-local rule (at least two labels, last not all digits) is not applied here. This is a shape check, not proof of the configured origin.
	 *
	 * @param string $host The host.
	 */
	private static function origin_host_ok( string $host ): bool {
		if ( '' === $host || strlen( $host ) > 253 ) {
			return false;
		}

		foreach ( explode( '.', $host ) as $label ) {
			if ( 1 !== preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a text is a canonical site address as the platform makes it (PlatformSite::canonical()): http or https, a lowercase host, no credentials, query or fragment, no trailing slash, the default port never
	 * written and any other port from 1 to 65535, a path of plain segments or uppercase %XX escapes only of bytes that need one (never a separator, a control byte or an unreserved character), no "." or ".." segment,
	 * at most 2048 bytes. Nothing is normalized: the text must already be exactly that. The same limits as for the origin apply to what this proves (a shape, not the pairing).
	 *
	 * @param mixed $value The value.
	 */
	private static function site_ok( mixed $value ): bool {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_SITE_URL || 1 !== preg_match( self::SITE, $value, $part ) || ! self::host_ok( $part[2] ) ) {
			return false;
		}

		// SITE ends with a group that can match empty, so every group up to it is present in $part (an unmatched optional one is the empty string).
		$port = '' === $part[3] ? 0 : (int) $part[3];

		if ( $port > 65535 || ( 'https' === $part[1] ? 443 : 80 ) === $port ) {
			return false;
		}

		$path = $part[4];

		if ( '' === $path ) {
			return true;
		}

		foreach ( explode( '/', substr( $path, 1 ) ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return false;
			}

			preg_match_all( '/%(.{0,2})/', $segment, $escapes );

			foreach ( $escapes[1] as $hex ) {
				if ( 1 !== preg_match( '/^[0-9A-F]{2}$/D', $hex ) ) {
					return false;
				}

				$byte = (int) hexdec( $hex );
				$char = chr( $byte );

				if ( $byte < 0x20 || 0x7F === $byte || '/' === $char || '\\' === $char || 1 === preg_match( '/^[A-Za-z0-9._~-]$/D', $char ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Whether a host is a lowercase dotted IPv4 address or a DNS name of valid labels whose last label is not all digits, at most 253 bytes.
	 *
	 * @param string $host The host.
	 */
	private static function host_ok( string $host ): bool {
		if ( '' === $host || strlen( $host ) > 253 ) {
			return false;
		}

		if ( str_starts_with( $host, '[' ) ) {
			// A bracketed IPv6 address of a local development site, in its canonical lowercase compressed form (it round-trips through inet_pton and inet_ntop unchanged).
			$address = substr( $host, 1, -1 );
			$packed  = false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? false : inet_pton( $address );

			return false !== $packed && inet_ntop( $packed ) === $address;
		}

		if ( 1 === preg_match( '/^[0-9.]+$/D', $host ) ) {
			return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
		}

		$labels = explode( '.', $host );

		foreach ( $labels as $label ) {
			if ( 1 !== preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label ) ) {
				return false;
			}
		}

		return 1 !== preg_match( '/^[0-9]+$/D', $labels[ count( $labels ) - 1 ] );
	}

	/**
	 * The domain-separated digest of a valid identity (32 lowercase hexadecimal characters of the SHA-256 of a label and all sixteen members): the short name a stored central result is keyed by. It is never the
	 * identity itself: a stored entry also keeps the whole identity and is found only by exact equality with it, and the digest is not squeezed into or compared with the sixteen-character direct identities.
	 *
	 * @param array<string, mixed> $identity A valid identity (from_array()).
	 */
	public static function digest( array $identity ): string {
		$parts = array( 'magneroseo-gtools-central-identity-v1' );

		foreach ( self::KEYS as $key ) {
			$parts[] = (string) $identity[ $key ];
		}

		return substr( hash( 'sha256', implode( "\n", $parts ) ), 0, 32 );
	}

	/**
	 * The six values the broker states as the provenance of an answer for this identity, in the broker's order: what a receipt must carry.
	 *
	 * @param array<string, mixed> $identity A valid identity (from_array()).
	 * @return array{account_id: string, product_id: string, installation_id: string, mapping_id: string, connection_id: string, connection_revision: int}
	 */
	public static function provenance_of( array $identity ): array {
		return array(
			'account_id'          => (string) $identity['account_id'],
			'product_id'          => (string) $identity['product_id'],
			'installation_id'     => (string) $identity['installation_id'],
			'mapping_id'          => (string) $identity['mapping_id'],
			'connection_id'       => (string) $identity['connection_id'],
			'connection_revision' => (int) $identity['connection_revision'],
		);
	}
}
