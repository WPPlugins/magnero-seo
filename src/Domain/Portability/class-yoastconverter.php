<?php
/**
 * Yoast SEO to Magnero SEO: the declarative mapping of a post and of a term.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * What the stored values of Yoast SEO (free and Premium) convert to. Every key was read in the source of the local release (inc/class-wpseo-meta.php for
 * the post meta, inc/options/class-wpseo-taxonomy-meta.php for the term data, inc/class-wpseo-replace-vars.php for the variables); another release may
 * store something else, and nothing here claims it does not.
 *
 * POSTS ("_yoast_wpseo_*" post meta):
 *  - title, metadesc: texts with "%%variables%%" (title, description);
 *  - canonical: an address (canonical);
 *  - meta-robots-noindex: "0" the default (nothing imported), "1" noindex (noindex = true), "2" index (noindex = false, an explicit choice that is
 *    different from the default); anything else is refused. meta-robots-nofollow: "0" follow (the default, nothing imported), "1" nofollow;
 *  - meta-robots-adv: a comma list of noimageindex, noarchive, nosnippet (the robots_* switches); an item that is none of them is reported;
 *  - opengraph-title / -description / -image (+ -image-id) and twitter-title / -description / -image (+ -image-id): the social fields; an image stored
 *    only as an attachment ID is converted to the address of that attachment (reported) when it has one;
 *  - schema_page_type, schema_article_type: the choices of the structured data that Magnero SEO has words for (WebPage, AboutPage, ContactPage,
 *    CollectionPage, ProfilePage; Article, BlogPosting, NewsArticle, None) are imported, every other word is reported and not imported;
 *  - focuskw (the focus keyphrase), focuskeywords (Premium: a JSON text of {keyword, score}; the additional keyphrases) and is_cornerstone ("1", or the
 *    older "true"): the focus document (focus keyphrase, at most four additional ones, the cornerstone mark);
 *  - bctitle, redirect (Premium), keywordsynonyms, the primary category and the five scores (linkdex, content_score, inclusive_language_score,
 *    seo_title_score, meta_description_score): reported as not imported (no equivalent field, or live state of the analysis of the source).
 *
 * TERMS (the option "wpseo_taxonomy_meta", [taxonomy][term id][field]): wpseo_title, wpseo_desc, wpseo_canonical, wpseo_noindex ("default" nothing,
 * "index" noindex = false, "noindex" noindex = true; note that this is NOT the post sentinel), the social fields, and the same reports for the rest. A term has
 * no focus document in Magnero SEO, so its focus keyphrase and cornerstone mark are reported as not imported.
 *
 * VARIABLES ("%%name%%"): sitename, sep, title, term_title and name are converted to the variable of the same meaning; page, excerpt and excerpt_only
 * have a different output (page: "<separator> Page 2 of 5" and nothing on page 1; excerpt: the stored excerpt, or 156 characters of the body when there
 * is none) and are only converted when the caller accepts that (a note says so); every other variable (a date, a category, a custom field, a taxonomy, the
 * site description, a count) has no equivalent: the field is not converted and the variable is named. "sitename" is exact only when the site has no site
 * name of its own in the source (the reader says); otherwise it is converted as a close variable.
 */
final class YoastConverter {

	private const P = '_yoast_wpseo_';

