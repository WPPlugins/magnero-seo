<?php
/**
 * The one image of an article, chosen from the bounded candidates the caller supplies.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema;

use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\ImageFacts;
use MagneroSEO\Domain\SocialImage;
use MagneroSEO\Domain\Url;
use Throwable;

/**
 * Turns the featured image and the first body images of one public article into the one inline ImageObject of its
 * BlogPosting, or into nothing. The featured image comes first, then the images of the body in document order; the first
 * candidate that the media library can tie to a registered, public, supported and large enough image wins. Nothing is
 * invented: no site logo, no global default, no custom social image and no image of another page is ever a fallback.
 *
 * What it is: a stateless function of the three values it is given. It reads no setting, request, clock, environment or
 * global, performs no I/O of its own, adds no hook and keeps nothing between calls. The only outside call is the one call
 * of the media library port (ImageCatalog::inspect()), which owns every lookup, the exact URL match, the uploads boundary,
 * the public parent rule and the query budget. It is not repeated, weakened or second guessed here, and no file is read,
 * no network is used and no size is measured: the facts are what the media library stored.
 *
 * The candidates are the ones ContentImages produces and only looked at as plain data. The featured image is a positive
 * integer attachment ID. The body is a list of {url, id} entries. A value of any other type is absent, and no method is
 * called on, no cast is applied to and nothing is iterated of an object that is passed in place of a value: an object is
 * never converted, counted or walked, whatever it implements.
 *
 * Limits, chosen on purpose. Only the first 16 entries of the body list are read (SocialImage::MAX_CONTENT_IMAGES, the
 * limit the extraction of the body already has), whether they are usable or not: the 17th entry and later ones are never
 * looked at, and a longer list costs no more. With the featured image that makes at most 17 candidates for the one batch,
 * below the limit of the port (ImageCatalog::MAX_CANDIDATES). This is the bounded choice of one representative image,
 * not an export of the media of the article. An entry without a valid absolute http(s) URL is skipped (a rejected one is
 * noted) and an identical entry (same URL and same ID hint) is asked for once. With no candidate at all the catalog is not
 * called. With any, it is called once, with the candidates keyed by position, featured image first.
 *
 * The answer is not trusted before it is checked as a whole: it must have exactly the keys that were asked and an
 * ImageFacts for each; anything else (a missing, an extra or a wrong typed entry) refuses the whole batch and no image
 * is chosen. An exception of the catalog is caught and also gives no image. Both give one fixed note and nothing of the
 * exception, the URLs or the identifiers. Each fact is then judged by the one product policy SocialImage::judge() (a JPEG,
 * PNG, WebP or GIF of at least 200 pixels on both sides, with a valid URL); a rejection reason that is not in its known
 * vocabulary is noted as "not_media". That 200 by 200 minimum is the product's own policy, the one of the social image,
 * not the minimum of any search engine: it is below the 50,000 pixels that Google recommends for best results, and a
 * single image is no promise of a rich result. No resizing, cropping, variant, aspect ratio or crawlability check is made.
 *
 * Output: {"image": {"@type": "ImageObject", "url", "width", "height"}, "diagnostics": [...]} for the winner, with fresh
 * plain values and nothing else on it (no "@id", caption, alternative text or attachment data), or {"image": null, ...}.
 * The notes are fixed codes, at most one per source and reason ("featured:too_small", "content:invalid_url") for the
 * candidates that were tried before the winner (or all of them when none won), and "catalog_invalid" or "catalog_failed";
 * they hold no URL, identifier or name. The shared GraphValidator has the last word on the shape of the image.
 */
final class ArticleImage {

	/**
	 * Most entries of the body list that are read, usable or not: the first sixteen IMG tags the extraction keeps.
	 */
	public const MAX_CONTENT_ENTRIES = SocialImage::MAX_CONTENT_IMAGES;

	/**
	 * Most candidates one batch can hold: the featured image and the body entries.
	 */
	public const MAX_CANDIDATES = 1 + self::MAX_CONTENT_ENTRIES;

	/**
	 * The source of the featured image in a note.
	 */
	public const SOURCE_FEATURED = 'featured';

	/**
	 * The source of an image of the body in a note.
	 */
	public const SOURCE_CONTENT = 'content';

	/**
	 * The note of an answer of the catalog that does not match the candidates that were asked.
	 */
	public const CATALOG_INVALID = 'catalog_invalid';

