<?php
/**
 * SEOPress to Magnero SEO: the declarative mapping of a post and of a term.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * What the stored values of SEOPress convert to. Every key was read in the source of the local release (inc/admin/metaboxes/admin-metaboxes.php and
 * admin-term-metaboxes.php for the keys, src/Tags/*.php for the variables); another release may store something else, and nothing here claims it does not.
 *
 * FIELDS ("_seopress_*", post meta and term meta):
 *  - titles_title, titles_desc: texts with "%%variables%%" (title, description); robots_canonical: an address (canonical);
 *  - robots_index, robots_follow, robots_imageindex, robots_snippet: the value "yes" means the directive is ON, so robots_index = "yes" is NOINDEX
 *    (noindex = true), robots_follow = "yes" is nofollow, robots_imageindex = "yes" is noimageindex and robots_snippet = "yes" is nosnippet; the source
 *    deletes the key when the directive is off, so a missing key says nothing (no explicit "index" exists in the source and none is invented). The key
 *    "robots_index" is never read as "index is true";
 *  - social_fb_title, social_fb_desc, social_fb_img (+ _img_attachment_id) and social_twitter_title, social_twitter_desc, social_twitter_img (+ _img_attachment_id):
 *    the social fields (an image stored only as an attachment ID is converted to its address when it has one);
 *  - analysis_target_kw (posts only): the target keywords as a comma separated text; the first is the focus keyphrase and the others are the additional ones;
 *  - robots_primary_cat, robots_breadcrumbs, robots_custom_modified_date, robots_freeze_modified_date, redirections_* of a post and analysis_data are reported
 *    as not imported (no equivalent field, or live state of the source); the redirect rules of the source are imported by the redirect import.
 *
 * VARIABLES ("%%name%%"): post_title (alias title), sitetitle (alias sitename), sep, term_title and post_author are converted to the variable of the same
 * meaning; page ("Page 2 of 5"), current_pagination (the page number only, nothing on page 1) and post_excerpt are only converted when the caller accepts a
 * different output; every other variable has no equivalent: the field is not converted and the variable is named.
 */
final class SeopressConverter {

	private const P = '_seopress_';

	/**
	 * The meta keys a reader looks up (post meta; term meta without the analysis key), exactly.
	 */
	public const KEYS = array(
		'_seopress_titles_title',
		'_seopress_titles_desc',
		'_seopress_robots_canonical',
		'_seopress_robots_index',
		'_seopress_robots_follow',
		'_seopress_robots_imageindex',
		'_seopress_robots_snippet',
		'_seopress_social_fb_title',
		'_seopress_social_fb_desc',
		'_seopress_social_fb_img',
		'_seopress_social_fb_img_attachment_id',
		'_seopress_social_twitter_title',
		'_seopress_social_twitter_desc',
		'_seopress_social_twitter_img',
		'_seopress_social_twitter_img_attachment_id',
		'_seopress_analysis_target_kw',
		'_seopress_analysis_data',
		'_seopress_robots_primary_cat',
		'_seopress_robots_breadcrumbs',
		'_seopress_robots_custom_modified_date',
		'_seopress_robots_freeze_modified_date',
		'_seopress_redirections_enabled',
		'_seopress_redirections_type',
		'_seopress_redirections_value',
		'_seopress_pro_rich_snippets_type',
		'_seopress_pro_rich_snippets_faq',
	);

	/**
	 * The dictionary of the variables.
	 */
	public static function tokens(): TokenMap {
		return new TokenMap(
			'/%%([A-Za-z0-9_\-]+)%%/',
			array(
				'post_title'         => array( 'title', TokenMap::EXACT ),
				'title'              => array( 'title', TokenMap::EXACT ),
				'sitetitle'          => array( 'site_title', TokenMap::EXACT ),
				'sitename'           => array( 'site_title', TokenMap::EXACT ),
				'sep'                => array( 'separator', TokenMap::EXACT ),
				'term_title'         => array( 'term', TokenMap::EXACT ),
				'post_author'        => array( 'author', TokenMap::EXACT ),
				'page'               => array( 'page', TokenMap::SEMANTIC ),
				'current_pagination' => array( 'page', TokenMap::SEMANTIC ),
				'post_excerpt'       => array( 'excerpt', TokenMap::SEMANTIC ),
			)
		);
	}

	/**
	 * Converts the stored values of one post.
	 *
	 * @param SourceFacts    $facts   The values of the post (KEYS, and the derived keys "~_seopress_social_fb_img" and "~_seopress_social_twitter_img").
	 * @param ConvertOptions $options The options of the conversion.
	 */
	public static function post( SourceFacts $facts, ConvertOptions $options ): Conversion {
		$draft = new Draft();

		if ( $options->wants( Provider::TARGET_SEO ) ) {
			self::seo( $draft, $facts, $options );
		}

		if ( $options->wants( Provider::TARGET_FOCUS ) ) {
			$key   = self::P . 'analysis_target_kw';
			$value = $facts->get( $key );

			if ( $facts->has( $key ) && is_string( $value ) && '' !== trim( $value ) ) {
				$parts   = array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), static fn ( string $part ): bool => '' !== $part ) );
				$primary = null;

