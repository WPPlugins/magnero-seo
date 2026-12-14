<?php
/**
 * The queue handler of the site audit.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\Audit\AuditSummary;
use MagneroSEO\Infrastructure\Queue\Batch;
use MagneroSEO\Infrastructure\Queue\Budget;
use MagneroSEO\Infrastructure\Queue\Handler;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;

/**
 * Audits every public post from stored facts, a bounded batch at a time (ANA-06): the findings of each post are stored with the post,
 * and the counts of the batch are added to the audit state once (the batch carries the cursor it started from, so a replay after a
 * crash is not counted twice). When the last post is audited the run is finished: it becomes the "last run", with the site-level
 * findings of that moment, and one line is added to the history.
 *
 * A post whose findings could not be stored is counted as failed and is not counted in the findings, so the counts always match what
 * is stored. Counters: audited, clean, critical, warning, info (findings by severity), ignored, failed, blocked.
 */
final class SiteAuditHandler implements Handler {

	public const TYPE = 'site-audit';

	/**
	 * Creates the handler.
	 *
	 * @param AuditService  $service Audits one post and keeps the state.
	 * @param PostScanner   $scanner Reads the next posts.
	 * @param ObjectSupport $support Supported post types.
	 */
	public function __construct(
		private readonly AuditService $service,
		private readonly PostScanner $scanner,
		private readonly ObjectSupport $support,
	) {
	}

	/**
	 * The job type.
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * The audit takes no parameters.
	 *
	 * @param array<string, int|bool|string> $params Requested parameters.
	 * @return array<string, int|bool|string>|null
	 */
	public function params( array $params ): ?array {
		return array() === $params ? array() : null;
	}

	/**
	 * The first checkpoint and the number of posts to audit.
	 *
	 * @param array<string, int|bool|string> $params Normalised parameters.
	 * @return array{cursor: int, stage: string, total: int|null}
	 */
	public function begin( array $params ): array {
		return array(
			'cursor' => 0,
			'stage'  => 'audit',
			'total'  => $this->scanner->count( $this->support->post_types() ),
		);
	}

	/**
	 * Audits the next posts.
	 *
	 * @param Job    $job    The job.
	 * @param Budget $budget What this batch may spend.
	 */
	public function process( Job $job, Budget $budget ): Batch {
		$run = $this->service->ensure_run( $job->id );

		if ( 'finished' === $run ) {
			return Batch::ok( true, $job->cursor, $job->stage, 0 );
		}

		$ignore = $this->service->ignore_list();

		if ( 'failed' === $run || null === $ignore ) {
			return Batch::failed( 'state_unreadable' );
		}

		$asked = $budget->items();
		$posts = $this->scanner->next( $this->support->post_types(), $job->cursor, $asked );

		$delta    = AuditSummary::blank();
		$counters = array();
		$handled  = 0;
		$cursor   = $job->cursor;

		foreach ( $posts as $post ) {
			if ( ! $budget->has_room( $handled ) ) {
				break;
			}

			$audited = $this->service->audit_post( $post, $ignore );

			if ( 'audited' === $audited['status'] ) {
				$delta = $delta->merge( $audited['summary'] );
			} else {
				$counters[ $audited['status'] ] = ( $counters[ $audited['status'] ] ?? 0 ) + 1;
			}

			$cursor = (int) $post->ID;
			++$handled;
		}

		if ( $cursor > $job->cursor && ! $this->service->merge_batch( $job->id, $job->cursor, $cursor, $delta ) ) {
			return Batch::failed( 'state_not_saved' );
		}

		$counters = array_merge( $counters, self::counters( $delta ) );

		$fetched = count( $posts );

		if ( $fetched === $handled && $fetched < $asked ) {
			return $this->service->finish_run( $job->id )
				? Batch::ok( true, $cursor, $job->stage, $handled, $counters )
				: Batch::failed( 'state_not_saved' );
		}

		return Batch::ok( false, $cursor, $job->stage, $handled, $counters );
	}

	/**
	 * The job counters of a batch summary.
	 *
	 * @param AuditSummary $delta The counts of the batch.
	 * @return array<string, int>
	 */
	private static function counters( AuditSummary $delta ): array {
		$totals = $delta->severity_totals();
		$out    = array(
			'audited'  => $delta->posts,
			'clean'    => $delta->clean,
			'critical' => $totals['critical'],
			'warning'  => $totals['warning'],
			'info'     => $totals['info'],
			'ignored'  => $delta->ignored,
		);

		return array_filter( $out, static fn ( int $count ): bool => $count > 0 );
	}
}
