<?php
/**
 * The "AdSense earnings" card on the Overview of the Analytics screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerAdsense;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerAdsenseRequest;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerShape;

/**
 * One card, "AdSense earnings": the estimated earnings, page views, clicks and page RPM of the AdSense account chosen under Connections, for the last 7, 28 or 90 whole days, with the daily earnings as a small chart.
 * Showing the card reads what the site kept and nothing else: it asks Google and the broker nothing and writes nothing. The report is asked for by an explicit POST (the action "magneroseo_analytics_adsense", its own
 * nonce and the reports capability of the service), after which the browser is sent back to show the kept answer. The range is a choice of plain links (read as one of three numbers; navigation only, it changes nothing).
 *
 * Every number comes from the broker's answer for the range, in the currency Google states for the account (written beside the amount, never converted). The card is offered only while the person may read the
 * reports and the central Google source is chosen (BrokerAdsense::available()); a card with nothing to show says why (nothing kept yet, no account chosen, AdSense not allowed, the connection must be renewed) and shows
 * no placeholder figure. A kept report older than the hour the broker advertised, or one the broker answered from its last page, is marked as possibly out of date.
 */
final class AdsensePanel {

	/**
	 * The admin-post action of a refresh.
	 */
	public const ACTION = AnalyticsPanel::ACTION . '_adsense';

	/**
	 * The filter the tracking form asks for the AdSense publisher ID it may suggest (an empty text for none).
	 */
	public const SUGGESTION_FILTER = 'magneroseo_adsense_publisher_suggestion';

	/**
	 * The query words of the range that is shown and of the notice after a refresh.
	 */
	private const DAYS   = self::ACTION . '_days';
	private const NOTICE = self::ACTION . '_notice';

	/**
	 * Creates the panel.
	 *
	 * @param BrokerAdsense $adsense The AdSense earnings service (what is kept, and the explicit refresh).
	 */
	public function __construct( private readonly BrokerAdsense $adsense ) {
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		// The tracking form offers the publisher ID of the connected AdSense account when its own field is empty (the person picks it; nothing is filled in or saved by this).
		add_filter( self::SUGGESTION_FILTER, array( $this, 'suggestion' ) );
	}

	/**
	 * The filter answer: the publisher ID of the account of the last kept report, else what the filter was given. Local only.
	 *
	 * @param mixed $current The value so far.
	 */
	public function suggestion( mixed $current ): string {
		return $this->adsense->publisher_id() ?? ( is_string( $current ) ? $current : '' );
	}

	/**
	 * The form target: the reports capability, the nonce, then one request for the range through the earnings service, and back to the screen.
	 */
	public function handle(): void {
		if ( ! $this->adsense->available() ) {
			wp_die( esc_html__( 'You are not allowed to read these reports.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Method check precedes nonce verification.
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		$days = $this->posted_days();
		$word = $this->adsense->refresh( $days );

		wp_safe_redirect(
			add_query_arg(
				array(
					self::DAYS   => $days,
					self::NOTICE => $word,
				),
				$this->screen_url()
			) . '#' . ( new AdminNavigation() )->section_dom_id( 'analytics', 'overview' )
		);
		exit;
	}

	/**
	 * Prints the card (and the notice of the last refresh) from what the site kept. Nothing is printed for a person who may not read the report or while the central source is not chosen.
	 */
	public function render(): void {
		if ( ! $this->adsense->available() ) {
			return;
		}

		$days   = $this->shown_days();
		$stored = $this->adsense->stored( $days );

		$this->render_notice();

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'AdSense earnings', 'magnero-seo' ) . '</h3></header>';
		echo '<p class="description">' . esc_html__( 'Estimated earnings of the AdSense account you chose under Connections, from Google. They are estimates: AdSense may change them until the month is closed.', 'magnero-seo' ) . '</p>';
		$this->render_ranges( $days );

		if ( null === $stored ) {
			Ui::state( 'empty', __( 'No earnings are kept for this range', 'magnero-seo' ), __( 'Press the button to ask Google for the last days. Choose the AdSense account first under Connections (Change properties) if you have not.', 'magnero-seo' ), '', '', true );
		} else {
			$this->render_report( $stored );
		}

		$this->render_refresh( $days, null !== $stored );
		echo '</div>';
	}

	/**
	 * The address of the screen.
	 */
	private function screen_url(): string {
		return add_query_arg( array( 'page' => AdminNavigation::SLUG_PREFIX . 'analytics' ), admin_url( 'admin.php' ) );
	}

	/**
	 * The range the person posted: one of the offered numbers, the first for anything else.
	 */
	private function posted_days(): int {
		// The nonce handle() accepted is verified again at the read; without it the first offered range is used.
		$value = isset( $_POST['_wpnonce'] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::ACTION ) && isset( $_POST[ self::DAYS ] ) && is_string( $_POST[ self::DAYS ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::DAYS ] ) ) : '';

		return self::range_of( $value );
	}

	/**
	 * The range the address names: one of the offered numbers, 28 for anything else. Navigation only.
	 */
	private function shown_days(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the choice changes which kept report is shown and nothing else, and it is read as one of three offered numbers.
		return self::range_of( isset( $_GET[ self::DAYS ] ) && is_string( $_GET[ self::DAYS ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::DAYS ] ) ) : '' );
	}

