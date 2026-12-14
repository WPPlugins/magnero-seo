<?php
/**
 * What the media library says about one image candidate.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * The stored facts of one image candidate, as the media library adapter found them: the exact URL of the registered
 * image the candidate stands for, its MIME type and its size in pixels, or the fixed reason code (one of the
 * SocialImage::REASON_* constants) that says why the candidate cannot be tied to such an image or may not be used.
 *
 * The adapter only reports. Whether the type and the size are good enough is decided by SocialImage::judge().
 */
final class ImageFacts {

	/**
	 * Creates the facts; use of() or rejected().
	 *
	 * @param string $url    URL of the registered image, empty for a rejection.
	 * @param string $mime   Lowercase MIME type of that image, empty for a rejection.
	 * @param int    $width  Width in pixels, 0 when the type alone settles the matter.
	 * @param int    $height Height in pixels, 0 when the type alone settles the matter.
	 * @param string $reason Rejection code, empty when these are facts.
	 */
	private function __construct(
		public readonly string $url,
		public readonly string $mime,
		public readonly int $width,
		public readonly int $height,
		public readonly string $reason,
	) {
	}

	/**
	 * The facts of a registered image.
	 *
	 * @param string $url    URL of the registered image.
	 * @param string $mime   Lowercase MIME type of that image.
	 * @param int    $width  Width in pixels.
	 * @param int    $height Height in pixels.
	 */
	public static function of( string $url, string $mime, int $width, int $height ): self {
		return new self( $url, $mime, $width, $height, '' );
	}

	/**
	 * A candidate that cannot be used, with the reason code.
	 *
	 * @param string $reason One of the SocialImage::REASON_* constants.
	 */
	public static function rejected( string $reason ): self {
		return new self( '', '', 0, 0, $reason );
	}

	/**
	 * Whether this is a rejection and not facts.
	 */
	public function is_rejected(): bool {
		return '' !== $this->reason;
	}
}
