<?php
/**
 * The permission-checked operations of the analysis, links and audit modules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use Closure;
use LogicException;
use MagneroSEO\Domain\Analysis\LinkEditing\Code;
use MagneroSEO\Domain\Analysis\LinkEditing\EditRequest;
use MagneroSEO\Domain\Analysis\LinkEditing\ObjectRow;
use MagneroSEO\Domain\Analysis\LinkEditing\Operation;
use MagneroSEO\Domain\Analysis\LinkEditing\Rule;
use MagneroSEO\Domain\Analysis\LinkEditing\RuleSet;
use MagneroSEO\Domain\Migration\Lock;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\Queue\QueueService;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\Queue\TickResult;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\EditOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\LinkEditService;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\PolicyOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\PolicyService;
use Throwable;

/**
 * The one door for everything a person or a transport (the admin forms now, REST, WP-CLI or MCP later) may ask these modules to do.
 * Every method acts for the current user and answers with the refusal of that call (FORBIDDEN) before it touches any service:
 *
 *  - work on one post (analyse, scan, keyphrases, ignore a finding of that post) needs the content right AND the right to edit
 *    that very post;
 *  - work on the whole site (queue jobs, clearing the queue, ignoring a finding for the whole site) needs the site-work right, which
 *    is not the content right: an author must not change what is cached or ignored for other people's posts.
 *
 * The services behind it (AnalysisService::analyze_id(), LinkService::scan_id(), begin_scan() and complete_scan(), AuditService::ignore(),
 * the queue's start(), cancel(), retry(), tick() and reset_damaged()) are internal batch and storage operations that never ask who is
 * calling; the cron callback uses them as the system, nothing else may call them for a request.
 *
 * Scanning the links of one post changes the incoming lists of other posts' documents (the graph), and two scans of the same source that
 * overlap can leave an obsolete incoming link behind for good: both read the old edges, each adds its own new target, and the one that
 * writes the source last leaves the other's target without a source that names it. The queue's runner already scans under the queue lock
 * (one owner at a time, with an expiry). A scan that a person asks for takes the very same lock, without waiting: when the runner or another
 * scan holds it, the answer is "busy" before anything was read or written, and the lock is given back whatever the scan does.
 *
 * The link editing methods (link_edit_* and link_rule*) are the same door for changing the links inside stored post text: the screen and the MCP tools call them and nothing
 * else. They ask the content permission (and, for the automatic rules and the output-time switch, the site-work right); an operation can only be looked at, confirmed, run,
 * resumed, cancelled, rolled back or released by the person who asked for its preview or by somebody with the site-work right; and the right to edit every single post and every
 * single target is asked again by the service for the person the writes are made for, so that nobody can change another person's post through this door.
 */
final class Actions {

	public const FORBIDDEN = 'forbidden';

	/**
	 * Reason (of a failed LinkOutcome) of a scan that did not start because the queue lock is held by another batch or scan.
	 */
	public const BUSY = 'queue_busy';

	/**
	 * Seconds until the tick that a finished scan asks for when a waiting job found the lock held and nobody asked again.
	 */
	private const WAKE_DELAY = 2;

	private const POST_OPERATIONS = array( 'ignore_post', 'unignore_post' );

	/**
	 * Creates the door.
	 *
	 * @param AnalysisService      $analysis  The content analysis service.
	 * @param LinkService          $links     The link and image scan service.
	 * @param AuditService         $audit     The site audit service.
	 * @param QueueService         $queue     The queue.
	 * @param Gates                $gates     Who may do what.
	 * @param Closure              $new_lock  Makes a handle of the queue lock with a fresh owner token: the very closure the queue's runner makes its own with, so both
	 *                                        ask the same stored lock; a Closure that returns a Lock.
	 * @param Clock                $clock     The clock the lock is taken with.
	 * @param Scheduler            $schedule  Asks for the next tick of the queue.
	 * @param LinkEditService|null $link_edit The link editing service, null while it is not wired (its storage names are not given).
	 * @param PolicyService|null   $policy    The analysis policy, null while it is not given (the policy then reads as unavailable and nothing can change it).
	 *
	 * @phpstan-param Closure(): Lock $new_lock
	 */
	public function __construct(
		private readonly AnalysisService $analysis,
		private readonly LinkService $links,
		private readonly AuditService $audit,
		private readonly QueueService $queue,
		private readonly Gates $gates,
		private readonly Closure $new_lock,
		private readonly Clock $clock,
		private readonly Scheduler $schedule,
		private readonly ?LinkEditService $link_edit = null,
		private readonly ?PolicyService $policy = null,
	) {
	}

