<?php
/**
 * Register of every data entry the product owns.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

use MagneroSEO\Domain\Portability\Names as PortabilityNames;

/**
 * The one explicit register of everything the product persists. Uninstall deletes exactly what is listed
 * here, by full key; there is no prefix or LIKE match anywhere, so a neighbour's "magneroseo_…"-looking data is
 * never touched. A key that the code creates but this class does not list is a defect: the unit tests compare
 * the source tree with this register.
 *
 * Categories the product does not use yet stay as empty lists on purpose, so adding a role later is a
 * change to this register (and the uninstaller refuses to run past a non-empty category it has no deletion for)
 * instead of something that is forgotten. The role policy is plugin data in an option, not a WordPress role: no role and no capability is installed, so
 * the "roles" category has nothing to delete and stays empty. The queue of the analysis, link and audit work keeps its job document and its lock in
 * options (listed with the options) and its per-post results in post meta, so the "queues" category has nothing of its own and stays empty too.
 * The eight cron hooks (the cleanup of the 404 monitor, the queue tick, the analysis of one post, the run of IndexNow, the run of the link checker, the run of the Google tools, the run of the notifications and the network provisioning tick) are listed by their hook name; the
 * uninstaller clears every event of those exact hooks, with any arguments, whether or not the data is kept (see CronHooks).
 *
 * The AI suggestions (four options), the AI visibility family (two), the notifications (four, and the one cron hook of their run) and the visitor measurement (one) own eleven options in all, listed below and
 * classified by family_rows(): the four settings rows are authored data and the ONLY ones that are autoloaded (each module switch is read at every boot); the two encrypted keys are secrets, the drafts, the ledger, the
 * outbox and the samples are working data and the history is derived data, and none of them is ever autoloaded. They own no meta key, no table and no transient; an uninstall that deletes data removes them by their
 * full names and a deactivation keeps them.
 *
 * The Google tools (URL Inspection, the keyword watchlist and PageSpeed) own seven options, all listed below and classified by google_tools_rows(): the settings and the watchlist (authored), the history and
 * the results (derived from what Google answered), the queue and the record of the disconnected connections whose cleanup is not finished (working data) and the encrypted PageSpeed API key (a secret). None is
 * autoloaded; they own no meta key, no table and no transient, and the one cron hook of their run is listed with the others. An uninstall that deletes data removes them by their full names like every other
 * entry here, and a deactivation keeps them (and clears the hook).
 *
 * The diagnostics (the virtual robots.txt rules, the live HTTP phase of the site audit and the visible breadcrumb) own five options, all listed below and classified by diagnostics_rows(): the
 * configuration (autoloaded: the module switch is read at every boot) and the authored rules with their revisions are AUTHORED data; the working state, the observations and the digests of the scanned
 * sitemap files are derived or working data and a cache. They own no meta key, no table, no transient and no cron hook of their own: the live phase runs on the shared event of the queue. An uninstall
 * that deletes data removes them by their full names like every other entry here, and a deactivation keeps them.
 *
 * The technical module owns one row, the option of its versioned settings (its switch, which is off by default, is read at every boot, so the row is autoloaded); the advanced robots
 * directives of a post or a term are fields of the per object document that is listed below already. The link checker owns five options (its configuration with the switch, which
 * is off by default and the only autoloaded one, its queue, its results, its robots.txt library and its per host rate state) and the one cron hook of its run. The news, video and
 * podcast outputs own one option (their configuration, whose switches are off by default, autoloaded because "any output is on" is read at every boot)
 * and one post meta key (the document of a post: the news choice, the videos and the fields of an episode, the GUID of an episode included, which is authored data).
 *
 * Link editing (LNK-05 and LNK-06) owns three rows, all listed below: the option of its automatic link rules, the option of its ledger of operations and the post meta
 * key of the journal that makes a change of one post reversible. It has no cron hook of its own (its batches are jobs of the shared queue) and no transient apart from the
 * one-shot notices every admin screen shares. The advanced schema owns two rows: the post meta key of the schema document of a post and the option of the template
 * library. The journal and the schema document are written by the product only, so an uninstall that deletes data removes them by their full key like every other
 * entry here, and a deactivation keeps them.
 *
 * The analysis policy owns one row, the option listed above (authored data, never autoloaded, no cron hook, table or meta key of its own): the uninstall removes it by its full name like every
 * other entry here and a deactivation keeps it. The listeners that ask for an automatic analysis (AnalysisFactory::register_events()) are registered on every request and do nothing while that
 * policy, whose default is off, does not allow it.
 *
 * The network provisioning (the schema preparation of the existing sites of a network) owns two options and one cron hook, all three on the MAIN site of the network and nothing at network level: the job document and the lock of its
 * own queue are WORKING data (network_provision_rows(): never autoloaded, no secret, no site content) and the hook is the one wake of that queue. The register lists them like every other entry, so an uninstall that deletes data would remove them by their full names; the network
 * uninstall itself is a separate task and still refused. The provisioning writes no network option, no meta key, no table of its own and no new category.
 *
 * The license owns ONE row, the option of its record (license_rows(): derived, never autoloaded, no key, never exported). The plugin no longer writes it (the old license key code was removed); the row is
 * kept so that an uninstall that deletes data still removes it from a site that stored it with an earlier version, and so that the first-activation check still counts it as a site that was set up. The first-activation opening of the setup guide owns one working option of its own, and the commerce outbox one non-autoloaded option of pending change events.
 *
 * The two custom tables of the redirect and 404 modules are listed by their name without the site's table prefix
 * ("<prefix>" . entry is the real table name, built for the current site only). The schema version marker of those
 * tables is an option and is listed with the options.
 *
 * The portability family (imports from other SEO plugins, the settings file, CSV, the bulk editor and the field revisions) owns the rows of Domain\Portability\Names, which this register takes by asking that
 * class (Names::options() and its two meta keys) and never by copying a list: the operation slots, the history and the private copy of the last CSV file are options (never autoloaded, written only by the code of
 * the family and by compare and swap), and the field revisions of a post or a term and the typed revisions of a post (its focus keyphrases and its schema entries) are one meta row of their own each.
 * portability_rows() says what each of them is: "working" data (the journal of an operation, the history, the upload: the product's own state of work) or "derived" data (a private journal kept with one object,
 * made of copies of earlier values), whether the row copies text that a person wrote, and its autoload flag. None of them is exported by the core export (the two journals are skipped by the export filters of the
 * family), none of them is a table, a transient, a cron hook or a user row (the family schedules nothing), and none of them is read by a visitor. An uninstall that deletes data removes them by their full key like
 * every other entry here, and a deactivation keeps them; the journal of an object goes with the object when WordPress deletes it.
 *
 * The public SEO output (the head of a page as REST data and the block bindings source) owns ONE row, the option of its four switches, which is tiny and autoloaded because the master switch is read at every
 * boot; it keeps no cache, no queue, no meta and no cron hook. The propagation of a change of the schema template library, of the terms of a post or of the schema switch to the dates of the sitemap owns
 * two more options (its working state and the copy of the library as it was before the first pending change), both NOT autoloaded; presentation_rows() classifies the three. The propagation uses the shared
 * event of the queue and adds no cron hook; an uninstall that deletes data removes the three rows by their full names and a deactivation keeps them.
 */
final class OwnedData {

	/**
	 * The site settings document (autoloaded). Also carries the uninstall retention choice.
	 */
	public const OPTION_SETTINGS = 'magneroseo_settings';

	/**
	 * The data version a finished, clean migration pass recorded.
	 */
	public const OPTION_DATA_VERSION = 'magneroseo_data_version';

	/**
	 * Progress of the explicit migration: stage, cursor and counters. No content, URLs or secrets.
	 */
	public const OPTION_MIGRATION_CHECKPOINT = 'magneroseo_migration_checkpoint';

	/**
	 * The single-owner migration lock: "<owner>|<expiry timestamp>".
	 */
	public const OPTION_MIGRATION_LOCK = 'magneroseo_migration_lock';

	/**
	 * The non-autoloaded marker of the schema version that was last verified for the redirect and 404 tables.
	 */
	public const OPTION_REDIRECT_SCHEMA_VERSION = 'magneroseo_redirect_schema_version';

	/**
	 * The settings document of the 404 monitor (autoloaded; its own version, apart from the site settings).
	 */
	public const OPTION_NOTFOUND_SETTINGS = 'magneroseo_notfound_settings';

	/**
	 * The stored business locations of the Local SEO module: one non-autoloaded JSON text, written only by compare and swap.
	 */
	public const OPTION_LOCAL_LOCATIONS = 'magneroseo_local_locations';

	/**
	 * The preferences of the Local SEO module (its switch, off by default): one JSON text, autoloaded once it exists.
	 */
	public const OPTION_LOCAL_PREFS = 'magneroseo_local_prefs';

