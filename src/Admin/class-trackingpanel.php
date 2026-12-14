<?php
/**
 * The visitor measurement section of the Analytics screen: the stored settings, the consent source and what a page would carry.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Tracking\Category;
use MagneroSEO\Domain\Tracking\Identifiers;
use MagneroSEO\Domain\Tracking\Provider;
use MagneroSEO\Domain\Tracking\Result;
use MagneroSEO\Infrastructure\WordPress\Tracking\Management;

/**
 * The content of the visitor measurement section. It prints content only; the Analytics screen calls render() after its reports, and nothing here requests anything: showing the section reads the stored settings and
 * the state of the consent source of this site (whether the WP Consent API is present) and nothing else, no address is requested, no visitor is read and nothing is written.
 *
 * Every change is a POST to one action that names its operation (module, target, category, service, switch), with its own nonce and the connections permission (administrators only, whatever the role policy delegates: what
 * is chosen here decides what runs in the browser of every visitor). A form carries the revision of the stored settings it was built from, read fresh for the very page that prints it, and the service refuses a change over
 * another one (compare and swap): the answer of a refusal is shown in fixed words, and nothing is saved.
 *
 * What the section says is what is STORED. "On" is a saved choice, never a statement that anything is measured: a visitor's browser asks for the code of a provider only after an explicit allow of its consent category,
 * which this site never reads, records or grants. Switching the module on switches no provider on; switching a provider on needs its target, the statement that nothing else on the site sends the same pageviews (a
 * statement, not a measurement) and an established stop; Microsoft Clarity has none and is shown as a status row without any control.
 */
final class TrackingPanel {

	/**
	 * The admin-post action of every change.
	 */
	public const ACTION = AnalyticsPanel::ACTION . '_tracking';

	/**
	 * The prefix of the nonce action of an operation: the prefix and the operation.
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The name of the posted array that holds the fields.
	 */
	public const FIELD = self::ACTION . '_input';

	/**
	 * The operations, each with its own nonce.
	 */
	private const OPERATIONS = array( 'module', 'target', 'category', 'service', 'switch' );

	/**
	 * The query words of the notice after a change (what was done, the refusal, its detail word).
	 */
	private const DONE   = self::ACTION . '_done';
	private const ERROR  = self::ACTION . '_error';
	private const DETAIL = self::ACTION . '_detail';

	/**
	 * The query word that names the provider a change was made for (a fixed provider id; navigation only), so that the card or the part of the wizard that holds that provider's form shows the notice.
	 */
	private const PROVIDER = self::ACTION . '_provider';

	/**
	 * The providers whose target is entered by hand in the manual setup card and in the Google step of the setup wizard.
	 */
	private const MANUAL = array( Provider::GA4, Provider::ADSENSE, Provider::GADS );

	/**
	 * Returns whether the current user may manage the measurement.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * The place outside this screen the form being printed belongs to (AdminNavigation::CONNECTIONS_RETURN while the GA4 form of the manual setup card is printed), empty otherwise.
	 *
	 * @var string
	 */
	private string $place = '';

	/**
	 * The snapshot the manual setup card of the Connections screen is printed from, read once per request (false until it was read).
	 *
	 * @var array<string, mixed>|null|false
	 */
	private array|null|false $outside = false;

	/**
	 * Creates the panel.
	 *
	 * @param Management       $management The service that makes every change and every read (the very object the tools use).
	 * @param Closure|null     $can        Returns whether the current user may manage the measurement (the connections permission); manage_options when none is given.
	 * @param AdsTxtPanel|null $ads_txt    The ads.txt form that is printed with the AdSense publisher ID wherever it is typed (this screen, the manual setup card, the setup wizard); null when the ads.txt family is not wired, and the form of the ID then says only that the file is the site's own.
	 */
	public function __construct( private readonly Management $management, ?Closure $can = null, private readonly ?AdsTxtPanel $ads_txt = null ) {
		$this->can = $can ?? static fn (): bool => current_user_can( 'manage_options' );
	}

	/**
	 * Hooks the form target, and the form target of the ads.txt form that is printed with it.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );

		$this->ads_txt?->register();
	}

	/**
	 * What the manual setup card says of the ads.txt file (its state in a few words), or null when the family is not wired or the person may not manage it.
	 */
	public function ads_txt_summary(): ?string {
		return $this->ads_txt?->summary();
	}

