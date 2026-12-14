<?php
/**
 * A bounded, id-ordered walk over the published posts, for the step of the site scan.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Crawler;

use MagneroSEO\Domain\Crawler\Limits;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;

/**
 * The cursor of the site scan: the IDs of the next published, password-free posts after a post ID, in ascending order, one bounded page. It reads IDs and
 * post types only, with one prepared statement of its own: no content, no meta, no terms, no cache priming, no query object and no filter of the site
 * (a "posts_where" filter or a query that others can hook would load what a step must not load: the step reads the content of one post at a time, under a
 * byte budget, see Intake::scan_step()). The statement has a literal text, a limit of at most Limits::SCAN_STEP rows (rows looked at, whatever their type)
 * and an exact cursor, so the walk is stable while posts are added or removed. The types the product manages are applied to the rows that came back; a
 * page whose rows are all of other types is an empty page that still moves the cursor.
 */
final class PostWalker {

	/**
	 * Creates the walker.
	 *
	 * @param ObjectSupport $support The post types that carry Magnero SEO data.
	 */
	public function __construct( private readonly ObjectSupport $support ) {
	}

	/**
	 * The next page after a cursor.
	 *
	 * @param int $after The ID the page starts after, 0 for the beginning.
	 * @param int $limit The most rows to look at, at most Limits::SCAN_STEP.
	 * @return array{ids: list<int>, last: int, looked: int} The IDs of the supported posts, the ID of the last row that was looked at (the cursor of the next page) and how many rows were looked at.
	 */
	public function next( int $after, int $limit ): array {
		global $wpdb;

		$limit = max( 1, min( Limits::SCAN_STEP, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A bounded, cursor-ordered page of post IDs and types: WP_Query would load more than a step may (meta caches) and cannot be limited to its own filter; the statement is prepared, names the table through a placeholder, reads no content and returns at most Limits::SCAN_STEP rows.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type FROM %i WHERE ID > %d AND post_status = 'publish' AND post_password = '' ORDER BY ID ASC LIMIT %d", $wpdb->posts, max( 0, $after ), $limit ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		$ids  = array();
		$last = max( 0, $after );
		$type = array_flip( $this->support->post_types() );

		foreach ( $rows as $row ) {
			$id   = (int) $row['ID'];
			$last = max( $last, $id );

			if ( isset( $type[ (string) $row['post_type'] ] ) ) {
				$ids[] = $id;
			}
		}

		return array(
			'ids'    => $ids,
			'last'   => $last,
			'looked' => count( $rows ),
		);
	}
}
