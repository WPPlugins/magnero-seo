<?php
/**
 * The sortable "Google index" column of the post lists.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Analytics\GoogleTools\IndexStatus;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\IndexStatusSource;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;
use WP_Query;
use WP_Screen;

/**
 * Adds to the post list of a supported post type (the screen "edit.php" of that type) one read-only column, "Google index": the verdict of the last stored URL Inspection of each post (indexed, indexed
 * with issues, not indexed, unknown, or "Not inspected" when there is no stored result), the coverage sentence Google gave and the time of its last crawl. It is the indexed version of the page at the time
 * of the stored result: no live test and no request to index, and the column says "Not inspected" instead of guessing for a post that was never inspected.
 *
 * What it keeps. Nothing is hooked for a person without the reports permission, for a post type the object support does not list, or on a request where the Google tools do not exist. The values come
 * from ONE read of the stored results for all the posts of the page (IndexStatusService::read(), which asks the right on each post and the public address of each), never from a read per row; nothing is
 * asked of Google, written or queued by opening the list. The column is sortable: sorting reads the stored results once more, for every stored post, and puts the posts in the order of IndexStatus::rank()
 * (ascending: not indexed first; descending: indexed first), newest result first inside a status, with the posts that have no stored result always last. The order is a FIELD() of whole numbers that
 * were made whole numbers here (the IDs of posts), so no text from outside reaches the query.
 */
final class IndexColumn {

	/**
	 * The id of the column (it is also the "orderby" value of the sort).
	 */
	public const COLUMN = 'magneroseo_google_index';

	/**
	 * The status rows of the page, by post ID, read on first use.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $rows = null;

	/**
	 * Whether the rows were asked for (a refusal leaves them null and is not asked again).
	 *
	 * @var bool
	 */
	private bool $loaded = false;

	/**
	 * Creates the column.
	 *
	 * @param ObjectSupport     $support The supported post types.
	 * @param IndexStatusSource $index   The door to the stored results.
	 * @param Closure           $allowed Answers whether the current person holds the reports permission.
	 *
	 * @phpstan-param Closure(): bool $allowed
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly IndexStatusSource $index,
		private readonly Closure $allowed,
	) {
	}

	/**
	 * Hooks the one action that decides, on the post list screen, whether anything else is hooked.
	 */
	public function register(): void {
		add_action( 'load-edit.php', array( $this, 'on_list' ) );
	}

	/**
	 * The list screen is being loaded: hooks the column and its sort for a supported post type and a person who may read the reports.
	 */
	public function on_list(): void {
		$screen = get_current_screen();

		if ( ! $screen instanceof WP_Screen || '' === $screen->post_type || ! $this->support->supports_post_type( $screen->post_type ) || true !== ( $this->allowed )() ) {
			return;
		}

		$type = $screen->post_type;

		add_filter( 'manage_' . $type . '_posts_columns', array( $this, 'columns' ) );
		add_filter( 'manage_edit-' . $type . '_sortable_columns', array( $this, 'sortable' ) );
		add_action( 'manage_' . $type . '_posts_custom_column', array( $this, 'column' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'sort' ) );
	}

	/**
	 * Adds the column at the end of the list.
	 *
	 * @param mixed $columns The columns of the list.
	 * @return mixed
	 */
	public function columns( mixed $columns ): mixed {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}

		$columns[ self::COLUMN ] = __( 'Google index', 'magnero-seo' );

