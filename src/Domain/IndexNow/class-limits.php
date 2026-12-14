<?php
/**
 * Every bound of the IndexNow module, in one place.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

/**
 * The product limits of IndexNow as named constants, so the code, the status, the screen, the tools and the tests all read the same numbers. The
 * protocol ones come from the IndexNow documentation (one POST holds at most 10,000 URLs; a key is 8 to 128 characters of letters, digits and
 * hyphens); every other number is a product choice made to keep the work bounded, and the documentation gives no retry timing, so the backoff is
 * the product's own, documented here and in Backoff.
 */
final class Limits {

	/**
	 * The one address a notification is sent to. The shared IndexNow endpoint hands the notification to every participating search engine. It is a
	 * constant: no input, setting or filter can change it.
	 */
	public const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/**
	 * Most URLs in one POST (protocol limit).
	 */
	public const MAX_URLS_PER_POST = 10000;

	/**
	 * Largest request body of one POST, in bytes (product limit, well under any server limit; a longer list is split).
	 */
	public const MAX_PAYLOAD_BYTES = 2097152;

	/**
	 * Longest address that is sent, in characters.
	 */
	public const MAX_URL_LENGTH = 2048;

	/**
	 * Fewest and most characters of a key (protocol limit).
	 */
	public const KEY_MIN = 8;
	public const KEY_MAX = 128;

	/**
	 * Random bytes of a generated key: 16 bytes are 32 hexadecimal characters.
	 */
	public const KEY_BYTES = 16;

	/**
	 * Most pages that wait in the queue. A page that does not fit is refused and counted, never swapped for an older one.
	 */
	public const MAX_PENDING = 20000;

	/**
	 * Most pages one scheduled run looks at (and sends, split into POSTs of at most MAX_URLS_PER_POST).
	 */
	public const TICK_URLS = 1000;

	/**
	 * Seconds until the next run when work is left.
	 */
	public const TICK_DELAY = 60;

	/**
	 * Seconds a run owns the batch it took. A run that crashes leaves the batch to the next one after this long.
	 */
	public const LEASE_SECONDS = 120;

	/**
	 * Seconds that must be left of a lease before a request starts; a run with less renews its lease first (by compare-and-swap) so the lease
	 * covers the longest request (20 seconds) and the key file check (10 seconds) with room to spare.
	 */
	public const RENEW_MARGIN = 45;

	/**
	 * Most bytes of stored SEO documents one round of judging reads (the rows are measured on the database server before any value reaches PHP).
	 */
	public const META_BUDGET = 2097152;

	/**
	 * Failed tries of one batch before it is given up (the first try counts as one).
	 */
	public const MAX_ATTEMPTS = 6;

	/**
	 * Seconds to wait after the first failed try; each further failure doubles it, up to BACKOFF_CAP.
	 */
	public const BACKOFF_BASE = 60;

	/**
	 * Longest wait between two tries, in seconds, whatever the server asks for with Retry-After.
	 */
	public const BACKOFF_CAP = 21600;

	/**
	 * Most rows and most days the history keeps.
	 */
	public const HISTORY_ROWS = 200;
	public const HISTORY_DAYS = 30;

	/**
	 * Most pages one manual enqueue (or preview) names.
	 */
	public const MANUAL_IDS = 200;

	/**
	 * Most pages one step of the bulk walk looks at.
	 */
	public const SCAN_STEP = 500;

	/**
	 * Most pages one request collects from saves before it writes them (a bigger import flushes in pieces of this size).
	 */
	public const EVENT_BUFFER = 500;

	/**
	 * Most pages one call of the judge takes (the bounded readers of the stored SEO documents take at most 500 posts at once).
	 */
	public const JUDGE_BATCH = 500;

	/**
	 * Rows of one page of the queue and of the history as a tool or a screen lists them.
	 */
	public const PAGE_ROWS = 50;

	/**
	 * Largest answer read when the key file of the site is checked, in bytes (the Request clamps it to at least 1024).
	 */
	public const KEY_BODY_BYTES = 1024;

	/**
	 * The limits as plain data, for the status.
	 *
	 * @return array<string, int>
	 */
	public static function to_array(): array {
		return array(
			'max_urls_per_post'  => self::MAX_URLS_PER_POST,
			'max_payload_bytes'  => self::MAX_PAYLOAD_BYTES,
			'max_url_length'     => self::MAX_URL_LENGTH,
			'max_pending'        => self::MAX_PENDING,
			'urls_per_run'       => self::TICK_URLS,
			'run_delay_seconds'  => self::TICK_DELAY,
			'lease_seconds'      => self::LEASE_SECONDS,
			'lease_renew_margin' => self::RENEW_MARGIN,
			'meta_budget_bytes'  => self::META_BUDGET,
			'max_attempts'       => self::MAX_ATTEMPTS,
			'backoff_base'       => self::BACKOFF_BASE,
			'backoff_cap'        => self::BACKOFF_CAP,
			'history_rows'       => self::HISTORY_ROWS,
			'history_days'       => self::HISTORY_DAYS,
			'manual_ids'         => self::MANUAL_IDS,
			'scan_step'          => self::SCAN_STEP,
			'key_min_characters' => self::KEY_MIN,
			'key_max_characters' => self::KEY_MAX,
		);
	}
}
