<?php
/**
 * Per object SEO field schema shared by posts and terms.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

use MagneroSEO\Domain\Technical\Directives;

/**
 * Per-object SEO fields (post and term meta share the same document).
 *
 * A stored document only holds fields that were explicitly set. Semantics, identical for REST, the
 * metabox and the core meta route:
 *  - field absent from a patch: untouched;
 *  - null, or "" for text and URL fields: the field is unset and inherits the template/default;
 *  - true / false for noindex, nofollow and the breadcrumb switch: stored as given, so "explicitly index" (false)
 *    stays distinguishable from "inherit" (unset).
 *  - the two schema choices (the page type and the article type of the structured data) take exactly one of their listed
 *    words, case and spelling as listed; "" and null unset them, and anything else is refused, never guessed.
 *
 * The schema fields are the per object choices of the structured data (see Schema\Choice): which kind of page the object
 * states about itself, which article type a standard post states, and whether its breadcrumb trail is written. They are
 * optional additions to the version 1 document: a document without them is exactly what it was, a document with them
 * is one that this format knows, and every other field name is still refused.
 *
 * The eight robots fields ("robots_*") are the same kind of optional addition: the typed advanced robots directives of one object
 * (see Technical\Directives). Their stored forms are scalar, so every reader of the document that already handles a text or a
 * switch (the sitemap fingerprint, the REST, the meta API and the tool schemas) handles them without a rule of its own: four
 * switches (true is a restriction, false is "this object does not ask for it", unset inherits the site choice), one closed
 * word list (the largest image preview), two numbers kept as their canonical decimal text ("-1" for no limit, "0" or a whole
 * number up to NUMBER_MAX) and one moment kept as a canonical UTC text ("YYYY-MM-DDTHH:MM:SSZ"; a zone is required when it is
 * given and it is converted, never guessed). A number may be given as a whole number or as its text; anything that is not exactly
 * one is refused, never rounded. An unknown field name is still refused, and a stored document of a newer or unknown version is
 * still never rewritten (see Versioning).
 *
 * HISTORICAL_FIELDS is the list of fields the document had before the robots fields: the fingerprint recipe 1 of the sitemap
 * lastmod (MeaningfulChange) was made from exactly those, and from_stored_historical() reads a stored document the way the
 * first recipe did, so that comparing a record of that recipe with the state of today never depends on a field that was added later.
 */
final class MetaSchema {

	public const VERSION = 1;

	/**
	 * Text fields (templates, tokens allowed) and their maximum length in characters.
	 */
	public const TEXT_LIMITS = array(
		'title'                    => 300,
		'description'              => 1000,
		'og_title'                 => 300,
		'og_description'           => 1000,
		'twitter_title'            => 300,
		'twitter_description'      => 1000,
		// The two numbers and the moment of the robots fields have a rule of their own (see NUMBER_FIELDS and DATETIME_FIELDS); the limit is the longest text they may be given as.
		'robots_max_snippet'       => 8,
		'robots_max_video_preview' => 8,
		'robots_unavailable_after' => 25,
	);

	public const URL_FIELDS = array( 'canonical', 'og_image', 'twitter_image' );

	public const BOOL_FIELDS = array( 'noindex', 'nofollow', 'schema_breadcrumb', 'robots_nosnippet', 'robots_noimageindex', 'robots_notranslate', 'robots_noarchive' );

	/**
	 * The fields that hold a number of the robots directives: "-1" (no limit) or a whole number from 0 to NUMBER_MAX, as its canonical decimal text.
	 */
	public const NUMBER_FIELDS = array( 'robots_max_snippet', 'robots_max_video_preview' );

	/**
	 * The largest number a robots number field takes (a product bound, not a rule of a search engine).
	 */
	public const NUMBER_MAX = 1000000;

	/**
	 * The fields that hold a moment of the robots directives: a date and time with its zone, kept as canonical UTC text.
	 */
	public const DATETIME_FIELDS = array( 'robots_unavailable_after' );

	/**
	 * The largest image preview a page allows, from the most restrictive word to the least.
	 */
	public const ROBOTS_IMAGE_PREVIEWS = array( 'none', 'standard', 'large' );

