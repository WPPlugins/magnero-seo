<?php
/**
 * All in One SEO to Magnero SEO: the declarative mapping of a post and of a term.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * What the stored values of All in One SEO convert to. Every column was read in the schema of the local release (app/Common/Db/Schema.php,
 * app/Pro/Db/Schema.php), the variables in app/Common/Utils/Tags.php and the keyword columns in app/Common/Models/Post.php; another release may store
 * something else, and nothing here claims it does not.
 *
 * WHICH SOURCE DECIDES. The table row of the object ("aioseo_posts" or "aioseo_terms", the fact "~has_row") is the ONE authority when it exists. A column
 * that is NULL in the row is no value: it is never filled from the older post meta copy of the source, whatever that copy holds. A copy that disagrees
 * with the row (the six text fields it mirrors) is reported (Code::MIRROR_IGNORED) and the row wins. Only when the object has NO row at all, and the copy is
 * of a format this build recognises, the copy is read (Code::MIRROR_USED): the six texts "_aioseo_title", "_aioseo_description", "_aioseo_og_title",
 * "_aioseo_og_description", "_aioseo_twitter_title", "_aioseo_twitter_description", and, for the older version 3 of the plugin, "_aioseop_title",
 * "_aioseop_description", "_aioseop_custom_link" (the address), "_aioseop_noindex" and "_aioseop_nofollow" ("on" means the directive is on). The keyword
 * columns follow the version of the row itself: "focus_keyword" and "additional_keywords" (a list of {word, score}) are the current format, and a row
 * that only has the older "keyphrases" JSON ({focus: {keyphrase}, additional: [{keyphrase}]}) is read from it (Code::LEGACY_FORMAT), which is the one
 * documented step of the source from its own older version of the same row.
 *
 * COLUMNS (row columns are the facts "row.<column>"):
 *  - title, description: texts with "#variables"; canonical_url: an address;
 *  - robots_default: when true the object uses the defaults of its post type and the other robots columns are NOT in force, so none of them is imported
 *    (reported); when false the object has its own robots choice: robots_noindex and robots_nofollow are imported as given (true is noindex / nofollow,
 *    false is an explicit index / follow), robots_noarchive, robots_nosnippet, robots_noimageindex and robots_notranslate when true, and
 *    robots_max_snippet, robots_max_videopreview and robots_max_imagepreview only when they differ from the source's defaults (-1, -1 and "large");
 *  - og_title, og_description and twitter_title, twitter_description: texts; og_image_custom_url / twitter_image_custom_url: the address of an image when the
 *    image type is "custom_image" (every other image type is computed by the source at output time and has no stored address: reported); while
 *    twitter_use_og is true the twitter fields are not in force and are not imported;
 *  - pillar_content (true): the cornerstone mark; keywords (the meta keywords), schema_type, schema, priority, frequency, robots_noodp, seo_score, the page
 *    analysis and the other columns are reported as not imported; the typed schema is converted by the schema converter only.
 *
 * VARIABLES ("#name"): post_title, site_title (alias blog_title), separator_sa and author_name are converted to the variable of the same meaning (and, for
 * a term, taxonomy_title: the title of the term archive); page_number, post_excerpt and post_excerpt_only have a different output and are only converted
 * when the caller accepts that; every other tag has no equivalent: the field is not converted and the tag is named. A "#" followed by a lower case word
 * is read as a tag; a text that has such a word without being a tag is therefore refused, never imported as a literal.
 */
final class AioseoConverter {

	/**
	 * The columns a reader looks up in the post table, exactly (only those that exist in the table of the site are selected).
	 */
	public const POST_COLUMNS = array(
		'post_id',
		'title',
		'description',
		'keywords',
		'keyphrases',
		'focus_keyword',
		'additional_keywords',
		'canonical_url',
		'og_title',
		'og_description',
		'og_image_type',
		'og_image_custom_url',
		'twitter_use_og',
		'twitter_image_type',
		'twitter_image_custom_url',
		'twitter_title',
		'twitter_description',
		'pillar_content',
		'robots_default',
		'robots_noindex',
		'robots_noarchive',
		'robots_nosnippet',
		'robots_nofollow',
		'robots_noimageindex',
		'robots_noodp',
		'robots_notranslate',
		'robots_max_snippet',
		'robots_max_videopreview',
		'robots_max_imagepreview',
		'priority',
		'frequency',
		'schema_type',
		'schema',
		'seo_score',
	);

