<?php
/**
 * The operator-owned configuration of the platform connection, read strictly.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Platform;

/**
 * Everything that says WHERE the platform is and WHAT may be trusted from it comes from built-in production defaults or the operator of the site, never from a
 * request, a stored option, a pairing answer or a token: the API origin, the portal address, the pricing address, the product, the identifiers of the entitlement
 * (issuer and audience) and the pinned public keys by kid. Built-in defaults target https://seo.magnero.app; each setting may be overridden by a constant of
 * wp-config.php (MAGNERO_SEO_PLATFORM_API_ORIGIN, _PORTAL_URL, _PRICING_URL, _PRODUCT, _ISSUER, _AUDIENCE, _KEYS, _ALLOW_LOCAL), and the one server-owned filter
 * "magneroseo_platform_config" runs last to complete or replace the array (keys api_origin, portal_url, pricing_url, product, issuer, audience, keys, allow_local).
 *
 * Fail closed and plain: any invalid override or unusable resulting configuration disables the connection with a stable problem code (never falling back to the
 * default or exposing the value). Nothing is guessed, no remote key set is ever fetched, and no secret is part of the configuration (the public keys are public;
 * the client secret of the platform and any Google token do not exist here).
 *
 * Pinned trust: DEFAULT_KEYS is a list of keys by kid. During a rotation the current AND the next key are listed together (up to MAX_KEYS), so a site that updated early and a site that did not both keep verifying and no
 * one is locked out; the entitlement names its kid and only that key is used. Outside a local or development environment the keys, the issuer and the audience are always the built-in ones: neither a constant nor
 * the filter can replace them there (GPL code can still be edited on a site, so this closes only the no-edit bypass; the real gate is the server).
 *
 * Local exception: http, a private or loopback address and an unusual port are possible only when the operator sets allow_local AND WordPress reports the
 * environment type "local" or "development". On any other environment type the flag is a configuration problem and the strict rules stay on; this class never
 * changes the environment.
 */
final class PlatformConfig {

	public const DEFAULT_API_ORIGIN  = 'https://seo.magnero.app';
	public const DEFAULT_PORTAL_URL  = 'https://seo.magnero.app/connect-site';
	public const DEFAULT_PRICING_URL = 'https://seo.magnero.app/plans';
	public const DEFAULT_PRODUCT     = 'magnero-seo';
	public const DEFAULT_ISSUER      = 'seo.magnero.app';
	public const DEFAULT_AUDIENCE    = 'magnero-seo';
	public const DEFAULT_KEY_ID      = 'seo-2026-11';
	public const DEFAULT_KEYS        = array(
		self::DEFAULT_KEY_ID => 'aN_wt6WqdRtKdWD1q3elw9ovEzoyMv2-hZ6SVq47GYk',
	);

	public const FILTER = 'magneroseo_platform_config';

	private const PREFIX        = 'MAGNERO_SEO_PLATFORM_';
	private const IDENTIFIER    = '/^[A-Za-z0-9._:-]{1,64}$/D';
	private const KID           = '/^[A-Za-z0-9._-]{1,64}$/D';
	private const PRODUCT       = '/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/D';
	private const MAX_KEYS      = 8;
	private const MAX_URL_BYTES = 512;
	private const HOST          = '#^(https?)://((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*)(?::([1-9][0-9]{0,4}))?(/[A-Za-z0-9._~%/-]*)?$#D';

	/**
	 * Creates the configuration; use from_array() or load().
	 *
	 * @param string                $problem      Stable problem code; empty when the configuration is usable.
	 * @param string                $api_origin   The API origin (scheme://host[:port]).
	 * @param string                $portal_url   The portal page a pairing is approved on.
	 * @param string|null           $pricing_url  The pricing page, same origin as the portal.
	 * @param string                $product      The product slug.
	 * @param string                $issuer       The expected entitlement issuer.
	 * @param string                $audience     The expected entitlement audience.
	 * @param array<string, string> $keys         Raw 32 byte Ed25519 public keys by kid.
	 * @param bool                  $allow_local  Whether the local exception is on (and honoured).
	 */
	private function __construct(
		private readonly string $problem,
		private readonly string $api_origin = '',
		private readonly string $portal_url = '',
		private readonly ?string $pricing_url = null,
		private readonly string $product = self::DEFAULT_PRODUCT,
		private readonly string $issuer = '',
		private readonly string $audience = '',
		private readonly array $keys = array(),
		private readonly bool $allow_local = false
	) {
	}

