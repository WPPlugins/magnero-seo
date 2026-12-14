<?php
/**
 * What each source's stored data becomes in Magnero SEO, field by field, as the converters do it: the documented mapping a person reads before an import.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * Plain data, for a screen and for the "mapping" tool: one row per stored value of a source, with the scope it is in (posts, terms, settings, redirects), the
 * exact stored name in the source, what it becomes here, and one word of how it comes across:
 *
 *  - "exact": the value means the same thing here and is written as it is;
 *  - "converted": it is written here after a documented conversion (a sentinel read as a switch, a template variable translated, an attachment ID turned into
 *    its address); the note says what the conversion is;
 *  - "conditional": it is imported only under the condition in the note;
 *  - "not_imported": nothing is written for it (no equivalent field, or the live state of the source's own analysis), and a preview says so for every object;
 *    it is a loss, never a silent drop.
 *
 * What every conversion shares, stated once instead of in every row: a missing key, a null, a false and an empty text are kept apart and an unset target field
 * is never filled from a missing key; a field that already has a value here is kept in the mode "keep" and replaced in "overwrite"; a template variable is
 * converted word by word from the dictionary of the source (an exact one as it is, a close one only when the person accepts a different output, an unknown
 * one makes the field be left as it is and names the variable); and a source key with two different values or a value that cannot be read safely refuses the
 * whole object. These rows were written from the converters of this release and the local release of each source; another release may store something else.
 * The table is documentation of the conversions and is checked against nothing at run time: the converters themselves decide every import.
 */
final class MappingTable {

	/**
	 * The rows of one source.
	 *
	 * @param string $provider A Provider identifier.
	 * @return list<array{scope: string, source: string, target: string, kind: string, note: string}>
	 */
	public static function rows( string $provider ): array {
		return match ( $provider ) {
			Provider::YOAST => self::yoast(),
			Provider::RANKMATH => self::rankmath(),
			Provider::SEOPRESS => self::seopress(),
			Provider::AIOSEO => self::aioseo(),
			default => array(),
		};
	}

	/**
	 * One row.
	 *
	 * @param string $scope  Provider::SCOPE_*.
	 * @param string $source The exact stored name.
	 * @param string $target What it becomes here (a field, a document, or "-").
	 * @param string $kind   exact, converted, conditional or not_imported.
	 * @param string $note   A short plain note.
	 * @return array{scope: string, source: string, target: string, kind: string, note: string}
	 */
	private static function row( string $scope, string $source, string $target, string $kind, string $note = '' ): array {
		return array(
			'scope'  => $scope,
			'source' => $source,
			'target' => $target,
			'kind'   => $kind,
			'note'   => $note,
		);
	}

