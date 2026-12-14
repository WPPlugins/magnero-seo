<?php
/**
 * Default noindex of the cart, checkout and account pages.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Closure;
use MagneroSEO\Domain\Commerce\ListingFilters;
use MagneroSEO\Domain\Commerce\PageRoles;
use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Robots;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress\Request as BuddyPressRequest;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use Throwable;

/**
 * Adds "noindex" (wp_robots, priority 101) in two cases, while the module is on: the cart, checkout or account page named by the shop
 * plugin (the role's preference), and a WooCommerce product listing or product taxonomy request whose URL carries sorting or filter
 * parameters (ListingFilters; only the parameter names are read; "noindex_filters"). The competitor guard comes first and, for a
 * page, the editor's explicit "index" wins. It only adds a directive; the head output asks the same filter again before a canonical
 * link, so such a page gets none.
 *
 * The default of a cart, checkout or account page is also given to the shared indexing policy (ShopPageDefaults, through the context of
 * the head output and of the sitemap entries), so the head resolution, the sitemaps and this filter agree. This filter is the one that
 * still answers while the metadata module is off; the product listing rule exists only here (a filtered URL is no sitemap entry).
 *
 * The routed filter (robots_routed(), called by the shared robots callback for the graph of the site WordPress is on) makes the same decision as robots(), through its own path: the page role is read with PageIds::role_of_routed() (the kept IDs are
 * never used or written), and the caller's allow closure must answer the literal true before the first external call and right after each one (the preferences, the head ownership, is_singular, the queried ID, the role, the post meta, is_shop and
 * is_product_taxonomy); the first refusal returns the original input before the next external call. A null answer from a direct shop function call
 * (Functions::call turns an absorbed throw or a missing function into null) is unknown: null from is_shop ends the listing check as "not filtered"
 * before is_product_taxonomy, null from is_product_taxonomy is "no". Dependency detection and other compound reads absorb errors internally where
 * this class cannot observe them; only a Throwable that escapes is caught. The latch is set before the first question. A refusal, a guard that throws, a Throwable that escapes, a reentrant call, invalid input, unreadable or
 * disabled preferences and a competitor that owns the head all answer the input unchanged. The guards are checks at boundaries, not atomicity: what a hook did cannot be rolled back, and a switch away and back between two checks is not seen.
 */
final class PageRobots {

	/**
	 * Whether a routed call is running (set before the first question it asks, cleared when it ends).
	 *
	 * @var bool
	 */
	private bool $routing = false;

	/**
	 * Creates the filter.
	 *
	 * @param HeadOutput         $head      The shared head output (the ownership decision).
	 * @param CommercePrefsStore $prefs     The stored preferences, which hold the module switch.
	 * @param PageIds            $pages     The reader of the shop plugins' special pages.
	 * @param MetaRepository     $post_meta The per object SEO data of posts.
	 * @param Functions          $api       The door to shop plugin functions (is_shop, is_product_taxonomy).
	 */
	public function __construct(
		private readonly HeadOutput $head,
		private readonly CommercePrefsStore $prefs,
		private readonly PageIds $pages,
		private readonly MetaRepository $post_meta,
		private readonly Functions $api = new Functions(),
	) {
	}

	/**
	 * Hooks the filter. Hooking again changes nothing.
	 */
	public function register(): void {
		add_filter( 'wp_robots', array( $this, 'robots' ), 101 );
	}

	/**
	 * The robots directives with "noindex" added for a cart, checkout or account page, or a filtered product listing.
	 *
	 * @param mixed $robots The directives passed through wp_robots.
	 */
	public function robots( mixed $robots ): mixed {
		$prefs = $this->prefs->prefs();

		if ( ! is_array( $robots ) || null === $prefs || ! $prefs->enabled || ! $this->head->should_run() ) {
			return $robots;
		}

		// A BuddyPress virtual route (claimed, not told yet or unknown) is a community page: the role and the meta of its backing page never speak for it, so nothing is asked before the incoming directives are returned.
		if ( self::virtual_route() ) {
			return $robots;
		}

		if ( is_singular() ) {
			return $this->is_noindex_page( (int) get_queried_object_id(), $prefs ) ? Robots::merge( $robots, true, false ) : $robots;
		}

		return $prefs->noindex_filters && $this->is_filtered_listing() ? Robots::merge( $robots, true, false ) : $robots;
	}