	/**
	 * The preferences of the Commerce (shop SEO) module (its switch, off by default): one JSON text, autoloaded once it exists, written only by compare and swap.
	 */
	public const OPTION_COMMERCE_PREFS = 'magneroseo_commerce_prefs';

	/**
	 * The pending commerce change events of the site (the commerce outbox): one non-autoloaded, versioned JSON text, written only by compare and swap. It names products by provider and post ID, never a value.
	 */
	public const OPTION_COMMERCE_OUTBOX = 'magneroseo_commerce_outbox';

	/**
	 * The preferences of the multilingual layer (its switch, off by default, and the sitemap scope): one versioned JSON text, autoloaded once it exists, written only by compare and swap. It holds
	 * two choices and nothing of the site's languages: no language, no locale, no provider ID.
	 */
	public const OPTION_MULTILINGUAL_PREFS = 'magneroseo_multilingual_prefs';

	/**
	 * The role policy: which WordPress role may do what with the product, one non-autoloaded, versioned JSON text written only by compare and swap. It holds
	 * grants only: no WordPress role and no capability is ever created, changed or removed by the product (the "roles" category below stays empty on purpose).
	 */
	public const OPTION_ACCESS_POLICY = 'magneroseo_access_policy';

	/**
	 * The progress of the setup guide: which step was answered or skipped, the answers not yet applied and whether the guide was finished. One non-autoloaded,
	 * versioned JSON text written only by compare and swap; the settings themselves stay in the one settings document.
	 */
	public const OPTION_SETUP_STATE = 'magneroseo_setup_state';

	/**
	 * The pending first-activation opening of the setup guide: "1|<user id>|<expiry timestamp>", written by the interactive activation of a fresh install, read on the
	 * next admin page of that user and deleted as it is used (or when it expired). Working data, never autoloaded, no secret; it never holds a setting.
	 */
	public const OPTION_SETUP_ONBOARDING = 'magneroseo_setup_onboarding';

	/**
	 * The license record that earlier versions of the plugin stored (a non-autoloaded, versioned JSON document; never a license key, only a masked form and a digest). No code writes or reads it any more;
	 * the name stays registered so that an uninstall removes it and the first-activation check counts it; license_rows() classifies it.
	 */
	public const OPTION_LICENSE = 'magneroseo_license';

	/**
	 * The state of the account connection (Infrastructure\WordPress\Platform\PlatformState::OPTION, which must stay this name): one non-autoloaded, strictly versioned JSON document of at most 64 KiB, written
	 * only by compare and swap. It holds the sealed (encrypted) private key of the site and the sealed polling secret of a pairing, and the raw signed grant; platform_rows() classifies it as a secret.
	 */
	public const OPTION_PLATFORM = 'magneroseo_platform';

	/**
	 * The job document of the shared queue (analysis, link scan, site audit): the jobs and a short bounded history, one non-autoloaded, versioned JSON text.
	 */
	public const OPTION_QUEUE_JOBS = 'magneroseo_queue_jobs';

	/**
	 * The lock row of the shared queue: "<owner>|<expiry timestamp>", held while one batch runs.
	 */
	public const OPTION_QUEUE_LOCK = 'magneroseo_queue_lock';

	/**
	 * The job document of the network provisioning queue: working data of the MAIN site of a network (never a network option), one non-autoloaded, versioned JSON text. It keeps the schema
	 * preparation of the existing sites apart from the ordinary content jobs of OPTION_QUEUE_JOBS.
	 */
	public const OPTION_NETWORK_PROVISION_JOBS = 'magneroseo_network_provision_jobs';

	/**
	 * The lock row of the network provisioning queue, held on the main site while one batch runs: "<owner>|<expiry timestamp>", working data, never autoloaded.
	 */
	public const OPTION_NETWORK_PROVISION_LOCK = 'magneroseo_network_provision_lock';

	/**
	 * The state of the link and image scan (the generation of the stored link documents and whether it is complete).
	 */
	public const OPTION_LINKS_STATE = 'magneroseo_links_state';

	/**
	 * The latest site audit summary and its short history.
	 */
	public const OPTION_AUDIT_STATE = 'magneroseo_audit_state';

	/**
	 * The audit ignore list: rules and post/rule pairs the site owner asked not to see again.
	 */
	public const OPTION_AUDIT_IGNORED = 'magneroseo_audit_ignored';

	/**
	 * The policy of the content analysis (which rules are on, the weight of each, how the text is chosen and whether a save of a post asks for a new analysis, which is OFF by default): one
	 * non-autoloaded, versioned canonical JSON text with a revision, written only by compare and swap on that revision (a change that lost a race is refused, never merged). AUTHORED data: what
	 * an administrator chose. It holds no text of any post. A stored result carries the digest of the policy it was made under; the results are derived data and live in the post meta above.
	 */
	public const OPTION_ANALYSIS_POLICY = 'magneroseo_analysis_policy';

	/**
	 * The switch of the optional services (connections), off by default: one small JSON text, autoloaded once it exists.
	 */
	public const OPTION_CONNECTIONS_PREFS = 'magneroseo_connections_prefs';

	/**
	 * The plaintext configuration of the connections (client ID, services, selected properties, pending authorization). It holds no secret.
	 */
	public const OPTION_CONNECTIONS_CONFIG = 'magneroseo_connections_config';

	/**
	 * The encrypted vault of the connections (client secret and tokens as ciphertext only), non-autoloaded.
	 */
	public const OPTION_CONNECTIONS_VAULT = 'magneroseo_connections_vault';

	/**
	 * The lock row that serializes the changes of the connections and the refresh of a token: "<owner>|<expiry timestamp>".
	 */
	public const OPTION_CONNECTIONS_LOCK = 'magneroseo_connections_lock';

	/**
	 * The bounded cache of the analytics reports (a few entries of limited size, keyed by a hash), non-autoloaded.
	 */
	public const OPTION_ANALYTICS_CACHE = 'magneroseo_analytics_cache';

	/**
	 * The explicit report backend of this site ("direct" or "central"), its monotonic revision and the one saved status pin of the central Google broker (Infrastructure\WordPress\Connections\Broker\BrokerStore): one non-autoloaded,
	 * closed, versioned canonical JSON text written only by compare and swap. It holds no Google credential, token, installation key or raw provider body; broker_rows() classifies it. A missing row means the direct backend.
	 */
	public const OPTION_CONNECTIONS_BROKER = 'magneroseo_connections_broker';

	/**
	 * The bounded cache of the reports fetched through the central Google broker (Infrastructure\WordPress\Connections\Broker\BrokerReportCache): at most twelve typed tables, each bound to the full identity of the broker target and the pin
	 * revision, one non-autoloaded, versioned canonical JSON text written only by compare and swap. It is derived data and is apart from OPTION_ANALYTICS_CACHE, which keeps the direct reports.
	 */
	public const OPTION_ANALYTICS_BROKER_CACHE = 'magneroseo_analytics_broker_cache';

	/**
	 * The record of the sitemap submission to Search Console (Infrastructure\WordPress\Connections\Broker\BrokerSitemapStore): the switch of the automatic submission (on until a person turns it off), the address of the sitemap index
	 * that an automatic submission last reached Search Console with and the last result word: one tiny non-autoloaded, closed, versioned canonical JSON text written only by compare and swap. Working data: whatever is lost, the
	 * next submission starts again. It holds no Google credential, no token and nothing Search Console answered; broker_rows() classifies it.
	 */
	public const OPTION_SITEMAP_GOOGLE = 'magneroseo_sitemap_google';

	/**
	 * The switches of the MCP server (reads need "enabled", writes need "enabled" and "writes"; both off by default): one small JSON text, autoloaded once it
	 * exists, written only by compare and swap.
	 */
	public const OPTION_MCP_PREFS = 'magneroseo_mcp_prefs';

	/**
	 * The audit log of the MCP writes that were executed (who, which tool, when, how many; never a payload, a value or an address): one bounded JSON text,
	 * non-autoloaded, written only by compare and swap.
	 */
	public const OPTION_MCP_AUDIT = 'magneroseo_mcp_audit';

	/**
	 * The plain configuration of IndexNow (its switch, which is off by default, the switch of the automatic queueing, the revision, the epoch and the
	 * hash that identifies the current key; never the key itself): one small versioned JSON text, autoloaded once it exists, written only by compare and swap.
	 */
	public const OPTION_INDEXNOW_CONFIG = 'magneroseo_indexnow_config';

	/**
	 * The IndexNow key as one authenticated ciphertext (encrypted with the server key of the secret store, bound to this site), non-autoloaded, written
	 * only by compare and swap. The key file the module serves is public by design while it is served; this row is the stored copy.
	 */
	public const OPTION_INDEXNOW_KEY = 'magneroseo_indexnow_key';

