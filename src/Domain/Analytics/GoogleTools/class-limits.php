<?php
/**
 * Every bound of the Google tools (URL Inspection, the keyword watchlist and PageSpeed), in one place.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * The numbers the family keeps, as plain constants. The provider figures are the ones Google documents on 13 October 2026 and are kept here only so
 * that the screens and the tools can name them: they are no promise of Google and may change. The product budgets are the plugin's own and are lower
 * than the documented provider quotas on purpose (a local budget that is spent never asks Google); PageSpeed has no provider figure here because none
 * is documented in the supplied notes, so its budget is the plugin's own conservative choice and a provider answer always wins over it.
 *
 * A document of the family is bounded twice: by the number of entries it may hold and by the bytes of the stored row (the byte figures are never
 * smaller than the largest document the entry caps allow), so nothing larger than the bound is read, decoded or iterated.
 */
final class Limits {

	/**
	 * Documented quota of URL Inspection: requests a day and a minute for one site (property). For the record only.
	 */
	public const INSPECTION_PROVIDER_DAY    = 2000;
	public const INSPECTION_PROVIDER_MINUTE = 600;

	/**
	 * Documented quota of Search Analytics for one site and one user a minute (project and load quotas apply besides). For the record only.
	 */
	public const SEARCH_PROVIDER_MINUTE = 1200;

	/**
	 * The endpoints that have a budget.
	 */
	public const ENDPOINT_INSPECTION = 'inspection';
	public const ENDPOINT_SEARCH     = 'search';
	public const ENDPOINT_PAGESPEED  = 'pagespeed';

	/**
	 * The product budgets: requests a minute and a day for one site, authorization and property (for PageSpeed: one site and key).
	 */
	public const INSPECTION_MINUTE = 20;
	public const INSPECTION_DAY    = 400;
	public const SEARCH_MINUTE     = 30;
	public const SEARCH_DAY        = 600;
	public const PAGESPEED_MINUTE  = 4;
	public const PAGESPEED_DAY     = 100;

	/**
	 * Most targets of one bulk inspection.
	 */
	public const MAX_BULK = 25;

	/**
	 * Most items of the watchlist, snapshots kept per item, snapshots kept in all and the days a snapshot is kept (Search Console keeps 16 months).
	 */
	public const MAX_WATCHED_KEYWORDS = 500;
	public const MAX_HISTORY_PER_ITEM = 60;
	public const MAX_HISTORY_TOTAL    = 2400;
	public const HISTORY_DAYS         = 400;

	/**
	 * The days a watchlist window may cover, and how many Pacific Time days before today its last day lies (the newest days of the data are not final).
	 */
	public const WATCH_DAYS = array( 7, 14, 28, 90 );
	public const LAG_DAYS   = 3;

	/**
	 * Longest page address of a watchlist item, longest query text and the longest label.
	 */
	public const WATCH_PAGE_LENGTH  = 1000;
	public const WATCH_QUERY_LENGTH = 200;
	public const LABEL_LENGTH       = 60;

	/**
	 * Most configured public addresses (entitled by an administrator).
	 */
	public const MAX_URLS = 20;

	/**
	 * Most stored results of each kind, and the days a result is kept at all.
	 */
	public const MAX_INSPECTIONS = 300;
	public const MAX_PAGESPEED   = 48;
	public const RESULT_DAYS     = 120;

	/**
	 * The age after which a stored result is shown as old (not as fresh).
	 */
	public const INSPECTION_FRESH = 86400;
	public const PAGESPEED_FRESH  = 86400;

	/**
	 * The queue: most jobs kept, most jobs that are not finished, most units of one job, most units waiting in all, and the days a finished job is kept.
	 */
	public const MAX_JOBS          = 20;
	public const MAX_ACTIVE_JOBS   = 6;
	public const MAX_UNITS_PER_JOB = 50;
	public const MAX_PENDING_UNITS = 200;
	public const FINISHED_JOB_DAYS = 7;

	/**
	 * A central Google tool operation (CentralToolOperation): the seconds from its first start after which nothing is started or looked at again (the life of the broker's queue job), the fewest seconds between
	 * two looks at a pending one, and the most bytes one unit's operation record (request, echo, receipt) can take as canonical JSON (see QUEUE_BYTES).
	 */
	public const CENTRAL_DEADLINE     = 900;
	public const CENTRAL_POLL_FLOOR   = 10;
	public const CENTRAL_RECORD_BYTES = 10240;

	/**
	 * The lease of a run in seconds, the tries of one unit, and the wait before a retry (doubling, capped); a Retry-After of the provider is honoured within the cap.
	 */
	public const LEASE_SECONDS = 120;
	public const MAX_ATTEMPTS  = 3;
	public const BACKOFF_BASE  = 60;
	public const BACKOFF_CAP   = 3600;

