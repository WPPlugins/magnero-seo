<?php
/**
 * The HTTP side of the platform connection: three fixed requests to the one configured API origin, and a strict reading of what comes back.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Platform;

use Closure;
use JsonException;
use Throwable;

/**
 * Sends exactly four requests, to the origin of the configuration and to fixed paths only:
 *
 *   POST /v1/pairings                              (public; the four fields product, site_url, instance_id, public_key)
 *   POST /v1/pairings/{uuid}/exchange              (signed with the key of the site, plus the polling secret header; body "{}")
 *   POST /v1/installations/{uuid}/entitlement      (signed with the key of the site; body "{}")
 *   POST /v1/installations/{uuid}/release          (signed with the key of the site; body "{}"; frees the seat when the site is disconnected)
 *
 * A signed request carries X-Magnero-Timestamp (unix seconds), X-Magnero-Nonce (32 random bytes, base64url, never reused) and X-Magnero-Signature, the base64url Ed25519
 * signature of "magnero-request-v1", the method, the path (no query), the timestamp, the nonce, the SHA-256 hex of the exact body bytes and the id of the pairing or
 * installation, joined by "\n" (no trailing newline). No browser token, no Google token and no client secret is ever sent or known here.
 *
 * Transport rules: short timeouts, no redirect, certificate checks on, WordPress' unsafe-URL guard on (it is lifted only for the explicit local exception of the
 * configuration), the answer is cut at 16 KiB and an answer that fills the limit is refused, nothing but a JSON object envelope is read ({"data": ...} for success,
 * {"error": {"code": ...}} for a refusal) and an unreadable answer is "unavailable". The request headers, the body and the answer are never logged or returned
 * whole: callers get an outcome word, a stable error code and the decoded data of a success.
 */
final class PlatformClient {

	public const OK              = 'ok';
	public const RATE_LIMITED    = 'rate_limited';
	public const DENIED          = 'denied';
	public const GONE            = 'gone';
	public const UNAUTHENTICATED = 'unauthenticated';
	public const NOT_FOUND       = 'not_found';
	public const REJECTED        = 'rejected';
	public const UNAVAILABLE     = 'unavailable';

	public const MAX_RESPONSE   = 16384;
	public const TIMEOUT        = 6;
	public const MAX_RETRY      = 3600;
	public const DEFAULT_RETRY  = 60;
	private const UUID_FORMAT   = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
	private const REQUEST_LABEL = 'magnero-request-v1';

	/**
	 * The transport: wp_remote_request() unless a seam is given.
	 *
	 * @var Closure
	 */
	private Closure $transport;

	/**
	 * Creates the client.
	 *
	 * @param PlatformConfig $config    The usable configuration.
	 * @param Closure|null   $transport function ( string $url, array $args ): array|\WP_Error; wp_remote_request() when null.
	 * @param Closure|null   $clock     Gives the Unix time; time() when null.
	 */
	public function __construct( private readonly PlatformConfig $config, ?Closure $transport = null, private readonly ?Closure $clock = null ) {
		$this->transport = $transport ?? static fn ( string $url, array $args ): mixed => wp_remote_request( $url, $args );
	}

	/**
	 * The canonical bytes a signed request is signed over.
	 *
	 * @param string $method    The HTTP method.
	 * @param string $path      The path, no query.
	 * @param int    $timestamp Unix seconds.
	 * @param string $nonce     The nonce.
	 * @param string $body      The exact body bytes.
	 * @param string $scope_id  The pairing or installation id.
	 */
	public static function request_message( string $method, string $path, int $timestamp, string $nonce, string $body, string $scope_id ): string {
		return implode( "\n", array( self::REQUEST_LABEL, strtoupper( $method ), $path, (string) $timestamp, $nonce, hash( 'sha256', $body ), $scope_id ) );
	}

	/**
	 * The canonical bytes of the proof of the site, signed over the saved challenge.
	 *
	 * @param string $pairing_id The pairing id.
	 * @param string $product    The product slug.
	 * @param string $instance   The installation id.
	 * @param string $site_url   The canonical site address.
	 * @param string $challenge  The challenge as the platform issued it.
	 */
	public static function proof_message( string $pairing_id, string $product, string $instance, string $site_url, string $challenge ): string {
		return implode( "\n", array( 'magnero-pairing-proof-v1', $pairing_id, $product, $instance, $site_url, $challenge ) );
	}