	/**
	 * The eight robots fields: the four switches, the two numbers, the image preview and the moment.
	 */
	public const ROBOTS_FIELDS = array(
		'robots_nosnippet',
		'robots_noimageindex',
		'robots_notranslate',
		'robots_noarchive',
		'robots_max_snippet',
		'robots_max_video_preview',
		'robots_max_image_preview',
		'robots_unavailable_after',
	);

	/**
	 * The fields the document had before the robots fields (the ones the first fingerprint recipe of the sitemap was made from).
	 */
	public const HISTORICAL_FIELDS = array(
		'title',
		'description',
		'canonical',
		'noindex',
		'nofollow',
		'og_title',
		'og_description',
		'og_image',
		'twitter_title',
		'twitter_description',
		'twitter_image',
		'schema_page',
		'schema_article',
		'schema_breadcrumb',
	);

	/**
	 * The kinds of page an object may state about itself in structured data: the plain WebPage (what every page is without
	 * a choice) and four of its more specific schema.org types.
	 */
	public const SCHEMA_PAGE_TYPES = array( 'WebPage', 'AboutPage', 'ContactPage', 'CollectionPage', 'ProfilePage' );

	/**
	 * The article types a standard post may state, and "none" for a post that states no article at all (its page only).
	 */
	public const SCHEMA_ARTICLE_TYPES = array( 'Article', 'BlogPosting', 'NewsArticle', 'none' );

	/**
	 * The fields that take one word of a fixed list, with their lists.
	 */
	public const CHOICE_FIELDS = array(
		'schema_page'              => self::SCHEMA_PAGE_TYPES,
		'schema_article'           => self::SCHEMA_ARTICLE_TYPES,
		'robots_max_image_preview' => self::ROBOTS_IMAGE_PREVIEWS,
	);

	public const FIELDS = array(
		'title',
		'description',
		'canonical',
		'noindex',
		'nofollow',
		'og_title',
		'og_description',
		'og_image',
		'twitter_title',
		'twitter_description',
		'twitter_image',
		'schema_page',
		'schema_article',
		'schema_breadcrumb',
		'robots_nosnippet',
		'robots_noimageindex',
		'robots_notranslate',
		'robots_noarchive',
		'robots_max_snippet',
		'robots_max_video_preview',
		'robots_max_image_preview',
		'robots_unavailable_after',
	);

