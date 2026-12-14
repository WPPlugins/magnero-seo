<?php
/**
 * The "Connect Google account" part of the connected-account card: connect, come back, choose the properties and save, change them, disconnect.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Admin\Setup\GoogleStep;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerLinking;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerLinkStore;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerProvider;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformConfig;

/**
 * The admin layer of BrokerLinking (docs/implementation/google-broker/CONTRACT.md §1 to §6 and §8): the form targets, the return handler and the markup of the primary "Connected account" block. Printed by
 * BrokerConnectionPanel inside its card, on the Connections screen and in the Google step of the setup guide.
 *
 * Every change is a POST to one action ("magneroseo_google") that names one operation (connect, finalize, properties, map, disconnect, cancel) with its own nonce and the connections right, and a closed body: only the fields
 * of that operation (and the fixed ones WordPress adds), each exactly shaped, anything else refused with nothing changed. The context (connections or setup) is a closed word the forms carry so the person comes back to the
 * same screen; the screen's address is the server's own fixed admin route, never read from the request.
 *
 * Connect: the nonce and the right, then BrokerLinking::begin() with the address of the current screen as the return address, then a 303 to the launch address. The one external host that is allowed for that redirect
 * is the host of the configured panel (the trusted API origin or the configured portal), and only for an address of exactly the launch shape (BrokerLinking::is_launch_address()): anything else is not followed.
 *
 * Return: on admin_init a GET that carries exactly the two arguments of the broker (magneroseo_google_tx and magneroseo_google_outcome) is a READ. It needs the right (the same user and login session as the connect are
 * enforced by the pending record), reads the arguments strictly (a UUID and one of four words), lets BrokerLinking::arrive() judge them and confirm an "ok" with a signed read, and sends the browser to the clean address of the
 * screen with one result word. It needs no nonce because it changes nothing the person has not already started: the pending record is the person's own started connection (their user, their login session, the
 * transaction and the secret only they hold), and the one thing done after a confirmed return is BrokerLinking::proceed(): the account is connected and its properties are listed, so the person lands on the one step
 * that finishes everything. The reports module is not touched there; it is switched on by the save of the properties (the POST "map" with its nonce and the consent box while the module is off).
 *
 * The card is one decision per state: not connected (one button), returned from Google (the account, the two property selects, the consent while the module is off, "Save and connect"), connected (a summary with
 * "Change properties" and "Disconnect") and "Reconnect". The block prints from local state only (the pending record and the saved pin): no request, no write, and no form submits by itself. The account label is the
 * broker's masked text, escaped; no token exists on this side.
 */
final class BrokerLinkPanel {

	/**
	 * The admin-post action of every change.
	 */
	public const ACTION = 'magneroseo_google';

	/**
	 * The prefix of the nonce action of an operation.
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The arguments of the return address (the broker appends exactly these).
	 */
	public const RETURN_TX = 'magneroseo_google_tx';

	public const RETURN_OUTCOME = 'magneroseo_google_outcome';

	private const OPERATIONS = array( 'connect', 'finalize', 'properties', 'map', 'disconnect', 'cancel' );

	private const CONTEXTS = array( BrokerConnectionPanel::CONNECTIONS, BrokerConnectionPanel::SETUP );

	private const DONE_OP = 'magneroseo_google_op';

	private const DONE_RESULT = 'magneroseo_google_result';

	private const RESULTS = array( 'ok', 'saved', 'forbidden', 'not_connected', 'blocked', 'invalid', 'expired', 'denied', 'failed', 'malformed', 'stale', 'conflict', 'needs_reconnect', 'quota', 'unavailable', 'auth_expired', 'mismatch', 'not_granted', 'property_missing', 'unverified', 'google_error', 'disabled', 'consent', 'module' );

	/**
	 * Returns whether the current user may use the block.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * The operations whose empty form (the target of the link buttons that stand outside any form) the current print needs.
	 *
	 * @var array<string, true>
	 */
	private array $aux = array();

	/**
	 * Creates the panel.
	 *
	 * @param BrokerLinking        $linking The connection service.
	 * @param Closure|null         $can     Returns whether the current user holds the connections right; manage_options when none is given.
	 * @param PlatformConfig|null  $config  The configuration (the trusted panel origin); loaded when none is given.
	 * @param BrokerSitePanel|null $site    The "add this site to Search Console" part (its offer in the picker, its notice, its form target); none keeps the card without it.
	 */
	public function __construct( private readonly BrokerLinking $linking, ?Closure $can = null, private readonly ?PlatformConfig $config = null, private readonly ?BrokerSitePanel $site = null ) {
		$this->can = $can ?? static fn (): bool => current_user_can( 'manage_options' );
	}

