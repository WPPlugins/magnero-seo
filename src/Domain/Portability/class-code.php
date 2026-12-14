<?php
/**
 * The fixed words of the portability family: why an object, a field or a whole operation was not written, or was written with a loss.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * Every reason code in one list, each with one fixed English sentence. A code never carries a stored value, a path, a database message or an
 * exception text: it is safe to show on a screen, to return from a tool and to keep in a journal.
 *
 * Three kinds of word share the list, told apart by KINDS:
 *
 *  - a loss says that something of the source did not come across exactly (a field that has no equivalent, a token whose output differs, a value
 *    that is not valid here) and what was done about it (the field was left out, or the converted value was accepted explicitly);
 *  - a refusal says why an object was not written (stale, forbidden, blocked, a conflict);
 *  - a stop says why a whole operation did not go on (busy, lease lost, capacity, a document of another version).
 */
final class Code {

	// Losses and notes of a conversion. A loss is shown in the preview next to the field it is about.

	public const UNSUPPORTED_FIELD    = 'unsupported_field';
	public const UNSUPPORTED_TOKEN    = 'unsupported_token';
	public const SEMANTIC_TOKEN       = 'semantic_token';
	public const NEEDS_ACCEPTANCE     = 'needs_acceptance';
	public const LITERAL_BRACE        = 'literal_brace';
	public const INVALID_VALUE        = 'invalid_value';
	public const TOO_LONG             = 'too_long';
	public const INHERIT_DEFAULT      = 'inherit_default';
	public const TARGET_HAS_VALUE     = 'target_has_value';
	public const CONFLICTING_SOURCE   = 'conflicting_source';
	public const MIRROR_IGNORED       = 'mirror_ignored';
	public const MIRROR_USED          = 'mirror_used';
	public const IMAGE_ID_RESOLVED    = 'image_id_resolved';
	public const IMAGE_ID_UNRESOLVED  = 'image_id_unresolved';
	public const CORNERSTONE_PENDING  = 'cornerstone_store_pending';
	public const ADVANCED_ROBOTS      = 'advanced_robots_unsupported';
	public const SCORE_IGNORED        = 'score_not_imported';
	public const COUNTER_IGNORED      = 'counter_not_imported';
	public const PRIMARY_TERM         = 'primary_term_unsupported';
	public const SCHEMA_TYPE          = 'schema_type_unsupported';
	public const SCHEMA_FIELD         = 'schema_field_unsupported';
	public const SCHEMA_NESTED        = 'schema_structure_unsupported';
	public const SCHEMA_CHOICE        = 'schema_choice_unsupported';
	public const SCHEMA_VISIBILITY    = 'schema_visibility_default';
	public const SOURCE_TOO_LARGE     = 'source_value_too_large';
	public const SOURCE_DAMAGED       = 'source_damaged';
	public const SOURCE_UNREADABLE    = 'source_unreadable';
	public const SOURCE_ABSENT        = 'source_absent';
	public const LEGACY_FORMAT        = 'legacy_format';
	public const SETTING_UNSUPPORTED  = 'setting_unsupported';
	public const SETTING_IDENTITY     = 'setting_identity_not_copied';
	public const REDIRECT_UNSUPPORTED = 'redirect_unsupported';
	public const REDIRECT_COMPARISON  = 'redirect_comparison_unsupported';
	public const REDIRECT_STATUS      = 'redirect_status_unsupported';
	public const REDIRECT_TARGET      = 'redirect_target_invalid';
	public const REDIRECT_SOURCE      = 'redirect_source_invalid';
	public const REDIRECT_REGEX       = 'redirect_regex_invalid';
	public const REDIRECT_SLASH       = 'redirect_slash_semantics';
	public const REDIRECT_QUERY       = 'redirect_query_semantics';
	public const REDIRECT_RELATIVE    = 'redirect_target_made_root_relative';
	public const REDIRECT_REGEX_NOTE  = 'redirect_regex_semantics';
	public const REDIRECT_ORDER       = 'redirect_order_changes';
	public const REDIRECT_DUPLICATE   = 'redirect_duplicate';
	public const REDIRECT_LOOP        = 'redirect_loop';
	public const REDIRECT_CHAIN       = 'redirect_chain_too_long';
	public const REDIRECT_UNCHECKED   = 'redirect_chain_unchecked';
	public const REDIRECT_DISABLED    = 'redirect_disabled_state';
	public const REDIRECT_EXPORT_COPY = 'redirect_export_copy_ignored';

