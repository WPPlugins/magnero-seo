<?php
/**
 * Fail-closed verification of a signed entitlement (compact JWS, JOSE "alg" Ed25519).
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Licensing;

use JsonException;
use SodiumException;

/**
 * Answers one question: "is this token a genuine, current grant for this site?". Pure: no WordPress, no network, no clock (the time is handed in), no
 * storage. It never throws and never returns anything but an EntitlementResult; every doubt is a refusal with a stable code.
 *
 * Token: three base64url segments (no padding, canonical) joined by dots, at most MAX_TOKEN bytes.
 *
 * Header: exactly {"alg":"Ed25519","typ":"magnero-entitlement+jwt","kid":"<id>"}. "Ed25519" is the fully specified JOSE algorithm identifier; RFC 9864 deprecates the
 * polymorphic "EdDSA" one for new deployments, so it is refused here, not accepted alongside. This only names the same Ed25519 signature the code already checked (raw 32 byte
 * public key, sodium detached verification): it is not a cryptographic change and not a claim that any licence protocol was accepted. Any other algorithm (including "none"
 * and "EdDSA"), extra or missing header member is refused. The kid must
 * be in the injected allowlist; listing the old and the new key together is how a key rotation is done, and removing one retires it.
 *
 * Order of checks: shape, header, key, signature, and only then the payload. Nothing in an unsigned or wrongly signed payload is ever inspected.
 *
 * Payload: a JSON object of at most MAX_PAYLOAD bytes holding exactly these claims (a missing or additional one is refused):
 *
 *   iss         string, equal to the expected issuer;
 *   aud         string, equal to the expected audience;
 *   instance_id string, equal to the expected installation id;
 *   origin      string, equal to the expected site origin (canonical http or https scheme://host[:port], see is_canonical_origin; compared as is, never normalised);
 *   license_id  string, 1-64 of A-Z a-z 0-9 . _ : -;
 *   plan        string, same shape as license_id;
 *   iat         integer seconds, not in the future, not after nbf;
 *   nbf         integer seconds, not in the future, before exp;
 *   exp         integer seconds, after iat and nbf, at most MAX_LIFETIME after nbf; the grant is valid while nbf <= now < exp;
 *   features    flat object, at most MAX_FEATURES members, key a-z 0-9 _ (starts with a letter, at most 48), value true or false;
 *   quota       flat object, at most MAX_QUOTA members, same keys, value integer 0 to MAX_QUOTA_VALUE.
 *
 * Timestamps are integers from 0 to MAX_TIME (1 January 2100), so a float, a string or a huge number is refused, not coerced. Nested values, lists in the place of
 * objects and every other type are refused.
 *
 * Not here, on purpose: offline grace and a revoked-grant cache. Those need a separate state machine around the last verified grant.
 */
final class EntitlementVerifier {

	public const MAX_TOKEN          = 4096;
	public const MAX_PAYLOAD        = 2048;
	public const MAX_FEATURES       = 32;
	public const MAX_QUOTA          = 16;
	public const MAX_QUOTA_VALUE    = 2147483647;
	public const MAX_TIME           = 4102444800;
	public const MAX_LIFETIME       = 2592000; // 30 days.
	public const TOKEN_ALGORITHM    = 'Ed25519';
	public const TOKEN_TYPE         = 'magnero-entitlement+jwt';
	public const MAX_LEEWAY         = 300;
	private const JSON_DEPTH        = 4;
	private const SIGNATURE_BYTES   = 64;
	private const PUBLIC_KEY_BYTES  = 32;
	private const IDENTIFIER_FORMAT = '/^[A-Za-z0-9._:-]{1,64}$/D';
	private const KEY_NAME_FORMAT   = '/^[a-z][a-z0-9_]{0,47}$/D';
	private const KID_FORMAT        = '/^[A-Za-z0-9._-]{1,64}$/D';
	private const ORIGIN_SHAPE      = '#^(https?)://(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(?::([1-9][0-9]{0,4}))?$#D';
	private const DNS_LABEL_FORMAT  = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D';
	private const MAX_HOST_BYTES    = 253;
	private const MAX_PORT          = 65535;
	private const REQUIRED_CLAIMS   = array(
		'iss',
		'aud',
		'instance_id',
		'origin',
		'license_id',
		'plan',
		'iat',
		'nbf',
		'exp',
		'features',
		'quota',
	);

