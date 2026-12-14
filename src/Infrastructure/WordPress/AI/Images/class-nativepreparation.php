<?php
/**
 * The native preparation of a source image: GD first, Imagick second.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI\Images;

use MagneroSEO\Domain\AI\ImagePreparation;
use MagneroSEO\Domain\AI\SourceImage;
use MagneroSEO\Domain\AI\VisionImage;
use Throwable;

/**
 * Chooses between two closed adapters: the primary one (GdPreparation) is asked first, and the fallback (ImagickPreparation) only when the primary says that IT cannot do it ("unsupported", "unavailable" or
 * "resource_limit"). That makes at most two attempts for one source. An answer that is about the source itself ("invalid", "too_large") is final and is never retried on the other backend, and an error of an adapter is
 * "invalid" and final. The answer is a VisionImage or one of the five fixed words; when both backends refuse for their own reasons, the answer is the most telling of the two ("resource_limit", then "unsupported", then
 * "unavailable").
 *
 * Nothing here decodes, writes or outputs anything, and what is attempted is only ever what the two adapters do.
 */
final class NativePreparation implements ImagePreparation {

	/**
	 * The words that mean "this backend cannot", with how telling each is.
	 */
	private const BACKEND_WORDS = array(
		'unavailable'    => 1,
		'unsupported'    => 2,
		'resource_limit' => 3,
	);

	/**
	 * The backend that is asked first.
	 *
	 * @var ImagePreparation
	 */
	private readonly ImagePreparation $primary;

	/**
	 * The backend that is asked when the first cannot.
	 *
	 * @var ImagePreparation
	 */
	private readonly ImagePreparation $fallback;

	/**
	 * Creates the preparation.
	 *
	 * @param ImagePreparation|null $primary  The first backend (GD when null).
	 * @param ImagePreparation|null $fallback The second backend (Imagick when null).
	 */
	public function __construct( ?ImagePreparation $primary = null, ?ImagePreparation $fallback = null ) {
		$this->primary  = $primary ?? new GdPreparation();
		$this->fallback = $fallback ?? new ImagickPreparation();
	}

	/**
	 * Prepares the image, or answers with a fixed word.
	 *
	 * @param SourceImage $source The snapshot of the source.
	 */
	public function prepare( SourceImage $source ): VisionImage|string {
		$first = $this->attempt( $this->primary, $source );

		if ( $first instanceof VisionImage || ! isset( self::BACKEND_WORDS[ $first ] ) ) {
			return $first;
		}

		$second = $this->attempt( $this->fallback, $source );

		if ( $second instanceof VisionImage || ! isset( self::BACKEND_WORDS[ $second ] ) ) {
			return $second;
		}

		return self::BACKEND_WORDS[ $first ] >= self::BACKEND_WORDS[ $second ] ? $first : $second;
	}

	/**
	 * One attempt of one backend: its VisionImage, or one of the five fixed words (anything else, and any error, is "invalid").
	 *
	 * @param ImagePreparation $backend The backend.
	 * @param SourceImage      $source  The snapshot of the source.
	 */
	private function attempt( ImagePreparation $backend, SourceImage $source ): VisionImage|string {
		try {
			$result = $backend->prepare( $source );
		} catch ( Throwable ) {
			return 'invalid';
		}

		if ( $result instanceof VisionImage ) {
			return $result;
		}

		return isset( self::BACKEND_WORDS[ $result ] ) || 'invalid' === $result || 'too_large' === $result ? $result : 'invalid';
	}
}