				if ( array() !== $parts ) {
					$primary = Mapper::focus_primary( $draft, new SourceFacts( array( $key => $parts[0] ) ), $key );
				}

				Mapper::focus_extra( $draft, array_slice( $parts, 1 ), $key, $facts->state( $key ), $primary );
			} elseif ( $facts->has( $key ) && null !== $value && ! is_string( $value ) ) {
				$draft->loss( Code::INVALID_VALUE, 'primary', 'type:' . $facts->state( $key ) );
			}
		}

		if ( $options->wants( Provider::TARGET_SCHEMA ) ) {
			SchemaConverter::seopress( $draft, $facts );
		}

		return $draft->done();
	}

	/**
	 * Converts the stored values of one term.
	 *
	 * @param SourceFacts    $facts   The values of the term (KEYS, and the derived image keys).
	 * @param ConvertOptions $options The options of the conversion.
	 */
	public static function term( SourceFacts $facts, ConvertOptions $options ): Conversion {
		$draft = new Draft();

		if ( $options->wants( Provider::TARGET_SEO ) ) {
			self::seo( $draft, $facts, $options );
		}

		return $draft->done();
	}

	/**
	 * The fields of the SEO document that a post and a term share.
	 *
	 * @param Draft          $draft   The draft.
	 * @param SourceFacts    $facts   The values of the object.
	 * @param ConvertOptions $options The options of the conversion.
	 */
	private static function seo( Draft $draft, SourceFacts $facts, ConvertOptions $options ): void {
		$tokens = self::tokens();
		$accept = $options->accept_semantic;

		Mapper::template( $draft, 'title', $facts, self::P . 'titles_title', $tokens, $accept );
		Mapper::template( $draft, 'description', $facts, self::P . 'titles_desc', $tokens, $accept );
		Mapper::url( $draft, 'canonical', $facts, self::P . 'robots_canonical' );

		self::directive( $draft, $facts, 'robots_index', 'noindex' );
		self::directive( $draft, $facts, 'robots_follow', 'nofollow' );
		self::directive( $draft, $facts, 'robots_imageindex', 'robots_noimageindex' );
		self::directive( $draft, $facts, 'robots_snippet', 'robots_nosnippet' );

		Mapper::template( $draft, 'og_title', $facts, self::P . 'social_fb_title', $tokens, $accept );
		Mapper::template( $draft, 'og_description', $facts, self::P . 'social_fb_desc', $tokens, $accept );
		Mapper::image( $draft, 'og_image', $facts, self::P . 'social_fb_img', self::P . 'social_fb_img_attachment_id', '~' . self::P . 'social_fb_img' );
		Mapper::template( $draft, 'twitter_title', $facts, self::P . 'social_twitter_title', $tokens, $accept );
		Mapper::template( $draft, 'twitter_description', $facts, self::P . 'social_twitter_desc', $tokens, $accept );
		Mapper::image( $draft, 'twitter_image', $facts, self::P . 'social_twitter_img', self::P . 'social_twitter_img_attachment_id', '~' . self::P . 'social_twitter_img' );

		foreach ( array( 'robots_primary_cat', 'robots_breadcrumbs', 'robots_custom_modified_date', 'robots_freeze_modified_date', 'redirections_enabled', 'redirections_type', 'redirections_value' ) as $name ) {
			$value = $facts->get( self::P . $name );

			if ( $facts->has( self::P . $name ) && null !== $value && '' !== $value && '0' !== $value ) {
				$draft->loss( 'robots_primary_cat' === $name ? Code::PRIMARY_TERM : Code::UNSUPPORTED_FIELD, '', Loss::safe( self::P . $name ) );
			}
		}

		if ( $facts->has( self::P . 'analysis_data' ) && null !== $facts->get( self::P . 'analysis_data' ) && '' !== $facts->get( self::P . 'analysis_data' ) ) {
			$draft->loss( Code::SCORE_IGNORED, '', 'analysis_data' );
		}
	}

	/**
	 * A directive of the source: "yes" is ON (and the own field is set to true), nothing else says anything.
	 *
	 * @param Draft       $draft The draft.
	 * @param SourceFacts $facts The values of the object.
	 * @param string      $name  The name of the key without the prefix.
	 * @param string      $field The field of the SEO document the directive becomes.
	 */
	private static function directive( Draft $draft, SourceFacts $facts, string $name, string $field ): void {
		$key   = self::P . $name;
		$value = $facts->get( $key );

		if ( ! $facts->has( $key ) || null === $value || '' === $value ) {
			return;
		}

		if ( 'yes' !== $value ) {
			$draft->loss( Code::INVALID_VALUE, $field, Loss::safe( $name ) );

			return;
		}

		if ( str_starts_with( $field, 'robots_' ) ) {
			Mapper::robots_on( $draft, $field, $key, $facts->state( $key ) );

			return;
		}

		$draft->field( $field, true, $key, $facts->state( $key ) );
	}
}
