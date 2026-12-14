<?php
/**
 * The closed bounds of the save request of the block editor sidebar.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Editor;

/**
 * Every bound of the one request the sidebar of the block editor sends, in one place, as constants. A value over a bound is refused with a fixed code and never cut: the numbers
 * below only stop absurd input before the domain rules (MetaSchema, the schema entries, the focus keyphrases) judge it, so each is far above what those rules accept.
 *
 *  - PARTS: the three parts a save may carry. A body with any other key is refused whole.
 *  - TOKEN_PATTERN and REVISION_PATTERN: the shape of the two proofs of a basis. A token is 64 hexadecimal digits (an HMAC of the exact stored row, see Token); a schema revision is the
 *    20 hexadecimal digits that PostDocument::revision() gives.
 *  - META_VALUE_BYTES: the longest value of one SEO field as sent. The longest accepted text is an address of 2047 characters, which is at most 8188 bytes.
 *  - SCHEMA_TEXT_BYTES: the longest text inside a schema entry as sent (the longest field takes 4000 characters, at most 16000 bytes).
 *  - KEYPHRASE_BYTES and KEYPHRASES_SENT: the longest keyphrase and the most additional keyphrases a request may carry. The domain refuses more than four, but a longer list is refused before it is read.
 *  - FOCUS_PROOFS, FOCUS_VALUE_KEYS and FOCUS_NOTES: the two proofs of what the keyphrases were edited on (the token of the stored document, in the shape of TOKEN_PATTERN, and/or the keyphrases the sidebar
 *    read), the three values that are asked to be stored, and the fixed words the answer of a focus save may carry as its note (anything else is never sent).
 *  - SCHEMA_DEPTH and SCHEMA_NODES: how deep and how large the data of the entries of one request may be (an entry has groups, lists and items, never more than a few levels).
 */
final class Limits {

	/**
	 * The three parts of a save.
	 */
	public const PART_META   = 'meta';
	public const PART_SCHEMA = 'schema';
	public const PART_FOCUS  = 'focus';

	/**
	 * The parts, in the order they are written.
	 */
	public const PARTS = array( self::PART_META, self::PART_SCHEMA, self::PART_FOCUS );

	/**
	 * The shape of the token of an SEO document basis.
	 */
	public const TOKEN_PATTERN = '/\A[a-f0-9]{64}\z/D';

	/**
	 * The shape of the revision of a schema document.
	 */
	public const REVISION_PATTERN = '/\A[a-f0-9]{20}\z/D';

	/**
	 * The longest body of a save, in bytes (the largest schema document is 64 KiB of canonical JSON, and the rest of a request is small).
	 */
	public const BODY_BYTES = 262144;

	/**
	 * The longest value of one SEO field, in bytes.
	 */
	public const META_VALUE_BYTES = 8192;

	/**
	 * The longest text inside a schema entry, in bytes.
	 */
	public const SCHEMA_TEXT_BYTES = 20000;

	/**
	 * The longest keyphrase as sent, in bytes.
	 */
	public const KEYPHRASE_BYTES = 1024;

	/**
	 * The most additional keyphrases a request may carry before the domain judges them.
	 */
	public const KEYPHRASES_SENT = 16;

	/**
	 * The two proofs a focus part may carry of the document its edits were made on: "token" (opaque, shaped like TOKEN_PATTERN) and "base" (the keyphrases that were read). At least one is
	 * required; when both are sent, both must hold.
	 */
	public const FOCUS_PROOFS = array( 'token', 'base' );

	/**
	 * The three values of the keyphrases of a focus: the focus keyphrase, the additional keyphrases and the cornerstone mark (the focus part asks for them to be stored; the base holds the same three).
	 */
	public const FOCUS_VALUE_KEYS = array( 'primary', 'extra', 'cornerstone' );

	/**
	 * The fixed words the answer of a focus save may carry as its note, besides the empty one (what is known when the outcome is not a good one; never a stored value).
	 */
	public const FOCUS_NOTES = array(
		'stale_basis',
		'changed_meanwhile',
		'duplicate_rows',
		'corrupt_document',
		'newer_version',
		'read_unavailable',
		'rights_forbidden',
		'rights_unavailable',
		'readback_unavailable',
		'readback_differs',
		'duplicate_present',
		'row_present_after_delete',
		'outcome_ambiguous',
		'not_storable',
		'write_failed',
	);

	/**
	 * The most removals, and the most replaced or added entries, of one schema change (a post takes at most 16 entries).
	 */
	public const MAX_OPERATIONS = 16;

	/**
	 * The deepest nesting of the data of a schema entry.
	 */
	public const SCHEMA_DEPTH = 8;

	/**
	 * The most values (arrays and scalars together) in the schema entries of one request.
	 */
	public const SCHEMA_NODES = 6000;

	/**
	 * The most findings of one analysis result that are sent to the sidebar.
	 */
	public const FINDINGS_SENT = 64;
}
