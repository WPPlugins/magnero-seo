<?php
/**
 * The content of one object that is about to be sent.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

use MagneroSEO\Domain\Portability\Canon;

/**
 * The exact parts of one stored object that a request will carry, as plain bounded text, and the digest that names them. It is made by the adapter only AFTER the object passed the protections (published, no password,
 * a post type that was chosen, the right of the person on the object): nothing of a draft, a private post, a password protected one or a type that was not chosen ever becomes a Content, so no preview, no tool and no
 * consent can show or send it. The parts are plain text (no markup, no shortcode, no control character), each cut at its own bound (Limits::FIELD_CHARS, and Limits::CONTENT_CHARS for the text), and what is cut is
 * said ("cut" lists the parts that were shortened), so a suggestion is never taken for one made from the whole page.
 *
 * The digest covers the kind, the type and the identifier of the object, the language and every part, in this order: any change of a word that would be sent changes it. It is the name of "this content": a preview, a
 * consent, a draft and an approval all hold it, and a draft whose digest is no longer the digest of the stored object is stale.
 *
 * A content of the alternative text of an attachment may also carry the image itself (a VisionImage, only for the kind that needs one and the type "attachment"). Then the four text parts may all be empty (the image is
 * the content), and named() adds TWO more entries after the parts: the descriptor of the image (digest, media type, byte count and edges, never a byte), so the digest changes with every byte of the image, and the
 * fingerprint of the alternative text the attachment holds NOW (64 hexadecimal characters, made by the adapter; it is required with an image and refused without one, and it is never the text itself), so a human edit
 * of the alternative text after a suggestion was made changes the digest and makes the suggestion stale. Without an image nothing changes: the entries, their order and the digest are exactly what they were.
 *
 * An image may also carry the fingerprint of the SOURCE it was prepared from (the SHA-256 of the original bytes of the attachment file, 64 lower case hexadecimal characters; refused without an image). Two different
 * originals can be reduced to the very same small image, so the descriptor of the image alone could hide an edit of the file: when the fingerprint is given, named() adds the entry "image_source_fingerprint" last, and the
 * digest follows every byte of the source. When it is not given nothing is added, and the named data and the digest of a content with an image are what they were before the field existed.
 */
final class Content {

	/**
	 * The names of the parts a post has and the order they are sent in.
	 */
	public const POST_PARTS = array( 'title', 'excerpt', 'seo_title', 'seo_description', 'text' );

	/**
	 * The names of the parts of an image of the media library.
	 */
	public const ATTACHMENT_PARTS = array( 'title', 'caption', 'description', 'parent_title' );

	/**
	 * Creates the value; make() is the way in.
	 *
	 * @param string                $kind                     The kind of suggestion it is for.
	 * @param string                $object_type              "post" or "attachment".
	 * @param int                   $object_id                The identifier of the object.
	 * @param string                $language                 The language tag of the site content, as WordPress gives it (for example "tr_TR").
	 * @param array<string, string> $parts                    The parts, by name.
	 * @param array                 $cut                      The names of the parts that were shortened.
	 * @param VisionImage|null      $image                    The image of the attachment, null for none.
	 * @param string|null           $alt_fingerprint          The fingerprint of the alternative text the attachment holds now, null without an image.
	 * @param string|null           $image_source_fingerprint The fingerprint of the source bytes the image was prepared from, null for none.
	 *
	 * @phpstan-param list<string> $cut
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $object_type,
		public readonly int $object_id,
		public readonly string $language,
		public readonly array $parts,
		public readonly array $cut,
		public readonly ?VisionImage $image = null,
		public readonly ?string $alt_fingerprint = null,
		public readonly ?string $image_source_fingerprint = null,
	) {
	}

	/**
	 * Makes the content; null when the kind or the object is not valid, a part is not text, a part is missing, or no part holds anything.
	 *
	 * @param string                $kind                     The kind of suggestion.
	 * @param string                $object_type              "post" or "attachment" (the one the kind is for).
	 * @param int                   $object_id                The identifier of the object, at least 1.
	 * @param string                $language                 The language tag, 2 to 12 letters, digits and underscores or hyphens.
	 * @param array<string, string> $parts                    The parts by name, already plain text.
	 * @param array                 $cut                      The names of the parts that were shortened.
	 * @param VisionImage|null      $image                    The image of the attachment (only for a kind that needs one, with the type "attachment"), null for none.
	 * @param string|null           $alt_fingerprint          The fingerprint of the alternative text the attachment holds now: 64 lower case hexadecimal characters, required with an image and refused without one.
	 * @param string|null           $image_source_fingerprint The fingerprint of the source bytes the image was prepared from: 64 lower case hexadecimal characters, optional with an image and refused without one.
	 *
	 * @phpstan-param list<string> $cut
	 */
	public static function make( string $kind, string $object_type, int $object_id, string $language, array $parts, array $cut = array(), ?VisionImage $image = null, ?string $alt_fingerprint = null, ?string $image_source_fingerprint = null ): ?self {
		if ( ! Kind::is( $kind ) || Kind::object_type( $kind ) !== $object_type || $object_id < 1 || 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]{1,23}$/D', $language ) ) {
			return null;
		}

