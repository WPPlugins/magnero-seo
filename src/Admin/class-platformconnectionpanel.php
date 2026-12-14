<?php
/**
 * The account connection card of the setup guide: connect this site to a Magnero account, check, renew and disconnect.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformService;

/**
 * Prints the card from PlatformService::status() (nothing secret is in it) and turns the posted operations into one service call and one short sentence. Printing writes
 * nothing and sends nothing. The operations are posted forms of the setup guide (its nonce, its permission check and its POST-only target stand in front of them, and the service
 * asks the permission again): platform:connect, platform:check, platform:renew, platform:disconnect and platform:reset. There is no script and no timer: the page never polls; the
 * owner presses "Check connection".
 *
 * What the card says, by state: not set up (the operator has not configured the platform: honest, with a reason code, and everything else in the plugin is unaffected), not connected, waiting for
 * approval (a button that opens the portal page the configuration names, a line that says the person comes back by themselves, and the short code, shown but secondary, for a portal that
 * still asks for it), connected (plan, sites, validity, next renewal), expired, no longer allowed, not valid, another address, or unreadable. A connection that is not whole never shows as connected.
 * The connection only concerns the online Magnero service (Google through the panel, rank tracking, AdSense); no SEO feature of the plugin depends on it, and the words say so.
 *
 * One click: "Connect your account" does not come back to a waiting card. When the posted connect started a pairing (or found one that still waits for approval), the setup guide sends the browser
 * straight to the approval page of the portal (connect_redirect() gives the address, send_to_portal() sends it with a 303); the person approves there and presses "Return to your WordPress site", and the
 * return below completes the connection. The redirect goes to nothing but the configured portal page (the host of the portal is the one external host allowed, for that one redirect, and an address
 * that does not start with the configured portal page is never sent). Any other answer (an error, a wait, an expired code) keeps the screen and its sentence as before.
 *
 * Opening the portal: the address is always the one of the configuration, and the only query arguments are pairing_id, code (the short code of the pairing, so that the portal does not ask
 * for it again) and return (see below); nothing else is ever added. The button opens it in the same tab, because the portal sends the person back. The polling secret, the private key and
 * the grant are never in the page or in an address.
 *
 * The return: the card is given the address of the admin screen it is printed on, and the portal is asked to send the person back to it, with the two arguments magneroseo_platform_return=1 and
 * _magneroseo_return (a nonce of the action magneroseo_platform_return) and a fragment to the card. The portal takes a return address only when it has the origin of the site address of the
 * pairing; the service leaves "return" out when this site's admin address has another origin (see PlatformService::status()). When such a screen loads (complete_return(), called before any
 * output by the screen that prints the card), a valid nonce, the permission of the account operations and a pairing that still waits for approval make it run the same one "check" the
 * button runs, once, and the caller then redirects to the screen without the two arguments and shows the sentence like the one of a posted operation. Any other case does nothing.
 * This is a GET that makes one request to the platform and may change the local state; that is accepted only because it is bound to a nonce, to the permission and to the pending state,
 * and because it runs at most once per return (the redirect removes the arguments, and the check itself keeps its own waiting time between polls).
 */
final class PlatformConnectionPanel {

	/**
	 * The query argument that says the person comes back from the portal.
	 */
	public const RETURN_FLAG = 'magneroseo_platform_return';

	/**
	 * The query argument that holds the nonce of the return.
	 */
	public const RETURN_NONCE = '_magneroseo_return';

	/**
	 * The action of the nonce of the return.
	 */
	public const RETURN_ACTION = 'magneroseo_platform_return';

	/**
	 * The id of the card, the fragment of the return address.
	 */
	public const CARD_ID = 'magneroseo-setup-platform';

	/**
	 * The service, built when first asked.
	 *
	 * @var Closure(): PlatformService
	 */
	private Closure $service;

	/**
	 * Creates the panel.
	 *
	 * @param Closure $service function (): PlatformService, called only when the panel prints or one of its operations is posted.
	 */
	public function __construct( Closure $service ) {
		$this->service = $service;
	}

	/**
	 * What the connection is now (see PlatformService::status()).
	 *
	 * @param string $screen_url The address of the admin screen that prints the card; with it the address that opens the portal asks to come back to this screen. Empty: no return is asked.
	 * @return array<string, mixed>
	 */
	public function status( string $screen_url = '' ): array {
		return ( $this->service )()->status( '' === $screen_url ? '' : self::return_url( $screen_url ) );
	}

