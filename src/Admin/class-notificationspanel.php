<?php
/**
 * The notifications section of the Connections screen: the stored settings, the recipients, the Slack webhook, the facts, the outbox and the history.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Notifications\Channel;
use MagneroSEO\Domain\Notifications\Frequency;
use MagneroSEO\Domain\Notifications\Result;
use MagneroSEO\Domain\Notifications\Settings;
use MagneroSEO\Domain\Notifications\Topic;
use MagneroSEO\Infrastructure\WordPress\Notifications\Management;

/**
 * The content of the notifications section. It prints content only; the Connections screen calls render(), and showing the section reads the stored settings, the stored outbox and history and the stored facts of
 * the three topics (the last site audit, the sitemap choices and the stored 404 URLs) and nothing else: no message is made, planned or sent, no request is made and nothing is written. The one thing a screen view
 * builds is a preview that a person asked for with a link of this screen, and a preview sends nothing and plans nothing.
 *
 * Every change is a POST to one action that names its operation, with its own nonce and the connections permission (administrators only, whatever the role policy delegates: the section holds the addresses of other
 * people and a credential). A form carries the revision of the document it was built from (the settings, the outbox or the history, read fresh for the very page that prints it), and the service refuses a change over
 * another one by compare and swap. The Slack webhook is typed in a password field, goes to the credential store and is never put into a page, a field, a notice or a link; the addresses of the recipients are shown with
 * most of the address hidden. An address is added only with the tick that says the person behind it agreed to receive these messages.
 *
 * Everything is off until it is switched on, and switching the module, the email channel or the Slack channel on sends nothing by itself: a message needs a recipient that was confirmed (or a stored webhook), a delivery
 * that was planned for it and a run that checks everything again at the moment of sending. What the section says is what is STORED: "on" is a saved choice, never a statement that a message was delivered, and a
 * fact that is not known is shown as not known, never as zero.
 *
 * Layout (the original design). The notifications are a provider card of the Connections grid (ConnectionsPanel::provider_card()) with two drawers that follow it: "Notifications" (the switches, the recipients, Slack and the facts)
 * and "Outbox and history" (the outbox, the history, their controls and the preview). Both are cards in the flow of the page without the script.
 */
final class NotificationsPanel {

	/**
	 * The admin-post action of every change.
	 */
	public const ACTION = ConnectionsPanel::ACTION . '_notifications';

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
	private const OPERATIONS = array( 'settings', 'recipient_add', 'recipient_remove', 'slack_choices', 'slack_save', 'slack_remove', 'slack_discard', 'preview', 'schedule', 'process', 'cancel', 'cancel_all', 'lift', 'clear_history' );

	/**
	 * The query words of the notice after a change (what was done, the refusal, its detail word) and of the preview a link of the screen asks to see.
	 */
	private const DONE    = self::ACTION . '_done';
	private const ERROR   = self::ACTION . '_error';
	private const DETAIL  = self::ACTION . '_detail';
	private const PREVIEW = self::ACTION . '_preview';

	/**
	 * The query word that names the layer a change was made in, so that the redirect returns to it with its notice there: "settings" (the drawer with the switches, the recipients, Slack and the facts) or "outbox" (the drawer
	 * with the outbox, the history and the preview). A closed list, read as one word; anything else is ignored. Navigation only.
	 */
	private const LAYER = self::ACTION . '_layer';

	/**
	 * The element ids of the two layers.
	 */
	private const LAYER_SETTINGS = 'magneroseo-notifications';
	private const LAYER_OUTBOX   = 'magneroseo-notifications-outbox';

	/**
	 * The operations made in the outbox drawer; every other operation is made in the settings drawer.
	 */
	private const OUTBOX_OPERATIONS = array( 'preview', 'schedule', 'process', 'cancel', 'cancel_all', 'clear_history' );

	/**
	 * Returns whether the current user may manage the notifications.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * The posted form, unslashed and cleaned as text; filled by handle() once the nonce of the operation is verified.
	 *
	 * @var array<array-key, mixed>
	 */
	private array $post = array();

