<?php
/**
 * The compact panel of the report source: direct connection, connected account or verification codes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Admin\Setup\GoogleStep;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerManagement;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerProvider;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerStore;

/**
 * One card of the Connections screen (printed by ConnectionsPanel, once) over the facade's BrokerManagement: the choice of the report source (direct, connected account or verification codes: the third is no source of Google data, it only says that the codes are entered by hand, and nothing is requested from Google under it), the saved state, the link to the portal, an explicit Sync, a confirmed Re-pair and a
 * confirmed local Reset. Showing the card reads the saved local state and nothing else (BrokerManagement::snapshot()): no request, token, queue, write or repair, and no form submits by itself.
 *
 * Every change is a POST to one action ("magneroseo_broker") that names one operation (backend, sync, repair, reset) with its own nonce and the connections right (the closure the bootstrap gives, never the reports right). The body is
 * closed: only the fields of that operation (and the fixed ones WordPress adds: action, nonce, the unread name of the submit button), each exactly shaped, and anything else (an unknown field, an array, a malformed or out of range value) is refused with nothing changed; nothing is clamped. The expected epoch (16 lowercase
 * hexadecimal characters, or empty for "no row yet") and the expected revision (a plain whole number, at most BrokerStore::MAX_REVISION) are the ones the page was drawn from. Re-pair and Reset need the confirmation box. The answer is one of
 * the fixed words of BrokerManagement, shown as a fixed sentence after a redirect to this screen; no message, identity or value of the broker travels in the address, and no return address is read from the request.
 *
 * The connected account is made in the plugin itself (BrokerLinkPanel, when the composition gives one): "Connect Google account" sends the person through the broker's own sign-in and Google's consent screen and back, "Complete
 * connection" and the property pickers finish it here, and Disconnect removes it. The old link to a portal page (/platform/google/sites/{installation}) is gone: that page was never ported and answered 404. With the link panel the
 * card shows "Connected account" first, and the three report sources (direct, connected account, verification codes) are a choice under "Advanced"; a saved direct or codes choice is honoured and opens that part. Without the link
 * panel the card is what it was before, minus the dead link.
 *
 * What the card says is the LAST SAVED synchronization: the property labels and the state of each mapping, never a connected time or a freshness time (the saved time is the last change of the snapshot).
 */
final class BrokerConnectionPanel {

	/**
	 * The admin-post action of every change.
	 */
	public const ACTION = 'magneroseo_broker';

	/**
	 * The prefix of the nonce action of an operation.
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The mode: the direct connection (also when nothing is saved).
	 */
	public const DIRECT = 'direct';

	/**
	 * The mode: the connected account (the central broker).
	 */
	public const CENTRAL = 'central';

	/**
	 * The mode: no report source, the verification codes are entered by hand (neither direct nor central: no Google account is used).
	 */
	public const CODES = 'codes';

	/**
	 * The mode: what is saved cannot be read; neither backend is offered.
	 */
	public const UNREADABLE = 'unreadable';

	/**
	 * The context: the Connections screen (the default).
	 */
	public const CONNECTIONS = 'connections';

	/**
	 * The context: the Google step of the setup wizard.
	 */
	public const SETUP = 'setup';

	private const CONTEXTS = array( self::CONNECTIONS, self::SETUP );

	private const OPERATIONS = array( 'backend', 'sync', 'repair', 'reset' );

	private const DONE_OP = self::ACTION . '_op';

	private const DONE_RESULT = self::ACTION . '_result';

	private const RESULTS = array( 'ok', 'unchanged', 'forbidden', 'blocked', 'stale', 'not_connected', 'invalid', 'malformed', 'failed', 'quota', 'unavailable', 'busy', 'auth_expired', 'permission', 'pin_mismatch', 'already_pinned', 'not_pinned' );

	/**
	 * Returns whether the current user may use the card.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * Creates the panel.
	 *
	 * @param BrokerManagement     $management The facade's broker management (the one every change goes through).
	 * @param Closure|null         $can        Returns whether the current user holds the connections right; manage_options when none is given.
	 * @param BrokerLinkPanel|null $link       The one-click connection of a Google account (its form target, return handler and block); none keeps the card without it.
	 */
	public function __construct( private readonly BrokerManagement $management, ?Closure $can = null, private readonly ?BrokerLinkPanel $link = null ) {
		$this->can = $can ?? static fn (): bool => current_user_can( 'manage_options' );
	}

