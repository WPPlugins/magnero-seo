<?php
/**
 * The tools of the diagnostics: the virtual robots.txt rules, the served-output checks, the live phase of the audit and the visible breadcrumb.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Analysis\Audit\AuditCatalog;
use MagneroSEO\Domain\Diagnostics\Limits;
use MagneroSEO\Domain\Diagnostics\Status;

/**
 * Definitions only (see Tool). Twenty fixed tools over the one management service of the diagnostics; a handler binds them by name (DiagnosticsHandler). Nothing in them takes an
 * option name, a hook, a query, a file or the address of a page to request: the pages that are requested are public posts of this site named by their IDs, at the address the
 * product advertises for them, and the only free address is the one of a robots.txt to PREVIEW as an import, which only an administrator may name and which is requested over the
 * pinned safe connection of the link checker (an explicit write call, never a read tool and never a dry run).
 *
 *  - Reads: diagnostics-status and diagnostics-findings (the REPORTS permission; the findings of an object only for a person who may edit it; example pages and the site level
 *    observations only for an administrator), diagnostics-rules-get and diagnostics-rules-preview (the SECURITY permission: the authored text, its revisions, and a preview that
 *    writes nothing), diagnostics-breadcrumb (the CONTENT permission and the right to edit the post: the trail the visible breadcrumb would print).
 *  - The site (the SECURITY permission, which only an administrator holds, and the right "manage_options"): diagnostics-configure (the module switch, the opt-in to requests, the
 *    gap), diagnostics-crumbs, diagnostics-rules-save, diagnostics-rules-restore and diagnostics-rules-import-apply (dry_run; the revision of the rules; the confirmation),
 *    diagnostics-rules-import-preview, diagnostics-check-robots, diagnostics-check-sitemaps, diagnostics-live-start, diagnostics-live-tick (these SEND: write calls with the
 *    confirmation), diagnostics-live-cancel, diagnostics-live-retry (a job of the live phase only), diagnostics-ignore-rule.
 *  - One page: diagnostics-check-page (the CONTENT permission and the right to edit that very post; it sends one request) and diagnostics-ignore-post.
 *
 * Every change that depends on what a person saw carries "expected_revision" (a stored document at another revision is refused as stale and nothing is written). dry_run only reads,
 * judges and previews, sends nothing and needs the read switch only. A tool that sends is a write: the server's write switch applies, and it needs the module AND the explicit
 * opt-in to requests (diagnostics-configure with http:true and the confirmation). No tool states that a page was crawled, indexed or will rank, and no tool returns a response
 * body, a header or a message of another server: only fixed words, numbers, cleaned values and the findings of the live rules.
 */
final class DiagnosticsSpec {

	/**
	 * The family of the tools, the word the Services of the server bind a handler to.
	 */
	public const FAMILY = 'diagnostics';

