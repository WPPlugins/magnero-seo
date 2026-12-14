<?php
/**
 * Plain-array views of the objects the tools show.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Prefs;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\Queue\QueueStatus;

/**
 * Small static builders that turn a service object into the bounded array a tool answers with. They copy fixed fields only: a view never holds a
 * stored document as a whole, an option name, a secret, an address of a visitor or the text of an exception.
 */
final class Views {

	/**
	 * The most jobs a view lists.
	 */
	public const MAX_JOBS = 12;

	/**
	 * One job: its status and progress, never its parameters.
	 *
	 * @param Job $job The job.
	 * @return array<string, mixed>
	 */
	public static function job( Job $job ): array {
		return array(
			'id'          => $job->id,
			'type'        => $job->type,
			'status'      => $job->status,
			'stage'       => $job->stage,
			'processed'   => $job->processed,
			'total'       => $job->total,
			'counters'    => $job->counters,
			'attempts'    => $job->attempts,
			'retries'     => $job->retries,
			'error'       => $job->error,
			'cancelling'  => $job->cancel,
			'created_at'  => self::time( $job->created ),
			'updated_at'  => self::time( $job->updated ),
			'finished_at' => self::time( $job->finished ),
		);
	}

	/**
	 * The queue: its state, the next tick and the newest jobs (at most MAX_JOBS, newest first).
	 *
	 * @param QueueStatus $status The queue status.
	 * @return array<string, mixed>
	 */
	public static function queue( QueueStatus $status ): array {
		$jobs = $status->jobs;

		usort( $jobs, static fn ( Job $a, Job $b ): int => $b->created <=> $a->created );

		return array(
			'state'     => $status->state,
			'usable'    => $status->is_usable(),
			'automatic' => $status->automatic,
			'overdue'   => $status->is_overdue(),
			'next_tick' => null === $status->next_tick ? null : self::time( $status->next_tick ),
			'jobs'      => array_map( array( self::class, 'job' ), array_slice( $jobs, 0, self::MAX_JOBS ) ),
		);
	}

	/**
	 * The switches of the server.
	 *
	 * @param Prefs  $prefs The preferences.
	 * @param string $state The state of the stored value (Prefs::ABSENT, CURRENT, NEWER or INVALID).
	 * @return array<string, mixed>
	 */
	public static function prefs( Prefs $prefs, string $state ): array {
		return array(
			'enabled'    => $prefs->enabled,
			'writes'     => $prefs->writes,
			'revision'   => $prefs->revision,
			'state'      => $state,
			'updated_at' => '' === $prefs->updated_at ? null : $prefs->updated_at,
		);
	}

	/**
	 * Issues as fixed arrays (path, code, sentence); never the refused value.
	 *
	 * @param Issue[] $issues The issues.
	 * @return list<array<string, string>>
	 */
	public static function issues( array $issues ): array {
		return array_map( static fn ( Issue $issue ): array => $issue->to_array(), $issues );
	}

	/**
	 * A Unix time as UTC text, null for 0 (never).
	 *
	 * @param int $time Unix time.
	 */
	public static function time( int $time ): ?string {
		return $time > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $time ) : null;
	}
}
