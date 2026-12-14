<?php
/**
 * Every bound of the link checker, in one place.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * The product limits of the link checker as named constants, so the code, the status, the screen, the tools and the checks all read the same numbers.
 * Every number here is a product choice made to keep the work bounded; the only standard-derived ones are the robots file capacity (RFC 9309 asks for
 * at least 500 KiB; the product reads 512 KiB) and the redirect depth of a robots file (the standard recommends following at least five).
 */
final class Limits {

	/**
	 * The product token the robots rules are matched against (letters, hyphens and underscores only, as RFC 9309 asks) and the name that is sent as the
	 * user agent. It names the product only: no site address, no version of a library, no email address.
	 */
	public const PRODUCT_TOKEN = 'Magnero-SEO';

	/**
	 * Most posts one manual request names, and most posts one step of the site scan reads.
	 */
	public const MANUAL_POSTS = 100;
	public const SCAN_STEP    = 100;

	/**
	 * Largest stored content of one source post that is read, in bytes. A post above it is refused whole, never cut.
	 */
	public const SOURCE_BYTES = 524288;

	/**
	 * Most bytes of stored content one step of the site scan reads in all. The step stops after the post that passes it and says so (the rows limit
	 * above is not a memory budget: a hundred posts of the largest size would be fifty megabytes); the next step continues after the last post it read.
	 */
	public const SCAN_STEP_BYTES = 8388608;

	/**
	 * Most candidate links one post queues. Links above it are counted and reported as refused (the scan of that post is partial), never dropped silently.
	 */
	public const LINKS_PER_POST = 200;

	/**
	 * Longest target address that is stored or sent, in bytes; longest host, in bytes; longest fragment that is kept for display, in characters.
	 */
	public const URL_BYTES      = 2048;
	public const HOST_BYTES     = 253;
	public const FRAGMENT_CHARS = 128;

	/**
	 * Most candidates waiting in the queue and most rows of the result history. A candidate or a result that does not fit is refused and counted.
	 */
	public const QUEUE_ITEMS = 2000;
	public const RESULT_ROWS = 2000;

	/**
	 * Days a result stays in the history.
	 */
	public const RESULT_DAYS = 30;

	/**
	 * Largest stored text of the queue document, of the result history and of the robots library, in bytes. A write that would be larger is refused as full.
	 */
	public const QUEUE_DOC_BYTES  = 1048576;
	public const RESULT_DOC_BYTES = 4194304;
	public const ROBOTS_DOC_BYTES = 524288;
	public const RATE_DOC_BYTES   = 131072;

	/**
	 * Most candidates that hold a redirect chain in progress at the same time (their current address is stored).
	 */
	public const CHAINS_IN_PROGRESS = 25;

	/**
	 * Most redirect hops of a status check and of a robots file, and the longest address of a hop that is stored for display, in characters.
	 */
	public const HOPS             = 5;
	public const ROBOTS_REDIRECTS = 5;
	public const HOP_URL_CHARS    = 256;
	public const FINAL_URL_CHARS  = 512;

	/**
	 * Most requests and most seconds of one run of the schedule (and of "process now"), and the longest wait of one request. The wait of a request is cut
	 * to what is left of the run. A request is not started with less than STEP_MIN_SECONDS left.
	 */
	public const TICK_REQUESTS    = 5;
	public const TICK_SECONDS     = 20;
	public const REQUEST_TIMEOUT  = 10;
	public const STEP_MIN_SECONDS = 2;

	/**
	 * Most steps of one run (a step settles or moves one candidate, with or without a request), so that a run that only discards candidates is bounded as well.
	 */
	public const TICK_STEPS = 40;

	/**
	 * Seconds a run owns the queue, and seconds that must be left of it before a request starts (a run with less renews it first).
	 */
	public const RUN_LEASE    = 60;
	public const RENEW_MARGIN = 30;

	/**
	 * Seconds until the next run when work is left and nothing says when it is due; the shortest and the longest wait that is asked of the schedule.
	 */
	public const TICK_DELAY = 30;
	public const MIN_DELAY  = 2;
	public const MAX_DELAY  = 3600;

	/**
	 * Largest answer that is read: a robots file, the body of a status check that had to use GET (the body is never kept), and the headers of any answer.
	 */
	public const ROBOTS_BYTES      = 524288;
	public const STATUS_BODY_BYTES = 65536;
	public const HEADER_BYTES      = 16384;