	/**
	 * The address of the section.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'analytics', admin_url( 'admin.php' ) ) . '#magneroseo-tracking';
	}

	/**
	 * The sentence for the answer of a call.
	 *
	 * @param string $code   A code of Result.
	 * @param string $detail Its detail word.
	 */
	public static function message( string $code, string $detail = '' ): string {
		return match ( $code ) {
			Result::FORBIDDEN => __( 'You are not allowed to do that.', 'magnero-seo' ),
			Result::INVALID => self::invalid_text( $detail ),
			Result::STALE => __( 'The settings were changed after this form was opened, so nothing was saved. Reload the screen and make the change again.', 'magnero-seo' ),
			Result::BLOCKED => __( 'The stored measurement settings were written by a newer version of this plugin, or they are damaged. Nothing was changed.', 'magnero-seo' ),
			Result::UNSUPPORTED => __( 'This provider cannot be switched on: it has no stop of a running instance that is established, so a visitor who withdraws consent could not be stopped. Nothing was changed.', 'magnero-seo' ),
			default => __( 'The settings could not be stored. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the section.
	 */
	public function render(): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		$snapshot = $this->management->snapshot();

		if ( null === $snapshot ) {
			return;
		}

		$enabled  = true === ( $snapshot['enabled'] ?? false );
		$revision = (int) ( $snapshot['revision'] ?? 0 );
		$state    = (string) ( $snapshot['state'] ?? '' );

		// The tab of the screen that holds the measurement: the same markup as every section of the settings page, so that the script's tabs find it. Its card keeps the id the addresses of this section use.
		echo '<section class="magneroseo-section" id="' . esc_attr( ( new AdminNavigation() )->section_dom_id( 'analytics', 'tracking' ) ) . '" data-section="tracking" data-label="' . esc_attr__( 'Visitor measurement', 'magnero-seo' ) . '"><h3 class="magneroseo-section-title">' . esc_html__( 'Visitor measurement', 'magnero-seo' ) . '</h3>';
		echo '<div class="magneroseo-card" id="magneroseo-tracking"><header><h3>' . esc_html__( 'Visitor measurement', 'magnero-seo' );
		Ui::tip( __( 'Adds the script of Google Analytics 4, Matomo, Microsoft Clarity, Google AdSense or Google Ads to the pages of your site, but only after a visitor has explicitly allowed it in the consent tool of your site. Until then the browser of the visitor requests nothing from Google, Matomo or Microsoft, and this site never reads, records or grants the consent of a visitor. Everything here is off until you switch it on.', 'magnero-seo' ), __( 'Visitor measurement', 'magnero-seo' ), 'magneroseo-tracking-about' );
		echo '</h3>';
		echo '<span class="magneroseo-badge ' . esc_attr( $enabled ? 'is-success' : 'is-neutral' ) . '">' . esc_html( $enabled ? __( 'Saved: on', 'magnero-seo' ) : __( 'Saved: off', 'magnero-seo' ) ) . '</span></header>';

		$this->render_notice();

		if ( in_array( $state, array( 'newer', 'invalid', 'unavailable' ), true ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div></div></section>';

			return;
		}

		$this->render_consent( (array) ( $snapshot['consent'] ?? array() ) );
		$this->render_module( $enabled, $revision );

		foreach ( (array) ( $snapshot['providers'] ?? array() ) as $row ) {
			if ( is_array( $row ) ) {
				$this->render_provider( $row, $revision );
			}
		}

		echo '<p class="magneroseo-note">' . esc_html__( 'Pages that are never measured, whatever is chosen: the administration, the login screens, background and REST requests, feeds, embeds, previews, pages that are not public (draft, private or protected by a password) and the cart, checkout and account pages of a shop.', 'magnero-seo' ) . '</p>';
		echo '</div>';

		$this->render_preview();

		echo '</section>';
	}

	/**
	 * What the manual setup card of the Connections screen shows of Google Analytics 4: whether the stored settings can be used, whether the module and the provider are switched on and the saved measurement
	 * ID, from the one snapshot of the request. Null when the person may not manage the measurement or the settings have no part for Google Analytics 4.
	 *
	 * @return array{usable: bool, enabled: bool, on: bool, target: string}|null
	 */
	public function ga4_state(): ?array {
		return $this->provider_state( Provider::GA4 );
	}

	/**
	 * What the manual setup card and the setup wizard show of one provider that is entered there by hand (Google Analytics 4, AdSense, Google Ads): whether the stored settings can be used, whether the module and the
	 * provider are switched on and the saved target, from the one snapshot of the request. Null when the person may not manage the measurement or the settings have no part for the provider.
	 *
	 * @param string $id The provider id.
	 * @return array{usable: bool, enabled: bool, on: bool, target: string}|null
	 */
	public function provider_state( string $id ): ?array {
		$snapshot = $this->outside_snapshot();

		if ( null === $snapshot ) {
			return null;
		}

		$row = self::provider_row( $snapshot, $id );

		if ( null === $row && ! self::blocked( $snapshot ) ) {
			return null;
		}

		return array(
			'usable'  => null !== $row && ! self::blocked( $snapshot ),
			'enabled' => true === ( $snapshot['enabled'] ?? false ),
			'on'      => true === ( $row['on'] ?? false ),
			'target'  => (string) ( $row['target'] ?? '' ),
		);
	}

	/**
	 * Prints the GA4 measurement ID form of this section inside the manual setup card of the Connections screen: the very form of the provider (the operation "target", its nonce, the revision and the service
	 * call), which carries the return field of the card, so that its request comes back there with its notice. The notice of a request that came back there is printed first.
	 *
	 * @param string $place Where the form returns to: AdminNavigation::CONNECTIONS_RETURN (the manual setup card, the default) or AdminNavigation::SETUP_RETURN (the verification codes part of the Google step of the setup wizard); any other word is the card.
	 * @return bool Whether a notice of this request was printed (the card then opens the drawer that holds the form).
	 */
	public function render_connections_ga4( string $place = AdminNavigation::CONNECTIONS_RETURN ): bool {
		return $this->render_connections_provider( Provider::GA4, $place );
	}

	/**
	 * Prints the target form of one provider that is entered by hand (Google Analytics 4, AdSense, Google Ads) inside the manual setup card or the setup wizard: the very form of the provider (the operation "target", its
	 * nonce, the revision and the service call). A request that came back here names the provider it changed (a fixed word, navigation only; a request that names none is the one of Google Analytics 4, as before), so the
	 * notice of a request is printed with the form of that provider only.
	 *
	 * @param string $id    The provider id; anything but one of the three that are entered by hand prints nothing.
	 * @param string $place Where the form returns to: AdminNavigation::CONNECTIONS_RETURN or AdminNavigation::SETUP_RETURN; any other word is the card.
	 * @return bool Whether a notice of this request was printed (the card then opens the drawer that holds the form).
	 */
	public function render_connections_provider( string $id, string $place = AdminNavigation::CONNECTIONS_RETURN ): bool {
		$snapshot = $this->outside_snapshot();

		if ( null === $snapshot || ! in_array( $id, self::MANUAL, true ) ) {
			return false;
		}

		$came_back = $this->query_word( self::PROVIDER );
		$owned     = ( '' !== $this->query_word( self::DONE ) || '' !== $this->query_word( self::ERROR ) ) && ( $came_back === $id || ( '' === $came_back && Provider::GA4 === $id ) );

		if ( $owned ) {
			$this->render_notice( true );
		}

		$row = self::provider_row( $snapshot, $id );

		if ( self::blocked( $snapshot ) || null === $row ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div>';

			return $owned;
		}

		$this->place = AdminNavigation::SETUP_RETURN === $place ? AdminNavigation::SETUP_RETURN : AdminNavigation::CONNECTIONS_RETURN;

		try {
			$this->target_form( $id, $row, (int) ( $snapshot['revision'] ?? 0 ) );

			// The ads.txt form belongs to the AdSense ID: it is printed after it, with the same place to return to, and a notice of its request opens the drawer too.
			if ( Provider::ADSENSE === $id && null !== $this->ads_txt ) {
				$this->ads_txt->render( $this->place );

				$owned = $owned || $this->ads_txt->owns_notice();
			}
		} finally {
			// The forms of this screen never carry the return field of the card, whatever happened while the card's form was printed.
			$this->place = '';
		}

		return $owned;
	}

	/**
	 * The snapshot the manual setup card is printed from, read once per request and only for a person who may manage the measurement; null otherwise.
	 *
	 * @return array<string, mixed>|null
	 */
	private function outside_snapshot(): ?array {
		if ( false === $this->outside ) {
			$this->outside = true === ( $this->can )() ? $this->management->snapshot() : null;
		}

		// The block above leaves only a snapshot or null here: false (not yet read) was replaced by one of them.
		return $this->outside;
	}

	/**
	 * The row of one provider in a snapshot, null when there is none.
	 *
	 * @param array<string, mixed> $snapshot The snapshot.
	 * @param string               $id       The provider id.
	 * @return array<array-key, mixed>|null
	 */
	private static function provider_row( array $snapshot, string $id ): ?array {
		foreach ( (array) ( $snapshot['providers'] ?? array() ) as $row ) {
			if ( is_array( $row ) && ( $row['id'] ?? '' ) === $id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Whether the stored settings of a snapshot cannot be used (newer, damaged or unreadable).
	 *
	 * @param array<string, mixed> $snapshot The snapshot.
	 */
	private static function blocked( array $snapshot ): bool {
		return in_array( (string) ( $snapshot['state'] ?? '' ), array( 'newer', 'invalid', 'unavailable' ), true );
	}

	/**
	 * The form target: checks the capability, the operation and its nonce, then makes the one change and goes back to the screen.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the visitor measurement.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		// The word only picks which nonce to check; it is matched against the fixed list, and nothing else is read before check_admin_referer() below.
		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';

		if ( ! in_array( $operation, self::OPERATIONS, true ) ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $operation );

		// Tags are stripped while percent-encoding (e.g. Matomo target URLs) stays intact; the service judges each value strictly and refuses the whole change when invalid.
		$input    = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'wp_strip_all_tags' ) : array();
		$number   = isset( $_POST['revision'] ) && is_string( $_POST['revision'] ) ? sanitize_text_field( wp_unslash( $_POST['revision'] ) ) : '';
		$revision = 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $number ) ? (int) $number : 0;
		$provider = isset( $_POST['provider'] ) && is_string( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '';
		$result   = match ( $operation ) {
			'module' => $this->management->set_enabled( isset( $input['enabled'] ), $revision ),
			'target' => $this->management->set_target( $provider, $this->text_of( $input, 'target' ), $input['site'] ?? null, $revision ),
			'category' => $this->management->set_category( $provider, $this->text_of( $input, 'category' ), $revision ),
			'service' => $this->management->set_service( $provider, $this->text_of( $input, 'service' ), $revision ),
			default => $this->switch_provider( $provider, $input, $revision ),
		};

		$this->back( $result, $operation, $provider );
	}

	/**
	 * Switches a provider. Switching on needs the explicit confirmation of the form besides the statement of ownership, which the management asks for itself; switching off never needs either.
	 *
	 * @param string                  $provider The provider.
	 * @param array<array-key, mixed> $input    The posted fields.
	 * @param int                     $revision The revision the form was built from.
	 */
	private function switch_provider( string $provider, array $input, int $revision ): Result {
		$on = isset( $input['on'] );

		if ( $on && ! isset( $input['confirm'] ) ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		return $this->management->switch_provider( $provider, $on, isset( $input['exclusive'] ), $revision );
	}

	/**
	 * Prints what the server can say about the consent source and the fixed rule.
	 *
	 * @param array<array-key, mixed> $consent The consent part of the snapshot.
	 */
	private function render_consent( array $consent ): void {
		$probe   = (array) ( $consent['probe'] ?? array() );
		$present = 'api_present' === ( $probe['api'] ?? '' );
		$version = is_string( $probe['version'] ?? null ) ? $probe['version'] : '';
		$type    = (string) ( $probe['site_type'] ?? '' );

		echo '<h4>' . esc_html__( 'Consent', 'magnero-seo' ) . '</h4><dl class="magneroseo-facts">';
		echo '<dt>' . esc_html__( 'Consent source', 'magnero-seo' ) . '</dt><dd>' . esc_html__( 'The WP Consent API, read in the browser of each visitor. A visitor counts as having allowed a provider only when the consent source holds an explicit "allow" for its category; no answer is a "no".', 'magnero-seo' ) . '</dd>';
		echo '<dt>' . esc_html__( 'WP Consent API on this site', 'magnero-seo' ) . '</dt><dd>' . esc_html( $present ? ( '' === $version ? __( 'Present.', 'magnero-seo' ) : sprintf( /* translators: %s: version of the WP Consent API */ __( 'Present, version %s.', 'magnero-seo' ), $version ) ) : __( 'Not found. Without it no visitor can allow a provider, so nothing is measured.', 'magnero-seo' ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Kind of consent', 'magnero-seo' ) . '</dt><dd>' . esc_html(
			match ( $type ) {
			'optin' => __( 'Opt-in (the visitor has to allow).', 'magnero-seo' ),
			'optout' => __( 'Opt-out. This plugin still waits for an explicit allow; it never treats silence as consent.', 'magnero-seo' ),
			default => __( 'Not known on the server.', 'magnero-seo' ),
			}
		) . '</dd>';
		echo '<dt>' . esc_html__( 'Consent tool', 'magnero-seo' ) . '</dt><dd>' . esc_html__( 'Not proven. That a consent plugin is active does not prove that it works; test it in a browser before you rely on it.', 'magnero-seo' ) . '</dd>';
		echo '</dl>';
	}

	/**
	 * Prints the form of the module switch.
	 *
	 * @param bool $enabled  The saved switch.
	 * @param int  $revision The revision of the stored settings.
	 */
	private function render_module( bool $enabled, int $revision ): void {
		echo '<h4>' . esc_html__( 'Module', 'magnero-seo' ) . '</h4>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'module', $revision );
		echo '<table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Visitor measurement', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[enabled]" value="1"' . checked( $enabled, true, false ) . ' /> ' . esc_html__( 'Switch the visitor measurement on', 'magnero-seo' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Switching it on switches no provider on and sends nothing by itself. Each provider below needs its own target and its own switch.', 'magnero-seo' ) . '</p></td></tr></table><p class="magneroseo-actions">';
		submit_button( __( 'Save', 'magnero-seo' ), 'secondary', 'submit', false );
		echo '</p></form>';
	}

	/**
	 * Prints one provider: its stored state and, for a provider whose stop is established, the forms that change it.
	 *
	 * @param array<array-key, mixed> $row      The row of the snapshot.
	 * @param int                     $revision The revision of the stored settings.
	 */
	private function render_provider( array $row, int $revision ): void {
		$id      = (string) ( $row['id'] ?? '' );
		$support = (string) ( $row['support'] ?? '' );
		$on      = true === ( $row['on'] ?? false );

		echo '<div class="magneroseo-card magneroseo-card-inner"><header><h4>' . esc_html( self::provider_label( $id ) ) . '</h4><span class="magneroseo-badge ' . esc_attr( $on ? 'is-success' : 'is-neutral' ) . '">' . esc_html( self::support_text( $support, $on ) ) . '</span></header>';

		if ( 'unsupported_stop' === $support || ! Provider::is( $id ) || Provider::CLARITY === $id ) {
			echo '<p>' . esc_html__( 'This provider has no stop of a running instance that is established: a visitor who withdraws consent while a page is open could not be stopped, and the documentation of the provider does not settle it. It has no control here and cannot be switched on.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		$this->target_form( $id, $row, $revision );

		if ( Provider::ADSENSE === $id ) {
			$this->ads_txt?->render();
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'category', $revision );
		echo '<input type="hidden" name="provider" value="' . esc_attr( $id ) . '" />';
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="magneroseo-tracking-' . esc_attr( $id ) . '-category">' . esc_html__( 'Consent category the visitor has to allow', 'magnero-seo' ) . '</label></th><td><select id="magneroseo-tracking-' . esc_attr( $id ) . '-category" name="' . esc_attr( self::FIELD ) . '[category]">';

		foreach ( Category::allowed_for( $id ) as $category ) {
			echo '<option value="' . esc_attr( $category ) . '"' . selected( (string) ( $row['category'] ?? '' ), $category, false ) . '>' . esc_html( Category::STATISTICS === $category ? __( 'Statistics', 'magnero-seo' ) : __( 'Marketing', 'magnero-seo' ) ) . '</option>';
		}

		echo '</select></td></tr></table><p class="magneroseo-actions">';
		submit_button( __( 'Save category', 'magnero-seo' ), 'secondary', 'submit', false );
		echo '</p></form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'service', $revision );
		echo '<input type="hidden" name="provider" value="' . esc_attr( $id ) . '" />';
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="magneroseo-tracking-' . esc_attr( $id ) . '-service">' . esc_html__( 'Service name in your consent tool (optional)', 'magnero-seo' ) . '</label></th><td><input type="text" class="regular-text" id="magneroseo-tracking-' . esc_attr( $id ) . '-service" name="' . esc_attr( self::FIELD ) . '[service]" value="' . esc_attr( (string) ( $row['service'] ?? '' ) ) . '" autocomplete="off" />';
		echo '<p class="description">' . esc_html__( 'Exactly as the consent tool registers it; it is never guessed. With a name, a denial the consent tool records for that service wins over an allow of the category. Empty means no mapping.', 'magnero-seo' ) . '</p></td></tr></table><p class="magneroseo-actions">';
		submit_button( __( 'Save service name', 'magnero-seo' ), 'secondary', 'submit', false );
		echo '</p></form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'switch', $revision );
		echo '<input type="hidden" name="provider" value="' . esc_attr( $id ) . '" />';
		echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[on]" value="1"' . checked( $on, true, false ) . ' /> ' . esc_html__( 'This provider is on', 'magnero-seo' ) . '</label></p>';
		echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[exclusive]" value="1"' . checked( true === ( $row['exclusive'] ?? false ), true, false ) . ' /> ' . esc_html__( 'Nothing else on this site (a theme, another plugin or a tag manager) sends the same pageviews to the same property or site.', 'magnero-seo' ) . '</label></p>';
		echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[confirm]" value="1" /> ' . esc_html__( 'I confirm that this provider may start measuring the visitors who allow it. Nothing starts before a visitor allows it.', 'magnero-seo' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'The statement above is yours: this plugin cannot measure whether it is true. Switching off is always possible without it.', 'magnero-seo' ) . '</p>';
		submit_button( __( 'Save switch', 'magnero-seo' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}

	/**
	 * The AdSense publisher ID the connected Google account may suggest (the filter of AdsensePanel), only when it has the shape the provider accepts; an empty text for none. Nothing is requested.
	 */
	private static function adsense_suggestion(): string {
		$value = apply_filters( 'magneroseo_adsense_publisher_suggestion', '' ); // AdsensePanel::SUGGESTION_FILTER, written out so the prefix is visible to the checkers.

		return Identifiers::adsense( $value ) ?? '';
	}

	/**
	 * Prints the form of the target of a provider (the operation "target").
	 *
	 * @param string                  $id       The provider id.
	 * @param array<array-key, mixed> $row      The row of the snapshot.
	 * @param int                     $revision The revision of the stored settings.
	 */
	private function target_form( string $id, array $row, int $revision ): void {
		// An empty AdSense publisher ID may be offered the ID of the AdSense account the connected Google account has chosen for this site: the person picks it from the field's own list (nothing is filled in or saved by itself).
		$suggestion = Provider::ADSENSE === $id && '' === (string) ( $row['target'] ?? '' ) ? self::adsense_suggestion() : '';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'target', $revision );
		echo '<input type="hidden" name="provider" value="' . esc_attr( $id ) . '" />';
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="magneroseo-tracking-' . esc_attr( $id ) . '-target">' . esc_html( self::target_label( $id ) ) . '</label></th><td><input type="text" class="regular-text" id="magneroseo-tracking-' . esc_attr( $id ) . '-target" name="' . esc_attr( self::FIELD ) . '[target]" value="' . esc_attr( (string) ( $row['target'] ?? '' ) ) . '" autocomplete="off"' . ( '' === $suggestion ? '' : ' list="magneroseo-tracking-adsense-suggestion"' ) . ' /></td></tr>';

		if ( Provider::MATOMO === $id ) {
			echo '<tr><th scope="row"><label for="magneroseo-tracking-matomo-site">' . esc_html__( 'Matomo site number', 'magnero-seo' ) . '</label></th><td><input type="number" class="small-text" id="magneroseo-tracking-matomo-site" name="' . esc_attr( self::FIELD ) . '[site]" value="' . esc_attr( (int) ( $row['site'] ?? 0 ) > 0 ? (string) $row['site'] : '' ) . '" min="1" step="1" /></td></tr>';
		}

		// Outside this screen the switch and its statement are not next to the form, so the help names the screen that holds them; and the button gets an id of its own, as the screen there has other forms.
		$help = '' === $this->place
			? __( 'Saving a new target switches this provider off and takes back its statement below, so a changed target never keeps running on an old statement. The value is checked for its shape only; nothing is requested to check it.', 'magnero-seo' )
			/* translators: %s: the name of a provider */
			: sprintf( __( 'Saving a new ID switches %s off and takes back the statement that nothing else on this site sends the same pageviews, so a changed ID never keeps running on an old statement. Switch it on again under Visitor measurement. The value is checked for its shape only; nothing is requested to check it.', 'magnero-seo' ), self::provider_label( $id ) );

		echo '</table><p class="description">' . esc_html( $help ) . '</p>';

		if ( '' !== $suggestion ) {
			echo '<datalist id="magneroseo-tracking-adsense-suggestion"><option value="' . esc_attr( $suggestion ) . '"></option></datalist>';
			/* translators: %s: an AdSense publisher ID (ca-pub-…) */
			echo '<p class="description">' . esc_html( sprintf( __( 'Your connected Google account has the AdSense account %s. Click the empty field and pick it from the list to use it: nothing is filled in until you do, and it is saved only when you press the button.', 'magnero-seo' ), $suggestion ) ) . '</p>';
		}

		// With the ads.txt family wired, the form below this one says all that there is to say of the file; without it, the line is shown for the saved ID and written nowhere.
		if ( Provider::ADSENSE === $id && null === $this->ads_txt ) {
			// The line that the publisher's ads.txt needs is shown for the saved ID and written nowhere: the file belongs to the site and may hold the lines of other sellers.
			$line = self::ads_txt_line( (string) ( $row['target'] ?? '' ) );

			echo '<p class="description">' . esc_html__( 'Magnero SEO does not write your ads.txt file: it may hold the lines of other ad sellers, and a file that already exists on the server always wins. Add this line to it yourself:', 'magnero-seo' ) . ' <code>' . esc_html( '' === $line ? 'google.com, pub-…, DIRECT, f08c47fec0942fa0' : $line ) . '</code></p>';
		}

		echo '<p class="magneroseo-actions">';
		submit_button( __( 'Save target', 'magnero-seo' ), 'secondary', 'submit', false, '' === $this->place ? array() : array( 'id' => 'magneroseo-tracking-' . $id . '-target-save' ) );
		echo '</p></form>';
	}

	/**
	 * The label of the target field of a provider.
	 *
	 * @param string $id The provider id.
	 */
	private static function target_label( string $id ): string {
		return match ( $id ) {
			Provider::GA4 => __( 'GA4 measurement ID (G-…)', 'magnero-seo' ),
			Provider::ADSENSE => __( 'AdSense publisher ID (ca-pub-…)', 'magnero-seo' ),
			Provider::GADS => __( 'Google Ads conversion ID (AW-…)', 'magnero-seo' ),
			default => __( 'Matomo address (https://…)', 'magnero-seo' ),
		};
	}

	/**
	 * The ads.txt line of Google for a saved AdSense publisher ID (the publisher ID without "ca-"; Google's own certification authority id), an empty text when none is saved.
	 *
	 * @param string $target The saved target.
	 */
	private static function ads_txt_line( string $target ): string {
		return null === Identifiers::adsense( $target ) ? '' : 'google.com, ' . substr( $target, 3 ) . ', DIRECT, f08c47fec0942fa0';
	}

	/**
	 * Prints what a page would carry once the module is on, and the addresses a browser would ask for after an explicit allow. Nothing is requested to show it.
	 */
	private function render_preview(): void {
		$preview = $this->management->preview();

		if ( null === $preview ) {
			return;
		}

		echo '<div class="magneroseo-card" id="magneroseo-tracking-preview"><h4>' . esc_html__( 'What a page would carry', 'magnero-seo' );
		Ui::tip( __( 'This is read from the stored settings; nothing is requested to show it and no visitor is simulated. The module switch is reported above, not folded into this.', 'magnero-seo' ), __( 'What a page would carry', 'magnero-seo' ), 'magneroseo-tracking-preview-about' );
		echo '</h4>';

		$loads = (array) ( $preview['loads_after'] ?? array() );

		if ( array() === $loads ) {
			echo '<p>' . esc_html__( 'No provider is switched on, so a page would carry nothing.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		echo '<p>' . esc_html__( 'After a visitor explicitly allows the category of a provider, the browser would ask for:', 'magnero-seo' ) . '</p><ul class="magneroseo-list">';

		foreach ( $loads as $load ) {
			if ( is_array( $load ) ) {
				echo '<li>' . esc_html( self::provider_label( (string) ( $load['provider'] ?? '' ) ) ) . ': <code>' . esc_html( (string) ( $load['url'] ?? '' ) ) . '</code></li>';
			}
		}

		echo '</ul>';

		$shared = array_filter( $loads, static fn ( mixed $load ): bool => is_array( $load ) && in_array( $load['provider'] ?? '', array( Provider::GA4, Provider::GADS ), true ) );

		if ( count( $shared ) > 1 ) {
			echo '<p class="description">' . esc_html__( 'Google Analytics 4 and Google Ads use the same Google tag: when both are on, the browser asks for it once and each of them only adds its own configuration.', 'magnero-seo' ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * The notice after a change or a refusal, from the fixed words of the query string.
	 *
	 * @param bool $inline Whether the notice stays where it is printed (inside a drawer) instead of being moved to the top of the page by WordPress.
	 */
	private function render_notice( bool $inline = false ): void {
		$done   = $this->query_word( self::DONE );
		$error  = $this->query_word( self::ERROR );
		$detail = $this->query_word( self::DETAIL );
		$place  = $inline ? ' inline' : '';

		if ( '' !== $error ) {
			echo '<div class="notice notice-error' . esc_attr( $place ) . '"><p>' . esc_html( self::message( $error, $detail ) ) . '</p></div>';

			return;
		}

		$text = match ( $done ) {
			'module' => __( 'The module switch was saved. It switched no provider on.', 'magnero-seo' ),
			'target' => __( 'The target was saved. The provider is switched off until you switch it on again.', 'magnero-seo' ),
			'category' => __( 'The consent category was saved. The provider is switched off until you switch it on again.', 'magnero-seo' ),
			'service' => __( 'The service name was saved. The provider is switched off until you switch it on again.', 'magnero-seo' ),
			'switch' => __( 'The provider switch was saved. Nothing is measured before a visitor explicitly allows it.', 'magnero-seo' ),
			default => '',
		};

		if ( '' !== $text ) {
			echo '<div class="notice notice-success' . esc_attr( $place ) . '"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * Redirects back to the screen with the fixed words of the answer, and ends the request. The form of the manual setup card of the Connections screen returns to that card instead (a fixed address built by
	 * AdminNavigation from one fixed word, never from the request).
	 *
	 * @param Result $result    What the management answered.
	 * @param string $operation The operation that was made.
	 * @param string $provider  The provider the form was for, empty for none (the module switch); anything that is not a provider is left out.
	 */
	private function back( Result $result, string $operation, string $provider = '' ): void {
		$args = array();

		if ( Provider::is( $provider ) ) {
			$args[ self::PROVIDER ] = $provider;
		}

		if ( $result->ok() || Result::NOTHING === $result->code ) {
			$args[ self::DONE ] = $operation;
		} else {
			$args[ self::ERROR ] = $result->code;

			if ( '' !== $result->detail && 1 === preg_match( '/^[a-z_0-9]{1,40}$/D', $result->detail ) ) {
				$args[ self::DETAIL ] = $result->detail;
			}
		}

		wp_safe_redirect( add_query_arg( $args, AdminNavigation::connections_return() ?? AdminNavigation::setup_return() ?? $this->screen_url() ) );
		exit;
	}

	/**
	 * Prints the hidden fields of a form: the action, the operation, the revision, the nonce of the operation and, for a form printed outside this screen, the place to return to.
	 *
	 * @param string $operation The operation.
	 * @param int    $revision  The revision the form was built from.
	 */
	private function hidden( string $operation, int $revision ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '" />';
		echo wp_kses( AdminNavigation::return_field( $this->place ), Kses::admin() );

		if ( '' === $this->place ) {
			wp_nonce_field( self::NONCE_PREFIX . $operation );

			return;
		}

		// Outside this screen the nonce field carries no id: wp_nonce_field() would give it the id "_wpnonce", which other forms of that screen may use too. The handler reads the field by its name only.
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $operation ) ) . '" />';
	}

	/**
	 * The name of a provider, for the other screens that name it (the manual setup card, the setup wizard).
	 *
	 * @param string $id The provider id.
	 */
	public static function label( string $id ): string {
		return self::provider_label( $id );
	}

	/**
	 * The name of a provider.
	 *
	 * @param string $id The provider id.
	 */
	private static function provider_label( string $id ): string {
		return match ( $id ) {
			Provider::GA4 => __( 'Google Analytics 4', 'magnero-seo' ),
			Provider::MATOMO => __( 'Matomo', 'magnero-seo' ),
			Provider::CLARITY => __( 'Microsoft Clarity', 'magnero-seo' ),
			Provider::ADSENSE => __( 'Google AdSense ads', 'magnero-seo' ),
			Provider::GADS => __( 'Google Ads tag', 'magnero-seo' ),
			default => $id,
		};
	}

	/**
	 * What the support word of a provider says, as the badge.
	 *
	 * @param string $support The support word of the snapshot.
	 * @param bool   $on      Whether the provider is switched on.
	 */
	private static function support_text( string $support, bool $on ): string {
		return match ( $support ) {
			'unsupported_stop' => __( 'Cannot be switched on', 'magnero-seo' ),
			'not_configured' => __( 'Needs a target', 'magnero-seo' ),
			'module_off' => $on ? __( 'Saved: on, module off', 'magnero-seo' ) : __( 'Saved: off', 'magnero-seo' ),
			'ready' => __( 'Saved: on', 'magnero-seo' ),
			default => $on ? __( 'Saved: on', 'magnero-seo' ) : __( 'Saved: off', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence of an invalid input, from the fixed word of the answer.
	 *
	 * @param string $detail The detail word.
	 */
	private static function invalid_text( string $detail ): string {
		return match ( $detail ) {
			'target' => __( 'The target is not a valid one for this provider. Nothing was saved.', 'magnero-seo' ),
			'category' => __( 'The category is not one this provider may be tied to. Nothing was saved.', 'magnero-seo' ),
			'service' => __( 'The service name is not valid (letters, digits, spaces and . _ : / -, at most 64 characters). Nothing was saved.', 'magnero-seo' ),
			'not_configured' => __( 'The provider has no target yet. Save its target first. Nothing was changed.', 'magnero-seo' ),
			'ownership' => __( 'To switch a provider on, state that nothing else on the site sends the same pageviews to the same property or site. Nothing was changed.', 'magnero-seo' ),
			'confirm' => __( 'To switch a provider on, tick the confirmation. Nothing was changed.', 'magnero-seo' ),
			default => __( 'The change was refused. Nothing was saved.', 'magnero-seo' ),
		};
	}

	/**
	 * One field of the posted array as text; empty when it is missing or not a text.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 */
	private function text_of( array $input, string $key ): string {
		return is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
	}

	/**
	 * A word of the query string, cleaned. Navigation only: nothing is changed by a request that carries it.
	 *
	 * @param string $key The query word.
	 */
	private function query_word( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a change changes nothing, and the value is read as one word of a fixed list.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}
}
