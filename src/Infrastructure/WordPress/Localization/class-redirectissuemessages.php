<?php
/**
 * The words of the fixed validation issues of the redirect rules (form, REST, MCP and CSV rows), in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

use ArgumentCountError;
use ValueError;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two kinds of words that the redirect services (Redirects\Management and Redirects\RuleRows) put into an Issue, both finite.
 *
 * The four format helpers (required_field, boolean_field, text_field, text_cell) each hold ONE literal gettext format with one %s: the name of a field or of a CSV column, a technical name that stays exactly as it is and is filled in AFTER gettext, never
 * looked up and never translated. A translation that throws ArgumentCountError or ValueError (a placeholder too many, a format PHP refuses) gives the original English sentence rebuilt from the same typed name. A translation without any placeholder is still
 * accepted as it is: this is not a validation of the catalog.
 *
 * match_rule() and schedule() are two separate finite exact maps of the sentences that the Domain (MatchRule::create() and Schedule::create()) throws as InvalidArgumentException and that Redirects\Management::parse() catches at its two existing catches.
 * There are eleven genuine sentences of MatchRule and two of Schedule, each with ONE literal gettext text. The match is exact and byte for byte: a sentence of another family (the current-time sentence of Schedule::is_active(), which is not caught there), a
 * sentence that differs by one byte, a user value or any other message comes back as the very same string, without gettext and without any lookup, pattern, reflection, cache, filter or locale switch. The Domain stays pure English and is not changed; the
 * codes, the paths and the order of the issues are those of the callers.
 */
final class RedirectIssueMessages {

	/**
	 * "The field "%s" is required." for the name of a required field of a rule input.
	 *
	 * @param string $field The technical name of the field, as in the request.
	 */
	public static function required_field( string $field ): string {
		try {
			return sprintf(
				/* translators: %s: the technical name of a redirect rule field, as it is in the request (for example source or status); it stays as it is */
				__( 'The field "%s" is required.', 'magnero-seo' ),
				$field
			);
		} catch ( ArgumentCountError | ValueError ) {
			return sprintf( 'The field "%s" is required.', $field );
		}
	}

	/**
	 * "The field "%s" is true or false." for the name of a flag of a rule input.
	 *
	 * @param string $field The technical name of the flag, as in the request.
	 */
	public static function boolean_field( string $field ): string {
		try {
			return sprintf(
				/* translators: %s: the technical name of a redirect rule flag, as it is in the request (enabled or ignore_case); it stays as it is */
				__( 'The field "%s" is true or false.', 'magnero-seo' ),
				$field
			);
		} catch ( ArgumentCountError | ValueError ) {
			return sprintf( 'The field "%s" is true or false.', $field );
		}
	}

	/**
	 * "The field "%s" is a text." for the name of a text field of a rule input.
	 *
	 * @param string $field The technical name of the field, as in the request.
	 */
	public static function text_field( string $field ): string {
		try {
			return sprintf(
				/* translators: %s: the technical name of a redirect rule field, as it is in the request (source, target or query); it stays as it is */
				__( 'The field "%s" is a text.', 'magnero-seo' ),
				$field
			);
		} catch ( ArgumentCountError | ValueError ) {
			return sprintf( 'The field "%s" is a text.', $field );
		}
	}

	/**
	 * "The cell "%s" is a text." for the name of the column of a CSV row whose cell is not a text.
	 *
	 * @param string $column The technical name of the column, as in the file.
	 */
	public static function text_cell( string $column ): string {
		try {
			return sprintf(
				/* translators: %s: the technical name of a column of the redirect CSV file, as it is in the file (for example source or starts_at); it stays as it is */
				__( 'The cell "%s" is a text.', 'magnero-seo' ),
				$column
			);
		} catch ( ArgumentCountError | ValueError ) {
			return sprintf( 'The cell "%s" is a text.', $column );
		}
	}

	/**
	 * The message of a MatchRule::create() exception in the language of the moment, or the very same string when it is none of the eleven sentences of the Domain.
	 *
	 * @param string $message The message of the caught InvalidArgumentException.
	 */
	public static function match_rule( string $message ): string {
		return match ( $message ) {
			'A match rule status is 301, 302, 307, 308 or 410, given as an integer.' => __( 'A match rule status is 301, 302, 307, 308 or 410, given as an integer.', 'magnero-seo' ),
			'A match type is exact, contains, starts_with, ends_with or regex.' => __( 'A match type is exact, contains, starts_with, ends_with or regex.', 'magnero-seo' ),
			'A query mode is exact, ignore, ignore_and_pass or ignore_except_utm.' => __( 'A query mode is exact, ignore, ignore_and_pass or ignore_except_utm.', 'magnero-seo' ),
			'The enabled and ignore_case flags of a match rule are true or false.' => __( 'The enabled and ignore_case flags of a match rule are true or false.', 'magnero-seo' ),
			'A match query is at most 2048 bytes of query characters with valid percent escapes, holds a pair when it is not empty, and is empty for the ignore and ignore_and_pass modes.' => __( 'A match query is at most 2048 bytes of query characters with valid percent escapes, holds a pair when it is not empty, and is empty for the ignore and ignore_and_pass modes.', 'magnero-seo' ),
			'A match target is a string.' => __( 'A match target is a string.', 'magnero-seo' ),
			'A regex pattern is 1 to 512 bytes of printable ASCII without spaces, "#" and "(*", and PCRE has to compile it.' => __( 'A regex pattern is 1 to 512 bytes of printable ASCII without spaces, "#" and "(*", and PCRE has to compile it.', 'magnero-seo' ),
			'A contains or ends_with source is 1 to 2048 bytes of ASCII URI path bytes with valid percent escapes: no query, no fragment, no space, no control byte, no backslash.' => __( 'A contains or ends_with source is 1 to 2048 bytes of ASCII URI path bytes with valid percent escapes: no query, no fragment, no space, no control byte, no backslash.', 'magnero-seo' ),
			'A match source is a path of the site root: one leading slash, ASCII path bytes only, no query, no fragment, no dot segment, at most 2048 bytes.' => __( 'A match source is a path of the site root: one leading slash, ASCII path bytes only, no query, no fragment, no dot segment, at most 2048 bytes.', 'magnero-seo' ),
			'A match target is accepted by Rule as a target (a root-relative path or an absolute http(s) URL without credentials, at most 2048 bytes) and is empty for 410 and needed otherwise.' => __( 'A match target is accepted by Rule as a target (a root-relative path or an absolute http(s) URL without credentials, at most 2048 bytes) and is empty for 410 and needed otherwise.', 'magnero-seo' ),
			'A regex target template refers only to groups the pattern has (numbered 0 to 99, without a leading zero), and never to the scheme, host or port of an absolute URL.' => __( 'A regex target template refers only to groups the pattern has (numbered 0 to 99, without a leading zero), and never to the scheme, host or port of an absolute URL.', 'magnero-seo' ),
			default => $message,
		};
	}

	/**
	 * The message of a Schedule::create() exception in the language of the moment, or the very same string when it is none of the two sentences of the Domain.
	 *
	 * @param string $message The message of the caught InvalidArgumentException.
	 */
	public static function schedule( string $message ): string {
		return match ( $message ) {
			'A schedule bound is null or an exact UTC date and time written as Y-m-d H:i:s.' => __( 'A schedule bound is null or an exact UTC date and time written as Y-m-d H:i:s.', 'magnero-seo' ),
			'The start of a schedule is earlier than its end.' => __( 'The start of a schedule is earlier than its end.', 'magnero-seo' ),
			default => $message,
		};
	}
}
