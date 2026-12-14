<?php
/**
 * The pages of a shop that are no landing pages.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

/**
 * The shop pages that are no landing pages (cart, checkout, account) and their default: noindex when that role's preference is on.
 * It is the lowest layer of the indexing contract: privacy, visibility and the editor's explicit value decide before it. Pure.
 */
final class PageRoles {

	/**
	 * The cart page.
	 */
	public const CART = 'cart';

	/**
	 * The checkout pages.
	 */
	public const CHECKOUT = 'checkout';

	/**
	 * The account pages.
	 */
	public const ACCOUNT = 'account';

	/**
	 * The roles, in the order they are shown.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array( self::CART, self::CHECKOUT, self::ACCOUNT );
	}

	/**
	 * Whether a role is a role of this class.
	 *
	 * @param mixed $role Candidate, any type.
	 */
	public static function is_role( mixed $role ): bool {
		return is_string( $role ) && in_array( $role, self::all(), true );
	}

	/**
	 * Whether pages of a role are noindex by default under the preferences. A page without a role, and anything that is not a role,
	 * has no such default.
	 *
	 * @param string|null   $role  The role of the page, or null.
	 * @param CommercePrefs $prefs The preferences.
	 */
	public static function default_noindex( ?string $role, CommercePrefs $prefs ): bool {
		return match ( $role ) {
			self::CART => $prefs->noindex_cart,
			self::CHECKOUT => $prefs->noindex_checkout,
			self::ACCOUNT => $prefs->noindex_account,
			default => false,
		};
	}
}
