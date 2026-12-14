<?php
/**
 * The EXIF orientation of a source image.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI\Images;

use MagneroSEO\Domain\AI\SourceImage;

/**
 * Reads the orientation (1 to 8) that a JPEG (APP1 "Exif"), a PNG (eXIf chunk) or a WebP (EXIF chunk, with or without the "Exif" prefix) carries in the IFD0 of its TIFF block; a GIF has none. The parser is
 * bounded and uses nothing but offsets it checked itself: the walk of a container stops after CONTAINER_ENTRIES entries, IFD0 holds at most IFD_ENTRIES entries, every offset and length is checked against the bytes
 * there are before a byte is read, no byte is unserialized, no warning is raised and the EXIF extension is not used. The answer is 1 when there is no orientation, a value from 1 to 8, or "invalid" when the metadata
 * is malformed or says two different things (two different orientations in one block or in two blocks, a tag of another type or count, a value out of range, an offset or length that reaches past the bytes, too many entries).
 *
 * The orientation has to be applied before the metadata is dropped: plan() says how, as the quarter turns clockwise first and then the one flip, which both backends read the same way.
 */
final class Orientation {

	/**
	 * The most entries (segments, chunks) a walk of a container looks at.
	 */
	public const CONTAINER_ENTRIES = 4096;

	/**
	 * The most entries of the IFD0 that are read.
	 */
	public const IFD_ENTRIES = 256;

	/**
	 * The tag of the orientation.
	 */
	private const TAG = 0x0112;

	/**
	 * The type "SHORT" of a TIFF entry.
	 */
	private const TYPE_SHORT = 3;

	/**
	 * What the walk found when it found nothing: not a value, so it never merges with one.
	 */
	private const ABSENT = 0;

	/**
	 * What a malformed or conflicting block gives.
	 */
	private const BAD = -1;

	/**
	 * The orientation of the source: 1 when it has none, 1 to 8, or "invalid".
	 *
	 * @param SourceImage $source The snapshot of the source.
	 */
	public static function read( SourceImage $source ): int|string {
		$bytes = $source->binary();

		$found = match ( $source->mime ) {
			'image/jpeg' => self::from_jpeg( $bytes ),
			'image/png'  => self::from_png( $bytes ),
			'image/webp' => self::from_webp( $bytes ),
			default      => self::ABSENT,
		};

		if ( self::BAD === $found ) {
			return 'invalid';
		}

		return self::ABSENT === $found ? 1 : $found;
	}

	/**
	 * How an orientation is undone: the quarter turns CLOCKWISE first (0 to 3), then the flip ("" none, "h" left to right, "v" top to bottom). 2 mirrors, 3 turns half, 4 flips, 5 is the transpose, 6 turns a quarter
	 * clockwise, 7 is the transverse and 8 turns three quarters clockwise. Anything else is the plan of 1.
	 *
	 * @param int $value The orientation.
	 *
	 * @return array{turns: int, flip: string}
	 */
	public static function plan( int $value ): array {
		return match ( $value ) {
			2       => array(
				'turns' => 0,
				'flip'  => 'h',
			),
			3       => array(
				'turns' => 2,
				'flip'  => '',
			),
			4       => array(
				'turns' => 0,
				'flip'  => 'v',
			),
			5       => array(
				'turns' => 1,
				'flip'  => 'h',
			),
			6       => array(
				'turns' => 1,
				'flip'  => '',
			),
			7       => array(
				'turns' => 1,
				'flip'  => 'v',
			),
			8       => array(
				'turns' => 3,
				'flip'  => '',
			),
			default => array(
				'turns' => 0,
				'flip'  => '',
			),
		};
	}

	/**
	 * Whether the orientation exchanges the two edges (5 to 8).
	 *
	 * @param int $value The orientation.
	 */
	public static function swaps_axes( int $value ): bool {
		return $value >= 5 && $value <= 8;
	}

