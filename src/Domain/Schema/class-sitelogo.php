<?php
/**
 * The one logo the site owner chose, checked against what the media library stored.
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
 * Turns the attachment ID of the logo that an administrator explicitly picked into the one inline ImageObject of a logo,
 * or into nothing. Nothing is invented: no featured image, no social image, no site icon, no image of the content and no
 * other attachment is ever a fallback, and a missing ID is simply no logo, without a note.
 *
 * What it is: a stateless function of the two values it is given. It reads no setting, request, clock, environment or
 * global, performs no I/O of its own, adds no hook, caches nothing and keeps nothing between calls. The only outside call
 * is the one call of the media library port (ImageCatalog::inspect()), at most once and with exactly one candidate, the
 * attachment ID with an empty URL. The media library owns every lookup and every fact behind it: that the attachment is
 * registered and public, that its MIME type, file extension and metadata agree, and the query budget. It is not repeated
 * or second guessed here. This class reads no file, opens no connection and measures nothing, so it makes no claim that
 * the file exists, that a crawler can fetch it or that it has any particular background or content.
 *
 * The ID is plain data and nothing else counts. Only a positive integer is an ID; null and the integer 0 mean that no
 * logo was chosen and are silent, and the catalog is not called. Any other value (a numeric string, a boolean, a float, a
 * negative integer, an array or an object) is not converted: it gives the one fixed note "logo_id_invalid" and the catalog
 * is not called. An object is never called, cast, counted or walked, whatever it implements.
 *
 * The answer of the catalog is not trusted before it is checked as a whole: it must be exactly one entry at position 0
 * and that entry must be an ImageFacts. Anything else (an empty or longer answer, another key, another type) refuses the
 * answer and gives "catalog_invalid"; an exception or error of the catalog gives "catalog_failed". Both are fixed notes
 * that hold nothing of the exception, the identifier or the answer.
 *
 * Facts are accepted by this class's own policy. The URL must be an absolute http(s) URL that Url::sanitize() accepts,
 * the MIME type must be exactly one of image/jpeg, image/png, image/webp and image/gif in lower case, and the width and
 * the height must be integers of at least 112 pixels. That is the minimum for a logo that Google documents for the
 * Organization structured data (112 by 112 pixels); it is not the 200 pixel minimum of SocialImage::judge(), which is
 * not called. The policy of this product is limited to these four formats on purpose: it does not claim they are all the
 * formats a search engine supports. There is no aspect ratio check, no resizing, no cropping and no color check, and a
 * logo of this shape is no promise of a rich result. A URL is kept as Url::sanitize() accepts it (Unicode, percent
 * escapes and the case of a query are not changed).
 *
 * A rejection of the catalog carries its reason code. A code that is in the known vocabulary of SocialImage::REASONS is
 * passed on; any other code is replaced by "not_media", so an arbitrary string never leaves this class. Every note is
 * "logo:" followed by one reason, or one of the fixed notes above, and holds no URL, identifier or name.
 *
 * Output: {"logo": {"@type": "ImageObject", "url", "width", "height"}, "diagnostics": [...]} for an accepted logo, with
 * fresh plain values and nothing else on it (no "@id", caption, title, author or nested logo), or {"logo": null, ...}.
 * A logo that is too small or broken only means no logo here; what the caller does with the node that would have carried
 * it (an Organization, a Person) is decided by the caller and is not touched by this class.
 */
final class SiteLogo {

	/**
	 * Smallest side of a logo, in pixels: the minimum that Google documents for the logo of an Organization.
	 */
	public const MIN_SIZE = 112;

	/**
	 * The MIME types that are accepted, exactly as written.
	 */
	public const MIME_TYPES = array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' );

	/**
	 * The source of the logo in a note.
	 */
	public const SOURCE = 'logo';

	/**
	 * The note of a value that is given as the attachment ID and is not a positive integer.
	 */
	public const ID_INVALID = 'logo_id_invalid';

	/**
	 * The note of an answer of the catalog that does not match the one candidate that was asked.
	 */
	public const CATALOG_INVALID = 'catalog_invalid';

	/**
	 * The note of a catalog that failed with an exception.
	 */
	public const CATALOG_FAILED = 'catalog_failed';

	/**
	 * Chooses the logo of the site.
	 *
	 * @param ImageCatalog $catalog       The media library facts; called at most once.
	 * @param mixed        $attachment_id The attachment ID of the chosen logo, any type; only a positive integer counts and null or 0 mean no logo.
	 * @return array{logo: array{'@type': string, url: string, width: int, height: int}|null, diagnostics: string[]} The inline ImageObject of the logo or null, and the fixed notes.
	 */
	public static function choose( ImageCatalog $catalog, mixed $attachment_id ): array {
		if ( null === $attachment_id || 0 === $attachment_id ) {
			return self::result( null, array() );
		}

		if ( ! is_int( $attachment_id ) || $attachment_id < 1 ) {
			return self::result( null, array( self::ID_INVALID ) );
		}

		try {
			$answers = $catalog->inspect(
				array(
					array(
						'url' => '',
						'id'  => $attachment_id,
					),
				)
			);
		} catch ( Throwable ) {
			return self::result( null, array( self::CATALOG_FAILED ) );
		}

		if ( ! self::corresponds( $answers ) ) {
			return self::result( null, array( self::CATALOG_INVALID ) );
		}

		$facts  = $answers[0];
		$reason = self::judge( $facts );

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
					array()
				);
			}

			$reason = SocialImage::REASON_INVALID_URL;
		}

		return self::result( null, array( self::SOURCE . ':' . $reason ) );
	}

	/**
	 * Whether the answer of the catalog is exactly one ImageFacts at position 0, and nothing else.
	 *
	 * @param array<array-key, mixed> $answers The answer of the catalog.
	 */
	private static function corresponds( array $answers ): bool {
		return 1 === count( $answers ) && ( $answers[0] ?? null ) instanceof ImageFacts;
	}

	/**
	 * Whether the facts are good enough for a logo: the reason code when they are not, an empty string when they are.
	 *
	 * @param ImageFacts $facts The facts, or the rejection, of the catalog.
	 */
	private static function judge( ImageFacts $facts ): string {
		if ( $facts->is_rejected() ) {
			return in_array( $facts->reason, SocialImage::REASONS, true ) ? $facts->reason : SocialImage::REASON_NOT_MEDIA;
		}

		if ( null === Url::sanitize( $facts->url ) ) {
			return SocialImage::REASON_INVALID_URL;
		}

		if ( ! in_array( $facts->mime, self::MIME_TYPES, true ) ) {
			return SocialImage::REASON_TYPE_UNSUPPORTED;
		}

		if ( $facts->width < 1 || $facts->height < 1 ) {
			return SocialImage::REASON_NO_METADATA;
		}

		if ( $facts->width < self::MIN_SIZE || $facts->height < self::MIN_SIZE ) {
			return SocialImage::REASON_TOO_SMALL;
		}

		return '';
	}

	/**
	 * The result of a choice.
	 *
	 * @param array{'@type': string, url: string, width: int, height: int}|null $logo  The logo, null for none.
	 * @param string[]                                                          $notes The fixed notes.
	 * @return array{logo: array{'@type': string, url: string, width: int, height: int}|null, diagnostics: string[]}
	 */
	private static function result( ?array $logo, array $notes ): array {
		return array(
			'logo'        => $logo,
			'diagnostics' => $notes,
		);
	}
}
