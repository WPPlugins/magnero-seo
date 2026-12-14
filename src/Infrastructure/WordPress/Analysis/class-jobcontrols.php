<?php
/**
 * The job box of the panels: progress, history and the start, cancel, retry and run-now controls.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Admin\Ui;
use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\Queue\QueueService;
use MagneroSEO\Infrastructure\Queue\QueueStatus;
use MagneroSEO\Infrastructure\Queue\TickResult;

/**
 * Shows the state of one job type (what it has done, how far it is, what went wrong, whether the background run is working) and
 * handles its five operations through one admin-post action: start, cancel, retry, run the next batch now and clear a damaged
 * queue. Every operation is a POST with a nonce, needs the site-work permission (Gates: jobs change the state of the whole site, so the
 * content right of an author is not enough) and goes through Actions; the browser is sent back to the screen of the job with a notice code.
 */
final class JobControls {

	public const ACTION = 'magneroseo-job';

	private const OPERATIONS = array( 'start', 'cancel', 'retry', 'run', 'reset' );

	/**
	 * Creates the controls.
	 *
	 * @param QueueService          $queue   The queue (read only here).
	 * @param Actions               $actions The permission-checked operations.
	 * @param array<string, string> $screens Admin page slug of the screen of each job type.
	 * @param Gates                 $gates   Who may run job operations.
	 */
	public function __construct( private readonly QueueService $queue, private readonly Actions $actions, private readonly array $screens, private readonly Gates $gates ) {
	}

