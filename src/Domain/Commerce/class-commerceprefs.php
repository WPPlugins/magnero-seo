<?php
/**
 * The preferences of the commerce module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

use MagneroSEO\Domain\Issue;

/**
 * The preferences of the commerce module: one immutable versioned document of its own, stored apart from the site settings.
 * "enabled" is the module's own switch and is off by default; "product_schema" writes Product structured data on a product page;
 * "replace_core_schema" drops the shop plugin's own Product data for that product, only once ours was really written;
 * "include_reviews" adds the rating and reviews; "noindex_cart", "noindex_checkout" and "noindex_account" make those pages noindex by
 * default (an editor's explicit choice on the page still wins); "noindex_filters" does the same for shop listings that only sort or filter (ListingFilters).
 *
 * Stored as {"version": 1} plus exactly these eight keys. A newer or unreadable value is never replaced. Input is strict: real
 * booleans, no unknown key; a missing choice keeps its default. Pure and stateless.
 */
final class CommercePrefs {

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	/**
	 * The stored value is absent.
	 */
	public const ABSENT = 'absent';

	/**
	 * The stored value is a document of this version that reads back exactly.
	 */
	public const CURRENT = 'current';

	/**
	 * The stored value carries a version newer than this build knows.
	 */
	public const NEWER = 'newer';

	/**
	 * The stored value is not a document this build can read.
	 */
	public const INVALID = 'invalid';

	/**
	 * The code of a key that is not a choice of the module.
	 */
	public const UNKNOWN_FIELD = 'unknown_field';

	/**
	 * The code of a choice that is not a real boolean.
	 */
	public const INVALID_FLAG = 'invalid';

	/**
	 * Creates the preferences from checked values.
	 *
	 * @param bool $enabled             Whether the module is on (the module's own switch; off by default).
	 * @param bool $product_schema      Whether the product page gets Product structured data of its own.
	 * @param bool $replace_core_schema Whether that replaces the shop plugin's structured data of the same product, once written.
	 * @param bool $include_reviews     Whether the rating and the reviews are part of it.
	 * @param bool $noindex_cart        Whether the cart page is noindex by default.
	 * @param bool $noindex_checkout    Whether the checkout pages are noindex by default.
	 * @param bool $noindex_account     Whether the account pages are noindex by default.
	 * @param bool $noindex_filters     Whether product listings with sorting or filter parameters are noindex by default.
	 */
	private function __construct(
		public readonly bool $enabled,
		public readonly bool $product_schema,
		public readonly bool $replace_core_schema,
		public readonly bool $include_reviews,
		public readonly bool $noindex_cart,
		public readonly bool $noindex_checkout,
		public readonly bool $noindex_account,
		public readonly bool $noindex_filters,
	) {
	}

	/**
	 * The defaults: the module is off and every other choice is on.
	 */
	public static function defaults(): self {
		return new self( false, true, true, true, true, true, true, true );
	}

	/**
	 * What a stored value is for this version.
	 *
	 * @param mixed $stored The stored value, null when nothing is stored.
	 * @return string One of ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( mixed $stored ): string {
		if ( null === $stored ) {
			return self::ABSENT;
		}

		if ( ! is_array( $stored ) || ! isset( $stored['version'] ) || ! is_int( $stored['version'] ) || $stored['version'] < 1 ) {
			return self::INVALID;
		}

		if ( $stored['version'] > self::VERSION ) {
			return self::NEWER;
		}

		return null === self::from_stored( $stored ) ? self::INVALID : self::CURRENT;
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || self::VERSION !== ( $stored['version'] ?? null ) ) {
			return null;
		}

		$input = $stored;

		unset( $input['version'] );

		$read = self::from_input( $input );

		if ( null === $read['prefs'] || $read['prefs']->to_array() !== $stored ) {
			return null;
		}

		return $read['prefs'];
	}

	/**
	 * Reads the choices of a form. A missing choice keeps its default.
	 *
	 * @param array<array-key, mixed> $input The choices by key, each a real boolean.
	 * @return array{prefs: CommercePrefs|null, issues: Issue[]}
	 */
	public static function from_input( array $input ): array {
		$issues   = array();
		$defaults = self::defaults()->choices();

		foreach ( $input as $key => $value ) {
			if ( ! is_string( $key ) || ! array_key_exists( $key, $defaults ) ) {
				$issues[] = new Issue( is_string( $key ) ? $key : '', self::UNKNOWN_FIELD, 'This is not a choice of the commerce module.' );
			} elseif ( ! is_bool( $value ) ) {
				$issues[] = new Issue( $key, self::INVALID_FLAG, 'The choice is on or off.' );
			}
		}

		if ( array() !== $issues ) {
			return array(
				'prefs'  => null,
				'issues' => $issues,
			);
		}

		$choices = array_replace( $defaults, $input );

		return array(
			'prefs'  => new self( $choices['enabled'], $choices['product_schema'], $choices['replace_core_schema'], $choices['include_reviews'], $choices['noindex_cart'], $choices['noindex_checkout'], $choices['noindex_account'], $choices['noindex_filters'] ),
			'issues' => array(),
		);
	}

	/**
	 * The choices, without the version.
	 *
	 * @return array{enabled: bool, product_schema: bool, replace_core_schema: bool, include_reviews: bool, noindex_cart: bool, noindex_checkout: bool, noindex_account: bool, noindex_filters: bool}
	 */
	public function choices(): array {
		return array(
			'enabled'             => $this->enabled,
			'product_schema'      => $this->product_schema,
			'replace_core_schema' => $this->replace_core_schema,
			'include_reviews'     => $this->include_reviews,
			'noindex_cart'        => $this->noindex_cart,
			'noindex_checkout'    => $this->noindex_checkout,
			'noindex_account'     => $this->noindex_account,
			'noindex_filters'     => $this->noindex_filters,
		);
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, enabled: bool, product_schema: bool, replace_core_schema: bool, include_reviews: bool, noindex_cart: bool, noindex_checkout: bool, noindex_account: bool, noindex_filters: bool}
	 */
	public function to_array(): array {
		return array( 'version' => self::VERSION ) + $this->choices();
	}
}