	/**
	 * The columns a reader looks up in the term table, exactly.
	 */
	public const TERM_COLUMNS = array(
		'term_id',
		'title',
		'description',
		'keywords',
		'canonical_url',
		'og_title',
		'og_description',
		'og_image_type',
		'og_image_custom_url',
		'twitter_use_og',
		'twitter_image_type',
		'twitter_image_custom_url',
		'twitter_title',
		'twitter_description',
		'pillar_content',
		'robots_default',
		'robots_noindex',
		'robots_noarchive',
		'robots_nosnippet',
		'robots_nofollow',
		'robots_noimageindex',
		'robots_noodp',
		'robots_notranslate',
		'robots_max_snippet',
		'robots_max_videopreview',
		'robots_max_imagepreview',
		'priority',
		'frequency',
		'focus_keyword',
	);

	/**
	 * The meta keys of the copy of the source, exactly.
	 */
	public const MIRROR_KEYS = array(
		'_aioseo_title',
		'_aioseo_description',
		'_aioseo_og_title',
		'_aioseo_og_description',
		'_aioseo_twitter_title',
		'_aioseo_twitter_description',
		'_aioseo_keywords',
		'_aioseop_title',
		'_aioseop_description',
		'_aioseop_custom_link',
		'_aioseop_noindex',
		'_aioseop_nofollow',
	);

	/**
	 * The text fields the copy mirrors: the field of Magnero SEO, the column of the row and the key of the copy.
	 */
	private const TEXTS = array(
		array( 'title', 'row.title', '_aioseo_title' ),
		array( 'description', 'row.description', '_aioseo_description' ),
		array( 'og_title', 'row.og_title', '_aioseo_og_title' ),
		array( 'og_description', 'row.og_description', '_aioseo_og_description' ),
		array( 'twitter_title', 'row.twitter_title', '_aioseo_twitter_title' ),
		array( 'twitter_description', 'row.twitter_description', '_aioseo_twitter_description' ),
	);

	/**
	 * The dictionary of the tags.
	 *
	 * @param bool $term Whether the text is for a term (then "taxonomy_title" is the term archive title).
	 */
	public static function tokens( bool $term ): TokenMap {
		$rules = array(
			'post_title'        => array( 'title', TokenMap::EXACT ),
			'site_title'        => array( 'site_title', TokenMap::EXACT ),
			'blog_title'        => array( 'site_title', TokenMap::EXACT ),
			'separator_sa'      => array( 'separator', TokenMap::EXACT ),
			'author_name'       => array( 'author', TokenMap::EXACT ),
			'page_number'       => array( 'page', TokenMap::SEMANTIC ),
			'post_excerpt'      => array( 'excerpt', TokenMap::SEMANTIC ),
			'post_excerpt_only' => array( 'excerpt', TokenMap::SEMANTIC ),
		);

		if ( $term ) {
			$rules['taxonomy_title'] = array( 'term', TokenMap::EXACT );
		}

		return new TokenMap( '/#([a-z][a-z0-9_\-]*)/', $rules );
	}

	/**
	 * Converts the stored values of one post.
	 *
	 * @param SourceFacts    $facts   The values of the post: "~has_row", "row.<column>" and the keys of the copy (POST_COLUMNS, MIRROR_KEYS, and the derived keys "~row.og_image" and "~row.twitter_image" when needed).
	 * @param ConvertOptions $options The options of the conversion.
	 */
	public static function post( SourceFacts $facts, ConvertOptions $options ): Conversion {
		$draft = new Draft();

		if ( true === $facts->get( '~has_row' ) ) {
			if ( $options->wants( Provider::TARGET_SEO ) ) {
				self::row_seo( $draft, $facts, $options, false );
			}

			if ( $options->wants( Provider::TARGET_FOCUS ) ) {
				self::row_focus( $draft, $facts, true );
			}

			if ( $options->wants( Provider::TARGET_SCHEMA ) ) {
				SchemaConverter::aioseo( $draft, $facts );
			}
		} elseif ( $options->wants( Provider::TARGET_SEO ) ) {
			self::mirror_seo( $draft, $facts, $options, false );
		}

		return $draft->done();
	}

	/**
	 * Converts the stored values of one term.
	 *
	 * @param SourceFacts    $facts   The values of the term (as for a post, from the term table and the term meta).
	 * @param ConvertOptions $options The options of the conversion.
	 */
	public static function term( SourceFacts $facts, ConvertOptions $options ): Conversion {
		$draft = new Draft();

		if ( ! $options->wants( Provider::TARGET_SEO ) ) {
			return $draft->done();
		}

		if ( true === $facts->get( '~has_row' ) ) {
			self::row_seo( $draft, $facts, $options, true );
		} else {
			self::mirror_seo( $draft, $facts, $options, true );
		}

		return $draft->done();
	}