	/**
	 * The IndexNow queue: the IDs of the pages that wait (at most 20,000), the lease of the run that took a batch, the retry wait, the reason sending is
	 * stopped and a few counters; no address, title or text. One non-autoloaded versioned JSON text, written only by compare and swap.
	 */
	public const OPTION_INDEXNOW_QUEUE = 'magneroseo_indexnow_queue';

	/**
	 * The IndexNow history: at most 200 rows within 30 days, each only counts and fixed words (no key, no address, no answer of the service). One
	 * non-autoloaded versioned JSON text, written only by compare and swap.
	 */
	public const OPTION_INDEXNOW_HISTORY = 'magneroseo_indexnow_history';

	/**
	 * The lock row that serializes the changes of the IndexNow key row and configuration row: "<owner>|<expiry timestamp>".
	 */
	public const OPTION_INDEXNOW_LOCK = 'magneroseo_indexnow_lock';

	/**
	 * The automatic link rules and their site-wide settings (the switch of the output-time linking, which is off by default): one non-autoloaded, versioned JSON
	 * text, written only by compare and swap. A document of a newer version or a damaged one is never read for output or overwritten.
	 */
	public const OPTION_LINK_EDIT_RULES = 'magneroseo_link_edit_rules';

	/**
	 * The ledger of the link editing operations (at most eight: previews, running and finished ones that still hold a rollback): ids, states, parts of the request and
	 * per post only fingerprints and codes, never the text of a post. One non-autoloaded, versioned JSON text, written only by compare and swap.
	 */
	public const OPTION_LINK_EDIT_LEDGER = 'magneroseo_link_edit_ledger';

	/**
	 * The template library of the advanced schema (at most 100 templates, 256 KiB): one non-autoloaded, canonical JSON text, written only by compare and swap. A
	 * template holds placeholders, never the data of a post.
	 */
	public const OPTION_SCHEMA_TEMPLATES = 'magneroseo_schema_templates';

	/**
	 * The settings of the technical module (its switch, which is off by default, the advanced robots directives of the site, the previous and next links, the text of images, the
	 * attachment pages, the verification codes and the feeds): one small versioned canonical JSON text, at most 8 KiB, autoloaded (the switch is read at every boot), written only by
	 * compare and swap on the exact stored bytes. The directives of one object are fields of the document of that object (META_KEY), not a row of their own.
	 */
	public const OPTION_TECHNICAL_SETTINGS = 'magneroseo_technical_settings';

	/**
	 * The configuration of the link checker (its switch, which is off by default, the pause between two requests to one site, the epoch that fences a run after a change of the
	 * switch): one small versioned canonical JSON text, autoloaded once it exists because the switch is read at every boot, written only by compare and swap.
	 */
	public const OPTION_CRAWLER_CONFIG = 'magneroseo_crawler_config';

	/**
	 * The queue of the link checker (at most 2,000 posts and links that wait, the lease of the run, the reason a run stopped, counters): one non-autoloaded versioned JSON text, at most
	 * 1 MiB. It holds no address (an address is read again from the post when it is checked), no response and no header.
	 */
	public const OPTION_CRAWLER_QUEUE = 'magneroseo_crawler_queue';

	/**
	 * The results of the link checker (at most 2,000 rows within 30 days: the address that is in the content of a post, its category, the status and a short chain of redirects, no
	 * response body and no header): one non-autoloaded versioned JSON text, at most 4 MiB.
	 */
	public const OPTION_CRAWLER_RESULTS = 'magneroseo_crawler_results';

	/**
	 * The robots.txt library of the link checker (the rules of the other sites that apply to its product token, at most 100 sites, each fresh for at most a day): one non-autoloaded
	 * versioned JSON text, at most 512 KiB.
	 */
	public const OPTION_CRAWLER_ROBOTS = 'magneroseo_crawler_robots';

	/**
	 * The per host rate state of the link checker (when the next request to a site may start, at most 500 sites): one non-autoloaded versioned JSON text, at most 128 KiB.
	 */
	public const OPTION_CRAWLER_RATES = 'magneroseo_crawler_rates';

	/**
	 * The configuration of the diagnostics (its module switch and the explicit opt-in to requests, both off by default, the pause between two request starts to one site, the epoch that fences a
	 * run after a change of either switch, and the choices of the visible breadcrumb): one small versioned canonical JSON text, autoloaded once it exists because the module switch is read at every
	 * boot, written only by compare and swap on the exact stored bytes. AUTHORED data.
	 */
	public const OPTION_DIAGNOSTICS_CONFIG = 'magneroseo_diagnostics_config';

	/**
	 * The authored virtual robots.txt rules and their revisions (the current text of at most 64 KiB and at most twenty earlier states, in all at most 1 MiB): one non-autoloaded versioned canonical
	 * JSON text, written only by compare and swap on the exact stored bytes. It is what a person wrote and is the only AUTHORED row of the diagnostics besides their configuration. It is never
	 * written to a file, an .htaccess or a physical robots.txt.
	 */
	public const OPTION_DIAGNOSTICS_RULES = 'magneroseo_diagnostics_rules';

	/**
	 * The working state of the live (HTTP) phase of the site audit (the run in progress with its position and counts, the network lease, the last run, a short history of twelve lines, and the
	 * preview of a rules import that waits for its apply): one non-autoloaded versioned JSON text, at most 256 KiB. DERIVED working data; it holds no address, no response and no header.
	 */
	public const OPTION_DIAGNOSTICS_STATE = 'magneroseo_diagnostics_state';

	/**
	 * The observations of the diagnostics (the latest served robots.txt and sitemap observations as fixed words and counters, and at most 800 pages with findings of the live phase): one
	 * non-autoloaded versioned JSON text, at most 768 KiB. DERIVED data: no response body and no header, only cleaned values and fixed words.
	 */
	public const OPTION_DIAGNOSTICS_RESULTS = 'magneroseo_diagnostics_results';

	/**
	 * The digests of the sitemap files that a live run scanned (eight hexadecimal characters of the SHA-256 of each address, per file, at most 200 files): one non-autoloaded versioned JSON text,
	 * at most 832 KiB. A CACHE of derived data: no address and no body, rebuilt by the next run.
	 */
	public const OPTION_DIAGNOSTICS_MEMBERSHIP = 'magneroseo_diagnostics_membership';

	/**
	 * The configuration of the news sitemap, the video sitemap and the podcast feed (the switch of each, which is off by default, and what each reads): one versioned canonical JSON
	 * text, at most 256 KiB, autoloaded because "any output is on" is read at every boot, written only by compare and swap on the exact stored bytes.
	 */
	public const OPTION_SPECIAL_SITEMAPS_CONFIG = 'magneroseo_special_sitemaps_config';

	/**
	 * The settings of the Google tools (URL Inspection, the keyword watchlist and PageSpeed): the three switches, each off by default, the time the PageSpeed notice was accepted, whether an API key is
	 * stored and the pairing that binds the key row to these settings, the two schedules (with the number of the person who switched each on) and the configured addresses (at most 20): one small versioned
	 * canonical JSON text, at most 64 KiB, NOT autoloaded (it is read when an operation, a screen or the run of the cron hook asks, never by a page view), written only by compare and swap on the exact stored
	 * bytes. Authored data. It never holds the key.
	 */
	public const OPTION_GOOGLE_TOOLS_SETTINGS = 'magneroseo_google_tools_settings';

	/**
	 * The watched keywords of the Google tools (at most 50 items: the phrase, an optional page, device, country, search type, window, a label and the person who added it): one versioned canonical JSON text, at
	 * most 256 KiB, NOT autoloaded, written only by compare and swap. Authored data.
	 */
	public const OPTION_GOOGLE_TOOLS_WATCHLIST = 'magneroseo_google_tools_watchlist';

	/**
	 * The history of the watched keywords (the snapshots of each item: time, window, clicks, impressions, click-through rate and average position, or "no data"; at most 60 per item and 2,400 in all): one
	 * versioned canonical JSON text, at most 512 KiB, NOT autoloaded, written only by compare and swap. Derived data: it is made of what Google answered and can be dropped and measured again.
	 */
	public const OPTION_GOOGLE_TOOLS_HISTORY = 'magneroseo_google_tools_history';

	/**
	 * The last results of the Google tools (the last URL Inspection result of an address and the last PageSpeed result of an address, strategy and category: at most 100 and 48): one versioned canonical JSON
	 * text, at most 1.5 MiB, NOT autoloaded, written only by compare and swap. Derived data: what Google answered, bound to the connection or the key it was asked under; it can contain canonical,
	 * sitemap and referring-page addresses.
	 */
	public const OPTION_GOOGLE_TOOLS_RESULTS = 'magneroseo_google_tools_results';

