<?php
/**
 * What the media library already knows about an attachment, for the episode editor.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use WP_Post;

/**
 * Reads the address, the media type and the size of one media library item from what WordPress stored when the file was added: the attachment URL, the
 * mime type of the attachment post and the "filesize" of its stored metadata (WordPress writes it for audio and video files since 6.0). It is the only
 * way the product learns the length of a file: nothing here measures a file on the disk (no stat of a path), requests the address (no HEAD, no range
 * request) or estimates anything. A size that is not stored is answered as 0, which means "unknown" and is never written as a length.
 *
 * The answer is a snapshot for the editor to copy into the fields of an episode (the fields are the stored values; the feed never asks the library).
 *
 * Who may ask, and what may be answered: this class only reads, and it does not ask who is asking. The caller must have checked the right of the current
 * person on that very item first (Management does, through Rights::post(): the right to edit the attachment and the CONTENT permission), so that an ID that
 * is not the person's never reveals an address, a type or a size. On top of that, only a PUBLIC media item is answered: its own status is "inherit" (a private,
 * draft or trashed attachment is not), its parent, when it has one, is a published post without a password, and it is an audio or a video file. Anything
 * else is answered as null, the same as an ID that is not a media item at all, so the answer does not tell the two apart.
 */
final class LocalAttachments {

	/**
	 * The facts of one attachment.
	 *
	 * @param int $attachment_id The attachment post ID.
	 * @return array{url: string, length: int, mime: string}|null Null when it is not a public audio or video item of the media library with an address. The length is 0 when WordPress did not store it.
	 */
	public function describe( int $attachment_id ): ?array {
		if ( $attachment_id < 1 ) {
			return null;
		}

		$post = get_post( $attachment_id );

		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type || 'inherit' !== $post->post_status ) {
			return null;
		}

		$mime = (string) $post->post_mime_type;

		if ( ! str_starts_with( $mime, 'audio/' ) && ! str_starts_with( $mime, 'video/' ) ) {
			return null;
		}

		if ( (int) $post->post_parent > 0 ) {
			$parent = get_post( (int) $post->post_parent );

			if ( ! $parent instanceof WP_Post || 'publish' !== $parent->post_status || '' !== (string) $parent->post_password ) {
				return null;
			}
		}

		$url = wp_get_attachment_url( $attachment_id );

		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}

		$meta = wp_get_attachment_metadata( $attachment_id );
		$size = is_array( $meta ) && isset( $meta['filesize'] ) && is_int( $meta['filesize'] ) && $meta['filesize'] > 0 ? $meta['filesize'] : 0;

		return array(
			'url'    => $url,
			'length' => $size,
			'mime'   => $mime,
		);
	}
}