	/**
	 * The cooldown of an endpoint after the provider said the quota is used up or the service had a problem.
	 */
	public const COOLDOWN_BASE = 300;
	public const COOLDOWN_CAP  = 3600;
	public const COOLDOWN_MIN  = 30;

	/**
	 * A run of the schedule: most units, most seconds, and the seconds before the next run.
	 */
	public const TICK_UNITS   = 5;
	public const TICK_SECONDS = 40;
	public const TICK_DELAY   = 60;

	/**
	 * The local cleanup of the stored results and history (no request is made by it): the fewest seconds a tick that only waits for an expiry is asked for ahead (expiries that fall close together are cleaned by one
	 * tick, so the chain of ticks stays sparse), and the seconds before a cleanup that could not be finished (a row that could not be read or written) is tried again.
	 */
	public const RETENTION_MIN_DELAY = 3600;
	public const RETENTION_RETRY     = 900;

	/**
	 * The record of the disconnected connections whose cleanup is not finished (CleanupJournal): the most entries it holds (a full record refuses a new entry, it never drops an old one), the most target
	 * identities of one entry (a connection lists at most one hundred properties, and the one that was chosen may be a hundred and first), the days an entry that only waits for older data without a
	 * provenance to age out under its own retention is kept (the longest retention of the family, the history, plus one day), and the publication epoch of the results and of the history, a whole number
	 * that only grows and that stops at its bound (a bound that is reached is said, never wrapped around).
	 */
	public const CLEANUP_ENTRIES     = 8;
	public const CLEANUP_TARGETS     = 128;
	public const CLEANUP_LEGACY_DAYS = self::HISTORY_DAYS + 1;
	public const EPOCH_MAX           = 2147483647;

	/**
	 * A run a person starts: most units (a PageSpeed unit counts for PSI_WEIGHT of them, because a Lighthouse run takes long), and the most seconds.
	 */
	public const MANUAL_UNITS   = 5;
	public const MANUAL_SECONDS = 25;
	public const PSI_WEIGHT     = 3;

	/**
	 * Most requests of one scheduled PageSpeed run (addresses times strategies times categories).
	 */
	public const SCHEDULE_PSI_UNITS = 24;

	/**
	 * The seconds between two runs of a schedule that an administrator switched on.
	 */
	public const INTERVALS = array(
		'daily'  => 86400,
		'weekly' => 604800,
	);

	/**
	 * The CENTRAL buckets of Results and History (version 2) are bounded apart from, and in addition to, the direct ones (so direct plus central is never an unbounded doubling): at most MAX_CENTRAL_INSPECTIONS stored
	 * central inspections of at most CENTRAL_INSPECTION_BYTES each, at most MAX_CENTRAL_SERIES central watch series (identity and canonical request once, at most CENTRAL_SERIES_BYTES each, plus the snapshots) and at most
	 * MAX_CENTRAL_SNAPS central snapshots of at most CENTRAL_SNAP_BYTES each (the per-item bound MAX_HISTORY_PER_ITEM applies too).
	 */
	public const MAX_CENTRAL_INSPECTIONS  = 150;
	public const CENTRAL_INSPECTION_BYTES = 24576;
	public const MAX_CENTRAL_SERIES       = 60;
	public const CENTRAL_SERIES_BYTES     = 10000;
	public const MAX_CENTRAL_SNAPS        = 1200;
	public const CENTRAL_SNAP_BYTES       = 352;

