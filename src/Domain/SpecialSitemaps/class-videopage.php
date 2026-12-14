<?php
/**
 * One page of the video sitemap with its videos.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Sitemap\XmlWriter;

/**
 * An accepted video entry: the address of a page (already judged by the shared indexing policy) and the complete videos that the page shows, from one to
 * sixteen. Immutable. create() answers null when the page cannot be written as it is: no video, more than sixteen, a video that is incomplete, one whose
 * file or player address is the address of the page itself, or an address with characters XML 1.0 cannot carry.
 */
final class VideoPage {

	/**
	 * Creates the entry from checked values; use create().
	 *
	 * @param int               $id     The post ID.
	 * @param string            $loc    The address of the page.
	 * @param array<int, Video> $videos The videos of the page.
	 */
	private function __construct(
		public readonly int $id,
		public readonly string $loc,
		public readonly array $videos,
	) {
	}

	/**
	 * The entry, or null when it cannot be written as it is.
	 *
	 * @param int               $id     The post ID, positive.
	 * @param string            $loc    The address of the page.
	 * @param array<int, Video> $videos The videos of the page, in the order they are written.
	 */
	public static function create( int $id, string $loc, array $videos ): ?self {
		if ( $id < 1 || '' === $loc || ! XmlWriter::is_xml_text( $loc ) || array() === $videos || count( $videos ) > Limits::VIDEOS_PER_POST ) {
			return null;
		}

		foreach ( $videos as $video ) {
			if ( ! $video->is_complete() || ( null !== $video->content_url && PublicUrl::same_page( $video->content_url, $loc ) ) || ( null !== $video->player_url && PublicUrl::same_page( $video->player_url, $loc ) ) ) {
				return null;
			}
		}

		return new self( $id, $loc, array_values( $videos ) );
	}
}