	/**
	 * Analyses one post again, even when nothing changed (unless $force is false: the background run of a saved post leaves a result that is still current as it is).
	 *
	 * @param int  $post_id Post id.
	 * @param bool $force   Whether to write even when nothing changed.
	 */
	public function analyze_post( int $post_id, bool $force = true ): AnalysisOutcome {
		if ( ! $this->gates->can_work_on( $post_id ) ) {
			return new AnalysisOutcome( AnalysisOutcome::FORBIDDEN, self::FORBIDDEN );
		}

		return $this->analysis->analyze_id( $post_id, $force );
	}

	/**
	 * Scans the links and images of one post again, under the queue lock.
	 *
	 * The lock is taken once, without waiting, after the permission is known: a held lock (a batch of the queue is running, or another scan)
	 * answers a failed outcome with the reason BUSY before anything is read or written. It is released in every case, a thrown error included.
	 * A tick of the queue that came while the lock was ours found it held and ended without asking for another tick (a busy runner leaves that to
	 * the holder), so the scan, once it let go (after an error too), asks for one when a job is waiting and none is requested.
	 *
	 * @param int $post_id Post id.
	 */
	public function scan_post( int $post_id ): LinkOutcome {
		if ( ! $this->gates->can_work_on( $post_id ) ) {
			return new LinkOutcome( LinkOutcome::FORBIDDEN, self::FORBIDDEN );
		}

		$lock = ( $this->new_lock )();

		if ( ! $lock->acquire( $this->clock->now() ) ) {
			return new LinkOutcome( LinkOutcome::FAILED, self::BUSY );
		}

		try {
			return $this->links->scan_id( $post_id );
		} finally {
			// Whatever the scan did, an error included: the lock goes back first, then the queue is woken. The wake is best effort and never throws, so it cannot
			// replace the error that is in flight.
			$lock->release();
			$this->wake_queue();
		}
	}

	/**
	 * The analysis policy for a person who may view the reports (ANA-04): the state of the stored policy, its revision and digest, the way the text is chosen and every rule with
	 * its settings. Nothing of any post is in it.
	 *
	 * @return array{state: string, wired: bool, writable: bool, revision: int, digest: string|null, render_mode: string|null, auto: bool|null, default: bool|null, rules: list<array{rule: string, group: string, enabled: bool, weight: int, default_weight: int, configurable: bool}>}|null Null when the user may not view the reports, or no policy is given.
	 */
	public function analysis_policy(): ?array {
		if ( null === $this->policy || ! $this->gates->can_reports() ) {
			return null;
		}

		return $this->policy->view();
	}

	/**
	 * Changes the analysis policy, or says what a change would do (a dry run). Administrator work: the site-work right, which is the security permission. Nothing is
	 * re-computed by it: results made under another policy stay as they are, are shown as made under another policy, and are replaced by an analysis.
	 *
	 * @param mixed $rules             A list of {rule, enabled?, weight?}, null for none.
	 * @param bool  $reset             Whether to start from the defaults before the changes apply.
	 * @param mixed $render_mode       "rendered" or "stored", null to keep the stored one.
	 * @param mixed $auto              Whether a save of a post asks for a new analysis, null to keep the stored one.
	 * @param mixed $expected_revision The revision that was read (a whole number, 0 when nothing was stored): required.
	 * @param bool  $dry_run           Whether nothing may be written.
	 */
	public function analysis_policy_save( mixed $rules, bool $reset, mixed $render_mode, mixed $auto, mixed $expected_revision, bool $dry_run ): PolicyOutcome {
		if ( ! $this->gates->can_site_work() ) {
			return new PolicyOutcome( PolicyOutcome::FORBIDDEN );
		}

		if ( null === $this->policy ) {
			return new PolicyOutcome( PolicyOutcome::UNAVAILABLE, array(), null, array(), $dry_run );
		}

		return $this->policy->save( $rules, $reset, $render_mode, $auto, $expected_revision, $dry_run );
	}

