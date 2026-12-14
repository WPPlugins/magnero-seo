<?php
/**
 * The queue handler of the propagation of schema changes to the sitemap lastmod.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Infrastructure\Queue\Batch;
use MagneroSEO\Infrastructure\Queue\Budget;
use MagneroSEO\Infrastructure\Queue\Handler;
use MagneroSEO\Infrastructure\Queue\Job;

/**
 * The one job type of this family in the shared queue. The tasks are in the working document of the propagation (PropagationState), which is the truth; the job only gives them time: a batch
 * works the first task that is not paused (Propagation::run()) and the job is done when none is left. It takes no parameters, so a job that was started twice by two requests is one job (the queue
 * allows one active job of a type), and a batch that is replayed after a crash resumes from the position the task holds and counts nothing twice.
 */
final class PropagationHandler implements Handler {

	public const TYPE = 'schema-propagation';

	/**
	 * Creates the handler.
	 *
	 * @param Propagation $propagation The work.
	 */
	public function __construct( private readonly Propagation $propagation ) {
	}

	/**
	 * The job type.
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * The job takes no parameters.
	 *
	 * @param array<string, int|bool|string> $params Requested parameters.
	 * @return array<string, int|bool|string>|null
	 */
	public function params( array $params ): ?array {
		return array() === $params ? array() : null;
	}

	/**
	 * The first checkpoint: nothing done, and the total is not known (the tasks say what is left).
	 *
	 * @param array<string, int|bool|string> $params Normalised parameters.
	 * @return array{cursor: int, stage: string, total: int|null}
	 */
	public function begin( array $params ): array {
		return array(
			'cursor' => 0,
			'stage'  => 'idle',
			'total'  => null,
		);
	}

	/**
	 * Runs one batch.
	 *
	 * @param Job    $job    The job.
	 * @param Budget $budget What the batch may spend.
	 */
	public function process( Job $job, Budget $budget ): Batch {
		return $this->propagation->run( $job, $budget );
	}
}