	/**
	 * Built-in production configuration for the Magnero SEO panel.
	 *
	 * @return array{
	 *     api_origin: string,
	 *     portal_url: string,
	 *     pricing_url: string,
	 *     product: string,
	 *     issuer: string,
	 *     audience: string,
	 *     keys: array<string, string>
	 * }
	 */
	public static function defaults(): array {
		return array(
			'api_origin'  => self::DEFAULT_API_ORIGIN,
			'portal_url'  => self::DEFAULT_PORTAL_URL,
			'pricing_url' => self::DEFAULT_PRICING_URL,
			'product'     => self::DEFAULT_PRODUCT,
			'issuer'      => self::DEFAULT_ISSUER,
			'audience'    => self::DEFAULT_AUDIENCE,
			'keys'        => self::DEFAULT_KEYS,
		);
	}

	/**
	 * Starts from the built-in production defaults, applies any defined constants and runs the filter last. Reads no option and sends nothing.
	 */
	public static function load(): self {
		$raw = self::defaults();

		foreach ( array( 'api_origin', 'portal_url', 'pricing_url', 'product', 'issuer', 'audience', 'keys', 'allow_local' ) as $name ) {
			$constant = self::PREFIX . strtoupper( $name );

			if ( defined( $constant ) ) {
				$raw[ $name ] = constant( $constant );
			}
		}

		// When a constant moves the portal to another origin without naming a pricing URL, drop the built-in pricing URL so pricing_url() follows portal_url().
		if (
			defined( self::PREFIX . 'PORTAL_URL' )
			&& ! defined( self::PREFIX . 'PRICING_URL' )
			&& ( ! is_string( $raw['portal_url'] ) || self::origin_of( $raw['portal_url'] ) !== self::DEFAULT_API_ORIGIN )
		) {
			unset( $raw['pricing_url'] );
		}

		// The literal is the value of the public constant FILTER (kept for callers); a hook name of a constant is a dynamic hook name to the coding standard.
		$filtered    = apply_filters( 'magneroseo_platform_config', $raw );
		$filtered    = is_array( $filtered ) ? $filtered : array();
		$environment = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';

		// Pinned trust: outside a local or development environment the entitlement keys, issuer and audience are the built-in ones, whatever a constant or the filter said.
		// Honest limit: this is GPL code and anyone may edit it on their own site, so this closes only the no-edit bypass (a filter or a wp-config constant that swaps the
		// signing key for a self-made one); the real gate is the server, which refuses what the plan does not include.
		if ( array() !== $filtered && ! self::overrides_allowed( $environment ) ) {
			$filtered['keys']     = self::DEFAULT_KEYS;
			$filtered['issuer']   = self::DEFAULT_ISSUER;
			$filtered['audience'] = self::DEFAULT_AUDIENCE;
		}

		return self::from_array( $filtered, $environment );
	}

	/**
	 * Whether the pinned entitlement keys, issuer and audience may be replaced: only on a local or development environment (the lab and the tests).
	 *
	 * @param string $environment The WordPress environment type.
	 */
	public static function overrides_allowed( string $environment ): bool {
		return in_array( $environment, array( 'local', 'development' ), true );
	}

	/**
	 * Judges a configuration array.
	 *
	 * @param array<array-key, mixed> $raw         The raw configuration.
	 * @param string                  $environment The WordPress environment type.
	 */
	public static function from_array( array $raw, string $environment ): self {
		if ( array() === $raw ) {
			return new self( 'not_configured' );
		}

		$wants_local = true === ( $raw['allow_local'] ?? false );

		if ( $wants_local && ! in_array( $environment, array( 'local', 'development' ), true ) ) {
			return new self( 'local_not_allowed' );
		}

		$local = $wants_local;

		if ( ! PlatformCrypto::available() ) {
			return new self( 'sodium_missing' );
		}

		$api = self::validated_api_origin( $raw['api_origin'] ?? null, $local );

		if ( null === $api ) {
			return new self( 'api_origin_invalid' );
		}

		$portal = self::url( $raw['portal_url'] ?? null, $local );

		if ( null === $portal ) {
			return new self( 'portal_invalid' );
		}

		$pricing = null;

		if ( isset( $raw['pricing_url'] ) ) {
			$pricing = self::url( $raw['pricing_url'], $local );

			if ( null === $pricing || self::origin_of( $pricing ) !== self::origin_of( $portal ) ) {
				return new self( 'pricing_invalid' );
			}
		}

		$product = array_key_exists( 'product', $raw ) ? $raw['product'] : self::DEFAULT_PRODUCT;

		if ( ! is_string( $product ) || 1 !== preg_match( self::PRODUCT, $product ) ) {
			return new self( 'product_invalid' );
		}

		$issuer   = $raw['issuer'] ?? null;
		$audience = $raw['audience'] ?? null;

		if ( ! is_string( $issuer ) || 1 !== preg_match( self::IDENTIFIER, $issuer ) || ! is_string( $audience ) || 1 !== preg_match( self::IDENTIFIER, $audience ) ) {
			return new self( 'identifiers_invalid' );
		}

		$keys = self::validated_keys( $raw['keys'] ?? null );

		if ( null === $keys ) {
			return new self( 'keys_invalid' );
		}

		return new self( '', $api, $portal, $pricing, $product, $issuer, $audience, $keys, $local );
	}