	/**
	 * Yoast SEO.
	 *
	 * @return list<array{scope: string, source: string, target: string, kind: string, note: string}>
	 */
	private static function yoast(): array {
		$p = Provider::SCOPE_POSTS;
		$t = Provider::SCOPE_TERMS;
		$s = Provider::SCOPE_SETTINGS;
		$r = Provider::SCOPE_REDIRECTS;

		return array(
			self::row( $p, '_yoast_wpseo_title', 'title', 'converted', 'Variables %%name%% are translated; unknown variable: the field is left as it is.' ),
			self::row( $p, '_yoast_wpseo_metadesc', 'description', 'converted', 'Same variable rules as the title.' ),
			self::row( $p, '_yoast_wpseo_canonical', 'canonical', 'exact', 'Must be an absolute http(s) address.' ),
			self::row( $p, '_yoast_wpseo_meta-robots-noindex', 'noindex', 'converted', '"0" is the default (nothing imported), "1" is noindex, "2" is an explicit index (noindex false); any other value is refused.' ),
			self::row( $p, '_yoast_wpseo_meta-robots-nofollow', 'nofollow', 'converted', '"0" is the default (nothing imported), "1" is nofollow.' ),
			self::row( $p, '_yoast_wpseo_meta-robots-adv', 'robots_noimageindex, robots_noarchive, robots_nosnippet', 'converted', 'A comma list; a word that is none of these is reported.' ),
			self::row( $p, '_yoast_wpseo_opengraph-title / -description / -image', 'og_title / og_description / og_image', 'converted', 'An image stored only as an attachment ID is converted to its address when it has one (reported).' ),
			self::row( $p, '_yoast_wpseo_twitter-title / -description / -image', 'twitter_title / twitter_description / twitter_image', 'converted', 'Same rule for the image.' ),
			self::row( $p, '_yoast_wpseo_schema_page_type', 'schema_page', 'conditional', 'Only the words WebPage, AboutPage, ContactPage, CollectionPage, ProfilePage; any other word is reported.' ),
			self::row( $p, '_yoast_wpseo_schema_article_type', 'schema_article', 'conditional', 'Only Article, BlogPosting, NewsArticle or none; any other word is reported.' ),
			self::row( $p, '_yoast_wpseo_focuskw', 'focus keyphrase', 'converted', 'Into the focus document (at most 8 words and 100 characters).' ),
			self::row( $p, '_yoast_wpseo_focuskeywords', 'additional keyphrases', 'converted', 'Premium: a JSON list; at most four are kept; the scores are not imported.' ),
			self::row( $p, '_yoast_wpseo_is_cornerstone', 'cornerstone mark', 'converted', '"1" or the older "true" into the cornerstone mark of the focus document.' ),
			self::row( $p, '_yoast_wpseo_bctitle, _yoast_wpseo_redirect, _yoast_wpseo_keywordsynonyms, _yoast_wpseo_primary_category', '-', 'not_imported', 'No equivalent field.' ),
			self::row( $p, '_yoast_wpseo_linkdex, _content_score, _inclusive_language_score, _seo_title_score, _meta_description_score', '-', 'not_imported', 'Live state of the analysis of the source.' ),
			self::row( $t, 'wpseo_taxonomy_meta[taxonomy][term].wpseo_title / wpseo_desc / wpseo_canonical', 'title / description / canonical', 'converted', 'The term data of every taxonomy is ONE option, read up to a size and never unserialized with classes; an option over the size refuses every term.' ),
			self::row( $t, 'wpseo_taxonomy_meta[...].wpseo_noindex', 'noindex', 'converted', '"default" is nothing, "index" is an explicit index, "noindex" is noindex (not the sentinel of a post).' ),
			self::row( $t, 'wpseo_taxonomy_meta[...] social fields', 'og_* / twitter_*', 'converted', 'Same as the post fields.' ),
			self::row( $t, 'wpseo_taxonomy_meta[...] focus keyphrase, cornerstone', '-', 'not_imported', 'A term has no focus document here.' ),
			self::row( $s, 'wpseo_titles.separator', 'separator', 'conditional', 'Only the nine words that stand for one of the ten characters of Magnero SEO.' ),
			self::row( $s, 'wpseo_titles.title-home-wpseo / metadesc-home-wpseo', 'home_title_template / home_description_template', 'converted', 'Variable rules as above.' ),
			self::row( $s, 'wpseo_titles.title-<type> / metadesc-<type> / title-tax-<taxonomy> / metadesc-tax-<taxonomy>', 'post_types / taxonomies entries', 'converted', 'Only the types and taxonomies Magnero SEO handles.' ),
			self::row( $s, 'wpseo_titles.noindex-<type> / noindex-tax-<taxonomy>', 'noindex of the entry', 'conditional', 'Only "noindex" is imported (the default of a type is index).' ),
			self::row( $s, 'wpseo_titles.noindex-author-wpseo / noindex-archive-wpseo', 'noindex_author_archives / noindex_date_archives', 'exact', 'Imported as the source says, true or false.' ),
			self::row( $s, 'everything else of wpseo_titles and wpseo_social (identity, sitemaps, social profiles, schema, breadcrumbs)', '-', 'not_imported', 'The identity of the site is never copied.' ),
			self::row( $r, 'wpseo-premium-redirects-base', 'redirect rules', 'conditional', 'Statuses 301, 302, 307, 308 and 410 only (451, 404 and the like are reported, never turned into 301). A 410 has no target; every other status needs one, and "/" is never invented. A plain origin (the source ignores a trailing slash) becomes TWO exact rules, with and without the slash, each with its own rollback; a regex only when the rule domain accepts the pattern as written. Each rule is judged by the redirect module (valid source, safe regex, no loop or long chain); nothing is labelled exact.' ),
			self::row( $r, 'wpseo-premium-redirects / wpseo-premium-redirects-regex', 'redirect rules', 'conditional', 'Read ONLY when the current option is absent (the older format); the export copies are never read.' ),
		);
	}

