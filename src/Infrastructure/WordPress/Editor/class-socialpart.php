<?php
/**
 * What the social image policy chooses for a post, for the social tab of the sidebar.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Editor;

use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\ImageFacts;
use MagneroSEO\Domain\SocialImage;
use MagneroSEO\Infrastructure\WordPress\ContextFactory;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Modules\Registry;
use WP_Post;

/**
 * The saved state of the social images of a post, as the SAME policy and the SAME media library catalog the head uses answer it (SocialImage::choose(), MediaCatalog): which image the Open
 * Graph and the Twitter card would show, the card, and a fixed line for every candidate that was tried (the custom image of the post, its featured image, the images of its content, the default
 * image of the site) with the reason a rejected one was left out. Nothing is fetched over the network and no file is read: the catalog answers from the stored metadata of the media library.
 *
 * It is a read of the SAVED document and the SAVED post, so the sidebar says that it describes what is stored: an image the person has just chosen is shown from the field, and this answer is
 * refreshed after a save. While the social module is off the answer is "module_off" and no image is looked at, as everywhere else in the product.
 */
final class SocialPart {

	/**
	 * Creates the reader.
	 *
	 * @param SettingsRepository $settings The site settings (the default image and the preferred card).
	 * @param Registry           $modules  The module registry of this request.
	 * @param ContextFactory     $contexts The builder of the context of a stored post.
	 * @param ImageCatalog       $images   The media library facts.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly Registry $modules,
		private readonly ContextFactory $contexts,
		private readonly ImageCatalog $images,
	) {
	}

	/**
	 * The social images of a post.
	 *
	 * @param WP_Post                    $post     The post.
	 * @param array<string, string|bool> $document The stored SEO document of the post (only the custom images are read).
	 * @return array<string, mixed>
	 */
	public function read( WP_Post $post, array $document ): array {
		if ( true !== ( $this->modules->status()['social']['active'] ?? false ) ) {
			return array( 'state' => 'module_off' );
		}

		$settings   = $this->settings->get();
		$context    = $this->contexts->for_social_images( $post, $settings );
		$restricted = $context->is_restricted();
		$choice     = SocialImage::choose( $this->images, $context, $restricted ? array() : $document, $settings );

		return array(
			'state'      => 'ok',
			'restricted' => $restricted,
			'open_graph' => self::facts( $choice->open_graph() ),
			'twitter'    => self::facts( $choice->twitter() ),
			'card'       => $choice->card(),
			'report'     => $choice->report(),
		);
	}

	/**
	 * The facts of a chosen image as plain data, or null for none.
	 *
	 * @param ImageFacts|null $facts The chosen image.
	 * @return array{url: string, width: int, height: int, mime: string}|null
	 */
	private static function facts( ?ImageFacts $facts ): ?array {
		return null === $facts ? null : array(
			'url'    => $facts->url,
			'width'  => $facts->width,
			'height' => $facts->height,
			'mime'   => $facts->mime,
		);
	}
}
