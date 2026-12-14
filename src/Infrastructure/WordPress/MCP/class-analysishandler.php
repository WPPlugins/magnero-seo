<?php
/**
 * The tools of the content analysis, the link and image scan, the site audit and the job queue.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Analysis\Focus;
use MagneroSEO\Domain\Analysis\Links\Edge;
use MagneroSEO\Domain\Analysis\LinkEditing\Code;
use MagneroSEO\Domain\Analysis\LinkEditing\Operation;
use MagneroSEO\Domain\Analysis\Policy\EffectivePolicy;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\Queue\QueueService;
use MagneroSEO\Infrastructure\Queue\TickResult;
use MagneroSEO\Infrastructure\WordPress\Analysis\Actions;
use MagneroSEO\Infrastructure\WordPress\Analysis\AnalysisFactory;
use MagneroSEO\Infrastructure\WordPress\Analysis\AnalysisOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\AuditService;
use MagneroSEO\Infrastructure\WordPress\Analysis\FocusOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\EditOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\LinkEditHandler;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\LinkEditViews;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\PolicyOutcome;
use WP_Post;

/**
 * Reads through the stored results of the analysis factory and changes ONLY through its protected actions (AnalysisFactory::actions()), which ask the
 * same gates again (the content permission plus the right to edit the post, or the site-work permission) before any service runs. No internal
 * service method (analyze_id, scan_id, the queue's start, cancel, retry, tick or reset, the audit's ignore) and no cron callback is ever called from
 * here. Nothing in this class reads a remote address; every list is bounded.
 */
final class AnalysisHandler implements Handler {

	/**
	 * The most outgoing links, incoming links and images a links view lists.
	 */
	private const MAX_LISTED = 50;

