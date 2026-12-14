<?php
/**
 * The identity of this site as the central Google broker knows it: the backend, the trusted API origin, the blog and its canonical address, the installation id and the fingerprint of the public signing key.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use MagneroSEO\Infrastructure\WordPress\Platform\PlatformConfig;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformCrypto;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformSite;

/**
 * An immutable value made from facts the plugin can vouch for itself, and from nothing the broker said: the backend word, the API origin of the operator configuration, the id of the blog
 * (the frame of a multisite request), the canonical address of that blog (PlatformSite), the id of the installation (the UUID the platform gave when the pairing was approved) and the fingerprint of the
 * PUBLIC half of the signing key the site holds for that installation. It is the part of a pinned target that a later PlatformService integration can re-derive at any time
 * (BrokerAuthority::installation()), so two moments can be compared field by field: a site that moved, a reset, a different blog frame, a changed API origin, a re-paired installation or a key that was
 * reset or replaced under the SAME installation id is a different identity and never the one a request was pinned to.
 *
 * The key fingerprint is a LOCAL frame, not a statement of the broker: it is the full lowercase SHA-256 hex (64 characters) of the 32 raw bytes of the Ed25519 public key, and the broker's answers do not
 * carry it (the provenance of an outcome names no key). It is only as good as the moment it was derived: the later implementation has to derive it fresh from the stored public key in
 * installation() and again in sign(), and there prove that the sealed secret key is the pair of that public key (PlatformCrypto::is_pair()) before it signs; a fingerprint that is merely read back from
 * the value pinned earlier proves nothing. Its form is checked here (fingerprint_of() takes the public key as stored, base64url of exactly 32 bytes, and no other length; a secret key is 64 bytes and
 * is refused); that it is a point of the curve, or the key the broker registered, is decided by the signer's pair check and by the broker's verification, not here.
 *
 * It holds no secret key, no token and no pairing secret, and nothing in it opens anything: the fingerprint is a one-way digest of the public key and is safe in data, a log or a cache label. The account
 * id and the product id of the platform are not part of it: the plugin does not learn them from the pairing and cannot vouch for them itself. The broker states them in the signed status, and BrokerStatus keeps
 * them beside the exact frame it was read under; a BrokerBinding then holds this frame together with them (see BrokerStatus::binding()).
 */
final class BrokerInstallation {

	/**
	 * The one backend word of this adapter: the central Google broker of the platform. A saved direct connection (the client ID and secret of the owner) is another backend, with another identity.
	 */
	public const BACKEND = 'central';

	/**
	 * Creates the value; use of().
	 *
	 * @param string $api_origin      The trusted API origin of the configuration.
	 * @param int    $blog_id         The id of the blog.
	 * @param string $site_url        The canonical address of the blog.
	 * @param string $installation_id The UUID of the installation.
	 * @param string $key_fingerprint The fingerprint of the public signing key.
	 */
	private function __construct(
		public readonly string $api_origin,
		public readonly int $blog_id,
		public readonly string $site_url,
		public readonly string $installation_id,
		public readonly string $key_fingerprint,
	) {
	}

	/**
	 * Makes an identity; null when a part is not what it must be.
	 *
	 * @param string $api_origin      The API origin (scheme://host[:port], no path) of the configuration.
	 * @param int    $blog_id         The id of the blog, 1 or more.
	 * @param string $site_url        The canonical address of the blog, as PlatformSite makes it.
	 * @param string $installation_id The installation id, a lowercase UUID.
	 * @param string $key_fingerprint The fingerprint of the public signing key: 64 lowercase hexadecimal characters, as fingerprint_of() makes it.
	 */
	public static function of( string $api_origin, int $blog_id, string $site_url, string $installation_id, string $key_fingerprint ): ?self {
		$valid = '' !== $api_origin && PlatformConfig::origin_of( $api_origin ) === $api_origin
			&& $blog_id >= 1
			&& '' !== $site_url && strlen( $site_url ) <= PlatformSite::MAX_LENGTH && null !== PlatformSite::origin( $site_url )
			&& null !== BrokerShape::uuid( $installation_id )
			&& 1 === preg_match( '/^[0-9a-f]{64}$/D', $key_fingerprint );

		return $valid ? new self( $api_origin, $blog_id, $site_url, $installation_id, $key_fingerprint ) : null;
	}

	/**
	 * The fingerprint of a public signing key: the full lowercase SHA-256 hex of the decoded 32 raw bytes. Pure: no storage, no sodium and no network. Null for anything that is not the public key as
	 * the plugin stores it (strict base64url without padding, exactly 32 bytes), including a secret key.
	 *
	 * @param string $public_key The public key, base64url (the "public" member of the key of PlatformState).
	 */
	public static function fingerprint_of( string $public_key ): ?string {
		$raw = PlatformCrypto::decode_exact( $public_key, 32 );

		return null === $raw ? null : hash( 'sha256', $raw );
	}

	/**
	 * Whether the other identity is this one, field by field, the key fingerprint included.
	 *
	 * @param self $other The other identity.
	 */
	public function same_as( self $other ): bool {
		return $this->api_origin === $other->api_origin
			&& $this->blog_id === $other->blog_id
			&& $this->site_url === $other->site_url
			&& $this->installation_id === $other->installation_id
			&& $this->key_fingerprint === $other->key_fingerprint;
	}

	/**
	 * The identity as plain data, without any secret (the fingerprint is the digest of the public key).
	 *
	 * @return array{backend: string, api_origin: string, blog_id: int, site_url: string, installation_id: string, key_fingerprint: string}
	 */
	public function to_array(): array {
		return array(
			'backend'         => self::BACKEND,
			'api_origin'      => $this->api_origin,
			'blog_id'         => $this->blog_id,
			'site_url'        => $this->site_url,
			'installation_id' => $this->installation_id,
			'key_fingerprint' => $this->key_fingerprint,
		);
	}
}
