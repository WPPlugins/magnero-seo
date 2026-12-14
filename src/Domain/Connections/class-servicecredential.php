<?php
/**
 * One credential of one external service: a Slack webhook, a PageSpeed key or an AI key.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * The single secret that one service needs, together with the exact name of the service it is for and the identity of the configuration it belongs to. An immutable value
 * that exists in plain text only in memory, for the length of one request: nothing here is printed, logged, exported or put into a page, and the class has no method that
 * returns a masked, shortened or measured copy of the secret (a mask is a statement that a secret exists, made by the caller from the state of the store).
 *
 * The services are a CLOSED set, each with its own payload and its own bounds: "slack_webhook" (the incoming webhook address of a Slack workspace), "pagespeed" (the API key of
 * the PageSpeed Insights service) and "anthropic_api" (the API key of the Claude service). A credential is a value of exactly one of them, and the codec and the store that hold
 * it bind that name and the payload version into the encrypted document, so a Slack webhook can never be opened, read or taken for an API key, and none of them has anything
 * to do with the Google client secret and the OAuth tokens (Secrets), which are stored apart and are not a credential of this kind. There is no "other" provider and no free form
 * value: adding a service is a change of this class and of its tests.
 *
 * The checks of the secret are the SHAPE bounds of the service (printable ASCII, the length, and for the webhook the exact host and path form), made so that a value that cannot be
 * a credential of the service is refused before it is sealed and so that a Slack address can only point at Slack. They are not proof that the credential works and they are not an
 * allowlist of the network (the transport has its own).
 *
 * The binding is the identity of the non-secret configuration this credential was saved for (16 hexadecimal characters, made by the caller from the configuration it authored, as the
 * authorization of a Google token is): a credential whose binding is not the configured one is never used, so a save that reached only one of the two rows (the configuration or the
 * store) fails closed instead of pairing the secret of one setting with the configuration of another. It is an identity, not a secret.
 */
final class ServiceCredential {

	/**
	 * The incoming webhook of a Slack workspace.
	 */
	public const SLACK_WEBHOOK = 'slack_webhook';

	/**
	 * The API key of the PageSpeed Insights service.
	 */
	public const PAGESPEED = 'pagespeed';

	/**
	 * The API key of the Claude service.
	 */
	public const ANTHROPIC_API = 'anthropic_api';

	/**
	 * Every service that has a credential, exactly.
	 */
	public const PROVIDERS = array( self::SLACK_WEBHOOK, self::PAGESPEED, self::ANTHROPIC_API );

	/**
	 * The version of the payload of a credential (the "version" inside the encrypted text and the "pv" of the envelope).
	 */
	public const PAYLOAD_VERSION = 1;

	/**
	 * The most bytes of a secret of any service.
	 */
	public const MAX_LENGTH = 512;

	/**
	 * Creates the value; use create() or from_array().
	 *
	 * @param string $provider The service.
	 * @param string $secret   The secret.
	 * @param string $binding  The identity of the configuration it belongs to.
	 */
	private function __construct(
		private readonly string $provider,
		#[\SensitiveParameter] private readonly string $secret,
		private readonly string $binding,
	) {
	}

	/**
	 * Whether a text names a service that has a credential.
	 *
	 * @param string $provider The text.
	 */
	public static function is_provider( string $provider ): bool {
		return in_array( $provider, self::PROVIDERS, true );
	}

	/**
	 * Whether a text has the shape of a binding.
	 *
	 * @param string $binding The text.
	 */
	public static function is_binding( string $binding ): bool {
		return 1 === preg_match( '/^[0-9a-f]{16}$/D', $binding );
	}

	/**
	 * Whether a value has the shape of the secret of a service.
	 *
	 * @param string $provider The service.
	 * @param mixed  $value    The value.
	 */
	public static function is_secret( string $provider, #[\SensitiveParameter] mixed $value ): bool {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_LENGTH ) {
			return false;
		}

		return match ( $provider ) {
			self::SLACK_WEBHOOK => 1 === preg_match( '#^https://hooks\.slack\.com/services/[A-Za-z0-9]{8,20}/[A-Za-z0-9]{8,20}/[A-Za-z0-9]{16,64}$#D', $value ),
			self::PAGESPEED => 1 === preg_match( '/^[A-Za-z0-9_\-]{16,128}$/D', $value ),
			self::ANTHROPIC_API => 1 === preg_match( '/^sk-ant-[A-Za-z0-9_\-]{16,256}$/D', $value ),
			default => false,
		};
	}

	/**
	 * Makes a credential; null when the service is not one of the closed set, the secret has not its shape or the binding is not a binding.
	 *
	 * @param string $provider The service.
	 * @param string $secret   The secret.
	 * @param string $binding  The identity of the configuration it belongs to.
	 */
	public static function create( string $provider, #[\SensitiveParameter] string $secret, string $binding ): ?self {
		return self::is_provider( $provider ) && self::is_secret( $provider, $secret ) && self::is_binding( $binding ) ? new self( $provider, $secret, $binding ) : null;
	}

	/**
	 * Reads a decoded payload; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded payload.
	 */
	public static function from_array( #[\SensitiveParameter] array $document ): ?self {
		if ( array_keys( $document ) !== array( 'provider', 'version', 'binding', 'secret' ) || self::PAYLOAD_VERSION !== $document['version'] || ! is_string( $document['provider'] ) || ! is_string( $document['binding'] ) ) {
			return null;
		}

		return is_string( $document['secret'] ) ? self::create( $document['provider'], $document['secret'], $document['binding'] ) : null;
	}

	/**
	 * The payload that is stored (encrypted).
	 *
	 * @return array{provider: string, version: int, binding: string, secret: string}
	 */
	public function to_array(): array {
		return array(
			'provider' => $this->provider,
			'version'  => self::PAYLOAD_VERSION,
			'binding'  => $this->binding,
			'secret'   => $this->secret,
		);
	}

	/**
	 * The service this credential is for.
	 */
	public function provider(): string {
		return $this->provider;
	}

	/**
	 * The identity of the configuration this credential belongs to.
	 */
	public function binding(): string {
		return $this->binding;
	}

	/**
	 * Whether the credential belongs to the configuration with this identity (compared in constant time).
	 *
	 * @param string $binding The identity of the configuration that is in use now.
	 */
	public function bound_to( string $binding ): bool {
		return hash_equals( $this->binding, $binding );
	}

	/**
	 * The secret, for the one call that needs it. Nothing else of this class gives any part of it.
	 */
	public function secret(): string {
		return $this->secret;
	}
}