	/**
	 * Strictly validates a patch. Unknown keys, wrong types, over-long text, unknown template tokens,
	 * invalid UTF-8 and non-http(s) URLs are reported; nothing is silently dropped.
	 *
	 * The templates know the seven names of TemplateEngine and, besides them, only the variable names the caller passes explicitly (the registered ACF
	 * mappings that apply to the post type of the object, see Settings::acf_tokens()); a term or a user document passes none.
	 *
	 * @param array<array-key, mixed> $patch      Candidate patch keyed by field name.
	 * @param array<array-key, mixed> $additional Variable names of the registered mappings that the templates may also use; none by default.
	 * @return Issue[]
	 */
	public static function validate( array $patch, array $additional = array() ): array {
		$issues = array();

		foreach ( $patch as $key => $value ) {
			$path = (string) $key;

			if ( ! is_string( $key ) || ! in_array( $key, self::FIELDS, true ) ) {
				$issues[] = new Issue( $path, 'unknown_key', sprintf( 'Unknown meta field "%s".', $path ) );
				continue;
			}

			if ( null === $value ) {
				continue;
			}

			if ( in_array( $key, self::BOOL_FIELDS, true ) ) {
				if ( ! is_bool( $value ) ) {
					$issues[] = new Issue( $path, 'invalid_type', sprintf( '"%s" must be true, false or null.', $path ) );
				}
				continue;
			}

			// A number is a whole number or exactly its decimal text; the empty text unsets it, like every text field.
			if ( in_array( $key, self::NUMBER_FIELDS, true ) ) {
				if ( null === Directives::number( $value ) && '' !== $value ) {
					$issues[] = new Issue( $path, 'invalid_number', sprintf( '"%s" must be -1 (no limit) or a whole number from 0 to %d, as a number or as digits only.', $path, self::NUMBER_MAX ) );
				}
				continue;
			}

			if ( ! is_string( $value ) ) {
				$issues[] = new Issue( $path, 'invalid_type', sprintf( '"%s" must be a string or null.', $path ) );
				continue;
			}

			if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
				$issues[] = new Issue( $path, 'invalid_utf8', sprintf( '"%s" must be valid UTF-8.', $path ) );
				continue;
			}

			if ( isset( self::CHOICE_FIELDS[ $key ] ) ) {
				if ( '' !== $value && ! in_array( $value, self::CHOICE_FIELDS[ $key ], true ) ) {
					$issues[] = new Issue( $path, 'invalid_choice', sprintf( '"%s" must be one of: %s.', $path, implode( ' ', self::CHOICE_FIELDS[ $key ] ) ) );
				}
				continue;
			}

			// A moment is a date and time with its zone ("2026-12-31T23:59:59Z" or with an offset); a date alone or a time without a zone is refused, never guessed.
			if ( in_array( $key, self::DATETIME_FIELDS, true ) ) {
				if ( '' !== $value && null === Directives::moment( $value ) ) {
					$issues[] = new Issue( $path, 'invalid_datetime', sprintf( '"%s" must be a date and time with its zone, such as 2026-12-31T23:59:59Z or 2026-12-31T23:59:59+02:00, or empty.', $path ) );
				}
				continue;
			}

			if ( in_array( $key, self::URL_FIELDS, true ) ) {
				if ( trim( $value ) !== '' && Url::sanitize( $value ) === null ) {
					$issues[] = new Issue(
						$path,
						'invalid_url',
						sprintf( '"%s" must be an absolute http or https URL of at most %d characters without credentials.', $path, Url::MAX_LENGTH )
					);
				}
				continue;
			}

			$text  = Text::plain( $value );
			$limit = self::TEXT_LIMITS[ $key ];

			if ( Text::length( $text ) > $limit ) {
				$issues[] = new Issue( $path, 'too_long', sprintf( '"%s" must not exceed %d characters.', $path, $limit ) );
			}

			$unknown = TemplateEngine::unknown_tokens( $text, $additional );

			if ( array() !== $unknown ) {
				$issues[] = new Issue(
					$path,
					'unknown_token',
					sprintf( '"%s" uses unknown template tokens: %s.', $path, '{' . implode( '}, {', $unknown ) . '}' )
				);
			}
		}

