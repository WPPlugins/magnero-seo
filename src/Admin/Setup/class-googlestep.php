<?php
/**
 * The Google step of the setup wizard: connect Search Console and Google Analytics 4, choose the property and read a first report, without leaving the wizard.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin\Setup;

use Closure;
use MagneroSEO\Admin\AdminNavigation;
use MagneroSEO\Admin\BrokerConnectionPanel;
use MagneroSEO\Admin\BrokerLinkPanel;
use MagneroSEO\Admin\BrokerSitePanel;
use MagneroSEO\Admin\ConnectionsPanel;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Analytics\Bounds;
use MagneroSEO\Domain\Analytics\Ga4Query;
use MagneroSEO\Domain\Analytics\Outcome;
use MagneroSEO\Domain\Analytics\Reports;
use MagneroSEO\Domain\Analytics\SearchQuery;
use MagneroSEO\Domain\Analytics\Table;
use MagneroSEO\Domain\Connections\Config;
use MagneroSEO\Domain\Connections\OAuthState;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\Service;
use MagneroSEO\Domain\Connections\Vault;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Connections\ConfigStore;
use MagneroSEO\Infrastructure\WordPress\Connections\Services;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;

/**
 * The Google page of the full screen wizard, over the very services of the Connections screen: the connection management (the module switch, the client, the
 * consent, the list of properties and the chosen property; its secret store holds the client secret and the tokens) and the report service. There is no second
 * OAuth flow and no second token store here: the consent is the one of ConnectionManagement, started with the origin "setup" (OAuthState::ORIGIN_SETUP), and the
 * callback of Google (ConnectionsPanel::callback()) hands the answer back to callback_return() only when the very record it consumed says so.
 *
 * - Showing the step reads what is stored and nothing else (the snapshot of the management, the status of the reports and a stored report): it sends nothing to
 *   Google and writes nothing. Every change is a POST to its own action ("magneroseo_setup_google"), POST only, with the permission of the guide (the site settings),
 *   the nonce of its operation and the permission of the operation: the connections permission (administrators) for the switch, the client, the consent and the
 *   property, the reports permission for a report. The services ask their own closures again.
 * - Nothing goes to Google before the person asked for it: the switch and the consent each need a ticked box, the consent screen of Google is the place where the
 *   access is granted, and only read-only access is asked for (Service::scope()). A property is chosen only from the list Google gave for the connection, never for
 *   the person: a property of Search Console that matches the address of this site is named as a suggestion and nothing more.
 * - The first report is one bounded call of the report service, after its button: the totals of the chosen property over 7, 28 or 90 days (Search Console: clicks,
 *   impressions, CTR and position; Analytics 4: active users, sessions, views and engaged sessions). The answer is kept by the report service under the identity of the
 *   connection; the page shows the stored answer by its key, says when it is empty, and never shows a number Google did not give.
 * - The client secret field is write only (its value is never printed). The messages are fixed sentences (ConnectionsPanel::message()): no code, token, secret or
 *   message of Google reaches the page, the address or a log. The return after a change carries only the service (a word of a closed list), the key of a stored
 *   report (32 hexadecimal characters) and, for a first report that was asked and is not ready, its range (7, 28 or 90).
 * - A first report that a report service answers as pending (accepted, no table yet) is neither a failure nor a result: the step says that it was requested and is not ready,
 *   shows no report, empty state or totals in its place, keeps the same range selected and checks nothing by itself; asking again is the person's own click.
 * - Without a managed sign-in service of Magnero, a site connects with its own Google Cloud OAuth client: the step says so plainly and offers the client form as an
 *   advanced option; nothing is pretended.
 * - The card of the report source has a third choice, "Verification codes" (BrokerStore::CODES): no Google account is used and no report is read. Only then (or right after one of its own forms returned) is the part of the
 *   codes (CodesSection) printed open; for the other choices it is printed hidden, and the script of the wizard shows it with the radio. The part prints the forms of the owners of the values (the technical module for the
 *   verification codes, the visitor measurement for the GA4 measurement ID), never a copy of them. The direct operations of this step are refused for that choice, as they are for a connected account.
 */
final class GoogleStep {

	/**
	 * The admin-post action of every change of the step.
	 */
	public const ACTION = 'magneroseo_setup_google';

	/**
	 * The prefix of the nonce action of an operation: the prefix and the operation.
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The name of the posted array of the fields.
	 */
	public const FIELD = self::ACTION . '_input';

	/**
	 * The query word of the service the return belongs to.
	 */
	public const SERVICE = 'magneroseo_google_service';

	/**
	 * The query word of the stored report to show: 32 hexadecimal characters.
	 */
	public const REPORT = 'magneroseo_google_report';

	/**
	 * The query word of the range (7, 28 or 90 days) of a first report that was asked and is not ready, so the same range is offered again.
	 */
	public const RANGE = 'magneroseo_google_range';

	/**
	 * The code prefix of the messages, read by the wizard (WizardPage).
	 */
	private const NOTICE = 'magneroseo_setup_google_';

	/**
	 * The operations, each with its own nonce.
	 */
	private const OPERATIONS = array( 'enable', 'credentials', 'connect', 'refresh', 'property', 'fetch' );

	/**
	 * The ranges of the first report, in days.
	 */
	private const RANGES = array( 7, 28, 90 );

	/**
	 * Days back a range ends, per service (Search Console's final data lags about two days).
	 */
	private const LAG = array(
		Service::SEARCH_CONSOLE => 2,
		Service::GA4            => 1,
	);

	/**
	 * The metrics of the first report of Analytics 4.
	 */
	private const GA4_METRICS = array( 'activeUsers', 'sessions', 'screenPageViews', 'engagedSessions' );

	/**
	 * Gives the connection services of this site (built on first use).
	 *
	 * @var Closure(): Services
	 */
	private Closure $services;

	/**
	 * Gives the home address of this site, for the suggestion of a Search Console property.
	 *
	 * @var Closure(): string
	 */
	private Closure $home;

