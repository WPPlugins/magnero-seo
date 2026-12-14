<?php
/**
 * The 404 monitor screen: the log, the conversion to a redirect and the settings.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\NotFound\LogFilter;
use MagneroSEO\Domain\NotFound\MonitorSettings;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Infrastructure\WordPress\NotFound\Management;
use MagneroSEO\Infrastructure\WordPress\NotFound\SettingsStore;
use MagneroSEO\Infrastructure\WordPress\NotFound\Store;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;

/**
 * The 404 monitor screen over Management: the log page by page, conversion of an address into a redirect rule, delete and clear, and the settings.
 * run() reads one posted form and words the result.
 *
 * - Writes are POSTs to admin-post.php (action "magneroseo_notfound_manage"): the permission of the redirect rules and the 404 log (the closure the bootstrap
 *   hands in, the same one the management service asks; manage_options when none is given), POST only and the nonce, then only the known fields, as text.
 *   The answer is a settings message and a redirect back; opening the screen never writes.
 * - The log is read only when this screen is the page. The screen is outside the settings form, so its forms are plain forms.
 * - The log is searched and filtered by the server (a GET form: a search text, a smallest hit counter and a window of the last time an address was seen),
 *   with real counts above it. The hits of an address are cumulative since it was first seen and the retention is by the last time it was seen, so the
 *   screen counts addresses in windows and never shows a number per day. An address can be ignored for good: it is added, exactly, to the ignored addresses of
 *   the monitor settings and its row is removed.
 * - The form that makes a redirect from an address is a dialog (Ui::layer_open()): a card on the page without the script, a layer with it. The address that
 *   the page asks for (and a refused form shown again) is announced to the script with a marker (data-magneroseo-initial-layer), which opens it.
 * - A refused form is kept for two minutes per user (OwnedData::FORM_TRANSIENT_PREFIX) so the page can show what was typed.
 *
 * @phpstan-import-type EntryView from Management
 */
final class NotFoundPanel {

	/**
	 * The admin-post action, which is also the action of the nonce.
	 */
	public const ACTION = 'magneroseo_notfound_manage';

	/**
	 * The most rows one page of the log holds.
	 */
	public const PAGE_SIZE = 20;

	/**
	 * The most bytes of one posted field kept for the form that is shown again after a refusal.
	 */
	private const REMEMBER_BYTES = 17000;

	/**
	 * The arguments of the address that ask for a search or a filter of the log, and the field of the log filter each one is.
	 */
	private const FILTER_ARGS = array(
		'magneroseo_q'    => 'search',
		'magneroseo_min'  => 'min_hits',
		'magneroseo_seen' => 'seen_within_days',
	);

	/**
	 * The most bytes of one argument of a search or a filter that is looked at or kept.
	 */
	private const ARG_BYTES = 256;

	/**
	 * The id of the form that holds the search and the filters of the log (a GET).
	 */
	public const FILTER_FORM = 'magneroseo-notfound-filter';

	/**
	 * The screens and their page slugs.
	 *
	 * @var AdminNavigation
	 */
	private AdminNavigation $navigation;