	/**
	 * Whether the connection can be used at all.
	 */
	public function enabled(): bool {
		return '' === $this->problem;
	}

	/**
	 * The stable problem code; '' when the configuration is usable.
	 */
	public function problem(): string {
		return $this->problem;
	}

	/**
	 * The API origin.
	 */
	public function api_origin(): string {
		return $this->api_origin;
	}

	/**
	 * The portal page.
	 */
	public function portal_url(): string {
		return $this->portal_url;
	}

	/**
	 * The pricing page; the portal page when the operator named none.
	 */
	public function pricing_url(): string {
		return $this->pricing_url ?? $this->portal_url;
	}

	/**
	 * The product slug.
	 */
	public function product(): string {
		return $this->product;
	}

	/**
	 * The expected issuer.
	 */
	public function issuer(): string {
		return $this->issuer;
	}

	/**
	 * The expected audience.
	 */
	public function audience(): string {
		return $this->audience;
	}

	/**
	 * The pinned public keys, raw, by kid.
	 *
	 * @return array<string, string>
	 */
	public function keys(): array {
		return $this->keys;
	}

	/**
	 * Whether the local exception is on and honoured.
	 */
	public function allow_local(): bool {
		return $this->allow_local;
	}

	/**
	 * The scheme and authority of an address, as it was validated.
	 *
	 * @param string $url A validated address.
	 */
	public static function origin_of( string $url ): string {
		return 1 === preg_match( self::HOST, $url, $match ) ? $match[1] . '://' . $match[2] . ( '' === ( $match[3] ?? '' ) ? '' : ':' . $match[3] ) : '';
	}

	/**
	 * A bare origin: no path, query, fragment or credentials. https, unless local is honoured.
	 *
	 * @param mixed $value The configured value.
	 * @param bool  $local Whether the local exception is honoured.
	 */
	private static function validated_api_origin( mixed $value, bool $local ): ?string {
		$url = self::url( $value, $local );

		return null !== $url && self::origin_of( $url ) === $url ? $url : null;
	}

	/**
	 * A structurally safe address: https (http when local), a DNS host, an optional explicit port, an optional plain path, nothing else.
	 *
	 * @param mixed $value The configured value.
	 * @param bool  $local Whether the local exception is honoured.
	 */
	private static function url( mixed $value, bool $local ): ?string {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > self::MAX_URL_BYTES || 1 !== preg_match( self::HOST, $value, $match ) ) {
			return null;
		}

		if ( 'https' !== $match[1] && ! $local ) {
			return null;
		}

		$host   = $match[2];
		$labels = explode( '.', $host );
		$port   = '' === ( $match[3] ?? '' ) ? 0 : (int) $match[3];

		if ( strlen( $host ) > 253 || $port > 65535 || ( ! $local && ( count( $labels ) < 2 || 1 === preg_match( '/^[0-9]+$/D', $labels[ count( $labels ) - 1 ] ) ) ) ) {
			return null;
		}

		// Dot segments and doubled slashes are never part of a configured address.
		$path = $match[4] ?? '';

		if ( '' !== $path && 1 === preg_match( '#//|/\.{1,2}(?:/|$)#', $path ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * The pinned keys: a non-empty map of kid to base64url (no padding, canonical) of a raw 32 byte Ed25519 public key.
	 *
	 * @param mixed $value The configured value.
	 * @return array<string, string>|null
	 */
	private static function validated_keys( mixed $value ): ?array {
		if ( ! is_array( $value ) || array() === $value || count( $value ) > self::MAX_KEYS ) {
			return null;
		}

		$keys = array();

		foreach ( $value as $kid => $encoded ) {
			$kid = (string) $kid;
			$raw = is_string( $encoded ) ? PlatformCrypto::decode_exact( $encoded, 32 ) : null;

			if ( 1 !== preg_match( self::KID, $kid ) || null === $raw ) {
				return null;
			}

			$keys[ $kid ] = $raw;
		}

		return $keys;
	}
}
