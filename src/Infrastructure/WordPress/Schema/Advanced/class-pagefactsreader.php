<?php
/**
 * Reads the public facts of a page for the advanced schema.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Resolution;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PageFacts;
use MagneroSEO\Domain\Schema\ArticleDates;
use MagneroSEO\Domain\Schema\GraphBuilder;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Provider;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\Schema\SiteOwner;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use WP_Post;
use WP_Term;

/**
 * Builds the PageFacts of a page, from the objects WordPress already has and from nothing else: no query of its own beyond the cached reads of the post
 * (its terms through get_the_terms(), which fills the term cache once, and the address of its featured image). It never writes and keeps nothing
 * between two calls.
 *
 *  - for_context(): the page the head output is printing (a first-page singular context only: entries and templates belong to posts). The address, the
 *    title, the excerpt and the stored dates are those the shared context and resolution already hold, so no canonical, title or date is computed a
 *    second time. The identifier of the owner node is the one the head output built.
 *  - for_post(): the same facts for one post by its ID, for the editor, the preview and the tools (the address is its permalink and the owner is read from
 *    the settings). It says whether the post is public at all; a post that is not public has no excerpt in the facts and prints nothing on the site.
 *
 * The terms are read with ONE bounded query (wp_get_object_terms over all the taxonomies of the post type, ordered by term ID, with a limit of
 * Limits::TERMS_READ plus one and no term meta), so a post with thousands of terms never has them all loaded. When the limit plus one comes back the list is
 * cut to Limits::TERMS_READ and the facts say that the terms are not complete (PageFacts::$terms_complete): a condition on a term is then judged only by the
 * terms that were read, and a template that cannot be judged because of that is reported and never applied. A read that fails counts as incomplete.
 *
 * The variables of the registered ACF mappings (see Variables) are declared in the facts only while the mapping is switched on, and only for the mappings whose
 * scope holds the post type. Their plain text values are those of the typed reader: for_context() takes them from the context of the request, which the very same
 * reader filled for the title and the description (so the schema and the head can never disagree about a field), and for_post() asks the reader for a public post
 * and gives none for a post that is not public. A declared variable without a value has none on the page, which the template reports and never replaces.
 */
final class PageFactsReader {

	/**
	 * Creates the reader.
	 *
	 * @param SettingsRepository $settings The site settings (the identity of the site, for the owner node of the graph; the switch and the mappings of the ACF variables).
	 * @param Provider|null      $custom   The reader of the mapped ACF fields for a post that is asked for by its ID (the editor, the preview, the tools), null for none.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly ?Provider $custom = null,
	) {
	}

	/**
	 * The facts of the page of the request, or null for a page that is not the first page of a singular post.
	 *
	 * @param Context     $context    The context of the request.
	 * @param Resolution  $resolution The shared resolution of the same request.
	 * @param string|null $owner_id   The identifier of the owner node the graph is built with, null when there is none.
	 */
	public function for_context( Context $context, Resolution $resolution, ?string $owner_id ): ?PageFacts {
		if ( Context::SINGULAR !== $context->type || $context->object_id < 1 || 1 !== $context->page || null === $resolution->url ) {
			return null;
		}

		$post = get_post( $context->object_id );

		if ( ! $post instanceof WP_Post || (int) $post->ID !== $context->object_id ) {
			return null;
		}

		$terms  = $this->terms( $post );
		$custom = self::declared( $this->settings->get(), (string) $post->post_type, $context->is_restricted() ? array() : $context->custom );

		return new PageFacts(
			$context->object_id,
			(string) $post->post_type,
			$terms['terms'],
			$resolution->url,
			$context->title,
			$context->excerpt,
			$this->image( $context->featured_image_id ),
			$context->published_at,
			$context->modified_at,
			$context->site_title,
			GraphBuilder::page_id( $resolution->url ),
			$owner_id,
			$terms['complete'],
			$custom['tokens'],
			$custom['values']
		);
	}

