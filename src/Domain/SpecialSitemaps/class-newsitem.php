<?php
/**
 * One article of the news sitemap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Sitemap\XmlWriter;

/**
 * An accepted news entry: the address of the article (already judged by the shared indexing policy), its real title and the moment of its first
 * publication. Immutable. create() answers null when the values cannot be written as they are: an address or a title with characters XML 1.0 cannot
 * carry, an empty title, a title longer than the field allows. Nothing is repaired, cut or replaced by the title of the site or by another field.
 */
final class NewsItem {

	/**
	 * Creates the item from checked values; use create().
	 *
	 * @param int    $id        The post ID.
	 * @param string $loc       The address of the article.
	 * @param string $title     The title of the article.
	 * @param int    $published The moment of the first publication, Unix seconds UTC.
	 */
	private function __construct(
		public readonly int $id,
		public readonly string $loc,
		public readonly string $title,
		public readonly int $published,
	) {
	}

	/**
	 * The item, or null when a value cannot be written as it is.
	 *
	 * @param int    $id        The post ID, positive.
	 * @param string $loc       The address of the article.
	 * @param string $title     The plain title of the article.
	 * @param int    $published The moment of the first publication, Unix seconds UTC.
	 */
	public static function create( int $id, string $loc, string $title, int $published ): ?self {
		if ( $id < 1 || '' === $loc || ! XmlWriter::is_xml_text( $loc ) || ! Fields::is_plain( $title ) || '' === $title || mb_strlen( $title, 'UTF-8' ) > Limits::NEWS_TITLE_CHARS ) {
			return null;
		}

		return new self( $id, $loc, $title, $published );
	}
}
