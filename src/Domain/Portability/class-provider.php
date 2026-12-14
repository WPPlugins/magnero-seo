<?php
/**
 * The four SEO plugins Magnero SEO imports from.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * The identifiers, the names and the places each source keeps what the import reads. Pure data: it names the stored rows, tables and options of the
 * source by their exact names, and nothing here reads, loads or calls anything of the source. The import never activates, deletes or cleans anything of a
 * source and never calls a function, a class, a hook or a model of it: every value is a plain stored value, read by a bounded SELECT of a fixed list of
 * names, and every conversion is declarative.
 *
 * What each source stores, as read from the local source of its release (not a claim about any other release):
 *
 *  - Yoast SEO: post meta "_yoast_wpseo_*"; the data of the terms of every taxonomy in ONE option "wpseo_taxonomy_meta" ([taxonomy][term id][field]); site
 *    settings in the options "wpseo_titles" and "wpseo_social"; Yoast Premium redirects in the option "wpseo-premium-redirects-base" (the older
 *    "wpseo-premium-redirects" and "wpseo-premium-redirects-regex" only as a separate legacy read; the "export" options are derived copies).
 *  - Rank Math: post meta and term meta "rank_math_*" (the robots as a list, the focus keyword as a comma separated text, the schema as one row per
 *    schema "rank_math_schema_<Type>"); site settings in the options "rank-math-options-titles" and "rank-math-options-general"; redirects in the table
 *    "<prefix>rank_math_redirections".
 *  - SEOPress: post meta and term meta "_seopress_*" ("yes" on a robots field means the directive is ON, so "_seopress_robots_index" = "yes" is noindex);
 *    site settings in the option "seopress_titles_option_name"; redirects as posts of the type "seopress_404" with post meta "_seopress_redirections_*".
 *  - All in One SEO: the table "<prefix>aioseo_posts" (one row per post, the authority when it exists) and "<prefix>aioseo_terms" (one row per term), the
 *    older post meta mirror "_aioseo_*" (read only when a post has no row AND the mirror is a recognised older format); site settings in the option
 *    "aioseo_options" (a JSON text); redirects in the table "<prefix>aioseo_redirects".
 */
final class Provider {

	public const YOAST    = 'yoast';
	public const RANKMATH = 'rankmath';
	public const SEOPRESS = 'seopress';
	public const AIOSEO   = 'aioseo';

	/**
	 * Every source, in the order the screens list them.
	 */
	public const ALL = array( self::YOAST, self::RANKMATH, self::SEOPRESS, self::AIOSEO );

	/**
	 * What can be imported from a source: the posts, the terms, the site settings and the redirects.
	 */
	public const SCOPE_POSTS     = 'posts';
	public const SCOPE_TERMS     = 'terms';
	public const SCOPE_SETTINGS  = 'settings';
	public const SCOPE_REDIRECTS = 'redirects';
	public const SCOPES          = array( self::SCOPE_POSTS, self::SCOPE_TERMS, self::SCOPE_SETTINGS, self::SCOPE_REDIRECTS );

	/**
	 * The documents an object import can write: the SEO fields, the focus keyphrases (and the cornerstone mark) and the typed schema entries.
	 */
	public const TARGET_SEO    = 'seo';
	public const TARGET_FOCUS  = 'focus';
	public const TARGET_SCHEMA = 'schema';
	public const TARGETS       = array( self::TARGET_SEO, self::TARGET_FOCUS, self::TARGET_SCHEMA );

	/**
	 * The two ways an import treats an own field that already has a value: keep it (the default; the source value is reported as not imported) or
	 * overwrite it with the converted source value.
	 */
	public const KEEP      = 'keep';
	public const OVERWRITE = 'overwrite';
	public const MODES     = array( self::KEEP, self::OVERWRITE );

	/**
	 * Whether the text is a known source identifier.
	 *
	 * @param mixed $provider Candidate.
	 */
	public static function is_known( mixed $provider ): bool {
		return is_string( $provider ) && in_array( $provider, self::ALL, true );
	}

	/**
	 * The name of a source as shown to a person.
	 *
	 * @param string $provider A provider identifier.
	 */
	public static function label( string $provider ): string {
		return match ( $provider ) {
			self::YOAST => 'Yoast SEO',
			self::RANKMATH => 'Rank Math',
			self::SEOPRESS => 'SEOPress',
			self::AIOSEO => 'All in One SEO',
			default => '',
		};
	}
}
