<?php
/**
 * The Analytics screen: Search Console and Google Analytics 4 reports as Google returned them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use JsonException;
use MagneroSEO\Domain\Analytics\Bars;
use MagneroSEO\Domain\Analytics\Bounds;
use MagneroSEO\Domain\Analytics\Ga4Query;
use MagneroSEO\Domain\Analytics\Outcome;
use MagneroSEO\Domain\Analytics\Reports;
use MagneroSEO\Domain\Analytics\SearchQuery;
use MagneroSEO\Domain\Analytics\Table;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\Service;

/**
 * The content of the Analytics screen: for each of the two services, whether a report can be run (the module is on, the service is connected and a
 * property is chosen under Connections), the form of the bounded query and the last report as tables and a plain bar chart. It prints content
 * only; the heading and the place in the menu belong to the settings page, which calls render().
 *
 * The content is the tabs of the original design, printed as sections of the screen (the script turns them into tabs; without it they follow each other): the Overview (the four numbers and the chart of the
 * stored Search Console report: a number only where Google gave a total, otherwise "Not known"), then the report of each service with its form. The Google tools and the visitor measurement print their own sections
 * after these.
 *
 * Showing the screen reads the stored reports and nothing else: it asks Google nothing and writes nothing. A report is run by an explicit POST (the
 * action "magneroseo_analytics", one operation per service, its own nonce and the report capability of the service), after which the browser is sent
 * back to the screen to show the stored answer. Every number, label and row on the screen comes from the response of the API; a page that has
 * nothing to show says why (not connected, off, no property, no rows, expired, quota, error) and shows no placeholder figures. A stored answer is
 * shown with the time it was fetched and marked when it is older than the service keeps it fresh or when it could not be refreshed. The screen has
 * no access to the configuration, the secret store or any token: only the report service does.
 *
 * A report service may answer that the request was accepted and the report is not ready (Outcome::PENDING). That is neither an empty report nor a failure: the browser is sent back with the same
 * selection that was asked, and the screen says in an information notice that it is not ready, shows no table in its place and does not check again by itself (no polling, no request on a page view);
 * running the same report again is the person's act. The selection travels in the address for display only, is read back as plain bounded words and numbers and changes nothing.
 */
final class AnalyticsPanel {

	/**
	 * The admin-post action of a report run.
	 */
	public const ACTION = 'magneroseo_analytics';

	/**
	 * The prefix of the nonce action of an operation: the prefix and the service.
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The name of the posted array that holds the query fields.
	 */
	public const FIELD = self::ACTION . '_input';

	/**
	 * The query word that names the service a report belongs to.
	 */
	private const SERVICE = self::ACTION . '_service';

	/**
	 * The query word of the stored report to show: 32 hexadecimal characters.
	 */
	private const REPORT = self::ACTION . '_report';

	/**
	 * The query word of a refusal or a failure: a code of Result.
	 */
	private const ERROR = self::ACTION . '_error';

	/**
	 * The code of a report that Google answered but that is too heavy to be kept, so the screen cannot show it.
	 */
	private const NOT_KEPT = 'not_kept';

	/**
	 * The query word of the fields a query was refused for: names separated by commas.
	 */
	private const FIELDS = self::ACTION . '_fields';

	/**
	 * The query word of a report that was accepted and is not ready: the selection that was asked, as JSON.
	 */
	private const PENDING = self::ACTION . '_pending';

	/**
	 * The most bytes of that JSON that are written and read (checked before it is put in the address and before it is decoded): the longest valid query, a filter text of 200 characters with the rest of its fields, is well inside it.
	 */
	private const PENDING_MAX = 4096;

	/**
	 * Days back a range ends by default, per service (Search Console's finalized data lags about two days).
	 */
	private const LAG = array(
		Service::SEARCH_CONSOLE => 2,
		Service::GA4            => 1,
	);

	/**
	 * Creates the panel.
	 *
	 * @param Reports           $reports The reports; it decides who may read them.
	 * @param AdsensePanel|null $adsense The "AdSense earnings" card of the Overview (its own form target); none when the central AdSense earnings do not exist on this request.
	 */
	public function __construct( private readonly Reports $reports, private readonly ?AdsensePanel $adsense = null ) {
		$this->movers = new MoversPanel( $reports );
	}