	/**
	 * Public keys by kid, raw 32 bytes each; empty when the configuration was unusable.
	 *
	 * @var array<string,string>
	 */
	private array $keys = array();

	/**
	 * Whether the injected configuration was usable.
	 *
	 * @var bool
	 */
	private bool $configured;

	/**
	 * Expected issuer.
	 *
	 * @var string
	 */
	private string $issuer;

	/**
	 * Expected audience.
	 *
	 * @var string
	 */
	private string $audience;

	/**
	 * Expected installation id.
	 *
	 * @var string
	 */
	private string $instance_id;

	/**
	 * Expected site origin.
	 *
	 * @var string
	 */
	private string $origin;

	/**
	 * Accepted clock difference in seconds.
	 *
	 * @var int
	 */
	private int $leeway;

	/**
	 * False forces the "no sodium" refusal (a seam for tests and for a host that wants the check off); true uses sodium when it is loaded.
	 *
	 * @var bool
	 */
	private bool $sodium_allowed;

	/**
	 * Takes everything that identifies a genuine grant from the outside. An unusable value (a key that is not 32 raw bytes, a kid or identity of the wrong
	 * shape, an origin that is not a canonical http(s) scheme://host[:port], no key at all) makes every verification refuse with "configuration_invalid".
	 *
	 * @param array<string,string> $public_keys    Ed25519 public keys, raw 32 bytes each, by kid. The kid allowlist.
	 * @param string               $issuer         Expected "iss".
	 * @param string               $audience       Expected "aud".
	 * @param string               $instance_id    Expected "instance_id".
	 * @param string               $site_origin    Expected "origin", for example https://example.com.
	 * @param int                  $leeway         Accepted clock difference in seconds, 0 to MAX_LEEWAY.
	 * @param bool                 $sodium_allowed False treats sodium as missing.
	 */
	public function __construct( array $public_keys, string $issuer, string $audience, string $instance_id, string $site_origin, int $leeway = 0, bool $sodium_allowed = true ) {
		$this->issuer         = $issuer;
		$this->audience       = $audience;
		$this->instance_id    = $instance_id;
		$this->origin         = $site_origin;
		$this->leeway         = $leeway;
		$this->sodium_allowed = $sodium_allowed;
		$this->configured     = $this->accept_configuration( $public_keys );
	}