	/**
	 * The orientation of the JPEG: the segments up to the start of the scan or the end of the image.
	 *
	 * @param string $bytes The file.
	 */
	private static function from_jpeg( string $bytes ): int {
		$size = strlen( $bytes );

		if ( $size < 4 || "\xFF\xD8" !== substr( $bytes, 0, 2 ) ) {
			return self::BAD;
		}

		$found   = self::ABSENT;
		$pos     = 2;
		$entries = 0;

		while ( $entries < self::CONTAINER_ENTRIES ) {
			++$entries;

			if ( $pos + 2 > $size ) {
				return $found;
			}

			if ( 0xFF !== ord( $bytes[ $pos ] ) ) {
				return self::BAD;
			}

			$marker = ord( $bytes[ $pos + 1 ] );

			if ( 0xFF === $marker ) {
				// A fill byte before the marker.
				++$pos;
				continue;
			}

			$pos += 2;

			if ( 0xD9 === $marker || 0xDA === $marker ) {
				return $found;
			}

			if ( 0x00 === $marker ) {
				return self::BAD;
			}

			if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD8 ) ) {
				continue;
			}

			if ( $pos + 2 > $size ) {
				return self::BAD;
			}

			$length = self::u16( $bytes, $pos, false );

			if ( $length < 2 || $pos + $length > $size ) {
				return self::BAD;
			}

			if ( 0xE1 === $marker && $length >= 8 && 'Exif' . "\0\0" === substr( $bytes, $pos + 2, 6 ) ) {
				$found = self::merge( $found, self::from_tiff( substr( $bytes, $pos + 8, $length - 8 ) ) );

				if ( self::BAD === $found ) {
					return self::BAD;
				}
			}

