<?php
/**
 * One episode of the podcast feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Sitemap\XmlWriter;

/**
 * An accepted feed item: the address of the episode page (already judged by the shared indexing policy), the title, the optional summary, the GUID, the
 * enclosure (address, known length in bytes and media type), the moment of publication and the explicit flag. Immutable. create() answers null when the
 * item cannot be written as it is: a value with characters XML 1.0 cannot carry, an empty title, a length that is not positive, a media type that is not
 * an accepted one or a GUID that is not a GUID. Nothing is repaired, estimated or filled in.
 */
final class EpisodeItem {

	/**
	 * Creates the item from checked values; use create().
	 *
	 * @param int         $id        The post ID.
	 * @param string      $link      The address of the episode page.
	 * @param string      $title     The title.
	 * @param string|null $summary   The summary, null for none.
	 * @param string      $guid      The GUID.
	 * @param string      $audio_url The address of the media file.
	 * @param int         $length    The length of the file in bytes.
	 * @param string      $mime      The media type of the file.
	 * @param int         $published The moment of publication, Unix seconds UTC.
	 * @param bool|null   $explicit  The explicit flag, null for none.
	 */
	private function __construct(
		public readonly int $id,
		public readonly string $link,
		public readonly string $title,
		public readonly ?string $summary,
		public readonly string $guid,
		public readonly string $audio_url,
		public readonly int $length,
		public readonly string $mime,
		public readonly int $published,
		public readonly ?bool $explicit,
	) {
	}

	/**
	 * The item, or null when it cannot be written as it is.
	 *
	 * @param int     $id        The post ID, positive.
	 * @param string  $link      The address of the episode page.
	 * @param Episode $episode   The stored episode fields; they have to be complete.
	 * @param int     $published The moment of publication, Unix seconds UTC.
	 */
	public static function create( int $id, string $link, Episode $episode, int $published ): ?self {
		if ( $id < 1 || '' === $link || ! XmlWriter::is_xml_text( $link ) || ! $episode->is_complete() ) {
			return null;
		}

		if ( null === $episode->title || null === $episode->guid || null === $episode->audio_url || null === $episode->length || null === $episode->mime ) {
			return null;
		}

		if ( $episode->length < 1 || ! in_array( $episode->mime, Fields::ENCLOSURE_TYPES, true ) || ! Episode::is_guid( $episode->guid ) ) {
			return null;
		}

		return new self( $id, $link, $episode->title, $episode->summary, $episode->guid, $episode->audio_url, $episode->length, $episode->mime, $published, $episode->explicit );
	}
}