	/**
	 * Hooks the form targets (the report source card's and, when there is one, the connection's).
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		$this->link?->register();
	}

	/**
	 * Whether no report source was ever saved on this site (the direct default of a missing row): the first run, where "Connected account" is offered first and no direct form is shown unless it is chosen under "Advanced".
	 *
	 * @param array<string, mixed>|null $snapshot The snapshot.
	 */
	public static function is_default( ?array $snapshot ): bool {
		return null !== $snapshot && BrokerStore::DEFAULT === ( $snapshot['status'] ?? null ) && BrokerStore::DIRECT === ( $snapshot['backend'] ?? null );
	}

	/**
	 * Whether the primary "Connected account" block is the first thing the card shows: the connected account is the saved choice, or nothing was ever saved (a first run), and the connection panel exists.
	 *
	 * @param array<string, mixed>|null $snapshot The snapshot.
	 */
	public function primary( ?array $snapshot ): bool {
		return null !== $this->link && ( self::CENTRAL === self::mode( $snapshot ) || self::is_default( $snapshot ) );
	}


	/**
	 * The saved local state for the card (BrokerManagement::snapshot()); null without the right or when it cannot be read.
	 *
	 * @return array<string, mixed>|null
	 */
	public function snapshot(): ?array {
		return true === ( $this->can )() ? $this->management->snapshot() : null;
	}

	/**
	 * The mode of a snapshot: direct (also for no saved choice), central, or unreadable for a snapshot that is missing or whose saved state is damaged, newer or cannot be read. Only direct lets the direct cards show.
	 *
	 * @param array<string, mixed>|null $snapshot The snapshot.
	 */
	public static function mode( ?array $snapshot ): string {
		if ( null === $snapshot || ! in_array( $snapshot['status'] ?? null, array( BrokerStore::DEFAULT, BrokerStore::PRESENT ), true ) ) {
			return self::UNREADABLE;
		}

		return match ( $snapshot['backend'] ?? null ) {
			BrokerStore::DIRECT => self::DIRECT,
			BrokerStore::CENTRAL => self::CENTRAL,
			BrokerStore::CODES => self::CODES,
			default => self::UNREADABLE,
		};
	}

	/**
	 * Prints the card. Nothing is printed without the right.
	 *
	 * @param array<string, mixed>|null $snapshot The snapshot of this request (snapshot()).
	 * @param string                    $context  Where the card is printed: "connections" (the Connections screen, the default) or "setup" (the Google step of the wizard); anything else is "connections". It is a closed word that the forms carry so the person comes back to the same place; it selects no address from the request.
	 * @param string|null               $reveals  The element id of the part of the wizard that the choice of verification codes opens (aria-controls); used only in the context "setup", none for no such part.
	 * @param bool                      $revealed Whether that part is printed open (aria-expanded of the choice).
	 */
	public function render( ?array $snapshot, string $context = self::CONNECTIONS, ?string $reveals = null, bool $revealed = false ): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		$context   = in_array( $context, self::CONTEXTS, true ) ? $context : self::CONNECTIONS;
		$mode      = self::mode( $snapshot );
		$pin       = is_array( $snapshot['pin'] ?? null ) ? $snapshot['pin'] : null;
		$primary   = null !== $snapshot && self::UNREADABLE !== $mode && $this->primary( $snapshot );
		$installed = true === ( $snapshot['installation'] ?? false );
		$busy      = true === $this->link?->busy();
		$badge     = $primary && $installed && ! $busy ? BrokerLinkPanel::badge( $pin ) : null;

		// The card is the one of the other providers (the icon tile and the state in one row, the name, then what it does): one card, one decision at a time.
		echo '<article class="magneroseo-card magneroseo-module-card magneroseo-connection-card magneroseo-module-google" id="magneroseo-connections-broker" data-magneroseo-state="on"><header class="magneroseo-module-top"><span class="magneroseo-module-icon" aria-hidden="true"></span>';

		if ( null !== $badge ) {
			echo '<span class="magneroseo-badge ' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span>';
		}