	// Why an object was not written.

	public const STALE_FIELD       = 'stale_field';
	public const FORBIDDEN         = 'forbidden';
	public const OBJECT_MISSING    = 'object_missing';
	public const NOT_SUPPORTED     = 'object_not_supported';
	public const BLOCKED_DOCUMENT  = 'blocked_document';
	public const FUTURE_DOCUMENT   = 'future_document';
	public const CORRUPT_DOCUMENT  = 'corrupt_document';
	public const DUPLICATE_ROWS    = 'duplicate_rows';
	public const DUPLICATE_WRITTEN = 'duplicate_row_after_write';
	public const WRITE_FAILED      = 'write_failed';
	public const FENCED            = 'fenced';
	public const LEASE_EXPIRED     = 'lease_expired';
	public const OBJECT_CONFLICT   = 'object_conflict';
	public const NOT_WRITTEN       = 'not_written';
	public const ALREADY_CURRENT   = 'already_current';
	public const FIELD_CONFLICT    = 'field_conflict';
	public const NO_CHANGE         = 'no_change';
	public const ITEM_TOO_LARGE    = 'item_too_large';
	public const RULE_CHANGED      = 'rule_changed';
	public const RULE_GONE         = 'rule_gone';
	public const RULE_DUPLICATE    = 'rule_duplicate';
	public const RULE_REFUSED      = 'rule_refused';
	public const RECOVERED_WRITTEN = 'recovered_written';
	public const RECOVERED_UNDONE  = 'recovered_not_written';
	public const AMBIGUOUS         = 'ambiguous_write';
	public const SITE_MISMATCH     = 'site_mismatch';
	public const READ_FAILED       = 'read_failed';
	public const READBACK_UNKNOWN  = 'readback_unknown';
	public const ROW_DUPLICATE     = 'row_duplicate';
	public const REVISION_STALE    = 'revision_field_changed';
	public const REVISION_OMITTED  = 'revision_value_omitted';

	// Why a whole operation did not go on.

	public const BUSY               = 'busy';
	public const LEDGER_FULL        = 'ledger_full';
	public const LEDGER_BLOCKED     = 'ledger_blocked';
	public const NOT_FOUND          = 'operation_not_found';
	public const WRONG_STATUS       = 'wrong_status';
	public const DIGEST_MISMATCH    = 'digest_mismatch';
	public const REVISION_MISMATCH  = 'revision_mismatch';
	public const PREVIEW_EXPIRED    = 'preview_expired';
	public const LOST_LEASE         = 'lease_lost';
	public const CANCELLED          = 'cancelled';
	public const WRONG_BLOG         = 'wrong_site';
	public const STORE_FAILED       = 'store_failed';
	public const NOTHING_TO_DO      = 'nothing_to_do';
	public const INVALID_REQUEST    = 'invalid_request';
	public const PROVIDER_UNKNOWN   = 'provider_unknown';
	public const PROVIDER_ABSENT    = 'provider_has_no_data';
	public const SCHEMA_UNAVAILABLE = 'source_schema_unavailable';
	public const MULTISITE          = 'multisite_not_supported';
	public const SCAN_LIMIT         = 'scan_limit_reached';
	public const CAPACITY           = 'capacity';
	public const NOT_PERMITTED      = 'not_permitted';
	public const UPLOAD_INVALID     = 'upload_invalid';
	public const UPLOAD_GONE        = 'upload_gone';
	public const BUNDLE_INVALID     = 'bundle_invalid';
	public const BUNDLE_VERSION     = 'bundle_version_unknown';
	public const BUNDLE_SECRET      = 'bundle_holds_secret';
	public const RELEASED           = 'released';
	public const CLAIM_TOO_RECENT   = 'claim_too_recent';
	public const HISTORY_LOST       = 'history_not_recorded';
	public const ANNOUNCEMENT       = 'announcement_incomplete';
	public const UPLOAD_TOO_LARGE   = 'upload_too_large';
	public const UPLOAD_ROWS        = 'upload_too_many_rows';
	public const REVISION_NOT_FOUND = 'revision_not_found';
	public const REVISION_LOST      = 'revision_not_recorded';
	public const SCHEMA_OVER        = 'schema_over_capacity';
	public const UPLOAD_CHANGED     = 'upload_changed';
	public const UPLOAD_UNCONFIRMED = 'upload_not_confirmed';
	public const UNAVAILABLE        = 'unavailable';