	/**
	 * Rank Math.
	 *
	 * @return list<array{scope: string, source: string, target: string, kind: string, note: string}>
	 */
	private static function rankmath(): array {
		$p = Provider::SCOPE_POSTS;
		$t = Provider::SCOPE_TERMS;
		$s = Provider::SCOPE_SETTINGS;
		$r = Provider::SCOPE_REDIRECTS;

		return array(
			self::row( $p, 'rank_math_title / rank_math_description', 'title / description', 'converted', 'Variables %name% are translated; seo_title and seo_description (the source\'s own result of this field) have no equivalent.' ),
			self::row( $p, 'rank_math_canonical_url', 'canonical', 'exact', 'Must be an absolute http(s) address.' ),
			self::row( $p, 'rank_math_robots', 'noindex, nofollow, robots_noarchive, robots_noimageindex, robots_nosnippet', 'converted', 'A list; an empty or invalid list is the defaults (nothing). "index" with "noindex" contradict each other: nothing is imported for noindex and it is reported.' ),
			self::row( $p, 'rank_math_advanced_robots', 'robots_max_snippet, robots_max_video_preview, robots_max_image_preview', 'conditional', 'A value of false is "not set".' ),
			self::row( $p, 'rank_math_facebook_title / _description / _image', 'og_title / og_description / og_image', 'converted', 'An image ID is converted to its address (reported).' ),
			self::row( $p, 'rank_math_twitter_title / _description / _image', 'twitter_title / twitter_description / twitter_image', 'conditional', 'Not imported while rank_math_twitter_use_facebook is "on" (the source does not use them then).' ),
			self::row( $p, 'rank_math_focus_keyword', 'focus keyphrase and additional keyphrases', 'converted', 'A comma separated text: the first is the focus keyphrase.' ),
			self::row( $p, 'rank_math_pillar_content', 'cornerstone mark', 'converted', '"on" is the cornerstone mark.' ),
			self::row( $p, 'rank_math_schema_FAQPage / rank_math_schema_HowTo', 'typed schema entries FAQPage / HowTo', 'converted', 'Read strictly by the typed model; plain text only; the entry gets the default way of proving its content is on the page (reported).' ),
			self::row( $p, 'every other rank_math_schema_<Type>', '-', 'not_imported', 'Reported by name.' ),
			self::row( $p, 'rank_math_breadcrumb_title, rank_math_primary_category, rank_math_rich_snippet', '-', 'not_imported', 'No equivalent field.' ),
			self::row( $p, 'rank_math_seo_score, rank_math_internal_links_processed', '-', 'not_imported', 'Live state of the source.' ),
			self::row( $t, 'the same rank_math_* keys in term meta', 'the same fields', 'converted', 'A term has no focus document, no schema entries here.' ),
			self::row( $s, 'rank-math-options-titles: title_separator, homepage_title, homepage_description, pt_<type>_title / _description, tax_<taxonomy>_title / _description', 'separator and templates', 'converted', 'Only what Magnero SEO has a setting for.' ),
			self::row( $s, 'rank-math-options-titles: pt_<type>_robots, tax_<taxonomy>_robots, author_robots, date_archive_robots, noindex_search', 'noindex of the entry or of the archive', 'conditional', 'A type or taxonomy robots list only counts while its custom_robots is "on"; only "noindex" is imported for a type.' ),
			self::row( $r, 'rank_math_redirections (id, sources, url_to, header_code, status)', 'redirect rules', 'conditional', 'One row can hold several sources, each its own rule. exact and plain become exact rules (a trailing slash is not part of the match in the source, so a plain source becomes two exact rules); regex only when the rule domain accepts the pattern; contains, start and end are NOT imported (reported). The source\'s default of carrying the query string on and its order of trying rules (newest update first) differ from Magnero SEO and are reported. A row that is switched off is imported switched off. Hit counters and the cache table are never read.' ),
		);
	}