	/**
	 * Hooks the form target once, however many panels share these controls.
	 */
	public function register(): void {
		if ( false === has_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) ) ) {
			add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		}
	}

	/**
	 * Prints the box of a job type.
	 *
	 * @param string                $type            Job type.
	 * @param string                $title           Heading of the box.
	 * @param string                $intro           One sentence about what the job does.
	 * @param array<string, string> $counter_labels  Label of each counter the job keeps.
	 */
	public function render( string $type, string $title, string $intro, array $counter_labels ): void {
		$status = $this->queue->status();
		$latest = $status->latest( $type );

		echo '<h3>' . esc_html( $title );
		Ui::tip( $intro, $title, 'magneroseo-job-' . $type . '-about' );
		echo '</h3>';

		if ( ! $status->is_usable() ) {
			$this->render_blocked( $status, $type );

			return;
		}

		if ( null === $latest ) {
			echo '<p>' . esc_html__( 'No job has run yet.', 'magnero-seo' ) . '</p>';
		} else {
			$this->render_job( $latest, $status, $counter_labels );
		}

		$this->render_cron( $status );

		if ( $this->gates->can_site_work() ) {
			$this->render_buttons( $type, $latest );
		}

		$this->render_history( $type, $status, $latest );
	}

	/**
	 * Form target: runs one operation, then goes back to the screen with a notice code.
	 */
	public function handle(): void {
		PanelKit::authorize( self::ACTION, $this->gates->can_site_work() );

		$type      = PanelKit::posted_choice( 'job_type', array_keys( $this->screens ) );
		$operation = PanelKit::posted_choice( 'operation', self::OPERATIONS );
		$fallback  = (string) ( array_values( $this->screens )[0] ?? '' );
		$slug      = null === $type ? $fallback : $this->screens[ $type ];

		if ( null === $type || null === $operation ) {
			PanelKit::back( $slug, 'bad_request' );
		}

		if ( 'start' === $operation ) {
			PanelKit::back( $slug, $this->start_notice( $this->actions->start_job( $type )['status'] ) );
		}

		if ( 'run' === $operation ) {
			PanelKit::back( $slug, $this->tick_notice( $this->actions->run_batch() ) );
		}

		if ( 'reset' === $operation ) {
			PanelKit::back( $slug, $this->reset_notice( $this->actions->reset_queue() ) );
		}

		$job = PanelKit::posted( 'job' );

		if ( ! is_string( $job ) || 1 !== preg_match( '/^[0-9a-f]{16}$/D', $job ) ) {
			PanelKit::back( $slug, 'bad_request' );
		}

		PanelKit::back( $slug, 'cancel' === $operation ? $this->cancel_notice( $this->actions->cancel_job( $job ) ) : $this->retry_notice( $this->actions->retry_job( $job ) ) );
	}

	/**
	 * The notice code for the result of start().
	 *
	 * @param string $status A QueueService status.
	 */
	private function start_notice( string $status ): string {
		return match ( $status ) {
			QueueService::STARTED => 'job_started',
			QueueService::ALREADY => 'job_already',
			QueueService::INVALID => 'job_invalid',
			QueueService::UNSUPPORTED => 'job_unsupported',
			QueueService::BLOCKED => 'job_blocked',
			Actions::FORBIDDEN => 'forbidden',
			default => 'job_failed',
		};
	}

	/**
	 * The notice code for the result of cancel().
	 *
	 * @param string $status A QueueService status.
	 */
	private function cancel_notice( string $status ): string {
		return match ( $status ) {
			QueueService::CANCELLED => 'job_cancelled',
			QueueService::REQUESTED => 'job_cancel_requested',
			QueueService::UNKNOWN => 'job_unknown',
			QueueService::FINISHED => 'job_finished',
			QueueService::BLOCKED => 'job_blocked',
			Actions::FORBIDDEN => 'forbidden',
			default => 'job_failed',
		};
	}

	/**
	 * The notice code for the result of retry().
	 *
	 * @param string $status A QueueService status.
	 */
	private function retry_notice( string $status ): string {
		return match ( $status ) {
			QueueService::QUEUED => 'job_retried',
			QueueService::UNKNOWN => 'job_unknown',
			QueueService::NOT_FAILED => 'job_not_failed',
			QueueService::RETRY_LIMIT => 'job_retry_limit',
			QueueService::ALREADY => 'job_retry_active',
			QueueService::BLOCKED => 'job_blocked',
			Actions::FORBIDDEN => 'forbidden',
			default => 'job_failed',
		};
	}

	/**
	 * The notice code for the result of a manual tick.
	 *
	 * @param TickResult|null $result The result, null when the user may not run batches.
	 */
	private function tick_notice( ?TickResult $result ): string {
		if ( null === $result ) {
			return 'forbidden';
		}

		return match ( $result->outcome ) {
			TickResult::RAN => 'tick_ran',
			TickResult::BUSY => 'tick_busy',
			TickResult::BLOCKED => 'job_blocked',
			TickResult::LOST => 'tick_lost',
			default => 'tick_idle',
		};
	}

	/**
	 * The notice code for clearing the queue.
	 *
	 * @param bool|null $cleared Whether a damaged queue was cleared, null when the user may not do it.
	 */
	private function reset_notice( ?bool $cleared ): string {
		if ( null === $cleared ) {
			return 'forbidden';
		}

		return $cleared ? 'queue_reset' : 'queue_not_damaged';
	}

	/**
	 * Prints the facts of a job.
	 *
	 * @param Job                   $job            The job.
	 * @param QueueStatus           $status         The queue picture.
	 * @param array<string, string> $counter_labels Label of each counter.
	 */
	private function render_job( Job $job, QueueStatus $status, array $counter_labels ): void {
		echo '<dl class="magneroseo-facts">';

		echo '<div><dt>' . esc_html__( 'Status', 'magnero-seo' ) . '</dt><dd>';
		PanelKit::print_badge( Messages::job_status( $job->status ), Messages::job_tone( $job->status ) );

		if ( $job->cancel && $job->is_active() ) {
			echo ' ' . esc_html__( 'Cancel requested: it stops after the batch that is running.', 'magnero-seo' );
		}

		echo '</dd></div>';

		echo '<div><dt>' . esc_html__( 'Progress', 'magnero-seo' ) . '</dt><dd>';
		$this->print_progress( $job );
		echo '</dd></div>';

		$counts = array();

		foreach ( $counter_labels as $name => $label ) {
			if ( isset( $job->counters[ $name ] ) ) {
				$counts[] = $label . ': ' . number_format_i18n( $job->counters[ $name ] );
			}
		}

		if ( array() !== $counts ) {
			echo '<div><dt>' . esc_html__( 'So far', 'magnero-seo' ) . '</dt><dd>' . esc_html( implode( ' · ', $counts ) ) . '</dd></div>';
		}

		echo '<div><dt>' . esc_html__( 'Started', 'magnero-seo' ) . '</dt><dd>' . esc_html( PanelKit::time( $job->started > 0 ? $job->started : $job->created ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Last change', 'magnero-seo' ) . '</dt><dd>' . esc_html( PanelKit::time( $job->updated ) . ' (' . PanelKit::relative( $job->updated, $status->now ) . ')' ) . '</dd></div>';

		if ( $job->finished > 0 ) {
			echo '<div><dt>' . esc_html__( 'Ended', 'magnero-seo' ) . '</dt><dd>' . esc_html( PanelKit::time( $job->finished ) ) . '</dd></div>';
		}

		if ( '' !== $job->error ) {
			$attempts = sprintf(
				/* translators: %d: number of failed attempts at the current step */
				_n( '%d failed attempt', '%d failed attempts', $job->attempts, 'magnero-seo' ),
				$job->attempts
			);

			echo '<div><dt>' . esc_html__( 'Problem', 'magnero-seo' ) . '</dt><dd>' . esc_html( Messages::code( $job->error ) . ' ' . $attempts ) . '</dd></div>';
		}

		if ( $job->retries > 0 ) {
			echo '<div><dt>' . esc_html__( 'Retries by hand', 'magnero-seo' ) . '</dt><dd>' . esc_html( number_format_i18n( $job->retries ) . ' / ' . QueueService::MAX_RETRIES ) . '</dd></div>';
		}

		echo '</dl>';
	}

	/**
	 * Prints the progress of a job as a bar and a sentence.
	 *
	 * @param Job $job The job.
	 */
	private function print_progress( Job $job ): void {
		if ( null === $job->total || $job->total < 1 ) {
			echo esc_html(
				sprintf(
					/* translators: %s: number of items handled */
					_n( '%s item handled', '%s items handled', $job->processed, 'magnero-seo' ),
					number_format_i18n( $job->processed )
				)
			);

			return;
		}

		$percent = (int) min( 100, floor( $job->processed / $job->total * 100 ) );
		$text    = sprintf(
			/* translators: 1: items handled, 2: items expected, 3: percent */
			__( '%1$s of %2$s (%3$d%%)', 'magnero-seo' ),
			number_format_i18n( $job->processed ),
			number_format_i18n( $job->total ),
			Job::COMPLETED === $job->status ? 100 : $percent
		);

		echo '<progress max="' . esc_attr( (string) $job->total ) . '" value="' . esc_attr( (string) min( $job->processed, $job->total ) ) . '"></progress> ' . esc_html( $text );
	}

	/**
	 * Prints whether the background run works, and when it runs next.
	 *
	 * @param QueueStatus $status The queue picture.
	 */
	private function render_cron( QueueStatus $status ): void {
		$active = array_filter( $status->jobs, static fn ( Job $job ): bool => $job->is_active() );

		if ( array() === $active ) {
			return;
		}

		if ( ! $status->automatic ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'WP-Cron is switched off on this site (DISABLE_WP_CRON), so batches only run when a server cron calls wp-cron.php. Use "Run next batch now" to move the job forward by hand.', 'magnero-seo' ) . '</p></div>';
		} elseif ( $status->is_overdue() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The next background batch is overdue. WP-Cron only runs when the site is visited; open any page of the site, or use "Run next batch now".', 'magnero-seo' ) . '</p></div>';
		} elseif ( null !== $status->next_tick ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: %s: when the next batch runs, for example "in 1 minute" */ __( 'Next background batch: %s.', 'magnero-seo' ), PanelKit::relative( $status->next_tick, $status->now ) ) ) . '</p>';
		}
	}

	/**
	 * Prints the buttons that fit the state of the job.
	 *
	 * @param string   $type   Job type.
	 * @param Job|null $latest The newest job of the type.
	 */
	private function render_buttons( string $type, ?Job $latest ): void {
		$active = null !== $latest && $latest->is_active();
		$failed = null !== $latest && Job::FAILED === $latest->status && $latest->retries < QueueService::MAX_RETRIES;

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( self::ACTION );
		echo '<input type="hidden" name="job_type" value="' . esc_attr( $type ) . '" />';

		if ( null !== $latest ) {
			echo '<input type="hidden" name="job" value="' . esc_attr( $latest->id ) . '" />';
		}

		echo '<p>';

		if ( ! $active ) {
			echo '<button type="submit" class="button button-primary" name="operation" value="start">' . esc_html__( 'Start a new run', 'magnero-seo' ) . '</button> ';
		}

		if ( $active ) {
			echo '<button type="submit" class="button" name="operation" value="run">' . esc_html__( 'Run next batch now', 'magnero-seo' ) . '</button> ';
			echo '<button type="submit" class="button magneroseo-button-danger" name="operation" value="cancel">' . esc_html__( 'Cancel', 'magnero-seo' ) . '</button> ';
		}

		if ( $failed && ! $active ) {
			echo '<button type="submit" class="button" name="operation" value="retry">' . esc_html__( 'Retry the failed run', 'magnero-seo' ) . '</button>';
		}

		echo '</p></form>';
	}

	/**
	 * Prints the older jobs of the type.
	 *
	 * @param string      $type   Job type.
	 * @param QueueStatus $status The queue picture.
	 * @param Job|null    $latest The newest job, shown above already.
	 */
	private function render_history( string $type, QueueStatus $status, ?Job $latest ): void {
		$older = array_slice(
			array_values( array_filter( $status->history( $type ), static fn ( Job $job ): bool => null === $latest || $job->id !== $latest->id ) ),
			0,
			5
		);

		if ( array() === $older ) {
			return;
		}

		echo '<h4>' . esc_html__( 'Earlier runs', 'magnero-seo' ) . '</h4>';
		echo '<div class="magneroseo-table-wrap"><table class="magneroseo-table striped"><thead><tr><th>' . esc_html__( 'Started', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Status', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Items', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Problem', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $older as $job ) {
			echo '<tr><td>' . esc_html( PanelKit::time( $job->started > 0 ? $job->started : $job->created ) ) . '</td><td>';
			PanelKit::print_badge( Messages::job_status( $job->status ), Messages::job_tone( $job->status ) );
			echo '</td><td>' . esc_html( number_format_i18n( $job->processed ) ) . '</td><td>' . esc_html( Messages::code( $job->error ) ) . '</td></tr>';
		}

		echo '</tbody></table></div>';
	}

	/**
	 * Prints the message for a queue that cannot be used, with the reset button only when it is damaged. A queue that a newer version wrote (a later document version, or a job with a field this version does
	 * not know) is not damaged: it is left exactly as it is, and nothing here offers to clear it.
	 *
	 * @param QueueStatus $status The queue picture.
	 * @param string      $type   Job type.
	 */
	private function render_blocked( QueueStatus $status, string $type ): void {
		if ( Document::NEWER === $status->state ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored queue was written by a newer version of this plugin. This version leaves it exactly as it is and runs no jobs.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		if ( $status->is_foreign() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored queue has fields that this version of the plugin does not know: it was written by a newer version. This version leaves it exactly as it is and runs no jobs.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		if ( ! $status->is_resettable() ) {
			return;
		}

		echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored queue is damaged and cannot be read, so no job runs. Clearing it loses only the list of earlier runs; analysis results are kept.', 'magnero-seo' ) . '</p></div>';

		if ( ! $this->gates->can_site_work() ) {
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( self::ACTION );
		echo '<input type="hidden" name="job_type" value="' . esc_attr( $type ) . '" /><p><button type="submit" class="button" name="operation" value="reset">' . esc_html__( 'Clear the damaged queue', 'magnero-seo' ) . '</button></p></form>';
	}
}
