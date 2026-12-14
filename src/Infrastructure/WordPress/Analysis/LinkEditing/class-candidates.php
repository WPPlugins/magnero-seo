<?php
/**
 * Finds the posts a link change may concern, one bounded page at a time.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\LinkEditing\Capacity;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkService;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Query;

/**
 * Two ways to find posts instead of naming them, both read-only and both a LIST OF CANDIDATES that the preview then checks one by one against the actual text of each
 * post (a candidate without a real occurrence is shown as such and is never edited):
 *
 *  - linking(): the posts that the stored link facts say link to a post of this site. The facts come from the last scan, so they may be out of date, and the list the
 *    scan keeps is bounded (LinksDocument::MAX_INBOUND); when it was cut, the answer says so;
 *  - search(): the posts whose title, excerpt or text contains a text (a phrase, an old address): one paged query ordered by ID that the user may edit, at most
 *    Capacity::DISCOVERY_PAGE posts per page and Capacity::DISCOVERY_PAGES pages. It is a read; nothing is changed by it.
 *
 * A page of more posts than one operation may hold is never longer than Capacity::OBJECTS, and the next page is asked for by number: the caller sees "more" and makes
 * the next operation on purpose, so no post is dropped without being said.
 */
final class Candidates {

	/**
	 * Creates the finder.
	 *
	 * @param LinkService   $links   The link service (stored link facts).
	 * @param ObjectSupport $support Supported post types.
	 */
	public function __construct( private readonly LinkService $links, private readonly ObjectSupport $support ) {
	}

	/**
	 * The posts that link to a post, from the stored link facts.
	 *
	 * @param int $post_id The post that is linked to.
	 * @param int $page    Page, from 1.
	 * @return array{ids: array<int, int>, more: bool, total: int, capped: bool}
	 */
	public function linking( int $post_id, int $page ): array {
		$document = $this->links->document( $post_id );

		if ( null === $document ) {
			return $this->answer( array(), false, 0, false );
		}

		$sources = array();

		foreach ( $document->inbound as $entry ) {
			$sources[ (int) $entry['source'] ] = true;
		}

		$ids = array_keys( $sources );

		sort( $ids );

		return $this->answer( array_slice( $ids, ( $page - 1 ) * Capacity::DISCOVERY_PAGE, Capacity::DISCOVERY_PAGE ), count( $ids ) > $page * Capacity::DISCOVERY_PAGE, count( $ids ), $document->inbound_capped );
	}

	/**
	 * The posts whose text contains a text.
	 *
	 * @param string $text The text, at least three characters.
	 * @param int    $page Page, from 1.
	 * @return array{ids: array<int, int>, more: bool, total: int, capped: bool}
	 */
	public function search( string $text, int $page ): array {
		$text = trim( mb_substr( $text, 0, 200, 'UTF-8' ) );

		if ( mb_strlen( $text, 'UTF-8' ) < 3 ) {
			return $this->answer( array(), false, 0, false );
		}

		$query = new WP_Query(
			array(
				'post_type'              => $this->support->post_types(),
				'post_status'            => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				's'                      => $text,
				'sentence'               => true,
				'perm'                   => 'editable',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'posts_per_page'         => Capacity::DISCOVERY_PAGE,
				'paged'                  => $page,
				'fields'                 => 'ids',
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$ids = array_map( 'intval', is_array( $query->posts ) ? $query->posts : array() );

		return $this->answer( $ids, (int) $query->found_posts > $page * Capacity::DISCOVERY_PAGE, (int) $query->found_posts, false );
	}

	/**
	 * The answer of a finder.
	 *
	 * @param array<int, int> $ids    The posts of the page.
	 * @param bool            $more   Whether there are more pages.
	 * @param int             $total  How many posts were found in all.
	 * @param bool            $capped Whether the source of the list is known to be cut short.
	 * @return array{ids: array<int, int>, more: bool, total: int, capped: bool}
	 */
	private function answer( array $ids, bool $more, int $total, bool $capped ): array {
		return array(
			'ids'    => $ids,
			'more'   => $more,
			'total'  => $total,
			'capped' => $capped,
		);
	}
}
