<?php
/**
 * Data check and migration block of the settings page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Migration\Migrator;
use MagneroSEO\Domain\Migration\Report;
use MagneroSEO\Infrastructure\WordPress\MigrationService;
use MagneroSEO\Infrastructure\WordPress\RestController;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;

/**
 * The "Data check and migration" block of Settings → Magnero SEO: where the data stands (the numbers of the check, from the
 * one answer of MigrationService::status()), and one plain WordPress form (nonce and manage_options checked) that runs a
 * single batch on request. It needs no script, and nothing here runs on a page view; the work is done by MigrationService,
 * which anything else can call. The layout follows the "system tools" interior of the original design (numbers, then a form
 * of rows with one action); the original's diagnostics list, cache clearing and uninstall preview have no counterpart here.
 *
 * Under it the screen offers the real portability controls (import from another SEO plugin, the settings file, CSV, the
 * bulk editor, the field revisions and the journalled operations), which are composed from PortabilityPanel when the
 * boot gives one. That is an addition: the data check above does not use it, does not depend on it and is not changed
 * by it (the data version of the stored documents is converted by the migration service only, never by an import).
 *
 * The batch size is taken from the form exactly as posted and is never coerced: a missing field means the
 * default (100), a present one must be a plain whole number from 1 to 100 (a text of digits, no sign, no
 * decimals, no leading zero, no markup, no surrounding space). Anything else (-1, 1.5, abc, <b>1</b>, " 1 ", an
 * array, 0, 101, an empty field) is a refused request with a settings error: no migration call is made, so no
 * document, lock, checkpoint or version changes.
 */
final class DataPanel {

	private const ACTION = 'magneroseo_run_migration';

	/**
	 * Creates the data panel.
	 *
	 * @param MigrationService      $migration   Data migration service.
	 * @param PortabilityPanel|null $portability The import, export, bulk editing and revision controls; null while they are not wired.
	 */
	public function __construct(
		private readonly MigrationService $migration,
		private readonly ?PortabilityPanel $portability = null,
	) {
	}

