<?php
/**
 * The tools of the redirect rules and the 404 log.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\NotFound\LogFilter;
use MagneroSEO\Domain\NotFound\MonitorSettings;
use MagneroSEO\Domain\Redirects\Auto\Settings as AutoSettings;
use MagneroSEO\Domain\Redirects\Export\ServerRules;
use MagneroSEO\Domain\Redirects\ListQuery;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Rule;
use MagneroSEO\Domain\Redirects\SearchText;

/**
 * Definitions only (see Tool). Every tool needs the redirects permission and delegates to the same management services as the admin screens; the
 * rule itself is judged by the redirect domain (MatchRule, Schedule), never by a second copy of its rules here. Every deletion asks for confirm:true.
 *
 * The lists take a search, filters and an order and answer with a keyset cursor (the rules) or a page number (the 404 log, which is bounded by its
 * capacity); neither counts a total it cannot afford, and the 404 log never turns its cumulative counters into a number per day. The server rule
 * export only returns text to read and paste: nothing is written to a server. The automatic redirects are off until their settings turn them on.
 */
final class RedirectSpec {

	/**
	 * The ordering words of the 404 log (the words of the log store).
	 */
	public const LOG_ORDERS = array( 'recent', 'hits', 'first' );

	/**
	 * The most rules or log rows one bulk call takes.
	 */
	public const BULK_MAX = 100;

