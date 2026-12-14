<?php
/**
 * The one saved status pin of this site at the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * An immutable value made only from a checked BrokerStatus and the exact LOCAL installation frame that status was read under, plus the time of that status and the revision at which the pin was saved. It is what BrokerStore keeps:
 * the frame (backend, API origin, blog, site, installation id and the fingerprint of the public key: BrokerInstallation::to_array()), the five members of the status (BrokerStatus::to_array()), the time of the status and the pin revision. It
 * holds no credential, no token, no key and no provider body, and it is never made from the provenance of a report or a tool answer: of() takes the status the broker itself gave the authority-checked client (BrokerStatus::from_data()).
 *
 * It is a snapshot of one moment. from_array() reads it strictly (closed members, the frame rebuilt by BrokerInstallation::of(), the status rebuilt by BrokerStatus::from_data() under that frame) and never repairs it. Whether it is the
 * identity of THIS site now is a separate, local question (is_local()): the frame it keeps is compared field by field with a frame derived fresh from the local installation, so a clone, a moved site, another blog frame, a changed API origin
 * or a replaced key never matches. Nothing here proves that the account, the product, a mapping or a property is still current at the broker: that takes an explicit synchronization (BrokerStore::refresh()), and binding() answers what
 * the last saved status said.
 *
 * Another status is the same identity (same_identity()) only when it was read under the same frame and names the same account and product; mappings are not part of the identity and may change under an explicit synchronization.
 */
final class BrokerPin {

	private const EARLIEST = 946684800;

	private const LATEST = 4102444800;

	/**
	 * Creates the value; use of() or from_array().
	 *
	 * @param BrokerInstallation $installation The saved installation frame.
	 * @param BrokerStatus       $status       The saved status, read under $installation.
	 * @param int                $observed_at  The Unix time of the status.
	 * @param int                $revision     The revision of the backend document at which this pin was saved.
	 */
	private function __construct(
		public readonly BrokerInstallation $installation,
		public readonly BrokerStatus $status,
		public readonly int $observed_at,
		public readonly int $revision,
	) {
	}

	/**
	 * Makes a pin from a checked status; null unless the status was read under exactly the local frame, the time is a plausible Unix time and the revision is positive.
	 *
	 * @param BrokerStatus       $status      The checked status.
	 * @param BrokerInstallation $local       The installation frame derived fresh from local state (BrokerAuthority::installation()).
	 * @param int                $observed_at The Unix time of the status.
	 * @param int                $revision    The revision the pin is saved at.
	 */
	public static function of( BrokerStatus $status, BrokerInstallation $local, int $observed_at, int $revision ): ?self {
		if ( ! $status->installation->same_as( $local ) || $observed_at < self::EARLIEST || $observed_at > self::LATEST || $revision < 1 ) {
			return null;
		}

		return new self( $local, $status, $observed_at, $revision );
	}

	/**
	 * Reads a stored pin strictly; null for anything unexpected. The frame it names is not compared with the local one here (is_local()).
	 *
	 * @param mixed $data The decoded member.
	 */
	public static function from_array( mixed $data ): ?self {
		if ( ! BrokerShape::has_exactly( $data, array( 'revision', 'observed_at', 'installation', 'status' ) ) ) {
			return null;
		}

		$frame    = $data['installation'];
		$revision = BrokerShape::positive( $data['revision'] );
		$at       = BrokerShape::whole( $data['observed_at'] );

		if ( null === $revision || null === $at || $at < self::EARLIEST || $at > self::LATEST || ! BrokerShape::has_exactly( $frame, array( 'backend', 'api_origin', 'blog_id', 'site_url', 'installation_id', 'key_fingerprint' ) ) ) {
			return null;
		}

		if ( BrokerInstallation::BACKEND !== $frame['backend'] || ! is_string( $frame['api_origin'] ) || ! is_int( $frame['blog_id'] ) || ! is_string( $frame['site_url'] ) || ! is_string( $frame['installation_id'] ) || ! is_string( $frame['key_fingerprint'] ) ) {
			return null;
		}

		$installation = BrokerInstallation::of( $frame['api_origin'], $frame['blog_id'], $frame['site_url'], $frame['installation_id'], $frame['key_fingerprint'] );
		$status       = null === $installation ? null : BrokerStatus::from_data( $data['status'], $installation );

		return null === $installation || null === $status ? null : new self( $installation, $status, $at, $revision );
	}

	/**
	 * Whether the saved frame is exactly the local one: every field of it, the key fingerprint included.
	 *
	 * @param BrokerInstallation $local The installation frame derived fresh from local state.
	 */
	public function is_local( BrokerInstallation $local ): bool {
		return $this->installation->same_as( $local );
	}

	/**
	 * Whether a status is the identity of this pin: read under the same frame and naming the same account and product. A different account, product, installation, key or origin is another identity and is never taken for a refresh of this one.
	 *
	 * @param BrokerStatus $status The other status.
	 */
	public function same_identity( BrokerStatus $status ): bool {
		return $this->installation->same_as( $status->installation )
			&& $this->status->account_id === $status->account_id
			&& $this->status->product_id === $status->product_id;
	}

	/**
	 * The binding of one provider as the last saved status stated it (BrokerStatus::binding()); null when that status had none that is usable. It is no claim that the mapping is current at the broker now.
	 *
	 * @param string $provider The provider.
	 */
	public function binding( string $provider ): ?BrokerBinding {
		return $this->status->binding( $provider );
	}

	/**
	 * The pin as the plain, non-secret data that is stored.
	 *
	 * @return array{revision: int, observed_at: int, installation: array{backend: string, api_origin: string, blog_id: int, site_url: string, installation_id: string, key_fingerprint: string}, status: array<string, mixed>}
	 */
	public function to_array(): array {
		return array(
			'revision'     => $this->revision,
			'observed_at'  => $this->observed_at,
			'installation' => $this->installation->to_array(),
			'status'       => $this->status->to_array(),
		);
	}
}
