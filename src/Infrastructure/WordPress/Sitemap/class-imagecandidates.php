<?php
/**
 * The image candidates of one page for the sitemap, read lazily from its stored body.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Generator;
use InvalidArgumentException;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * The candidates of the images a sitemap entry may list for one post: the featured image the caller already knows, then
 * every IMG tag of the raw body, in the order they are written, one at a time and only as far as the consumer reads.
 *
 * This is a stream and not a list. Nothing here cuts the body, counts the images, caps the candidates or keeps them: the
 * only thing alive between two candidates is the tag processor and its current tag, so a consumer that stops reading stops
 * the scan, and a body of any length costs what the consumer reads of it. How many images a page may list, which of them
 * are distinct, registered media or valid locations is for the resolver and the media library (ImageResolver and
 * ImageCatalog); this class is no proof that a candidate is an image or that its URL is usable, and the same URL is
 * yielded every time it is written. How much of a body WordPress may hold in memory at all is the budget of the code that
 * reads the posts, not of this class.
 *
 * The featured image is given by the caller (its ID, 0 for none) and is never looked up here: no post meta, no thumbnail
 * function, no query, no cache read and no request. Reading it per post would prime the whole meta of every post of a page
 * of the sitemap. It is the first candidate, with an empty URL, because the media library is the one that knows its URL.
 *
 * The one rule decided here is whether the post is public content at all, and it is a privacy rule only: an attachment is
 * never described, the post type has to be viewable, and a post that is not published or is password protected yields
 * nothing (not even the featured image). Whether the site discourages search engines, whether the page is noindex or
 * excluded, and what the settings say are decisions of the indexing policy and of the sitemap eligibility, which come
 * before any candidate is read; they are not made here. The post has to be a post as WordPress queries return it (its
 * filter is "raw"): the status of anything else is read from the database by WordPress.
 *
 * The body is the stored text. No short code, block, filter or the_content runs, no global query, post or post data is
 * touched, no hook is registered and no state is kept between calls.
 */
final class ImageCandidates {

	/**
	 * The fixed text of the refusal of a featured image ID below 0.
	 */
	private const INVALID_FEATURED = 'The featured image ID must be a whole number of at least 0.';

	/**
	 * The candidates of a post, as a generator that has not started: nothing is read, checked or parsed until the first
	 * candidate is asked for. Each candidate is an array with a string "url" and a whole number "id" of at least 0:
	 *
	 * - The featured image, when the caller gives its ID (above 0): the URL is empty and the ID is the caller's.
	 * - Each IMG tag of the raw body with a "src" that is not blank, in order: the URL is the "src" as WordPress decodes
	 *   the attribute, trimmed, and the ID is what its "wp-image-ID" class claims (0 when it claims none or not a whole
	 *   number that fits). The ID is a hint to the media library and proves nothing; the URL is never dropped because of
	 *   its ID.
	 *
	 * A post that is not public content yields nothing at all. The body is not read before the consumer asks for the
	 * candidate that comes after the featured image.
	 *
	 * @param WP_Post $post        A post as WordPress queries return it.
	 * @param int     $featured_id The attachment ID of its featured image, 0 for none. The caller reads it (this class does not).
	 * @return Generator<int, array{url: string, id: int}, mixed, void> The candidates, one at a time.
	 * @throws InvalidArgumentException When the featured image ID is below 0; raised by this call, not by the first iteration.
	 */
	public static function of( WP_Post $post, int $featured_id = 0 ): Generator {
		if ( $featured_id < 0 ) {
			$error = new InvalidArgumentException( self::INVALID_FEATURED );

			throw $error;
		}

		return self::walk( $post, $featured_id );
	}

	/**
	 * The stream itself. Its body runs on the first iteration: the visibility of the post is checked once, then the
	 * featured image is given, then the raw body is read and parsed one IMG tag at a time.
	 *
	 * @param WP_Post $post        A post as WordPress queries return it.
	 * @param int     $featured_id The attachment ID of its featured image, 0 for none.
	 * @return Generator<int, array{url: string, id: int}, mixed, void> The candidates, one at a time.
	 */
	private static function walk( WP_Post $post, int $featured_id ): Generator {
		if ( ! self::is_public( $post ) ) {
			return;
		}

		if ( $featured_id > 0 ) {
			yield array(
				'url' => '',
				'id'  => $featured_id,
			);
		}

		// The body is read here, after the featured image has been taken by the consumer, and not before.
		$processor = new WP_HTML_Tag_Processor( (string) $post->post_content );

		while ( $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			$src = $processor->get_attribute( 'src' );

			if ( ! is_string( $src ) ) {
				continue;
			}

			$url = trim( $src );

			if ( '' === $url ) {
				continue;
			}

			yield array(
				'url' => $url,
				'id'  => self::hint( $processor->get_attribute( 'class' ) ),
			);
		}
	}

	/**
	 * Whether the post is public content that may be described at all: not an attachment, of a viewable post type, and
	 * neither unpublished nor password protected. Nothing about indexing, the site or the settings.
	 *
	 * @param WP_Post $post The post.
	 */
	private static function is_public( WP_Post $post ): bool {
		if ( 'attachment' === $post->post_type || ! is_post_type_viewable( (string) $post->post_type ) ) {
			return false;
		}

		return ! ObjectFacts::visibility( $post )['restricted'];
	}

	/**
	 * The attachment ID that an image claims through a "wp-image-ID" class: the first class of that name whose ID is a
	 * whole number without a sign or leading zero that fits an integer. Anything else (no class, a class that is only an
	 * attribute without a value, 0, 007, 12x, an ID that is too large) is 0. There is no cap on the number of digits other
	 * than the integer itself: the digits are compared with those of the largest integer before they are cast, so that a
	 * long number never overflows into another one.
	 *
	 * @param string|bool|null $classes The "class" attribute as the tag processor reads it (true for an attribute without a value).
	 */
	private static function hint( string|bool|null $classes ): int {
		if ( ! is_string( $classes ) || 1 !== preg_match( '/(?:^|\s)wp-image-([1-9][0-9]*)(?:\s|$)/D', $classes, $found ) ) {
			return 0;
		}

		$digits  = $found[1];
		$largest = (string) PHP_INT_MAX;

		if ( strlen( $digits ) > strlen( $largest ) || ( strlen( $digits ) === strlen( $largest ) && strcmp( $digits, $largest ) > 0 ) ) {
			return 0;
		}

		return (int) $digits;
	}
}