	/**
	 * Hooks the form target and the return handler.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_init', array( $this, 'arrive' ) );

		$this->site?->register();
	}

	// ---------------------------------------------------------------- the form target

	/**
	 * The form target: POST only, the right, the operation, its nonce, the closed body, then the one call of BrokerLinking and a fixed redirect (the launch address for a started connection).
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the connections.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) && in_array( $_SERVER['REQUEST_METHOD'], array( 'POST' ), true ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$operation = null;

		// The operation is the one whose nonce the request carries: the posted operation field is not read before a nonce is verified (strict_body() then requires the field to name the same operation).
		foreach ( self::OPERATIONS as $candidate ) {
			if ( isset( $_POST['_wpnonce'] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $candidate ) ) {
				$operation = $candidate;
				break;
			}
		}

		if ( null === $operation ) {
			wp_die( esc_html__( 'The link you followed has expired.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $operation );

		$body = $this->strict_body( $operation );

		if ( null === $body ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 400 ) );
		}

		if ( 'disconnect' === $operation && '1' !== ( $body['confirm'] ?? '' ) ) {
			$this->back( $operation, 'invalid', $body['context'] );
		}

		if ( 'connect' === $operation ) {
			$begun = $this->linking->begin( self::screen_url( $body['context'] ) );

			if ( null !== $begun['url'] ) {
				if ( $this->send_to_launch( $begun['url'] ) ) {
					exit;
				}

				// An address that is not the launch address of the configured panel is never followed: the started connection is dropped.
				$this->linking->cancel();

				$this->back( $operation, 'malformed', $body['context'] );
			}

			$this->back( $operation, $begun['result'], $body['context'] );
		}

		$consent = isset( $body['consent'] );
		$result  = match ( $operation ) {
			'finalize' => $this->linking->finalize(),
			'properties' => $this->linking->properties(),
			// The AdSense select is posted only while the listing offers AdSense: no member leaves the AdSense choice as it is (false), an empty one says "none" (null), else the chosen account.
			'map' => $this->linking->map( '' === $body['search_console'] ? null : $body['search_console'], '' === $body['analytics'] ? null : $body['analytics'], $consent, array_key_exists( 'adsense', $body ) ? ( '' === $body['adsense'] ? null : $body['adsense'] ) : false ),
			'disconnect' => $this->linking->disconnect(),
			default => $this->linking->cancel(),
		};

		$this->back( $operation, $result, $body['context'] );
	}

	/**
	 * The posted body of an operation when it is exactly what the block sends, else null: only the fields of that operation, every value a plain text, the context one of two words, the property ids at most 512 characters
	 * without control characters, the confirmation "1". Nothing is trimmed, cast or clamped. Read after the nonce was verified.
	 *
	 * @param string $operation The operation.
	 * @return array{context: string, search_console: string, analytics: string, adsense?: string, confirm?: string, consent?: string}|null
	 */
	private function strict_body( string $operation ): ?array {
		$allowed = array( 'action', 'operation', '_wpnonce', '_wp_http_referer', 'submit', 'context' );

		if ( 'map' === $operation ) {
			$allowed[] = 'search_console';
			$allowed[] = 'analytics';
			// Posted only while the listing offers the AdSense choice (the AdSense select of the picker).
			$allowed[] = 'adsense';
		}

		if ( 'disconnect' === $operation ) {
			$allowed[] = 'confirm';
		}

		// The consent to switch the reports module on rides on the one form that saves the properties (printed only while the module is off).
		if ( 'map' === $operation ) {
			$allowed[] = 'consent';
		}

		// The nonce handle() accepted is verified again at the read: nothing is read without it.
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $operation ) ) {
			return null;
		}

		// Values stay exactly as posted (strval only turns scalars into text): the exact judgement below is the validation, a sanitizer would first change what is judged.
		$posted = map_deep( wp_unslash( $_POST ), 'strval' );

		// The posted operation field must name the operation whose nonce verified; every other value is judged exactly below and none is used otherwise.
		if ( ! is_array( $posted ) || ( $posted['operation'] ?? null ) !== $operation ) {
			return null;
		}

		foreach ( $posted as $name => $value ) {
			if ( ! is_string( $name ) || ! in_array( $name, $allowed, true ) || ! is_string( $value ) ) {
				return null;
			}
		}

		$context = $posted['context'] ?? BrokerConnectionPanel::CONNECTIONS;

		if ( ! in_array( $context, self::CONTEXTS, true ) ) {
			return null;
		}

		$body = array(
			'context'        => $context,
			'search_console' => '',
			'analytics'      => '',
		);

		if ( 'map' === $operation ) {
			foreach ( array( 'search_console', 'analytics' ) as $field ) {
				$id = $posted[ $field ] ?? null;

				if ( ! is_string( $id ) || strlen( $id ) > 512 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $id ) ) {
					return null;
				}

				$body[ $field ] = $id;
			}

			// The AdSense account is judged like the two property ids; it is part of the body only when it was posted (the broker's mapping then keeps the AdSense choice as it is when it is not).
			if ( array_key_exists( 'adsense', $posted ) ) {
				$account = $posted['adsense'];

				if ( ! is_string( $account ) || strlen( $account ) > 512 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $account ) ) {
					return null;
				}

				$body['adsense'] = $account;
			}
		}

		if ( isset( $posted['confirm'] ) ) {
			if ( '1' !== $posted['confirm'] ) {
				return null;
			}

			$body['confirm'] = '1';
		}

		if ( isset( $posted['consent'] ) ) {
			if ( '1' !== $posted['consent'] ) {
				return null;
			}

			$body['consent'] = '1';
		}

		return $body;
	}

	/**
	 * Sends the browser to the launch address with a 303 and tells whether it did. The one external host that is allowed, only for this redirect, is the host of the configured panel; an address that is not exactly a
	 * launch address of the configured panel, or that WordPress would change or replace, is not sent anywhere (false). The caller ends the request after true.
	 *
	 * @param string $url The launch address from the broker.
	 */
	private function send_to_launch( string $url ): bool {
		$config = $this->config ?? PlatformConfig::load();
		$host   = wp_parse_url( $url, PHP_URL_HOST );

		if ( ! BrokerLinking::is_launch_address( $url, $config ) || ! is_string( $host ) || '' === $host ) {
			return false;
		}

		$allow = static fn ( mixed $hosts ): array => array_merge( is_array( $hosts ) ? $hosts : array(), array( strtolower( $host ) ) );

		add_filter( 'allowed_redirect_hosts', $allow );

		try {
			// WordPress would send the admin address instead of an address it refuses: that is never wanted here.
			return wp_validate_redirect( $url, '' ) === $url && wp_safe_redirect( $url, 303 );
		} finally {
			remove_filter( 'allowed_redirect_hosts', $allow );
		}
	}

	// ---------------------------------------------------------------- the return

	/**
	 * The return handler (admin_init): a GET that carries the transaction and the outcome of the broker is verified against the pending record of this user and session, confirmed with the broker, and answered with a redirect
	 * to the clean screen. Anything else (no such arguments, another method, no right) does nothing at all.
	 */
	public function arrive(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Google's return carries no nonce and cannot: it is bound to the user+session pending record and verified server-to-server, and both values are matched against an exact UUID pattern and a closed list.
		if ( ! isset( $_GET[ self::RETURN_TX ], $_GET[ self::RETURN_OUTCOME ] ) || ! is_string( $_GET[ self::RETURN_TX ] ) || ! is_string( $_GET[ self::RETURN_OUTCOME ] ) || ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] || true !== ( $this->can )() ) {
			return;
		}

		$raw_tx      = sanitize_text_field( wp_unslash( $_GET[ self::RETURN_TX ] ) );
		$raw_outcome = sanitize_text_field( wp_unslash( $_GET[ self::RETURN_OUTCOME ] ) );
		$page        = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$context = ( new AdminNavigation() )->slug( 'setup' ) === $page ? BrokerConnectionPanel::SETUP : BrokerConnectionPanel::CONNECTIONS;

		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $raw_tx ) || ! in_array( $raw_outcome, BrokerLinking::OUTCOMES, true ) ) {
			$this->back( 'return', 'invalid', $context );
		}

		$transaction = sanitize_text_field( $raw_tx );
		$outcome     = sanitize_key( $raw_outcome );

		if ( $transaction !== $raw_tx || $outcome !== $raw_outcome ) {
			$this->back( 'return', 'invalid', $context );
		}

		$result = $this->linking->arrive( $transaction, $outcome );

		// A return that the broker confirmed goes straight on: the account is connected and its properties are listed in this same request, so the person lands on the one step that chooses them (the module is not touched).
		$this->back( 'return', BrokerLinking::OK === $result ? $this->linking->proceed() : $result, $context );
	}

	// ---------------------------------------------------------------- the page

	/**
	 * Whether the saved pin is this site's and has a usable property: the state "connected" of the card.
	 *
	 * @param array<string, mixed>|null $pin The saved pin of the snapshot (BrokerManagement::snapshot()), null for none.
	 */
	public static function is_linked( ?array $pin ): bool {
		return null !== $pin && true === ( $pin['local'] ?? false ) && self::has_usable( $pin );
	}

	/**
	 * The badge of the card's top row: "Connected", "Connect again", or none (not connected and mid-connection print no badge).
	 *
	 * @param array<string, mixed>|null $pin The saved pin.
	 * @return array{0: string, 1: string}|null The class and the words.
	 */
	public static function badge( ?array $pin ): ?array {
		if ( self::wants_reconnect( $pin ) ) {
			return array( 'is-warning', __( 'Connect again', 'magnero-seo' ) );
		}

		return self::is_linked( $pin ) ? array( 'is-success', __( 'Connected', 'magnero-seo' ) ) : null;
	}

	/**
	 * Whether a connection is in the middle of being made on this screen (Google confirmed the sign-in, the properties are being chosen): the card then offers that one step only.
	 */
	public function busy(): bool {
		if ( true !== ( $this->can )() ) {
			return false;
		}

		return in_array( $this->linking->pending()['state'] ?? '', array( BrokerLinkStore::READY, BrokerLinkStore::CONNECTED ), true );
	}

	/**
	 * Prints the primary block: what the connection is now and the one thing to do next. Local state only; nothing is sent. Nothing is printed without the right.
	 *
	 * @param array<string, mixed>|null $pin          The saved pin of the snapshot (BrokerManagement::snapshot()), null for none.
	 * @param bool                      $installation Whether this site has a local installation (is connected to the Magnero account).
	 * @param string                    $context      The closed context word (connections or setup).
	 * @param Closure|null              $refresh      Prints the small "Refresh now" control of a connected site (the card's own form, which owns the synchronization); none for none.
	 */
	public function render( ?array $pin, bool $installation, string $context, ?Closure $refresh = null ): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		$context   = in_array( $context, self::CONTEXTS, true ) ? $context : BrokerConnectionPanel::CONNECTIONS;
		$pending   = $this->linking->pending();
		$linked    = self::is_linked( $pin );
		$this->aux = array();

		echo '<div class="magneroseo-google-link" id="magneroseo-google-link">';
		$this->render_notice();
		$this->site?->render_notice();

		if ( ! $installation ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'This site is not connected to your Magnero account yet. Connect it first, then connect your Google account here.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		$state = $pending['state'] ?? '';

		if ( BrokerLinkStore::READY === $state ) {
			$this->render_ready( $pending, $context );
		} elseif ( BrokerLinkStore::CONNECTED === $state ) {
			$this->render_picker( $pending, $context, $linked );
		} else {
			// The state of an ended attempt is said once: the notice of the result that just came back already says it.
			if ( in_array( $state, array( BrokerLinkStore::DENIED, BrokerLinkStore::EXPIRED, BrokerLinkStore::FAILED ), true ) ) {
				if ( ( self::done()['result'] ?? '' ) !== $state ) {
					echo '<p class="magneroseo-note">' . esc_html( self::message( $state, 'return' ) ) . '</p>';
				}
			} elseif ( BrokerLinkStore::STARTED === $state ) {
				echo wp_kses( '<p class="magneroseo-note">' . esc_html__( 'A Google connection was started but is not finished. If you closed the Google window, start again.', 'magnero-seo' ) . ' ' . $this->link_button( 'cancel', __( 'Cancel', 'magnero-seo' ) ) . '</p>', Kses::admin() );
			}

			$this->render_idle( $linked, $context, self::wants_reconnect( $pin ), $pin, $refresh );
		}

		$this->render_aux( $context );

		echo '</div>';
	}

	/**
	 * The block without a pending connection: the one button to connect, the one to reconnect, or the summary of what is connected.
	 *
	 * @param bool                      $linked    Whether the saved pin is this site's and has a usable property.
	 * @param string                    $context   The context word.
	 * @param bool                      $reconnect Whether the connection has to be made again (Google no longer accepts it, or a service was not allowed).
	 * @param array<string, mixed>|null $pin       The saved pin: its account label, properties and time are shown for a connected site.
	 * @param Closure|null              $refresh   Prints the "Refresh now" control.
	 */
	private function render_idle( bool $linked, string $context, bool $reconnect, ?array $pin, ?Closure $refresh ): void {
		$needs_refresh = null !== $refresh && 'saved' === ( self::done()['result'] ?? '' );

		if ( $reconnect ) {
			echo '<p><strong>' . esc_html__( 'Google no longer accepts this connection.', 'magnero-seo' ) . '</strong> ' . esc_html__( 'Connect your Google account again to keep seeing your Search Console and Analytics data here.', 'magnero-seo' ) . '</p><div class="magneroseo-actions">';
			$this->form( 'connect', $context, '<button type="submit" class="button button-primary" id="magneroseo-google-reconnect">' . esc_html__( 'Reconnect', 'magnero-seo' ) . '</button>' );
			$this->disconnect( $context );
			echo '</div>';

			if ( $needs_refresh ) {
				echo '<p class="magneroseo-google-refresh">';
				$refresh();
				echo '</p>';
			}

			return;
		}

		if ( $linked && null !== $pin ) {
			$this->render_connected( $pin, $context, $refresh );

			return;
		}

		echo '<p>' . esc_html__( 'See clicks, impressions and traffic for this site inside WordPress. Magnero asks for access to Search Console (including submitting sitemaps and adding this site as a property), Analytics, site verification and AdSense earnings.', 'magnero-seo' ) . '</p>';
		echo '<div class="magneroseo-actions">';
		$this->form( 'connect', $context, '<button type="submit" class="button button-primary magneroseo-google-connect" id="magneroseo-google-connect">' . esc_html__( 'Connect Google account', 'magnero-seo' ) . '</button>' );
		echo '</div>';

		if ( $needs_refresh ) {
			echo '<p class="magneroseo-google-refresh">';
			$refresh();
			echo '</p>';
		}
	}

	/**
	 * What is connected: the account, the property of each service and when it was last updated, with "Change properties" and "Disconnect" (and a small "Refresh now").
	 *
	 * @param array<string, mixed> $pin      The saved pin.
	 * @param string               $context  The context word.
	 * @param Closure|null         $refresh  Prints the "Refresh now" control.
	 */
	private function render_connected( array $pin, string $context, ?Closure $refresh ): void {
		$label = is_string( $pin['account_label'] ?? null ) ? $pin['account_label'] : '';
		$at    = is_int( $pin['observed_at'] ?? null ) ? $pin['observed_at'] : 0;
		$none  = __( 'Not used', 'magnero-seo' );

		$this->account( $label, '' );

		echo '<dl class="magneroseo-facts">';
		echo '<div><dt>' . esc_html__( 'Search Console', 'magnero-seo' ) . '</dt><dd>' . esc_html( self::property( $pin, BrokerProvider::GSC, $none ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Google Analytics 4', 'magnero-seo' ) . '</dt><dd>' . esc_html( self::property( $pin, BrokerProvider::GA4, $none ) ) . '</dd></div>';

		if ( $at > 0 ) {
			/* translators: %s: how long ago, for example "5 minutes" */
			echo '<div><dt>' . esc_html__( 'Last update', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( __( '%s ago', 'magnero-seo' ), human_time_diff( $at, time() ) ) ) . '</dd></div>';
		}

		echo '</dl>';

		if ( ! $this->linking->module_on() ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Google reports are switched off on this site, so no report is read yet. Change the properties and save them to switch them on.', 'magnero-seo' ) . '</p>';
		}

		echo '<div class="magneroseo-actions">';
		$this->form( 'properties', $context, '<button type="submit" class="button">' . esc_html__( 'Change properties', 'magnero-seo' ) . '</button>' );
		$this->disconnect( $context );
		echo '</div>';

		if ( null !== $refresh ) {
			echo '<p class="magneroseo-google-refresh">';
			$refresh();
			echo '</p>';
		}
	}

	/**
	 * The disconnect control: a button that opens its own confirmation (what it does and the one button that does it), so nothing is removed by one click.
	 *
	 * @param string $context The context word.
	 */
	private function disconnect( string $context ): void {
		echo '<details class="magneroseo-google-disconnect"><summary class="button magneroseo-button-danger">' . esc_html__( 'Disconnect', 'magnero-seo' ) . '</summary><div class="magneroseo-google-confirm"><p class="description">' . esc_html__( 'This removes the connection at Magnero and revokes the access at Google.', 'magnero-seo' ) . '</p>';
		$this->form( 'disconnect', $context, '<input type="hidden" name="confirm" value="1" /><button type="submit" class="button magneroseo-button-danger">' . esc_html__( 'Yes, disconnect', 'magnero-seo' ) . '</button>' );
		echo '</div></details>';
	}

	/**
	 * The account Google confirmed, when the connection could not be finished in the request that came back (a rare, transient failure): one button finishes it.
	 *
	 * @param array<string, mixed> $pending The pending record of the person (BrokerLinking::pending()).
	 * @param string               $context The context word.
	 */
	private function render_ready( array $pending, string $context ): void {
		$this->account( is_string( $pending['label'] ?? null ) ? $pending['label'] : '', $this->link_button( 'connect', __( 'Not you? Use another account', 'magnero-seo' ) ) );
		echo '<p class="description">' . esc_html__( 'Your Google account is signed in. Finish the connection to choose the properties.', 'magnero-seo' ) . '</p><div class="magneroseo-actions">';
		$this->form( 'finalize', $context, '<button type="submit" class="button button-primary" id="magneroseo-google-finalize">' . esc_html__( 'Finish connection', 'magnero-seo' ) . '</button>' );
		echo wp_kses( $this->cancel_button() . '</div>', Kses::admin() );
	}

	/**
	 * The one step that finishes everything: the account (with "Not you? Use another account"), the choice of the two properties with the best match selected, the consent while the module is off, and "Save and connect".
	 * Also the "Change properties" of a connected site (the same selects, saved with the one button).
	 *
	 * @param array<string, mixed> $pending The pending record of the person.
	 * @param string               $context The context word.
	 * @param bool                 $linked  Whether the site is connected already (the button then says "Save the properties").
	 */
	private function render_picker( array $pending, string $context, bool $linked ): void {
		$this->account( is_string( $pending['label'] ?? null ) ? $pending['label'] : '', $this->link_button( 'connect', __( 'Not you? Use another account', 'magnero-seo' ) ) );

		$lists = is_array( $pending['properties'] ?? null ) ? $pending['properties'] : null;

		if ( null === $lists ) {
			echo '<p>' . esc_html__( 'The list of your properties has not been read yet.', 'magnero-seo' ) . '</p><div class="magneroseo-actions">';
			$this->form( 'properties', $context, '<button type="submit" class="button button-primary">' . esc_html__( 'Read my properties', 'magnero-seo' ) . '</button>' );
			echo wp_kses( $this->cancel_button() . '</div>', Kses::admin() );

			return;
		}

		$services    = is_array( $pending['services'] ?? null ) ? $pending['services'] : array();
		$suggested   = is_array( $pending['suggested'] ?? null ) ? $pending['suggested'] : array();
		$unavailable = is_array( $pending['unavailable'] ?? null ) ? $pending['unavailable'] : array();
		$current     = is_array( $pending['current'] ?? null ) ? $pending['current'] : array();
		$fields      = '';
		$reasons     = array();
		$any_granted = false;

		foreach ( array( 'search_console', 'analytics' ) as $service ) {
			$items  = is_array( $lists[ $service ] ?? null ) ? $lists[ $service ] : array();
			$reason = is_string( $unavailable[ $service ] ?? null ) ? $unavailable[ $service ] : '';
			$known  = array_column( $items, 'id' );

			// The saved choice is selected when the listing still has it; else the suggested one (the best match for this site's address).
			$picked = is_string( $current[ $service ] ?? null ) && in_array( $current[ $service ], $known, true ) ? $current[ $service ] : ( is_string( $suggested[ $service ] ?? null ) ? $suggested[ $service ] : null );

			// A service that was not allowed on Google, or that Google could not list just now, offers no choice.
			$granted     = ( array_key_exists( $service, $services ) ? true === $services[ $service ] : true ) && '' === $reason;
			$any_granted = $any_granted || $granted;

			$reasons[ $service ] = $reason;
			$fields             .= $this->select( $service, $items, $picked, $granted, $reason );
		}

		// The AdSense account (earnings of the Analytics screen): offered only when the listing carries it, i.e. when the Google account allowed AdSense. It never holds the save back (an AdSense list that Google could not read
		// is simply not posted, and the AdSense choice then stays as it is), but "Read my properties again" is offered for it.
		$adsense       = is_array( $pending['adsense'] ?? null ) ? $pending['adsense'] : null;
		$adsense_error = null !== $adsense && 'google_error' === ( $adsense['unavailable'] ?? null );

		if ( null !== $adsense ) {
			$fields     .= $this->adsense_select( $adsense );
			$any_granted = $any_granted || ( null === ( $adsense['unavailable'] ?? null ) && array() !== ( $adsense['items'] ?? array() ) );
		}

		$last   = self::done()['result'] ?? '';
		$broken = in_array( 'google_error', $reasons, true );
		$reread = $broken || $adsense_error || in_array( $last, array( 'conflict', 'property_missing' ), true );

		// The save, then the controls beside it: "Read my properties again" when stale/broken, "Reconnect" when Google rejected the grant, and "Cancel"; they are buttons of other empty forms, so the choice form stays one form.
		$actions = '<p class="magneroseo-actions"><button type="submit" class="button button-primary" id="magneroseo-google-map"' . ( $broken || ! $any_granted ? ' disabled' : '' ) . '>' . esc_html( $linked ? __( 'Save the properties', 'magnero-seo' ) : __( 'Save and connect', 'magnero-seo' ) ) . '</button>';

		if ( $reread ) {
			$actions .= $this->link_button( 'properties', __( 'Read my properties again', 'magnero-seo' ) );
		}

		if ( 'needs_reconnect' === $last ) {
			$actions .= '<button type="submit" form="' . esc_attr( $this->aux_form( 'connect' ) ) . '" class="button" id="magneroseo-google-reconnect">' . esc_html__( 'Reconnect', 'magnero-seo' ) . '</button>';
		}

		$actions .= $this->cancel_button() . '</p>';

		// A Google account that has no Search Console property for this site is offered the one button that adds and verifies it (it stands outside the choice form: a form of its own).
		$this->site?->render_offer( $pending, $context );

		$this->form( 'map', $context, '<div class="magneroseo-google-fields">' . $fields . '</div>' . $this->consent_box() . $actions, 'magneroseo-google-form' );
	}

	/**
	 * The consent box that completes a connection while the Google reports module is off: ticking it and pressing the button of the form is also the consent to switch the module on (the same sentence as the module switch
	 * itself). Nothing is printed while the module is on. The markup is escaped here.
	 */
	private function consent_box(): string {
		if ( $this->linking->module_on() ) {
			return '';
		}

		return '<p class="magneroseo-consent"><label><input type="checkbox" name="consent" value="1" required /> ' . esc_html__( 'I agree that this site may contact Google for the connections I start here.', 'magnero-seo' ) . '</label></p>';
	}

	/**
	 * The account row: an initial, the masked account label as the broker gave it (escaped; nothing is derived from it but its first letter) and, at the end, an optional control.
	 *
	 * @param string $label   The masked account label, or an empty text.
	 * @param string $control Already escaped markup of the control at the end of the row, or an empty text.
	 */
	private function account( string $label, string $control ): void {
		$initial = 1 === preg_match( '/[\p{L}\p{N}]/u', $label, $first ) ? $first[0] : 'G';

		echo '<div class="magneroseo-google-account"><span class="magneroseo-google-avatar" aria-hidden="true">' . esc_html( $initial ) . '</span><span class="magneroseo-google-who"><strong>' . esc_html( '' === $label ? __( 'Google account', 'magnero-seo' ) : $label ) . '</strong>';

		if ( '' !== $label ) {
			echo '<span class="magneroseo-google-sub">' . esc_html__( 'Google account', 'magnero-seo' ) . '</span>';
		}

		echo '</span>' . wp_kses( $control, Kses::admin() ) . '</div>';
	}

	/**
	 * One property picker: a select with the "none" choice first and the kept listing (the matching ones come first), the preselected property selected when it is in the listing. A service that cannot be chosen (not
	 * allowed on Google, or not listable just now) is disabled (with a hidden empty field so the closed form body still submits both service keys) and says why.
	 *
	 * @param string                           $service   "search_console" or "analytics".
	 * @param array<int, array<string, mixed>> $items     The kept listing.
	 * @param string|null                      $suggested The id to select (the saved choice, else the suggested one).
	 * @param bool                             $granted   Whether the service can be chosen.
	 * @param string                           $reason    Why not: "not_granted", "google_error", or the empty text.
	 */
	private function select( string $service, array $items, ?string $suggested, bool $granted, string $reason ): string {
		$title = 'search_console' === $service ? __( 'Google Search Console site', 'magnero-seo' ) : __( 'Google Analytics 4 property', 'magnero-seo' );
		$id    = 'magneroseo-google-' . str_replace( '_', '-', $service );
		$none  = 'search_console' === $service ? __( 'Do not use Search Console', 'magnero-seo' ) : __( 'Do not use Analytics', 'magnero-seo' );
		$html  = '<p class="magneroseo-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</label><select name="' . esc_attr( $service ) . '" id="' . esc_attr( $id ) . '"' . ( $granted ? '' : ' disabled' ) . '>';
		$html .= '<option value="">' . esc_html( $none ) . '</option>';

		$known = array();

		// The properties that match this site's address come first (the sort is stable: the listing's own order is kept inside each group).
		usort( $items, static fn ( mixed $a, mixed $b ): int => (int) ( is_array( $b ) && true === ( $b['matches_site'] ?? false ) ) <=> (int) ( is_array( $a ) && true === ( $a['matches_site'] ?? false ) ) );

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['id'] ?? null ) ) {
				continue;
			}

			$known[ $item['id'] ] = true;
			$label                = is_string( $item['label'] ?? null ) && '' !== $item['label'] ? $item['label'] : $item['id'];
			$more                 = is_string( $item['account_label'] ?? null ) && '' !== $item['account_label'] ? ' (' . $item['account_label'] . ')' : '';
			$match                = true === ( $item['matches_site'] ?? false ) ? ' — ' . __( 'matches this site', 'magnero-seo' ) : '';

			$html .= '<option value="' . esc_attr( $item['id'] ) . '"' . ( $granted && $suggested === $item['id'] ? ' selected' : '' ) . '>' . esc_html( $label . $more . $match ) . '</option>';
		}

		$html .= '</select>';

		if ( ! $granted ) {
			$html .= '<input type="hidden" name="' . esc_attr( $service ) . '" value="" />';
		}

		if ( 'google_error' === $reason ) {
			$html .= '<span class="description">' . esc_html( 'search_console' === $service ? __( 'Google could not list your Search Console sites just now. Read the properties again.', 'magnero-seo' ) : __( 'Google could not list your Analytics properties just now. Read the properties again.', 'magnero-seo' ) ) . '</span>';
		} elseif ( ! $granted ) {
			/* translators: %s: a button that starts the Google connection again */
			$html .= '<span class="description">' . sprintf( esc_html__( 'Access not granted — %s', 'magnero-seo' ), $this->link_button( 'connect', __( 'Connect again to allow it', 'magnero-seo' ) ) ) . '</span>';
		} elseif ( array() === $known ) {
			$html .= '<span class="description">' . esc_html__( 'Google lists nothing for this account.', 'magnero-seo' ) . '</span>';
		}

		return $html . '</p>';
	}

	/**
	 * The AdSense account picker: a select with the "none" choice first and the accounts of the listing, the saved account (else the suggested one) selected. When Google could not list the accounts just now the select is not
	 * printed at all (so the AdSense choice is not posted and stays as it is) and the field says why; the markup is escaped here.
	 *
	 * @param array<string, mixed> $adsense The AdSense part of the pending record: items, suggested, unavailable, current.
	 */
	private function adsense_select( array $adsense ): string {
		$title = __( 'Google AdSense account', 'magnero-seo' );
		$html  = '<p class="magneroseo-field"><label for="magneroseo-google-adsense">' . esc_html( $title ) . '</label>';

		if ( null !== ( $adsense['unavailable'] ?? null ) ) {
			return $html . '<span class="description">' . esc_html__( 'Google could not list your AdSense accounts just now. Read the properties again.', 'magnero-seo' ) . '</span></p>';
		}

		$items = is_array( $adsense['items'] ?? null ) ? $adsense['items'] : array();
		$known = array_column( $items, 'id' );
		$pick  = is_string( $adsense['current'] ?? null ) && in_array( $adsense['current'], $known, true ) ? $adsense['current'] : ( is_string( $adsense['suggested'] ?? null ) ? $adsense['suggested'] : null );
		$html .= '<select name="adsense" id="magneroseo-google-adsense"><option value="">' . esc_html__( 'Do not use AdSense', 'magnero-seo' ) . '</option>';

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['id'] ?? null ) ) {
				continue;
			}

			$label = is_string( $item['label'] ?? null ) && '' !== $item['label'] && $item['label'] !== $item['id'] ? $item['label'] . ' (' . substr( $item['id'], strlen( 'accounts/' ) ) . ')' : substr( $item['id'], strlen( 'accounts/' ) );
			$html .= '<option value="' . esc_attr( $item['id'] ) . '"' . ( $pick === $item['id'] ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option>';
		}

		$html .= '</select>';

		if ( array() === $known ) {
			$html .= '<span class="description">' . esc_html__( 'Google lists no AdSense account for this Google account.', 'magnero-seo' ) . '</span>';
		}

		return $html . '</p>';
	}

	/**
	 * Whether the saved pin has at least one mapping the broker says is usable.
	 *
	 * @param array<string, mixed> $pin The saved pin.
	 */
	private static function has_usable( array $pin ): bool {
		foreach ( is_array( $pin['mappings'] ?? null ) ? $pin['mappings'] : array() as $mapping ) {
			if ( is_array( $mapping ) && 'usable' === ( $mapping['state'] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The property a usable mapping of a provider names (its label, else its id), or the given words when there is none.
	 *
	 * @param array<string, mixed> $pin      The saved pin.
	 * @param string               $provider The provider.
	 * @param string               $none     What is said for a service without a usable property.
	 */
	private static function property( array $pin, string $provider, string $none ): string {
		foreach ( is_array( $pin['mappings'] ?? null ) ? $pin['mappings'] : array() as $mapping ) {
			if ( ! is_array( $mapping ) || ! in_array( $mapping['provider'] ?? null, array( $provider ), true ) || 'usable' !== ( $mapping['state'] ?? null ) ) {
				continue;
			}

			if ( is_string( $mapping['property_label'] ?? null ) && '' !== $mapping['property_label'] ) {
				return $mapping['property_label'];
			}

			if ( is_string( $mapping['property_id'] ?? null ) && '' !== $mapping['property_id'] ) {
				return $mapping['property_id'];
			}
		}

		return $none;
	}

	/**
	 * One form of the block: the hidden fields of the operation, the given controls and nothing else.
	 *
	 * @param string $operation The operation.
	 * @param string $context   The context word.
	 * @param string $controls  The controls, already escaped markup built in this class.
	 * @param string $style     The class of the form: the inline one of a single button, or the block of the choice of the properties.
	 */
	private function form( string $operation, string $context, string $controls, string $style = 'magneroseo-inline-form' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="' . esc_attr( $style ) . '" data-magneroseo-nodirty>';
		$this->hidden( $operation, $context );
		echo wp_kses( $controls, Kses::admin() ) . '</form>';
	}

	/**
	 * The hidden fields of every form of the block: the action, the operation, its nonce and the context.
	 *
	 * @param string $operation The operation.
	 * @param string $context   The context word.
	 */
	private function hidden( string $operation, string $context ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $operation ) ) . '" /><input type="hidden" name="context" value="' . esc_attr( $context ) . '" />';
	}

	/**
	 * The element id of the empty form of an operation (the target of the buttons that name it with the form attribute), and the note that this print needs that form (it is printed once, at the end of the block).
	 *
	 * @param string $operation The operation.
	 */
	private function aux_form( string $operation ): string {
		$this->aux[ $operation ] = true;

		return 'magneroseo-google-form-' . $operation;
	}

	/**
	 * A control that reads as a link and submits the empty form of an operation, so it can stand inside text or inside another form without nesting a form. The markup is escaped.
	 *
	 * @param string $operation The operation.
	 * @param string $label     The words of the control.
	 */
	private function link_button( string $operation, string $label ): string {
		return '<button type="submit" form="' . esc_attr( $this->aux_form( $operation ) ) . '" class="magneroseo-link-button">' . esc_html( $label ) . '</button>';
	}

	/**
	 * The "Cancel" button: it submits the empty form of the operation "cancel". The markup is escaped.
	 */
	private function cancel_button(): string {
		return '<button type="submit" form="' . esc_attr( $this->aux_form( 'cancel' ) ) . '" class="button">' . esc_html__( 'Cancel', 'magnero-seo' ) . '</button>';
	}

	/**
	 * Prints the empty forms the link buttons of this print point at (hidden; each has its own nonce).
	 *
	 * @param string $context The context word.
	 */
	private function render_aux( string $context ): void {
		foreach ( array_keys( $this->aux ) as $operation ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( 'magneroseo-google-form-' . $operation ) . '" class="magneroseo-aux-form" hidden data-magneroseo-nodirty>';
			$this->hidden( $operation, $context );
			echo '</form>';
		}

		$this->aux = array();
	}

	/**
	 * Prints the notice of the last change from the two closed words of the query string (navigation only; nothing is changed by a request that carries them). A success the page already shows by its state (the return
	 * from Google, the completion, the list of properties) says nothing: the account and the selects are the answer.
	 */
	private function render_notice(): void {
		$done = self::done();

		if ( null === $done || ( 'ok' === $done['result'] && in_array( $done['operation'], array( 'return', 'finalize', 'properties' ), true ) ) ) {
			return;
		}

		echo '<div class="notice ' . ( in_array( $done['result'], array( 'ok', 'saved' ), true ) ? 'notice-success' : 'notice-error' ) . ' inline"><p>' . esc_html( self::message( $done['result'], $done['operation'] ) ) . '</p></div>';
	}

	/**
	 * The last change as the two closed words of the query string, or null (navigation only; nothing is changed by a request that carries them).
	 *
	 * @return array{operation: string, result: string}|null
	 */
	private static function done(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice changes nothing, and both values are compared with closed lists.
		$operation = isset( $_GET[ self::DONE_OP ] ) && is_string( $_GET[ self::DONE_OP ] ) ? sanitize_key( wp_unslash( $_GET[ self::DONE_OP ] ) ) : '';
		$result    = isset( $_GET[ self::DONE_RESULT ] ) && is_string( $_GET[ self::DONE_RESULT ] ) ? sanitize_key( wp_unslash( $_GET[ self::DONE_RESULT ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $operation, array_merge( self::OPERATIONS, array( 'return' ) ), true ) || ! in_array( $result, self::RESULTS, true ) ) {
			return null;
		}

		return array(
			'operation' => $operation,
			'result'    => $result,
		);
	}

	/**
	 * Whether the connection is to be made again: the broker said so a moment ago (the closed result word of the address), or the saved state says a mapping needs it.
	 *
	 * @param array<string, mixed>|null $pin The saved pin.
	 */
	private static function wants_reconnect( ?array $pin ): bool {
		if ( 'needs_reconnect' === ( self::done()['result'] ?? '' ) ) {
			return true;
		}

		if ( null === $pin || true !== ( $pin['local'] ?? false ) ) {
			return false;
		}

		foreach ( is_array( $pin['mappings'] ?? null ) ? $pin['mappings'] : array() as $mapping ) {
			if ( is_array( $mapping ) && in_array( $mapping['state'] ?? null, array( 'needs_reconnect', 'provider_not_granted' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The fixed sentence of a result word.
	 *
	 * @param string $result    The result word.
	 * @param string $operation The operation, for the sentence of a success.
	 */
	public static function message( string $result, string $operation ): string {
		return match ( $result ) {
			'ok' => match ( $operation ) {
				'map' => __( 'The properties were saved. Reports now come from your Google account.', 'magnero-seo' ),
				'disconnect' => __( 'Google was disconnected from this site.', 'magnero-seo' ),
				'cancel' => __( 'The connection was cancelled.', 'magnero-seo' ),
				default => __( 'Done.', 'magnero-seo' ),
			},
			'saved' => __( 'This was saved at your Magnero account, but this site could not read the new state yet. Press Refresh now.', 'magnero-seo' ),
			'forbidden' => __( 'You are not allowed to do that.', 'magnero-seo' ),
			'not_connected' => __( 'This site is not connected to your Magnero account yet.', 'magnero-seo' ),
			'blocked' => __( 'The connection could not be started or kept here. Reload the page and check the plugin version before you try again.', 'magnero-seo' ),
			'invalid' => __( 'The request could not be completed. Nothing was changed.', 'magnero-seo' ),
			'expired' => __( 'The connection took too long or was already used. Start again.', 'magnero-seo' ),
			'denied' => __( 'Google access was not granted. Nothing was connected.', 'magnero-seo' ),
			'failed' => __( 'The connection could not be completed. Start again.', 'magnero-seo' ),
			'malformed' => __( 'The answer could not be read, so nothing was used from it.', 'magnero-seo' ),
			'stale', 'mismatch' => __( 'This did not belong to the connection that was started here, or the saved state changed. Reload the page and start again.', 'magnero-seo' ),
			'conflict' => __( 'The choice was changed somewhere else. Read the properties again and choose again.', 'magnero-seo' ),
			'needs_reconnect' => __( 'Google no longer accepts this connection. Connect your Google account again.', 'magnero-seo' ),
			'not_granted' => __( 'Google access for that service was not granted. Connect your Google account again and allow it.', 'magnero-seo' ),
			'property_missing' => __( 'That property was not found in your Google account any more. Read the list again and choose another.', 'magnero-seo' ),
			'unverified' => __( 'Google does not list you as a verified owner of that property. Choose another property or verify it in Google first.', 'magnero-seo' ),
			'google_error' => __( 'Google did not answer correctly. Try again in a moment.', 'magnero-seo' ),
			'disabled' => __( 'The Google connection is switched off at your Magnero account for now.', 'magnero-seo' ),
			'consent' => __( 'Tick the box to allow this site to contact Google, then try again. Nothing was sent.', 'magnero-seo' ),
			'module' => __( 'The Google connection was saved, but Google reports could not be switched on here. Switch the Reports module on in the Connections screen.', 'magnero-seo' ),
			'quota', 'unavailable' => __( 'Your Magnero account could not be reached or is busy. Try again later.', 'magnero-seo' ),
			'auth_expired' => __( 'Your Magnero account did not accept this request for this site. Check the settings in your account.', 'magnero-seo' ),
			default => __( 'The result could not be confirmed. Reload the page and check before you try again.', 'magnero-seo' ),
		};
	}

	/**
	 * The fixed address of a screen the block is printed on (the Connections screen or the Google step of the setup guide): the server's own admin route, never anything from the request.
	 *
	 * @param string $context The context word.
	 */
	public static function screen_url( string $context ): string {
		if ( BrokerConnectionPanel::SETUP === $context ) {
			return GoogleStep::step_url();
		}

		return add_query_arg( array( 'page' => AdminNavigation::SLUG_PREFIX . 'connections' ), admin_url( 'admin.php' ) );
	}

	/**
	 * Sends the browser back to the screen the action was started on with the closed words of the operation and its result, and ends the request.
	 *
	 * @param string $operation The operation (or "return").
	 * @param string $result    The result word (anything outside the closed list is "failed").
	 * @param string $context   The closed context word.
	 */
	private function back( string $operation, string $result, string $context ): never {
		$word = in_array( $result, self::RESULTS, true ) ? $result : 'failed';
		$args = array(
			self::DONE_OP     => $operation,
			self::DONE_RESULT => $word,
		);

		wp_safe_redirect( add_query_arg( $args, self::screen_url( $context ) ) . '#magneroseo-google-link' );
		exit;
	}
}
