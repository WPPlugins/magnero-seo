<?php
/**
 * Media library adapter of the social image policy.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\ImageFacts;
use MagneroSEO\Domain\SocialImage;
use WP_Post;

/**
 * Answers the social image policy from what the media library stored: the attachment, its stored file name and its
 * stored metadata. It never fetches anything over the network, never reads a file and never asks the file system
 * (no HEAD request, no getimagesize() of a URL, no DNS lookup); a registered image is not proven to be reachable.
 *
 * A candidate is tied to an image by an exact match of its URL with a URL WordPress itself reports for the attachment:
 * the URL of the full image (wp_get_attachment_url()) or the URL of one of its generated sizes. Stripping a "-WxH"
 * suffix off a URL is only used to find the attachment that may own it; the match itself is always the exact URL. A
 * "wp-image-ID" hint is never a proof either. The boundary is central: a URL (the candidate's and the one WordPress
 * reports) has to lie below the uploads base URL and carry no query or fragment, whatever hints came with it; an
 * address outside it (an unapproved CDN address, for one) is not verifiable and is not media.
 *
 * Query plan, a fixed ceiling for any number of candidates (up to ImageCatalog::MAX_CANDIDATES): at most one prepared
 * lookup of the stored "_wp_attached_file" values of every candidate path, one batch read of the posts and their meta
 * of every attachment that is a hint or a hit (WordPress's own cache priming), and one batch read of the parent posts
 * of the images that matched. Everything else comes from those caches; an attachment, a post or a parent that does not
 * exist is never asked for a second time. No state survives a call, so nothing can go stale between two calls.
 */
final class MediaCatalog implements ImageCatalog {

	/**
	 * Most attachments the path lookup may return.
	 */
	private const MAX_HITS = 60;

