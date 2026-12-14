<?php
/**
 * The Imagick backend of the preparation of a source image.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI\Images;

use Closure;
use Imagick;
use ImagickPixel;
use MagneroSEO\Domain\AI\ImagePreparation;
use MagneroSEO\Domain\AI\SourceImage;
use MagneroSEO\Domain\AI\VisionImage;
use Throwable;

/**
 * Decodes the validated snapshot with Imagick, applies the EXIF orientation, normalizes to 8-bit sRGB, drops the profiles and comments AFTER the orientation was applied, and makes the PNG of each rung of the ladder
 * of PreparationPolicy from a clone of the normalized source (the whole oriented frame, never a crop and never an earlier rung), largest first, until one fits what a VisionImage takes. No file of the site is read or
 * written and no output is sent to the visitor.
 *
 * The decode is bound to the snapshot that was already validated: the bytes are written once to the private file of ONE tmpfile handle (a regular local file under the temporary directory of the system, mode 0600, a
 * path of plain characters only, never under the root of WordPress, of its content or of its uploads), read back and compared byte for byte, and the handle stays open until the end. The decoder is asked for ONE coder
 * that is fixed by the type of the header (JPEG, PNG, GIF or WebP), that private path and the selector of the first frame, "[0]", so the frame is selected BEFORE the decode and an animation is never coalesced; the
 * result has to be exactly one image, of the format and the edges of the header. No URL, no public source and no readImageBlob followed by an iterator are used.
 *
 * The resource limits of Imagick are NEVER read, written or restored here: they are process wide and shared with the host, their unlimited values need not survive a round trip through a PHP number, and a change that
 * is put back wrongly would corrupt the policy of the host. What bounds this backend instead is the product's own work: the bounds of the source, the finite ladder, the preflight of PreparationPolicy (the pixels of
 * the source times 32, plus twice the bytes of the file, plus 24 MiB, within 256 MiB and within what the memory limit of PHP leaves) and a local budget of five seconds on a monotonic clock that is asked BETWEEN the
 * native steps and between the rungs, and that refuses with "resource_limit" when it is spent. The budget does not interrupt a native call that is running, and none of this is a hard bound of the memory, the disk or the CPU
 * that ImageMagick uses: that is the policy of the host. What a build of ImageMagick does with its own cache files, and what a process that is killed leaves behind in the temporary directory, are acceptance cases of
 * a real run. The embedded colour profile is not applied (the colour space is normalized and the profile is dropped), which can shift the colours of an image that is not sRGB.
 *
 * The answers are the fixed words of ImagePreparation; no path, message or byte of the backend is ever in one.
 */
final class ImagickPreparation implements ImagePreparation {

	/**
	 * The coder of each media type: the only names the decoder is ever asked for.
	 */
	private const CODERS = array(
		'image/jpeg' => 'JPEG',
		'image/png'  => 'PNG',
		'image/gif'  => 'GIF',
		'image/webp' => 'WEBP',
	);

	/**
	 * The methods of Imagick this backend needs.
	 */
	private const METHODS = array(
		'readImage',
		'getNumberImages',
		'getImageFormat',
		'getImageWidth',
		'getImageHeight',
		'rotateImage',
		'flopImage',
		'flipImage',
		'setImagePage',
		'transformImageColorspace',
		'setImageDepth',
		'stripImage',
		'resizeImage',
		'setImageFormat',
		'setImageCompressionQuality',
		'getImageBlob',
		'clear',
		'queryFormats',
	);

	/**
	 * Creates the backend.
	 *
	 * @param Closure|null $clock   A monotonic clock in nanoseconds (the one of PHP when null); only a test gives another.
	 * @param Closure|null $handles Makes the handle of the private snapshot (tmpfile() when null); only a test gives another, and the handle it makes is checked exactly like the one of tmpfile().
	 */
	public function __construct(
		private readonly ?Closure $clock = null,
		private readonly ?Closure $handles = null,
	) {
	}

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

		$started     = $this->now();
		$orientation = Orientation::read( $source );

		if ( ! is_int( $orientation ) ) {
			return 'invalid';
		}