	/**
	 * The tools of the diagnostics.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$reports  = Permission::REPORTS;
		$content  = Permission::CONTENT;
		$site     = Permission::SECURITY;
		$config   = array( 'expected_revision' => Schema::counter( 'The revision diagnostics-status returned for the configuration.' ) );
		$rules_at = array( 'expected_revision' => Schema::counter( 'The revision diagnostics-rules-get returned for the rules.' ) );
		$post     = array( 'post_id' => Schema::id( 'The ID of a public post of this site that the caller may edit.' ) );
		$job      = array(
			'job_id' => array(
				'type'        => 'string',
				'pattern'     => '^[0-9a-f]{16}$',
				'description' => 'The ID of a job of the live phase, as diagnostics-status returned it.',
			),
		);
		$text     = array( 'text' => Schema::text( Limits::RULES_BYTES, 'The authored rules, plain text of at most ' . Limits::RULES_BYTES . ' bytes: User-agent, Allow, Disallow, Crawl-delay, Sitemap and comments only.' ) );
		$sends    = Schema::confirm( 'Confirms that requests may be sent to this site.' );
		$rule     = Schema::choice( AuditCatalog::ids_in_phase( AuditCatalog::PHASE_HTTP ), 'The live rule.' );

		return array(
			new Tool( 'diagnostics-status', self::FAMILY, Tool::MODE_READ, 'Read the diagnostics', 'Reads the state of the diagnostics: the switches and the revision a change must carry, whether this server can make a safe request (and what is missing when it cannot), the state of each of the seven live checks (fine, needs attention, inconclusive, unavailable and not run are kept apart, with the reason and the counts), the stored audit apart from the live one, the live job and its coverage, and every limit the code enforces. An administrator also gets the robots.txt section (the file WordPress would generate, a hint whether a physical file exists, what was served when it was last requested, the authored rules and their revisions, the preview of an import that waits) and the sitemap section. Sends nothing to any server and starts nothing.', Schema::object(), $reports ),
			new Tool(
				'diagnostics-findings',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the findings of the live phase',
				'Reads one page (' . Limits::PAGE_ROWS . ' rows) of the pages with findings of the live phase that the caller may see: for each page the findings (rule, status, a fixed code and a short cleaned observed value), when it was observed and whether a finding is ignored. A row is returned only when the caller may edit its page. Pages that were not observed (not public, no right, not managed) are never listed as fine. Observations of an earlier configuration are marked stale. Starts nothing.',
				Schema::object(
					array(
						'page'   => Schema::page( (int) ceil( Limits::RESULT_ROWS / Limits::PAGE_ROWS ) ),
						'rule'   => $rule,
						'status' => Schema::choice( array( Status::ATTENTION, Status::INCONCLUSIVE, Status::UNAVAILABLE ), 'Only the findings of this status.' ),
					)
				),
				$reports
			),
			new Tool( 'diagnostics-rules-get', self::FAMILY, Tool::MODE_READ, 'Read the virtual robots.txt rules', 'Reads the authored virtual robots.txt rules (the text, its digest and the revision a change must carry) and the kept earlier revisions (at most twenty: revision number, time, how it was made current, size). Administrators only. Sends nothing.', Schema::object(), $site ),
			new Tool(
				'diagnostics-rules-preview',
				self::FAMILY,
				Tool::MODE_READ,
				'Preview virtual robots.txt rules',
				'Judges an authored text with the strict grammar and shows what the robots.txt would be with it, without writing or sending anything: the issues (line and fixed code; the whole text is refused when there is any), the generated text, whether it keeps every crawler away from the site, and whether a noindex page of the stored audit would be kept away from crawlers by it (a conflict, none found among the examples, or unknown: these three are never mixed). Administrators only.',
				Schema::object( $text, array( 'text' ) ),
				$site
			),
			new Tool(
				'diagnostics-rules-save',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Save the virtual robots.txt rules',
				'Makes an authored text the current virtual rules, as a new revision (the one it replaces is kept; at most twenty are kept). It needs expected_revision (from diagnostics-rules-get) and confirm:true for a real call, writes only the option of the rules (never a file, an .htaccess or a physical robots.txt), adds nothing while the site is private, and never removes or weakens a line of WordPress or another plugin. The block is added only while the diagnostics module is on. With dry_run it only checks and previews. Administrators only.',
				Schema::object(
					$text + $rules_at + array(
						'dry_run' => Schema::dry_run(),
						'confirm' => Schema::confirm( 'Confirms that the text replaces the current rules (not needed with dry_run).' ),
					),
					array( 'text', 'expected_revision' )
				),
				$site
			),
			new Tool(
				'diagnostics-rules-restore',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Restore an earlier revision of the virtual rules',
				'Makes the text of a kept earlier revision current again, as a NEW revision (the counter never goes back). It needs expected_revision (the revision the caller read, not the one it restores) and confirm:true for a real call. With dry_run it only checks and previews. Administrators only.',
				Schema::object(
					$rules_at + array(
						'revision_id' => Schema::whole( 1, 2147483647, 'The revision number of a kept earlier state, as diagnostics-rules-get listed it.' ),
						'dry_run'     => Schema::dry_run(),
						'confirm'     => Schema::confirm( 'Confirms that the earlier text becomes current (not needed with dry_run).' ),
					),
					array( 'revision_id', 'expected_revision' )
				),
				$site
			),
			new Tool(
				'diagnostics-rules-import-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Fetch a robots.txt as a preview for an import',
				'Fetches the robots.txt at an address an administrator names, as a PREVIEW only: it never writes the rules. It SENDS one request (plus at most five redirects, each judged again) over the pinned safe connection of the link checker: http or https on the standard port only, every address of the name judged (a private, local or reserved one refuses the whole name), the certificate verified, no proxy, no cookie, no credential, at most 512 KiB decompressed; the text must pass the whole grammar and 64 KiB or it is refused whole. It needs the module and the opt-in to requests, and confirm:true. The preview is kept for fifteen minutes under its digest, for the caller only. Administrators only.',
				Schema::object(
					array(
						'url'     => Schema::text( Limits::URL_BYTES, 'The address of the robots.txt to read.', 1 ),
						'confirm' => $sends,
					),
					array( 'url', 'confirm' )
				),
				$site,
				null,
				null,
				false,
				false
			),
			new Tool(
				'diagnostics-rules-import-apply',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Apply a previewed import of robots.txt rules',
				'Makes the previewed import the current virtual rules, as a new revision. It needs the digest the preview returned (valid for fifteen minutes, for the same person), expected_revision and confirm:true for a real call, asks the rights again and fetches nothing. With dry_run it only checks. Administrators only.',
				Schema::object(
					$rules_at + array(
						'digest'  => array(
							'type'        => 'string',
							'pattern'     => '^[0-9a-f]{64}$',
							'description' => 'The digest diagnostics-rules-import-preview returned.',
						),
						'dry_run' => Schema::dry_run(),
						'confirm' => Schema::confirm( 'Confirms that the previewed text replaces the current rules (not needed with dry_run).' ),
					),
					array( 'digest', 'expected_revision' )
				),
				$site
			),
			new Tool(
				'diagnostics-configure',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Switch the diagnostics on or off',
				'Switches the diagnostics module on or off, gives or withdraws the explicit opt-in to requests (off by default; giving it needs confirm:true and is refused where this server cannot make a pinned request) and sets the seconds between two request starts to one site (' . Limits::GAP_MIN . ' to ' . Limits::GAP_MAX . ', default ' . Limits::GAP_DEFAULT . '); give at least one. It starts nothing: a request is made only by an explicit check or a live run. Switching either off ends a run in progress (its observations stay as history). Administrators only.',
				Schema::object(
					$config + array(
						'enabled' => Schema::flag( 'True switches the module on, false off.' ),
						'http'    => Schema::flag( 'True allows this site to request its own pages (needs confirm), false withdraws it.' ),
						'gap'     => Schema::whole( Limits::GAP_MIN, Limits::GAP_MAX, 'Seconds between two request starts to one site.' ),
						'confirm' => $sends,
					),
					array( 'expected_revision' )
				),
				$site
			),
			new Tool(
				'diagnostics-crumbs',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the visible breadcrumb',
				'Switches the visible breadcrumb (the shortcode [magnero_breadcrumbs], the block and the PHP filter magnero_seo_breadcrumbs_html, one service) on or off and sets the label of the home item and the separator (plain text without brackets or markup). It is off by default and never inserted into a theme. Administrators only.',
				Schema::object(
					$config + array(
						'on'        => Schema::flag( 'True switches the breadcrumb on.' ),
						'home'      => Schema::text( Limits::LABEL_CHARS, 'The label of the home item; empty for the default word.' ),
						'separator' => Schema::text( Limits::SEPARATOR_CHARS, 'The separator, plain text.' ),
					),
					array( 'on', 'expected_revision' )
				),
				$site
			),
			new Tool( 'diagnostics-check-robots', self::FAMILY, Tool::MODE_WRITE, 'Request the served robots.txt', 'Requests the robots.txt that the site really serves at the ROOT of its home address (never a sub folder, never the address of WordPress) and judges it: the status, the content type, whether it is a text file, every Sitemap line, whether it keeps crawlers away from the whole site, and whether the lines and the block the product expects are in it. It SENDS one request (plus at most five redirects on the same site, each judged again) over the pinned safe connection, needs the module, the opt-in and confirm:true, and says who served the file never: only what was served. Administrators only.', Schema::object( array( 'confirm' => $sends ), array( 'confirm' ) ), $site, null, null, false, false ),
			new Tool( 'diagnostics-check-sitemaps', self::FAMILY, Tool::MODE_WRITE, 'Request the served sitemap indexes', 'Requests the index of each sitemap the product is expected to serve (the general one, the news one, the video one; a map that is off is not requested) and judges the status, the content type and the XML. It never scans the child files (the live run does). It SENDS up to three requests over the pinned safe connection, needs the module, the opt-in and confirm:true. Administrators only.', Schema::object( array( 'confirm' => $sends ), array( 'confirm' ) ), $site, null, null, false, false ),
			new Tool(
				'diagnostics-check-page',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Request one public page and compare it',
				'Requests ONE public post of this site at the address the product advertises for it (a published, password-free post of a type the product manages; never an address the caller chooses) and compares what it served with what the product decided: the status, the redirects, the canonical link, the title, the robots meta tag and X-Robots-Tag, the structured data, insecure resources of an https page, and (when a live run scanned the sitemap) whether it is in the sitemap. It SENDS one request (plus at most five redirects on the same site) over the pinned safe connection, needs the module, the opt-in and confirm:true, and the right to edit the post. A page that cannot be read completely is inconclusive, never fine.',
				Schema::object( $post + array( 'confirm' => $sends ), array( 'post_id', 'confirm' ) ),
				$content,
				null,
				Tool::OBJECT_POST,
				false,
				false
			),
			new Tool( 'diagnostics-live-start', self::FAMILY, Tool::MODE_WRITE, 'Queue a live run of the audit', 'Queues the live phase of the site audit: a job of the shared queue that observes the robots.txt, the sitemap and every public page of the site, a bounded tick at a time (25 pages planned, at most five requests and twenty seconds, one request start every two seconds to the site, one network worker). It sends nothing by itself: the schedule, or diagnostics-live-tick, sends. It needs the module, the opt-in and confirm:true. Administrators only.', Schema::object( array( 'confirm' => $sends ), array( 'confirm' ) ), $site, null, null, false, false ),
			new Tool( 'diagnostics-live-tick', self::FAMILY, Tool::MODE_WRITE, 'Run one tick of the live run now', 'Runs the same bounded tick the schedule makes for the live run: at most five requests and twenty seconds. For a site where WP-Cron does not run by itself. It needs a queued or running live job, the module, the opt-in and confirm:true; every request is gated again (the person still holds the site permission and may edit the page, the page is still public, the module and the opt-in are still on, the host has waited its gap). At-least-once: a request that was in flight when a run is cancelled is not undone. Administrators only.', Schema::object( array( 'confirm' => $sends ), array( 'confirm' ) ), $site, null, null, false, false ),
			new Tool( 'diagnostics-live-cancel', self::FAMILY, Tool::MODE_WRITE, 'Cancel a live run', 'Cancels a job of the live phase (a queued one at once, a running one after the batch in flight). A job of any other type is not found here. Administrators only.', Schema::object( $job, array( 'job_id' ) ), $site ),
			new Tool( 'diagnostics-live-retry', self::FAMILY, Tool::MODE_WRITE, 'Retry a failed live run', 'Queues a failed job of the live phase again from its checkpoint, at most five times. A job of any other type is not found here. Administrators only.', Schema::object( $job, array( 'job_id' ) ), $site, null, null, false, false ),
			new Tool(
				'diagnostics-ignore-rule',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Ignore or restore a live check as a whole',
				'Ignores a live rule for the whole site (its findings leave the counts of the next run; nothing is deleted), or restores it. It is the same ignore list of the audit that the stored rules use. Administrators only.',
				Schema::object(
					array(
						'rule'    => $rule,
						'restore' => Schema::flag( 'True restores the rule (stops ignoring it).' ),
					),
					array( 'rule' )
				),
				$site
			),
			new Tool(
				'diagnostics-ignore-post',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Ignore or restore a live finding of one page',
				'Ignores one live rule on one page (the right to edit the page is needed), or restores it. The ignore list holds at most 200 such pairs.',
				Schema::object(
					$post + array(
						'rule'    => $rule,
						'restore' => Schema::flag( 'True restores the finding (stops ignoring it).' ),
					),
					array( 'post_id', 'rule' )
				),
				$content,
				null,
				Tool::OBJECT_POST
			),
			new Tool( 'diagnostics-breadcrumb', self::FAMILY, Tool::MODE_READ, 'Read the breadcrumb trail of a post', 'Reads the trail the visible breadcrumb would print for one post: the items (name and address, the last one with no address), or none when the page has no trail (a page that chose no breadcrumb, the home page, content that is not public, a hierarchy the builder refuses). It is built from the same hierarchy as the structured data and makes no request. Needs the right to edit the post.', Schema::object( $post, array( 'post_id' ) ), $content, null, Tool::OBJECT_POST ),
		);
	}
}
