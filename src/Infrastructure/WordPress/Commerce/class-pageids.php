<?php
/**
 * The pages of the shop plugins that are no landing pages.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Closure;
use MagneroSEO\Domain\Commerce\Dependency;
use MagneroSEO\Domain\Commerce\PageRoles;
use Throwable;

/**
 * The cart, checkout and account pages of the active shop plugins, from the plugins' own settings (WooCommerce wc_get_page_id; EDD
 * purchase, success, failure and purchase-history pages), matched by ID only and read once per request. No heuristic by title, path or
 * content; an inactive plugin names no page.
 *
 * The routed read (role_of_routed(), used by the shared robots filter for the graph of the site WordPress is on) never uses or writes the
 * kept IDs above: a shop getter may switch the site, and what it answered must not be kept for a graph it does not belong to. It reads the
 * same options and gives the same roles, into a local table that ends with the call. The caller's allow closure must answer the literal
 * true before the first external call and right after each one (dependency detection and every shop function); the first refusal ends the
 * read before the next external call and answers null. A null answer from a direct shop function call (Functions::call turns an absorbed
 * throw or a missing function into null) is unknown and counts as a refusal: the read ends before the next getter and keeps nothing.
 * Dependency detection is a compound check whose internally absorbed errors cannot be observed here, so no guarantee is made for the
 * calls inside it; only a Throwable that escapes is caught (answers null). The latch is set before the first question; a call from
 * inside it answers null. The guards are checks at boundaries, not atomicity.
 */
final class PageIds {

	/**
	 * The EDD options and the role each page has.
	 */
	private const EDD_OPTIONS = array(
		'purchase_page'         => PageRoles::CHECKOUT,
		'success_page'          => PageRoles::CHECKOUT,
		'failure_page'          => PageRoles::CHECKOUT,
		'purchase_history_page' => PageRoles::ACCOUNT,
	);

	/**
	 * The IDs read once in this request: what a shop plugin names does not change while a page is built.
	 *
	 * @var array<string, int[]>|null
	 */
	private ?array $kept = null;

	/**
	 * Whether a routed read is running (set before the first question it asks, cleared when it ends).
	 *
	 * @var bool
	 */
	private bool $routing = false;

	/**
	 * Creates the reader.
	 *
	 * @param Functions    $api          The door to shop plugin functions.
	 * @param Dependencies $dependencies The detector of the shop plugins.
	 */
	public function __construct( private readonly Functions $api, private readonly Dependencies $dependencies ) {
	}

	/**
	 * The page IDs by role: for each role the IDs of the pages that have it, without repeats.
	 *
	 * @return array<string, int[]>
	 */
	public function ids(): array {
		if ( null !== $this->kept ) {
			return $this->kept;
		}

		$ids = array_fill_keys( PageRoles::all(), array() );

		if ( $this->dependencies->is_woocommerce_active() ) {
			foreach ( array(
				'cart'      => PageRoles::CART,
				'checkout'  => PageRoles::CHECKOUT,
				'myaccount' => PageRoles::ACCOUNT,
			) as $slug => $role ) {
				$ids[ $role ][] = $this->page_id( $this->api->call( 'wc_get_page_id', array( $slug ) ) );
			}
		}

		if ( $this->dependencies->is_edd_active() ) {
			foreach ( self::EDD_OPTIONS as $option => $role ) {
				$ids[ $role ][] = $this->page_id( $this->api->call( 'edd_get_option', array( $option, 0 ) ) );
			}
		}

		$this->kept = array_map( static fn ( array $pages ): array => array_values( array_unique( array_filter( $pages ) ) ), $ids );

		return $this->kept;
	}

	/**
	 * The role of a page, or null when it has none.
	 *
	 * @param int $post_id The page ID.
	 */
	public function role_of( int $post_id ): ?string {
		if ( $post_id < 1 ) {
			return null;
		}

		foreach ( $this->ids() as $role => $pages ) {
			if ( in_array( $post_id, $pages, true ) ) {
				return $role;
			}
		}

		return null;
	}