	/**
	 * Words that name a loss or a note of a conversion.
	 */
	public const LOSSES = array(
		self::UNSUPPORTED_FIELD,
		self::UNSUPPORTED_TOKEN,
		self::SEMANTIC_TOKEN,
		self::NEEDS_ACCEPTANCE,
		self::LITERAL_BRACE,
		self::INVALID_VALUE,
		self::TOO_LONG,
		self::INHERIT_DEFAULT,
		self::TARGET_HAS_VALUE,
		self::CONFLICTING_SOURCE,
		self::MIRROR_IGNORED,
		self::MIRROR_USED,
		self::IMAGE_ID_RESOLVED,
		self::IMAGE_ID_UNRESOLVED,
		self::CORNERSTONE_PENDING,
		self::ADVANCED_ROBOTS,
		self::SCORE_IGNORED,
		self::COUNTER_IGNORED,
		self::PRIMARY_TERM,
		self::SCHEMA_TYPE,
		self::SCHEMA_FIELD,
		self::SCHEMA_NESTED,
		self::SCHEMA_CHOICE,
		self::SCHEMA_VISIBILITY,
		self::SOURCE_TOO_LARGE,
		self::SOURCE_DAMAGED,
		self::SOURCE_UNREADABLE,
		self::SOURCE_ABSENT,
		self::LEGACY_FORMAT,
		self::SETTING_UNSUPPORTED,
		self::SETTING_IDENTITY,
		self::REDIRECT_UNSUPPORTED,
		self::REDIRECT_COMPARISON,
		self::REDIRECT_STATUS,
		self::REDIRECT_TARGET,
		self::REDIRECT_SOURCE,
		self::REDIRECT_REGEX,
		self::REDIRECT_SLASH,
		self::REDIRECT_QUERY,
		self::REDIRECT_RELATIVE,
		self::REDIRECT_REGEX_NOTE,
		self::REDIRECT_ORDER,
		self::REDIRECT_DUPLICATE,
		self::REDIRECT_LOOP,
		self::REDIRECT_CHAIN,
		self::REDIRECT_UNCHECKED,
		self::REDIRECT_DISABLED,
		self::REDIRECT_EXPORT_COPY,
	);

	/**
	 * The losses that stop a field or a rule from being written (the existing target stays as it is). Every other loss is a note on something that
	 * was written.
	 */
	public const BLOCKING = array(
		self::UNSUPPORTED_TOKEN,
		self::NEEDS_ACCEPTANCE,
		self::LITERAL_BRACE,
		self::INVALID_VALUE,
		self::TOO_LONG,
		self::CONFLICTING_SOURCE,
		self::SOURCE_TOO_LARGE,
		self::SOURCE_DAMAGED,
		self::SOURCE_UNREADABLE,
		self::SCHEMA_TYPE,
		self::SCHEMA_NESTED,
		self::SCHEMA_CHOICE,
		self::REDIRECT_UNSUPPORTED,
		self::REDIRECT_COMPARISON,
		self::REDIRECT_STATUS,
		self::REDIRECT_TARGET,
		self::REDIRECT_SOURCE,
		self::REDIRECT_REGEX,
		self::REDIRECT_DUPLICATE,
		self::REDIRECT_LOOP,
		self::REDIRECT_CHAIN,
		self::REDIRECT_EXPORT_COPY,
		self::TARGET_HAS_VALUE,
	);

	/**
	 * Whether a word names a loss or note of a conversion.
	 *
	 * @param string $code The word.
	 */
	public static function is_loss( string $code ): bool {
		return in_array( $code, self::LOSSES, true );
	}

	/**
	 * Whether a loss word stops the field or rule it is about from being written.
	 *
	 * @param string $code The word.
	 */
	public static function is_blocking( string $code ): bool {
		return in_array( $code, self::BLOCKING, true );
	}