	/**
	 * The robots directives like robots(), decided under the guard of the caller; the input unchanged whenever anything is not exactly as expected.
	 *
	 * @param mixed   $robots The directives passed through wp_robots.
	 * @param Closure $allow  Answers the literal true while the work may go on (the same frame, route and readiness the call started in).
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	public function robots_routed( mixed $robots, Closure $allow ): mixed {
		if ( $this->routing ) {
			return $robots;
		}

		// The latch is set before the allow closure, the preferences or the environment are asked anything.
		$this->routing = true;

		try {
			if ( ! is_array( $robots ) || ! $this->allowed( $allow ) ) {
				return $robots;
			}

			$prefs = $this->prefs->prefs();

			if ( ! $this->allowed( $allow ) || null === $prefs || ! $prefs->enabled ) {
				return $robots;
			}

			$owned = $this->head->should_run();

			if ( ! $this->allowed( $allow ) || ! $owned ) {
				return $robots;
			}

			// A BuddyPress virtual route (claimed, not told yet or unknown) returns the incoming directives before any conditional tag, queried ID, shop role or meta is asked; the capture is code outside of this class, so
			// the guard is asked again after it.
			$virtual = self::virtual_route();

			if ( ! $this->allowed( $allow ) || $virtual ) {
				return $robots;
			}

			$singular = is_singular();

			if ( ! $this->allowed( $allow ) ) {
				return $robots;
			}

			if ( $singular ) {
				return $this->noindex_page_routed( $robots, $prefs, $allow );
			}

			return $prefs->noindex_filters && $this->is_filtered_listing_routed( $allow ) && $this->allowed( $allow ) ? Robots::merge( $robots, true, false ) : $robots;
		} catch ( Throwable ) {
			return $robots;
		} finally {
			$this->routing = false;
		}
	}

	/**
	 * The routed decision for a singular page: noindex added when its role defaults to it and the editor did not say "index"; the directives unchanged otherwise, and when a guard refused.
	 *
	 * @param array<string, mixed> $robots The directives.
	 * @param CommercePrefs        $prefs  The preferences.
	 * @param Closure              $allow  Answers the literal true while the work may go on.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	private function noindex_page_routed( array $robots, CommercePrefs $prefs, Closure $allow ): array {
		$id = (int) get_queried_object_id();

		if ( ! $this->allowed( $allow ) ) {
			return $robots;
		}

		$role = $this->pages->role_of_routed( $id, $allow );

		if ( ! $this->allowed( $allow ) || ! PageRoles::default_noindex( $role, $prefs ) ) {
			return $robots;
		}

		$meta = $this->post_meta->get( $id );

		if ( ! $this->allowed( $allow ) || ( array_key_exists( 'noindex', $meta ) && false === $meta['noindex'] ) ) {
			return $robots;
		}

		return Robots::merge( $robots, true, false );
	}

	/**
	 * Whether this is a filtered WooCommerce product listing, each shop function asked under the guard (the second only when the first did not say true and no guard refused in between).
	 *
	 * @param Closure $allow Answers the literal true while the work may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	private function is_filtered_listing_routed( Closure $allow ): bool {
		$shop = $this->api->call( 'is_shop' );

		// Functions::call answers null for an absorbed throw or a missing function: unknown, so no taxonomy question follows.
		if ( ! $this->allowed( $allow ) || null === $shop ) {
			return false;
		}

		if ( true !== $shop ) {
			$taxonomy = $this->api->call( 'is_product_taxonomy' );

			if ( ! $this->allowed( $allow ) || true !== $taxonomy ) {
				return false;
			}
		}

		return ListingFilters::in_query( array_map( 'sanitize_text_field', array_keys( $_GET ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation: only the NAMES of the query parameters are read, to tell a filtered listing from the plain one; nothing is changed.
	}

	/**
	 * Whether the page has a role whose default is noindex and the editor did not say "index" on it.
	 *
	 * @param int           $id    The page ID.
	 * @param CommercePrefs $prefs The preferences.
	 */
	private function is_noindex_page( int $id, CommercePrefs $prefs ): bool {
		if ( ! PageRoles::default_noindex( $this->pages->role_of( $id ), $prefs ) ) {
			return false;
		}

		$meta = $this->post_meta->get( $id );

		return ! ( array_key_exists( 'noindex', $meta ) && false === $meta['noindex'] );
	}

	/**
	 * Whether this is a WooCommerce product listing (shop or product taxonomy) whose URL has sorting or filter parameters.
	 */
	private function is_filtered_listing(): bool {
		if ( true !== $this->api->call( 'is_shop' ) && true !== $this->api->call( 'is_product_taxonomy' ) ) {
			return false;
		}

		return ListingFilters::in_query( array_map( 'sanitize_text_field', array_keys( $_GET ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation: only the NAMES of the query parameters are read, to tell a filtered listing from the plain one; nothing is changed.
	}

	/**
	 * Asks the caller's closure once: true only for its literal true. Every call asks again, because the closure reads live state; whatever it throws goes on to the caller.
	 *
	 * @param Closure $allow Answers the literal true while the work may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 * @phpstan-impure
	 */
	private function allowed( Closure $allow ): bool {
		return true === $allow();
	}

	/**
	 * Whether the request is a BuddyPress virtual route: claimed by BuddyPress, not told yet, or unknown (a failed capture counts as virtual and is withheld, never guessed). A native request (BuddyPress absent or idle) is
	 * not virtual. The read-only route capture keeps nothing, parses no URI and compares no ID.
	 */
	private static function virtual_route(): bool {
		try {
			$frame = BuddyPressRequest::capture();

			return $frame->is_pending() || $frame->claims_route();
		} catch ( Throwable ) {
			return true;
		}
	}
}
