<?php
/**
 * The exact target a broker request is pinned to: the installation, the account and product, the mapping, the connection and its revision, and the provider property.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * An immutable value, complete before it exists: the installation frame (BrokerInstallation: backend, API origin, blog, site, installation and the fingerprint of the public signing key), the
 * provider, the account UUID and the product UUID of the platform, the exact mapping UUID, the connection UUID with its revision, and the property. A property can be chosen again under a newly created
 * mapping with the same text, so the property text never identifies the target by itself. A local cache key, a queued unit or a stored result that is made for a binding carries namespace_id(), which
 * differs whenever any of these differs.
 *
 * The scope is mandatory and exact. The account id and the product id are valid UUIDs, and they are compared exactly with the provenance of an answer (accepts()) and with another binding
 * (same_target()): there is no unknown scope, no "first answer fills it in" and no wildcard. A binding is made BEFORE the first report or tool request and the answer is checked against it; the
 * payload being accepted is never the source of what it is checked against. The scope has exactly one source: the signed status of the broker, which states the account and the product of the authenticated
 * installation record (BrokerStatus). of() therefore takes that checked status and one mapping it holds, and nothing else: there is no scope argument, and the account or product of an outcome's provenance
 * cannot enter. The binding keeps the installation frame the status was read under, so a status read under another frame (a reset key included) never confirms it; BrokerStatus::confirms() holds it
 * again against a fresh status (docs/implementation/wp-google-broker-foundation-20261024.md).
 *
 * It holds nothing that opens anything: no key, no token, no Google client id and no subject. A binding is never made from a Google client id (the direct ReportBinding is another value for another
 * backend, and nothing here is passed through it).
 */
final class BrokerBinding {

	/**
	 * Creates the value; use of() (through BrokerStatus::binding()).
	 *
	 * @param BrokerInstallation $installation        The installation frame.
	 * @param string             $provider            The provider.
	 * @param string             $mapping_id          The mapping UUID.
	 * @param string             $connection_id       The connection UUID.
	 * @param int                $connection_revision The revision of the connection the mapping is pinned to.
	 * @param string             $property            The property of the provider.
	 * @param string             $account_id          The account UUID.
	 * @param string             $product_id          The product UUID.
	 */
	private function __construct(
		public readonly BrokerInstallation $installation,
		public readonly string $provider,
		public readonly string $mapping_id,
		public readonly string $connection_id,
		public readonly int $connection_revision,
		public readonly string $property,
		public readonly string $account_id,
		public readonly string $product_id,
	) {
	}

	/**
	 * Makes the binding of one mapping of a checked status; null unless the broker is enabled, the mapping is the very one this status holds for its provider (the same object, not an equal one), it is usable
	 * and its property has the shape the product accepts for the provider. Everything else is taken from the status and nowhere else: the installation frame it was read under and the account and the product it names.
	 * The shape of the UUIDs, the provider and the revision was already checked when the status and its mappings were read (their constructors are private), so nothing is passed in that could differ from what
	 * the broker stated. Use BrokerStatus::binding().
	 *
	 * @param BrokerStatus  $status  The checked status.
	 * @param BrokerMapping $mapping A mapping of that status.
	 */
	public static function of( BrokerStatus $status, BrokerMapping $mapping ): ?self {
		$valid = $status->google_enabled
			&& $status->mapping( $mapping->provider ) === $mapping
			&& $mapping->is_usable()
			&& BrokerProvider::is_property( $mapping->provider, $mapping->property );

		return $valid ? new self( $status->installation, $mapping->provider, $mapping->mapping_id, $mapping->connection_id, $mapping->connection_revision, $mapping->property, $status->account_id, $status->product_id ) : null;
	}

	/**
	 * Whether the provenance of an answer is exactly this target: the same installation, account, product, mapping, connection and revision, every one of them. Anything else (a mapping that was
	 * replaced, a connection that moved on, another account or product, another installation) is an answer of another identity.
	 *
	 * @param BrokerProvenance $provenance The provenance of an answer.
	 */
	public function accepts( BrokerProvenance $provenance ): bool {
		return $provenance->installation_id === $this->installation->installation_id
			&& $provenance->account_id === $this->account_id
			&& $provenance->product_id === $this->product_id
			&& $provenance->mapping_id === $this->mapping_id
			&& $provenance->connection_id === $this->connection_id
			&& $provenance->connection_revision === $this->connection_revision;
	}

	/**
	 * Whether the other binding is the same target, every part of it: the same installation frame (key fingerprint included), provider, account, product, mapping, connection, revision and property.
	 *
	 * @param self $other The other binding.
	 */
	public function same_target( self $other ): bool {
		return $this->installation->same_as( $other->installation )
			&& $this->provider === $other->provider
			&& $this->account_id === $other->account_id
			&& $this->product_id === $other->product_id
			&& $this->mapping_id === $other->mapping_id
			&& $this->connection_id === $other->connection_id
			&& $this->connection_revision === $other->connection_revision
			&& $this->property === $other->property;
	}

	/**
	 * The local service id of the provider ("search_console" for "gsc").
	 */
	public function service(): string {
		return (string) BrokerProvider::service( $this->provider );
	}

	/**
	 * The namespace of everything stored or queued for this target: 32 hexadecimal characters of the SHA-256 of the backend, API origin, blog, site, installation, public key fingerprint, provider,
	 * account, product, mapping, connection, revision and property, joined by "\n" after the label "magneroseo-broker-binding-v2". A different backend, origin, site, installation, signing key, account,
	 * product, mapping, connection revision or property is a different namespace, so a cache, a queued unit or a history made under another identity (or under the direct backend, which has no such value)
	 * is never read for this one. The signing key is part of it on purpose: a key that was reset or replaced under the same installation id leaves nothing reachable that was stored under the old one.
	 */
	public function namespace_id(): string {
		return substr(
			hash(
				'sha256',
				implode(
					"\n",
					array(
						'magneroseo-broker-binding-v2',
						BrokerInstallation::BACKEND,
						$this->installation->api_origin,
						(string) $this->installation->blog_id,
						$this->installation->site_url,
						$this->installation->installation_id,
						$this->installation->key_fingerprint,
						$this->provider,
						$this->account_id,
						$this->product_id,
						$this->mapping_id,
						$this->connection_id,
						(string) $this->connection_revision,
						$this->property,
					)
				)
			),
			0,
			32
		);
	}

	/**
	 * The binding as plain data, without any secret (safe for a log, a cache label or a transport; the key is present only as the fingerprint of its public half).
	 *
	 * @return array{backend: string, api_origin: string, blog_id: int, site_url: string, installation_id: string, key_fingerprint: string, provider: string, mapping_id: string, connection_id: string, connection_revision: int, property: string, account_id: string, product_id: string}
	 */
	public function to_array(): array {
		return $this->installation->to_array() + array(
			'provider'            => $this->provider,
			'mapping_id'          => $this->mapping_id,
			'connection_id'       => $this->connection_id,
			'connection_revision' => $this->connection_revision,
			'property'            => $this->property,
			'account_id'          => $this->account_id,
			'product_id'          => $this->product_id,
		);
	}
}