	/**
	 * The bounds of the stored rows, in bytes.
	 *
	 * The byte figures are the row's TRANSPORT policy (the storage refuses to read or write more); they are derived here from the LOGICAL worst case of the validators (entry counts and text bounds, UTF-8 at four bytes per
	 * character, a quote or backslash at two), never from the former byte figures, which were not proofs. All of it is arithmetic, not a measurement; nothing was run.
	 *
	 * RESULTS_BYTES (19 Nov 2026: raised so that the "Google index" column of the post lists and the editor box can show a stored result for far more than a hundred posts; the cap is the worst case, a real document of ASCII
	 * text is a small fraction of it): the arithmetic below was made for 100 direct and 40 central inspections; for the present 300 direct inspections x about 17,050 = 5,115,000 and 150 central inspections x 24,576 =
	 * 3,686,400, with the unchanged 1,358,400 of PageSpeed, the total is about 10,160,100 plus members, within 10,485,760 (10 MiB). The sentence that follows is the earlier derivation: RESULTS_BYTES, direct: 100 inspections x about 17,050 (address 2,000 characters, 4,000 escaped; inspection result about 12,800: text members of 200, 500, 500 and 6 x 300 characters at four bytes, a link of 400;
	 * about 250 of members) = 1,705,000, and 48 measurements x about 28,300 (address 4,000; the stored result about 24,000: requested and final address of 2,000 characters at four bytes each = 16,000, five warnings of
	 * 200 characters = 4,000, a runtime error about 1,100, five audits about 1,400, field data about 900, members about 600) = 1,358,400. Central: MAX_CENTRAL_INSPECTIONS (40) x CENTRAL_INSPECTION_BYTES (24,576; an entry
	 * is at most the identity 6,600 + address 4,000 + result 12,800 + about 400 = 23,800) = 983,040. Total 4,046,440 + about 300 of members, within 4,194,304 (4 MiB). The former 1,572,864 did NOT hold the direct logical
	 * worst case; that a real document is far smaller (ASCII text, few entries) is a likelihood, not a guarantee.
	 * HISTORY_BYTES, direct: 2,400 snapshots x about 300 (members about 140 and four figures of up to 30 bytes with their keys) = 720,000 + 50 series heads x 70 (the earlier derivation, made when the heads were limited to 50; the heads now follow MAX_WATCHED_KEYWORDS, see the 19 Nov 2026 paragraph below) + about 100 = 723,600 (the former 524,288 did NOT hold it).
	 * Central: MAX_CENTRAL_SERIES (60) x CENTRAL_SERIES_BYTES (10,000: identity 6,600 + canonical request 2,950 + head) = 600,000 + MAX_CENTRAL_SNAPS (1,200) x CENTRAL_SNAP_BYTES (352) = 422,400. Total 1,746,200 + about 200,
	 * within 2,097,152 (2 MiB).
	 * WATCHLIST_BYTES and the history heads (19 Nov 2026, the rank tracker): the watchlist holds up to MAX_WATCHED_KEYWORDS (500, the same for every site) items of at most about 2,300 bytes (query 200 characters at four bytes = 800, page
	 * 1,000 ASCII characters, label 60 characters at four bytes = 240, about 250 of members) = 1,150,000 within 2,097,152 (2 MiB); the direct history then holds up to 500 series heads x 70 = 35,000 beside the 2,400 snapshots of
	 * 720,000, still far within HISTORY_BYTES. The maximum is a technical bound of the stored document and is the same for every site; the plan is the control panel's decision, never made here. Arithmetic, not a measurement.
	 * Whether the direct logical counts can all be reached at once (for example every inspection a maximal four-byte text) is not asserted: the bound is conservative, and a document that would exceed the row is refused by
	 * the storage (nothing is truncated).
	 *
	 * QUEUE_BYTES is the worst case of a valid queue document (version 2), not a guess; every term is enforced by the strict reader or by the counts above (a unit holds an operation record only while it waits, so at
	 * most MAX_PENDING_UNITS records exist, and a terminal unit holds none), and a valid document is therefore never cut or refused for its size:
	 *
	 *   MAX_JOBS (20) x 6,600       the identity of a central job (CentralToolIdentity, site address 2048 printable ASCII bytes at two bytes each when escaped, property 668, the rest fixed)  =   132,000
	 *   MAX_JOBS x MAX_UNITS_PER_JOB (20 x 50 = 1,000) x 230     a unit without its operation record (longest PageSpeed unit about 195)                                              =   230,000
	 *   20 x 130 + 5,000            job members, the lease, 24 budget buckets, 24 cooldowns and the due times                                                                           =     7,600
	 *   MAX_PENDING_UNITS (200) x CENTRAL_RECORD_BYTES (10,240)   the operation records of the units that wait                                                                          = 2,048,000
	 *                                                                                                                                                                   total  2,417,600
	 *
	 * 2,621,440 (2.5 MiB) leaves about 8 percent of room above it. The earlier 262,144 bytes could not hold even twenty waiting central units with a request, an echo and a receipt of several KiB each. The figure
	 * is a bound on stored bytes derived by arithmetic from the validators; it is not a measurement and nothing was run.
	 */
	public const SETTINGS_BYTES  = 65536;
	public const WATCHLIST_BYTES = 2097152;
	public const HISTORY_BYTES   = 2097152;
	public const RESULTS_BYTES   = 10485760;
	public const QUEUE_BYTES     = 2621440;
	public const CLEANUP_BYTES   = 65536;

	/**
	 * The bounds of an export: records and bytes.
	 */
	public const EXPORT_RECORDS = 3000;
	public const EXPORT_BYTES   = 262144;

	/**
	 * Largest answer of Google that is read, in bytes, and the seconds a request waits.
	 */
	public const RESPONSE_BYTES  = 262144;
	public const REQUEST_SECONDS = 20;

	/**
	 * Rows of a page of a list on a screen or in a tool.
	 */
	public const PAGE_ROWS = 20;
}