		return $columns;
	}

	/**
	 * Makes the column sortable.
	 *
	 * @param mixed $columns The sortable columns.
	 * @return mixed
	 */
	public function sortable( mixed $columns ): mixed {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}

		$columns[ self::COLUMN ] = self::COLUMN;

		return $columns;
	}

	/**
	 * Puts the main query of the list in the order of the index status when the list is sorted by the column.
	 *
	 * @param mixed $query The query.
	 */
	public function sort( mixed $query ): void {
		if ( ! $query instanceof WP_Query || ! $query->is_main_query() || ! is_admin() || self::COLUMN !== $query->get( 'orderby' ) ) {
			return;
		}

		$ascending = 'desc' !== strtolower( (string) $query->get( 'order' ) );
		$ids       = array_values( array_filter( array_map( 'absint', $this->index->order( $ascending ) ), static fn ( int $id ): bool => $id > 0 ) );

		if ( array() === $ids ) {
			return;
		}

		$list = implode( ',', $ids );

		// The posts with a stored result come first, in the order of the list; every other post follows in the order of its date. Only whole numbers are in the list.
		add_filter(
			'posts_orderby',
			static function ( mixed $orderby, mixed $wp_query ) use ( $query, $list ): mixed {
				global $wpdb;

				return $wp_query === $query ? 'FIELD( ' . $wpdb->posts . '.ID, ' . $list . ' ) = 0, FIELD( ' . $wpdb->posts . '.ID, ' . $list . ' ) ASC, ' . $wpdb->posts . '.post_date DESC' : $orderby;
			},
			10,
			2
		);
	}

	/**
	 * Prints the column of one post: the status in words, the reason Google gave and the time of its last crawl.
	 *
	 * @param mixed $column  The column.
	 * @param mixed $post_id The post ID.
	 */
	public function column( mixed $column, mixed $post_id ): void {
		if ( self::COLUMN !== $column || ! is_int( $post_id ) ) {
			return;
		}

		$rows = $this->rows();

		if ( null === $rows ) {
			echo '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'Not available', 'magnero-seo' ) . '</span>';

			return;
		}

		if ( ! isset( $rows[ $post_id ] ) ) {
			echo '<span aria-hidden="true">&mdash;</span> ' . esc_html__( 'Not inspected', 'magnero-seo' );

			return;
		}

		$row = $rows[ $post_id ];

		echo '<strong>' . esc_html( self::symbol( (string) $row['status'] ) . ' ' . self::label( (string) $row['status'] ) ) . '</strong>';

		if ( is_string( $row['coverage'] ) && '' !== $row['coverage'] ) {
			echo '<br /><span class="description">' . esc_html( $row['coverage'] ) . '</span>';
		}

		$last = is_int( $row['last_crawl'] ) && $row['last_crawl'] > 0
			? sprintf( /* translators: %s: the date of the last crawl by Google */ __( 'Last crawl: %s', 'magnero-seo' ), wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $row['last_crawl'] ) )
			: __( 'Last crawl: not known', 'magnero-seo' );

		echo '<br /><span class="description">' . esc_html( $last ) . ( true === $row['stale'] ? ' · ' . esc_html__( 'old result', 'magnero-seo' ) : '' ) . '</span>';
	}

	/**
	 * The words of a status.
	 *
	 * @param string $status One of the words of IndexStatus.
	 */
	public static function label( string $status ): string {
		return match ( $status ) {
			IndexStatus::INDEXED => __( 'Indexed', 'magnero-seo' ),
			IndexStatus::ISSUES => __( 'Indexed with issues', 'magnero-seo' ),
			IndexStatus::NOT_INDEXED => __( 'Not indexed', 'magnero-seo' ),
			default => __( 'Unknown', 'magnero-seo' ),
		};
	}

	/**
	 * The mark in front of a status (the words say the same: colour is never the only sign).
	 *
	 * @param string $status One of the words of IndexStatus.
	 */
	private static function symbol( string $status ): string {
		return match ( $status ) {
			IndexStatus::INDEXED => '✓',
			IndexStatus::ISSUES => '!',
			IndexStatus::NOT_INDEXED => '✕',
			default => '?',
		};
	}

	/**
	 * The rows of the posts of the page, read once; null when the stored results cannot be read for this person (the connection is not ready, the tool is off, a right is missing).
	 *
	 * @return array<int, array<string, mixed>>|null
	 */
	private function rows(): ?array {
		if ( ! $this->loaded ) {
			$ids          = $this->page_ids();
			$read         = array() === $ids ? array(
				'ok'   => true,
				'rows' => array(),
			) : $this->index->read( $ids );
			$this->loaded = true;

			// A refusal is remembered (rows stay null) so that it is not asked again for every row.
			$this->rows = $read['ok'] ? $read['rows'] : null;
		}

		return $this->rows;
	}

	/**
	 * The IDs of the posts of the page that the list shows (the main query of the screen).
	 *
	 * @return list<int>
	 */
	private function page_ids(): array {
		global $wp_query;

		$ids = array();

		foreach ( $wp_query instanceof WP_Query && is_array( $wp_query->posts ) ? $wp_query->posts : array() as $post ) {
			if ( $post instanceof WP_Post ) {
				$ids[] = $post->ID;
			} elseif ( is_int( $post ) ) {
				$ids[] = $post;
			}
		}

		return $ids;
	}
}