		if ( null !== $image && ( ! Kind::needs_image( $kind ) || 'attachment' !== $object_type || null === $alt_fingerprint || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $alt_fingerprint ) ) ) {
			return null;
		}

		if ( null === $image && null !== $alt_fingerprint ) {
			return null;
		}

		if ( null !== $image_source_fingerprint && ( null === $image || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $image_source_fingerprint ) ) ) {
			return null;
		}

		$names = 'attachment' === $object_type ? self::ATTACHMENT_PARTS : self::POST_PARTS;

		if ( array_keys( $parts ) !== $names ) {
			return null;
		}

		$filled = false;

		foreach ( $parts as $text ) {
			if ( ! is_string( $text ) || ! mb_check_encoding( $text, 'UTF-8' ) ) {
				return null;
			}

			$filled = $filled || '' !== $text;
		}

		foreach ( $cut as $name ) {
			if ( ! in_array( $name, $names, true ) ) {
				return null;
			}
		}

		return $filled || null !== $image ? new self( $kind, $object_type, $object_id, $language, $parts, array_values( array_unique( $cut ) ), $image, $alt_fingerprint, $image_source_fingerprint ) : null;
	}

	/**
	 * The digest that names this content: SHA-256 of its canonical JSON text, as 64 hexadecimal characters.
	 */
	public function digest(): string {
		return hash( 'sha256', (string) Canon::encode( $this->named() ) );
	}

	/**
	 * What the content is, as plain data (the kind, the object, the language and the parts), in the order the digest reads it. A content with an image adds the descriptor of the image and the fingerprint of the alternative text after the parts, and the fingerprint of the source last when one was given.
	 *
	 * @return array{kind: string, type: string, id: int, language: string, parts: array<string, string>, image?: array{sha256: string, mime: string, bytes: int, width: int, height: int}, image_alt_fingerprint?: string, image_source_fingerprint?: string}
	 */
	public function named(): array {
		$named = array(
			'kind'     => $this->kind,
			'type'     => $this->object_type,
			'id'       => $this->object_id,
			'language' => $this->language,
			'parts'    => $this->parts,
		);

		if ( null !== $this->image ) {
			$named['image']                 = $this->image->descriptor();
			$named['image_alt_fingerprint'] = (string) $this->alt_fingerprint;

			if ( null !== $this->image_source_fingerprint ) {
				$named['image_source_fingerprint'] = $this->image_source_fingerprint;
			}
		}

		return $named;
	}

	/**
	 * The plain text of the parts together, in the order they are sent, for the checks that look for a text in the content.
	 */
	public function plain(): string {
		return implode( "\n", $this->parts );
	}
}