			$pos += $length;
		}

		return self::BAD;
	}

	/**
	 * The orientation of the PNG: the eXIf chunks among the chunks up to the end chunk. The CRC of each eXIf chunk that is read is checked; the other chunks are walked by their lengths and are not validated.
	 *
	 * @param string $bytes The file.
	 */
	private static function from_png( string $bytes ): int {
		$size = strlen( $bytes );

		if ( $size < 8 || "\x89PNG\r\n\x1a\n" !== substr( $bytes, 0, 8 ) ) {
			return self::BAD;
		}

		$found = self::ABSENT;
		$pos   = 8;

		for ( $entries = 0; $entries < self::CONTAINER_ENTRIES; ++$entries ) {
			if ( $pos + 12 > $size ) {
				return self::BAD;
			}

			$length = self::u32( $bytes, $pos, false );
			$type   = substr( $bytes, $pos + 4, 4 );

			if ( $length > $size || $pos + 12 + $length > $size ) {
				return self::BAD;
			}

			if ( 'eXIf' === $type ) {
				$payload = substr( $bytes, $pos + 8, $length );

				// A decoder drops an ancillary chunk whose CRC is wrong, so metadata that fails its CRC must not turn the picture either: the CRC of the type and the payload is checked before the block is read.
				if ( crc32( $type . $payload ) !== self::u32( $bytes, $pos + 8 + $length, false ) ) {
					return self::BAD;
				}

				$found = self::merge( $found, self::from_tiff( $payload ) );

				if ( self::BAD === $found ) {
					return self::BAD;
				}
			}

			if ( 'IEND' === $type ) {
				return $found;
			}

			$pos += 12 + $length;
		}

		return self::BAD;
	}

	/**
	 * The orientation of the WebP: the EXIF chunks among the chunks of the RIFF container.
	 *
	 * @param string $bytes The file.
	 */
	private static function from_webp( string $bytes ): int {
		$size = strlen( $bytes );

		if ( $size < 12 || 'RIFF' !== substr( $bytes, 0, 4 ) || 'WEBP' !== substr( $bytes, 8, 4 ) ) {
			return self::BAD;
		}

		// The container ends where the RIFF size at offset 4 says (that size counts the bytes after itself): a declared end under the 12 bytes of the header or past the bytes there are is malformed, and bytes after
		// the declared end are outside the container and are never read, so an EXIF chunk appended there cannot turn the picture.
		$end = self::u32( $bytes, 4, true ) + 8;

		if ( $end < 12 || $end > $size ) {
			return self::BAD;
		}

		$found = self::ABSENT;
		$pos   = 12;

		for ( $entries = 0; $entries < self::CONTAINER_ENTRIES; ++$entries ) {
			if ( $pos === $end ) {
				return $found;
			}

			// An incomplete header, chunk or padding inside the declared container is malformed, never a clean end.
			if ( $pos + 8 > $end ) {
				return self::BAD;
			}

			$length = self::u32( $bytes, $pos + 4, true );

			if ( $pos + 8 + $length + ( $length % 2 ) > $end ) {
				return self::BAD;
			}

			if ( 'EXIF' === substr( $bytes, $pos, 4 ) ) {
				$block = substr( $bytes, $pos + 8, $length );

				if ( 'Exif' . "\0\0" === substr( $block, 0, 6 ) ) {
					$block = substr( $block, 6 );
				}

				$found = self::merge( $found, self::from_tiff( $block ) );

				if ( self::BAD === $found ) {
					return self::BAD;
				}
			}

			// A chunk is padded to an even length.
			$pos += 8 + $length + ( $length % 2 );
		}

		return self::BAD;
	}

	/**
	 * The orientation of one TIFF block: the header, the offset of the IFD0 and the entries of the IFD0.
	 *
	 * @param string $tiff The block.
	 */
	private static function from_tiff( string $tiff ): int {
		$size = strlen( $tiff );

		if ( $size < 8 ) {
			return self::BAD;
		}

		$order = substr( $tiff, 0, 2 );

		if ( 'II' !== $order && 'MM' !== $order ) {
			return self::BAD;
		}

		$little = 'II' === $order;

		if ( 42 !== self::u16( $tiff, 2, $little ) ) {
			return self::BAD;
		}

		$offset = self::u32( $tiff, 4, $little );

		if ( $offset < 8 || $offset + 2 > $size ) {
			return self::BAD;
		}

		$count = self::u16( $tiff, $offset, $little );

		if ( $count > self::IFD_ENTRIES || $offset + 2 + $count * 12 > $size ) {
			return self::BAD;
		}

		$found = self::ABSENT;

		for ( $index = 0; $index < $count; ++$index ) {
			$entry = $offset + 2 + $index * 12;

			if ( self::TAG !== self::u16( $tiff, $entry, $little ) ) {
				continue;
			}

			if ( self::TYPE_SHORT !== self::u16( $tiff, $entry + 2, $little ) || 1 !== self::u32( $tiff, $entry + 4, $little ) ) {
				return self::BAD;
			}

			$value = self::u16( $tiff, $entry + 8, $little );

			if ( $value < 1 || $value > 8 ) {
				return self::BAD;
			}

			$found = self::merge( $found, $value );

			if ( self::BAD === $found ) {
				return self::BAD;
			}
		}

		return $found;
	}

	/**
	 * Two findings of one source: nothing gives way to the other, the same value stays, two different values (or a bad one) are a conflict.
	 *
	 * @param int $left  The finding so far.
	 * @param int $right The next finding.
	 */
	private static function merge( int $left, int $right ): int {
		if ( self::BAD === $left || self::BAD === $right ) {
			return self::BAD;
		}

		if ( self::ABSENT === $left ) {
			return $right;
		}

		if ( self::ABSENT === $right || $left === $right ) {
			return $left;
		}

		return self::BAD;
	}

	/**
	 * Two bytes as a number; the caller has checked that they are there.
	 *
	 * @param string $bytes  The bytes.
	 * @param int    $at     Where the number starts.
	 * @param bool   $little Whether the least significant byte comes first.
	 */
	private static function u16( string $bytes, int $at, bool $little ): int {
		$first  = ord( $bytes[ $at ] );
		$second = ord( $bytes[ $at + 1 ] );

		return $little ? $second * 256 + $first : $first * 256 + $second;
	}

	/**
	 * Four bytes as a number; the caller has checked that they are there.
	 *
	 * @param string $bytes  The bytes.
	 * @param int    $at     Where the number starts.
	 * @param bool   $little Whether the least significant byte comes first.
	 */
	private static function u32( string $bytes, int $at, bool $little ): int {
		if ( $little ) {
			return self::u16( $bytes, $at + 2, true ) * 65536 + self::u16( $bytes, $at, true );
		}

		return self::u16( $bytes, $at, false ) * 65536 + self::u16( $bytes, $at + 2, false );
	}
}