	/**
	 * The queue of the Google tools (at most 20 jobs and 200 waiting units: the kind of work, the object, the tries and fixed words, the person whose rights it runs under, the lease of the run, the request
	 * budgets and the cooldowns): one versioned canonical JSON text, at most 256 KiB, NOT autoloaded, written only by compare and swap. Working data: the product's own state of work.
	 */
	public const OPTION_GOOGLE_TOOLS_QUEUE = 'magneroseo_google_tools_queue';

	/**
	 * The PageSpeed API key of the Google tools as one authenticated ciphertext (the credential store of the connections: the same cipher, server key and installation scope, bound to this row's name),
	 * at most 128 KiB, NOT autoloaded, written only by compare and swap. A secret: write-only, never shown, returned, logged, hashed for display or exported.
	 */
	public const OPTION_GOOGLE_TOOLS_KEY = 'magneroseo_google_tools_key';

	/**
	 * The work state of the rank tracker (the daily keyword series): for each tracked keyword how much of its history is read and the day it was last read, and the requests of the day (a few bytes per keyword, at most
	 * 600 keywords): one versioned JSON text, NOT autoloaded. Working data: whatever is lost, the tracker starts again from what the series table still holds. It holds no figure of a report and no secret.
	 */
	public const OPTION_RANK_SERIES_STATE = 'magneroseo_rank_series_state';

	/**
	 * The marker of the schema version of the rank series table (a plain whole number, NOT autoloaded), recorded only after the table was read back and matches its declaration.
	 */
	public const OPTION_RANK_SERIES_SCHEMA_VERSION = 'magneroseo_rank_series_schema_version';

	/**
	 * The record of the disconnected (or replaced) Google connections whose cleanup is not finished: for each (at most 8) the identity that was captured BEFORE the connection was taken away (the service, the
	 * site, a fingerprint of the client, the authorization, the scope and the target digests of its properties, never a token, a secret, an account or a property), whether its change is settled and the fixed
	 * word of what each part of the cleanup came to: one versioned canonical JSON text, at most 64 KiB, NOT autoloaded, written only by compare and swap, and only by an explicit disconnect, discard, replacement
	 * of an authorization or repeat of the cleanup. A full record refuses a new entry and never drops an old one. Working data: the product's own state of work; it is never exported.
	 */
	public const OPTION_GOOGLE_CLEANUP = 'magneroseo_google_cleanup';

	/**
	 * The switches of the public SEO output (the master switch, the public route, the preview route and the block bindings source, all off by default): one tiny versioned canonical JSON text (at most
	 * 1 KiB), AUTOLOADED once it exists because the master switch is read at every boot to give the module registry its choice (like the switches of the technical module and of the diagnostics),
	 * written only by compare and swap on the exact stored bytes. Authored data. Nothing else of the public SEO output is stored: it keeps no cache, no queue and no post or term meta.
	 */
	public const OPTION_PRESENTATION_SETTINGS = 'magneroseo_presentation_settings';

	/**
	 * What the propagation of a change of the schema template library (or of the term of a post, or of the schema switch) to the sitemap dates is doing: the epoch, the tasks that wait (each with its
	 * kind, the moment its change was committed, the selectors that name which posts can be affected and the position reached in them), the counters of what the last batches came to and the fixed
	 * word of how the last task ended. One versioned canonical JSON text, at most 64 KiB, NOT autoloaded (it is read when the shared queue asks, a screen or a tool asks, or a change of the library, the
	 * terms or the switch announces itself, never by a page view), written only by compare and swap. Working data: the product's own state of work; it holds no text of any post.
	 */
	public const OPTION_SCHEMA_PROPAGATION = 'magneroseo_schema_propagation';

	/**
	 * The template library as it was before the first change of it that is not yet propagated to the sitemap dates (canonical JSON, a copy of the stored library, at most 288 KiB): what a post is
	 * judged against, "what its page would have printed before", while that propagation is pending. It exists only while a propagation is pending (it is removed when the last pending task of
	 * the library ends), is NOT autoloaded and is written only by compare and swap. Derived data that holds a copy of what a person wrote; it is never exported.
	 */
	public const OPTION_SCHEMA_PROPAGATION_BASE = 'magneroseo_schema_propagation_base';

	/**
	 * The opt-in of the automatic redirects (a small versioned canonical JSON document: the switch, which kinds of content it follows and the status code of the rules it makes): off until the owner turns it on,
	 * NOT autoloaded (the content saves that ask for it read this one row), written only by compare and swap on the exact stored bytes. Authored data. Its name is the default of
	 * Infrastructure\WordPress\Redirects\AutoSettingsStore::OPTION; the bootstrap hands the same name to the module.
	 */
	public const OPTION_REDIRECT_AUTO_SETTINGS = 'magneroseo_redirect_auto_settings';

	/**
	 * The settings of the AI suggestions (the module switch, which is off by default, the model, the pairing of the stored key, the ceiling of an answer, the post types, the caps of the token budget, the typed prices
	 * and the days a draft is kept): one small versioned canonical JSON text, at most 16 KiB, AUTOLOADED once it exists because the module switch is read at every boot, written only by compare and swap on the exact
	 * stored bytes. Authored data; it holds no key and no text of any post.
	 */
	public const OPTION_AI_SETTINGS = 'magneroseo_ai_settings';

	/**
	 * The API key of the AI provider as one authenticated ciphertext (the credential store of the connections: the same cipher, server key and installation scope, bound to this row's name), at most 128 KiB,
	 * NOT autoloaded, written only by compare and swap. A secret: write-only, never shown, returned, logged, hashed for display or exported.
	 */
	public const OPTION_AI_KEY = 'magneroseo_ai_key';

	/**
	 * The previews that wait for a consent, the drafts and the batches of the AI suggestions (words, digests and validated suggestions; no key, no request): one versioned canonical JSON text, at most 256 KiB, NOT
	 * autoloaded, written only by compare and swap. Working data: a suggestion in it is a suggestion and has never been written to a post.
	 */
	public const OPTION_AI_DRAFTS = 'magneroseo_ai_drafts';

	/**
	 * The account of the token budget of the AI suggestions (the calls, their state and their tokens; words and numbers only): one versioned canonical JSON text, at most 64 KiB, NOT autoloaded, written only by
	 * compare and swap. Working data.
	 */
	public const OPTION_AI_LEDGER = 'magneroseo_ai_ledger';

	/**
	 * The settings of the AI visibility family (the module switch, which is off by default, the llms.txt guide with its own switch, and the choices of the brand sampling): one small versioned canonical JSON text,
	 * at most 32 KiB, AUTOLOADED once it exists because the module switch is read at every boot and the address of the guide at every front end request, written only by compare and swap. Authored data.
	 */
	public const OPTION_AI_VISIBILITY_SETTINGS = 'magneroseo_ai_visibility_settings';

	/**
	 * The previews that wait for a consent and the samples of the brand sampling (the prompt as it was sent and the answer as plain text): one versioned canonical JSON text, at most 256 KiB, NOT autoloaded,
	 * written only by compare and swap. Working data; it holds no key.
	 */
	public const OPTION_AI_VISIBILITY_SAMPLES = 'magneroseo_ai_visibility_samples';

	/**
	 * The settings of the notifications (the module switch and the two channel switches, all off by default, the schedule, the recipients and the pairing of the Slack webhook): one versioned canonical JSON text,
	 * at most 32 KiB, AUTOLOADED once it exists because the module switch is read at every boot, written only by compare and swap. Authored data; it holds no webhook.
	 */
	public const OPTION_NOTIFICATIONS_SETTINGS = 'magneroseo_notifications_settings';

	/**
	 * The outbox of the notifications (the deliveries, their leases and the marks of what was already planned): one versioned canonical JSON text, at most 256 KiB, NOT autoloaded, written only by compare and swap.
	 * Working data.
	 */
	public const OPTION_NOTIFICATIONS_OUTBOX = 'magneroseo_notifications_outbox';

	/**
	 * The history of the settled deliveries of the notifications (fixed words and counters only): one versioned canonical JSON text, at most 64 KiB, NOT autoloaded, written only by compare and swap. Derived data.
	 */
	public const OPTION_NOTIFICATIONS_HISTORY = 'magneroseo_notifications_history';

	/**
	 * The Slack webhook of the notifications as one authenticated ciphertext (the credential store of the connections), at most 128 KiB, NOT autoloaded, written only by compare and swap. A secret: write-only,
	 * never shown, returned, logged, hashed for display or exported.
	 */
	public const OPTION_NOTIFICATIONS_KEY = 'magneroseo_notifications_key';

	/**
	 * The settings of the visitor measurement (the module switch, which is off by default, and the typed part of each provider, each of them off by default): one small versioned canonical JSON text, at most 8 KiB,
	 * AUTOLOADED once it exists because the module switch is read at every boot and the bootstrap of a page at every front end request, written only by compare and swap. Authored data; it holds no consent of any
	 * visitor, no cookie and no secret.
	 */
	public const OPTION_TRACKING_SETTINGS = 'magneroseo_tracking_settings';