	/**
	 * SEOPress.
	 *
	 * @return list<array{scope: string, source: string, target: string, kind: string, note: string}>
	 */
	private static function seopress(): array {
		$p = Provider::SCOPE_POSTS;
		$t = Provider::SCOPE_TERMS;
		$s = Provider::SCOPE_SETTINGS;
		$r = Provider::SCOPE_REDIRECTS;

		return array(
			self::row( $p, '_seopress_titles_title / _seopress_titles_desc', 'title / description', 'converted', 'Variables %%name%% are translated; page and current_pagination have a different output.' ),
			self::row( $p, '_seopress_robots_canonical', 'canonical', 'exact', 'Must be an absolute http(s) address.' ),
			self::row( $p, '_seopress_robots_index', 'noindex', 'converted', '"yes" means noindex is ON (the key is never read as "index is true"); a missing key says nothing and no explicit "index" is invented.' ),
			self::row( $p, '_seopress_robots_follow / _imageindex / _snippet', 'nofollow / robots_noimageindex / robots_nosnippet', 'converted', 'Same sentinel: "yes" is the restriction.' ),
			self::row( $p, '_seopress_social_fb_title / _desc / _img', 'og_title / og_description / og_image', 'converted', 'An image attachment ID is converted to its address (reported).' ),
			self::row( $p, '_seopress_social_twitter_title / _desc / _img', 'twitter_title / twitter_description / twitter_image', 'converted', 'Same rule for the image.' ),
			self::row( $p, '_seopress_analysis_target_kw', 'focus keyphrase and additional keyphrases', 'converted', 'A comma separated text: the first is the focus keyphrase. Posts only.' ),
			self::row( $p, '_seopress_pro_rich_snippets_type / _faq', 'typed schema entry FAQPage', 'converted', 'Only the manual FAQ rich snippet; other types are not imported.' ),
			self::row( $p, '_seopress_robots_primary_cat, _breadcrumbs, _custom_modified_date, _freeze_modified_date, _redirections_*, _analysis_data', '-', 'not_imported', 'No equivalent field or live state of the source; the redirect rules are imported by the redirect import.' ),
			self::row( $t, 'the same _seopress_* keys in term meta (without the keyword key)', 'the same fields', 'converted', 'Same sentinels.' ),
			self::row( $s, 'seopress_titles_option_name: seopress_titles_sep, seopress_titles_home_site_title / _desc, seopress_titles_single_titles[type], seopress_titles_tax_titles[taxonomy]', 'separator and templates', 'converted', 'Only what Magnero SEO has a setting for.' ),
			self::row( $s, 'seopress_titles_option_name: noindex of a type or taxonomy; archives author / date / search noindex', 'noindex of the entry or the archive', 'conditional', 'A type or taxonomy: only "1" (noindex); an archive: "1" is noindex and its absence is index.' ),
			self::row( $r, 'posts of the type seopress_404 with _seopress_redirections_enabled / _enabled_regex / _type / _value / _param', 'redirect rules', 'conditional', 'The title is the source. Statuses 301, 302, 307, 308 and 410 only (404 and 451 are reported, never turned into 301). The query modes ignore, pass and exact are mapped to the nearest mode and reported; "utm" is NOT the same as ignore_except_utm and is not imported. Each rule is judged by the redirect module.' ),
		);
	}

