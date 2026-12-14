<?php
/**
 * The cards of winning and losing keywords and pages on the Overview of the Analytics screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Analytics\Bounds;
use MagneroSEO\Domain\Analytics\Movers;
use MagneroSEO\Domain\Analytics\MoversReport;
use MagneroSEO\Domain\Analytics\Reports;
use MagneroSEO\Domain\Connections\Result;

/**
 * Four cards, "Top winning keywords", "Top losing keywords", "Top winning pages" and "Top losing pages": the Search Console average position of the last four whole weeks against the four weeks
 * before, for the rows that have enough impressions in both periods, sorted by the change of the position (see Movers for every rule). Showing the cards reads the stored reports and nothing else: it
 * asks Google nothing and writes nothing. The two reads of each dimension are run by an explicit POST (the action "magneroseo_analytics_movers", its own nonce and the reports capability of the
 * screen) through the very report service of the screen, so they are cached, budgeted and stored like every other report of it, and the browser is sent back to show the stored answer. The minimum of
 * impressions is a choice of plain links (read as one of four numbers; navigation only, it changes nothing and joins the stored tables again).
 *
 * Every figure comes from Google's answer. A card with nothing to show says why (no report yet, still being prepared, failed, no row passed the minimum, no row moved) and shows no placeholder.
 * A period older than the report service keeps a report fresh is shown marked as possibly out of date.
 */
final class MoversPanel {

	/**
	 * The admin-post action of a refresh.
	 */
	public const ACTION = AnalyticsPanel::ACTION . '_movers';

	/**
	 * The query word of the minimum of impressions, and the one of a notice after a refresh.
	 */
	private const MIN    = self::ACTION . '_min';
	private const NOTICE = self::ACTION . '_notice';

