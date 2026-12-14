<?php
/**
 * The tools of the link checker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Crawler\Limits;
use MagneroSEO\Domain\Crawler\Reason;

/**
 * Definitions only (see Tool). Thirteen fixed tools over the one management service of the link checker; a handler binds them by name (CrawlerHandler).
 * Nothing in them takes an address to fetch, an option name, a hook, a query, a file or a number that selects stored data: a tool names source posts by
 * their IDs and results by the identifier a listing returned, and every list and every text has a bound. A tool can NEVER make the site request an
 * address a client chose: the only addresses the checker asks about are the links already in the content of the source posts, queued by an explicit call,
 * and sent only by the schedule or "crawler-process", each after the gates of the worker (the person's rights again, the rate of the host, the robots file,
 * the safe transport).
 *
 *  - Reads: crawler-status (the REPORTS permission), crawler-results (the REPORTS permission; each row is returned only when the caller may edit its source
 *    post: a row of another person's post is not shown and not counted).
 *  - Posts and results (the CONTENT permission, and the right to edit the source post of EVERY post or result named, asked per identifier): crawler-start-posts
 *    (dry_run), crawler-recheck (dry_run), crawler-ignore, crawler-unignore.
 *  - The whole site (the SECURITY permission, which only an administrator holds): crawler-configure, crawler-scan-step (dry_run; also needs CONTENT and the
 *    right on each post it queues), crawler-process (sends: a bounded run), crawler-cancel, crawler-resume, crawler-clear (destructive, confirm required).
 *  - A redirect rule from a broken internal link (the REDIRECTS permission, CONTENT and the right on the source post): crawler-redirect-create (dry_run;
 *    confirm required for a real call). It writes only through the redirect management and its validation.
 *
 * Every change that depends on what a person saw carries "expected_revision" (a stored document at another revision is refused as stale and nothing is
 * written). dry_run only reads, judges and counts, sends nothing and needs the read switch only. A tool that sends (crawler-process) is a write: the server's
 * write switch applies. No tool states that a page was crawled, indexed or will rank, and no tool returns a response body, a header or a message of another
 * server: only fixed words, numbers and the addresses that were already in the content of the site.
 */
final class CrawlerSpec {

	/**
	 * The family of the tools, the word the Services of the server bind a handler to. The tools are listed under it by name ("crawler-..."); the family
	 * constant of Tool is added by the owner of the catalog.
	 */
	public const FAMILY = 'crawler';

