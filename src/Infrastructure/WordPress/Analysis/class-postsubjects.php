<?php
/**
 * Builds the analysis subject of a stored post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\Fold;
use MagneroSEO\Domain\Analysis\HtmlExtractor;
use MagneroSEO\Domain\Analysis\Subject;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Resolver;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\Analysis\Rendering\ContentSource;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Provider;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use WP_Post;

/**
 * Reads what the analysis needs from a stored post, as the head output would print it: the title and description come from the
 * shared resolver (template, Magnero SEO fields and fallbacks applied), the address from the shared object facts, the body from the
 * content source (ANA-02, ADM-10: the blocks and shortcodes rendered, a builder's output, or the saved text when the policy asks for it; with its provenance).
 * Without a content source (a build that was not given one) the body is the saved text with its shortcodes removed, as before, and no provenance is recorded.
 * Nothing is written.
 *
 * The keyphrase reuse is looked up for the PUBLIC base only (published posts without a password): the subject is made for a result that is stored and shared, so it never
 * holds a draft, a private or a protected post (ANA-08). The focus document is read by the exact, bounded read, so the meta of a post is not loaded to read it.
 */
final class PostSubjects {

	/**
	 * The reader of the mapped ACF fields.
	 *
	 * @var Provider
	 */
	private Provider $custom;

	/**
	 * Creates the builder.
	 *
	 * @param SettingsRepository $settings Site settings.
	 * @param MetaRepository     $meta     Magnero SEO meta of posts.
	 * @param FocusStore         $focus    Focus keyphrases.
	 * @param PageDefaults|null  $defaults The defaults of single pages that optional modules know (the shop's own pages), the same object the head and the sitemaps ask; null for none.
	 * @param ContentSource|null $content  Makes the text of a post (rendered or saved, with its provenance); null for the saved text with its shortcodes removed.
	 * @param ContentLocale|null $locale   Gives the locale of the content of a post (the site locale, or the language of the post for a multilingual integration); null for the site locale.
	 * @param Provider|null      $custom   The reader of the mapped ACF fields, so that the title and the description are the ones the head prints; null is the provider over the installed ACF, which reads nothing while the mapping is off.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly MetaRepository $meta,
		private readonly FocusStore $focus,
		private readonly ?PageDefaults $defaults = null,
		private readonly ?ContentSource $content = null,
		private readonly ?ContentLocale $locale = null,
		?Provider $custom = null,
	) {
		$this->custom = $custom ?? Provider::wordpress();
	}

	/**
	 * The subject of a post.
	 *
	 * @param WP_Post $post The stored post.
	 */
	public function build( WP_Post $post ): Subject {
		$locale  = $this->locale_of( $post );
		$turkish = Fold::is_turkish( $locale );
		$head    = $this->head( $post, $locale );
		$focus   = $this->focus->get_exact( (int) $post->ID, $turkish );
		$reuse   = null !== $focus && null !== $focus->primary ? $this->focus->scan_sharing( (int) $post->ID, $focus, $turkish ) : null;
		$render  = null;
		$shape   = null;

		if ( null === $this->content ) {
			$facts = HtmlExtractor::extract( strip_shortcodes( (string) $post->post_content ) );
		} else {
			$output = $this->content->html( $post );
			$read   = HtmlExtractor::extract_with_structure( $output->html );
			$facts  = $read['facts'];
			$shape  = $read['structure'];
			$render = $output->provenance;
		}

		return new Subject(
			id: (int) $post->ID,
			post_type: (string) $post->post_type,
			locale: $locale,
			title: Text::from_html( (string) $post->post_title ),
			seo_title: $head['title'],
			description: $head['description'],
			slug: (string) $post->post_name,
			url: (string) ( ObjectFacts::post_url( $post ) ?? '' ),
			home_url: home_url(),
			noindex: $head['noindex'],
			content: $facts,
			focus: $focus,
			featured_alt: $this->featured_alt( $post ),
			reuse: null === $reuse ? null : $reuse['ids'],
			render: $render,
			structure: $shape,
			reuse_complete: null === $reuse ? null : $reuse['complete'],
		);
	}

	/**
	 * What the head output would print for a post, from the shared resolver: the document title, the meta description, whether
	 * the page asks not to be indexed, and the address it declares for itself (the canonical address or its own). The locale of the context is the locale of THIS post, the same one build() reads the
	 * subject in; a caller that has it already hands it over so that nobody asks twice.
	 *
	 * @param WP_Post     $post   The stored post.
	 * @param string|null $locale The locale of the content of the post when the caller knows it, null to find it.
	 * @return array{title: string, description: string, noindex: bool, declared_url: string|null}
	 */
	public function head( WP_Post $post, ?string $locale = null ): array {
		$settings = $this->settings->get();
		$common   = array(
			'site_title'  => Text::from_html( (string) get_bloginfo( 'name' ) ),
			'locale'      => $locale ?? $this->locale_of( $post ),
			'site_public' => (bool) get_option( 'blog_public' ),
		);

		$context    = ObjectContexts::singular( $post, $settings, $common, 1, '', null, false, null !== $this->defaults && $this->defaults->noindex( (int) $post->ID ), $this->custom );
		$resolution = ( new Resolver() )->resolve( $context, $settings, $this->meta->get( (int) $post->ID ), null );

		return array(
			'title'        => $resolution->title,
			'description'  => $resolution->description,
			'noindex'      => $resolution->noindex,
			'declared_url' => $resolution->url,
		);
	}

	/**
	 * The locale of the content of a post: the one the ContentLocale gives for it, the site locale without one.
	 *
	 * @param WP_Post $post The stored post.
	 */
	private function locale_of( WP_Post $post ): string {
		return null === $this->locale ? get_locale() : $this->locale->of( $post );
	}

	/**
	 * The alt text of the featured image of a post: null when it has none, '' when the image has no alt text.
	 *
	 * @param WP_Post $post The post.
	 */
	private function featured_alt( WP_Post $post ): ?string {
		$attachment = (int) get_post_thumbnail_id( $post );

		if ( $attachment < 1 ) {
			return null;
		}

		$alt = get_post_meta( $attachment, '_wp_attachment_image_alt', true );

		return is_string( $alt ) ? Text::plain( $alt ) : '';
	}
}
