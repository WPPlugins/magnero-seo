<?php
/**
 * The "Add this site to Search Console" part of the Google card: the offer, its form target and its notice.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerSiteVerification;

/**
 * Printed by BrokerLinkPanel (the one Google card) when the connected Google account has no Search Console property for this site: one sentence, one button. It owns the form target of that button (the admin-post action
 * "magneroseo_google_site"), its nonce and its notice; the verification code it saves belongs to the technical module (the Manual setup card shows it) and is written through that owner, never here.
 *
 * Who may act. The right to manage the connections, a POST and the nonce of the operation; the body is exactly the hidden fields the form prints plus the context (the Connections screen or the setup guide). Nothing of the
 * request is read but those, and the redirect goes back to the screen the form was printed on with ONE closed result word (BrokerSiteVerification and message()). A request that is not exactly this block is refused
 * before the broker is reached.
 *
 * What the person is told, in plain words, before the button: the site's verification tag is saved as the Google verification code and printed on the home page (that switches the technical module on, which changes
 * nothing else), Google then checks the home page itself, and a page cache that hides the tag is the usual reason for a failed check. A local or development site is told that Google cannot reach it, and gets no button.
 */
final class BrokerSitePanel {

	/**
	 * The admin-post action of the button.
	 */
	public const ACTION = 'magneroseo_google_site';

	/**
	 * The query argument of the result word the redirect carries.
	 */
	public const RESULT = 'magneroseo_site_result';

	/**
	 * The two screens the block is printed on.
	 */
	private const CONTEXTS = array( BrokerConnectionPanel::CONNECTIONS, BrokerConnectionPanel::SETUP );

	/**
	 * The closed list of result words (the words of BrokerSiteVerification::add()).
	 */
	private const RESULTS = array(
		'site_added',
		'site_picked',
		'site_pending',
		'site_unreachable',
		'site_partial',
		'site_failed',
		'site_local',
		'site_code',
		'site_mismatch',
		'site_rejected',
		'forbidden',
		'not_connected',
		'needs_reconnect',
		'not_granted',
		'quota',
		'unavailable',
		'google_error',
		'auth_expired',
		'disabled',
		'malformed',
		'stale',
		'blocked',
		'invalid',
		'failed',
	);

