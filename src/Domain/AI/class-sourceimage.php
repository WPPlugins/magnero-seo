<?php
/**
 * The current source file of an attachment image, taken once as a bounded snapshot.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

use LogicException;

/**
 * The bytes of ONE source image that passed the checks of the input and nothing else: the size is checked FIRST (at most MAX_BYTES bytes, before any parsing), then the header parser of PHP itself reads the real media
 * type and the two edges (never the name, the stored media type or the claim of a caller). Only four formats are taken (JPEG, PNG, GIF and WebP), at most MAX_EDGE pixels on each edge and at most MAX_PIXELS pixels in all.
 * The bounds are the ones of a source that is going to be prepared: they are NOT the bounds of VisionImage, which is what a request carries after the preparation.
 *
 * This is header-checked input and not a claim that the image decodes: a file whose header is sound and whose body is damaged is still a value, and the preparation is the one that refuses it. Nothing is decoded,
 * resized or changed here, and a file over a bound is refused, never shrunk.
 *
 * The binary is private and transient. It leaves the value only through binary(), which exists for the native preparation and nowhere else; what is shown, named or digested is fingerprint() (the SHA-256 of the original
 * bytes) and descriptor(). A dump shows the descriptor, never the bytes, and PHP serialization of the value is refused, so an accidental write of the object to an option, a meta, a draft or a journal cannot carry the binary.
 */
final class SourceImage {

	/**
	 * The most bytes of a source file.
	 */
	public const MAX_BYTES = 8388608;

	/**
	 * The most pixels of each edge.
	 */
	public const MAX_EDGE = 8192;

	/**
	 * The most pixels of the whole frame.
	 */
	public const MAX_PIXELS = 20000000;

	/**
	 * The media types that are taken, by the constant of the image type of PHP.
	 */
	private const TYPES = array(
		IMAGETYPE_JPEG => 'image/jpeg',
		IMAGETYPE_PNG  => 'image/png',
		IMAGETYPE_GIF  => 'image/gif',
		IMAGETYPE_WEBP => 'image/webp',
	);

	/**
	 * Creates the value; make() is the way in.
	 *
	 * @param string $bytes  The bytes of the source file.
	 * @param string $mime   The media type the header says.
	 * @param int    $width  The width in pixels.
	 * @param int    $height The height in pixels.
	 */
	private function __construct(
		private readonly string $bytes,
		public readonly string $mime,
		public readonly int $width,
		public readonly int $height,
	) {
	}

	/**
	 * The media types that are taken.
	 *
	 * @return list<string>
	 */
	public static function mimes(): array {
		return array_values( self::TYPES );
	}

	/**
	 * Makes the value from the bytes of a source file, or answers with a fixed word that says why there is none: "too_large" (over MAX_BYTES, checked on the size first, before the header is parsed; or an edge over
	 * MAX_EDGE; or more than MAX_PIXELS pixels), "invalid" (no bytes, or no image header that PHP can read, or an edge of zero) or "unsupported" (an image of a type that is not taken).
	 *
	 * @param string $bytes The bytes of the source file.
	 */
	public static function make( string $bytes ): self|string {
		$size = strlen( $bytes );

		if ( $size > self::MAX_BYTES ) {
			return 'too_large';
		}

		if ( $size < 1 ) {
			return 'invalid';
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The header parser of PHP only warns on bytes that are not an image; the answer is the fixed word below, and no global error handler is installed for it.
		$info = @getimagesizefromstring( $bytes );

		// On success PHP returns the width, the height and the type as integers at 0, 1 and 2; anything else is false.
		if ( ! is_array( $info ) ) {
			return 'invalid';
		}

		if ( ! isset( self::TYPES[ $info[2] ] ) ) {
			return 'unsupported';
		}

		if ( $info[0] < 1 || $info[1] < 1 ) {
			return 'invalid';
		}

		if ( $info[0] > self::MAX_EDGE || $info[1] > self::MAX_EDGE || $info[0] * $info[1] > self::MAX_PIXELS ) {
			return 'too_large';
		}

		return new self( $bytes, self::TYPES[ $info[2] ], $info[0], $info[1] );
	}

	/**
	 * The bytes of the source file. Only the native preparation asks for them, and it never stores or shows them.
	 */
	public function binary(): string {
		return $this->bytes;
	}

	/**
	 * The SHA-256 of the original bytes, as 64 lower-case hex digits.
	 */
	public function fingerprint(): string {
		return hash( 'sha256', $this->bytes );
	}

	/**
	 * What the source is, as plain data: the SHA-256 of the bytes, the media type, the byte count and the two edges. It never holds a byte of the image.
	 *
	 * @return array{sha256: string, mime: string, bytes: int, width: int, height: int}
	 */
	public function descriptor(): array {
		return array(
			'sha256' => $this->fingerprint(),
			'mime'   => $this->mime,
			'bytes'  => strlen( $this->bytes ),
			'width'  => $this->width,
			'height' => $this->height,
		);
	}

	/**
	 * What a dump of the value shows: the descriptor, never the bytes.
	 *
	 * @return array{sha256: string, mime: string, bytes: int, width: int, height: int}
	 */
	public function __debugInfo(): array {
		return $this->descriptor();
	}

	/**
	 * Serialization is refused: the value must never be written anywhere, because its binary would go with it.
	 *
	 * @return never It never returns: the call always throws.
	 *
	 * @throws LogicException Always, because a source image is never serialized.
	 */
	public function __serialize(): array {
		throw new LogicException( 'A source image is never serialized.' );
	}

	/**
	 * Unserialization is refused as well, so a forged payload cannot build a value that skips make().
	 *
	 * @param array<string, mixed> $data The data of the payload; it is never read.
	 *
	 * @throws LogicException Always, because a source image is never unserialized.
	 */
	public function __unserialize( array $data ): void {
		throw new LogicException( 'A source image is never unserialized.' );
	}
}
