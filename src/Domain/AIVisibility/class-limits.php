<?php
/**
 * Every bound of the AI visibility family.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AIVisibility;

/**
 * The closed bounds of the family, in one place, as constants: how large the stored documents may be, how much of the site the llms.txt guide may name, how large its text and its scans may be, and how many prompts,
 * brands, samples and previews the brand sampling keeps and how long they live. A value over a bound is refused or cut by the class that owns it and is never silently widened; nothing here grows with the size of the site.
 *
 *  - llms.txt: at most GROUPS_MAX groups, each either an explicit list of at most GROUP_IDS posts or one post type with at most GROUP_ITEMS pages (SCAN_ROWS rows of it are scanned to find them), at most TOTAL_ENTRIES
 *    entries in all, and a text of at most OUTPUT_BYTES bytes. A guide that does not fit is NOT cut: it is refused as "over_budget", never served half and never served as a healthy empty file.
 *  - Sampling: at most PROMPTS_MAX prompts of at most PROMPT_CHARS characters, at most BRANDS_MAX brand names, answers kept up to ANSWER_CHARS characters, at most SAMPLES_MAX samples kept for the days of the settings, and
 *    at most PREVIEWS_MAX previews waiting for a consent, each for PREVIEW_TTL seconds.
 */
final class Limits {

	/**
	 * The most bytes of the stored documents.
	 */
	public const SETTINGS_BYTES = 32768;
	public const SAMPLES_BYTES  = 262144;

	/**
	 * The most characters of the title and of the summary of the llms.txt guide.
	 */
	public const TITLE_CHARS   = 80;
	public const SUMMARY_CHARS = 300;

	/**
	 * The groups: how many, the most characters of the name of one, the most posts of an explicit list and the most pages of a type.
	 */
	public const GROUPS_MAX  = 8;
	public const GROUP_TITLE = 60;
	public const GROUP_IDS   = 50;
	public const GROUP_ITEMS = 50;

	/**
	 * The guide as a whole: the most entries, the most bytes of its text, the most characters of the title and of the description of an entry, and the most rows scanned for one type.
	 */
	public const TOTAL_ENTRIES = 200;
	public const OUTPUT_BYTES  = 65536;
	public const ENTRY_TITLE   = 120;
	public const ENTRY_TEXT    = 200;
	public const SCAN_ROWS     = 500;

	/**
	 * The bytes the readers of the stored rows may take for one group (the bound of the shared bounded readers).
	 */
	public const ROW_BUDGET  = 8388608;
	public const META_BUDGET = 2097152;

	/**
	 * The sampling: prompts, the characters of a prompt, brand names, the characters of a brand name, and the ceiling of the tokens of an answer (the fewest, the most and the default).
	 */
	public const PROMPTS_MAX    = 10;
	public const PROMPT_CHARS   = 300;
	public const BRANDS_MAX     = 5;
	public const BRAND_CHARS    = 60;
	public const TOKENS_MIN     = 64;
	public const TOKENS_MAX     = 1024;
	public const TOKENS_DEFAULT = 400;

	/**
	 * What is kept of a sample: the characters of an answer, the addresses the answer reported, the samples kept, and the days they are kept (the fewest, the most and the default).
	 */
	public const ANSWER_CHARS      = 2000;
	public const URLS_MAX          = 10;
	public const SAMPLES_MAX       = 50;
	public const RETENTION_MIN     = 1;
	public const RETENTION_MAX     = 90;
	public const RETENTION_DEFAULT = 30;

	/**
	 * The previews that wait for a consent, and the seconds each lives.
	 */
	public const PREVIEWS_MAX = 10;
	public const PREVIEW_TTL  = 900;
	public const RUN_GRACE    = 360;

	/**
	 * The rows of a page of a list.
	 */
	public const PAGE_ROWS = 20;
}
