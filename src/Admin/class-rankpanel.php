<?php
/**
 * The rank tracker part of the keyword watchlist drawer: daily positions, changes, sparklines and the chart of one keyword.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker\SeriesService;

/**
 * Printed inside the watchlist drawer of the Google tools (the section hands over through the action "magneroseo_gtools_watchlist_series", after its own table of window snapshots), so it is on the screen of the
 * people who may read reports and nowhere else. Showing it reads the stored state and the series table: nothing is sent to Google, no token is asked, no point or state is written. The one thing a view can do
 * is the first preparation of the table itself (CREATE TABLE IF NOT EXISTS and its read-back, the same schema discipline as the redirect tables, once per site: a current marker makes every later view free).
 *
 * What it says, and what it is careful not to say: the figure is Search Console's AVERAGE position of the impressions it reported for the keyword on that day (not a live rank check, not a rank in any one place);
 * a day without a figure is "no data" (Search Console reports only the queries and days it chooses to, and a keyword with no impression has no position), never "not ranking" and never position 0; the newest three
 * days are left out because they are not final yet; a better place is a SMALLER number, shown as an upward arrow. A keyword with a page, device, country or non-web scope has no daily series and says so. The
 * technical maximum is printed with the count; no plan is read here.
 *
 * One operation of its own, "update now" (admin-post, nonce, the reports right): it runs one bounded run of the tracker, the same as the scheduled one, and goes back with one sentence about what happened.
 */
final class RankPanel {

	/**
	 * The admin-post action and the nonce action of "update now".
	 */
	public const ACTION = 'magneroseo_rank';

	/**
	 * The query words: the keyword whose chart is open, the page of the list, the outcome of "update now" and the requests it made.
	 */
	private const DETAIL = 'magneroseo_rank_detail';
	private const PAGE   = 'magneroseo_rank_page';
	private const DONE   = 'magneroseo_rank_done';
	private const SENT   = 'magneroseo_rank_sent';

	/**
	 * The keywords of one page of the list.
	 */
	public const PER_PAGE = 50;

	/**
	 * The fragment that keeps the watchlist drawer open after a link or a redirect.
	 */
	private const FRAGMENT = '#magneroseo-gtools-watchlist-card';

	/**
	 * Creates the panel.
	 *
	 * @param Closure      $service  function (): SeriesService|null, the tracker (null when it does not exist on this site).
	 * @param Closure      $can_read function (): bool, whether the current person may read reports.
	 * @param Closure|null $screen   function (): string, the address of the screen that holds the section (where "update now" goes back to).
	 */
	public function __construct( private readonly Closure $service, private readonly Closure $can_read, private readonly ?Closure $screen = null ) {
	}