		if ( ! PreparationPolicy::admits_source( $source, PreparationPolicy::IMAGICK_BYTES_PER_PIXEL ) ) {
			return 'resource_limit';
		}

		try {
			return $this->limited( $source, $orientation, $started );
		} catch ( Throwable $error ) {
			return $this->classify( $error );
		}
	}

	/**
	 * Whether this backend can take the source at all, before anything is decoded: a fixed word, or null.
	 *
	 * @param SourceImage $source The snapshot of the source.
	 */
	private function gate( SourceImage $source ): ?string {
		if ( ! extension_loaded( 'imagick' ) || ! class_exists( Imagick::class ) || ! class_exists( ImagickPixel::class ) ) {
			return 'unavailable';
		}

		foreach ( self::METHODS as $method ) {
			if ( ! method_exists( Imagick::class, $method ) ) {
				return 'unavailable';
			}
		}

		if ( ! defined( 'Imagick::FILTER_LANCZOS' ) || ! defined( 'Imagick::COLORSPACE_SRGB' ) ) {
			return 'unavailable';
		}

		$coder = self::CODERS[ $source->mime ] ?? null;

		if ( null === $coder ) {
			return 'unsupported';
		}

		foreach ( array( $coder, 'PNG' ) as $name ) {
			$formats = Imagick::queryFormats( $name );

			if ( ! is_array( $formats ) || array() === $formats ) {
				return 'unsupported';
			}
		}

		return null;
	}

	/**
	 * The reading of the monotonic clock in nanoseconds. Each call reads the clock again, so it is impure: the budget asked after a native step is a new question.
	 *
	 * @phpstan-impure
	 */
	private function now(): int {
		return null === $this->clock ? PreparationPolicy::started() : (int) ( $this->clock )();
	}

	/**
	 * Whether the local budget is spent. It reads the clock at every call (see now()), so it is impure: the answer before a native step is not the answer after it.
	 *
	 * @phpstan-impure
	 *
	 * @param int $started The start of the preparation.
	 */
	private function late( int $started ): bool {
		return ! PreparationPolicy::within_budget( $started, $this->now() );
	}

	/**
	 * Snapshots, decodes and prepares, asking the budget between the native steps.
	 *
	 * @param SourceImage $source      The snapshot of the source.
	 * @param int         $orientation The orientation (1 to 8).
	 * @param int         $started     The start of the preparation.
	 */
	private function limited( SourceImage $source, int $orientation, int $started ): VisionImage|string {
		$handle = null === $this->handles ? tmpfile() : ( $this->handles )();

		if ( ! is_resource( $handle ) ) {
			return 'unavailable';
		}

		$image = null;

		try {
			$path = $this->private_path( $handle );

			if ( '' === $path ) {
				return 'unavailable';
			}

			if ( ! $this->snapshot( $handle, $source ) ) {
				return 'resource_limit';
			}

			if ( $this->late( $started ) ) {
				return 'resource_limit';
			}

			$image = new Imagick();
			$image->readImage( self::CODERS[ $source->mime ] . ':' . $path . '[0]' );

			$refusal = $this->check_decoded( $image, $source );

			if ( null === $refusal && $this->late( $started ) ) {
				$refusal = 'resource_limit';
			}

			if ( null === $refusal ) {
				$refusal = $this->normalize( $image, $source, $orientation, $started );
			}

			if ( null !== $refusal ) {
				return $refusal;
			}

			return $this->ladder( $image, $started );
		} finally {
			if ( $image instanceof Imagick ) {
				$image->clear();
			}

			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the one tmpfile() handle of limited() (a private 0600 temporary file that PHP removes on close); WP_Filesystem has no handle API.
		}
	}

	/**
	 * The path of the private file behind the handle, or '' when it is not a path that may be given to the decoder: a regular local file of plain characters, mode 0600, not a link, the same as its real path and not
	 * under the root of WordPress, of its content or of its uploads.
	 *
	 * @param resource $handle The handle of the temporary file.
	 */
	private function private_path( $handle ): string {
		$meta = stream_get_meta_data( $handle );
		$path = $meta['uri'] ?? '';
		$stat = fstat( $handle );

		// The uri of a stream is always a text when it is given (a handle from the injected provider is any resource: a missing one is '' and refused below).
		if ( 1 !== preg_match( '#^/[A-Za-z0-9_./-]+$#', $path ) || false === $stat ) {
			return '';
		}

		if ( 0100000 !== ( $stat['mode'] & 0170000 ) || 0600 !== ( $stat['mode'] & 0777 ) || is_link( $path ) || realpath( $path ) !== $path ) {
			return '';
		}

		foreach ( $this->site_roots() as $root ) {
			if ( str_starts_with( $path, $root . '/' ) ) {
				return '';
			}
		}

		return $path;
	}

	/**
	 * The real paths of the roots that a private file may not be under, as far as this site tells them.
	 *
	 * @return list<string>
	 */
	private function site_roots(): array {
		$candidates = array();

		foreach ( array( 'ABSPATH', 'WP_CONTENT_DIR' ) as $name ) {
			if ( defined( $name ) && is_string( constant( $name ) ) ) {
				$candidates[] = constant( $name );
			}
		}

		if ( function_exists( 'wp_get_upload_dir' ) ) {
			$uploads = wp_get_upload_dir();

			if ( is_array( $uploads ) && isset( $uploads['basedir'] ) && is_string( $uploads['basedir'] ) ) {
				$candidates[] = $uploads['basedir'];
			}
		}

		$roots = array();

		foreach ( $candidates as $candidate ) {
			$real = realpath( $candidate );

			// realpath() answers false or a non-empty text.
			if ( is_string( $real ) && '/' !== $real ) {
				$roots[] = rtrim( $real, '/' );
			}
		}

		return $roots;
	}

	/**
	 * Writes the validated bytes to the handle, completely, and reads them back to prove they are the same bytes.
	 *
	 * @param resource    $handle The handle of the temporary file.
	 * @param SourceImage $source The snapshot of the source.
	 */
	private function snapshot( $handle, SourceImage $source ): bool {
		$bytes   = $source->binary();
		$length  = strlen( $bytes );
		$written = 0;

		while ( $written < $length ) {
			$step = fwrite( $handle, substr( $bytes, $written ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes the already validated bytes to the private tmpfile() handle that is then verified (fstat and read back); WP_Filesystem::put_contents() takes a path and may use FTP credentials.

			if ( ! is_int( $step ) || $step < 1 ) {
				return false;
			}

			$written += $step;
		}

		if ( ! fflush( $handle ) || ! rewind( $handle ) ) {
			return false;
		}

		$stat = fstat( $handle );

		return false !== $stat && $length === $stat['size'] && stream_get_contents( $handle, $length + 1, 0 ) === $bytes;
	}

	/**
	 * Whether what was decoded is exactly ONE image, of the format and the edges of the header: a word, or null.
	 *
	 * @param Imagick     $image  The decoded image.
	 * @param SourceImage $source The snapshot of the source.
	 */
	private function check_decoded( Imagick $image, SourceImage $source ): ?string {
		if ( 1 !== $image->getNumberImages() || strtoupper( $image->getImageFormat() ) !== self::CODERS[ $source->mime ] ) {
			return 'invalid';
		}

		return $image->getImageWidth() === $source->width && $image->getImageHeight() === $source->height ? null : 'invalid';
	}

	/**
	 * Applies the orientation, normalizes to 8-bit sRGB and only then drops the profiles and comments; the edges that result are checked. A word, or null.
	 *
	 * @param Imagick     $image       The decoded image (changed in place).
	 * @param SourceImage $source      The snapshot of the source.
	 * @param int         $orientation The orientation (1 to 8).
	 * @param int         $started     The start of the preparation.
	 */
	private function normalize( Imagick $image, SourceImage $source, int $orientation, int $started ): ?string {
		$plan = Orientation::plan( $orientation );

		// rotateImage() turns CLOCKWISE; the flop mirrors left to right and the flip top to bottom.
		if ( $plan['turns'] > 0 ) {
			$image->rotateImage( new ImagickPixel( 'none' ), (float) ( 90 * $plan['turns'] ) );
			$image->setImagePage( 0, 0, 0, 0 );
		}

		if ( 'h' === $plan['flip'] ) {
			$image->flopImage();
		} elseif ( 'v' === $plan['flip'] ) {
			$image->flipImage();
		}

		$swapped = Orientation::swaps_axes( $orientation );

		if ( $image->getImageWidth() !== ( $swapped ? $source->height : $source->width ) || $image->getImageHeight() !== ( $swapped ? $source->width : $source->height ) ) {
			return 'invalid';
		}

		if ( $this->late( $started ) ) {
			return 'resource_limit';
		}

		if ( ! $image->transformImageColorspace( Imagick::COLORSPACE_SRGB ) || ! $image->setImageDepth( 8 ) || ! $image->stripImage() ) {
			return 'invalid';
		}

		return null;
	}

	/**
	 * Makes the PNG of each rung from a clone of the normalized source, largest first, until one fits; the budget is asked before each rung and again before a result is taken.
	 *
	 * @param Imagick $image   The oriented, normalized source.
	 * @param int     $started The start of the preparation.
	 */
	private function ladder( Imagick $image, int $started ): VisionImage|string {
		$last = 'too_large';

		foreach ( PreparationPolicy::ladder( $image->getImageWidth(), $image->getImageHeight() ) as $size ) {
			if ( $this->late( $started ) ) {
				return 'resource_limit';
			}

			if ( ! PreparationPolicy::admits( PreparationPolicy::canvas_bytes( $size[0], $size[1] ) ) ) {
				// The room of PHP for the blob of this rung is not there; a smaller rung needs less.
				$last = 'resource_limit';
				continue;
			}

			$result = $this->rung( $image, $size[0], $size[1] );

			if ( $result instanceof VisionImage ) {
				// The native calls of the rung have returned: a success that came after the budget was spent is not taken.
				return $this->late( $started ) ? 'resource_limit' : $result;
			}

			if ( 'too_large' !== $result ) {
				return $result;
			}

			$last = $result;
		}

		return $last;
	}

	/**
	 * Makes the PNG of one rung from a clone of the whole frame: a VisionImage, "too_large" when the PNG is over what a request takes, or "invalid".
	 *
	 * @param Imagick $image  The oriented, normalized source.
	 * @param int     $width  The width of the rung.
	 * @param int     $height The height of the rung.
	 */
	private function rung( Imagick $image, int $width, int $height ): VisionImage|string {
		$copy = clone $image;

		try {
			if ( $copy->getImageWidth() !== $width || $copy->getImageHeight() !== $height ) {
				// Exact edges (no best fit): the whole frame, scaled by the ratio the ladder computed.
				if ( ! $copy->resizeImage( $width, $height, Imagick::FILTER_LANCZOS, 1.0, false ) ) {
					return 'invalid';
				}
			}

			if ( ! $copy->setImageFormat( 'PNG' ) || ! $copy->setImageDepth( 8 ) || ! $copy->setImageCompressionQuality( 95 ) ) {
				return 'invalid';
			}

			$blob = $copy->getImageBlob();
		} finally {
			$copy->clear();
		}

		if ( '' === $blob ) {
			return 'invalid';
		}

		$prepared = VisionImage::make( $blob );

		if ( ! $prepared instanceof VisionImage ) {
			return 'too_large' === $prepared ? 'too_large' : 'invalid';
		}

		return 'image/png' === $prepared->mime && $prepared->width === $width && $prepared->height === $height ? $prepared : 'invalid';
	}

	/**
	 * The fixed word for an error of the backend: "resource_limit" when it speaks of a resource, else "invalid". The text is never kept.
	 *
	 * @param Throwable $error The error.
	 */
	private function classify( Throwable $error ): string {
		$message = strtolower( $error->getMessage() );

		foreach ( array( 'resource', 'exhaust', 'memory', 'limit' ) as $word ) {
			if ( str_contains( $message, $word ) ) {
				return 'resource_limit';
			}
		}

		return 'invalid';
	}
}