	/**
	 * The address the portal sends the person back to: the screen, the flag, the nonce and the fragment of the card.
	 *
	 * @param string $screen_url The address of the admin screen.
	 */
	public static function return_url( string $screen_url ): string {
		return add_query_arg(
			array(
				self::RETURN_FLAG  => '1',
				self::RETURN_NONCE => wp_create_nonce( self::RETURN_ACTION ),
			),
			$screen_url
		) . '#' . self::CARD_ID;
	}

	/**
	 * Completes the connection when the person comes back from the portal: runs the one "check" of the button, and only then.
	 *
	 * It does something only when the query has the flag "1", a nonce that WordPress accepts for the return action and the pairing still waits for approval (the service answers the state
	 * "pending" only to a person who has the permission, so nobody else gets past this). Anything else returns null and changes nothing. The caller must call it before any output and redirect
	 * afterwards, so that a reload does not run it again.
	 *
	 * @param array<array-key, mixed> $query The query of the request, without the slashes WordPress added.
	 * @return array{ok: bool, code: string, message: string}|null What the check said; null when nothing was done.
	 */
	public function complete_return( array $query ): ?array {
		if ( ! self::is_return( $query ) ) {
			return null;
		}

		if ( 'pending' !== ( $this->status()['state'] ?? '' ) ) {
			return null;
		}

		return $this->run( 'check' );
	}

	/**
	 * Whether the query is a return from the portal: the flag "1" and a nonce that WordPress accepts for the return action. It reads nothing and changes nothing.
	 *
	 * @param array<array-key, mixed> $query The query of the request, without the slashes WordPress added.
	 */
	public static function is_return( array $query ): bool {
		$nonce = $query[ self::RETURN_NONCE ] ?? null;

		return '1' === ( $query[ self::RETURN_FLAG ] ?? null ) && is_string( $nonce ) && false !== wp_verify_nonce( $nonce, self::RETURN_ACTION );
	}

	/**
	 * Whether the site is connected now (a current signed grant). Only a person who has the permission of the account operations is told (the service answers no state to anybody else).
	 */
	public function connected(): bool {
		return 'connected' === ( $this->status()['state'] ?? '' );
	}

	/**
	 * Where "Connect your account" sends the browser: the portal approval page of the pairing, or null when the browser must stay on the screen.
	 *
	 * Only a connect that started a pairing ("platform_started"), or found one that still waits for approval ("platform_pairing_pending", for example from a second tab), goes on. The address is the
	 * portal_open_url of the status of the screen the form was posted from (so the portal sends the person back to it), and it is used only when it is exactly the configured portal page followed by
	 * its query. Any other answer (an error, a wait, a code that ran out) and any other address give null, and the screen shows the sentence of the answer as before.
	 *
	 * @param string $code       The code of what run() answered for the connect.
	 * @param string $screen_url The address of the admin screen the form was posted from.
	 */
	public function connect_redirect( string $code, string $screen_url ): ?string {
		if ( ! in_array( $code, array( 'platform_started', 'platform_pairing_pending' ), true ) || '' === $screen_url ) {
			return null;
		}

		$status = $this->status( $screen_url );
		$open   = $status['portal_open_url'];

		return 'pending' === $status['state'] && self::is_portal_address( $open, ( $this->service )()->portal_url() ) ? $open : null;
	}

