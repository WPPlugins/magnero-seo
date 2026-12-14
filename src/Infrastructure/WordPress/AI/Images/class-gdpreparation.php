<?php
/**
 * The GD backend of the preparation of a source image.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI\Images;

use GdImage;
use MagneroSEO\Domain\AI\ImagePreparation;
use MagneroSEO\Domain\AI\SourceImage;
use MagneroSEO\Domain\AI\VisionImage;
use Throwable;

/**
 * Decodes the validated snapshot with GD, applies the EXIF orientation to the WHOLE canvas, and resamples the complete oriented frame into a transparent true-colour canvas for each rung of the ladder of
 * PreparationPolicy, largest first, until the PNG of a rung fits what a VisionImage takes. Nothing is cropped or padded, every rung is made from the oriented source and never from an earlier rung, the alpha is
 * kept, and no metadata is copied into the new canvas.
 *
 * It never uses stream(), header(), echo, print or an output buffer, never opens a file by path (the PNG is written to php://memory) and never touches the source of the attachment. Every canvas and the memory stream
 * are released on every path (a canvas is released by dropping the last reference to it; imagedestroy() does nothing in PHP 8). An error is one of the fixed words of ImagePreparation and carries no path or text of
 * GD: "unavailable" (a function GD has to offer is missing), "unsupported" (GD does not take this format or cannot write PNG), "invalid" (the body does not decode or disagrees with the header, or a step failed),
 * "too_large" (not even the smallest rung fits) or "resource_limit" (the room of PreparationPolicy is not there). The only error handler it installs is the one around the decode of a body that may be damaged (decode_bytes()): it takes the warning of that one call, passes every other error to the previous handler, and is restored in finally.
 *
 * The room check is a conservative estimate and not a guarantee of what GD allocates.
 */
final class GdPreparation implements ImagePreparation {

	/**
	 * The functions of GD this backend needs.
	 */
	private const FUNCTIONS = array(
		'imagetypes',
		'imagecreatefromstring',
		'imagecreatetruecolor',
		'imagepalettetotruecolor',
		'imageistruecolor',
		'imagealphablending',
		'imagesavealpha',
		'imagecolorallocatealpha',
		'imagefill',
		'imagerotate',
		'imageflip',
		'imagecopyresampled',
		'imagesx',
		'imagesy',
		'imagepng',
	);

	/**
	 * Prepares the image, or answers with a fixed word.
	 *
	 * @param SourceImage $source The snapshot of the source.
	 */
	public function prepare( SourceImage $source ): VisionImage|string {
		$gate = $this->gate( $source );

		if ( null !== $gate ) {
			return $gate;
		}

		$orientation = Orientation::read( $source );

		if ( ! is_int( $orientation ) ) {
			return 'invalid';
		}

		if ( ! PreparationPolicy::admits_source( $source ) ) {
			return 'resource_limit';
		}

		try {
			return $this->run( $source, $orientation );
		} catch ( Throwable ) {
			return 'invalid';
		}
	}

	/**
	 * Whether this backend can take the source at all, before anything is decoded: a fixed word, or null.
	 *
	 * @param SourceImage $source The snapshot of the source.
	 */
	private function gate( SourceImage $source ): ?string {
		foreach ( self::FUNCTIONS as $function ) {
			if ( ! function_exists( $function ) ) {
				return 'unavailable';
			}
		}

		$types = imagetypes();
		$need  = match ( $source->mime ) {
			'image/jpeg' => IMG_JPG,
			'image/png'  => IMG_PNG,
			'image/gif'  => IMG_GIF,
			'image/webp' => defined( 'IMG_WEBP' ) ? IMG_WEBP : 0,
			default      => 0,
		};

		if ( 0 === $need || 0 === ( $types & $need ) || 0 === ( $types & IMG_PNG ) ) {
			return 'unsupported';
		}

		// GD decodes one still image; an animated WebP is left to a backend that can select its first frame.
		if ( 'image/webp' === $source->mime && $this->animated_webp( $source->binary() ) ) {
			return 'unsupported';
		}

		return null;
	}

