<?php
/**
 * Bounded, cursor ordered scan of the public posts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Infrastructure\WordPress\Sitemap\PostRows;
use WP_Post;
use WP_Query;

/**
 * Reads published, password free posts of given types in ascending id order, one bounded page after a cursor. It never loads
 * the whole site: a page is at most 100 posts (the queue asks for 25), and the number of eligible posts is counted once, when a
 * job starts. The cursor is the last id handled, so the scan is stable while posts are added or removed.
 *
 * Two ways in. next() goes through WP_Query (the cursor is one temporary posts_where condition), so the answer is what WordPress itself considers published and public for
 * those types; it is what the link scan and the site audit use, and it still loads the whole meta of every post of the page into the cache, with no bound on the bytes of
 * the posts. page() is what the content analysis uses (ANA-07): it asks the database for the sizes first and loads only the longest run of posts, from the cursor, whose text
 * fits a byte budget, never fills the meta cache, hooks nothing into WP_Query (so no filter can leak into another query) and never loses a post that is too big: such a post
 * is returned as skipped with the fixed reason "too_large" and the cursor moves past it.
 */
final class PostScanner {

	/**
	 * Most posts of one page.
	 */
	public const MAX_PAGE = 100;

	/**
	 * The raw bytes of one page of posts that page() loads (the text columns of the rows and a fixed share per row): the first post of a page that alone needs more is too large.
	 */
	public const BATCH_BYTES = 8388608;

	/**
	 * The bytes PostRows counts for every row on top of its text columns (the same share, so that "too large" means what the reader of the page means).
	 */
	private const ROW_SHARE = 4096;

	/**
	 * The 23 columns of the posts table, by name (the projection that PostRows needs).
	 */
	private const COLUMNS = 'p.ID, p.post_author, p.post_date, p.post_date_gmt, p.post_content, p.post_title, p.post_excerpt, p.post_status, p.comment_status, p.ping_status, p.post_password, p.post_name, p.to_ping, p.pinged, p.post_modified, p.post_modified_gmt, p.post_content_filtered, p.post_parent, p.guid, p.menu_order, p.post_type, p.post_mime_type, p.comment_count';

	/**
	 * The next posts after a cursor.
	 *
	 * @param array<int, string> $types Post types.
	 * @param int                $after Id of the last post handled (0 to start).
	 * @param int                $limit Most posts to return, at most MAX_PAGE.
	 * @return list<WP_Post>
	 */
	public function next( array $types, int $after, int $limit ): array {
		if ( array() === $types ) {
			return array();
		}

		$cursor = static function ( string $where ) use ( $after ): string {
			global $wpdb;

			return $where . $wpdb->prepare( ' AND %i.ID > %d', $wpdb->posts, $after );
		};

		add_filter( 'posts_where', $cursor );

		try {
			$query = new WP_Query(
				array(
					'post_type'              => $types,
					'post_status'            => 'publish',
					'has_password'           => false,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'posts_per_page'         => max( 1, min( self::MAX_PAGE, $limit ) ),
					'no_found_rows'          => true,
					'ignore_sticky_posts'    => true,
					'update_post_term_cache' => false,
					'update_post_meta_cache' => true,
					'lazy_load_term_meta'    => false,
				)
			);
		} finally {
			remove_filter( 'posts_where', $cursor );
		}

		return array_values( array_filter( $query->posts, static fn ( mixed $post ): bool => $post instanceof WP_Post ) );
	}

