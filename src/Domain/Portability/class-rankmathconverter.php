<?php
/**
 * Rank Math to Magnero SEO: the declarative mapping of a post and of a term.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * What the stored values of Rank Math convert to. Every key was read in the source of the local release (includes/frontend/paper/*.php for the robots,
 * includes/class-cmb2.php for the advanced robots, includes/replace-variables/*.php for the variables); another release may store something else, and
 * nothing here claims it does not. Terms use the same keys in term meta.
 *
 * FIELDS ("rank_math_*"):
 *  - title, description: texts with "%variables%"; canonical_url: an address;
 *  - robots: a LIST of the words index, noindex, nofollow, noarchive, noimageindex, nosnippet. An empty or invalid list is "use the defaults" (nothing
 *    imported). "noindex" in the list is noindex = true, "index" is an explicit index (noindex = false, which is a choice, not the default), and both
 *    together contradict each other: nothing is imported for noindex and the conflict is reported. "nofollow" is nofollow = true. The three other words
 *    are the robots_* switches. Any other word is reported;
 *  - advanced_robots: an array max-snippet, max-video-preview (a number as text, "-1" for no limit) and max-image-preview (none, standard, large);
 *    a value of false is "not set";
 *  - facebook_title, facebook_description, facebook_image (+ facebook_image_id) and twitter_title, twitter_description, twitter_image (+ _image_id):
 *    the social fields. While twitter_use_facebook is "on" the twitter fields are not in force in Rank Math (the twitter card uses the facebook values,
 *    as Magnero SEO's own fallback does), so they are not imported;
 *  - focus_keyword: a comma separated text, the first keyphrase is the focus keyphrase and the others are the additional ones; pillar_content "on" is the
 *    cornerstone mark;
 *  - breadcrumb_title, primary_category, rich_snippet and the schema rows are reported as not imported here (the schema rows are converted by the schema
 *    converter, only to the types of the advanced schema), seo_score and the link counters are the live state of the source and are not imported.
 *
 * VARIABLES ("%name%"): sitename, sep, title, term and name are converted to the variable of the same meaning; page ("<separator> Page 2 of 5"),
 * excerpt and excerpt_only (the excerpt, or a text the source builds from the body) are only converted when the caller accepts a different output;
 * seo_title and seo_description (the source's own result of this very field), a date, a category, a custom field and every other variable have no
 * equivalent: the field is not converted and the variable is named.
 */
final class RankMathConverter {

	private const P = 'rank_math_';

	/**
	 * The meta keys a reader looks up (post meta and term meta), exactly.
	 */
	public const KEYS = array(
		'rank_math_title',
		'rank_math_description',
		'rank_math_canonical_url',
		'rank_math_robots',
		'rank_math_advanced_robots',
		'rank_math_facebook_title',
		'rank_math_facebook_description',
		'rank_math_facebook_image',
		'rank_math_facebook_image_id',
		'rank_math_twitter_use_facebook',
		'rank_math_twitter_title',
		'rank_math_twitter_description',
		'rank_math_twitter_image',
		'rank_math_twitter_image_id',
		'rank_math_focus_keyword',
		'rank_math_pillar_content',
		'rank_math_breadcrumb_title',
		'rank_math_primary_category',
		'rank_math_rich_snippet',
		'rank_math_seo_score',
		'rank_math_internal_links_processed',
	);

	/**
	 * The dictionary of the variables.
	 */
	public static function tokens(): TokenMap {
		return new TokenMap(
			'/%([A-Za-z0-9_]+(?:\([^%()]*\))?)%/',
			array(
				'sitename'     => array( 'site_title', TokenMap::EXACT ),
				'sep'          => array( 'separator', TokenMap::EXACT ),
				'title'        => array( 'title', TokenMap::EXACT ),
				'term'         => array( 'term', TokenMap::EXACT ),
				'name'         => array( 'author', TokenMap::EXACT ),
				'page'         => array( 'page', TokenMap::SEMANTIC ),
				'excerpt'      => array( 'excerpt', TokenMap::SEMANTIC ),
				'excerpt_only' => array( 'excerpt', TokenMap::SEMANTIC ),
			)
		);
	}

