<?php
/**
 * The signed status of this installation at the central Google broker, read strictly: its own scope, whether the broker is enabled and its mappings.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * The "data" of GET /v1/installations/{uuid}/google/status as the accepted platform API sends it (apps/api GoogleReportController::installationStatus() and the OpenAPI operation
 * getGoogleInstallationStatus, after the signed status scope change of task_a7e9d306f87c): five members (plus two optional ones, CONTRACT.md §7: the masked "account_label" of the connected Google account and its "services", {search_console, analytics}, read when present and absent for a broker that does not state them), the installation id, the account id and the product id of the authenticated
 * installation record (strict lowercase UUIDs), whether the broker is enabled at all, and the mappings of THIS installation (at most one per provider). The broker takes the account and the
 * product from the very record that was looked up by the path id and whose own key verified the request, never from the request, a mapping or a connection, and it rechecks that record and its key after it
 * read the mappings. Nothing here is a credential or data of another site; the account label is the broker's masked text (for example s***o@example.com), shown escaped and never used to decide anything.
 *
 * It is a snapshot of one moment: the window between the broker's last check and the answer cannot be closed, and the state of each mapping is advisory. The answer carries no signature of its own, so what holds
 * it is the transport (the pinned API origin, no redirect) and the identity recheck the client makes after every answer, which discards it when the installation frame changed. A status of the earlier
 * contract (three members, no scope) is not read at all and is never completed from anything else.
 *
 * The status keeps the exact installation frame it was read under (including the public key fingerprint of that moment), its account and its product. It is the ONLY source of the scope of a binding: binding() makes
 * the binding of a provider from the scope and the mapping of this very status, and confirms() holds a binding only against a status read under the same frame with the same scope and the very same mapping. A
 * scope is never an argument and never copied from the provenance of a report or tool outcome, which is what a binding is checked against and so cannot be its source. Pinning the first scope, keeping it and
 * treating a later status that names another account or product as another identity (confirms() answers false for it) is the work of the integration that owns storage; nothing here persists or re-pins anything.
 *
 * Reading refuses an answer of another installation, an unknown or extra member, a missing one, an account or product that is not a lowercase UUID, a second mapping of one provider and more mappings than providers;
 * nothing is repaired or defaulted.
 */
final class BrokerStatus {

	/**
	 * Creates the value; use from_data().
	 *
	 * @param BrokerInstallation $installation    The installation frame the status was read under.
	 * @param string             $installation_id The installation of the answer.
	 * @param string             $account_id      The account of the installation record, as the answer states it.
	 * @param string             $product_id      The product of the installation record, as the answer states it.
	 * @param bool               $google_enabled  Whether the broker is enabled.
	 * @param array              $mappings        The mappings of the installation.
	 * @param string|null        $account_label   The masked label of the connected Google account (an optional member of the answer), null when the answer has none.
	 * @param array|null         $services        Whether Search Console and Analytics are allowed on the connected account (an optional member), null when the answer has none.
	 *
	 * @phpstan-param list<BrokerMapping> $mappings
	 * @phpstan-param array{search_console: bool, analytics: bool, search_console_write?: bool, site_verification?: bool, adsense?: bool}|null $services
	 */
	private function __construct(
		public readonly BrokerInstallation $installation,
		public readonly string $installation_id,
		public readonly string $account_id,
		public readonly string $product_id,
		public readonly bool $google_enabled,
		public readonly array $mappings,
		public readonly ?string $account_label = null,
		public readonly ?array $services = null,
	) {
	}

