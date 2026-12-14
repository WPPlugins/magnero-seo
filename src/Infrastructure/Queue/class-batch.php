<?php
/**
 * The outcome of one batch of a job.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

/**
 * What a handler reports after one batch: the new checkpoint (cursor, stage), how many items it handled, counter increments,
 * and whether the job is done; or a failure code. A batch that is not done and handled nothing is a stall and counts as a failed
 * attempt, so a handler cannot loop forever.
 */
final class Batch {

	/**
	 * Creates the outcome; ok() and failed() are the way in.
	 *
	 * @param bool               $done      Whether the job has no more work.
	 * @param int                $cursor    New cursor.
	 * @param string             $stage     New stage.
	 * @param int                $processed Items handled in this batch.
	 * @param array<string, int> $counters  Counter increments.
	 * @param int|null           $total     New expected total, null to keep it.
	 * @param string             $error     Failure code, empty on success.
	 */
	private function __construct(
		public readonly bool $done,
		public readonly int $cursor,
		public readonly string $stage,
		public readonly int $processed,
		public readonly array $counters,
		public readonly ?int $total,
		public readonly string $error,
	) {
	}

	/**
	 * A batch that worked.
	 *
	 * @param bool               $done      Whether the job has no more work.
	 * @param int                $cursor    New cursor.
	 * @param string             $stage     New stage.
	 * @param int                $processed Items handled.
	 * @param array<string, int> $counters  Counter increments.
	 * @param int|null           $total     New expected total, null to keep it.
	 */
	public static function ok( bool $done, int $cursor, string $stage, int $processed, array $counters = array(), ?int $total = null ): self {
		return new self( $done, $cursor, $stage, $processed, $counters, $total, '' );
	}

	/**
	 * A batch that failed; nothing it did counts.
	 *
	 * @param string $error Failure code: lower-case letters, digits and underscores, at most 40.
	 */
	public static function failed( string $error ): self {
		$error = 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $error ) ? $error : 'failed';

		return new self( false, 0, '', 0, array(), null, $error );
	}

	/**
	 * Whether the batch failed.
	 */
	public function has_failed(): bool {
		return '' !== $this->error;
	}
}
