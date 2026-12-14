<?php
/**
 * Every bound of the AI family.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The closed bounds of the family, in one place, as constants: how large a stored document may be, how much of a page may be sent, how long a call may take, how many tokens a call may be given and how a reservation is made,
 * how many previews, drafts and calls are kept, and how long a suggestion may be. A value over a bound is refused or cut by the class that owns it and is never silently widened; nothing here grows with the size of the site.
 *
 *  - Documents: the settings, the drafts (previews, drafts and batches) and the ledger of the token budget.
 *  - A call: one request to the model is one non-streaming POST that waits at most TIMEOUT seconds (the ceiling of the shared transport; this family never asks it to wait longer) for at most RESPONSE_BYTES, and is never
 *    started with a body larger than REQUEST_BYTES. The model is asked for at most the tokens the settings allow (MAX_TOKENS_MIN to MAX_TOKENS_MAX); a small ceiling does NOT promise that the call finishes inside TIMEOUT, so
 *    a call that does not is "unknown", never "failed" and never free.
 *  - A reservation: the tokens of a call are reserved BEFORE it is sent, as the guarded estimate of the input (the count of the provider plus MARGIN_PERCENT and MARGIN_FIXED) plus the whole output ceiling. Before the
 *    provider has counted (and in every preview, which counts nothing and sends nothing) the ceiling that is shown is the worst case: every byte of the request a token plus OVERHEAD_TOKENS. These are product guards, not a
 *    billing guarantee.
 *  - Kept: PREVIEW_TTL seconds for a preview and its consent; DRAFTS_MAX drafts; BATCHES_MAX batches of at most BATCH_ITEMS objects, of which BATCH_PER_RUN are run by one call; CALLS_MAX calls in the ledger (the
 *    totals of the windows outlive them) and the totals of the last DAYS_KEPT days and MONTHS_KEPT months; a reservation that is not settled within LEASE seconds is unknown and stays counted.
 */
final class Limits {

	/**
	 * The most bytes of the stored documents.
	 */
	public const SETTINGS_BYTES = 16384;
	public const DRAFTS_BYTES   = 262144;
	public const LEDGER_BYTES   = 65536;

	/**
	 * The tokens the model may answer with: the smallest, the largest and the one a new site starts with.
	 */
	public const MAX_TOKENS_MIN     = 64;
	public const MAX_TOKENS_MAX     = 2048;
	public const MAX_TOKENS_DEFAULT = 800;

	/**
	 * The most post types that can be chosen, the largest cap of a window of the budget (tokens) and the largest typed price (micro dollars for a million tokens).
	 */
	public const TYPES_MAX = 20;
	public const CAP_MAX   = 1000000000;
	public const PRICE_MAX = 10000000000;

	/**
	 * The days a draft is kept: the fewest, the most and the default.
	 */
	public const RETENTION_MIN     = 1;
	public const RETENTION_MAX     = 90;
	public const RETENTION_DEFAULT = 30;

	/**
	 * The seconds the request for a message waits and the seconds the request for a count waits (the two of a call together stay under the half minute that a page request may take), the most bytes of an answer
	 * that are read and the most bytes of a request body.
	 */
	public const TIMEOUT        = 20;
	public const COUNT_TIMEOUT  = 10;
	public const RESPONSE_BYTES = 262144;
	public const REQUEST_BYTES  = 65536;

	/**
	 * What of a page is sent: the most characters of its text, and of each short field (title, excerpt, SEO title and description).
	 */
	public const CONTENT_CHARS = 12000;
	public const FIELD_CHARS   = 500;

	/**
	 * How a reservation is made: the tokens the framing of a request may add, and the margin laid over the count of the provider (a percentage and a fixed number of tokens).
	 */
	public const OVERHEAD_TOKENS = 1024;
	public const MARGIN_PERCENT  = 25;
	public const MARGIN_FIXED    = 256;

	/**
	 * Previews and drafts: previews kept, seconds a preview and its consent live, drafts kept, batches kept, objects of a batch, objects one run of a batch handles, and the rows of a page of a list.
	 */
	public const PREVIEWS_MAX     = 100;
	public const PREVIEW_TTL      = 900;
	public const DRAFTS_MAX       = 100;
	public const BATCHES_MAX      = 10;
	public const GENERATION_ITEMS = 100;
	public const GENERATION_TTL   = 7200;
	public const BATCH_ITEMS      = 20;
	public const BATCH_PER_RUN    = 3;
	public const PAGE_ROWS        = 20;

	/**
	 * Compact preview data, leaving room for the MCP envelope and escaped JSON text within 256 KiB.
	 */
	public const PREVIEW_SUMMARY_BYTES = 65536;

	/**
	 * The most bytes of one exact payload page, including the MCP response envelope.
	 */
	public const PREVIEW_PAGE_BYTES = 1048576;

	/**
	 * The seconds the claim of a draft that is being written (APPLYING) holds the write for one attempt. While it holds, no other approval writes the draft; once it has passed, a person who approves again with the digest they
	 * were shown may resume it, and only with an applier that answers the same operation identifier with the result of the first write (Applier::is_idempotent()). Nothing resumes it by itself.
	 */
	public const APPLY_LEASE = 300;

	/**
	 * The ledger: calls kept, the seconds after which a reservation that nobody settled is unknown, and the windows whose totals are kept.
	 */
	public const CALLS_MAX   = 120;
	public const LEASE       = 180;
	public const DAYS_KEPT   = 3;
	public const MONTHS_KEPT = 2;

	/**
	 * The longest suggestions, in characters.
	 */
	public const TITLE_CHARS        = 120;
	public const DESCRIPTION_CHARS  = 320;
	public const ALT_CHARS          = 200;
	public const FAQ_ITEMS          = 8;
	public const FAQ_QUESTION_CHARS = 200;
	public const FAQ_ANSWER_CHARS   = 600;
	public const HOWTO_STEPS        = 10;
	public const HOWTO_NAME_CHARS   = 200;
	public const HOWTO_STEP_CHARS   = 500;
	public const HOWTO_STEP_NAME    = 100;
}