	/**
	 * The SEO fields of an object that has a table row: the row decides, the copy is only compared.
	 *
	 * @param Draft          $draft   The draft.
	 * @param SourceFacts    $facts   The values of the object.
	 * @param ConvertOptions $options The options of the conversion.
	 * @param bool           $term    Whether the object is a term.
	 */
	private static function row_seo( Draft $draft, SourceFacts $facts, ConvertOptions $options, bool $term ): void {
		$tokens = self::tokens( $term );
		$accept = $options->accept_semantic;

		Mapper::template( $draft, 'title', $facts, 'row.title', $tokens, $accept );
		Mapper::template( $draft, 'description', $facts, 'row.description', $tokens, $accept );
		Mapper::url( $draft, 'canonical', $facts, 'row.canonical_url' );

		self::robots( $draft, $facts );

		Mapper::template( $draft, 'og_title', $facts, 'row.og_title', $tokens, $accept );
		Mapper::template( $draft, 'og_description', $facts, 'row.og_description', $tokens, $accept );
		self::image( $draft, $facts, 'og_image', 'row.og_image_type', 'row.og_image_custom_url' );

		if ( true !== self::flag( $facts->get( 'row.twitter_use_og' ) ) ) {
			Mapper::template( $draft, 'twitter_title', $facts, 'row.twitter_title', $tokens, $accept );
			Mapper::template( $draft, 'twitter_description', $facts, 'row.twitter_description', $tokens, $accept );
			self::image( $draft, $facts, 'twitter_image', 'row.twitter_image_type', 'row.twitter_image_custom_url' );
		}

		// The copy of the source is compared with the row, never used for a field the row leaves empty.
		foreach ( self::TEXTS as $text ) {
			$row    = $facts->text( $text[1] );
			$mirror = $facts->text( $text[2] );

			if ( $facts->has( $text[2] ) && null !== $mirror && '' !== trim( $mirror ) && ( null === $row || trim( $row ) !== trim( $mirror ) ) ) {
				$draft->loss( Code::MIRROR_IGNORED, $text[0], Loss::safe( $text[2] ) );
			}
		}

		foreach ( array( 'row.keywords', 'row.schema_type', 'row.priority', 'row.frequency', 'row.robots_noodp' ) as $key ) {
			$value = $facts->get( $key );

			if ( $facts->has( $key ) && null !== $value && '' !== $value && 'default' !== $value && '0' !== $value && 0 !== $value && false !== $value && '[]' !== $value ) {
				$draft->loss( Code::UNSUPPORTED_FIELD, '', Loss::safe( $key ) );
			}
		}

		$score = $facts->get( 'row.seo_score' );

		if ( $facts->has( 'row.seo_score' ) && null !== $score && '' !== $score && '0' !== $score && 0 !== $score ) {
			$draft->loss( Code::SCORE_IGNORED, '', 'seo_score' );
		}

		if ( $term ) {
			$focus = $facts->get( 'row.focus_keyword' );

			if ( $facts->has( 'row.focus_keyword' ) && is_string( $focus ) && '' !== trim( $focus ) ) {
				$draft->loss( Code::UNSUPPORTED_FIELD, '', 'term_focus_keyword' );
			}

			if ( true === self::flag( $facts->get( 'row.pillar_content' ) ) ) {
				$draft->loss( Code::UNSUPPORTED_FIELD, '', 'term_cornerstone' );
			}
		}
	}

	/**
	 * The focus document of an object that has a table row: the focus keyword column, the additional keywords column, the older keyphrases JSON of the
	 * same row when the new columns are empty, and the pillar mark.
	 *
	 * @param Draft       $draft The draft.
	 * @param SourceFacts $facts The values of the object.
	 * @param bool        $post  Whether the object is a post (a term has no focus document).
	 */
	private static function row_focus( Draft $draft, SourceFacts $facts, bool $post ): void {
		if ( ! $post ) {
			return;
		}

		$primary = null;
		$extras  = array();

		$focus = $facts->get( 'row.focus_keyword' );

		if ( $facts->has( 'row.focus_keyword' ) && is_string( $focus ) && '' !== trim( $focus ) ) {
			$primary = Mapper::focus_primary( $draft, $facts, 'row.focus_keyword' );
			$extras  = self::additional_words( $facts->get( 'row.additional_keywords' ), 'word' );
			$key     = 'row.additional_keywords';
		} else {
			$legacy = self::decode( $facts->get( 'row.keyphrases' ) );

			if ( is_array( $legacy ) ) {
				$word = $legacy['focus']['keyphrase'] ?? null;

				if ( is_string( $word ) && '' !== trim( $word ) ) {
					$draft->loss( Code::LEGACY_FORMAT, 'primary', 'keyphrases' );
					$primary = Mapper::focus_primary( $draft, new SourceFacts( array( 'row.keyphrases' => $word ) ), 'row.keyphrases' );
				}

				$extras = self::additional_words( $legacy['additional'] ?? null, 'keyphrase' );
				$key    = 'row.keyphrases';
			}
		}

		if ( array() !== $extras ) {
			Mapper::focus_extra( $draft, $extras, $key ?? 'row.additional_keywords', 'a', $primary );
		}

		if ( true === self::flag( $facts->get( 'row.pillar_content' ) ) ) {
			$draft->focus( 'cornerstone', true, 'row.pillar_content', $facts->state( 'row.pillar_content' ) );
		}
	}