	/**
	 * Creates the panel.
	 *
	 * @param Reports $reports The reports of the screen (the report path; it decides who may read them).
	 */
	public function __construct( private readonly Reports $reports ) {
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The form target: the reports capability, the nonce, then the two reads of each dimension through the report service, and back to the screen.
	 */
	public function handle(): void {
		if ( ! $this->reports->allowed() ) {
			wp_die( esc_html__( 'You are not allowed to read these reports.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form refreshes the report.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		$report = new MoversReport( $this->reports );
		$today  = Bounds::today( time() );
		$min    = $this->posted_min();
		$notice = 'done';

		foreach ( Movers::DIMENSIONS as $dimension ) {
			$answer = $report->refresh( $dimension, $today, $min );

			if ( MoversReport::PENDING === $answer['state'] ) {
				$notice = 'pending';

				break;
			}

			if ( MoversReport::ERROR === $answer['state'] ) {
				$notice = is_string( $answer['error'] ) && 1 === preg_match( '/^[a-z_]{1,40}$/D', $answer['error'] ) ? $answer['error'] : Result::FAILED;

				break;
			}
		}

		$args = array(
			self::MIN    => $min,
			self::NOTICE => $notice,
		);

		wp_safe_redirect( add_query_arg( $args, $this->screen_url() ) . '#' . ( new AdminNavigation() )->section_dom_id( 'analytics', 'overview' ) );
		exit;
	}

	/**
	 * Prints the four cards (and the notice of the last refresh) from the stored reports. Nothing is printed for a service that cannot give a report: the Overview says why.
	 */
	public function render(): void {
		$min    = $this->shown_min();
		$report = new MoversReport( $this->reports );
		$today  = Bounds::today( time() );
		$query  = $report->stored( 'query', $today, $min );
		$page   = $report->stored( 'page', $today, $min );

		$this->render_notice();

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Winning and losing', 'magnero-seo' ) . '</h3></header>';
		echo '<p class="magneroseo-note">' . esc_html( $this->periods_text( $query ) ) . '</p>';
		echo '<p class="description">' . esc_html__( 'The average position in Search Console, not a live rank. A row counts only when it appears in both periods with enough impressions in each; a row that exists in one period only is new or gone, not moved. The change is the earlier position minus the current one, so a positive change is closer to the top.', 'magnero-seo' ) . '</p>';
		$this->render_thresholds( $min );
		$this->render_refresh( $min, MoversReport::READY === $query['state'] && MoversReport::READY === $page['state'] );
		echo '</div>';

		echo '<div class="magneroseo-cards">';
		$this->render_list( __( 'Top winning keywords', 'magnero-seo' ), __( 'Query', 'magnero-seo' ), $query, 'winners' );
		$this->render_list( __( 'Top losing keywords', 'magnero-seo' ), __( 'Query', 'magnero-seo' ), $query, 'losers' );
		$this->render_list( __( 'Top winning pages', 'magnero-seo' ), __( 'Page', 'magnero-seo' ), $page, 'winners' );
		$this->render_list( __( 'Top losing pages', 'magnero-seo' ), __( 'Page', 'magnero-seo' ), $page, 'losers' );
		echo '</div>';
	}

	/**
	 * The address of the screen.
	 */
	private function screen_url(): string {
		return add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'analytics', admin_url( 'admin.php' ) );
	}

	/**
	 * The minimum of impressions the person posted: one of the offered numbers, the default for anything else.
	 */
	private function posted_min(): int {
		check_admin_referer( self::ACTION );

		return Movers::threshold( isset( $_POST[ self::MIN ] ) && is_string( $_POST[ self::MIN ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::MIN ] ) ) : '' );
	}

	/**
	 * The minimum of impressions the address names: one of the offered numbers, the default for anything else. Navigation only.
	 */
	private function shown_min(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the choice changes which stored rows are listed and nothing else, and it is read as one of four offered numbers.
		return Movers::threshold( isset( $_GET[ self::MIN ] ) && is_string( $_GET[ self::MIN ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::MIN ] ) ) : '' );
	}

	/**
	 * The notice after a refresh: done, still being prepared, or the failure.
	 */
	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a refresh changes nothing, and the value is read as one plain word.
		$notice = isset( $_GET[ self::NOTICE ] ) && is_string( $_GET[ self::NOTICE ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE ] ) ) : '';

		if ( '' === $notice || 'done' === $notice ) {
			return;
		}

