<?php
/**
 * The image candidates of a public post, for the social image policy.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\SocialImage;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * The candidates of the social image of a public post: the attachment ID of its featured image and the first images of
 * its body. Nothing is looked up and no URL is built here, so this costs no query; whether a candidate is a usable,
 * public, registered image is for the media library to say (see MediaCatalog and SocialImage). Nothing at all while the
 * social module is off. The limits are the social image policy's own (SocialImage::MAX_CONTENT_IMAGES and
 * SocialImage::MAX_CONTENT_BYTES): no other output reads more of a body than this.
 */
final class ContentImages {

	/**
	 * The candidates of the social image of a public post: the attachment ID of its featured image and the first
	 * images of its body. Nothing is looked up and no URL is built here, so this costs no query; whether a candidate is
	 * a usable, public, registered image is for the media library to say. Nothing at all while the social module is off.
	 *
	 * @param WP_Post  $post     A public post.
	 * @param Settings $settings Site wide settings.
	 * @return array{featured: int, content: array<int, array{url: string, id: int}>}
	 */
	public static function of( WP_Post $post, Settings $settings ): array {
		if ( ! $settings->social_enabled() ) {
			return array(
				'featured' => 0,
				'content'  => array(),
			);
		}

		return array(
			'featured' => max( 0, (int) get_post_thumbnail_id( $post ) ),
			'content'  => self::from_content( (string) $post->post_content ),
		);
	}

	/**
	 * The first images of a body: the "src" of each of the first sixteen IMG tags within the first 256 KiB, and the
	 * attachment ID that the image claims through its "wp-image-ID" class. Both are only candidates: the class proves
	 * nothing and the "src" has to be a registered image URL. No short code, block or filter runs; the HTML is only read.
	 *
	 * @param string $content Raw post content.
	 * @return array<int, array{url: string, id: int}>
	 */
	public static function from_content( string $content ): array {
		$content = substr( $content, 0, SocialImage::MAX_CONTENT_BYTES );

		if ( false === stripos( $content, '<img' ) ) {
			return array();
		}

		$images    = array();
		$seen      = 0;
		$processor = new WP_HTML_Tag_Processor( $content );

		while ( $seen < SocialImage::MAX_CONTENT_IMAGES && $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			++$seen;

			$src = $processor->get_attribute( 'src' );

			if ( ! is_string( $src ) || '' === trim( $src ) ) {
				continue;
			}

			$class = $processor->get_attribute( 'class' );

			$images[] = array(
				'url' => trim( $src ),
				'id'  => is_string( $class ) && 1 === preg_match( '/(?:^|\s)wp-image-([1-9][0-9]{0,9})(?:\s|$)/', $class, $found ) ? (int) $found[1] : 0,
			);
		}

		return $images;
	}
}