	/**
	 * The SEO fields of an object that has NO table row: the copy of the source, read only in a format this build recognises, every field reported as
	 * taken from the copy.
	 *
	 * @param Draft          $draft   The draft.
	 * @param SourceFacts    $facts   The values of the object.
	 * @param ConvertOptions $options The options of the conversion.
	 * @param bool           $term    Whether the object is a term.
	 */
	private static function mirror_seo( Draft $draft, SourceFacts $facts, ConvertOptions $options, bool $term ): void {
		$tokens = self::tokens( $term );
		$accept = $options->accept_semantic;

		foreach ( self::TEXTS as $text ) {
			$field = $text[0];
			$key   = $text[2];

			if ( $facts->has( $key ) && null !== $facts->get( $key ) && '' !== $facts->get( $key ) ) {
				$draft->loss( Code::MIRROR_USED, $field, Loss::safe( $key ) );
				Mapper::template( $draft, $field, $facts, $key, $tokens, $accept );
			}
		}

		// The older version 3 of the plugin: its variables are written "%name%", which this build does not convert, so a text that holds one is refused.
		$legacy = new TokenMap( '/%([A-Za-z0-9_]+)%/', array() );

		foreach ( array( array( 'title', '_aioseop_title' ), array( 'description', '_aioseop_description' ) ) as $pair ) {
			if ( $facts->has( $pair[1] ) && null !== $facts->get( $pair[1] ) && '' !== $facts->get( $pair[1] ) ) {
				$draft->loss( Code::LEGACY_FORMAT, $pair[0], Loss::safe( $pair[1] ) );
				Mapper::template( $draft, $pair[0], $facts, $pair[1], $legacy, false );
			}
		}

		if ( $facts->has( '_aioseop_custom_link' ) && null !== $facts->get( '_aioseop_custom_link' ) && '' !== $facts->get( '_aioseop_custom_link' ) ) {
			$draft->loss( Code::LEGACY_FORMAT, 'canonical', '_aioseop_custom_link' );
			Mapper::url( $draft, 'canonical', $facts, '_aioseop_custom_link' );
		}

		foreach ( array( array( 'noindex', '_aioseop_noindex' ), array( 'nofollow', '_aioseop_nofollow' ) ) as $pair ) {
			if ( 'on' === $facts->get( $pair[1] ) ) {
				$draft->loss( Code::LEGACY_FORMAT, $pair[0], Loss::safe( $pair[1] ) );
				$draft->field( $pair[0], true, $pair[1], $facts->state( $pair[1] ) );
			}
		}

		if ( $facts->has( '_aioseo_keywords' ) && null !== $facts->get( '_aioseo_keywords' ) && '' !== $facts->get( '_aioseo_keywords' ) && array() !== $facts->get( '_aioseo_keywords' ) ) {
			$draft->loss( Code::UNSUPPORTED_FIELD, '', '_aioseo_keywords' );
		}
	}