		if ( 'pending' === $notice ) {
			echo '<div class="notice notice-info" role="status"><p>' . esc_html__( 'The reports were requested but are not ready yet. This page does not check by itself; refresh again later.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		echo '<div class="notice notice-error"><p>' . esc_html( ConnectionsPanel::message( $notice ) ) . '</p></div>';
	}

	/**
	 * The choice of the minimum of impressions, as plain links.
	 *
	 * @param int $current The minimum that is shown.
	 */
	private function render_thresholds( int $current ): void {
		echo '<p>' . esc_html__( 'Minimum impressions in each period:', 'magnero-seo' ) . ' ';

		foreach ( Movers::THRESHOLDS as $value ) {
			$url = add_query_arg( self::MIN, $value, $this->screen_url() ) . '#' . ( new AdminNavigation() )->section_dom_id( 'analytics', 'overview' );

			echo '<a class="magneroseo-link' . ( $value === $current ? ' is-current' : '' ) . '" href="' . esc_url( $url ) . '"' . ( $value === $current ? ' aria-current="true"' : '' ) . '>' . esc_html( number_format_i18n( $value ) ) . '</a> ';
		}

		echo '</p>';
	}

	/**
	 * The one form that asks the report service for the four reads.
	 *
	 * @param int  $min   The minimum that is shown (kept when the browser comes back).
	 * @param bool $ready Whether both reports are stored already (the button then says refresh).
	 */
	private function render_refresh( int $min, bool $ready ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="' . esc_attr( self::MIN ) . '" value="' . esc_attr( (string) $min ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" /><p>';
		submit_button( $ready ? __( 'Refresh winners and losers', 'magnero-seo' ) : __( 'Compare the two periods', 'magnero-seo' ), 'secondary', 'submit', false );
		echo ' <span class="description">' . esc_html__( 'Asks Google for four reports (two periods, by query and by page); a recent stored answer is reused.', 'magnero-seo' ) . '</span></p></form>';
	}

	/**
	 * One card: the top rows of one list of one dimension.
	 *
	 * @param string               $title  The title of the card.
	 * @param string               $label  The heading of the first column.
	 * @param array<string, mixed> $answer The answer of MoversReport.
	 * @param string               $which  "winners" or "losers".
	 */
	private function render_list( string $title, string $label, array $answer, string $which ): void {
		echo '<div class="magneroseo-card"><header><h3>' . esc_html( $title ) . '</h3></header>';

		$rows = is_array( $answer[ $which ] ?? null ) ? $answer[ $which ] : array();

		if ( MoversReport::READY !== $answer['state'] ) {
			echo '<p>' . esc_html( $this->state_text( $answer ) ) . '</p></div>';

			return;
		}

		if ( array() === $rows ) {
			echo '<p>' . esc_html( 0 === (int) $answer['compared'] ? __( 'No row has enough impressions in both periods to be compared.', 'magnero-seo' ) : __( 'No row moved enough to be listed.', 'magnero-seo' ) ) . '</p></div>';

			return;
		}

		echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr( $title ) . '"><table class="widefat striped magneroseo-table"><caption class="screen-reader-text">' . esc_html( $title ) . '</caption><thead><tr>';
		echo '<th scope="col">' . esc_html( $label ) . '</th><th scope="col">' . esc_html__( 'Position now', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Position before', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Change', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Impressions', 'magnero-seo' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( (string) $row['key'] ) . '</td><td>' . esc_html( number_format_i18n( (float) $row['position'], 1 ) ) . '</td><td>' . esc_html( number_format_i18n( (float) $row['position_before'], 1 ) ) . '</td><td>' . esc_html( ( $row['change'] > 0 ? '+' : '−' ) . number_format_i18n( abs( (float) $row['change'] ), 1 ) ) . '</td><td>' . esc_html( number_format_i18n( (float) $row['impressions'] ) ) . '</td></tr>';
		}

		echo '</tbody></table></div>';

		if ( true === $answer['stale'] ) {
			echo '<p class="magneroseo-note"><span class="magneroseo-badge is-warning">' . esc_html__( 'May be out of date', 'magnero-seo' ) . '</span></p>';
		}

		if ( true === $answer['limited'] ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: %d: rows of each period that were compared at most */ __( 'Only the top %d rows of each period were compared.', 'magnero-seo' ), Movers::ROWS ) ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * Why a card has no list.
	 *
	 * @param array<string, mixed> $answer The answer of MoversReport.
	 */
	private function state_text( array $answer ): string {
		return match ( $answer['state'] ) {
			MoversReport::MISSING => __( 'Nothing is stored for these two periods yet. Use the button above to compare them.', 'magnero-seo' ),
			MoversReport::PENDING => __( 'The reports were requested and are not ready yet.', 'magnero-seo' ),
			default => ConnectionsPanel::message( is_string( $answer['error'] ) && '' !== $answer['error'] ? $answer['error'] : Result::FAILED ),
		};
	}

	/**
	 * The two periods in words.
	 *
	 * @param array<string, mixed> $answer The answer of MoversReport.
	 */
	private function periods_text( array $answer ): string {
		$periods = $answer['periods'];

		return sprintf(
			/* translators: 1: first day of the current period, 2: last day of the current period, 3: first day of the previous period, 4: last day of the previous period */
			__( 'Current period: %1$s to %2$s, compared with %3$s to %4$s.', 'magnero-seo' ),
			$periods['current']['start'],
			$periods['current']['end'],
			$periods['previous']['start'],
			$periods['previous']['end']
		);
	}
}
