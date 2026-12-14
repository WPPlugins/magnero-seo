<?php
/**
 * The sizes, the working room and the time budget of the preparation of a source image.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI\Images;

use MagneroSEO\Domain\AI\SourceImage;

/**
 * What both backends share: the finite ladder of sizes, the decision whether a decode may start at all, and the local time budget.
 *
 * The ladder is EDGES, each a longest edge. For the oriented frame (the width and the height AFTER the orientation was applied) every rung scales the WHOLE frame proportionally: the longer edge becomes the rung, the
 * other is scaled by the same ratio and rounded to a whole pixel, never below 1, and a frame is never enlarged, so a frame that is already within a rung keeps its size on that rung. Rungs that would give the same size
 * are given once. There is no crop and no padding, and every rung is made from the oriented source and never from the smaller output of an earlier rung. The result is always an 8-bit PNG (which keeps the alpha); the
 * bounds of a source are those of SourceImage and are distinct from the ones of a VisionImage (131072 bytes, 1024 pixels), which are not enlarged for it.
 *
 * The room is a conservative PRODUCT estimate that depends on the backend: what a decode needs is taken as the pixels of the source times 12 for GD or times 32 for Imagick, plus twice the bytes of the source file,
 * plus 24 MiB, and that has to be within the allowance of the product (256 MiB) and within what the memory limit of PHP still leaves. It is not a guarantee of what a native library allocates (Imagick keeps its pixel
 * cache outside the memory of PHP and its own limits are never read or written here), the limit of PHP is never raised, and it is asked again before each larger allocation where that is meaningful.
 *
 * The time budget is local: a backend asks within_budget() BETWEEN its native steps and refuses with "resource_limit" when more than BUDGET_SECONDS have passed since it started, on a monotonic clock. It does not
 * interrupt a native call that is already running and is not a hard bound of CPU time.
 */
final class PreparationPolicy {

	/**
	 * The longest edges of the ladder, largest first.
	 */
	public const EDGES = array( 1024, 768, 512, 384, 256, 128, 64 );

	/**
	 * The most working room a decode may be estimated to need: 256 MiB.
	 */
	public const ALLOWANCE = 268435456;

	/**
	 * The estimated bytes of working room for each pixel of the source, for GD.
	 */
	public const GD_BYTES_PER_PIXEL = 12;

	/**
	 * The estimated bytes of working room for each pixel of the source, for Imagick.
	 */
	public const IMAGICK_BYTES_PER_PIXEL = 32;

	/**
	 * The fixed headroom of the estimate: 24 MiB.
	 */
	public const HEADROOM = 25165824;

	/**
	 * The local time budget of one preparation, in seconds, checked between native steps.
	 */
	public const BUDGET_SECONDS = 5;

	/**
	 * The sizes of the ladder for an oriented frame, largest first and without repeats.
	 *
	 * @param int $width  The width of the oriented frame.
	 * @param int $height The height of the oriented frame.
	 *
	 * @return list<array{0: int, 1: int}>
	 */
	public static function ladder( int $width, int $height ): array {
		if ( $width < 1 || $height < 1 ) {
			return array();
		}

		$long  = max( $width, $height );
		$sizes = array();

		foreach ( self::EDGES as $edge ) {
			if ( $long <= $edge ) {
				$size = array( $width, $height );
			} else {
				$size = array(
					max( 1, intdiv( 2 * $width * $edge + $long, 2 * $long ) ),
					max( 1, intdiv( 2 * $height * $edge + $long, 2 * $long ) ),
				);
			}

			$sizes[ $size[0] . 'x' . $size[1] ] = $size;
		}

		return array_values( $sizes );
	}