	/**
	 * The tools of the redirect rules and the 404 log.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$perm = Permission::REDIRECTS;
		$id   = array( 'id' => Schema::id( 'The ID of the rule.' ) );
		$ids  = Schema::array_of( Schema::id(), self::BULK_MAX, 'Different IDs, at most 100.', 1, true );
		$rule = array( 'rule' => self::rule() );

		return array(
			new Tool(
				'redirects-list',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_READ,
				'List redirect rules',
				'Lists redirect rules, at most 100 a page, with no total. Without a filter or an order the rules come oldest first by ID: pass the next_after of the answer as after_id for the next page. With a search, a filter or an order the answer has next_cursor: pass it as after (with the same filters and order) for the next page. Filters work together; a search is a literal piece of the source or the target; hits are cumulative counters.',
				Schema::object(
					array(
						'after_id'        => Schema::whole( 0, Schema::MAX_ID, 'The ID of the last rule of the page before; 0 for the first page. Only for the plain list: with a search, a filter or an order use after.' ),
						'limit'           => Schema::whole( 1, 100, 'Rules a page; the default is 20.' ),
						'search'          => Schema::text( ListQuery::MAX_SEARCH_BYTES, 'A literal piece of the source or the target.' ),
						'status'          => Schema::numbers( Rule::STATUSES, 'Only the rules that answer with this HTTP status.' ),
						'match_type'      => Schema::choice( MatchRule::MATCH_TYPES, 'Only the rules of this match type.' ),
						'state'           => Schema::choice( ListQuery::STATES, 'Only the rules that are in this state now.' ),
						'usage'           => Schema::choice( ListQuery::USAGES, 'any (the default), never (not one hit counted) or hit (at least one).' ),
						'hit_within_days' => Schema::whole( 1, ListQuery::MAX_HIT_DAYS, 'Only the rules whose last hit is within this many days.' ),
						'order'           => Schema::choice( ListQuery::ORDERS, 'id_asc (the default), id_desc, hits (most first), last_hit (most recent first), created or updated (newest first).' ),
						'after'           => Schema::text( 64, 'The next_cursor of the page before, for the same filters and order.' ),
					)
				),
				$perm
			),
			new Tool( 'redirects-summary', Tool::FAMILY_REDIRECTS, Tool::MODE_READ, 'Count the redirect rules', 'Counts the rules: all of them, in force now, waiting for their start, past their end, switched off and never hit. Real counts at this moment (one pass over the table); hits are cumulative counters, never a rate.', Schema::object(), $perm ),
			new Tool(
				'redirects-export-server',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_READ,
				'Write the rules as Apache or nginx text',
				'Returns up to 1000 rules from the cursor as the text of a server configuration, to read and paste by hand: nothing is written to a server file. Only the rules a server can answer exactly as the plugin does are written (exact rules, plain paths, same-site targets, no schedule, no regular expression); every other rule is listed in skipped with its reason. Pass the next_after of the answer as after_id for the next part. The server counts no hits and does not apply the host list or the chain check of the plugin.',
				Schema::object(
					array(
						'format'   => Schema::choice( ServerRules::FORMATS, 'apache (mod_rewrite lines for the .htaccess of the WordPress directory) or nginx (location blocks).' ),
						'after_id' => Schema::whole( 0, Schema::MAX_ID, 'The next_after of the part before; 0 for the first part.' ),
					),
					array( 'format' )
				),
				$perm
			),
			new Tool( 'redirects-auto-get', Tool::FAMILY_REDIRECTS, Tool::MODE_READ, 'Read the automatic redirect settings', 'Reads whether the plugin makes redirects on its own when the public address of a post or a term changes (off by default), what it covers and the status it answers with, and whether the stored settings can be written.', Schema::object(), $perm ),
			new Tool(
				'redirects-auto-update',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_WRITE,
				'Change the automatic redirect settings',
				'Changes the fields given in "settings" and keeps the others; this is the opt-in that lets the plugin make, repoint and remove redirects when an address changes. Validated strictly and written against the stored value (a change made in between is reported as stale). With dry_run it only validates and previews the result.',
				Schema::object(
					array(
						'settings' => self::auto(),
						'dry_run'  => Schema::dry_run(),
					),
					array( 'settings' )
				),
				$perm
			),
			new Tool( 'redirects-get', Tool::FAMILY_REDIRECTS, Tool::MODE_READ, 'Read one redirect rule', 'Reads one rule with its state (active, scheduled, expired, disabled), hit count and fingerprint.', Schema::object( $id, array( 'id' ) ), $perm ),
			new Tool(
				'redirects-create',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_WRITE,
				'Create a redirect rule',
				'Creates one rule, judged by the redirect rule domain (paths, targets, regular expressions with a match limit, schedule). With dry_run it only validates. A rule whose target is its own source is refused. Repeating the call creates another rule.',
				Schema::object( $rule + array( 'dry_run' => Schema::dry_run() ), array( 'rule' ) ),
				$perm,
				null,
				null,
				false,
				false
			),
			new Tool(
				'redirects-update',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_WRITE,
				'Replace a redirect rule',
				'Replaces the whole rule (give every field you want to keep) and keeps its hit counters. With dry_run it only validates and shows the stored rule and its fingerprint. The fingerprint check detects a change before the write; it is not an atomic lock.',
				Schema::object(
					$id + $rule + array(
						'dry_run'              => Schema::dry_run(),
						'expected_fingerprint' => Schema::fingerprint(),
					),
					array( 'id', 'rule' )
				),
				$perm
			),
			new Tool( 'redirects-set-enabled', Tool::FAMILY_REDIRECTS, Tool::MODE_WRITE, 'Switch a redirect rule on or off', 'Switches one stored rule on or off and changes nothing else of it.', Schema::object( $id + array( 'enabled' => Schema::flag( 'True puts the rule in force, false switches it off.' ) ), array( 'id', 'enabled' ) ), $perm ),
			new Tool( 'redirects-delete', Tool::FAMILY_REDIRECTS, Tool::MODE_WRITE, 'Delete a redirect rule', 'Deletes one rule for good. Needs confirm:true.', Schema::object( $id + array( 'confirm' => Schema::confirm( 'Confirms that the rule is deleted for good.' ) ), array( 'id', 'confirm' ) ), $perm, null, null, true ),
			new Tool(
				'redirects-bulk',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_WRITE,
				'Delete, enable or disable several rules',
				'One operation on up to 100 different rules. A rule that fails does not stop the others; the answer says how many worked and which IDs did not. "delete" needs confirm:true. With dry_run it only checks the list.',
				Schema::object(
					array(
						'operation' => Schema::choice( array( 'delete', 'enable', 'disable' ), 'What to do with every rule of the list.' ),
						'ids'       => $ids,
						'dry_run'   => Schema::dry_run(),
						'confirm'   => Schema::flag( 'Must be true for the operation "delete".' ),
					),
					array( 'operation', 'ids' )
				),
				$perm,
				null,
				null,
				true
			),
			new Tool(
				'notfound-list',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_READ,
				'List the 404 log',
				'Lists the logged addresses that did not exist (path, hits, first and last seen), at most 100 a page. The hits of a row are cumulative since the address was first seen; no number per day is derived from them. The filters work together: a literal piece of the path, the smallest cumulative counter, and a window of the last time the address was seen (the age the retention uses). The log holds no query, address of a visitor, cookie, referrer or agent.',
				Schema::object(
					array(
						'page'             => Schema::page( 100 ),
						'per_page'         => Schema::whole( 1, 100, 'Rows a page; the default is 20.' ),
						'order'            => Schema::choice( self::LOG_ORDERS, 'recent (last seen), hits or first (first seen); the default is recent.' ),
						'search'           => Schema::text( SearchText::MAX_BYTES, 'A literal piece of the logged path.' ),
						'min_hits'         => Schema::whole( 1, LogFilter::MAX_MIN_HITS, 'Only the addresses whose cumulative counter is at least this.' ),
						'seen_within_days' => Schema::whole( 1, LogFilter::MAX_SEEN_DAYS, 'Only the addresses last seen within this many days.' ),
					)
				),
				$perm
			),
			new Tool( 'notfound-summary', Tool::FAMILY_REDIRECTS, Tool::MODE_READ, 'Count the 404 log', 'Counts the log: the rows, how many addresses were last seen within one, seven and thirty days, how many are past the retention (the next cleanup removes them), the first and the last time anything was seen, and the retention itself. These are addresses, not requests: a row has one cumulative counter and no number per day is derived from it.', Schema::object(), $perm ),
			new Tool(
				'notfound-ignore',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_WRITE,
				'Ignore a 404 address',
				'Adds the address of a log row, exactly, to the ignored addresses of the monitor settings (below the home path; never a prefix, so "/old" does not ignore "/older" or "/old/") and removes the row. The row is removed only after the settings are written; a full list, unreadable settings or a failed write leave it where it is. With dry_run it shows the address that would be ignored and changes nothing.',
				Schema::object(
					array(
						'id'      => Schema::id( 'The ID of the log row.' ),
						'dry_run' => Schema::dry_run(),
					),
					array( 'id' )
				),
				$perm,
				null,
				null,
				false,
				false
			),
			new Tool( 'notfound-unignore', Tool::FAMILY_REDIRECTS, Tool::MODE_WRITE, 'Stop ignoring a 404 address', 'Takes an address off the ignored addresses of the monitor settings, so that a 404 at it is logged again. The address is given exactly as notfound-settings-get lists it.', Schema::object( array( 'path' => Schema::text( MonitorSettings::IGNORE_PATH_MAX_BYTES, 'The ignored address, exactly as listed.', 1 ) ), array( 'path' ) ), $perm ),
			new Tool(
				'notfound-delete',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_WRITE,
				'Delete a 404 log row',
				'Deletes one row of the 404 log. Needs confirm:true.',
				Schema::object(
					array(
						'id'      => Schema::id( 'The ID of the log row.' ),
						'confirm' => Schema::confirm( 'Confirms that the row is deleted.' ),
					),
					array( 'id', 'confirm' )
				),
				$perm,
				null,
				null,
				true
			),
			new Tool(
				'notfound-delete-many',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_WRITE,
				'Delete several 404 log rows',
				'Deletes up to 100 different rows of the 404 log. A row that cannot be deleted does not stop the others. Needs confirm:true.',
				Schema::object(
					array(
						'ids'     => $ids,
						'confirm' => Schema::confirm( 'Confirms that the rows are deleted.' ),
					),
					array( 'ids', 'confirm' )
				),
				$perm,
				null,
				null,
				true
			),
			new Tool( 'notfound-clear', Tool::FAMILY_REDIRECTS, Tool::MODE_WRITE, 'Clear the 404 log', 'Removes every row of the 404 log. Needs confirm:true.', Schema::object( array( 'confirm' => Schema::confirm( 'Confirms that the whole log is cleared.' ) ), array( 'confirm' ) ), $perm, null, null, true ),
			new Tool(
				'notfound-convert',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_WRITE,
				'Turn a 404 into a redirect rule',
				'Makes an exact, enabled rule whose source is the logged path and removes the log row once the rule exists. The target is judged like any rule; a target that is the logged path itself is refused. With dry_run it only validates.',
				Schema::object(
					array(
						'id'         => Schema::id( 'The ID of the log row.' ),
						'target'     => Schema::text( Rule::MAX_LENGTH, 'The address to send visitors to; empty for a 410.' ),
						'status'     => Schema::numbers( Rule::STATUSES, 'The HTTP status of the answer.' ),
						'query_mode' => Schema::choice( MatchRule::QUERY_MODES, 'What to do with a query string; the default is ignore.' ),
						'dry_run'    => Schema::dry_run(),
					),
					array( 'id', 'status' )
				),
				$perm,
				null,
				null,
				false,
				false
			),
			new Tool( 'notfound-settings-get', Tool::FAMILY_REDIRECTS, Tool::MODE_READ, 'Read the 404 monitor settings', 'Reads the switch, the retention, the row limit and the exclusions of the 404 monitor, and whether its cleanup is scheduled.', Schema::object(), $perm ),
			new Tool(
				'notfound-settings-update',
				Tool::FAMILY_REDIRECTS,
				Tool::MODE_WRITE,
				'Change the 404 monitor settings',
				'Changes the fields given in "settings" and keeps the others. Validated strictly by the monitor settings schema. With dry_run it only validates and previews the result.',
				Schema::object(
					array(
						'settings' => self::monitor(),
						'dry_run'  => Schema::dry_run(),
					),
					array( 'settings' )
				),
				$perm
			),
		);
	}

	/**
	 * The "rule" object of the create and update tools.
	 *
	 * @return array<string, mixed>
	 */
	private static function rule(): array {
		$moment = array(
			'type'        => array( 'string', 'null' ),
			'pattern'     => '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$',
			'description' => 'UTC "Y-m-d H:i:s", or null for no bound.',
		);

		return Schema::object(
			array(
				'source'      => Schema::text( MatchRule::MAX_PATH_BYTES, 'The path (or pattern) to match, for example /old-page/.', 1 ),
				'target'      => Schema::text( Rule::MAX_LENGTH, 'A path starting with / or an absolute http(s) address; empty for a 410.' ),
				'status'      => Schema::numbers( Rule::STATUSES, 'The HTTP status of the answer.' ),
				'match_type'  => Schema::choice( MatchRule::MATCH_TYPES, 'How source is matched; the default is exact.' ),
				'query'       => Schema::text( MatchRule::MAX_QUERY_BYTES, 'A query string the request must carry.' ),
				'query_mode'  => Schema::choice( MatchRule::QUERY_MODES, 'What to do with a query string; the default is exact.' ),
				'ignore_case' => Schema::flag( 'Match without regard to case.' ),
				'enabled'     => Schema::flag( 'Whether the rule is in force; the default is true.' ),
				'starts_at'   => $moment,
				'ends_at'     => $moment,
			),
			array( 'source', 'status' ),
			'The rule.'
		);
	}