	/**
	 * The settings of the ads.txt file (the switch, which is off by default, and the lines the administrator added to the Google AdSense line): one small versioned canonical JSON text, at most 24 KiB, AUTOLOADED once it
	 * exists because the switch is read at every boot, written only by compare and swap. Authored data; it holds no secret and no visitor fact (the file it describes is virtual: nothing is written to the web root). On a
	 * multisite network every site has its own row.
	 */
	public const OPTION_ADS_TXT_SETTINGS = 'magneroseo_ads_txt_settings';

	/**
	 * The ledger of the automatic redirects of one post or one term: the addresses the object had and the rules the product made for them (at most 20 entries, one canonical JSON text in one protected meta row of
	 * the post or of the term, never shown as a custom field). Derived data: whatever is lost, the rules stay and the object is unharmed (the product only stops following those addresses). Its name is the default of
	 * Infrastructure\WordPress\Redirects\LedgerStore::META_KEY; the bootstrap hands the same name to the module.
	 */
	public const META_REDIRECT_ORIGINS = '_magneroseo_redirect_origins';

	/**
	 * The non-autoloaded admission lock of the 404 monitor: "<owner>|<expiry timestamp>", held for the few statements that admit one new path.
	 */
	public const OPTION_NOTFOUND_ADMISSION_LOCK = 'magneroseo_notfound_admission_lock';

	/**
	 * The redirect rule table, without the site's table prefix.
	 */
	public const TABLE_REDIRECTS = 'magneroseo_redirects';

	/**
	 * The bounded 404 table, without the site's table prefix.
	 */
	public const TABLE_NOT_FOUND = 'magneroseo_404';

	/**
	 * The daily rank series table (keyword id, day, average position, clicks, impressions; at most one row per keyword and day, about 16 months kept), without the site's table prefix. Derived data: it is read
	 * from Search Console and can be read again. It is created by the series installer, which has its own version marker (OPTION_RANK_SERIES_SCHEMA_VERSION), and dropped by the uninstaller by exact name.
	 */
	public const TABLE_RANK_SERIES = 'magneroseo_rank_series';

	/**
	 * The cron hook of the 404 cleanup. The event is scheduled only while the 404 monitor is on and is cleared when it is switched off, when the
	 * plugin is deactivated and when the data is uninstalled.
	 */
	public const CRON_NOTFOUND_CLEANUP = 'magneroseo_notfound_cleanup';

	/**
	 * The cron hook of the queue tick: one single event at a time, requested only after somebody with permission started or resumed a job (never by
	 * a page view). It is cleared when the plugin is deactivated and when the data is uninstalled, whether or not the data is kept.
	 */
	public const CRON_QUEUE_TICK = 'magneroseo_queue_tick';

	/**
	 * The cron hook of the analysis of one post after it was saved. Its events carry the post, the person and the kind of the event as arguments, so they are removed as a hook (every
	 * argument at once), never by looking for the hook without arguments. An event is made only by a person's own save of keyphrases, and by a save or a change of the data of a post while the
	 * stored analysis policy (OPTION_ANALYSIS_POLICY, off by default) allows an automatic analysis, for at most a bounded number of posts per request; the link cleanup of a post that stops being
	 * published is the one event that does not ask the policy, and it renders nothing.
	 */
	public const CRON_ANALYZE_POST = 'magneroseo_analyze_post';

	/**
	 * The cron hook of the IndexNow run: one single event at a time, requested only after a page was queued (by a meaningful change or by a person), a
	 * retry wait was set or a person asked to retry; never by a page view that queued nothing. It is cleared when IndexNow is switched off, when the
	 * plugin is deactivated and when the data is uninstalled, whether or not the data is kept.
	 */
	public const CRON_INDEXNOW_TICK = 'magneroseo_indexnow_tick';

	/**
	 * The cron hook of the run of the link checker: one single event at a time, requested only after somebody with permission queued links (or asked to resume), never by a page view,
	 * a save, the activation or a switch. It is cleared when the link checker is switched off, when its queue is emptied or cancelled, when the plugin is deactivated and when the data
	 * is uninstalled, whether or not the data is kept.
	 */
	public const CRON_CRAWLER_TICK = 'magneroseo_crawler_tick';

	/**
	 * The cron hook of the run of the Google tools: one single event at a time, requested through the shared scheduler only after somebody with permission queued work, asked to run the queue, or changed the
	 * settings of the tools, and again after a run for as long as work waits or an administrator switched a schedule on; never by a page view, a read, a status or the boot. The run reads every job's own actor and
	 * looks at that person's rights again before every step. It is cleared when the plugin is deactivated and when the data is uninstalled, whether or not the data is kept.
	 */
	public const CRON_GOOGLE_TOOLS_TICK = 'magneroseo_google_tools_tick';

	/**
	 * The cron hook of the rank tracker: one single event at a time, requested after a keyword was added to the watchlist, after a run for as long as history is still to be read, and once a day for the refresh of
	 * the daily series; never by a page view. The run reads at most a few reports of Search Console and judges the rights and the connection again before each. It is cleared when the plugin is deactivated and
	 * when the data is uninstalled.
	 */
	public const CRON_RANK_SERIES_TICK = 'magneroseo_rank_series_tick';

	/**
	 * The cron hook of the renewal of the signed grant of the account connection (Infrastructure\WordPress\Platform\PlatformRenewal::HOOK, which must stay this name): one single event at a time, scheduled only
	 * after an authorized connect or renew worked (and by the event itself to retry with a growing delay), never by a page view. It is cleared when the plugin is deactivated, when the connection is disconnected
	 * or reset, and when the data is uninstalled, whether or not the data is kept.
	 */
	public const CRON_PLATFORM_RENEW = 'magneroseo_platform_renew';

	/**
	 * The cron hook of the run of the notifications: one single event at a time, requested only by a change of the settings, a person who asked for a delivery or a run that leaves something to wait for; never by a page
	 * view, a read, a status or the boot. The callback is hooked only while the notifications module is on, the switch itself clears the event when it is turned off, and it is cleared when the plugin is deactivated
	 * and when the data is uninstalled, whether or not the data is kept.
	 */
	public const CRON_NOTIFICATIONS_TICK = 'magneroseo_notifications_tick';

	/**
	 * The cron hook of the network provisioning tick: one single event at a time on the MAIN site of a network, requested only after a network administrator (or the network activation of the plugin) started or
	 * resumed the preparation of the existing sites, and again before and after each batch while work remains; never by a front end page view (a visit of a network administrator to a network admin page may start it or re-request it). It is cleared when the work is cancelled and when the plugin is deactivated for the whole
	 * network; the register lists it so that an uninstall that deletes data also clears it (the network uninstall itself is a separate task).
	 */
	public const CRON_NETWORK_PROVISION_TICK = 'magneroseo_network_provision_tick';

	/**
	 * The focus keyphrases and the cornerstone mark of a post.
	 */
	public const META_FOCUS = '_magneroseo_focus';

	/**
	 * The stored content analysis result of a post.
	 */
	public const META_ANALYSIS = '_magneroseo_analysis';

	/**
	 * The links and images found in a post by the last scan.
	 */
	public const META_LINKS = '_magneroseo_links';

	/**
	 * The site audit issues found for a post.
	 */
	public const META_AUDIT = '_magneroseo_audit';

	/**
	 * The derived modification record of a published post: a hash of its last meaningful state and the time that state was seen (128 bytes at most,
	 * never the text of the post), written only by compare and swap on the exact row. It is what lets a sitemap lastmod move for a meaningful change
	 * and stay still for a save that changed nothing. Nothing depends on it: without it the sitemap uses the modification time WordPress keeps.
	 */
	public const META_MODIFIED = '_magneroseo_modified';

	/**
	 * The journal of link editing for one post: for every operation that changed the post, the exact changed fragments and the fingerprints of the text before and
	 * after (at most four entries, 16 KiB). It is what makes a change reversible, and it is removed with the post, by a rollback or by an explicit release.
	 */
	public const META_LINK_EDIT = '_magneroseo_link_edit';

	/**
	 * The advanced schema document of a post: its typed entries, one row, canonical JSON, at most 64 KiB, written only by compare and swap on the exact row.
	 */
	public const META_SCHEMA = '_magneroseo_schema';

	/**
	 * The document of a post for the news sitemap, the video sitemap and the podcast feed (the news choice, up to sixteen videos, the fields of an episode and its GUID): one row,
	 * canonical JSON, at most 64 KiB, written only by compare and swap on the exact row. It is authored data: an export carries it, because the GUID of an episode is its identity.
	 */
	public const META_SPECIAL_SITEMAPS = '_magneroseo_special';

	/**
	 * The per-object document of posts and terms.
	 */
	public const META_KEY = '_magneroseo_meta';

