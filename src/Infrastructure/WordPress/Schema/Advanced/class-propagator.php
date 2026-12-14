<?php
/**
 * The door to the propagation of schema changes: the work and the queue that gives it time.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\Schema\Advanced\TemplateDocument;

/**
 * What the template storage, the events of the site and the management services talk to: Propagation (which writes and works the tasks) together with PropagationQueue (which gives the work a
 * job of the shared queue). An announcement that stored a task starts the job (one active job of a type is all the queue allows, so announcing twice is one job); when the job could not be started the
 * word is WAITING: the task is stored and runs as soon as a job is started again (resume(), or the next announcement). Starting a job writes one entry of the job document and asks for a tick; it never
 * walks a post, so announcing is as cheap as a write.
 *
 * It decides nothing: every word comes from Propagation, with WAITING as the only one it adds. It authorizes nothing either (the callers do: the storage is the commit of a person who held the SETTINGS
 * permission, the events are the system, the management service asks the right).
 */
final class Propagator {

	/**
	 * A task is stored, but no job of the queue could be started for it.
	 */
	public const WAITING = 'waiting';

	/**
	 * Creates the door.
	 *
	 * @param Propagation      $propagation The work.
	 * @param PropagationQueue $queue       The queue that gives it time.
	 */
	public function __construct( private readonly Propagation $propagation, private readonly PropagationQueue $queue ) {
	}

	/**
	 * Hooks the tick of the queue. It creates no work.
	 */
	public function register(): void {
		$this->queue->register();
	}

	/**
	 * A commit of the template library (see Propagation::announce_library()).
	 *
	 * @param TemplateDocument $before The library before the commit.
	 * @param TemplateDocument $after  The library after.
	 * @param int              $at     The time of the commit, Unix seconds.
	 * @return string QUEUED, WAITING, NOTHING, SCHEMA_OFF, REFUSED, OVER_CAPACITY or FAILED.
	 */
	public function announce_library( TemplateDocument $before, TemplateDocument $after, int $at ): string {
		return $this->started( $this->propagation->announce_library( $before, $after, $at ) );
	}

	/**
	 * A switch of the schema module (see Propagation::announce_switch()).
	 *
	 * @param bool $on The new state.
	 * @param int  $at The time of the switch, Unix seconds.
	 * @return string QUEUED, WAITING, REFUSED, OVER_CAPACITY or FAILED.
	 */
	public function announce_switch( bool $on, int $at ): string {
		return $this->started( $this->propagation->announce_switch( $on, $at ) );
	}

	/**
	 * A term that is about to be deleted (see Propagation::announce_terms()).
	 *
	 * @param int    $term_id  The term ID.
	 * @param string $taxonomy The taxonomy slug.
	 * @param int    $at       The time, Unix seconds.
	 * @return string QUEUED, WAITING, NOTHING, SCHEMA_OFF, REFUSED, OVER_CAPACITY or FAILED.
	 */
	public function announce_terms( int $term_id, string $taxonomy, int $at ): string {
		return $this->started( $this->propagation->announce_terms( $term_id, $taxonomy, $at ) );
	}

	/**
	 * Whether the pages whose terms of a taxonomy change are pages whose templates may change.
	 *
	 * @param string $taxonomy The taxonomy slug.
	 */
	public function watches( string $taxonomy ): bool {
		return $this->propagation->watches( $taxonomy );
	}

	/**
	 * Settles one page whose terms changed against its record.
	 *
	 * @param int $post_id The post ID.
	 * @return string The answer of the tracker.
	 */
	public function settle( int $post_id ): string {
		return $this->propagation->settle( $post_id );
	}

	/**
	 * The state of the work and of its job, as plain data: no post, template or value is in it.
	 *
	 * @return array{state: string, schema: bool, tasks: list<array<string, mixed>>, last: array<string, mixed>|null, job: array{status: string, error: string, updated: int}|null}
	 */
	public function status(): array {
		$job = $this->queue->latest();

		return $this->propagation->status() + array(
			'job' => null === $job ? null : array(
				'status'  => $job->status,
				'error'   => $job->error,
				'updated' => $job->updated,
			),
		);
	}

	/**
	 * Ends a task for good (see Propagation::cancel()).
	 *
	 * @param string $id The identifier of the task.
	 * @return string "cancelled", "unknown", "refused" or "failed".
	 */
	public function cancel( string $id ): string {
		return $this->propagation->cancel( $id );
	}

	/**
	 * Lets the paused tasks run again and makes sure a job is waiting to run them (see Propagation::resume()).
	 *
	 * @param string $id The identifier of the task, an empty text for every paused task.
	 * @return string "resumed", "waiting" (made runnable, but no job could be started), "nothing", "unknown", "refused" or "failed".
	 */
	public function resume( string $id = '' ): string {
		$word = $this->propagation->resume( $id );

		if ( 'resumed' !== $word ) {
			return $word;
		}

		return $this->queue->start() ? 'resumed' : self::WAITING;
	}

	/**
	 * Starts the job for a task that was stored: QUEUED stays QUEUED when a job is active afterwards, and is WAITING when none could be started. Every other word is not a task.
	 *
	 * @param string $word The word Propagation answered.
	 */
	private function started( string $word ): string {
		if ( Propagation::QUEUED !== $word ) {
			return $word;
		}

		return $this->queue->start() ? Propagation::QUEUED : self::WAITING;
	}
}