	/**
	 * The tools of the link checker.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$reports   = Permission::REPORTS;
		$content   = Permission::CONTENT;
		$site      = Permission::SECURITY;
		$redirect  = Permission::REDIRECTS;
		$config    = array( 'expected_revision' => Schema::counter( 'The revision crawler-status returned for the configuration.' ) );
		$queue_at  = array( 'expected_revision' => Schema::counter( 'The revision crawler-status returned for the queue.' ) );
		$result_at = array( 'expected_revision' => Schema::counter( 'The revision crawler-results returned for the results.' ) );
		$posts     = Schema::array_of( Schema::id( 'The ID of a source post.' ), Limits::MANUAL_POSTS, 'The IDs of the source posts; at most ' . Limits::MANUAL_POSTS . ' at a time, each once.', 1, true );
		$ids       = Schema::array_of( self::result_id(), Limits::BULK_IDS, 'The identifiers of results, as crawler-results returned them; at most ' . Limits::BULK_IDS . ' at a time, each once.', 1, true );

		return array(
			new Tool( 'crawler-status', self::FAMILY, Tool::MODE_READ, 'Read the link checker', 'Reads the state of the link checker: the switch and the revision a change must carry, whether this server can make a safe request (and what is missing when it cannot), the schedule, the counts of results by category (only of the sources the caller may edit) and every limit the code enforces. An administrator also gets the queue (waiting, free room, a run in progress, the stop reason, the time the next candidate is due, lifetime counters, the summary of the last intake), the history, the robots library and the hosts that are rate limited. Sends nothing to any server and starts nothing.', Schema::object(), $reports ),
			new Tool(
				'crawler-results',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the link results',
				'Reads one page (' . Limits::PAGE_ROWS . ' rows, newest check first) of the results the caller may see: for each link the source post, the address (the fragment is shown, it is never sent), the category (broken, unavailable, restricted, throttled, not_checked, redirect, ok) with its fixed reason and the HTTP status that decided it, the time it was checked, the redirect chain and its final address, whether it is ignored, whether a redirect rule was made from it, whether a recheck waits and when it is due. Only a 404 or 410 is "broken"; a timeout, a server error, a refusal by robots.txt or an unsafe address is never called broken. A row is returned only when the caller may edit its source post. Starts nothing.',
				Schema::object(
					array(
						'page'     => Schema::page( (int) ceil( Limits::RESULT_ROWS / Limits::PAGE_ROWS ) ),
						'view'     => Schema::choice( array( 'open', 'ignored', 'all' ), 'Which rows: open (not ignored, the default), ignored or all.' ),
						'category' => Schema::choice( Reason::CATEGORIES, 'Only this category.' ),
						'post_id'  => Schema::id( 'Only the results of this source post.' ),
					)
				),
				$reports
			),
			new Tool(
				'crawler-configure',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Switch the link checker on or off',
				'Switches the link checker on or off and sets the seconds between two requests to one host (' . Limits::GAP_MIN . ' to ' . Limits::GAP_MAX . ', default ' . Limits::GAP_DEFAULT . '); give at least one. Switching on is refused where this server cannot make a safe request, and it starts nothing by itself: a check starts only when somebody queues links. Switching off clears only the scheduled event and stops every run at once; the queue, the results and the robots library are kept. Administrators only.',
				Schema::object(
					$config + array(
						'enabled' => Schema::flag( 'True switches the link checker on, false off.' ),
						'gap'     => Schema::whole( Limits::GAP_MIN, Limits::GAP_MAX, 'Seconds between two requests to one host.' ),
					),
					array( 'expected_revision' )
				),
				$site
			),
			new Tool(
				'crawler-start-posts',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Queue the links of posts for checking',
				'Reads the stored content of the named published, password-free posts and queues their external and internal web links for checking (at most ' . Limits::LINKS_PER_POST . ' per post, content up to ' . Limits::SOURCE_BYTES . ' bytes; larger or more is refused or reported as partial, never presented as complete). Links that are not web links (mailto, tel, javascript, data, fragments), local-only hosts, private IP addresses and addresses with a secret-like query word are refused and counted. Each post must be one the caller may edit. Sends nothing by itself: the schedule (or crawler-process) sends. With dry_run it only reads and counts. Needs the link checker to be on.',
				Schema::object(
					array(
						'post_ids' => $posts,
						'dry_run'  => Schema::dry_run(),
					),
					array( 'post_ids' )
				),
				$content
			),
			new Tool(
				'crawler-scan-step',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Queue the links of the next step of the site',
				'Looks at one step (' . Limits::SCAN_STEP . ') of the published posts in the order of their IDs, after after_id, and queues the links of the ones the caller may edit, with the same rules as crawler-start-posts. The answer gives next_after (0 when the walk is done): call again with it to continue. Nothing walks the site by itself. With dry_run it only reads and counts. Administrators only; needs the link checker to be on.',
				Schema::object(
					array(
						'after_id' => Schema::whole( 0, Schema::MAX_ID, 'The ID the step starts after; 0 (the default) for the beginning.' ),
						'dry_run'  => Schema::dry_run(),
					)
				),
				$site
			),
			new Tool( 'crawler-process', self::FAMILY, Tool::MODE_WRITE, 'Run the link checker once now', 'Runs the same bounded run the schedule makes: at most ' . Limits::TICK_REQUESTS . ' requests and ' . Limits::TICK_SECONDS . ' seconds. Every request is gated first (the owner of the candidate still may work on its source, the module is still on, the run still owns the queue, the robots file allows it, the host has waited its gap) and goes over a connection pinned to an address that was judged public, with the certificate verified. It respects a stop and a host\'s wait; it does not lift them. At-least-once: a request that was in flight when a run is cancelled or a lease ends is not undone and its answer is not recorded. Administrators only.', Schema::object(), $site, null, null, false, false ),
			new Tool( 'crawler-cancel', self::FAMILY, Tool::MODE_WRITE, 'Stop the link checker', 'Stops the link checker: a run that is working loses the queue at once and sends nothing more (a request that is in flight is not undone), the waiting candidates stay and no event is scheduled until crawler-resume. It must carry the revision of the queue it was based on. Administrators only.', Schema::object( $queue_at, array( 'expected_revision' ) ), $site ),
			new Tool( 'crawler-resume', self::FAMILY, Tool::MODE_WRITE, 'Lift the stop of the link checker', 'Lifts the stop (a cancel, or a stop the checker made itself) and asks for a run soon when candidates wait. It must carry the revision of the queue it was based on. Administrators only.', Schema::object( $queue_at, array( 'expected_revision' ) ), $site ),
			new Tool(
				'crawler-ignore',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Ignore link results',
				'Marks results as ignored (they leave the open list; nothing is deleted). Each result is judged on its own: the caller needs the right to edit its source post, and a result of another post is not changed (it is counted as refused, like one that does not exist). It must carry the revision of the results it was based on.',
				Schema::object( $result_at + array( 'ids' => $ids ), array( 'ids', 'expected_revision' ) ),
				$content
			),
			new Tool(
				'crawler-unignore',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Stop ignoring link results',
				'Marks results as not ignored again. Judged per result like crawler-ignore.',
				Schema::object( $result_at + array( 'ids' => $ids ), array( 'ids', 'expected_revision' ) ),
				$content
			),
			new Tool(
				'crawler-recheck',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Check link results again',
				'Queues the named results to be checked again, each read again from its source: a link that is no longer in the source, or a source that is gone, is refused as outdated. A recheck sends nothing itself and does not skip any gate: it waits in the queue like any other candidate, behind the host\'s rate and the robots file, and the answer of a recent check of the same address is not reused for it. Each result is judged on its own (the right to edit its source post). With dry_run it only reads and counts. Needs the link checker to be on.',
				Schema::object(
					array(
						'ids'     => $ids,
						'dry_run' => Schema::dry_run(),
					),
					array( 'ids' )
				),
				$content
			),
			new Tool(
				'crawler-clear',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Empty the queue, the results or the robots library',
				'Empties the queue (waiting candidates are not checked; a run that works on them loses the queue and the stop is lifted), the results (the whole history, ignored rows included) or the robots library. It must carry the revision of what is emptied and needs confirm:true. Administrators only.',
				Schema::object(
					$queue_at + array(
						'what'    => Schema::choice( array( 'queue', 'results', 'robots' ), 'What is emptied.' ),
						'confirm' => Schema::confirm( 'Confirms that it is emptied.' ),
					),
					array( 'what', 'expected_revision', 'confirm' )
				),
				$site,
				null,
				null,
				true
			),
			new Tool(
				'crawler-redirect-create',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Create a redirect from a broken link of this site',
				'Creates a redirect rule for a result that is a broken (404 or 410) link to an address ON THIS SITE: the source of the rule is derived on the server from the stored result (the path and the query of the broken address, matched exactly), never taken from the call; a broken link to another site is refused. The link must still be in its source and the source must be unchanged since the check (otherwise the result is refused as outdated). The rule goes through the redirect management and its own validation (the target, the status, a rule that redirects to itself), and the redirects module must be running. Needs the right to edit the source post and the redirects permission. With dry_run it builds and validates the rule and writes nothing; a real call needs confirm:true. The target is only text for the rule: it is never fetched.',
				Schema::object(
					array(
						'result_id' => self::result_id(),
						'target'    => Schema::text( Limits::URL_BYTES, 'The target of the rule: a root-relative path ("/new-page/") or an absolute http(s) address; empty only for a 410.' ),
						'status'    => Schema::numbers( array( 301, 302, 307, 308, 410 ), 'The status of the rule.' ),
						'dry_run'   => Schema::dry_run(),
						'confirm'   => Schema::confirm( 'Confirms that the rule is created (not needed with dry_run).' ),
					),
					array( 'result_id', 'target', 'status' )
				),
				$redirect
			),
		);
	}

	/**
	 * The identifier of a result: the post ID, a dot and the 16 hexadecimal characters of the address key, as crawler-results returns it.
	 *
	 * @return array<string, mixed>
	 */
	private static function result_id(): array {
		return array(
			'type'        => 'string',
			'pattern'     => '^[1-9][0-9]{0,14}\.[0-9a-f]{16}$',
			'description' => 'The identifier of a result, as crawler-results returned it.',
		);
	}
}
