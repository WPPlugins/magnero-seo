<?php
/**
 * Runs one type of job.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

/**
 * The worker of one job type. It owns what a batch does; the queue owns locking, checkpoints, retries and cancellation.
 * process() must be safe to run again for the same checkpoint (a crash can repeat a batch): it writes results idempotently and
 * reports increments, never totals.
 */
interface Handler {

	/**
	 * The job type this handler runs: lower-case letters, digits and hyphens.
	 */
	public function type(): string;

	/**
	 * The parameters of a new job, validated and normalised, or null when they are not acceptable.
	 *
	 * @param array<string, int|bool|string> $params Requested parameters.
	 * @return array<string, int|bool|string>|null
	 */
	public function params( array $params ): ?array;

	/**
	 * Where a new job starts and how much there is to do. Runs once, when the job is created.
	 *
	 * @param array<string, int|bool|string> $params Normalised parameters.
	 * @return array{cursor: int, stage: string, total: int|null}
	 */
	public function begin( array $params ): array;

	/**
	 * Handles the next items from the checkpoint of the job, within the budget.
	 *
	 * @param Job    $job    The job with its checkpoint.
	 * @param Budget $budget What this batch may spend.
	 */
	public function process( Job $job, Budget $budget ): Batch;
}
