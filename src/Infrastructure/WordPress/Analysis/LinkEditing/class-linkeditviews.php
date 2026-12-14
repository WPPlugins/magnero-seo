<?php
/**
 * Plain-array views of link editing objects, for the tools and the screens.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\LinkEditing\Fingerprint;
use MagneroSEO\Domain\Analysis\LinkEditing\ObjectRow;
use MagneroSEO\Domain\Analysis\LinkEditing\Operation;
use MagneroSEO\Domain\Analysis\LinkEditing\Rule;
use MagneroSEO\Domain\Analysis\LinkEditing\RuleSet;

/**
 * Small static builders that turn a plan, an operation or a rule into the bounded array a tool answers with. They copy fixed fields only: nothing here holds a whole body,
 * an option name, an address typed by a person (other than the target of the preview that is shown back to its author), a query or the message of an exception. The
 * fragments of a preview are the one place a few bytes of a post's text appear, and only for posts the current user may edit.
 */
final class LinkEditViews {

	/**
	 * The time of a Unix timestamp as UTC text, null for none.
	 *
	 * @param int $time Unix time, 0 for none.
	 */
	public static function time( int $time ): ?string {
		return $time < 1 ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * A preview.
	 *
	 * @param Plan           $plan      The plan.
	 * @param Operation|null $operation The stored operation, null for a dry run.
	 * @return array<string, mixed>
	 */
	public static function plan( Plan $plan, ?Operation $operation ): array {
		$objects = array();

		foreach ( $plan->rows as $row ) {
			$shown = $plan->display[ $row->post ] ?? array(
				'title'     => '',
				'edit'      => '',
				'fragments' => array(),
			);

			$objects[] = self::row( $row ) + array(
				'title'     => $shown['title'],
				'fragments' => $shown['fragments'],
			);
		}

		return array(
			'operation_id'  => null === $operation ? null : $operation->id,
			'revision'      => null === $operation ? null : $operation->revision,
			'expires_at'    => null === $operation ? null : self::time( $operation->expires ),
			'digest'        => $plan->digest,
			'planned'       => $plan->planned(),
			'edits'         => $plan->edits(),
			'journal_bytes' => $plan->bytes,
			'more'          => $plan->more,
			'found'         => $plan->found,
			'capped'        => $plan->capped,
			'target'        => null === $plan->target ? null : array(
				'post_id' => $plan->target->id,
				'title'   => $plan->target->title,
				'url'     => $plan->target->url,
			),
			'problems'      => $plan->problems,
			'objects'       => $objects,
		);
	}

	/**
	 * One operation, with its posts when asked.
	 *
	 * @param Operation                  $op     The operation.
	 * @param array<int, ObjectRow>|null $rows   The rows to list (the ones the user may see); null to leave the list out.
	 * @param int                        $hidden How many posts of the operation the user may not see.
	 * @param array<string, mixed>       $job    The queue job of the operation (Views::job()), empty for none.
	 * @return array<string, mixed>
	 */
	public static function operation( Operation $op, ?array $rows, int $hidden, array $job = array() ): array {
		$request = $op->request();
		$view    = array(
			'operation_id' => $op->id,
			'kind'         => $op->kind,
			'status'       => $op->status,
			'revision'     => $op->revision,
			'digest'       => $op->digest,
			'created_at'   => self::time( $op->created ),
			'updated_at'   => self::time( $op->updated ),
			'expires_at'   => self::time( $op->expires ),
			'counts'       => $op->counts(),
			'promised'     => $op->promised(),
			'running'      => $op->is_running(),
			'rows_hidden'  => $hidden,
			'job'          => $job,
		);

		if ( null !== $request ) {
			$view['request'] = array(
				'source_mode' => $request->source_mode,
				'phrase'      => $request->phrase,
				'case'        => $request->case,
				'max'         => $request->max,
				'rule_ids'    => $request->rule_ids,
				'old'         => $request->old,
				'new'         => $request->new,
			);
		}

		if ( null !== $rows ) {
			$view['objects'] = array_map( array( self::class, 'row' ), $rows );
		}

		return $view;
	}

	/**
	 * One post of an operation.
	 *
	 * @param ObjectRow $row The row.
	 * @return array<string, mixed>
	 */
	public static function row( ObjectRow $row ): array {
		return array(
			'post_id'     => $row->post,
			'state'       => $row->state,
			'code'        => $row->code,
			'edits'       => $row->edits,
			'before'      => '' === $row->before ? null : Fingerprint::short( $row->before ),
			'after'       => '' === $row->after ? null : Fingerprint::short( $row->after ),
			'undo'        => $row->undo,
			'undo_code'   => $row->undo_code,
			'skipped'     => $row->skips,
			'targets'     => $row->targets,
			'recorded_at' => self::time( $row->time ),
		);
	}

	/**
	 * One rule.
	 *
	 * @param Rule $rule The rule.
	 * @return array<string, mixed>
	 */
	public static function rule( Rule $rule ): array {
		return array(
			'id'      => $rule->id,
			'phrase'  => $rule->phrase,
			'post_id' => $rule->target,
			'case'    => $rule->case,
			'mode'    => $rule->mode,
			'max'     => $rule->max,
			'enabled' => $rule->enabled,
		);
	}

	/**
	 * The rules and their site-wide settings.
	 *
	 * @param RuleSet $set The rule set.
	 * @return array<string, mixed>
	 */
	public static function rules( RuleSet $set ): array {
		return array(
			'revision'   => $set->revision,
			'updated_at' => self::time( $set->updated ),
			'render'     => $set->render,
			'render_max' => $set->render_max,
			'per_target' => $set->per_target,
			'rules'      => array_map( array( self::class, 'rule' ), $set->rules ),
		);
	}
}
