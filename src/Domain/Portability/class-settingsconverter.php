<?php
/**
 * The site settings of the four sources that Magnero SEO has an equivalent for, converted to a patch of its own settings document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\SettingsSchema;

/**
 * Only what has a field in the settings of Magnero SEO is converted, and each value is judged by the same strict schema that judges a save of the
 * settings screen (SettingsSchema::parse), one value at a time, so one value that is not accepted leaves out that value and nothing else:
 *
 *  - the separator of the titles (exactly one of the ten characters of Magnero SEO; the other characters of a source are reported);
 *  - the title and description template of the home page, and of every post type and taxonomy that Magnero SEO handles (templates are converted variable
 *    by variable with the dictionary of the source, see TokenMap); a template that holds a variable without an equivalent is not converted, and the
 *    variable is named;
 *  - the "noindex" choice of a post type or a taxonomy, only when the source says noindex (the default of a type in the source is index, which is what an
 *    unset choice says); and the noindex of the author archives, the date archives and the search results, imported as the source says (Magnero SEO
 *    defaults to noindex for the three, so "index" in the source is a choice that is imported too);
 *
 * Never converted, and reported once as "settings of the source that have no equivalent": everything else (sitemaps, social profiles, schema, the
 * identity of the site, breadcrumbs, redirects, local business, analytics and every setting of another feature). The identity of the site (its name, its
 * type, its logo) is never copied from a source: it is the identity of the site it was entered for. The lists of IDs of the source (excluded posts and
 * terms) are never converted either: an ID of one site means something else on another.
 *
 * Where each source keeps them, as read from the local release: Yoast the options "wpseo_titles" and "wpseo_social"; Rank Math the option
 * "rank-math-options-titles" (a type's robots only count while "pt_<type>_custom_robots" is "on", likewise for taxonomies and the author and date
 * archives); SEOPress the option "seopress_titles_option_name" (a type's "noindex" is "1"); All in One SEO the options "aioseo_options" and
 * "aioseo_options_dynamic" (JSON texts; a robots choice only counts while its "default" is false).
 */
final class SettingsConverter {

	/**
	 * The separators of Yoast by their stored word, and the character each is.
	 */
	private const YOAST_SEPARATORS = array(
		'sc-dash'   => '-',
		'sc-ndash'  => '–',
		'sc-mdash'  => '—',
		'sc-colon'  => ':',
		'sc-middot' => '·',
		'sc-bull'   => '•',
		'sc-pipe'   => '|',
		'sc-tilde'  => '~',
		'sc-raquo'  => '»',
	);

