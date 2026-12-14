<?php
/**
 * The basic network page that prepares the existing sites of a network.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Infrastructure\WordPress\Multisite\Provisioning\Services;

/**
 * Network admin, Settings, Magnero SEO: where the preparation of the existing sites of the network stands, and three plain WordPress buttons (Prepare sites, Continue, Stop). It is a basic functional page
 * and no new design system: core classes only, no script and no style of its own.
 *
 * - The menu needs manage_network_plugins, and the render checks that capability again BEFORE the service or any storage is asked. The form target (admin-post) checks a fresh capability, then the nonce,
 *   then a CLOSED operation word (start, resume or cancel); no site, network, main site, job or number is ever read from the form, and the redirect goes to the network settings page of the current network
 *   with a fixed result word, never to a referer or an address that was posted.
 * - A queue that finished with failed sites is shown as finished WITH PROBLEMS (partial), never as a network that is fully prepared. A stopped, failed, blocked or unavailable state is shown in words; a queue of a
 *   later version is shown as one that was left alone. When cron is switched off or no next run is scheduled the page says so and promises no completion time. "Stop" says what it does: the batch that is running
 *   finishes first.
 * - Every printed value is escaped; no raw option text, error text, job parameter or posted value is displayed, only fixed words and numbers that were read as whole numbers.
 *
 * The page is not accepted as working in a browser, with a nonce or in Turkish by anything authored here: that needs a native run.
 */
final class NetworkPanel {

	public const SLUG = 'magnero-seo-network';

	private const CAPABILITY = 'manage_network_plugins';
	private const ACTION     = 'magneroseo_network_provision';
	private const NOTICE     = 'magneroseo_network_notice';

	/**
	 * Creates the panel.
	 *
	 * @param Services $services The provisioning service; it holds no state between calls.
	 */
	public function __construct( private readonly Services $services ) {
	}