	/**
	 * The other posts that use the focus keyphrase of a post, as the current person may see them (ANA-08). Reading it needs the right to view the reports and the right to edit that
	 * very post; nothing is stored and a stored result never holds a post of another person.
	 *
	 * @param int $post_id Post id.
	 * @return array{status: string, reuse: array{matches: list<array{id: int, title: string, status: string, public: bool}>, complete: bool, capped: bool, limited: bool}|null} The status is "ok", FORBIDDEN, or "not_found" (no such post, a type that is not analysed, or no focus keyphrase).
	 */
	public function keyword_reuse( int $post_id ): array {
		$user = get_current_user_id();

		if ( ! $this->gates->can_reports() || ! $this->gates->can_edit_post( $user, $post_id ) ) {
			return array(
				'status' => self::FORBIDDEN,
				'reuse'  => null,
			);
		}

		$reuse = $this->analysis->keyword_reuse( $user, $post_id );

		return array(
			'status' => null === $reuse ? 'not_found' : 'ok',
			'reuse'  => $reuse,
		);
	}

	/**
	 * Saves the keyphrases and the cornerstone mark of one post, then asks for a new analysis of it in the background (the outcome says whether one was queued).
	 *
	 * The older callers pass no expectation and write over the stored document as they always did. A caller that holds what its edits were made on (the sidebar of the block editor: the token
	 * it read and/or the keyphrases it read) passes it as a FocusExpectation, and the save is then the atomic conditional one: CONFLICT (nothing written) when the stored document is no longer that
	 * basis, UNCHANGED when it already holds what is asked, BLOCKED for a corrupt or a future document, UNAVAILABLE when the database or the right cannot be proven, and the right of the person is
	 * asked once more right before the write (see AnalysisService::save_focus()).
	 *
	 * @param int                   $post_id     Post id.
	 * @param mixed                 $primary     Focus keyphrase as sent.
	 * @param mixed                 $extra       Additional keyphrases as sent.
	 * @param mixed                 $cornerstone Cornerstone mark as sent (a boolean).
	 * @param FocusExpectation|null $expect      What the edits were made on, null for none.
	 */
	public function save_focus( int $post_id, mixed $primary, mixed $extra, mixed $cornerstone, ?FocusExpectation $expect = null ): FocusOutcome {
		if ( ! $this->gates->can_content() ) {
			return new FocusOutcome( FocusOutcome::FORBIDDEN );
		}

		// The service answers "not found" for a post that does not exist or is not of a supported type, and asks the post's own right.
		return $this->analysis->save_focus( get_current_user_id(), $post_id, $primary, $extra, $cornerstone, $expect );
	}

	/**
	 * Ignores or restores an audit finding: for one post (the post's own right) or for the whole site (the site-work right).
	 *
	 * @param string $operation One of AuditService::OPERATIONS.
	 * @param string $rule      Audit rule id.
	 * @param int    $post_id   Post id for the two post operations, 0 otherwise.
	 * @return string One of the AuditService::IGNORE_ constants, or FORBIDDEN.
	 */
	public function ignore( string $operation, string $rule, int $post_id ): string {
		$allowed = in_array( $operation, self::POST_OPERATIONS, true ) ? $this->gates->can_work_on( $post_id ) : $this->gates->can_site_work();

		return $allowed ? $this->audit->ignore( $operation, $rule, $post_id ) : self::FORBIDDEN;
	}

	/**
	 * Starts a job of a type (site-wide work).
	 *
	 * @param string $type Job type.
	 * @return array{status: string, job: Job|null} A QueueService status (or FORBIDDEN) and the job.
	 */
	public function start_job( string $type ): array {
		if ( ! $this->gates->can_site_work() ) {
			return array(
				'status' => self::FORBIDDEN,
				'job'    => null,
			);
		}

		return $this->queue->start( $type, array(), get_current_user_id() );
	}

	/**
	 * Cancels a job (site-wide work).
	 *
	 * @param string $id Job id.
	 * @return string A QueueService status, or FORBIDDEN.
	 */
	public function cancel_job( string $id ): string {
		return $this->gates->can_site_work() ? $this->queue->cancel( $id ) : self::FORBIDDEN;
	}

	/**
	 * Continues a failed job (site-wide work).
	 *
	 * @param string $id Job id.
	 * @return string A QueueService status, or FORBIDDEN.
	 */
	public function retry_job( string $id ): string {
		return $this->gates->can_site_work() ? $this->queue->retry( $id ) : self::FORBIDDEN;
	}