	/**
	 * The "settings" object of notfound-settings-update.
	 *
	 * @return array<string, mixed>
	 */
	private static function monitor(): array {
		return Schema::object(
			array(
				'enabled'            => Schema::flag( 'Whether the 404 monitor records.' ),
				'ttl_days'           => Schema::whole( MonitorSettings::TTL_DAYS_MIN, MonitorSettings::TTL_DAYS_MAX, 'Days a row is kept.' ),
				'max_rows'           => Schema::whole( MonitorSettings::MAX_ROWS_MIN, MonitorSettings::MAX_ROWS_MAX, 'The most rows the log holds.' ),
				'exclude_bots'       => Schema::flag( 'Skip known bots.' ),
				'exclude_extensions' => Schema::array_of( Schema::text( MonitorSettings::EXTENSION_MAX_BYTES, '', 1 ), MonitorSettings::EXTENSIONS_MAX, 'File extensions that are not logged.', 0, true ),
				'exclude_paths'      => Schema::array_of( Schema::text( MonitorSettings::PATH_MAX_BYTES, '', 1 ), MonitorSettings::PATHS_MAX, 'Path prefixes that are not logged.', 0, true ),
				'exclude_patterns'   => Schema::array_of( Schema::text( MonitorSettings::PATTERN_MAX_BYTES, '', 1 ), MonitorSettings::PATTERNS_MAX, 'Patterns of paths that are not logged.', 0, true ),
				'ignore_paths'       => Schema::array_of( Schema::text( MonitorSettings::IGNORE_PATH_MAX_BYTES, '', 1 ), MonitorSettings::IGNORE_MAX, 'Exact addresses (below the home path) that are not logged: the address itself, never a prefix.', 0, true ),
			),
			array(),
			'The monitor settings to change.'
		);
	}

	/**
	 * The "settings" object of redirects-auto-update.
	 *
	 * @return array<string, mixed>
	 */
	private static function auto(): array {
		return Schema::object(
			array(
				'enabled' => Schema::flag( 'Whether the plugin makes, repoints and removes redirects on its own when the public address of a post or a term changes. Off by default.' ),
				'posts'   => Schema::flag( 'Follow the address changes of public posts, pages and other public content types (while enabled).' ),
				'terms'   => Schema::flag( 'Follow the address changes of public terms, when both the old and the new address are known exactly (while enabled).' ),
				'status'  => Schema::numbers( AutoSettings::STATUSES, 'The HTTP status of the redirects it makes; the default is 301.' ),
			),
			array(),
			'The automatic redirect settings to change.'
		);
	}
}