	/**
	 * Converts the settings of a source.
	 *
	 * @param string               $provider   One of Provider::ALL.
	 * @param array<string, mixed> $source     The decoded options of the source ("titles", "social", "options", "dynamic"; each an array or absent).
	 * @param ConvertOptions       $options    The options of the conversion.
	 * @param array<int, string>   $post_types The post types Magnero SEO handles.
	 * @param array<int, string>   $taxonomies The taxonomies Magnero SEO handles.
	 * @return array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>}
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	public static function convert( string $provider, array $source, ConvertOptions $options, array $post_types, array $taxonomies ): array {
		$state = array(
			'patch'  => array(),
			'keys'   => array(),
			'losses' => array(),
		);

		match ( $provider ) {
			Provider::YOAST => self::yoast( $source, $options, $post_types, $taxonomies, $state ),
			Provider::RANKMATH => self::rankmath( $source, $options, $post_types, $taxonomies, $state ),
			Provider::SEOPRESS => self::seopress( $source, $options, $post_types, $taxonomies, $state ),
			Provider::AIOSEO => self::aioseo( $source, $options, $post_types, $taxonomies, $state ),
			default => null,
		};

		$state['losses'][] = new Loss( Code::SETTING_UNSUPPORTED, '', 'other_settings' );
		$state['losses'][] = new Loss( Code::SETTING_IDENTITY );

		return $state;
	}

	/**
	 * Yoast.
	 *
	 * @param array<string, mixed>                                                       $source     The decoded options.
	 * @param ConvertOptions                                                             $options    The options.
	 * @param array<int, string>                                                         $post_types The post types.
	 * @param array<int, string>                                                         $taxonomies The taxonomies.
	 * @param array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>} $state      The result so far.
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	private static function yoast( array $source, ConvertOptions $options, array $post_types, array $taxonomies, array &$state ): void {
		$titles = is_array( $source['titles'] ?? null ) ? $source['titles'] : array();
		$tokens = YoastConverter::tokens( $options );

		$separator = $titles['separator'] ?? null;

		if ( is_string( $separator ) ) {
			self::separator( self::YOAST_SEPARATORS[ $separator ] ?? null, 'separator', $post_types, $taxonomies, $state );
		}

		self::template( $titles['title-home-wpseo'] ?? null, 'home_title_template', 'title-home-wpseo', $tokens, $options, $post_types, $taxonomies, $state );
		self::template( $titles['metadesc-home-wpseo'] ?? null, 'home_description_template', 'metadesc-home-wpseo', $tokens, $options, $post_types, $taxonomies, $state );

		foreach ( $post_types as $type ) {
			self::entry( 'post_types', $type, 'title_template', $titles[ 'title-' . $type ] ?? null, 'title-' . $type, $tokens, $options, $post_types, $taxonomies, $state );
			self::entry( 'post_types', $type, 'description_template', $titles[ 'metadesc-' . $type ] ?? null, 'metadesc-' . $type, $tokens, $options, $post_types, $taxonomies, $state );
			self::flag_entry( 'post_types', $type, $titles[ 'noindex-' . $type ] ?? null, 'noindex-' . $type, $post_types, $taxonomies, $state );
		}

		foreach ( $taxonomies as $taxonomy ) {
			self::entry( 'taxonomies', $taxonomy, 'title_template', $titles[ 'title-tax-' . $taxonomy ] ?? null, 'title-tax-' . $taxonomy, $tokens, $options, $post_types, $taxonomies, $state );
			self::entry( 'taxonomies', $taxonomy, 'description_template', $titles[ 'metadesc-tax-' . $taxonomy ] ?? null, 'metadesc-tax-' . $taxonomy, $tokens, $options, $post_types, $taxonomies, $state );
			self::flag_entry( 'taxonomies', $taxonomy, $titles[ 'noindex-tax-' . $taxonomy ] ?? null, 'noindex-tax-' . $taxonomy, $post_types, $taxonomies, $state );
		}

		self::archive( $titles['noindex-author-wpseo'] ?? null, 'noindex_author_archives', 'noindex-author-wpseo', $post_types, $taxonomies, $state );
		self::archive( $titles['noindex-archive-wpseo'] ?? null, 'noindex_date_archives', 'noindex-archive-wpseo', $post_types, $taxonomies, $state );
	}

	/**
	 * Rank Math.
	 *
	 * @param array<string, mixed>                                                       $source     The decoded options.
	 * @param ConvertOptions                                                             $options    The options.
	 * @param array<int, string>                                                         $post_types The post types.
	 * @param array<int, string>                                                         $taxonomies The taxonomies.
	 * @param array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>} $state      The result so far.
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	private static function rankmath( array $source, ConvertOptions $options, array $post_types, array $taxonomies, array &$state ): void {
		$titles = is_array( $source['titles'] ?? null ) ? $source['titles'] : array();
		$tokens = RankMathConverter::tokens();

		$separator = $titles['title_separator'] ?? null;

		if ( is_string( $separator ) ) {
			self::separator( html_entity_decode( $separator, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'title_separator', $post_types, $taxonomies, $state );
		}

		self::template( $titles['homepage_title'] ?? null, 'home_title_template', 'homepage_title', $tokens, $options, $post_types, $taxonomies, $state );
		self::template( $titles['homepage_description'] ?? null, 'home_description_template', 'homepage_description', $tokens, $options, $post_types, $taxonomies, $state );

		foreach ( $post_types as $type ) {
			self::entry( 'post_types', $type, 'title_template', $titles[ 'pt_' . $type . '_title' ] ?? null, 'pt_' . $type . '_title', $tokens, $options, $post_types, $taxonomies, $state );
			self::entry( 'post_types', $type, 'description_template', $titles[ 'pt_' . $type . '_description' ] ?? null, 'pt_' . $type . '_description', $tokens, $options, $post_types, $taxonomies, $state );

			if ( 'on' === ( $titles[ 'pt_' . $type . '_custom_robots' ] ?? null ) && self::has_word( $titles[ 'pt_' . $type . '_robots' ] ?? null, 'noindex' ) ) {
				self::flag_entry( 'post_types', $type, true, 'pt_' . $type . '_robots', $post_types, $taxonomies, $state );
			}
		}

		foreach ( $taxonomies as $taxonomy ) {
			self::entry( 'taxonomies', $taxonomy, 'title_template', $titles[ 'tax_' . $taxonomy . '_title' ] ?? null, 'tax_' . $taxonomy . '_title', $tokens, $options, $post_types, $taxonomies, $state );
			self::entry( 'taxonomies', $taxonomy, 'description_template', $titles[ 'tax_' . $taxonomy . '_description' ] ?? null, 'tax_' . $taxonomy . '_description', $tokens, $options, $post_types, $taxonomies, $state );

			if ( 'on' === ( $titles[ 'tax_' . $taxonomy . '_custom_robots' ] ?? null ) && self::has_word( $titles[ 'tax_' . $taxonomy . '_robots' ] ?? null, 'noindex' ) ) {
				self::flag_entry( 'taxonomies', $taxonomy, true, 'tax_' . $taxonomy . '_robots', $post_types, $taxonomies, $state );
			}
		}

		if ( 'on' === ( $titles['author_custom_robots'] ?? null ) && is_array( $titles['author_robots'] ?? null ) ) {
			self::archive( self::has_word( $titles['author_robots'], 'noindex' ), 'noindex_author_archives', 'author_robots', $post_types, $taxonomies, $state );
		}

		if ( is_array( $titles['date_archive_robots'] ?? null ) ) {
			self::archive( self::has_word( $titles['date_archive_robots'], 'noindex' ), 'noindex_date_archives', 'date_archive_robots', $post_types, $taxonomies, $state );
		}

		if ( isset( $titles['noindex_search'] ) && in_array( $titles['noindex_search'], array( 'on', 'off' ), true ) ) {
			self::archive( 'on' === $titles['noindex_search'], 'noindex_search', 'noindex_search', $post_types, $taxonomies, $state );
		}
	}

	/**
	 * SEOPress.
	 *
	 * @param array<string, mixed>                                                       $source     The decoded options.
	 * @param ConvertOptions                                                             $options    The options.
	 * @param array<int, string>                                                         $post_types The post types.
	 * @param array<int, string>                                                         $taxonomies The taxonomies.
	 * @param array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>} $state      The result so far.
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	private static function seopress( array $source, ConvertOptions $options, array $post_types, array $taxonomies, array &$state ): void {
		$titles = is_array( $source['titles'] ?? null ) ? $source['titles'] : array();
		$tokens = SeopressConverter::tokens();

		$separator = $titles['seopress_titles_sep'] ?? null;

		if ( is_string( $separator ) ) {
			self::separator( html_entity_decode( $separator, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'seopress_titles_sep', $post_types, $taxonomies, $state );
		}

		self::template( $titles['seopress_titles_home_site_title'] ?? null, 'home_title_template', 'seopress_titles_home_site_title', $tokens, $options, $post_types, $taxonomies, $state );
		self::template( $titles['seopress_titles_home_site_desc'] ?? null, 'home_description_template', 'seopress_titles_home_site_desc', $tokens, $options, $post_types, $taxonomies, $state );

		$single = is_array( $titles['seopress_titles_single_titles'] ?? null ) ? $titles['seopress_titles_single_titles'] : array();

		foreach ( $post_types as $type ) {
			$row = is_array( $single[ $type ] ?? null ) ? $single[ $type ] : array();

			self::entry( 'post_types', $type, 'title_template', $row['title'] ?? null, 'seopress_titles_single_titles.' . $type . '.title', $tokens, $options, $post_types, $taxonomies, $state );
			self::entry( 'post_types', $type, 'description_template', $row['description'] ?? null, 'seopress_titles_single_titles.' . $type . '.description', $tokens, $options, $post_types, $taxonomies, $state );
			self::flag_entry( 'post_types', $type, isset( $row['noindex'] ) ? '1' === (string) $row['noindex'] : null, 'seopress_titles_single_titles.' . $type . '.noindex', $post_types, $taxonomies, $state );
		}

		$tax_titles = is_array( $titles['seopress_titles_tax_titles'] ?? null ) ? $titles['seopress_titles_tax_titles'] : array();

		foreach ( $taxonomies as $taxonomy ) {
			$row = is_array( $tax_titles[ $taxonomy ] ?? null ) ? $tax_titles[ $taxonomy ] : array();

			self::entry( 'taxonomies', $taxonomy, 'title_template', $row['title'] ?? null, 'seopress_titles_tax_titles.' . $taxonomy . '.title', $tokens, $options, $post_types, $taxonomies, $state );
			self::entry( 'taxonomies', $taxonomy, 'description_template', $row['description'] ?? null, 'seopress_titles_tax_titles.' . $taxonomy . '.description', $tokens, $options, $post_types, $taxonomies, $state );
			self::flag_entry( 'taxonomies', $taxonomy, isset( $row['noindex'] ) ? '1' === (string) $row['noindex'] : null, 'seopress_titles_tax_titles.' . $taxonomy . '.noindex', $post_types, $taxonomies, $state );
		}

		// SEOPress stores "1" when the archive is noindex and nothing when it is not: a missing key is "index" here, which is a choice that is imported.
		if ( array() !== $titles ) {
			self::archive( '1' === (string) ( $titles['seopress_titles_archives_author_noindex'] ?? '' ), 'noindex_author_archives', 'seopress_titles_archives_author_noindex', $post_types, $taxonomies, $state );
			self::archive( '1' === (string) ( $titles['seopress_titles_archives_date_noindex'] ?? '' ), 'noindex_date_archives', 'seopress_titles_archives_date_noindex', $post_types, $taxonomies, $state );
			self::archive( '1' === (string) ( $titles['seopress_titles_archives_search_title_noindex'] ?? '' ), 'noindex_search', 'seopress_titles_archives_search_title_noindex', $post_types, $taxonomies, $state );
		}
	}

	/**
	 * All in One SEO.
	 *
	 * @param array<string, mixed>                                                       $source     The decoded options ("options" and "dynamic").
	 * @param ConvertOptions                                                             $options    The options.
	 * @param array<int, string>                                                         $post_types The post types.
	 * @param array<int, string>                                                         $taxonomies The taxonomies.
	 * @param array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>} $state      The result so far.
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	private static function aioseo( array $source, ConvertOptions $options, array $post_types, array $taxonomies, array &$state ): void {
		$options_tree = is_array( $source['options'] ?? null ) ? $source['options'] : array();
		$dynamic_tree = is_array( $source['dynamic'] ?? null ) ? $source['dynamic'] : array();
		$appearance   = is_array( $options_tree['searchAppearance'] ?? null ) ? $options_tree['searchAppearance'] : array();
		$global       = is_array( $appearance['global'] ?? null ) ? $appearance['global'] : array();

		$separator = $global['separator'] ?? null;

		if ( is_string( $separator ) ) {
			self::separator( html_entity_decode( $separator, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'searchAppearance.global.separator', $post_types, $taxonomies, $state );
		}

		$tokens = AioseoConverter::tokens( false );

		self::template( $global['siteTitle'] ?? null, 'home_title_template', 'searchAppearance.global.siteTitle', $tokens, $options, $post_types, $taxonomies, $state );
		self::template( $global['metaDescription'] ?? null, 'home_description_template', 'searchAppearance.global.metaDescription', $tokens, $options, $post_types, $taxonomies, $state );

		$dynamic = is_array( $dynamic_tree['searchAppearance'] ?? null ) ? $dynamic_tree['searchAppearance'] : array();
		$types   = is_array( $dynamic['postTypes'] ?? null ) ? $dynamic['postTypes'] : array();
		$terms   = is_array( $dynamic['taxonomies'] ?? null ) ? $dynamic['taxonomies'] : array();

		foreach ( $post_types as $type ) {
			$row = is_array( $types[ $type ] ?? null ) ? $types[ $type ] : array();

			self::entry( 'post_types', $type, 'title_template', $row['title'] ?? null, 'postTypes.' . $type . '.title', $tokens, $options, $post_types, $taxonomies, $state );
			self::entry( 'post_types', $type, 'description_template', $row['metaDescription'] ?? null, 'postTypes.' . $type . '.metaDescription', $tokens, $options, $post_types, $taxonomies, $state );

			$robots = is_array( $row['advanced']['robotsMeta'] ?? null ) ? $row['advanced']['robotsMeta'] : array();

			if ( false === ( $robots['default'] ?? true ) && true === ( $robots['noindex'] ?? false ) ) {
				self::flag_entry( 'post_types', $type, true, 'postTypes.' . $type . '.advanced.robotsMeta.noindex', $post_types, $taxonomies, $state );
			}
		}

		$term_tokens = AioseoConverter::tokens( true );

		foreach ( $taxonomies as $taxonomy ) {
			$row = is_array( $terms[ $taxonomy ] ?? null ) ? $terms[ $taxonomy ] : array();

			self::entry( 'taxonomies', $taxonomy, 'title_template', $row['title'] ?? null, 'taxonomies.' . $taxonomy . '.title', $term_tokens, $options, $post_types, $taxonomies, $state );
			self::entry( 'taxonomies', $taxonomy, 'description_template', $row['metaDescription'] ?? null, 'taxonomies.' . $taxonomy . '.metaDescription', $term_tokens, $options, $post_types, $taxonomies, $state );

			$robots = is_array( $row['advanced']['robotsMeta'] ?? null ) ? $row['advanced']['robotsMeta'] : array();

			if ( false === ( $robots['default'] ?? true ) && true === ( $robots['noindex'] ?? false ) ) {
				self::flag_entry( 'taxonomies', $taxonomy, true, 'taxonomies.' . $taxonomy . '.advanced.robotsMeta.noindex', $post_types, $taxonomies, $state );
			}
		}

		$archives = is_array( $appearance['archives'] ?? null ) ? $appearance['archives'] : array();

		foreach ( array(
			'author' => 'noindex_author_archives',
			'date'   => 'noindex_date_archives',
			'search' => 'noindex_search',
		) as $name => $setting ) {
			$robots = is_array( $archives[ $name ]['advanced']['robotsMeta'] ?? null ) ? $archives[ $name ]['advanced']['robotsMeta'] : array();

			if ( false === ( $robots['default'] ?? true ) && is_bool( $robots['noindex'] ?? null ) ) {
				self::archive( $robots['noindex'], $setting, 'archives.' . $name . '.advanced.robotsMeta.noindex', $post_types, $taxonomies, $state );
			}
		}
	}

	/**
	 * The separator: exactly one of the characters of Magnero SEO.
	 *
	 * @param string|null                                                                $char       The character the source stands for, null when it has none.
	 * @param string                                                                     $key        The key of the source.
	 * @param array<int, string>                                                         $post_types The post types.
	 * @param array<int, string>                                                         $taxonomies The taxonomies.
	 * @param array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>} $state      The result so far.
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	private static function separator( ?string $char, string $key, array $post_types, array $taxonomies, array &$state ): void {
		if ( null === $char || ! in_array( $char, Settings::SEPARATORS, true ) ) {
			$state['losses'][] = new Loss( Code::SETTING_UNSUPPORTED, 'separator', Loss::safe( $key ) );

			return;
		}

		self::accept( array( 'separator' => $char ), 'separator', $key, $post_types, $taxonomies, $state );
	}

	/**
	 * A top level template.
	 *
	 * @param mixed                                                                      $value      The stored value.
	 * @param string                                                                     $setting    The setting of Magnero SEO.
	 * @param string                                                                     $key        The key of the source.
	 * @param TokenMap                                                                   $tokens     The dictionary of the source.
	 * @param ConvertOptions                                                             $options    The options.
	 * @param array<int, string>                                                         $post_types The post types.
	 * @param array<int, string>                                                         $taxonomies The taxonomies.
	 * @param array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>} $state      The result so far.
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	private static function template( mixed $value, string $setting, string $key, TokenMap $tokens, ConvertOptions $options, array $post_types, array $taxonomies, array &$state ): void {
		$text = self::converted( $value, $setting, $tokens, $options, $state );

		if ( null !== $text ) {
			self::accept( array( $setting => $text ), $setting, $key, $post_types, $taxonomies, $state );
		}
	}

	/**
	 * A template of a post type or a taxonomy.
	 *
	 * @param string                                                                     $group      "post_types" or "taxonomies".
	 * @param string                                                                     $slug       The post type or taxonomy.
	 * @param string                                                                     $field      The field of the entry.
	 * @param mixed                                                                      $value      The stored value.
	 * @param string                                                                     $key        The key of the source.
	 * @param TokenMap                                                                   $tokens     The dictionary of the source.
	 * @param ConvertOptions                                                             $options    The options.
	 * @param array<int, string>                                                         $post_types The post types.
	 * @param array<int, string>                                                         $taxonomies The taxonomies.
	 * @param array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>} $state      The result so far.
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	private static function entry( string $group, string $slug, string $field, mixed $value, string $key, TokenMap $tokens, ConvertOptions $options, array $post_types, array $taxonomies, array &$state ): void {
		$text = self::converted( $value, $group . '.' . $slug . '.' . $field, $tokens, $options, $state );

		if ( null !== $text ) {
			self::accept( array( $group => array( $slug => array( $field => $text ) ) ), $group . '.' . $slug . '.' . $field, $key, $post_types, $taxonomies, $state );
		}
	}

	/**
	 * A noindex flag of a post type or a taxonomy: only "true" is imported (the default of a type in a source is index, which an unset choice says).
	 *
	 * @param string                                                                     $group      "post_types" or "taxonomies".
	 * @param string                                                                     $slug       The post type or taxonomy.
	 * @param mixed                                                                      $value      The stored value.
	 * @param string                                                                     $key        The key of the source.
	 * @param array<int, string>                                                         $post_types The post types.
	 * @param array<int, string>                                                         $taxonomies The taxonomies.
	 * @param array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>} $state      The result so far.
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	private static function flag_entry( string $group, string $slug, mixed $value, string $key, array $post_types, array $taxonomies, array &$state ): void {
		if ( true !== $value ) {
			return;
		}

		self::accept( array( $group => array( $slug => array( 'noindex' => true ) ) ), $group . '.' . $slug . '.noindex', $key, $post_types, $taxonomies, $state );
	}

	/**
	 * A noindex flag of an archive: imported as the source says, true or false.
	 *
	 * @param mixed                                                                      $value      The stored value.
	 * @param string                                                                     $setting    The setting of Magnero SEO.
	 * @param string                                                                     $key        The key of the source.
	 * @param array<int, string>                                                         $post_types The post types.
	 * @param array<int, string>                                                         $taxonomies The taxonomies.
	 * @param array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>} $state      The result so far.
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	private static function archive( mixed $value, string $setting, string $key, array $post_types, array $taxonomies, array &$state ): void {
		if ( ! is_bool( $value ) ) {
			return;
		}

		self::accept( array( $setting => $value ), $setting, $key, $post_types, $taxonomies, $state );
	}

	/**
	 * A template as converted text, null when there is nothing to convert or it must not be written (the losses are added).
	 *
	 * @param mixed                                                                      $value   The stored value.
	 * @param string                                                                     $field   The setting, for the losses.
	 * @param TokenMap                                                                   $tokens  The dictionary of the source.
	 * @param ConvertOptions                                                             $options The options.
	 * @param array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>} $state   The result so far.
	 */
	private static function converted( mixed $value, string $field, TokenMap $tokens, ConvertOptions $options, array &$state ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}

