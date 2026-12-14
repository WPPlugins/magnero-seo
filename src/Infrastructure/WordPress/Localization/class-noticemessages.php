<?php
/**
 * The words of the fixed one-shot notices, in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The render-time presentation of the notices that a metabox or term form save leaves for the next admin page. A notice is recorded as its canonical English sentence and is stored that way for up to two minutes; the
 * language is chosen here, when the notice is shown, not when it was saved, so a person who changes language between the save and the page sees the language of the page.
 *
 * Exactly twelve sentences are known: the seven fixed sentences of the metabox (the six notice constants and the refusal of a submission with fields the form does not have) and the five fixed sentences of a blocked stored
 * document (the English of VersionDecision::message(), the same literal texts as VersionMessages). Each is ONE literal text of the plugin domain, so the extractor and the catalog see it. Every other string (a sentence of a
 * validation Issue, text a provider or a person wrote, a sentence an older version already stored translated, an empty string) comes back exactly as it came in: nothing is guessed, reverse-translated or handed to gettext as a
 * variable. No hook, option, transient, locale switch or I/O is used here.
 */
final class NoticeMessages {

	/**
	 * The presentation of one notice string.
	 *
	 * @param string $message The string as it was recorded.
	 */
	public static function message( string $message ): string {
		return match ( $message ) {
			'This form carries no valid record of the SEO fields it was opened with, so none of its SEO fields were saved. Reload the page and make your change again.' => __( 'This form carries no valid record of the SEO fields it was opened with, so none of its SEO fields were saved. Reload the page and make your change again.', 'magnero-seo' ),
			'The SEO fields changed after this form was opened, so none of its SEO fields were saved. Reload the page to see the current values and make your change again.' => __( 'The SEO fields changed after this form was opened, so none of its SEO fields were saved. Reload the page to see the current values and make your change again.', 'magnero-seo' ),
			'Other code stored SEO fields for this term while it was being created, so the fields of this form were not saved. Open the term to change them.' => __( 'Other code stored SEO fields for this term while it was being created, so the fields of this form were not saved. Open the term to change them.', 'magnero-seo' ),
			'The stored SEO data is of a kind this form does not write, so nothing was saved.' => __( 'The stored SEO data is of a kind this form does not write, so nothing was saved.', 'magnero-seo' ),
			'The stored SEO data could not be read just now, so nothing was saved.' => __( 'The stored SEO data could not be read just now, so nothing was saved.', 'magnero-seo' ),
			'The SEO data could not be saved.' => __( 'The SEO data could not be saved.', 'magnero-seo' ),
			'The submission has fields that this form does not have, so nothing was saved.' => __( 'The submission has fields that this form does not have, so nothing was saved.', 'magnero-seo' ),
			'The stored data was written by a newer version of Magnero SEO, so it was left unchanged.' => __( 'The stored data was written by a newer version of Magnero SEO, so it was left unchanged.', 'magnero-seo' ),
			'The stored data has an invalid version marker, so it was left unchanged.' => __( 'The stored data has an invalid version marker, so it was left unchanged.', 'magnero-seo' ),
			'The stored value is not a document Magnero SEO can read, so it was left unchanged.' => __( 'The stored value is not a document Magnero SEO can read, so it was left unchanged.', 'magnero-seo' ),
			'The stored data has fields this version does not know, so it was left unchanged.' => __( 'The stored data has fields this version does not know, so it was left unchanged.', 'magnero-seo' ),
			'The stored data has values this version cannot convert without changing them, so it was left unchanged.' => __( 'The stored data has values this version cannot convert without changing them, so it was left unchanged.', 'magnero-seo' ),
			default => $message,
		};
	}
}