	/**
	 * Runs the next batch now (site-wide work).
	 *
	 * @return TickResult|null The result, null when the user may not do site-wide work.
	 */
	public function run_batch(): ?TickResult {
		return $this->gates->can_site_work() ? $this->queue->tick() : null;
	}

	/**
	 * Clears a damaged queue (site-wide work).
	 *
	 * @return bool|null Whether a damaged queue was cleared, null when the user may not do site-wide work.
	 */
	public function reset_queue(): ?bool {
		return $this->gates->can_site_work() ? $this->queue->reset_damaged() : null;
	}

	/**
	 * Whether link editing is wired on this site.
	 */
	public function link_edit_wired(): bool {
		return null !== $this->link_edit;
	}

	/**
	 * Previews a change of links (or checks it, when it is a dry run). The request is read from fields as a screen or a tool sends them; nothing is stored by a dry run.
	 *
	 * @param mixed $input   The fields of the request (EditRequest::from_input()).
	 * @param bool  $persist Whether to store the preview so that it can be confirmed; false for a dry run.
	 */
	public function link_edit_preview( mixed $input, bool $persist ): EditOutcome {
		if ( null === $this->link_edit ) {
			return EditOutcome::refused( Code::NOT_WIRED );
		}

		if ( ! $this->gates->can_content() ) {
			return EditOutcome::refused( self::FORBIDDEN );
		}

		$parsed = EditRequest::from_input( $input );

		if ( null === $parsed['request'] ) {
			return EditOutcome::refused( Code::INVALID, '', null, null, array( 'errors' => $parsed['errors'] ) );
		}

		return $this->link_edit->preview( $parsed['request'], $persist );
	}

	/**
	 * Confirms a stored preview: only that preview (by its digest and revision), only by the person who asked for it or by somebody with the site-work right.
	 *
	 * @param string $id       The operation.
	 * @param string $digest   The digest the preview gave.
	 * @param int    $revision The revision the preview gave.
	 */
	public function link_edit_apply( string $id, string $digest, int $revision ): EditOutcome {
		$checked = $this->link_edit_checked( $id, true );

		return $checked instanceof EditOutcome ? $checked : $this->link_edit_service()->apply( $id, $digest, $revision, get_current_user_id() );
	}

	/**
	 * Asks, without changing anything, what a confirmation of a stored preview would do: the same checks as the confirmation (the operation, the other runs and jobs, the digest, the
	 * revision, the expiry) and, for every post still waiting, the same plan a run would build with the rights of the person asking, so that only what would really be written is
	 * reported as writable.
	 *
	 * @param string $id       The operation.
	 * @param string $digest   The digest the preview gave.
	 * @param int    $revision The revision the preview gave.
	 */
	public function link_edit_apply_check( string $id, string $digest, int $revision ): EditOutcome {
		$checked = $this->link_edit_checked( $id, true );

		return $checked instanceof EditOutcome ? $checked : $this->link_edit_service()->check_apply( $id, $digest, $revision, get_current_user_id() );
	}

	/**
	 * Asks, without changing anything, what a rollback of an operation would do for the person asking: which posts hold a rollback that they may edit and that is still exactly the
	 * written text.
	 *
	 * @param string $id The operation.
	 */
	public function link_edit_rollback_check( string $id ): EditOutcome {
		$checked = $this->link_edit_checked( $id, true );

		return $checked instanceof EditOutcome ? $checked : $this->link_edit_service()->check_rollback( $id, get_current_user_id() );
	}

	/**
	 * Runs the next bounded batch of an operation now, under the queue lock (the same step the queue takes), or settles what an interruption left in flight when no run is going on.
	 *
	 * @param string $id The operation.
	 */
	public function link_edit_step( string $id ): EditOutcome {
		$checked = $this->link_edit_checked( $id, true );

		if ( $checked instanceof EditOutcome ) {
			return $checked;
		}

		$lock = ( $this->new_lock )();

		if ( ! $lock->acquire( $this->clock->now() ) ) {
			return EditOutcome::refused( Code::BUSY );
		}

		try {
			return $this->link_edit_service()->step( $id );
		} finally {
			// The lock goes back first, then the queue is woken (best effort, never throws).
			$lock->release();
			$this->wake_queue();
		}
	}

	/**
	 * Stops an operation (or discards a preview). The person who asked for it, or somebody with the site-work right, may; the content permission is not needed to stop.
	 *
	 * @param string $id The operation.
	 */
	public function link_edit_cancel( string $id ): EditOutcome {
		$checked = $this->link_edit_checked( $id, false );

		return $checked instanceof EditOutcome ? $checked : $this->link_edit_service()->cancel( $id );
	}