	/**
	 * Returns whether the current user may use the block.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * Creates the panel.
	 *
	 * @param BrokerSiteVerification $site      The flow.
	 * @param Closure|null           $can       Returns whether the current user holds the connections right; manage_options when none is given.
	 * @param Closure|null           $owner     function (): ?SiteCodeOwner, the owner of the verification codes (the technical panel's, or null when the technical module has no panel on this request); called only when the form is
	 *                                          handled. None: the panel only prints (the form target is the one the Connections screen registered).
	 */
	public function __construct( private readonly BrokerSiteVerification $site, ?Closure $can = null, private readonly ?Closure $owner = null ) {
		$this->can = $can ?? static fn (): bool => current_user_can( 'manage_options' );
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The form target: the right, POST only, the nonce, the closed body, then the one call of the flow and a redirect with its result word.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the connections.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		$context = $this->context();

		if ( null === $context ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 400 ) );
		}

		$owner = null === $this->owner ? null : ( $this->owner )();

		$this->back( null === $owner ? 'blocked' : $this->site->add( $owner ), $context );
	}

	/**
	 * Prints the offer for a pending record that calls for it (BrokerSiteVerification::offered()): the plain words and the button, or, for a site Google cannot reach, the words alone. Prints nothing otherwise. Local
	 * state only; nothing is sent.
	 *
	 * @param array<string, mixed>|null $pending The pending record of the person (BrokerLinking::pending()).
	 * @param string                    $context The closed context word.
	 */
	public function render_offer( ?array $pending, string $context ): void {
		if ( true !== ( $this->can )() || ! BrokerSiteVerification::offered( $pending ) ) {
			return;
		}

		$context = in_array( $context, self::CONTEXTS, true ) ? $context : BrokerConnectionPanel::CONNECTIONS;

		echo '<div class="magneroseo-google-site" id="magneroseo-google-site">';

		if ( $this->site->local() ) {
			echo '<p><strong>' . esc_html__( 'This site is not in your Search Console yet.', 'magnero-seo' ) . '</strong> ' . esc_html__( 'Google cannot reach a local or development site, so it cannot be added from here. Do this on the live site.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		echo '<p><strong>' . esc_html__( 'This site is not in your Search Console yet.', 'magnero-seo' ) . '</strong> ' . esc_html__( 'Magnero can add and verify it for you. It saves a verification tag as the Google verification code (shown under Verification codes & tracking IDs) and prints it on your home page, which switches the Technical module on and changes nothing else. Google then checks your home page itself.', 'magnero-seo' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form" data-magneroseo-nodirty>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" /><input type="hidden" name="context" value="' . esc_attr( $context ) . '" />';
		echo '<button type="submit" class="button" id="magneroseo-google-site-add">' . esc_html__( 'Add this site to Search Console', 'magnero-seo' ) . '</button></form>';
		echo '<p class="description">' . esc_html__( 'If you use a page cache or a caching plugin, clear it first: Google must see the tag on your home page.', 'magnero-seo' ) . '</p></div>';
	}

	/**
	 * Prints the notice of the last request from the one closed word of the query string (navigation only; nothing is changed by a request that carries it).
	 */
	public function render_notice(): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		$result = self::done();

		if ( null === $result ) {
			return;
		}

		$tone = match ( $result ) {
			'site_added', 'site_picked' => 'notice-success',
			'site_pending', 'site_unreachable', 'site_partial' => 'notice-warning',
			default => 'notice-error',
		};

		echo '<div class="notice ' . esc_attr( $tone ) . ' inline"><p>' . esc_html( self::message( $result ) ) . '</p></div>';
	}

	/**
	 * The fixed sentence of a result word.
	 *
	 * @param string $result The result word.
	 */
	public static function message( string $result ): string {
		return match ( $result ) {
			'site_added' => __( 'Your site was added to Search Console and is connected. Reports start with the next refresh.', 'magnero-seo' ),
			'site_picked' => __( 'Your site was added to Search Console. Choose the new property below and save.', 'magnero-seo' ),
			'site_pending' => __( 'Google could not see the verification tag on your home page yet. If you use a page cache or a caching plugin, clear it, then press the button again.', 'magnero-seo' ),
			'site_unreachable' => __( 'Google could not reach your home page. Check that the site is public and online, then press the button again.', 'magnero-seo' ),
			'site_partial' => __( 'Your site is verified, but it could not be added to Search Console yet. Press the button again.', 'magnero-seo' ),
			'site_failed' => __( 'Google did not accept the verification. Try again in a moment, or verify the site in Search Console yourself.', 'magnero-seo' ),
			'site_local' => __( 'Google cannot reach a local or development site, so it cannot verify it. Do this on the live site.', 'magnero-seo' ),
			'site_code' => __( 'A different Google verification code is already saved for this site. It may belong to another verification, so it was not replaced. Remove it under Verification codes & tracking IDs if you want to verify with this Google account.', 'magnero-seo' ),
			'site_mismatch' => __( 'The address of this site is not the one saved at your Magnero account. Check the site address in your account, then try again.', 'magnero-seo' ),
			'site_rejected' => __( 'Google does not accept this site address.', 'magnero-seo' ),
			'not_granted' => __( 'Google access to verify sites was not granted. Connect your Google account again and allow it.', 'magnero-seo' ),
			'blocked' => __( 'The verification code could not be saved here. Open Verification codes & tracking IDs and check that the settings can be used, then try again.', 'magnero-seo' ),
			'stale' => __( 'The settings changed while this was running. Reload the page and try again.', 'magnero-seo' ),
			default => BrokerLinkPanel::message( $result, 'site' ),
		};
	}

	/**
	 * The result word of the query string, or null (navigation only; the value is compared with the closed list).
	 */
	private static function done(): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice changes nothing, and the value is compared with a closed list.
		$result = isset( $_GET[ self::RESULT ] ) && is_string( $_GET[ self::RESULT ] ) ? sanitize_key( wp_unslash( $_GET[ self::RESULT ] ) ) : '';

		return in_array( $result, self::RESULTS, true ) ? $result : null;
	}

	/**
	 * The context of the posted form when the body is exactly what the form sends, else null: only the fields of the form, every value a plain text, the context one of two words. Read after the nonce was verified.
	 */
	private function context(): ?string {
		$allowed = array( 'action', '_wpnonce', '_wp_http_referer', 'context' );

		// The nonce handle() accepted is verified again at the read: nothing is read without it.
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::ACTION ) ) {
			return null;
		}

		$posted = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );

		if ( ! is_array( $posted ) ) {
			return null;
		}

		foreach ( $posted as $name => $value ) {
			if ( ! is_string( $name ) || ! in_array( $name, $allowed, true ) || ! is_string( $value ) ) {
				return null;
			}
		}

		$context = $posted['context'] ?? BrokerConnectionPanel::CONNECTIONS;

		return in_array( $context, self::CONTEXTS, true ) ? $context : null;
	}

	/**
	 * Sends the browser back to the screen the form was printed on with the result word, and ends the request.
	 *
	 * @param string $result  The result word (anything outside the closed list is "failed").
	 * @param string $context The closed context word.
	 */
	private function back( string $result, string $context ): never {
		$word = in_array( $result, self::RESULTS, true ) ? $result : 'failed';

		wp_safe_redirect( add_query_arg( array( self::RESULT => $word ), BrokerLinkPanel::screen_url( $context ) ) . '#magneroseo-google-link' );
		exit;
	}
}
