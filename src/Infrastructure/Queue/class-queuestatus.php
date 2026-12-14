<?php
/**
 * A read-only picture of the queue for a screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

use MagneroSEO\Domain\Analysis\Document;

/**
 * The jobs, the state of the stored queue (Document constant: current, absent, newer, invalid, or JobList::UNKNOWN_FIELDS), the time of the
 * next requested tick and whether ticks happen by themselves.
 *
 * Three kinds of queue that is not usable are told apart, because only one of them may be cleared: a DAMAGED queue (invalid) can be cleared; a queue of a
 * LATER VERSION (newer) and a queue that has FIELDS this build does not know (unknown fields) belong to a later build, and are left exactly as they are: not read,
 * not written, not removed, and never offered for clearing (is_resettable() and is_foreign()).
 */
final class QueueStatus {

	/**
	 * Creates the picture.
	 *
	 * @param string          $state     Document::ABSENT, CURRENT, NEWER or INVALID, or JobList::UNKNOWN_FIELDS.
	 * @param array<int, Job> $jobs      The jobs, oldest first.
	 * @param int|null        $next_tick Unix time of the next requested tick, null when none.
	 * @param bool            $automatic Whether ticks happen by themselves.
	 * @param int             $now       Unix time of the picture.
	 */
	public function __construct(
		public readonly string $state,
		public readonly array $jobs,
		public readonly ?int $next_tick,
		public readonly bool $automatic,
		public readonly int $now,
	) {
	}

	/**
	 * Whether the stored queue can be used.
	 */
	public function is_usable(): bool {
		return Document::CURRENT === $this->state || Document::ABSENT === $this->state;
	}

	/**
	 * Whether the stored queue is damaged, so that clearing it is something a screen may offer (a queue of a later version, or with fields of a later build, is not damaged and is never offered).
	 */
	public function is_resettable(): bool {
		return Document::INVALID === $this->state;
	}

	/**
	 * Whether the stored queue was written by a later build: its version is later (newer), or a job has a field this build does not know (unknown fields). It is left exactly as it is.
	 */
	public function is_foreign(): bool {
		return Document::NEWER === $this->state || JobList::UNKNOWN_FIELDS === $this->state;
	}

	/**
	 * The newest job of a type, null when none.
	 *
	 * @param string $type Handler type.
	 */
	public function latest( string $type ): ?Job {
		$found = null;

		foreach ( $this->jobs as $job ) {
			if ( $job->type === $type && ( null === $found || $job->created >= $found->created ) ) {
				$found = $job;
			}
		}

		return $found;
	}

	/**
	 * The jobs of a type, newest first.
	 *
	 * @param string $type Handler type.
	 * @return list<Job>
	 */
	public function history( string $type ): array {
		$jobs = array_values( array_filter( $this->jobs, static fn ( Job $job ): bool => $job->type === $type ) );

		usort( $jobs, static fn ( Job $a, Job $b ): int => $b->created <=> $a->created );

		return $jobs;
	}

	/**
	 * Whether a tick is overdue: a job is waiting to run and the next requested tick is missing or in the past.
	 */
	public function is_overdue(): bool {
		foreach ( $this->jobs as $job ) {
			if ( $job->is_active() && $job->next_run <= $this->now && ( null === $this->next_tick || $this->next_tick < $this->now - 60 ) ) {
				return true;
			}
		}

		return false;
	}
}