	/**
	 * Whether a stored word is one this build knows (a journal of a damaged or newer build can carry anything).
	 *
	 * @param string $code The word.
	 */
	public static function is_known( string $code ): bool {
		return '' !== self::message( $code );
	}

	/**
	 * The fixed sentence of a word, empty for a word that is not in the list.
	 *
	 * @param string $code The word.
	 */
	public static function message( string $code ): string {
		return match ( $code ) {
			self::UNSUPPORTED_FIELD => 'The source field has no equivalent in Magnero SEO and was not imported.',
			self::UNSUPPORTED_TOKEN => 'The text uses a template variable that has no equivalent in Magnero SEO, so the field was left as it is.',
			self::SEMANTIC_TOKEN => 'A template variable was converted to the closest Magnero SEO variable; its output is not identical.',
			self::NEEDS_ACCEPTANCE => 'The text needs a variable whose output differs slightly; it was left as it is until you accept such conversions.',
			self::LITERAL_BRACE => 'The text contains a brace expression that Magnero SEO would read as a variable, so the field was left as it is.',
			self::INVALID_VALUE => 'The source value is not valid for this field in Magnero SEO, so the field was left as it is.',
			self::TOO_LONG => 'The source value is longer than the field allows; nothing was cut and the field was left as it is.',
			self::INHERIT_DEFAULT => 'The source only says "use the default"; nothing was imported for this field.',
			self::TARGET_HAS_VALUE => 'Magnero SEO already has a value for this field, so it was kept.',
			self::CONFLICTING_SOURCE => 'The source says two different things about this field; it was left as it is.',
			self::MIRROR_IGNORED => 'A copy of this value in the post meta differs from the table row; the table row was used.',
			self::MIRROR_USED => 'There is no table row, so the older post meta copy of the source was used.',
			self::IMAGE_ID_RESOLVED => 'The image was stored as an attachment ID and was converted to its address.',
			self::IMAGE_ID_UNRESOLVED => 'The image was stored as an attachment ID that has no address any more.',
			self::CORNERSTONE_PENDING => 'The cornerstone mark was not imported: where it is stored is still to be decided.',
			self::ADVANCED_ROBOTS => 'An advanced robots directive has no equivalent field and was not imported.',
			self::SCORE_IGNORED => 'A score of the source is its own analysis state and was not imported.',
			self::COUNTER_IGNORED => 'A link counter of the source is its own live state and was not imported.',
			self::PRIMARY_TERM => 'The primary category of the source has no equivalent and was not imported.',
			self::SCHEMA_TYPE => 'This structured data type has no equivalent entry type, so it was not imported.',
			self::SCHEMA_FIELD => 'A property of this structured data has no equivalent field and was not imported.',
			self::SCHEMA_NESTED => 'This structured data holds a nested or raw structure that cannot be converted exactly, so it was not imported.',
			self::SCHEMA_CHOICE => 'A value of this structured data is outside the words Magnero SEO accepts, so it was not imported.',
			self::SCHEMA_VISIBILITY => 'The entry was imported with the default way of proving that its content is on the page (the shortcode of the entry); change it in the entry if the text is already in the page.',
			self::SOURCE_TOO_LARGE => 'The source value is larger than the import reads, so it was not imported.',
			self::SOURCE_DAMAGED => 'The source value is damaged and could not be read.',
			self::SOURCE_UNREADABLE => 'The source value is in a format that is not read.',
			self::SOURCE_ABSENT => 'The source has no value for this field.',
			self::LEGACY_FORMAT => 'The source value is in an older format that was converted with the documented rules.',
			self::SETTING_UNSUPPORTED => 'This setting of the source has no equivalent and was not imported.',
			self::SETTING_IDENTITY => 'The identity of the site was not copied from the file; set it on this site.',
			self::REDIRECT_UNSUPPORTED => 'This redirect uses a feature that has no equivalent in Magnero SEO and was not imported.',
			self::REDIRECT_COMPARISON => 'This redirect compares the address in a way that has no exact equivalent, so it was not imported.',
			self::REDIRECT_STATUS => 'This redirect answers with a status code that Magnero SEO redirects do not send, so it was not imported.',
			self::REDIRECT_TARGET => 'The target of this redirect is empty or not valid, so it was not imported.',
			self::REDIRECT_SOURCE => 'The source of this redirect is not a valid address, so it was not imported.',
			self::REDIRECT_REGEX => 'The pattern of this redirect is not accepted as a safe regular expression, so it was not imported.',
			self::REDIRECT_SLASH => 'The source treats a trailing slash differently than Magnero SEO does.',
			self::REDIRECT_QUERY => 'The source treats the query string differently than Magnero SEO does.',
			self::REDIRECT_RELATIVE => 'The target had no leading slash and was read as a path of this site.',
			self::REDIRECT_REGEX_NOTE => 'A regular expression is matched against the path with its leading slash in Magnero SEO; the source may match it against another form, so check what it matches.',
			self::REDIRECT_ORDER => 'The source tries rules in another order than Magnero SEO does, so overlapping rules may answer differently.',
			self::REDIRECT_DUPLICATE => 'A redirect with the same source and match already exists, so it was not imported.',
			self::REDIRECT_LOOP => 'This redirect would send visitors in a circle, so it was not imported.',
			self::REDIRECT_CHAIN => 'This redirect would start a chain that is longer than the allowed number of steps, so it was not imported.',
			self::REDIRECT_UNCHECKED => 'Redirect chains of this kind are not checked for loops.',
			self::REDIRECT_DISABLED => 'The redirect is switched off in the source and was imported switched off.',
			self::REDIRECT_EXPORT_COPY => 'This is a derived export copy of the source redirects, not a second source, so it was not imported again.',
			self::STALE_FIELD => 'The value changed after the preview was made, so it was left as it is.',
			self::FORBIDDEN => 'You are not allowed to change this object.',
			self::OBJECT_MISSING => 'The object does not exist any more.',
			self::NOT_SUPPORTED => 'The object is not of a type Magnero SEO handles.',
			self::BLOCKED_DOCUMENT => 'The stored Magnero SEO data of this object cannot be changed safely, so it was left as it is.',
			self::FUTURE_DOCUMENT => 'The stored data was written by a newer version, so it was left as it is.',
			self::CORRUPT_DOCUMENT => 'The stored data is not readable as a document, so it was left as it is.',
			self::DUPLICATE_ROWS => 'The object has more than one stored row where one belongs, so it was left as it is.',
			self::DUPLICATE_WRITTEN => 'The value was written, but another row of the same kind appeared at the same moment and was left alone; a rollback stays blocked until one of the two rows is removed.',
			self::WRITE_FAILED => 'The write did not happen and the stored data is unchanged.',
			self::FENCED => 'The operation was cancelled or taken over before the write, so nothing was written.',
			self::LEASE_EXPIRED => 'The run took too long and lost its turn before the write, so nothing was written.',
			self::OBJECT_CONFLICT => 'The stored data changed while it was being written, so nothing was written.',
			self::NOT_WRITTEN => 'The change was never written, so there is nothing to take back.',
			self::ALREADY_CURRENT => 'The object already had these values.',
			self::FIELD_CONFLICT => 'The field was changed after this operation wrote it, so it was not taken back.',
			self::NO_CHANGE => 'Nothing changed.',
			self::ITEM_TOO_LARGE => 'The values of this object are too large to keep rollback data for, so it was not written.',
			self::RULE_CHANGED => 'The redirect was changed after it was imported, so it was left as it is.',
			self::RULE_GONE => 'The redirect no longer exists.',
			self::RULE_DUPLICATE => 'Another redirect already has this identity, so nothing was added.',
			self::RULE_REFUSED => 'The redirect store refused the rule.',
			self::RECOVERED_WRITTEN => 'A run was interrupted after the write; the stored values show that it happened, so it was recorded.',
			self::RECOVERED_UNDONE => 'A run was interrupted before the write; the stored values show that it did not happen.',
			self::AMBIGUOUS => 'A run was interrupted and the stored values are a mix of the old, the new and other ones. It is not known which write happened, so the object stays in the journal as uncertain: a rollback takes back only the fields that still hold the written value.',
			self::SITE_MISMATCH => 'The operation belongs to another site, so it was not run.',
			self::READ_FAILED => 'The stored data could not be read from the database right now, so nothing was judged or written.',
			self::READBACK_UNKNOWN => 'The value was written, but the database could not be read back to check that no second row appeared; a rollback checks again before it touches anything.',
			self::ROW_DUPLICATE => 'The file holds this object more than once, so this row was not used.',
			self::REVISION_STALE => 'The field changed after this revision was recorded, so it was not restored. Name its latest value to restore it anyway.',
			self::REVISION_OMITTED => 'The value of this field was too large to keep in the revision, so it cannot be restored.',
			self::BUSY => 'Another run of this operation is in progress. Nothing was changed.',
			self::LEDGER_FULL => 'All places for operations hold a run or a rollback that is still promised. Take one back or release it first.',
			self::LEDGER_BLOCKED => 'The stored operation is of a newer version or damaged, so it was left as it is.',
			self::NOT_FOUND => 'There is no such operation.',
			self::WRONG_STATUS => 'The operation is not in a state where this can be done.',
			self::DIGEST_MISMATCH => 'The confirmation does not match the preview that is stored.',
			self::REVISION_MISMATCH => 'The operation changed since it was read. Read it again.',
			self::PREVIEW_EXPIRED => 'The preview has expired. Make a new one.',
			self::LOST_LEASE => 'The run lost its turn and stopped. Resume the operation.',
			self::CANCELLED => 'The operation was cancelled.',
			self::WRONG_BLOG => 'The operation belongs to another site of the network.',
			self::STORE_FAILED => 'The operation could not be stored.',
			self::NOTHING_TO_DO => 'There is nothing to import or change.',
			self::INVALID_REQUEST => 'The request is not valid.',
			self::PROVIDER_UNKNOWN => 'This source is not one Magnero SEO imports from.',
			self::PROVIDER_ABSENT => 'No data of this source was found on this site.',
			self::SCHEMA_UNAVAILABLE => 'The tables of the source are not the ones this version reads, so nothing was read.',
			self::MULTISITE => 'This is not supported on a network yet.',
			self::SCAN_LIMIT => 'The preview stopped looking after the most objects it reads at once. Continue from where it ended.',
			self::CAPACITY => 'The operation would hold more than the journal takes. Split it into smaller parts.',
			self::NOT_PERMITTED => 'You are not allowed to do that.',
			self::UPLOAD_INVALID => 'The file is not a CSV file Magnero SEO reads.',
			self::UPLOAD_GONE => 'The uploaded file is no longer stored. Upload it again.',
			self::BUNDLE_INVALID => 'The settings file is not valid. Nothing was changed.',
			self::BUNDLE_VERSION => 'The settings file is of a version this release does not read. Nothing was changed.',
			self::BUNDLE_SECRET => 'The settings file holds something that looks like a secret, so it was refused. Nothing was changed.',
			self::RELEASED => 'The rollback of this operation was given up on purpose. What it wrote stays as it is and is not counted as applied or as taken back.',
			self::CLAIM_TOO_RECENT => 'A write of this operation may still be in progress. Nothing was changed; try again in a few minutes.',
			self::HISTORY_LOST => 'The short history could not be written. The operation itself is stored and can still be taken back.',
			self::ANNOUNCEMENT => 'At least one write stands, but telling the listeners about it (the revision recorder, the sitemap dates) did not run to the end.',
			self::UPLOAD_TOO_LARGE => 'The file is larger than the upload takes.',
			self::UPLOAD_ROWS => 'The file has more rows than the upload takes.',
			self::REVISION_NOT_FOUND => 'There is no such revision.',
			self::REVISION_LOST => 'The change was written, but its revision could not be recorded.',
			self::SCHEMA_OVER => 'The post would hold more structured data entries, or more bytes of them, than a post may, so nothing was changed.',
			self::UPLOAD_CHANGED => 'The waiting upload was changed by somebody else while this was being done, so nothing of it was changed or confirmed. Try again.',
			self::UPLOAD_UNCONFIRMED => 'The database could not be read back to confirm the result, so no identifier is given and nothing is claimed. Check the waiting upload, or upload the file again.',
			self::UNAVAILABLE => 'This part is not available.',
			default => '',
		};
	}
}
