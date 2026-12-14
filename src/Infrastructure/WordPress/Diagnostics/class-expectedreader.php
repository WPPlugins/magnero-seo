<?php
/**
 * Reads what the product decided about one public object, to compare a served page with.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use MagneroSEO\Domain\Diagnostics\Expected;
use MagneroSEO\Domain\Indexing;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Resolver;
use MagneroSEO\Domain\Sitemap\Eligibility;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Provider;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use WP_Post;

/**
 * The typed expectation of a public post (Expected), made from the SAME pieces the head, the structured data and the sitemap use, never from a page that was served: the shared
 * resolver (title, canonical, noindex, nofollow, from the context that ObjectContexts builds for the post itself, with the stored SEO document of the post and the defaults of
 * the optional modules), the indexing decision and the sitemap eligibility (the one seam between that decision and the sitemap), and the switches of the settings (is the structured
 * data on, does the product serve a sitemap). Nothing is rendered, nothing is requested and nothing is written.
 *
 * Only a trusted object is described: a published, password free post of a type the product manages, with an address of its own. For anything else the answer is null and the
 * caller observes nothing (a draft, a private page or a type of another plugin is never requested). The expectation reads the object NOW, so a change since the plan was made
 * is seen by the very next call.
 */
final class ExpectedReader {

	/**
	 * The reader of the mapped ACF fields.
	 *
	 * @var Provider
	 */
	private Provider $custom;

	/**
	 * Creates the reader.
	 *
	 * @param SettingsRepository $settings  Site settings.
	 * @param MetaRepository     $post_meta The stored SEO document of a post.
	 * @param ObjectSupport      $support   The post types the product manages.
	 * @param PluginInspector    $inspector Facts about other SEO plugins (whether the product owns the front end).
	 * @param PageDefaults|null  $defaults  The defaults of single pages that optional modules know (the same object the head and the sitemaps ask), null for none.
	 * @param Provider|null      $custom    The reader of the mapped ACF fields, so that the expected title is the one the head prints; null is the provider over the installed ACF, which reads nothing while the mapping is off.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly MetaRepository $post_meta,
		private readonly ObjectSupport $support,
		private readonly PluginInspector $inspector,
		private readonly ?PageDefaults $defaults = null,
		?Provider $custom = null,
	) {
		$this->custom = $custom ?? Provider::wordpress();
	}

	/**
	 * Whether a post is a public object the diagnostics may request: published, no password, a type the product manages, an address of its own.
	 *
	 * @param WP_Post $post The post.
	 */
	public function observable( WP_Post $post ): bool {
		return ! ObjectFacts::visibility( $post )['restricted'] && $this->support->supports_post_type( (string) $post->post_type ) && null !== ObjectFacts::post_url( $post );
	}

	/**
	 * What the product decided about a post, null when the post is not an observable object.
	 *
	 * @param WP_Post $post The post.
	 */
	public function read( WP_Post $post ): ?Expected {
		if ( ! $this->observable( $post ) ) {
			return null;
		}

		$url = ObjectFacts::post_url( $post );

		if ( null === $url ) {
			return null;
		}

		$settings = $this->settings->get();
		$id       = (int) $post->ID;
		$public   = (bool) get_option( 'blog_public' );
		$common   = array(
			'site_title'  => Text::from_html( (string) get_bloginfo( 'name' ) ),
			'locale'      => get_locale(),
			'site_public' => $public,
		);

		$context    = ObjectContexts::singular( $post, $settings, $common, 1, '', null, false, null !== $this->defaults && $this->defaults->noindex( $id ), $this->custom );
		$meta       = $this->post_meta->get( $id );
		$resolution = ( new Resolver() )->resolve( $context, $settings, $meta, null );
		$owned      = $this->inspector->owns_frontend();
		$home       = home_url( '/' );
		$scheme     = strtolower( (string) wp_parse_url( $home, PHP_URL_SCHEME ) );
		$sitemap    = null;

		if ( $settings->sitemap_enabled() && $public && $owned ) {
			$decision = Indexing::decide( $context, $settings, $meta );
			$entry    = Eligibility::accept( $id, $decision, $home, true, in_array( $id, array_map( 'intval', $settings->sitemap_excluded_posts() ), true ) );
			$sitemap  = $entry instanceof Entry;
		}

		return new Expected(
			$url,
			$resolution->title,
			$resolution->canonical_url(),
			$resolution->noindex,
			$resolution->nofollow,
			$settings->schema_enabled() && $public && $owned && ! $resolution->noindex,
			$sitemap,
			'https' === $scheme
		);
	}
}