	/**
	 * One of the offered ranges for a text; 28 days for anything that is not exactly one of them.
	 *
	 * @param string $value The text.
	 */
	private static function range_of( string $value ): int {
		foreach ( BrokerAdsenseRequest::RANGES as $days ) {
			if ( (string) $days === $value ) {
				return $days;
			}
		}

		return 28;
	}

	/**
	 * The notice after a refresh: nothing for a good one, else why it did not give a fresh report.
	 */
	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a refresh changes nothing, and the value is read as one plain word.
		$word = isset( $_GET[ self::NOTICE ] ) && is_string( $_GET[ self::NOTICE ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE ] ) ) : '';

		if ( '' === $word || 'ok' === $word ) {
			return;
		}

		if ( UpgradeNotice::is_word( $word ) ) {
			// A plan refusal is no failure of the connection: a calm notice with the link to the plans (the text is escaped inside).
			echo '<div class="notice notice-warning is-dismissible" role="status"><p>' . wp_kses( UpgradeNotice::html( $word ), Kses::admin() ) . '</p></div>';

			return;
		}

		$class = in_array( $word, array( 'pending', 'stale' ), true ) ? 'notice-info' : 'notice-error';

		echo '<div class="notice ' . esc_attr( $class ) . '" role="' . ( 'notice-error' === $class ? 'alert' : 'status' ) . '"><p>' . esc_html( self::message( $word ) ) . '</p></div>';
	}

	/**
	 * What a result word of the earnings service says to the person. Unknown words say the general failure.
	 *
	 * @param string $word The result word.
	 */
	public static function message( string $word ): string {
		return match ( $word ) {
			'stale' => __( 'Google could not be asked just now, so the last AdSense report is shown again.', 'magnero-seo' ),
			'pending' => __( 'The AdSense report was requested but is not ready yet. This page does not check by itself; press the button again later.', 'magnero-seo' ),
			'no_account' => __( 'No AdSense account is chosen for this site. Choose one under Connections (Change properties).', 'magnero-seo' ),
			'not_granted' => __( 'Your Google connection does not allow AdSense, or it was renewed since you chose the account. Connect Google again under Connections to allow it.', 'magnero-seo' ),
			'needs_reconnect' => __( 'The Google connection must be renewed. Reconnect it under Connections.', 'magnero-seo' ),
			'access_removed' => __( 'Google no longer lets this connection read the AdSense account. Choose the account again under Connections.', 'magnero-seo' ),
			'quota' => __( 'Google’s limit was reached for now. Try again later.', 'magnero-seo' ),
			'unavailable', 'google_error' => __( 'Google could not be reached just now. Try again later.', 'magnero-seo' ),
			'not_connected' => __( 'This site is not connected to a Google account. Connect it under Connections.', 'magnero-seo' ),
			'forbidden' => __( 'You are not allowed to read these reports.', 'magnero-seo' ),
			'auth_expired' => __( 'The request to Magnero could not be verified. Try again, and if it persists, reconnect the site under Connections.', 'magnero-seo' ),
			'disabled' => __( 'The Google connection is switched off at Magnero for now.', 'magnero-seo' ),
			UpgradeNotice::UPGRADE, UpgradeNotice::KEYWORD_LIMIT => UpgradeNotice::text( $word ),
			default => __( 'The AdSense earnings could not be read.', 'magnero-seo' ),
		};
	}

	/**
	 * The choice of the range, as plain links.
	 *
	 * @param int $current The range that is shown.
	 */
	private function render_ranges( int $current ): void {
		echo '<p>' . esc_html__( 'Range:', 'magnero-seo' ) . ' ';

		foreach ( BrokerAdsenseRequest::RANGES as $days ) {
			$url   = add_query_arg( array( self::DAYS => $days ), $this->screen_url() ) . '#' . ( new AdminNavigation() )->section_dom_id( 'analytics', 'overview' );
			$label = sprintf( /* translators: %d: number of days */ _n( 'Last %d day', 'Last %d days', $days, 'magnero-seo' ), $days );

			echo '<a class="magneroseo-link' . ( $days === $current ? ' is-current' : '' ) . '" href="' . esc_url( $url ) . '"' . ( $days === $current ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a> ';
		}

		echo '</p>';
	}

	/**
	 * The kept report: the four totals, the chart of the days, the freshness and the account.
	 *
	 * @param array{status: string, account: string, currency: string, rows: list<array<string, mixed>>, totals: array<string, mixed>, fetched_at: int, fresh_until: int, start_date: string, end_date: string} $stored What the site kept.
	 */
	private function render_report( array $stored ): void {
		$totals = $stored['totals'];

		Ui::metrics_open();
		Ui::metric(
			/* translators: %s: three-letter currency code of the AdSense account */
			sprintf( __( 'Estimated earnings (%s)', 'magnero-seo' ), $stored['currency'] ),
			number_format_i18n( (float) $totals['earnings'], 2 ),
			sprintf( /* translators: 1: first day, 2: last day */ __( '%1$s to %2$s', 'magnero-seo' ), $stored['start_date'], $stored['end_date'] )
		);
		Ui::metric( __( 'Page views', 'magnero-seo' ), number_format_i18n( (int) $totals['page_views'] ) );
		Ui::metric( __( 'Clicks', 'magnero-seo' ), number_format_i18n( (int) $totals['clicks'] ) );
		Ui::metric( __( 'Page RPM', 'magnero-seo' ), number_format_i18n( (float) $totals['rpm'], 2 ), __( 'Estimated earnings per 1,000 page views.', 'magnero-seo' ) );
		Ui::metrics_close();

		if ( array() === $stored['rows'] ) {
			echo '<p>' . esc_html__( 'Google returned no earnings for this range.', 'magnero-seo' ) . '</p>';
		} else {
			$this->render_chart( $stored );
		}

		$old = $stored['fresh_until'] < time() || 'stale' === $stored['status'];

		echo '<p class="magneroseo-note">' . esc_html(
			sprintf( /* translators: 1: date and time the report was fetched, 2: AdSense account name */ __( 'Fetched %1$s for %2$s.', 'magnero-seo' ), (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $stored['fetched_at'] ), substr( $stored['account'], strlen( 'accounts/' ) ) )
		);

		if ( $old ) {
			echo ' <span class="magneroseo-badge is-warning">' . esc_html__( 'May be out of date', 'magnero-seo' ) . '</span>';
		}

		echo '</p>';
	}

	/**
	 * The chart of the daily earnings: a line over the days of the range (a day Google did not report is a day with no earnings), drawn from the very rows above.
	 *
	 * @param array{rows: list<array<string, mixed>>, start_date: string, end_date: string, currency: string} $stored What the site kept.
	 */
	private function render_chart( array $stored ): void {
		$span = BrokerShape::span( $stored['start_date'], $stored['end_date'] ) ?? 0;

		if ( $span < 2 ) {
			return;
		}

		$by_day = array();
		$max    = 0.0;

		foreach ( $stored['rows'] as $row ) {
			$by_day[ (string) $row['date'] ] = (float) $row['earnings'];
			$max                             = max( $max, (float) $row['earnings'] );
		}

		$width  = 600;
		$height = 72;
		$points = array();

		for ( $index = 0; $index < $span; $index++ ) {
			$day      = gmdate( 'Y-m-d', (int) strtotime( $stored['start_date'] . ' UTC' ) + ( $index * 86400 ) );
			$value    = $by_day[ $day ] ?? 0.0;
			$x        = round( $index / ( $span - 1 ) * $width, 1 );
			$y        = $max > 0.0 ? round( $height - 4 - ( $value / $max ) * ( $height - 8 ), 1 ) : $height - 4;
			$points[] = $x . ',' . $y;
		}

		$title = sprintf( /* translators: %s: currency code */ __( 'Estimated daily earnings (%s)', 'magnero-seo' ), $stored['currency'] );

		echo '<figure class="magneroseo-chart"><svg role="img" aria-labelledby="magneroseo-adsense-title magneroseo-adsense-desc" viewBox="0 0 ' . esc_attr( (string) $width ) . ' ' . esc_attr( (string) $height ) . '" width="100%" height="' . esc_attr( (string) $height ) . '" preserveAspectRatio="none">';
		echo '<title id="magneroseo-adsense-title">' . esc_html( $title ) . '</title>';
		echo '<desc id="magneroseo-adsense-desc">' . esc_html( sprintf( /* translators: 1: number of days, 2: highest daily amount */ __( 'Line chart of the earnings of %1$d days; the highest day is %2$s.', 'magnero-seo' ), $span, number_format_i18n( $max, 2 ) ) ) . '</desc>';
		echo '<polyline points="' . esc_attr( implode( ' ', $points ) ) . '" fill="none" stroke="currentColor" stroke-width="2" vector-effect="non-scaling-stroke" />';
		echo '</svg><figcaption class="description">' . esc_html( $title ) . '</figcaption></figure>';
	}

	/**
	 * The one form that asks the broker for the range.
	 *
	 * @param int  $days Range that is shown (kept when the browser comes back).
	 * @param bool $kept Whether a report is kept already (the button then says refresh).
	 */
	private function render_refresh( int $days, bool $kept ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="' . esc_attr( self::DAYS ) . '" value="' . esc_attr( (string) $days ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" /><p>';
		submit_button( $kept ? __( 'Refresh the AdSense earnings', 'magnero-seo' ) : __( 'Get the AdSense earnings', 'magnero-seo' ), 'secondary', 'submit', false );
		echo ' <span class="description">' . esc_html__( 'Asks Google through Magnero for the days of this range; a recent answer is reused.', 'magnero-seo' ) . '</span></p></form>';
	}
}