	/**
	 * Gives the time.
	 *
	 * @var Closure(): int
	 */
	private Closure $now;

	/**
	 * Creates the step.
	 *
	 * @param Closure           $services Gives the connection services of this site (Services); called only when the step is printed or one of its forms is posted.
	 * @param Gate              $gate     The gate of the role policy.
	 * @param Closure|null      $home     Gives the home address of this site; home_url() when none is given.
	 * @param Closure|null      $now      Gives the time; time() when none is given.
	 * @param CodesSection|null $codes    The part of the verification codes that the third choice of the report source opens (over the owners of the codes and of the GA4 ID); none: the step has no such part.
	 */
	public function __construct( Closure $services, private readonly Gate $gate, ?Closure $home = null, ?Closure $now = null, private readonly ?CodesSection $codes = null ) {
		$this->services = $services;
		$this->home     = $home ?? static fn (): string => (string) home_url( '/' );
		$this->now      = $now ?? static fn (): int => time();
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The address of the step in the wizard; with the service and the stored report when they are given.
	 *
	 * @param string $service The service id, empty for none.
	 * @param string $report  The key of a stored report, empty for none.
	 */
	public static function step_url( string $service = '', string $report = '' ): string {
		$args = array(
			'page'            => ( new AdminNavigation() )->slug( 'setup' ),
			'magneroseo_step' => WizardFlow::GOOGLE,
		);

		if ( Service::is_known( $service ) ) {
			$args[ self::SERVICE ] = $service;

			if ( 1 === preg_match( '/^[0-9a-f]{32}$/D', $report ) ) {
				$args[ self::REPORT ] = $report;
			}
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The address of the verification codes part of the step: the step with the part opened (CodesSection::QUERY), ending with the id of the part. A form of the part returns here.
	 */
	public static function codes_url(): string {
		return add_query_arg( array( CodesSection::QUERY => '1' ), self::step_url() ) . '#' . CodesSection::ID;
	}

	/**
	 * Whether the person already saved a verification code or the GA4 measurement ID (the step then counts as done in the rail of the wizard). False without the part and without the right to see them.
	 */
	public function codes_saved(): bool {
		return $this->gate->allows( Permission::CONNECTIONS ) && null !== $this->codes && $this->codes->saved();
	}

	// ---------------------------------------------------------------- the form target

	/**
	 * The form target: the permission of the guide, POST only, the operation and its nonce, the permission of the operation; then the one change and back to the step.
	 */
	public function handle(): void {
		if ( ! $this->gate->allows( Permission::SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to use the setup guide.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes anything.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'The setup guide is changed with its own forms only.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		// The word only picks which nonce to check; it is matched against the fixed list, and nothing else is read before check_admin_referer() below.
		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';

		if ( ! in_array( $operation, self::OPERATIONS, true ) ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $operation );

		// Tags are stripped while percent-encoding (e.g. Search Console URL-prefix properties) stays intact; the services still judge every field strictly.
		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'wp_strip_all_tags' ) : array();
		$answer = $this->run( $operation, $posted );

		if ( null !== $answer['url'] ) {
			self::go_to_google( $answer['url'] );
		}

		$this->back( $answer );
	}

	/**
	 * Does one posted operation and says what happened. The caller checked the guide permission, POST and the nonce; the permission of the operation is asked here.
	 *
	 * @param string                  $operation The operation (one of OPERATIONS).
	 * @param array<array-key, mixed> $input     The posted fields.
	 * @return array{ok: bool, code: string, detail: string, service: string, report: string, url: string|null}
	 */
	public function run( string $operation, #[\SensitiveParameter] array $input ): array {
		$service  = self::text_of( $input, 'service' );
		$service  = Service::is_known( $service ) ? $service : '';
		$revision = self::number_of( $input, 'revision' );
		$answer   = array(
			'ok'      => false,
			'code'    => Result::FORBIDDEN,
			'detail'  => '',
			'service' => $service,
			'report'  => '',
			'url'     => null,
		);

		if ( 'fetch' === $operation ) {
			return $this->gate->allows( Permission::REPORTS ) ? $this->fetch( $service, $input, $answer ) : $answer;
		}

		if ( ! $this->gate->allows( Permission::CONNECTIONS ) ) {
			return $answer;
		}

		$consent    = '1' === self::text_of( $input, 'consent' );
		$services   = ( $this->services )();
		$management = $services->management;

		// The direct client, the consent, the list of properties and the property belong to the DIRECT backend. With the broker parts present they are refused before anything is done unless the saved choice is explicitly or by default
		// direct (a connected account, or a damaged, newer or unreadable choice, never falls back to them: nothing was changed), and a choice that changed while the direct effect ran is answered as uncertain, never as a success.
		// Enabling the module and fetching the first report are not guarded here: they keep their own permission and consent, and the fetch goes through the report router.
		$panel  = null === $services->broker ? null : $this->broker_panel( $services );
		$before = in_array( $operation, array( 'credentials', 'connect', 'refresh', 'property' ), true ) ? $panel?->selection() : null;

		if ( null !== $before && BrokerConnectionPanel::DIRECT !== $before['mode'] ) {
			return array_merge(
				$answer,
				array(
					'code'   => Result::BLOCKED,
					'detail' => 'backend',
				)
			);
		}

		if ( in_array( $operation, array( 'enable', 'connect' ), true ) && ! $consent ) {
			return array_merge(
				$answer,
				array(
					'code'   => Result::INVALID,
					'detail' => 'confirm',
				)
			);
		}

		if ( 'connect' === $operation ) {
			$begun = $management->begin_authorization( $service, $revision, OAuthState::ORIGIN_SETUP );

			// The consent was prepared but the report source changed meanwhile: the person is not sent to Google, and the record that was written expires on its own.
			if ( null !== $begun['url'] && null !== $before && true !== $panel?->held( $before ) ) {
				return $this->uncertain( $answer );
			}

			return self::answer( $answer, $operation, $begun['result'], $begun['url'] );
		}

		$result = match ( $operation ) {
			'enable' => $management->set_enabled( true ),
			'credentials' => $management->save_credentials( self::text_of( $input, 'client_id' ), self::text_of( $input, 'client_secret' ), $revision ),
			'refresh' => $management->refresh_properties( $service, $revision ),
			default => $management->select_property( $service, self::text_of( $input, 'property' ), $revision ),
		};

		if ( $result->ok() && null !== $before && true !== $panel?->held( $before ) ) {
			return $this->uncertain( $answer );
		}

		return self::answer( $answer, $operation, $result );
	}

	/**
	 * The answer of a direct effect whose report source changed while it ran: not a success and not "nothing changed", because the effect may already have been applied.
	 *
	 * @param array{ok: bool, code: string, detail: string, service: string, report: string, url: string|null} $answer The answer so far.
	 * @return array{ok: bool, code: string, detail: string, service: string, report: string, url: string|null}
	 */
	private function uncertain( array $answer ): array {
		return array_merge(
			$answer,
			array(
				'ok'     => false,
				'code'   => Result::STALE,
				'detail' => 'selection',
				'url'    => null,
			)
		);
	}

	/**
	 * The card of the report source over the SAME facade's broker management (a lazy view helper: it is not registered, it has no handler of its own and builds nothing else; the one broker form target stays the one the Connections screen
	 * registered), with the connections right of the gate.
	 *
	 * @param Services $services The connection services of this site (the broker parts must exist).
	 */
	private function broker_panel( Services $services ): ?BrokerConnectionPanel {
		if ( null === $services->broker ) {
			return null;
		}

		$can = $this->gate->closure( Permission::CONNECTIONS );

		// The connection block (the one-click "Connected account") is printed by the card; its form target and return handler are the ones the Connections screen registered.
		return new BrokerConnectionPanel( $services->broker->management, $can, null === $services->broker->linking ? null : new BrokerLinkPanel( $services->broker->linking, $can, null, null === $services->broker->site ? null : new BrokerSitePanel( $services->broker->site, $can ) ) );
	}

	/**
	 * Takes the answer of Google's callback for a consent that was started on this step (the caller read that from the record it consumed) and sends the person back
	 * to the step with the message, then ends the request. Nothing of the callback's query is read here.
	 *
	 * @param Result $result  What the consent came to.
	 * @param string $service The service of the consumed record.
	 */
	public function callback_return( Result $result, string $service ): never {
		$this->back(
			array(
				'ok'      => $result->ok(),
				'code'    => $result->ok() ? 'connected' : $result->code,
				'detail'  => $result->detail,
				'service' => Service::is_known( $service ) ? $service : '',
				'report'  => '',
				'url'     => null,
			)
		);
	}

	/**
	 * Runs the first report of a service: the totals of the chosen property over one of the fixed ranges, through the report service (which asks its own permission).
	 *
	 * @param string                                                                                           $service The service id, empty when the form named none.
	 * @param array<array-key, mixed>                                                                          $input   The posted fields.
	 * @param array{ok: bool, code: string, detail: string, service: string, report: string, url: string|null} $answer  The answer so far.
	 * @return array{ok: bool, code: string, detail: string, service: string, report: string, url: string|null}
	 */
	private function fetch( string $service, array $input, array $answer ): array {
		$range = self::text_of( $input, 'range' );

		if ( '' === $service || ! in_array( $range, array_map( 'strval', self::RANGES ), true ) ) {
			return array_merge( $answer, array( 'code' => Result::INVALID ) );
		}

		$query = $this->first_query( $service, (int) $range );

		if ( null === $query ) {
			return array_merge( $answer, array( 'code' => Result::INVALID ) );
		}

		$reports = ( $this->services )()->reports;
		$outcome = $query instanceof SearchQuery ? $reports->search( $query ) : $reports->ga4( $query );

		// Accepted and not ready: not a failure, not a fetched or empty report, and nothing was stored. The range comes back so that the same report can be asked again.
		if ( Outcome::PENDING === $outcome->state() ) {
			return array_merge(
				$answer,
				array(
					'ok'     => true,
					'code'   => 'pending',
					'detail' => $range,
				)
			);
		}

		if ( '' !== $outcome->error || null === $outcome->table ) {
			return array_merge( $answer, array( 'code' => '' === $outcome->error ? Result::FAILED : $outcome->error ) );
		}

		// Google answered, but the report could not be kept, and the step shows only what is kept.
		if ( '' === $outcome->key ) {
			return array_merge( $answer, array( 'code' => 'not_kept' ) );
		}

		return array_merge(
			$answer,
			array(
				'ok'     => true,
				'code'   => Outcome::EMPTY === $outcome->state() ? 'fetched_empty' : 'fetched',
				'report' => $outcome->key,
			)
		);
	}

	/**
	 * The bounded query of the first report of a service.
	 *
	 * @param string $service The service id.
	 * @param int    $days    The range in days.
	 */
	private function first_query( string $service, int $days ): SearchQuery|Ga4Query|null {
		$today = Bounds::today( ( $this->now )() );
		$input = array_merge(
			Bounds::last_days( $days, self::LAG[ $service ], $today ),
			array(
				'dimensions' => array(),
				'limit'      => 1,
			)
		);

		if ( Service::SEARCH_CONSOLE === $service ) {
			return SearchQuery::from_input( $input, $today )['query'];
		}

		return Ga4Query::from_input( array_merge( $input, array( 'metrics' => self::GA4_METRICS ) ), $today )['query'];
	}

	/**
	 * The answer of a change from the Result of a service: the operation when it worked (it chooses the sentence), the code of Result when it did not.
	 *
	 * @param array{ok: bool, code: string, detail: string, service: string, report: string, url: string|null} $answer    The answer so far.
	 * @param string                                                                                           $operation The operation.
	 * @param Result                                                                                           $result    What the service answered.
	 * @param string|null                                                                                      $url       The address of the consent screen, null for none.
	 * @return array{ok: bool, code: string, detail: string, service: string, report: string, url: string|null}
	 */
	private static function answer( array $answer, string $operation, Result $result, ?string $url = null ): array {
		return array_merge(
			$answer,
			array(
				'ok'     => $result->ok(),
				'code'   => $result->ok() ? $operation : $result->code,
				'detail' => 1 === preg_match( '/^[a-z_]{1,30}$/D', $result->detail ) ? $result->detail : '',
				'url'    => $result->ok() ? $url : null,
			)
		);
	}

	/**
	 * Sends the browser to the consent screen of Google and ends the request. The one external host that is allowed is the consent screen.
	 *
	 * @param string $url The address from the connection service, already judged by its allowlist.
	 */
	private static function go_to_google( string $url ): never {
		add_filter(
			'allowed_redirect_hosts',
			static fn ( array $hosts ): array => array_merge( $hosts, array( 'accounts.google.com' ) )
		);

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Leaves the message for the wizard and sends the browser back to the step, then ends the request.
	 *
	 * @param array{ok: bool, code: string, detail: string, service: string, report: string, url: string|null} $answer What happened.
	 */
	private function back( array $answer ): never {
		$operation = $answer['ok'] ? $answer['code'] : 'error';

		$pending = $answer['ok'] && 'pending' === $answer['code'];

		add_settings_error( SettingsRepository::OPTION, self::NOTICE . $operation, self::message( $answer ), $pending ? 'info' : ( $answer['ok'] ? 'success' : 'error' ) );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		$url = add_query_arg( 'settings-updated', 'true', self::step_url( $answer['service'], $answer['report'] ) );

		if ( $pending && in_array( $answer['detail'], array_map( 'strval', self::RANGES ), true ) ) {
			$url = add_query_arg( self::RANGE, $answer['detail'], $url );
		}

		wp_safe_redirect( $url . ( '' === $answer['service'] ? '' : '#magneroseo-setup-google-' . $answer['service'] ) );
		exit;
	}

	/**
	 * The sentence of an answer: fixed words only.
	 *
	 * @param array{ok: bool, code: string, detail: string, service: string, report: string, url: string|null} $answer What happened.
	 */
	public static function message( array $answer ): string {
		if ( ! $answer['ok'] ) {
			return 'not_kept' === $answer['code']
				? __( 'Google answered, but the report could not be kept here, so it is not shown. Try a shorter range.', 'magnero-seo' )
				: ConnectionsPanel::message( $answer['code'], $answer['detail'] );
		}

		return match ( $answer['code'] ) {
			'enable' => __( 'Google connections are on. Nothing was sent to Google.', 'magnero-seo' ),
			'credentials' => __( 'The Google client was saved.', 'magnero-seo' ),
			'connected' => __( 'Connected with Google. Choose the property below.', 'magnero-seo' ),
			'property' => __( 'The property was saved.', 'magnero-seo' ),
			'refresh' => __( 'The list of properties was read again.', 'magnero-seo' ),
			'pending' => __( 'Your first report was requested but is not ready yet. This page does not check by itself; fetch it again later.', 'magnero-seo' ),
			'fetched_empty' =>__( 'Google answered, but it has no data for this property and range.', 'magnero-seo' ),
			default => __( 'The report is shown below.', 'magnero-seo' ),
		};
	}

	// ---------------------------------------------------------------- the page

	/**
	 * Prints the step: its heading, what is needed, and one card for each service. Reads the stored state only; sends nothing and writes nothing.
	 */
	public function render(): void {
		echo '<div class="magneroseo-card magneroseo-setup-google" id="magneroseo-setup-google"><header><h1 id="' . esc_attr( WizardPage::TITLE_ID ) . '" tabindex="-1">' . esc_html__( 'Google Search Console and Analytics', 'magnero-seo' ) . '</h1></header>';
		echo '<p>' . esc_html__( 'Optional. Connect your Google account to see real search and traffic data here. Nothing is sent to Google until you press a button below, and access is granted on Google\'s own consent screen. Direct connection is read-only; connecting through Magnero also asks to submit sitemaps, add your site to Search Console, verify site ownership and read AdSense earnings.', 'magnero-seo' ) . '</p>';

		$connect  = $this->gate->allows( Permission::CONNECTIONS );
		$services = $connect || $this->gate->allows( Permission::REPORTS ) ? ( $this->services )() : null;
		$snapshot = $connect && null !== $services ? $services->management->snapshot() : null;
		$status   = null === $services ? null : $services->reports->status();

		// The report source (local saved state only). With the broker parts present the card of the Connections screen (the same facade's broker management, the closed context "setup") is printed first in every mode, so the choice is
		// made inside the wizard. Direct (also when nothing is saved) is then the old step below it; a connected account shows the card's controls instead of the direct client, consent and property forms; a saved choice that is damaged,
		// newer or unreadable shows the card's fixed notice and no direct form: no fallback. Without the broker parts the step is exactly the old one.
		$panel  = $connect && null !== $services ? $this->broker_panel( $services ) : null;
		$source = $panel?->snapshot();
		$mode   = null === $panel ? BrokerConnectionPanel::DIRECT : BrokerConnectionPanel::mode( $source );

		// With the one-click connection present, "Connected account" is the primary option: it is what a first run (no saved choice) and a saved connected-account choice show first, and the direct client forms are not printed
		// for it; Direct connection and Verification codes are a choice under "Advanced" of the card (a saved direct or codes choice is honoured: the card opens that part and the step prints what it always printed for it).
		$first  = null !== $panel && $panel->primary( $source );
		$direct = BrokerConnectionPanel::DIRECT === $mode && ! $first;

		if ( ! $connect ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Only an administrator can connect Google accounts. Ask an administrator, or continue without it.', 'magnero-seo' ) . '</p>';
		} else {
			// The source card is printed ONCE, here, in every mode, whenever the broker parts exist and the connections right is held: a first run (no saved choice, which is the direct default) can choose "Connected account" inside the
			// wizard without leaving it. Printing it saves nothing and selects nothing; the choice is the person's own POST to the one broker handler.
			// The third choice, "Verification codes", opens the part of the codes right under the card (it is printed hidden for the other choices and the script shows it with the radio; a page without the script shows it
			// only for the saved choice, or just after one of its forms). It is printed only with the card, which is where the choice is made.
			$codes_open = BrokerConnectionPanel::CODES === $mode || CodesSection::returned();
			$panel?->render( $source, BrokerConnectionPanel::SETUP, null === $this->codes ? null : CodesSection::ID, $codes_open );

			if ( null !== $panel ) {
				$this->codes?->render( $codes_open );
			}

			if ( ! $direct ) {
				// The module switch stays reachable (the same form and operation as in direct mode); no direct client, consent or property form is printed.
				// With the one-click connection ($first) the module is switched on by "Complete connection" and by saving the properties (the consent box stands in those forms while the module is off), and the card says what to do
				// for a connection that is usable but off: the separate Enable form is only for a connected-account choice without that connection.
				if ( BrokerConnectionPanel::CENTRAL === $mode && ! $first && null !== $snapshot && true !== $snapshot['enabled'] ) {
					$this->render_enable();
				}
			} elseif ( null === $snapshot ) {
				echo '<p class="magneroseo-note">' . esc_html__( 'The state of the Google connection cannot be read here. Nothing is counted as connected.', 'magnero-seo' ) . '</p>';
			} else {
				$this->render_setup( $snapshot );
			}
		}

		// With the choice of verification codes no report is read here: the two Google services are not listed at all. With the one-click connection ($first) the card above is the one place that says what is connected
		// (the account, the property of each service), so no second list of "Not connected" sections stands under it to contradict it.
		foreach ( BrokerConnectionPanel::CODES === $mode || $first ? array() : Service::ids() as $service ) {
			// Without a direct selection the direct snapshot is not used: the badge comes from the report status and no direct connection form is printed.
			$this->render_service( $service, $direct ? $snapshot : null, $status[ $service ] ?? null, $services?->reports );
		}

		echo '</div>';
	}

	/**
	 * What the connection needs before a service can be connected: the module switch, a secret store that opens, and the OAuth client of the site.
	 *
	 * @param array<string, mixed> $snapshot What the connection management gave.
	 */
	private function render_setup( array $snapshot ): void {
		if ( ConfigStore::UNREADABLE === $snapshot['state'] || ! in_array( $snapshot['vault']['state'], array( Vault::EMPTY, Vault::OPEN ), true ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored Google connection cannot be used as it is. Open the Connections screen to see why.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		if ( true !== $snapshot['enabled'] ) {
			$this->render_enable();

			return;
		}

		$ready = (bool) $snapshot['secret_stored'] && '' !== (string) $snapshot['client_id'];

		if ( ! $ready ) {
			echo '<div class="magneroseo-setup-google-prerequisite"><p><strong>' . esc_html__( 'A Google OAuth client is needed first.', 'magnero-seo' ) . '</strong> ' . esc_html__( 'Magnero SEO does not offer a managed Google sign-in yet. Until it does, this site signs in through its own Google Cloud OAuth client (type "Web application", with the Search Console API and the Google Analytics Data and Admin APIs enabled). An administrator enters it once, below.', 'magnero-seo' ) . '</p></div>';
		}

		echo '<details class="magneroseo-setup-google-client"' . ( $ready ? '' : ' open' ) . '><summary>' . esc_html__( 'Advanced: Google OAuth client', 'magnero-seo' ) . '</summary>';
		echo '<p>' . esc_html__( 'Register this exact address as an authorized redirect URI of the OAuth client:', 'magnero-seo' ) . '</p><p><code>' . esc_html( (string) $snapshot['callback'] ) . '</code></p>';

		if ( true !== $snapshot['callback_ok'] ) {
			echo '<p class="magneroseo-note">' . esc_html( ConnectionsPanel::message( Result::INSECURE ) ) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-setup-google-form" data-magneroseo-busy="' . esc_attr__( 'Working…', 'magnero-seo' ) . '">';
		self::hidden( 'credentials', '', (int) $snapshot['revision'] );
		echo '<p class="magneroseo-field"><label for="magneroseo-setup-google-client-id">' . esc_html__( 'Client ID', 'magnero-seo' ) . '</label><input type="text" class="large-text" id="magneroseo-setup-google-client-id" name="' . esc_attr( self::FIELD . '[client_id]' ) . '" value="' . esc_attr( (string) $snapshot['client_id'] ) . '" autocomplete="off" spellcheck="false" required /></p>';
		echo '<p class="magneroseo-field"><label for="magneroseo-setup-google-client-secret">' . esc_html__( 'Client secret', 'magnero-seo' ) . '</label><input type="password" class="large-text" id="magneroseo-setup-google-client-secret" name="' . esc_attr( self::FIELD . '[client_secret]' ) . '" value="" autocomplete="new-password" spellcheck="false" /></p>';
		echo '<p class="description">' . esc_html( $snapshot['secret_stored'] ? __( 'A client secret is stored. Leave this empty to keep it, or type a new one to replace it. It is never shown.', 'magnero-seo' ) : __( 'No client secret is stored yet.', 'magnero-seo' ) ) . '</p>';
		echo '<p class="magneroseo-actions"><button type="submit" class="button">' . esc_html__( 'Save the Google client', 'magnero-seo' ) . '</button></p></form></details>';
	}

	/**
	 * The form that turns the Google connections module on, with its explicit consent (the operation "enable": it changes only the module switch, whatever the report source is).
	 */
	private function render_enable(): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-setup-google-form" data-magneroseo-busy="' . esc_attr__( 'Working…', 'magnero-seo' ) . '">';
		self::hidden( 'enable' );
		echo '<p>' . esc_html__( 'Google connections are off, so nothing is sent to Google.', 'magnero-seo' ) . '</p>';
		self::consent_box( 'enable', __( 'I agree that this site may contact Google for the connections I start here.', 'magnero-seo' ) );
		echo '<p class="magneroseo-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Turn on Google connections', 'magnero-seo' ) . '</button></p></form>';
	}

	/**
	 * One service: its state, the consent, the property and the first report, each only when what it needs is there.
	 *
	 * @param string                                                         $service  The service id.
	 * @param array<string, mixed>|null                                      $snapshot What the connection management gave, null when it cannot be read here.
	 * @param array{state: string, property: string, connected_at: int}|null $status   What the report service says of the service, null when it cannot be read here.
	 * @param Reports|null                                                   $reports  The report service, null when it cannot be asked here.
	 */
	private function render_service( string $service, ?array $snapshot, ?array $status, ?Reports $reports ): void {
		$slot  = null === $snapshot ? null : ( $snapshot['services'][ $service ] ?? null );
		$ready = null !== $snapshot && true === $snapshot['enabled'] && ConfigStore::UNREADABLE !== $snapshot['state'] && in_array( $snapshot['vault']['state'], array( Vault::EMPTY, Vault::OPEN ), true ) && (bool) $snapshot['secret_stored'] && '' !== (string) $snapshot['client_id'];
		$badge = $this->badge( $snapshot, $slot, $status );

		echo '<section class="magneroseo-setup-google-service" id="' . esc_attr( 'magneroseo-setup-google-' . $service ) . '"><h3>' . esc_html( ConnectionsPanel::service_label( $service ) ) . ' <span class="magneroseo-badge ' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span></h3>';
		echo '<p class="description">' . esc_html( Service::SEARCH_CONSOLE === $service ? __( 'Clicks, impressions, click-through rate and average position from Google Search.', 'magnero-seo' ) : __( 'Users, sessions and views from Google Analytics 4.', 'magnero-seo' ) ) . '</p>';

		if ( $ready && null !== $snapshot ) {
			$this->render_connection( $service, $slot, (int) $snapshot['revision'] );
		}

		if ( null !== $reports && null !== $status && Reports::READY === $status['state'] ) {
			$this->render_report( $service, $reports );
		}

		echo '</section>';
	}

	/**
	 * The badge of a service: only what was read; nothing is called connected that was not.
	 *
	 * @param array<string, mixed>|null                                      $snapshot What the connection management gave.
	 * @param array<string, mixed>|null                                      $slot     The slot of the service.
	 * @param array{state: string, property: string, connected_at: int}|null $status   What the report service says.
	 * @return array{0: string, 1: string}
	 */
	private function badge( ?array $snapshot, ?array $slot, ?array $status ): array {
		if ( null === $snapshot ) {
			return match ( $status['state'] ?? '' ) {
				Reports::READY => array( 'is-success', __( 'Connected', 'magnero-seo' ) ),
				Reports::NO_PROPERTY => array( 'is-warning', __( 'No property chosen', 'magnero-seo' ) ),
				Reports::REAUTHORIZE => array( 'is-warning', __( 'Connect again', 'magnero-seo' ) ),
				Reports::OFF => array( 'is-neutral', __( 'Off', 'magnero-seo' ) ),
				Reports::NOT_CONNECTED => array( 'is-neutral', __( 'Not connected', 'magnero-seo' ) ),
				default => array( 'is-neutral', __( 'Unknown', 'magnero-seo' ) ),
			};
		}

		return match ( true ) {
			true !== $snapshot['enabled'] => array( 'is-neutral', __( 'Off', 'magnero-seo' ) ),
			null === $slot => array( 'is-neutral', __( 'Not connected', 'magnero-seo' ) ),
			false === $slot['paired'] => array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) ),
			Config::CONNECTED !== $slot['status'] => array( 'is-warning', __( 'Connect again', 'magnero-seo' ) ),
			null === $slot['property'] => array( 'is-warning', __( 'No property chosen', 'magnero-seo' ) ),
			default => array( 'is-success', __( 'Connected', 'magnero-seo' ) ),
		};
	}

	/**
	 * The consent of a service, or, once it is connected, the property chooser and the button that reads the list again.
	 *
	 * @param string                    $service  The service id.
	 * @param array<string, mixed>|null $slot     The slot of the service, null when it is not connected.
	 * @param int                       $revision The revision of the configuration.
	 */
	private function render_connection( string $service, ?array $slot, int $revision ): void {
		if ( null !== $slot && false === $slot['paired'] ) {
			echo '<p class="magneroseo-note">' . esc_html( ConnectionsPanel::message( Result::BLOCKED, 'mismatch' ) ) . '</p>';

			return;
		}

		if ( null === $slot || Config::CONNECTED !== $slot['status'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-setup-google-form" data-magneroseo-busy="' . esc_attr__( 'Opening Google…', 'magnero-seo' ) . '">';
			self::hidden( 'connect', $service, $revision );

			if ( null !== $slot ) {
				echo '<p class="magneroseo-note">' . esc_html( ConnectionsPanel::message( Result::AUTH ) ) . '</p>';
			}

			self::consent_box( 'connect-' . $service, Service::SEARCH_CONSOLE === $service ? __( 'I agree to open Google\'s consent screen and give this site read-only access to Search Console.', 'magnero-seo' ) : __( 'I agree to open Google\'s consent screen and give this site read-only access to Google Analytics.', 'magnero-seo' ) );
			echo '<p class="magneroseo-actions"><button type="submit" class="button button-primary">' . esc_html( null === $slot ? __( 'Sign in with Google', 'magnero-seo' ) : __( 'Connect again', 'magnero-seo' ) ) . '</button></p></form>';

			return;
		}

		$this->render_property( $service, $slot, $revision );
	}

	/**
	 * The property chooser: only the properties Google listed for this connection, the one that is chosen, and the suggestion that is never chosen for the person.
	 *
	 * @param string               $service  The service id.
	 * @param array<string, mixed> $slot     The slot of the service.
	 * @param int                  $revision The revision of the configuration.
	 */
	private function render_property( string $service, array $slot, int $revision ): void {
		$chosen = is_array( $slot['property'] ) ? (string) $slot['property']['id'] : '';
		$id     = 'magneroseo-setup-google-property-' . $service;

		if ( array() === $slot['candidates'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Google listed no property for this account. Check that the account may read one and that the API is enabled in the client\'s project, then read the list again.', 'magnero-seo' ) . '</p>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-setup-google-form" data-magneroseo-busy="' . esc_attr__( 'Working…', 'magnero-seo' ) . '">';
			self::hidden( 'property', $service, $revision );
			echo '<p class="magneroseo-field"><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Property', 'magnero-seo' ) . '</label><select id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[property]' ) . '" required>';

			if ( '' === $chosen ) {
				echo '<option value="" selected="selected">' . esc_html__( 'Choose a property', 'magnero-seo' ) . '</option>';
			}

			foreach ( $slot['candidates'] as $candidate ) {
				echo '<option value="' . esc_attr( (string) $candidate['id'] ) . '"' . ( (string) $candidate['id'] === $chosen ? ' selected="selected"' : '' ) . '>' . esc_html( (string) $candidate['label'] ) . '</option>';
			}

			echo '</select></p>';

			$suggested = Service::SEARCH_CONSOLE === $service ? self::suggestion( $slot['candidates'], ( $this->home )() ) : null;

			if ( null !== $suggested && $suggested['id'] !== $chosen ) {
				echo '<p class="description">' . esc_html( sprintf( /* translators: %s: name of a Search Console property */ __( 'Suggestion: %s matches the address of this site. It is not chosen for you.', 'magnero-seo' ), $suggested['label'] ) ) . '</p>';
			}

			echo '<p class="magneroseo-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Save property', 'magnero-seo' ) . '</button></p></form>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-setup-google-form" data-magneroseo-busy="' . esc_attr__( 'Working…', 'magnero-seo' ) . '">';
		self::hidden( 'refresh', $service, $revision );
		echo '<p class="magneroseo-actions"><button type="submit" class="button magneroseo-button-quiet">' . esc_html__( 'Read the list again', 'magnero-seo' ) . '</button></p></form>';
	}

	/**
	 * The Search Console property of a list that matches the home address of this site: the domain property of its host (without "www."), or the URL prefix
	 * property of its host. Only a suggestion: nothing is chosen with it.
	 *
	 * @param array<int, array<string, mixed>> $candidates The properties Google listed.
	 * @param string                           $home       The home address of this site.
	 * @return array{id: string, label: string}|null
	 */
	public static function suggestion( array $candidates, string $home ): ?array {
		$host = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$bare = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;

		if ( '' === $bare ) {
			return null;
		}

		foreach ( $candidates as $candidate ) {
			$id    = is_string( $candidate['id'] ?? null ) ? $candidate['id'] : '';
			$label = is_string( $candidate['label'] ?? null ) ? $candidate['label'] : $id;
			$other = strtolower( (string) wp_parse_url( $id, PHP_URL_HOST ) );

			if ( 'sc-domain:' . $bare === $id || ( '' !== $other && ( $host === $other || $bare === $other || 'www.' . $bare === $other ) ) ) {
				return array(
					'id'    => $id,
					'label' => $label,
				);
			}
		}

		return null;
	}

	/**
	 * The first report of a service: the button that runs it, and the stored answer the address names (a page view only reads it).
	 *
	 * @param string  $service The service id.
	 * @param Reports $reports The report service.
	 */
	private function render_report( string $service, Reports $reports ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-setup-google-form magneroseo-setup-google-fetch" data-magneroseo-busy="' . esc_attr__( 'Reading the report from Google…', 'magnero-seo' ) . '">';
		self::hidden( 'fetch', $service );
		echo '<p class="magneroseo-field"><label for="' . esc_attr( 'magneroseo-setup-google-range-' . $service ) . '">' . esc_html__( 'Date range', 'magnero-seo' ) . '</label><select id="' . esc_attr( 'magneroseo-setup-google-range-' . $service ) . '" name="' . esc_attr( self::FIELD . '[range]' ) . '">';

		$chosen = $this->asked_range( $service );

		foreach ( self::RANGES as $days ) {
			$words = match ( $days ) {
				7 => __( 'Last 7 days', 'magnero-seo' ),
				28 => __( 'Last 28 days', 'magnero-seo' ),
				default => __( 'Last 90 days', 'magnero-seo' ),
			};

			echo '<option value="' . esc_attr( (string) $days ) . '"' . ( $chosen === $days ? ' selected="selected"' : '' ) . '>' . esc_html( $words ) . '</option>';
		}

		echo '</select></p><p class="magneroseo-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Fetch the first report', 'magnero-seo' ) . '</button></p></form>';

		$key = $this->asked_report( $service );

		if ( '' === $key ) {
			return;
		}

		$stored  = $reports->stored( $service, $key );
		$outcome = $stored['outcome'] ?? null;

		if ( ! $outcome instanceof Outcome || null === $outcome->table ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'That report is no longer stored for this connection and property. Fetch it again.', 'magnero-seo' ) . '</p>';

			return;
		}

		$this->render_outcome( $service, $outcome, $outcome->table );
	}

	/**
	 * A stored report: the range, when it was read, and the totals Google gave (or that it gave none).
	 *
	 * @param string  $service The service id.
	 * @param Outcome $outcome The stored report.
	 * @param Table   $table   Its table.
	 */
	private function render_outcome( string $service, Outcome $outcome, Table $table ): void {
		$format = (string) get_option( 'date_format', 'Y-m-d' );
		$range  = is_string( $outcome->query['start'] ?? null ) && is_string( $outcome->query['end'] ?? null )
			? sprintf( /* translators: 1: first day, 2: last day */ __( 'From %1$s to %2$s', 'magnero-seo' ), (string) $outcome->query['start'], (string) $outcome->query['end'] )
			: '';

		echo '<div class="magneroseo-setup-google-result" role="status"><p class="description">' . esc_html( trim( $range . ' · ' . sprintf( /* translators: %s: date and time */ __( 'Read from Google on %s.', 'magnero-seo' ), wp_date( $format . ' ' . (string) get_option( 'time_format', 'H:i' ), $outcome->fetched_at ) ), ' ·' ) );

		if ( $outcome->stale ) {
			echo ' <span class="magneroseo-badge is-warning">' . esc_html__( 'May be out of date', 'magnero-seo' ) . '</span>';
		}

		echo '</p>';

		if ( $table->is_empty() ) {
			echo '<p>' . esc_html__( 'Google returned no data for this property and range.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		$row = $table->rows[0];

		echo '<dl class="magneroseo-facts magneroseo-setup-google-totals">';

		foreach ( $table->metrics as $at => $metric ) {
			if ( isset( $row['values'][ $at ] ) ) {
				echo '<div><dt>' . esc_html( self::metric_label( $metric ) ) . '</dt><dd>' . esc_html( self::number( $metric, $row['values'][ $at ] ) ) . '</dd></div>';
			}
		}

		echo '</dl>';

		foreach ( $table->notes as $note ) {
			echo '<p class="magneroseo-note">' . esc_html( 'other_row' === $note ? __( 'Google folded some rows into an "(other)" row, so these rows do not add up to the total.', 'magnero-seo' ) : __( 'Google withheld some rows because of its privacy thresholds.', 'magnero-seo' ) ) . '</p>';
		}

		echo '<p class="description">' . esc_html( Service::SEARCH_CONSOLE === $service ? __( 'Search Console data ends two days ago, because Google finalizes it late.', 'magnero-seo' ) : __( 'Analytics data ends yesterday.', 'magnero-seo' ) ) . '</p></div>';
	}

	/**
	 * The key of the stored report the address names for a service, an empty text for none. Navigation only.
	 *
	 * @param string $service The service id.
	 */
	private function asked_report( string $service ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the address names which stored report to show, read as one word of a closed list; nothing is changed.
		$asked = isset( $_GET[ self::SERVICE ] ) && is_string( $_GET[ self::SERVICE ] ) ? sanitize_key( wp_unslash( $_GET[ self::SERVICE ] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the address names which stored report to show, matched against a fixed shape; nothing is changed.
		$key = isset( $_GET[ self::REPORT ] ) && is_string( $_GET[ self::REPORT ] ) ? sanitize_key( wp_unslash( $_GET[ self::REPORT ] ) ) : '';

		return $asked === $service && 1 === preg_match( '/^[0-9a-f]{32}$/D', $key ) ? $key : '';
	}

	/**
	 * The range (in days) the address names for a service after a first report that was not ready, 28 when it names none of the closed list. Navigation only.
	 *
	 * @param string $service The service id.
	 */
	private function asked_range( string $service ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the address names which service to offer the range for, read as one word; nothing is changed.
		$asked = isset( $_GET[ self::SERVICE ] ) && is_string( $_GET[ self::SERVICE ] ) ? sanitize_key( wp_unslash( $_GET[ self::SERVICE ] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the address names which range to offer again, read as one number of a closed list; nothing is changed.
		$days = isset( $_GET[ self::RANGE ] ) && is_string( $_GET[ self::RANGE ] ) ? (int) sanitize_key( wp_unslash( $_GET[ self::RANGE ] ) ) : 28;

		return $asked === $service && in_array( $days, self::RANGES, true ) ? $days : 28;
	}

	/**
	 * The box a person ticks to agree before anything is sent to Google.
	 *
	 * @param string $id    A word that makes the id of the box unique.
	 * @param string $words What the person agrees to.
	 */
	private static function consent_box( string $id, string $words ): void {
		echo '<p><label class="magneroseo-toggle-label" for="' . esc_attr( 'magneroseo-setup-google-consent-' . $id ) . '"><input type="checkbox" id="' . esc_attr( 'magneroseo-setup-google-consent-' . $id ) . '" name="' . esc_attr( self::FIELD . '[consent]' ) . '" value="1" required /> ' . esc_html( $words ) . '</label></p>';
	}

	/**
	 * The hidden fields of every form of the step.
	 *
	 * @param string $operation The operation.
	 * @param string $service   The service id, empty for none.
	 * @param int    $revision  The revision of the configuration the form is made from, 0 for none.
	 */
	private static function hidden( string $operation, string $service = '', int $revision = 0 ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $operation ) ) . '" />';

		if ( '' !== $service ) {
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[service]' ) . '" value="' . esc_attr( $service ) . '" />';
		}

		if ( ! in_array( $operation, array( 'enable', 'fetch' ), true ) ) {
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[revision]' ) . '" value="' . esc_attr( (string) $revision ) . '" />';
		}
	}

	/**
	 * One posted field as text; empty when it is missing or not a text.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 */
	private static function text_of( #[\SensitiveParameter] array $input, string $key ): string {
		return is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
	}

	/**
	 * One posted whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 */
	private static function number_of( array $input, string $key ): int {
		$text = self::text_of( $input, $key );

		return 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) ? (int) $text : 0;
	}

	/**
	 * The name of a metric of the first report.
	 *
	 * @param string $name The metric name.
	 */
	private static function metric_label( string $name ): string {
		return match ( $name ) {
			'clicks' => __( 'Clicks', 'magnero-seo' ),
			'impressions' => __( 'Impressions', 'magnero-seo' ),
			'ctr' => __( 'CTR', 'magnero-seo' ),
			'position' => __( 'Average position', 'magnero-seo' ),
			'sessions' => __( 'Sessions', 'magnero-seo' ),
			'activeUsers' => __( 'Active users', 'magnero-seo' ),
			'screenPageViews' => __( 'Views', 'magnero-seo' ),
			'engagedSessions' => __( 'Engaged sessions', 'magnero-seo' ),
			default => $name,
		};
	}

	/**
	 * A number written for the page: a share as a percentage, a position with one decimal, a count as a whole number.
	 *
	 * @param string $metric The metric name.
	 * @param float  $value  The value.
	 */
	private static function number( string $metric, float $value ): string {
		return match ( $metric ) {
			'ctr' => number_format_i18n( $value * 100, 2 ) . '%',
			'position' => number_format_i18n( $value, 1 ),
			default => number_format_i18n( $value, floor( $value ) === $value ? 0 : 2 ),
		};
	}
}