	/**
	 * Whether the WebP says in its VP8X chunk that it is an animation.
	 *
	 * @param string $bytes The file.
	 */
	private function animated_webp( string $bytes ): bool {
		return strlen( $bytes ) >= 21 && 'VP8X' === substr( $bytes, 12, 4 ) && 0 !== ( ord( $bytes[20] ) & 0x02 );
	}

	/**
	 * Decodes, orients and prepares.
	 *
	 * @param SourceImage $source      The snapshot of the source.
	 * @param int         $orientation The orientation (1 to 8).
	 */
	private function run( SourceImage $source, int $orientation ): VisionImage|string {
		$frame = $this->decode( $source );

		if ( ! $frame instanceof GdImage ) {
			return $frame;
		}

		$frame = $this->orient( $frame, $orientation, $source );

		if ( ! $frame instanceof GdImage ) {
			return $frame;
		}

		$width  = imagesx( $frame );
		$height = imagesy( $frame );
		$last   = 'too_large';

		foreach ( PreparationPolicy::ladder( $width, $height ) as $size ) {
			$result = $this->rung( $frame, $size[0], $size[1] );

			if ( $result instanceof VisionImage ) {
				return $result;
			}

			if ( 'too_large' !== $result && 'resource_limit' !== $result ) {
				return $result;
			}

			$last = $result;
		}

		return $last;
	}

	/**
	 * Decodes the bytes of the snapshot into a true-colour canvas of exactly the edges the header gave.
	 *
	 * @param SourceImage $source The snapshot of the source.
	 */
	private function decode( SourceImage $source ): GdImage|string {
		$image = $this->decode_bytes( $source->binary() );

		if ( ! $image instanceof GdImage ) {
			return 'invalid';
		}

		if ( imagesx( $image ) !== $source->width || imagesy( $image ) !== $source->height ) {
			return 'invalid';
		}

		if ( ! imageistruecolor( $image ) && ! imagepalettetotruecolor( $image ) ) {
			return 'invalid';
		}

		imagealphablending( $image, false );
		imagesavealpha( $image, true );

		return $image;
	}