	/**
	 * Gives true while the current person may manage the 404 log.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * Creates the panel.
	 *
	 * @param Management   $log              The management service of the 404 log.
	 * @param Closure|null $redirects_enabled Gives true while the Redirects module is on; null when unknown.
	 * @param Closure|null $can               Gives true while the current person may manage the log: the same closure the service was given; manage_options when null.
	 */
	public function __construct( private readonly Management $log, private readonly ?Closure $redirects_enabled = null, ?Closure $can = null ) {
		$this->navigation = new AdminNavigation();
		$this->can        = $can ?? static fn (): bool => current_user_can( 'manage_options' );
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	// ---------------------------------------------------------------- the form target

	/**
	 * The form target: one change, then back to the screen with a message.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the 404 monitor.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes anything.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'The 404 monitor is changed with the forms of its screen only.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		// Tags are stripped but percent-encoding is kept: a URL pattern must reach the service as typed.
		$outcome = $this->run( map_deep( wp_unslash( $_POST ), 'wp_strip_all_tags' ) );

		add_settings_error( SettingsRepository::OPTION, 'magneroseo_notfound_' . $outcome['code'], $outcome['message'], $outcome['ok'] ? 'success' : 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		if ( null !== $outcome['remember'] ) {
			set_transient( OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id(), $outcome['remember'], 120 );
		}

		wp_safe_redirect( $this->screen_url( $outcome['args'], true ) );
		exit;
	}

	/**
	 * Does what the posted form asks and says what happened. Only the fields below are read.
	 *
	 * @param array<array-key, mixed> $post The posted fields, without the slashes WordPress added.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	public function run( array $post ): array {
		$operation = isset( $post['magneroseo_op'] ) && is_string( $post['magneroseo_op'] ) ? $post['magneroseo_op'] : '';
		$args      = array();

		foreach ( array_merge( array( 'magneroseo_page', 'magneroseo_order' ), array_keys( self::FILTER_ARGS ) ) as $keep ) {
			if ( isset( $post[ $keep ] ) && is_string( $post[ $keep ] ) && '' !== $post[ $keep ] && strlen( $post[ $keep ] ) <= self::ARG_BYTES ) {
				$args[ $keep ] = $post[ $keep ];
			}
		}

		if ( 'settings' === $operation ) {
			return $this->run_settings( $post );
		}

		if ( 'convert' === $operation ) {
			return $this->run_convert( $post, $args );
		}

		if ( 'bulk' === $operation ) {
			return $this->run_bulk( $post, $args );
		}

		if ( 'clear' === $operation ) {
			$result = $this->log->clear();

			return Management::OK === $result['status']
				? self::result( true, 'ok', __( 'The log was cleared.', 'magnero-seo' ), array() )
				: self::failure( $result['status'], array(), $args );
		}

		if ( 1 === preg_match( '/^delete:([1-9][0-9]{0,18})$/D', $operation, $found ) && null !== RedirectPanel::posted_id( $found[1] ) ) {
			$result = $this->log->delete( (int) $found[1] );

			return Management::OK === $result['status'] ? self::result( true, 'ok', __( 'The address was removed from the log.', 'magnero-seo' ), $args ) : self::failure( $result['status'], array(), $args );
		}

		if ( 1 === preg_match( '/^ignore:([1-9][0-9]{0,18})$/D', $operation, $found ) && null !== RedirectPanel::posted_id( $found[1] ) ) {
			return $this->run_ignore( (int) $found[1], $args );
		}

		return self::result( false, 'unknown', __( 'Nothing was changed: the form did not say what to do.', 'magnero-seo' ), $args );
	}

	/**
	 * Saves the settings form.
	 *
	 * @param array<array-key, mixed> $post The posted fields.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private function run_settings( array $post ): array {
		$fields = array();

		foreach ( MonitorSettings::KEYS as $key ) {
			$value = is_array( $post['magneroseo_notfound'] ?? null ) ? ( $post['magneroseo_notfound'][ $key ] ?? null ) : null;

			if ( is_string( $value ) ) {
				$fields[ $key ] = $value;
			}
		}

		$result = $this->log->save_settings( MonitorSettings::coerce_form( $fields ) );

		if ( SettingsStore::SAVED === $result['status'] ) {
			return self::result( true, 'ok', __( 'The 404 monitor settings were saved.', 'magnero-seo' ), array() );
		}

		$message = match ( $result['status'] ) {
			Management::FORBIDDEN => __( 'You are not allowed to manage the 404 monitor. Nothing was changed.', 'magnero-seo' ),
			SettingsStore::BLOCKED => __( 'The settings cannot be saved: the stored 404 monitor settings were written by a newer version of the plugin, or are damaged. Nothing was changed.', 'magnero-seo' ),
			SettingsStore::INVALID => self::refusal( $result['issues'], __( 'The settings were not saved.', 'magnero-seo' ) ),
			default => __( 'The settings could not be saved. Nothing was changed. Try again in a moment.', 'magnero-seo' ),
		};

		$outcome = self::result( false, (string) $result['status'], $message, array( 'magneroseo_retry' => '1' ) );

		if ( SettingsStore::INVALID === $result['status'] ) {
			$outcome['remember'] = array( 'settings' => array_map( static fn ( string $value ): string => function_exists( 'mb_strcut' ) ? mb_strcut( $value, 0, self::REMEMBER_BYTES, 'UTF-8' ) : substr( $value, 0, self::REMEMBER_BYTES ), $fields ) );
		}

		return $outcome;
	}

	/**
	 * Makes a redirect rule from a logged address.
	 *
	 * @param array<array-key, mixed> $post The posted fields.
	 * @param array<string, string>   $args The address arguments to keep.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private function run_convert( array $post, array $args ): array {
		$id     = RedirectPanel::posted_id( $post['magneroseo_convert_id'] ?? null );
		$fields = array();

		foreach ( Management::CONVERT_FIELDS as $field ) {
			$value = is_array( $post['magneroseo_convert'] ?? null ) ? ( $post['magneroseo_convert'][ $field ] ?? null ) : null;

			if ( is_string( $value ) ) {
				$fields[ $field ] = trim( $value, " \t" );
			}
		}

		if ( null === $id ) {
			return self::result( false, 'invalid_input', __( 'Nothing was changed: the address to convert is not valid.', 'magnero-seo' ), $args );
		}

		if ( isset( $fields['status'] ) && 1 === preg_match( '/^[1-9][0-9]{2}$/D', $fields['status'] ) ) {
			$fields['status'] = (int) $fields['status'];
		}

		$result = $this->log->convert( $id, $fields );

		if ( Management::OK === $result['status'] ) {
			$words = $result['removed']
				? __( 'The redirect rule was created and the address was removed from the log.', 'magnero-seo' )
				: __( 'The redirect rule was created, but the address could not be removed from the log. You can delete it there.', 'magnero-seo' );

			if ( null !== $this->redirects_enabled && true !== ( $this->redirects_enabled )() ) {
				$words .= ' ' . __( 'The Redirects module is off, so the rule sends nobody anywhere until you switch it on.', 'magnero-seo' );
			}

			return self::result( true, 'ok', $words, $args );
		}

		$outcome = self::failure( $result['status'], $result['issues'], array_merge( $args, array( 'magneroseo_convert' => (string) $id ) ) );

		if ( Management::INVALID_INPUT === $result['status'] ) {
			$outcome['args']     = array_merge( $outcome['args'], array( 'magneroseo_retry' => '1' ) );
			$outcome['remember'] = array( 'convert' => array_map( static fn ( mixed $value ): string => function_exists( 'mb_strcut' ) ? mb_strcut( (string) $value, 0, self::REMEMBER_BYTES, 'UTF-8' ) : substr( (string) $value, 0, self::REMEMBER_BYTES ), $fields ) );
		}

		return $outcome;
	}

	/**
	 * Ignores the address of a row for good: the service adds it, exactly, to the ignored addresses of the monitor settings and then removes the row.
	 *
	 * @param int                   $id   The id of the row.
	 * @param array<string, string> $args The address arguments to keep.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private function run_ignore( int $id, array $args ): array {
		$result = $this->log->ignore( $id );

		if ( Management::OK === $result['status'] ) {
			$words = $result['removed']
				? __( 'The address is ignored: it is no longer recorded, and its row was removed from the log.', 'magnero-seo' )
				: __( 'The address is ignored and is no longer recorded, but its row could not be removed from the log. You can delete it there.', 'magnero-seo' );

			return self::result( true, 'ignored', $words, $args );
		}

		$message = match ( $result['status'] ) {
			SettingsStore::BLOCKED => __( 'The address was not ignored: the stored 404 monitor settings were written by a newer version of the plugin, or are damaged. The row stays in the log.', 'magnero-seo' ),
			Management::INVALID_INPUT => self::refusal( $result['issues'], __( 'The address was not ignored.', 'magnero-seo' ) ),
			default => null,
		};

		return null === $message ? self::failure( $result['status'], array(), $args ) : self::result( false, (string) $result['status'], $message, $args );
	}

	/**
	 * Applies a bulk delete to the ticked addresses.
	 *
	 * @param array<array-key, mixed> $post The posted fields.
	 * @param array<string, string>   $args The address arguments to keep.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private function run_bulk( array $post, array $args ): array {
		$ids = array();

		foreach ( is_array( $post['magneroseo_ids'] ?? null ) ? $post['magneroseo_ids'] : array() as $posted ) {
			$id = RedirectPanel::posted_id( $posted );

			if ( null === $id ) {
				return self::result( false, 'invalid_input', __( 'Nothing was changed: the selection is not valid.', 'magnero-seo' ), $args );
			}

			$ids[] = $id;
		}

		if ( ( $post['magneroseo_bulk'] ?? '' ) !== 'delete' ) {
			return self::result( false, 'no_action', __( 'Nothing was changed: choose what to do with the selected addresses.', 'magnero-seo' ), $args );
		}

		if ( array() === $ids ) {
			return self::result( false, 'no_selection', __( 'Nothing was changed: tick the addresses first.', 'magnero-seo' ), $args );
		}

		$result = $this->log->delete_many( $ids );

		if ( Management::OK === $result['status'] ) {
			return self::result(
				true,
				'ok',
				sprintf(
					/* translators: %d: number of addresses */
					_n( '%d address was removed from the log.', '%d addresses were removed from the log.', $result['done'], 'magnero-seo' ),
					$result['done']
				),
				$args
			);
		}

		return self::failure( $result['status'], array(), $args );
	}

	/**
	 * The outcome of a service answer that did not work.
	 *
	 * @param string                $status The status word.
	 * @param array<int, mixed>     $issues The issues of a refused input.
	 * @param array<string, string> $args   The address arguments to keep.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private static function failure( string $status, array $issues, array $args ): array {
		$message = match ( $status ) {
			Management::FORBIDDEN => __( 'You are not allowed to manage the 404 monitor. Nothing was changed.', 'magnero-seo' ),
			'duplicate' => __( 'A redirect rule for this address already exists, so no rule was added and the address stays in the log.', 'magnero-seo' ),
			'not_found' => __( 'That address is no longer in the log. Nothing was changed.', 'magnero-seo' ),
			'schema' => __( 'The 404 tables are not ready, so nothing can be changed yet. Nothing was changed.', 'magnero-seo' ),
			'corrupt' => __( 'A stored row could not be read, so nothing was changed.', 'magnero-seo' ),
			Management::INVALID_INPUT => self::refusal( $issues, __( 'The redirect rule was not created.', 'magnero-seo' ) ),
			default => __( 'The change could not be saved because of a database problem. Nothing was changed. Try again in a moment.', 'magnero-seo' ),
		};

		return self::result( false, '' === $status ? 'failed' : $status, $message, $args );
	}

	/**
	 * The sentence of a refused input: the fixed words of the domain, which never carry the rejected value.
	 *
	 * @param array<int, mixed> $issues The issues.
	 * @param string            $lead   The first sentence.
	 */
	private static function refusal( array $issues, string $lead ): string {
		$texts = array();

		foreach ( $issues as $issue ) {
			if ( is_object( $issue ) && isset( $issue->message ) && is_string( $issue->message ) ) {
				$texts[] = $issue->message;
			}
		}

		return array() === $texts ? $lead . ' ' . __( 'The form is not valid. Nothing was changed.', 'magnero-seo' ) : $lead . ' ' . implode( ' ', $texts ) . ' ' . __( 'Nothing was changed.', 'magnero-seo' );
	}

	/**
	 * Builds an outcome.
	 *
	 * @param bool                  $ok      Whether the change worked.
	 * @param string                $code    A short code of the outcome.
	 * @param string                $message The sentence for the administrator.
	 * @param array<string, string> $args    The address arguments of the page the browser returns to.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private static function result( bool $ok, string $code, string $message, array $args ): array {
		return array(
			'ok'       => $ok,
			'code'     => $code,
			'message'  => $message,
			'args'     => $args,
			'remember' => null,
		);
	}

	// ---------------------------------------------------------------- the page

	/**
	 * Prints the two sections of the 404 screen. Only the screen that is the page reads the log; any other page of the document says where it is.
	 *
	 * @param bool   $active      Whether the 404 screen is the page that was asked for.
	 * @param string $state_word  What the module is doing, in words.
	 * @param string $state_class The badge class of that state.
	 */
	public function render( bool $active, string $state_word, string $state_class ): void {
		$settings = $this->log->settings();
		$on       = Management::OK === $settings['status'] && $settings['settings']->enabled();

		$this->section_open( 'log', __( 'Log', 'magnero-seo' ) );

		if ( $active ) {
			$this->render_log( $on, $state_word, $state_class );
		} else {
			Ui::state( 'empty', __( 'The log is read when you open this screen', 'magnero-seo' ), __( 'Open the 404 monitor from the menu to see the addresses.', 'magnero-seo' ), __( 'Open the 404 monitor', 'magnero-seo' ), $this->screen_url( array() ) );
		}

		echo '</section>';

		$this->section_open( 'settings', __( 'Settings', 'magnero-seo' ) );
		$this->render_settings( $settings, $active, $state_word, $state_class );

		echo '</section>';
	}

	/**
	 * Opens a section of the screen.
	 *
	 * @param string $section The section id.
	 * @param string $label   Its heading.
	 */
	private function section_open( string $section, string $label ): void {
		echo '<section class="magneroseo-section" id="' . esc_attr( $this->navigation->section_dom_id( '404', $section ) ) . '" data-section="' . esc_attr( $section ) . '" data-label="' . esc_attr( $label ) . '"><h3 class="magneroseo-section-title">' . esc_html( $label ) . '</h3>';
	}

	/**
	 * Prints the log section: the conversion form when one was asked for, the table and its buttons.
	 *
	 * @param bool   $on          Whether the monitor is switched on.
	 * @param string $state_word  What the module is doing, in words.
	 * @param string $state_class The badge class of that state.
	 */
	private function render_log( bool $on, string $state_word, string $state_class ): void {
		$order   = self::query_order();
		$page    = max( 1, min( Store::MAX_PAGE_NUMBER, self::query_number( 'magneroseo_page' ) ) );
		$args    = self::filter_args();
		$read    = $this->log->page( $page, self::PAGE_SIZE, $order, self::filter_fields( $args ) );
		$summary = $this->log->summary();
		$kept    = $this->recall( 'convert' );

		$this->render_convert( $kept );
		$this->render_summary( $summary, $on );

		echo '<div class="magneroseo-card magneroseo-log-card"><header><h3>' . esc_html__( '404 monitor', 'magnero-seo' );
		Ui::tip( __( 'Addresses that visitors asked for and that do not exist. Each address is kept once, with how often it was asked for and when it was first and last seen. Only the address itself is stored: no query, visitor address, cookie, referrer or browser name.', 'magnero-seo' ), __( '404 monitor', 'magnero-seo' ), 'magneroseo-404-log-about' );
		echo '</h3><div class="magneroseo-toolbar-group"><span class="magneroseo-badge ' . esc_attr( $state_class ) . '">' . esc_html( $state_word ) . '</span><a class="button" href="' . esc_url( '#' . $this->navigation->section_dom_id( '404', 'settings' ) ) . '">' . esc_html__( 'Settings', 'magnero-seo' ) . '</a></div></header>';

		if ( ! $on ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The monitor is off, so no new address is recorded. Turn it on under Settings. What is already in the log stays until it is deleted or removed by the cleanup.', 'magnero-seo' ) . '</p>';
		}

		$this->render_filters( $args, $order );

		if ( Management::INVALID_INPUT === $read['status'] ) {
			Ui::state( 'error', __( 'This search is not valid', 'magnero-seo' ), self::filter_problem( $read['issues'] ), __( 'Clear the search', 'magnero-seo' ), $this->screen_url( array() ), true );
			echo '</div>';

			return;
		}

		if ( Management::OK !== $read['status'] ) {
			Ui::state( 'error', __( 'The log cannot be read', 'magnero-seo' ), self::log_problem( $read['status'] ), __( 'Reload the screen', 'magnero-seo' ), $this->screen_url( $args ), true );
			echo '</div>';

			return;
		}

		if ( array() === $read['items'] ) {
			$filtered = array() !== $args;

			Ui::state(
				'empty',
				$filtered ? __( 'No address matches this search', 'magnero-seo' ) : ( $page > 1 ? __( 'There are no more addresses on this page', 'magnero-seo' ) : __( 'The log is empty', 'magnero-seo' ) ),
				$filtered ? __( 'Change the search or clear it to see every address.', 'magnero-seo' ) : ( $page > 1 ? __( 'Go back to the first page of the log.', 'magnero-seo' ) : __( 'No address that does not exist has been asked for since the monitor was switched on.', 'magnero-seo' ) ),
				$filtered ? __( 'Clear the search', 'magnero-seo' ) : ( $page > 1 ? __( 'First page', 'magnero-seo' ) : '' ),
				$filtered ? $this->screen_url( array() ) : ( $page > 1 ? $this->list_url( 1, $order ) : '' ),
				true
			);
			echo '</div>';

			return;
		}

		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: page number, 2: number of pages, 3: number of addresses */
				__( 'Page %1$d of %2$d: %3$s addresses. The log is searched, sorted and paged by the server. The hits of an address are counted since it was first seen; they are not a number per day.', 'magnero-seo' ),
				$page,
				max( 1, $read['pages'] ),
				number_format_i18n( (int) $read['total'] )
			)
		) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="magneroseo-notfound-log">';
		$this->form_fields( $page, $order );

		// Clearing the whole log does not depend on a selection, so it is not part of the bar that belongs to the ticked rows (the script hides that bar until a row
		// is ticked); it stays an action of the log form, with the same question.
		echo '<div class="magneroseo-toolbar"><div class="magneroseo-toolbar-group magneroseo-toolbar-end"><button type="submit" class="button button-secondary magneroseo-button-danger" name="magneroseo_op" value="clear" data-magneroseo-confirm="' . esc_attr__( 'Remove every address from the log? This cannot be undone.', 'magnero-seo' ) . '">' . esc_html__( 'Clear the whole log', 'magnero-seo' ) . '</button></div></div>';

		echo '<div class="magneroseo-selectionbar magneroseo-bulk" data-magneroseo-selectionbar="magneroseo-404-table"><label for="magneroseo-notfound-bulk">' . esc_html__( 'For the ticked addresses', 'magnero-seo' ) . '</label> <select id="magneroseo-notfound-bulk" name="magneroseo_bulk"><option value="">' . esc_html__( 'Choose…', 'magnero-seo' ) . '</option><option value="delete">' . esc_html__( 'Delete from the log', 'magnero-seo' ) . '</option></select> ';
		echo '<button type="submit" class="button button-secondary" name="magneroseo_op" value="bulk" data-magneroseo-needs-selection="magneroseo-404-table" data-magneroseo-confirm-if="magneroseo-notfound-bulk:delete" data-magneroseo-confirm="' . esc_attr__( 'Delete the ticked addresses from the log?', 'magnero-seo' ) . '">' . esc_html__( 'Apply', 'magnero-seo' ) . '</button> ';
		echo '<span class="magneroseo-result-count" data-magneroseo-selection-status="magneroseo-404-table" role="status"></span></div>';

		$this->render_table( $read['items'], $order );

		echo '</form>';

		// The foot of the log: the way to the other pages, when there are any.
		$pages = min( (int) $read['pages'], Store::MAX_PAGE_NUMBER );

		if ( $pages > 1 ) {
			echo '<div class="magneroseo-table-footer">';
			Ui::pager( $page, $pages, fn ( int $target ): string => $this->list_url( $target, $order ) );
			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * Prints the hidden fields every form of the log carries: the action, the nonce and the position in the list.
	 *
	 * @param int    $page  The page number.
	 * @param string $order The order word.
	 */
	private function form_fields( int $page, string $order ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
		echo '<input type="hidden" name="magneroseo_page" value="' . esc_attr( (string) $page ) . '" /><input type="hidden" name="magneroseo_order" value="' . esc_attr( $order ) . '" />';

		// The search and the filters the list was read with, so that a change sends the person back to the same place.
		foreach ( self::filter_args() as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}
	}

	/**
	 * Prints the table of one page of the log.
	 *
	 * @param array<int, array<string, mixed>> $items The rows of the page.
	 * @param string                           $order The order word of the list: the column it is sorted by has its heading marked.
	 * @phpstan-param list<EntryView> $items
	 */
	private function render_table( array $items, string $order ): void {
		Ui::table_open( __( 'Addresses of the log on this page', 'magnero-seo' ), 'magneroseo-404-table', 'widefat striped magneroseo-table magneroseo-notfound' );
		echo '<thead><tr><th class="check-column" scope="col"><span class="screen-reader-text">' . esc_html__( 'Select', 'magnero-seo' ) . '</span></th>';
		echo '<th scope="col">' . esc_html__( 'Address', 'magnero-seo' ) . '</th>';

		// The three columns that the log can be sorted by are links to the same list in that order (the log is sorted by the service, not by the page).
		foreach ( array(
			Store::ORDER_HITS   => __( 'Hits', 'magnero-seo' ),
			Store::ORDER_RECENT => __( 'Last seen', 'magnero-seo' ),
			Store::ORDER_FIRST  => __( 'First seen', 'magnero-seo' ),
		) as $choice => $words ) {
			echo '<th scope="col"' . ( $choice === $order ? ' aria-sort="descending"' : '' ) . '><a class="magneroseo-sort" href="' . esc_url( $this->screen_url( array_merge( self::filter_args(), array( 'magneroseo_order' => $choice ) ) ) ) . '">' . esc_html( $words ) . '</a></th>';
		}

		echo '<th scope="col">' . esc_html__( 'Actions', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $items as $entry ) {
			$id = (string) $entry['id'];

			echo '<tr><td class="check-column"><label class="screen-reader-text" for="magneroseo-404-check-' . esc_attr( $id ) . '">' . esc_html(
				sprintf(
					/* translators: %s: the number of a row of the log */
					__( 'Select address %s', 'magnero-seo' ),
					$id
				)
			) . '</label><input type="checkbox" id="magneroseo-404-check-' . esc_attr( $id ) . '" name="magneroseo_ids[]" value="' . esc_attr( $id ) . '" /></td>';

			if ( ! $entry['valid'] ) {
				echo '<td colspan="4"><span class="magneroseo-badge is-danger">' . esc_html__( 'Damaged', 'magnero-seo' ) . '</span> ' . esc_html__( 'This row cannot be read. It can only be deleted.', 'magnero-seo' ) . '</td><td>';
				$this->delete_button( $id );
				echo '</td></tr>';

				continue;
			}

			echo '<td><code>' . esc_html( $entry['path'] ) . '</code></td><td>' . esc_html( $entry['hits'] ) . '</td><td>' . esc_html( $this->local_time( $entry['last_seen_at'] ) ) . '</td><td>' . esc_html( $this->local_time( $entry['first_seen_at'] ) ) . '</td>';
			echo '<td class="magneroseo-row-actions"><a class="button button-small" href="' . esc_url( $this->screen_url( array( 'magneroseo_convert' => $id ) ) ) . '#magneroseo-404-convert">' . esc_html__( 'Create redirect', 'magnero-seo' ) . '</a> ';
			echo '<button type="submit" class="button button-secondary button-small" name="magneroseo_op" value="ignore:' . esc_attr( $id ) . '" data-magneroseo-confirm="' . esc_attr__( 'Ignore this address? It will no longer be recorded, and its row is removed from the log.', 'magnero-seo' ) . '">' . esc_html__( 'Ignore', 'magnero-seo' ) . '</button> ';

			$this->delete_button( $id );

			echo '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
	}

	/**
	 * The numbers above the log: how many addresses it holds, how many were last seen within a day, a week and a month, and how many are past the
	 * retention (the next cleanup removes them). Real counts of addresses at this moment, from the service; the counter of an address is cumulative since
	 * its first time, so no number here is a count of requests in a window and nothing is a rate. A count that cannot be read is left out.
	 *
	 * @param array<string, mixed> $summary The answer of the service: a status, the counts and the retention.
	 * @param bool                 $on      Whether the monitor is switched on.
	 */
	private function render_summary( array $summary, bool $on ): void {
		$counts = Management::OK === ( $summary['status'] ?? '' ) && is_array( $summary['counts'] ?? null ) ? $summary['counts'] : null;
		$days   = is_array( $summary['retention'] ?? null ) ? (int) ( $summary['retention']['ttl_days'] ?? 0 ) : 0;

		Ui::metrics_open();

		if ( null !== $counts ) {
			Ui::metric( __( 'Addresses in the log', 'magnero-seo' ), number_format_i18n( (int) ( $counts['rows'] ?? 0 ) ), __( 'Each address is kept once, with one counter since it was first seen.', 'magnero-seo' ) );
			Ui::metric( __( 'Seen in the last day', 'magnero-seo' ), number_format_i18n( (int) ( $counts['seen_1_day'] ?? 0 ) ), __( 'Addresses whose last visit was in this window, not visits.', 'magnero-seo' ) );
			Ui::metric( __( 'Seen in the last 7 days', 'magnero-seo' ), number_format_i18n( (int) ( $counts['seen_7_days'] ?? 0 ) ) );
			Ui::metric( __( 'Seen in the last 30 days', 'magnero-seo' ), number_format_i18n( (int) ( $counts['seen_30_days'] ?? 0 ) ) );
			Ui::metric(
				__( 'Past the retention', 'magnero-seo' ),
				number_format_i18n( (int) ( $counts['expiring'] ?? 0 ) ),
				$days > 0 ? sprintf(
					/* translators: %d: number of days */
					_n( 'Not seen for %d day: the next cleanup removes them.', 'Not seen for %d days: the next cleanup removes them.', $days, 'magnero-seo' ),
					$days
				) : ''
			);
		}

		if ( $days > 0 ) {
			Ui::metric(
				__( 'Kept for', 'magnero-seo' ),
				sprintf(
					/* translators: %d: number of days */
					_n( '%d day', '%d days', $days, 'magnero-seo' ),
					$days
				),
				__( 'An address is removed when it was not seen for this long.', 'magnero-seo' )
			);
		}

		Ui::metric( __( 'Monitor', 'magnero-seo' ), $on ? __( 'On', 'magnero-seo' ) : __( 'Off', 'magnero-seo' ), $on ? __( 'New addresses are recorded.', 'magnero-seo' ) : __( 'No new address is recorded.', 'magnero-seo' ), $on ? 'success' : 'warning' );
		Ui::metrics_close();
	}

	/**
	 * The search and the filters of the log: a GET form, so a search is an address that can be shared and the back button works. The server reads the log
	 * with them, a page at a time. Every filter is optional and they work together; the order of the list is kept.
	 *
	 * @param array<string, string> $args  The arguments of the address that are on now.
	 * @param string                $order The order word of the list.
	 */
	private function render_filters( array $args, string $order ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" id="' . esc_attr( self::FILTER_FORM ) . '" class="magneroseo-toolbar"><div class="magneroseo-toolbar-group">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $this->navigation->slug( '404' ) ) . '" />';

		if ( Store::ORDER_RECENT !== $order ) {
			echo '<input type="hidden" name="magneroseo_order" value="' . esc_attr( $order ) . '" />';
		}

		echo '<span class="magneroseo-search"><label class="screen-reader-text" for="magneroseo-notfound-search">' . esc_html__( 'Search the addresses', 'magnero-seo' ) . '</label>';
		echo '<input type="search" id="magneroseo-notfound-search" name="magneroseo_q" value="' . esc_attr( $args['magneroseo_q'] ?? '' ) . '" maxlength="128" placeholder="' . esc_attr__( 'Search the addresses', 'magnero-seo' ) . '" autocomplete="off" /></span> ';
		echo '<label class="screen-reader-text" for="magneroseo-notfound-min">' . esc_html__( 'Smallest number of hits', 'magnero-seo' ) . '</label>';
		echo '<input type="number" class="small-text" id="magneroseo-notfound-min" name="magneroseo_min" value="' . esc_attr( $args['magneroseo_min'] ?? '' ) . '" min="1" max="' . esc_attr( (string) LogFilter::MAX_MIN_HITS ) . '" step="1" placeholder="' . esc_attr__( 'Hits at least', 'magnero-seo' ) . '" /> ';
		echo '<label class="screen-reader-text" for="magneroseo-notfound-seen">' . esc_html__( 'Last seen', 'magnero-seo' ) . '</label>';
		echo '<select id="magneroseo-notfound-seen" name="magneroseo_seen">';

		$seen_now = $args['magneroseo_seen'] ?? '';

		foreach ( array(
			''    => __( 'Last seen at any time', 'magnero-seo' ),
			'1'   => __( 'Seen in the last day', 'magnero-seo' ),
			'7'   => __( 'Seen in the last 7 days', 'magnero-seo' ),
			'30'  => __( 'Seen in the last 30 days', 'magnero-seo' ),
			'90'  => __( 'Seen in the last 90 days', 'magnero-seo' ),
			'365' => __( 'Seen in the last year', 'magnero-seo' ),
		) as $value => $words ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . ( (string) $value === $seen_now ? ' selected="selected"' : '' ) . '>' . esc_html( $words ) . '</option>';
		}

		echo '</select> <button type="submit" class="button">' . esc_html__( 'Search', 'magnero-seo' ) . '</button>';

		if ( array() !== $args ) {
			echo ' <a class="magneroseo-link" href="' . esc_url( $this->screen_url( Store::ORDER_RECENT === $order ? array() : array( 'magneroseo_order' => $order ) ) ) . '">' . esc_html__( 'Clear the search', 'magnero-seo' ) . '</a>';
		}

		echo '</div></form>';
	}

	/**
	 * The arguments of the address that ask for a search or a filter of the log: only the known ones, each only when it is a short text. Read only, to
	 * choose what to show; the log filter judges them strictly and a change is never made from the address.
	 *
	 * @return array<string, string>
	 */
	private static function filter_args(): array {
		$args = array();

		foreach ( array_keys( self::FILTER_ARGS ) as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation: the arguments only choose what to show and nothing is changed by them.
			$value = isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? wp_strip_all_tags( wp_unslash( $_GET[ $name ] ) ) : null;

			if ( is_string( $value ) && '' !== trim( $value, " \t" ) && strlen( $value ) <= self::ARG_BYTES ) {
				$args[ $name ] = $value;
			}
		}

		return $args;
	}

	/**
	 * The fields of the log filter that the arguments of the address ask for, in the types the filter reads.
	 *
	 * @param array<string, string> $args The arguments of the address (see filter_args()).
	 * @return array<array-key, mixed>
	 */
	private static function filter_fields( array $args ): array {
		$fields = array();

		foreach ( self::FILTER_ARGS as $name => $field ) {
			if ( isset( $args[ $name ] ) ) {
				$fields[ $field ] = $args[ $name ];
			}
		}

		return LogFilter::coerce( $fields );
	}

	/**
	 * The sentence of a search that was not valid: what the log filter said, in its own fixed words.
	 *
	 * @param array<int, mixed> $issues The issues.
	 */
	private static function filter_problem( array $issues ): string {
		$texts = array();

		foreach ( $issues as $issue ) {
			if ( is_object( $issue ) && isset( $issue->message ) && is_string( $issue->message ) ) {
				$texts[] = $issue->message;
			}
		}

		return array() === $texts ? __( 'The search or one of the filters is not valid, so no address is shown.', 'magnero-seo' ) : implode( ' ', $texts );
	}

	/**
	 * Prints the delete button of a row.
	 *
	 * @param string $id The row id.
	 */
	private function delete_button( string $id ): void {
		echo '<button type="submit" class="button button-secondary button-small magneroseo-button-danger" name="magneroseo_op" value="delete:' . esc_attr( $id ) . '" data-magneroseo-confirm="' . esc_attr__( 'Remove this address from the log?', 'magnero-seo' ) . '">' . esc_html__( 'Delete', 'magnero-seo' ) . '</button>';
	}

	/**
	 * Prints the form that makes a redirect rule from the address the page URL names. Nothing is printed without such an address.
	 *
	 * @param array<string, string>|null $kept What was typed in a refused form, once.
	 */
	private function render_convert( ?array $kept ): void {
		$id = self::query_number( 'magneroseo_convert' );

		if ( $id < 1 ) {
			return;
		}

		$read = $this->log->entry( $id );

		// The detail of one address, as the original design lays out its redirect dialog: a heading with its sentence, the fields and a foot with the buttons.
		// A dialog that is a card on the page without the script. The address is asked for by a link (and shown again after a refusal), and the marker below
		// says so to the script, which opens the dialog; the dialog is never opened from the address itself.
		echo '<span hidden data-magneroseo-initial-layer="magneroseo-404-convert"></span>';

		if ( Management::OK !== $read['status'] || null === $read['entry'] || ! $read['entry']['valid'] ) {
			Ui::layer_open( 'magneroseo-404-convert', __( 'Create a redirect', 'magnero-seo' ) );
			echo '<p class="magneroseo-note">' . esc_html__( 'That address is no longer in the log.', 'magnero-seo' ) . '</p>';
			Ui::layer_close();

			return;
		}

		$target = $kept['target'] ?? '';
		$status = $kept['status'] ?? '301';
		$mode   = $kept['query_mode'] ?? MatchRule::QUERY_IGNORE;

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->form_fields( max( 1, self::query_number( 'magneroseo_page' ) ), self::query_order() );
		echo '<input type="hidden" name="magneroseo_convert_id" value="' . esc_attr( (string) $id ) . '" />';

		// The form holds the whole dialog (a form cannot be opened inside the body of a layer and closed in its foot).
		Ui::layer_open( 'magneroseo-404-convert', __( 'Create a redirect', 'magnero-seo' ) );

		echo '<p class="description">' . esc_html__( 'The rule is exact and in force at once. When it is created the address is removed from the log.', 'magnero-seo' ) . '</p>';

		if ( null !== $kept ) {
			echo '<p class="magneroseo-field-error" role="alert">' . esc_html__( 'The redirect was not created. Check the fields below and try again.', 'magnero-seo' ) . '</p>';
		}

		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Source', 'magnero-seo' ) . '</th><td><code>' . esc_html( $read['entry']['path'] ) . '</code></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-convert-target">' . esc_html__( 'Target', 'magnero-seo' ) . '</label></th><td><input type="text" class="large-text" id="magneroseo-convert-target" name="magneroseo_convert[target]" value="' . esc_attr( $target ) . '" autocomplete="off" spellcheck="false" /><p class="description">' . esc_html__( 'A path of this site such as /new-page/, or a full http(s) address. Leave it empty only for a 410.', 'magnero-seo' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-convert-status">' . esc_html__( 'Status', 'magnero-seo' ) . '</label></th><td><select id="magneroseo-convert-status" name="magneroseo_convert[status]">';

		foreach ( array(
			'301' => __( '301 Moved permanently', 'magnero-seo' ),
			'302' => __( '302 Found', 'magnero-seo' ),
			'307' => __( '307 Temporary redirect', 'magnero-seo' ),
			'308' => __( '308 Permanent redirect', 'magnero-seo' ),
			'410' => __( '410 Gone (no target)', 'magnero-seo' ),
		) as $value => $words ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . ( (string) $value === $status ? ' selected="selected"' : '' ) . '>' . esc_html( $words ) . '</option>';
		}

		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-convert-mode">' . esc_html__( 'Query handling', 'magnero-seo' ) . '</label></th><td><select id="magneroseo-convert-mode" name="magneroseo_convert[query_mode]">';

		foreach ( array(
			MatchRule::QUERY_IGNORE          => __( 'Ignore the query and drop it', 'magnero-seo' ),
			MatchRule::QUERY_IGNORE_AND_PASS => __( 'Ignore the query and pass it on to the target', 'magnero-seo' ),
		) as $value => $words ) {
			echo '<option value="' . esc_attr( $value ) . '"' . ( $value === $mode ? ' selected="selected"' : '' ) . '>' . esc_html( $words ) . '</option>';
		}

		echo '</select></td></tr></table>';

		Ui::layer_foot();

		echo '<p class="magneroseo-actions"><a class="button" href="' . esc_url( $this->screen_url( array() ) ) . '">' . esc_html__( 'Cancel', 'magnero-seo' ) . '</a><button type="submit" class="button button-primary" name="magneroseo_op" value="convert">' . esc_html__( 'Create the redirect', 'magnero-seo' ) . '</button></p>';

		Ui::layer_close( true );

		echo '</form>';
	}

	/**
	 * Prints the settings section: what the monitor does, and the form.
	 *
	 * @param array{status: string, settings: MonitorSettings, blocked: string|null, scheduled: bool} $settings    The settings and the schedule.
	 * @param bool                                                                                    $active      Whether the 404 screen is the page.
	 * @param string                                                                                  $state_word  What the module is doing.
	 * @param string                                                                                  $state_class The badge class of that state.
	 */
	private function render_settings( array $settings, bool $active, string $state_word, string $state_class ): void {
		$values  = $settings['settings'];
		$blocked = null !== $settings['blocked'];
		$kept    = $active ? $this->recall( 'settings' ) : null;

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Monitoring', 'magnero-seo' );
		Ui::tip( __( 'The monitor is off until you turn it on. While it is on, a visit that ends in a 404 is counted under its address. Visits of crawlers and scripts, files a browser asks for on its own and addresses that may hold personal data are left out. A change of the switch applies from the next page view.', 'magnero-seo' ), __( 'Monitoring', 'magnero-seo' ), 'magneroseo-404-monitor-about' );
		echo '</h3><span class="magneroseo-badge ' . esc_attr( $state_class ) . '">' . esc_html( $state_word ) . '</span></header>';

		if ( $blocked ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored 404 monitor settings were written by a newer version of the plugin, or are damaged. They are not changed from here.', 'magnero-seo' ) . '</p></div>';
		}

		if ( Management::OK !== $settings['status'] ) {
			Ui::state( 'locked', __( 'You are not allowed to manage the 404 monitor', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ), '', '', true );
			echo '</div>';

			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="magneroseo-notfound-settings">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
		echo '<h4>' . esc_html__( 'What is recorded', 'magnero-seo' ) . '</h4><table class="form-table" role="presentation">';

		$this->check_row( 'enabled', __( 'Monitor', 'magnero-seo' ), $this->kept_flag( $kept, 'enabled', $values->enabled() ), __( 'Count addresses that end in a 404.', 'magnero-seo' ), $settings['scheduled'] ? __( 'The hourly cleanup is scheduled.', 'magnero-seo' ) : __( 'The hourly cleanup is scheduled while the monitor is on.', 'magnero-seo' ) );
		$this->number_row( 'ttl_days', __( 'Keep for (days)', 'magnero-seo' ), $kept['ttl_days'] ?? (string) $values->ttl_days(), MonitorSettings::TTL_DAYS_MIN, MonitorSettings::TTL_DAYS_MAX, __( 'An address that was not seen for this many days is removed by the cleanup.', 'magnero-seo' ) );
		$this->number_row( 'max_rows', __( 'Most addresses', 'magnero-seo' ), $kept['max_rows'] ?? (string) $values->max_rows(), MonitorSettings::MAX_ROWS_MIN, MonitorSettings::MAX_ROWS_MAX, __( 'The log never holds more addresses than this. When it is full, the oldest are removed to make room.', 'magnero-seo' ) );
		echo '</table><h4>' . esc_html__( 'What is left out', 'magnero-seo' ) . '</h4><table class="form-table" role="presentation">';

		$this->check_row( 'exclude_bots', __( 'Crawlers', 'magnero-seo' ), $this->kept_flag( $kept, 'exclude_bots', $values->exclude_bots() ), __( 'Leave out visits of crawlers and scripts.', 'magnero-seo' ), __( 'Decided from the browser name of the visit, which is never stored.', 'magnero-seo' ) );
		$this->list_row( 'exclude_extensions', __( 'Excluded file types', 'magnero-seo' ), $kept['exclude_extensions'] ?? implode( "\n", $values->exclude_extensions() ), __( 'One file extension per line, without the dot, for example jpg. Addresses that end in one of them are not recorded.', 'magnero-seo' ) );
		$this->list_row( 'exclude_paths', __( 'Excluded paths', 'magnero-seo' ), $kept['exclude_paths'] ?? implode( "\n", $values->exclude_paths() ), __( 'One path per line, starting with a slash, for example /wp-content/. Addresses that start with one of them are not recorded.', 'magnero-seo' ) );
		$this->list_row( 'exclude_patterns', __( 'Excluded patterns', 'magnero-seo' ), $kept['exclude_patterns'] ?? implode( "\n", $values->exclude_patterns() ), __( 'One regular expression per line, matched against the path. Without delimiters; no spaces, no #, no (* ; at most 256 bytes and 10 lines. An expression that does not compile is refused.', 'magnero-seo' ) );
		$this->list_row( 'ignore_paths', __( 'Ignored addresses', 'magnero-seo' ), $kept['ignore_paths'] ?? implode( "\n", $values->ignore_paths() ), __( 'One address per line, starting with a slash, for example /old-page/. Only that exact address is left out; an address that merely starts with it is still recorded. Use Ignore in the log to add one, and remove a line to record the address again. At most 200 addresses.', 'magnero-seo' ) );

		echo '</table><div class="magneroseo-card-foot"><button type="submit" class="button button-primary" name="magneroseo_op" value="settings"' . ( $blocked ? ' disabled="disabled"' : '' ) . '>' . esc_html__( 'Save the monitor settings', 'magnero-seo' ) . '</button></div>';
		echo '<p class="description">' . esc_html__( 'Changing an exclusion does not remove what was already recorded. Delete those addresses from the log if you do not want them.', 'magnero-seo' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'The hits of an address are counted since it was first seen. An address stays while it keeps being seen: the cleanup removes an address only when it was not seen for the number of days above, and, when the log is full, the addresses that were seen longest ago go first.', 'magnero-seo' ) . '</p></form></div>';
	}

	/**
	 * Whether a flag of the settings form is ticked: what a refused form had when there is one, else the stored value.
	 *
	 * @param array<string, string>|null $kept   What was typed in a refused form, or null.
	 * @param string                     $key    The setting.
	 * @param bool                       $stored The stored value.
	 */
	private function kept_flag( ?array $kept, string $key, bool $stored ): bool {
		return null === $kept ? $stored : '1' === ( $kept[ $key ] ?? '0' );
	}

	/**
	 * A checkbox row of the settings form, with a hidden zero so that an unticked box is posted as false.
	 *
	 * @param string $key     The setting.
	 * @param string $label   The row label.
	 * @param bool   $checked Whether the box is ticked.
	 * @param string $words   The words beside the box.
	 * @param string $help    The note under it.
	 */
	private function check_row( string $key, string $label, bool $checked, string $words, string $help ): void {
		$name = 'magneroseo_notfound[' . $key . ']';

		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><input type="hidden" name="' . esc_attr( $name ) . '" value="0" /><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . ( $checked ? ' checked="checked"' : '' ) . ' /> ' . esc_html( $words ) . '</label><p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * A whole number row of the settings form.
	 *
	 * @param string $key   The setting.
	 * @param string $label The row label.
	 * @param string $value The value shown.
	 * @param int    $min   The smallest value.
	 * @param int    $max   The largest value.
	 * @param string $help  The note under it.
	 */
	private function number_row( string $key, string $label, string $value, int $min, int $max, string $help ): void {
		$id = 'magneroseo-notfound-' . $key;

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><input type="number" class="small-text" id="' . esc_attr( $id ) . '" name="magneroseo_notfound[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '" min="' . esc_attr( (string) $min ) . '" max="' . esc_attr( (string) $max ) . '" step="1" /><p class="description">' . esc_html( $help ) . ' ' . esc_html(
			sprintf(
				/* translators: 1: smallest value, 2: largest value */
				__( 'A whole number from %1$d to %2$d.', 'magnero-seo' ),
				$min,
				$max
			)
		) . '</p></td></tr>';
	}

	/**
	 * A text area row of the settings form, one entry per line.
	 *
	 * @param string $key   The setting.
	 * @param string $label The row label.
	 * @param string $value The text shown.
	 * @param string $help  The note under it.
	 */
	private function list_row( string $key, string $label, string $value, string $help ): void {
		$id = 'magneroseo-notfound-' . $key;

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><textarea class="large-text code" id="' . esc_attr( $id ) . '" name="magneroseo_notfound[' . esc_attr( $key ) . ']" rows="5" spellcheck="false" autocomplete="off" autocapitalize="none">' . esc_textarea( $value ) . '</textarea><p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	// ---------------------------------------------------------------- small pieces

	/**
	 * What a refused form had in it, once: only when the address says that a refusal sent the browser here, and dropped as it is read.
	 *
	 * @param string $form Which form: convert or settings.
	 * @return array<string, string>|null
	 */
	private function recall( string $form ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A flag in the address that only asks the page to show the form again; nothing is changed by it.
		if ( ! isset( $_GET['magneroseo_retry'] ) ) {
			return null;
		}

		$key  = OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id();
		$kept = get_transient( $key );

		if ( ! is_array( $kept ) || ! is_array( $kept[ $form ] ?? null ) ) {
			return null;
		}

		delete_transient( $key );

		$values = array();

		foreach ( $kept[ $form ] as $field => $text ) {
			if ( is_string( $field ) && is_string( $text ) ) {
				$values[ $field ] = $text;
			}
		}

		return $values;
	}

	/**
	 * A stored UTC time in the time zone of the site, for people.
	 *
	 * @param string $utc An exact UTC "Y-m-d H:i:s" text.
	 */
	private function local_time( string $utc ): string {
		$local = RedirectPanel::utc_to_local( $utc, wp_timezone() );

		return '' === $local ? $utc : str_replace( 'T', ' ', $local );
	}

	/**
	 * The sentence for a log that could not be read.
	 *
	 * @param string $status The status word of the service.
	 */
	private static function log_problem( string $status ): string {
		return match ( $status ) {
			Management::FORBIDDEN => __( 'You are not allowed to manage the 404 monitor.', 'magnero-seo' ),
			'schema' => __( 'The 404 tables are not ready, so no address can be shown yet.', 'magnero-seo' ),
			'corrupt' => __( 'The log could not be read because a stored row is damaged.', 'magnero-seo' ),
			default => __( 'The log could not be read because of a database problem. Try again in a moment.', 'magnero-seo' ),
		};
	}

	/**
	 * The address of one page of the log in one order.
	 *
	 * @param int    $page  The page number.
	 * @param string $order The order word.
	 */
	private function list_url( int $page, string $order ): string {
		return $this->screen_url(
			array_merge(
				self::filter_args(),
				array(
					'magneroseo_page'  => (string) $page,
					'magneroseo_order' => $order,
				)
			)
		);
	}

	/**
	 * The address of the 404 screen.
	 *
	 * @param array<string, string> $args    The arguments to add.
	 * @param bool                  $updated Whether the address is where a change sends the browser: WordPress then shows the messages that were kept for it.
	 */
	private function screen_url( array $args, bool $updated = false ): string {
		$args['page'] = $this->navigation->slug( '404' );

		if ( $updated ) {
			$args['settings-updated'] = 'true';
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * A whole number of the address, read only: digits only, 0 when absent or anything else.
	 *
	 * @param string $key The argument.
	 */
	private static function query_number( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation: the number only chooses what to show and nothing is changed by it.
		$value = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : null;

		return RedirectPanel::posted_id( $value ) ?? 0;
	}

	/**
	 * The order of the list the address asks for: one of the Store::ORDER_ words, the newest by default.
	 */
	private static function query_order(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation: the word only chooses the order of the list and is compared with a closed list.
		$value = isset( $_GET['magneroseo_order'] ) && is_string( $_GET['magneroseo_order'] ) ? sanitize_key( wp_unslash( $_GET['magneroseo_order'] ) ) : '';

		return in_array( $value, array( Store::ORDER_HITS, Store::ORDER_FIRST ), true ) ? (string) $value : Store::ORDER_RECENT;
	}
}