	/**
	 * The facts of one post, with whether the post is public, or null when the post does not exist or has no usable address.
	 *
	 * @param int $post_id The post ID.
	 * @return array{facts: PageFacts, public: bool, owner: array<string, mixed>|null}|null The facts, whether the post is public and the candidate owner node of the site (null when the site has no explicit owner), for a preview that builds a graph around the entries.
	 */
	public function for_post( int $post_id ): ?array {
		$post = $post_id < 1 ? null : get_post( $post_id );

		if ( ! $post instanceof WP_Post || 'attachment' === $post->post_type ) {
			return null;
		}

		$link = get_permalink( $post );
		$url  = is_string( $link ) ? Url::sanitize( $link ) : null;

		if ( null === $url ) {
			return null;
		}

		$public = ! ObjectFacts::visibility( $post )['restricted'];
		$dates  = ArticleDates::from_stored( $post->post_date_gmt, $post->post_modified_gmt );
		$owner  = SiteOwner::entity( $this->settings->get(), home_url( '/' ) );
		$terms  = $this->terms( $post );
		$site   = $this->settings->get();
		$custom = self::declared( $site, (string) $post->post_type, $public && null !== $this->custom ? $this->custom->values( $site, (int) $post->ID, (string) $post->post_type ) : array() );

		return array(
			'owner'  => null === $owner ? null : $owner->node(),
			'facts'  => new PageFacts(
				(int) $post->ID,
				(string) $post->post_type,
				$terms['terms'],
				$url,
				Text::from_html( get_the_title( $post ) ),
				$public ? Text::from_html( (string) $post->post_excerpt ) : '',
				$this->image( (int) get_post_thumbnail_id( $post ) ),
				$dates['published'],
				$dates['modified'],
				Text::from_html( (string) get_bloginfo( 'name' ) ),
				GraphBuilder::page_id( $url ),
				null === $owner ? null : $owner->id(),
				$terms['complete'],
				$custom['tokens'],
				$custom['values']
			),
			'public' => $public,
		);
	}

	/**
	 * The variables the page declares and the values of those: the names of the mappings of the post type while the mapping is on, and of the given values only the
	 * plain texts of those names (a value that nobody declared is dropped).
	 *
	 * @param Settings              $settings The site settings.
	 * @param string                $type     The post type of the page.
	 * @param array<string, string> $given    The values the typed reader returned for this page, empty for none.
	 * @return array{tokens: list<string>, values: array<string, string>}
	 */
	private static function declared( Settings $settings, string $type, array $given ): array {
		$tokens = $settings->acf_enabled() ? $settings->acf_tokens( $type ) : array();
		$values = array();

		foreach ( $tokens as $name ) {
			if ( isset( $given[ $name ] ) && is_string( $given[ $name ] ) ) {
				$values[ $name ] = $given[ $name ];
			}
		}

		return array(
			'tokens' => $tokens,
			'values' => $values,
		);
	}

	/**
	 * The terms of a post: taxonomy and term ID, at most Limits::TERMS_READ, the lowest term IDs first, and whether that is every term the post has.
	 *
	 * One query over every taxonomy of the post type with a limit of one more than the bound, so that an overflow is seen without loading the rest; term
	 * meta is not loaded. A failed read gives no terms and says they are not complete.
	 *
	 * @param WP_Post $post The post.
	 * @return array{terms: list<array{0: string, 1: int}>, complete: bool}
	 */
	private function terms( WP_Post $post ): array {
		$taxonomies = array_values( array_map( 'strval', get_object_taxonomies( $post->post_type, 'names' ) ) );

		if ( array() === $taxonomies ) {
			return array(
				'terms'    => array(),
				'complete' => true,
			);
		}

		$found = wp_get_object_terms(
			$post->ID,
			$taxonomies,
			array(
				'fields'                 => 'all',
				'orderby'                => 'term_id',
				'order'                  => 'ASC',
				'number'                 => Limits::TERMS_READ + 1,
				'update_term_meta_cache' => false,
			)
		);

		if ( ! is_array( $found ) ) {
			return array(
				'terms'    => array(),
				'complete' => false,
			);
		}

		$pairs = array();

		foreach ( $found as $term ) {
			if ( $term instanceof WP_Term ) {
				$pairs[] = array( (string) $term->taxonomy, (int) $term->term_id );
			}
		}

		return array(
			'terms'    => array_slice( $pairs, 0, Limits::TERMS_READ ),
			'complete' => count( $pairs ) <= Limits::TERMS_READ,
		);
	}

	/**
	 * The address of a featured image, an empty string when there is none or it is not an image.
	 *
	 * @param int $attachment_id The attachment ID, zero for none.
	 */
	private function image( int $attachment_id ): string {
		if ( $attachment_id < 1 ) {
			return '';
		}

		$url = wp_get_attachment_image_url( $attachment_id, 'full' );

		return is_string( $url ) ? $url : '';
	}
}