	/**
	 * Continues a run that stopped without finishing; the writes are made for the person who asks from now on.
	 *
	 * @param string $id The operation.
	 */
	public function link_edit_resume( string $id ): EditOutcome {
		$checked = $this->link_edit_checked( $id, true );

		return $checked instanceof EditOutcome ? $checked : $this->link_edit_service()->resume( $id, get_current_user_id() );
	}

	/**
	 * Starts the rollback of what an operation wrote; the writes are made for the person who asks.
	 *
	 * @param string $id The operation.
	 */
	public function link_edit_rollback( string $id ): EditOutcome {
		$checked = $this->link_edit_checked( $id, true );

		return $checked instanceof EditOutcome ? $checked : $this->link_edit_service()->rollback( $id, get_current_user_id() );
	}

	/**
	 * Ends the promise of a rollback on purpose (the journal of the operation is removed; no post is touched).
	 *
	 * @param string $id The operation.
	 */
	public function link_edit_release( string $id ): EditOutcome {
		$checked = $this->link_edit_checked( $id, true );

		return $checked instanceof EditOutcome ? $checked : $this->link_edit_service()->release( $id );
	}

	/**
	 * One operation the current user may see, null when there is none, it is not theirs to see, or link editing is not wired.
	 *
	 * @param string $id The operation.
	 */
	public function link_edit_operation( string $id ): ?Operation {
		if ( null === $this->link_edit || ! $this->gates->can_content() ) {
			return null;
		}

		$op = $this->link_edit->find( $id );

		return null !== $op && $this->link_edit_may_see( $op ) ? $op : null;
	}

	/**
	 * The operations the current user may see, newest first; null when link editing is not wired, the user may not do content work, or the stored ledger is unreadable.
	 *
	 * @return array<int, Operation>|null
	 */
	public function link_edit_operations(): ?array {
		if ( null === $this->link_edit || ! $this->gates->can_content() ) {
			return null;
		}

		$operations = $this->link_edit->operations();

		if ( null === $operations ) {
			return null;
		}

		return array_values( array_filter( $operations, fn ( Operation $op ): bool => $this->link_edit_may_see( $op ) ) );
	}

	/**
	 * The posts of an operation that the current user may see (the content permission and the right to edit each post, now); the others are only counted.
	 *
	 * @param Operation $op The operation (from link_edit_operation()).
	 * @return array{rows: array<int, ObjectRow>, hidden: int}|null
	 */
	public function link_edit_rows( Operation $op ): ?array {
		if ( null === $this->link_edit || ! $this->link_edit_may_see( $op ) || ! $this->gates->can_content() ) {
			return null;
		}

		return $this->link_edit->visible_rows( $op );
	}

	/**
	 * What is shown of an operation the current user may see: the rows of the posts they may edit now (the others are only counted), and the title and fragments of each.
	 *
	 * @param Operation $op The operation (from link_edit_operation()).
	 * @return array{rows: array<int, ObjectRow>, hidden: int, shown: array<int, array{title: string, edit: string, fragments: array<int, array{prefix: string, before: string, after: string, suffix: string}>, current: bool}>}|null
	 */
	public function link_edit_details( Operation $op ): ?array {
		if ( null === $this->link_edit || ! $this->link_edit_may_see( $op ) || ! $this->gates->can_content() ) {
			return null;
		}

		$visible = $this->link_edit->visible_rows( $op );

		return array(
			'rows'   => $visible['rows'],
			'hidden' => $visible['hidden'],
			'shown'  => $this->link_edit->view( $op ),
		);
	}

	/**
	 * The saved automatic link rules (the reports permission), null when link editing is not wired, the user may not look, or the stored rules are unreadable.
	 */
	public function link_rules(): ?RuleSet {
		if ( null === $this->link_edit || ! $this->gates->can_reports() ) {
			return null;
		}

		return $this->link_edit->rules();
	}

	/**
	 * Saves one rule (a new one without an id). The rules change what every page may show when output-time linking is on, so this is site-wide work.
	 *
	 * @param mixed  $input The fields: phrase, post_id, case, mode, max, enabled.
	 * @param string $id    The rule to replace, empty for a new one.
	 * @return array{ok: bool, code: string, errors: array<string, string>, rule: Rule|null}
	 */
	public function link_rule_save( mixed $input, string $id = '' ): array {
		$denied = $this->link_rules_denied();

		return null !== $denied ? $denied : $this->link_edit_service()->save_rule( $input, $id );
	}

