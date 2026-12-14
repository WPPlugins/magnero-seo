<?php
/**
 * The neighbours of a page in a run of pages.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Technical;

/**
 * Which pages are the real neighbours of the page that is shown, for the "prev" and "next" links of a paginated archive or of a post that is split into pages. A
 * neighbour exists only inside the real bounds: the first page has no previous page, the last page has no next page, and a page number outside 1 to the last page is
 * a page that does not exist and has no neighbour at all (nothing is invented for it). There is no link to the first or the last page. Pure.
 */
final class Neighbours {

	/**
	 * The marker that splits the text of a post into pages.
	 */
	public const PAGE_BREAK = '<!--nextpage-->';

	/**
	 * The page numbers before and after a page.
	 *
	 * @param int $current The page that is shown, 1 or more.
	 * @param int $last    The number of pages there really are, 1 or more.
	 * @return array{prev: int|null, next: int|null}
	 */
	public static function of( int $current, int $last ): array {
		if ( $current < 1 || $last < 1 || $current > $last ) {
			return array(
				'prev' => null,
				'next' => null,
			);
		}

		return array(
			'prev' => $current > 1 ? $current - 1 : null,
			'next' => $current < $last ? $current + 1 : null,
		);
	}

	/**
	 * The number of pages of a post's text: one more than the number of page breaks in it, the way WordPress itself counts them when it decides whether a page number of
	 * a post exists. A filter of another plugin that changes the pages of a post is not looked at (see PaginationOutput).
	 *
	 * @param string $content The stored text of the post.
	 */
	public static function pages_in( string $content ): int {
		return substr_count( $content, self::PAGE_BREAK ) + 1;
	}
}