		$converted = $tokens->convert( $value, $options->accept_semantic, substr( $field, 0, Loss::FIELD_MAX ) );

		foreach ( $converted['losses'] as $loss ) {
			$state['losses'][] = $loss;
		}

		return $converted['text'];
	}

	/**
	 * Judges one value with the strict schema of the settings and keeps it only when it is accepted.
	 *
	 * @param array<string, mixed>                                                       $one        The patch of this one value.
	 * @param string                                                                     $field      The setting, for the losses.
	 * @param string                                                                     $key        The key of the source.
	 * @param array<int, string>                                                         $post_types The post types.
	 * @param array<int, string>                                                         $taxonomies The taxonomies.
	 * @param array{patch: array<string, mixed>, keys: list<string>, losses: list<Loss>} $state      The result so far.
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	private static function accept( array $one, string $field, string $key, array $post_types, array $taxonomies, array &$state ): void {
		$parsed = SettingsSchema::parse( $one, $post_types, $taxonomies );

		if ( array() !== $parsed['issues'] ) {
			$state['losses'][] = new Loss( Code::INVALID_VALUE, substr( $field, 0, Loss::FIELD_MAX ), Loss::safe( $parsed['issues'][0]->code ) );

			return;
		}

		foreach ( $parsed['patch'] as $name => $value ) {
			if ( is_array( $value ) && is_array( $state['patch'][ $name ] ?? null ) ) {
				$state['patch'][ $name ] = array_replace_recursive( $state['patch'][ $name ], $value );
			} else {
				$state['patch'][ $name ] = $value;
			}
		}

		$state['keys'][] = substr( $key, 0, 96 );
	}

	/**
	 * Whether a list of words holds a word.
	 *
	 * @param mixed  $words The stored value.
	 * @param string $word  The word.
	 */
	private static function has_word( mixed $words, string $word ): bool {
		return is_array( $words ) && in_array( $word, $words, true );
	}
}