		echo '</header><h3>' . esc_html__( 'Google Search Console & Analytics', 'magnero-seo' ) . '</h3>';

		$this->render_notice();

		if ( null === $snapshot || self::UNREADABLE === $mode ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( 'blocked', '' ) ) . '</p></article>';

			return;
		}

		$linked = null !== $pin && true === ( $pin['local'] ?? false );

		if ( $primary ) {
			// One block with one decision per state (a first run, or the saved choice): not connected, returned from Google (the one step that chooses the properties and saves), connected, or reconnect. The other ways to connect
			// (the choice of the report source, Re-pair, Reset) are one small control under it, never beside a step that is half done.
			$this->link?->render( $pin, $installed, $context, fn () => $this->render_refresh( $snapshot, $context ) );

			if ( ! $installed || ! $busy ) {
				echo '<details class="magneroseo-google-more magneroseo-source-advanced"' . ( $revealed ? ' open' : '' ) . '><summary>' . esc_html( BrokerLinkPanel::is_linked( $pin ) ? __( 'Advanced', 'magnero-seo' ) : __( 'Other ways to connect', 'magnero-seo' ) ) . '</summary>';

				if ( null !== $pin && ! $linked ) {
					echo '<p class="magneroseo-note">' . esc_html__( 'The saved link belongs to another site address or key, so it is not used. Re-pair to link this site.', 'magnero-seo' ) . '</p>';
				}

				$this->render_source( $snapshot, $context, $mode, $reveals, $revealed );
				$this->render_pin_forms( $snapshot, $pin, $context );
				echo '</details>';
			}

			echo '</article>';

			return;
		}

		if ( $this->link instanceof BrokerLinkPanel ) {
			// A saved direct or codes choice is honoured: the choice is printed, open, under "Advanced".
			echo '<details class="magneroseo-details magneroseo-source-advanced" open><summary>' . esc_html__( 'Advanced', 'magnero-seo' ) . '</summary>';
			$this->render_source( $snapshot, $context, $mode, $reveals, $revealed );
			echo '</details>';
		} else {
			$this->render_source( $snapshot, $context, $mode, $reveals, $revealed );
		}

		if ( self::DIRECT === $mode || self::CODES === $mode ) {
			echo '</article>';

			return;
		}

		// The connected account without the one-click connection (no link panel): the saved state as it was, with its synchronization.
		echo '<p><span class="magneroseo-badge ' . esc_attr( $linked ? 'is-success' : 'is-neutral' ) . '">' . esc_html( $linked ? __( 'Linked', 'magnero-seo' ) : __( 'Not linked yet', 'magnero-seo' ) ) . '</span></p>';

		if ( null !== $pin && ! $linked ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The saved link belongs to another site address or key, so it is not used. Re-pair to link this site.', 'magnero-seo' ) . '</p>';
		}

		if ( $linked ) {
			$this->render_mappings( is_array( $pin['mappings'] ?? null ) ? $pin['mappings'] : array() );
		}

		if ( true === ( $snapshot['installation'] ?? false ) ) {
			$this->render_sync( $snapshot, $context, 'button button-primary', __( 'Sync', 'magnero-seo' ) );
		} else {
			echo '<p class="magneroseo-note">' . esc_html( self::message( 'not_connected', '' ) ) . '</p>';
		}

		// Re-pair (only with a saved link) and Reset stay out of the normal flow (connection, Sync): two separate forms, never nested, each with its own nonce, confirmation and expected epoch and revision.
		if ( null !== $pin ) {
			echo '<details class="magneroseo-details magneroseo-source-advanced"><summary>' . esc_html__( 'Advanced', 'magnero-seo' ) . '</summary>';
			$this->render_pin_forms( $snapshot, $pin, $context );
			echo '</details>';
		}

		echo '</article>';
	}

	/**
	 * The small "Refresh now" control of a connected card: the synchronization form of the card (the same operation, nonce, epoch and revision as the Sync button of the card without the one-click connection), drawn as a link.
	 *
	 * @param array<string, mixed> $snapshot The snapshot of this request.
	 * @param string               $context  The closed context word.
	 */
	private function render_refresh( array $snapshot, string $context ): void {
		if ( true === ( $snapshot['installation'] ?? false ) ) {
			$this->render_sync( $snapshot, $context, 'magneroseo-link-button', __( 'Refresh now', 'magnero-seo' ) );
		}
	}

	/**
	 * The synchronization form: the hidden fields of the operation "sync" and its one button.
	 *
	 * @param array<string, mixed> $snapshot The snapshot of this request.
	 * @param string               $context  The closed context word.
	 * @param string               $style    The class of the button.
	 * @param string               $label    The words of the button.
	 */
	private function render_sync( array $snapshot, string $context, string $style, string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form" data-magneroseo-nodirty>';
		$this->hidden( 'sync', $snapshot, $context );
		echo '<button type="submit" class="' . esc_attr( $style ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * The choice of the report source: one form, each choice on its own line and the button under all of them, never glued to the last choice. The third choice, "Verification codes", names the part of the page it opens
	 * (the wizard prints it): with the script the radio shows and hides that part at once, without it the page shows the part for the saved choice only.
	 *
	 * @param array<string, mixed> $snapshot The snapshot of this request.
	 * @param string               $context  The closed context word.
	 * @param string               $mode     The mode of the snapshot.
	 * @param string|null          $reveals  The element id of the part the codes choice opens.
	 * @param bool                 $revealed Whether that part is open now.
	 */
	private function render_source( array $snapshot, string $context, string $mode, ?string $reveals, bool $revealed ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-source-form">';
		$this->hidden( 'backend', $snapshot, $context );
		echo '<fieldset class="magneroseo-source-choices"><legend class="screen-reader-text">' . esc_html__( 'Report source', 'magnero-seo' ) . '</legend>';
		self::choice( 'direct', self::DIRECT === $mode, __( 'Direct connection', 'magnero-seo' ) );
		self::choice( 'central', self::CENTRAL === $mode, __( 'Connected account', 'magnero-seo' ) );
		self::choice( 'codes', self::CODES === $mode, __( 'Verification codes', 'magnero-seo' ), self::SETUP === $context ? $reveals : null, $revealed );
		echo '</fieldset><p class="magneroseo-actions">';
		submit_button( __( 'Save', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-broker-backend-save' ) );
		echo '</p></form>';

		// Outside the wizard the codes are entered in the manual setup card of the same screen: the choice only says so.
		if ( self::CODES === $mode && self::CONNECTIONS === $context ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Verification codes and the GA4 measurement ID are entered in the manual setup card.', 'magnero-seo' ) . '</p>';
		}
	}

	/**
	 * The two forms that stay out of the normal flow: Re-pair (only with the local installation) and Reset (the local forget of the saved link). Nothing is printed without a saved pin.
	 *
	 * @param array<string, mixed>      $snapshot The snapshot of this request.
	 * @param array<string, mixed>|null $pin      The saved pin.
	 * @param string                    $context  The closed context word.
	 */
	private function render_pin_forms( array $snapshot, ?array $pin, string $context ): void {
		if ( null === $pin ) {
			return;
		}

		if ( true === ( $snapshot['installation'] ?? false ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'repair', $snapshot, $context );
			echo '<p><label><input type="checkbox" name="confirm" value="1" /> ' . esc_html__( 'Accept the account and site the platform reports now.', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Re-pair', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-broker-repair-save' ) );
			echo '</p></form>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'reset', $snapshot, $context );
		echo '<p><label><input type="checkbox" name="confirm" value="1" /> ' . esc_html__( 'Forget the saved link on this site. This does not revoke Google access.', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Reset', 'magnero-seo' ), 'secondary magneroseo-button-danger', 'submit', false, array( 'id' => 'magneroseo-broker-reset-save' ) );
		echo '</p></form>';
	}

	/**
	 * One choice of the report source: its radio on a line of its own. The choice that opens a part of the page carries the id of that part (aria-controls) and whether it is open now (aria-expanded), and a data word the
	 * script of the wizard reads to show or hide that part when the radio changes.
	 *
	 * @param string      $value    The word of the choice (the posted backend).
	 * @param bool        $checked  Whether it is the saved choice.
	 * @param string      $label    What the person reads.
	 * @param string|null $reveals  The element id of the part the choice opens, none for a plain choice.
	 * @param bool        $revealed Whether that part is open now.
	 */
	private static function choice( string $value, bool $checked, string $label, ?string $reveals = null, bool $revealed = false ): void {
		$part = null === $reveals ? '' : ' aria-controls="' . esc_attr( $reveals ) . '" aria-expanded="' . ( $revealed ? 'true' : 'false' ) . '" data-magneroseo-reveals="' . esc_attr( $reveals ) . '"';

		$checked_attr = $checked ? ' checked="checked"' : '';

		echo wp_kses( '<p class="magneroseo-source-choice"><label><input type="radio" name="backend" value="' . esc_attr( $value ) . '"' . $checked_attr . $part . ' /> ' . esc_html( $label ) . '</label></p>', Kses::admin() );
	}

	/**
	 * The form target: POST only, the right, the operation, its nonce, the closed body, the confirmation of the operations that need one, then the one call of BrokerManagement and a fixed redirect.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the connections.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// The raw value must already BE the fixed word (a strict comparison; an array or any other shape never matches); only then does the sanitizer see it, and it sees nothing else. A sanitizer can run callbacks, so it never runs before the right was checked above.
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

		if ( ( 'repair' === $operation || 'reset' === $operation ) && '1' !== ( $body['confirm'] ?? '' ) ) {
			$this->back( $operation, 'invalid', $body['context'] );
		}

		$outcome = match ( $operation ) {
			'backend' => $this->management->select_backend( (string) $body['backend'], $body['epoch'], (int) $body['revision'] ),
			'sync' => $this->management->sync( $body['epoch'], (int) $body['revision'] ),
			'repair' => $this->management->replace_pin( $body['epoch'], (int) $body['revision'] ),
			default => $this->management->reset_pin( $body['epoch'], (int) $body['revision'] ),
		};

		$this->back( $operation, $outcome['result'], $body['context'] );
	}

	/**
	 * The posted body of an operation when it is exactly what the card sends, else null: only the fields of that operation, every value a plain text, the epoch 16 lowercase hexadecimal characters or empty, the revision a whole
	 * number without sign, space or leading zero and at most BrokerStore::MAX_REVISION, the backend one of the two words, the confirmation "1". Nothing is trimmed, cast or clamped. Read after the nonce was verified.
	 *
	 * @param string $operation The operation.
	 * @return array{epoch: string|null, revision: string, context: string, backend?: string, confirm?: string}|null
	 */
	private function strict_body( string $operation ): ?array {
		// "submit" is the name of the button that WordPress' submit_button() prints; it carries no meaning and is never read.
		$allowed = array( 'action', 'operation', '_wpnonce', '_wp_http_referer', 'submit', 'epoch', 'revision', 'context' );

		if ( 'backend' === $operation ) {
			$allowed[] = 'backend';
		}

		if ( 'repair' === $operation || 'reset' === $operation ) {
			$allowed[] = 'confirm';
		}

		// The nonce handle() accepted is verified again at the read: nothing is read without it.
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $operation ) ) {
			return null;
		}

		// Values stay exactly as posted (strval only turns scalars into text): the exact judgement below is the validation, a sanitizer would first turn " sync" into "sync".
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

		$epoch    = $posted['epoch'] ?? null;
		$revision = $posted['revision'] ?? null;

		$valid = is_string( $epoch ) && ( '' === $epoch || 1 === preg_match( '/^[0-9a-f]{16}$/D', $epoch ) )
			&& is_string( $revision ) && 1 === preg_match( '/^(?:0|[1-9][0-9]{0,9})$/D', $revision ) && (int) $revision <= BrokerStore::MAX_REVISION;

		if ( ! $valid || ! is_string( $epoch ) || ! is_string( $revision ) ) {
			return null;
		}

		// The context is one of two closed words; a form of an older page that carries none is the Connections screen. Anything else is refused.
		$context = $posted['context'] ?? self::CONNECTIONS;

		// Every posted value was proven to be a string above, and the default is a string: only the closed set is left to check.
		if ( ! in_array( $context, self::CONTEXTS, true ) ) {
			return null;
		}

		$body = array(
			'epoch'    => '' === $epoch ? null : $epoch,
			'revision' => $revision,
			'context'  => $context,
		);

		if ( 'backend' === $operation ) {
			$backend = $posted['backend'] ?? null;

			if ( BrokerStore::DIRECT !== $backend && BrokerStore::CENTRAL !== $backend && BrokerStore::CODES !== $backend ) {
				return null;
			}

			$body['backend'] = $backend;
		}

		if ( isset( $posted['confirm'] ) ) {
			if ( '1' !== $posted['confirm'] ) {
				return null;
			}

			$body['confirm'] = '1';
		}

		return $body;
	}

	/**
	 * Sends the browser back to the screen the form was printed on (the Connections screen, or the Google step of the wizard for the closed context "setup") with the closed words of the operation and its result, and ends the request. Both
	 * addresses are the server's own fixed admin routes; no address is read from the request and nothing else travels in them.
	 *
	 * @param string $operation The operation.
	 * @param string $result    The result word (anything outside the closed list is "failed").
	 * @param string $context   The closed context word (connections or setup).
	 */
	private function back( string $operation, string $result, string $context = self::CONNECTIONS ): never {
		$word = in_array( $result, self::RESULTS, true ) ? $result : 'failed';
		$args = array(
			self::DONE_OP     => $operation,
			self::DONE_RESULT => $word,
		);

		if ( self::SETUP === $context ) {
			wp_safe_redirect( add_query_arg( $args, GoogleStep::step_url() ) . '#magneroseo-connections-broker' );
			exit;
		}

		wp_safe_redirect( add_query_arg( array( 'page' => AdminNavigation::SLUG_PREFIX . 'connections' ) + $args, admin_url( 'admin.php' ) ) . '#magneroseo-connections-broker' );
		exit;
	}

	/**
	 * Prints the notice of the last change from the two closed words of the query string (navigation only; nothing is changed by a request that carries them).
	 */
	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice changes nothing, and both values are compared with closed lists.
		$operation = isset( $_GET[ self::DONE_OP ] ) && is_string( $_GET[ self::DONE_OP ] ) ? sanitize_key( wp_unslash( $_GET[ self::DONE_OP ] ) ) : '';
		$result    = isset( $_GET[ self::DONE_RESULT ] ) && is_string( $_GET[ self::DONE_RESULT ] ) ? sanitize_key( wp_unslash( $_GET[ self::DONE_RESULT ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $operation, self::OPERATIONS, true ) || ! in_array( $result, self::RESULTS, true ) ) {
			return;
		}

		$good = in_array( $result, array( 'ok', 'unchanged' ), true );

		echo '<div class="notice ' . ( $good ? 'notice-success' : 'notice-error' ) . ' inline"><p>' . esc_html( self::message( $result, $operation ) ) . '</p></div>';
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
				'backend' => __( 'The report source was saved.', 'magnero-seo' ),
				'sync' => __( 'The saved state was updated from your Magnero account.', 'magnero-seo' ),
				'repair' => __( 'This site was linked again.', 'magnero-seo' ),
				default => __( 'The saved link was forgotten on this site.', 'magnero-seo' ),
			},
			'unchanged' => __( 'Nothing needed to change.', 'magnero-seo' ),
			'forbidden' => __( 'You are not allowed to do that.', 'magnero-seo' ),
			// A conflicting write or a read-back that could not be confirmed may already have happened: these sentences never say that nothing was saved or changed.
			'stale' => __( 'The saved settings changed while this request ran, so the result is not certain. Reload the page and check before you try again.', 'magnero-seo' ),
			'blocked' => __( 'The saved connection settings could not be read or used. Reload the page and check the plugin version before you try again.', 'magnero-seo' ),
			'invalid' => __( 'The request could not be completed. Nothing was changed.', 'magnero-seo' ),
			'not_connected' => __( 'This site is not connected to your Magnero account yet.', 'magnero-seo' ),
			'pin_mismatch' => __( 'Your Magnero account now reports a different account or site than the one saved here. Use Re-pair to accept it.', 'magnero-seo' ),
			'already_pinned', 'not_pinned' => __( 'The saved link was not in the expected state. Reload the page and try again.', 'magnero-seo' ),
			'malformed' => __( 'The answer could not be read, so nothing was used from it.', 'magnero-seo' ),
			'quota', 'unavailable', 'busy' => __( 'Your Magnero account could not be reached or is busy. Try again later.', 'magnero-seo' ),
			'auth_expired', 'permission' => __( 'Your Magnero account did not accept this request for this site. Check the settings in your account.', 'magnero-seo' ),
			default => __( 'The result could not be confirmed. Reload the page and check before you try again.', 'magnero-seo' ),
		};
	}

	/**
	 * The properties of the last saved synchronization, as the saved state states them (no time, no identity).
	 *
	 * @param array<array-key, mixed> $mappings The mappings of the saved snapshot.
	 */
	private function render_mappings( array $mappings ): void {
		if ( array() === $mappings ) {
			echo '<p>' . esc_html__( 'No Google property is saved yet.', 'magnero-seo' ) . '</p>';

			return;
		}

		echo '<dl class="magneroseo-facts">';

		foreach ( $mappings as $mapping ) {
			if ( ! is_array( $mapping ) || ! is_string( $mapping['provider'] ?? null ) || ! is_string( $mapping['state'] ?? null ) ) {
				continue;
			}

			$label = match ( $mapping['provider'] ) {
				BrokerProvider::GSC => __( 'Google Search Console', 'magnero-seo' ),
				BrokerProvider::GA4 => __( 'Google Analytics 4', 'magnero-seo' ),
				default => '',
			};

			if ( '' === $label ) {
				continue;
			}

			$name  = is_string( $mapping['property_label'] ?? null ) && '' !== $mapping['property_label'] ? $mapping['property_label'] : ( is_string( $mapping['property_id'] ?? null ) ? $mapping['property_id'] : '' );
			$state = match ( $mapping['state'] ) {
				'usable' => array( 'is-success', __( 'Connected', 'magnero-seo' ) ),
				'not_connected' => array( 'is-neutral', __( 'Not connected', 'magnero-seo' ) ),
				default => array( 'is-warning', __( 'Connect again', 'magnero-seo' ) ),
			};

			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $name ) . ' <span class="magneroseo-badge ' . esc_attr( $state[0] ) . '">' . esc_html( $state[1] ) . '</span></dd>';
		}

		echo '</dl>';
	}

	/**
	 * The hidden fields every form of the card carries: the action, the operation, its nonce and the epoch and revision the page was drawn from.
	 *
	 * @param string               $operation The operation.
	 * @param array<string, mixed> $snapshot  The snapshot the page was drawn from.
	 * @param string               $context   The closed context word (connections or setup).
	 */
	private function hidden( string $operation, array $snapshot, string $context ): void {
		$epoch    = is_string( $snapshot['epoch'] ?? null ) ? $snapshot['epoch'] : '';
		$revision = is_int( $snapshot['revision'] ?? null ) ? $snapshot['revision'] : 0;

		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $operation ) ) . '" />';
		echo '<input type="hidden" name="epoch" value="' . esc_attr( $epoch ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '" />';
		echo '<input type="hidden" name="context" value="' . esc_attr( $context ) . '" />';
	}

	/**
	 * The selection of the saved report source right now, from the row itself (the guard of the direct screens): the mode (direct, central or unreadable) with the epoch and the revision. Local only: no request, token, queue or write. A
	 * missing right or a state that cannot be read is "unreadable", so a direct operation is never allowed on its strength.
	 *
	 * @return array{mode: string, epoch: string|null, revision: int}
	 */
	public function selection(): array {
		$snapshot = $this->snapshot();

		return array(
			'mode'     => self::mode( $snapshot ),
			'epoch'    => null === $snapshot || ! is_string( $snapshot['epoch'] ?? null ) ? null : $snapshot['epoch'],
			'revision' => null === $snapshot || ! is_int( $snapshot['revision'] ?? null ) ? 0 : $snapshot['revision'],
		);
	}

	/**
	 * Whether the saved report source is still exactly the DIRECT selection that was captured: the same epoch and revision, read again from the row, and still direct. After a direct effect this says whether the effect may be shown as the
	 * outcome of the direct backend; the check and the effect are two steps, not one atomic action.
	 *
	 * @param array{mode: string, epoch: string|null, revision: int} $before The selection captured before the effect.
	 */
	public function held( array $before ): bool {
		$now = $this->selection();

		return self::DIRECT === $before['mode'] && self::DIRECT === $now['mode'] && $now['epoch'] === $before['epoch'] && $now['revision'] === $before['revision'];
	}
}