	/**
	 * Retries of a candidate after a failure that may pass, the wait before the first retry (it doubles each time) and the longest wait, in seconds, whatever
	 * the server asks for with Retry-After.
	 */
	public const MAX_RETRIES     = 3;
	public const BACKOFF_BASE    = 600;
	public const BACKOFF_CAP     = 21600;
	public const RETRY_AFTER_CAP = 21600;

	/**
	 * The rate of one host: the default and the allowed range of the gap between two requests, in seconds, the requests in flight at once, the longest
	 * crawl delay that a robots file may ask for (a product extension, not a rule of the standard), how many hosts are tracked and for how long a quiet one is
	 * kept, and the seconds a request holds its host.
	 */
	public const GAP_DEFAULT     = 2;
	public const GAP_MIN         = 1;
	public const GAP_MAX         = 60;
	public const CONCURRENCY     = 1;
	public const CRAWL_DELAY_MAX = 30;
	public const RATE_HOSTS      = 500;
	public const RATE_KEEP       = 3600;
	public const REQUEST_LEASE   = 30;

	/**
	 * The robots library: most origins kept, longest freshness of an answer (RFC 9309: at most 24 hours), the shorter wait before a failed fetch is tried
	 * again, most rules kept for the product token, and the longest rule that is kept, in bytes. A longer file or a longer rule set is "not checked".
	 */
	public const ROBOTS_ORIGINS      = 100;
	public const ROBOTS_TTL          = 86400;
	public const ROBOTS_NEGATIVE_TTL = 900;
	public const ROBOTS_RULES        = 1000;
	public const ROBOTS_RULE_BYTES   = 512;
	public const ROBOTS_LINE_BYTES   = 4096;

	/**
	 * Seconds a result of an address is reused for another source that links to it, without asking the other server again.
	 */
	public const REUSE_SECONDS = 600;

	/**
	 * Name resolution: most names followed through CNAME records and most addresses of one answer that are judged.
	 */
	public const DNS_DEPTH     = 8;
	public const DNS_ADDRESSES = 32;

	/**
	 * Rows of one page of the results, most identifiers one bulk call takes.
	 */
	public const PAGE_ROWS = 50;
	public const BULK_IDS  = 100;

	/**
	 * The limits as plain data, for the status.
	 *
	 * @return array<string, int>
	 */
	public static function to_array(): array {
		return array(
			'manual_posts'         => self::MANUAL_POSTS,
			'scan_step_posts'      => self::SCAN_STEP,
			'source_bytes'         => self::SOURCE_BYTES,
			'scan_step_bytes'      => self::SCAN_STEP_BYTES,
			'steps_per_run'        => self::TICK_STEPS,
			'links_per_post'       => self::LINKS_PER_POST,
			'url_bytes'            => self::URL_BYTES,
			'queue_items'          => self::QUEUE_ITEMS,
			'result_rows'          => self::RESULT_ROWS,
			'result_days'          => self::RESULT_DAYS,
			'chains_in_progress'   => self::CHAINS_IN_PROGRESS,
			'redirect_hops'        => self::HOPS,
			'robots_redirects'     => self::ROBOTS_REDIRECTS,
			'requests_per_run'     => self::TICK_REQUESTS,
			'seconds_per_run'      => self::TICK_SECONDS,
			'request_timeout'      => self::REQUEST_TIMEOUT,
			'run_lease_seconds'    => self::RUN_LEASE,
			'robots_bytes'         => self::ROBOTS_BYTES,
			'status_body_bytes'    => self::STATUS_BODY_BYTES,
			'header_bytes'         => self::HEADER_BYTES,
			'max_retries'          => self::MAX_RETRIES,
			'backoff_base'         => self::BACKOFF_BASE,
			'backoff_cap'          => self::BACKOFF_CAP,
			'gap_default'          => self::GAP_DEFAULT,
			'gap_min'              => self::GAP_MIN,
			'gap_max'              => self::GAP_MAX,
			'concurrency_per_host' => self::CONCURRENCY,
			'crawl_delay_max'      => self::CRAWL_DELAY_MAX,
			'rate_hosts'           => self::RATE_HOSTS,
			'robots_origins'       => self::ROBOTS_ORIGINS,
			'robots_ttl'           => self::ROBOTS_TTL,
			'robots_rules'         => self::ROBOTS_RULES,
			'reuse_seconds'        => self::REUSE_SECONDS,
			'page_rows'            => self::PAGE_ROWS,
			'bulk_ids'             => self::BULK_IDS,
		);
	}
}
