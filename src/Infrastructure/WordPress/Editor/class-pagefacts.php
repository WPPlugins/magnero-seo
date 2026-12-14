<?php
/**
 * The facts of the site and of the post that the preview in the sidebar of the block editor is made from.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Editor;

use MagneroSEO\Domain\TemplateEngine;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Modules\Registry;
use WP_Post;

/**
 * What the sidebar needs to show a search result and a share card the way the site would resolve them, as plain data: nothing here is a stored SEO field and nothing is written.
 *
 *  - site: the name, the host and the address of the site, whether the site may be indexed at all ("indexable", the read every context of the product is made with) and, only while it may not and only for a person who
 *    can manage options, the address of Settings → Reading ("reading_url"), the separator, the names of the template tokens, the names of the variables of the ACF mappings whose scope holds the type of THIS post (names only, never a field value), and the templates that apply to an empty field (the own template of the post
 *    type, else the global one: the same order as the resolver). The sidebar substitutes the tokens in the browser, with the same rules as TemplateEngine, only to draw a preview and count
 *    characters; the resolved text is never stored and never sent back. The saved value is always the raw template.
 *  - page: the title, the summary the description falls back to (the excerpt, or, when the settings say so, the start of the body, as ObjectContexts::post_summary() makes it, from the SAVED
 *    post: an excerpt the person is typing is read by the sidebar from the editor), the public name of the author (never an e-mail address), and whether the post is public.
 *  - modules: for the four modules whose output the sidebar describes, whether they are switched on and whether they are running in this request (the module registry's own answer), so the
 *    sidebar can say that what is saved is not printed while a module is off.
 *
 * Reading only: no network, no write, no query beyond what WordPress holds for the post.
 */
final class PageFacts {

	/**
	 * Most characters of the body that are looked at when the summary is made from it (the same bound as the head's).
	 */
	private const BODY_SAMPLE = 10000;

	/**
	 * Creates the reader.
	 *
	 * @param SettingsRepository $settings The site settings.
	 * @param Registry           $modules  The module registry of this request.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly Registry $modules,
	) {
	}

	/**
	 * The facts of the site and of a post.
	 *
	 * @param WP_Post $post The post.
	 * @return array{site: array<string, mixed>, page: array<string, mixed>, modules: array<string, array{enabled: bool, active: bool}>}
	 */
	public function read( WP_Post $post ): array {
		// The one fact the head output, the sitemaps and the analysis all ask first: whether WordPress lets the site be indexed (the "blog_public" option, "Discourage search engines" in Settings → Reading,
		// and whatever filters it, such as a host's environment). Every context of the product is made with this same read (ObjectContexts "site_public"); a site that is not public makes every page noindex
		// and nofollow and writes no canonical address and no structured data, whatever a page chose.
		$indexable = (bool) get_option( 'blog_public' );

		$settings = $this->settings->get();
		$type     = (string) $post->post_type;
		$home     = home_url( '/' );
		$host     = wp_parse_url( $home, PHP_URL_HOST );
		$name     = Text::from_html( (string) get_bloginfo( 'name' ) );
		$summary  = Text::from_html( (string) $post->post_excerpt );

		if ( '' === $summary && $settings->description_from_content() ) {
			$body    = mb_substr( (string) $post->post_content, 0, self::BODY_SAMPLE, 'UTF-8' );
			$summary = Text::from_html( strip_shortcodes( excerpt_remove_blocks( $body ) ) );
		}

		$status = (string) get_post_status( $post );

		return array(
			'site'    => array(
				'name'                     => '' === $name && is_string( $host ) ? $host : $name,
				'host'                     => is_string( $host ) ? $host : '',
				'origin'                   => $home,
				'separator'                => $settings->separator(),
				'tokens'                   => TemplateEngine::TOKENS,
				'variables'                => $settings->acf_tokens( $type ),
				'description_from_content' => $settings->description_from_content(),
				'indexable'                => $indexable,
				// Where the person who may change it can open the setting; empty for anybody else (the sidebar only tells them).
				'reading_url'              => ! $indexable && current_user_can( 'manage_options' ) ? admin_url( 'options-reading.php' ) : '',
				'defaults'                 => array(
					'title'       => self::first( $settings->post_type_template( $type, 'title' ), $settings->title_template() ),
					'description' => self::first( $settings->post_type_template( $type, 'description' ), $settings->description_template() ),
				),
			),
			'page'    => array(
				'title'   => Text::from_html( (string) $post->post_title ),
				'summary' => Text::truncate( $summary, ObjectContexts::SUMMARY_LENGTH ),
				'author'  => ObjectFacts::public_author_name( (int) $post->post_author ),
				'status'  => $status,
				'public'  => 'publish' === $status && '' === (string) $post->post_password,
			),
			'modules' => $this->modules(),
		);
	}

	/**
	 * Whether the four modules the sidebar describes are on and running.
	 *
	 * @return array<string, array{enabled: bool, active: bool}>
	 */
	private function modules(): array {
		$status = $this->modules->status();
		$out    = array();

		foreach ( array( 'metadata', 'social', 'schema', 'technical' ) as $id ) {
			$out[ $id ] = array(
				'enabled' => true === ( $status[ $id ]['enabled'] ?? false ),
				'active'  => true === ( $status[ $id ]['active'] ?? false ),
			);
		}

		return $out;
	}

	/**
	 * The first of the templates that is not empty, or an empty text.
	 *
	 * @param string ...$templates The templates in order of precedence.
	 */
	private static function first( string ...$templates ): string {
		foreach ( $templates as $template ) {
			if ( '' !== $template ) {
				return $template;
			}
		}

		return '';
	}
}