	/**
	 * Starts a pairing.
	 *
	 * @param string $site_url   The canonical site address.
	 * @param string $instance   The installation id.
	 * @param string $public_key The base64url public key of the site.
	 * @return array{outcome: string, code: string, retry: int, data: array<string, mixed>}
	 */
	public function start( string $site_url, string $instance, string $public_key ): array {
		$body = wp_json_encode(
			array(
				'product'     => $this->config->product(),
				'site_url'    => $site_url,
				'instance_id' => $instance,
				'public_key'  => $public_key,
			),
			JSON_UNESCAPED_SLASHES
		);

		if ( ! is_string( $body ) ) {
			return self::failure( self::UNAVAILABLE );
		}

		return $this->send( '/v1/pairings', $body, array() );
	}

	/**
	 * Asks whether a pairing was approved.
	 *
	 * @param string $pairing_id The pairing id.
	 * @param string $secret     The raw polling secret text (sent in one header, never kept).
	 * @param string $secret_key The raw 64 byte secret key of the site.
	 * @return array{outcome: string, code: string, retry: int, data: array<string, mixed>}
	 */
	public function exchange( string $pairing_id, string $secret, string $secret_key ): array {
		if ( 1 !== preg_match( self::UUID_FORMAT, $pairing_id ) ) {
			return self::failure( self::REJECTED );
		}

		return $this->signed( '/v1/pairings/' . $pairing_id . '/exchange', $pairing_id, $secret_key, array( 'X-Magnero-Polling-Secret' => $secret ) );
	}

	/**
	 * Asks for a fresh entitlement of an installation.
	 *
	 * @param string $installation_id The installation id.
	 * @param string $secret_key      The raw 64 byte secret key of the site.
	 * @return array{outcome: string, code: string, retry: int, data: array<string, mixed>}
	 */
	public function renew( string $installation_id, string $secret_key ): array {
		if ( 1 !== preg_match( self::UUID_FORMAT, $installation_id ) ) {
			return self::failure( self::REJECTED );
		}

		return $this->signed( '/v1/installations/' . $installation_id . '/entitlement', $installation_id, $secret_key, array() );
	}

	/**
	 * Asks the platform to free the seat of an installation (the site is being disconnected). Signed exactly like the renewal; the body is "{}". The platform answers 200 {"data": {...}} when the seat is
	 * free; a platform that does not have the route yet answers 404 (the caller reads that as "not supported" and says nothing).
	 *
	 * @param string $installation_id The installation id.
	 * @param string $secret_key      The raw 64 byte secret key of the site.
	 * @return array{outcome: string, code: string, retry: int, data: array<string, mixed>}
	 */
	public function release( string $installation_id, string $secret_key ): array {
		if ( 1 !== preg_match( self::UUID_FORMAT, $installation_id ) ) {
			return self::failure( self::REJECTED );
		}

		return $this->signed( '/v1/installations/' . $installation_id . '/release', $installation_id, $secret_key, array() );
	}

	/**
	 * Sends a signed request with the body "{}".
	 *
	 * @param string                $path       The fixed path.
	 * @param string                $scope_id   The pairing or installation id.
	 * @param string                $secret_key The raw secret key.
	 * @param array<string, string> $extra      Extra headers.
	 * @return array{outcome: string, code: string, retry: int, data: array<string, mixed>}
	 */
	private function signed( string $path, string $scope_id, string $secret_key, array $extra ): array {
		$timestamp = null === $this->clock ? time() : ( $this->clock )();
		$nonce     = PlatformCrypto::encode( random_bytes( 32 ) );
		$body      = '{}';
		$signature = PlatformCrypto::sign( self::request_message( 'POST', $path, $timestamp, $nonce, $body, $scope_id ), $secret_key );

		if ( null === $signature ) {
			return self::failure( self::UNAVAILABLE );
		}

		return $this->send(
			$path,
			$body,
			$extra + array(
				'X-Magnero-Timestamp' => (string) $timestamp,
				'X-Magnero-Nonce'     => $nonce,
				'X-Magnero-Signature' => $signature,
			)
		);
	}