	/**
	 * The post meta keys a reader looks up, exactly.
	 */
	public const POST_KEYS = array(
		'_yoast_wpseo_title',
		'_yoast_wpseo_metadesc',
		'_yoast_wpseo_canonical',
		'_yoast_wpseo_meta-robots-noindex',
		'_yoast_wpseo_meta-robots-nofollow',
		'_yoast_wpseo_meta-robots-adv',
		'_yoast_wpseo_opengraph-title',
		'_yoast_wpseo_opengraph-description',
		'_yoast_wpseo_opengraph-image',
		'_yoast_wpseo_opengraph-image-id',
		'_yoast_wpseo_twitter-title',
		'_yoast_wpseo_twitter-description',
		'_yoast_wpseo_twitter-image',
		'_yoast_wpseo_twitter-image-id',
		'_yoast_wpseo_schema_page_type',
		'_yoast_wpseo_schema_article_type',
		'_yoast_wpseo_focuskw',
		'_yoast_wpseo_focuskeywords',
		'_yoast_wpseo_is_cornerstone',
		'_yoast_wpseo_bctitle',
		'_yoast_wpseo_redirect',
		'_yoast_wpseo_keywordsynonyms',
		'_yoast_wpseo_primary_category',
		'_yoast_wpseo_linkdex',
		'_yoast_wpseo_content_score',
		'_yoast_wpseo_inclusive_language_score',
		'_yoast_wpseo_seo_title_score',
		'_yoast_wpseo_meta_description_score',
	);

	/**
	 * The fields of a term entry of the option, exactly.
	 */
	public const TERM_KEYS = array(
		'wpseo_title',
		'wpseo_desc',
		'wpseo_canonical',
		'wpseo_noindex',
		'wpseo_opengraph-title',
		'wpseo_opengraph-description',
		'wpseo_opengraph-image',
		'wpseo_opengraph-image-id',
		'wpseo_twitter-title',
		'wpseo_twitter-description',
		'wpseo_twitter-image',
		'wpseo_twitter-image-id',
		'wpseo_focuskw',
		'wpseo_focuskeywords',
		'wpseo_keywordsynonyms',
		'wpseo_is_cornerstone',
		'wpseo_bctitle',
		'wpseo_linkdex',
		'wpseo_content_score',
		'wpseo_inclusive_language_score',
	);

	/**
	 * The page types and article types of Yoast that Magnero SEO has a word for (the others have none).
	 */
	private const PAGE_TYPES    = array( 'WebPage', 'AboutPage', 'ContactPage', 'CollectionPage', 'ProfilePage' );
	private const ARTICLE_TYPES = array(
		'Article'     => 'Article',
		'BlogPosting' => 'BlogPosting',
		'NewsArticle' => 'NewsArticle',
		'None'        => 'none',
	);

	/**
	 * The dictionary of the variables.
	 *
	 * @param ConvertOptions $options The options of the conversion.
	 */
	public static function tokens( ConvertOptions $options ): TokenMap {
		return new TokenMap(
			'/%%([A-Za-z0-9_\-]+)%%/',
			array(
				'sitename'     => array( 'site_title', $options->site_name_overridden ? TokenMap::SEMANTIC : TokenMap::EXACT ),
				'sep'          => array( 'separator', TokenMap::EXACT ),
				'title'        => array( 'title', TokenMap::EXACT ),
				'term_title'   => array( 'term', TokenMap::EXACT ),
				'name'         => array( 'author', TokenMap::EXACT ),
				'page'         => array( 'page', TokenMap::SEMANTIC ),
				'excerpt'      => array( 'excerpt', TokenMap::SEMANTIC ),
				'excerpt_only' => array( 'excerpt', TokenMap::SEMANTIC ),
				'caption'      => array( 'excerpt', TokenMap::SEMANTIC ),
			)
		);
	}