	/**
	 * The next page of posts after a cursor, bounded in bytes (see the class). Nothing of WordPress's query machinery is used: one statement measures the rows on the database
	 * server and one loads the chosen ones, and no filter is added anywhere.
	 *
	 * The posts are the published, password free ones of the types, in ascending ID order, the longest run from the cursor whose text fits the budget. `last` is the ID to continue
	 * after (the last post of the page, or the post that was skipped as too large when there is no other); `exhausted` is true only when the database has nothing after the page;
	 * `skipped` lists the posts that are too large to be loaded (one at the start of a page, where it would have made the page impossible) with the code "too_large"; `error` is a
	 * fixed code (query_failed, order_broken, memory_budget) when the page could not be read, and then nothing of it is to be trusted and the cursor must not move.
	 *
	 * @param array<int, string> $types  Post types.
	 * @param int                $after  Id of the last post handled (0 to start).
	 * @param int                $limit  Most posts to return, at most MAX_PAGE.
	 * @param int                $budget The raw bytes the page may take.
	 * @return array{posts: list<WP_Post>, last: int, exhausted: bool, skipped: list<array{id: int, reason: string}>, error: string}
	 */
	public function page( array $types, int $after, int $limit, int $budget = self::BATCH_BYTES ): array {
		global $wpdb;

		$answer = array(
			'posts'     => array(),
			'last'      => $after,
			'exhausted' => false,
			'skipped'   => array(),
			'error'     => '',
		);

		if ( array() === $types ) {
			$answer['exhausted'] = true;

			return $answer;
		}

		$limit = max( 1, min( self::MAX_PAGE, $limit ) );
		$types = array_values( $types );
		$marks = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The statement of the posts of the supported types after a cursor: a fixed list of column names, the table an identifier placeholder, every type and number a placeholder built from the count of the types.
		$sql = $wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i AS p WHERE p.post_type IN (' . $marks . ") AND p.post_status = 'publish' AND p.post_password = '' AND p.ID > %d ORDER BY p.ID ASC LIMIT %d", ...array_merge( array( $wpdb->posts ), $types, array( $after, $limit ) ) );

		try {
			$read = ( new PostRows( $wpdb ) )->read( (string) $sql, $after, $limit, $budget );
		} catch ( SourceError $error ) {
			return SourceError::MEMORY_BUDGET === $error->reason ? $this->too_large( $answer, $types, $after, $budget ) : array_replace( $answer, array( 'error' => $error->reason ) );
		}

		$answer['posts']     = array_values( $read['posts'] );
		$answer['exhausted'] = $read['exhausted'];
		$answer['last']      = array() === $read['scanned_ids'] ? $after : (int) end( $read['scanned_ids'] );

		return $answer;
	}

	/**
	 * What the first post after the cursor is when the page could not hold it: skipped as "too_large" when it really is above the budget (measured on the database server, its
	 * text columns and the fixed share per row), and an error (memory_budget) when it is not (it grew after it was measured, or the reader refused for another reason): then the
	 * cursor must not move and the page is asked for again.
	 *
	 * @param array{posts: list<WP_Post>, last: int, exhausted: bool, skipped: list<array{id: int, reason: string}>, error: string} $answer The empty answer.
	 * @param array<int, string>                                                                                                    $types  Post types.
	 * @param int                                                                                                                   $after  The cursor.
	 * @param int                                                                                                                   $budget The budget of the page.
	 * @return array{posts: list<WP_Post>, last: int, exhausted: bool, skipped: list<array{id: int, reason: string}>, error: string}
	 */
	private function too_large( array $answer, array $types, int $after, int $budget ): array {
		global $wpdb;

		$marks = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The ID and the raw size (the byte length of the text columns) of the first post after the cursor, measured on the database server; the table is an identifier placeholder and the types and numbers are placeholders built from the count.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT p.ID AS post_id, ( LENGTH(p.post_title) + LENGTH(p.post_content) + LENGTH(p.post_excerpt) + LENGTH(p.post_content_filtered) + LENGTH(p.post_name) + LENGTH(p.post_status) + LENGTH(p.post_type) + LENGTH(p.post_password) + LENGTH(p.post_mime_type) + LENGTH(p.guid) + LENGTH(p.to_ping) + LENGTH(p.pinged) + LENGTH(p.comment_status) + LENGTH(p.ping_status) ) AS row_bytes FROM %i AS p WHERE p.post_type IN (' . $marks . ") AND p.post_status = 'publish' AND p.post_password = '' AND p.ID > %d ORDER BY p.ID ASC LIMIT 1", ...array_merge( array( $wpdb->posts ), $types, array( $after ) ) ), ARRAY_A );

		$id    = is_array( $row ) ? (int) ( $row['post_id'] ?? 0 ) : 0;
		$bytes = is_array( $row ) ? (int) ( $row['row_bytes'] ?? 0 ) : 0;

		if ( $id > $after && $bytes + self::ROW_SHARE > $budget ) {
			$answer['skipped'] = array(
				array(
					'id'     => $id,
					'reason' => 'too_large',
				),
			);
			$answer['last']    = $id;

			return $answer;
		}

		$answer['error'] = SourceError::MEMORY_BUDGET;

		return $answer;
	}

	/**
	 * How many published, password free posts of the types there are.
	 *
	 * @param array<int, string> $types Post types.
	 */
	public function count( array $types ): int {
		if ( array() === $types ) {
			return 0;
		}

		$query = new WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
				'update_post_meta_cache' => false,
			)
		);

		return (int) $query->found_posts;
	}
}
