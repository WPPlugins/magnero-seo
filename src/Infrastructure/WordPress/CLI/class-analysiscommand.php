<?php
/**
 * The analysis commands: start, status, step, resume and cancel a queue job.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

use Closure;
use MagneroSEO\Domain\CLI\Answer;
use MagneroSEO\Domain\CLI\Input;
use MagneroSEO\Domain\MCP\AnalysisSpec;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\Queue\QueueService;
use MagneroSEO\Infrastructure\Queue\TickResult;
use MagneroSEO\Infrastructure\WordPress\Analysis\Actions;
use MagneroSEO\Infrastructure\WordPress\Analysis\AnalysisFactory;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\MCP\Views;

/**
 * The same queue, the same door and the same rights as the Analysis screen and the MCP tools jobs-start, jobs-cancel, jobs-retry, jobs-run-batch and the queue status:
 *
 *  - start asks Actions::start_job() (a site-wide job needs the site-work right, the queue refuses a second job of a type that is already active);
 *  - status reads the queue (QueueService::status(): a read, it enqueues nothing, runs nothing and flushes nothing) when the acting user may read the reports;
 *  - step runs ONE bounded batch through Actions::run_batch() (the batch the queue's own runner makes, under the queue's own lock and budget). There is no wait, no sleep and no
 *    loop here: a script that wants more calls it again while the exit code is 10. The queue stores the checkpoint (stage, cursor, counters) of the job after every batch, so
 *    another invocation continues from it and never processes a batch twice; no second scheduler is made, and the site's own scheduler (asked by start() and by every batch)
 *    works the queue off as well;
 *  - resume asks Actions::retry_job() (a failed job goes on from its stored checkpoint, within the retry limit of the queue);
 *  - cancel asks Actions::cancel_job() (a queued job at once, a running one after its batch in flight).
 *
 * Provenance. The analysis reads the content stored in the database and nothing rendered, and it folds the Turkish letters by the locale of the site (by the locale of each post when a multilingual layer is wired: locale_scope "post"); both are said in every
 * answer that starts or continues work (data.provenance) so that a result can be read with what it was made from.
 */
final class AnalysisCommand {

	/**
	 * The columns of the table of jobs.
	 */
	private const COLUMNS = array( 'id', 'type', 'status', 'stage', 'processed', 'total', 'attempts', 'retries', 'error', 'cancelling', 'created_at', 'updated_at', 'finished_at' );

	/**
	 * Creates the command.
	 *
	 * @param Runner             $runner  The runner.
	 * @param Closure            $factory Gives the factory of the analysis, or null while it is not wired.
	 * @param Gates              $gates   Who may do what (the right to read the reports).
	 * @param ContentLocale|null $locale  The locale of the content of a post, the one the analysis reads every post in; only used to say in the provenance that the locale is that of each post.
	 *
	 * @phpstan-param Closure(): ?AnalysisFactory $factory
	 */
	public function __construct(
		private readonly Runner $runner,
		private readonly Closure $factory,
		private readonly Gates $gates,
		private readonly ?ContentLocale $locale = null,
	) {
	}