	/**
	 * One-shot admin notice of a user: this prefix plus the user id is the full transient name.
	 */
	public const NOTICE_TRANSIENT_PREFIX = 'magneroseo_notice_';

	/**
	 * The last refused admin form of a user (a redirect rule, the 404 settings), kept for two minutes so that the page the browser is sent
	 * back to can show what was typed: this prefix plus the user id is the full transient name. It is dropped as soon as it is shown.
	 */
	public const FORM_TRANSIENT_PREFIX = 'magneroseo_form_';

	/**
	 * The Google connection of a user that is in progress (the one-click "Connect Google account"): the attempt, the sealed binding secret, the transaction, the masked account label and the property choices, kept for ten minutes
	 * (thirty after the account is connected, while the properties are chosen) and bound to the WordPress user and the login session that started it. This prefix plus the user id is the full transient name. It holds no Google token and
	 * no customer data, and it is dropped when the connection is completed, cancelled or the person disconnects.
	 */
	public const GOOGLE_CONNECT_TRANSIENT_PREFIX = 'magneroseo_gconn_';

	/**
	 * The cache of the last validated release of the plugin from the update server (a site transient, kept for six hours, a failure for thirty minutes). It is a cache: nothing is lost when it is removed.
	 * The full name is exactly this word.
	 */
	public const SITE_TRANSIENT_UPDATE_RELEASE = 'magneroseo_update_release';

	/**
	 * The cache of the public plan catalog that earlier versions of the plugin stored (a site transient whose full name was this word, "_" and 12 lowercase hexadecimal characters). No code writes or reads it any more;
	 * the base name stays registered so that an uninstall that deletes data still removes entries left by an earlier version.
	 */
	public const SITE_TRANSIENT_PLATFORM_CATALOG = 'magneroseo_platform_catalog';

	/**
	 * The last AdSense earnings report of each range of the Analytics screen (a site transient, kept for seven days; the screen marks a report older than the hour the broker advertised). It is a cache of what the
	 * central broker answered, with no token and no Google error text: nothing is lost when it is removed. The full name is this word, "_" and 12 lowercase hexadecimal characters of the hash of the installation and
	 * the range, so that the sites of a network keep their own entries.
	 */
	public const SITE_TRANSIENT_ADSENSE_EARNINGS = 'magneroseo_adsense_earnings';

	/**
	 * The register: every owned name, listed per category.
	 *
	 * @return array{
	 *     options: list<string>,
	 *     post_meta: list<string>,
	 *     term_meta: list<string>,
	 *     user_transients: list<string>,
	 *     site_transients: list<string>,
	 *     user_meta: list<string>,
	 *     tables: list<string>,
	 *     cron_events: list<string>,
	 *     queues: list<string>,
	 *     roles: list<string>
	 * }
	 */
	public static function registry(): array {
		return array(
			'options'         => array(
				self::OPTION_SETTINGS,
				self::OPTION_DATA_VERSION,
				self::OPTION_MIGRATION_CHECKPOINT,
				self::OPTION_MIGRATION_LOCK,
				self::OPTION_REDIRECT_SCHEMA_VERSION,
				self::OPTION_NOTFOUND_SETTINGS,
				self::OPTION_NOTFOUND_ADMISSION_LOCK,
				self::OPTION_LOCAL_LOCATIONS,
				self::OPTION_LOCAL_PREFS,
				self::OPTION_COMMERCE_PREFS,
				self::OPTION_COMMERCE_OUTBOX,
				self::OPTION_MULTILINGUAL_PREFS,
				self::OPTION_ACCESS_POLICY,
				self::OPTION_SETUP_STATE,
				self::OPTION_SETUP_ONBOARDING,
				self::OPTION_LICENSE,
				self::OPTION_PLATFORM,
				self::OPTION_QUEUE_JOBS,
				self::OPTION_QUEUE_LOCK,
				self::OPTION_NETWORK_PROVISION_JOBS,
				self::OPTION_NETWORK_PROVISION_LOCK,
				self::OPTION_LINKS_STATE,
				self::OPTION_AUDIT_STATE,
				self::OPTION_AUDIT_IGNORED,
				self::OPTION_ANALYSIS_POLICY,
				self::OPTION_CONNECTIONS_PREFS,
				self::OPTION_CONNECTIONS_CONFIG,
				self::OPTION_CONNECTIONS_VAULT,
				self::OPTION_CONNECTIONS_LOCK,
				self::OPTION_ANALYTICS_CACHE,
				self::OPTION_CONNECTIONS_BROKER,
				self::OPTION_ANALYTICS_BROKER_CACHE,
				self::OPTION_SITEMAP_GOOGLE,
				self::OPTION_MCP_PREFS,
				self::OPTION_MCP_AUDIT,
				self::OPTION_INDEXNOW_CONFIG,
				self::OPTION_INDEXNOW_KEY,
				self::OPTION_INDEXNOW_QUEUE,
				self::OPTION_INDEXNOW_HISTORY,
				self::OPTION_INDEXNOW_LOCK,
				self::OPTION_LINK_EDIT_RULES,
				self::OPTION_LINK_EDIT_LEDGER,
				self::OPTION_SCHEMA_TEMPLATES,
				self::OPTION_TECHNICAL_SETTINGS,
				self::OPTION_CRAWLER_CONFIG,
				self::OPTION_CRAWLER_QUEUE,
				self::OPTION_CRAWLER_RESULTS,
				self::OPTION_CRAWLER_ROBOTS,
				self::OPTION_CRAWLER_RATES,
				self::OPTION_DIAGNOSTICS_CONFIG,
				self::OPTION_DIAGNOSTICS_RULES,
				self::OPTION_DIAGNOSTICS_STATE,
				self::OPTION_DIAGNOSTICS_RESULTS,
				self::OPTION_DIAGNOSTICS_MEMBERSHIP,
				self::OPTION_SPECIAL_SITEMAPS_CONFIG,
				self::OPTION_GOOGLE_TOOLS_SETTINGS,
				self::OPTION_GOOGLE_TOOLS_WATCHLIST,
				self::OPTION_GOOGLE_TOOLS_HISTORY,
				self::OPTION_GOOGLE_TOOLS_RESULTS,
				self::OPTION_GOOGLE_TOOLS_QUEUE,
				self::OPTION_GOOGLE_TOOLS_KEY,
				self::OPTION_RANK_SERIES_STATE,
				self::OPTION_RANK_SERIES_SCHEMA_VERSION,
				self::OPTION_GOOGLE_CLEANUP,
				self::OPTION_PRESENTATION_SETTINGS,
				self::OPTION_SCHEMA_PROPAGATION,
				self::OPTION_SCHEMA_PROPAGATION_BASE,
				self::OPTION_REDIRECT_AUTO_SETTINGS,
				self::OPTION_AI_SETTINGS,
				self::OPTION_AI_KEY,
				self::OPTION_AI_DRAFTS,
				self::OPTION_AI_LEDGER,
				self::OPTION_AI_VISIBILITY_SETTINGS,
				self::OPTION_AI_VISIBILITY_SAMPLES,
				self::OPTION_NOTIFICATIONS_SETTINGS,
				self::OPTION_NOTIFICATIONS_OUTBOX,
				self::OPTION_NOTIFICATIONS_HISTORY,
				self::OPTION_NOTIFICATIONS_KEY,
				self::OPTION_TRACKING_SETTINGS,
				self::OPTION_ADS_TXT_SETTINGS,
				...PortabilityNames::options(),
			),
			'post_meta'       => array( self::META_KEY, self::META_FOCUS, self::META_ANALYSIS, self::META_LINKS, self::META_AUDIT, self::META_MODIFIED, self::META_LINK_EDIT, self::META_SCHEMA, self::META_SPECIAL_SITEMAPS, self::META_REDIRECT_ORIGINS, PortabilityNames::META_REVISIONS, PortabilityNames::META_TYPED_REVISIONS ),
			'term_meta'       => array( self::META_KEY, self::META_REDIRECT_ORIGINS, PortabilityNames::META_REVISIONS ),
			'user_transients' => array( self::NOTICE_TRANSIENT_PREFIX, self::FORM_TRANSIENT_PREFIX, self::GOOGLE_CONNECT_TRANSIENT_PREFIX ),
			// Base names of site transients: the full name is the base, or the base, "_" and 12 lowercase hexadecimal characters (Rows::site_transient_names()).
			'site_transients' => array( self::SITE_TRANSIENT_UPDATE_RELEASE, self::SITE_TRANSIENT_PLATFORM_CATALOG, self::SITE_TRANSIENT_ADSENSE_EARNINGS ),
			'user_meta'       => array(),
			'tables'          => array( self::TABLE_REDIRECTS, self::TABLE_NOT_FOUND, self::TABLE_RANK_SERIES ),
			'cron_events'     => array( self::CRON_NOTFOUND_CLEANUP, self::CRON_QUEUE_TICK, self::CRON_ANALYZE_POST, self::CRON_INDEXNOW_TICK, self::CRON_CRAWLER_TICK, self::CRON_GOOGLE_TOOLS_TICK, self::CRON_RANK_SERIES_TICK, self::CRON_NOTIFICATIONS_TICK, self::CRON_NETWORK_PROVISION_TICK, self::CRON_PLATFORM_RENEW ),
			'queues'          => array(),
			'roles'           => array(),
		);
	}

