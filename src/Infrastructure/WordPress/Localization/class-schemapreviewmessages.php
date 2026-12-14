<?php
/**
 * The words of the preview of the advanced schema (diagnostics and notes), in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Schema\Advanced\Diagnostic;
use MagneroSEO\Domain\Schema\Advanced\FieldSet;
use MagneroSEO\Domain\Schema\Advanced\Values;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The presentation of the diagnostics and the notes that the preview of the advanced schema shows, at the trusted boundary where an editor sees them. This is a closed dictionary, not a check of where a row came from: it never
 * parses, reads or reflects anything of the Domain input, and no option, filter, cache, clock, locale switch or I/O is used. The diagnostics, the notes, the nodes of the graph, the services and the MCP rows are never changed by
 * it; a caller shows what it returns and escapes it.
 *
 * A diagnostic sentence is known in one of two ways, and never by the code alone or the sentence alone:
 *
 * 1. EXPLICIT: the 23 pairs of a code of Diagnostic and the very English sentence that Diagnostic::message() gives it (UNKNOWN_FIELD has its own sentence there). Each has ONE literal text of the plugin domain in explicit(). A
 *    code of this table with any other sentence comes back as it was and never reaches the second way.
 * 2. BOUNDED FALLBACK: the 19 codes that Diagnostic::message() hands to Values::message() (the 13 of Values, the five of FieldSet that are not UNKNOWN_FIELD, and unknown_entry), and only with the sentence that Values::message()
 *    gives that code. That pair is given to SchemaIssueMessages, so no new literal text exists for it and no sentence that belongs to FieldSet (its six own sentences) is accepted for the fallback.
 *
 * Anything else, an unknown or altered code or sentence, comes back byte for byte without gettext. A note has its own three sentences, one literal text each.
 */
final class SchemaPreviewMessages {

	/**
	 * The code of the removal of an entry that does not exist (PostManagement), which Diagnostic::message() hands to Values::message() as any unknown code.
	 */
	private const UNKNOWN_ENTRY = 'unknown_entry';

	/**
	 * The 23 explicit pairs: the code of Diagnostic and the English sentence of Diagnostic::message().
	 */
	private const EXPLICIT = array(
		Diagnostic::MISSING_REQUIRED        => 'A required field is missing or not valid, so this entry is not written.',
		Diagnostic::INVALID_OPTIONAL        => 'An optional field is not valid and was left out; the entry is written without it.',
		Diagnostic::UNKNOWN_FIELD           => 'The stored entry has a field this version does not know; it was ignored.',
		Diagnostic::UNKNOWN_TYPE            => 'The type of this entry is not one of the supported types.',
		Diagnostic::DISABLED                => 'The entry is switched off.',
		Diagnostic::NOT_VISIBLE             => 'The content of this entry was not found on the page, so it is not written.',
		Diagnostic::ITEM_NOT_VISIBLE        => 'An item of this entry was not found on the page and was left out.',
		Diagnostic::VISIBILITY_UNVERIFIABLE => 'The page content could not be compared with this entry (it is too large or cannot be read), so it is not written.',
		Diagnostic::VISIBILITY_UNCHECKED    => 'This entry is written without checking that its content is visible on the page.',
		Diagnostic::AUTOMATIC_SOURCE        => 'The shop or local business module already writes this kind of data for this page, so the manual entry is not written.',
		Diagnostic::OVERRIDDEN_BY_POST      => 'The post has its own entry of this type, so the template entry is not used.',
		Diagnostic::TEMPLATE_CONFLICT       => 'A template that ranks higher already supplies an entry of this type, so this one is not used.',
		Diagnostic::TEMPLATES_OFF           => 'This post is set to ignore the templates.',
		Diagnostic::EXPIRED                 => 'The entry has expired and is not written.',
		Diagnostic::OVER_CAPACITY           => 'The page already prints the most advanced entries; this one is not written.',
		Diagnostic::TOKEN_UNRESOLVED        => 'A placeholder of the template has no value on this page, so the field was left out.',
		Diagnostic::DUPLICATE_ID            => 'Another node of the page has the same identifier, so this entry is not written.',
		Diagnostic::UNRESOLVED_REFERENCE    => 'A reference of this entry points at a node that is not in the page, so it was left out or the entry is not written.',
		Diagnostic::UNSUPPORTED_PROPERTY    => 'The node had a property its type does not allow; it was left out.',
		Diagnostic::UNSUPPORTED_TYPE        => 'The type of the node is not allowed in the page graph.',
		Diagnostic::INVALID_ID              => 'The node has no valid identifier.',
		Diagnostic::NODE_INVALID            => 'The node is not in the accepted shape.',
		Diagnostic::TERMS_INCOMPLETE        => 'The post has more terms than are read (the most is 50), so this template, which depends on a term of the post, cannot be judged and is not applied.',
	);