	/**
	 * The extensions an original upload may have when a generated size of it is in another format (a JPEG whose sizes
	 * WordPress wrote as WebP, for one): the lookup of a sized URL also tries the name with each of them.
	 */
	private const ORIGINAL_EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'gif', 'webp' );

	/**
	 * Looks up the registered media behind every candidate, as one batch.
	 *
	 * @param array<int, array{url: string, id: int}> $candidates At most MAX_CANDIDATES candidates, keyed by their position.
	 * @return array<int, ImageFacts> One answer per candidate, with the same keys.
	 */
	public function inspect( array $candidates ): array {
		$candidates = array_slice( $candidates, 0, self::MAX_CANDIDATES, true );
		$base       = $this->uploads_base();
		$ids        = array();
		$paths      = array();

		foreach ( $candidates as $candidate ) {
			if ( $candidate['id'] > 0 ) {
				$ids[ $candidate['id'] ] = $candidate['id'];
			}

			foreach ( $this->paths_of( $candidate['url'], $base ) as $path ) {
				$paths[ $path ] = $path;
			}
		}

		foreach ( $this->attachments_with_files( array_values( $paths ) ) as $id ) {
			$ids[ $id ] = $id;
		}

		ksort( $ids );

		if ( array() !== $ids ) {
			// One read for the posts that are not cached yet and one for the meta of them all, no term cache.
			_prime_post_caches( array_values( $ids ), false, true );
		}

		$described = array();

		foreach ( $ids as $id ) {
			$described[ $id ] = $this->describe( $id, $base );
		}

		$matches = array();

		foreach ( $candidates as $key => $candidate ) {
			$matches[ $key ] = $this->match( $candidate, $base, $ids, $described );
		}

		return $this->in_public( $matches );
	}

	/**
	 * The uploads base URL WordPress reports, an empty string when the uploads folder has an error. Reading it is an
	 * option read from memory; the folder is not created.
	 */
	private function uploads_base(): string {
		$uploads = wp_get_upload_dir();

		return false === $uploads['error'] ? $uploads['baseurl'] : '';
	}

	/**
	 * The path of a URL below the uploads base URL: null for a URL outside it, one with a query or a fragment, and when
	 * there is no base. The schemes are not compared: WordPress itself moves an attachment URL to https on an https
	 * page. This is the one place that draws the boundary; every URL that can match goes through it.
	 *
	 * @param string $url  A URL.
	 * @param string $base Uploads base URL, may be empty.
	 */
	private function below_uploads( string $url, string $base ): ?string {
		if ( '' === $url || '' === $base ) {
			return null;
		}

		$prefix = (string) preg_replace( '#^https?:#i', '', trailingslashit( $base ) );
		$here   = (string) preg_replace( '#^https?:#i', '', $url );

		if ( ! str_starts_with( $here, $prefix ) ) {
			return null;
		}

		$path = substr( $here, strlen( $prefix ) );

		return '' === $path || false !== strpbrk( $path, '?#' ) ? null : $path;
	}

	/**
	 * The stored "_wp_attached_file" values a URL may stand for: the path below the uploads base, and for a sized URL
	 * ("-WxH" before the extension) the name of the original too, with the same and with every other usual extension.
	 * They only find the attachment that may own the URL; the exact URL match that proves it is made later. Nothing for
	 * a URL outside the uploads base or one the lookup cannot carry (a comma would split its list).
	 *
	 * @param string $url  Candidate URL, may be empty.
	 * @param string $base Uploads base URL, may be empty.
	 * @return string[]
	 */
	private function paths_of( string $url, string $base ): array {
		$path = $this->below_uploads( $url, $base );

		if ( null === $path || str_contains( $path, ',' ) ) {
			return array();
		}

		$paths = array( $path );

		if ( 1 === preg_match( '#^(.+)-[0-9]{1,5}x[0-9]{1,5}\.([A-Za-z0-9]{2,5})$#', $path, $parts ) ) {
			$paths[] = $parts[1] . '.' . $parts[2];

			foreach ( self::ORIGINAL_EXTENSIONS as $extension ) {
				if ( strtolower( $parts[2] ) !== $extension ) {
					$paths[] = $parts[1] . '.' . $extension;
				}
			}
		}

		return $paths;
	}

	/**
	 * The attachments whose stored file is one of the paths, in one prepared query. The comparison of the database is
	 * not case sensitive; the exact match that counts is made on the URLs afterwards.
	 *
	 * @param string[] $paths Stored file paths, below the uploads folder, without commas.
	 * @return int[]
	 */
	private function attachments_with_files( array $paths ): array {
		global $wpdb;

		if ( array() === $paths ) {
			return array();
		}

		$statement = $wpdb->prepare(
			'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value IN (' . implode( ', ', array_fill( 0, count( $paths ), '%s' ) ) . ') ORDER BY post_id ASC LIMIT %d',
			...array_merge( array( $wpdb->postmeta, '_wp_attached_file' ), $paths, array( self::MAX_HITS ) )
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- $statement is the string $wpdb->prepare() returned just above (a failed prepare is not run). WordPress has no call that finds attachments by stored file for a whole list at once (attachment_url_to_postid() is one query per URL); the answer is read once per resolution and the caller keeps the resolution.
		$found = is_string( $statement ) ? $wpdb->get_col( $statement ) : array();
		$ids   = array_map( 'intval', is_array( $found ) ? $found : array() );

		return array_values( array_unique( array_filter( $ids, static fn ( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * The stored cached post of an ID, null when it does not exist. WordPress's own lookup would ask the database again
	 * for an ID that is not there, so a missing post is recognised by its absence from the post cache that the batch
	 * read has just filled.
	 *
	 * @param int $id Post ID.
	 */
	private function cached_post( int $id ): ?WP_Post {
		if ( $id < 1 || false === wp_cache_get( $id, 'posts' ) ) {
			return null;
		}

		$post = get_post( $id );

		return $post instanceof WP_Post ? $post : null;
	}

	/**
	 * What WordPress reports for one attachment: the URL of the full image and of each generated size, each with its
	 * facts (or the rejection that the stored values earn).
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $base Uploads base URL, may be empty.
	 * @return array{full: ImageFacts, urls: array<string, ImageFacts>}|null Null when it is not an attachment.
	 */
	private function describe( int $id, string $base ): ?array {
		$post = $this->cached_post( $id );

		if ( null === $post || 'attachment' !== $post->post_type ) {
			return null;
		}

		$file = get_post_meta( $id, '_wp_attached_file', true );
		$url  = wp_get_attachment_url( $id );

		if ( ! is_string( $file ) || '' === $file || ! is_string( $url ) || '' === $url ) {
			return array(
				'full' => ImageFacts::rejected( SocialImage::REASON_NO_METADATA ),
				'urls' => array(),
			);
		}

		if ( null === $this->below_uploads( $url, $base ) ) {
			// WordPress reports an address outside the uploads folder (a CDN, a query...): not verifiable here.
			return array(
				'full' => ImageFacts::rejected( SocialImage::REASON_NOT_MEDIA ),
				'urls' => array(),
			);
		}

		$stored = wp_get_attachment_metadata( $id, true );
		$stored = is_array( $stored ) ? $stored : array();
		$full   = $this->full_facts( $url, $file, strtolower( trim( (string) $post->post_mime_type ) ), $stored );
		$urls   = array( $url => $full );
		$sizes  = $stored['sizes'] ?? array();

		if ( ! is_array( $sizes ) ) {
			return array(
				'full' => $full,
				'urls' => $urls,
			);
		}

		foreach ( $sizes as $size ) {
			if ( ! is_array( $size ) ) {
				continue;
			}

			$name = $size['file'] ?? null;

			if ( ! is_string( $name ) || '' === $name ) {
				continue;
			}

			// The URL of a size, built the two ways WordPress builds it (image_downsize() and image_get_intermediate_size()).
			foreach ( array( str_replace( wp_basename( $url ), $name, $url ), path_join( dirname( $url ), $name ) ) as $variant ) {
				if ( ! isset( $urls[ $variant ] ) && null !== $this->below_uploads( $variant, $base ) ) {
					$urls[ $variant ] = $this->size_facts( $variant, $name, $size );
				}
			}
		}

		return array(
			'full' => $full,
			'urls' => $urls,
		);
	}

	/**
	 * The facts of the full image: its stored type, and its stored size, file name and URL that must agree. The
	 * attachment's own MIME type is the type; the size is the one stored for the full image, never one of a variant.
	 *
	 * @param string                  $url    URL WordPress reports for the full image.
	 * @param string                  $file   Stored "_wp_attached_file".
	 * @param string                  $mime   Lowercase MIME type of the attachment.
	 * @param array<array-key, mixed> $stored Stored attachment metadata.
	 */
	private function full_facts( string $url, string $file, string $mime, array $stored ): ImageFacts {
		if ( ! isset( SocialImage::MIME_EXTENSIONS[ $mime ] ) ) {
			// The policy turns a type it does not support into its own reason.
			return ImageFacts::of( $url, $mime, 0, 0 );
		}

		$width  = $stored['width'] ?? null;
		$height = $stored['height'] ?? null;
		$named  = $stored['file'] ?? null;

		if ( null === $width || null === $height || null === $named ) {
			return ImageFacts::rejected( SocialImage::REASON_NO_METADATA );
		}

		if ( ! is_int( $width ) || ! is_int( $height ) || $width < 1 || $height < 1 || $named !== $file ) {
			return ImageFacts::rejected( SocialImage::REASON_INCONSISTENT );
		}

		if ( ! SocialImage::extension_fits( $mime, $file ) || ! str_ends_with( (string) strtok( $url, '?#' ), '/' . wp_basename( $file ) ) ) {
			return ImageFacts::rejected( SocialImage::REASON_INCONSISTENT );
		}

		return ImageFacts::of( $url, $mime, $width, $height );
	}

	/**
	 * The facts of one generated size: its own stored type and size, never the original's.
	 *
	 * @param string                  $url  URL of this size.
	 * @param string                  $name Stored file name of this size.
	 * @param array<array-key, mixed> $size One entry of the stored "sizes".
	 */
	private function size_facts( string $url, string $name, array $size ): ImageFacts {
		$mime   = $size['mime-type'] ?? null;
		$width  = $size['width'] ?? null;
		$height = $size['height'] ?? null;

		if ( null === $mime || null === $width || null === $height ) {
			return ImageFacts::rejected( SocialImage::REASON_NO_METADATA );
		}

		if ( ! is_string( $mime ) || ! is_int( $width ) || ! is_int( $height ) ) {
			return ImageFacts::rejected( SocialImage::REASON_INCONSISTENT );
		}

		$mime = strtolower( trim( $mime ) );

		if ( ! isset( SocialImage::MIME_EXTENSIONS[ $mime ] ) ) {
			// The policy turns a type it does not support into its own reason.
			return ImageFacts::of( $url, $mime, 0, 0 );
		}

		if ( $width < 1 || $height < 1 || ! SocialImage::extension_fits( $mime, $name ) ) {
			return ImageFacts::rejected( SocialImage::REASON_INCONSISTENT );
		}

		return ImageFacts::of( $url, $mime, $width, $height );
	}

	/**
	 * The attachment and the facts one candidate stands for. A candidate with a URL has to be a URL that an attachment
	 * reports for itself and that lies below the uploads base without a query or fragment (the hinted attachment is
	 * tried first, and a hint never replaces the URL match); a candidate with an ID only is that attachment's full image.
	 *
	 * @param array{url: string, id: int}                                               $candidate The candidate.
	 * @param string                                                                    $base      Uploads base URL, may be empty.
	 * @param array<int, int>                                                           $ids       The attachments that were looked at, lowest ID first.
	 * @param array<int, array{full: ImageFacts, urls: array<string, ImageFacts>}|null> $described What WordPress reports for each of them.
	 * @return array{id: int, facts: ImageFacts} The attachment ID, 0 when there is none, and the facts or the rejection.
	 */
	private function match( array $candidate, string $base, array $ids, array $described ): array {
		if ( '' === $candidate['url'] ) {
			$entry = $candidate['id'] > 0 ? ( $described[ $candidate['id'] ] ?? null ) : null;

			return null === $entry ? $this->unmatched() : array(
				'id'    => $candidate['id'],
				'facts' => $entry['full'],
			);
		}

		if ( null === $this->below_uploads( $candidate['url'], $base ) ) {
			return $this->unmatched();
		}

		$order = $candidate['id'] > 0 ? array_unique( array_merge( array( $candidate['id'] ), $ids ) ) : $ids;

		foreach ( $order as $id ) {
			$entry = $described[ $id ] ?? null;
			$facts = null === $entry ? null : ( $entry['urls'][ $candidate['url'] ] ?? null );

			if ( $facts instanceof ImageFacts ) {
				return array(
					'id'    => $id,
					'facts' => $facts,
				);
			}
		}

		return $this->unmatched();
	}

	/**
	 * The answer for a candidate that no registered image stands behind.
	 *
	 * @return array{id: int, facts: ImageFacts}
	 */
	private function unmatched(): array {
		return array(
			'id'    => 0,
			'facts' => ImageFacts::rejected( SocialImage::REASON_NOT_MEDIA ),
		);
	}

	/**
	 * Takes the images that belong to non-public content out of the answers. An attachment is public when its status
	 * is "inherit" or "publish" and the post it is attached to is published, not password protected and of a viewable
	 * post type; an attachment that is attached to nothing is public. Only the parents of images that matched are read, in one batch.
	 *
	 * @param array<int, array{id: int, facts: ImageFacts}> $matches The matched attachment and the facts, by candidate position.
	 * @return array<int, ImageFacts>
	 */
	private function in_public( array $matches ): array {
		$parents = array();

		foreach ( $matches as $match ) {
			$post = $match['id'] > 0 ? $this->cached_post( $match['id'] ) : null;

			if ( null !== $post && (int) $post->post_parent > 0 && (int) $post->post_parent !== $match['id'] ) {
				$parents[ (int) $post->post_parent ] = (int) $post->post_parent;
			}
		}

		if ( array() !== $parents ) {
			// One read for the parents that are not cached yet; neither their meta nor their terms.
			_prime_post_caches( array_values( $parents ), false, false );
		}

		$answers = array();

		foreach ( $matches as $key => $match ) {
			$post = $match['id'] > 0 ? $this->cached_post( $match['id'] ) : null;

			$answers[ $key ] = null !== $post && ! $this->is_public( $post ) ? ImageFacts::rejected( SocialImage::REASON_NOT_PUBLIC ) : $match['facts'];
		}

		return $answers;
	}

	/**
	 * Whether an attachment may be shown on a public page.
	 *
	 * @param WP_Post $attachment An attachment whose parent (if any) is in the post cache or does not exist.
	 */
	private function is_public( WP_Post $attachment ): bool {
		if ( ! in_array( $attachment->post_status, array( 'inherit', 'publish' ), true ) ) {
			return false;
		}

		$parent_id = (int) $attachment->post_parent;

		if ( $parent_id < 1 || $parent_id === (int) $attachment->ID ) {
			return true;
		}

		$parent = $this->cached_post( $parent_id );

		// Like WordPress itself, an attachment whose parent is gone counts as attached to nothing. A parent counts as public
		// only when it is published, has no password and is of a post type that has public pages at all.
		return null === $parent || ( 'publish' === $parent->post_status && '' === (string) $parent->post_password && is_post_type_viewable( $parent->post_type ) );
	}
}