	/**
	 * Sends the browser to the portal with a 303 and tells whether it did. The one external host that is allowed, only for this redirect, is the host of the configured portal; an address that is not
	 * the configured portal page, or that WordPress would change or replace, is not sent anywhere (false: the caller shows the screen as before). The caller ends the request after true.
	 *
	 * @param string $url An address from connect_redirect().
	 */
	public function send_to_portal( string $url ): bool {
		$portal = ( $this->service )()->portal_url();
		$host   = null === $portal ? null : wp_parse_url( $portal, PHP_URL_HOST );

		if ( ! self::is_portal_address( $url, $portal ) || ! is_string( $host ) || '' === $host ) {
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

	/**
	 * Whether an address is the configured portal page with a query of its own (the way PlatformService builds the address that opens the portal), and nothing else.
	 *
	 * @param string      $url    The address.
	 * @param string|null $portal The configured portal page; null while the connection is not set up.
	 */
	private static function is_portal_address( string $url, ?string $portal ): bool {
		return null !== $portal && '' !== $portal && str_starts_with( $url, $portal . '?pairing_id=' ) && 1 === preg_match( '/^[\x21-\x7E]+$/D', $url );
	}

	/**
	 * The trusted pricing page of the platform; null while the connection is not set up.
	 */
	public function pricing_url(): ?string {
		return ( $this->service )()->pricing_url();
	}

	/**
	 * Whether the platform is set up on this site.
	 */
	public function configured(): bool {
		return ( $this->service )()->configured();
	}

	/**
	 * Does what a posted operation asks and says what happened.
	 *
	 * @param string $operation connect, check, renew, disconnect or reset.
	 * @return array{ok: bool, code: string, message: string}
	 */
	public function run( string $operation ): array {
		$service = ( $this->service )();
		$answer  = match ( $operation ) {
			'connect' => $service->connect(),
			'check' => $service->check(),
			'renew' => $service->renew(),
			'disconnect' => $service->disconnect(),
			'reset' => $service->reset(),
			default => array(
				'status' => 'unknown',
				'code'   => 'unknown',
				'retry'  => 0,
			),
		};

		[$ok, $message] = self::message( $answer );

		return array(
			'ok'      => $ok,
			'code'    => 'platform_' . $answer['code'],
			'message' => $message,
		);
	}

	/**
	 * Prints the card.
	 *
	 * @param array<string, mixed> $status What status() gave.
	 * @param string               $action The admin-post action, also the action of the nonce.
	 */
	public function render( array $status, string $action ): void {
		$state = is_string( $status['state'] ?? null ) ? $status['state'] : 'unpaired';
		$badge = self::badge( $state );

		echo '<section class="magneroseo-card" id="' . esc_attr( self::CARD_ID ) . '"><header><h3>' . esc_html__( 'Your account', 'magnero-seo' ) . '</h3><span class="magneroseo-badge ' . esc_attr( $badge[1] ) . '">' . esc_html( $badge[0] ) . '</span></header>';

		echo '<p>' . esc_html( self::meaning( $state ) ) . '</p>';

		if ( 'unconfigured' === $state ) {
			$problem = is_string( $status['problem'] ?? null ) ? $status['problem'] : '';

			if ( '' !== $problem ) {
				/* translators: %s: short reason code for the person who runs the server */
				echo '<details class="magneroseo-note"><summary>' . esc_html__( 'Details for the administrator', 'magnero-seo' ) . '</summary>' . esc_html( sprintf( __( 'Reason code: %s', 'magnero-seo' ), $problem ) ) . '</details>';
			}

			echo '</section>';

			return;
		}

		if ( 'pending' === $state ) {
			self::render_pending( $status );
		}

		if ( in_array( $state, array( 'connected', 'expired' ), true ) ) {
			self::render_details( $status );
		}

		echo '<form class="magneroseo-platform-connection" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" autocomplete="off">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
		echo '<p class="magneroseo-actions">';

		self::render_buttons( $state );

		echo '</p></form>';

		if ( in_array( $state, array( 'connected', 'expired', 'invalid', 'pending' ), true ) ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Disconnecting here only clears what this site saved. To free the site slot, remove the site in your account.', 'magnero-seo' ) . '</p>';
		}

		echo '</section>';
	}

	/**
	 * Prints the short code and the button that opens the portal.
	 *
	 * @param array<string, mixed> $status The status.
	 */
	private static function render_pending( array $status ): void {
		$code = is_string( $status['user_code'] ?? null ) ? $status['user_code'] : '';
		$open = is_string( $status['portal_open_url'] ?? null ) ? $status['portal_open_url'] : '';
		$ends = (int) ( $status['pairing_expires_at'] ?? 0 );

		if ( '' !== $open ) {
			// The same tab: the portal sends the person back to this screen after the approval.
			echo '<p class="magneroseo-actions"><a class="button button-primary" href="' . esc_url( $open ) . '" rel="noopener noreferrer">' . esc_html__( 'Approve in your Magnero account', 'magnero-seo' ) . '</a></p>';
			echo '<p class="magneroseo-note">' . esc_html__( 'After you approve, you come back here and the connection completes by itself.', 'magnero-seo' ) . '</p>';
		}

		/* translators: %s: the short connection code, for example ABCD-2345 */
		echo '<p class="magneroseo-note">' . sprintf( esc_html__( 'If you are asked for a code: %s', 'magnero-seo' ), '<code>' . esc_html( $code ) . '</code>' ) . '</p>';

		if ( $ends > 0 ) {
			/* translators: %s: date and time the connection code stops working */
			echo '<p class="magneroseo-note">' . esc_html( sprintf( __( 'The code works until %s.', 'magnero-seo' ), (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ends ) ) ) . '</p>';
		}
	}

	/**
	 * Prints what is known of the connection to the Magnero service.
	 *
	 * @param array<string, mixed> $status The status.
	 */
	private static function render_details( array $status ): void {
		$plan   = is_string( $status['plan'] ?? null ) ? $status['plan'] : '';
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$rows   = array(
			__( 'Plan', 'magnero-seo' )  => '' === $plan ? __( 'Not confirmed', 'magnero-seo' ) : ucfirst( str_replace( array( '-', '_' ), ' ', $plan ) ),
			__( 'Sites', 'magnero-seo' ) => (int) ( $status['sites'] ?? 0 ) > 0
				? sprintf(
					/* translators: 1: number of sites connected to the account, 2: number of sites the account plan covers */
					__( '%1$d of %2$d in use', 'magnero-seo' ),
					(int) $status['used'],
					(int) $status['sites']
				)
				: __( 'Not confirmed', 'magnero-seo' ),
		);

		if ( (int) ( $status['expires_at'] ?? 0 ) > 0 ) {
			$until          = 'connected' === ( $status['state'] ?? '' ) ? __( 'Valid until', 'magnero-seo' ) : __( 'Expired', 'magnero-seo' );
			$rows[ $until ] = (string) wp_date( $format, (int) $status['expires_at'] );
		}

		if ( 'connected' === ( $status['state'] ?? '' ) && (int) ( $status['next_renew_at'] ?? 0 ) > 0 ) {
			$rows[ __( 'Next automatic renewal', 'magnero-seo' ) ] = (string) wp_date( $format, (int) $status['next_renew_at'] );
		}

		echo '<dl class="magneroseo-facts">';

		foreach ( $rows as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}

		echo '</dl>';

		if ( (int) ( $status['failures'] ?? 0 ) > 0 && 'connected' === ( $status['state'] ?? '' ) ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The last renewal did not work. It will be tried again, or you can renew now.', 'magnero-seo' ) . '</p>';
		}
	}

	/**
	 * Prints the buttons of a state.
	 *
	 * @param string $state The state.
	 */
	private static function render_buttons( string $state ): void {
		$buttons = array();

		switch ( $state ) {
			case 'pending':
				$buttons[] = array( 'platform:check', __( 'Check connection', 'magnero-seo' ), 'button button-primary', '' );
				$buttons[] = array( 'platform:disconnect', __( 'Cancel', 'magnero-seo' ), 'button button-secondary', '' );
				break;
			case 'connected':
				$buttons[] = array( 'platform:renew', __( 'Renew now', 'magnero-seo' ), 'button button-secondary', '' );
				$buttons[] = array( 'platform:disconnect', __( 'Disconnect this site', 'magnero-seo' ), 'button button-link-delete', __( 'Disconnect this site? The Google features of the Magnero service stop here. Your SEO settings and data stay.', 'magnero-seo' ) );
				break;
			case 'expired':
				$buttons[] = array( 'platform:renew', __( 'Renew now', 'magnero-seo' ), 'button button-primary', '' );
				$buttons[] = array( 'platform:connect', __( 'Connect again', 'magnero-seo' ), 'button button-secondary', '' );
				$buttons[] = array( 'platform:disconnect', __( 'Disconnect this site', 'magnero-seo' ), 'button button-link-delete', __( 'Disconnect this site? The Google features of the Magnero service stop here. Your SEO settings and data stay.', 'magnero-seo' ) );
				break;
			case 'invalid':
				$buttons[] = array( 'platform:connect', __( 'Connect again', 'magnero-seo' ), 'button button-primary', '' );
				$buttons[] = array( 'platform:disconnect', __( 'Disconnect this site', 'magnero-seo' ), 'button button-link-delete', __( 'Disconnect this site? The Google features of the Magnero service stop here. Your SEO settings and data stay.', 'magnero-seo' ) );
				break;
			case 'moved':
			case 'unreadable':
				$buttons[] = array( 'platform:reset', __( 'Reset the connection', 'magnero-seo' ), 'button button-secondary', __( 'Reset the connection? The Google features of the Magnero service stop here. Your SEO settings and data stay. You can connect again afterwards.', 'magnero-seo' ) );
				break;
			default:
				$buttons[] = array( 'platform:connect', __( 'Connect your account', 'magnero-seo' ), 'button button-primary', '' );
		}

		foreach ( $buttons as $button ) {
			echo '<button type="submit" class="' . esc_attr( $button[2] ) . '" name="magneroseo_op" value="' . esc_attr( $button[0] ) . '"' . ( '' === $button[3] ? '' : ' data-magneroseo-confirm="' . esc_attr( $button[3] ) . '"' ) . '>' . esc_html( $button[1] ) . '</button> ';
		}
	}

	/**
	 * The badge of a state.
	 *
	 * @param string $state The state.
	 * @return array{0: string, 1: string}
	 */
	private static function badge( string $state ): array {
		return match ( $state ) {
			'connected' => array( __( 'Connected', 'magnero-seo' ), 'is-success' ),
			'pending' => array( __( 'Waiting for approval', 'magnero-seo' ), 'is-warning' ),
			'pairing_expired' => array( __( 'Code expired', 'magnero-seo' ), 'is-warning' ),
			'expired' => array( __( 'Expired', 'magnero-seo' ), 'is-danger' ),
			'denied' => array( __( 'Not allowed', 'magnero-seo' ), 'is-danger' ),
			'invalid' => array( __( 'Not valid', 'magnero-seo' ), 'is-danger' ),
			'moved' => array( __( 'Another address', 'magnero-seo' ), 'is-danger' ),
			'unreadable' => array( __( 'Unreadable', 'magnero-seo' ), 'is-danger' ),
			'unconfigured' => array( __( 'Not set up', 'magnero-seo' ), 'is-neutral' ),
			default => array( __( 'Not connected', 'magnero-seo' ), 'is-neutral' ),
		};
	}

	/**
	 * The sentence of a state.
	 *
	 * @param string $state The state.
	 */
	private static function meaning( string $state ): string {
		return match ( $state ) {
			'connected' => __( 'This site is connected to your Magnero account.', 'magnero-seo' ),
			'pending' => __( 'This site waits for your approval in your Magnero account. If the connection does not complete by itself, press Check connection.', 'magnero-seo' ),
			'pairing_expired' => __( 'The code expired. Start again to get a new one.', 'magnero-seo' ),
			'expired' => __( 'The connection of this site has expired. The Google features of the Magnero service are off; everything else in the plugin keeps working.', 'magnero-seo' ),
			'denied' => __( 'Your account does not give this site access to the Magnero service. The Google features of the Magnero service are off; everything else in the plugin keeps working.', 'magnero-seo' ),
			'invalid' => __( 'The saved connection is not valid for this site. The Google features of the Magnero service are off; everything else in the plugin keeps working.', 'magnero-seo' ),
			'moved' => __( 'This site has a different address than when it was connected, so the saved connection is not used. Reset it to connect again.', 'magnero-seo' ),
			'unreadable' => __( 'The saved connection cannot be read. The Google features of the Magnero service are off; everything else in the plugin keeps working. Reset it to connect again.', 'magnero-seo' ),
			'unconfigured' => __( 'Connecting to the Magnero service is not available on this site yet. Everything else in the plugin works without it.', 'magnero-seo' ),
			default => __( 'Connect this site to your Magnero account to use the Google features of the Magnero service. Nothing is sent until you press the button; you then approve this site in your Magnero account.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence of an answer of the service.
	 *
	 * @param array{status: string, code: string, retry: int} $answer What the service answered.
	 * @return array{0: bool, 1: string}
	 */
	private static function message( array $answer ): array {
		if ( PlatformService::OK !== $answer['status'] ) {
			return array(
				false,
				match ( $answer['status'] ) {
					PlatformService::FORBIDDEN => __( 'You are not allowed to manage the account connection. Nothing was changed.', 'magnero-seo' ),
					PlatformService::NO_CONFIG => __( 'Connecting your account is not available on this site yet. Nothing was changed.', 'magnero-seo' ),
					PlatformService::NO_SITE => __( 'The address of this site cannot be used for a connection. Nothing was changed.', 'magnero-seo' ),
					PlatformService::NO_SODIUM => __( 'This server cannot do the signing the connection needs. Nothing was changed.', 'magnero-seo' ),
					PlatformService::UNREADABLE => __( 'The saved connection cannot be read. Reset it to start again. Nothing was changed.', 'magnero-seo' ),
					PlatformService::STALE => __( 'The connection was changed in another tab after this page was opened. Nothing was saved. The page now shows what is stored.', 'magnero-seo' ),
					default => __( 'The change could not be saved. Nothing was changed. Try again in a moment.', 'magnero-seo' ),
				},
			);
		}

		return match ( $answer['code'] ) {
			'started' => array( true, __( 'The connection was started. Approve this site in your Magnero account.', 'magnero-seo' ) ),
			'connected' => array( true, __( 'Connected. This site is now connected to your Magnero account.', 'magnero-seo' ) ),
			'renewed' => array( true, __( 'The connection was renewed.', 'magnero-seo' ) ),
			'pending' => array( true, __( 'Not approved yet. Approve this site in your account, then check again.', 'magnero-seo' ) ),
			'disconnected' => array( true, __( 'This site was disconnected here. To free its slot, remove the site in your account. Your SEO settings and data were not touched.', 'magnero-seo' ) ),
			'disconnected_released' => array( true, __( 'This site was disconnected and its slot in your account is free again. Your SEO settings and data were not touched.', 'magnero-seo' ) ),
			'disconnected_unreleased' => array( true, __( 'This site was disconnected here, but your account could not be reached, so its slot is still taken. Free the seat in the panel: remove the site in your account. Your SEO settings and data were not touched.', 'magnero-seo' ) ),
			'reset' => array( true, __( 'The saved connection was removed from this site. To free its slot, remove the site in your account. Your SEO settings and data were not touched.', 'magnero-seo' ) ),
			'wait' => array( false, __( 'Please wait a few seconds before checking again.', 'magnero-seo' ) ),
			'already_connected' => array( false, __( 'This site is already connected. Nothing was changed.', 'magnero-seo' ) ),
			'pairing_pending' => array( false, __( 'A connection is already waiting for approval. Check it or cancel it first. Nothing was changed.', 'magnero-seo' ) ),
			'no_pairing' => array( false, __( 'There is no connection to check. Start one first. Nothing was changed.', 'magnero-seo' ) ),
			'no_grant' => array( false, __( 'This site has no connection to renew. Connect it first. Nothing was changed.', 'magnero-seo' ) ),
			'busy' => array( false, __( 'A renewal is already running. Try again in a moment.', 'magnero-seo' ) ),
			'moved' => array( false, __( 'This site has a different address than when it was connected. Reset the connection to start again. Nothing was changed.', 'magnero-seo' ) ),
			'pairing_expired' => array( false, __( 'The code expired or was closed. Start again to get a new one.', 'magnero-seo' ) ),
			'denied' => array( false, __( 'Your account does not give this site access to the Magnero service. The Google features of the Magnero service are off; everything else in the plugin keeps working.', 'magnero-seo' ) ),
			'rate_limited' => array( false, __( 'Please wait a few minutes before trying again.', 'magnero-seo' ) ),
			'unauthenticated' => array( false, __( 'The request of this site could not be verified. Check the clock of the server and try again.', 'magnero-seo' ) ),
			'rejected' => array( false, __( 'This site was not accepted. Ask your server administrator to check the setup. Nothing was changed.', 'magnero-seo' ) ),
			'invalid_response' => array( false, __( 'The answer was not what this site expected, so it was ignored. Nothing was changed.', 'magnero-seo' ) ),
			'unavailable' => array( false, __( 'Your account could not be reached. Nothing was changed; a connection that has not expired stays on. Try again in a moment.', 'magnero-seo' ) ),
			default => array( false, __( 'Nothing was changed: the form did not say what to do.', 'magnero-seo' ) ),
		};
	}
}
