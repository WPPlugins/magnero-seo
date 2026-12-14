<?php
/**
 * A page of a list in descending id order that leaves some posts out, without asking the database to leave them out.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use WP_Post;
use WP_Query;

/**
 * The reports of the links and of the audit list the posts that carry a stored finding, newest id first, a page at a time, and leave out the posts that are not to be
 * shown (the front page of the orphans report, the posts that were ignored for a rule). Leaving them out is done here and not with the post__not_in argument: the database
 * is never given a NOT IN list, and the work of one request has a fixed limit.
 *
 * The raw list is the list of every post that matches. S is the part of it that is left out (the "skipped" ids), m = |S|, and the page asked for is
 * array_slice( array_diff( raw, S ), ( page - 1 ) * per_page, per_page ). It is made of three reads, each with a limit that is written out:
 *  1. the probe: which of the ids to leave out match the filter now (post__in over at most $bound ids, never an empty list), which gives S and m;
 *  2. the window: the ids of the raw list from raw position K = ( page - 1 ) * per_page, per_page + m of them. S has m members, so the page, which starts
 *     c0 <= m eligible posts after K, ends at most m members of S after that: per_page + m is enough, and the total of the raw list is T;
 *  3. the posts of the page, read by their ids (post__in, orderby post__in, at most per_page of them, no row count) with the same filter again: a post that stopped
 *     matching after the window was read (its finding was removed meanwhile) is not shown as a row of the report.
 * The page is the window without S, leaving out its first c0 members, where c0 is the number of members of S that stand before the window (they have a larger id than the
 * first id of the window): the posts that the previous page already showed. The total that is shown is T - m.
 *
 * The three reads are not one snapshot. A post that changes between them can make a page one post longer or shorter for that request (a post that stopped matching is
 * left out by the third read, so the page is then shorter, and the total is the one the window read saw). Nothing here claims more.
 */
final class SkipWindow {

	/**
	 * Where the window starts in the raw list: the number of posts of the pages before this one.
	 *
	 * @param int $page     The page, 1-based; a smaller number is the first page.
	 * @param int $per_page Posts per page.
	 */
	public static function offset( int $page, int $per_page ): int {
		return ( max( 1, $page ) - 1 ) * max( 0, $per_page );
	}

	/**
	 * How many ids the window holds: a page, and one more for every post that is left out.
	 *
	 * @param int $per_page Posts per page.
	 * @param int $skipped  How many posts that are left out are in the raw list (m).
	 */
	public static function limit( int $per_page, int $skipped ): int {
		return max( 0, $per_page ) + max( 0, $skipped );
	}

	/**
	 * The ids of the page: the window without the posts that are left out, and without its first members that the earlier page already shows.
	 *
	 * @param array<int, int> $window   The ids of the raw list from position K, in descending order, at most per_page + m of them.
	 * @param array<int, int> $skipped  The ids that are left out and are in the raw list (the probe's answer), in any order.
	 * @param int             $per_page Posts per page.
	 * @return array<int, int>
	 */
	public static function page( array $window, array $skipped, int $per_page ): array {
		if ( $per_page < 1 || array() === $window ) {
			return array();
		}

		$window = array_values( $window );
		$left   = array_flip( array_unique( $skipped ) );
		$before = 0;

		foreach ( array_keys( $left ) as $id ) {
			if ( $id > $window[0] ) {
				++$before;
			}
		}

		$page = array();

		foreach ( $window as $id ) {
			if ( isset( $left[ $id ] ) ) {
				continue;
			}

			if ( $before > 0 ) {
				--$before;

				continue;
			}

			$page[] = $id;

			if ( count( $page ) === $per_page ) {
				break;
			}
		}

		return $page;
	}

	/**
	 * The number of posts the list has once the posts that are left out are taken away.
	 *
	 * @param int $raw_total The total of the raw list (T).
	 * @param int $skipped   How many posts that are left out are in the raw list (m).
	 */
	public static function total( int $raw_total, int $skipped ): int {
		return max( 0, $raw_total - max( 0, $skipped ) );
	}

	/**
	 * Reads one page of the list that the filter describes, in descending id order, without the posts that are left out.
	 *
	 * @param array<string, mixed> $filter    What a post must be to be in the list, as WP_Query arguments: post_type, post_status, has_password and the meta_query. No paging, order or id list.
	 * @param array<int, int>      $leave_out The ids of the posts to leave out; at most $bound of them are used (a list of a domain that refuses more never has more).
	 * @param int                  $page      The page, 1-based.
	 * @param int                  $per_page  Posts per page.
	 * @param int                  $bound     The most ids to leave out.
	 * @return array{posts: array<int, WP_Post>, total: int} The posts of the page, in order, and the total of the list.
	 */
	public static function query( array $filter, array $leave_out, int $page, int $per_page, int $bound ): array {
		$per_page = max( 1, $per_page );
		$leave    = array_slice( array_values( array_unique( array_filter( array_map( 'absint', $leave_out ) ) ) ), 0, max( 0, $bound ) );
		$skipped  = array();

		if ( array() !== $leave ) {
			$probe = new WP_Query(
				array_merge(
					$filter,
					self::list_arguments(),
					array(
						'post__in'       => $leave,
						'posts_per_page' => count( $leave ),
						'no_found_rows'  => true,
					)
				)
			);

			$skipped = array_map( 'intval', $probe->posts );
		}

		$read = new WP_Query(
			array_merge(
				$filter,
				self::list_arguments(),
				array(
					'offset'         => self::offset( $page, $per_page ),
					'posts_per_page' => self::limit( $per_page, count( $skipped ) ),
				)
			)
		);

		$ids   = self::page( array_map( 'intval', $read->posts ), $skipped, $per_page );
		$total = self::total( (int) $read->found_posts, count( $skipped ) );

		if ( array() === $ids ) {
			return array(
				'posts' => array(),
				'total' => $total,
			);
		}

		$shown = new WP_Query(
			array_merge(
				$filter,
				array(
					'post__in'               => $ids,
					'orderby'                => 'post__in',
					'posts_per_page'         => count( $ids ),
					'no_found_rows'          => true,
					'ignore_sticky_posts'    => true,
					'update_post_meta_cache' => true,
					'update_post_term_cache' => false,
					'lazy_load_term_meta'    => false,
				)
			)
		);

		return array(
			'posts' => array_values( array_filter( $shown->posts, static fn ( mixed $post ): bool => $post instanceof WP_Post ) ),
			'total' => $total,
		);
	}

	/**
	 * What the probe and the window have in common: the ids only, newest id first (the id is unique, so the order is total), and no cache that the screen does not use.
	 *
	 * @return array<string, mixed>
	 */
	private static function list_arguments(): array {
		return array(
			'fields'                 => 'ids',
			'orderby'                => 'ID',
			'order'                  => 'DESC',
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'lazy_load_term_meta'    => false,
		);
	}
}
