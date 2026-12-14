<?php
/**
 * The words shown for analysis rules, statuses, jobs and error codes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\Finding;
use MagneroSEO\Domain\Analysis\RuleCatalog;
use MagneroSEO\Infrastructure\Queue\Job;

/**
 * Every sentence a person reads about the analysis, made from codes and evidence at the moment of display, so that stored results
 * hold no prose and can be translated. A finding's text takes its numbers from the evidence stored with it.
 */
final class Messages {

	/**
	 * The name of a rule group.
	 *
	 * @param string $group A RuleCatalog group.
	 */
	public static function group( string $group ): string {
		return match ( $group ) {
			RuleCatalog::GROUP_KEYWORD => __( 'Focus keyphrase', 'magnero-seo' ),
			RuleCatalog::GROUP_META => __( 'Title, description and address', 'magnero-seo' ),
			RuleCatalog::GROUP_CONTENT => __( 'Text and structure', 'magnero-seo' ),
			RuleCatalog::GROUP_READABILITY => __( 'Readability', 'magnero-seo' ),
			RuleCatalog::GROUP_LINKS => __( 'Links', 'magnero-seo' ),
			RuleCatalog::GROUP_IMAGES => __( 'Images', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The word for a finding status.
	 *
	 * @param string $status A Finding status.
	 */
	public static function status( string $status ): string {
		return match ( $status ) {
			Finding::GOOD => __( 'Good', 'magnero-seo' ),
			Finding::WARNING => __( 'Warning', 'magnero-seo' ),
			Finding::PROBLEM => __( 'Problem', 'magnero-seo' ),
			default => __( 'Hint', 'magnero-seo' ),
		};
	}

	/**
	 * The word for the label of a whole result: a score band, or "No score" when every check that counts was switched off or none applied (never a number that is not there).
	 *
	 * @param string $label An AnalysisResult label.
	 */
	public static function result_label( string $label ): string {
		return 'unavailable' === $label ? __( 'No score', 'magnero-seo' ) : self::status( $label );
	}

	/**
	 * The badge tone class of a status or result label.
	 *
	 * @param string $status A Finding status or an AnalysisResult label.
	 */
	public static function tone( string $status ): string {
		return match ( $status ) {
			Finding::GOOD => 'is-success',
			Finding::WARNING => 'is-warning',
			Finding::PROBLEM => 'is-danger',
			default => '',
		};
	}

	/**
	 * The name of a rule.
	 *
	 * @param string $id Rule id.
	 */
	public static function rule( string $id ): string {
		return match ( $id ) {
			'keyphrase_set' => __( 'Focus keyphrase', 'magnero-seo' ),
			'keyword_in_title' => __( 'Keyphrase in the title', 'magnero-seo' ),
			'keyword_in_description' => __( 'Keyphrase in the description', 'magnero-seo' ),
			'keyword_in_slug' => __( 'Keyphrase in the address', 'magnero-seo' ),
			'keyword_in_intro' => __( 'Keyphrase in the introduction', 'magnero-seo' ),
			'keyword_density' => __( 'Keyphrase density', 'magnero-seo' ),
			'keyword_distribution' => __( 'Keyphrase distribution', 'magnero-seo' ),
			'keyword_in_headings' => __( 'Keyphrase in subheadings', 'magnero-seo' ),
			'keyword_in_image_alt' => __( 'Keyphrase in image alt text', 'magnero-seo' ),
			'secondary_keyphrases' => __( 'Additional keyphrases', 'magnero-seo' ),
			'keyword_reuse' => __( 'Keyphrase used on other pages', 'magnero-seo' ),
			'reuse_scope' => __( 'Keyphrase look-up on other pages', 'magnero-seo' ),
			'readability_scope' => __( 'Readability checks', 'magnero-seo' ),
			'seo_title_length' => __( 'Title length', 'magnero-seo' ),
			'meta_description_length' => __( 'Description length', 'magnero-seo' ),
			'slug_length' => __( 'Address length', 'magnero-seo' ),
			'content_length' => __( 'Text length', 'magnero-seo' ),
			'subheadings' => __( 'Subheadings', 'magnero-seo' ),
			'heading_order' => __( 'Heading order', 'magnero-seo' ),
			'empty_headings' => __( 'Empty headings', 'magnero-seo' ),
			'h1_in_content' => __( 'Main heading in the text', 'magnero-seo' ),
			'images_present' => __( 'Images', 'magnero-seo' ),
			'sentence_length' => __( 'Average sentence length', 'magnero-seo' ),
			'long_sentences' => __( 'Long sentences', 'magnero-seo' ),
			'paragraph_length' => __( 'Paragraph length', 'magnero-seo' ),
			'transition_words' => __( 'Transition words', 'magnero-seo' ),
			'sentence_variety' => __( 'Sentence variety', 'magnero-seo' ),
			'internal_links' => __( 'Internal links', 'magnero-seo' ),
			'external_links' => __( 'External links', 'magnero-seo' ),
			'anchor_quality' => __( 'Link texts', 'magnero-seo' ),
			'image_alt' => __( 'Image alt text', 'magnero-seo' ),
			default => $id,
		};
	}

	/**
	 * The sentence for a finding: what was found and, unless it is good, what to do.
	 *
	 * @param Finding $finding The finding.
	 */
	public static function finding( Finding $finding ): string {
		$text = self::template( $finding );

		return '' === $text ? $finding->id : strtr( $text, self::tokens( $finding->evidence ) );
	}

	/**
	 * The tokens of a finding's evidence, formatted for display.
	 *
	 * @param array<string, int|float|string|bool|array<int, int>> $evidence The evidence.
	 * @return array<string, string>
	 */
	private static function tokens( array $evidence ): array {
		$tokens = array();

		foreach ( $evidence as $name => $value ) {
			if ( is_bool( $value ) ) {
				$text = $value ? __( 'yes', 'magnero-seo' ) : __( 'no', 'magnero-seo' );
			} elseif ( is_int( $value ) ) {
				$text = number_format_i18n( $value );
			} elseif ( is_float( $value ) ) {
				$text = number_format_i18n( $value, 1 );
			} elseif ( is_array( $value ) ) {
				$text = implode( ', ', array_map( 'strval', $value ) );
			} elseif ( 'language' === $name ) {
				$text = self::language( $value );
			} else {
				$text = $value;
			}

			$tokens[ '{' . $name . '}' ] = $text;
		}

		return $tokens;
	}

	/**
	 * The sentence of a finding with {tokens} for its evidence.
	 *
	 * @param Finding $finding The finding.
	 */
	private static function template( Finding $finding ): string {
		$good = Finding::GOOD === $finding->status;
		$bad  = Finding::PROBLEM === $finding->status;

		return match ( $finding->id ) {
			'keyphrase_set' => true === ( $finding->evidence['set'] ?? false )
				? __( 'A focus keyphrase is set, so the keyphrase checks below apply.', 'magnero-seo' )
				: __( 'No focus keyphrase is set. Add one to switch on the keyphrase checks; they are left out of the score until then.', 'magnero-seo' ),
			'keyword_in_title' => $good
				? __( 'The title that is shown to search engines contains the keyphrase.', 'magnero-seo' )
				: ( $bad ? __( 'Neither the title shown to search engines nor the post title contains the keyphrase.', 'magnero-seo' ) : __( 'Only the post title contains the keyphrase; the title shown to search engines does not.', 'magnero-seo' ) ),
			'keyword_in_description' => $good
				? __( 'The meta description contains the keyphrase.', 'magnero-seo' )
				: ( true === ( $finding->evidence['description_empty'] ?? false ) ? __( 'There is no meta description, so it cannot contain the keyphrase.', 'magnero-seo' ) : __( 'The meta description does not contain the keyphrase.', 'magnero-seo' ) ),
			'keyword_in_slug' => $good
				? __( 'The address contains every word of the keyphrase.', 'magnero-seo' )
				: __( 'The address contains {matched} of the {words} words of the keyphrase.', 'magnero-seo' ),
			'keyword_in_intro' => $good
				? __( 'The keyphrase appears in the first {intro_words} words.', 'magnero-seo' )
				: __( 'The keyphrase does not appear in the first {intro_words} words; readers and search engines look there first.', 'magnero-seo' ),
			'keyword_density' => self::density_text( $finding ),
			'keyword_distribution' => $good
				? __( 'The keyphrase appears in {segments_with} of {segments} equal parts of the text.', 'magnero-seo' )
				: __( 'The keyphrase appears in only {segments_with} of {segments} equal parts of the text; spread it more evenly.', 'magnero-seo' ),
			'keyword_in_headings' => $good
				? __( '{with_keyphrase} of {headings} subheadings contain the keyphrase.', 'magnero-seo' )
				: __( 'None of the {headings} subheadings contains the keyphrase.', 'magnero-seo' ),
			'keyword_in_image_alt' => $good
				? __( '{with_keyphrase} of {images_with_alt} image alt texts contain the keyphrase.', 'magnero-seo' )
				: __( 'None of the {images_with_alt} image alt texts contains the keyphrase.', 'magnero-seo' ),
			'secondary_keyphrases' => __( '{found} of {total} additional keyphrases appear in the text, title or description.', 'magnero-seo' ),
			'keyword_reuse' => self::reuse_text( $finding ),
			'reuse_scope' => __( 'The look-up for other pages with this focus keyphrase stopped before it had looked at every page and found none, so it cannot say that no other page uses it.', 'magnero-seo' ),
			'readability_scope' => self::readability_text( $finding ),
			'seo_title_length' => $good
				? __( 'The title is {length} characters long, inside the usual {min} to {max}.', 'magnero-seo' )
				: __( 'The title is {length} characters long; {min} to {max} avoids a title that is cut short or too thin.', 'magnero-seo' ),
			'meta_description_length' => $good
				? __( 'The meta description is {length} characters long, inside the usual {min} to {max}.', 'magnero-seo' )
				: __( 'The meta description is {length} characters long; {min} to {max} is the usual range.', 'magnero-seo' ),
			'slug_length' => $good
				? __( 'The address ends in a short name ({length} characters).', 'magnero-seo' )
				: __( 'The address name is {length} characters long; under {max} is easier to read and share.', 'magnero-seo' ),
			'content_length' => self::length_text( $finding ),
			'subheadings' => $good
				? __( 'The text of {words} words has {subheadings} subheadings.', 'magnero-seo' )
				: __( 'The text of {words} words has {subheadings} subheadings; about {needed} help readers find their way.', 'magnero-seo' ),
			'heading_order' => $good
				? __( 'The headings go down one level at a time.', 'magnero-seo' )
				: __( 'The headings skip a level {jumps} times (for example from h2 to h4).', 'magnero-seo' ),
			'empty_headings' => $good
				? __( 'No heading is empty.', 'magnero-seo' )
				: __( '{empty} headings have no text.', 'magnero-seo' ),
			'h1_in_content' => $good
				? __( 'The text does not add a second main heading.', 'magnero-seo' )
				: __( 'The text contains {count} main headings (h1); the title of the page already is one.', 'magnero-seo' ),
			'images_present' => $good
				? __( 'The page has {images} images.', 'magnero-seo' )
				: __( 'A text this long usually reads better with at least one image.', 'magnero-seo' ),
			'sentence_length' => $good
				? __( 'Sentences average {average} words over {sentences} sentences.', 'magnero-seo' )
				: __( 'Sentences average {average} words; about 20 or fewer read more easily.', 'magnero-seo' ),
			'long_sentences' => $good
				? __( '{long} of {sentences} sentences are longer than {limit} words ({share} percent).', 'magnero-seo' )
				: __( '{long} of {sentences} sentences are longer than {limit} words ({share} percent); shorten some.', 'magnero-seo' ),
			'paragraph_length' => $good
				? __( 'No paragraph is longer than {limit} words.', 'magnero-seo' )
				: __( '{long} of {paragraphs} paragraphs are longer than {limit} words; split them.', 'magnero-seo' ),
			'transition_words' => self::transition_text( $finding ),
			'sentence_variety' => $good
				? __( 'Consecutive sentences do not start alike.', 'magnero-seo' )
				: __( 'Up to {longest_run} consecutive sentences start with the same word.', 'magnero-seo' ),
			'internal_links' => $good
				? __( 'The text links to {internal} pages of this site.', 'magnero-seo' )
				: __( 'The text links to no other page of this site.', 'magnero-seo' ),
			'external_links' => $good
				? __( 'The text links to {external} other sites.', 'magnero-seo' )
				: __( 'The text links to no other site; a source or reference can add trust.', 'magnero-seo' ),
			'anchor_quality' => $good
				? __( 'All {links} link texts say where they lead.', 'magnero-seo' )
				: __( '{weak} of {links} link texts say little ({empty} empty, {generic} generic such as "click here").', 'magnero-seo' ),
			'image_alt' => $good
				? __( 'All described images have a useful alt text.', 'magnero-seo' )
				: __( 'Of {images} images, {missing} have no alt text and {weak} have a weak one; decorative images ({decorative}) are left out.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The name of a language of the readability rules.
	 *
	 * @param string $code "tr" or "en".
	 */
	public static function language( string $code ): string {
		return match ( $code ) {
			'tr' => __( 'Turkish', 'magnero-seo' ),
			'en' => __( 'English', 'magnero-seo' ),
			default => $code,
		};
	}

	/**
	 * The sentence of the keyphrase reuse rule. It names how many other PUBLIC pages use the keyphrase and nothing else: a stored result holds no page (ANA-08), and an older
	 * result that still holds a list of IDs is not read for one.
	 *
	 * @param Finding $finding The finding.
	 */
	private static function reuse_text( Finding $finding ): string {
		if ( Finding::GOOD === $finding->status ) {
			return __( 'No other public page uses this focus keyphrase.', 'magnero-seo' );
		}

		return false === ( $finding->evidence['complete'] ?? true )
			? __( 'At least {count} other public pages use this focus keyphrase (the look-up did not cover every page); they may compete with this one.', 'magnero-seo' )
			: __( '{count} other public pages use this focus keyphrase; they may compete with this one.', 'magnero-seo' );
	}

	/**
	 * The sentence of the note on the readability checks: they ran, or why none did.
	 *
	 * @param Finding $finding The finding.
	 */
	private static function readability_text( Finding $finding ): string {
		return match ( (string) ( $finding->evidence['state'] ?? '' ) ) {
			'applies' => __( 'The readability checks were made for {language} text of {words} words.', 'magnero-seo' ),
			'unsupported_language' => __( 'The readability checks are written for Turkish and English text, and the language of this content ({locale}) is neither, so none of them was made. This says nothing about how easy the text is to read.', 'magnero-seo' ),
			'too_short' => __( 'The text has {words} words; the readability checks need at least {min} to say anything and were not made.', 'magnero-seo' ),
			'list_dominated' => __( 'About {share} percent of the text is list items, where sentence and paragraph length say little, so the readability checks were not made.', 'magnero-seo' ),
			'table_dominated' => __( 'About {share} percent of the text is table cells, where sentence and paragraph length say little, so the readability checks were not made.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The sentence of the transition words rule, with the words of the language the text was read in.
	 *
	 * @param Finding $finding The finding.
	 */
	private static function transition_text( Finding $finding ): string {
		if ( Finding::GOOD === $finding->status ) {
			return __( '{with} of {sentences} sentences contain a transition word ({share} percent).', 'magnero-seo' );
		}

		return 'tr' === ( $finding->evidence['language'] ?? '' )
			? __( 'Only {with} of {sentences} sentences contain a transition word ({share} percent); words such as "ancak" or "çünkü" connect ideas.', 'magnero-seo' )
			: __( 'Only {with} of {sentences} sentences contain a transition word ({share} percent); words such as "however" or "because" connect ideas.', 'magnero-seo' );
	}

	/**
	 * The sentence of the density rule.
	 *
	 * @param Finding $finding The finding.
	 */
	private static function density_text( Finding $finding ): string {
		$count = (int) ( $finding->evidence['count'] ?? 0 );

		if ( 0 === $count ) {
			return __( 'The keyphrase does not appear in the text.', 'magnero-seo' );
		}

		return Finding::GOOD === $finding->status
			? __( 'The keyphrase appears {count} times ({exact} exact, {inflected} with a suffix): {density} percent of the words.', 'magnero-seo' )
			: __( 'The keyphrase appears {count} times ({exact} exact, {inflected} with a suffix): {density} percent of the words; about 0.5 to 2.5 percent reads naturally.', 'magnero-seo' );
	}

	/**
	 * The sentence of the text length rule.
	 *
	 * @param Finding $finding The finding.
	 */
	private static function length_text( Finding $finding ): string {
		$corner = true === ( $finding->evidence['cornerstone'] ?? false );

		if ( Finding::GOOD === $finding->status ) {
			return $corner
				? __( 'The cornerstone text has {words} words ({min} or more expected).', 'magnero-seo' )
				: __( 'The text has {words} words ({min} or more expected).', 'magnero-seo' );
		}

		return $corner
			? __( 'The cornerstone text has {words} words; a pillar page is expected to have {min} or more.', 'magnero-seo' )
			: __( 'The text has {words} words; {min} or more are expected.', 'magnero-seo' );
	}

	/**
	 * The words for the local state of a link target (LNK-08).
	 *
	 * @param string $state A TargetInfo state code.
	 */
	public static function target_state( string $state ): string {
		return match ( $state ) {
			'p' => __( 'Public page', 'magnero-seo' ),
			'n' => __( 'Public, but set to noindex', 'magnero-seo' ),
			'd' => __( 'Not public (draft, private, pending or scheduled)', 'magnero-seo' ),
			't' => __( 'In the trash', 'magnero-seo' ),
			'x' => __( 'Password protected', 'magnero-seo' ),
			'r' => __( 'Redirected', 'magnero-seo' ),
			'f' => __( 'File', 'magnero-seo' ),
			'u' => __( 'Unknown here (an archive, a file, or a page that is gone)', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The badge tone of a link target state.
	 *
	 * @param string $state A TargetInfo state code.
	 */
	public static function target_tone( string $state ): string {
		return match ( $state ) {
			'p', 'f' => 'is-success',
			'n', 'r', 'u' => 'is-warning',
			'd', 't', 'x' => 'is-danger',
			default => '',
		};
	}

	/**
	 * The words for what is wrong with an anchor text.
	 *
	 * @param string $problem An AnchorQuality code.
	 */
	public static function anchor_problem( string $problem ): string {
		return match ( $problem ) {
			'empty' => __( 'No text', 'magnero-seo' ),
			'generic' => __( 'Generic text', 'magnero-seo' ),
			'url' => __( 'The address as text', 'magnero-seo' ),
			'long' => __( 'Too long', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The words for a link flag.
	 *
	 * @param string $flag An Edge flag.
	 */
	public static function link_flag( string $flag ): string {
		return match ( $flag ) {
			'nofollow' => 'nofollow',
			'sponsored' => 'sponsored',
			'ugc' => 'ugc',
			'blank' => __( 'new tab', 'magnero-seo' ),
			'file' => __( 'file', 'magnero-seo' ),
			'scheme_differs' => __( 'http/https differs from the site', 'magnero-seo' ),
			'www_variant' => __( 'www variant of this site', 'magnero-seo' ),
			'looks_like_host' => __( 'a host written without http://', 'magnero-seo' ),
			'credentials' => __( 'user name in the address', 'magnero-seo' ),
			'tracking_query' => __( 'tracking parameters', 'magnero-seo' ),
			default => $flag,
		};
	}

	/**
	 * The words for an image alt or title code.
	 *
	 * @param string $code An ImageAudit code.
	 */
	public static function image_code( string $code ): string {
		return match ( $code ) {
			'alt_missing' => __( 'No alt attribute', 'magnero-seo' ),
			'alt_empty' => __( 'Empty alt (decorative)', 'magnero-seo' ),
			'alt_short' => __( 'Alt text too short', 'magnero-seo' ),
			'alt_filename' => __( 'Alt text looks like a file name', 'magnero-seo' ),
			'alt_generic' => __( 'Alt text is generic', 'magnero-seo' ),
			'alt_long' => __( 'Alt text too long', 'magnero-seo' ),
			'alt_repeated' => __( 'Alt text repeats one word', 'magnero-seo' ),
			'title_missing' => __( 'No title attribute', 'magnero-seo' ),
			'title_short' => __( 'Title too short', 'magnero-seo' ),
			'title_filename' => __( 'Title looks like a file name', 'magnero-seo' ),
			'title_same_as_alt' => __( 'Title repeats the alt text', 'magnero-seo' ),
			default => $code,
		};
	}

	/**
	 * The name of an audit rule.
	 *
	 * @param string $rule Audit rule id.
	 */
	public static function audit_rule( string $rule ): string {
		return match ( $rule ) {
			'site_hidden' => __( 'The site asks search engines to stay away', 'magnero-seo' ),
			'meta_title_missing' => __( 'The page has no title', 'magnero-seo' ),
			'other_seo_plugin' => __( 'Another SEO plugin is in charge', 'magnero-seo' ),
			'canonical_offsite' => __( 'The canonical address is on another site', 'magnero-seo' ),
			'orphan' => __( 'No other post links to the page', 'magnero-seo' ),
			'image_alt_missing' => __( 'Images without an alt attribute', 'magnero-seo' ),
			'meta_description_missing' => __( 'The page has no meta description', 'magnero-seo' ),
			'metadata_off' => __( 'The Metadata module is off', 'magnero-seo' ),
			'thin_content' => __( 'Very little text', 'magnero-seo' ),
			'link_target_not_public' => __( 'Links to pages that are not public', 'magnero-seo' ),
			'meta_title_length' => __( 'Title length outside the usual range', 'magnero-seo' ),
			'analysis_problem' => __( 'The content analysis found many problems', 'magnero-seo' ),
			'permalinks_plain' => __( 'Addresses have no readable names', 'magnero-seo' ),
			'keyword_reused' => __( 'The focus keyphrase is used on other pages', 'magnero-seo' ),
			'not_https' => __( 'The site address does not use https', 'magnero-seo' ),
			'noindex_published' => __( 'A published page is set to noindex', 'magnero-seo' ),
			'canonical_custom' => __( 'A custom canonical address is set', 'magnero-seo' ),
			'meta_description_length' => __( 'Description length outside the usual range', 'magnero-seo' ),
			'link_target_unknown' => __( 'Links to addresses this site does not know', 'magnero-seo' ),
			'link_target_redirected' => __( 'Links that go through a redirect', 'magnero-seo' ),
			'link_target_noindex' => __( 'Links to pages set to noindex', 'magnero-seo' ),
			'link_text_weak' => __( 'Weak link texts', 'magnero-seo' ),
			'image_alt_weak' => __( 'Images with a weak alt text', 'magnero-seo' ),
			'sitemap_off' => __( 'The Sitemap module is off', 'magnero-seo' ),
			'robots_file_physical' => __( 'A robots.txt file exists next to WordPress', 'magnero-seo' ),
			'home_site_host_differs' => __( 'The WordPress address and the site address are on different hosts', 'magnero-seo' ),
			'social_off' => __( 'The Social module is off', 'magnero-seo' ),
			'schema_off' => __( 'The Schema module is off', 'magnero-seo' ),
			'redirects_off' => __( 'The Redirects module is off', 'magnero-seo' ),
			'wp_cron_disabled' => __( 'WP-Cron is switched off', 'magnero-seo' ),
			default => $rule,
		};
	}

	/**
	 * What an audit rule means and what to do about it.
	 *
	 * @param string $rule Audit rule id.
	 */
	public static function audit_help( string $rule ): string {
		return match ( $rule ) {
			'site_hidden' => __( 'Settings, Reading has "Discourage search engines from indexing this site" on. Nothing on the site will be indexed while it is.', 'magnero-seo' ),
			'meta_title_missing' => __( 'The title that would be printed in the page head is empty. Set a title or a title template.', 'magnero-seo' ),
			'other_seo_plugin' => __( 'A full SEO plugin is active, so Magnero SEO leaves the head output to it. Keep one plugin in charge.', 'magnero-seo' ),
			'canonical_offsite' => __( 'The page declares a canonical address on a different host, which asks search engines to prefer that page. Check that this is intended.', 'magnero-seo' ),
			'orphan' => __( 'No other post links to this page in its text. Links in menus and widgets are not counted. Needs a finished link scan.', 'magnero-seo' ),
			'image_alt_missing' => __( 'Images in the text have no alt attribute. Add one, or an empty alt (alt="") for pure decoration.', 'magnero-seo' ),
			'meta_description_missing' => __( 'No meta description is printed for this page. Search engines then pick text themselves.', 'magnero-seo' ),
			'metadata_off' => __( 'Titles, descriptions, canonical and robots tags of this plugin are not printed.', 'magnero-seo' ),
			'thin_content' => __( 'The stored text has under 150 words. Needs a content analysis result.', 'magnero-seo' ),
			'link_target_not_public' => __( 'A link points at a draft, a private or scheduled post, a password protected post, or a trashed post. Visitors will not get that page.', 'magnero-seo' ),
			'meta_title_length' => __( 'The title printed in the head is shorter than 15 or longer than 70 characters.', 'magnero-seo' ),
			'analysis_problem' => __( 'The stored content analysis scored this page as a problem. Needs a content analysis result.', 'magnero-seo' ),
			'permalinks_plain' => __( 'Settings, Permalinks uses plain addresses (?p=123). Readable names are easier to read and share.', 'magnero-seo' ),
			'keyword_reused' => __( 'Another published page has the same focus keyphrase, so the two pages may compete. Needs a content analysis result.', 'magnero-seo' ),
			'not_https' => __( 'The site address starts with http://. Use https.', 'magnero-seo' ),
			'noindex_published' => __( 'The page is published but asks not to be indexed. Intended for thank-you pages and the like; check that it is.', 'magnero-seo' ),
			'canonical_custom' => __( 'The page declares a canonical address other than its own, on this site.', 'magnero-seo' ),
			'meta_description_length' => __( 'The description is shorter than 30 or longer than 200 characters.', 'magnero-seo' ),
			'link_target_unknown' => __( 'A link points at an address that matches no post, term or file this site knows. It may be an archive, a file or a missing page; no request was made to find out.', 'magnero-seo' ),
			'link_target_redirected' => __( 'A link goes through a redirect (an own redirect rule, or WordPress correcting the address). Linking to the final address is cleaner.', 'magnero-seo' ),
			'link_target_noindex' => __( 'A link points at a page that asks not to be indexed.', 'magnero-seo' ),
			'link_text_weak' => __( 'Link texts that are empty, generic, an address, or very long.', 'magnero-seo' ),
			'image_alt_weak' => __( 'Alt texts that are too short, a file name, a generic word, too long, or repeat one word.', 'magnero-seo' ),
			'sitemap_off' => __( 'This plugin serves no sitemap; WordPress keeps its own.', 'magnero-seo' ),
			'robots_file_physical' => __( 'The web server serves that file as it is, so the sitemap line cannot be added to robots.txt for you. Add it yourself.', 'magnero-seo' ),
			'home_site_host_differs' => __( 'Settings, General has two addresses on different hosts. This is normal only for some setups.', 'magnero-seo' ),
			'social_off' => __( 'Open Graph and Twitter tags of this plugin are not printed.', 'magnero-seo' ),
			'schema_off' => __( 'Structured data of this plugin is not printed.', 'magnero-seo' ),
			'redirects_off' => __( 'Redirect rules and 404 tracking of this plugin are not active.', 'magnero-seo' ),
			'wp_cron_disabled' => __( 'Background batches only run when a server cron calls wp-cron.php, or by hand.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The word for an audit severity.
	 *
	 * @param string $severity An AuditCatalog severity.
	 */
	public static function audit_severity( string $severity ): string {
		return match ( $severity ) {
			'critical' => __( 'Critical', 'magnero-seo' ),
			'warning' => __( 'Warning', 'magnero-seo' ),
			default => __( 'Hint', 'magnero-seo' ),
		};
	}

	/**
	 * The badge tone of an audit severity.
	 *
	 * @param string $severity An AuditCatalog severity.
	 */
	public static function audit_tone( string $severity ): string {
		return match ( $severity ) {
			'critical' => 'is-danger',
			'warning' => 'is-warning',
			default => '',
		};
	}

	/**
	 * The name of an audit category.
	 *
	 * @param string $category An AuditCatalog category.
	 */
	public static function audit_category( string $category ): string {
		return match ( $category ) {
			'indexing' => __( 'Indexing', 'magnero-seo' ),
			'metadata' => __( 'Metadata', 'magnero-seo' ),
			'content' => __( 'Content', 'magnero-seo' ),
			'links' => __( 'Links', 'magnero-seo' ),
			'images' => __( 'Images', 'magnero-seo' ),
			default => __( 'Site', 'magnero-seo' ),
		};
	}

	/**
	 * What a check that needs a live request would do. These checks are not run.
	 *
	 * @param string $check An AuditCatalog::HTTP_CHECKS id.
	 */
	public static function live_check( string $check ): string {
		return match ( $check ) {
			'live_canonical' => __( 'Compare the canonical tag the live page really prints with the stored decision', 'magnero-seo' ),
			'live_robots_txt' => __( 'Read the real /robots.txt the web server answers with', 'magnero-seo' ),
			'live_sitemap_status' => __( 'Request the sitemap and check its status and content', 'magnero-seo' ),
			'live_status_codes' => __( 'Crawl pages and record their HTTP status codes', 'magnero-seo' ),
			'live_redirect_chains' => __( 'Follow redirects and check their length', 'magnero-seo' ),
			'live_structured_data' => __( 'Parse the structured data the live page really prints', 'magnero-seo' ),
			'live_mixed_content' => __( 'Find insecure http:// resources on https pages', 'magnero-seo' ),
			default => $check,
		};
	}

	/**
	 * The word for a job status.
	 *
	 * @param string $status A Job status.
	 */
	public static function job_status( string $status ): string {
		return match ( $status ) {
			Job::QUEUED => __( 'Waiting', 'magnero-seo' ),
			Job::RUNNING => __( 'Running', 'magnero-seo' ),
			Job::COMPLETED => __( 'Finished', 'magnero-seo' ),
			Job::CANCELLED => __( 'Cancelled', 'magnero-seo' ),
			Job::FAILED => __( 'Failed', 'magnero-seo' ),
			default => $status,
		};
	}

	/**
	 * The badge tone class of a job status.
	 *
	 * @param string $status A Job status.
	 */
	public static function job_tone( string $status ): string {
		return match ( $status ) {
			Job::COMPLETED => 'is-success',
			Job::QUEUED => 'is-warning',
			Job::FAILED => 'is-danger',
			default => '',
		};
	}

	/**
	 * The name of the way a text was read: the adapter of the render (ADM-10) or the saved text.
	 *
	 * @param string $adapter An adapter id of RenderProvenance.
	 */
	public static function render_adapter( string $adapter ): string {
		return match ( $adapter ) {
			'standard' => __( 'WordPress blocks and shortcodes', 'magnero-seo' ),
			'elementor' => __( 'Elementor', 'magnero-seo' ),
			'divi' => __( 'Divi', 'magnero-seo' ),
			'stored' => __( 'Saved text', 'magnero-seo' ),
			default => $adapter,
		};
	}

	/**
	 * The word for how much of a page the analysed text covers.
	 *
	 * @param string $coverage A RenderProvenance coverage.
	 */
	public static function coverage( string $coverage ): string {
		return match ( $coverage ) {
			'full' => __( 'Full', 'magnero-seo' ),
			'partial' => __( 'Partial', 'magnero-seo' ),
			'stored' => __( 'Saved text only', 'magnero-seo' ),
			default => $coverage,
		};
	}

	/**
	 * The badge tone class of a coverage.
	 *
	 * @param string $coverage A RenderProvenance coverage.
	 */
	public static function coverage_tone( string $coverage ): string {
		return match ( $coverage ) {
			'full' => 'is-success',
			'partial' => 'is-warning',
			default => '',
		};
	}

	/**
	 * Why the text that was analysed is partial, or what a result of the saved text means. Every sentence says what is missing and what the result therefore cannot say.
	 *
	 * @param string $reason A RenderProvenance reason code (empty for none).
	 */
	public static function coverage_reason( string $reason ): string {
		return match ( $reason ) {
			'' => '',
			'builder_unverified' => __( 'The page builder\'s own output was read, but this plugin has not been checked against the installed version of the builder, so the text is not called complete.', 'magnero-seo' ),
			'unresolved_shortcodes' => __( 'Some shortcodes or builder tags stayed unexpanded in the text, so what they would print is missing from the analysis.', 'magnero-seo' ),
			'output_truncated' => __( 'The rendered text is longer than the limit of the analysis and was cut; the end of the page was not analysed.', 'magnero-seo' ),
			'input_truncated' => __( 'The saved content is longer than the limit of the analysis and was cut; the end of the page was not analysed.', 'magnero-seo' ),
			'too_many_blocks', 'too_many_shortcodes' => __( 'The content has more blocks or shortcodes than one analysis renders, so the saved text was read instead, without the output of its shortcodes.', 'magnero-seo' ),
			'elementor_inactive', 'elementor_not_ready', 'elementor_api_missing' => __( 'Elementor cannot render this page now, so the saved text was read instead; it does not hold what Elementor prints.', 'magnero-seo' ),
			'divi_framework_not_loaded', 'divi_blocks_not_registered' => __( 'Divi cannot render this page now, so the saved text was read instead; it does not hold what Divi prints.', 'magnero-seo' ),
			'elementor_state_not_restored' => __( 'Elementor did not return to its earlier state after the render, so the rendered text was thrown away and the saved text was read instead.', 'magnero-seo' ),
			'elementor_state_unproven' => __( 'An earlier Elementor render in this run ended in an error or could not be put back, so Elementor\'s own state is not known to be intact and no further Elementor page is rendered in this run; the saved text was read instead.', 'magnero-seo' ),
			'context_not_restored' => __( 'The state of the request could not be put back after the render, so the rendered text was thrown away and the saved text was read instead.', 'magnero-seo' ),
			'render_reentrant' => __( 'A render was asked for while another one was running, so the saved text was read instead.', 'magnero-seo' ),
			'render_error', 'render_declined', 'adapter_error', 'adapter_unavailable', 'renderer_missing', 'no_adapter' => __( 'The page could not be rendered, so the saved text was read instead; it does not hold what the shortcodes and blocks print.', 'magnero-seo' ),
			'deadline_reached' => __( 'The time of the batch ran out before this page was rendered, so the saved text was read instead.', 'magnero-seo' ),
			'dependency_unavailable' => __( 'The rendering dependencies could not be verified, so the saved text was read instead; shortcode and dynamic block output is not included.', 'magnero-seo' ),
			default => __( 'The text of this page is not complete.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a refusal code of a change of the analysis policy.
	 *
	 * @param string $code A PolicyDocument error code.
	 */
	public static function policy_error( string $code ): string {
		return match ( $code ) {
			'unknown_rule' => __( 'This rule does not exist.', 'magnero-seo' ),
			'not_configurable' => __( 'This rule is a note and has no score to set.', 'magnero-seo' ),
			'duplicate_rule' => __( 'This rule was given twice.', 'magnero-seo' ),
			'invalid_enabled' => __( 'The switch of this rule must be on or off.', 'magnero-seo' ),
			'invalid_weight' => __( 'The weight must be a whole number from 0 to 100.', 'magnero-seo' ),
			'invalid_mode' => __( 'The way the text is read must be "rendered" or "stored".', 'magnero-seo' ),
			'invalid_auto' => __( 'The automatic analysis must be on or off.', 'magnero-seo' ),
			'unknown_key' => __( 'A setting that does not exist was given.', 'magnero-seo' ),
			'too_many' => __( 'Too many rules were given at once.', 'magnero-seo' ),
			'nothing_given' => __( 'Nothing to change was given for this rule.', 'magnero-seo' ),
			'revision_exhausted' => __( 'The policy cannot be changed again: its revision counter is used up.', 'magnero-seo' ),
			default => __( 'The value is not valid.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for the status of a change of the analysis policy (not for invalid, whose fields have their own codes).
	 *
	 * @param string $status A PolicyOutcome status.
	 */
	public static function policy_status( string $status ): string {
		return match ( $status ) {
			'saved' => __( 'The analysis policy was saved. Existing results are not recomputed: they are marked as made under another policy until each post is analysed again.', 'magnero-seo' ),
			'unchanged' => __( 'Nothing differs from the stored policy, so nothing was saved.', 'magnero-seo' ),
			'forbidden' => __( 'Only an administrator may change the analysis policy.', 'magnero-seo' ),
			'stale' => __( 'The policy was changed by someone else after this form was opened. Nothing was saved; check the values below and try again.', 'magnero-seo' ),
			'blocked' => __( 'The stored policy was written by a newer version of the plugin or is damaged, so it is left as it is and nothing was saved.', 'magnero-seo' ),
			'unavailable' => __( 'This site has not given the plugin a place to store the analysis policy yet, so it cannot be changed. The default policy is in use.', 'magnero-seo' ),
			'failed' => __( 'The policy could not be saved, and the stored policy is as it was.', 'magnero-seo' ),
			'invalid' => __( 'The policy was not saved: some values are not valid.', 'magnero-seo' ),
			default => $status,
		};
	}

	/**
	 * The words for the way the text of a post is chosen.
	 *
	 * @param string $mode An EffectivePolicy render mode.
	 */
	public static function render_mode( string $mode ): string {
		return match ( $mode ) {
			'rendered' => __( 'The page as it is rendered (blocks, shortcodes and page builders)', 'magnero-seo' ),
			'stored' => __( 'The saved text only (shortcodes removed, nothing rendered)', 'magnero-seo' ),
			default => $mode,
		};
	}

	/**
	 * The sentence for a background analysis that was asked for by a save of keyphrases.
	 *
	 * @param string $status An AnalysisOutcome status.
	 */
	public static function analysis_request( string $status ): string {
		return match ( $status ) {
			'queued' => __( 'A new analysis of this post was asked for. It runs in the background in a few seconds; the result below is the one from before until then.', 'magnero-seo' ),
			'deferred' => __( 'The keyphrases were saved, but a background analysis could not be asked for. Analyse the post again from this screen.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The sentence for an error or reason code of a job or an analysis.
	 *
	 * @param string $code The code.
	 */
	public static function code( string $code ): string {
		if ( str_starts_with( $code, 'scan_' ) ) {
			return __( 'The posts could not be read within the memory and time of a batch. The job stopped; nothing was changed by the batch that failed.', 'magnero-seo' );
		}

		return match ( $code ) {
			'policy_unreadable' => __( 'The stored analysis policy was written by a newer version of the plugin or is damaged, so no analysis is made until it is read again.', 'magnero-seo' ),
			'actor_not_allowed' => __( 'The person who started this job no longer has the right to do this work, so it was stopped.', 'magnero-seo' ),
			'actor_missing' => __( 'This job has no person who started it, so nobody\'s right to do this work can be checked and it was stopped. Start it again from this screen.', 'magnero-seo' ),
			'no_actor' => __( 'Nobody was signed in, so no background analysis was asked for: a background analysis is made under the rights of the person who asked. Start the analysis run to analyse this post.', 'magnero-seo' ),
			'not_scheduled' => __( 'A background analysis could not be asked for. Analyse the post again from this screen, or start the content analysis job.', 'magnero-seo' ),
			'not_read' => __( 'The stored result of this post could not be read for certain, so nothing was changed.', 'magnero-seo' ),
			'handler_exception' => __( 'A batch stopped with an unexpected error. It is retried automatically.', 'magnero-seo' ),
			'no_progress' => __( 'A batch made no progress. It is retried automatically.', 'magnero-seo' ),
			'analysis_error' => __( 'A post could not be analysed.', 'magnero-seo' ),
			'not_stored' => __( 'The result could not be stored.', 'magnero-seo' ),
			'newer_version' => __( 'A newer version of the plugin stored this result; it is left as it is.', 'magnero-seo' ),
			'not_published' => __( 'The post is not published.', 'magnero-seo' ),
			'password_protected' => __( 'The post is password protected.', 'magnero-seo' ),
			'unsupported_type' => __( 'The post type is not analysed.', 'magnero-seo' ),
			'not_found' => __( 'The post does not exist.', 'magnero-seo' ),
			'dom_unavailable' => __( 'The PHP DOM extension is missing, so headings, links and images cannot be read.', 'magnero-seo' ),
			'target_blocked' => __( 'A post this one links to has link data from a newer version of the plugin, so the link was not registered. Nothing was changed.', 'magnero-seo' ),
			'source_damaged' => __( 'The stored link data of this post is damaged, so nothing was changed and the data was left as it is.', 'magnero-seo' ),
			'target_damaged' => __( 'A post this one links to has damaged link data, so the link was not registered. Nothing was changed and the damaged data was left as it is.', 'magnero-seo' ),
			'target_not_updated' => __( 'A post this one links to could not be updated, so the scan of this post was not saved. It is repeated safely.', 'magnero-seo' ),
			'superseded' => __( 'Another scan of this post (or a newer full scan) took over while this one was running, so nothing of this scan was saved. The scan that came last counts.', 'magnero-seo' ),
			'journal_full' => __( 'Earlier scans of this post stopped before they finished and left more unfinished link updates than can be recorded. They are being cleaned up; the scan is repeated safely.', 'magnero-seo' ),
			'state_unreadable' => __( 'The stored link scan state is damaged or was written by a newer version.', 'magnero-seo' ),
			'state_not_saved' => __( 'The scan state could not be saved.', 'magnero-seo' ),
			'database_error' => __( 'The database refused a read or a write.', 'magnero-seo' ),
			'' => '',
			default => __( 'The job stopped with an error.', 'magnero-seo' ),
		};
	}
}