	/**
	 * Hooks the form target (and the form targets of the portability controls, when there are any).
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );

		$this->portability?->register();
	}

	/**
	 * Prints the data check block: the current state and the batch form. The portability controls (which read other plugins' tables, CSV uploads, journals and query parameters) are printed only while the Tools & data screen is active.
	 *
	 * @param bool $active Whether the Tools & data screen is the page that was asked for.
	 */
	public function render( bool $active = true ): void {
		$status = $this->migration->status();

		echo '<h2>' . esc_html__( 'Data check and migration', 'magnero-seo' ) . '</h2>';

		if ( ! $status['supported'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The data check supports single-site installs only. Nothing is read or changed on a multisite network.', 'magnero-seo' ) . '</p>';

			return;
		}

		// The numbers of the original "diagnostics" list, as the numbers of the screen: only what the one answer of the service holds. Two of its values are not always what they look like, so they are shown only
		// where they can be trusted and are otherwise "Not known" (the empty value of Ui::metric): the recorded data version is null both when none is stored and when the stored marker is unreadable or newer
		// (or zero), and the counts of the checkpoint are those of a fresh, empty one both when nothing is saved and when the saved checkpoint is newer or unreadable. A count is shown only for a check that has
		// started and whose saved progress was read (partial, complete or blocked); nothing here is measured or sent.
		$counted = in_array( (string) $status['state'], array( 'partial', 'complete', 'blocked' ), true );

		[$word, $tone] = self::state_words( (string) $status['state'] );

		Ui::metrics_open();
		Ui::metric( __( 'State of the check', 'magnero-seo' ), $word, '', $tone );
		Ui::metric( __( 'Recorded data version', 'magnero-seo' ), null === $status['data_version'] ? '' : (string) (int) $status['data_version'] );
		Ui::metric( __( 'Data version of this release', 'magnero-seo' ), (string) (int) $status['current_data_version'] );
		Ui::metric( __( 'Converted', 'magnero-seo' ), $counted ? (string) (int) $status['migrated'] : '' );
		Ui::metric( __( 'Already current', 'magnero-seo' ), $counted ? (string) (int) $status['current'] : '' );
		Ui::metric( __( 'Left unchanged', 'magnero-seo' ), $counted ? (string) (int) $status['blocked'] : '', '', $counted && (int) $status['blocked'] > 0 ? 'warning' : '' );
		Ui::metrics_close();

		echo '<p class="description">' . esc_html( $counted ? __( 'The counts are those saved with the progress of the check.', 'magnero-seo' ) : __( 'The counts and the recorded version are shown only where they can be read safely from what is stored; otherwise they are not known.', 'magnero-seo' ) ) . '</p>';

		if ( true === $status['locked'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'A data check holds its lock now. Another run is refused until it ends or its lock runs out.', 'magnero-seo' ) . '</p>';
		}

		if ( 'unsupported' === $status['state'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'This version of the plugin cannot safely read the stored data version or the progress of the check. Running the check again does not help until that is resolved.', 'magnero-seo' ) . '</p>';
		}

		echo '<p class="description">' . esc_html__( 'A run reads and converts at most the number of records you give, only from a defined older format, and never overwrites data that is newer, unknown or changed meanwhile. Nothing runs automatically.', 'magnero-seo' ) . '</p>';

		// The form of the original design (rows of a form, one action) with the contract it always had: the action, the nonce field without an id, the referer and the one posted field "batch".
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		// The same nonce field and referer field as wp_nonce_field() prints, without its id: core gives the field the id _wpnonce, which the settings form (settings_fields()) has already.
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
		wp_referer_field();
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="magneroseo-batch">' . esc_html__( 'Records per run (1 to 100)', 'magnero-seo' ) . '</label></th><td>';
		echo '<input type="number" class="small-text" id="magneroseo-batch" name="batch" min="' . esc_attr( (string) Migrator::MIN_BATCH ) . '" max="' . esc_attr( (string) Migrator::MAX_BATCH ) . '" value="' . esc_attr( (string) Migrator::MAX_BATCH ) . '" /></td></tr></table>';
		echo '<p class="magneroseo-actions">';
		submit_button( __( 'Check and migrate data', 'magnero-seo' ), 'secondary', 'submit', false );
		echo '</p></form>';

		if ( $active ) {
			$this->portability?->render();
		} elseif ( null !== $this->portability ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Import, export, bulk editing and field revisions are shown when you open Tools & data from the menu.', 'magnero-seo' ) . '</p>';
		}
	}

	/**
	 * The words and the tone of the state of the check, from the closed list of states the service reports. A state this version does not know is shown as the word it is, neutral.
	 *
	 * @param string $state The state word of MigrationService::status().
	 * @return array{0: string, 1: string} The words and the tone of the number (success, warning, danger or an empty text).
	 */
	private static function state_words( string $state ): array {
		return match ( $state ) {
			'unchecked' => array( __( 'Not checked yet', 'magnero-seo' ), '' ),
			'partial' => array( __( 'In progress', 'magnero-seo' ), 'warning' ),
			'complete' => array( __( 'Complete', 'magnero-seo' ), 'success' ),
			'blocked' => array( __( 'Some left unchanged', 'magnero-seo' ), 'warning' ),
			'unsupported' => array( __( 'Cannot be read', 'magnero-seo' ), 'danger' ),
			default => array( $state, '' ),
		};
	}

	/**
	 * Form target: runs one batch, then goes back to the settings page with the result as a settings message.
	 */
	public function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs a migration batch.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Method check precedes nonce verification.
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		// The raw field, exactly as posted. Nothing may turn it into a number or clean it up first: absint() makes -1
		// and 1.5 into 1, sanitize_text_field() makes "<b>1</b>" and " 1 " into "1", and either would accept input the
		// contract refuses. parse_batch() is the only judge. A field that is not a text at all (an array) is a present but
		// invalid value and is refused like any other.
		// The read is sanitized (text only); parse_batch() stays the strict judge of the number.
		$posted = isset( $_POST['batch'] ) ? ( is_string( $_POST['batch'] ) ? sanitize_text_field( wp_unslash( $_POST['batch'] ) ) : '' ) : null;
		$report = $this->run_from_input( $posted );

		add_settings_error( SettingsRepository::OPTION, 'magneroseo_migration_' . $report->status, $this->message( $report ), $report->is_failure() ? 'error' : 'success' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		wp_safe_redirect( add_query_arg( 'settings-updated', 'true', admin_url( 'options-general.php?page=magnero-seo' ) ) );
		exit;
	}

	/**
	 * One run for what the form posted: null (field missing) runs the default batch, a valid text runs that
	 * batch, anything else is refused as an invalid batch without calling the migration at all.
	 *
	 * @param string|null $raw Posted batch value, null when the field is missing.
	 */
	public function run_from_input( ?string $raw ): Report {
		$batch = self::parse_batch( $raw );

		if ( null === $batch ) {
			return Report::stopped( Report::REJECTED, Report::CODE_INVALID_BATCH );
		}

		return $this->migration->run( $batch );
	}

	/**
	 * The batch size of a posted value: null means "not posted" and gives the default, a text that is exactly a
	 * whole number from 1 to 100 gives that number, everything else gives null (refused).
	 *
	 * @param string|null $raw Posted batch value, null when the field is missing.
	 */
	public static function parse_batch( ?string $raw ): ?int {
		if ( null === $raw ) {
			return Migrator::MAX_BATCH;
		}

		return preg_match( '/^(?:[1-9][0-9]?|100)$/D', $raw ) === 1 ? (int) $raw : null;
	}

	/**
	 * The settings message that tells the user what a run did.
	 *
	 * @param Report $report Result of the run.
	 */
	private function message( Report $report ): string {
		$counts = sprintf(
			/* translators: 1: converted documents, 2: documents already current, 3: documents left unchanged */
			__( 'Converted: %1$d, already current: %2$d, left unchanged: %3$d.', 'magnero-seo' ),
			$report->migrated,
			$report->current,
			$report->blocked
		);

		if ( Report::COMPLETE === $report->status ) {
			return __( 'Data check finished: every stored document is on the current version.', 'magnero-seo' ) . ' ' . $counts;
		}

		if ( Report::PARTIAL === $report->status ) {
			return __( 'Progress was saved. Run the check again to continue.', 'magnero-seo' ) . ' ' . $counts;
		}

		if ( Report::BLOCKED === $report->status ) {
			return __( 'The check finished, but some documents were left unchanged because this version cannot convert them safely.', 'magnero-seo' ) . ' ' . $counts;
		}

		if ( Report::LOCKED === $report->status ) {
			return __( 'Another data check is running. Nothing was changed.', 'magnero-seo' );
		}

		if ( Report::CODE_MULTISITE === $report->code ) {
			return __( 'The data check supports single-site installs only. Nothing was changed.', 'magnero-seo' );
		}

		if ( Report::CODE_INVALID_BATCH === $report->code ) {
			return __( 'Records per run must be a whole number from 1 to 100. Nothing was changed.', 'magnero-seo' );
		}

		// Stored state this version cannot read. Running the check again does not help, so it is not suggested.
		if ( in_array( $report->code, RestController::GLOBAL_STATE_CODES, true ) ) {
			$message = __( 'This version of the plugin cannot safely read the stored data version or migration progress, so the check stopped and left them as they were.', 'magnero-seo' );

			// Refused up front: no document was even read. Stopped on the way: earlier documents may already be converted.
			return Report::REJECTED === $report->status
				? $message . ' ' . __( 'No stored document was changed.', 'magnero-seo' )
				: $message . ' ' . $counts;
		}

		return __( 'The data check stopped and saved no progress. Run it again.', 'magnero-seo' ) . ' ' . $counts;
	}
}