	/**
	 * What each row of the AI suggestions, the AI visibility family, the notifications and the visitor measurement is, by its full name (the eleven rows listed above and no other):
	 *
	 *  - "class": "authored" (what a person chose: the settings of each family), "secret" (an encrypted key or webhook), "working" (the product's own state of work: the drafts and previews, the budget ledger, the
	 *    outbox, the samples of the brand sampling) or "derived" (the history of the settled deliveries, made of fixed words and counters);
	 *  - "scope": "option" (none of them is post meta, term meta, a table or a transient; the notifications have the one cron hook CRON_NOTIFICATIONS_TICK listed with the others, the other families schedule nothing);
	 *  - "autoload": the flag the row is written with by default. ONLY the four settings rows are autoloaded (each module switch is read at every boot); a secret, a draft, a preview, a ledger, an outbox, a history and
	 *    a sample are never autoloaded: they are read when an operation, a screen, a tool or the run of the cron hook asks, never by a page view.
	 *
	 * Nothing here says that a row is portable: the settings file takes only what each management service's portable() gives (never a key, a webhook, an address, a draft, an outbox or a sample).
	 * An uninstall that deletes data removes all eleven by their full names; a deactivation keeps them (and clears the one hook).
	 *
	 * @return array<string, array{class: string, scope: string, autoload: bool}>
	 */
	public static function family_rows(): array {
		return array(
			self::OPTION_AI_SETTINGS            => array(
				'class'    => 'authored',
				'scope'    => 'option',
				'autoload' => true,
			),
			self::OPTION_AI_KEY                 => array(
				'class'    => 'secret',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_AI_DRAFTS              => array(
				'class'    => 'working',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_AI_LEDGER              => array(
				'class'    => 'working',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_AI_VISIBILITY_SETTINGS => array(
				'class'    => 'authored',
				'scope'    => 'option',
				'autoload' => true,
			),
			self::OPTION_AI_VISIBILITY_SAMPLES  => array(
				'class'    => 'working',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_NOTIFICATIONS_SETTINGS => array(
				'class'    => 'authored',
				'scope'    => 'option',
				'autoload' => true,
			),
			self::OPTION_NOTIFICATIONS_OUTBOX   => array(
				'class'    => 'working',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_NOTIFICATIONS_HISTORY  => array(
				'class'    => 'derived',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_NOTIFICATIONS_KEY      => array(
				'class'    => 'secret',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_TRACKING_SETTINGS      => array(
				'class'    => 'authored',
				'scope'    => 'option',
				'autoload' => true,
			),
			self::OPTION_ADS_TXT_SETTINGS       => array(
				'class'    => 'authored',
				'scope'    => 'option',
				'autoload' => true,
			),
		);
	}

	/**
	 * What each row of the portability family is, by its full name (the names are asked of Domain\Portability\Names, never copied; the register above lists exactly these names):
	 *
	 *  - "class": "working" (the product's own state of work: the journal of an operation, the bounded history, the private copy of an uploaded file) or "derived" (a private journal kept with ONE object,
	 *    made of copies of the earlier values of its fields: the field revisions, the typed revisions);
	 *  - "scope": "option", "post_meta" or "post_and_term_meta";
	 *  - "autoload": the flag the row is written with by default. No option of the family is autoloaded (only the code of the family reads them); a meta row has no flag and says false;
	 *  - "copies_authored": whether the row holds a copy of something a person wrote (the values before and after of an operation, the cells of an uploaded file, the earlier values of a revision). The history
	 *    keeps counts and words only, so it says false.
	 *
	 * @return array<string, array{class: string, scope: string, autoload: bool, copies_authored: bool}>
	 */
	public static function portability_rows(): array {
		$rows = array();

		foreach ( PortabilityNames::options() as $name ) {
			$rows[ $name ] = array(
				'class'           => 'working',
				'scope'           => 'option',
				'autoload'        => false,
				'copies_authored' => ! in_array( $name, array( PortabilityNames::OPTION_HISTORY, PortabilityNames::OPTION_IMPORT_HINT ), true ),
			);
		}

		$rows[ PortabilityNames::META_REVISIONS ]       = array(
			'class'           => 'derived',
			'scope'           => 'post_and_term_meta',
			'autoload'        => false,
			'copies_authored' => true,
		);
		$rows[ PortabilityNames::META_TYPED_REVISIONS ] = array(
			'class'           => 'derived',
			'scope'           => 'post_meta',
			'autoload'        => false,
			'copies_authored' => true,
		);

		return $rows;
	}

	/**
	 * What each row of the Google tools is, by its full name (the seven rows listed above and no other):
	 *
	 *  - "class": "authored" (what a person chose or wrote: the settings with the configured addresses, the watchlist), "derived" (what Google answered, bound to the connection or the key it was asked under: the
	 *    history of the watched keywords and the last results), "working" (the product's own state of work: the queue, and the record of the disconnected connections whose cleanup is not finished) or "secret" (the
	 *    encrypted PageSpeed API key);
	 *  - "scope": "option" (no row of the tools is post meta, term meta, a table or a transient);
	 *  - "autoload": the flag the row is written with by default. None of the seven is autoloaded: each is read when an operation, a screen or the run of the cron hook asks, never by a page view.
	 *
	 * Nothing here says that a row is portable. No export path of the product takes a row of the Google tools today (the settings file and the other bundles name their own rows), and a row becomes portable
	 * only by an explicit decision of its own (an allowlist of the fields of the authored rows, a rule for the identity they are bound to); the key, the queue, the cleanup record, the history and the results never are.
	 *
	 * @return array<string, array{class: string, scope: string, autoload: bool}>
	 */
	public static function google_tools_rows(): array {
		return array(
			self::OPTION_GOOGLE_TOOLS_SETTINGS  => array(
				'class'    => 'authored',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_GOOGLE_TOOLS_WATCHLIST => array(
				'class'    => 'authored',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_GOOGLE_TOOLS_HISTORY   => array(
				'class'    => 'derived',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_GOOGLE_TOOLS_RESULTS   => array(
				'class'    => 'derived',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_GOOGLE_TOOLS_QUEUE     => array(
				'class'    => 'working',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_GOOGLE_TOOLS_KEY       => array(
				'class'    => 'secret',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_GOOGLE_CLEANUP         => array(
				'class'    => 'working',
				'scope'    => 'option',
				'autoload' => false,
			),
		);
	}

	/**
	 * What each row of the diagnostics is, by its full name (the five rows listed above and no other):
	 *
	 *  - "class": "authored" (what a person chose or wrote: the configuration with the switches and the breadcrumb choices, the virtual robots.txt rules with their revisions), "working" (the product's own
	 *    state of work: the run, the lease, the history, the preview of an import) or "derived" (what the site answered to the product's own requests, reduced to fixed words, counters and digests: the
	 *    observations, and the digests of the scanned sitemap files, a cache);
	 *  - "scope": "option" (no row of the diagnostics is post meta, term meta, a table or a transient: the diagnostics create no cron event either, they use the shared event of the queue);
	 *  - "autoload": the flag the row is written with by default. Only the configuration is autoloaded (its module switch is read at every boot); the others are read when an operation, a screen, the run
	 *    of the queue or a request for /robots.txt asks, never by a page view.
	 *
	 * Only the authored rows are candidates for an export of the product's settings; the derived, working and cache rows are never exported (the core export of WordPress takes no option at all), and no
	 * export path of the product takes a row of the diagnostics today. An uninstall that deletes data removes all five by their full names; a deactivation keeps them.
	 *
	 * @return array<string, array{class: string, scope: string, autoload: bool}>
	 */
	public static function diagnostics_rows(): array {
		return array(
			self::OPTION_DIAGNOSTICS_CONFIG     => array(
				'class'    => 'authored',
				'scope'    => 'option',
				'autoload' => true,
			),
			self::OPTION_DIAGNOSTICS_RULES      => array(
				'class'    => 'authored',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_DIAGNOSTICS_STATE      => array(
				'class'    => 'working',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_DIAGNOSTICS_RESULTS    => array(
				'class'    => 'derived',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_DIAGNOSTICS_MEMBERSHIP => array(
				'class'    => 'derived',
				'scope'    => 'option',
				'autoload' => false,
			),
		);
	}

	/**
	 * What each row of the public SEO output and of the propagation of schema changes to the sitemap dates is, by its full name (the three rows listed above and no other):
	 *
	 *  - "class": "authored" (what a person chose: the four switches of the public SEO output), "working" (the product's own state of work: the tasks and counters of the propagation) or "derived" (a
	 *    copy of the template library as it was, which the propagation judges posts against);
	 *  - "scope": "option" (none of the three is post meta, term meta, a table, a transient or a cron hook: the propagation runs on the shared event of the queue);
	 *  - "autoload": the flag the row is written with by default. ONE row is autoloaded, the tiny switches of the public SEO output, because its master switch is read at every boot; the working and
	 *    the derived rows are not (they are read when the queue, a screen, a tool or an announced change asks, never by a page view);
	 *  - "copies_authored": whether the row holds a copy of something a person wrote (the copy of the template library does).
	 *
	 * Only the authored row is a candidate for an export of the product's settings; no export path takes any of the three today. An uninstall that deletes data removes all of them by their full
	 * names; a deactivation keeps them (and clears the shared queue event).
	 *
	 * @return array<string, array{class: string, scope: string, autoload: bool, copies_authored: bool}>
	 */
	public static function presentation_rows(): array {
		return array(
			self::OPTION_PRESENTATION_SETTINGS   => array(
				'class'           => 'authored',
				'scope'           => 'option',
				'autoload'        => true,
				'copies_authored' => false,
			),
			self::OPTION_SCHEMA_PROPAGATION      => array(
				'class'           => 'working',
				'scope'           => 'option',
				'autoload'        => false,
				'copies_authored' => false,
			),
			self::OPTION_SCHEMA_PROPAGATION_BASE => array(
				'class'           => 'derived',
				'scope'           => 'option',
				'autoload'        => false,
				'copies_authored' => true,
			),
		);
	}

	/**
	 * What each row of the automatic redirects is, by its full name (the two rows listed above and no other):
	 *
	 *  - "class": "authored" (the opt-in and its choices) or "derived" (the ledger of the addresses an object had and the rules the product made for them);
	 *  - "scope": "option" or "post_and_term_meta" (the ledger is one protected row of a post or of a term; neither is a table, a transient or a cron hook);
	 *  - "autoload": the flag the row is written with by default; a meta row has no flag and says false. The opt-in is not autoloaded: the saves of content that ask for it read this one row;
	 *  - "copies_authored": whether the row holds a copy of something a person wrote (neither does: the ledger keeps addresses of the object and the identifiers of the rules).
	 *
	 * Only the authored row is a candidate for an export of the product's settings, and no export path takes either today: the identifiers of the rules are not valid across sites, so the ledger is never
	 * portable. An uninstall that deletes data removes the option by its name and the meta row from every post and every term by its key; a deactivation keeps them.
	 *
	 * @return array<string, array{class: string, scope: string, autoload: bool, copies_authored: bool}>
	 */
	public static function redirect_auto_rows(): array {
		return array(
			self::OPTION_REDIRECT_AUTO_SETTINGS => array(
				'class'           => 'authored',
				'scope'           => 'option',
				'autoload'        => false,
				'copies_authored' => false,
			),
			self::META_REDIRECT_ORIGINS         => array(
				'class'           => 'derived',
				'scope'           => 'post_and_term_meta',
				'autoload'        => false,
				'copies_authored' => false,
			),
		);
	}

	/**
	 * What each row of the network provisioning is, by its full name (the two options listed above and no other):
	 *
	 *  - "class": "working" (the product's own state of work, kept on the main site of the network: the job document and the lock of the provisioning queue);
	 *  - "scope": "option" (a site option of the main site, never a network option, post meta, a table or a transient; the one cron hook is CRON_NETWORK_PROVISION_TICK, listed with the others);
	 *  - "autoload": the flag the row is written with by default: false, both rows are read only when the queue, the network page, the visit of a network administrator or the tick asks, never by a front end page view.
	 *
	 * Nothing here is portable and nothing of it holds a setting, a secret, a statement or the text of an error: the job document has the codes and counters of the shared queue only.
	 *
	 * @return array<string, array{class: string, scope: string, autoload: bool}>
	 */
	public static function network_provision_rows(): array {
		return array(
			self::OPTION_NETWORK_PROVISION_JOBS => array(
				'class'    => 'working',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_NETWORK_PROVISION_LOCK => array(
				'class'    => 'working',
				'scope'    => 'option',
				'autoload' => false,
			),
		);
	}

	/**
	 * What the row of the license is, by its full name (the one option listed above and no other):
	 *
	 *  - "class": "derived" (what the license service answered for a key, bound to the installation id of the site: the state, the plan, the seats, the dates, the masked key and the digest of the key;
	 *    never the key itself, which the record has no place for and refuses);
	 *  - "scope": "option" (no post meta, term meta, table, transient or cron hook: the license schedules nothing);
	 *  - "autoload": false, the row is read by the first-activation check only, never by a page view, and written by no code of this version.
	 *
	 * Nothing here is portable: the settings file names its own rows and never this one, and no privacy export of the product takes it (the record describes the site, not a person). An uninstall that deletes
	 * data removes it by its full name like every other option here; a deactivation and an uninstall that keeps data keep it.
	 *
	 * @return array<string, array{class: string, scope: string, autoload: bool}>
	 */
	public static function license_rows(): array {
		return array(
			self::OPTION_LICENSE => array(
				'class'    => 'derived',
				'scope'    => 'option',
				'autoload' => false,
			),
		);
	}

	/**
	 * What the row of the account connection is, by its full name (the one option listed above and no other):
	 *
	 *  - "class": "secret" (it holds the encrypted private key of the site and the encrypted polling secret of a pairing, sealed with the salts of the site, and the raw signed grant: write-only, never shown,
	 *    returned, logged or exported);
	 *  - "scope": "option" (the one cron hook CRON_PLATFORM_RENEW is listed with the others; no post meta, term meta, table or transient);
	 *  - "autoload": false, the row is read by the setup screen, the proof route and the renewal event only, never by a page view.
	 *
	 * Nothing here is portable: no export path of the product (the settings file, the bundles, the privacy export) takes this row, its key, its polling secret or its grant. An uninstall that deletes data
	 * removes the option by its full name and clears the hook; a deactivation clears the hook and keeps the option (the connection survives a reactivation of the same site); an uninstall that keeps data keeps it.
	 *
	 * @return array<string, array{class: string, scope: string, autoload: bool}>
	 */
	public static function platform_rows(): array {
		return array(
			self::OPTION_PLATFORM => array(
				'class'    => 'secret',
				'scope'    => 'option',
				'autoload' => false,
			),
		);
	}

	/**
	 * What the two rows of the central Google broker are, by their full names (the two options listed above and no other):
	 *
	 *  - OPTION_CONNECTIONS_BROKER, "class": "working" (the explicit backend choice of the site, its revision and the one saved status pin: the product's own installation-specific state, chosen by an administrator and never
	 *    reusable on another site; no credential, token, key or provider body);
	 *  - OPTION_ANALYTICS_BROKER_CACHE, "class": "derived" (typed report tables made from what the broker answered, bound to the pin; they can be dropped and fetched again);
	 *  - "scope": "option" (no post meta, term meta, table, transient or cron hook: the stores schedule nothing);
	 *  - "autoload": false for both: neither is read by a page view.
	 *
	 * Neither row is portable: no settings file, bundle or privacy export of the product takes either one, and a clone or a reset of a site never carries a pin to another one (the pin is checked against the local
	 * installation frame on every read). An uninstall that deletes data removes both by their full names like every other option here; a deactivation and an uninstall that keeps data keep them.
	 *
	 * @return array<string, array{class: string, scope: string, autoload: bool}>
	 */
	public static function broker_rows(): array {
		return array(
			self::OPTION_CONNECTIONS_BROKER     => array(
				'class'    => 'working',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_ANALYTICS_BROKER_CACHE => array(
				'class'    => 'derived',
				'scope'    => 'option',
				'autoload' => false,
			),
			self::OPTION_SITEMAP_GOOGLE         => array(
				'class'    => 'working',
				'scope'    => 'option',
				'autoload' => false,
			),
		);
	}

	/**
	 * The categories the uninstaller knows how to delete. Every other category must be an empty list.
	 *
	 * @return string[]
	 */
	public static function deletable_categories(): array {
		return array( 'options', 'post_meta', 'term_meta', 'user_transients', 'site_transients', 'tables', 'cron_events' );
	}

	/**
	 * Categories that hold entries the uninstaller has no deletion for (empty today).
	 *
	 * @param array<string, string[]>|null $registry The register to check; the real one when omitted.
	 * @return string[]
	 */
	public static function unsupported_categories( ?array $registry = null ): array {
		$unsupported = array();

		foreach ( $registry ?? self::registry() as $category => $entries ) {
			if ( array() !== $entries && ! in_array( $category, self::deletable_categories(), true ) ) {
				$unsupported[] = $category;
			}
		}

		return $unsupported;
	}
}
