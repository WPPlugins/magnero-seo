<?php
/**
 * The Connections screen: the Google client, the consent and the two Google services.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Connections\Config;
use MagneroSEO\Domain\Connections\KeyMaterial;
use MagneroSEO\Domain\Connections\OAuthState;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\Service;
use MagneroSEO\Domain\Connections\Vault;
use MagneroSEO\Infrastructure\WordPress\Connections\ConfigStore;
use MagneroSEO\Infrastructure\WordPress\Connections\ConnectionManagement;
use MagneroSEO\Infrastructure\WordPress\Connections\Services;

/**
 * The content of the Connections screen. It prints content only; the heading and the place in the menu belong to the settings page, which calls
 * render(). Showing the screen reads the stored state and nothing else: it sends nothing to Google and writes nothing.
 *
 * Every change is a POST to one action ("magneroseo_connections") that names its operation (prefs, credentials, connect, property, refresh, disconnect,
 * discard), with its own nonce and the screen's capability (an injected closure; manage_options by default, and the secrets, the consent and the
 * disconnect are for administrators only whatever the role policy delegates). A secret is never put into a page: the client secret field is write
 * only (the page says that one is stored and nothing else), no token is ever shown, and the notices carry fixed words, never a value, a code or a
 * message of Google. The one GET that changes anything is Google's callback (the action "magneroseo_google_callback"): it carries no nonce because Google
 * cannot, and it does nothing unless its single-use state is the one that was issued to this person on this site.
 *
 * A disconnect, a discard and the replacement of an authorization by a new consent also remove what was derived from the connection (the stored token, the legacy reports and, for Search Console, the queued work,
 * keyword history and URL Inspection results of the Google tools), in separate writes. The notice of a change whose cleanup did not come to "ok" in every part, or whose token is still stored, is a warning that
 * names each part that is not proven to be gone, in fixed sentences (the parts and their words travel in the query string as two closed lists and nothing else is read); a plain success notice is shown only
 * when every part is "ok". What is still owed is kept in a record and shown on the screen below the secret store, with one control that repeats the cleanup for exactly the identities of that record (an
 * administrator, its own nonce, the revision the page was read at and a confirmation, the same checks as every other change here); the control names no identity and no store.
 *
 * Layout (the original design). The screen is a grid of provider cards (Ui layers follow each card in the same grid): the manual setup card first (ManualSetupCard: the verification codes and the GA4 measurement ID of their own screens), the Google connection (the settings drawer: module switch, secret store, owed cleanup; the client dialog), then one
 * card and one detail drawer for each Google service, then the cards of IndexNow, the AI suggestions, llms.txt and brand sampling and the notifications, each printed by its own panel. A change returns to the layer it was made in
 * (the redirect carries a fixed word of a closed list and the id of the layer; the page prints a marker for it), with its notice inside; a notice that belongs to no layer stands above the cards.
 */
final class ConnectionsPanel {

	/**
	 * The admin-post action of every change.
	 */
	public const ACTION = 'magneroseo_connections';

	/**
	 * The prefix of the nonce action of an operation: the prefix and the operation.
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The name of the posted array that holds the text fields.
	 */
	public const FIELD = self::ACTION . '_input';

	/**
	 * The operations, each with its own nonce.
	 */
	private const OPERATIONS = array( 'prefs', 'credentials', 'connect', 'property', 'refresh', 'disconnect', 'discard', 'cleanup' );

	/**
	 * The query word of the notice after a change.
	 */
	private const DONE = self::ACTION . '_done';

	/**
	 * The query word of the refusal after a change: a code of Result.
	 */
	private const ERROR = self::ACTION . '_error';

	/**
	 * The query word that says more about a notice: a short fixed word.
	 */
	private const DETAIL = self::ACTION . '_detail';

	/**
	 * The detail word of a change that did not complete but may have left some of itself behind (a new client secret that could not be taken back).
	 */
	private const PARTIAL = 'vault_left';

	/**
	 * The detail word of a discard that removed the unreadable secret store but could not write the configuration (two separate writes; nothing was rolled back).
	 */
	private const REMOVED = 'vault_removed';

	/**
	 * The query word that carries the parts of the cleanup after a disconnect or a discard that did not come to "ok": "part.word" pairs (Result::CLEANUP_PARTS, Result::CLEANUP_WORDS) separated by commas.
	 * A change whose every part is "ok" carries none.
	 */
	private const CLEANUP = self::ACTION . '_cleanup';

	/**
	 * The query word that names the layer a notice came from, so that the redirect after a change returns to the dialog or the drawer of the change: "settings", "client" or a service id (a closed list, read
	 * as one word; anything else is ignored).
	 */
	private const LAYER = self::ACTION . '_layer';

	/**
	 * Returns whether the current user may use this screen.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * Takes the answer of a consent that was started on the Google step of the setup wizard (a Result and the service) and sends the person back there; null
	 * when the wizard has no such step, and every consent then returns to this screen.
	 *
	 * @var Closure|null
	 */
	private ?Closure $setup_return;

	/**
	 * Creates the panel.
	 *
	 * @param ConnectionManagement       $management The service that makes every change.
	 * @param Closure|null               $can        Returns whether the current user may use the screen; manage_options when none is given.
	 * @param IndexNowPanel|null         $indexnow   The IndexNow card and its layers, printed after the Google cards, null for none (it has its own form target, nonces and service; this panel only gives it its place).
	 * @param AiPanel|null               $ai         The AI cards and their layers (the suggestions, and the llms.txt guide with the brand sampling), null for none (they have their own form target, nonces and services; this panel only gives them their place).
	 * @param NotificationsPanel|null    $notifications The notifications card and its layers, null for none (it has its own form target, nonces and service; this panel only gives it its place).
	 * @param Closure|null               $setup_return  Takes the Result and the service of a consent whose consumed record names the setup wizard as its origin, and returns the person there (GoogleStep::callback_return()); null for none.
	 * @param BrokerConnectionPanel|null $broker     The card of the report source (direct connection or connected account) over the same graph's broker management, null for none (then the screen is exactly the direct one). It has its own form target, nonces and right; this panel gives it its place and shows the direct Google cards only while the saved choice is direct.
	 * @param ManualSetupCard|null       $manual     The manual setup card (the verification codes and the GA4 measurement ID, printed by the screens that own them, with their own form targets, nonces and services), null for none; this panel only gives it its place, first in the grid.
	 */
	public function __construct(
		private readonly ConnectionManagement $management,
		?Closure $can = null,
		private readonly ?IndexNowPanel $indexnow = null,
		private readonly ?AiPanel $ai = null,
		private readonly ?NotificationsPanel $notifications = null,
		?Closure $setup_return = null,
		private readonly ?BrokerConnectionPanel $broker = null,
		private readonly ?ManualSetupCard $manual = null,
	) {
		$this->can          = $can ?? static fn (): bool => current_user_can( 'manage_options' );
		$this->setup_return = $setup_return;
	}