	/**
	 * Sends one POST to the configured origin and reads the answer.
	 *
	 * @param string                $path    The fixed path.
	 * @param string                $body    The exact body.
	 * @param array<string, string> $headers Extra headers.
	 * @return array{outcome: string, code: string, retry: int, data: array<string, mixed>}
	 */
	private function send( string $path, string $body, array $headers ): array {
		$args = array(
			'method'              => 'POST',
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'httpversion'         => '1.1',
			'blocking'            => true,
			'sslverify'           => true,
			'reject_unsafe_urls'  => ! $this->config->allow_local(),
			'limit_response_size' => self::MAX_RESPONSE,
			'user-agent'          => 'Magnero-SEO-WordPress',
			'headers'             => $headers + array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
			),
			'body'                => $body,
		);

		try {
			$response = ( $this->transport )( $this->config->api_origin() . $path, $args );
		} catch ( Throwable ) {
			return self::failure( self::UNAVAILABLE );
		}

		if ( ! is_array( $response ) ) {
			return self::failure( self::UNAVAILABLE );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$text   = wp_remote_retrieve_body( $response );
		$retry  = wp_remote_retrieve_header( $response, 'retry-after' );

		if ( strlen( $text ) >= self::MAX_RESPONSE ) {
			return self::failure( self::UNAVAILABLE );
		}

		return self::read( $status, $text, is_string( $retry ) ? $retry : '' );
	}

	/**
	 * Reads an answer: the status, the envelope and a Retry-After header.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $text   The body.
	 * @param string $retry  The Retry-After header (seconds).
	 * @return array{outcome: string, code: string, retry: int, data: array<string, mixed>}
	 */
	public static function read( int $status, string $text, string $retry ): array {
		$seconds = 1 === preg_match( '/^[0-9]{1,5}$/D', $retry ) ? max( 1, min( self::MAX_RETRY, (int) $retry ) ) : 0;

		try {
			$json = json_decode( $text, true, 6, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			$json = null;
		}

		$object = is_array( $json ) && ( array() === $json || ! array_is_list( $json ) ) ? $json : null;
		$code   = '';

		if ( null !== $object && is_array( $object['error'] ?? null ) && is_string( $object['error']['code'] ?? null ) && 1 === preg_match( '/^[a-z_]{1,48}$/D', $object['error']['code'] ) ) {
			$code = $object['error']['code'];
		}

		if ( 200 === $status || 201 === $status ) {
			$data = null !== $object && array( 'data' ) === array_keys( $object ) && is_array( $object['data'] ) && ( array() === $object['data'] || ! array_is_list( $object['data'] ) ) ? $object['data'] : null;

			return null === $data ? self::failure( self::UNAVAILABLE ) : array(
				'outcome' => self::OK,
				'code'    => '',
				'retry'   => 0,
				'data'    => $data,
			);
		}

		$outcome = match ( true ) {
			429 === $status => self::RATE_LIMITED,
			403 === $status => self::DENIED,
			410 === $status => self::GONE,
			401 === $status => self::UNAUTHENTICATED,
			404 === $status => self::NOT_FOUND,
			$status >= 400 && $status < 500 => self::REJECTED,
			default => self::UNAVAILABLE,
		};

		return array(
			'outcome' => $outcome,
			'code'    => $code,
			'retry'   => self::RATE_LIMITED === $outcome ? ( $seconds > 0 ? $seconds : self::DEFAULT_RETRY ) : $seconds,
			'data'    => array(),
		);
	}

	/**
	 * A refusal without an answer.
	 *
	 * @param string $outcome The outcome word.
	 * @return array{outcome: string, code: string, retry: int, data: array<string, mixed>}
	 */
	private static function failure( string $outcome ): array {
		return array(
			'outcome' => $outcome,
			'code'    => '',
			'retry'   => 0,
			'data'    => array(),
		);
	}
}
