<?php
/**
 * One accepted sitemap entry.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use InvalidArgumentException;
use MagneroSEO\Domain\Url;

/**
 * One accepted candidate for a sitemap: an immutable value that has passed the protocol checks, nothing else.
 *
 * What an entry says is checked here: a loc that is an absolute http(s) URL (Url::sanitize()) of fewer than 2,048
 * characters, valid UTF-8 and made only of XML 1.0 characters; an optional canonical lastmod (Lastmod); at most 1,000
 * distinct image locs, each checked like a loc. Nothing is repaired: a value that does not pass is rejected as it is.
 *
 * What an entry does NOT say is anything this layer cannot know. Whether the page is public, indexable or the
 * preferred canonical, whether an image is registered media, whether its host is the site's own or a registered CDN,
 * and whether a file may be fetched are decisions of the source adapter and of the eligibility policy that come before
 * an entry is made; an Entry is the result of those decisions and never a proof of them. An image may be on another
 * host than the page.
 *
 * The id is the keyset position of the source row (a post ID, a term ID, a user ID): a positive integer that is
 * strictly ascending in a source, used to cut windows. An entry for a sitemap index, which has no source row, has no id.
 * Image captions, titles, geo locations and licenses, priority and changefreq are not part of an entry and never written.
 */
final class Entry {

	/**
	 * The id is not a positive integer.
	 */
	public const REASON_ID = 'invalid_id';

	/**
	 * The loc is not a string, or is not valid UTF-8.
	 */
	public const REASON_LOC_ENCODING = 'loc_encoding';

	/**
	 * The loc is 2,048 characters or longer.
	 */
	public const REASON_LOC_TOO_LONG = 'loc_too_long';

	/**
	 * The loc has a character XML 1.0 cannot carry: NUL and other control characters, a noncharacter.
	 */
	public const REASON_LOC_XML_CHARS = 'loc_xml_chars';

	/**
	 * The loc is not an absolute, credential-free http(s) URL as Url::sanitize() reads it.
	 */
	public const REASON_LOC_URL = 'loc_url';

	/**
	 * The lastmod is not a canonical Lastmod value.
	 */
	public const REASON_LASTMOD = 'invalid_lastmod';

	/**
	 * The images are not a list of strings.
	 */
	public const REASON_IMAGES = 'invalid_images';

	/**
	 * One image loc fails any of the loc rules.
	 */
	public const REASON_IMAGE_LOC = 'invalid_image_loc';

	/**
	 * More than 1,000 distinct image locs.
	 */
	public const REASON_IMAGE_COUNT = 'too_many_images';

	/**
	 * Creates the entry; use accept() or create().
	 *
	 * @param int|null    $id      Keyset position of the source row, positive; null for an index entry.
	 * @param string      $loc     Absolute URL of the page.
	 * @param string|null $lastmod Canonical lastmod, null when there is none.
	 * @param string[]    $images  Distinct image locs in the given order, at most 1,000.
	 */
	private function __construct(
		public readonly ?int $id,
		public readonly string $loc,
		public readonly ?string $lastmod,
		public readonly array $images,
	) {
	}

	/**
	 * Checks a candidate and returns the accepted entry, or the REASON_* code that rejected it. Meant for source
	 * adapters that count and skip rejected candidates.
	 *
	 * The images are a list; repeated image locs are collapsed to their first occurrence, in order, and the limit of
	 * 1,000 counts the distinct ones.
	 *
	 * @param int|null $id      Keyset position of the source row, positive; null for an index entry.
	 * @param mixed    $loc     Absolute URL of the page, any type.
	 * @param mixed    $lastmod Canonical lastmod (see Lastmod::choose()) or null, any type.
	 * @param mixed    $images  List of image locs, any type.
	 * @return self|string The entry, or one of the REASON_* constants.
	 */
	public static function accept( ?int $id, mixed $loc, mixed $lastmod = null, mixed $images = array() ): self|string {
		if ( null !== $id && $id < 1 ) {
			return self::REASON_ID;
		}

		if ( ! is_string( $loc ) ) {
			return self::REASON_LOC_ENCODING;
		}

		$problem = self::loc_problem( $loc );

		if ( null !== $problem ) {
			return $problem;
		}

		if ( null !== $lastmod && ( ! is_string( $lastmod ) || ! Lastmod::is_valid( $lastmod ) ) ) {
			return self::REASON_LASTMOD;
		}

		$distinct = self::distinct_images( $images );

		if ( is_string( $distinct ) ) {
			return $distinct;
		}

		return new self( $id, $loc, $lastmod, $distinct );
	}

	/**
	 * The accepted entry; the same checks as accept().
	 *
	 * @param int|null $id      Keyset position of the source row, positive; null for an index entry.
	 * @param mixed    $loc     Absolute URL of the page, any type.
	 * @param mixed    $lastmod Canonical lastmod or null, any type.
	 * @param mixed    $images  List of image locs, any type.
	 * @throws InvalidArgumentException When the candidate is rejected; the message holds the reason code only.
	 */
	public static function create( ?int $id, mixed $loc, mixed $lastmod = null, mixed $images = array() ): self {
		$entry = self::accept( $id, $loc, $lastmod, $images );

		if ( is_string( $entry ) ) {
			$error = new InvalidArgumentException( 'The sitemap entry was rejected: ' . $entry . '.' );

			throw $error;
		}

		return $entry;
	}

	/**
	 * The reason a loc (a page or an image) fails the loc rules, null when it passes: valid UTF-8, fewer than 2,048
	 * characters, XML 1.0 characters only, and exactly what Url::sanitize() accepts.
	 *
	 * @param string $loc The loc to check.
	 */
	private static function loc_problem( string $loc ): ?string {
		if ( ! mb_check_encoding( $loc, 'UTF-8' ) ) {
			return self::REASON_LOC_ENCODING;
		}

		if ( mb_strlen( $loc, 'UTF-8' ) > Limits::MAX_LOC_LENGTH ) {
			return self::REASON_LOC_TOO_LONG;
		}

		if ( ! XmlWriter::is_xml_text( $loc ) ) {
			return self::REASON_LOC_XML_CHARS;
		}

		return Url::sanitize( $loc ) === $loc ? null : self::REASON_LOC_URL;
	}

	/**
	 * The distinct image locs of a candidate in their first-seen order, or the REASON_* code that rejects them.
	 *
	 * @param mixed $images The candidate images, any type.
	 * @return string[]|string The list, or a REASON_* constant.
	 */
	private static function distinct_images( mixed $images ): array|string {
		if ( ! is_array( $images ) || ! array_is_list( $images ) ) {
			return self::REASON_IMAGES;
		}

		$seen     = array();
		$distinct = array();

		foreach ( $images as $image ) {
			if ( ! is_string( $image ) || null !== self::loc_problem( $image ) ) {
				return self::REASON_IMAGE_LOC;
			}

			if ( isset( $seen[ $image ] ) ) {
				continue;
			}

			if ( count( $distinct ) >= Limits::MAX_IMAGES ) {
				return self::REASON_IMAGE_COUNT;
			}

			$seen[ $image ] = true;
			$distinct[]     = $image;
		}

		return $distinct;
	}
}