	/**
	 * All in One SEO.
	 *
	 * @return list<array{scope: string, source: string, target: string, kind: string, note: string}>
	 */
	private static function aioseo(): array {
		$p = Provider::SCOPE_POSTS;
		$t = Provider::SCOPE_TERMS;
		$s = Provider::SCOPE_SETTINGS;
		$r = Provider::SCOPE_REDIRECTS;

		return array(
			self::row( $p, 'aioseo_posts.title / description', 'title / description', 'converted', 'THE TABLE ROW IS THE ONLY AUTHORITY when it exists; variables #name are translated.' ),
			self::row( $p, 'aioseo_posts.canonical_url', 'canonical', 'exact', 'Must be an absolute http(s) address.' ),
			self::row( $p, 'aioseo_posts.robots_default and robots_*', 'noindex, nofollow, robots_*', 'conditional', 'While robots_default is true the row uses the defaults of the post type and no robots column is imported (reported); else noindex and nofollow as given (false is an explicit choice), the other switches when true, the maxima only when they differ from the source\'s defaults.' ),
			self::row( $p, 'aioseo_posts.og_title / og_description / og_image_custom_url', 'og_title / og_description / og_image', 'conditional', 'An image only when its type is "custom_image"; the other types are computed by the source and have no stored address (reported).' ),
			self::row( $p, 'aioseo_posts.twitter_title / twitter_description / twitter_image_custom_url', 'twitter_title / twitter_description / twitter_image', 'conditional', 'Not imported while twitter_use_og is true.' ),
			self::row( $p, 'aioseo_posts.focus_keyword and additional_keywords (older: keyphrases)', 'focus keyphrase and additional keyphrases', 'converted', 'A row that only has the older keyphrases JSON is read from it (reported as an older format); the scores are not imported.' ),
			self::row( $p, 'aioseo_posts.pillar_content', 'cornerstone mark', 'converted', 'true is the cornerstone mark.' ),
			self::row( $p, 'aioseo_posts.schema (graphs FAQPage / HowTo)', 'typed schema entries FAQPage / HowTo', 'converted', 'Other graphs, blockGraphs and customGraphs are reported as not imported.' ),
			self::row( $p, 'aioseo_posts.keywords, schema_type, priority, frequency, robots_noodp, seo_score and the other columns', '-', 'not_imported', 'No equivalent field or live state of the source.' ),
			self::row( $p, '_aioseo_title / _description / _og_* / _twitter_* (and the version 3 keys _aioseop_*) in post meta', 'the same fields', 'conditional', 'The older copy is read ONLY when the object has NO table row at all and the copy is a recognised format (reported); a copy that disagrees with a row is reported and the row wins; a NULL column of a row is never filled from the copy; a table that could not be read has no copy standing in for it.' ),
			self::row( $t, 'aioseo_terms (the same columns as posts, without schema and the focus scores)', 'the same fields', 'converted', 'The table row is the authority; the term meta copy only under the same rule.' ),
			self::row( $s, 'aioseo_options.searchAppearance.global.separator / siteTitle / metaDescription; aioseo_options_dynamic.searchAppearance.postTypes[type] / taxonomies[taxonomy] / archives', 'separator and templates, noindex of types, taxonomies and archives', 'conditional', 'A robots choice only counts while its "default" is false; only noindex true is imported for a type or taxonomy.' ),
			self::row( $r, 'aioseo_redirects (id, source_url, target_url, type, query_param, custom_rules, regex, ignore_slash, ignore_case, enabled)', 'redirect rules', 'conditional', 'A rule with extra conditions (custom_rules) is not imported. ignore_slash (true by default) has no flag here: such a rule becomes two exact rules (with and without the slash). query_param ignore, pass and exact are mapped to the nearest mode and reported; "utm" is NOT ignore_except_utm and is not imported; an empty or repeated query in the source means something else than here (reported). The derived hash and match columns are never used in place of the source. Statuses as for the other sources.' ),
		);
	}
}
