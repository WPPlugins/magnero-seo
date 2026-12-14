<?php
/**
 * Media library adapter of the schema image of a public article.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema;

use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\Resolution;
use MagneroSEO\Domain\Schema\ArticleImage;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\WordPress\ContentImages;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use WP_Post;

/**
 * Finds the one image of the BlogPosting of a public post: the stored post is read again by the ID of the shared
 * context, its featured image and the first images of its raw stored body are collected by the extraction every other
 * output uses (ContentImages), and ArticleImage chooses through the media library catalog it was given. It works the same
 * whether the social module is on or off: it only borrows the extraction, with a copy of the settings that has the social
 * switch on, which is never stored, so no social hook, tag or setting is touched.
 *
 * It decides nothing about the page itself and reads no main query or conditional tag: the context and the resolution
 * of the request are given. Before anything is fetched (no post, thumbnail, body or catalog call) it refuses what is not
 * the first page of a public standard post: a context of another kind, a page or another post type, a second page, a
 * restricted post, a site that asks not to be indexed, a noindex resolution or one without a valid address (none, empty or
 * not an absolute http(s) URL by Url::sanitize(), the rule the graph itself applies), a missing ID and a switched off schema
 * module. Then the stored post is checked again, as it is now (it has to be the same post, of the
 * type "post", published and without a password), because the context may be older than a change made in the same
 * request.
 *
 * The limits are the existing ones: the featured image and the first 16 IMG tags within the first 256 KiB of the body,
 * one batch of at most 17 candidates, and the query plan of the catalog (MediaCatalog). No state is kept, so a changed
 * image, parent, metadata, body or thumbnail is seen by the very next call. No file is read and no network is used: the
 * result is what the media library stored, not proof that the image can be fetched, and not a claim about the markup of
 * the theme.
 */
final class ArticleImages {

	/**
	 * The note of a post that is not eligible for an image, or no longer is.
	 */
	public const REFUSED = 'refused';

	/**
	 * Creates the adapter.
	 *
	 * @param ImageCatalog $catalog Media library facts.
	 */
	public function __construct( private readonly ImageCatalog $catalog ) {
	}

	/**
	 * The image of the article of a page, or none.
	 *
	 * @param Context    $context    The context of the request.
	 * @param Resolution $resolution The shared resolution of the same request.
	 * @param Settings   $settings   Site wide settings as saved; they are only read, and a copy is used for the extraction.
	 * @return array{image: array{'@type': string, url: string, width: int, height: int}|null, diagnostics: string[]} The inline ImageObject or null, and the fixed notes.
	 */
	public function for_article( Context $context, Resolution $resolution, Settings $settings ): array {
		if ( ! $this->eligible( $context, $resolution, $settings ) ) {
			return $this->refused();
		}

		$post = get_post( $context->object_id );

		if ( ! $post instanceof WP_Post || $context->object_id !== (int) $post->ID || 'post' !== $post->post_type || ObjectFacts::visibility( $post )['restricted'] ) {
			return $this->refused();
		}

		$candidates = ContentImages::of( $post, $settings->with_patch( array( 'social_enabled' => true ) ) );

		return ArticleImage::choose( $this->catalog, $candidates['featured'], $candidates['content'] );
	}

	/**
	 * Whether the facts the caller gave describe the first page of a public standard post of a public site, on an
	 * indexable page that has a valid address, with the schema module on. Nothing is fetched to decide it.
	 *
	 * @param Context    $context    The context of the request.
	 * @param Resolution $resolution The shared resolution of the same request.
	 * @param Settings   $settings   Site wide settings.
	 */
	private function eligible( Context $context, Resolution $resolution, Settings $settings ): bool {
		return $settings->schema_enabled()
			&& Context::SINGULAR === $context->type
			&& 'post' === $context->subtype
			&& $context->article
			&& 1 === $context->page
			&& $context->object_id > 0
			&& $context->site_public
			&& ! $context->is_restricted()
			&& ! $resolution->noindex
			&& null !== Url::sanitize( $resolution->url );
	}

	/**
	 * The result of an article that gets no image.
	 *
	 * @return array{image: null, diagnostics: string[]}
	 */
	private function refused(): array {
		return array(
			'image'       => null,
			'diagnostics' => array( self::REFUSED ),
		);
	}
}