	/**
	 * Creates the panel.
	 *
	 * @param Management   $management The service that makes every change and every read (the very object the tools use).
	 * @param Closure|null $can        Returns whether the current user may manage the notifications (the connections permission); manage_options when none is given.
	 * @param string       $slug        The slug of the screen the section lives on.
	 */
	public function __construct(
		private readonly Management $management,
		?Closure $can = null,
		private readonly string $slug = AdminNavigation::SLUG_PREFIX . 'connections',
	) {
		$this->can = $can ?? static fn (): bool => current_user_can( 'manage_options' );
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The address of the section.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', $this->slug, admin_url( 'admin.php' ) ) . '#magneroseo-notifications';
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
			Result::DISABLED => __( 'The notifications are switched off, so this was not done. Switch them on first.', 'magnero-seo' ),
			Result::INVALID => self::invalid_text( $detail ),
			Result::STALE => __( 'The stored data was changed after this form was opened, so nothing was changed. Reload the screen and make the change again.', 'magnero-seo' ),
			Result::BLOCKED => __( 'A stored value was written by a newer version of this plugin, or it is damaged. Nothing was changed.', 'magnero-seo' ),
			Result::LOCKED => __( 'The credential store cannot be opened on this server, so the Slack webhook could not be used or saved. Nothing was changed.', 'magnero-seo' ),
			Result::BUSY => __( 'Another run is working on the outbox right now. Nothing was changed; try again in a moment.', 'magnero-seo' ),
			Result::NOT_FOUND => __( 'There is no such delivery or recipient any more. Nothing was changed.', 'magnero-seo' ),
			Result::UNAVAILABLE => match ( $detail ) {
				'no_target' => __( 'There is no enabled recipient or Slack channel ready to schedule. Nothing was planned.', 'magnero-seo' ),
				'outbox_full' => __( 'The outbox is full. Process or cancel waiting deliveries first. Nothing was changed.', 'magnero-seo' ),
				default => __( 'This is not available here right now (for example the credential store cannot be used on this server). Nothing was changed.', 'magnero-seo' ),
			},
			default => __( 'The change could not be stored. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the provider card of the notifications and the two drawers it opens: "Notifications" (the switches, the email recipients, Slack and the facts a message is made from) and "Outbox and history" (the outbox, the
	 * history, the controls that act on them and the preview). The card says only what the stored settings say ("Saved: on" is a saved choice, never a statement that a message was delivered). A change returns to the drawer it
	 * was made in, with its notice there (the redirect names it; the page prints a marker for it). Every form, field name and nonce is the one it always was, and the services are read in the order they always were.
	 */
	public function render(): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		$snapshot = $this->management->snapshot( true );

		if ( null === $snapshot ) {
			return;
		}

		$enabled = true === ( $snapshot['enabled'] ?? false );
		$state   = (string) ( $snapshot['state'] ?? '' );
		$blocked = in_array( $state, array( 'newer', 'invalid', 'unavailable' ), true );
		$word    = $this->result_layer();
		$target  = 'outbox' === $word && ! $blocked ? 'outbox' : 'settings';
		$badge   = $blocked ? array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) ) : array( $enabled ? 'is-success' : 'is-neutral', $enabled ? __( 'Saved: on', 'magnero-seo' ) : __( 'Saved: off', 'magnero-seo' ) );
		$links   = array( array( self::LAYER_SETTINGS, __( 'Configure', 'magnero-seo' ) ) );

		if ( ! $blocked ) {
			$links[] = array( self::LAYER_OUTBOX, __( 'Outbox and history', 'magnero-seo' ) );
		}

		ConnectionsPanel::provider_card( 'magneroseo-connections-notifications', 'notifications', __( 'Notifications', 'magnero-seo' ), __( 'Short summaries and alerts about the SEO state of this site by email and by Slack, only to the people and the channel you add.', 'magnero-seo' ), $badge, $links, ! $enabled && ! $blocked );

		if ( '' !== $word ) {
			ConnectionsPanel::layer_marker( 'outbox' === $target ? self::LAYER_OUTBOX : self::LAYER_SETTINGS );
		}

		Ui::layer_open( self::LAYER_SETTINGS, __( 'Notifications', 'magnero-seo' ), 'drawer' );

		echo '<p>' . esc_html__( 'Sends a short summary or an alert about the SEO state of this site by email and by Slack, only to the people and the channel you add here. A message is made from numbers and fixed words about stored data: it never holds an address of a page, the text of a page or a secret. Everything is off until you switch it on, and switching a channel on sends nothing by itself.', 'magnero-seo' ) . '</p>';

		$this->render_notice( 'settings', $target );

		if ( $blocked ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div>';

			ConnectionsPanel::layer_finish( 'drawer' );

			return;
		}

		$revision = (int) ( $snapshot['revision'] ?? 0 );
		$outbox   = (array) ( $snapshot['outbox'] ?? array() );

		$this->render_settings( $snapshot, $revision );
		$this->render_email( (array) ( $snapshot['email'] ?? array() ), $revision );
		$this->render_slack( is_array( $snapshot['slack'] ?? null ) ? $snapshot['slack'] : null, $revision, (int) ( $outbox['revision'] ?? 0 ) );
		$this->render_facts( (array) ( $snapshot['facts'] ?? array() ) );

		ConnectionsPanel::layer_finish( 'drawer' );

		Ui::layer_open( self::LAYER_OUTBOX, __( 'Outbox and history', 'magnero-seo' ), 'drawer' );

		$this->render_notice( 'outbox', $target );
		$this->render_outbox( $outbox, (array) ( $snapshot['history'] ?? array() ) );
		$this->render_preview();

		ConnectionsPanel::layer_finish( 'drawer' );
	}

	/**
	 * The form target: checks the capability, the operation and its nonce, then makes the one change and goes back to the screen.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the notifications.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';

		if ( ! in_array( $operation, self::OPERATIONS, true ) ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $operation );

		// Tags are stripped while percent-encoding (e.g. webhook URLs) and line breaks stay intact; the service judges every value strictly.
		$this->post = map_deep( wp_unslash( $_POST ), 'wp_strip_all_tags' );

		$input    = $this->posted_fields();
		$revision = $this->posted_number( 'revision' );
		$confirm  = isset( $input['confirm'] );
		$result   = $this->dispatch( $operation, $input, $revision, $confirm );

		$this->back( $result, $operation );
	}

	/**
	 * Makes the one change an operation names.
	 *
	 * @param string                  $operation The operation.
	 * @param array<array-key, mixed> $input     The posted fields.
	 * @param int                     $revision  The revision the form was built from.
	 * @param bool                    $confirm   Whether the confirmation box was ticked.
	 */
	private function dispatch( string $operation, array $input, int $revision, bool $confirm ): Result {
		$unconfirmed = new Result( Result::INVALID, 'confirm' );

		return match ( $operation ) {
			'settings' => $this->management->configure( isset( $input['enabled'] ), isset( $input['email_on'] ), isset( $input['slack_on'] ), $this->text_of( $input, 'privacy' ), $this->number_of( $input, 'hour' ), $this->number_of( $input, 'weekday' ), $revision ),
			'recipient_add' => $this->management->recipient_add( $this->text_of( $input, 'address' ), $this->topics_of( $input ), $this->text_of( $input, 'frequency' ), $confirm, $revision ),
			'recipient_remove' => $confirm ? $this->management->recipient_remove( $this->posted_word( 'recipient' ), true, $revision ) : $unconfirmed,
			'slack_choices' => $this->management->slack_choices( $this->topics_of( $input ), $this->text_of( $input, 'frequency' ), $revision ),
			'slack_save' => $this->management->slack_save( $this->text_of( $input, 'webhook' ), $confirm, $revision ),
			'slack_remove' => $confirm ? $this->management->slack_remove( true, $revision ) : $unconfirmed,
			'slack_discard' => $confirm ? $this->management->slack_discard( true, $revision ) : $unconfirmed,
			'preview' => $this->management->preview( null, null, null ),
			'schedule' => $this->management->schedule( null, 0, false ),
			'process' => $confirm ? $this->management->process() : $unconfirmed,
			'cancel' => $this->management->cancel( $this->posted_word( 'delivery' ), $revision ),
			'cancel_all' => $confirm ? $this->management->cancel_all( true, $revision ) : $unconfirmed,
			'lift' => $this->management->lift( $this->posted_word( 'channel' ), $revision ),
			default => $confirm ? $this->management->clear_history( true, $revision ) : $unconfirmed,
		};
	}

	/**
	 * Prints the settings form: the three switches, the level of detail and the hour and weekday of the summaries.
	 *
	 * @param array<array-key, mixed> $snapshot The snapshot.
	 * @param int                     $revision The revision of the stored settings.
	 */
	private function render_settings( array $snapshot, int $revision ): void {
		$schedule = (array) ( $snapshot['schedule'] ?? array() );
		$email    = (array) ( $snapshot['email'] ?? array() );
		$slack    = is_array( $snapshot['slack'] ?? null ) ? $snapshot['slack'] : array();

		echo '<section class="magneroseo-layer-section" id="magneroseo-notifications-settings"><h4>' . esc_html__( 'Settings', 'magnero-seo' ) . '</h4>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'settings', $revision );
		echo '<table class="form-table" role="presentation">';
		$this->checkbox_row( 'enabled', __( 'Notifications', 'magnero-seo' ), true === ( $snapshot['enabled'] ?? false ), __( 'Switch the module on. Nothing is sent by switching it on.', 'magnero-seo' ) );
		$this->checkbox_row( 'email_on', __( 'Email channel', 'magnero-seo' ), true === ( $email['on'] ?? false ), __( 'Allow messages to the recipients below. Needs at least one recipient whose consent you confirmed.', 'magnero-seo' ) );
		$this->checkbox_row( 'slack_on', __( 'Slack channel', 'magnero-seo' ), true === ( $slack['on'] ?? false ), __( 'Allow messages to the Slack webhook below. Needs a stored webhook.', 'magnero-seo' ) );
		echo '<tr><th scope="row"><label for="magneroseo-notifications-privacy">' . esc_html__( 'Level of detail', 'magnero-seo' ) . '</label></th><td><select id="magneroseo-notifications-privacy" name="' . esc_attr( self::FIELD ) . '[privacy]">';

		foreach ( array(
			Settings::NUMBERS => __( 'Counts only', 'magnero-seo' ),
			Settings::RULES   => __( 'Counts and the names of the audit rules', 'magnero-seo' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( (string) ( $snapshot['privacy'] ?? Settings::NUMBERS ), $value, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-notifications-hour">' . esc_html__( 'Hour of the summaries', 'magnero-seo' ) . '</label></th><td><input type="number" class="small-text" id="magneroseo-notifications-hour" name="' . esc_attr( self::FIELD ) . '[hour]" value="' . esc_attr( (string) (int) ( $schedule['hour'] ?? 0 ) ) . '" min="0" max="23" step="1" /> <span class="description">' . esc_html__( 'In the time of the site (0 to 23).', 'magnero-seo' ) . '</span></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-notifications-weekday">' . esc_html__( 'Weekday of the weekly summary', 'magnero-seo' ) . '</label></th><td><input type="number" class="small-text" id="magneroseo-notifications-weekday" name="' . esc_attr( self::FIELD ) . '[weekday]" value="' . esc_attr( (string) (int) ( $schedule['weekday'] ?? 1 ) ) . '" min="1" max="7" step="1" /> <span class="description">' . esc_html__( '1 is Monday, 7 is Sunday.', 'magnero-seo' ) . '</span></td></tr>';
		echo '</table><p>';
		submit_button( __( 'Save settings', 'magnero-seo' ), 'primary', 'submit', false );
		echo '</p></form>';
		echo '<p class="magneroseo-note">' . esc_html( true === ( $schedule['automatic'] ?? false ) ? __( 'The summaries are run by the WordPress schedule.', 'magnero-seo' ) : __( 'No run is scheduled right now. One is asked for when you save settings or plan a message.', 'magnero-seo' ) ) . '</p></section>';
	}

	/**
	 * Prints the email channel: the recipients and the form that adds one.
	 *
	 * @param array<array-key, mixed> $email    The email part of the snapshot.
	 * @param int                     $revision The revision of the stored settings.
	 */
	private function render_email( array $email, int $revision ): void {
		echo '<section class="magneroseo-layer-section" id="magneroseo-notifications-email"><h4>' . esc_html__( 'Email recipients', 'magnero-seo' ) . '</h4>';

		$recipients = (array) ( $email['recipients'] ?? array() );

		if ( array() === $recipients ) {
			echo '<p>' . esc_html__( 'No recipient yet. Nothing can be sent by email.', 'magnero-seo' ) . '</p>';
		} else {
			Ui::table_open( __( 'Email recipients', 'magnero-seo' ) );
			echo '<thead><tr><th>' . esc_html__( 'Address', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Topics', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Frequency', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Actions', 'magnero-seo' ) . '</th></tr></thead><tbody>';

			foreach ( $recipients as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}

				echo '<tr><td>' . esc_html( (string) ( $row['address'] ?? '' ) ) . '</td><td>' . esc_html( self::topics_text( (array) ( $row['topics'] ?? array() ) ) ) . '</td><td>' . esc_html( self::frequency_text( (string) ( $row['frequency'] ?? '' ) ) ) . '</td><td>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form">';
				$this->hidden( 'recipient_remove', $revision );
				echo '<input type="hidden" name="recipient" value="' . esc_attr( (string) ( $row['id'] ?? '' ) ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD ) . '[confirm]" value="1" />';
				echo '<button type="submit" class="button button-small magneroseo-button-danger">' . esc_html__( 'Remove', 'magnero-seo' ) . '</button></form></td></tr>';
			}

			echo '</tbody>';
			Ui::table_close();
		}

		if ( (int) ( $email['room'] ?? 0 ) < 1 ) {
			echo '<p class="description">' . esc_html__( 'The list is full. Remove a recipient to add another.', 'magnero-seo' ) . '</p></section>';

			return;
		}

		echo '<h5>' . esc_html__( 'Add a recipient', 'magnero-seo' ) . '</h5><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'recipient_add', $revision );
		echo '<p><label for="magneroseo-notifications-address">' . esc_html__( 'Email address', 'magnero-seo' ) . '</label> <input type="email" class="regular-text" id="magneroseo-notifications-address" name="' . esc_attr( self::FIELD ) . '[address]" value="" autocomplete="off" required /></p>';
		$this->topics_boxes( array() );
		$this->frequency_select( 'magneroseo-notifications-frequency', Frequency::DAILY );
		echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[confirm]" value="1" /> ' . esc_html__( 'The person behind this address agreed to receive these messages.', 'magnero-seo' ) . '</label></p>';
		submit_button( __( 'Add recipient', 'magnero-seo' ), 'secondary', 'submit', false );
		echo '</form></section>';
	}

	/**
	 * Prints the Slack channel: the choices, the state of the webhook and the forms that store or remove it.
	 *
	 * @param array<array-key, mixed>|null $slack    The Slack part of the snapshot, null when the settings cannot be read.
	 * @param int                          $revision The revision of the stored settings.
	 * @param int                          $box      The revision of the stored outbox (the stop of a channel is a part of it).
	 */
	private function render_slack( ?array $slack, int $revision, int $box ): void {
		if ( null === $slack ) {
			return;
		}

		$webhook = (array) ( $slack['webhook'] ?? array() );
		$word    = (string) ( $webhook['state'] ?? '' );
		$stored  = 'stored' === $word;

		echo '<section class="magneroseo-layer-section" id="magneroseo-notifications-slack"><h4>' . esc_html__( 'Slack', 'magnero-seo' ) . '</h4>';
		echo '<p>' . esc_html(
			match ( $word ) {
				'stored' => __( 'A webhook is stored, encrypted. It is never shown again.', 'magnero-seo' ),
				'locked' => __( 'The credential store cannot be opened on this server, so the webhook cannot be used. Nothing can be sent to Slack.', 'magnero-seo' ),
				'mismatch', 'unpaired' => __( 'The stored webhook does not belong to these settings, so it is not used. Store the webhook again.', 'magnero-seo' ),
				default => __( 'No webhook is stored, so nothing can be sent to Slack.', 'magnero-seo' ),
			}
		) . '</p>';

		if ( is_array( $slack['halt'] ?? null ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Sending to Slack was stopped after Slack refused a message. Nothing is sent to it until you lift the stop.', 'magnero-seo' ) . '</p></div>';

			// The handler that lifts the stop ('lift', with the revision of the outbox) had no control; this is it, for the one channel that can be stopped. It lifts nothing else and sends nothing by itself.
			echo '<p class="description">' . esc_html__( 'Lifting the stop asks for a run soon, and that run sends what is ready. Store a working webhook first.', 'magnero-seo' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form">';
			$this->hidden( 'lift', $box );
			echo '<input type="hidden" name="channel" value="' . esc_attr( Channel::SLACK ) . '" /><button type="submit" class="button">' . esc_html__( 'Lift the stop', 'magnero-seo' ) . '</button></form>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'slack_choices', $revision );
		$this->topics_boxes( (array) ( $slack['topics'] ?? array() ) );
		$this->frequency_select( 'magneroseo-notifications-slack-frequency', (string) ( $slack['frequency'] ?? Frequency::DAILY ) );
		submit_button( __( 'Save Slack choices', 'magnero-seo' ), 'secondary', 'submit', false );
		echo '</form>';

		echo '<h5>' . esc_html__( 'Webhook', 'magnero-seo' ) . '</h5><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'slack_save', $revision );
		echo '<p><label for="magneroseo-notifications-webhook">' . esc_html__( 'Slack incoming webhook address', 'magnero-seo' ) . '</label> <input type="password" class="regular-text" id="magneroseo-notifications-webhook" name="' . esc_attr( self::FIELD ) . '[webhook]" value="" autocomplete="new-password" /></p>';
		echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[confirm]" value="1" /> ' . esc_html__( 'I confirm that messages about this site may be posted to this Slack channel.', 'magnero-seo' ) . '</label></p>';
		submit_button( $stored ? __( 'Replace webhook', 'magnero-seo' ) : __( 'Store webhook', 'magnero-seo' ), 'secondary', 'submit', false );
		echo '</form>';

		if ( $stored || in_array( $word, array( 'mismatch', 'unpaired' ), true ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form">';
			$this->hidden( 'slack_remove', $revision );
			echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '[confirm]" value="1" /><button type="submit" class="button magneroseo-button-danger">' . esc_html__( 'Remove the webhook', 'magnero-seo' ) . '</button></form>';
		} elseif ( 'locked' === $word && in_array( (string) ( $webhook['vault'] ?? '' ), array( 'key_changed', 'corrupt' ), true ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form">';
			$this->hidden( 'slack_discard', $revision );
			echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[confirm]" value="1" /> ' . esc_html__( 'Discard the unreadable stored webhook and switch the Slack channel off so a new webhook can be stored.', 'magnero-seo' ) . '</label></p>';
			echo '<button type="submit" class="button magneroseo-button-danger">' . esc_html__( 'Discard unreadable webhook', 'magnero-seo' ) . '</button></form>';
		}

		echo '</section>';
	}

	/**
	 * Prints the facts the messages are made from, as they are stored: a fact that is not known says so.
	 *
	 * @param array<array-key, mixed> $facts The facts of the snapshot by topic.
	 */
	private function render_facts( array $facts ): void {
		echo '<section class="magneroseo-layer-section" id="magneroseo-notifications-facts"><h4>' . esc_html__( 'What a message would be made from', 'magnero-seo' );
		Ui::tip( __( 'Read from stored data only: the last site audit, the sitemap choices and the stored 404 addresses. Nothing is requested or scanned for it. A fact that is not known is shown as not known, never as zero.', 'magnero-seo' ), __( 'What a message would be made from', 'magnero-seo' ), 'magneroseo-notifications-facts-about' );
		echo '</h4><ul class="magneroseo-list">';

		foreach ( Topic::all() as $topic ) {
			$row   = is_array( $facts[ $topic ] ?? null ) ? $facts[ $topic ] : array();
			$state = (string) ( $row['state'] ?? 'unknown' );

			echo '<li><strong>' . esc_html( self::topic_text( $topic ) ) . '</strong>: ' . esc_html(
				match ( $state ) {
				'current' => __( 'known and current', 'magnero-seo' ),
				'stale' => __( 'known, but old', 'magnero-seo' ),
				default => __( 'not known', 'magnero-seo' ),
				}
			) . '</li>';
		}

		echo '</ul></section>';
	}

	/**
	 * Prints the outbox and the history: what waits, what was settled, and the controls that act on them.
	 *
	 * @param array<array-key, mixed> $outbox  The outbox part of the snapshot.
	 * @param array<array-key, mixed> $history The history part of the snapshot.
	 */
	private function render_outbox( array $outbox, array $history ): void {
		$box_revision  = (int) ( $outbox['revision'] ?? 0 );
		$hist_revision = (int) ( $history['revision'] ?? 0 );
		$page          = $this->management->outbox_page( 1 );

		$unfinished = (int) ( $outbox['unfinished'] ?? 0 );
		$kept       = (int) ( $history['count'] ?? 0 );

		echo '<section class="magneroseo-layer-section" id="magneroseo-notifications-outbox-state"><h4>' . esc_html__( 'Outbox and history', 'magnero-seo' ) . '</h4>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: deliveries that have not finished */
				_n( '%d delivery waits or is being sent.', '%d deliveries wait or are being sent.', $unfinished, 'magnero-seo' ),
				$unfinished
			) . ' ' . sprintf(
				/* translators: %d: settled deliveries kept in the history */
				_n( '%d settled delivery is kept in the history.', '%d settled deliveries are kept in the history.', $kept, 'magnero-seo' ),
				$kept
			)
		) . '</p>';
		echo '<p class="description">' . esc_html__( 'A message the mail system took is "handed off", one that the Slack webhook accepted is "accepted", and a request that timed out is "unknown" and is never sent again by itself. Nothing here says that a message was read.', 'magnero-seo' ) . '</p>';

		if ( null !== $page && array() !== ( $page['rows'] ?? array() ) ) {
			Ui::table_open( __( 'Deliveries', 'magnero-seo' ) );
			echo '<thead><tr><th>' . esc_html__( 'Delivery', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Channel', 'magnero-seo' ) . '</th><th>' . esc_html__( 'State', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Actions', 'magnero-seo' ) . '</th></tr></thead><tbody>';

			foreach ( (array) $page['rows'] as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}

				$id = (string) ( $row['id'] ?? '' );

				echo '<tr><td>' . esc_html( $id ) . '</td><td>' . esc_html( (string) ( $row['channel'] ?? '' ) ) . '</td><td>' . esc_html( (string) ( $row['state'] ?? '' ) ) . '</td><td>';

				if ( 'scheduled' === ( $row['state'] ?? '' ) ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form">';
					$this->hidden( 'cancel', $box_revision );
					echo '<input type="hidden" name="delivery" value="' . esc_attr( $id ) . '" /><button type="submit" class="button button-small">' . esc_html__( 'Cancel', 'magnero-seo' ) . '</button></form>';
				}

				echo '</td></tr>';
			}

			echo '</tbody>';
			Ui::table_close();
		}

		foreach ( array(
			'schedule'      => array( __( 'Plan summaries now', 'magnero-seo' ), $box_revision, false, __( 'Plans one summary for every channel that is ready. Nothing is sent by planning; the run sends it.', 'magnero-seo' ) ),
			'process'       => array( __( 'Run now', 'magnero-seo' ), $box_revision, true, __( 'I confirm that what is planned and ready may be sent now.', 'magnero-seo' ) ),
			'cancel_all'    => array( __( 'Cancel everything that waits', 'magnero-seo' ), $box_revision, true, __( 'I confirm that every delivery that waits is cancelled.', 'magnero-seo' ) ),
			'clear_history' => array( __( 'Empty the history', 'magnero-seo' ), $hist_revision, true, __( 'I confirm that the history is emptied. The outbox is not touched.', 'magnero-seo' ) ),
		) as $operation => $form ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( $operation, $form[1] );
			echo '<p class="description">' . esc_html( $form[3] ) . '</p>';

			if ( $form[2] ) {
				echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[confirm]" value="1" /> ' . esc_html__( 'Confirm', 'magnero-seo' ) . '</label></p>';
			}

			submit_button( $form[0], 'secondary', 'submit', false );
			echo '</form>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'preview', 0 );
		submit_button( __( 'Preview the messages', 'magnero-seo' ), 'secondary', 'submit', false );
		echo '</form></section>';
	}

	/**
	 * Prints the preview a person asked for: the exact subject and text of every message that would be made now. Nothing is sent or planned by showing it.
	 */
	private function render_preview(): void {
		if ( '' === $this->query_word( self::PREVIEW ) ) {
			return;
		}

		$result = $this->management->preview( null, null, null );

		echo '<section class="magneroseo-layer-section" id="magneroseo-notifications-preview"><h4>' . esc_html__( 'Preview', 'magnero-seo' ) . '</h4>';

		if ( ! $result->ok() ) {
			echo '<p>' . esc_html( self::message( $result->code, $result->detail ) ) . '</p></section>';

			return;
		}

		echo '<p>' . esc_html__( 'This is what would be sent now. Nothing was sent and nothing was planned.', 'magnero-seo' ) . '</p>';

		foreach ( (array) ( $result->data['previews'] ?? array() ) as $preview ) {
			if ( is_array( $preview ) ) {
				echo '<h5>' . esc_html( (string) ( $preview['channel'] ?? '' ) ) . ' - ' . esc_html( (string) ( $preview['subject'] ?? '' ) ) . '</h5><pre>' . esc_html( (string) ( $preview['text'] ?? '' ) ) . '</pre>';
			}
		}

		if ( array() === (array) ( $result->data['previews'] ?? array() ) ) {
			echo '<p>' . esc_html__( 'No channel is ready to receive a message.', 'magnero-seo' ) . '</p>';
		}

		echo '</section>';
	}

	/**
	 * The drawer the result of this request belongs to, so that its notice is printed in a drawer that opens: the fixed word the redirect carries (a closed list: settings or outbox), else, for an address that carries a
	 * result or a preview but no such word (an older link), the drawer of the operation the result names (the first drawer when it names none). An unknown word is not read as a drawer; without a result it selects
	 * nothing. Navigation only.
	 */
	private function result_layer(): string {
		$word = $this->query_word( self::LAYER );

		if ( in_array( $word, array( 'settings', 'outbox' ), true ) ) {
			return $word;
		}

		$done = $this->query_word( self::DONE );

		if ( '' !== $this->query_word( self::PREVIEW ) ) {
			return 'outbox';
		}

		if ( '' === $done && '' === $this->query_word( self::ERROR ) ) {
			return '';
		}

		return in_array( $done, self::OUTBOX_OPERATIONS, true ) ? 'outbox' : 'settings';
	}

	/**
	 * The notice after a change or a refusal, from the fixed words of the query string. It is printed once, in the drawer the change was made in.
	 *
	 * @param string $layer  The drawer that is asking: settings or outbox.
	 * @param string $target The drawer the notice belongs to on this request.
	 */
	private function render_notice( string $layer, string $target ): void {
		if ( $layer !== $target ) {
			return;
		}

		$done   = $this->query_word( self::DONE );
		$error  = $this->query_word( self::ERROR );
		$detail = $this->query_word( self::DETAIL );

		if ( '' !== $error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( $error, $detail ) ) . '</p></div>';

			return;
		}

		$text = match ( $done ) {
			'settings' => __( 'The settings were saved. Nothing was sent.', 'magnero-seo' ),
			'recipient_add' => __( 'The recipient was added. Nothing was sent.', 'magnero-seo' ),
			'recipient_remove' => __( 'The recipient was removed and the deliveries that waited for it were cancelled.', 'magnero-seo' ),
			'slack_choices' => __( 'The Slack choices were saved. Nothing was sent.', 'magnero-seo' ),
			'slack_save' => __( 'The webhook was stored, encrypted. It is never shown again.', 'magnero-seo' ),
			'slack_remove' => __( 'The webhook was removed and the Slack channel was switched off.', 'magnero-seo' ),
			'slack_discard' => __( 'The unreadable webhook was discarded and the Slack channel was switched off.', 'magnero-seo' ),
			'preview' => __( 'The preview is shown below. Nothing was sent and nothing was planned.', 'magnero-seo' ),
			'schedule' => __( 'The summaries were planned. They are sent by the next run.', 'magnero-seo' ),
			'process' => __( 'The run was made. Read the outbox for what came of each delivery.', 'magnero-seo' ),
			'cancel', 'cancel_all' => __( 'The deliveries were cancelled.', 'magnero-seo' ),
			'lift' => __( 'The stop of the channel was lifted.', 'magnero-seo' ),
			'clear_history' => __( 'The history was emptied.', 'magnero-seo' ),
			default => '',
		};

		if ( '' !== $text ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * Redirects back to the screen with the fixed words of the answer, and ends the request.
	 *
	 * @param Result $result    What the management answered.
	 * @param string $operation The operation that was made.
	 */
	private function back( Result $result, string $operation ): void {
		$args = array();

		if ( $result->ok() || Result::NOTHING === $result->code ) {
			$args[ self::DONE ] = $operation;

			if ( 'preview' === $operation ) {
				$args[ self::PREVIEW ] = 1;
			}
		} else {
			$args[ self::ERROR ] = $result->code;

			if ( '' !== $result->detail && 1 === preg_match( '/^[a-z_0-9]{1,40}$/D', $result->detail ) ) {
				$args[ self::DETAIL ] = $result->detail;
			}
		}

		// The person returns to the drawer the operation was made in, with its notice there: the redirect names it (a closed list) and ends with its id. screen_url() itself is the address of the first drawer.
		$layer = in_array( $operation, self::OUTBOX_OPERATIONS, true ) ? 'outbox' : 'settings';

		$args[ self::LAYER ] = $layer;

		wp_safe_redirect( add_query_arg( $args, add_query_arg( 'page', $this->slug, admin_url( 'admin.php' ) ) ) . '#' . ( 'outbox' === $layer ? self::LAYER_OUTBOX : self::LAYER_SETTINGS ) );
		exit;
	}

	/**
	 * Prints the hidden fields of a form: the action, the operation, the revision and the nonce of the operation.
	 *
	 * @param string $operation The operation.
	 * @param int    $revision  The revision the form was built from.
	 */
	private function hidden( string $operation, int $revision ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '" />';
		wp_nonce_field( self::NONCE_PREFIX . $operation );
	}

	/**
	 * Prints a checkbox row of the settings form.
	 *
	 * @param string $key     The field.
	 * @param string $label   The row label.
	 * @param bool   $checked Whether it is on.
	 * @param string $text    The text next to the box.
	 */
	private function checkbox_row( string $key, string $label, bool $checked, string $text ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD . '[' . $key . ']' ) . '" value="1"' . checked( $checked, true, false ) . ' /> ' . esc_html( $text ) . '</label></td></tr>';
	}

	/**
	 * Prints the boxes of the topics a target receives.
	 *
	 * @param array<array-key, mixed> $ticked The topics that are ticked.
	 */
	private function topics_boxes( array $ticked ): void {
		echo '<fieldset><legend>' . esc_html__( 'Topics', 'magnero-seo' ) . '</legend>';

		foreach ( Topic::all() as $topic ) {
			echo '<label class="magneroseo-choice"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[topics][]" value="' . esc_attr( $topic ) . '"' . checked( in_array( $topic, $ticked, true ), true, false ) . ' /> ' . esc_html( self::topic_text( $topic ) ) . '</label> ';
		}

		echo '</fieldset>';
	}

	/**
	 * Prints the choice of the frequency.
	 *
	 * @param string $id      The id of the select.
	 * @param string $current The frequency that is selected.
	 */
	private function frequency_select( string $id, string $current ): void {
		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Frequency', 'magnero-seo' ) . '</label> <select id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD ) . '[frequency]">';

		foreach ( Frequency::all() as $frequency ) {
			echo '<option value="' . esc_attr( $frequency ) . '"' . selected( $current, $frequency, false ) . '>' . esc_html( self::frequency_text( $frequency ) ) . '</option>';
		}

		echo '</select></p>';
	}

	/**
	 * The words of a topic.
	 *
	 * @param string $topic A topic.
	 */
	private static function topic_text( string $topic ): string {
		return match ( $topic ) {
			Topic::SEO_ALERT => __( 'SEO audit', 'magnero-seo' ),
			Topic::SITEMAP_ALERT => __( 'Sitemap', 'magnero-seo' ),
			Topic::NOTFOUND => __( '404 addresses', 'magnero-seo' ),
			default => $topic,
		};
	}

	/**
	 * The words of a list of topics.
	 *
	 * @param array<array-key, mixed> $topics The topics.
	 */
	private static function topics_text( array $topics ): string {
		$words = array();

		foreach ( $topics as $topic ) {
			if ( is_string( $topic ) ) {
				$words[] = self::topic_text( $topic );
			}
		}

		return implode( ', ', $words );
	}

	/**
	 * The words of a frequency.
	 *
	 * @param string $frequency A frequency.
	 */
	private static function frequency_text( string $frequency ): string {
		return match ( $frequency ) {
			Frequency::EVENT => __( 'When something changes', 'magnero-seo' ),
			Frequency::DAILY => __( 'Daily summary', 'magnero-seo' ),
			Frequency::WEEKLY => __( 'Weekly summary', 'magnero-seo' ),
			default => $frequency,
		};
	}

	/**
	 * The sentence of an invalid input, from the fixed word of the answer.
	 *
	 * @param string $detail The detail word.
	 */
	private static function invalid_text( string $detail ): string {
		return match ( $detail ) {
			'confirm' => __( 'This needs your confirmation: tick the box. Nothing was changed.', 'magnero-seo' ),
			'address' => __( 'The email address is not valid (one plain address, no name, no list). Nothing was changed.', 'magnero-seo' ),
			'duplicate' => __( 'That address is a recipient already. Nothing was changed.', 'magnero-seo' ),
			'full' => __( 'The list of recipients is full. Nothing was changed.', 'magnero-seo' ),
			'topics' => __( 'Choose at least one topic. Nothing was changed.', 'magnero-seo' ),
			'frequency' => __( 'That frequency is not available for the topics chosen (an alert is not offered for the 404 addresses). Nothing was changed.', 'magnero-seo' ),
			'slack_on' => __( 'The Slack channel needs a stored webhook first. Nothing was changed.', 'magnero-seo' ),
			'nothing' => __( 'Nothing was given to change.', 'magnero-seo' ),
			default => __( 'The change was refused. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * The posted fields, as handle() cleaned them after the nonce check.
	 *
	 * @return array<array-key, mixed>
	 */
	private function posted_fields(): array {
		$posted = $this->post[ self::FIELD ] ?? array();

		return is_array( $posted ) ? $posted : array();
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
	 * One field of the posted array as a whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 */
	private function number_of( array $input, string $key ): int {
		$text = is_string( $input[ $key ] ?? null ) ? trim( $input[ $key ] ) : '';

		return 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) ? (int) $text : 0;
	}

	/**
	 * The topics the form ticked, as a list of words (the service refuses what it does not know).
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @return list<string>
	 */
	private function topics_of( array $input ): array {
		$topics = array();

		foreach ( is_array( $input['topics'] ?? null ) ? $input['topics'] : array() as $topic ) {
			if ( is_string( $topic ) ) {
				$topics[] = $topic;
			}
		}

		return $topics;
	}

	/**
	 * One posted whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param string $key The name of the field.
	 */
	private function posted_number( string $key ): int {
		$text = is_string( $this->post[ $key ] ?? null ) ? $this->post[ $key ] : '';

		return 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) ? (int) $text : 0;
	}

	/**
	 * One posted word (an id), cleaned; empty when it is missing or not a text.
	 *
	 * @param string $key The name of the field.
	 */
	private function posted_word( string $key ): string {
		return is_string( $this->post[ $key ] ?? null ) ? sanitize_key( $this->post[ $key ] ) : '';
	}

	/**
	 * A word of the query string, cleaned. Navigation only: nothing is changed by a request that carries it.
	 *
	 * @param string $key The query word.
	 */
	private function query_word( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a change and the preview change nothing, and the value is read as one word of a fixed list.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}
}
