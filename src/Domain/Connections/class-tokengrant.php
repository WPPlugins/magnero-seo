<?php
/**
 * What the Google token endpoint granted.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * The answer of the token endpoint to a code exchange or a refresh, read strictly: a Bearer access token, the seconds it lives, the scope that was
 * granted and (only on the exchange, only with offline access) a refresh token. Anything else is not a grant, and from_response() answers null. A
 * field the product does not read (an identity token, a note on the lifetime of the refresh token) is ignored and never kept.
 */
final class TokenGrant {

	/**
	 * Longest lifetime of an access token accepted, in seconds.
	 */
	public const MAX_LIFETIME = 43200;

	/**
	 * Creates the value.
	 *
	 * @param string      $access     The access token.
	 * @param string|null $refresh    The refresh token, null when the answer had none.
	 * @param int         $expires_in Seconds the access token lives.
	 * @param string      $scope      The scopes that were granted, space separated.
	 */
	private function __construct(
		#[\SensitiveParameter] public readonly string $access,
		#[\SensitiveParameter] public readonly ?string $refresh,
		public readonly int $expires_in,
		public readonly string $scope,
	) {
	}

	/**
	 * Reads a decoded answer; null when it is not a grant.
	 *
	 * @param array<array-key, mixed> $body The decoded body.
	 */
	public static function from_response( #[\SensitiveParameter] array $body ): ?self {
		$access     = $body['access_token'] ?? null;
		$refresh    = $body['refresh_token'] ?? null;
		$expires_in = $body['expires_in'] ?? null;
		$scope      = $body['scope'] ?? '';
		$type       = $body['token_type'] ?? '';

		$valid = Secrets::plain( $access, false )
			&& ( null === $refresh || Secrets::plain( $refresh, false ) )
			&& is_int( $expires_in ) && $expires_in >= 1 && $expires_in <= self::MAX_LIFETIME
			&& is_string( $scope ) && 1 === preg_match( '#^[\x21-\x7e ]{0,600}$#D', $scope )
			&& is_string( $type ) && 'bearer' === strtolower( $type );

		if ( ! $valid ) {
			return null;
		}

		return new self( (string) $access, null === $refresh ? null : (string) $refresh, (int) $expires_in, (string) $scope );
	}

	/**
	 * Whether a scope is among the granted ones (the person can untick a scope on the consent screen, and the answer still comes).
	 *
	 * @param string $scope The scope.
	 */
	public function granted( string $scope ): bool {
		return in_array( $scope, explode( ' ', $this->scope ), true );
	}
}
