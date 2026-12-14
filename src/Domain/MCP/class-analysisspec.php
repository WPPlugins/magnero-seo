<?php
/**
 * The tools of the content analysis, the link and image scan, the site audit and the job queue.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Analysis\Audit\AuditCatalog;
use MagneroSEO\Domain\Analysis\Keyphrase;
use MagneroSEO\Domain\Analysis\Policy\EffectivePolicy;
use MagneroSEO\Domain\Analysis\Policy\PolicyDocument;

/**
 * Definitions only (see Tool). Reads need the reports permission, and for one post also the right to edit that post. Work on one post needs the
 * content permission and the same object right. Work on the whole site (the jobs, an audit rule ignored for everybody, the analysis policy) is not delegable: it needs the
 * security permission, which only administrators hold. Every change goes through the protected actions of the analysis factory, which ask the same
 * questions again before any service runs; nothing here reaches a service, a cron callback or an option directly.
 *
 * The analysis policy (ANA-04) has two tools: one that reads it (with the revision a change must name) and one that changes it (with a dry run, and refused as stale over another
 * revision). The list of other pages that share a keyphrase (ANA-08) is a read of its own, made for the caller each time and never stored.
 */
final class AnalysisSpec {

	/**
	 * The job types of the queue.
	 */
	public const JOB_TYPES = array( 'content-analysis', 'link-scan', 'site-audit' );

	/**
	 * The tools of the analysis family.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$post = array( 'post_id' => Schema::id( 'The ID of the post, page or other supported content.' ) );
		$job  = array(
			'job_id' => array(
				'type'        => 'string',
				'pattern'     => '^[0-9a-f]{16}$',
				'description' => 'The ID of the job, from jobs-status.',
			),
		);
		$rule = array( 'rule' => Schema::choice( AuditCatalog::ids(), 'The audit rule.' ) );
		$work = Permission::SECURITY;

		return array_merge( self::analysis_tools( $post, $job, $rule, $work ), self::policy_tools( $post, $work ), self::link_edit_tools() );
	}

	/**
	 * The tools of the analysis policy (ANA-04) and of the keyphrase reuse list (ANA-08).
	 *
	 * @param array<string, array<string, mixed>> $post The "post_id" field.
	 * @param string                              $work The permission of site-wide work.
	 * @return list<Tool>
	 */
	private static function policy_tools( array $post, string $work ): array {
		$rule = Schema::object(
			array(
				'rule'    => Schema::choice( PolicyDocument::configurable(), 'The check. The notes (readability_scope, reuse_scope) and the keyphrase hint have no score and cannot be changed.' ),
				'enabled' => Schema::flag( 'Whether the check counts; a switched-off check is not run and is not in the score.' ),
				'weight'  => Schema::whole( 0, 100, 'The weight of the check in the score, 0 to 100.' ),
			),
			array( 'rule' )
		);

		return array(
			new Tool( 'analysis-policy-get', Tool::FAMILY_ANALYSIS, Tool::MODE_READ, 'Read the analysis policy', 'Reads the analysis policy: its state, its revision (which analysis-policy-save must name), the way the text of a post is read (rendered or the saved text), whether a save asks for a new analysis in the background, and every check with its switch, its weight and its default weight. Nothing of any post is in it and nothing is analysed by this call.', Schema::object(), Permission::REPORTS ),
			new Tool(
				'analysis-policy-save',
				Tool::FAMILY_ANALYSIS,
				Tool::MODE_WRITE,
				'Change the analysis policy',
				'Changes which checks count, their weights, the way the text of a post is read and whether a save asks for a new analysis. expected_revision is required: a change over another revision is refused as stale, and the whole bundle is checked before anything is written. reset starts from the defaults and only then applies the rules, render_mode and auto that are given. Nothing is recomputed: results made under another policy are reported as such until each post is analysed again. With dry_run nothing is written and the answer says what would change. Administrators only.',
				Schema::object(
					array(
						'rules'             => Schema::array_of( $rule, 40, 'The checks to change; the others keep their settings. Each needs enabled, weight or both.' ),
						'reset'             => Schema::flag( 'Start from the default policy; the stored overrides are dropped.' ),
						'render_mode'       => Schema::choice( EffectivePolicy::RENDER_MODES, 'rendered: blocks, shortcodes and page builders are rendered as for a visitor; stored: the saved text only, shortcodes removed.' ),
						'auto'              => Schema::flag( 'Whether a save of a post asks for a new analysis in the background, for the person who saved it and only while that person may still work on the post. Off by default and after reset.' ),
						'expected_revision' => Schema::counter( 'The revision analysis-policy-get returned (0 when no policy is stored); a change over another revision is refused as stale.' ),
						'dry_run'           => Schema::dry_run(),
					),
					array( 'expected_revision' )
				),
				$work,
				null,
				null,
				false,
				true
			),
			new Tool( 'analysis-reuse', Tool::FAMILY_ANALYSIS, Tool::MODE_READ, 'List the pages that share the focus keyphrase of a post', 'Lists the other pages that use the focus keyphrase of one post, as the caller may see them: public pages, and drafts, pending, private and scheduled pages only where the caller may edit them. It is made for the caller on every call and nothing of it is stored; "complete" is false when the look-up stopped before it had looked at every page (then the list is what was found, never a statement that no other page uses the keyphrase). Needs the reports permission and the right to edit that post.', Schema::object( $post, array( 'post_id' ) ), Permission::REPORTS, null, Tool::OBJECT_POST ),
		);
	}