	/**
	 * The cards of winning and losing keywords and pages of the Overview (its own form target, over the same reports).
	 *
	 * @var MoversPanel
	 */
	private readonly MoversPanel $movers;

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		$this->movers->register();
		$this->adsense?->register();
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The address of the screen.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'analytics', admin_url( 'admin.php' ) );
	}

	/**
	 * Prints the content of the screen.
	 */
	public function render(): void {
		$status = $this->reports->status();

		if ( null === $status ) {
			return;
		}

		$this->render_error();
		$this->render_pending();

		// What is stored for each service that is ready, read once and in the order of the services (as before); it is what the Overview and the tab of the service show.
		$stored = array();

		foreach ( Service::ids() as $service ) {
			$stored[ $service ] = Reports::READY === $status[ $service ]['state'] ? $this->reports->stored( $service, $this->report_key( $service ) ) : null;
		}

		// The tabs of the screen, as the original has them: Overview first, then the reports of each service. They are sections of the screen (the script turns them into tabs; without it they follow each other).
		$this->section_open( 'overview', __( 'Overview', 'magnero-seo' ) );
		echo '<p class="magneroseo-note">' . esc_html__( 'Reports come straight from Google for the property you chose under Connections. A table shows exactly the rows Google returned; the chart is drawn from the same rows. If Google has no data, or cannot be reached, this page says so and shows nothing in its place.', 'magnero-seo' ) . '</p>';
		// A report of Search Console that was asked and is not ready: the stored report is not shown in its place, and neither is the empty state of "nothing stored".
		$waiting = array() !== $this->pending_query( Service::SEARCH_CONSOLE );

		$this->render_overview( $status[ Service::SEARCH_CONSOLE ], $waiting ? null : $stored[ Service::SEARCH_CONSOLE ], $waiting );

		// Winning and losing keywords and pages: two stored periods joined on the site; shown only where Search Console can give a report (the card above says why when it cannot).
		if ( Reports::READY === $status[ Service::SEARCH_CONSOLE ]['state'] ) {
			$this->movers->render();
		}

		// The earnings of the AdSense account chosen under Connections: the kept report only (it asks nothing on a page view); printed only while the person may read it and the central source is chosen.
		$this->adsense?->render();

		echo '</section>';

		foreach ( Service::ids() as $service ) {
			$this->section_open( $this->section_id( $service ), ConnectionsPanel::service_label( $service ) );
			$this->render_service( $service, $status[ $service ], $stored[ $service ] );
			echo '</section>';
		}
	}

	/**
	 * Opens a section of the screen (the tab of the original design): the same markup as every section of the settings page, so that the script's tabs find it.
	 *
	 * @param string $section Section id.
	 * @param string $label   Name of the tab.
	 */
	private function section_open( string $section, string $label ): void {
		echo '<section class="magneroseo-section" id="' . esc_attr( ( new AdminNavigation() )->section_dom_id( 'analytics', $section ) ) . '" data-section="' . esc_attr( $section ) . '" data-label="' . esc_attr( $label ) . '"><h3 class="magneroseo-section-title">' . esc_html( $label ) . '</h3>';
	}

	/**
	 * The id of the section of a service.
	 *
	 * @param string $service The service id.
	 */
	private function section_id( string $service ): string {
		return str_replace( '_', '-', $service );
	}

	/**
	 * The key of the stored report the address names for this service, or null for the newest one.
	 *
	 * @param string $service The service id.
	 */
	private function report_key( string $service ): ?string {
		return $service === $this->query_value( self::SERVICE ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $this->query_value( self::REPORT ) ) ? $this->query_value( self::REPORT ) : null;
	}

	/**
	 * The form target: checks the capability, the service and its nonce, builds the bounded query, runs it and goes back to the screen.
	 */
	public function handle(): void {
		if ( ! $this->reports->allowed() ) {
			wp_die( esc_html__( 'You are not allowed to read these reports.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Method check precedes nonce verification.
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$service = $this->posted_service();

		if ( null === $service ) {
			wp_die( esc_html__( 'The link you followed has expired.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $service );

		$posted  = $this->posted_fields( $service );
		$input   = $this->query_fields( $posted, $service );
		$today   = Bounds::today( time() );
		$refresh = isset( $posted['refresh'] );
		$parsed  = Service::SEARCH_CONSOLE === $service ? SearchQuery::from_input( $input, $today ) : Ga4Query::from_input( $input, $today );

		if ( null === $parsed['query'] ) {
			$this->back( $service, '', Result::INVALID, implode( ',', $parsed['issues'] ) );
		}

		$outcome = $parsed['query'] instanceof SearchQuery ? $this->reports->search( $parsed['query'], $refresh ) : $this->reports->ga4( $parsed['query'], $refresh );
		$error   = $outcome->error;

		// Accepted and not ready: not a failure and not an empty report, and nothing was stored. The same selection comes back, so the screen can say what is waited for.
		if ( Outcome::PENDING === $outcome->state() ) {
			$this->back( $service, '', '', '', $outcome->query );
		}

		// Google answered, but the table is too heavy to keep, and the screen shows only what is kept: say so instead of showing nothing.
		if ( '' === $error && null !== $outcome->table && '' === $outcome->key ) {
			$error = self::NOT_KEPT;
		}

		$this->back( $service, $outcome->key, $error, '' );
	}

	/**
	 * Sends the browser back to the screen and ends the request.
	 *
	 * @param string                    $service The service the report belongs to.
	 * @param string                    $key     The key of the stored report, empty for none.
	 * @param string                    $error   A code of Result, empty for none.
	 * @param string                    $fields  The names of the fields a query was refused for.
	 * @param array<string, mixed>|null $pending The selection of a report that was accepted and is not ready, null when the report is not pending.
	 */
	private function back( string $service, string $key, string $error, string $fields, ?array $pending = null ): never {
		$args = array( self::SERVICE => $service );

		if ( null !== $pending ) {
			// The JSON is written as it is (UTF-8 and slashes unescaped), so a longest valid filter text of 200 characters stays well inside the cap. A query that cannot be encoded or is over the cap is
			// never cut down or dropped: the run is reported with the fixed failure instead of an empty or successful screen. The one rawurlencode is the only encoding (add_query_arg() adds none).
			$json = wp_json_encode( $pending, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

			if ( is_string( $json ) && strlen( $json ) <= self::PENDING_MAX ) {
				$args[ self::PENDING ] = rawurlencode( $json );
			} else {
				$error = Result::FAILED;
			}
		}

		if ( 1 === preg_match( '/^[0-9a-f]{32}$/D', $key ) ) {
			$args[ self::REPORT ] = $key;
		}

		if ( '' !== $error ) {
			$args[ self::ERROR ] = $error;
		}

		if ( '' !== $fields && 1 === preg_match( '/^[a-z]{1,20}(?:,[a-z]{1,20}){0,5}$/D', $fields ) ) {
			$args[ self::FIELDS ] = $fields;
		}

		// The query is what it was; the fragment only names the tab of the service, so that the script opens it (the report that was run is in it).
		wp_safe_redirect( add_query_arg( $args, $this->screen_url() ) . '#' . ( new AdminNavigation() )->section_dom_id( 'analytics', $this->section_id( $service ) ) );
		exit;
	}

	/**
	 * The service the request names, or null when it names none that exists.
	 */
	private function posted_service(): ?string {
		// The service is the one whose nonce the request carries: the posted service field is not read before a nonce is verified.
		foreach ( Service::ids() as $service ) {
			if ( isset( $_POST['_wpnonce'] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $service ) ) {
				return $service;
			}
		}

		return null;
	}

	/**
	 * The posted fields, unslashed and otherwise exactly as posted; empty unless the nonce of the report verifies.
	 *
	 * @param string $service The service whose nonce handle() accepted.
	 * @return array<array-key, mixed>
	 */
	private function posted_fields( string $service ): array {
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $service ) ) {
			return array();
		}

		// Tags are stripped while percent-encoding (e.g. page filter URLs) stays intact; the query parsers judge every field strictly.
		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'wp_strip_all_tags' ) : array();

		return is_array( $posted ) ? $posted : array();
	}

	/**
	 * The fields of a query from the posted form: the preset or custom dates and the two group-by selects folded into one list.
	 *
	 * @param array<array-key, mixed> $posted  The posted fields.
	 * @param string                  $service The service id.
	 * @return array<string, mixed>
	 */
	private function query_fields( array $posted, string $service ): array {
		$range = is_string( $posted['range'] ?? null ) ? $posted['range'] : '28';
		$dates = in_array( $range, array( '7', '28', '90' ), true )
			? Bounds::last_days( (int) $range, self::LAG[ $service ], Bounds::today( time() ) )
			: array(
				'start' => $posted['start'] ?? '',
				'end'   => $posted['end'] ?? '',
			);
		$dims  = array();

		foreach ( array( 'dimension_1', 'dimension_2' ) as $name ) {
			if ( is_string( $posted[ $name ] ?? null ) && '' !== $posted[ $name ] ) {
				$dims[] = $posted[ $name ];
			}
		}

		return array_merge(
			$dates,
			array(
				'dimensions' => $dims,
				'metrics'    => is_array( $posted['metrics'] ?? null ) ? array_values( $posted['metrics'] ) : null,
			),
			array_intersect_key( $posted, array_flip( array( 'filter_dimension', 'filter_operator', 'filter_match', 'filter_value', 'limit', 'page' ) ) )
		);
	}

	/**
	 * A word of the query string, cleaned. Navigation only: nothing is changed by a request that carries it.
	 *
	 * @param string $key The query word.
	 */
	private function query_value( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the stored report that is shown and the notice after a run change nothing, and the value is read as one word.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * A list of plain words of the query string (names separated by commas), read as words: a sanitizer for keys would drop the commas and run the
	 * names together, so the words are checked for their shape instead. Navigation only.
	 *
	 * @param string $key The query word.
	 * @return list<string>
	 */
	private function query_list( string $key ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a refused run changes nothing, and the value is accepted only as up to six plain lower-case words.
		$value = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';

		return 1 === preg_match( '/^[a-z]{1,20}(?:,[a-z]{1,20}){0,5}$/D', $value ) ? explode( ',', $value ) : array();
	}

	/**
	 * The notice of a refused or failed run.
	 */
	private function render_error(): void {
		$error = $this->query_value( self::ERROR );

		if ( '' === $error || '' === $this->query_value( self::SERVICE ) ) {
			return;
		}

		if ( Result::INVALID === $error ) {
			$names  = array(
				'dates'      => __( 'dates (a real range of at most 92 days that ends today or earlier)', 'magnero-seo' ),
				'dimensions' => __( 'group by', 'magnero-seo' ),
				'metrics'    => __( 'metrics (one to four)', 'magnero-seo' ),
				'limit'      => __( 'rows', 'magnero-seo' ),
				'page'       => __( 'page', 'magnero-seo' ),
				'filter'     => __( 'filter', 'magnero-seo' ),
			);
			$fields = array_filter( array_map( static fn ( string $field ): string => $names[ $field ] ?? '', $this->query_list( self::FIELDS ) ) );

			echo '<div class="notice notice-error"><p>' . esc_html__( 'The report was not run. Check:', 'magnero-seo' ) . ' ' . esc_html( implode( '; ', $fields ) ) . '</p></div>';

			return;
		}

		if ( self::NOT_KEPT === $error ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Google answered, but the answer is too large to keep, so it cannot be shown. Ask for fewer rows or for one group-by.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		if ( UpgradeNotice::is_word( $error ) ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . wp_kses(
				UpgradeNotice::html( $error ),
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

		echo '<div class="notice notice-error"><p>' . esc_html( ConnectionsPanel::message( $error ) ) . '</p></div>';
	}

	/**
	 * The selection of a report that was accepted and is not ready, read back from the address of the screen EXACTLY as it was sent, or an empty array. The address carries the JSON of the
	 * canonical query (the to_array() of the query that was asked). Its length is bounded before it is decoded, it is unslashed (and not otherwise cleaned: a sanitizer would change a filter
	 * text that holds a percent sign or markup), decoded with a fixed depth and an error that refuses it, and then rebuilt with the one parser of the service (SearchQuery::from_input() or
	 * Ga4Query::from_input()) under today's bounds. It is accepted only when the rebuilt query's to_array() is identical (===) to what was decoded, so nothing present is repaired, cut down or
	 * given a default: anything else (malformed JSON, a wrong shape, a field outside the bounds, a range that is no longer allowed) is refused and the screen shows no pending notice. Navigation only:
	 * nothing is changed by a request that carries it, and the values are escaped where they are printed.
	 *
	 * @param string $service The service id the screen is about.
	 * @return array<string, mixed>
	 */
	private function pending_query( string $service ): array {
		if ( $service !== $this->query_value( self::SERVICE ) || ! Service::is_known( $service ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation: the selection of a report that is not ready is shown and nothing is changed.
		$raw = isset( $_GET[ self::PENDING ] ) && is_string( $_GET[ self::PENDING ] ) ? wp_strip_all_tags( wp_unslash( $_GET[ self::PENDING ] ) ) : '';

		if ( '' === $raw || strlen( $raw ) > self::PENDING_MAX ) {
			return array();
		}

		try {
			$asked = json_decode( $raw, true, 4, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return array();
		}

		if ( ! is_array( $asked ) ) {
			return array();
		}

		// Every text leaf is sanitized again after decoding (keeping percent-encoding for URL filters); the parser below remains the judge.
		$asked = map_deep( $asked, static fn ( $leaf ) => is_string( $leaf ) ? wp_strip_all_tags( $leaf ) : $leaf );

		$search = Service::SEARCH_CONSOLE === $service;
		$input  = $asked;
		$filter = $asked['filter'] ?? null;

		unset( $input['filter'] );

		if ( is_array( $filter ) ) {
			$name = $search ? 'operator' : 'match';

			$input['filter_dimension']  = $filter['dimension'] ?? '';
			$input['filter_value']      = $filter['value'] ?? '';
			$input[ 'filter_' . $name ] = $filter[ $name ] ?? '';
		}

		$today  = Bounds::today( time() );
		$parsed = $search ? SearchQuery::from_input( $input, $today ) : Ga4Query::from_input( $input, $today );
		$query  = null === $parsed['query'] ? array() : $parsed['query']->to_array();

		return array() !== $query && $query === $asked ? $query : array();
	}

	/**
	 * The notice of a report that was accepted and is not ready: what was asked, and that nothing is shown in its place. It is information, not a failure and not an empty report, and it does
	 * not look again by itself.
	 */
	private function render_pending(): void {
		$query = $this->pending_query( $this->query_value( self::SERVICE ) );

		if ( array() === $query ) {
			return;
		}

		echo '<div class="notice notice-info" role="status"><p>' . esc_html__( 'Your report was requested but is not ready yet. This page does not check by itself; run the same report again later.', 'magnero-seo' ) . '</p><p class="description">' . esc_html( $this->selection_text( $query ) ) . '</p></div>';
	}

	/**
	 * The badge of a service state: its class and its word.
	 *
	 * @param string $state A ReportService state word.
	 * @return array{0: string, 1: string}
	 */
	private function state_word( string $state ): array {
		return match ( $state ) {
			Reports::READY => array( 'is-success', __( 'Ready', 'magnero-seo' ) ),
			Reports::OFF => array( 'is-neutral', __( 'Off', 'magnero-seo' ) ),
			Reports::NOT_CONNECTED => array( 'is-neutral', __( 'Not connected', 'magnero-seo' ) ),
			Reports::REAUTHORIZE => array( 'is-warning', __( 'Connect again', 'magnero-seo' ) ),
			default => array( 'is-warning', __( 'No property chosen', 'magnero-seo' ) ),
		};
	}

	/**
	 * The card of a service that cannot give a report: its name, its state in words and the one link that helps.
	 *
	 * @param string                                                    $service The service id.
	 * @param array{state: string, property: string, connected_at: int} $status  What may be said about the service.
	 */
	private function render_unavailable( string $service, array $status ): void {
		$word = $this->state_word( $status['state'] );

		echo '<div class="magneroseo-card"><header><h3>' . esc_html( ConnectionsPanel::service_label( $service ) ) . '</h3><span class="magneroseo-badge ' . esc_attr( $word[0] ) . '">' . esc_html( $word[1] ) . '</span></header>';
		Ui::state( 'disconnected', $word[1], $this->unavailable_text( $status['state'] ), __( 'Open Connections', 'magnero-seo' ), add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'connections', admin_url( 'admin.php' ) ), true );
		echo '</div>';
	}

	/**
	 * The Overview of the original design, for Search Console: the four numbers and the chart of the report that is stored. A number is shown only where Google gave it as a total: a report without a group-by
	 * has one row, which is Google's own total of the selection; a grouped report has no total, and its rows are never added up here (they are the top rows only, and a sum of rows is not a total). Where there is
	 * no such report the numbers say "Not known" and the page says how to get them. The chart is drawn from the rows of a grouped report, as before.
	 *
	 * @param array{state: string, property: string, connected_at: int} $status The state of Search Console.
	 * @param array{key: string, outcome: Outcome}|null                 $stored The stored report that the address names, or the newest one; null for none.
	 * @param bool                                                      $waiting Whether a report of this service was asked and is not ready: no stored report and no empty state is shown then (the notice says it).
	 */
	private function render_overview( array $status, ?array $stored, bool $waiting = false ): void {
		if ( Reports::READY !== $status['state'] ) {
			$this->render_unavailable( Service::SEARCH_CONSOLE, $status );

			return;
		}

		$outcome = null === $stored ? null : $stored['outcome'];
		$table   = null === $outcome ? null : $outcome->table;
		$totals  = null !== $table && array() === $table->dimensions && 1 === count( $table->rows ) ? $table : null;
		$link    = '<a class="magneroseo-link" href="#' . esc_attr( ( new AdminNavigation() )->section_dom_id( 'analytics', $this->section_id( Service::SEARCH_CONSOLE ) ) ) . '">' . esc_html( ConnectionsPanel::service_label( Service::SEARCH_CONSOLE ) ) . '</a>';

		Ui::metrics_open();

		foreach ( array(
			'clicks'      => '',
			'impressions' => '',
			'ctr'         => '',
			'position'    => __( 'Average over the selection, not a live rank.', 'magnero-seo' ),
		) as $metric => $note ) {
			$column = null === $totals ? false : array_search( $metric, $totals->metrics, true );
			$value  = null !== $totals && false !== $column && isset( $totals->rows[0]['values'][ $column ] ) ? $this->number( $metric, $totals->rows[0]['values'][ $column ] ) : '';

			if ( 'clicks' === $metric && null !== $outcome && '' !== $value ) {
				$note = $this->selection_text( $outcome->query );
			}

			Ui::metric( $this->metric_label( $metric ), $value, $note );
		}

		Ui::metrics_close();

		if ( $waiting ) {
			return;
		}

		if ( null === $outcome || null === $table ) {
			Ui::state( 'empty', __( 'No stored report is available', 'magnero-seo' ), __( 'No stored report is available for this property and selection. Run a report in the Search Console tab to get current data.', 'magnero-seo' ), '', '', true );

			return;
		}

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Stored report', 'magnero-seo' ) . '</h3></header>';
		$this->render_freshness( $outcome );

		if ( null === $totals ) {
			echo '<p class="magneroseo-note">' . wp_kses(
				sprintf( /* translators: %s: link to the tab of Search Console */ __( 'Google gives a total only for a report without a group-by, so a grouped report has no numbers above. Run one without a group-by in the %s tab to fill them in.', 'magnero-seo' ), $link ),
				array(
					'a' => array(
						'class' => array(),
						'href'  => array(),
					),
				)
			) . '</p>';
		}

		if ( ! $table->is_empty() && array() !== $table->dimensions ) {
			foreach ( $table->notes as $note ) {
				echo '<p class="magneroseo-note">' . esc_html( $this->note_text( $note ) ) . '</p>';
			}

			$this->render_chart( Service::SEARCH_CONSOLE, $table );
		} elseif ( $table->is_empty() ) {
			echo '<p>' . esc_html__( 'Google returned no rows for this selection.', 'magnero-seo' ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * One service: its state, the form and the stored report.
	 *
	 * @param string                                                    $service The service id.
	 * @param array{state: string, property: string, connected_at: int} $status  What may be said about the service.
	 * @param array{key: string, outcome: Outcome}|null                 $stored  The stored report that the address names, or the newest one; null for none.
	 */
	private function render_service( string $service, array $status, ?array $stored ): void {
		if ( Reports::READY !== $status['state'] ) {
			$this->render_unavailable( $service, $status );

			return;
		}

		$word = $this->state_word( $status['state'] );

		echo '<div class="magneroseo-card"><header><h3>' . esc_html( ConnectionsPanel::service_label( $service ) ) . '</h3><span class="magneroseo-badge ' . esc_attr( $word[0] ) . '">' . esc_html( $word[1] ) . '</span></header>';
		echo '<p>' . esc_html( sprintf( /* translators: %s: the name of the Google property */ __( 'Property: %s', 'magnero-seo' ), $status['property'] ) ) . '</p>';

		// The form keeps the selection that was just asked when its report is not ready, so running it again is one click; otherwise it shows the stored report's selection.
		$asked = $this->pending_query( $service );

		$this->render_form( $service, array() !== $asked ? $asked : ( null === $stored ? array() : $stored['outcome']->query ) );

		// Not ready: no older or different report is shown as its answer, and no "nothing stored" state either; the notice at the top says what was asked.
		if ( array() !== $asked ) {
			echo '</div>';

			return;
		}

		if ( null === $stored ) {
			Ui::state( 'empty', __( 'No stored report is available', 'magnero-seo' ), __( 'No stored report is available for this property and selection. Run a report above to get current data.', 'magnero-seo' ), '', '', true );
			echo '</div>';

			return;
		}

		echo '</div>';
		echo '<div class="magneroseo-card">';
		$this->render_outcome( $service, $stored['outcome'] );
		echo '</div>';
	}

	/**
	 * Why a report cannot be run.
	 *
	 * @param string $state A ReportService state word.
	 */
	private function unavailable_text( string $state ): string {
		return match ( $state ) {
			Reports::OFF => __( 'The connections module is switched off, so nothing is read from Google.', 'magnero-seo' ),
			Reports::REAUTHORIZE => __( 'Google no longer accepts the authorization. An administrator has to connect the service again under Connections.', 'magnero-seo' ),
			Reports::NO_PROPERTY => __( 'No property is chosen yet. An administrator chooses one under Connections.', 'magnero-seo' ),
			default => __( 'This service is not connected. An administrator connects it under Connections.', 'magnero-seo' ),
		};
	}

	/**
	 * The form of a query, filled from the selection of the report that is shown (or with the defaults).
	 *
	 * @param string               $service The service id.
	 * @param array<string, mixed> $query   The selection of the shown report, empty for the defaults.
	 */
	private function render_form( string $service, array $query ): void {
		$id      = 'magneroseo-analytics-' . $service;
		$search  = Service::SEARCH_CONSOLE === $service;
		$dims    = is_array( $query['dimensions'] ?? null ) ? $query['dimensions'] : array( $search ? 'query' : 'date' );
		$filter  = is_array( $query['filter'] ?? null ) ? $query['filter'] : array();
		$metrics = is_array( $query['metrics'] ?? null ) ? $query['metrics'] : array( 'sessions', 'activeUsers', 'screenPageViews' );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="service" value="' . esc_attr( $service ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $service ) ) . '" />';
		echo '<table class="form-table" role="presentation">';

		$this->select_row(
			$id . '-range',
			'range',
			__( 'Period', 'magnero-seo' ),
			array(
				'28'     => __( 'Last 28 days', 'magnero-seo' ),
				'7'      => __( 'Last 7 days', 'magnero-seo' ),
				'90'     => __( 'Last 90 days', 'magnero-seo' ),
				'custom' => __( 'Custom dates (below)', 'magnero-seo' ),
			),
			isset( $query['start'] ) ? 'custom' : '28'
		);
		echo '<tr><th scope="row">' . esc_html__( 'Custom dates', 'magnero-seo' ) . '</th><td><label for="' . esc_attr( $id . '-start' ) . '" class="screen-reader-text">' . esc_html__( 'From', 'magnero-seo' ) . '</label><input type="date" id="' . esc_attr( $id . '-start' ) . '" name="' . esc_attr( self::FIELD . '[start]' ) . '" value="' . esc_attr( is_string( $query['start'] ?? null ) ? $query['start'] : '' ) . '" /> <label for="' . esc_attr( $id . '-end' ) . '" class="screen-reader-text">' . esc_html__( 'To', 'magnero-seo' ) . '</label><input type="date" id="' . esc_attr( $id . '-end' ) . '" name="' . esc_attr( self::FIELD . '[end]' ) . '" value="' . esc_attr( is_string( $query['end'] ?? null ) ? $query['end'] : '' ) . '" /><p class="description">' . esc_html__( 'At most 92 days, ending today or earlier, starting within the last 16 months. Used only when the period is "Custom dates".', 'magnero-seo' ) . '</p></td></tr>';

		$choices = array( '' => __( '(none)', 'magnero-seo' ) ) + $this->dimension_labels( $service );

		$this->select_row( $id . '-dimension-1', 'dimension_1', __( 'Group by', 'magnero-seo' ), $choices, (string) ( $dims[0] ?? '' ) );
		$this->select_row( $id . '-dimension-2', 'dimension_2', __( 'Then by', 'magnero-seo' ), $choices, (string) ( $dims[1] ?? '' ) );

		if ( ! $search ) {
			echo '<tr><th scope="row">' . esc_html__( 'Metrics', 'magnero-seo' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Metrics', 'magnero-seo' ) . '</legend>';

			foreach ( Ga4Query::METRICS as $metric ) {
				echo '<label class="magneroseo-choice"><input type="checkbox" name="' . esc_attr( self::FIELD . '[metrics][]' ) . '" value="' . esc_attr( $metric ) . '"' . checked( in_array( $metric, $metrics, true ), true, false ) . ' /> ' . esc_html( $this->metric_label( $metric ) ) . '</label>';
			}

			echo '<p class="description">' . esc_html__( 'One to four.', 'magnero-seo' ) . '</p></fieldset></td></tr>';
		}

		$filter_choices = array( '' => __( '(no filter)', 'magnero-seo' ) ) + array_intersect_key( $this->dimension_labels( $service ), array_flip( $search ? SearchQuery::FILTER_DIMENSIONS : Ga4Query::FILTER_DIMENSIONS ) );

		$this->select_row( $id . '-filter-dimension', 'filter_dimension', __( 'Filter', 'magnero-seo' ), $filter_choices, (string) ( $filter['dimension'] ?? '' ) );

		if ( $search ) {
			$this->select_row(
				$id . '-filter-operator',
				'filter_operator',
				__( 'Filter matches', 'magnero-seo' ),
				array(
					'equals'      => __( 'equals', 'magnero-seo' ),
					'contains'    => __( 'contains', 'magnero-seo' ),
					'notEquals'   => __( 'does not equal', 'magnero-seo' ),
					'notContains' => __( 'does not contain', 'magnero-seo' ),
				),
				(string) ( $filter['operator'] ?? 'equals' )
			);
		} else {
			$this->select_row(
				$id . '-filter-match',
				'filter_match',
				__( 'Filter matches', 'magnero-seo' ),
				array(
					'CONTAINS'    => __( 'contains', 'magnero-seo' ),
					'EXACT'       => __( 'is exactly', 'magnero-seo' ),
					'BEGINS_WITH' => __( 'begins with', 'magnero-seo' ),
				),
				(string) ( $filter['match'] ?? 'CONTAINS' )
			);
		}

		echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-filter-value' ) . '">' . esc_html__( 'Filter text', 'magnero-seo' ) . '</label></th><td><input type="text" class="regular-text" id="' . esc_attr( $id . '-filter-value' ) . '" name="' . esc_attr( self::FIELD . '[filter_value]' ) . '" value="' . esc_attr( (string) ( $filter['value'] ?? '' ) ) . '" maxlength="200" autocomplete="off" /><p class="description">' . esc_html( $search ? __( 'For country use a three-letter code such as TUR; for device DESKTOP, MOBILE or TABLET.', 'magnero-seo' ) : __( 'Up to 200 characters.', 'magnero-seo' ) ) . '</p></td></tr>';

		$this->select_row(
			$id . '-limit',
			'limit',
			__( 'Rows', 'magnero-seo' ),
			array(
				'10'  => '10',
				'25'  => '25',
				'50'  => '50',
				'100' => '100',
			),
			(string) ( $query['limit'] ?? '25' )
		);
		echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-page' ) . '">' . esc_html__( 'Page', 'magnero-seo' ) . '</label></th><td><input type="number" class="small-text" id="' . esc_attr( $id . '-page' ) . '" name="' . esc_attr( self::FIELD . '[page]' ) . '" value="' . esc_attr( (string) ( $query['page'] ?? 1 ) ) . '" min="1" max="' . esc_attr( (string) Bounds::MAX_PAGES ) . '" step="1" /></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Freshness', 'magnero-seo' ) . '</th><td><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[refresh]' ) . '" value="1" /> ' . esc_html__( 'Ask Google again even if a recent answer is stored', 'magnero-seo' ) . '</label></td></tr>';
		echo '</table><p>';
		submit_button( __( 'Run report', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => $id . '-run' ) );
		echo '</p></form>';
	}

	/**
	 * One select row of the form.
	 *
	 * @param string                    $id       The element ID.
	 * @param string                    $name     The field name.
	 * @param string                    $label    The label.
	 * @param array<int|string, string> $choices Value to label.
	 * @param string                    $selected The selected value.
	 */
	private function select_row( string $id, string $name, string $label, array $choices, string $selected ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><select id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $name . ']' ) . '">';

		foreach ( $choices as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}

		echo '</select></td></tr>';
	}

	/**
	 * The report that is shown: when it was fetched, why it may be old, and the chart and the table of its rows.
	 *
	 * @param string  $service The service id.
	 * @param Outcome $outcome The stored report.
	 */
	private function render_outcome( string $service, Outcome $outcome ): void {
		$table = $outcome->table;

		if ( null === $table ) {
			return;
		}

		$this->render_freshness( $outcome );

		if ( array() !== $outcome->query ) {
			echo '<p class="description">' . esc_html( $this->selection_text( $outcome->query ) ) . '</p>';
		}

		if ( $table->is_empty() ) {
			echo '<p>' . esc_html__( 'Google returned no rows for this selection.', 'magnero-seo' ) . '</p>';

			return;
		}

		foreach ( $table->notes as $note ) {
			echo '<p class="magneroseo-note">' . esc_html( $this->note_text( $note ) ) . '</p>';
		}

		// The chart of Search Console is the one on the Overview (its rows are the same rows); the report of Google Analytics has no overview, so its chart stands with its table.
		if ( Service::GA4 === $service ) {
			$this->render_chart( $service, $table );
		}

		$this->render_table( $service, $table );
	}

	/**
	 * When the report was fetched, why it may be old, and why it could not be refreshed: said in words, from the stored report only.
	 *
	 * @param Outcome $outcome The stored report.
	 */
	private function render_freshness( Outcome $outcome ): void {
		$format  = (string) get_option( 'date_format', 'Y-m-d' ) . ' ' . (string) get_option( 'time_format', 'H:i' );
		$updated = sprintf( /* translators: %s: date and time */ __( 'Last updated %s.', 'magnero-seo' ), wp_date( $format, $outcome->fetched_at ) );

		echo '<div role="status"><p>' . esc_html( $updated );

		if ( $outcome->stale ) {
			echo ' <span class="magneroseo-badge is-warning">' . esc_html__( 'May be out of date', 'magnero-seo' ) . '</span>';
		}

		echo '</p>';

		if ( '' !== $outcome->error ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Google could not be asked just now, so the last stored answer is shown.', 'magnero-seo' ) . ' ' . esc_html( ConnectionsPanel::message( $outcome->error ) ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * The sentence of a note Google's answer carries.
	 *
	 * @param string $note A note word of the table.
	 */
	private function note_text( string $note ): string {
		return 'other_row' === $note ? __( 'Google folded some rows into an "(other)" row, so these rows do not add up to the total.', 'magnero-seo' ) : __( 'Google withheld some rows because of its privacy thresholds.', 'magnero-seo' );
	}

	/**
	 * A plain bar chart of the first metric, drawn from the rows of the table. The table below it has every row.
	 *
	 * @param string $service The service id.
	 * @param Table  $table   The table.
	 */
	private function render_chart( string $service, Table $table ): void {
		$metric = $table->metrics[0] ?? '';
		$bars   = Bars::of( $table, $metric );

		if ( array() === $bars ) {
			return;
		}

		$height = count( $bars ) * 28 + 8;
		$title  = sprintf( /* translators: 1: metric, 2: what the rows are grouped by */ __( '%1$s by %2$s', 'magnero-seo' ), $this->metric_label( $metric ), array() === $table->dimensions ? __( 'total', 'magnero-seo' ) : implode( ' · ', array_map( fn ( string $name ): string => $this->dimension_label( $service, $name ), $table->dimensions ) ) );
		$id     = 'magneroseo-chart-' . $service;

		echo '<figure class="magneroseo-chart"><svg role="img" aria-labelledby="' . esc_attr( $id . '-title ' . $id . '-desc' ) . '" viewBox="0 0 640 ' . esc_attr( (string) $height ) . '" width="100%" font-size="12">';
		echo '<title id="' . esc_attr( $id . '-title' ) . '">' . esc_html( $title ) . '</title>';
		echo '<desc id="' . esc_attr( $id . '-desc' ) . '">' . esc_html( sprintf( /* translators: %d: number of bars */ _n( 'Bar chart of the first %d row of the table below.', 'Bar chart of the first %d rows of the table below.', count( $bars ), 'magnero-seo' ), count( $bars ) ) ) . '</desc>';

		foreach ( $bars as $index => $bar ) {
			$y     = $index * 28 + 4;
			$label = mb_strlen( $bar['label'], 'UTF-8' ) > 34 ? mb_substr( $bar['label'], 0, 33, 'UTF-8' ) . '…' : $bar['label'];

			echo '<text x="0" y="' . esc_attr( (string) ( $y + 14 ) ) . '" fill="currentColor">' . esc_html( $this->chart_label( $service, $table, $label ) ) . '</text>';
			echo '<rect x="230" y="' . esc_attr( (string) $y ) . '" width="' . esc_attr( (string) ( $bar['width'] * 3 ) ) . '" height="18" fill="currentColor" fill-opacity="0.35" />';
			echo '<text x="' . esc_attr( (string) ( 236 + $bar['width'] * 3 ) ) . '" y="' . esc_attr( (string) ( $y + 14 ) ) . '" fill="currentColor">' . esc_html( $this->number( $metric, $bar['value'] ) ) . '</text>';
		}

		echo '</svg><figcaption class="description">' . esc_html( $title ) . '</figcaption></figure>';
	}

	/**
	 * The label of a bar: a date written as a date.
	 *
	 * @param string $service The service id.
	 * @param Table  $table   The table.
	 * @param string $label   The label of the bar.
	 */
	private function chart_label( string $service, Table $table, string $label ): string {
		return $this->value_text( $service, $table->dimensions[0] ?? '', $label );
	}

	/**
	 * The table of every row of the report.
	 *
	 * @param string $service The service id.
	 * @param Table  $table   The table.
	 */
	private function render_table( string $service, Table $table ): void {
		echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr( sprintf( /* translators: %s: name of the service */ __( 'Rows of the %s report', 'magnero-seo' ), ConnectionsPanel::service_label( $service ) ) ) . '"><table class="widefat striped magneroseo-table"><caption class="screen-reader-text">' . esc_html( sprintf( /* translators: %s: name of the service */ __( 'Rows of the %s report', 'magnero-seo' ), ConnectionsPanel::service_label( $service ) ) ) . '</caption><thead><tr>';

		foreach ( $table->dimensions as $name ) {
			echo '<th scope="col">' . esc_html( $this->dimension_label( $service, $name ) ) . '</th>';
		}

		foreach ( $table->metrics as $name ) {
			echo '<th scope="col">' . esc_html( $this->metric_label( $name ) ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $table->rows as $row ) {
			echo '<tr>';

			foreach ( $row['keys'] as $index => $key ) {
				echo '<td>' . esc_html( $this->value_text( $service, $table->dimensions[ $index ] ?? '', $key ) ) . '</td>';
			}

			foreach ( $row['values'] as $index => $value ) {
				echo '<td>' . esc_html( $this->number( $table->metrics[ $index ] ?? '', $value ) ) . '</td>';
			}

			echo '</tr>';
		}

		echo '</tbody></table></div>';

		if ( null !== $table->total ) {
			echo '<div class="magneroseo-table-footer"><span>' . esc_html( sprintf( /* translators: 1: rows shown, 2: rows the whole result has */ __( 'Showing %1$d of %2$d rows Google has for this selection.', 'magnero-seo' ), count( $table->rows ), $table->total ) ) . '</span></div>';
		}
	}

	/**
	 * The selection of a report in words.
	 *
	 * @param array<string, mixed> $query The selection.
	 */
	private function selection_text( array $query ): string {
		$text = sprintf( /* translators: 1: first day, 2: last day */ __( 'Selection: %1$s to %2$s', 'magnero-seo' ), (string) ( $query['start'] ?? '' ), (string) ( $query['end'] ?? '' ) );

		if ( is_array( $query['filter'] ?? null ) ) {
			$text .= ' · ' . sprintf( /* translators: 1: dimension, 2: the filter text */ __( 'filter on %1$s: %2$s', 'magnero-seo' ), (string) ( $query['filter']['dimension'] ?? '' ), (string) ( $query['filter']['value'] ?? '' ) );
		}

		return $text . ' · ' . sprintf( /* translators: %d: the page */ __( 'page %d', 'magnero-seo' ), (int) ( $query['page'] ?? 1 ) );
	}

	/**
	 * The text of a dimension value: a Google Analytics date (YYYYMMDD) is written as a date.
	 *
	 * @param string $service   The service id.
	 * @param string $dimension The dimension name.
	 * @param string $value     The value.
	 */
	private function value_text( string $service, string $dimension, string $value ): string {
		return Service::GA4 === $service && 'date' === $dimension && 1 === preg_match( '/^(\d{4})(\d{2})(\d{2})$/D', $value, $parts ) ? $parts[1] . '-' . $parts[2] . '-' . $parts[3] : $value;
	}

	/**
	 * A number written for the screen: a share as a percentage, a position with one decimal, a count as a whole number.
	 *
	 * @param string $metric The metric name.
	 * @param float  $value  The value.
	 */
	private function number( string $metric, float $value ): string {
		return match ( $metric ) {
			'ctr' => number_format_i18n( $value * 100, 2 ) . '%',
			'position' => number_format_i18n( $value, 1 ),
			default => number_format_i18n( $value, floor( $value ) === $value ? 0 : 2 ),
		};
	}

	/**
	 * The names of the dimensions of a service.
	 *
	 * @param string $service The service id.
	 * @return array<string, string>
	 */
	private function dimension_labels( string $service ): array {
		return Service::SEARCH_CONSOLE === $service
			? array(
				'query'   => __( 'Query', 'magnero-seo' ),
				'page'    => __( 'Page', 'magnero-seo' ),
				'country' => __( 'Country', 'magnero-seo' ),
				'device'  => __( 'Device', 'magnero-seo' ),
				'date'    => __( 'Date', 'magnero-seo' ),
			)
			: array(
				'date'                       => __( 'Date', 'magnero-seo' ),
				'pagePath'                   => __( 'Page path', 'magnero-seo' ),
				'pageTitle'                  => __( 'Page title', 'magnero-seo' ),
				'landingPage'                => __( 'Landing page', 'magnero-seo' ),
				'country'                    => __( 'Country', 'magnero-seo' ),
				'deviceCategory'             => __( 'Device', 'magnero-seo' ),
				'sessionDefaultChannelGroup' => __( 'Channel group', 'magnero-seo' ),
			);
	}

	/**
	 * The name of one dimension.
	 *
	 * @param string $service The service id.
	 * @param string $name    The dimension name.
	 */
	private function dimension_label( string $service, string $name ): string {
		return $this->dimension_labels( $service )[ $name ] ?? $name;
	}

	/**
	 * The name of one metric.
	 *
	 * @param string $name The metric name.
	 */
	private function metric_label( string $name ): string {
		return match ( $name ) {
			'clicks' => __( 'Clicks', 'magnero-seo' ),
			'impressions' => __( 'Impressions', 'magnero-seo' ),
			'ctr' => __( 'CTR', 'magnero-seo' ),
			'position' => __( 'Average position', 'magnero-seo' ),
			'sessions' => __( 'Sessions', 'magnero-seo' ),
			'activeUsers' => __( 'Active users', 'magnero-seo' ),
			'screenPageViews' => __( 'Views', 'magnero-seo' ),
			'engagedSessions' => __( 'Engaged sessions', 'magnero-seo' ),
			'newUsers' => __( 'New users', 'magnero-seo' ),
			'totalUsers' => __( 'Total users', 'magnero-seo' ),
			'eventCount' => __( 'Events', 'magnero-seo' ),
			'keyEvents' => __( 'Key events', 'magnero-seo' ),
			default => $name,
		};
	}
}