		return $issues;
	}

	/**
	 * Normalises a patch into storable values: only known fields, null meaning "unset". Values that
	 * would fail validation become null; use validate() first when rejection is wanted.
	 *
	 * @param array<array-key, mixed> $patch Candidate patch keyed by field name.
	 * @return array<string, string|bool|null>
	 */
	public static function normalize_patch( array $patch ): array {
		$normalized = array();

		foreach ( self::FIELDS as $field ) {
			if ( array_key_exists( $field, $patch ) ) {
				$normalized[ $field ] = self::normalize_value( $field, $patch[ $field ] );
			}
		}

		return $normalized;
	}

	/**
	 * Lenient counterpart of validate() + normalize_patch() for write paths that cannot report errors
	 * (the meta API sanitiser): known fields that are valid are normalised, null / empty text unsets,
	 * and every invalid or unknown input is left out, so bad input never clears or overwrites stored data.
	 *
	 * @param array<array-key, mixed> $raw        Raw input from the meta API.
	 * @param array<array-key, mixed> $additional Variable names of the registered mappings that the templates may also use (see validate()); none by default.
	 * @return array<string, string|bool|null>
	 */
	public static function sanitize_patch( array $raw, array $additional = array() ): array {
		$patch = array();

		foreach ( self::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $raw ) ) {
				continue;
			}

			if ( self::validate( array( $field => $raw[ $field ] ), $additional ) === array() ) {
				$patch[ $field ] = self::normalize_value( $field, $raw[ $field ] );
			}
		}

		return $patch;
	}

	/**
	 * Applies a normalised patch to a stored document.
	 *
	 * @param array<string, string|bool>      $current The stored document.
	 * @param array<string, string|bool|null> $patch   Normalised patch; null unsets a field.
	 * @return array<string, string|bool>
	 */
	public static function merge( array $current, array $patch ): array {
		$merged = $current;

		foreach ( $patch as $field => $value ) {
			if ( null === $value ) {
				unset( $merged[ $field ] );
			} else {
				$merged[ $field ] = $value;
			}
		}

		return self::ordered( $merged );
	}

	/**
	 * Reads whatever is stored (possibly written by an older version or by hand) into a clean document.
	 *
	 * @param mixed $raw Stored value, any type.
	 * @return array<string, string|bool>
	 */
	public static function from_stored( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$document = array();

		foreach ( self::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $raw ) ) {
				continue;
			}

			$value = self::normalize_value( $field, $raw[ $field ] );

			if ( null !== $value ) {
				$document[ $field ] = $value;
			}
		}

		return $document;
	}

	/**
	 * Reads a stored document the way the first fingerprint recipe of the sitemap lastmod did: only the fields of HISTORICAL_FIELDS, each one
	 * normalised exactly as from_stored() normalises it. A field that was added later (the robots fields) is not read, so comparing a record
	 * that the first recipe made with the state of today is never changed by a field that did not exist when the record was made.
	 *
	 * @param mixed $raw Stored value, any type.
	 * @return array<string, string|bool>
	 */
	public static function from_stored_historical( mixed $raw ): array {
		return array_intersect_key( self::from_stored( $raw ), array_flip( self::HISTORICAL_FIELDS ) );
	}

	/**
	 * The value persisted in the "_magneroseo_meta" row; empty documents are not persisted at all.
	 *
	 * @param array<string, string|bool> $document Clean document.
	 * @return array<string, string|bool|int>
	 */
	public static function to_stored( array $document ): array {
		$document = self::ordered( $document );

		return array() === $document ? array() : array( 'v' => self::VERSION ) + $document;
	}

	/**
	 * Public shape: every field present, null for unset.
	 *
	 * @param array<string, string|bool> $document Clean document.
	 * @return array<string, string|bool|null>
	 */
	public static function expand( array $document ): array {
		$expanded = array();

		foreach ( self::FIELDS as $field ) {
			$expanded[ $field ] = $document[ $field ] ?? null;
		}

		return $expanded;
	}

	/**
	 * Puts the fields of a document into schema order.
	 *
	 * @param array<string, string|bool> $document Clean document.
	 * @return array<string, string|bool>
	 */
	private static function ordered( array $document ): array {
		$ordered = array();

		foreach ( self::FIELDS as $field ) {
			if ( array_key_exists( $field, $document ) ) {
				$ordered[ $field ] = $document[ $field ];
			}
		}

		return $ordered;
	}

	/**
	 * Normalises one field value; null when it is not usable.
	 *
	 * @param string $field Field name.
	 * @param mixed  $value Raw value.
	 */
	private static function normalize_value( string $field, mixed $value ): string|bool|null {
		if ( in_array( $field, self::BOOL_FIELDS, true ) ) {
			return is_bool( $value ) ? $value : null;
		}

		// A number is kept as its canonical decimal text ("-1", "0", "160"): one spelling per value, so the same document is always the same bytes.
		if ( in_array( $field, self::NUMBER_FIELDS, true ) ) {
			$number = Directives::number( $value );

			return null === $number ? null : (string) $number;
		}

		if ( ! is_string( $value ) ) {
			return null;
		}

		// A moment is kept as canonical UTC text, converted from the zone it was given in.
		if ( in_array( $field, self::DATETIME_FIELDS, true ) ) {
			$moment = Directives::moment( $value );

			return null === $moment ? null : Directives::format_moment( $moment );
		}

		// A choice is exactly one of its words (no trimming, no case folding); "" and anything else are unset.
		if ( isset( self::CHOICE_FIELDS[ $field ] ) ) {
			return in_array( $value, self::CHOICE_FIELDS[ $field ], true ) ? $value : null;
		}

		if ( in_array( $field, self::URL_FIELDS, true ) ) {
			return Url::sanitize( $value );
		}

		$text = Text::plain( $value );

		if ( '' === $text ) {
			return null;
		}

		$limit = self::TEXT_LIMITS[ $field ];

		return Text::length( $text ) > $limit ? rtrim( mb_substr( $text, 0, $limit, 'UTF-8' ) ) : $text;
	}
}
