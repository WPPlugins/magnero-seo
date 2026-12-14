<?php
/**
 * The tools of URL Inspection, the keyword watchlist and PageSpeed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\PageSpeedRequest;
use MagneroSEO\Domain\Analytics\GoogleTools\Results;
use MagneroSEO\Domain\Analytics\GoogleTools\UrlPolicy;
use MagneroSEO\Domain\Analytics\GoogleTools\WatchItem;

/**
 * Definitions only (see Tool). They are tools of the connections family (the family decides that they exist at all and which facade serves them), merged into ConnectionSpec, so no shared
 * list needs a new family. The rights follow the reports and the connections permissions of the role policy: reading and running the tools needs the reports permission, and a call that is about
 * a post or a term is also decided by the right to edit that very object (the service asks it again at every step, for the caller of the call and, for a queued job, for the person it was made by);
 * the switches, the key, the schedules, the configured addresses and the clearing of data are administrator work (the connections permission). No tool takes an address to request: an object is a
 * post, a term or an address an administrator configured, and the address that is sent is the one the site itself gives for it, judged again. No tool returns the PageSpeed key; the one tool that takes it
 * only writes it to the encrypted store, and the value is neither answered nor logged.
 *
 * What touches Google. A tool that asks Google, or queues work that asks Google, is a WRITE and not idempotent, however read-like its answer is: it uses a quota, may refresh a token and sends an address to a
 * service. It has the "dry_run" field where the call can be checked without any effect, and a dry run never asks Google, never counts a quota, never refreshes a token and never writes the queue. The read
 * tools answer only what is stored for the connection that is current now; they never fall back to another connection or another address. URL Inspection describes the version of a page that Google has
 * INDEXED: it is no live test, and nothing here can ask Google to index a page. The watchlist reads the average position of a query in a selected Search Console report (Pacific Time days), never a live rank.
 * A PageSpeed answer is one Lighthouse run of one strategy and one category; the field data is kept apart and may be absent.
 */
final class GoogleToolsSpec {