	/**
	 * Converts the stored values of one post.
	 *
	 * @param SourceFacts    $facts   The values of the post (POST_KEYS, and the derived keys "~_yoast_wpseo_opengraph-image" and "~_yoast_wpseo_twitter-image").
	 * @param ConvertOptions $options The options of the conversion.
	 */
	public static function post( SourceFacts $facts, ConvertOptions $options ): Conversion {
		$draft  = new Draft();
		$tokens = self::tokens( $options );
		$accept = $options->accept_semantic;

		if ( $options->wants( Provider::TARGET_SEO ) ) {
			Mapper::template( $draft, 'title', $facts, self::P . 'title', $tokens, $accept );
			Mapper::template( $draft, 'description', $facts, self::P . 'metadesc', $tokens, $accept );
			Mapper::url( $draft, 'canonical', $facts, self::P . 'canonical' );

			self::post_robots( $draft, $facts );

			Mapper::template( $draft, 'og_title', $facts, self::P . 'opengraph-title', $tokens, $accept );
			Mapper::template( $draft, 'og_description', $facts, self::P . 'opengraph-description', $tokens, $accept );
			Mapper::image( $draft, 'og_image', $facts, self::P . 'opengraph-image', self::P . 'opengraph-image-id', '~' . self::P . 'opengraph-image' );
			Mapper::template( $draft, 'twitter_title', $facts, self::P . 'twitter-title', $tokens, $accept );
			Mapper::template( $draft, 'twitter_description', $facts, self::P . 'twitter-description', $tokens, $accept );
			Mapper::image( $draft, 'twitter_image', $facts, self::P . 'twitter-image', self::P . 'twitter-image-id', '~' . self::P . 'twitter-image' );

			self::schema_choice( $draft, 'schema_page', $facts, self::P . 'schema_page_type', array_combine( self::PAGE_TYPES, self::PAGE_TYPES ) );
			self::schema_choice( $draft, 'schema_article', $facts, self::P . 'schema_article_type', self::ARTICLE_TYPES );

			self::notes( $draft, $facts, array( self::P . 'bctitle', self::P . 'redirect', self::P . 'keywordsynonyms', self::P . 'primary_category' ) );
		}

		self::scores( $draft, $facts, array( self::P . 'linkdex', self::P . 'content_score', self::P . 'inclusive_language_score', self::P . 'seo_title_score', self::P . 'meta_description_score' ) );

		if ( $options->wants( Provider::TARGET_FOCUS ) ) {
			$primary = Mapper::focus_primary( $draft, $facts, self::P . 'focuskw' );

			self::extra_keyphrases( $draft, $facts, self::P . 'focuskeywords', $primary );
			self::cornerstone( $draft, $facts, self::P . 'is_cornerstone' );
		}

		return $draft->done();
	}

	/**
	 * Converts the stored values of one term (one entry of the option "wpseo_taxonomy_meta").
	 *
	 * @param SourceFacts    $facts   The values of the term (TERM_KEYS, and the derived keys "~wpseo_opengraph-image" and "~wpseo_twitter-image").
	 * @param ConvertOptions $options The options of the conversion.
	 */
	public static function term( SourceFacts $facts, ConvertOptions $options ): Conversion {
		$draft  = new Draft();
		$tokens = self::tokens( $options );
		$accept = $options->accept_semantic;

		if ( ! $options->wants( Provider::TARGET_SEO ) ) {
			return $draft->done();
		}

		Mapper::template( $draft, 'title', $facts, 'wpseo_title', $tokens, $accept );
		Mapper::template( $draft, 'description', $facts, 'wpseo_desc', $tokens, $accept );
		Mapper::url( $draft, 'canonical', $facts, 'wpseo_canonical' );

		$noindex = $facts->get( 'wpseo_noindex' );

		if ( $facts->has( 'wpseo_noindex' ) && null !== $noindex ) {
			match ( true ) {
				'noindex' === $noindex => $draft->field( 'noindex', true, 'wpseo_noindex', $facts->state( 'wpseo_noindex' ) ),
				'index' === $noindex => $draft->field( 'noindex', false, 'wpseo_noindex', $facts->state( 'wpseo_noindex' ) ),
				'default' === $noindex || '' === $noindex => false,
				default => $draft->loss( Code::INVALID_VALUE, 'noindex', 'wpseo_noindex' ),
			};
		}

		Mapper::template( $draft, 'og_title', $facts, 'wpseo_opengraph-title', $tokens, $accept );
		Mapper::template( $draft, 'og_description', $facts, 'wpseo_opengraph-description', $tokens, $accept );
		Mapper::image( $draft, 'og_image', $facts, 'wpseo_opengraph-image', 'wpseo_opengraph-image-id', '~wpseo_opengraph-image' );
		Mapper::template( $draft, 'twitter_title', $facts, 'wpseo_twitter-title', $tokens, $accept );
		Mapper::template( $draft, 'twitter_description', $facts, 'wpseo_twitter-description', $tokens, $accept );
		Mapper::image( $draft, 'twitter_image', $facts, 'wpseo_twitter-image', 'wpseo_twitter-image-id', '~wpseo_twitter-image' );

		self::notes( $draft, $facts, array( 'wpseo_bctitle', 'wpseo_keywordsynonyms', 'wpseo_focuskw', 'wpseo_focuskeywords' ) );

		if ( '1' === $facts->get( 'wpseo_is_cornerstone' ) || true === $facts->get( 'wpseo_is_cornerstone' ) ) {
			$draft->loss( Code::UNSUPPORTED_FIELD, '', 'term_cornerstone' );
		}

		self::scores( $draft, $facts, array( 'wpseo_linkdex', 'wpseo_content_score', 'wpseo_inclusive_language_score' ) );

		return $draft->done();
	}

