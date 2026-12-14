<?php
/**
 * The management service of the propagation of schema changes: status, cancel and resume, for the people who may manage the templates.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

/**
 * What a screen or a tool of the SETTINGS permission can do about the work that carries a change of the schema output to the sitemap dates: read what waits and what the last piece did (status), end a task
 * (cancel) and let a paused task run again (resume). It carries its own authorization (the SETTINGS permission, the one of the template library: a task is the consequence of a template commit or of the
 * schema switch), reads and writes through Propagator only, and adds no rule of its own: every answer is a Result of the family, with the fixed words of the work as data. Nothing in an answer is the
 * text of a post, a value of a template or a secret.
 */
final class PropagationManagement {

	/**
	 * Creates the service.
	 *
	 * @param Propagator $propagator The door to the work.
	 * @param Rights     $rights     Who may do what.
	 */
	public function __construct( private readonly Propagator $propagator, private readonly Rights $rights ) {
	}

	/**
	 * What waits, what the last task did and the job that works it.
	 */
	public function status(): Result {
		if ( ! $this->rights->settings() ) {
			return new Result( Result::FORBIDDEN );
		}

		return new Result( Result::OK, array(), '', $this->propagator->status() );
	}

	/**
	 * Ends a task for good: what it did stays done, what it did not do is settled by the next event of each page.
	 *
	 * @param string $task_id The identifier of the task (from status()).
	 */
	public function cancel( string $task_id ): Result {
		if ( ! $this->rights->settings() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->answered( $this->propagator->cancel( $task_id ) );
	}

	/**
	 * Lets the paused tasks (or one of them) run again.
	 *
	 * @param string $task_id The identifier of the task, an empty text for every paused task.
	 */
	public function resume( string $task_id = '' ): Result {
		if ( ! $this->rights->settings() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->answered( $this->propagator->resume( $task_id ) );
	}

	/**
	 * The Result of a word of the work.
	 *
	 * @param string $word "cancelled", "resumed", "waiting", "nothing", "unknown", "refused" or "failed".
	 */
	private function answered( string $word ): Result {
		$data = array( 'outcome' => $word ) + $this->propagator->status();

		return match ( $word ) {
			'cancelled', 'resumed', 'waiting' => new Result( Result::OK, array(), '', $data ),
			'nothing' => new Result( Result::UNCHANGED, array(), '', $data ),
			'unknown' => new Result( Result::NOT_FOUND ),
			'refused' => new Result( Result::BLOCKED ),
			default => new Result( Result::FAILED ),
		};
	}
}
