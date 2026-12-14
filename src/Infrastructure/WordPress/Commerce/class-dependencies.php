<?php
/**
 * Detection of the optional shop plugins.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use MagneroSEO\Domain\Commerce\Dependency;

/**
 * Detects WooCommerce and Easy Digital Downloads: active (version constant and product function present), installed (plugin file in
 * the admin plugin list) or missing. Nothing is cached, loaded or activated; no version support is claimed.
 */
final class Dependencies {

	/**
	 * The plugin files that count as installed, by dependency id.
	 */
	private const FILES = array(
		Dependency::WOOCOMMERCE => array( 'woocommerce/woocommerce.php' ),
		Dependency::EDD         => array( 'easy-digital-downloads/easy-digital-downloads.php', 'easy-digital-downloads-pro/easy-digital-downloads.php' ),
	);

	/**
	 * Creates the detector.
	 *
	 * @param Functions $api The door to functions and constants.
	 */
	public function __construct( private readonly Functions $api ) {
	}

	/**
	 * Whether WooCommerce is active (version constant and product function present), without consulting get_plugins().
	 */
	public function is_woocommerce_active(): bool {
		return is_string( $this->api->constant( 'WC_VERSION' ) ) && $this->api->has( 'wc_get_product' );
	}

	/**
	 * Whether Easy Digital Downloads is active (version constant and download function present), without consulting get_plugins().
	 */
	public function is_edd_active(): bool {
		return is_string( $this->api->constant( 'EDD_VERSION' ) ) && $this->api->has( 'edd_get_download' );
	}

	/**
	 * The state of WooCommerce.
	 */
	public function woocommerce(): Dependency {
		$version = $this->api->constant( 'WC_VERSION' );

		if ( is_string( $version ) && $this->api->has( 'wc_get_product' ) ) {
			return Dependency::create( Dependency::WOOCOMMERCE, Dependency::ACTIVE, $version );
		}

		return Dependency::create( Dependency::WOOCOMMERCE, $this->is_installed( Dependency::WOOCOMMERCE ) ? Dependency::INSTALLED : Dependency::MISSING );
	}

	/**
	 * The state of Easy Digital Downloads.
	 */
	public function edd(): Dependency {
		$version = $this->api->constant( 'EDD_VERSION' );

		if ( is_string( $version ) && $this->api->has( 'edd_get_download' ) ) {
			return Dependency::create( Dependency::EDD, Dependency::ACTIVE, $version );
		}

		return Dependency::create( Dependency::EDD, $this->is_installed( Dependency::EDD ) ? Dependency::INSTALLED : Dependency::MISSING );
	}

	/**
	 * Both, by id.
	 *
	 * @return array<string, Dependency>
	 */
	public function all(): array {
		return array(
			Dependency::WOOCOMMERCE => $this->woocommerce(),
			Dependency::EDD         => $this->edd(),
		);
	}

	/**
	 * Whether a plugin file of the dependency is in the list of installed plugins (admin only; false when the list is not there).
	 *
	 * @param string $id The dependency id.
	 */
	private function is_installed( string $id ): bool {
		$plugins = $this->api->call( 'get_plugins' );

		if ( ! is_array( $plugins ) ) {
			return false;
		}

		foreach ( self::FILES[ $id ] as $file ) {
			if ( isset( $plugins[ $file ] ) ) {
				return true;
			}
		}

		return false;
	}
}
