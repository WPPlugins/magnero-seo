<?php
/**
 * The tools of IndexNow.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\IndexNow\Limits;

/**
 * Definitions only (see Tool). IndexNow belongs to the connections, so every tool needs the connections permission, which only an administrator holds
 * and no role policy can delegate; the MCP server's own switches and the write switch come first, exactly as for every other tool. The family has its
 * own handler and its own service: it is not part of the Google family, whose services it never touches.
 *
 * What no tool does: take or return a key, a key reference, an address or the address of the key file (the file name is the key); take an option name,
 * a query or a URL; send anything on its own (the only requests the module ever makes are the one POST of a batch to the fixed IndexNow endpoint and one
 * GET of the site's own key file, and only the run and the explicit check make them); or claim that a page was crawled or indexed (a received answer
 * only says the service took the address). The pages a tool names are numbers, and each one is checked against the caller's own right to edit it and
 * judged by the shared indexing policy (public, indexable, canonical; no draft, private, noindex or redirected page). The key is made by the server and
 * is write-only: a tool can ask for a new one and never reads one.
 */
final class IndexNowSpec {

	/**
	 * The tools of IndexNow.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$perm     = Permission::CONNECTIONS;
		$revision = array( 'expected_revision' => Schema::counter( 'The revision indexnow-status returned for the configuration.' ) );
		$queue_at = array( 'expected_revision' => Schema::counter( 'The revision indexnow-status (or indexnow-queue) returned for the queue; for the history, the one indexnow-history returned.' ) );
		$pages    = Schema::array_of( Schema::id( 'The ID of a page.' ), Limits::MANUAL_IDS, 'The IDs of the pages; at most ' . Limits::MANUAL_IDS . ' at a time, each once.', 1, true );

		return array(
			new Tool( 'indexnow-status', Tool::FAMILY_INDEXNOW, Tool::MODE_READ, 'Read IndexNow', 'Reads the state of IndexNow: the two switches and the revision every change must carry, the state of the key (never the key, its reference or the address of the key file, whose name is the key), the home address check, the queue (waiting, free room, retry wait, stop reason, lifetime counters and its revision), the history summary, the schedule and every limit the code enforces. Sends nothing to any server. Administrators only.', Schema::object(), $perm ),
			new Tool(
				'indexnow-configure',
				Tool::FAMILY_INDEXNOW,
				Tool::MODE_WRITE,
				'Switch IndexNow on or off',
				'Switches IndexNow on or off and the automatic queueing of changed pages on or off (give at least one). Switching on needs a key and an https:// home address and queues nothing by itself; switching off stops the key file, the watching of saves and the schedule at once, and a run that is already sending sends nothing more once it sees the change. A request already in flight cannot be recalled, and neither can a notification that was already sent. Administrators only.',
				Schema::object(
					$revision + array(
						'enabled' => Schema::flag( 'True switches IndexNow on, false off.' ),
						'auto'    => Schema::flag( 'True queues a published page by itself when it changes in a way search engines can see; false only the pages you add by hand.' ),
					),
					array( 'expected_revision' )
				),
				$perm
			),
			new Tool( 'indexnow-key-generate', Tool::FAMILY_INDEXNOW, Tool::MODE_WRITE, 'Make the IndexNow key', 'Makes the first key (32 random hexadecimal characters) on the server and stores it encrypted; it is write-only and is never returned. The key file is served at the home address while IndexNow is on. It refuses while a key exists (use indexnow-key-rotate). Administrators only.', Schema::object( $revision, array( 'expected_revision' ) ), $perm, null, null, false, false ),
			new Tool( 'indexnow-key-rotate', Tool::FAMILY_INDEXNOW, Tool::MODE_WRITE, 'Replace the IndexNow key', 'Replaces the key: the old key file address stops being served at once, a batch that was taken under the old key can no longer be settled, and the pages stay queued. The new key is never returned. Needs confirm:true. Administrators only.', Schema::object( $revision + array( 'confirm' => Schema::confirm( 'Confirms that the key is replaced.' ) ), array( 'expected_revision', 'confirm' ) ), $perm, null, null, true, false ),
			new Tool( 'indexnow-key-discard', Tool::FAMILY_INDEXNOW, Tool::MODE_WRITE, 'Discard an unreadable IndexNow key', 'Deletes the stored key when it cannot be opened any more (the server key was lost or the data is damaged), forgets its reference and switches IndexNow off. It refuses a key that opens. Needs confirm:true. Administrators only.', Schema::object( $revision + array( 'confirm' => Schema::confirm( 'Confirms that the unreadable key is deleted.' ) ), array( 'expected_revision', 'confirm' ) ), $perm, null, null, true ),
			new Tool( 'indexnow-check-key', Tool::FAMILY_INDEXNOW, Tool::MODE_WRITE, 'Check the IndexNow key file', 'Makes one GET request to the key file of this site (its own host, exactly the key location, no redirect followed) and says whether it is reachable and holds exactly the key. It changes nothing. IndexNow must be on, because the file is only served then. Administrators only.', Schema::object(), $perm ),
			new Tool(
				'indexnow-enqueue',
				Tool::FAMILY_INDEXNOW,
				Tool::MODE_WRITE,
				'Queue pages for IndexNow',
				'Judges the named pages with the shared indexing policy (public, indexable, canonical address on this site, not redirected by a rule of the product) and queues the ones that may be announced; the answer counts how many were queued, already waiting, refused because the queue is full (20,000 pages, nothing waiting is ever dropped) and not eligible, with a fixed word for each reason. Each page must be one the caller may edit. With dry_run it only judges and counts. Sends nothing by itself: the schedule sends. Administrators only.',
				Schema::object(
					array(
						'post_ids' => $pages,
						'dry_run'  => Schema::dry_run(),
					),
					array( 'post_ids' )
				),
				$perm
			),
			new Tool(
				'indexnow-enqueue-scan',
				Tool::FAMILY_INDEXNOW,
				Tool::MODE_WRITE,
				'Queue the next step of the public pages',
				'Looks at one step (' . Limits::SCAN_STEP . ') of the published pages in the order of their IDs, after after_id, judges each one and queues the ones that may be announced. The answer gives next_after (0 when the walk is done): call again with it to continue. Nothing walks the site by itself. With dry_run it only judges and counts. Administrators only.',
				Schema::object(
					array(
						'after_id' => Schema::whole( 0, Schema::MAX_ID, 'The ID the step starts after; 0 (the default) for the beginning.' ),
						'dry_run'  => Schema::dry_run(),
					)
				),
				$perm
			),
			new Tool( 'indexnow-queue', Tool::FAMILY_INDEXNOW, Tool::MODE_READ, 'Read the IndexNow queue', 'Reads one page (' . Limits::PAGE_ROWS . ' rows) of the queue: the IDs of the pages that wait, oldest first, the total and the revision of the queue that a retry or a clear must carry. IDs only: no address, title or text. Administrators only.', Schema::object( array( 'page' => Schema::page( (int) ceil( Limits::MAX_PENDING / Limits::PAGE_ROWS ) ) ) ), $perm ),
			new Tool( 'indexnow-history', Tool::FAMILY_INDEXNOW, Tool::MODE_READ, 'Read the IndexNow history', 'Reads one page (' . Limits::PAGE_ROWS . ' rows, newest first) of the history of the last ' . Limits::HISTORY_ROWS . ' sends within ' . Limits::HISTORY_DAYS . ' days: the time, what it came to, the HTTP status, how many addresses, which try, a fixed word that says why and who started it. No key, no address, no answer of the service. A received answer only means the service took the addresses. Administrators only.', Schema::object( array( 'page' => Schema::page( (int) ceil( Limits::HISTORY_ROWS / Limits::PAGE_ROWS ) ) ) ), $perm ),
			new Tool( 'indexnow-process', Tool::FAMILY_INDEXNOW, Tool::MODE_WRITE, 'Send one IndexNow batch now', 'Runs the same bounded run the schedule makes: takes at most ' . Limits::TICK_URLS . ' waiting pages, judges them again, checks the key file, sends them in POSTs of at most 10,000 addresses to the fixed IndexNow endpoint and records the result. It respects a stop and a retry wait (indexnow-retry lifts them). At-least-once: a batch may be sent again after a crash. Administrators only.', Schema::object(), $perm, null, null, false, false ),
			new Tool( 'indexnow-retry', Tool::FAMILY_INDEXNOW, Tool::MODE_WRITE, 'Lift the IndexNow stop and retry', 'Lifts the stop and the retry wait of the queue and asks for a run soon. It must carry the revision of the queue it was based on. Administrators only.', Schema::object( $queue_at, array( 'expected_revision' ) ), $perm ),
			new Tool(
				'indexnow-clear',
				Tool::FAMILY_INDEXNOW,
				Tool::MODE_WRITE,
				'Empty the IndexNow queue or history',
				'Empties the queue (the waiting pages are not sent) or the history. It must carry the revision of what is emptied and needs confirm:true. Administrators only.',
				Schema::object(
					$queue_at + array(
						'what'    => Schema::choice( array( 'queue', 'history' ), 'What is emptied.' ),
						'confirm' => Schema::confirm( 'Confirms that it is emptied.' ),
					),
					array( 'what', 'expected_revision', 'confirm' )
				),
				$perm,
				null,
				null,
				true
			),
		);
	}
}
