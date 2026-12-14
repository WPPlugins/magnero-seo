<?php
/**
 * The "prev" and "next" links of paginated pages.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use Closure;
use MagneroSEO\Domain\Robots;
use MagneroSEO\Domain\Technical\Limits;
use MagneroSEO\Domain\Technical\Neighbours;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;
use WP_Post;
use WP_Query;

/**
 * Writes <link rel="prev"> and <link rel="next"> in the head of a page that is one page of a run of pages: an archive (the posts page, a category, a tag, another taxonomy, a post
 * type archive, an author, a date, a search) or a post whose text is split into pages with the page break. It is off by default; with the switch off (or the module off) nothing is hooked.
 *
 * Only REAL neighbours: the first page has no "prev", the last page has no "next" and a page number that does not exist has no link at all, and there is no link to the
 * first or the last page. The number of pages is the real one (the page count of the main query for an archive, the page breaks of the stored text of the post for a post, counted the way
 * WordPress itself decides whether a page of a post exists), and a text that is too large to be counted within the bound (Limits::CONTENT_BYTES) has no links. The
 * address of a neighbour is built by the very function that builds the address a page declares for itself (Url::paged(), with the pagination base and the trailing slash of the
 * site) for an archive, and the way WordPress builds the address of the page of a post for a post.
 *
 * The same gates as the rest of the head (the shared ownership, the final robots decision and the canonical):
 *  - nothing is written where another full SEO plugin owns the head, on a feed, a preview, in the admin or on a request that is not a page;
 *  - nothing is written on a page that is noindex, asked again of the one wp_robots filter exactly like the head asks it before it writes the canonical link, so a restrictive
 *    callback of any code keeps the links away;
 *  - nothing is written unless the address the page declares for itself (its canonical) is its own address: a page whose canonical points to another page is not announced as one
 *    of a run, and the canonical of a page is never changed by this class.
 * Ordinary navigation (the links in the body of the page) and core's own hooks are not touched. No claim is made that a search engine uses these links: they are navigation hints.
 */
final class PaginationOutput {

	/**
	 * The priority of the output on wp_head: after the metadata and the social tags (2).
	 */
	public const PRIORITY = 3;

	/**
	 * Creates the output.
	 *
	 * @param SettingsStore $store The settings of the module.
	 * @param HeadOutput    $head  The shared head output, which owns the resolution of the page.
	 * @param FrontGate     $gate  The gate of the front end.
	 */
	public function __construct(
		private readonly SettingsStore $store,
		private readonly HeadOutput $head,
		private readonly FrontGate $gate,
	) {
	}

	/**
	 * Hooks the output.
	 */
	public function register(): void {
		add_action( 'wp_head', array( $this, 'print_links' ), self::PRIORITY );
	}

	/**
	 * Writes the links of the page, if there are any.
	 */
	public function print_links(): void {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() || ! $settings->pagination_links() || ! $this->gate->html_page() ) {
			return;
		}

