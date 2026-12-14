<?php
/**
 * One mapping of this installation in the signed status of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * The seven members of an item of "mappings" in the signed status answer (apps/api GoogleMappingService::statusFor() without detail): the identity read from the mapping row itself
 * (mapping, connection, connection revision, provider, property) plus the property label and the advisory state. A mapping that is replaced gets a NEW mapping id, even when the property text is
 * the same. The state is advisory: every report and tool request resolves the policy again on the broker, so "usable" here never replaces the answer of a request.
 *
 * Reading is strict about shape (exactly these members, UUIDs, a positive revision, a known provider and state), and tolerant only about the label, which is display text and no identity: a label
 * that is not a clean text is dropped to null, never shown. The property keeps its text as the broker states it; whether it has the shape the product accepts is judged when a binding is made.
 *
 * A mapping carries neither the account, the product nor the installation frame: the status that holds it does (BrokerStatus), and a binding is made only from that status and one of its usable mappings
 * (BrokerStatus::binding(), BrokerBinding::of()).
 */
final class BrokerMapping {

	/**
	 * The only state that may be pinned.
	 */
	public const USABLE = 'usable';

	private const STATES = array( 'usable', 'needs_reconnect', 'not_connected', 'stale', 'provider_not_granted', 'property_access_removed', 'unavailable' );

	/**
	 * Creates the value; use from_array().
	 *
	 * @param string      $mapping_id          The mapping UUID.
	 * @param string      $connection_id       The connection UUID.
	 * @param int         $connection_revision The revision of the connection the mapping is pinned to.
	 * @param string      $provider            "gsc" or "ga4".
	 * @param string      $property            The property id.
	 * @param string|null $label               The property label, null when none or not clean.
	 * @param string      $state               The advisory state.
	 */
	private function __construct(
		public readonly string $mapping_id,
		public readonly string $connection_id,
		public readonly int $connection_revision,
		public readonly string $provider,
		public readonly string $property,
		public readonly ?string $label,
		public readonly string $state,
	) {
	}

	/**
	 * Reads one item strictly; null for anything unexpected.
	 *
	 * @param mixed $value The decoded item.
	 */
	public static function from_array( mixed $value ): ?self {
		if ( ! BrokerShape::has_exactly( $value, array( 'mapping_id', 'connection_id', 'connection_revision', 'provider', 'property_id', 'property_label', 'state' ) ) ) {
			return null;
		}

		$mapping    = BrokerShape::uuid( $value['mapping_id'] );
		$connection = BrokerShape::uuid( $value['connection_id'] );
		$revision   = BrokerShape::positive( $value['connection_revision'] );
		$property   = BrokerShape::text( $value['property_id'], 512 );
		$provider   = $value['provider'];
		$state      = $value['state'];
		$raw_label  = $value['property_label'];

		if ( null === $mapping || null === $connection || null === $revision || null === $property
			|| ! is_string( $provider ) || ! BrokerProvider::is_known( $provider )
			|| ! is_string( $state ) || ! in_array( $state, self::STATES, true )
			|| ( null !== $raw_label && ! is_string( $raw_label ) ) ) {
			return null;
		}

		return new self( $mapping, $connection, $revision, $provider, $property, null === $raw_label ? null : BrokerShape::text( $raw_label, 512 ), $state );
	}

	/**
	 * The mapping as the seven members from_array() reads, nothing else: the canonical non-secret form a saved status snapshot keeps (BrokerStore). from_array() of this array answers an equal mapping.
	 *
	 * @return array{mapping_id: string, connection_id: string, connection_revision: int, provider: string, property_id: string, property_label: string|null, state: string}
	 */
	public function to_array(): array {
		return array(
			'mapping_id'          => $this->mapping_id,
			'connection_id'       => $this->connection_id,
			'connection_revision' => $this->connection_revision,
			'provider'            => $this->provider,
			'property_id'         => $this->property,
			'property_label'      => $this->label,
			'state'               => $this->state,
		);
	}

	/**
	 * Whether the broker says the mapping can be used now.
	 */
	public function is_usable(): bool {
		return self::USABLE === $this->state;
	}

	/**
	 * Whether this mapping is exactly the target of a binding as far as a mapping can see it: provider, mapping, connection, revision and property. A mapping does not know its account, its product or the
	 * installation frame (they belong to the status that holds it), so those are judged by BrokerStatus::confirms() and, for every later answer, by the provenance (BrokerBinding::accepts()). A mapping
	 * makes no binding by itself: the only way to one is BrokerStatus::binding().
	 *
	 * @param BrokerBinding $binding The binding.
	 */
	public function matches( BrokerBinding $binding ): bool {
		return $this->provider === $binding->provider
			&& $this->mapping_id === $binding->mapping_id
			&& $this->connection_id === $binding->connection_id
			&& $this->connection_revision === $binding->connection_revision
			&& $this->property === $binding->property;
	}
}