	/**
	 * Hooks the section and the form target.
	 */
	public function register(): void {
		add_action( 'magneroseo_gtools_watchlist_series', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Prints the part. Nothing is printed for a person without the reports right or when the tracker does not exist.
	 */
	public function render(): void {
		if ( true !== ( $this->can_read )() ) {
			return;
		}

		$service = ( $this->service )();

		if ( ! $service instanceof SeriesService ) {
			return;
		}

		$page   = max( 1, $this->query_number( self::PAGE ) );
		$view   = $service->overview( ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$detail = $this->query_number( self::DETAIL );

		echo '<section class="magneroseo-rank" id="magneroseo-rank"><h4>' . esc_html__( 'Daily positions', 'magnero-seo' );
		Ui::tip( __( 'One position for each day, from the Search Console report of the keyword (the newest three days are not final and are left out). It is the average position of the impressions Search Console reported that day, not a live check of a search result. Up is better: a smaller number.', 'magnero-seo' ) );
		echo '</h4>';
		$this->render_notice();

		if ( ! $view['ready'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The history table is not ready, so no daily position is shown. It is prepared again on the next visit; nothing was lost.', 'magnero-seo' ) . '</p></section>';

			return;
		}

		echo '<p>' . esc_html( $this->limit_text( $view ) ) . '</p>';

		if ( 0 === $view['tracked'] ) {
			echo '<p>' . esc_html__( 'No keyword has a daily series yet. A keyword without a page, device or country scope on the web search type gets one: its last 16 months are read after it is added, then one more day every day.', 'magnero-seo' ) . '</p></section>';

			return;
		}

		$this->render_table( $view );
		$this->render_pager( $view, $page );

		if ( $detail > 0 ) {
			$this->render_detail( $service, $detail );
		}

		echo '<form class="magneroseo-inline-form" data-magneroseo-nodirty method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		wp_nonce_field( self::ACTION );
		submit_button( __( 'Update the daily history now', 'magnero-seo' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'The history of a new keyword and the refresh of the newest days also run by themselves in the background, a few requests at a time.', 'magnero-seo' ) . '</p></section>';
	}

	/**
	 * "Update now": one bounded run of the tracker for a person with the reports right, then back to the section with one sentence.
	 */
	public function handle(): void {
		if ( true !== ( $this->can_read )() ) {
			wp_die( esc_html__( 'You are not allowed to use the Google tools.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		$service = ( $this->service )();
		$report  = $service instanceof SeriesService ? $service->tick() : array(
			'word'     => 'unavailable',
			'requests' => 0,
		);
		$url     = null === $this->screen ? '' : ( $this->screen )();
		$url     = is_string( $url ) && '' !== $url ? explode( '#', $url, 2 )[0] : add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'connections', admin_url( 'admin.php' ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					self::DONE => (string) $report['word'],
					self::SENT => (int) $report['requests'],
				),
				$url
			) . self::FRAGMENT
		);

		exit;
	}

	/**
	 * The sentence about the last "update now", when the address carries one.
	 */
	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: a fixed word selects which sentence is shown and changes nothing.
		$word = isset( $_GET[ self::DONE ] ) && is_string( $_GET[ self::DONE ] ) ? sanitize_key( wp_unslash( $_GET[ self::DONE ] ) ) : '';

		if ( '' === $word ) {
			return;
		}

		if ( UpgradeNotice::is_word( $word ) ) {
			echo '<div class="notice notice-info is-dismissible magneroseo-notice is-info" role="status"><p>' . wp_kses(
				UpgradeNotice::html( $word ),
				array(
					'a' => array(
						'class'  => true,
						'href'   => true,
						'target' => true,
						'rel'    => true,
					),
				)
			) . '</p></div>';

			return;
		}

		$sent = $this->query_number( self::SENT );
		$text = match ( $word ) {
			'done' => sprintf( /* translators: %d: requests */ _n( 'The daily history was updated (%d request to Search Console). A keyword whose history is not complete continues in the background.', 'The daily history was updated (%d requests to Search Console). A keyword whose history is not complete continues in the background.', $sent, 'magnero-seo' ), $sent ),
			'idle' => __( 'No keyword is switched on and tracked, so nothing was read.', 'magnero-seo' ),
			'off' => __( 'The keyword watchlist is switched off, so nothing was read.', 'magnero-seo' ),
			'no_authority' => __( 'Nobody who added a watched keyword holds the right to read reports now, so nothing was read.', 'magnero-seo' ),
			'not_ready' => __( 'Search Console is not connected or has no property, so nothing was read.', 'magnero-seo' ),
			'budget' => __( 'The daily request budget of the tracker is used up. It goes on tomorrow.', 'magnero-seo' ),
			'pending' => __( 'Search Console has not answered yet. It is tried again shortly; nothing was stored from a pending answer.', 'magnero-seo' ),
			'no_table' => __( 'The history table could not be prepared, so nothing was read. Nothing was lost.', 'magnero-seo' ),
			default => __( 'The run stopped because Search Console did not answer as needed. It is tried again later; nothing wrong was stored.', 'magnero-seo' ),
		};

		echo '<div class="magneroseo-notice is-info" role="status"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * The count against the technical maximum of the watchlist (the same for every site; the plan is the control panel's decision and is shown by its own answer).
	 *
	 * @param array<string, mixed> $view The overview.
	 */
	private function limit_text( array $view ): string {
		$text = sprintf(
			/* translators: 1: keywords on the watchlist, 2: the most keywords the watchlist can hold */
			__( '%1$d of %2$d keywords on the watchlist.', 'magnero-seo' ),
			(int) $view['total'],
			(int) $view['limit']
		);

		if ( (int) $view['total'] >= (int) $view['limit'] ) {
			$text .= ' ' . __( 'The limit is reached: remove a keyword to add another.', 'magnero-seo' );
		}

		return $text;
	}

	/**
	 * The table of the keywords of one page.
	 *
	 * @param array<string, mixed> $view The overview.
	 */
	private function render_table( array $view ): void {
		echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'Daily positions of the watched keywords', 'magnero-seo' ) . '"><table class="widefat striped magneroseo-table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Keyword', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Position', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( '7 days', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( '28 days', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Last 28 days', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'History', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Chart', 'magnero-seo' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( (array) $view['rows'] as $row ) {
			echo '<tr><td>' . esc_html( (string) $row['query'] ) . ( '' === (string) $row['label'] ? '' : ' <em>' . esc_html( (string) $row['label'] ) . '</em>' ) . ( true === $row['enabled'] ? '' : '<br /><small>' . esc_html__( 'Switched off: not read', 'magnero-seo' ) . '</small>' ) . '</td>';

			if ( true !== $row['tracked'] ) {
				echo '<td colspan="6">' . esc_html__( 'No daily series: a page, device, country or search type other than web is a scope that the report cannot read exactly. The window snapshots above still apply.', 'magnero-seo' ) . '</td></tr>';

				continue;
			}

			$trend  = (array) $row['trend'];
			$latest = $trend['latest'] ?? null;

			if ( ! is_array( $latest ) ) {
				echo '<td>' . esc_html__( 'No data', 'magnero-seo' ) . '<br /><small>' . esc_html__( 'Search Console reported no position for the last 28 days.', 'magnero-seo' ) . '</small></td>';
			} else {
				echo '<td><strong>' . esc_html( number_format_i18n( (float) $latest['position'], 1 ) ) . '</strong><br /><small>' . esc_html( (string) $latest['day'] ) . '</small></td>';
			}

			echo '<td>' . wp_kses( $this->change_cell( $trend['change_7'] ?? null ), Kses::admin() ) . '</td><td>' . wp_kses( $this->change_cell( $trend['change_28'] ?? null ), Kses::admin() ) . '</td>';
			echo '<td>' . wp_kses( $this->spark_cell( (array) ( $trend['spark'] ?? array() ) ), Kses::admin() ) . '</td>';
			echo '<td>' . esc_html( $this->history_text( $row, (int) $view['windows'] ) ) . '</td>';
			echo '<td><a class="button button-small" href="' . esc_url( add_query_arg( self::DETAIL, (int) $row['id'], remove_query_arg( array( self::DONE, self::SENT ) ) ) . self::FRAGMENT ) . '">' . esc_html__( 'Show', 'magnero-seo' ) . '</a></td></tr>';
		}

		echo '</tbody></table></div>';
		echo '<p class="description">' . esc_html__( 'An upward arrow means a better place (a smaller number). The change compares the impression-weighted average of the last 7 (or 28) days with the same number of days before them. "No data" means Search Console reported nothing for the period: it does not mean the keyword is not ranking.', 'magnero-seo' ) . '</p>';
	}

	/**
	 * One change cell: a badge with an arrow, the number of positions and a sentence for a screen reader; "No data" for a period without a figure.
	 *
	 * @param mixed $change The change of the reading, or null.
	 */
	private function change_cell( mixed $change ): string {
		if ( ! is_array( $change ) ) {
			return esc_html__( 'No data', 'magnero-seo' );
		}

		$size = number_format_i18n( abs( (float) $change['gain'] ), 1 );

		return match ( (string) $change['direction'] ) {
			'up' => '<span class="magneroseo-badge is-success"><span aria-hidden="true">&#9650;</span> ' . esc_html( $size ) . '<span class="screen-reader-text"> ' . esc_html( sprintf( /* translators: %s: positions */ __( 'Better by %s positions', 'magnero-seo' ), $size ) ) . '</span></span>',
			'down' => '<span class="magneroseo-badge is-danger"><span aria-hidden="true">&#9660;</span> ' . esc_html( $size ) . '<span class="screen-reader-text"> ' . esc_html( sprintf( /* translators: %s: positions */ __( 'Worse by %s positions', 'magnero-seo' ), $size ) ) . '</span></span>',
			default => '<span class="magneroseo-badge is-neutral"><span aria-hidden="true">&#9644;</span><span class="screen-reader-text"> ' . esc_html__( 'About the same', 'magnero-seo' ) . '</span></span>',
		};
	}

	/**
	 * The sparkline cell: the SVG, or the words "No data" when the 28 days have no figure.
	 *
	 * @param array<int, mixed> $values The positions of the last 28 days (null for a gap).
	 */
	private function spark_cell( array $values ): string {
		$clean = array();

		foreach ( $values as $value ) {
			$clean[] = is_float( $value ) || is_int( $value ) ? (float) $value : null;
		}

		$svg = RankChart::spark( $clean, __( 'Average position for each of the last 28 days; a gap is a day without data.', 'magnero-seo' ) );

		return '' === $svg ? esc_html__( 'No data', 'magnero-seo' ) : $svg;
	}

	/**
	 * How far the history of a keyword is read.
	 *
	 * @param array<string, mixed> $row     The row.
	 * @param int                  $windows The parts of a whole history.
	 */
	private function history_text( array $row, int $windows ): string {
		if ( (int) $row['done'] >= $windows ) {
			return true === $row['failing'] ? __( 'Complete; the last refresh failed and is tried again', 'magnero-seo' ) : __( 'Complete (16 months)', 'magnero-seo' );
		}

		$text = sprintf( /* translators: 1: parts read, 2: parts in all */ __( 'Reading: %1$d of %2$d parts', 'magnero-seo' ), (int) $row['done'], $windows );

		return true === $row['failing'] ? $text . ' ' . __( '(tried again later)', 'magnero-seo' ) : $text;
	}

	/**
	 * The previous and next links of the list.
	 *
	 * @param array<string, mixed> $view The overview.
	 * @param int                  $page The page now.
	 */
	private function render_pager( array $view, int $page ): void {
		$pages = (int) ceil( (int) $view['total'] / self::PER_PAGE );

		if ( $pages < 2 ) {
			return;
		}

		$page = max( 1, min( $page, $pages ) );

		echo '<p class="magneroseo-inline-actions">' . esc_html( sprintf( /* translators: 1: page, 2: pages */ __( 'Page %1$d of %2$d', 'magnero-seo' ), $page, $pages ) ) . ' ';

		if ( $page > 1 ) {
			echo '<a class="button button-small" href="' . esc_url( add_query_arg( self::PAGE, $page - 1, remove_query_arg( array( self::DETAIL, self::DONE, self::SENT ) ) ) . self::FRAGMENT ) . '">' . esc_html__( 'Previous', 'magnero-seo' ) . '</a> ';
		}

		if ( $page < $pages ) {
			echo '<a class="button button-small" href="' . esc_url( add_query_arg( self::PAGE, $page + 1, remove_query_arg( array( self::DETAIL, self::DONE, self::SENT ) ) ) . self::FRAGMENT ) . '">' . esc_html__( 'Next', 'magnero-seo' ) . '</a>';
		}

		echo '</p>';
	}

	/**
	 * The chart and the figures of one keyword.
	 *
	 * @param SeriesService $service The tracker.
	 * @param int           $id      The keyword id.
	 */
	private function render_detail( SeriesService $service, int $id ): void {
		$detail = $service->detail( $id );

		if ( null === $detail ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'That keyword has no daily series (it is not on the list, or it has a scope the report cannot read exactly).', 'magnero-seo' ) . '</p>';

			return;
		}

		$keyword = (array) $detail['keyword'];
		$points  = (array) $detail['points'];

		echo '<div class="magneroseo-rank-detail"><h4>' . esc_html( sprintf( /* translators: %s: the keyword */ __( 'Daily position of "%s"', 'magnero-seo' ), (string) $keyword['query'] ) ) . '</h4>';

		if ( array() === $points ) {
			echo '<p>' . esc_html__( 'No data yet: either the history is still being read, or Search Console reported no position for this keyword in the last 16 months. That is not the same as "not ranking".', 'magnero-seo' ) . '</p>';
		} else {
			$best  = min( array_map( static fn ( array $point ): float => (float) $point['position'], $points ) );
			$worst = max( array_map( static fn ( array $point ): float => (float) $point['position'], $points ) );
			$svg   = RankChart::line( $points, (string) $detail['floor'], (string) $detail['end'], __( 'Average position for each day with data, newest on the right; up is better and a gap is a day without data.', 'magnero-seo' ) );

			echo wp_kses( $svg, Kses::admin() );
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: days with data, 2: best position, 3: worst position, 4: first day, 5: last day */
					__( '%1$d days with data between %4$s and %5$s. Best day: %2$s. Weakest day: %3$s. Days without a line segment have no data.', 'magnero-seo' ),
					count( $points ),
					number_format_i18n( $best, 1 ),
					number_format_i18n( $worst, 1 ),
					(string) $detail['floor'],
					(string) $detail['end']
				)
			) . '</p>';
		}

		echo '<p><a class="button button-small" href="' . esc_url( remove_query_arg( array( self::DETAIL, self::DONE, self::SENT ) ) . self::FRAGMENT ) . '">' . esc_html__( 'Close the chart', 'magnero-seo' ) . '</a></p></div>';
	}

	/**
	 * A number of the address (navigation only).
	 *
	 * @param string $key The query word.
	 */
	private function query_number( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the number selects which stored rows are shown and changes nothing.
		$text = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';

		return 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) ? (int) $text : 0;
	}
}