	/**
	 * Creates the handler.
	 *
	 * @param Services $services The services.
	 */
	public function __construct( private readonly Services $services ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$factory = $this->services->analysis();

		if ( null === $factory ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		$post = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;

		return match ( $tool ) {
			'analysis-get' => $this->analysis( $factory, $post ),
			'analysis-policy-get' => self::policy_get( $factory->actions() ),
			'analysis-policy-save' => self::policy_save( $factory->actions(), $args, $dry ),
			'analysis-reuse' => self::reuse( $factory->actions(), $post ),
			'links-get' => $this->links( $factory, $post ),
			'links-suggestions' => Outcome::read( array( 'suggestions' => $factory->links()->suggestions( $post, isset( $args['limit'] ) ? (int) $args['limit'] : 5 ) ) ),
			'audit-post-get' => $this->audit_post( $factory, $post ),
			'audit-get' => $this->audit( $factory ),
			'jobs-status' => Outcome::read( array( 'queue' => Views::queue( $factory->queue()->status() ) ) ),
			'analysis-run' => self::analysis_outcome( $factory->actions()->analyze_post( $post ) ),
			'links-scan-post' => self::link_outcome( $factory->actions()->scan_post( $post ) ),
			'focus-save' => $this->focus( $factory->actions(), $post, $args, $dry ),
			'audit-ignore-post', 'audit-ignore-rule' => self::ignored( $factory->actions()->ignore( (string) $args['operation'], (string) $args['rule'], $post ) ),
			'jobs-start' => self::started( $factory->actions()->start_job( (string) $args['type'] ) ),
			'jobs-cancel' => self::cancelled( $factory->actions()->cancel_job( (string) $args['job_id'] ) ),
			'jobs-retry' => self::retried( $factory->actions()->retry_job( (string) $args['job_id'] ) ),
			'jobs-run-batch' => self::ticked( $factory->actions()->run_batch() ),
			'jobs-reset' => self::reset( $factory->actions()->reset_queue() ),
			'links-edit-preview' => $this->edit_preview( $factory->actions(), $args, $dry ),
			'links-edit-status' => $this->edit_status( $factory, $args ),
			'links-edit-apply' => $this->edit_apply( $factory->actions(), $args, $dry ),
			'links-edit-step' => self::edit_done( $factory->actions()->link_edit_step( (string) $args['operation_id'] ) ),
			'links-edit-cancel' => self::edit_done( $factory->actions()->link_edit_cancel( (string) $args['operation_id'] ) ),
			'links-edit-resume' => self::edit_done( $factory->actions()->link_edit_resume( (string) $args['operation_id'] ) ),
			'links-edit-rollback' => $this->edit_rollback( $factory->actions(), $args, $dry ),
			'links-edit-release' => self::edit_done( $factory->actions()->link_edit_release( (string) $args['operation_id'] ) ),
			'links-rules-get' => $this->rules_get( $factory->actions() ),
			'links-rules-save' => $this->rules_save( $factory->actions(), $args ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * Previews a change of links, or (a dry run) checks it without storing anything. Always through the protected door, which asks the content permission and, for every
	 * post and every target, the right of the caller; the preview that is stored is the one a later confirmation must name.
	 *
	 * @param Actions              $actions The protected actions.
	 * @param array<string, mixed> $args    The validated input.
	 * @param bool                 $dry     Whether the call is a dry run.
	 */
	private function edit_preview( Actions $actions, array $args, bool $dry ): Outcome {
		$input = $args;

		unset( $input['dry_run'] );

		$out = $actions->link_edit_preview( $input, ! $dry );

		if ( ! $out->ok ) {
			// A dry run that found nothing to change is still an answer: it says, post by post, why.
			if ( $dry && null !== $out->plan ) {
				return Outcome::preview(
					LinkEditViews::plan( $out->plan, null ) + array(
						'dry_run' => true,
						'refused' => '' !== $out->detail ? $out->detail : $out->code,
					)
				);
			}

			return self::edit_refusal( $out, ! $dry );
		}

		if ( null === $out->plan ) {
			return Outcome::refused( Outcome::FAILED );
		}

		$data = LinkEditViews::plan( $out->plan, $out->operation ) + array( 'dry_run' => $dry );

		return $dry ? Outcome::preview( $data ) : Outcome::done( $data, 1 );
	}

	/**
	 * The operations the caller may see, or one operation with its posts and its job.
	 *
	 * @param AnalysisFactory      $factory The factory.
	 * @param array<string, mixed> $args    The validated input.
	 */
	private function edit_status( AnalysisFactory $factory, array $args ): Outcome {
		$actions = $factory->actions();

		if ( ! $actions->link_edit_wired() ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		if ( ! isset( $args['operation_id'] ) ) {
			$operations = $actions->link_edit_operations();

			return Outcome::read(
				array(
					'operations' => null === $operations ? array() : array_map( static fn ( Operation $op ): array => LinkEditViews::operation( $op, null, 0 ), $operations ),
					'readable'   => null !== $operations,
				)
			);
		}

		$op   = $actions->link_edit_operation( (string) $args['operation_id'] );
		$rows = null === $op ? null : $actions->link_edit_rows( $op );

		if ( null === $op || null === $rows ) {
			return Outcome::refused( Outcome::NOT_FOUND );
		}

		$job = array();

		foreach ( $factory->queue()->status()->jobs as $candidate ) {
			if ( LinkEditHandler::TYPE === $candidate->type && ( $candidate->params['op'] ?? '' ) === $op->id ) {
				$job = Views::job( $candidate );

				break;
			}
		}

		return Outcome::read( array( 'operation' => LinkEditViews::operation( $op, $rows['rows'], $rows['hidden'], $job ) ) );
	}

	/**
	 * Confirms a stored preview (or, as a dry run, only checks that it still can be confirmed).
	 *
	 * @param Actions              $actions The protected actions.
	 * @param array<string, mixed> $args    The validated input.
	 * @param bool                 $dry     Whether the call is a dry run.
	 */
	private function edit_apply( Actions $actions, array $args, bool $dry ): Outcome {
		$id       = (string) $args['operation_id'];
		$digest   = (string) $args['digest'];
		$revision = (int) $args['revision'];

		if ( $dry ) {
			$out = $actions->link_edit_apply_check( $id, $digest, $revision );

			if ( ! $out->ok ) {
				return self::edit_refusal( $out, false );
			}

			return Outcome::preview(
				array(
					'dry_run'      => true,
					'operation_id' => $id,
					'would_write'  => $out->data['would_write'] ?? 0,
					'would_skip'   => $out->data['would_skip'] ?? array(),
					'expires_at'   => null === $out->operation ? null : LinkEditViews::time( $out->operation->expires ),
				)
			);
		}

		return self::edit_done( $actions->link_edit_apply( $id, $digest, $revision ), true );
	}

	/**
	 * Starts the rollback of an operation (or, as a dry run, only says how many posts hold one).
	 *
	 * @param Actions              $actions The protected actions.
	 * @param array<string, mixed> $args    The validated input.
	 * @param bool                 $dry     Whether the call is a dry run.
	 */
	private function edit_rollback( Actions $actions, array $args, bool $dry ): Outcome {
		$id = (string) $args['operation_id'];

		if ( $dry ) {
			$out = $actions->link_edit_rollback_check( $id );

			if ( ! $out->ok ) {
				return self::edit_refusal( $out, false );
			}

			return Outcome::preview(
				array(
					'dry_run'          => true,
					'operation_id'     => $id,
					'would_roll_back'  => $out->data['would_roll_back'] ?? 0,
					'already_restored' => $out->data['already_restored'] ?? 0,
					'would_skip'       => $out->data['would_skip'] ?? array(),
				)
			);
		}

		return self::edit_done( $actions->link_edit_rollback( $id ), true );
	}

	/**
	 * The saved automatic link rules and their site-wide settings.
	 *
	 * @param Actions $actions The protected actions.
	 */
	private function rules_get( Actions $actions ): Outcome {
		if ( ! $actions->link_edit_wired() ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		$set = $actions->link_rules();

		return null === $set ? Outcome::refused( Outcome::BLOCKED, array(), false, Code::RULES_BLOCKED ) : Outcome::read( LinkEditViews::rules( $set ) );
	}

	/**
	 * Replaces the saved rules and, when given, the site-wide settings.
	 *
	 * @param Actions              $actions The protected actions.
	 * @param array<string, mixed> $args    The validated input.
	 */
	private function rules_save( Actions $actions, array $args ): Outcome {
		if ( ! $actions->link_edit_wired() ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		$current = $actions->link_rules();

		if ( null === $current ) {
			return Outcome::refused( Outcome::BLOCKED, array(), false, Code::RULES_BLOCKED );
		}

		if ( isset( $args['expected_revision'] ) && $current->revision !== (int) $args['expected_revision'] ) {
			return Outcome::refused( Outcome::STALE, array(), false, Code::STALE );
		}

		$saved = $actions->link_rules_replace( is_array( $args['rules'] ) ? array_values( $args['rules'] ) : array() );

		if ( ! $saved['ok'] ) {
			return self::rule_refusal( $saved );
		}

		if ( isset( $args['render'] ) || isset( $args['render_max'] ) || isset( $args['per_target'] ) ) {
			$settings = $actions->link_rules_settings( isset( $args['render'] ) ? true === $args['render'] : $current->render, isset( $args['render_max'] ) ? (int) $args['render_max'] : $current->render_max, isset( $args['per_target'] ) ? (int) $args['per_target'] : $current->per_target );

			if ( ! $settings['ok'] ) {
				return self::rule_refusal( $settings );
			}
		}

		$after = $actions->link_rules();

		return Outcome::done( null === $after ? array( 'saved' => true ) : LinkEditViews::rules( $after ), count( $args['rules'] ) );
	}

	/**
	 * The outcome of a call that changed an operation.
	 *
	 * @param EditOutcome $out       What the action answered.
	 * @param bool        $started   Whether a job was started (the operation is returned with its new status).
	 */
	private static function edit_done( EditOutcome $out, bool $started = false ): Outcome {
		if ( ! $out->ok ) {
			return self::edit_refusal( $out, true );
		}

		$data = array( 'result' => 'ok' );

		if ( null !== $out->operation ) {
			$data['operation'] = LinkEditViews::operation( $out->operation, null, 0 );
		}

		if ( array() !== $out->data ) {
			$data['progress'] = $out->data;
		}

		$count = isset( $out->data['handled'] ) && is_int( $out->data['handled'] ) ? $out->data['handled'] : 1;

		return Outcome::done( $data, $started ? 1 : max( 1, $count ) );
	}

	/**
	 * The refusal of a link editing call, with fixed words only.
	 *
	 * @param EditOutcome $out       What the action answered.
	 * @param bool        $attempted Whether the call reached a service that could have written.
	 */
	private static function edit_refusal( EditOutcome $out, bool $attempted ): Outcome {
		$code   = $out->code;
		$reason = '' !== $out->detail ? $out->detail : $code;

		if ( Code::INVALID === $code ) {
			$errors = $out->data['errors'] ?? array();
			$issues = array();

			foreach ( is_array( $errors ) ? $errors : array() as $field => $word ) {
				$issues[] = new Issue( (string) $field, is_string( $word ) ? $word : 'invalid', 'The value was refused.' );
			}

			return Outcome::refused( Outcome::INVALID, $issues );
		}

		return match ( $code ) {
			Actions::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Code::UNKNOWN => Outcome::refused( Outcome::NOT_FOUND ),
			Code::NOT_WIRED => Outcome::refused( Outcome::UNAVAILABLE ),
			Code::STALE, Code::BAD_DIGEST, Code::BAD_REVISION, Code::EXPIRED => Outcome::refused( Outcome::STALE, array(), false, $code ),
			Code::BUSY, Code::QUEUE_BUSY => Outcome::refused( Outcome::BUSY, array(), false, $code ),
			Code::BAD_STATE, Code::NO_OBJECTS, Code::LEDGER_FULL, Code::LEDGER_BLOCKED, Code::QUEUE_BLOCKED, Code::RULES_BLOCKED, Code::TARGET_INVALID, Code::OLD_INVALID, Code::JOURNAL_CAPACITY, Code::RULE_UNKNOWN, Code::OWNER_GONE => Outcome::refused( Outcome::BLOCKED, array(), false, $reason ),
			default => Outcome::refused( Outcome::FAILED, array(), $attempted, $code ),
		};
	}

	/**
	 * The refusal of a rule operation, with fixed words only.
	 *
	 * @param array{ok: bool, code: string, errors: array<string, string>, rule: mixed} $answer What the action answered.
	 */
	private static function rule_refusal( array $answer ): Outcome {
		if ( Code::INVALID === $answer['code'] ) {
			$issues = array();

			foreach ( $answer['errors'] as $field => $word ) {
				$issues[] = new Issue( (string) $field, $word, 'The value was refused.' );
			}

			return Outcome::refused( Outcome::INVALID, $issues );
		}

		return match ( $answer['code'] ) {
			Actions::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Code::NOT_WIRED => Outcome::refused( Outcome::UNAVAILABLE ),
			Code::BUSY => Outcome::refused( Outcome::BUSY, array(), false, Code::BUSY ),
			Code::RULE_DUPLICATE, Code::RULES_FULL, Code::RULES_BLOCKED, Code::RULE_UNKNOWN => Outcome::refused( Outcome::BLOCKED, array(), false, $answer['code'] ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * The stored analysis of one post.
	 *
	 * @param AnalysisFactory $factory The factory.
	 * @param int             $id      The post ID.
	 */
	private function analysis( AnalysisFactory $factory, int $id ): Outcome {
		$service = $factory->analysis();
		$post    = get_post( $id );
		$reason  = $post instanceof WP_Post ? $service->ineligible( $post ) : 'not_found';
		$result  = $service->result( $id );
		$focus   = $service->focus( $id );
		$answer  = array(
			'post_id'  => $id,
			'eligible' => null === $reason,
			'reason'   => $reason,
			'analysis' => null,
			'focus'    => null,
		);

		if ( null !== $result ) {
			$findings = array();
			$policy   = $service->policy();

			foreach ( $result->findings as $finding ) {
				$evidence = $finding->evidence;

				// A result written before the sharing of keyphrases was made private may still hold a list of post IDs; a stored result never hands out which posts share a keyphrase.
				unset( $evidence['ids'] );

				$findings[] = array(
					'rule'     => $finding->id,
					'status'   => $finding->status,
					'weight'   => $finding->weight,
					'evidence' => $evidence,
				);
			}

			$answer['analysis'] = array(
				'score'       => $result->score,
				'label'       => $result->label,
				'words'       => $result->words,
				'locale'      => $result->locale,
				'analyzed_at' => Views::time( $result->analyzed_at ),
				'stale'       => $result->is_stale(),
				'policy'      => array(
					'digest'     => '' === $result->policy_digest ? null : $result->policy_digest,
					'revision'   => $result->policy_revision,
					'in_force'   => null === $policy ? null : $policy->digest(),
					'current'    => null === $policy ? null : ( ! $result->is_stale() && $result->matches_policy( $policy ) ),
					'unreadable' => null === $policy,
				),
				'disabled'    => $result->disabled,
				'text'        => null === $result->render ? null : array(
					'adapter'              => $result->render->adapter,
					'version'              => $result->render->version,
					'provider'             => $result->render->provider,
					'coverage'             => $result->render->coverage,
					'reason'               => $result->render->reason,
					'scope'                => $result->render->scope,
					// True when the theme, a plugin, WordPress or a shared item (a reusable block, a template part, a builder template or global widget, the definition of a field) changed since the text was rendered; null when nothing was rendered or the result records no provenance. The values of fields and options are not watched.
					'dependencies_changed' => $service->dependencies_changed( $result ),
				),
				'counts'      => $result->counts(),
				'findings'    => $findings,
			);
		}

		if ( null !== $focus ) {
			$answer['focus'] = array(
				'primary'     => null === $focus->primary ? null : $focus->primary->text,
				'extra'       => array_map( static fn ( $phrase ): string => $phrase->text, $focus->extra ),
				'cornerstone' => $focus->cornerstone,
			);
		}

		return Outcome::read( $answer );
	}

	/**
	 * The stored link and image scan of one post.
	 *
	 * @param AnalysisFactory $factory The factory.
	 * @param int             $id      The post ID.
	 */
	private function links( AnalysisFactory $factory, int $id ): Outcome {
		$service  = $factory->links();
		$document = $service->document( $id );

		if ( null === $document ) {
			return Outcome::read(
				array(
					'post_id' => $id,
					'state'   => $service->document_state( $id ),
					'links'   => null,
				)
			);
		}

		return Outcome::read(
			array(
				'post_id' => $id,
				'state'   => $service->document_state( $id ),
				'links'   => array(
					'scanned_at'     => Views::time( $document->scanned_at ),
					'stats'          => $document->stats,
					'outgoing'       => array_map( static fn ( Edge $edge ): array => $edge->to_array(), array_slice( $document->edges, 0, self::MAX_LISTED ) ),
					'inbound'        => array_slice( $document->inbound, 0, self::MAX_LISTED ),
					'inbound_count'  => $document->inbound_count(),
					'inbound_capped' => $document->inbound_capped,
					'images'         => array_slice( $document->images, 0, self::MAX_LISTED ),
				),
			)
		);
	}

	/**
	 * The stored audit findings of one post.
	 *
	 * @param AnalysisFactory $factory The factory.
	 * @param int             $id      The post ID.
	 */
	private function audit_post( AnalysisFactory $factory, int $id ): Outcome {
		$issues = $factory->audit()->post_issues( $id );

		return Outcome::read(
			array(
				'post_id' => $id,
				'audited' => null === $issues ? null : Views::time( $issues->at ),
				'rules'   => null === $issues ? array() : $issues->rules,
			)
		);
	}

	/**
	 * The stored site audit.
	 *
	 * @param AnalysisFactory $factory The factory.
	 */
	private function audit( AnalysisFactory $factory ): Outcome {
		$audit   = $factory->audit();
		$state   = $audit->state();
		$ignored = $audit->ignore_list();

		return Outcome::read(
			array(
				'state'         => $audit->state_kind(),
				'site_findings' => $audit->site_findings(),
				'run'           => null === $state ? null : $state->run,
				'last'          => null === $state ? null : $state->last,
				'history'       => null === $state ? array() : array_slice( $state->history, 0, 12 ),
				'ignored'       => null === $ignored ? null : array(
					'rules'   => $ignored->rules,
					'objects' => $ignored->objects,
				),
				'not_run'       => array( 'checks that need live HTTP requests are not run by the audit' ),
			)
		);
	}

	/**
	 * Saves the focus keyphrases of a post, or validates them.
	 *
	 * @param Actions              $actions The protected actions.
	 * @param int                  $post    The post ID.
	 * @param array<string, mixed> $args    The validated input.
	 * @param bool                 $dry     Whether the call is a dry run.
	 */
	private function focus( Actions $actions, int $post, array $args, bool $dry ): Outcome {
		$primary = $args['primary'];
		$extra   = $args['extra'];
		$corner  = $args['cornerstone'];

		if ( $dry ) {
			$read = Focus::from_input( $primary, $extra, $corner );

			if ( null === $read['focus'] ) {
				$issues = array();

				foreach ( $read['errors'] as $field => $code ) {
					$issues[] = new Issue( (string) $field, (string) $code, 'The value was refused.' );
				}

				return Outcome::refused( Outcome::INVALID, $issues );
			}

			return Outcome::preview(
				array(
					'dry_run' => true,
					'focus'   => array(
						'primary'     => null === $read['focus']->primary ? null : $read['focus']->primary->text,
						'extra'       => array_map( static fn ( $phrase ): string => $phrase->text, $read['focus']->extra ),
						'cornerstone' => $read['focus']->cornerstone,
					),
				)
			);
		}

		$saved = $actions->save_focus( $post, $primary, $extra, $corner );

		return match ( $saved->status ) {
			// A save never runs an analysis in its own call: the answer says what was asked for next (queued, deferred, or skipped with the reason).
			FocusOutcome::SAVED, FocusOutcome::CLEARED => Outcome::done(
				array(
					'result'          => $saved->status,
					'analysis'        => null === $saved->result ? 'none' : $saved->result->status,
					'analysis_reason' => null === $saved->result ? '' : $saved->result->reason,
				)
			),
			FocusOutcome::INVALID => Outcome::refused( Outcome::INVALID, self::focus_issues( $saved->errors ) ),
			FocusOutcome::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			FocusOutcome::NOT_FOUND => Outcome::refused( Outcome::NOT_FOUND ),
			FocusOutcome::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * The issues of a refused focus input: the field and a fixed code.
	 *
	 * @param array<array-key, mixed> $errors Field to code.
	 * @return list<Issue>
	 */
	private static function focus_issues( array $errors ): array {
		$issues = array();

		foreach ( $errors as $field => $code ) {
			$issues[] = new Issue( (string) $field, is_string( $code ) ? $code : 'invalid', 'The value was refused.' );
		}

		return $issues;
	}

	/**
	 * The outcome of an analysis.
	 *
	 * @param AnalysisOutcome $outcome What the action answered.
	 */
	private static function analysis_outcome( AnalysisOutcome $outcome ): Outcome {
		return match ( $outcome->status ) {
			AnalysisOutcome::ANALYZED, AnalysisOutcome::UNCHANGED => Outcome::done(
				array(
					'result'   => $outcome->status,
					'score'    => null === $outcome->result ? null : $outcome->result->score,
					'label'    => null === $outcome->result ? null : $outcome->result->label,
					'coverage' => null === $outcome->result || null === $outcome->result->render ? null : $outcome->result->render->coverage,
				)
			),
			AnalysisOutcome::SKIPPED => Outcome::refused( Outcome::INVALID, array(), false, 'skipped' ),
			AnalysisOutcome::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true, 'policy_unreadable' === $outcome->reason ? 'policy_unreadable' : '' ),
			AnalysisOutcome::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * Reads the analysis policy. The reports permission was asked before this runs and is asked again by the door; the door answers null without it.
	 *
	 * @param Actions $actions The protected actions.
	 */
	private static function policy_get( Actions $actions ): Outcome {
		$view = $actions->analysis_policy();

		return null === $view ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'policy' => $view ) );
	}

	/**
	 * Changes the analysis policy, or (a dry run) says what the change would do. The whole bundle is checked before anything is written, over the revision that was named.
	 *
	 * @param Actions              $actions The protected actions.
	 * @param array<string, mixed> $args    The validated input.
	 * @param bool                 $dry     Whether the call is a dry run.
	 */
	private static function policy_save( Actions $actions, array $args, bool $dry ): Outcome {
		$rules = isset( $args['rules'] ) && is_array( $args['rules'] ) ? array_values( $args['rules'] ) : null;
		$reset = true === ( $args['reset'] ?? false );
		$out   = $actions->analysis_policy_save( $rules, $reset, $args['render_mode'] ?? null, $args['auto'] ?? null, $args['expected_revision'] ?? null, $dry );
		$data  = array(
			'result'  => $out->status,
			'dry_run' => $dry,
			'changed' => $out->changed,
			'policy'  => null === $out->policy ? null : self::policy_data( $out->policy ),
		);

		return match ( $out->status ) {
			PolicyOutcome::SAVED => $dry ? Outcome::preview( $data ) : Outcome::done( $data, count( $out->changed ) ),
			PolicyOutcome::UNCHANGED => $dry ? Outcome::preview( $data ) : Outcome::done( array( 'unchanged' => true ) + $data, 0 ),
			PolicyOutcome::INVALID => Outcome::refused( Outcome::INVALID, self::focus_issues( $out->errors ) ),
			PolicyOutcome::STALE => Outcome::refused( Outcome::STALE, array(), false, 'stale' ),
			PolicyOutcome::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), false, 'policy_unreadable' ),
			PolicyOutcome::UNAVAILABLE => Outcome::refused( Outcome::UNAVAILABLE, array(), false, 'policy_not_wired' ),
			PolicyOutcome::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * The policy in force as the tools hand it out: the identity of the policy and every check with its switch and weight. No text of any post is in it.
	 *
	 * @param EffectivePolicy $policy The policy.
	 * @return array<string, mixed>
	 */
	private static function policy_data( EffectivePolicy $policy ): array {
		$rules = array();

		foreach ( $policy->rules() as $id => $rule ) {
			$rules[] = array(
				'rule'    => $id,
				'enabled' => $rule['enabled'],
				'weight'  => $rule['weight'],
			);
		}

		return array(
			'revision'    => $policy->revision(),
			'digest'      => $policy->digest(),
			'default'     => $policy->is_default(),
			'render_mode' => $policy->render_mode(),
			'auto'        => $policy->auto(),
			'rules'       => $rules,
		);
	}

	/**
	 * The other pages that share the focus keyphrase of a post, as the caller may see them (made on every call, never stored).
	 *
	 * @param Actions $actions The protected actions.
	 * @param int     $post    The post ID.
	 */
	private static function reuse( Actions $actions, int $post ): Outcome {
		$answer = $actions->keyword_reuse( $post );

		return match ( $answer['status'] ) {
			'ok' => Outcome::read(
				array(
					'post_id' => $post,
					'reuse'   => $answer['reuse'],
				)
			),
			Actions::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			default => Outcome::refused( Outcome::NOT_FOUND ),
		};
	}

	/**
	 * The outcome of a link scan: a scan that finds the queue lock taken is busy.
	 *
	 * @param LinkOutcome $outcome What the action answered.
	 */
	private static function link_outcome( LinkOutcome $outcome ): Outcome {
		return match ( $outcome->status ) {
			LinkOutcome::SCANNED, LinkOutcome::UNCHANGED => Outcome::done(
				array(
					'result' => $outcome->status,
					'stats'  => $outcome->stats,
				)
			),
			LinkOutcome::SKIPPED => Outcome::refused( Outcome::INVALID, array(), false, 'skipped' ),
			LinkOutcome::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
			LinkOutcome::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			default => Actions::BUSY === $outcome->reason ? Outcome::refused( Outcome::BUSY, array(), false, Actions::BUSY ) : Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * The outcome of ignoring or restoring an audit finding.
	 *
	 * @param string $status An AuditService::IGNORE_ word, or Actions::FORBIDDEN.
	 */
	private static function ignored( string $status ): Outcome {
		return match ( $status ) {
			AuditService::IGNORE_SAVED => Outcome::done( array( 'result' => $status ) ),
			AuditService::IGNORE_INVALID => Outcome::refused( Outcome::INVALID ),
			AuditService::IGNORE_FULL => Outcome::refused( Outcome::BLOCKED, array(), true, 'ignore_full' ),
			AuditService::IGNORE_BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
			Actions::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * The outcome of starting a job.
	 *
	 * @param array{status: string, job: Job|null} $answer What the action answered.
	 */
	private static function started( array $answer ): Outcome {
		return match ( $answer['status'] ) {
			QueueService::STARTED => Outcome::done( array( 'job' => null === $answer['job'] ? null : Views::job( $answer['job'] ) ) ),
			QueueService::ALREADY => Outcome::refused( Outcome::BUSY, array(), false, 'already_active' ),
			QueueService::INVALID, QueueService::UNSUPPORTED => Outcome::refused( Outcome::INVALID, array(), false, $answer['status'] ),
			QueueService::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
			Actions::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * The outcome of cancelling a job.
	 *
	 * @param string $status A QueueService word, or Actions::FORBIDDEN.
	 */
	private static function cancelled( string $status ): Outcome {
		return match ( $status ) {
			QueueService::CANCELLED, QueueService::REQUESTED => Outcome::done( array( 'result' => $status ) ),
			QueueService::UNKNOWN => Outcome::refused( Outcome::NOT_FOUND ),
			QueueService::FINISHED => Outcome::refused( Outcome::BLOCKED, array(), false, 'already_finished' ),
			Actions::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * The outcome of continuing a failed job.
	 *
	 * @param string $status A QueueService word, or Actions::FORBIDDEN.
	 */
	private static function retried( string $status ): Outcome {
		return match ( $status ) {
			QueueService::QUEUED => Outcome::done( array( 'result' => $status ) ),
			QueueService::UNKNOWN => Outcome::refused( Outcome::NOT_FOUND ),
			QueueService::NOT_FAILED, QueueService::RETRY_LIMIT => Outcome::refused( Outcome::BLOCKED, array(), false, $status ),
			Actions::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * The outcome of running one batch.
	 *
	 * @param TickResult|null $tick What the action answered, null when the caller may not do site-wide work.
	 */
	private static function ticked( ?TickResult $tick ): Outcome {
		if ( null === $tick ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		return match ( $tick->outcome ) {
			TickResult::RAN, TickResult::IDLE => Outcome::done(
				array(
					'outcome'    => $tick->outcome,
					'job_id'     => '' === $tick->job_id ? null : $tick->job_id,
					'job_status' => '' === $tick->job_status ? null : $tick->job_status,
					'processed'  => $tick->processed,
					'more'       => $tick->more,
				),
				$tick->processed
			),
			TickResult::BUSY => Outcome::refused( Outcome::BUSY, array(), false, Actions::BUSY ),
			TickResult::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * The outcome of clearing a damaged queue.
	 *
	 * @param bool|null $cleared Whether a damaged queue was cleared, null when the caller may not do site-wide work.
	 */
	private static function reset( ?bool $cleared ): Outcome {
		return null === $cleared ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::done( array( 'cleared' => $cleared ), $cleared ? 1 : 0 );
	}
}