		foreach ( $this->links() as $rel => $url ) {
			echo '<link rel="' . esc_attr( $rel ) . '" href="' . esc_url( $url ) . '" />' . "\n";
		}
	}

	/**
	 * The links of the page of the main query: "prev" and "next", each only when it is a real neighbour and every gate passes. Nothing is written or changed.
	 *
	 * @return array<string, string> The address of each neighbour by its relation, in the order prev, next; empty for none.
	 */
	public function links(): array {
		$resolution = $this->head->resolution();

		if ( null === $resolution || $resolution->noindex || null === $resolution->url ) {
			return array();
		}

		// The same question the head asks before it writes the canonical link: every callback of the one filter, whatever its priority.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_robots is a WordPress core filter; asking it again is intended and the name must not be prefixed.
		$final = apply_filters( 'wp_robots', array() );

		if ( is_array( $final ) && Robots::is_noindex( $final ) ) {
			return array();
		}

		$position = $this->position();

		if ( null === $position ) {
			return array();
		}

		$own = ( $position['url'] )( $position['current'] );

		// The canonical of the page must be the page itself: a page that declares another page as its canonical is not announced as part of a run.
		if ( null === $own || rtrim( $own, '/' ) !== rtrim( $resolution->url, '/' ) ) {
			return array();
		}

		$neighbours = Neighbours::of( $position['current'], $position['last'] );
		$links      = array();

		foreach ( array( 'prev', 'next' ) as $rel ) {
			$page = $neighbours[ $rel ];
			$url  = null === $page ? null : ( $position['url'] )( $page );

			if ( null !== $url ) {
				$links[ $rel ] = $url;
			}
		}

		return $links;
	}

	/**
	 * Where the page of the main query stands in its run: the page that is shown, the last page and the way to build the address of a page; null when the page is not
	 * one of a run or the run can not be counted within the bounds.
	 *
	 * @return array{current: int, last: int, url: Closure}|null
	 *
	 * @phpstan-return array{current: int, last: int, url: Closure(int): (string|null)}|null
	 */
	private function position(): ?array {
		global $wp_query;

		if ( ! $wp_query instanceof WP_Query || is_404() ) {
			return null;
		}

		if ( is_singular() ) {
			$post = get_queried_object();

			if ( ! $post instanceof WP_Post || strlen( (string) $post->post_content ) > Limits::CONTENT_BYTES ) {
				return null;
			}

			$last = Neighbours::pages_in( (string) $post->post_content );

			return $last < 2 ? null : array(
				'current' => max( 1, (int) get_query_var( 'page' ) ),
				'last'    => $last,
				'url'     => static fn ( int $page ): ?string => self::post_page_url( $post, $page ),
			);
		}

		$last = (int) $wp_query->max_num_pages;

		if ( $last < 2 ) {
			return null;
		}

		$current  = max( 1, (int) get_query_var( 'paged' ) );
		$resolved = $this->head->resolution();
		$own      = null === $resolved ? null : $resolved->url;

		if ( null === $own ) {
			return null;
		}

		$first = self::first_page_url( $own, $current );

		return array(
			'current' => $current,
			'last'    => $last,
			'url'     => static fn ( int $page ): ?string => self::archive_page_url( $first, $page ),
		);
	}

	/**
	 * The address of one page of a post whose text is split into pages, the way WordPress builds it (the first page is the address of the post).
	 *
	 * @param WP_Post $post The post.
	 * @param int     $page The page, 1 or more.
	 */
	private static function post_page_url( WP_Post $post, int $page ): ?string {
		global $wp_rewrite;

		$permalink = get_permalink( $post );

		if ( ! is_string( $permalink ) || '' === $permalink || $page < 1 ) {
			return null;
		}

		if ( 1 === $page ) {
			$url = $permalink;
		} elseif ( '' === (string) get_option( 'permalink_structure' ) || in_array( $post->post_status, array( 'draft', 'pending' ), true ) ) {
			$url = add_query_arg( 'page', $page, $permalink );
		} elseif ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $post->ID ) {
			$url = trailingslashit( $permalink ) . user_trailingslashit( $wp_rewrite->pagination_base . '/' . $page, 'single_paged' );
		} else {
			$url = trailingslashit( $permalink ) . user_trailingslashit( (string) $page, 'single_paged' );
		}

		return Url::sanitize( $url );
	}

	/**
	 * The address of the first page of an archive, from the address the page declares for itself: the pagination of the current page taken off, in the form Url::paged() writes it.
	 *
	 * @param string $own     The address of the page that is shown.
	 * @param int    $current The page that is shown.
	 */
	private static function first_page_url( string $own, int $current ): string {
		global $wp_rewrite;

		if ( $current <= 1 ) {
			return $own;
		}

		$base = (string) $wp_rewrite->pagination_base;

		$first = (string) preg_replace( '#/' . preg_quote( $base, '#' ) . '/' . $current . '/?$#', '', $own );
		$first = (string) preg_replace( '/([?&])paged=' . $current . '$/', '$1', $first );
		$first = rtrim( $first, '?&' );

		$pretty = (bool) $wp_rewrite->using_permalinks() && ! str_contains( $first, '?' );

		return $pretty && $wp_rewrite->use_trailing_slashes ? trailingslashit( $first ) : $first;
	}

	/**
	 * The address of one page of an archive, built by the function that builds the address a page declares for itself.
	 *
	 * @param string $first The address of the first page.
	 * @param int    $page  The page, 1 or more.
	 */
	private static function archive_page_url( string $first, int $page ): ?string {
		global $wp_rewrite;

		if ( '' === $first || $page < 1 ) {
			return null;
		}

		return Url::sanitize(
			Url::paged(
				$first,
				$page,
				(bool) $wp_rewrite->using_permalinks(),
				(bool) $wp_rewrite->use_trailing_slashes,
				(string) $wp_rewrite->pagination_base
			)
		);
	}
}