	/**
	 * The one call of GD that reads a body that may be damaged. libpng and the other decoders of GD report a damaged body as an E_WARNING whose text begins with "imagecreatefromstring(): ", and the "@" operator does
	 * not stop that warning from reaching a handler that is already installed (PHPUnit's, or the one of a host), which would log or fail on the bytes of somebody else's file. So the warning of this call, and only
	 * of this call, is taken here for the length of the call: any other error, and any warning whose text is not from this function, is handed on to the handler that was installed before (or to PHP's own when there
	 * was none), and the previous handler is restored in finally. The answer for a body that does not decode is still the false of GD, which the caller turns into "invalid".
	 *
	 * @param string $bytes The file.
	 */
	private function decode_bytes( string $bytes ): GdImage|false {
		/**
		 * The handler that was installed before, set by set_error_handler() below, after this closure was made (it reads the variable by reference when a warning arrives).
		 *
		 * @var (callable(int, string, string, int): (bool|null))|null $previous
		 */
		$previous = null;
		$handler  = static function ( int $level, string $message, string $file = '', int $line = 0 ) use ( &$previous ): bool {
			if ( 0 !== ( $level & ( E_WARNING | E_NOTICE ) ) && str_starts_with( $message, 'imagecreatefromstring(): ' ) ) {
				return true;
			}

			return is_callable( $previous ) && false !== $previous( $level, $message, $file, $line );
		};

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Takes only the warning of imagecreatefromstring() for the length of this one call and restores the previous handler in finally; every other error goes to that handler.
		$previous = set_error_handler( $handler );

		try {
			return imagecreatefromstring( $bytes );
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * Applies the orientation to the complete canvas: the quarter turns first (into a new canvas, which replaces the old one in the hands of the caller), then the flip in place.
	 *
	 * @param GdImage     $image       The decoded canvas.
	 * @param int         $orientation The orientation (1 to 8).
	 * @param SourceImage $source      The snapshot of the source.
	 */
	private function orient( GdImage $image, int $orientation, SourceImage $source ): GdImage|string {
		$plan = Orientation::plan( $orientation );

		if ( $plan['turns'] > 0 ) {
			if ( ! PreparationPolicy::admits( PreparationPolicy::canvas_bytes( $source->width, $source->height ) ) ) {
				return 'resource_limit';
			}

			$clear = imagecolorallocatealpha( $image, 0, 0, 0, 127 );

			if ( false === $clear ) {
				return 'invalid';
			}

			// imagerotate() turns COUNTER-clockwise, so a quarter turn clockwise is 270 degrees.
			$turned = imagerotate( $image, (float) ( ( 360 - 90 * $plan['turns'] ) % 360 ), $clear );

			if ( ! $turned instanceof GdImage ) {
				return 'invalid';
			}

			imagealphablending( $turned, false );
			imagesavealpha( $turned, true );

			$image = $turned;
		}

		if ( '' !== $plan['flip'] && ! imageflip( $image, 'h' === $plan['flip'] ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL ) ) {
			return 'invalid';
		}

		$swapped = Orientation::swaps_axes( $orientation );

		if ( imagesx( $image ) !== ( $swapped ? $source->height : $source->width ) || imagesy( $image ) !== ( $swapped ? $source->width : $source->height ) ) {
			return 'invalid';
		}

		return $image;
	}

	/**
	 * Makes the PNG of one rung from the whole oriented frame: a VisionImage, "too_large" when the PNG of this rung is over what a request takes (the next rung is smaller), "resource_limit" when the room is not there,
	 * or "invalid".
	 *
	 * @param GdImage $frame  The oriented canvas.
	 * @param int     $width  The width of the rung.
	 * @param int     $height The height of the rung.
	 */
	private function rung( GdImage $frame, int $width, int $height ): VisionImage|string {
		if ( ! PreparationPolicy::admits( PreparationPolicy::canvas_bytes( $width, $height ) ) ) {
			return 'resource_limit';
		}

		$canvas = imagecreatetruecolor( $width, $height );

		if ( ! $canvas instanceof GdImage ) {
			return 'resource_limit';
		}

		$stream = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A php://memory stream, not a file: imagepng() needs a stream handle, WP_Filesystem only works on paths, and the read back below is bounded.

		try {
			if ( false === $stream ) {
				return 'resource_limit';
			}

			imagealphablending( $canvas, false );
			imagesavealpha( $canvas, true );

			$clear = imagecolorallocatealpha( $canvas, 0, 0, 0, 127 );

			if ( false === $clear || ! imagefill( $canvas, 0, 0, $clear ) ) {
				return 'invalid';
			}

			// The whole oriented frame, every time: the source rectangle is the frame and the destination is the rung.
			if ( ! imagecopyresampled( $canvas, $frame, 0, 0, 0, 0, $width, $height, imagesx( $frame ), imagesy( $frame ) ) ) {
				return 'invalid';
			}

			if ( ! imagepng( $canvas, $stream, 9 ) || ! rewind( $stream ) ) {
				return 'invalid';
			}

			$bytes = stream_get_contents( $stream, VisionImage::MAX_BYTES + 1, 0 );
		} finally {
			if ( is_resource( $stream ) ) {
				fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the php://memory stream opened above; no file is involved.
			}

			unset( $canvas );
		}

		if ( ! is_string( $bytes ) ) {
			return 'invalid';
		}

		$image = VisionImage::make( $bytes );

		if ( ! $image instanceof VisionImage ) {
			return 'too_large' === $image ? 'too_large' : 'invalid';
		}

		return 'image/png' === $image->mime && $image->width === $width && $image->height === $height ? $image : 'invalid';
	}
}