	/**
	 * Starts a site-wide job.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function start( array $args, array $assoc ): void {
		$this->runner->run(
			'analysis start',
			$args,
			$assoc,
			array( 'type' ),
			0,
			function ( Input $in ): Closure {
				$type = $in->word( 'type', AnalysisSpec::JOB_TYPES, null, true );

				return fn (): Answer => $this->started( (string) $type );
			}
		);
	}

	/**
	 * Shows the queue, or one job of it.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function status( array $args, array $assoc ): void {
		$this->runner->run(
			'analysis status',
			$args,
			$assoc,
			array( 'job' ),
			0,
			function ( Input $in ): Closure {
				$job = $in->hex( 'job', 16 );

				return fn (): Answer => $this->shown( $job );
			}
		);
	}

	/**
	 * Runs one bounded batch of the oldest runnable job.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function step( array $args, array $assoc ): void {
		$this->runner->run( 'analysis step', $args, $assoc, array(), 0, fn (): Closure => fn (): Answer => $this->stepped() );
	}

	/**
	 * Continues a failed job from its stored checkpoint.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function resume( array $args, array $assoc ): void {
		$this->runner->run(
			'analysis resume',
			$args,
			$assoc,
			array( 'job' ),
			0,
			function ( Input $in ): Closure {
				$job = $in->hex( 'job', 16, true );

				return fn (): Answer => $this->resumed( (string) $job );
			}
		);
	}

	/**
	 * Cancels a job.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function cancel( array $args, array $assoc ): void {
		$this->runner->run(
			'analysis cancel',
			$args,
			$assoc,
			array( 'job' ),
			0,
			function ( Input $in ): Closure {
				$job = $in->hex( 'job', 16, true );

				return fn (): Answer => $this->cancelled( (string) $job );
			}
		);
	}

	/**
	 * Starts a job.
	 *
	 * @param string $type A job type.
	 */
	private function started( string $type ): Answer {
		$command = 'analysis start';
		$factory = ( $this->factory )();

		if ( ! $factory instanceof AnalysisFactory ) {
			return $this->missing( $command );
		}

		$result = $factory->actions()->start_job( $type );
		$parts  = $this->parts( $result['job'], null, $factory );

		return match ( $result['status'] ) {
			QueueService::STARTED => Answer::of( $command, Answer::OK, 'started', 'The job was queued. Run "analysis step" to work off one bounded batch now; the scheduler of the site works the queue off as well.', $parts ),
			QueueService::ALREADY => Answer::of( $command, Answer::REFUSED, 'already_active', 'A job of this type is already active. Continue it with "analysis step"; nothing was started twice.', $parts ),
			QueueService::INVALID => Answer::invalid(
				$command,
				array(
					array(
						'field' => 'type',
						'code'  => 'invalid',
					),
				),
				'invalid_parameters'
			),
			QueueService::UNSUPPORTED => Answer::of( $command, Answer::UNSUPPORTED, 'unsupported_type', 'The queue of this site does not run a job of this type.', $parts ),
			QueueService::BLOCKED => Answer::of( $command, Answer::REFUSED, 'queue_blocked', 'The stored queue is blocked (a newer version or a damaged document). Nothing was started.', $parts ),
			Actions::FORBIDDEN => Answer::denied( $command ),
			default => Answer::of( $command, Answer::FAILED, 'start_failed', 'The job could not be started. Nothing is claimed about the queue.', $parts ),
		};
	}

	/**
	 * Shows the queue or one job.
	 *
	 * @param string|null $id A job ID, null for the whole queue.
	 */
	private function shown( ?string $id ): Answer {
		$command = 'analysis status';

		if ( ! $this->gates->can_reports() ) {
			return Answer::denied( $command );
		}

		$factory = ( $this->factory )();

		if ( ! $factory instanceof AnalysisFactory ) {
			return $this->missing( $command );
		}

		$status = $factory->queue()->status();
		$queue  = Views::queue( $status );

		if ( ! $status->is_usable() ) {
			return Answer::unavailable( $command, 'queue_not_usable', 'The stored queue cannot be used (a newer version or a damaged document). Nothing can run.', array( 'data' => array( 'queue' => $queue ) ) );
		}

		if ( null !== $id ) {
			$job = $this->find( $factory, $id );

			if ( null === $job ) {
				return Answer::of( $command, Answer::REFUSED, 'unknown_job', 'No job with this ID is in the queue.' );
			}

			return Answer::of( $command, Answer::OK, 'ok', 'The job as the queue holds it.', $this->parts( $job, $queue, $factory ) )->with_rows( self::COLUMNS, array( Views::job( $job ) ) );
		}

		return Answer::of(
			$command,
			Answer::OK,
			'ok',
			'The queue as it is stored.',
			array(
				'data' => array(
					'queue'      => $queue,
					'provenance' => $this->provenance( $factory ),
				),
			)
		)->with_rows( self::COLUMNS, is_array( $queue['jobs'] ?? null ) ? array_values( $queue['jobs'] ) : array() );
	}