	/**
	 * Hooks the form target and the callback of Google, and the form target of the IndexNow section when there is one.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_' . Services::CALLBACK_ACTION, array( $this, 'callback' ) );

		$this->broker?->register();
		$this->indexnow?->register();
		$this->ai?->register();
		$this->notifications?->register();
	}

	/**
	 * The address of the screen.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'connections', admin_url( 'admin.php' ) );
	}

	/**
	 * The sentence for the answer of a connection or report call, for any screen that shows one.
	 *
	 * @param string $code   A code of Result.
	 * @param string $detail Its detail word.
	 */
	public static function message( string $code, string $detail = '' ): string {
		// A change that did not complete but left something behind: whatever the code says (stale, failed, blocked), "nothing was saved" or "nothing was
		// changed" would be untrue, so the one fixed sentence below is given instead. No value of the change or of Google's answer is in it.
		if ( self::PARTIAL === $detail ) {
			return __( 'The update did not complete, but part of it may have been saved: the new client secret may still be stored. Reload this page and check the saved client before you try again. A secret that does not belong to the saved client ID is not used.', 'magnero-seo' );
		}

		// The secret store and the configuration are two writes: the store is gone and the configuration could not be written, so it still lists the old connections. Nothing was rolled back and nothing derived
		// from those connections was removed, and "nothing was changed" would be untrue.
		if ( self::REMOVED === $detail ) {
			return __( 'The unreadable secret store was removed, but the connection settings could not be updated, so they still list the old connections. Nothing was rolled back, and nothing that came from those connections was removed. Reload this page, then disconnect each service that is still listed.', 'magnero-seo' );
		}

		return match ( $code ) {
			Result::FORBIDDEN => __( 'You are not allowed to do that.', 'magnero-seo' ),
			Result::DISABLED => __( 'The connections module is switched off, so nothing was sent to Google. Switch it on under Connections first.', 'magnero-seo' ),
			Result::INVALID => self::invalid_message( $detail ),
			Result::STALE => 'selection' === $detail
				? __( 'The report source changed while this request ran, so the result is not certain. Reload the page and check before you try again.', 'magnero-seo' )
				: __( 'The data changed after this page was opened, so nothing was saved. Reload the page and try again.', 'magnero-seo' ),
			Result::BLOCKED => match ( $detail ) {
				'backend' => __( 'This direct setting is not available for the selected report source, so it was not used. Nothing was changed.', 'magnero-seo' ),
				'mismatch' => __( 'The stored token does not belong to the stored connection (a save did not finish). Nothing is used from it: disconnect the service and connect it again.', 'magnero-seo' ),
				'journal' => __( 'The record of unfinished cleanups was written by a newer version of this plugin, is damaged, or could not be read. It was left as it is and nothing was cleaned.', 'magnero-seo' ),
				default => __( 'The stored connection data was written by a newer version of this plugin, or it is damaged. Nothing is shown or used from it, and it was not changed.', 'magnero-seo' ),
			},
			Result::LOCKED => self::locked_message( $detail ),
			Result::NOT_CONFIGURED => 'journal' === $detail
				? __( 'This site keeps no record of unfinished cleanups, so there is nothing to repeat here.', 'magnero-seo' )
				: __( 'Save the Google client ID and secret first.', 'magnero-seo' ),
			Result::NOT_CONNECTED => 'property' === $detail ? __( 'Choose a property under Connections first.', 'magnero-seo' ) : __( 'This service is not connected.', 'magnero-seo' ),
			Result::INSECURE => __( 'Google accepts only an https callback address (or localhost), and this site\'s callback address is not https.', 'magnero-seo' ),
			Result::STATE => __( 'The consent link is no longer valid: it was already used, it expired, or it was started by someone else or on another site. Start the connection again.', 'magnero-seo' ),
			Result::DENIED => 'scope' === $detail ? __( 'The access that was asked for was not ticked on the consent screen, so nothing was connected.', 'magnero-seo' ) : __( 'The access was not granted, so nothing was connected.', 'magnero-seo' ),
			Result::AUTH => __( 'Google no longer accepts this authorization. Connect the service again.', 'magnero-seo' ),
			Result::CLIENT => __( 'Google did not accept the client ID or the client secret. Check them in the Google Cloud console.', 'magnero-seo' ),
			Result::QUOTA => __( 'Google says the quota is used up. Try again later.', 'magnero-seo' ),
			Result::UPGRADE => UpgradeNotice::text( UpgradeNotice::UPGRADE ),
			Result::KEYWORD_LIMIT => UpgradeNotice::text( UpgradeNotice::KEYWORD_LIMIT ),
			Result::PERMISSION => __( 'Google says this account may not read that, or the API is not enabled for the client\'s project.', 'magnero-seo' ),
			Result::NOT_FOUND => __( 'Google does not know that property.', 'magnero-seo' ),
			Result::UNAVAILABLE => __( 'Google could not be reached or did not answer in time. Try again later.', 'magnero-seo' ),
			Result::MALFORMED => __( 'Google\'s answer could not be read, so nothing was used from it.', 'magnero-seo' ),
			Result::BUSY => __( 'Another request is changing the connection right now. Try again in a moment.', 'magnero-seo' ),
			default => __( 'The request could not be completed. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the content of the screen: the provider cards of the original design, in this order: Google (the client and secret store, then Search Console and Analytics 4), IndexNow, the two AI cards and the
	 * notifications. Every card is printed by the part that owns it, with the real state that part just read (the Google state is read once, first, as it always was; the other parts read their own services when they are
	 * printed, in the order they always did), and the configuration and the detail of each card are dialogs and drawers (Ui::layer_open()) that follow it in the same grid: layers above the page with the script, cards in the
	 * flow of the page without it. The parts are independent: the switch of the Google connections module does not touch IndexNow, and no card says anything about a part it did not read.
	 */
	public function render(): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		$snapshot = $this->management->snapshot();
		$target   = $this->notice_target( $snapshot );

		// The report source (local saved state only). Without the card the screen is the direct one; with it the direct Google cards show ONLY for an explicit or default direct choice: a connected account, or a saved
		// choice that is damaged, newer or unreadable, never falls back to them.
		$source = null === $this->broker ? null : $this->broker->snapshot();
		$mode   = null === $this->broker ? BrokerConnectionPanel::DIRECT : BrokerConnectionPanel::mode( $source );

		if ( BrokerConnectionPanel::DIRECT !== $mode || true === $this->broker?->primary( $source ) ) {
			// The layers of the direct cards are not printed, so a notice that names one stands above the cards instead.
			$target = '';
		}

		if ( null !== $snapshot ) {
			// A notice that belongs to no layer of this request (the return of Google's callback, or the notice of a layer that is not printed now) stands above the cards, so that it is never lost.
			$this->render_notice( '', $target );
		}

		echo '<div class="magneroseo-cards magneroseo-connection-grid">';

		// The manual setup card does not depend on the Google connection or the report source: it is printed whatever they are, and its forms post to the screens that own them.
		$this->manual?->render();

		$this->broker?->render( $source );

		if ( BrokerConnectionPanel::CENTRAL === $mode ) {
			// The module switch stays reachable: the same form and operation as in the direct settings drawer.
			$this->render_module_card( $snapshot );
		}

		// The direct cards also stay out of a first run (nothing saved) while the connected account is the primary block: they come with an explicit direct choice, made under "Advanced" of that block.
		if ( BrokerConnectionPanel::DIRECT === $mode && true !== $this->broker?->primary( $source ) ) {
			$this->render_google( $snapshot, $target );
		}

		$this->indexnow?->render();

		if ( null !== $this->ai ) {
			$this->ai->render();
			$this->ai->render_visibility();
		}

		$this->notifications?->render();

		echo '</div>';
	}

	/**
	 * Prints one provider card of the original connections screen: the icon tile and the state in one row, the name, what it is and a foot with the controls that open its configuration or its detail (a link to the
	 * layer where it stands on the page, which the script hides, and the button that opens it, which the script shows). The state is only what the caller read; a card without a state prints none, and nothing is ever
	 * said to be connected that was not read. The icon is the one of the module class of the same name (the shared stylesheet draws it); a name that has none gets the default.
	 *
	 * @param string                            $id    Element id of the card.
	 * @param string                            $icon  The module class the icon is taken from (ai, ai-visibility, notifications, indexnow, tracking), or an empty text for the default.
	 * @param string                            $title The name of the provider.
	 * @param string                            $text  What it is, in one sentence.
	 * @param array{0: string, 1: string}|null  $badge The class and the words of the state that was read, null for none.
	 * @param list<array{0: string, 1: string}> $links The layers the card opens: the id of each and the words of its control.
	 * @param bool                              $off   Whether the card is for something that is switched off (the card is shown quieter).
	 */
	public static function provider_card( string $id, string $icon, string $title, string $text, ?array $badge, array $links, bool $off = false ): void {
		echo '<article class="magneroseo-card magneroseo-module-card magneroseo-connection-card' . ( '' === $icon ? '' : ' magneroseo-module-' . esc_attr( $icon ) ) . '" id="' . esc_attr( $id ) . '" data-magneroseo-state="' . ( $off ? 'off' : 'on' ) . '"><header class="magneroseo-module-top"><span class="magneroseo-module-icon" aria-hidden="true"></span>';

		if ( null !== $badge ) {
			echo '<span class="magneroseo-badge ' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span>';
		}

		echo '</header><h3>' . esc_html( $title ) . '</h3><p>' . esc_html( $text ) . '</p><div class="magneroseo-module-foot">';

		foreach ( $links as $link ) {
			Ui::layer_link( $link[0], $link[1], sprintf( /* translators: 1: name of a provider, 2: what the control does */ __( '%1$s: %2$s', 'magnero-seo' ), $title, $link[1] ) );
		}

		echo '</div></article>';
	}

	/**
	 * Ends a dialog or a drawer: its foot with the Close button (the script shows it, as the layer is a card in the flow of the page without the script) and the closing of the layer. A caller that has its own
	 * controls in the foot opens the foot itself (Ui::layer_foot()), prints them and says so.
	 *
	 * @param string $kind      dialog or drawer, the same as the layer was opened with.
	 * @param bool   $foot_open Whether the caller already opened the foot.
	 */
	public static function layer_finish( string $kind = 'dialog', bool $foot_open = false ): void {
		if ( ! $foot_open ) {
			Ui::layer_foot( $kind );
		}

		echo '<button type="button" class="button magneroseo-button-quiet" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );
	}

	/**
	 * Prints the hidden marker that makes the script open one layer by itself, once. Only a part that decided from its own request (the layer a refusal or a result came from, a preview that was asked for) calls it, with the
	 * fixed id of a layer it prints.
	 *
	 * @param string $layer Element id of the layer.
	 */
	public static function layer_marker( string $layer ): void {
		echo '<span hidden data-magneroseo-initial-layer="' . esc_attr( $layer ) . '"></span>';
	}

	/**
	 * The layer a notice of this request belongs to: the fixed word that the redirect after a change carries (closed list: the settings drawer, the client dialog, or a service drawer), but only when that layer is
	 * printed on this request. Anything else is "no layer": the notice stands above the cards. Navigation only.
	 *
	 * @param array<string, mixed>|null $snapshot What the Google service gave, null when it cannot be read.
	 */
	private function notice_target( ?array $snapshot ): string {
		$word = $this->query_value( self::LAYER );

		if ( null === $snapshot || '' === $word ) {
			return '';
		}

		$layers = array( 'settings' );

		if ( self::is_ready( $snapshot ) ) {
			$layers = array_merge( array( 'settings', 'client' ), Service::ids() );
		}

		return in_array( $word, $layers, true ) ? $word : '';
	}

	/**
	 * Whether the Google part can be configured now: the settings are readable and the module is on, and the secret store opens (or is empty).
	 *
	 * @param array<string, mixed> $snapshot What the Google service gave.
	 */
	private static function is_ready( array $snapshot ): bool {
		return ConfigStore::UNREADABLE !== $snapshot['state'] && true === $snapshot['enabled'] && in_array( $snapshot['vault']['state'], array( Vault::EMPTY, Vault::OPEN ), true );
	}

	/**
	 * The element id of a layer of the Google part, from its fixed word.
	 *
	 * @param string $word settings, client or a service id.
	 */
	private static function layer_id( string $word ): string {
		return match ( $word ) {
			'settings' => 'magneroseo-connections-google-settings',
			'client' => 'magneroseo-connections-google-client',
			default => 'magneroseo-connections-service-' . $word,
		};
	}

	/**
	 * Prints the Google part of the screen as the original provider cards: the Google connection (the module switch, the secret store and the OAuth client), then Search Console and Analytics 4. Each card is followed by
	 * the layers it opens. Nothing is printed when the state cannot be read; a card says "connected" only for a service whose stored state was read here.
	 *
	 * @param array<string, mixed>|null $snapshot What the Google service gave, null when it cannot be read.
	 * @param string                    $target   The layer a notice of this request belongs to, an empty text for none.
	 */
	private function render_google( ?array $snapshot, string $target ): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		if ( null === $snapshot ) {
			return;
		}

		$unreadable = ConfigStore::UNREADABLE === $snapshot['state'];
		$ready      = self::is_ready( $snapshot );
		$settings   = self::layer_id( 'settings' );
		$connection = match ( true ) {
			$unreadable || ! $snapshot['prefs_readable'] => array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) ),
			true !== $snapshot['enabled'] => array( 'is-neutral', __( 'Off', 'magnero-seo' ) ),
			! $ready => array( 'is-danger', __( 'Locked', 'magnero-seo' ) ),
			default => array( 'is-success', __( 'On', 'magnero-seo' ) ),
		};
		$links = array( array( $settings, __( 'Open settings', 'magnero-seo' ) ) );

