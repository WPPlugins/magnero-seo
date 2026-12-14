<?php
/**
 * A read-only adapter from the stored VideoObject entries of the advanced schema to the videos of the video sitemap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use MagneroSEO\Domain\Schema\Advanced\PostDocument as SchemaDocument;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\Video;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;

/**
 * Reads the stored schema document of a post (the one row of post meta of the advanced schema, whose key is the caller's) as text that the bounded scope
 * already answered, and turns each enabled VideoObject entry into a Video under exactly the rules of an authored video (Video::read()). It is read only: it
 * writes nothing, never touches the schema module and never asks whether that module is on.
 *
 * What it does NOT mean: that the schema graph of the page prints these videos. The schema module may be off, the entry may be hidden by a template or a
 * visibility rule, and nothing here claims otherwise. What the sitemap lists is what is stored, judged by the rules of the sitemap, and the diagnostics call
 * the source "schema document", never "emitted graph". An entry that does not meet those rules (a title over 100 characters, an address that is not public in
 * form, no thumbnail) is skipped and counted, never repaired. The duration is read from its ISO 8601 form ("PT2M30S", "P1DT2H") and is left out, counted,
 * when it is not one or is outside 1 to 28,800 seconds: the video itself stays, since the duration is optional. Nothing is guessed, fetched or invented:
 * no thumbnail from a player address, no title from the page.
 */
final class SchemaVideos {

	/**
	 * Creates the adapter.
	 *
	 * @param string $key The meta key of the schema document of a post.
	 */
	public function __construct( private readonly string $key ) {
	}

	/**
	 * The meta key the sources have to read for it.
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * The videos of a stored schema document.
	 *
	 * @param mixed $raw The stored text as get_post_meta( $id, $key, true ) answers it, any type (a missing or damaged document has no videos).
	 * @return array{videos: array<int, Video>, skipped: int, dropped: int} The usable videos in the order of their entries (a schema document holds at most 16 entries of all types, so no cap is needed here; the sitemap counts what it drops), the number of entries that were skipped and the number of durations that were left out.
	 */
	public function from_raw( mixed $raw ): array {
		$none = array(
			'videos'  => array(),
			'skipped' => 0,
			'dropped' => 0,
		);

		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > Limits::POST_DOCUMENT_BYTES ) {
			return $none;
		}

		$read = JsonOption::interpret( $raw );

		if ( JsonOption::PRESENT !== $read['status'] || null === $read['document'] ) {
			return $none;
		}

		$parsed = SchemaDocument::from_array( $read['document'] );

		if ( SchemaDocument::CURRENT !== $parsed['state'] ) {
			return $none;
		}

		$videos  = array();
		$skipped = 0;
		$dropped = 0;
		$number  = 0;

		foreach ( $parsed['document']->entries() as $entry ) {
			if ( 'VideoObject' !== $entry->type || ! $entry->enabled ) {
				continue;
			}

			++$number;

			$mapped = self::map( $entry->values, $number );

			if ( $mapped['dropped'] ) {
				++$dropped;
			}

			$issues = array();
			$video  = Video::read( $mapped['video'], 'schema', $issues );

			if ( null === $video || array() !== $issues ) {
				++$skipped;

				continue;
			}

			$videos[] = $video;
		}

		return array(
			'videos'  => $videos,
			'skipped' => $skipped,
			'dropped' => $dropped,
		);
	}

	/**
	 * The seconds of an ISO 8601 duration made of days, hours, minutes and seconds, null for anything else or a total outside 1 to 28,800.
	 *
	 * @param string $value The duration, for example PT2M30S.
	 */
	public static function seconds( string $value ): ?int {
		$parts = array();

		if ( 'P' === $value || 'PT' === $value || 1 !== preg_match( '/\AP(?:([0-9]{1,3})D)?(?:T(?:([0-9]{1,3})H)?(?:([0-9]{1,4})M)?(?:([0-9]{1,5})S)?)?\z/', $value, $parts ) ) {
			return null;
		}

		$total = ( (int) ( $parts[1] ?? 0 ) * 86400 ) + ( (int) ( $parts[2] ?? 0 ) * 3600 ) + ( (int) ( $parts[3] ?? 0 ) * 60 ) + (int) ( $parts[4] ?? 0 );

		return $total >= Limits::VIDEO_DURATION_MIN && $total <= Limits::VIDEO_DURATION_MAX ? $total : null;
	}

	/**
	 * The fields of a VideoObject entry as the fields of a video, with a made-up identifier of the adapter (never stored).
	 *
	 * @param array<string, mixed> $values The values of the entry.
	 * @param int                  $number The position of the entry among the video entries, from 1.
	 * @return array{video: array<string, mixed>, dropped: bool} The video fields, and whether a duration was left out.
	 */
	private static function map( array $values, int $number ): array {
		$video   = array( 'id' => 's' . $number );
		$dropped = false;
		$pairs   = array(
			'name'        => 'title',
			'description' => 'description',
			'contentUrl'  => 'content_url',
			'embedUrl'    => 'player_url',
			'uploadDate'  => 'published',
		);

		foreach ( $pairs as $from => $to ) {
			if ( isset( $values[ $from ] ) && is_string( $values[ $from ] ) && '' !== $values[ $from ] ) {
				$video[ $to ] = $values[ $from ];
			}
		}

		$thumbnails = $values['thumbnailUrl'] ?? null;

		if ( is_array( $thumbnails ) && isset( $thumbnails[0] ) && is_string( $thumbnails[0] ) ) {
			$video['thumbnail_url'] = $thumbnails[0];
		}

		if ( isset( $values['duration'] ) && is_string( $values['duration'] ) && '' !== $values['duration'] ) {
			$seconds = self::seconds( $values['duration'] );

			if ( null === $seconds ) {
				$dropped = true;
			} else {
				$video['duration'] = $seconds;
			}
		}

		return array(
			'video'   => $video,
			'dropped' => $dropped,
		);
	}
}
