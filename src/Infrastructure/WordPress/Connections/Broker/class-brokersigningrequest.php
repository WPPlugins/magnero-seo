<?php
/**
 * What the authority of the site is asked to sign: one fixed route of the broker for the pinned installation, and nothing else.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use MagneroSEO\Infrastructure\WordPress\Platform\PlatformClient;

/**
 * The only thing a BrokerAuthority ever signs. It cannot be made for an arbitrary message: the method and the path come from the route table (BrokerRoute) for one of its five operations and the id of
 * the pinned installation, the nonce has the shape the broker expects, the timestamp is ten digits, and the body must fit the route (empty for the status, a non-empty one of at most the route's limit for the
 * others). message() is the canonical text of the signed request protocol (PlatformClient::request_message(): "magnero-request-v1", the method, the path without a query, the timestamp, the nonce, the SHA-256 hex of the
 * exact body bytes and the installation id, joined by "\n"). So a holder of this value can ask for the signature of exactly one fixed request of this site and no other text: the signing key of the installation is never
 * a general oracle. The body itself is held privately and is not readable from here; the authority sees the identity it is being asked to act for (installation, with the fingerprint of the public key it
 * is expected to sign with) and the operation.
 */
final class BrokerSigningRequest {

	/**
	 * Creates the value; use for_operation().
	 *
	 * @param BrokerInstallation $installation The pinned installation frame.
	 * @param string             $operation    One of the BrokerRoute operations.
	 * @param string             $method       The method of the route.
	 * @param string             $path         The path of the route for the installation.
	 * @param int                $timestamp    Unix seconds.
	 * @param string             $nonce        The nonce.
	 * @param string             $body         The exact body bytes.
	 * @param string|null        $subject      The transaction id of an authorization route (the second part of its path), null for every other route.
	 */
	private function __construct(
		public readonly BrokerInstallation $installation,
		public readonly string $operation,
		public readonly string $method,
		public readonly string $path,
		public readonly int $timestamp,
		public readonly string $nonce,
		private readonly string $body,
		public readonly ?string $subject = null,
	) {
	}

	/**
	 * Makes the request of one operation for the pinned installation; null for an unknown operation, a timestamp or nonce of another shape, or a body that does not fit the route.
	 *
	 * @param BrokerInstallation $installation The pinned installation frame.
	 * @param string             $operation    One of the BrokerRoute operations.
	 * @param int                $timestamp    Unix seconds, ten digits.
	 * @param string             $nonce        The nonce: 43 characters of base64url (32 random bytes).
	 * @param string             $body         The exact body bytes that will be sent.
	 * @param string|null        $subject      The transaction id (a lowercase UUID) of the two authorization routes that name one; null for every other route.
	 */
	public static function for_operation( BrokerInstallation $installation, string $operation, int $timestamp, string $nonce, string $body, ?string $subject = null ): ?self {
		$method = BrokerRoute::method( $operation );
		$path   = BrokerRoute::path( $operation, $installation->installation_id, $subject );
		$empty  = 0 === BrokerRoute::max_body( $operation );

		$valid = null !== $method && null !== $path
			&& $timestamp >= 1000000000 && $timestamp <= 9999999999
			&& 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/D', $nonce )
			&& strlen( $body ) <= BrokerRoute::max_body( $operation ) && ( $empty ? '' === $body : '' !== $body );

		return $valid ? new self( $installation, $operation, (string) $method, (string) $path, $timestamp, $nonce, $body, $subject ) : null;
	}

	/**
	 * The canonical bytes to sign (Ed25519, base64url of the detached signature is what is returned to the transport).
	 */
	public function message(): string {
		return PlatformClient::request_message( $this->method, $this->path, $this->timestamp, $this->nonce, $this->body, $this->installation->installation_id );
	}
}