	/**
	 * The robots choices of a post.
	 *
	 * @param Draft       $draft The draft.
	 * @param SourceFacts $facts The values of the post.
	 */
	private static function post_robots( Draft $draft, SourceFacts $facts ): void {
		$key   = self::P . 'meta-robots-noindex';
		$value = $facts->get( $key );

		if ( $facts->has( $key ) && null !== $value ) {
			match ( true ) {
				'1' === $value => $draft->field( 'noindex', true, $key, $facts->state( $key ) ),
				'2' === $value => $draft->field( 'noindex', false, $key, $facts->state( $key ) ),
				'0' === $value || '' === $value => false,
				default => $draft->loss( Code::INVALID_VALUE, 'noindex', 'meta-robots-noindex' ),
			};
		}

		$key   = self::P . 'meta-robots-nofollow';
		$value = $facts->get( $key );

		if ( $facts->has( $key ) && null !== $value ) {
			match ( true ) {
				'1' === $value => $draft->field( 'nofollow', true, $key, $facts->state( $key ) ),
				'0' === $value || '' === $value => false,
				default => $draft->loss( Code::INVALID_VALUE, 'nofollow', 'meta-robots-nofollow' ),
			};
		}

		$key   = self::P . 'meta-robots-adv';
		$value = $facts->get( $key );

		if ( ! $facts->has( $key ) || null === $value || '' === $value || '-' === $value ) {
			return;
		}

		if ( ! is_string( $value ) ) {
			$draft->loss( Code::INVALID_VALUE, '', 'meta-robots-adv' );

			return;
		}

		foreach ( explode( ',', $value ) as $directive ) {
			$directive = trim( $directive );

			match ( $directive ) {
				'noimageindex' => Mapper::robots_on( $draft, 'robots_noimageindex', $key, $facts->state( $key ) ),
				'noarchive' => Mapper::robots_on( $draft, 'robots_noarchive', $key, $facts->state( $key ) ),
				'nosnippet' => Mapper::robots_on( $draft, 'robots_nosnippet', $key, $facts->state( $key ) ),
				'' => null,
				default => $draft->loss( Code::ADVANCED_ROBOTS, '', Loss::safe( $directive ) ),
			};
		}
	}

	/**
	 * A choice of the structured data: exactly one of the words that Magnero SEO has, nothing guessed.
	 *
	 * @param Draft                 $draft  The draft.
	 * @param string                $field  The field of the SEO document.
	 * @param SourceFacts           $facts  The values of the post.
	 * @param string                $key    The exact key of the source value.
	 * @param array<string, string> $words  The words of the source that have an equivalent, by the word of the source.
	 */
	private static function schema_choice( Draft $draft, string $field, SourceFacts $facts, string $key, array $words ): void {
		$value = $facts->get( $key );

		if ( ! $facts->has( $key ) || null === $value || '' === $value ) {
			return;
		}

		if ( ! is_string( $value ) || ! isset( $words[ $value ] ) ) {
			$draft->loss( Code::SCHEMA_CHOICE, $field, Loss::safe( is_string( $value ) ? $value : 'type' ) );

			return;
		}

		$draft->field( $field, $words[ $value ], $key, $facts->state( $key ) );
	}

