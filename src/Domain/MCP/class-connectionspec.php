<?php
/**
 * The tools of the Google connections and the search and analytics reports.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Analytics\Bounds;
use MagneroSEO\Domain\Analytics\Ga4Query;
use MagneroSEO\Domain\Analytics\SearchQuery;
use MagneroSEO\Domain\Connections\Service;

/**
 * Definitions only (see Tool). The connections are administrator work: the Google client, the consent, the property and the disconnect are never
 * delegated. No tool returns a credential, a token or the client secret; the one tool that takes the secret (connections-save-client) only writes it
 * to the encrypted store, and its value is neither answered nor logged. No tool takes an address: Google is only ever reached through the fixed
 * allowlist of the connections module, and a property can only be chosen from the list the account gave. The reports follow the reports permission
 * and are decided by the report service. The tools of URL Inspection, the keyword watchlist and PageSpeed are defined in GoogleToolsSpec and merged at the end of tools().
 *
 * A report tool that can reach Google is a WRITE and is not idempotent, however read-like its answer is: it may refresh the access token (the encrypted store is
 * written), it sends a request that uses the quota of the Google account and it stores the table in the report cache. So the server's write switch holds for it,
 * the audit records it, and a call that reached the token or fetch step is never repeated by the server. Each of them has a twin that is a true READ (the name
 * and "-stored" at its end) for the same typed query: it answers only the stored copy of exactly that query, never asks the token service, never reaches Google
 * and never writes the cache, and has no refresh flag. Search Console and Analytics 4 are the two services; both pairs follow the same rule.
 */
final class ConnectionSpec {

	/**
	 * Fixed closing sentences (each begins with a space) that say which backend a tool belongs to. McpHelp translates each one as a unit and the text before it as it always did; nothing is built from a value.
	 */
	public const FETCH_TAIL   = ' Which backend answers is the one selected now (connections-source-status): under the direct source this is the synchronous call described above; under the central source the request can be accepted and pending (state pending, no table, no fetched time, nothing stored: ask again later with the same query), the fetched time is the one the provider states, and nothing falls back to the direct token. If an attempted fetch ends with an error the call FAILS and no table is answered even when an older one exists (read it with the stored tool); a provider answer marked stale with no error is a valid result.';
	public const STORED_TAIL  = ' It reads the local copy of the backend selected now (connections-source-status) and nothing else: no observation, start, token, queue, cache write or network request, a copy of the other backend is never shown in its place, and the fetched time is the one the provider states.';
	public const STATUS_TAIL  = ' It describes the backend selected now; for the central source the state comes from the saved synchronization (no request is made) and no connection time is stated.';
	public const DIRECT_TAIL  = ' This changes the DIRECT Google connection only: it is refused (backend_central or backend_unavailable) while the central source is selected or cannot be read, it never uses or changes the central service, and a site without the central parts is unchanged.';
	public const CLEANUP_TAIL = ' This removes only what the DIRECT connection stored on this site: it is not a revoke of any account at the central service, it releases no license or activation, and the central pin and the central results are not touched.';