	/**
	 * The note of a catalog that failed with an exception.
	 */
	public const CATALOG_FAILED = 'catalog_failed';

	/**
	 * Chooses the image of one article.
	 *
	 * @param ImageCatalog $catalog  The media library facts; called at most once.
	 * @param mixed        $featured The attachment ID of the featured image, any type; only a positive integer counts.
	 * @param mixed        $content  The images of the body as a list of {url, id} entries, any type; only the first sixteen entries are read.
	 * @return array{image: array{'@type': string, url: string, width: int, height: int}|null, diagnostics: string[]} The inline ImageObject of the first usable candidate or null, and the fixed notes.
	 */
	public static function choose( ImageCatalog $catalog, mixed $featured, mixed $content ): array {
		$asked   = array();
		$sources = array();
		$notes   = array();
		$seen    = array();

		if ( is_int( $featured ) && $featured > 0 ) {
			$asked[]   = array(
				'url' => '',
				'id'  => $featured,
			);
			$sources[] = self::SOURCE_FEATURED;
		}

		foreach ( is_array( $content ) ? array_slice( $content, 0, self::MAX_CONTENT_ENTRIES ) : array() as $entry ) {
			$raw = is_array( $entry ) ? ( $entry['url'] ?? null ) : null;

			if ( null === $raw || '' === $raw ) {
				continue;
			}

			$url = Url::sanitize( $raw );

			if ( null === $url ) {
				self::note( $notes, self::SOURCE_CONTENT . ':' . SocialImage::REASON_INVALID_URL );

				continue;
			}

			$hint = $entry['id'] ?? 0;
			$hint = is_int( $hint ) && $hint > 0 ? $hint : 0;
			$key  = $hint . '|' . $url;

			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$asked[]      = array(
				'url' => $url,
				'id'  => $hint,
			);
			$sources[]    = self::SOURCE_CONTENT;
		}

		if ( array() === $asked ) {
			return self::result( null, $notes );
		}

		try {
			$answers = $catalog->inspect( $asked );
		} catch ( Throwable ) {
			return self::result( null, array( self::CATALOG_FAILED ) );
		}

		if ( ! self::corresponds( $answers, count( $asked ) ) ) {
			return self::result( null, array( self::CATALOG_INVALID ) );
		}

		foreach ( $sources as $index => $source ) {
			$facts  = $answers[ $index ];
			$reason = SocialImage::judge( $facts );

			if ( '' === $reason ) {
				$url = Url::sanitize( $facts->url );

				if ( null !== $url ) {
					return self::result(
						array(
							'@type'  => 'ImageObject',
							'url'    => $url,
							'width'  => $facts->width,
							'height' => $facts->height,
						),
						$notes
					);
				}

				$reason = SocialImage::REASON_INVALID_URL;
			}

			self::note( $notes, $source . ':' . ( in_array( $reason, SocialImage::REASONS, true ) ? $reason : SocialImage::REASON_NOT_MEDIA ) );
		}

		return self::result( null, $notes );
	}

	/**
	 * Whether the answer of the catalog is exactly one ImageFacts for each position that was asked, and nothing else.
	 *
	 * @param array<array-key, mixed> $answers The answer of the catalog.
	 * @param int                     $asked   How many candidates were asked, which are the positions 0 to asked - 1.
	 */
	private static function corresponds( array $answers, int $asked ): bool {
		if ( count( $answers ) !== $asked ) {
			return false;
		}

		for ( $index = 0; $index < $asked; ++$index ) {
			if ( ! ( $answers[ $index ] ?? null ) instanceof ImageFacts ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Adds a note once.
	 *
	 * @param string[] $notes The notes so far.
	 * @param string   $note  The fixed note.
	 */
	private static function note( array &$notes, string $note ): void {
		if ( ! in_array( $note, $notes, true ) ) {
			$notes[] = $note;
		}
	}

	/**
	 * The result of a choice.
	 *
	 * @param array{'@type': string, url: string, width: int, height: int}|null $image The image, null for none.
	 * @param string[]                                                          $notes The fixed notes.
	 * @return array{image: array{'@type': string, url: string, width: int, height: int}|null, diagnostics: string[]}
	 */
	private static function result( ?array $image, array $notes ): array {
		return array(
			'image'       => $image,
			'diagnostics' => $notes,
		);
	}
}