	/**
	 * Runs one bounded batch.
	 */
	private function stepped(): Answer {
		$command = 'analysis step';
		$factory = ( $this->factory )();

		if ( ! $factory instanceof AnalysisFactory ) {
			return $this->missing( $command );
		}

		$tick = $factory->actions()->run_batch();

		if ( null === $tick ) {
			return Answer::denied( $command );
		}

		$job   = '' === $tick->job_id ? null : $this->find( $factory, $tick->job_id );
		$parts = $this->parts( $job, null, $factory );

		$parts['progress']['processed'] = $tick->processed;
		$parts['progress']['more']      = $tick->more;
		$parts['data']['outcome']       = $tick->outcome;

		if ( '' !== $tick->job_id ) {
			$parts['ids']['job'] = $tick->job_id;
		}

		return match ( $tick->outcome ) {
			TickResult::IDLE => Answer::of( $command, Answer::UNCHANGED, 'idle', 'No job is waiting to run.', $parts ),
			TickResult::RAN => $this->ran( $command, $tick, $parts ),
			TickResult::BUSY => Answer::of( $command, Answer::REFUSED, Actions::BUSY, 'Another process holds the queue lock. Nothing ran; try again later.', $parts ),
			TickResult::BLOCKED => Answer::of( $command, Answer::REFUSED, 'queue_blocked', 'The stored queue is blocked (a newer version or a damaged document). Nothing ran.', $parts ),
			default => Answer::of( $command, Answer::FAILED, 'lock_lost', 'The batch lost the queue lock before it was proved. Nothing is claimed about it; the next step starts from the stored checkpoint.', $parts ),
		};
	}

	/**
	 * The answer of a batch that ran.
	 *
	 * @param string               $command The command.
	 * @param TickResult           $tick    What the batch did.
	 * @param array<string, mixed> $parts   The parts of the answer.
	 */
	private function ran( string $command, TickResult $tick, array $parts ): Answer {
		if ( $tick->more ) {
			$next = '' === $tick->job_id ? array() : array( 'job' => $tick->job_id );

			return Answer::of( $command, Answer::PARTIAL, 'batch_ran_more', 'One batch ran and the job has more to do. Step again to continue from the stored checkpoint.', $parts )->with_next( $next );
		}

		return match ( $tick->job_status ) {
			Job::FAILED => Answer::of( $command, Answer::FAILED, 'job_failed', 'The batch ran and the job failed. "analysis resume" continues it from its stored checkpoint.', $parts ),
			Job::COMPLETED => Answer::of( $command, Answer::OK, 'job_completed', 'The job is complete.', $parts ),
			Job::CANCELLED => Answer::of( $command, Answer::OK, 'job_cancelled', 'The job was cancelled and no more of it runs.', $parts ),
			default => Answer::of( $command, Answer::OK, 'batch_ran', 'One batch ran.', $parts ),
		};
	}

	/**
	 * Continues a failed job.
	 *
	 * @param string $id A job ID.
	 */
	private function resumed( string $id ): Answer {
		$command = 'analysis resume';
		$factory = ( $this->factory )();

		if ( ! $factory instanceof AnalysisFactory ) {
			return $this->missing( $command );
		}

		$status = $factory->actions()->retry_job( $id );
		$parts  = $this->parts( $this->find( $factory, $id ), null, $factory );

		return match ( $status ) {
			QueueService::QUEUED => Answer::of( $command, Answer::OK, 'queued', 'The failed job was queued again from its stored checkpoint. Run "analysis step" to continue it.', $parts ),
			QueueService::UNKNOWN => Answer::of( $command, Answer::REFUSED, 'unknown_job', 'No job with this ID is in the queue.', $parts ),
			QueueService::NOT_FAILED => Answer::of( $command, Answer::REFUSED, 'not_failed', 'Only a failed job is resumed this way. A queued or running job continues with "analysis step".', $parts ),
			QueueService::RETRY_LIMIT => Answer::of( $command, Answer::REFUSED, 'retry_limit', 'The job reached the retry limit of the queue. Start a new job instead.', $parts ),
			QueueService::BLOCKED => Answer::of( $command, Answer::REFUSED, 'queue_blocked', 'The stored queue is blocked (a newer version or a damaged document). Nothing was changed.', $parts ),
			Actions::FORBIDDEN => Answer::denied( $command ),
			default => Answer::of( $command, Answer::FAILED, 'resume_failed', 'The job could not be queued again. Nothing is claimed about it.', $parts ),
		};
	}

