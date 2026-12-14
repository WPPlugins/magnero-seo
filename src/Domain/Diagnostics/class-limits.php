<?php
/**
 * Every bound of the diagnostics family, in one place.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use MagneroSEO\Domain\Crawler\Limits as CrawlerLimits;

/**
 * The numbers the robots.txt rules, the served-output diagnosis, the live audit phase and the visible breadcrumb obey, as named constants, so that the code, the screen, the
 * tools and the report all read the same figures. The request budget is the one of the link checker on purpose (a diagnostics request goes through the same pinned fetcher,
 * the same host rate and the same bounds), so a limit that both families share is written once, in Domain\Crawler\Limits, and only named here.
 */
final class Limits {

	/**
	 * The authored virtual robots.txt rules: most bytes, most lines, longest line, most kept revisions and most bytes of the whole stored document (the current text and every
	 * kept revision; the oldest revision is dropped first to make a new one fit).
	 */
	public const RULES_BYTES     = 65536;
	public const RULES_LINES     = 1000;
	public const RULE_LINE_BYTES = 2048;
	public const REVISIONS       = 20;
	public const RULES_DOC_BYTES = 1048576;

	/**
	 * The import of rules from an address: the most decompressed bytes that are fetched (an oversized file is refused whole, never cut), the most redirects (each one judged
	 * like any address) and the seconds a preview stays valid for an apply.
	 */
	public const IMPORT_BYTES     = 524288;
	public const IMPORT_REDIRECTS = 5;
	public const PREVIEW_TTL      = 900;

	/**
	 * Served output: most decompressed bytes of an HTML page and of a robots.txt, most bytes of the response headers that are read, and the bounds of the structured data
	 * (aggregate bytes of every JSON-LD block, nesting depth and nodes in all).
	 */
	public const HTML_BYTES    = 524288;
	public const ROBOTS_BYTES  = 524288;
	public const HEADER_BYTES  = CrawlerLimits::HEADER_BYTES;
	public const JSONLD_BYTES  = 131072;
	public const JSONLD_DEPTH  = 16;
	public const JSONLD_NODES  = 1000;
	public const MIXED_SAMPLES = 20;

	/**
	 * A sitemap file: most decompressed bytes, most child documents one run asks for, most sitemap lines of a robots.txt that are listed, and the longest address kept.
	 */
	public const SITEMAP_BYTES       = 4194304;
	public const SITEMAP_PER_TICK    = 10;
	public const SITEMAP_LINES       = 100;
	public const SITEMAP_CHILDREN    = 200;
	public const URL_BYTES           = 2048;
	public const MEMBERSHIP_PER_FILE = 5000;
	public const MEMBERSHIP_DOC      = 786432;

	/**
	 * The live audit phase: source objects planned per tick, seconds and network requests of a tick, seconds between two request starts to one origin, the longest wait of
	 * one request, attempts at one object and redirect hops of one page. All of them are the very numbers of the link checker.
	 */
	public const OBJECTS_PER_TICK = 25;
	public const TICK_SECONDS     = CrawlerLimits::TICK_SECONDS;
	public const TICK_REQUESTS    = CrawlerLimits::TICK_REQUESTS;
	public const GAP_DEFAULT      = CrawlerLimits::GAP_DEFAULT;
	public const GAP_MIN          = CrawlerLimits::GAP_MIN;
	public const GAP_MAX          = CrawlerLimits::GAP_MAX;
	public const REQUEST_TIMEOUT  = CrawlerLimits::REQUEST_TIMEOUT;
	public const STEP_MIN_SECONDS = CrawlerLimits::STEP_MIN_SECONDS;
	public const MAX_ATTEMPTS     = 3;
	public const HOPS             = CrawlerLimits::HOPS;
	public const RUN_LEASE        = CrawlerLimits::RUN_LEASE;
	public const RETRY_DELAY      = 30;
	public const WAIT_STAGES      = 60;
	public const RETRY_ITEMS      = 50;

	/**
	 * What the live phase keeps: rows of findings, bytes of their document, lines of history and seconds a row stays. A row that does not fit is counted, never silent.
	 */
	public const RESULT_ROWS      = 800;
	public const RESULT_DOC_BYTES = 786432;
	public const HISTORY          = 12;
	public const STATE_DOC_BYTES  = 262144;
	public const SAMPLES          = 5;
	public const PAGE_ROWS        = 50;

	/**
	 * The visible breadcrumb: longest home label and longest separator, in characters.
	 */
	public const LABEL_CHARS     = 40;
	public const SEPARATOR_CHARS = 8;

	/**
	 * The limits as plain data, for the status.
	 *
	 * @return array<string, int>
	 */
	public static function to_array(): array {
		return array(
			'rules_bytes'         => self::RULES_BYTES,
			'rules_lines'         => self::RULES_LINES,
			'revisions'           => self::REVISIONS,
			'import_bytes'        => self::IMPORT_BYTES,
			'import_redirects'    => self::IMPORT_REDIRECTS,
			'preview_seconds'     => self::PREVIEW_TTL,
			'html_bytes'          => self::HTML_BYTES,
			'robots_bytes'        => self::ROBOTS_BYTES,
			'header_bytes'        => self::HEADER_BYTES,
			'jsonld_bytes'        => self::JSONLD_BYTES,
			'jsonld_depth'        => self::JSONLD_DEPTH,
			'jsonld_nodes'        => self::JSONLD_NODES,
			'sitemap_bytes'       => self::SITEMAP_BYTES,
			'sitemap_per_tick'    => self::SITEMAP_PER_TICK,
			'objects_per_tick'    => self::OBJECTS_PER_TICK,
			'seconds_per_tick'    => self::TICK_SECONDS,
			'requests_per_tick'   => self::TICK_REQUESTS,
			'gap_seconds'         => self::GAP_DEFAULT,
			'request_timeout'     => self::REQUEST_TIMEOUT,
			'attempts_per_object' => self::MAX_ATTEMPTS,
			'redirect_hops'       => self::HOPS,
			'result_rows'         => self::RESULT_ROWS,
			'history'             => self::HISTORY,
		);
	}
}
