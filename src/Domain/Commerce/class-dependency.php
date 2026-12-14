<?php
/**
 * What is known about an optional shop plugin on the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

use InvalidArgumentException;

/**
 * The state of one optional shop plugin (WooCommerce or Easy Digital Downloads): active, installed, or missing, with the version it
 * reports (kept only for an active plugin, only if it looks like a version number; never a claim of tested support). Pure.
 */
final class Dependency {

	/**
	 * The id of WooCommerce.
	 */
	public const WOOCOMMERCE = 'woocommerce';

	/**
	 * The id of Easy Digital Downloads.
	 */
	public const EDD = 'edd';

	/**
	 * The plugin is loaded and its functions answer.
	 */
	public const ACTIVE = 'active';

	/**
	 * The plugin is installed on the site and not active.
	 */
	public const INSTALLED = 'installed';

	/**
	 * The plugin is not on the site.
	 */
	public const MISSING = 'missing';

	/**
	 * Creates the value; use create().
	 *
	 * @param string $id      WOOCOMMERCE or EDD.
	 * @param string $state   ACTIVE, INSTALLED or MISSING.
	 * @param string $version The reported version, or an empty string.
	 */
	private function __construct( public readonly string $id, public readonly string $state, public readonly string $version ) {
	}

	/**
	 * The ids of the shop plugins this product can work with.
	 *
	 * @return string[]
	 */
	public static function ids(): array {
		return array( self::WOOCOMMERCE, self::EDD );
	}

	/**
	 * Creates the value.
	 *
	 * @param string $id      WOOCOMMERCE or EDD.
	 * @param string $state   ACTIVE, INSTALLED or MISSING.
	 * @param string $version The version the plugin reports; only a plain version number is kept, and only for an active plugin.
	 * @throws InvalidArgumentException When the id or the state is not one of the constants; the message is fixed.
	 */
	public static function create( string $id, string $state, string $version = '' ): self {
		if ( ! in_array( $id, self::ids(), true ) || ! in_array( $state, array( self::ACTIVE, self::INSTALLED, self::MISSING ), true ) ) {
			throw new InvalidArgumentException( 'A dependency has a known id and a known state.' );
		}

		$plain = self::ACTIVE === $state && preg_match( '/\A[0-9]+(?:\.[0-9]+){0,3}(?:[-+][0-9A-Za-z.\-]{1,20})?\z/', $version ) === 1 ? $version : '';

		return new self( $id, $state, $plain );
	}

	/**
	 * Whether the plugin is loaded and answers.
	 */
	public function is_active(): bool {
		return self::ACTIVE === $this->state;
	}
}