	/**
	 * Verifies a token at a moment.
	 *
	 * @param string $token Compact JWS.
	 * @param int    $now   Unix time to judge the validity window by.
	 */
	public function verify( string $token, int $now ): EntitlementResult {
		if ( ! $this->configured ) {
			return EntitlementResult::invalid( EntitlementResult::CONFIGURATION_INVALID );
		}

		if ( strlen( $token ) > self::MAX_TOKEN ) {
			return EntitlementResult::invalid( EntitlementResult::TOKEN_TOO_LARGE );
		}

		$parts = explode( '.', $token );

		if ( 3 !== count( $parts ) ) {
			return EntitlementResult::invalid( EntitlementResult::MALFORMED_TOKEN );
		}

		if ( ! function_exists( 'sodium_base642bin' ) || ! function_exists( 'sodium_bin2base64' ) ) {
			return EntitlementResult::invalid( EntitlementResult::SODIUM_UNAVAILABLE );
		}

		$header_json  = self::base64url_decode( $parts[0] );
		$payload_json = self::base64url_decode( $parts[1] );
		$signature    = self::base64url_decode( $parts[2] );

		if ( null === $header_json || null === $payload_json || null === $signature ) {
			return EntitlementResult::invalid( EntitlementResult::MALFORMED_SEGMENT );
		}

		$header = self::decode_object( $header_json );

		if ( null === $header || array( 'alg', 'kid', 'typ' ) !== self::sorted_keys( $header ) ) {
			return EntitlementResult::invalid( EntitlementResult::HEADER_INVALID );
		}

		if ( self::TOKEN_ALGORITHM !== $header['alg'] || self::TOKEN_TYPE !== $header['typ'] ) {
			return EntitlementResult::invalid( EntitlementResult::ALGORITHM_UNSUPPORTED );
		}

		$kid = $header['kid'];

		if ( ! is_string( $kid ) || ! isset( $this->keys[ $kid ] ) ) {
			return EntitlementResult::invalid( EntitlementResult::KEY_UNKNOWN );
		}

		if ( ! $this->sodium_allowed || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return EntitlementResult::invalid( EntitlementResult::SODIUM_UNAVAILABLE );
		}

		if ( self::SIGNATURE_BYTES !== strlen( $signature ) || ! $this->signature_matches( $signature, $parts[0] . '.' . $parts[1], $this->keys[ $kid ] ) ) {
			return EntitlementResult::invalid( EntitlementResult::SIGNATURE_INVALID );
		}

		if ( strlen( $payload_json ) > self::MAX_PAYLOAD ) {
			return EntitlementResult::invalid( EntitlementResult::PAYLOAD_INVALID );
		}

		$payload = self::decode_object( $payload_json );

		if ( null === $payload ) {
			return EntitlementResult::invalid( EntitlementResult::PAYLOAD_INVALID );
		}

		return $this->judge_claims( $payload, $now );
	}

	/**
	 * Validates the injected configuration and keeps the keys when it is usable.
	 *
	 * @param array<mixed> $public_keys The injected key allowlist.
	 */
	private function accept_configuration( array $public_keys ): bool {
		if ( array() === $public_keys || $this->leeway < 0 || $this->leeway > self::MAX_LEEWAY ) {
			return false;
		}

		foreach ( array( $this->issuer, $this->audience, $this->instance_id ) as $identity ) {
			if ( 1 !== preg_match( self::IDENTIFIER_FORMAT, $identity ) ) {
				return false;
			}
		}

		if ( ! self::is_canonical_origin( $this->origin ) ) {
			return false;
		}

		$keys = array();

		foreach ( $public_keys as $kid => $key ) {
			$kid = (string) $kid;

			if ( 1 !== preg_match( self::KID_FORMAT, $kid ) || ! is_string( $key ) || self::PUBLIC_KEY_BYTES !== strlen( $key ) ) {
				return false;
			}

			$keys[ $kid ] = $key;
		}

		$this->keys = $keys;

		return true;
	}

