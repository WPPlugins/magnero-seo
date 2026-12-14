<?php
/**
 * The scope identity the broker states for the row of a report or a tool operation that answered.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * The six values of the "provenance" member of every report and tool outcome (all four states, pending and failed included): account, product, installation, mapping, connection and the
 * revision of the connection. The broker reads them from the immutable columns of the stored row that answered, never from the mapping that is current later, so they say which mapping and
 * which connection revision the answer belongs to. They are an echo and not an enforcement: the broker cannot know what this site pinned, so the comparison with the pinned target is
 * this side's job (BrokerBinding::accepts(), against all six values, with an exact scope pinned before the request), and an answer of another identity is discarded before anything of it is returned. A
 * provenance is never the source of a binding: the account and product of an answer are checked against what was pinned, and are never copied into it.
 */
final class BrokerProvenance {

	/**
	 * Creates the value; use from_array().
	 *
	 * @param string $account_id          The account.
	 * @param string $product_id          The product.
	 * @param string $installation_id     The installation.
	 * @param string $mapping_id          The mapping.
	 * @param string $connection_id       The connection.
	 * @param int    $connection_revision The revision of the connection.
	 */
	private function __construct(
		public readonly string $account_id,
		public readonly string $product_id,
		public readonly string $installation_id,
		public readonly string $mapping_id,
		public readonly string $connection_id,
		public readonly int $connection_revision,
	) {
	}

	/**
	 * Reads the member strictly: exactly the six members, five lowercase UUIDs and a positive integer; null for anything else.
	 *
	 * @param mixed $value The decoded member.
	 */
	public static function from_array( mixed $value ): ?self {
		if ( ! BrokerShape::has_exactly( $value, array( 'account_id', 'product_id', 'installation_id', 'mapping_id', 'connection_id', 'connection_revision' ) ) ) {
			return null;
		}

		$account      = BrokerShape::uuid( $value['account_id'] );
		$product      = BrokerShape::uuid( $value['product_id'] );
		$installation = BrokerShape::uuid( $value['installation_id'] );
		$mapping      = BrokerShape::uuid( $value['mapping_id'] );
		$connection   = BrokerShape::uuid( $value['connection_id'] );
		$revision     = BrokerShape::positive( $value['connection_revision'] );

		if ( null === $account || null === $product || null === $installation || null === $mapping || null === $connection || null === $revision ) {
			return null;
		}

		return new self( $account, $product, $installation, $mapping, $connection, $revision );
	}

	/**
	 * The provenance as plain data.
	 *
	 * @return array{account_id: string, product_id: string, installation_id: string, mapping_id: string, connection_id: string, connection_revision: int}
	 */
	public function to_array(): array {
		return array(
			'account_id'          => $this->account_id,
			'product_id'          => $this->product_id,
			'installation_id'     => $this->installation_id,
			'mapping_id'          => $this->mapping_id,
			'connection_id'       => $this->connection_id,
			'connection_revision' => $this->connection_revision,
		);
	}
}