	/**
	 * The 19 codes of the bounded fallback: the 13 of Values, the five of FieldSet without UNKNOWN_FIELD, and unknown_entry.
	 */
	private const FALLBACK = array(
		Values::INVALID_TYPE,
		Values::INVALID_TEXT,
		Values::TOO_LONG,
		Values::INVALID_URL,
		Values::INVALID_DATE,
		Values::INVALID_DATETIME,
		Values::INVALID_DURATION,
		Values::INVALID_PRICE,
		Values::INVALID_CURRENCY,
		Values::INVALID_CHOICE,
		Values::OUT_OF_RANGE,
		Values::INVALID_PHONE,
		Values::INVALID_VALUE,
		FieldSet::TOO_MANY,
		FieldSet::DUPLICATE,
		FieldSet::CONFLICTING,
		FieldSet::REQUIRED,
		FieldSet::UNKNOWN_TOKEN,
		self::UNKNOWN_ENTRY,
	);

	/**
	 * The sentence of a diagnostic in the language of the moment, or the sentence it already has when its code and sentence are not a known pair (then gettext is not asked). The text is raw: the caller escapes it.
	 *
	 * @param string $code    The code of the diagnostic row.
	 * @param string $english The sentence of the diagnostic row.
	 */
	public static function diagnostic( string $code, string $english ): string {
		if ( isset( self::EXPLICIT[ $code ] ) ) {
			if ( self::EXPLICIT[ $code ] !== $english ) {
				return $english;
			}

			return self::explicit( $english ) ?? $english;
		}

		if ( in_array( $code, self::FALLBACK, true ) && Values::message( $code ) === $english ) {
			return SchemaIssueMessages::message( new Issue( '', $code, $english ) );
		}

		return $english;
	}

	/**
	 * The sentence of a note of the graph in the language of the moment, or the note as it was when it is not one of the three (then gettext is not asked). The text is raw: the caller escapes it.
	 *
	 * @param string $english The note.
	 */
	public static function note( string $english ): string {
		return match ( $english ) {
			'The stored schema document of this post is of a newer version or damaged and is not used.' => __( 'The stored schema document of this post is of a newer version or damaged and is not used.', 'magnero-seo' ),
			'A Product or LocalBusiness entry is left out on the page when the shop or local module writes the same entity; the preview cannot see that.' => __( 'A Product or LocalBusiness entry is left out on the page when the shop or local module writes the same entity; the preview cannot see that.', 'magnero-seo' ),
			'The post has more terms than are read (the most is 50, lowest IDs first), so conditions on terms are judged by those only.' => __( 'The post has more terms than are read (the most is 50, lowest IDs first), so conditions on terms are judged by those only.', 'magnero-seo' ),
			default => $english,
		};
	}

	/**
	 * The rows of diagnostics with the sentence of every row that has a string code and a string message in the language of the moment. Keys, order, every other key of a row and every entry that is not such a row stay as they
	 * were; nothing is coerced, filtered or reindexed, and the given array is not changed.
	 *
	 * @param array<array-key, mixed> $rows The diagnostic rows as the preview has them.
	 * @return array<array-key, mixed>
	 */
	public static function rows( array $rows ): array {
		foreach ( $rows as $key => $row ) {
			if ( ! is_array( $row ) || ! isset( $row['code'], $row['message'] ) || ! is_string( $row['code'] ) || ! is_string( $row['message'] ) ) {
				continue;
			}

			$row['message'] = self::diagnostic( $row['code'], $row['message'] );
			$rows[ $key ]   = $row;
		}

		return $rows;
	}

