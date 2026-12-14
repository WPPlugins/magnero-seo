<?php
/**
 * The compatibility declarations of this plugin for the features WooCommerce asks plugins about.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Throwable;

/**
 * Declares to WooCommerce, in its own "before_woocommerce_init" action and only through its own FeaturesUtil::declare_compatibility(), the features that this plugin has been REVIEWED
 * against, and nothing else. A declaration is a statement of the plugin as a whole that the shop owner and WooCommerce read as "this was looked at", so the rule is the reverse of
 * a default: a feature is declared only when it is in the reviewed list, and the list is the result of a review of the integration that actually exists, not a conclusion drawn from
 * the absence of an order function.
 *
 * Status: REVIEWED holds the custom order tables (high-performance order storage) only. The whole plugin source was searched for any order access (no WC_Order, no order function, no order post
 * type or order table, no order hook or REST route: the WooCommerce touchpoints are products, variations, terms, review comments, page IDs and structured data filters, see
 * docs/COMMERCE_IMPLEMENTATION_PROGRESS.md), so it never reads or writes an order, wherever WooCommerce stores it. The Cart and Checkout blocks are NOT declared: nothing has been reviewed or run
 * against them, and WooCommerce keeps showing that feature as undeclared for this plugin. To declare another feature, the owner of the whole plugin reviews every family for it, records the
 * evidence, puts the feature in REVIEWED (or hands the list to the constructor) and has it run against WooCommerce with the feature on; this class needs no other change. The main plugin file
 * is handed in by the one that wires the plugin; without it nothing can be declared.
 *
 * Register it from the bootstrap whatever the commerce module's switch says: a declaration about the plugin must not depend on a preference of one module. Registering it again changes nothing.
 */
final class WooCompatibility {

	/**
	 * WooCommerce's feature of the custom order tables (high-performance order storage).
	 */
	public const CUSTOM_ORDER_TABLES = 'custom_order_tables';

	/**
	 * WooCommerce's feature of the Cart and Checkout blocks.
	 */
	public const CART_CHECKOUT_BLOCKS = 'cart_checkout_blocks';

	/**
	 * The features this class knows how to declare; a feature that is not named here is never declared, whatever the reviewed list holds.
	 */
	public const FEATURES = array( self::CUSTOM_ORDER_TABLES, self::CART_CHECKOUT_BLOCKS );

	/**
	 * The features the whole plugin has been reviewed against: see the class description.
	 */
	public const REVIEWED = array( self::CUSTOM_ORDER_TABLES );

	/**
	 * The class of WooCommerce that declares compatibility.
	 */
	private const UTIL = 'Automattic\WooCommerce\Utilities\FeaturesUtil';

	/**
	 * Creates the declarations.
	 *
	 * @param string   $plugin_file The path of the main file of this plugin as WordPress knows it; an empty text declares nothing.
	 * @param string[] $reviewed    The features that were reviewed; the ones that are not in FEATURES are ignored.
	 */
	public function __construct(
		private readonly string $plugin_file = '',
		private readonly array $reviewed = self::REVIEWED,
	) {
	}

	/**
	 * Hooks the declaration. Hooking again changes nothing.
	 */
	public function register(): void {
		add_action( 'before_woocommerce_init', array( $this, 'declare_features' ) );
	}

	/**
	 * The features that are declared when WooCommerce asks: the reviewed ones that this class knows, in the order of FEATURES.
	 *
	 * @return string[]
	 */
	public function declared(): array {
		return array_values( array_filter( self::FEATURES, fn ( string $feature ): bool => in_array( $feature, $this->reviewed, true ) ) );
	}

	/**
	 * The features that are not declared (not reviewed), in the order of FEATURES: the ones a screen or a tool says are "not claimed".
	 *
	 * @return string[]
	 */
	public function pending(): array {
		return array_values( array_diff( self::FEATURES, $this->declared() ) );
	}

	/**
	 * Declares each reviewed feature as compatible. It runs in WooCommerce's "before_woocommerce_init" action, the only moment WooCommerce accepts a declaration; the call is made only when
	 * WooCommerce's class is there, and nothing it does is thrown into the request.
	 */
	public function declare_features(): void {
		$declared = $this->declared();

		if ( '' === $this->plugin_file || array() === $declared || ! class_exists( self::UTIL ) || ! is_callable( array( self::UTIL, 'declare_compatibility' ) ) ) {
			return;
		}

		try {
			foreach ( $declared as $feature ) {
				call_user_func( array( self::UTIL, 'declare_compatibility' ), $feature, $this->plugin_file, true );
			}
		} catch ( Throwable ) {
			return;
		}
	}
}