	/**
	 * Reads the "data" member strictly; null for anything unexpected.
	 *
	 * @param mixed              $data         The decoded member.
	 * @param BrokerInstallation $installation The installation the request was made for.
	 */
	public static function from_data( mixed $data, BrokerInstallation $installation ): ?self {
		$required = array( 'installation_id', 'account_id', 'product_id', 'google_enabled', 'mappings' );

		// The five members are required; "account_label" and "services" (CONTRACT.md §7) are the only optional ones: absent they change nothing, present they are read as strictly as the rest, and any other member is refused.
		if ( ! BrokerShape::is_map( $data ) || array_diff( $required, array_keys( $data ) ) !== array() || array_diff( array_keys( $data ), $required, array( 'account_label', 'services' ) ) !== array() ) {
			return null;
		}

		$label    = null;
		$services = null;

		if ( array_key_exists( 'account_label', $data ) ) {
			$label = BrokerShape::text( $data['account_label'], 254 );

			if ( null === $label ) {
				return null;
			}
		}

		if ( array_key_exists( 'services', $data ) ) {
			$given = $data['services'];

			// The two original members are required; the three of the one-submission scope set (CONTRACT.md §7: the full Search Console scope, Site Verification, AdSense) are optional, each a boolean, kept only when stated.
			if ( ! BrokerShape::is_map( $given ) || array_diff( array( 'search_console', 'analytics' ), array_keys( $given ) ) !== array() || array_diff( array_keys( $given ), array( 'search_console', 'analytics', 'search_console_write', 'site_verification', 'adsense' ) ) !== array() ) {
				return null;
			}

			$services = array();

			foreach ( array( 'search_console', 'analytics', 'search_console_write', 'site_verification', 'adsense' ) as $name ) {
				if ( ! array_key_exists( $name, $given ) ) {
					continue;
				}

				if ( ! is_bool( $given[ $name ] ) ) {
					return null;
				}

				$services[ $name ] = $given[ $name ];
			}
		}

		$account = BrokerShape::uuid( $data['account_id'] );
		$product = BrokerShape::uuid( $data['product_id'] );

		if ( $data['installation_id'] !== $installation->installation_id || null === $account || null === $product || ! is_bool( $data['google_enabled'] ) ) {
			return null;
		}

		$items = $data['mappings'];

		if ( ! is_array( $items ) || ! array_is_list( $items ) || count( $items ) > count( BrokerProvider::ids() ) ) {
			return null;
		}

		$mappings = array();
		$seen     = array();

		foreach ( $items as $item ) {
			$mapping = BrokerMapping::from_array( $item );

			if ( null === $mapping || isset( $seen[ $mapping->provider ] ) ) {
				return null;
			}

			$seen[ $mapping->provider ] = true;
			$mappings[]                 = $mapping;
		}

		return new self( $installation, $data['installation_id'], $account, $product, $data['google_enabled'], $mappings, $label, $services );
	}

	/**
	 * The status as the five members from_data() reads, nothing else: the canonical non-secret form a saved snapshot keeps (BrokerStore). The installation frame is not a member of the answer and is saved beside it by the
	 * store; from_data() of this array and that frame answers an equal status. It carries no credential, no Google account label and no raw body.
	 *
	 * @return array{installation_id: string, account_id: string, product_id: string, google_enabled: bool, mappings: list<array{mapping_id: string, connection_id: string, connection_revision: int, provider: string, property_id: string, property_label: string|null, state: string}>, account_label?: string, services?: array{search_console: bool, analytics: bool, search_console_write?: bool, site_verification?: bool, adsense?: bool}}
	 */
	public function to_array(): array {
		$data = array(
			'installation_id' => $this->installation_id,
			'account_id'      => $this->account_id,
			'product_id'      => $this->product_id,
			'google_enabled'  => $this->google_enabled,
			'mappings'        => array_map( static fn ( BrokerMapping $mapping ): array => $mapping->to_array(), $this->mappings ),
		);

		// The optional members are kept only when the answer had them, so a status without them is saved exactly as before.
		if ( null !== $this->account_label ) {
			$data['account_label'] = $this->account_label;
		}

		if ( null !== $this->services ) {
			$data['services'] = $this->services;
		}

		return $data;
	}

	/**
	 * The mapping of a provider, if the installation has one.
	 *
	 * @param string $provider The provider.
	 */
	public function mapping( string $provider ): ?BrokerMapping {
		foreach ( $this->mappings as $mapping ) {
			if ( $mapping->provider === $provider ) {
				return $mapping;
			}
		}

		return null;
	}

	/**
	 * The binding of one provider, made from this status alone: its installation frame, its account and product, and the mapping it holds for the provider. Null unless the broker is enabled, the installation has
	 * a mapping of that provider, the mapping is usable and its property has the shape the product accepts for the provider (BrokerBinding::of()). There is no other way to a binding and no scope to pass; whatever is
	 * pinned with it is compared exactly with the provenance of every later answer and is held by confirms() against a fresh status.
	 *
	 * @param string $provider The provider.
	 */
	public function binding( string $provider ): ?BrokerBinding {
		$mapping = $this->mapping( $provider );

		return null === $mapping ? null : BrokerBinding::of( $this, $mapping );
	}

	/**
	 * Whether this snapshot still holds a binding: it was read under the very installation frame of the binding (key fingerprint included), names the very account and product of the binding, the broker is
	 * enabled and the mapping of the provider is exactly the pinned one (same mapping UUID, connection, revision and property) and usable. This is the check a result must pass again immediately before it is
	 * stored or shown as current, because a property that was chosen again under a new mapping is another target even when its text is the same, and an installation that now belongs to another account or product
	 * is another identity. It holds exactly what binding() would make from this status: a binding is confirmed by a fresh status read, never by the installation id alone.
	 *
	 * @param BrokerBinding $binding The binding.
	 */
	public function confirms( BrokerBinding $binding ): bool {
		$mapping = $this->mapping( $binding->provider );

		return $this->google_enabled
			&& $this->installation->same_as( $binding->installation )
			&& $this->account_id === $binding->account_id
			&& $this->product_id === $binding->product_id
			&& null !== $mapping
			&& $mapping->is_usable()
			&& $mapping->matches( $binding );
	}
}
