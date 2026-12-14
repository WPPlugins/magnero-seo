<?php
/**
 * The exact prepared image of one preview, for the one person who explicitly asks to look at it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

use LogicException;

/**
 * A transient, immutable value: the very image (VisionImage) a request would carry, named with the preview it belongs to, the digest and the ceiling the person is shown, the time the preview expires and nothing else.
 * It exists only to hand the pixels of an explicit, authenticated image view to the screen or the tool that shows them; it is NOT a Document, is never stored, journaled, audited, cached, exported or put in a generic
 * Result, and a dump of it shows metadata and the descriptor of the image, never its bytes. It refuses to be serialized (and to be rebuilt from a serialized text), so no storage or transport can carry it by accident.
 *
 * Making one only checks the shape of its parts (positive identifiers and times, a digest of 64 lower case hexadecimal characters); that the image is the right one for the preview is the business of the facade that
 * makes it (Suggestions::image()), which makes it only after the rights, the choice of the images, the settings and the digest and the ceiling of the preview were checked against a fresh preparation.
 */
final class PreviewImage {

	/**
	 * Creates the value; make() is the way in.
	 *
	 * @param int         $preview The preview.
	 * @param string      $digest  The digest of the consent the person is shown.
	 * @param int         $ceiling The worst-case tokens the person is shown.
	 * @param int         $expires The Unix time the preview expires.
	 * @param VisionImage $image   The prepared image.
	 */
	private function __construct(
		public readonly int $preview,
		public readonly string $digest,
		public readonly int $ceiling,
		public readonly int $expires,
		public readonly VisionImage $image,
	) {
	}

	/**
	 * Makes the value, or null when a part is not what it must be: a preview, a ceiling or an expiry that is not a positive whole number, or a digest that is not 64 lower case hexadecimal characters.
	 *
	 * @param int         $preview The preview.
	 * @param string      $digest  The digest of the consent the person is shown.
	 * @param int         $ceiling The worst-case tokens the person is shown.
	 * @param int         $expires The Unix time the preview expires.
	 * @param VisionImage $image   The prepared image.
	 */
	public static function make( int $preview, string $digest, int $ceiling, int $expires, VisionImage $image ): ?self {
		if ( $preview < 1 || $ceiling < 1 || $expires < 1 || ! Shape::hex( $digest, 64 ) ) {
			return null;
		}

		return new self( $preview, $digest, $ceiling, $expires, $image );
	}

	/**
	 * What a dump of the value shows: the metadata and the descriptor of the image, never its bytes.
	 *
	 * @return array{preview: int, digest: string, ceiling: int, expires: int, image: array{sha256: string, mime: string, bytes: int, width: int, height: int}}
	 */
	public function __debugInfo(): array {
		return array(
			'preview' => $this->preview,
			'digest'  => $this->digest,
			'ceiling' => $this->ceiling,
			'expires' => $this->expires,
			'image'   => $this->image->descriptor(),
		);
	}

	/**
	 * The value is never serialized: a stored, cached or transported copy of the pixels is exactly what it exists to prevent.
	 *
	 * @return never
	 * @throws LogicException Always.
	 *
	 * @phpstan-return array<string, mixed>
	 */
	public function __serialize(): array {
		throw new LogicException( 'A preview image is transient and is never serialized.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed text, never output.
	}

	/**
	 * The value is never rebuilt from a serialized text.
	 *
	 * @param array<string, mixed> $data Ignored.
	 * @throws LogicException Always.
	 */
	public function __unserialize( array $data ): void {
		throw new LogicException( 'A preview image is transient and is never unserialized.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed text, never output.
	}
}
