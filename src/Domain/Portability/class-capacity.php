<?php
/**
 * The fixed limits of imports, exports, bulk edits and field revisions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * Every bound of the portability family in one place, so that a screen, a tool and a service cannot disagree about what is too much. Nothing here
 * is a default a caller may raise. A request that does not fit is refused or split by its caller into explicit parts; nothing is cut behind
 * anybody's back, and no rollback data is ever dropped to make room.
 *
 * The journal bounds are the ones of the migration gate (MIG-01): at most 100 objects and 256 KiB per operation, the before values included. A job
 * that is larger (a whole site, a CSV of a thousand rows) is a series of operations, each with its own preview, confirmation and journal.
 */
final class Capacity {

	/**
	 * Most objects (items) of one operation.
	 */
	public const OBJECTS = 100;

	/**
	 * Most bytes of the stored document of one operation: the header, every item with its before and after values, the claims and the codes.
	 */
	public const JOURNAL_BYTES = 262144;

	/**
	 * Bytes of the journal budget that are kept free at admission, for what a running operation still adds to its own items (claims, states, codes).
	 */
	public const JOURNAL_RESERVE = 24576;

	/**
	 * Items that are claimed, written and settled together.
	 */
	public const BATCH = 10;

	/**
	 * How many operations the module keeps at once (one per slot).
	 */
	public const SLOTS = 12;

	/**
	 * How long a preview may be confirmed, in seconds.
	 */
	public const PREVIEW_TTL = 86400;

	/**
	 * How long a run owns an operation without renewing it, in seconds. A run renews its lease after every batch.
	 */
	public const LEASE = 90;

	/**
	 * How long after a claim a recovery may judge an item that is still claimed (the lease plus a margin above the default lock wait of the database).
	 */
	public const GRACE = 180;

	/**
	 * Seconds of work one request does before it saves its place and stops (the next request resumes).
	 */
	public const RUN_BUDGET = 20;

	/**
	 * Most posts or terms one preview looks at while it searches for objects that have something to import, and most database rows one read page
	 * gives. The scan is keyset ordered by the object ID, so a stopped scan continues exactly where it ended.
	 */
	public const SCAN_OBJECTS = 2000;
	public const READ_PAGE    = 100;

	/**
	 * Largest value of one provider field that is read, in bytes. A longer value is a loss of that field, never cut.
	 */
	public const SOURCE_VALUE_BYTES = 16384;

	/**
	 * The most bytes of one meta value, and of one cell of a table row, that the database is allowed to SEND to a source read: the cut is made inside the
	 * statement (the value is replaced by NULL and flagged as oversize before it travels), so a huge value never reaches PHP. Such a value is reported as
	 * oversize (the object is refused with Code::SOURCE_TOO_LARGE), never cut and never read as a missing value.
	 */
	public const SOURCE_META_BYTES = 65536;
	public const SOURCE_CELL_BYTES = 65536;

	/**
	 * Largest serialized option that is read to find the term data of a provider (Yoast keeps every term in one option), in bytes. A larger one is
	 * refused as a whole with a code: it is never read partly and never unserialized.
	 */
	public const SOURCE_OPTION_BYTES = 4194304;

	/**
	 * Most losses and notes kept for one object.
	 */
	public const LOSSES_PER_ITEM = 24;

	/**
	 * Most losses a preview lists in its summary.
	 */
	public const LOSS_SUMMARY = 200;

	/**
	 * The CSV file: most bytes, most data rows, most bytes of one cell and most columns (the three identity columns, the two informational ones and
	 * every field of the SEO document fit).
	 */
	public const CSV_BYTES   = 524288;
	public const CSV_ROWS    = 1000;
	public const CSV_CELL    = 4096;
	public const CSV_COLUMNS = 32;

	/**
	 * How long the parsed rows of an upload are kept, in seconds, and the most bytes of that stored document.
	 */
	public const UPLOAD_TTL   = 86400;
	public const UPLOAD_BYTES = 1048576;

	/**
	 * The settings bundle: most bytes of the JSON text that is read or written.
	 */
	public const BUNDLE_BYTES = 524288;

	/**
	 * The history of finished operations: most entries and most bytes.
	 */
	public const HISTORY_ENTRIES = 100;
	public const HISTORY_BYTES   = 49152;

	/**
	 * The field revisions of one object: most entries, most bytes of the stored document, most age in seconds (180 days), and the most bytes of one
	 * stored field value. A change whose values do not fit is recorded with the field named and the values left out (marked), never cut.
	 */
	public const REVISIONS_PER_OBJECT = 20;
	public const REVISION_BYTES       = 24576;
	public const REVISION_TTL         = 15552000;
	public const REVISION_VALUE_BYTES = 2048;

	/**
	 * The typed revisions of one post (the focus document and the typed schema entries): most entries, most bytes of the stored document, most changed values of
	 * one entry (every entry of a post can be replaced by a new one: twice the entries of a post, and the choice about the templates), and the most bytes of one
	 * stored value (the canonical JSON text of an entry, or a keyphrase). A value over the bound is LEFT OUT and marked, never cut, so it is never restored from a
	 * partial copy. The age bound is REVISION_TTL.
	 */
	public const TYPED_REVISIONS_PER_OBJECT = 20;
	public const TYPED_REVISION_BYTES       = 131072;
	public const TYPED_CHANGES_PER_ENTRY    = 40;
	public const TYPED_VALUE_BYTES          = 16384;

	/**
	 * The bulk editor: rows of one page of the list, and the most posts or terms one operation part takes (the same as OBJECTS).
	 */
	public const BULK_PAGE_MIN = 10;
	public const BULK_PAGE_MAX = 100;

	/**
	 * The most items an operation may hold for a typed schema import, and the most redirect rules of one operation.
	 */
	public const REDIRECTS_PER_OPERATION = 100;

	/**
	 * The most bytes of the journal that one item may take. An object whose rollback data is larger is refused with a code and never journalled partly.
	 */
	public const ITEM_BYTES = 32768;

	/**
	 * The room an operation has for its items at admission, in bytes.
	 */
	public static function item_budget(): int {
		return self::JOURNAL_BYTES - self::JOURNAL_RESERVE;
	}
}