	/**
	 * Checks the allowlisted claims, then the identity and the validity window.
	 *
	 * @param array<string,mixed> $payload Decoded payload of a correctly signed token.
	 * @param int                 $now     Unix time.
	 */
	private function judge_claims( array $payload, int $now ): EntitlementResult {
		foreach ( self::REQUIRED_CLAIMS as $name ) {
			if ( ! array_key_exists( $name, $payload ) ) {
				return EntitlementResult::invalid( EntitlementResult::CLAIM_MISSING );
			}
		}

		if ( count( $payload ) !== count( self::REQUIRED_CLAIMS ) ) {
			return EntitlementResult::invalid( EntitlementResult::CLAIM_UNEXPECTED );
		}

		$checks = array(
			'iss'         => array( $this->issuer, EntitlementResult::ISSUER_MISMATCH ),
			'aud'         => array( $this->audience, EntitlementResult::AUDIENCE_MISMATCH ),
			'origin'      => array( $this->origin, EntitlementResult::ORIGIN_MISMATCH ),
			'instance_id' => array( $this->instance_id, EntitlementResult::INSTANCE_MISMATCH ),
		);

		foreach ( $checks as $name => $check ) {
			if ( ! is_string( $payload[ $name ] ) ) {
				return EntitlementResult::invalid( EntitlementResult::CLAIM_INVALID );
			}
		}

		foreach ( array( 'license_id', 'plan' ) as $name ) {
			if ( ! is_string( $payload[ $name ] ) || 1 !== preg_match( self::IDENTIFIER_FORMAT, $payload[ $name ] ) ) {
				return EntitlementResult::invalid( EntitlementResult::CLAIM_INVALID );
			}
		}

		$issued_at  = $payload['iat'];
		$not_before = $payload['nbf'];
		$expires_at = $payload['exp'];
		$features   = self::flat_map( $payload['features'], self::MAX_FEATURES, 'is_bool' );
		$quota      = self::flat_map(
			$payload['quota'],
			self::MAX_QUOTA,
			static fn( $member ): bool => is_int( $member ) && $member >= 0 && $member <= self::MAX_QUOTA_VALUE
		);

		if ( ! self::is_time( $issued_at ) || ! self::is_time( $not_before ) || ! self::is_time( $expires_at ) || null === $features || null === $quota ) {
			return EntitlementResult::invalid( EntitlementResult::CLAIM_INVALID );
		}

		if ( $issued_at > $not_before || $issued_at >= $expires_at || $not_before >= $expires_at || $expires_at - $not_before > self::MAX_LIFETIME ) {
			return EntitlementResult::invalid( EntitlementResult::CLAIM_INVALID );
		}

		foreach ( $checks as $name => $check ) {
			if ( $payload[ $name ] !== $check[0] ) {
				return EntitlementResult::invalid( $check[1] );
			}
		}

		if ( $issued_at > $now + $this->leeway || $not_before > $now + $this->leeway ) {
			return EntitlementResult::invalid( EntitlementResult::NOT_YET_VALID );
		}

		if ( $now - $this->leeway >= $expires_at ) {
			return EntitlementResult::invalid( EntitlementResult::EXPIRED );
		}

		return EntitlementResult::verified(
			array(
				'license_id' => $payload['license_id'],
				'plan'       => $payload['plan'],
				'issued_at'  => $issued_at,
				'not_before' => $not_before,
				'expires_at' => $expires_at,
				'features'   => $features,
				'quota'      => $quota,
			)
		);
	}

	/**
	 * Whether a configured origin is a canonical http or https origin: lowercase scheme://host[:port] and nothing else (no slash, path, userinfo, query or
	 * fragment). The host is a DNS name (dot-separated labels of 1-63 of a-z 0-9 -, not starting or ending with "-", at most 253 bytes in all, a last label that is
	 * not all digits), a dotted-quad IPv4 address without leading zeros, or a bracketed IPv6 address in its canonical lowercase compressed form. The port is 1 to
	 * 65535 without leading zeros and is omitted when it is the default of the scheme. Nothing is normalised: a value that is not already canonical is refused, so
	 * the claim is compared as the exact string the host configured. "http" is deliberately valid, so a site that moves to https keeps a representable origin.
	 *
	 * @param string $origin Configured origin.
	 */
	private static function is_canonical_origin( string $origin ): bool {
		if ( 1 !== preg_match( self::ORIGIN_SHAPE, $origin, $match ) ) {
			return false;
		}

		$port = $match[3] ?? '';

		if ( '' !== $port && ( (int) $port > self::MAX_PORT || ( 'https' === $match[1] ? '443' : '80' ) === $port ) ) {
			return false;
		}

		$host = $match[2];

		if ( '[' === $host[0] ) {
			return self::is_canonical_ipv6( substr( $host, 1, -1 ) );
		}

		if ( 1 === preg_match( '/^[0-9.]+$/D', $host ) ) {
			return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
		}

		if ( strlen( $host ) > self::MAX_HOST_BYTES ) {
			return false;
		}

		$labels = explode( '.', $host );

		foreach ( $labels as $label ) {
			if ( 1 !== preg_match( self::DNS_LABEL_FORMAT, $label ) ) {
				return false;
			}
		}

		return 1 !== preg_match( '/^[0-9]+$/D', $labels[ count( $labels ) - 1 ] );
	}