		if ( $ready ) {
			$links[] = array( self::layer_id( 'client' ), __( 'Edit the client', 'magnero-seo' ) );
		}

		self::provider_card( 'magneroseo-connections-google', '', __( 'Google connection', 'magnero-seo' ), __( 'One Google client for Search Console and Google Analytics 4: the module switch, the encrypted secret store and the OAuth client. Nothing is sent to Google while the module is off.', 'magnero-seo' ), $connection, $links, true !== $snapshot['enabled'] );

		$this->render_settings_drawer( $snapshot, $target );

		if ( $ready ) {
			$this->render_client( $snapshot, $target );
		}

		foreach ( Service::ids() as $service ) {
			$slot = $snapshot['services'][ $service ] ?? null;
			$word = match ( true ) {
				$unreadable => array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) ),
				true !== $snapshot['enabled'] => array( 'is-neutral', __( 'Off', 'magnero-seo' ) ),
				! $ready => array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) ),
				null === $slot => array( 'is-neutral', __( 'Not connected', 'magnero-seo' ) ),
				false === $slot['paired'] => array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) ),
				Config::CONNECTED !== $slot['status'] => array( 'is-warning', __( 'Connect again', 'magnero-seo' ) ),
				default => array( 'is-success', __( 'Connected', 'magnero-seo' ) ),
			};

			self::provider_card(
				'magneroseo-connections-card-' . $service,
				'tracking',
				self::service_label( $service ),
				Service::SEARCH_CONSOLE === $service ? __( 'Real search performance (clicks, impressions, position) of one Search Console property. Read-only access.', 'magnero-seo' ) : __( 'Real traffic reports of one Google Analytics 4 property. Read-only access.', 'magnero-seo' ),
				$word,
				$ready ? array( array( self::layer_id( $service ), __( 'Configure', 'magnero-seo' ) ) ) : array( array( $settings, __( 'Open settings', 'magnero-seo' ) ) ),
				true !== $snapshot['enabled']
			);

			if ( $ready ) {
				$this->render_service( $service, $snapshot, $target );
			}
		}
	}

	/**
	 * The module switch as a card of its own, for the connected account: the very form of the direct settings drawer (render_prefs(), the operation "prefs" of this panel's own handler and nonce), so that the report source
	 * never hides the way to switch the module on or off. Nothing is printed when the state cannot be read.
	 *
	 * @param array<string, mixed>|null $snapshot What the Google service gave, null when it cannot be read.
	 */
	private function render_module_card( ?array $snapshot ): void {
		if ( null === $snapshot ) {
			return;
		}

		echo '<article class="magneroseo-card magneroseo-connection-card" id="magneroseo-connections-module"><h3>' . esc_html__( 'Reports module', 'magnero-seo' ) . '</h3>';
		echo '<p>' . esc_html__( 'While the module is off, no report is read.', 'magnero-seo' ) . '</p>';

		$this->render_prefs( true === $snapshot['enabled'], true === $snapshot['prefs_readable'] );

		echo '</article>';
	}

	/**
	 * The settings drawer of the Google connection: what it is, the module switch, the state of the secret store (and the way out of a lost key), what is still owed of the cleanup of disconnected connections, and, while
	 * the module is off, the stored connections that can still be removed. Every form is the one it always was; only the place changed.
	 *
	 * @param array<string, mixed> $snapshot What the Google service gave.
	 * @param string               $target   The layer a notice of this request belongs to, an empty text for none.
	 */
	private function render_settings_drawer( array $snapshot, string $target ): void {
		$id = self::layer_id( 'settings' );

		if ( 'settings' === $target ) {
			self::layer_marker( $id );
		}

		Ui::layer_open( $id, __( 'Google connection', 'magnero-seo' ), 'drawer' );

		$this->render_notice( 'settings', $target );

		echo '<p>' . esc_html__( 'Connect your own Google account to read Search Console and Google Analytics 4 reports inside WordPress. The module is off until you switch it on; while it is off nothing is sent to Google. Only data that Google returns is ever shown, and nothing is invented or estimated.', 'magnero-seo' ) . '</p>';
		echo '<p class="magneroseo-note">' . esc_html__( 'You need a Google Cloud OAuth client of the type "Web application" with the callback address below, the Search Console API and the Google Analytics Data and Admin APIs enabled in its project, and a Google account that may read the property. Magnero SEO does not create or provide any of these.', 'magnero-seo' ) . '</p>';

		$this->render_prefs( $snapshot['enabled'], $snapshot['prefs_readable'] );

		if ( ConfigStore::UNREADABLE === $snapshot['state'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div>';
		} else {
			$this->render_vault( $snapshot );
			$this->render_owed( $snapshot );

			if ( ! $snapshot['enabled'] ) {
				$this->render_stored_only( $snapshot );
			}
		}

		self::layer_finish( 'drawer' );
	}

	/**
	 * The form target: checks the capability, the operation and its nonce, then makes the one change and goes back to the screen.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the connections.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Method check precedes nonce verification.
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$operation = $this->posted_operation();

		if ( null === $operation ) {
			wp_die( esc_html__( 'The link you followed has expired.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $operation );

		$input    = $this->posted_fields( $operation );
		$service  = (string) $this->posted_text( 'service', $operation );
		$revision = $this->posted_number( 'revision', $operation );

		// The direct client, the consent, the properties and the list of them belong to the DIRECT backend. With the card of the report source present, they are done only while the saved choice is explicitly or by default direct:
		// a connected account, or a saved choice that is damaged, newer or unreadable, refuses them before anything is done (so "nothing was changed" is true), and a choice that changed while the direct effect ran is
		// reported as uncertain, never as a success of the direct backend. Disconnect, discard and cleanup stay explicit direct data operations and are not guarded.
		$before = in_array( $operation, array( 'credentials', 'connect', 'refresh', 'property' ), true ) ? $this->broker?->selection() : null;

		if ( null !== $before && BrokerConnectionPanel::DIRECT !== $before['mode'] ) {
			$this->back( self::ERROR, new Result( Result::BLOCKED, 'backend' ), $operation, $service );
		}

		if ( 'connect' === $operation ) {
			$begun = $this->management->begin_authorization( $service, $revision );

			if ( null !== $begun['url'] ) {
				if ( null === $before || true === $this->broker?->held( $before ) ) {
					$this->go_to_google( $begun['url'] );
				}

				// The consent was prepared but the report source changed meanwhile: the person is not sent to Google, and the record that was written expires on its own.
				$begun['result'] = new Result( Result::STALE, 'selection' );
			}

			$this->back( self::ERROR, $begun['result'], 'connect', $service );
		}

		$result = match ( $operation ) {
			'prefs' => $this->management->set_enabled( isset( $input['enabled'] ) ),
			'credentials' => $this->management->save_credentials( $this->text_of( $input, 'client_id' ), $this->text_of( $input, 'client_secret' ), $revision ),
			'property' => $this->management->select_property( $service, $this->text_of( $input, 'property' ), $revision ),
			'refresh' => $this->management->refresh_properties( $service, $revision ),
			'disconnect' => $this->management->disconnect( $service, $revision ),
			'cleanup' => $this->management->retry_cleanup( $revision, isset( $input['confirm'] ) ),
			default => $this->management->discard_vault( $revision, isset( $input['confirm'] ) ),
		};

		if ( $result->ok() && null !== $before && true !== $this->broker?->held( $before ) ) {
			$result = new Result( Result::STALE, 'selection' );
		}

		$this->back( $result->ok() ? self::DONE : self::ERROR, $result, $operation, $service );
	}

	/**
	 * The callback of Google: the person comes back with a state and a code (or an error). Nothing of the query is printed. Where the person returns is decided by the
	 * single-use record the callback consumed (its origin, a word of a closed list written when the consent was started), never by the query: a consent started on the
	 * Google step of the setup wizard returns there, everything else to this screen exactly as before.
	 */
	public function callback(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the connections.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A consent that was started under the direct backend must not finish under another choice: with the card of the report source present, the saved choice is checked BEFORE the query is read or the code is exchanged. A connected
		// account or a saved choice that is damaged, newer or unreadable answers a fixed internal notice (no code, state or referrer is copied anywhere) and exchanges nothing; the pending record expires on its own and its storage is not touched here.
		$before = $this->broker?->selection();

		if ( null !== $before && BrokerConnectionPanel::DIRECT !== $before['mode'] ) {
			$this->back( self::ERROR, new Result( Result::BLOCKED, 'backend' ), 'connected' );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Google's redirect carries no nonce and cannot. The check is the single-use state that was issued to this person on this site, made by the service before anything is done with the code; the values are read as plain text only.
		$query = array(
			'state' => isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '',
			'code'  => isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '',
		);

		if ( isset( $_GET['error'] ) ) {
			$query['error'] = '1';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$finished = $this->management->finish_authorization_from( $query );
		$result   = $finished['result'];

		// The token exchange may already have happened: a choice that changed meanwhile is reported as uncertain, never as a success of the direct backend (and the wizard is not told it succeeded).
		if ( $result->ok() && null !== $before && true !== $this->broker?->held( $before ) ) {
			$this->back( self::ERROR, new Result( Result::STALE, 'selection' ), 'connected' );
		}

		if ( OAuthState::ORIGIN_SETUP === $finished['origin'] && null !== $this->setup_return ) {
			( $this->setup_return )( $result, $finished['service'] );
		}

		$this->back( $result->ok() ? self::DONE : self::ERROR, $result, 'connected' );
	}

	/**
	 * Sends the browser to the consent screen of Google and ends the request. The one external host that is allowed is the consent screen.
	 *
	 * @param string $url The address from the connection service, already judged by the allowlist.
	 */
	private function go_to_google( string $url ): never {
		add_filter(
			'allowed_redirect_hosts',
			static fn ( array $hosts ): array => array_merge( $hosts, array( 'accounts.google.com' ) )
		);

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Sends the browser back to the screen with a notice and ends the request.
	 *
	 * @param string $key       DONE or ERROR.
	 * @param Result $result    The answer.
	 * @param string $operation The operation that was made, for the notice.
	 * @param string $service   The service the form named, empty for none (it only chooses the drawer the person returns to).
	 */
	private function back( string $key, Result $result, string $operation = '', string $service = '' ): never {
		$args = array( $key => self::DONE === $key ? $operation : $result->code );

		// The person returns to the dialog or the drawer the change was made in, with its notice there (the callback of Google names none: its notice stands above the cards).
		$layer = match ( $operation ) {
			'prefs', 'discard', 'cleanup' => 'settings',
			'credentials' => 'client',
			'connect', 'property', 'refresh', 'disconnect' => in_array( $service, Service::ids(), true ) ? $service : '',
			default => '',
		};

		if ( '' !== $layer ) {
			$args[ self::LAYER ] = $layer;
		}

		if ( '' !== $result->detail && 1 === preg_match( '/^[a-z_]{1,30}$/D', $result->detail ) ) {
			$args[ self::DETAIL ] = $result->detail;
		}

		// A change that completed but whose cleanup did not come to "ok" in every part says which parts did not (fixed words only), so that the notice cannot read as a plain success.
		$pairs = array();

		foreach ( $result->cleanup as $part => $word ) {
			if ( 'ok' !== $word && in_array( $part, Result::CLEANUP_PARTS, true ) && in_array( $word, Result::CLEANUP_WORDS, true ) ) {
				$pairs[] = $part . '.' . $word;
			}
		}

		if ( array() !== $pairs ) {
			$args[ self::CLEANUP ] = implode( ',', $pairs );
		}

		wp_safe_redirect( add_query_arg( $args, $this->screen_url() ) . ( '' === $layer ? '' : '#' . self::layer_id( $layer ) ) );
		exit;
	}

	/**
	 * The parts of the cleanup that did not come to "ok", from the query string: only a part and a word of the closed lists are ever read, anything else is dropped. Navigation only.
	 *
	 * @return array<string, string>
	 */
	private function cleanup_from_query(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a change changes nothing, and the value is read as plain "part.word" pairs of two closed lists.
		$raw   = isset( $_GET[ self::CLEANUP ] ) && is_string( $_GET[ self::CLEANUP ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::CLEANUP ] ) ) : '';
		$parts = array();

		foreach ( array_slice( explode( ',', $raw ), 0, count( Result::CLEANUP_PARTS ) ) as $pair ) {
			$halves = explode( '.', $pair );

			if ( 2 === count( $halves ) && in_array( $halves[0], Result::CLEANUP_PARTS, true ) && in_array( $halves[1], Result::CLEANUP_WORDS, true ) && 'ok' !== $halves[1] ) {
				$parts[ $halves[0] ] = $halves[1];
			}
		}

		return $parts;
	}

	/**
	 * The sentences of the parts of a cleanup that did not come to "ok": fixed words only. Nothing is claimed to be gone that is not: a part that was left as it is says why.
	 *
	 * @param array<string, string> $parts The parts and their words.
	 * @return list<string>
	 */
	private static function cleanup_sentences( array $parts ): array {
		$sentences = array();

		foreach ( $parts as $part => $word ) {
			// The record of the cleanup is not data that came from the connection: its words say whether the cleanup can be repeated from this screen, in sentences of their own.
			if ( 'journal' === $part ) {
				$sentences[] = match ( $word ) {
					'missing' => __( 'What did not finish cannot be repeated from here: this site keeps no record of unfinished cleanups.', 'magnero-seo' ),
					'full' => __( 'What did not finish cannot be repeated from here: the record of unfinished cleanups is full, and nothing in it is dropped to make room.', 'magnero-seo' ),
					'unidentified' => __( 'What did not finish cannot be repeated from here: the connection could not be identified from what was stored, so nothing was recorded.', 'magnero-seo' ),
					default => __( 'What did not finish cannot be repeated from here: the record of unfinished cleanups could not be written (it is newer, damaged, unreadable or was busy).', 'magnero-seo' ),
				};

				continue;
			}

			$subject = match ( $part ) {
				'token' => __( 'The stored token', 'magnero-seo' ),
				'cache' => __( 'The stored reports of this connection', 'magnero-seo' ),
				'queue' => __( 'The queued Google tools work of this connection', 'magnero-seo' ),
				'history' => __( 'The keyword history of this connection', 'magnero-seo' ),
				default => __( 'The URL Inspection results of this connection', 'magnero-seo' ),
			};
			$what = match ( $word ) {
				'pending' => __( 'has not been cleaned yet.', 'magnero-seo' ),
				'unattributed' => __( 'was cleaned for what could be attributed to this connection, but older entries that do not say which connection made them were left, so it is not proven to be gone.', 'magnero-seo' ),
				'left' => __( 'is still in the secret store. It is no longer used, but it was not removed.', 'magnero-seo' ),
				'locked' => __( 'is still in the secret store, which is locked, so it could not be removed.', 'magnero-seo' ),
				'newer' => __( 'was left as it is: a newer version of this plugin wrote it.', 'magnero-seo' ),
				'invalid' => __( 'was left as it is: it is damaged.', 'magnero-seo' ),
				'unavailable' => __( 'could not be read, so it was left as it is and may still be there.', 'magnero-seo' ),
				'conflict' => __( 'was not changed: another write kept winning. It may still be there.', 'magnero-seo' ),
				'failed' => __( 'could not be removed. It may still be there.', 'magnero-seo' ),
				'unidentified' => __( 'was not removed: the connection could not be identified from what was stored.', 'magnero-seo' ),
				'missing' => __( 'was not cleaned: the part of this site that holds it is not available, so nothing is claimed about it.', 'magnero-seo' ),
				'exhausted' => __( 'was removed, but the counter that orders a result that was still on its way against the cleanup has reached its limit, so such a result cannot be proven to be refused.', 'magnero-seo' ),
				default => __( 'was not touched: the connection or the person was no longer the one the cleanup was meant for.', 'magnero-seo' ),
			};

			$sentences[] = $subject . ' ' . $what;
		}

		return $sentences;
	}

	/**
	 * The operation the request names, or null when it names none that exists.
	 */
	private function posted_operation(): ?string {
		// The operation is the one whose nonce the request carries: the posted operation field is not read before a nonce is verified.
		foreach ( self::OPERATIONS as $operation ) {
			if ( isset( $_POST['_wpnonce'] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $operation ) ) {
				return $operation;
			}
		}

		return null;
	}

	/**
	 * The posted fields, unslashed and otherwise exactly as posted; empty unless the nonce of the operation verifies.
	 *
	 * @param string $operation The operation whose nonce handle() accepted.
	 * @return array<array-key, mixed>
	 */
	private function posted_fields( string $operation ): array {
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $operation ) ) {
			return array();
		}

		// Tags are stripped while percent-encoding (e.g. Search Console URL-prefix properties) stays intact; the service judges every field strictly.
		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'wp_strip_all_tags' ) : array();

		return is_array( $posted ) ? $posted : array();
	}

	/**
	 * One field of the posted array as text; empty when it is missing or not a text.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 */
	private function text_of( #[\SensitiveParameter] array $input, string $key ): string {
		return is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
	}

	/**
	 * One posted text, cleaned; null when it is missing or not a text.
	 *
	 * @param string $key       The name of the field.
	 * @param string $operation The operation whose nonce handle() accepted.
	 */
	private function posted_text( string $key, string $operation ): ?string {
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $operation ) ) {
			return null;
		}

		$value = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';

		return '' === $value ? null : $value;
	}

	/**
	 * One posted whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param string $key       The name of the field.
	 * @param string $operation The operation whose nonce handle() accepted.
	 */
	private function posted_number( string $key, string $operation ): int {
		$text = $this->posted_text( $key, $operation );

		return null !== $text && preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) === 1 ? (int) $text : 0;
	}

	/**
	 * A word of the query string, cleaned. Navigation only: nothing is changed by a request that carries it.
	 *
	 * @param string $key The query word.
	 */
	private function query_value( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a change changes nothing, and the value is read as one word of a fixed list.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * The notice after a change or a refusal, from the fixed words of the query string. It is printed once: in the layer the change came from (the redirect names it), or above the cards when it names none.
	 *
	 * @param string $layer  The layer that is asking: settings, client, a service id, or an empty text for the place above the cards.
	 * @param string $target The layer the notice belongs to on this request, an empty text for none.
	 */
	private function render_notice( string $layer, string $target ): void {
		if ( $layer !== $target ) {
			return;
		}

		$done   = $this->query_value( self::DONE );
		$error  = $this->query_value( self::ERROR );
		$detail = $this->query_value( self::DETAIL );

		if ( '' !== $error ) {
			echo '<div class="notice ' . esc_attr( in_array( $detail, array( self::PARTIAL, self::REMOVED ), true ) ? 'notice-warning' : 'notice-error' ) . ' inline"><p>' . esc_html( self::message( $error, $detail ) ) . '</p></div>';

			return;
		}

		$text = match ( $done ) {
			'prefs' => __( 'The module setting was saved.', 'magnero-seo' ),
			'credentials' => __( 'The Google client was saved.', 'magnero-seo' ),
			'connected' => __( 'The service is connected. Open its card below to choose its property.', 'magnero-seo' ),
			'property' => __( 'The property was saved.', 'magnero-seo' ),
			'refresh' => __( 'The list of properties was read again.', 'magnero-seo' ),
			'discard' => __( 'The unreadable secret store was removed. Enter the Google client secret again.', 'magnero-seo' ),
			'cleanup' => 'none' === $detail
				? __( 'No cleanup was waiting. Nothing was changed.', 'magnero-seo' )
				: __( 'The cleanup was repeated for the disconnected connections that were still waiting for one.', 'magnero-seo' ),
			'disconnect' => match ( $detail ) {
				'revoked' => __( 'Disconnected. The access was also revoked at Google.', 'magnero-seo' ),
				'revoke_failed' => __( 'Disconnected here, but Google did not confirm the revocation. Remove the access at myaccount.google.com/permissions.', 'magnero-seo' ),
				'locked' => __( 'Disconnected here. The secret store is locked, so the old token is still stored (encrypted) and Google was not told. Remove the access at myaccount.google.com/permissions.', 'magnero-seo' ),
				'vault_left' => __( 'Disconnected here, but the stored token could not be removed. It is no longer used.', 'magnero-seo' ),
				default => __( 'Disconnected here. Google was not contacted; you can also remove the access at myaccount.google.com/permissions.', 'magnero-seo' ),
			},
			default => '',
		};

		if ( '' === $text ) {
			return;
		}

		// A disconnect or a discard whose cleanup did not come to "ok" in every part, or whose token is still stored or whose revocation was not confirmed, is a warning with what is left, never a plain
		// success: the authorization itself was removed here and is not used any more, but what came from it is not all proven to be gone.
		$parts   = $this->cleanup_from_query();
		$weak    = 'disconnect' === $done && in_array( $detail, array( 'vault_left', 'locked', 'revoke_failed' ), true );
		$cleanup = array() !== $parts;

		if ( ! $cleanup && ! $weak ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( $text ) . '</p></div>';

			return;
		}

		echo '<div class="notice notice-warning inline"><p>' . esc_html( $text ) . '</p>';

		if ( $cleanup ) {
			echo '<p>' . esc_html__( 'The authorization was removed here, but not everything that came from it is proven to be gone. The steps are separate writes, and none of them was undone:', 'magnero-seo' ) . '</p><ul class="ul-disc">';

			foreach ( self::cleanup_sentences( $parts ) as $sentence ) {
				echo '<li>' . esc_html( $sentence ) . '</li>';
			}

			echo '</ul>';
		}

		echo '</div>';
	}

	/**
	 * The module switch.
	 *
	 * @param bool $enabled  Whether the module is on.
	 * @param bool $readable Whether the stored switch can be read.
	 */
	private function render_prefs( bool $enabled, bool $readable ): void {
		if ( ! $readable ) {
			echo '<p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p>';

			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'prefs' );
		echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD . '[enabled]' ) . '" value="1"' . checked( $enabled, true, false ) . ' /> ' . esc_html__( 'Switch the connections module on', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Save', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-connections-prefs-save' ) );
		echo '</p></form>';
	}

	/**
	 * The state of the secret store and the key it is encrypted with.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_vault( array $snapshot ): void {
		$vault = $snapshot['vault'];
		$state = (string) $vault['state'];
		$ready = in_array( $state, array( Vault::EMPTY, Vault::OPEN ), true );

		echo '<section class="magneroseo-layer-section" id="magneroseo-connections-secret-store"><h4>' . esc_html__( 'Secret store', 'magnero-seo' ) . ' <span class="magneroseo-badge ' . esc_attr( $ready ? 'is-success' : 'is-danger' ) . '">' . esc_html( $ready ? __( 'Ready', 'magnero-seo' ) : __( 'Locked', 'magnero-seo' ) ) . '</span>';
		Ui::tip( __( 'The Google client secret and the tokens are stored encrypted (authenticated encryption, bound to this site) in a row of their own, never next to the plain settings, and are never shown again.', 'magnero-seo' ), __( 'Secret store', 'magnero-seo' ), 'magneroseo-connections-vault-about' );
		echo '</h4>';

		$source = match ( $vault['source'] ) {
			KeyMaterial::ENVIRONMENT => __( 'The key comes from MAGNERO_SEO_SECRET_KEY.', 'magnero-seo' ),
			KeyMaterial::WP_CONFIG => __( 'The key is derived from the six salts in wp-config.php.', 'magnero-seo' ),
			default => 'short' === $vault['problem']
				? __( 'MAGNERO_SEO_SECRET_KEY is set but shorter than 32 characters, so it is not used.', 'magnero-seo' )
				: __( 'No encryption key is available. Define MAGNERO_SEO_SECRET_KEY (at least 32 characters) or set all six unique salts in wp-config.php.', 'magnero-seo' ),
		};

		echo '<dl class="magneroseo-facts"><dt>' . esc_html__( 'Key', 'magnero-seo' ) . '</dt><dd>' . esc_html( $source ) . ( '' === $vault['key_id'] ? '' : ' ' . esc_html( sprintf( /* translators: %s: short key fingerprint */ __( 'Fingerprint %s.', 'magnero-seo' ), $vault['key_id'] ) ) ) . '</dd></dl>';

		if ( ! $ready ) {
			echo '<p class="magneroseo-note">' . esc_html( self::locked_message( $state ) ) . '</p>';
		}

		if ( in_array( $state, array( Vault::KEY_CHANGED, Vault::CORRUPT ), true ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'discard', '', (int) $snapshot['revision'] );
			echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'The key is lost for good: delete the stored secrets and the connections that depend on them.', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Delete the unreadable secrets', 'magnero-seo' ), 'secondary magneroseo-button-danger', 'submit', false, array( 'id' => 'magneroseo-connections-discard-save' ) );
			echo '</p></form>';
		}

		echo '</section>';
	}

	/**
	 * What is still owed of the cleanup of disconnected connections, from the record, and the one control that repeats it. Nothing is printed while nothing is owed and the record is readable (or the site keeps
	 * none). A record that cannot be used is said, and the control is not offered for it. Each entry is only the service, the time it was recorded, whether its change is settled and the parts that did not come
	 * to "ok" in fixed sentences: no identity, address, token or account is on the page. The control is the same kind of form as the others (its own nonce, the revision of the configuration this page was read
	 * at, a confirmation); it names no identity and no store, and the service repeats the cleanup for exactly the identities of the record.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_owed( array $snapshot ): void {
		$owed = $snapshot['cleanup'] ?? array(
			'state'   => 'missing',
			'entries' => array(),
		);

		if ( 'missing' === $owed['state'] || ( 'ok' === $owed['state'] && array() === $owed['entries'] ) ) {
			return;
		}

		echo '<section class="magneroseo-layer-section" id="magneroseo-connections-owed"><h4>' . esc_html__( 'Unfinished cleanup of disconnected connections', 'magnero-seo' ) . '</h4>';

		if ( 'ok' !== $owed['state'] ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( Result::BLOCKED, 'journal' ) ) . '</p></section>';

			return;
		}

		echo '<p>' . esc_html__( 'These connections were disconnected or replaced, but what came from them is not all proven to be gone. Repeating the cleanup works for exactly these connections: it never touches a connection made since, the PageSpeed key and results, or the watched keywords, and it sends nothing to Google.', 'magnero-seo' ) . '</p><ul class="ul-disc">';

		foreach ( $owed['entries'] as $entry ) {
			$late = array();

			foreach ( $entry['parts'] as $part => $word ) {
				if ( 'ok' !== $word && in_array( $part, Result::CLEANUP_PARTS, true ) ) {
					$late[ $part ] = $word;
				}
			}

			$settled = 'prepared' === $entry['state']
				? __( 'The change was recorded before it was made; repeating the cleanup settles it from the connection settings, and cleans nothing while the connection is still in use.', 'magnero-seo' )
				: __( 'The connection was taken away.', 'magnero-seo' );

			echo '<li><strong>' . esc_html( self::service_label( (string) $entry['service'] ) ) . '</strong> (' . esc_html( wp_date( get_option( 'date_format', 'Y-m-d' ), (int) $entry['since'] ) ) . '). ' . esc_html( $settled );

			if ( array() !== $late ) {
				echo '<ul class="ul-disc">';

				foreach ( self::cleanup_sentences( $late ) as $sentence ) {
					echo '<li>' . esc_html( $sentence ) . '</li>';
				}

				echo '</ul>';
			}

			echo '</li>';
		}

		echo '</ul><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'cleanup', '', (int) $snapshot['revision'] );
		echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Repeat the cleanup for these disconnected connections.', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Repeat the cleanup', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-connections-cleanup-save' ) );
		echo '</p></form></section>';
	}

	/**
	 * What is stored while the module is off: only what can be removed.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_stored_only( array $snapshot ): void {
		$stored = array_filter( $snapshot['services'] );

		if ( array() === $stored ) {
			return;
		}

		echo '<section class="magneroseo-layer-section" id="magneroseo-connections-stored"><h4>' . esc_html__( 'Stored connections', 'magnero-seo' ) . '</h4><p>' . esc_html__( 'The module is off, so nothing is read from Google. You can remove a stored connection here; Google is not told while the module is off.', 'magnero-seo' ) . '</p>';

		foreach ( array_keys( $stored ) as $service ) {
			echo '<p><strong>' . esc_html( self::service_label( (string) $service ) ) . '</strong> ';
			$this->action_form( 'disconnect', (string) $service, (int) $snapshot['revision'], __( 'Remove', 'magnero-seo' ), 'button button-small magneroseo-button-danger' );
			echo '</p>';
		}

		echo '</section>';
	}

	/**
	 * The Google client as the configuration dialog of the original connection card: the callback address to register, what is stored (the client ID, and only whether a secret is stored: it is never shown) and the form
	 * with the client ID and the write-only client secret. A refused form returns here with its notice; no typed value, and never the secret, is shown again.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 * @param string               $target   The layer a notice of this request belongs to, an empty text for none.
	 */
	private function render_client( array $snapshot, string $target ): void {
		$id = self::layer_id( 'client' );

		if ( 'client' === $target ) {
			self::layer_marker( $id );
		}

		Ui::layer_open( $id, __( 'Google client', 'magnero-seo' ) );

		$this->render_notice( 'client', $target );

		echo '<p>' . esc_html__( 'Register this exact callback address as an authorized redirect URI of the OAuth client:', 'magnero-seo' ) . '</p><p><code>' . esc_html( (string) $snapshot['callback'] ) . '</code></p>';

		if ( ! $snapshot['callback_ok'] ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( Result::INSECURE ) ) . '</p>';
		}

		echo '<dl class="magneroseo-facts"><dt>' . esc_html__( 'Client ID', 'magnero-seo' ) . '</dt><dd>' . esc_html( '' === (string) $snapshot['client_id'] ? '—' : (string) $snapshot['client_id'] ) . '</dd>';
		echo '<dt>' . esc_html__( 'Client secret', 'magnero-seo' ) . '</dt><dd>' . esc_html( $snapshot['secret_stored'] ? __( 'Stored (it is never shown)', 'magnero-seo' ) : __( 'Not stored yet', 'magnero-seo' ) ) . '</dd></dl>';

		echo '<form id="magneroseo-connections-credentials-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'credentials', '', (int) $snapshot['revision'] );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="magneroseo-connections-client-id">' . esc_html__( 'Client ID', 'magnero-seo' ) . '</label></th><td><input type="text" class="regular-text" id="magneroseo-connections-client-id" name="' . esc_attr( self::FIELD . '[client_id]' ) . '" value="' . esc_attr( (string) $snapshot['client_id'] ) . '" autocomplete="off" spellcheck="false" required /></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-connections-client-secret">' . esc_html__( 'Client secret', 'magnero-seo' ) . '</label></th><td><input type="password" class="regular-text" id="magneroseo-connections-client-secret" name="' . esc_attr( self::FIELD . '[client_secret]' ) . '" value="" autocomplete="new-password" spellcheck="false" /><p class="description">' . esc_html( $snapshot['secret_stored'] ? __( 'A client secret is stored. Leave this empty to keep it, or type a new one to replace it. It is never shown.', 'magnero-seo' ) : __( 'No client secret is stored yet.', 'magnero-seo' ) ) . '</p></td></tr>';
		echo '</table></form>';

		// The one action of the dialog stands in its foot, as the primary button of the original modal does, and belongs to the form above by its id.
		Ui::layer_foot();

		submit_button(
			__( 'Save the Google client', 'magnero-seo' ),
			'primary',
			'submit',
			false,
			array(
				'id'   => 'magneroseo-connections-credentials-save',
				'form' => 'magneroseo-connections-credentials-form',
			)
		);

		self::layer_finish( 'dialog', true );
	}

	/**
	 * One service as the detail drawer of its provider card: what it is, the facts of the stored connection, the property chooser, the buttons that connect it, read the list of properties again and disconnect it.
	 * The state and every form are exactly what they were; only the place changed.
	 *
	 * @param string               $service  The service id.
	 * @param array<string, mixed> $snapshot What the service gave.
	 * @param string               $target   The layer a notice of this request belongs to, an empty text for none.
	 */
	private function render_service( string $service, array $snapshot, string $target ): void {
		$slot     = $snapshot['services'][ $service ] ?? null;
		$revision = (int) $snapshot['revision'];
		$ready    = (bool) $snapshot['secret_stored'] && '' !== $snapshot['client_id'];
		$id       = self::layer_id( $service );

		if ( $service === $target ) {
			self::layer_marker( $id );
		}

		Ui::layer_open( $id, self::service_label( $service ), 'drawer' );

		$this->render_notice( $service, $target );

		echo '<p>' . esc_html( Service::SEARCH_CONSOLE === $service ? __( 'Real search performance (clicks, impressions, position) of one Search Console property. Read-only access.', 'magnero-seo' ) : __( 'Real traffic reports of one Google Analytics 4 property. Read-only access.', 'magnero-seo' ) ) . '</p>';

		if ( null === $slot ) {
			if ( $ready ) {
				$this->action_form( 'connect', $service, $revision, __( 'Connect', 'magnero-seo' ), 'button button-primary' );
			} else {
				echo '<p class="magneroseo-note">' . esc_html( self::message( Result::NOT_CONFIGURED ) ) . '</p>';
			}

			self::layer_finish( 'drawer' );

			return;
		}

		echo '<dl class="magneroseo-facts"><dt>' . esc_html__( 'Connected', 'magnero-seo' ) . '</dt><dd>' . esc_html( wp_date( get_option( 'date_format', 'Y-m-d' ), (int) $slot['connected_at'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Access', 'magnero-seo' ) . '</dt><dd><code>' . esc_html( (string) $slot['scope'] ) . '</code></dd>';
		echo '<dt>' . esc_html__( 'Property', 'magnero-seo' ) . '</dt><dd>' . esc_html( null === $slot['property'] ? __( 'None chosen yet', 'magnero-seo' ) : $slot['property']['label'] ) . '</dd></dl>';

		if ( false === $slot['paired'] ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( Result::BLOCKED, 'mismatch' ) ) . '</p>';
		}

		if ( Config::CONNECTED !== $slot['status'] ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( Result::AUTH ) ) . '</p>';
			$this->action_form( 'connect', $service, $revision, __( 'Connect again', 'magnero-seo' ), 'button button-primary' );
		} else {
			$this->render_property_form( $service, $slot, $revision );
		}

		// Disconnecting is the destructive action of the drawer: it stands in the foot, away from the property form, and is its own small form (never inside another).
		Ui::layer_foot( 'drawer' );
		$this->action_form( 'disconnect', $service, $revision, __( 'Disconnect', 'magnero-seo' ), 'button magneroseo-button-danger' );
		self::layer_finish( 'drawer', true );
	}

	/**
	 * The property chooser of a connected service and the button that reads the list again.
	 *
	 * @param string               $service  The service id.
	 * @param array<string, mixed> $slot     The slot of the service.
	 * @param int                  $revision The revision of the configuration.
	 */
	private function render_property_form( string $service, array $slot, int $revision ): void {
		if ( array() === $slot['candidates'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Google listed no property for this account. Check that the account may read one and that the API is enabled in the client\'s project, then read the list again.', 'magnero-seo' ) . '</p>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'property', $service, $revision );
			echo '<p><label for="' . esc_attr( 'magneroseo-connections-property-' . $service ) . '">' . esc_html__( 'Property', 'magnero-seo' ) . '</label> <select id="' . esc_attr( 'magneroseo-connections-property-' . $service ) . '" name="' . esc_attr( self::FIELD . '[property]' ) . '">';

			foreach ( $slot['candidates'] as $candidate ) {
				echo '<option value="' . esc_attr( $candidate['id'] ) . '"' . selected( $slot['property']['id'] ?? '', $candidate['id'], false ) . '>' . esc_html( $candidate['label'] ) . '</option>';
			}

			echo '</select> ';
			submit_button( __( 'Save property', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => 'magneroseo-connections-property-' . $service . '-save' ) );
			echo '</p></form>';
		}

		echo '<p>';
		$this->action_form( 'refresh', $service, $revision, __( 'Read the list again', 'magnero-seo' ), 'button' );
		echo '</p>';
	}

	/**
	 * The hidden fields every form of the screen carries.
	 *
	 * @param string $operation The operation.
	 * @param string $service   The service id, empty for none.
	 * @param int    $revision  The revision of the configuration the form is made from, 0 for none.
	 */
	private function hidden( string $operation, string $service = '', int $revision = 0 ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $operation ) ) . '" />';

		if ( '' !== $service ) {
			echo '<input type="hidden" name="service" value="' . esc_attr( $service ) . '" />';
		}

		if ( 'prefs' !== $operation ) {
			echo '<input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '" />';
		}
	}

	/**
	 * One small POST form with a button.
	 *
	 * @param string $operation The operation.
	 * @param string $service   The service id.
	 * @param int    $revision  The revision of the configuration the form is made from.
	 * @param string $label     The button text.
	 * @param string $classes   The classes of the button.
	 */
	private function action_form( string $operation, string $service, int $revision, string $label, string $classes ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form" data-magneroseo-nodirty>';
		$this->hidden( $operation, $service, $revision );
		echo '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	/**
	 * The name of a service.
	 *
	 * @param string $service The service id.
	 */
	public static function service_label( string $service ): string {
		return Service::SEARCH_CONSOLE === $service ? __( 'Google Search Console', 'magnero-seo' ) : __( 'Google Analytics 4', 'magnero-seo' );
	}

	/**
	 * The sentence for a field that was refused.
	 *
	 * @param string $field The detail word of the answer.
	 */
	private static function invalid_message( string $field ): string {
		return match ( $field ) {
			'client_id' => __( 'That is not a valid Google client ID.', 'magnero-seo' ),
			'client_id_connected' => __( 'Disconnect Search Console and Analytics before changing the client ID: the stored access belongs to the old client.', 'magnero-seo' ),
			'client_secret' => __( 'The client secret is missing or looks wrong (8 to 2048 visible characters, no spaces). A secret belongs to one client ID, so a new client ID needs its own secret.', 'magnero-seo' ),
			'property' => __( 'That property is not one of the properties Google listed for this connection.', 'magnero-seo' ),
			'confirm' => __( 'Tick the box to confirm.', 'magnero-seo' ),
			'not_locked' => __( 'The secret store opens, so there is nothing to delete.', 'magnero-seo' ),
			'code' => __( 'The callback did not carry a usable code. Start the connection again.', 'magnero-seo' ),
			default => __( 'The request was refused. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a secret store that cannot be opened.
	 *
	 * @param string $state The state word of the store.
	 */
	private static function locked_message( string $state ): string {
		return match ( $state ) {
			Vault::NO_KEY => __( 'The secret store is locked: no encryption key is available, so nothing can be read or saved. Define MAGNERO_SEO_SECRET_KEY or the six salts in wp-config.php.', 'magnero-seo' ),
			Vault::KEY_CHANGED => __( 'The stored secrets were encrypted with a different key (the salts or MAGNERO_SEO_SECRET_KEY changed) or for another site address (the home address changed, or the data was copied from another site). Put the previous key or address back to unlock them. Nothing was changed or deleted.', 'magnero-seo' ),
			Vault::CORRUPT => __( 'The stored secrets are damaged and cannot be opened. They were left as they are.', 'magnero-seo' ),
			Vault::NEWER => __( 'The stored secrets were written by a newer version of this plugin. They were left as they are.', 'magnero-seo' ),
			Vault::NO_CIPHER => __( 'This PHP has no libsodium, so secrets cannot be stored.', 'magnero-seo' ),
			default => __( 'The secret store cannot be used right now. Nothing was changed.', 'magnero-seo' ),
		};
	}
}