	/**
	 * Hooks the network menu and the form target.
	 */
	public function register(): void {
		add_action( 'network_admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Adds the page under Settings of the network admin.
	 */
	public function menu(): void {
		add_submenu_page( 'settings.php', __( 'Magnero SEO', 'magnero-seo' ), __( 'Magnero SEO', 'magnero-seo' ), self::CAPABILITY, self::SLUG, array( $this, 'render' ) );
	}

	/**
	 * Prints the page. The capability is checked first: nothing is read before it passed.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage the network settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		$picture = $this->services->status();

		echo '<div class="wrap"><h1>' . esc_html__( 'Magnero SEO', 'magnero-seo' ) . '</h1>';
		echo '<h2>' . esc_html__( 'Prepare the sites of this network', 'magnero-seo' );
		Ui::tip( __( 'Existing sites get their Magnero SEO tables in small batches in the background. Nothing runs when a visitor opens a site.', 'magnero-seo' ), __( 'Prepare the sites of this network', 'magnero-seo' ), 'magneroseo-network-about' );
		echo '</h2>';

		$this->print_notice();

		if ( ! $picture['available'] || 'ok' !== $picture['code'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( $picture['code'] ) ?? self::generic() ) . '</p></div>';
			$this->print_refresh();
			echo '</div>';

			return;
		}

		$job = self::job( $picture );

		$this->print_status( $picture, $job );
		$this->print_controls( $job );
		echo '</div>';
	}

	/**
	 * Form target: one closed operation, then back to the network settings page with the result word.
	 */
	public function handle(): void {
		// The capability and the nonce first; nothing of the form is read before both passed.
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage the network settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs a network action.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_text_field( wp_unslash( $_POST['operation'] ) ) : '';
		$result    = match ( $operation ) {
			'start'  => $this->services->start(),
			'resume' => $this->services->resume(),
			'cancel' => $this->services->cancel(),
			default  => null,
		};

		wp_safe_redirect( add_query_arg( self::NOTICE, null === $result ? 'invalid_operation' : $result['code'], network_admin_url( 'settings.php?page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Prints the result of the last operation, once: a word of the address, matched against the fixed list.
	 */
	private function print_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: a word that is matched against a fixed list below and changes nothing.
		$code = isset( $_GET[ self::NOTICE ] ) && is_string( $_GET[ self::NOTICE ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE ] ) ) : '';
		$text = '' === $code ? null : self::message( $code );

		if ( null === $text ) {
			return;
		}

		$good = in_array( $code, array( 'started', 'resumed', 'retried', 'cancelled', 'cancel_requested' ), true );

		echo '<div class="notice notice-' . esc_attr( $good ? 'success' : 'warning' ) . ' inline"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Prints the state, the numbers and the honest notes about the next run.
	 *
	 * @param array<string, mixed> $picture The picture of the service.
	 * @param array<string, mixed> $job     The newest job as read by job(), empty when none.
	 */
	private function print_status( array $picture, array $job ): void {
		$next      = is_int( $picture['next_tick'] ?? null ) ? $picture['next_tick'] : null;
		$automatic = true === ( $picture['automatic'] ?? false );
		$active    = in_array( $job['status'] ?? '', array( 'queued', 'running' ), true );
		$failed    = (int) ( $job['failed'] ?? 0 );

		if ( 'completed' === ( $job['status'] ?? '' ) && $failed > 0 ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of sites that could not be prepared */
					__( 'The scan finished, but some sites could not be prepared (%d). The network is not fully prepared. Fix the cause and prepare the sites again.', 'magnero-seo' ),
					$failed
				)
			) . '</p></div>';
		}

		echo '<table class="widefat striped"><tbody>';
		self::row( __( 'Status', 'magnero-seo' ), self::state( $job ) );

		if ( array() !== $job ) {
			self::row( __( 'Sites checked', 'magnero-seo' ), (string) (int) $job['visited'] );
			self::row( __( 'Last site ID checked', 'magnero-seo' ), null === $job['last'] ? '-' : (string) $job['last'] );
			self::row( __( 'Prepared', 'magnero-seo' ), (string) (int) $job['verified'] );
			self::row( __( 'Skipped', 'magnero-seo' ), (string) (int) $job['skipped'] );
			self::row( __( 'Failed', 'magnero-seo' ), (string) $failed );
		}

		self::row( __( 'Next run', 'magnero-seo' ), null === $next ? __( 'Not scheduled', 'magnero-seo' ) : (string) wp_date( 'Y-m-d H:i:s', $next ) );
		self::row( __( 'Automatic runs', 'magnero-seo' ), $automatic ? __( 'Yes', 'magnero-seo' ) : __( 'No', 'magnero-seo' ) );
		echo '</tbody></table>';

		if ( ! $automatic ) {
			echo '<p class="description">' . esc_html__( 'Automatic runs are switched off on this network (WP-Cron is disabled). Use Continue to process a small batch by hand. Without cron nothing advances on its own, and no completion time is promised.', 'magnero-seo' ) . '</p>';
		}

		if ( $active && null === $next ) {
			echo '<p class="description">' . esc_html__( 'No next run is scheduled. Use Continue to run a small batch now.', 'magnero-seo' ) . '</p>';
		}
	}

	/**
	 * Prints the three buttons and the refresh link.
	 *
	 * @param array<string, mixed> $job The newest job as read by job(), empty when none.
	 */
	private function print_controls( array $job ): void {
		$status = $job['status'] ?? '';
		$active = in_array( $status, array( 'queued', 'running' ), true );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		wp_nonce_field( self::ACTION );
		echo '<p>';

		if ( ! $active ) {
			echo '<button type="submit" name="operation" value="start" class="button button-primary">' . esc_html__( 'Prepare sites', 'magnero-seo' ) . '</button> ';
		}

		if ( $active || 'failed' === $status ) {
			echo '<button type="submit" name="operation" value="resume" class="button">' . esc_html__( 'Continue', 'magnero-seo' ) . '</button> ';
		}

		if ( $active ) {
			echo '<button type="submit" name="operation" value="cancel" class="button">' . esc_html__( 'Stop', 'magnero-seo' ) . '</button> ';
		}

		echo '</p></form>';

		if ( $active ) {
			echo '<p class="description">' . esc_html__( 'Stop takes effect after the batch that is running.', 'magnero-seo' ) . '</p>';
		}

		$this->print_refresh();
	}

	/**
	 * Prints the refresh link of the page.
	 */
	private function print_refresh(): void {
		echo '<p><a class="button" href="' . esc_url( network_admin_url( 'settings.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Refresh', 'magnero-seo' ) . '</a></p>';
	}

	/**
	 * Prints one row of the status table.
	 *
	 * @param string $label The label.
	 * @param string $value The value.
	 */
	private static function row( string $label, string $value ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
	}

	/**
	 * The newest job reduced to what the page shows, every value read as a whole number or a fixed word; empty when there is none.
	 *
	 * @param array<string, mixed> $picture The picture of the service.
	 * @return array{status?: string, cancel?: bool, visited?: int, last?: int|null, verified?: int, skipped?: int, failed?: int}
	 */
	private static function job( array $picture ): array {
		$raw = $picture['job'] ?? null;

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$counters = is_array( $raw['k'] ?? null ) ? $raw['k'] : array();
		$stage    = is_string( $raw['g'] ?? null ) ? $raw['g'] : '';
		$status   = is_string( $raw['s'] ?? null ) ? $raw['s'] : '';
		$last     = 1 === preg_match( '/^site_([1-9][0-9]{0,18})$/D', $stage, $found ) ? (int) $found[1] : null;

		return array(
			'status'   => $status,
			'cancel'   => true === ( $raw['x'] ?? false ),
			'visited'  => is_int( $raw['n'] ?? null ) ? $raw['n'] : 0,
			'last'     => $last,
			'verified' => is_int( $counters['verified'] ?? null ) ? $counters['verified'] : 0,
			'skipped'  => is_int( $counters['skipped'] ?? null ) ? $counters['skipped'] : 0,
			'failed'   => is_int( $counters['failed'] ?? null ) ? $counters['failed'] : 0,
		);
	}

	/**
	 * The state of the newest job in words. A finished scan with failed sites is "finished with problems", never plain "finished".
	 *
	 * @param array<string, mixed> $job The newest job as read by job(), empty when none.
	 */
	private static function state( array $job ): string {
		if ( array() === $job ) {
			return __( 'Not started', 'magnero-seo' );
		}

		$cancel = true === ( $job['cancel'] ?? false );
		$failed = (int) ( $job['failed'] ?? 0 );

		return match ( $job['status'] ?? '' ) {
			'queued'    => $cancel ? __( 'Stopping after the current batch', 'magnero-seo' ) : __( 'Waiting for the next run', 'magnero-seo' ),
			'running'   => $cancel ? __( 'Stopping after the current batch', 'magnero-seo' ) : __( 'Running', 'magnero-seo' ),
			'completed' => $failed > 0 ? __( 'Finished with problems', 'magnero-seo' ) : __( 'Finished', 'magnero-seo' ),
			'cancelled' => __( 'Stopped', 'magnero-seo' ),
			'failed'    => __( 'Stopped after repeated errors', 'magnero-seo' ),
			default     => __( 'Unknown', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence of a fixed result code, null for a word that is not in the list.
	 *
	 * @param string $code The code.
	 */
	private static function message( string $code ): ?string {
		return match ( $code ) {
			'started'            => __( 'Preparation started.', 'magnero-seo' ),
			'already_active'     => __( 'Preparation is already running.', 'magnero-seo' ),
			'started_unscheduled' => __( 'Preparation started, but no next run could be confirmed. Use Continue to run a batch now.', 'magnero-seo' ),
			'unscheduled'        => __( 'A batch ran, but no next run is scheduled. Use Continue to run the next batch.', 'magnero-seo' ),
			'resumed'            => __( 'A batch ran. Preparation continues.', 'magnero-seo' ),
			'retried'            => __( 'The failed step was queued again and a batch ran.', 'magnero-seo' ),
			'busy'               => __( 'Another run is working right now. Nothing was changed.', 'magnero-seo' ),
			'idle'               => __( 'Nothing is due yet. The next run is waiting.', 'magnero-seo' ),
			'lost'               => __( 'Another run took over, so this batch was discarded. It will be repeated.', 'magnero-seo' ),
			'nothing_to_do'      => __( 'There is nothing to do.', 'magnero-seo' ),
			'stale_cancelling'   => __( 'An older scan is being stopped. Try again in a moment.', 'magnero-seo' ),
			'retry_limit'        => __( 'The step failed too many times. Prepare the sites again instead.', 'magnero-seo' ),
			'new_start_required' => __( 'The last scan is over. Prepare the sites again to run a new one.', 'magnero-seo' ),
			'nothing_to_resume'  => __( 'There is nothing to continue.', 'magnero-seo' ),
			'cancelled'          => __( 'Preparation was stopped.', 'magnero-seo' ),
			'cancel_requested'   => __( 'Stop requested. The batch that is running finishes first.', 'magnero-seo' ),
			'cancel_pending'     => __( 'A stop is already requested. The batch that is running finishes first.', 'magnero-seo' ),
			'nothing_to_cancel'  => __( 'There is nothing to stop.', 'magnero-seo' ),
			'not_ready'          => __( 'The network is not ready for this yet. Nothing was started.', 'magnero-seo' ),
			'upper_unknown'      => __( 'The list of sites could not be read. Nothing was started.', 'magnero-seo' ),
			'schedule_failed'    => __( 'The next run could not be scheduled. Use Continue to try again.', 'magnero-seo' ),
			'stale_schema'       => __( 'The stored work belongs to an older version. Stop it and prepare the sites again.', 'magnero-seo' ),
			'blocked_newer'      => __( 'The stored work comes from a newer version of the plugin. It was left as it is and nothing was changed.', 'magnero-seo' ),
			'blocked_invalid'    => __( 'The stored work could not be read. Nothing was changed.', 'magnero-seo' ),
			'blocked_foreign'    => __( 'The stored work does not belong to this network setup. Nothing was changed.', 'magnero-seo' ),
			'not_multisite'      => __( 'This page works on a multisite network only.', 'magnero-seo' ),
			'plugin_inactive'    => __( 'Magnero SEO is not network-activated. Nothing was changed.', 'magnero-seo' ),
			'invalid_operation'  => __( 'That action is not known. Nothing was changed.', 'magnero-seo' ),
			'failed', 'invalid_parameters', 'unavailable', 'context_unavailable', 'context_changed', 'context_restore_failed', 'main_unknown', 'network_unknown', 'wrong_site' => self::generic(),
			default              => null,
		};
	}

	/**
	 * The sentence for everything that could not be done or confirmed.
	 */
	private static function generic(): string {
		return __( 'The main site could not be reached safely, so nothing could be confirmed. Nothing was claimed as done.', 'magnero-seo' );
	}
}