	/**
	 * The tools of the connections and the reports.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$perm     = Permission::CONNECTIONS;
		$service  = array( 'service' => Schema::choice( Service::ids(), 'The Google service.' ) );
		$revision = array( 'expected_revision' => Schema::counter( 'The revision connections-status returned.' ) );
		$window   = array(
			'start' => Schema::text( 10, 'First day, YYYY-MM-DD; at most 92 days and 480 days back.', 10 ),
			'end'   => Schema::text( 10, 'Last day, YYYY-MM-DD, not in the future.', 10 ),
			'limit' => Schema::whole( 1, Bounds::MAX_ROWS, 'Rows a page; the default is 25.' ),
			'page'  => Schema::whole( 1, Bounds::MAX_PAGES, 'The page, from 1.' ),
		);
		$report   = $window + array( 'refresh' => Schema::flag( 'True skips the stored copy even when it is fresh and asks Google again. Every call that reaches Google uses quota.' ) );
		$search   = array(
			'dimensions'       => Schema::array_of( Schema::choice( SearchQuery::DIMENSIONS ), Bounds::MAX_DIMENSIONS, 'Up to two dimensions; the default is query.', 0, true ),
			'filter_dimension' => Schema::choice( SearchQuery::FILTER_DIMENSIONS, 'The dimension of the one filter.' ),
			'filter_operator'  => Schema::choice( SearchQuery::OPERATORS, 'The operator of the filter; the default is equals.' ),
			'filter_value'     => Schema::text( Bounds::MAX_FILTER, 'The value of the filter.', 1 ),
		);
		$ga4      = array(
			'dimensions'       => Schema::array_of( Schema::choice( Ga4Query::DIMENSIONS ), Bounds::MAX_DIMENSIONS, 'Up to two dimensions; the default is date.', 0, true ),
			'metrics'          => Schema::array_of( Schema::choice( Ga4Query::METRICS ), Ga4Query::MAX_METRICS, 'One to four metrics; the default is sessions, activeUsers and screenPageViews.', 1, true ),
			'filter_dimension' => Schema::choice( Ga4Query::FILTER_DIMENSIONS, 'The dimension of the one filter.' ),
			'filter_match'     => Schema::choice( Ga4Query::MATCHES, 'How the filter value is matched; the default is CONTAINS.' ),
			'filter_value'     => Schema::text( Bounds::MAX_FILTER, 'The value of the filter.', 1 ),
		);

		// The generation of the SOURCE choice (the central backend row): its epoch and revision from connections-source-status. They are never the revision of the direct configuration above.
		$generation = array(
			'expected_epoch'    => Schema::nullable(
				array(
					'type'        => 'string',
					'pattern'     => '^[0-9a-f]{16}$',
					'description' => 'The epoch connections-source-status returned (16 lowercase hexadecimal characters; null when no source row exists yet). It is the generation of the source choice, not the revision of connections-status.',
				)
			),
			'expected_revision' => Schema::whole( 0, 2147483647, 'The source revision connections-source-status returned (0 when no source row exists yet). It is not the revision of connections-status.' ),
		);
		$source     = array( 'source' => Schema::choice( array( 'direct', 'central' ), 'Which backend serves the reports and the Google tools.' ) );
		$local_only = ' With dry_run:true only LOCAL checks are made (the right, the generation pair, the confirm value, whether the local installation exists): nothing is sent, written, pinned, cached, queued or synchronized, and the remote service and any mapping are NOT checked; a dry run needs the read switch only.';

		$tools = array(
			new Tool( 'connections-status', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'Read the Google connections', 'Reads the state of the connections module: whether it is on, the client ID (never the secret), whether a secret is stored, the state of the encrypted store, each service (status, connected time, property, the properties that can be chosen), the revision every change must carry and "cleanup", what is still owed of the cleanup of disconnected connections (its state, and for each entry only the service, the time it was recorded, whether its change is settled and the word of each part; no identity). Nothing secret is ever returned. Administrators only.', Schema::object(), $perm ),
			new Tool( 'connections-set-enabled', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Turn the connections module on or off', 'Turns the connections module on or off. While it is off nothing is sent to Google and no token is refreshed. Administrators only.', Schema::object( array( 'enabled' => Schema::flag( 'True turns it on.' ) ), array( 'enabled' ) ), $perm ),
			new Tool(
				'connections-save-client',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Store the Google client',
				'Stores the Google OAuth client: the ID in the settings of the module, the secret in the encrypted store. The secret is write-only: it is never returned, never logged and never kept by the MCP audit. An empty secret keeps the stored one. The ID cannot change while a service is connected. Administrators only.' . self::DIRECT_TAIL,
				Schema::object(
					$revision + array(
						'client_id'     => array(
							'type'        => 'string',
							'pattern'     => '^[A-Za-z0-9._-]{10,256}$',
							'description' => 'The OAuth client ID.',
						),
						'client_secret' => Schema::text( 256, 'The OAuth client secret (write-only); empty keeps the stored one.' ),
					),
					array( 'client_id', 'client_secret', 'expected_revision' )
				),
				$perm,
				null,
				null,
				false,
				false
			),
			new Tool( 'connections-connect-start', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Start the consent of a service', 'Stores one single-use consent state and returns the address of the Google consent screen. The person who called this must open that address in a browser while signed in to this site as the same user; the connection is only completed by that browser callback. No token or secret is returned. Administrators only.' . self::DIRECT_TAIL, Schema::object( $service + $revision, array( 'service', 'expected_revision' ) ), $perm, null, null, false, false ),
			new Tool( 'connections-refresh-properties', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Refresh the list of properties', 'Asks Google again for the properties (at most 100) the connected account can use. Administrators only.' . self::DIRECT_TAIL, Schema::object( $service + $revision, array( 'service', 'expected_revision' ) ), $perm ),
			new Tool(
				'connections-select-property',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Choose the property of a service',
				'Chooses the property a service reports on. It must be exactly one of the properties listed by connections-status for that service. Administrators only.' . self::DIRECT_TAIL,
				Schema::object( $service + $revision + array( 'property' => Schema::text( 300, 'A property ID from the list of connections-status.', 1 ) ), array( 'service', 'property', 'expected_revision' ) ),
				$perm
			),
			new Tool( 'connections-disconnect', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Disconnect a service', 'Revokes and removes the connection of one service, and then removes what came from it: the stored token, the stored legacy reports of that authorization and, for Search Console, the queued work, the keyword history and the URL Inspection results of that grant (never PageSpeed, never the watched keywords, never another connection). The change of the connection is complete when the call is done; the data says what each later write came to, part by part (token, cache, queue, history, results, journal) in fixed words, "complete" (true only when every part that came from the connection is ok: a part that cannot be made here is missing, and older data without a provenance is unattributed, so neither is complete) and "retry_available" (the identity was recorded, so connections-cleanup-retry can repeat what did not finish). The steps are separate writes and none is undone. While the module is off it only removes what is stored here. Needs confirm:true. Administrators only.' . self::CLEANUP_TAIL, Schema::object( $service + $revision + array( 'confirm' => Schema::confirm( 'Confirms that the service is disconnected.' ) ), array( 'service', 'expected_revision', 'confirm' ) ), $perm, null, null, true ),
			new Tool( 'connections-discard-vault', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Discard an unreadable secret store', 'Deletes the stored secrets when they cannot be opened any more (the key was lost or the data is damaged). It refuses an open store. All services have to be connected again. Then, for every connection that this removed, it cleans what came from it exactly as connections-disconnect does, and answers the same parts, "complete" and "retry_available". Needs confirm:true. Administrators only.' . self::CLEANUP_TAIL, Schema::object( $revision + array( 'confirm' => Schema::confirm( 'Confirms that the unreadable secret store is deleted.' ) ), array( 'expected_revision', 'confirm' ) ), $perm, null, null, true ),
			new Tool( 'connections-cleanup-retry', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Repeat the unfinished cleanup of disconnected connections', 'Repeats the cleanup of the disconnected (or replaced) Google connections whose cleanup did not finish, for exactly the identities that the plugin recorded BEFORE it took them away; the call names no identity and no store, so it cannot reach a connection that is in use, a connection made since, the PageSpeed key and results, or the watched keywords, and it sends nothing to Google. A recorded change that was never made (the connection is still the configuration\'s) is dropped and nothing is cleaned for it. Only the parts that a repeat can still improve are made again. The answer says "detail" (none or retried), the first word that is not ok of each part (token, cache, queue, history, results, journal), "complete" and "retry_available". Needs the expected_revision of the connections state (connections-status) and confirm:true. A record that is newer, damaged or unreadable is refused and left as it is. Administrators only.' . self::CLEANUP_TAIL, Schema::object( $revision + array( 'confirm' => Schema::confirm( 'Confirms that the cleanup is repeated.' ) ), array( 'expected_revision', 'confirm' ) ), $perm, null, null, true, false ),
			new Tool( 'connections-source-status', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'Read the report and tool source', 'Reads, from the LOCAL saved state only (no request, no token, no synchronization, no write), which backend serves the reports and the Google tools (direct or central), whether that choice can be read, its generation (epoch and revision, which every source change must carry back), whether the local installation exists, whether the saved pin is exactly this site, whether the central service was enabled at the last synchronization and, per provider, the saved mapping state and the selected property. It is the last SAVED synchronization, not proof that anything is current at the central service now. No account, product or installation id, key, fingerprint or error text is returned. Under the central backend a report fetch can be accepted and pending (no table yet), and nothing falls back to the direct token silently; the stored-only report and tool reads make no request and no write. A report fetch tool that cannot refresh is a failed call here (read the older table with the stored tool); a provider answer marked stale with no error is a valid answer. Administrators only.', Schema::object(), $perm ),
			new Tool( 'connections-source-select', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Choose the report and tool source', 'Chooses which backend serves the reports and the Google tools: direct or central. Only this call selects central; a status never does. It changes the choice alone (the saved pin, the direct credentials and every report are untouched) and is refused as stale when the generation pair is not the current one. Needs expected_epoch and expected_revision from connections-source-status.' . $local_only . ' Administrators only.', Schema::object( $source + $generation + array( 'dry_run' => Schema::dry_run() ), array( 'source', 'expected_epoch', 'expected_revision' ) ), $perm, null, null, false, false ),
			new Tool( 'connections-source-sync', Tool::FAMILY_CONNECTIONS, Tool::MODE_WRITE, 'Synchronize the central pin', 'Makes ONE signed status request to the central service from this site and then saves the first pin, or refreshes it when the status is of the same identity (a status of another identity is refused as pin_mismatch and nothing is written; use connections-source-repair for that). The answer says whether the status request was made; a successful call writes the saved pin (a new source revision). It is a write, is audited and is never repeated by the server. Needs expected_epoch and expected_revision from connections-source-status.' . $local_only . ' Administrators only.', Schema::object( $generation + array( 'dry_run' => Schema::dry_run() ), array( 'expected_epoch', 'expected_revision' ) ), $perm, null, null, false, false ),
			new Tool(
				'connections-source-repair',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Re-pair the central pin',
				'Explicit re-pair: makes ONE signed status request and REPLACES the saved pin with whatever identity that status states (another account, product, installation, key, origin or site included); results and queued work made under the old pin stop matching. It is a decision of a person, never an automatic fallback, and it is not undone. The backend choice is unchanged. Needs confirm:true and expected_epoch and expected_revision from connections-source-status.' . $local_only . ' Administrators only.',
				Schema::object(
					$generation + array(
						'confirm' => Schema::confirm( 'Confirms that the saved pin is replaced.' ),
						'dry_run' => Schema::dry_run(),
					),
					array( 'expected_epoch', 'expected_revision', 'confirm' )
				),
				$perm,
				null,
				null,
				true,
				false
			),
			new Tool(
				'connections-source-reset',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Forget the central pin',
				'Forgets the saved central pin LOCALLY and nothing else: it sends nothing, and it does not remove or revoke a Google account or grant, a license or an activation of the central service, the direct credentials or any report. The backend choice is unchanged (a central backend without a pin has no scope and fails closed; it never becomes direct by itself); results and queued work made under the pin stop matching. Needs confirm:true and expected_epoch and expected_revision from connections-source-status.' . $local_only . ' Administrators only.',
				Schema::object(
					$generation + array(
						'confirm' => Schema::confirm( 'Confirms that the saved pin is forgotten.' ),
						'dry_run' => Schema::dry_run(),
					),
					array( 'expected_epoch', 'expected_revision', 'confirm' )
				),
				$perm,
				null,
				null,
				true,
				false
			),
			new Tool( 'analytics-status', Tool::FAMILY_CONNECTIONS, Tool::MODE_READ, 'Read the state of the reports', 'Reads, for each service, whether its report is ready, off, not connected, needs a new consent or has no property, with the property label and the connection time. Needs the reports permission.' . self::STATUS_TAIL, Schema::object(), Permission::REPORTS ),
			new Tool(
				'analytics-search',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Fetch a Search Console report from Google',
				'Changes state: it is a write, needs the write switch of the server, is audited and is not idempotent. It answers one page of a Search Console performance table (clicks, impressions, ctr, position by the chosen dimensions) from the stored copy of exactly this query while that copy is fresh and refresh is not true, with no request. Otherwise it hands the call to the token and fetch steps: the access token of the connected account may be refreshed (the encrypted store is written), one request is sent to Google and uses its quota, and the table is stored in the report cache (at most twelve reports). The answer says fetch_attempted, cached, stale, fetched_at and cache_write (stored, not_stored, none): a valid table that the cache did not take is still answered, as not_stored. If the refresh or the request fails, or the connection changes meanwhile, no table is answered (not even an older one) and the failure is audited; the server never repeats it, so do not repeat it blindly, and read the last stored copy with analytics-search-stored. The query is bounded (92 days, 100 rows, 10 pages). Needs the reports permission. For a read-only server use analytics-search-stored.' . self::FETCH_TAIL,
				Schema::object( $report + $search, array( 'start', 'end' ) ),
				Permission::REPORTS,
				null,
				null,
				false,
				false
			),
			new Tool(
				'analytics-search-stored',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_READ,
				'Read a stored Search Console report',
				'Reads the stored copy of exactly this Search Console query for the connected authorization and property, and nothing else: it never asks Google, never refreshes a token, never writes the report cache and never falls back to another query or another account. The fields are those of analytics-search without refresh. The answer says state (data, empty, or not_stored when no copy of exactly this query is stored), cached, stale (the copy is older than the time a report is kept fresh), fetched_at and age_seconds. Needs the reports permission. Works while the server is read-only.' . self::STORED_TAIL,
				Schema::object( $window + $search, array( 'start', 'end' ) ),
				Permission::REPORTS
			),
			new Tool(
				'analytics-ga4',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_WRITE,
				'Fetch a Google Analytics report from Google',
				'Changes state: it is a write, needs the write switch of the server, is audited and is not idempotent. It answers one page of a Google Analytics 4 table (up to four metrics by up to two dimensions) from the stored copy of exactly this query while that copy is fresh and refresh is not true, with no request. Otherwise it hands the call to the token and fetch steps: the access token of the connected account may be refreshed (the encrypted store is written), one request is sent to Google and uses its quota, and the table is stored in the report cache (at most twelve reports). The answer says fetch_attempted, cached, stale, fetched_at and cache_write (stored, not_stored, none): a valid table that the cache did not take is still answered, as not_stored. If the refresh or the request fails, or the connection changes meanwhile, no table is answered (not even an older one) and the failure is audited; the server never repeats it, so do not repeat it blindly, and read the last stored copy with analytics-ga4-stored. The query is bounded (92 days, 100 rows, 10 pages). Needs the reports permission. For a read-only server use analytics-ga4-stored.' . self::FETCH_TAIL,
				Schema::object( $report + $ga4, array( 'start', 'end' ) ),
				Permission::REPORTS,
				null,
				null,
				false,
				false
			),
			new Tool(
				'analytics-ga4-stored',
				Tool::FAMILY_CONNECTIONS,
				Tool::MODE_READ,
				'Read a stored Google Analytics report',
				'Reads the stored copy of exactly this Google Analytics 4 query for the connected authorization and property, and nothing else: it never asks Google, never refreshes a token, never writes the report cache and never falls back to another query or another account. The fields are those of analytics-ga4 without refresh. The answer says state (data, empty, or not_stored when no copy of exactly this query is stored), cached, stale (the copy is older than the time a report is kept fresh), fetched_at and age_seconds. Needs the reports permission. Works while the server is read-only.' . self::STORED_TAIL,
				Schema::object( $window + $ga4, array( 'start', 'end' ) ),
				Permission::REPORTS
			),
		);

		// The tools of URL Inspection, the keyword watchlist and PageSpeed belong to this family too (one list, one handler, one facade).
		return array_merge( $tools, GoogleToolsSpec::tools() );
	}
}
