<?php
/**
 * The stored list of jobs: the active ones and a short history.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

use MagneroSEO\Domain\Analysis\Document;

/**
 * The whole queue document {"v":2,"jobs":[...]}: every active job and the newest finished ones, at most MAX_JOBS in all, so
 * the option cannot grow with the number of runs or the size of the site (counters and cursors are numbers, never lists).
 * Reading fails closed: a document of a newer version or one that is not exactly a queue document is reported as such and
 * is never replaced by this build.
 *
 * Versions. The first version is the document before the run generation of a job existed (Job): its jobs have no "rg". It is read without loss (every job is at
 * generation 0) and every write of this build is a document of the second version, so a build that only knows the first version reads it as "newer" and leaves it
 * exactly as it is, instead of dropping the generation by a write of its own. A document of a later version is NEWER: not read, not written, not removed.
 *
 * Unknown fields. A job that has a key this build does not know, or a document that has a key beside "v" and "jobs", is the work of a later build (or of a hand that wrote a field
 * this build would lose by rewriting the document): the queue is in the state UNKNOWN_FIELDS, with no list. It is not damaged: nothing may remove it (Jobs::reset_invalid() removes only a damaged queue), nothing may write over it (Jobs::update()
 * answers "blocked" for a queue with no list), and it is not offered for clearing. The state is looked for in every job before any job is judged, so a queue with one job that
 * is damaged and one that has a field of a later build is the second: the damaged one cannot be the reason to remove the other.
 */
final class JobList {

	public const VERSION = 2;

	/**
	 * The state of a queue document that has a job with a key this build does not know (a state beside the constants of Document: current, absent, newer, invalid).
	 */
	public const UNKNOWN_FIELDS = 'unknown_fields';

	/**
	 * Most jobs kept: the active ones and the newest history.
	 */
	public const MAX_JOBS = 12;

	/**
	 * Creates the list.
	 *
	 * @param array<int, Job> $jobs The jobs, oldest first.
	 */
	private function __construct( private readonly array $jobs ) {
	}

	/**
	 * A list of jobs.
	 *
	 * @param array<int, Job> $jobs The jobs.
	 */
	public static function of( array $jobs ): self {
		return new self( $jobs );
	}

	/**
	 * What a stored value is, and its list when it is a current document.
	 *
	 * @param mixed $raw Stored value, null when absent.
	 * @return array{state: string, list: self|null} The state (a Document constant, or UNKNOWN_FIELDS) and the list; the list of an absent document is empty, and there is none for any state but absent and current.
	 */
	public static function read( mixed $raw ): array {
		$document = Document::decode( $raw, self::VERSION );

		if ( Document::ABSENT === $document['state'] ) {
			return array(
				'state' => Document::ABSENT,
				'list'  => new self( array() ),
			);
		}

		if ( Document::CURRENT !== $document['state'] ) {
			return array(
				'state' => $document['state'],
				'list'  => null,
			);
		}

		// A key of the document itself that this build does not know (beside the version and the jobs) is a field of a later build as well, and is left exactly as it is: every write replaces the
		// whole document, so the key would be lost. It is looked for before anything else of the document is judged.
		if ( array() !== array_diff_key( $document['data'], array_flip( array( 'v', 'jobs' ) ) ) ) {
			return array(
				'state' => self::UNKNOWN_FIELDS,
				'list'  => null,
			);
		}

		$stored = $document['data']['jobs'] ?? null;
		$jobs   = array();

		if ( ! is_array( $stored ) || ! array_is_list( $stored ) || count( $stored ) > self::MAX_JOBS ) {
			return array(
				'state' => Document::INVALID,
				'list'  => null,
			);
		}

		// A job of a later build is looked for first, in every job, so that nothing damaged next to it can make the queue one that may be removed.
		foreach ( $stored as $item ) {
			if ( Job::has_unknown_fields( $item ) ) {
				return array(
					'state' => self::UNKNOWN_FIELDS,
					'list'  => null,
				);
			}
		}

		foreach ( $stored as $item ) {
			$job = Job::from_array( $item );

			if ( null === $job ) {
				return array(
					'state' => Document::INVALID,
					'list'  => null,
				);
			}

			$jobs[] = $job;
		}

		return array(
			'state' => Document::CURRENT,
			'list'  => new self( $jobs ),
		);
	}

	/**
	 * The jobs, oldest first.
	 *
	 * @return list<Job>
	 */
	public function jobs(): array {
		return $this->jobs;
	}

	/**
	 * A job by id.
	 *
	 * @param string $id Job id.
	 */
	public function find( string $id ): ?Job {
		foreach ( $this->jobs as $job ) {
			if ( $job->id === $id ) {
				return $job;
			}
		}

		return null;
	}

	/**
	 * The active job of a type, if any.
	 *
	 * @param string $type Handler type.
	 */
	public function active( string $type ): ?Job {
		foreach ( $this->jobs as $job ) {
			if ( $job->type === $type && $job->is_active() ) {
				return $job;
			}
		}

		return null;
	}

	/**
	 * The newest job of a type (active or finished), if any.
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
	 * A copy with the job replaced (same id) or appended, and the oldest finished jobs dropped above MAX_JOBS.
	 *
	 * @param Job $job The job.
	 */
	public function with_job( Job $job ): self {
		$jobs  = array();
		$found = false;

		foreach ( $this->jobs as $existing ) {
			if ( $existing->id === $job->id ) {
				$jobs[] = $job;
				$found  = true;
			} else {
				$jobs[] = $existing;
			}
		}

		if ( ! $found ) {
			$jobs[] = $job;
		}

		$excess = count( $jobs ) - self::MAX_JOBS;

		while ( $excess > 0 ) {
			$drop = null;

			foreach ( $jobs as $index => $candidate ) {
				if ( ! $candidate->is_active() && $candidate->id !== $job->id && ( null === $drop || $candidate->created < $jobs[ $drop ]->created ) ) {
					$drop = $index;
				}
			}

			if ( null === $drop ) {
				break;
			}

			array_splice( $jobs, $drop, 1 );
			--$excess;
		}

		return new self( $jobs );
	}

	/**
	 * The stored document, or null when it cannot be encoded.
	 */
	public function to_document(): ?string {
		return Document::encode(
			array(
				'v'    => self::VERSION,
				'jobs' => array_map( static fn ( Job $job ): array => $job->to_array(), $this->jobs ),
			)
		);
	}
}