	/**
	 * Cancels a job.
	 *
	 * @param string $id A job ID.
	 */
	private function cancelled( string $id ): Answer {
		$command = 'analysis cancel';
		$factory = ( $this->factory )();

		if ( ! $factory instanceof AnalysisFactory ) {
			return $this->missing( $command );
		}

		$status = $factory->actions()->cancel_job( $id );
		$parts  = $this->parts( $this->find( $factory, $id ), null, $factory );

		return match ( $status ) {
			QueueService::CANCELLED => Answer::of( $command, Answer::OK, 'cancelled', 'The job was cancelled.', $parts ),
			QueueService::REQUESTED => Answer::of( $command, Answer::PARTIAL, 'cancel_requested', 'The job is running. It stops after the batch in flight; ask for its status to see it stopped.', $parts ),
			QueueService::UNKNOWN => Answer::of( $command, Answer::REFUSED, 'unknown_job', 'No job with this ID is in the queue.', $parts ),
			QueueService::FINISHED => Answer::of( $command, Answer::REFUSED, 'already_finished', 'The job is already finished.', $parts ),
			QueueService::BLOCKED => Answer::of( $command, Answer::REFUSED, 'queue_blocked', 'The stored queue is blocked (a newer version or a damaged document). Nothing was changed.', $parts ),
			Actions::FORBIDDEN => Answer::denied( $command ),
			default => Answer::of( $command, Answer::FAILED, 'cancel_failed', 'The job could not be cancelled. Nothing is claimed about it.', $parts ),
		};
	}

	/**
	 * The job with this ID, null when the queue holds none.
	 *
	 * @param AnalysisFactory $factory The factory.
	 * @param string          $id      The job ID.
	 */
	private function find( AnalysisFactory $factory, string $id ): ?Job {
		foreach ( $factory->queue()->status()->jobs as $job ) {
			if ( $job->id === $id ) {
				return $job;
			}
		}

		return null;
	}

	/**
	 * The parts of an answer about a job: its identifier, its progress, and what the work is made from.
	 *
	 * @param Job|null                  $job     The job, null for none.
	 * @param array<string, mixed>|null $queue   The view of the queue, null for none.
	 * @param AnalysisFactory|null      $factory The factory this very command already acquired (after its gates), whose content locale tells the provenance whether every post is read in its own locale; null for none.
	 * @return array<string, mixed>
	 */
	private function parts( ?Job $job, ?array $queue = null, ?AnalysisFactory $factory = null ): array {
		$data = array( 'provenance' => $this->provenance( $factory ) );
		$ids  = array();
		$work = array();

		if ( null !== $job ) {
			$view = Views::job( $job );

			$data['job'] = $view;
			$ids['job']  = $job->id;
			$work        = array(
				'status'    => $view['status'],
				'stage'     => $view['stage'],
				'processed' => $view['processed'],
				'total'     => $view['total'],
			);
		}

		if ( null !== $queue ) {
			$data['queue'] = $queue;
		}

		return array(
			'data'     => $data,
			'ids'      => $ids,
			'progress' => $work,
		);
	}

	/**
	 * What the analysis is made from. The locale that tells whether every post is read in its own locale is the one the command was constructed with; only when there is none, the one of the factory the
	 * command already acquired for this very operation (the one the analysis reads every post in), taken from it as it is: no second factory is asked for, no language is asked of a post, and without a
	 * factory (or a locale that cannot tell posts apart) the answer is exactly the old one.
	 *
	 * @param AnalysisFactory|null $factory The factory this command already acquired, null for none.
	 * @return array<string, mixed>
	 */
	private function provenance( ?AnalysisFactory $factory = null ): array {
		$provenance = array(
			'channel'  => 'wp-cli',
			'locale'   => get_locale(),
			'rendered' => false,
			'source'   => 'stored_content',
		);

		// With a multilingual layer the job reads every post in the locale of that post (the same one the editor and the tools use); "locale" stays what it was, the locale of the site.
		$locale = $this->locale ?? ( null === $factory ? null : $factory->content_locale() );

		if ( null !== $locale && $locale->per_object() ) {
			$provenance['locale_scope'] = 'post';
		}

		return $provenance;
	}

	/**
	 * The answer when the analysis is not wired.
	 *
	 * @param string $command The command.
	 */
	private function missing( string $command ): Answer {
		return Answer::unavailable( $command, 'analysis_unavailable', 'The analysis queue is not wired on this site. Nothing was attempted.' );
	}
}