	/**
	 * The additional keyphrases of the Premium JSON text.
	 *
	 * @param Draft       $draft   The draft.
	 * @param SourceFacts $facts   The values of the post.
	 * @param string      $key     The exact key of the source value.
	 * @param string|null $primary The focus keyphrase already wanted.
	 */
	private static function extra_keyphrases( Draft $draft, SourceFacts $facts, string $key, ?string $primary ): void {
		$value = $facts->get( $key );

		if ( ! $facts->has( $key ) || null === $value || '' === $value || '[]' === $value ) {
			return;
		}

		$list = is_string( $value ) ? json_decode( $value, true, 4 ) : null;

		if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
			$draft->loss( Code::SOURCE_UNREADABLE, 'extra', 'focuskeywords' );

			return;
		}

		$phrases = array();

		foreach ( $list as $entry ) {
			if ( is_array( $entry ) && isset( $entry['keyword'] ) && is_string( $entry['keyword'] ) && '' !== trim( $entry['keyword'] ) ) {
				$phrases[] = $entry['keyword'];
			}
		}

		Mapper::focus_extra( $draft, $phrases, $key, $facts->state( $key ), $primary );
	}

	/**
	 * The cornerstone mark ("1", or the older "true"; "0", "false" and the empty text are the default and import nothing).
	 *
	 * @param Draft       $draft The draft.
	 * @param SourceFacts $facts The values of the post.
	 * @param string      $key   The exact key of the source value.
	 */
	private static function cornerstone( Draft $draft, SourceFacts $facts, string $key ): void {
		$value = $facts->get( $key );

		if ( ! $facts->has( $key ) || null === $value || '' === $value || '0' === $value || 'false' === $value || false === $value ) {
			return;
		}

		if ( '1' === $value || 'true' === $value || true === $value ) {
			$draft->focus( 'cornerstone', true, $key, $facts->state( $key ) );

			return;
		}

		$draft->loss( Code::INVALID_VALUE, 'cornerstone', 'is_cornerstone' );
	}

	/**
	 * Reports the source fields that have no equivalent, one note each, only when the source holds a value.
	 *
	 * @param Draft              $draft The draft.
	 * @param SourceFacts        $facts The values of the object.
	 * @param array<int, string> $keys  The keys.
	 *
	 * @phpstan-param list<string> $keys
	 */
	private static function notes( Draft $draft, SourceFacts $facts, array $keys ): void {
		foreach ( $keys as $key ) {
			$value = $facts->get( $key );

			if ( $facts->has( $key ) && null !== $value && '' !== $value && '[]' !== $value && 0 !== $value && '0' !== $value ) {
				$draft->loss( str_contains( $key, 'primary' ) ? Code::PRIMARY_TERM : Code::UNSUPPORTED_FIELD, '', Loss::safe( $key ) );
			}
		}
	}

	/**
	 * Reports the scores of the source once: they are live state of its own analysis.
	 *
	 * @param Draft              $draft The draft.
	 * @param SourceFacts        $facts The values of the object.
	 * @param array<int, string> $keys  The keys of the scores.
	 *
	 * @phpstan-param list<string> $keys
	 */
	private static function scores( Draft $draft, SourceFacts $facts, array $keys ): void {
		foreach ( $keys as $key ) {
			if ( $facts->has( $key ) && null !== $facts->get( $key ) && '' !== $facts->get( $key ) && '0' !== $facts->get( $key ) ) {
				$draft->loss( Code::SCORE_IGNORED, '', 'scores' );

				return;
			}
		}
	}
}