	/**
	 * The notes with every string note in the language of the moment. Keys, order and the entries that are not text stay as they were; the given array is not changed.
	 *
	 * @param array<array-key, mixed> $notes The notes as the preview has them.
	 * @return array<array-key, mixed>
	 */
	public static function notes( array $notes ): array {
		foreach ( $notes as $key => $note ) {
			if ( is_string( $note ) ) {
				$notes[ $key ] = self::note( $note );
			}
		}

		return $notes;
	}

	/**
	 * The sentence of an explicit pair through gettext: one literal text for each of the 23 sentences, no placeholder and no sprintf. Null for a sentence that is not one of them.
	 *
	 * @param string $english The English sentence of a known explicit pair.
	 */
	private static function explicit( string $english ): ?string {
		return match ( $english ) {
			'A required field is missing or not valid, so this entry is not written.' => __( 'A required field is missing or not valid, so this entry is not written.', 'magnero-seo' ),
			'An optional field is not valid and was left out; the entry is written without it.' => __( 'An optional field is not valid and was left out; the entry is written without it.', 'magnero-seo' ),
			'The stored entry has a field this version does not know; it was ignored.' => __( 'The stored entry has a field this version does not know; it was ignored.', 'magnero-seo' ),
			'The type of this entry is not one of the supported types.' => __( 'The type of this entry is not one of the supported types.', 'magnero-seo' ),
			'The entry is switched off.' => __( 'The entry is switched off.', 'magnero-seo' ),
			'The content of this entry was not found on the page, so it is not written.' => __( 'The content of this entry was not found on the page, so it is not written.', 'magnero-seo' ),
			'An item of this entry was not found on the page and was left out.' => __( 'An item of this entry was not found on the page and was left out.', 'magnero-seo' ),
			'The page content could not be compared with this entry (it is too large or cannot be read), so it is not written.' => __( 'The page content could not be compared with this entry (it is too large or cannot be read), so it is not written.', 'magnero-seo' ),
			'This entry is written without checking that its content is visible on the page.' => __( 'This entry is written without checking that its content is visible on the page.', 'magnero-seo' ),
			'The shop or local business module already writes this kind of data for this page, so the manual entry is not written.' => __( 'The shop or local business module already writes this kind of data for this page, so the manual entry is not written.', 'magnero-seo' ),
			'The post has its own entry of this type, so the template entry is not used.' => __( 'The post has its own entry of this type, so the template entry is not used.', 'magnero-seo' ),
			'A template that ranks higher already supplies an entry of this type, so this one is not used.' => __( 'A template that ranks higher already supplies an entry of this type, so this one is not used.', 'magnero-seo' ),
			'This post is set to ignore the templates.' => __( 'This post is set to ignore the templates.', 'magnero-seo' ),
			'The entry has expired and is not written.' => __( 'The entry has expired and is not written.', 'magnero-seo' ),
			'The page already prints the most advanced entries; this one is not written.' => __( 'The page already prints the most advanced entries; this one is not written.', 'magnero-seo' ),
			'A placeholder of the template has no value on this page, so the field was left out.' => __( 'A placeholder of the template has no value on this page, so the field was left out.', 'magnero-seo' ),
			'Another node of the page has the same identifier, so this entry is not written.' => __( 'Another node of the page has the same identifier, so this entry is not written.', 'magnero-seo' ),
			'A reference of this entry points at a node that is not in the page, so it was left out or the entry is not written.' => __( 'A reference of this entry points at a node that is not in the page, so it was left out or the entry is not written.', 'magnero-seo' ),
			'The node had a property its type does not allow; it was left out.' => __( 'The node had a property its type does not allow; it was left out.', 'magnero-seo' ),
			'The type of the node is not allowed in the page graph.' => __( 'The type of the node is not allowed in the page graph.', 'magnero-seo' ),
			'The node has no valid identifier.' => __( 'The node has no valid identifier.', 'magnero-seo' ),
			'The node is not in the accepted shape.' => __( 'The node is not in the accepted shape.', 'magnero-seo' ),
			'The post has more terms than are read (the most is 50), so this template, which depends on a term of the post, cannot be judged and is not applied.' => __( 'The post has more terms than are read (the most is 50), so this template, which depends on a term of the post, cannot be judged and is not applied.', 'magnero-seo' ),
			default => null,
		};
	}
}