	/**
	 * The tools of the family.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$reports  = Permission::REPORTS;
		$manage   = Permission::CONNECTIONS;
		$revision = array( 'expected_revision' => Schema::counter( 'The revision the matching read returned.' ) );
		$object   = array(
			'kind' => Schema::choice( Results::KINDS, 'The kind of object: a post, a term (the archive page of a category or a tag) or an address an administrator configured.' ),
			'id'   => Schema::id( 'The ID of the post or term, or the id of the configured address (google-tools-status lists them for administrators).' ),
		);
		$confirm  = array( 'confirm' => Schema::confirm( 'Confirms the change.' ) );
		$page     = array( 'page' => Schema::page( 10 ) );
		$item     = array( 'item_id' => Schema::id( 'The id of the watched item (watchlist-list returns it).' ) );
		$schedule = array(
			'on'       => Schema::flag( 'True switches the schedule on, with you as the person whose rights it runs under.' ),
			'interval' => Schema::choice( array_keys( Limits::INTERVALS ), 'How often it runs.' ),
		);
		$speed    = array(
			'strategies' => Schema::array_of( Schema::choice( PageSpeedRequest::STRATEGIES ), 2, 'One or two strategies; every one is a Lighthouse run of its own.', 1, true ),
			'categories' => Schema::array_of( Schema::choice( PageSpeedRequest::CATEGORIES ), 4, 'One to four categories; every one is a request and a Lighthouse run of its own.', 1, true ),
		);
		$watch    = array(
			'query'       => Schema::text( Limits::WATCH_QUERY_LENGTH, 'The query, as Search Console reports it (it is lower-cased).', 1 ),
			'page'        => Schema::text( Limits::WATCH_PAGE_LENGTH, 'Only this page: its exact public address on this site.' ),
			'device'      => Schema::choice( WatchItem::DEVICES, 'Only this device; leave it out for all.' ),
			'country'     => array(
				'type'        => 'string',
				'pattern'     => '^[A-Za-z]{3}$',
				'description' => 'Only this country, as an ISO 3166-1 alpha-3 code; leave it out for all.',
			),
			'search_type' => Schema::choice( WatchItem::TYPES, 'The search type; the default is web.' ),
			'days'        => Schema::numbers( Limits::WATCH_DAYS, 'The days of the window; the default is 28.' ),
			'label'       => Schema::text( Limits::LABEL_LENGTH, 'A short label of your own.' ),
		);

		return array(
			new Tool( 'google-tools-status', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'Read the state of the Google tools', 'Reads the state of URL Inspection, the keyword watchlist and PageSpeed: the three switches (all off until an administrator turns them on), whether the PageSpeed disclosure was accepted, the Search Console connection (ready, off, not connected, must connect again, no property), whether a PageSpeed key is stored (stored or not stored; never the key, its length or a digest), the schedules, the queue (waiting units, the cooldowns, the budgets used), the next scheduled run and the limits the code enforces. Administrators also see the configured addresses. Nothing is asked of Google and nothing is written. Needs the reports permission.', Schema::object(), $reports ),
			new Tool(
				'google-tools-configure',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Change the switches and the schedules of the Google tools',
				'Turns URL Inspection, the keyword watchlist and PageSpeed on or off, accepts the PageSpeed disclosure and sets the schedules. Turning PageSpeed on needs the disclosure accepted (ack:true): the address of a page, the measurement settings and the stored API key are sent to Google PageSpeed Insights when a measurement runs. A schedule can be switched on only while its family is on; you become the person whose rights it runs under, and the PageSpeed schedule also needs a stored key and a configured address. Turning a family off cancels what waits in its queue. It never asks Google. Administrators only.',
				Schema::object(
					$revision + array(
						'inspection'         => Schema::flag( 'True turns URL Inspection on.' ),
						'watchlist'          => Schema::flag( 'True turns the keyword watchlist on.' ),
						'pagespeed'          => Schema::flag( 'True turns PageSpeed on (needs the disclosure accepted).' ),
						'ack'                => Schema::flag( 'True accepts the PageSpeed disclosure: Google PageSpeed Insights receives the address of the page and the measurement settings.' ),
						'watchlist_schedule' => Schema::object( $schedule, array( 'on' ), 'The daily or weekly refresh of the watched keywords.' ),
						'pagespeed_schedule' => Schema::object( $schedule + $speed, array( 'on' ), 'The scheduled PageSpeed run of the configured addresses (at most ' . Limits::SCHEDULE_PSI_UNITS . ' requests a run).' ),
					),
					array( 'expected_revision' )
				),
				$manage
			),
			new Tool( 'google-tools-url-add', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Entitle a public address of this site', 'Adds one address of this very site (the same scheme and host as the home address) to the configured addresses that URL Inspection and PageSpeed may use for a page that is not a post or a term (the home page, an archive). The address is judged as every address is: a public host name, no port, no user name, no fragment, no signed or secret-like path or query. A local, development or IP-address site is refused. At most ' . Limits::MAX_URLS . ' addresses. Administrators only.', Schema::object( $revision + array( 'url' => Schema::text( UrlPolicy::MAX_LENGTH, 'The address.', 1 ) ), array( 'expected_revision', 'url' ) ), $manage, null, null, false, false ),
			new Tool( 'google-tools-url-remove', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Withdraw a configured address', 'Removes a configured address; what waits for it in the queue is cancelled. Needs confirm:true. Administrators only.', Schema::object( $revision + array( 'id' => Schema::id( 'The id of the configured address.' ) ) + $confirm, array( 'expected_revision', 'id', 'confirm' ) ), $manage, null, null, true ),
			new Tool(
				'pagespeed-key-save',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Store the PageSpeed API key',
				'Stores the API key of the PageSpeed Insights service in the encrypted store (its own row, the same cipher and server key as the Google secrets). The key is write-only: it is never returned, never logged, never kept by the MCP audit and never exported; the answer says only that it is stored. A new key replaces the old one and cancels what waits for the old one. The PageSpeed path of this plugin needs an API key; nothing here claims it works without one. Administrators only.',
				Schema::object(
					$revision + array(
						'api_key' => array(
							'type'        => 'string',
							'pattern'     => '^[A-Za-z0-9_-]{16,128}$',
							'description' => 'The PageSpeed API key (write-only).',
						),
					),
					array( 'expected_revision', 'api_key' )
				),
				$manage,
				null,
				null,
				false,
				false
			),
			new Tool( 'pagespeed-key-remove', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Remove the PageSpeed API key', 'Removes the stored PageSpeed key: at once every stored measurement and every queued job of that key is another identity and is no longer reachable. Needs confirm:true. Administrators only.', Schema::object( $revision + $confirm, array( 'expected_revision', 'confirm' ) ), $manage, null, null, true ),
			new Tool( 'inspection-stored', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'Read a stored URL Inspection result', 'Reads the stored URL Inspection result of one object for the Search Console connection that is current now, and nothing else: it never asks Google, never refreshes a token and never falls back to another address or another connection. The answer is the INDEXED version Google holds (verdict, coverage, robots.txt state, indexing state, page fetch state, last crawl time, the canonical Google chose and the one the page declares as plain text, sitemaps, referring pages, rich results, the link to Search Console), with its age and whether it is old; a word that is not known stays unknown, never indexed and never healthy. It is no live test. The object must still be public, and you need the reports permission and the right to edit it. Works while the server is read-only.', Schema::object( $object, array( 'kind', 'id' ) ), $reports ),
			new Tool( 'inspection-list', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'List the stored URL Inspection results', 'Lists the stored URL Inspection results of the current Search Console connection, newest first, twenty to a page: only objects that are still public and that you may edit. Nothing is asked of Google. Needs the reports permission.', Schema::object( $page ), $reports ),
			new Tool( 'inspection-export', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'Export the stored URL Inspection results', 'Exports the stored URL Inspection results of the current Search Console connection as flat records, at most ' . Limits::MAX_INSPECTIONS . ' records and ' . Limits::EXPORT_BYTES . ' bytes (the answer says when it was cut). The entitlement is asked anew for every record: only objects that are still public at the inspected address and that you may edit are exported. Each record is the indexed version Google holds as of its observed time, no live test; a value that is not known stays unknown. Nothing is asked of Google. Needs the reports permission.', Schema::object(), $reports ),
			new Tool(
				'inspection-run',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Inspect one address with Google',
				'Changes state: it is a write, needs the write switch of the server, is audited and is not idempotent. It asks Google (the Search Console URL Inspection API) for the INDEXED version of the public address of one object, under the connected property and its read-only scope: the access token may be refreshed, one request is sent and uses the quota (a local budget below the documented quota applies, with a cooldown after a quota answer), and the result is stored. It cannot test whether the page could be indexed now and it cannot ask Google to index it. A verdict that says a page is not indexed is a result; a quota answer, a service problem or a refused request is a failure with its own word and is audited. The server never repeats a failed call. Storing the result is a step of its own, not one atomic action with the checks around it, and the answer says what it left: when Google answered and the result was proved NOT stored, the call is a partial success (status ok, written:no, stored:false, with the answer of Google); when it is not known whether the result was stored (word write_unproven), or a check made right after storing failed (words stored_ or maybe_stored_ followed by the reason), the call FAILS, the answer of Google is not returned, and the error message says written yes or uncertain: do not repeat the call automatically, read inspection-stored first. Nothing is sent for a draft, a private or password-protected page, an address that is not on this site or not inside the property, or an address that looks signed or secret. With dry_run:true every check is made and nothing is sent, counted or written. Under the CENTRAL Google backend this call does not run the inspection: it durably queues ONE unit under your named identity and answers that it was accepted and is pending (accepted:true, pending:true, finished:false, a job id), never as finished or indexed; the result appears in inspection-stored (observed_at is the service\'s own fetched_at, fresh_until its freshness limit, UTC) once the queue has processed it, and an unreadable backend refuses with no fallback to the direct token. Needs the reports permission and the right to edit the object.',
				Schema::object( $object + array( 'dry_run' => Schema::dry_run() ), array( 'kind', 'id' ) ),
				$reports,
				null,
				null,
				false,
				false
			),
			new Tool(
				'inspection-enqueue',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Queue the inspection of several addresses',
				'Changes state: it is a write, needs the write switch of the server, is audited and is not idempotent. It queues the URL Inspection of up to ' . Limits::MAX_BULK . ' objects as one job under the connection that is current now, with you as the person whose rights it runs under; nothing is sent by this call. The units are sent by google-tools-process or by the next scheduled run, each judged again at the time (your right, the object, the connection, the property). Objects that fail a check (not public, not on this site, outside the property, not yours to edit) are listed with their word and the others are queued. With dry_run:true only the checks are made.',
				Schema::object(
					array(
						'targets' => Schema::array_of( Schema::object( $object, array( 'kind', 'id' ) ), Limits::MAX_BULK, 'The objects.', 1 ),
						'dry_run' => Schema::dry_run(),
					),
					array( 'targets' )
				),
				$reports,
				null,
				null,
				false,
				false
			),
			new Tool( 'watchlist-list', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'List the watched keywords', 'Lists the watched keywords with their scope (query, page, device, country, search type, window days), the newest snapshot read under the connection that is current now and the trend between the two newest comparable snapshots. A position is the average position of the query in the selected Search Console report (Pacific Time days, finalized data), never a live rank; no data is a null position, never 0; a trend is given only for two snapshots under the same identity and the same window length, otherwise it says why there is none. Snapshots of another authorization or property are not shown. Nothing is asked of Google. Needs the reports permission; only administrators see who added an item.', Schema::object(), $reports ),
			new Tool( 'watchlist-history', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'Read the history of a watched keyword', 'Reads the timestamped snapshots of one watched keyword under the connection that is current now, newest first (at most ' . Limits::MAX_HISTORY_PER_ITEM . '), and its trend. The history is sparse: there is a snapshot only where a refresh read the keyword. Nothing is asked of Google. Needs the reports permission.', Schema::object( $item + array( 'limit' => Schema::whole( 1, Limits::MAX_HISTORY_PER_ITEM, 'How many snapshots; the default is 20.' ) ), array( 'item_id' ) ), $reports ),
			new Tool( 'watchlist-export', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'Export the watchlist history', 'Exports the snapshots of the watched keywords under the connection that is current now as records, at most ' . Limits::EXPORT_RECORDS . ' records and ' . Limits::EXPORT_BYTES . ' bytes (the answer says when it was cut). Nothing is asked of Google. Needs the reports permission.', Schema::object(), $reports ),
			new Tool(
				'watchlist-add',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Watch a keyword',
				'Adds a keyword with its scope to the watchlist (at most ' . Limits::MAX_WATCHED_KEYWORDS . '). The same query on another page, device, country, search type or window is another item; the same scope twice is refused. It reads no data from Google: the average position appears after a refresh. Needs the watchlist switch on and the reports permission. With dry_run:true only the check is made.',
				Schema::object( $revision + $watch + array( 'dry_run' => Schema::dry_run() ), array( 'expected_revision', 'query' ) ),
				$reports,
				null,
				null,
				false,
				false
			),
			new Tool(
				'watchlist-update',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Change a watched keyword',
				'Changes the switch and the label of a watched item (its scope never changes: remove it and add another). Switching it off cancels what waits for it. Needs the watchlist switch on and the reports permission.',
				Schema::object(
					$revision + $item + array(
						'enabled' => Schema::flag( 'True lets a refresh read it.' ),
						'label'   => Schema::text( Limits::LABEL_LENGTH, 'A short label of your own.' ),
					),
					array( 'expected_revision', 'item_id' )
				),
				$reports
			),
			new Tool( 'watchlist-remove', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Stop watching a keyword', 'Removes a watched item with its history and cancels what waits for it in the queue. It works while the watchlist is switched off too. Needs confirm:true and the reports permission.', Schema::object( $revision + $item + $confirm, array( 'expected_revision', 'item_id', 'confirm' ) ), $reports, null, null, true ),
			new Tool(
				'watchlist-refresh',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Queue the read of the watched keywords',
				'Changes state: it is a write, needs the write switch of the server, is audited and is not idempotent. It queues one read of Search Console data for every enabled watched keyword (or for one) as one job under the connection that is current now, with you as the person whose rights it runs under; nothing is sent by this call. The units are sent by google-tools-process or by the next scheduled run, each one request that uses the Search Analytics quota (a local budget below the documented quota applies), and each stores a snapshot. With dry_run:true only the checks are made. Needs the watchlist switch on and the reports permission.',
				Schema::object( $item + array( 'dry_run' => Schema::dry_run() ) ),
				$reports,
				null,
				null,
				false,
				false
			),
			new Tool( 'pagespeed-stored', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'Read the stored PageSpeed measurements', 'Reads the stored PageSpeed measurements of one object under the stored key, and nothing else: it never asks Google and never falls back to another address or another key. Each measurement is one Lighthouse run of one strategy (mobile or desktop) and one category, observed at its own time (they are never one atomic measurement), with the score (null when Lighthouse gave none, never 0), the performance figures, the warnings, the runtime error, the captcha word and the field data kept APART from the lab result (absent field data is unavailable, not a failed score and not a figure of this plugin). The object must still be public, and you need the reports permission and the right to edit it. Works while the server is read-only.', Schema::object( $object, array( 'kind', 'id' ) ), $reports ),
			new Tool( 'pagespeed-list', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'List the stored PageSpeed measurements', 'Lists the stored PageSpeed measurements under the stored key, newest first, twenty to a page: only objects that are still public and that you may edit. Nothing is asked of Google. Needs the reports permission.', Schema::object( $page ), $reports ),
			new Tool(
				'pagespeed-run',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Queue PageSpeed measurements of one address',
				'Changes state: it is a write, needs the write switch of the server, is audited and is not idempotent. It queues a PageSpeed Insights measurement of the public address of one object for every chosen strategy and category (at most eight requests, each a Lighthouse run and a request of its own), with you as the person whose rights it runs under; nothing is sent by this call. When a unit is processed (google-tools-process or the schedule) the address, the strategy and the category are sent to Google PageSpeed Insights with the stored API key; this needs the PageSpeed switch on, the disclosure accepted and a stored key. Only public addresses of this site are sent: never a draft, a private or password-protected page, a local, private or IP address, a port, a signed or secret-like address. The answer Google gives for an address it ended on is checked before it is stored. There is a local budget, and no provider quota is claimed. With dry_run:true every check is made and nothing is sent, counted or queued.',
				Schema::object( $object + $speed + array( 'dry_run' => Schema::dry_run() ), array( 'kind', 'id', 'strategies', 'categories' ) ),
				$reports,
				null,
				null,
				false,
				false
			),
			new Tool( 'google-tools-jobs', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'List the jobs of the Google tools', 'Lists the queued, running and finished jobs with the state of each unit (pending, sending, done, failed, skipped, cancelled), the tries and the fixed word of what happened, newest first, twenty to a page: your own jobs, and every job for an administrator (who also sees whose rights each runs under). Nothing is asked of Google. Needs the reports permission.', Schema::object( $page ), $reports ),
			new Tool( 'google-tools-process', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Process the queue of the Google tools now', 'Changes state: it is a write, needs the write switch of the server, is audited and is not idempotent. It runs one bounded batch of the queue now (at most five units, a PageSpeed unit counting for three, and about twenty-five seconds): only the units of your jobs, or of every job for an administrator. Each unit is judged again under the rights of the person its job was made by (the right, the switch, the connection, the object and its address, the key) and, if it passes, is sent to Google; it may refresh a token, uses quota and stores its result. A unit that failed is tried again later with a growing wait and given up after three tries; nothing here claims that a request was sent exactly once. A run is a success only when it ended by itself: if the run lost its place, or the queue could not mark a unit or could not record the outcome of one, the call FAILS and its error message says how many units were run and the counters (done, failed, skipped, retry, wait, lease_lost, discarded, unsettled; the last three are units that ran and that the queue did not record). A unit that ran and was not recorded stays marked as sending and may be sent again later, and a result it already wrote stays stored: read the queue and the stored results before running it again. Needs the reports permission.', Schema::object(), $reports, null, null, false, false ),
			new Tool( 'google-tools-cancel', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Cancel a job of the Google tools', 'Cancels a job (job_id 0 cancels every job you may cancel: your own, or everybody\'s for an administrator). What waits is cancelled. A request that is already being sent cannot be called back, and the cancellation is not atomic with a write that is already in progress: the queue never records the answer of that unit, and the run does not store it when it sees the cancel before it writes, but a result written just before the cancel was seen can stay in the stored results. Needs confirm:true and the reports permission.', Schema::object( array( 'job_id' => Schema::whole( 0, Schema::MAX_ID, 'The id of the job, 0 for every job you may cancel.' ) ) + $confirm, array( 'job_id', 'confirm' ) ), $reports, null, null, true ),
			new Tool( 'google-tools-clear', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Clear stored data of the Google tools', 'Removes the stored URL Inspection results, the stored PageSpeed measurements, the watchlist history or the finished jobs. The watched items and the settings are never removed here. Needs confirm:true. Administrators only.', Schema::object( array( 'what' => Schema::choice( array( 'inspection', 'pagespeed', 'history', 'finished_jobs' ), 'What to remove.' ) ) + $confirm, array( 'what', 'confirm' ) ), $manage, null, null, true ),
		);
	}
}