	/**
	 * Whether text is an IPv6 address already in its canonical lowercase compressed form (so it round-trips through inet_pton and inet_ntop unchanged).
	 *
	 * @param string $address Text between the brackets.
	 */
	private static function is_canonical_ipv6( string $address ): bool {
		if ( false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return false;
		}

		$packed = inet_pton( $address );

		return false !== $packed && inet_ntop( $packed ) === $address;
	}

	/**
	 * Whether a value is an integer timestamp inside the accepted range.
	 *
	 * @param mixed $value Decoded claim.
	 *
	 * @phpstan-assert-if-true int $value
	 */
	private static function is_time( $value ): bool {
		return is_int( $value ) && $value >= 0 && $value <= self::MAX_TIME;
	}

	/**
	 * Returns a flat, bounded, typed map, or null when it is anything else.
	 *
	 * @param mixed    $value     Decoded claim.
	 * @param int      $max       Largest number of members.
	 * @param callable $is_member Type test of a member value.
	 *
	 * @return array<string,bool|int>|null
	 */
	private static function flat_map( $value, int $max, callable $is_member ): ?array {
		if ( ! is_array( $value ) || count( $value ) > $max || ( array() !== $value && array_is_list( $value ) ) ) {
			return null;
		}

		$map = array();

		foreach ( $value as $key => $member ) {
			$key = (string) $key;

			if ( 1 !== preg_match( self::KEY_NAME_FORMAT, $key ) || true !== $is_member( $member ) ) {
				return null;
			}

			$map[ $key ] = $member;
		}

		ksort( $map );

		return $map;
	}

	/**
	 * Checks an Ed25519 signature without ever throwing.
	 *
	 * @param string $signature Raw 64 byte signature.
	 * @param string $message   The signing input, "header.payload".
	 * @param string $key       Raw 32 byte public key.
	 */
	private function signature_matches( string $signature, string $message, string $key ): bool {
		try {
			return sodium_crypto_sign_verify_detached( $signature, $message, $key );
		} catch ( SodiumException $exception ) {
			return false;
		}
	}

	/**
	 * Decodes a JSON object, refusing anything else (a list, a scalar, invalid JSON, a float where an integer is meant is left to the caller to check).
	 *
	 * @param string $json JSON text.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function decode_object( string $json ): ?array {
		try {
			$value = json_decode( $json, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR );
		} catch ( JsonException $exception ) {
			return null;
		}

		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			return null;
		}

		$object = array();

		foreach ( $value as $key => $member ) {
			$object[ (string) $key ] = $member;
		}

		return $object;
	}

	/**
	 * Keys of a map, sorted.
	 *
	 * @param array<string,mixed> $map Any map.
	 *
	 * @return list<string>
	 */
	private static function sorted_keys( array $map ): array {
		$keys = array_keys( $map );

		sort( $keys );

		return $keys;
	}

	/**
	 * Strict base64url through sodium's URL-safe, no-padding variant: alphabet only, no padding, canonical (re-encoding gives the same text). Null when it is
	 * anything else, including whatever sodium itself rejects.
	 *
	 * @param string $segment One token segment.
	 */
	private static function base64url_decode( string $segment ): ?string {
		if ( '' === $segment || 1 !== preg_match( '/^[A-Za-z0-9_-]+$/D', $segment ) || 1 === strlen( $segment ) % 4 ) {
			return null;
		}

		try {
			$raw = sodium_base642bin( $segment, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );

			if ( sodium_bin2base64( $raw, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING ) !== $segment ) {
				return null;
			}
		} catch ( SodiumException $exception ) {
			return null;
		}

		return $raw;
	}
}
