<?php
/**
 * One verified image that a request may carry.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

use LogicException;

/**
 * The bytes of ONE image that passed the checks of the input and nothing else: they are inspected by the header parser of PHP itself (the real media type and the two edges, never the name, the stored media type or the
 * claim of a caller), after the size was checked and before anything else is looked at. Only four formats are taken (JPEG, PNG, GIF and WebP), at most MAX_BYTES bytes and at most MAX_EDGE pixels on each edge; nothing is
 * decoded, re-encoded, resized or cropped, and a file over a bound is refused, never shrunk. A value cannot be made from a path or an address: the adapter reads the file and hands over the bytes.
 *
 * The binary is private. It leaves the value only through base64(), which exists for the preparation of a request body and nowhere else, and what is shown, named or digested is descriptor(): the SHA-256 of the bytes, the
 * media type, the byte count and the two edges. A dump of the value shows the descriptor as well, never the bytes. The value is held in memory for the request only: it is never stored in an option, a meta, a draft, a
 * journal or an audit row.
 *
 * Only the header is inspected: a file whose header is sound and whose body is damaged is still a value, and the provider is the one that refuses it.
 */
final class VisionImage {

	/**
	 * The most bytes of an image (decoded).
	 */
	public const MAX_BYTES = 131072;

	/**
	 * The most pixels of each edge.
	 */
	public const MAX_EDGE = 1024;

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
	 * @param string $bytes  The bytes of the image.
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
	 * Makes the value from the bytes of an image, or answers with a fixed word that says why there is none: "too_large" (over MAX_BYTES, or an edge over MAX_EDGE; checked on the size first, before the header is parsed),
	 * "invalid" (no bytes, or no image header that PHP can read, or an edge of zero) or "unsupported" (an image of a type that is not taken).
	 *
	 * @param string $bytes The bytes of the image.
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

		if ( $info[0] > self::MAX_EDGE || $info[1] > self::MAX_EDGE ) {
			return 'too_large';
		}

		return new self( $bytes, self::TYPES[ $info[2] ], $info[0], $info[1] );
	}

	/**
	 * The bytes as base64 text, for the body of a request. Nothing else asks for them.
	 */
	public function base64(): string {
		return base64_encode( $this->bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The bounded, verified image bytes are encoded only as the image payload of a provider request, not to obfuscate executable code.
	}

	/**
	 * What the image is, as plain data and in the order the digest reads it: the SHA-256 of the bytes, the media type, the byte count and the two edges. It never holds a byte of the image.
	 *
	 * @return array{sha256: string, mime: string, bytes: int, width: int, height: int}
	 */
	public function descriptor(): array {
		return array(
			'sha256' => hash( 'sha256', $this->bytes ),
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
	 * Raw image bytes are never serialized.
	 *
	 * @return array<string, never>
	 * @throws LogicException Always.
	 */
	public function __serialize(): array {
		throw new LogicException( 'VisionImage cannot be serialized.' );
	}

	/**
	 * Raw image bytes are never unserialized.
	 *
	 * @param array<string, mixed> $data Ignored.
	 * @throws LogicException Always.
	 */
	public function __unserialize( array $data ): void {
		throw new LogicException( 'VisionImage cannot be unserialized.' );
	}
}