	/**
	 * The tools that were here first: analysis, links and images, the audit and the queue.
	 *
	 * @param array<string, array<string, mixed>> $post The "post_id" field.
	 * @param array<string, array<string, mixed>> $job  The "job_id" field.
	 * @param array<string, array<string, mixed>> $rule The "rule" field.
	 * @param string                              $work The permission of site-wide work.
	 * @return list<Tool>
	 */
	private static function analysis_tools( array $post, array $job, array $rule, string $work ): array {
		return array(
			new Tool( 'analysis-get', Tool::FAMILY_ANALYSIS, Tool::MODE_READ, 'Read the content analysis of a post', 'Reads the stored analysis of one post: score (null with the label "unavailable" when no check counts, never 0), label, the findings (rule, status, weight, evidence), where its text came from and how complete that text is (adapter, coverage and the reason when partial, and dependencies_changed: whether the theme, a plugin, WordPress or a shared item such as a reusable block, template part, builder template or global widget, or the definition of a field changed since the text was rendered; the values of fields and options are not watched), the digest and revision of the policy it was made under (and whether that is the policy in force now), the checks the policy had switched off, the focus keyphrases and the cornerstone mark. The stored result holds the number of other public pages that use the focus keyphrase, never which; "analysis-reuse" lists them for the caller. Nothing is analysed by this call; "analysis-run" does that. Needs the reports permission and the right to edit that post.', Schema::object( $post, array( 'post_id' ) ), Permission::REPORTS, null, Tool::OBJECT_POST ),
			new Tool( 'links-get', Tool::FAMILY_ANALYSIS, Tool::MODE_READ, 'Read the links and images of a post', 'Reads the stored link and image scan of one post: counters, the outgoing links, who links to it and the images with an alt text problem. Nothing is scanned by this call. Needs the reports permission and the right to edit that post.', Schema::object( $post, array( 'post_id' ) ), Permission::REPORTS, null, Tool::OBJECT_POST ),
			new Tool(
				'links-suggestions',
				Tool::FAMILY_ANALYSIS,
				Tool::MODE_READ,
				'Suggest internal links for a post',
				'Lists posts this post could link to, best first, from a bounded set of recent public posts ranked by shared words. Needs the reports permission and the right to edit that post.',
				Schema::object( $post + array( 'limit' => Schema::whole( 1, 10, 'Suggestions; the default is 5.' ) ), array( 'post_id' ) ),
				Permission::REPORTS,
				null,
				Tool::OBJECT_POST
			),
			new Tool( 'audit-post-get', Tool::FAMILY_ANALYSIS, Tool::MODE_READ, 'Read the audit findings of a post', 'Reads the rules of the site audit that the stored audit of one post found (rule ids with their severity). Needs the reports permission and the right to edit that post.', Schema::object( $post, array( 'post_id' ) ), Permission::REPORTS, null, Tool::OBJECT_POST ),
			new Tool( 'audit-get', Tool::FAMILY_ANALYSIS, Tool::MODE_READ, 'Read the site audit', 'Reads the last site audit: the findings by rule with counts and a few sample posts, the run history and the rules that are ignored. The checks that need live HTTP requests are listed as not run, never invented.', Schema::object(), Permission::REPORTS ),
			new Tool( 'jobs-status', Tool::FAMILY_ANALYSIS, Tool::MODE_READ, 'Read the job queue', 'Reads the state of the job queue: for each job type the latest job (status, progress, counters, error code, times) and a short history. No job is started and no work is run by this call.', Schema::object(), Permission::REPORTS ),
			new Tool( 'analysis-run', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Analyse a post now', 'Analyses one post again, even when nothing changed, and stores the result with the post. Needs the content permission and the right to edit that post.', Schema::object( $post, array( 'post_id' ) ), Permission::CONTENT, null, Tool::OBJECT_POST ),
			new Tool( 'links-scan-post', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Scan the links of a post now', 'Scans the links and images of one post again and updates the lists of the posts it links to. It reads no remote address. Needs the content permission and the right to edit that post. A scan that is already running is refused as busy.', Schema::object( $post, array( 'post_id' ) ), Permission::CONTENT, null, Tool::OBJECT_POST ),
			new Tool(
				'focus-save',
				Tool::FAMILY_ANALYSIS,
				Tool::MODE_WRITE,
				'Save the focus keyphrases of a post',
				'Saves the focus keyphrase, up to four additional keyphrases and the cornerstone mark of one post, then asks for a new analysis of it in the background (the answer says "queued", "deferred" or "skipped"; the stored analysis stays as it was until that run, or "analysis-run", has happened). An empty keyphrase and an empty list clear them. With dry_run it only validates. Needs the content permission and the right to edit that post.',
				Schema::object(
					$post + array(
						'primary'     => Schema::nullable( Schema::text( Keyphrase::MAX_CHARS, 'The focus keyphrase; empty or null for none.' ) ),
						'extra'       => Schema::array_of( Schema::text( Keyphrase::MAX_CHARS ), 4, 'Additional keyphrases.', 0, true ),
						'cornerstone' => Schema::flag( 'Whether the post is a cornerstone page.' ),
						'dry_run'     => Schema::dry_run(),
					),
					array( 'post_id', 'primary', 'extra', 'cornerstone' )
				),
				Permission::CONTENT,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'audit-ignore-post',
				Tool::FAMILY_ANALYSIS,
				Tool::MODE_WRITE,
				'Ignore or restore an audit finding of a post',
				'Ignores (or restores) one audit rule for one post. The shared list holds at most 200 such pairs. Needs the content permission and the right to edit that post.',
				Schema::object( $post + $rule + array( 'operation' => Schema::choice( array( 'ignore_post', 'unignore_post' ), 'Ignore the finding or take the ignore back.' ) ), array( 'post_id', 'rule', 'operation' ) ),
				Permission::CONTENT,
				null,
				Tool::OBJECT_POST
			),
			new Tool( 'audit-ignore-rule', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Ignore or restore an audit rule for the whole site', 'Ignores (or restores) one audit rule for every post and for the site. It changes what everybody sees, so it is site-wide work for administrators only.', Schema::object( $rule + array( 'operation' => Schema::choice( array( 'ignore_rule', 'unignore_rule' ), 'Ignore the rule or take the ignore back.' ) ), array( 'rule', 'operation' ) ), $work ),
			new Tool( 'jobs-start', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Start a site-wide job', 'Starts one queue job (content analysis of all posts, link scan, site audit) unless one of that type is already active. The job is then worked off in bounded batches by the scheduler or by jobs-run-batch. Administrators only.', Schema::object( array( 'type' => Schema::choice( self::JOB_TYPES, 'The job type.' ) ), array( 'type' ) ), $work, null, null, false, false ),
			new Tool( 'jobs-cancel', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Cancel a job', 'Cancels a queued or running job; a running one stops after its current batch. Administrators only.', Schema::object( $job, array( 'job_id' ) ), $work ),
			new Tool( 'jobs-retry', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Continue a failed job', 'Continues a failed job from its checkpoint (at most 5 manual retries). Administrators only.', Schema::object( $job, array( 'job_id' ) ), $work, null, null, false, false ),
			new Tool( 'jobs-run-batch', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Run the next job batch now', 'Runs one bounded batch (at most 25 items or 20 seconds) of the next job now. It is the same step the scheduler takes. Administrators only.', Schema::object(), $work, null, null, false, false ),
			new Tool( 'jobs-reset', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Clear a damaged queue', 'Clears the stored queue when it cannot be read (damaged). It does nothing to a healthy queue and never touches results. Needs confirm:true. Administrators only.', Schema::object( array( 'confirm' => Schema::confirm( 'Confirms that a damaged queue is cleared.' ) ), array( 'confirm' ) ), $work, null, null, true ),
		);
	}

	/**
	 * The tools that change the links inside stored post text (LNK-05 and LNK-06): a preview, a confirmation tied to that preview, bounded batches, resume, cancel,
	 * rollback, release, and the automatic link rules. All of them call the same authorized service as the screen; none takes an address of a route, an option name, SQL, a
	 * file or any code as input, none fetches a remote address, and none can switch the MCP server or its write switch on.
	 *
	 * @return list<Tool>
	 */
	private static function link_edit_tools(): array {
		$work      = Permission::SECURITY;
		$operation = array(
			'operation_id' => array(
				'type'        => 'string',
				'pattern'     => '^[0-9a-f]{32}$',
				'description' => 'The ID of the operation, from links-edit-preview or links-edit-status.',
			),
		);
		$digest    = array(
			'digest' => array(
				'type'        => 'string',
				'pattern'     => '^[0-9a-f]{32}$',
				'description' => 'The digest the preview returned. A confirmation of another digest is refused.',
			),
		);
		$revision  = array( 'revision' => Schema::whole( 1, 2147483647, 'The revision the preview returned. A confirmation of another revision is refused.' ) );
		$rule_id   = array(
			'type'    => 'string',
			'pattern' => '^[0-9a-f]{8}$',
		);
		$request   = array(
			'kind'        => Schema::choice( array( 'replace', 'insert', 'rules' ), 'replace: links that point to an old address point to a new one; insert: a phrase becomes a link to one post; rules: the saved automatic link rules are applied as stored changes.' ),
			'source_mode' => Schema::choice( array( 'ids', 'linking_old', 'search' ), 'How the posts are chosen: named in source_ids (ids, the default), the posts that the stored link facts say link to the old post (linking_old), or the posts whose text contains the old address or the phrase (search). Found posts are one page of at most 100 and are checked one by one.' ),
			'source_ids'  => Schema::array_of( Schema::id( 'A post.' ), 100, 'The posts to change, at most 100; a larger selection is split by the caller into several operations.', 0, true ),
			'page'        => Schema::whole( 1, 50, 'The page of found posts (linking_old and search), from 1; the default is 1.' ),
			'old_post_id' => Schema::id( 'A post of this site whose address is replaced (replace).' ),
			'old_url'     => Schema::text( 1024, 'An address to replace (replace): absolute http or https, or a path of this site. Give this or old_post_id.' ),
			'new_post_id' => Schema::id( 'The post that is linked to (replace, insert). It must be published, public, indexable, not redirected and not canonical to another page.' ),
			'new_url'     => Schema::text( 1024, 'An absolute http or https address of another site (replace). Give this or new_post_id. It is never requested.' ),
			'phrase'      => Schema::text( 80, 'The phrase that becomes a link (insert), two to 80 characters, found as whole words in plain text only.' ),
			'case'        => Schema::choice( array( 'insensitive', 'sensitive' ), 'Whether case matters (insert); the default is insensitive.' ),
			'max'         => Schema::whole( 1, 5, 'Most links to the target in one post, the ones it already has included (insert); the default is 1.' ),
			'rule_ids'    => Schema::array_of( $rule_id, 20, 'The saved rules to apply (rules); empty or missing means every enabled rule.', 0, true ),
		);
		$rule      = array(
			'id'      => array_merge( $rule_id, array( 'description' => 'The ID of an existing rule to keep; missing for a new rule.' ) ),
			'phrase'  => Schema::text( 80, 'The phrase, two to 80 characters.', 2 ),
			'post_id' => Schema::id( 'The post the phrase links to.' ),
			'case'    => Schema::choice( array( 'insensitive', 'sensitive' ), 'Whether case matters; the default is insensitive.' ),
			'mode'    => Schema::choice( array( 'first', 'all' ), 'first: only the first occurrence in a post; all: up to max occurrences. The default is first.' ),
			'max'     => Schema::whole( 1, 5, 'Most links per post when the mode is all.' ),
			'enabled' => Schema::flag( 'Whether the rule is used; the default is true.' ),
		);

		return array(
			new Tool( 'links-edit-preview', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Preview a change of links', 'Builds the exact preview of a change of links in stored post text: which posts, which bytes (the old and the new text of each change with its surroundings), what is left alone and why, and the capacity of the journal. Without dry_run the preview is stored for 24 hours and returns its operation_id, digest and revision, which links-edit-apply needs; nothing is written to any post. With dry_run nothing is stored at all and nothing can be confirmed. Needs the content permission; every post and every target is checked against the right to edit that post and the rules for a post that may be linked to. No address is requested.', Schema::object( $request + array( 'dry_run' => Schema::dry_run() ), array( 'kind' ) ), Permission::CONTENT, 'edit_posts', null, false, false ),
			new Tool( 'links-edit-status', Tool::FAMILY_ANALYSIS, Tool::MODE_READ, 'Read the operations that change links', 'Without an operation_id: the stored operations the caller may see (status, counts, how many posts still hold a rollback). With an operation_id: that operation with its posts (state, code, number of changes, rollback state), at most 100, only the posts the caller may edit, and the queue job that works it off. Nothing is started or changed by this call.', Schema::object( $operation ), Permission::REPORTS, 'edit_posts' ),
			new Tool(
				'links-edit-apply',
				Tool::FAMILY_ANALYSIS,
				Tool::MODE_WRITE,
				'Confirm a previewed change of links',
				'Confirms exactly the stored preview that the digest and the revision name, and starts it as a background job that writes the posts in bounded batches, each by an exact compare-and-swap of the stored text with its own journal entry. A post that was changed by somebody else since the preview is left alone and reported as a conflict. Needs confirm:true. With dry_run it only checks that the preview can still be confirmed. Needs the content permission, the right to edit every post, and that no other operation is running.',
				Schema::object(
					$operation + $digest + $revision + array(
						'confirm' => Schema::confirm( 'Confirms that the previewed changes are written to the posts.' ),
						'dry_run' => Schema::dry_run(),
					),
					array( 'operation_id', 'digest', 'revision', 'confirm' )
				),
				Permission::CONTENT,
				'edit_posts',
				null,
				true,
				false
			),
			new Tool( 'links-edit-step', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Run the next batch of a change of links now', 'Runs one bounded batch (at most 25 posts or 8 seconds) of a running operation now, the same step the scheduler takes, or settles the posts that an interruption left in doubt. Needs the content permission.', Schema::object( $operation, array( 'operation_id' ) ), Permission::CONTENT, 'edit_posts', null, false, false ),
			new Tool( 'links-edit-cancel', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Cancel a change of links', 'Stops an operation: a preview is discarded; a running apply stops writing at once (posts not written yet are marked cancelled, written ones stay written and can be rolled back); a running rollback stops. Needs the content permission.', Schema::object( $operation, array( 'operation_id' ) ), Permission::CONTENT, 'edit_posts', null, false, true ),
			new Tool( 'links-edit-resume', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Resume a change of links', 'Continues a running operation whose job stopped without finishing (a failed job, a scheduler that did not run) from the posts that are still pending, under a new run token; an older job can not write after this. Needs the content permission.', Schema::object( $operation, array( 'operation_id' ) ), Permission::CONTENT, 'edit_posts', null, false, false ),
			new Tool(
				'links-edit-rollback',
				Tool::FAMILY_ANALYSIS,
				Tool::MODE_WRITE,
				'Roll back a change of links',
				'Takes back what an operation wrote: each post is restored only if its stored text is still exactly the text that was written; a post that an editor changed afterwards is left as it is and reported as a conflict. Revisions and other data are never removed. Needs confirm:true. With dry_run nothing is written: it asks, for every post that holds a rollback, exactly what the rollback asks (the right to edit the post, the journal entry of this site, the stored text still being the written one, the stored change fitting it) and reports how many posts would be taken back, how many are already as they were and why the others would be left alone. Needs the content permission and the right to edit every post.',
				Schema::object(
					$operation + array(
						'confirm' => Schema::confirm( 'Confirms that the written changes are taken back.' ),
						'dry_run' => Schema::dry_run(),
					),
					array( 'operation_id', 'confirm' )
				),
				Permission::CONTENT,
				'edit_posts',
				null,
				true,
				false
			),
			new Tool( 'links-edit-release', Tool::FAMILY_ANALYSIS, Tool::MODE_WRITE, 'Give up the rollback of a change of links', 'Ends the promise of a rollback on purpose: the journal of the operation is removed and the operation leaves the list. No post, no revision and no other data is touched; the posts keep the links they have. Refused while a run is going on. Needs confirm:true and the content permission.', Schema::object( $operation + array( 'confirm' => Schema::confirm( 'Confirms that the rollback of this operation is given up.' ) ), array( 'operation_id', 'confirm' ) ), Permission::CONTENT, 'edit_posts', null, true, true ),
			new Tool( 'links-rules-get', Tool::FAMILY_ANALYSIS, Tool::MODE_READ, 'Read the automatic link rules', 'Reads the saved automatic link rules (phrase, target post, case, first or all occurrences, enabled), their site-wide limits and whether output-time linking is on (it is off by default). Nothing is changed.', Schema::object(), Permission::REPORTS ),
			new Tool(
				'links-rules-save',
				Tool::FAMILY_ANALYSIS,
				Tool::MODE_WRITE,
				'Save the automatic link rules',
				'Replaces the saved list of automatic link rules (at most 50) and, when given, the site-wide settings: whether output-time linking is on (a transformation of the page that is sent, never stored, off by default), the most links it adds to one page and the most links to one target in one post. With expected_revision a save over another revision is refused as stale. Saving a rule changes no post. Administrators only.',
				Schema::object(
					array(
						'rules'             => Schema::array_of( Schema::object( $rule, array( 'phrase', 'post_id' ) ), 50, 'The complete list of rules; it replaces the saved list.' ),
						'render'            => Schema::flag( 'Whether output-time linking is on; the saved value is kept when this is missing.' ),
						'render_max'        => Schema::whole( 1, 20, 'The most links output-time linking adds to one page.' ),
						'per_target'        => Schema::whole( 1, 3, 'The most links to one target that one post may have after a rule has done its work.' ),
						'expected_revision' => Schema::counter( 'The revision links-rules-get returned; a save over another revision is refused as stale.' ),
					),
					array( 'rules' )
				),
				$work,
				null,
				null,
				false,
				true
			),
		);
	}
}