	/**
	 * The role of a page, read guarded and without the kept IDs, or null when it has none, the input is no positive ID, a guard refused, a direct shop function answered null, a Throwable escaped or this call runs inside another routed read.
	 *
	 * Same options, same roles and same order of precedence (cart, checkout, account) as role_of(); the IDs are collected in a table local to the call.
	 *
	 * @param int     $post_id The page ID.
	 * @param Closure $allow   Answers the literal true while the read may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	public function role_of_routed( int $post_id, Closure $allow ): ?string {
		if ( $this->routing ) {
			return null;
		}

		// The latch is set before the allow closure or a shop plugin is asked anything.
		$this->routing = true;

		try {
			if ( $post_id < 1 ) {
				return null;
			}

			$table = $this->read_ids_routed( $allow );

			if ( null === $table ) {
				return null;
			}

			foreach ( $table as $role => $pages ) {
				if ( in_array( $post_id, $pages, true ) ) {
					return $role;
				}
			}

			return null;
		} catch ( Throwable ) {
			return null;
		} finally {
			$this->routing = false;
		}
	}

	/**
	 * The page IDs by role, read guarded and without the kept IDs, or null when they are unknown: a guard refused, a direct shop function answered null, a Throwable escaped or this call runs inside another routed read.
	 *
	 * Known and empty is a table of every role with no IDs, never null; null is never to be read as no pages. Same options, same roles and the same normalization as ids() (positive IDs through page_id(), no zeros, no repeats, source order); the table is local to the call and nothing is kept. Dependency detection is a compound check as described above.
	 *
	 * @param Closure $allow Answers the literal true while the read may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 * @return array<string, list<int>>|null
	 */
	public function ids_routed( Closure $allow ): ?array {
		if ( $this->routing ) {
			return null;
		}

		// The same latch as role_of_routed(), set before the allow closure or a shop plugin is asked anything.
		$this->routing = true;

		try {
			return $this->read_ids_routed( $allow );
		} catch ( Throwable ) {
			return null;
		} finally {
			$this->routing = false;
		}
	}

	/**
	 * The guarded collection both routed reads share. Only to be called while the routing latch is held by a public routed method.
	 *
	 * @param Closure $allow Answers the literal true while the read may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 * @return array<string, list<int>>|null Null when unknown.
	 */
	private function read_ids_routed( Closure $allow ): ?array {
		if ( ! $this->allowed( $allow ) ) {
			return null;
		}

		$table = array_fill_keys( PageRoles::all(), array() );

		$woocommerce = $this->dependencies->is_woocommerce_active();

		if ( ! $this->allowed( $allow ) ) {
			return null;
		}

		if ( $woocommerce ) {
			foreach ( array(
				'cart'      => PageRoles::CART,
				'checkout'  => PageRoles::CHECKOUT,
				'myaccount' => PageRoles::ACCOUNT,
			) as $slug => $role ) {
				$answer = $this->api->call( 'wc_get_page_id', array( $slug ) );

				// Functions::call answers null for a throw it absorbed or a missing function: unknown, so the read ends here.
				if ( ! $this->allowed( $allow ) || null === $answer ) {
					return null;
				}

				$table[ $role ][] = $this->page_id( $answer );
			}
		}

		$edd = $this->dependencies->is_edd_active();

		if ( ! $this->allowed( $allow ) ) {
			return null;
		}

		if ( $edd ) {
			foreach ( self::EDD_OPTIONS as $option => $role ) {
				$answer = $this->api->call( 'edd_get_option', array( $option, 0 ) );

				// Same as above: null is unknown and ends the read; a missing or unassigned page (0, -1, empty) still reads as no page.
				if ( ! $this->allowed( $allow ) || null === $answer ) {
					return null;
				}

				$table[ $role ][] = $this->page_id( $answer );
			}
		}

		return array_map( static fn ( array $pages ): array => array_values( array_unique( array_filter( $pages ) ) ), $table );
	}

	/**
	 * Asks the caller's closure once: true only for its literal true. Every call asks again, because the closure reads live state; whatever it throws goes on to the caller.
	 *
	 * @param Closure $allow Answers the literal true while the read may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 * @phpstan-impure
	 */
	private function allowed( Closure $allow ): bool {
		return true === $allow();
	}

	/**
	 * A page ID from what a plugin answers: a positive whole number, as an integer or a text of digits; zero otherwise.
	 *
	 * @param mixed $value The answer.
	 */
	private function page_id( mixed $value ): int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}

		return is_string( $value ) && preg_match( '/\A[1-9][0-9]{0,15}\z/', $value ) === 1 ? (int) $value : 0;
	}
}