	/**
	 * Replaces all rules with a list (site-wide work).
	 *
	 * @param array<int, mixed> $items The rules.
	 * @return array{ok: bool, code: string, errors: array<string, string>, rule: Rule|null}
	 */
	public function link_rules_replace( array $items ): array {
		$denied = $this->link_rules_denied();

		return null !== $denied ? $denied : $this->link_edit_service()->replace_rules( $items );
	}

	/**
	 * Removes one rule (site-wide work).
	 *
	 * @param string $id The rule.
	 * @return array{ok: bool, code: string, errors: array<string, string>, rule: Rule|null}
	 */
	public function link_rule_delete( string $id ): array {
		$denied = $this->link_rules_denied();

		return null !== $denied ? $denied : $this->link_edit_service()->delete_rule( $id );
	}

	/**
	 * Saves the site-wide settings of the rules: output-time linking on or off (default off), links added to one page at most, links to one target in one post at most (site-wide work).
	 *
	 * @param bool $render     Whether output-time linking is on.
	 * @param int  $render_max Most links added to one page.
	 * @param int  $per_target Most links to one target in one post.
	 * @return array{ok: bool, code: string, errors: array<string, string>, rule: Rule|null}
	 */
	public function link_rules_settings( bool $render, int $render_max, int $per_target ): array {
		$denied = $this->link_rules_denied();

		return null !== $denied ? $denied : $this->link_edit_service()->save_settings( $render, $render_max, $per_target );
	}

	/**
	 * The refusal of a rule operation the current user may not do, null when they may.
	 *
	 * @return array{ok: bool, code: string, errors: array<string, string>, rule: Rule|null}|null
	 */
	private function link_rules_denied(): ?array {
		if ( null === $this->link_edit ) {
			return array(
				'ok'     => false,
				'code'   => Code::NOT_WIRED,
				'errors' => array(),
				'rule'   => null,
			);
		}

		return $this->gates->can_site_work() ? null : array(
			'ok'     => false,
			'code'   => self::FORBIDDEN,
			'errors' => array(),
			'rule'   => null,
		);
	}

	/**
	 * The refusal of an operation call that may not go on, or null when the current user may act on the operation.
	 *
	 * @param string $id            The operation.
	 * @param bool   $needs_content Whether the content permission is needed too (everything but stopping).
	 */
	private function link_edit_checked( string $id, bool $needs_content ): ?EditOutcome {
		if ( null === $this->link_edit ) {
			return EditOutcome::refused( Code::NOT_WIRED );
		}

		if ( ! $this->gates->can_content() && ( $needs_content || ! $this->gates->can_site_work() ) ) {
			return EditOutcome::refused( self::FORBIDDEN );
		}

		$op = $this->link_edit->find( $id );

		// An operation that is not the user's to see is answered like one that does not exist.
		return null === $op || ! $this->link_edit_may_see( $op ) ? EditOutcome::refused( Code::UNKNOWN ) : null;
	}

	/**
	 * Whether the current user may see and act on an operation: they asked for its preview, or they hold the site-work right.
	 *
	 * @param Operation $op The operation.
	 */
	private function link_edit_may_see( Operation $op ): bool {
		return get_current_user_id() === $op->owner || $this->gates->can_site_work();
	}

	/**
	 * The link editing service, for a call that already checked it is wired.
	 *
	 * @throws LogicException When link editing is not wired.
	 */
	private function link_edit_service(): LinkEditService {
		if ( null === $this->link_edit ) {
			throw new LogicException( 'Link editing is not wired.' );
		}

		return $this->link_edit;
	}

	/**
	 * Asks for a tick when a job is waiting to run and no tick is requested: the case of a cron tick that came while a scan held the lock.
	 */
	private function wake_queue(): void {
		try {
			if ( $this->queue->status()->is_overdue() ) {
				$this->schedule->schedule( self::WAKE_DELAY );
			}
		} catch ( Throwable ) {
			// Best effort, like every request for a tick (the queue never relies on one: a job resumes from its checkpoint whenever a tick happens, and the
			// screen shows an overdue tick with a button that runs the next batch by hand). A failure here must neither hide the outcome of the scan nor an
			// error that is already on its way.
			return;
		}
	}
}