	/**
	 * Converts the stored values of one post.
	 *
	 * @param SourceFacts    $facts   The values of the post (KEYS, and the derived keys "~rank_math_facebook_image" and "~rank_math_twitter_image").
	 * @param ConvertOptions $options The options of the conversion.
	 */
	public static function post( SourceFacts $facts, ConvertOptions $options ): Conversion {
		$draft = new Draft();

		if ( $options->wants( Provider::TARGET_SEO ) ) {
			self::seo( $draft, $facts, $options );
		}

		if ( $options->wants( Provider::TARGET_FOCUS ) ) {
			$key   = self::P . 'focus_keyword';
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

			$pillar = $facts->get( self::P . 'pillar_content' );

			if ( 'on' === $pillar ) {
				$draft->focus( 'cornerstone', true, self::P . 'pillar_content', $facts->state( self::P . 'pillar_content' ) );
			}
		}

		if ( $options->wants( Provider::TARGET_SCHEMA ) ) {
			SchemaConverter::rankmath( $draft, $facts );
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

			foreach ( array( self::P . 'focus_keyword', self::P . 'pillar_content' ) as $key ) {
				$value = $facts->get( $key );

				if ( $facts->has( $key ) && null !== $value && '' !== $value && 'off' !== $value ) {
					$draft->loss( Code::UNSUPPORTED_FIELD, '', Loss::safe( $key ) );
				}
			}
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

		Mapper::template( $draft, 'title', $facts, self::P . 'title', $tokens, $accept );
		Mapper::template( $draft, 'description', $facts, self::P . 'description', $tokens, $accept );
		Mapper::url( $draft, 'canonical', $facts, self::P . 'canonical_url' );

		self::robots( $draft, $facts );
		self::advanced_robots( $draft, $facts );

		Mapper::template( $draft, 'og_title', $facts, self::P . 'facebook_title', $tokens, $accept );
		Mapper::template( $draft, 'og_description', $facts, self::P . 'facebook_description', $tokens, $accept );
		Mapper::image( $draft, 'og_image', $facts, self::P . 'facebook_image', self::P . 'facebook_image_id', '~' . self::P . 'facebook_image' );

		if ( 'on' !== $facts->get( self::P . 'twitter_use_facebook' ) ) {
			Mapper::template( $draft, 'twitter_title', $facts, self::P . 'twitter_title', $tokens, $accept );
			Mapper::template( $draft, 'twitter_description', $facts, self::P . 'twitter_description', $tokens, $accept );
			Mapper::image( $draft, 'twitter_image', $facts, self::P . 'twitter_image', self::P . 'twitter_image_id', '~' . self::P . 'twitter_image' );
		}

		foreach ( array( self::P . 'breadcrumb_title', self::P . 'rich_snippet' ) as $key ) {
			$value = $facts->get( $key );

			if ( $facts->has( $key ) && null !== $value && '' !== $value ) {
				$draft->loss( Code::UNSUPPORTED_FIELD, '', Loss::safe( $key ) );
			}
		}

		$primary = $facts->get( self::P . 'primary_category' );

		if ( $facts->has( self::P . 'primary_category' ) && null !== $primary && '' !== $primary && 0 !== $primary && '0' !== $primary ) {
			$draft->loss( Code::PRIMARY_TERM, '', 'primary_category' );
		}

		foreach ( array( self::P . 'seo_score', self::P . 'internal_links_processed' ) as $key ) {
			$value = $facts->get( $key );

			if ( $facts->has( $key ) && null !== $value && '' !== $value && '0' !== $value ) {
				$draft->loss( str_contains( $key, 'links' ) ? Code::COUNTER_IGNORED : Code::SCORE_IGNORED, '', Loss::safe( $key ) );
			}
		}
	}

	/**
	 * The robots list.
	 *
	 * @param Draft       $draft The draft.
	 * @param SourceFacts $facts The values of the object.
	 */
	private static function robots( Draft $draft, SourceFacts $facts ): void {
		$key  = self::P . 'robots';
		$list = $facts->get( $key );

		if ( ! $facts->has( $key ) || null === $list || '' === $list || array() === $list ) {
			return;
		}

		if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
			$draft->loss( Code::INVALID_VALUE, 'noindex', 'robots' );

			return;
		}

		$words = array();

		foreach ( $list as $word ) {
			if ( ! is_string( $word ) ) {
				$draft->loss( Code::INVALID_VALUE, 'noindex', 'robots' );

				return;
			}

			$words[ $word ] = true;
		}

		$state = $facts->state( $key );

		if ( isset( $words['index'], $words['noindex'] ) ) {
			$draft->loss( Code::CONFLICTING_SOURCE, 'noindex', 'index_and_noindex' );
		} elseif ( isset( $words['noindex'] ) ) {
			$draft->field( 'noindex', true, $key, $state );
		} elseif ( isset( $words['index'] ) ) {
			$draft->field( 'noindex', false, $key, $state );
		}

		if ( isset( $words['nofollow'] ) ) {
			$draft->field( 'nofollow', true, $key, $state );
		}

		foreach ( array( 'noarchive', 'noimageindex', 'nosnippet' ) as $word ) {
			if ( isset( $words[ $word ] ) ) {
				Mapper::robots_on( $draft, 'robots_' . $word, $key, $state );
			}
		}

		foreach ( array_keys( $words ) as $word ) {
			if ( ! in_array( $word, array( 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' ), true ) ) {
				$draft->loss( Code::ADVANCED_ROBOTS, '', Loss::safe( (string) $word ) );
			}
		}
	}

	/**
	 * The advanced robots array.
	 *
	 * @param Draft       $draft The draft.
	 * @param SourceFacts $facts The values of the object.
	 */
	private static function advanced_robots( Draft $draft, SourceFacts $facts ): void {
		$key   = self::P . 'advanced_robots';
		$value = $facts->get( $key );

		if ( ! $facts->has( $key ) || null === $value || '' === $value || array() === $value ) {
			return;
		}

		if ( ! is_array( $value ) ) {
			$draft->loss( Code::INVALID_VALUE, '', 'advanced_robots' );

			return;
		}

		$state = $facts->state( $key );

		foreach ( $value as $name => $setting ) {
			match ( $name ) {
				'max-snippet' => Mapper::robots_number( $draft, 'robots_max_snippet', $setting, $key, $state ),
				'max-video-preview' => Mapper::robots_number( $draft, 'robots_max_video_preview', $setting, $key, $state ),
				'max-image-preview' => Mapper::robots_image_preview( $draft, $setting, $key, $state ),
				default => $draft->loss( Code::ADVANCED_ROBOTS, '', Loss::safe( (string) $name ) ),
			};
		}
	}
}