	/**
	 * The working room a decode of the source is estimated to need.
	 *
	 * @param SourceImage $source          The snapshot of the source.
	 * @param int         $bytes_per_pixel The estimate of the backend for each pixel (GD_BYTES_PER_PIXEL or IMAGICK_BYTES_PER_PIXEL).
	 */
	public static function working_bytes( SourceImage $source, int $bytes_per_pixel = self::GD_BYTES_PER_PIXEL ): int {
		return $source->width * $source->height * $bytes_per_pixel + strlen( $source->binary() ) * 2 + self::HEADROOM;
	}

	/**
	 * The room a canvas of the given size needs in 8 bits for four channels, twice (the canvas and the copy the encoder makes of it) and with one MiB over.
	 *
	 * @param int $width  The width.
	 * @param int $height The height.
	 */
	public static function canvas_bytes( int $width, int $height ): int {
		return $width * $height * 8 + 1048576;
	}

	/**
	 * The memory limit in bytes: the number of a plain value or with the suffix K, M or G, -1 for none, and 0 for what cannot be read (which allows nothing). A value that does not fit an integer is PHP_INT_MAX: the
	 * product is never made from the multiplication that overflowed, and the comparison that uses it is against a small allowance.
	 *
	 * @param string $raw The value of the setting.
	 */
	public static function parse_limit( string $raw ): int {
		$raw = trim( $raw );

		if ( '-1' === $raw ) {
			return -1;
		}

		if ( 1 !== preg_match( '/^([0-9]{1,40})\s*([KMGkmg]?)$/', $raw, $found ) ) {
			return 0;
		}

		$digits = ltrim( $found[1], '0' );

		if ( strlen( $digits ) > 18 ) {
			return PHP_INT_MAX;
		}

		$number     = '' === $digits ? 0 : (int) $digits;
		$multiplier = match ( strtoupper( $found[2] ) ) {
			'K'     => 1024,
			'M'     => 1048576,
			'G'     => 1073741824,
			default => 1,
		};

		return $number > intdiv( PHP_INT_MAX, $multiplier ) ? PHP_INT_MAX : $number * $multiplier;
	}

	/**
	 * Whether the needed room is allowed: within the allowance of the product, and within the room the limit leaves after the memory in use (a limit of -1 leaves all).
	 *
	 * @param int $needed The estimated bytes.
	 * @param int $limit  The memory limit as parse_limit() gives it.
	 * @param int $used   The bytes in use now.
	 */
	public static function allows( int $needed, int $limit, int $used ): bool {
		if ( $needed < 0 || $needed > self::ALLOWANCE ) {
			return false;
		}

		if ( -1 === $limit ) {
			return true;
		}

		return $limit > 0 && $needed <= $limit - $used;
	}

	/**
	 * Whether the room is there now: the limit of PHP is read and is never changed.
	 *
	 * @param int $needed The estimated bytes.
	 */
	public static function admits( int $needed ): bool {
		$raw = ini_get( 'memory_limit' );

		return self::allows( $needed, self::parse_limit( is_string( $raw ) ? $raw : '' ), memory_get_usage( true ) );
	}

	/**
	 * Whether a decode of the source may start.
	 *
	 * @param SourceImage $source          The snapshot of the source.
	 * @param int         $bytes_per_pixel The estimate of the backend for each pixel.
	 */
	public static function admits_source( SourceImage $source, int $bytes_per_pixel = self::GD_BYTES_PER_PIXEL ): bool {
		return self::admits( self::working_bytes( $source, $bytes_per_pixel ) );
	}

	/**
	 * The start of a budget: the reading of the monotonic clock in nanoseconds.
	 */
	public static function started(): int {
		return hrtime( true );
	}

	/**
	 * Whether the budget still has time: at most BUDGET_SECONDS have passed since the start, by the monotonic clock (which never goes back, so a clock that does is not trusted and counts as spent).
	 *
	 * @param int $started The start as started() gave it.
	 * @param int $now     The reading of the clock now.
	 */
	public static function within_budget( int $started, int $now ): bool {
		return $now >= $started && $now - $started <= self::BUDGET_SECONDS * 1000000000;
	}
}
