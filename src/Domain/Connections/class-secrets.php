<?php
/**
 * The secrets of the connections: the client secret and the tokens.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * What the secret store holds once it is opened: the Google client secret together with the client ID it belongs to (a secret is only ever used with
 * the ID it was saved with, so a save that reached only one of the two rows, the plain configuration or this store, fails closed instead of pairing the
 * ID of one client with the secret of another) and, for each connected service, the refresh token, the current access token, the second the access
 * token stops being valid and the ID of the authorization they belong to (the one the configuration names for the same service: a token whose
 * authorization is not the configured one is never used, so a save that reached only one of the two rows fails closed). An immutable value; every
 * change gives a new one. It is the only place these values live in plain text, in memory, for the length of one request: nothing here is printed,
 * logged, exported or put into a page, and the class has no method that returns a masked or partial copy of a secret (a mask is a statement that a
 * secret exists, made by the caller from has_*()).
 */
final class Secrets {

	/**
	 * Longest secret or token accepted, in bytes.
	 */
	public const MAX_LENGTH = 2048;

	/**
	 * Creates the value.
	 *
	 * @param string                                                                                     $client_id     The ID of the client the secret belongs to, empty when none is stored.
	 * @param string                                                                                     $client_secret The client secret, empty when none is stored.
	 * @param array<string, array{refresh: string, access: string, expires: int, authorization: string}> $tokens        The tokens by service id.
	 */
	private function __construct(
		private readonly string $client_id,
		#[\SensitiveParameter] private readonly string $client_secret,
		#[\SensitiveParameter] private readonly array $tokens,
	) {
	}

	/**
	 * Nothing stored.
	 */
	public static function empty(): self {
		return new self( '', '', array() );
	}

	/**
	 * Reads a decoded document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_array( #[\SensitiveParameter] array $document ): ?self {
		$client_id = $document['client_id'] ?? null;
		$secret    = $document['client_secret'] ?? null;
		$tokens    = $document['tokens'] ?? null;

		if ( array_keys( $document ) !== array( 'client_id', 'client_secret', 'tokens' ) || ! is_string( $client_id ) || ! Config::is_client_id( $client_id, true ) || ! self::plain( $secret, true ) || ! is_array( $tokens ) ) {
			return null;
		}

		$clean = array();

		foreach ( $tokens as $service => $token ) {
			if ( ! is_string( $service ) || ! Service::is_known( $service ) || ! is_array( $token ) || array( 'refresh', 'access', 'expires', 'authorization' ) !== array_keys( $token ) ) {
				return null;
			}

			if ( ! self::plain( $token['refresh'], false ) || ! self::plain( $token['access'], true ) || ! is_int( $token['expires'] ) || $token['expires'] < 0 || ! is_string( $token['authorization'] ) || 1 !== preg_match( '/^[0-9a-f]{16}$/D', $token['authorization'] ) ) {
				return null;
			}

			$clean[ $service ] = array(
				'refresh'       => $token['refresh'],
				'access'        => $token['access'],
				'expires'       => $token['expires'],
				'authorization' => $token['authorization'],
			);
		}

		return new self( $client_id, (string) $secret, $clean );
	}

	/**
	 * The document that is stored (encrypted).
	 *
	 * @return array{client_id: string, client_secret: string, tokens: array<string, array{refresh: string, access: string, expires: int, authorization: string}>}
	 */
	public function to_array(): array {
		return array(
			'client_id'     => $this->client_id,
			'client_secret' => $this->client_secret,
			'tokens'        => $this->tokens,
		);
	}

	/**
	 * The ID of the client the stored secret belongs to, empty when none is stored.
	 */
	public function client_id(): string {
		return $this->client_id;
	}

	/**
	 * The client secret, empty when none is stored.
	 */
	public function client_secret(): string {
		return $this->client_secret;
	}

	/**
	 * Whether a client secret is stored.
	 */
	public function has_client_secret(): bool {
		return '' !== $this->client_secret;
	}

	/**
	 * With another client secret, for the client the store is already bound to.
	 *
	 * @param string $secret The client secret.
	 */
	public function with_client_secret( #[\SensitiveParameter] string $secret ): self {
		return new self( $this->client_id, $secret, $this->tokens );
	}

	/**
	 * With a client: its ID and its secret together, so the secret is never used with another ID.
	 *
	 * @param string $client_id The client ID.
	 * @param string $secret    The client secret.
	 */
	public function with_client( string $client_id, #[\SensitiveParameter] string $secret ): self {
		return new self( $client_id, $secret, $this->tokens );
	}

	/**
	 * The tokens of a service, null when none are stored.
	 *
	 * @param string $service The service id.
	 * @return array{refresh: string, access: string, expires: int, authorization: string}|null
	 */
	public function token( string $service ): ?array {
		return $this->tokens[ $service ] ?? null;
	}

	/**
	 * Whether the service has a refresh token.
	 *
	 * @param string $service The service id.
	 */
	public function has_token( string $service ): bool {
		return isset( $this->tokens[ $service ] );
	}

	/**
	 * With the tokens of a service.
	 *
	 * @param string $service       The service id.
	 * @param string $refresh       The refresh token.
	 * @param string $access        The access token.
	 * @param int    $expires       The second the access token stops being valid.
	 * @param string $authorization The 16 hexadecimal characters of the authorization they belong to.
	 */
	public function with_token( string $service, #[\SensitiveParameter] string $refresh, #[\SensitiveParameter] string $access, int $expires, string $authorization ): self {
		$tokens             = $this->tokens;
		$tokens[ $service ] = array(
			'refresh'       => $refresh,
			'access'        => $access,
			'expires'       => $expires,
			'authorization' => $authorization,
		);

		return new self( $this->client_id, $this->client_secret, $tokens );
	}

	/**
	 * Without the tokens of a service.
	 *
	 * @param string $service The service id.
	 */
	public function without_token( string $service ): self {
		$tokens = $this->tokens;

		unset( $tokens[ $service ] );

		return new self( $this->client_id, $this->client_secret, $tokens );
	}

	/**
	 * Whether a value is a printable ASCII text within the bound (a token or a secret never holds a space, a control character or a letter beyond ASCII).
	 *
	 * @param mixed $value        The value.
	 * @param bool  $may_be_empty Whether an empty text is allowed.
	 */
	public static function plain( mixed $value, bool $may_be_empty ): bool {
		return is_string( $value ) && ( ( $may_be_empty && '' === $value ) || 1 === preg_match( '/^[\x21-\x7e]{1,' . self::MAX_LENGTH . '}$/D', $value ) );
	}
}