	/**
	 * The robots columns of a row.
	 *
	 * @param Draft       $draft The draft.
	 * @param SourceFacts $facts The values of the object.
	 */
	private static function robots( Draft $draft, SourceFacts $facts ): void {
		$default = self::flag( $facts->get( 'row.robots_default' ) );

		if ( null === $default && $facts->has( 'row.robots_default' ) && null !== $facts->get( 'row.robots_default' ) ) {
			$draft->loss( Code::INVALID_VALUE, '', 'robots_default' );

			return;
		}

		// Without the column, or with it true, the object uses the defaults of its type: the other columns are not in force.
		if ( false !== $default ) {
			if ( true === $default ) {
				$draft->loss( Code::INHERIT_DEFAULT, '', 'robots_default' );
			}

			return;
		}

		foreach ( array( array( 'row.robots_noindex', 'noindex' ), array( 'row.robots_nofollow', 'nofollow' ) ) as $pair ) {
			$value = self::flag( $facts->get( $pair[0] ) );

			if ( null === $value ) {
				if ( $facts->has( $pair[0] ) && null !== $facts->get( $pair[0] ) ) {
					$draft->loss( Code::INVALID_VALUE, $pair[1], Loss::safe( $pair[0] ) );
				}

				continue;
			}

			$draft->field( $pair[1], $value, $pair[0], $facts->state( $pair[0] ) );
		}

		foreach ( array( 'noarchive', 'nosnippet', 'noimageindex', 'notranslate' ) as $name ) {
			if ( true === self::flag( $facts->get( 'row.robots_' . $name ) ) ) {
				Mapper::robots_on( $draft, 'robots_' . $name, 'row.robots_' . $name, $facts->state( 'row.robots_' . $name ) );
			}
		}

		$snippet = $facts->get( 'row.robots_max_snippet' );

		if ( null !== $snippet && -1 !== $snippet && '-1' !== $snippet ) {
			Mapper::robots_number( $draft, 'robots_max_snippet', $snippet, 'row.robots_max_snippet', $facts->state( 'row.robots_max_snippet' ) );
		}

		$video = $facts->get( 'row.robots_max_videopreview' );

		if ( null !== $video && -1 !== $video && '-1' !== $video ) {
			Mapper::robots_number( $draft, 'robots_max_video_preview', $video, 'row.robots_max_videopreview', $facts->state( 'row.robots_max_videopreview' ) );
		}

		$image = $facts->get( 'row.robots_max_imagepreview' );

		if ( null !== $image && '' !== $image && 'large' !== $image ) {
			Mapper::robots_image_preview( $draft, $image, 'row.robots_max_imagepreview', $facts->state( 'row.robots_max_imagepreview' ) );
		}
	}

	/**
	 * A social image: only a "custom_image" has a stored address; every other type is computed by the source when the page is printed.
	 *
	 * @param Draft       $draft    The draft.
	 * @param SourceFacts $facts    The values of the object.
	 * @param string      $field    The field of the SEO document.
	 * @param string      $type_key The key of the image type.
	 * @param string      $url_key  The key of the address of a custom image.
	 */
	private static function image( Draft $draft, SourceFacts $facts, string $field, string $type_key, string $url_key ): void {
		$type = $facts->get( $type_key );

		if ( ! $facts->has( $type_key ) || null === $type || '' === $type || 'default' === $type ) {
			return;
		}

		if ( 'custom_image' !== $type ) {
			$draft->loss( Code::UNSUPPORTED_FIELD, '', Loss::safe( $type_key . ':' . ( is_string( $type ) ? $type : 'type' ) ) );

			return;
		}

		Mapper::url( $draft, $field, $facts, $url_key );
	}

	/**
	 * The words of a list of keywords.
	 *
	 * @param mixed  $value The stored value (a JSON text or an already decoded list).
	 * @param string $name  The name of the key that holds the word of an entry.
	 * @return list<string>
	 */
	private static function additional_words( mixed $value, string $name ): array {
		$list = self::decode( $value );

		if ( ! is_array( $list ) ) {
			return array();
		}

		$words = array();

		foreach ( $list as $entry ) {
			if ( is_array( $entry ) && isset( $entry[ $name ] ) && is_string( $entry[ $name ] ) && '' !== trim( $entry[ $name ] ) ) {
				$words[] = $entry[ $name ];
			}
		}

		return $words;
	}

	/**
	 * A JSON text decoded to a plain array (no object is ever created), or an array that is already one; null for anything else.
	 *
	 * @param mixed $value The stored value.
	 * @return array<array-key, mixed>|null
	 */
	private static function decode( mixed $value ): ?array {
		if ( is_array( $value ) ) {
			return $value;
		}

		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > Capacity::SOURCE_VALUE_BYTES ) {
			return null;
		}

		$decoded = json_decode( $value, true, 6 );

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * A boolean column: true, false, or null when the value is not a boolean in the form of the source (a tinyint as an int or a text of digits).
	 *
	 * @param mixed $value The stored value.
	 */
	private static function flag( mixed $value ): ?bool {
		if ( true === $value || 1 === $value || '1' === $value ) {
			return true;
		}

		if ( false === $value || 0 === $value || '0' === $value ) {
			return false;
		}

		return null;
	}
}
