<?php
/**
 * The fixed limits of link editing.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

/**
 * Every bound of the preview, apply and rollback of link changes in one place, so that a screen, a tool and a service
 * cannot disagree about what is too much. Nothing here is a default that a caller may raise.
 *
 * The journal bounds are the ones of the migration gate (MIG-01): at most 100 objects and 256 KiB of journal in one
 * operation. A selection of more posts is split by the caller into several operations of at most OBJECTS posts each,
 * each with its own preview, confirmation and journal; nothing is trimmed behind the caller's back.
 */
final class Capacity {

	/**
	 * Most posts of one operation.
	 */
	public const OBJECTS = 100;

	/**
	 * Largest post body that is read for an edit, in bytes. A larger post is skipped with a reason, never cut.
	 */
	public const CONTENT_BYTES = 524288;

	/**
	 * Most changes of one post in one operation. A post with more matches is skipped as a whole.
	 */
	public const EDITS = 25;

	/**
	 * Most bytes of the changed fragments of one post (what is kept to roll it back).
	 */
	public const PATCH_BYTES = 4096;

	/**
	 * Most bytes of the journal of one operation: the ledger entry of the operation plus the changed fragments of all of its posts.
	 */
	public const JOURNAL_BYTES = 262144;

	/**
	 * Bytes of the journal budget that the ledger entry may still grow by while the operation runs (status changes, codes).
	 */
	public const JOURNAL_RESERVE = 12288;

	/**
	 * Most operations the ledger keeps (previews, running, finished). Operations that still hold rollback data are never removed to make room.
	 */
	public const OPERATIONS = 8;

	/**
	 * How long a preview may be confirmed, in seconds.
	 */
	public const PREVIEW_TTL = 86400;

	/**
	 * Most journal entries (operations whose changes can still be rolled back) of one post.
	 */
	public const ENTRIES_PER_POST = 4;

	/**
	 * Largest journal document of one post, in bytes.
	 */
	public const POST_JOURNAL_BYTES = 16384;

	/**
	 * Most fragments shown for one post.
	 */
	public const FRAGMENTS = 3;

	/**
	 * Bytes of context shown on each side of a fragment.
	 */
	public const FRAGMENT_CONTEXT = 48;

	/**
	 * Most automatic link rules.
	 */
	public const RULES = 50;

	/**
	 * Shortest and longest phrase of a rule or an insertion, in characters.
	 */
	public const PHRASE_MIN = 2;
	public const PHRASE_MAX = 80;

	/**
	 * Longest address that is written into a link, in bytes.
	 */
	public const URL_BYTES = 1024;

	/**
	 * Most posts a discovery (posts that link to an address, posts that contain a phrase) lists in one page.
	 */
	public const DISCOVERY_PAGE = 100;

	/**
	 * Largest page number of a discovery.
	 */
	public const DISCOVERY_PAGES = 50;

	/**
	 * Largest body the output-time linking reads, in bytes; a longer one is shown as it is.
	 */
	public const RENDER_CONTENT_BYTES = 262144;

	/**
	 * Most links the output-time linking adds to one page, and the most rules whose target it resolves for one page.
	 */
	public const RENDER_LINKS    = 20;
	public const RENDER_RESOLVED = 10;

	/**
	 * Most block comments that are open at once while a body is read (a deeper nesting is read as a risk and the link is skipped).
	 */
	public const BLOCK_DEPTH = 64;

	/**
	 * Most occurrences of one phrase that are considered in one text node, and most occurrences that are considered in one body altogether. A body that goes
	 * beyond either is refused with a code (match_budget), never planned from a part of the matches: a partial list would change which occurrences win.
	 */
	public const NODE_CANDIDATES = 64;
	public const CANDIDATES      = 1000;

	/**
	 * Most tags read in one body; a body with more is skipped as unreadable.
	 */
	public const TOKENS = 200000;
}
