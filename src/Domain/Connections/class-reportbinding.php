<?php
/**
 * The identity a report is asked under: service, site, client, authorization, scope and property.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * What a report call is bound to, as plain non-secret data: the service, the site (the blog), the Google client (as a fingerprint of its ID: 16 hexadecimal characters of a
 * hash, never the ID itself and never the secret), the authorization the connection was made under (16 hexadecimal characters), the scope Google granted and the property that
 * was chosen under that authorization (empty for the identity of a token, which belongs to the authorization and to no property). An immutable value, made from ONE reading of the
 * configuration, so the target of a report (the authorization and the property it is asked for) and the grant that a token came from can be compared field by field without any
 * of them being re-read at another moment.
 *
 * It holds nothing that opens anything: no token, no refresh token, no client secret and no client ID. to_array() is safe for a log, a cache label or a transport (it is not used
 * for the key of the stored reports, which has its own form). Two identities are the SAME GRANT when the service, the site, the client, the authorization and the scope are equal,
 * and the SAME TARGET when, in addition, the property is equal: a token is used for a report only under the same target it was selected for, and a result is published only while
 * the target is still the one the report was asked under.
 */
final class ReportBinding {

	/**
	 * Creates the value; use of().
	 *
	 * @param string $service       The service id.
	 * @param int    $site          The ID of the site.
	 * @param string $authorization The 16 hexadecimal characters of the authorization.
	 * @param string $client        The fingerprint of the client ID.
	 * @param string $scope         The scope Google granted.
	 * @param string $property      The property, an empty text for none.
	 */
	private function __construct(
		public readonly string $service,
		public readonly int $site,
		public readonly string $authorization,
		public readonly string $client,
		public readonly string $scope,
		public readonly string $property,
	) {
	}

	/**
	 * Makes an identity; null when a part is not what it must be (an unknown service, a client ID, an authorization, a scope or a property of another shape).
	 *
	 * @param string $service       The service id.
	 * @param int    $site          The ID of the site.
	 * @param string $authorization The 16 hexadecimal characters of the authorization.
	 * @param string $client_id     The client ID of the configuration (it is turned into a fingerprint and not kept).
	 * @param string $scope         The scope Google granted.
	 * @param string $property      The property chosen under the authorization, an empty text for none.
	 */
	public static function of( string $service, int $site, string $authorization, string $client_id, string $scope, string $property = '' ): ?self {
		$valid = Service::is_known( $service ) && $site >= 0
			&& 1 === preg_match( '/^[0-9a-f]{16}$/D', $authorization )
			&& Config::is_client_id( $client_id )
			&& 1 === preg_match( '#^[\x21-\x7e ]{0,300}$#D', $scope )
			&& ( '' === $property || Service::is_property( $service, $property ) );

		return $valid ? new self( $service, $site, $authorization, substr( hash( 'sha256', 'magneroseo-report-client|' . $client_id ), 0, 16 ), $scope, $property ) : null;
	}

	/**
	 * Whether the other identity is the same grant: the same service, site, client, authorization and scope (the property is not looked at).
	 *
	 * @param self $other The other identity.
	 */
	public function same_grant( self $other ): bool {
		return $this->service === $other->service
			&& $this->site === $other->site
			&& $this->client === $other->client
			&& $this->authorization === $other->authorization
			&& $this->scope === $other->scope;
	}

	/**
	 * Whether the other identity is the same target: the same grant and the same property.
	 *
	 * @param self $other The other identity.
	 */
	public function same_target( self $other ): bool {
		return $this->same_grant( $other ) && $this->property === $other->property;
	}

	/**
	 * The identity as plain data, without any secret.
	 *
	 * @return array{service: string, site: int, client: string, authorization: string, scope: string, property: string}
	 */
	public function to_array(): array {
		return array(
			'service'       => $this->service,
			'site'          => $this->site,
			'client'        => $this->client,
			'authorization' => $this->authorization,
			'scope'         => $this->scope,
			'property'      => $this->property,
		);
	}
}
