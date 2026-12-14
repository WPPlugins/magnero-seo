<?php
/**
 * The rule management of the Redirects screen: the list, the form and the buttons.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Redirects\Auto\Settings as AutoSettings;
use MagneroSEO\Domain\Redirects\Export\ServerRules;
use MagneroSEO\Domain\Redirects\ListQuery;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Schedule;
use MagneroSEO\Infrastructure\WordPress\Redirects\AutoSettingsStore;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;

/**
 * The rules section of the Redirects screen: the list (20 per page, keyset), the form that adds or changes a rule and the buttons that switch,
 * delete or bulk-change rules. A thin screen over Management; run() reads one posted form and words the result.
 *
 * - Writes are POSTs to admin-post.php (action "magneroseo_redirect_rules"): the permission of the redirect rules (the closure the bootstrap hands in, the
 *   same one the management service asks; manage_options when none is given), POST only (a GET with a nonce is refused) and the nonce, then
 *   only the known fields, as text. The answer is a settings message and a redirect back; opening the screen never writes.
 * - The rules are read only when the Redirects screen is the page; another screen says where they are.
 * - The list is searched, filtered and ordered by the server (a GET form: a search is an address that can be shared), with real counts above it and a
 *   cursor under it; "select all" selects the rows of the page that is shown, never rows that were not read.
 * - The settings of the automatic redirects (off by default) are one more form of the screen (the operation "auto" of the same action); the download of the
 *   server rules (Apache or nginx text) is a posted form with an action and a nonce of its own, sends a file, and never writes to a server.
 * - The screen sits inside the settings form, and a form cannot hold a form: every control belongs to a form printed after it (render_forms()) through
 *   its "form" attribute, and none of them is a setting.
 * - The form of a rule and the download of the server rules are dialogs (Ui::layer_open()): cards on the page without the script, layers with it. A rule that
 *   the address asks for (to change it, or to show a refused form again) is announced to the script with a marker (data-magneroseo-initial-layer), which opens it.
 * - A refused form is kept for two minutes per user (OwnedData::FORM_TRANSIENT_PREFIX) so the page can show what was typed. The schedule is typed in
 *   the time zone of the site and stored in UTC.
 *
 * @phpstan-import-type RuleView from Management
 */
final class RedirectPanel {

	/**
	 * The admin-post action, which is also the action of the nonce.
	 */
	public const ACTION = 'magneroseo_redirect_rules';

	/**
	 * The most rules one page of the list holds.
	 */
	public const PAGE_SIZE = 20;

	/**
	 * The admin-post action of the download of the server rules, which is also the action of its nonce.
	 */
	public const EXPORT_ACTION = 'magneroseo_redirect_export';

	/**
	 * The id of the form that holds the buttons of the list, of the form of the rule, of the search and filter form of the list (a GET), of the form of the
	 * automatic redirect settings and of the form of the download of the server rules.
	 */
	public const LIST_FORM   = 'magneroseo-rules-form';
	public const RULE_FORM   = 'magneroseo-rule-form';
	public const FILTER_FORM = 'magneroseo-rules-filter';
	public const AUTO_FORM   = 'magneroseo-rules-auto';
	public const EXPORT_FORM = 'magneroseo-rules-export';

	/**
	 * The most bytes of one posted field that is kept for the form that is shown again after a refusal.
	 */
	private const REMEMBER_BYTES = 4096;

	/**
	 * The arguments of the address that ask for a search, a filter, an order or the page after a cursor, and the field of the list query each one is: the
	 * server reads the list with them, so a search is a link that can be shared and the back button works.
	 */
	private const FILTER_ARGS = array(
		'magneroseo_q'      => 'search',
		'magneroseo_status' => 'status',
		'magneroseo_type'   => 'match_type',
		'magneroseo_state'  => 'state',
		'magneroseo_usage'  => 'usage',
		'magneroseo_days'   => 'hit_within_days',
		'magneroseo_order'  => 'order',
		'magneroseo_cursor' => 'after',
	);

	/**
	 * The most bytes of one argument of a search or a filter that is looked at or kept.
	 */
	private const ARG_BYTES = 256;

	/**
	 * The screens and their page slugs.
	 *
	 * @var AdminNavigation
	 */
	private AdminNavigation $navigation;

	/**
	 * Gives true while the current person may manage the redirect rules.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * Creates the panel.
	 *
	 * @param Management            $rules The management service of the redirect rules.
	 * @param Closure|null          $can   Gives true while the current person may manage the rules: the same closure the service was given; manage_options when null.
	 * @param RedirectCsvPanel|null $csv   The redirect rule file layer (upload, preview and download of a CSV file); without it the screen has no file section and the rules work as before.
	 */
	public function __construct( private readonly Management $rules, ?Closure $can = null, private readonly ?RedirectCsvPanel $csv = null ) {
		$this->navigation = new AdminNavigation();
		$this->can        = $can ?? static fn (): bool => current_user_can( 'manage_options' );
	}

	/**
	 * Hooks the form targets: the changes of the rules and the download of the server rules.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_' . self::EXPORT_ACTION, array( $this, 'download' ) );

		$this->csv?->register();
	}

	// ---------------------------------------------------------------- the form target

	/**
	 * The form target: one change, then back to the screen with a message.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the redirect rules.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes a rule.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Rules are changed with the forms of the Redirects screen only.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		// Tags are stripped but percent-encoding is kept: run() reads the fields it knows, as text, and a URL pattern must reach the service as typed.
		$post = map_deep( wp_unslash( $_POST ), 'wp_strip_all_tags' );

		// A regex pattern may carry PCRE syntax with "<" and ">" (named groups, lookbehinds), which wp_strip_all_tags() would strip; validate its printable ASCII bytes at the read instead.
		if ( is_array( $post ) && is_array( $post['magneroseo_rule'] ?? null ) && 'regex' === ( $post['magneroseo_rule']['match_type'] ?? null ) && isset( $_POST['magneroseo_rule']['source'] ) && is_string( $_POST['magneroseo_rule']['source'] ) ) {
			$post['magneroseo_rule']['source'] = (string) filter_var(
				wp_unslash( $_POST['magneroseo_rule']['source'] ),
				FILTER_CALLBACK,
				array( 'options' => array( self::class, 'sanitize_regex_pattern' ) )
			);
		}

		$outcome = $this->run( is_array( $post ) ? $post : array(), wp_timezone() );

		add_settings_error( SettingsRepository::OPTION, 'magneroseo_redirect_' . $outcome['code'], $outcome['message'], $outcome['ok'] ? 'success' : 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		if ( null !== $outcome['remember'] ) {
			set_transient( OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id(), $outcome['remember'], 120 );
		}

		wp_safe_redirect( $this->screen_url( $outcome['args'], true ) );
		exit;
	}

	/**
	 * The form target of the download: reads one part of the rules as Apache or nginx text and sends it as a file. Nothing is changed and nothing is
	 * written to a server: the text is for the administrator to read and paste by hand. The permission, the method and the nonce are those of the other
	 * forms of the screen; the format and the cursor are judged by the service.
	 */
	public function download(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the redirect rules.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'The server rules are downloaded with the form of the Redirects screen only.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::EXPORT_ACTION );

		$post   = map_deep( wp_unslash( $_POST ), 'wp_strip_all_tags' );
		$format = isset( $post['magneroseo_format'] ) && is_string( $post['magneroseo_format'] ) ? $post['magneroseo_format'] : '';
		$after  = self::posted_id( $post['magneroseo_export_after'] ?? null ) ?? 0;
		$made   = $this->rules->export_server_rules( $format, $after );

		if ( Management::OK !== $made['status'] ) {
			add_settings_error( SettingsRepository::OPTION, 'magneroseo_redirect_export', self::export_problem( $made['status'] ), 'error' );
			set_transient( 'settings_errors', get_settings_errors(), 30 );
			wp_safe_redirect( $this->screen_url( array(), true ) );
			exit;
		}

		nocache_headers();
		header( 'Content-Type: ' . $made['mime'] );
		header( 'Content-Disposition: attachment; filename="' . $made['filename'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $made['content'] ) );

		echo $made['content']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A plain text server configuration attachment with nosniff, never a page: HTML escaping would break the rules.
		exit;
	}

	/**
	 * Does what the posted form asks and says what happened. The posted array is whatever the browser sent; only the fields below are read.
	 *
	 * @param array<array-key, mixed> $post The posted fields, without the slashes WordPress added.
	 * @param DateTimeZone            $zone The time zone the schedule of a rule is typed in.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	public function run( array $post, DateTimeZone $zone ): array {
		$operation = isset( $post['magneroseo_op'] ) && is_string( $post['magneroseo_op'] ) ? $post['magneroseo_op'] : '';
		$args      = self::kept_args( $post );

		if ( 'save' === $operation ) {
			return $this->run_save( $post, $zone, $args );
		}

		if ( 'auto' === $operation ) {
			return $this->run_auto( $post, $args );
		}

		if ( 'bulk' === $operation ) {
			return $this->run_bulk( $post, $args );
		}

		if ( 1 === preg_match( '/^(delete|enable|disable):([1-9][0-9]{0,18})$/D', $operation, $found ) && null !== self::posted_id( $found[2] ) ) {
			$id = (int) $found[2];

			if ( 'delete' === $found[1] ) {
				return self::outcome( $this->rules->delete( $id ), array(), $args, __( 'The rule was deleted.', 'magnero-seo' ) );
			}

			return self::outcome( $this->rules->set_enabled( $id, 'enable' === $found[1] ), array(), $args, 'enable' === $found[1] ? __( 'The rule was switched on.', 'magnero-seo' ) : __( 'The rule was switched off.', 'magnero-seo' ) );
		}

		return self::result( false, 'unknown', __( 'Nothing was changed: the form did not say what to do.', 'magnero-seo' ), $args );
	}

	/**
	 * Saves the rule form: a new rule, or the changes of the rule whose id the form carries.
	 *
	 * @param array<array-key, mixed> $post The posted fields.
	 * @param DateTimeZone            $zone The time zone of the schedule.
	 * @param array<string, string>   $args The address arguments to keep.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private function run_save( array $post, DateTimeZone $zone, array $args ): array {
		$fields = array();

		foreach ( Management::FIELDS as $field ) {
			$value = is_array( $post['magneroseo_rule'] ?? null ) ? ( $post['magneroseo_rule'][ $field ] ?? null ) : null;

			if ( is_string( $value ) ) {
				$fields[ $field ] = $value;
			}
		}

		$id    = self::posted_id( $post['magneroseo_rule_id'] ?? null );
		$input = Management::coerce_form( $fields );

		foreach ( array( 'starts_at', 'ends_at' ) as $bound ) {
			if ( isset( $input[ $bound ] ) && is_string( $input[ $bound ] ) ) {
				$input[ $bound ] = self::local_to_utc( $input[ $bound ], $zone ) ?? $input[ $bound ];
			}
		}

		$result = $id > 0 ? $this->rules->update( $id, $input ) : $this->rules->create( $input );
		$ok     = Management::OK === $result['status'];
		$words  = $id > 0 ? __( 'The rule was saved.', 'magnero-seo' ) : __( 'The rule was added.', 'magnero-seo' );

		if ( $ok ) {
			return self::outcome( $result, array(), $args, $words );
		}

		// The form comes back with what was typed in it.
		$back = $id > 0 ? array( 'magneroseo_edit' => (string) $id ) : array( 'magneroseo_new' => '1' );
		$kept = array( 'rule' => array_map( static fn ( string $value ): string => function_exists( 'mb_strcut' ) ? mb_strcut( $value, 0, self::REMEMBER_BYTES, 'UTF-8' ) : substr( $value, 0, self::REMEMBER_BYTES ), $fields ) );

		$outcome             = self::outcome( $result, $result['issues'], array_merge( $args, $back, array( 'magneroseo_retry' => '1' ) ), $words );
		$outcome['remember'] = $kept;

		return $outcome;
	}

	/**
	 * Saves the settings of the automatic redirects. A checkbox that is not ticked posts nothing, so the three flags are read as false when they are
	 * missing; the status is the one posted. The service judges the whole input strictly and writes it against the bytes it read.
	 *
	 * @param array<array-key, mixed> $post The posted fields.
	 * @param array<string, string>   $args The address arguments to keep.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private function run_auto( array $post, array $args ): array {
		$posted = is_array( $post['magneroseo_auto'] ?? null ) ? $post['magneroseo_auto'] : array();
		$fields = array();

		foreach ( array( 'enabled', 'posts', 'terms' ) as $flag ) {
			$fields[ $flag ] = is_string( $posted[ $flag ] ?? null ) ? $posted[ $flag ] : '0';
		}

		if ( is_string( $posted['status'] ?? null ) ) {
			$fields['status'] = $posted['status'];
		}

		$result = $this->rules->save_auto_settings( AutoSettings::coerce_form( $fields ) );

		if ( AutoSettingsStore::SAVED === $result['status'] ) {
			return self::result( true, 'auto_saved', __( 'The automatic redirect settings were saved.', 'magnero-seo' ), $args );
		}

		$message = match ( $result['status'] ) {
			Management::FORBIDDEN => __( 'You are not allowed to manage the redirect rules. Nothing was changed.', 'magnero-seo' ),
			Management::UNAVAILABLE => __( 'The automatic redirect settings are not available on this site. Nothing was changed.', 'magnero-seo' ),
			AutoSettingsStore::BLOCKED => __( 'The stored settings of the automatic redirects are of a newer version or cannot be read, so they were not changed.', 'magnero-seo' ),
			AutoSettingsStore::STALE => __( 'The settings were changed by someone else just now. Reload the screen and try again.', 'magnero-seo' ),
			AutoSettingsStore::INVALID => self::auto_refusal( $result['issues'] ),
			default => __( 'The settings could not be saved. Nothing was changed. Try again in a moment.', 'magnero-seo' ),
		};

		return self::result( false, 'auto_' . $result['status'], $message, $args );
	}

	/**
	 * Applies a bulk operation to the ticked rules.
	 *
	 * @param array<array-key, mixed> $post The posted fields.
	 * @param array<string, string>   $args The address arguments to keep.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private function run_bulk( array $post, array $args ): array {
		$choice = isset( $post['magneroseo_bulk'] ) && is_string( $post['magneroseo_bulk'] ) ? $post['magneroseo_bulk'] : '';
		$ids    = array();

		foreach ( is_array( $post['magneroseo_ids'] ?? null ) ? $post['magneroseo_ids'] : array() as $posted ) {
			$id = self::posted_id( $posted );

			if ( null === $id || $id < 1 ) {
				return self::result( false, 'invalid_input', __( 'Nothing was changed: the selection is not valid.', 'magnero-seo' ), $args );
			}

			$ids[] = $id;
		}

		if ( ! in_array( $choice, array( Management::BULK_DELETE, Management::BULK_ENABLE, Management::BULK_DISABLE ), true ) ) {
			return self::result( false, 'no_action', __( 'Nothing was changed: choose what to do with the selected rules.', 'magnero-seo' ), $args );
		}

		if ( array() === $ids ) {
			return self::result( false, 'no_selection', __( 'Nothing was changed: tick the rules first.', 'magnero-seo' ), $args );
		}

		$result = $this->rules->bulk( $choice, $ids );

		if ( Management::OK === $result['status'] ) {
			return self::result(
				true,
				'ok',
				sprintf(
					/* translators: %d: number of rules */
					_n( 'Done for %d rule.', 'Done for %d rules.', $result['done'], 'magnero-seo' ),
					$result['done']
				),
				$args
			);
		}

		if ( array() !== $result['failed'] && $result['done'] > 0 ) {
			return self::result(
				false,
				$result['status'],
				sprintf(
					/* translators: 1: number of rules that were changed, 2: number of rules that were not */
					__( 'Done for %1$d rules; %2$d could not be changed.', 'magnero-seo' ),
					$result['done'],
					count( $result['failed'] )
				),
				$args
			);
		}

		return self::outcome( $result, array(), $args, '' );
	}

	/**
	 * The outcome of a service answer.
	 *
	 * @param array<string, mixed>  $result  The answer: it has a "status" word and may have a "marker" word.
	 * @param array<int, mixed>     $issues  The issues of a refused input.
	 * @param array<string, string> $args    The address arguments to keep.
	 * @param string                $success What to say when it worked.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private static function outcome( array $result, array $issues, array $args, string $success ): array {
		$status = (string) ( $result['status'] ?? '' );

		if ( Management::OK === $status ) {
			return self::result( true, 'ok', $success, $args );
		}

		$message = match ( $status ) {
			Management::FORBIDDEN => __( 'You are not allowed to manage the redirect rules. Nothing was changed.', 'magnero-seo' ),
			'duplicate' => __( 'A rule with the same source, match type and query settings already exists. Nothing was changed.', 'magnero-seo' ),
			'not_found' => __( 'That rule no longer exists. Nothing was changed.', 'magnero-seo' ),
			'schema' => __( 'The redirect tables are not ready, so rules cannot be changed yet. Nothing was changed.', 'magnero-seo' ),
			'corrupt' => __( 'A stored rule could not be read, so nothing was changed. Delete that rule and add it again.', 'magnero-seo' ),
			Management::INVALID_INPUT => self::refusal( $issues ),
			default => __( 'The change could not be saved because of a database problem. Nothing was changed. Try again in a moment.', 'magnero-seo' ),
		};

		return self::result( false, '' === $status ? 'failed' : $status, $message, $args );
	}

	/**
	 * The sentence of a refused input: what the domain said, in its own fixed words, which never carry the rejected value.
	 *
	 * @param array<int, mixed> $issues The issues.
	 */
	private static function refusal( array $issues ): string {
		$texts = array();

		foreach ( $issues as $issue ) {
			if ( is_object( $issue ) && isset( $issue->message ) && is_string( $issue->message ) ) {
				$texts[] = $issue->message;
			}
		}

		if ( array() === $texts ) {
			return __( 'The rule was not saved: the form is not valid. Nothing was changed.', 'magnero-seo' );
		}

		/* translators: %s: the reasons the rule was refused */
		return sprintf( __( 'The rule was not saved. %s Nothing was changed.', 'magnero-seo' ), implode( ' ', $texts ) );
	}

	/**
	 * The sentence of a refused input of the automatic redirect settings: what the domain said, in its own fixed words.
	 *
	 * @param array<int, mixed> $issues The issues.
	 */
	private static function auto_refusal( array $issues ): string {
		$texts = array();

		foreach ( $issues as $issue ) {
			if ( is_object( $issue ) && isset( $issue->message ) && is_string( $issue->message ) ) {
				$texts[] = $issue->message;
			}
		}

		if ( array() === $texts ) {
			return __( 'The settings were not saved: the form is not valid. Nothing was changed.', 'magnero-seo' );
		}

		/* translators: %s: the reasons the settings were refused */
		return sprintf( __( 'The settings were not saved. %s Nothing was changed.', 'magnero-seo' ), implode( ' ', $texts ) );
	}

	/**
	 * The sentence for a download of the server rules that could not be made.
	 *
	 * @param string $status The status word of the service.
	 */
	private static function export_problem( string $status ): string {
		return match ( $status ) {
			Management::FORBIDDEN => __( 'You are not allowed to manage the redirect rules.', 'magnero-seo' ),
			Management::INVALID_INPUT => __( 'The download was not made: choose Apache or nginx and, if you give one, a rule number.', 'magnero-seo' ),
			Management::NO_HOME => __( 'The download was not made: the address of this site cannot be read.', 'magnero-seo' ),
			'schema' => __( 'The redirect tables are not ready, so no server rules can be made yet.', 'magnero-seo' ),
			'corrupt' => __( 'The server rules could not be made because a stored rule is damaged.', 'magnero-seo' ),
			default => __( 'The server rules could not be made because of a database problem. Try again in a moment.', 'magnero-seo' ),
		};
	}

	/**
	 * The arguments of the address that a change sends the browser back to: the position in the plain list (the id cursor) and the search, the filters,
	 * the order and the cursor of the filtered list, each one only when it was posted as a short text. They are judged again when the list is read, so
	 * nothing is trusted here: they only keep the person where they were.
	 *
	 * @param array<array-key, mixed> $post The posted fields.
	 * @return array<string, string>
	 */
	private static function kept_args( array $post ): array {
		$args   = array();
		$cursor = self::posted_id( $post['magneroseo_after'] ?? null );

		if ( null !== $cursor && $cursor > 0 ) {
			$args['magneroseo_after'] = (string) $cursor;
		}

		foreach ( array_keys( self::FILTER_ARGS ) as $name ) {
			$value = $post[ $name ] ?? null;

			if ( is_string( $value ) && '' !== $value && strlen( $value ) <= self::ARG_BYTES ) {
				$args[ $name ] = $value;
			}
		}

		return $args;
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
	 * Prints the first section of the Redirects screen: the list, and the form that adds or changes a rule. Only the screen that is the page
	 * reads the rules; any other page of the document says where they are.
	 *
	 * @param bool $active    Whether the Redirects screen is the page that was asked for.
	 * @param bool $module_on Whether the Redirects module is switched on.
	 */
	public function render_rules( bool $active, bool $module_on ): void {
		echo '<section class="magneroseo-section" id="' . esc_attr( $this->navigation->section_dom_id( 'redirects', 'rules' ) ) . '" data-section="rules" data-label="' . esc_attr__( 'Rules', 'magnero-seo' ) . '"><h3 class="magneroseo-section-title">' . esc_html__( 'Rules', 'magnero-seo' ) . '</h3>';

		if ( ! $active ) {
			Ui::state( 'empty', __( 'The rules are listed when you open this screen', 'magnero-seo' ), __( 'Open Redirects from the menu to see them.', 'magnero-seo' ), __( 'Open Redirects', 'magnero-seo' ), $this->screen_url( array() ) );
			echo '</section>';

			return;
		}

		$after    = self::query_id( 'magneroseo_after' );
		$args     = self::filter_args();
		$filtered = array() !== $args;
		$summary  = $this->rules->summary();
		$issues   = array();

		// The plain list is by id, a page at a time with the id of the last rule as the cursor; a search, a filter or an order is read by the keyset cursor
		// the page before gave. Both are read by the server, a page at a time, and neither counts a total it cannot afford.
		if ( $filtered ) {
			$page        = $this->rules->search( self::list_fields( $args ), self::PAGE_SIZE );
			$issues      = $page['issues'];
			$next_after  = null;
			$next_cursor = $page['next_cursor'];
		} else {
			$page        = $this->rules->page( $after, self::PAGE_SIZE );
			$next_after  = $page['next_after'];
			$next_cursor = null;
		}

		// A rule that is being changed, or a form that came back refused, is the first thing on the screen, as a detail would be over the list.
		$editor_first = self::query_id( 'magneroseo_edit' ) > 0 || self::retrying();

		if ( $editor_first ) {
			$this->render_editor( $this->prefill() );
		}

		$this->render_metrics( $summary, $module_on );

		echo '<div class="magneroseo-card magneroseo-rules-card"><header><h3>' . esc_html__( 'Redirect rules', 'magnero-seo' );
		Ui::tip( __( 'A rule sends a visitor from an old address on this site to a new one, or answers it as gone. Search and filter the list, then change what you find. A rule that is switched off or outside its schedule sends nobody anywhere.', 'magnero-seo' ), __( 'Redirect rules', 'magnero-seo' ), 'magneroseo-rules-about' );
		echo '</h3>';

		// While a rule is on the screen, a new one is asked for with the plain address of the screen. Otherwise the dialog of the form opens from this button, and
		// without the script the link leads to the form where it stands on the page.
		if ( $editor_first ) {
			echo '<a class="button button-primary" href="' . esc_url( $this->screen_url( array() ) . '#magneroseo-rule-editor' ) . '">' . esc_html__( 'Add a rule', 'magnero-seo' ) . '</a>';
		} else {
			echo '<a class="button button-primary" href="#magneroseo-rule-editor" data-magneroseo-fallback>' . esc_html__( 'Add a rule', 'magnero-seo' ) . '</a>';

			Ui::layer_button( 'magneroseo-rule-editor', __( 'Add a rule', 'magnero-seo' ), 'button button-primary' );
		}

		echo '</header>';

		if ( ! $module_on ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The Redirects module is off, so no rule answers a visit yet. You can still add and change rules here.', 'magnero-seo' ) . '</p>';
		}

		$this->render_filters( $args );

		if ( Management::INVALID_INPUT === $page['status'] ) {
			Ui::state( 'error', __( 'This search is not valid', 'magnero-seo' ), self::filter_problem( $issues ), __( 'Clear the search', 'magnero-seo' ), $this->screen_url( array() ), true );
			echo '</div>';
		} elseif ( Management::OK !== $page['status'] ) {
			Ui::state( 'error', __( 'The rules cannot be read', 'magnero-seo' ), self::list_problem( $page['status'] ), __( 'Reload the screen', 'magnero-seo' ), $this->screen_url( $args ), true );
			echo '</div>';
		} elseif ( array() === $page['items'] ) {
			Ui::state(
				'empty',
				$filtered ? __( 'No rule matches this search', 'magnero-seo' ) : ( $after > 0 ? __( 'There are no more rules after this point', 'magnero-seo' ) : __( 'No rules yet', 'magnero-seo' ) ),
				$filtered ? __( 'Change the search or clear it to see every rule.', 'magnero-seo' ) : ( $after > 0 ? __( 'Go back to the first rules.', 'magnero-seo' ) : __( 'Add the first rule with the Add a rule button.', 'magnero-seo' ) ),
				$filtered ? __( 'Clear the search', 'magnero-seo' ) : ( $after > 0 ? __( 'First rules', 'magnero-seo' ) : '' ),
				$filtered || $after > 0 ? $this->screen_url( array() ) : '',
				true
			);

			echo '</div>';
		} else {
			$this->render_bulk_bar();
			$this->render_table( $page['items'], $args );

			// The foot of the list: what is on this page (a count the server can give) and the way to the other pages. The list is read by cursor, so
			// there is no range of numbers and no number of pages here.
			echo '<div class="magneroseo-table-footer"><p class="magneroseo-result-count">' . esc_html(
				sprintf(
					/* translators: %d: number of redirect rules on the page that is shown */
					_n( '%d rule on this page', '%d rules on this page', count( $page['items'] ), 'magnero-seo' ),
					count( $page['items'] )
				)
			) . '</p>';

			if ( $filtered ) {
				$this->render_cursor_pager( $args, $next_cursor );
			} else {
				$this->render_pager( $after, $next_after );
			}

			echo '</div></div>';
		}

		if ( ! $editor_first ) {
			$this->render_editor( $this->prefill() );
		}

		$this->render_auto( $module_on );
		$this->render_export();
		$this->csv?->render();

		echo '</section>';
	}

	/**
	 * Prints the real forms the controls of the rules section belong to. They are printed after the settings form, because a form cannot hold a
	 * form; each holds the action, the nonce and the position in the list, and nothing the user can see.
	 */
	public function render_forms(): void {
		$cursor = self::query_id( 'magneroseo_after' );
		$args   = self::filter_args();

		foreach ( array( self::LIST_FORM, self::RULE_FORM, self::AUTO_FORM ) as $id ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $id ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';

			if ( $cursor > 0 ) {
				echo '<input type="hidden" name="magneroseo_after" value="' . esc_attr( (string) $cursor ) . '" />';
			}

			// The search, the filters, the order and the cursor the list was read with, so that a change sends the person back to the same place.
			foreach ( $args as $name => $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
			}

			echo '</form>';
		}

		// The search and the filters of the list: a form that only reads (GET), so a search is an address that can be shared.
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" id="' . esc_attr( self::FILTER_FORM ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $this->navigation->slug( 'redirects' ) ) . '" />';
		echo '</form>';

		// The download of the server rules: a posted form with its own action and nonce; it changes nothing.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( self::EXPORT_FORM ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::EXPORT_ACTION ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::EXPORT_ACTION ) ) . '" />';
		echo '</form>';

		// The forms of the rule file layer (upload, preview, discard, download), after the settings form like the ones above.
		$this->csv?->render_forms();
	}

	/**
	 * Prints the table of one page of rules.
	 *
	 * @param array<int, array<string, mixed>> $items The rules of the page, as the service gives them.
	 * @param array<string, string>            $args  The arguments of the address that are on now.
	 * @phpstan-param list<RuleView> $items
	 */
	private function render_table( array $items, array $args ): void {
		// The heading of the hits is a link to the same list in the order of most hits first, and a second visit puts the order back. The cursor is
		// dropped: another order is another list, read from its first page.
		$by_hits   = ListQuery::ORDER_HITS === ( $args['magneroseo_order'] ?? '' );
		$sort_args = $args;

		unset( $sort_args['magneroseo_cursor'], $sort_args['magneroseo_order'] );

		if ( ! $by_hits ) {
			$sort_args['magneroseo_order'] = ListQuery::ORDER_HITS;
		}

		Ui::table_open( __( 'Redirect rules on this page', 'magnero-seo' ), 'magneroseo-rules-table', 'widefat striped magneroseo-table magneroseo-rules' );
		echo '<thead><tr>';
		echo '<th class="check-column" scope="col"><span class="screen-reader-text">' . esc_html__( 'Select', 'magnero-seo' ) . '</span></th>';

		foreach ( array(
			__( 'Source', 'magnero-seo' ),
			__( 'Target', 'magnero-seo' ),
			__( 'Status', 'magnero-seo' ),
		) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}

		echo '<th scope="col"' . ( $by_hits ? ' aria-sort="descending"' : '' ) . '><a class="magneroseo-sort" href="' . esc_url( $this->screen_url( $sort_args ) ) . '">' . esc_html__( 'Hits', 'magnero-seo' ) . '</a></th>';

		foreach ( array(
			__( 'State', 'magnero-seo' ),
			__( 'Actions', 'magnero-seo' ),
		) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $items as $rule ) {
			$this->render_row( $rule );
		}

		echo '</tbody>';
		Ui::table_close();
	}

	/**
	 * The numbers above the list: how many rules there are and how many are in force, waiting for their start, past their end, switched off and never hit
	 * (real counts of the table at this moment, from the service), and whether the module is on. A count that cannot be read is left out, never replaced by
	 * a guess, and no number here is a rate: the hits of a rule are cumulative.
	 *
	 * @param array<string, mixed> $summary   The answer of the service: a status and the counts.
	 * @param bool                 $module_on Whether the Redirects module is switched on.
	 */
	private function render_metrics( array $summary, bool $module_on ): void {
		$counts = Management::OK === ( $summary['status'] ?? '' ) && is_array( $summary['counts'] ?? null ) ? $summary['counts'] : null;

		Ui::metrics_open();

		if ( null !== $counts ) {
			Ui::metric( __( 'Rules', 'magnero-seo' ), (string) ( $counts['total'] ?? 0 ), __( 'Every rule of the site, counted now.', 'magnero-seo' ) );
			Ui::metric( __( 'In force', 'magnero-seo' ), (string) ( $counts['active'] ?? 0 ), __( 'Switched on and inside their schedule.', 'magnero-seo' ) );
			Ui::metric( __( 'Not started', 'magnero-seo' ), (string) ( $counts['scheduled'] ?? 0 ), __( 'Switched on, waiting for their start.', 'magnero-seo' ) );
			Ui::metric( __( 'Ended', 'magnero-seo' ), (string) ( $counts['expired'] ?? 0 ), __( 'Past their end, so they send nobody anywhere.', 'magnero-seo' ) );
			Ui::metric( __( 'Off', 'magnero-seo' ), (string) ( $counts['disabled'] ?? 0 ) );
			Ui::metric( __( 'Never hit', 'magnero-seo' ), (string) ( $counts['never_hit'] ?? 0 ), __( 'No visit has used them yet. Hits are counted since a rule was made; they are not a number per day.', 'magnero-seo' ) );
		}

		Ui::metric( __( 'Redirects module', 'magnero-seo' ), $module_on ? __( 'On', 'magnero-seo' ) : __( 'Off', 'magnero-seo' ), $module_on ? '' : __( 'No rule answers a visit while it is off.', 'magnero-seo' ), $module_on ? 'success' : 'warning' );
		Ui::metrics_close();
	}

	/**
	 * The search and the filters of the list. The controls belong to the GET form that is printed after the settings form (FILTER_FORM), so a search is
	 * an address that can be shared and the back button works; the server reads the list with them, a page at a time. Every filter is optional and they
	 * work together.
	 *
	 * @param array<string, string> $args The arguments of the address that are on now.
	 */
	private function render_filters( array $args ): void {
		echo '<div class="magneroseo-toolbar"><div class="magneroseo-toolbar-group">';
		echo '<span class="magneroseo-search"><label class="screen-reader-text" for="magneroseo-rules-search">' . esc_html__( 'Search the rules', 'magnero-seo' ) . '</label>';
		echo '<input type="search" id="magneroseo-rules-search" name="magneroseo_q" value="' . esc_attr( $args['magneroseo_q'] ?? '' ) . '" form="' . esc_attr( self::FILTER_FORM ) . '" maxlength="128" placeholder="' . esc_attr__( 'Search the source or the target', 'magnero-seo' ) . '" autocomplete="off" /></span>';

		// The first row is the search and the state of the rules; the rest of the filters and the order are one step further, and open when one of them is on.
		$this->filter_select(
			'magneroseo_state',
			__( 'State', 'magnero-seo' ),
			array(
				''                         => __( 'Any state', 'magnero-seo' ),
				ListQuery::STATE_ACTIVE    => __( 'In force', 'magnero-seo' ),
				ListQuery::STATE_SCHEDULED => __( 'Not started', 'magnero-seo' ),
				ListQuery::STATE_EXPIRED   => __( 'Ended', 'magnero-seo' ),
				ListQuery::STATE_DISABLED  => __( 'Off', 'magnero-seo' ),
			),
			$args
		);

		echo '<button type="submit" class="button" form="' . esc_attr( self::FILTER_FORM ) . '">' . esc_html__( 'Search', 'magnero-seo' ) . '</button>';

		if ( array() !== $args ) {
			echo ' <a class="magneroseo-link" href="' . esc_url( $this->screen_url( array() ) ) . '">' . esc_html__( 'Clear the search', 'magnero-seo' ) . '</a>';
		}

		// The server rules are one dialog away from the list: the controls of the download belong to its own form, so the dialog needs no address of its own.
		echo '</div><div class="magneroseo-toolbar-group magneroseo-toolbar-end">';

		Ui::layer_link( 'magneroseo-server-rules', __( 'Server rules', 'magnero-seo' ) );

		echo '</div></div>';

		$more_on = array() !== array_intersect_key( $args, array_flip( array( 'magneroseo_status', 'magneroseo_type', 'magneroseo_usage', 'magneroseo_days', 'magneroseo_order' ) ) );

		echo '<details class="magneroseo-details"' . ( $more_on ? ' open="open"' : '' ) . '><summary>' . esc_html__( 'More filters', 'magnero-seo' ) . '</summary><div class="magneroseo-toolbar-group">';

		$this->filter_select(
			'magneroseo_status',
			__( 'Status', 'magnero-seo' ),
			array(
				''    => __( 'Any status', 'magnero-seo' ),
				'301' => '301',
				'302' => '302',
				'307' => '307',
				'308' => '308',
				'410' => '410',
			),
			$args
		);
		$this->filter_select(
			'magneroseo_type',
			__( 'Match type', 'magnero-seo' ),
			array(
				''                     => __( 'Any match type', 'magnero-seo' ),
				MatchRule::EXACT       => __( 'Exact path', 'magnero-seo' ),
				MatchRule::STARTS_WITH => __( 'Path starts with', 'magnero-seo' ),
				MatchRule::ENDS_WITH   => __( 'Path ends with', 'magnero-seo' ),
				MatchRule::CONTAINS    => __( 'Path contains', 'magnero-seo' ),
				MatchRule::REGEX       => __( 'Regular expression', 'magnero-seo' ),
			),
			$args
		);
		$this->filter_select(
			'magneroseo_usage',
			__( 'Hits', 'magnero-seo' ),
			array(
				''                     => __( 'Any number of hits', 'magnero-seo' ),
				ListQuery::USAGE_NEVER => __( 'Never hit', 'magnero-seo' ),
				ListQuery::USAGE_HIT   => __( 'Hit at least once', 'magnero-seo' ),
			),
			$args
		);
		$this->filter_select(
			'magneroseo_days',
			__( 'Last hit', 'magnero-seo' ),
			array(
				''    => __( 'Last hit at any time', 'magnero-seo' ),
				'7'   => __( 'Hit in the last 7 days', 'magnero-seo' ),
				'30'  => __( 'Hit in the last 30 days', 'magnero-seo' ),
				'90'  => __( 'Hit in the last 90 days', 'magnero-seo' ),
				'365' => __( 'Hit in the last year', 'magnero-seo' ),
			),
			$args
		);
		$this->filter_select(
			'magneroseo_order',
			__( 'Order', 'magnero-seo' ),
			array(
				''                        => __( 'Oldest first', 'magnero-seo' ),
				ListQuery::ORDER_ID_DESC  => __( 'Newest first', 'magnero-seo' ),
				ListQuery::ORDER_HITS     => __( 'Most hits first', 'magnero-seo' ),
				ListQuery::ORDER_LAST_HIT => __( 'Hit most recently first', 'magnero-seo' ),
				ListQuery::ORDER_CREATED  => __( 'Made most recently first', 'magnero-seo' ),
				ListQuery::ORDER_UPDATED  => __( 'Changed most recently first', 'magnero-seo' ),
			),
			$args
		);

		echo '<button type="submit" class="button" form="' . esc_attr( self::FILTER_FORM ) . '">' . esc_html__( 'Search', 'magnero-seo' ) . '</button>';
		echo '</div></details>';
	}

	/**
	 * One select of the filters of the list.
	 *
	 * @param string                    $name    The argument of the address, which is also the name of the control.
	 * @param string                    $label   The label, read by a screen reader.
	 * @param array<int|string, string> $choices Value to words (a value of digits is a whole number key in PHP); the empty value is "no filter".
	 * @param array<string, string>     $args    The arguments of the address that are on now.
	 */
	private function filter_select( string $name, string $label, array $choices, array $args ): void {
		$id      = str_replace( '_', '-', $name );
		$current = $args[ $name ] ?? '';

		echo '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" form="' . esc_attr( self::FILTER_FORM ) . '">';

		foreach ( $choices as $value => $words ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . ( (string) $value === $current ? ' selected="selected"' : '' ) . '>' . esc_html( $words ) . '</option>';
		}

		echo '</select> ';
	}

	/**
	 * Prints one row of the table.
	 *
	 * @param array<string, mixed> $rule The rule, as the service gives it.
	 * @phpstan-param RuleView $rule
	 */
	private function render_row( array $rule ): void {
		$id    = $rule['id'];
		$label = sprintf(
			/* translators: %d: the number of a redirect rule */
			__( 'Select rule %d', 'magnero-seo' ),
			$id
		);

		echo '<tr data-magneroseo-state="' . ( true === ( $rule['enabled'] ?? false ) ? 'on' : 'off' ) . '"><td class="check-column"><label class="screen-reader-text" for="magneroseo-rule-check-' . esc_attr( (string) $id ) . '">' . esc_html( $label ) . '</label><input type="checkbox" id="magneroseo-rule-check-' . esc_attr( (string) $id ) . '" name="magneroseo_ids[]" value="' . esc_attr( (string) $id ) . '" form="' . esc_attr( self::LIST_FORM ) . '" /></td>';

		if ( ! $rule['valid'] ) {
			echo '<td colspan="5"><span class="magneroseo-badge is-danger">' . esc_html__( 'Damaged', 'magnero-seo' ) . '</span> ' . esc_html(
				sprintf(
					/* translators: %d: the number of a redirect rule */
					__( 'Rule %d is stored in a form this version cannot read. It can only be deleted.', 'magnero-seo' ),
					$id
				)
			) . '</td><td>';

			$this->action_button( 'delete:' . $id, __( 'Delete', 'magnero-seo' ), true );

			echo '</td></tr>';

			return;
		}

		echo '<td><code>' . esc_html( $rule['source'] ) . '</code><br /><span class="description">' . esc_html( $this->source_note( $rule ) ) . '</span></td>';
		echo '<td>' . ( '' === $rule['target'] ? '<span class="description">' . esc_html__( 'None (gone)', 'magnero-seo' ) . '</span>' : '<code>' . esc_html( $rule['target'] ) . '</code>' ) . '</td>';
		echo '<td><span class="magneroseo-badge">' . esc_html( (string) $rule['status'] ) . '</span></td>';
		echo '<td>' . esc_html( $rule['hits'] ) . ( null === $rule['last_hit_at'] ? '' : '<br /><span class="description">' . esc_html( $this->local_time( $rule['last_hit_at'] ) ) . '</span>' ) . '</td>';
		echo '<td><span class="magneroseo-badge ' . esc_attr( self::state_class( $rule['state'] ) ) . '">' . esc_html( self::state_word( $rule['state'] ) ) . '</span>';

		foreach ( $this->schedule_notes( $rule ) as $note ) {
			echo '<br /><span class="description">' . esc_html( $note ) . '</span>';
		}

		echo '</td>';
		echo '<td class="magneroseo-row-actions"><a class="button button-small" href="' . esc_url( $this->screen_url( array( 'magneroseo_edit' => (string) $id ) ) ) . '#magneroseo-rule-editor">' . esc_html__( 'Edit', 'magnero-seo' ) . '</a> ';

		$this->action_button( ( $rule['enabled'] ? 'disable:' : 'enable:' ) . $id, $rule['enabled'] ? __( 'Switch off', 'magnero-seo' ) : __( 'Switch on', 'magnero-seo' ), false );

		echo ' ';

		$this->action_button( 'delete:' . $id, __( 'Delete', 'magnero-seo' ), true );

		echo '</td></tr>';
	}

	/**
	 * Prints one button of a row: it belongs to the list form and names the operation.
	 *
	 * @param string $operation The value of magneroseo_op, such as delete:12.
	 * @param string $label     The words on the button.
	 * @param bool   $danger    Whether the operation deletes: the script asks first.
	 */
	private function action_button( string $operation, string $label, bool $danger ): void {
		echo '<button type="submit" class="button button-secondary button-small' . ( $danger ? ' magneroseo-button-danger' : '' ) . '" name="magneroseo_op" value="' . esc_attr( $operation ) . '" form="' . esc_attr( self::LIST_FORM ) . '"' . ( $danger ? ' data-magneroseo-confirm="' . esc_attr__( 'Delete this rule? This cannot be undone.', 'magnero-seo' ) . '"' : '' ) . '>' . esc_html( $label ) . '</button>';
	}

	/**
	 * The bulk bar under the table.
	 */
	private function render_bulk_bar(): void {
		echo '<div class="magneroseo-selectionbar magneroseo-bulk" data-magneroseo-selectionbar="magneroseo-rules-table"><label for="magneroseo-rules-bulk">' . esc_html__( 'For the ticked rules', 'magnero-seo' ) . '</label> <select id="magneroseo-rules-bulk" name="magneroseo_bulk" form="' . esc_attr( self::LIST_FORM ) . '">';
		echo '<option value="">' . esc_html__( 'Choose…', 'magnero-seo' ) . '</option>';
		echo '<option value="' . esc_attr( Management::BULK_ENABLE ) . '">' . esc_html__( 'Switch on', 'magnero-seo' ) . '</option>';
		echo '<option value="' . esc_attr( Management::BULK_DISABLE ) . '">' . esc_html__( 'Switch off', 'magnero-seo' ) . '</option>';
		echo '<option value="' . esc_attr( Management::BULK_DELETE ) . '">' . esc_html__( 'Delete', 'magnero-seo' ) . '</option>';
		echo '</select> <button type="submit" class="button button-secondary" name="magneroseo_op" value="bulk" form="' . esc_attr( self::LIST_FORM ) . '" data-magneroseo-needs-selection="magneroseo-rules-table" data-magneroseo-confirm-if="magneroseo-rules-bulk:' . esc_attr( Management::BULK_DELETE ) . '" data-magneroseo-confirm="' . esc_attr__( 'Delete the ticked rules? This cannot be undone.', 'magnero-seo' ) . '">' . esc_html__( 'Apply', 'magnero-seo' ) . '</button> ';
		echo '<span class="magneroseo-result-count" data-magneroseo-selection-status="magneroseo-rules-table" role="status"></span></div>';
	}

	/**
	 * Prints the links under the list: to the first page when this is not it, and to the next page when there is one.
	 *
	 * @param int      $after      The cursor of this page.
	 * @param int|null $next_after The cursor of the next page, null when there is none.
	 */
	private function render_pager( int $after, ?int $next_after ): void {
		if ( $after < 1 && null === $next_after ) {
			return;
		}

		echo '<nav class="magneroseo-pager" aria-label="' . esc_attr__( 'Pages of rules', 'magnero-seo' ) . '">';

		if ( $after > 0 ) {
			echo '<a class="button button-small" href="' . esc_url( $this->screen_url( array() ) ) . '">' . esc_html__( 'First rules', 'magnero-seo' ) . '</a> ';
		}

		if ( null !== $next_after ) {
			echo '<a class="button button-small" href="' . esc_url( $this->screen_url( array( 'magneroseo_after' => (string) $next_after ) ) ) . '">' . esc_html__( 'Next rules', 'magnero-seo' ) . '</a>';
		}

		echo '</nav>';
	}

	/**
	 * Prints the links under a searched or filtered list: to the first page when this is not it, and to the next page when there is one. Both keep the
	 * search, the filters and the order; the next page is asked with the cursor the page gave.
	 *
	 * @param array<string, string> $args        The arguments of the address that are on now.
	 * @param string|null           $next_cursor The cursor of the next page, null when there is none.
	 */
	private function render_cursor_pager( array $args, ?string $next_cursor ): void {
		$first = $args;

		unset( $first['magneroseo_cursor'] );

		if ( ! isset( $args['magneroseo_cursor'] ) && null === $next_cursor ) {
			return;
		}

		echo '<nav class="magneroseo-pager" aria-label="' . esc_attr__( 'Pages of rules', 'magnero-seo' ) . '">';

		if ( isset( $args['magneroseo_cursor'] ) ) {
			echo '<a class="button button-small" href="' . esc_url( $this->screen_url( $first ) ) . '">' . esc_html__( 'First rules', 'magnero-seo' ) . '</a> ';
		}

		if ( null !== $next_cursor ) {
			echo '<a class="button button-small" href="' . esc_url( $this->screen_url( array_merge( $first, array( 'magneroseo_cursor' => $next_cursor ) ) ) ) . '">' . esc_html__( 'Next rules', 'magnero-seo' ) . '</a>';
		}

		echo '</nav>';
	}

	/**
	 * Prints the card of the automatic redirects: the opt-in (off by default), what it covers, the status it answers with, and what it does and does not do.
	 * The controls belong to the form of the settings of the automatic redirects (AUTO_FORM). A stored document that is of a newer version or cannot be read
	 * is shown as that, with the controls off, because it is never overwritten.
	 *
	 * @param bool $module_on Whether the Redirects module is switched on.
	 */
	private function render_auto( bool $module_on ): void {
		$read = $this->rules->auto_settings();

		echo '<div class="magneroseo-card" id="magneroseo-auto-redirects"><h3>' . esc_html__( 'Automatic redirects', 'magnero-seo' );
		Ui::tip( __( 'When you change the address of a published post, page or term, Magnero SEO can add the redirect for you, so the old address keeps working. It is off until you turn it on.', 'magnero-seo' ), __( 'Automatic redirects', 'magnero-seo' ), 'magneroseo-auto-redirects-about' );
		echo '</h3>';

		if ( Management::OK !== $read['status'] ) {
			Ui::state( 'locked', __( 'The automatic redirects cannot be shown', 'magnero-seo' ), Management::FORBIDDEN === $read['status'] ? __( 'You are not allowed to manage the redirect rules.', 'magnero-seo' ) : __( 'They are not available on this site.', 'magnero-seo' ), '', '', true );
			echo '</div>';

			return;
		}

		$settings = $read['settings'];
		$blocked  = ! in_array( $read['state'], array( AutoSettings::STATE_ABSENT, AutoSettings::STATE_CURRENT ), true );

		if ( $blocked ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The stored settings of the automatic redirects are of a newer version or cannot be read, so they are not changed from here and the automatic redirects stay off.', 'magnero-seo' ) . '</p>';
		} elseif ( ! $module_on ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The Redirects module is off, so nothing is made on its own either, whatever is chosen here.', 'magnero-seo' ) . '</p>';
		}

		echo '<table class="form-table" role="presentation">';

		$this->auto_check( 'enabled', __( 'Automatic redirects', 'magnero-seo' ), $settings->enabled(), __( 'Make, update and remove redirects when the public address of a post or a term changes.', 'magnero-seo' ), $blocked );
		$this->auto_check( 'posts', __( 'Posts and pages', 'magnero-seo' ), $settings->posts(), __( 'Follow posts, pages and other public content.', 'magnero-seo' ), $blocked );
		$this->auto_check( 'terms', __( 'Terms', 'magnero-seo' ), $settings->terms(), __( 'Follow categories, tags and other public terms, when both the old and the new address are known exactly.', 'magnero-seo' ), $blocked );

		echo '<tr><th scope="row"><label for="magneroseo-auto-status">' . esc_html__( 'Status', 'magnero-seo' ) . '</label></th><td><select id="magneroseo-auto-status" name="magneroseo_auto[status]" form="' . esc_attr( self::AUTO_FORM ) . '"' . ( $blocked ? ' disabled="disabled"' : '' ) . '>';

		foreach ( array(
			301 => __( '301 Moved permanently', 'magnero-seo' ),
			302 => __( '302 Found', 'magnero-seo' ),
			307 => __( '307 Temporary redirect', 'magnero-seo' ),
			308 => __( '308 Permanent redirect', 'magnero-seo' ),
		) as $status => $words ) {
			echo '<option value="' . esc_attr( (string) $status ) . '"' . ( $status === $settings->status() ? ' selected="selected"' : '' ) . '>' . esc_html( $words ) . '</option>';
		}

		echo '</select><p class="description">' . esc_html__( 'The status of the redirects it makes. Use 301 unless the move is temporary.', 'magnero-seo' ) . '</p></td></tr>';
		echo '</table>';
		echo '<div class="magneroseo-card-foot"><button type="submit" class="button button-primary" name="magneroseo_op" value="auto" form="' . esc_attr( self::AUTO_FORM ) . '"' . ( $blocked ? ' disabled="disabled"' : '' ) . '>' . esc_html__( 'Save', 'magnero-seo' ) . '</button></div>';

		echo '<p>' . esc_html__( 'What it does, and what it leaves alone:', 'magnero-seo' ) . '</p><ul class="ul-disc">';
		echo '<li>' . esc_html__( 'The old address of the item goes to its new address, with the query of the visit carried on. Earlier redirects of the same item are pointed at the newest address, so no chain builds up, and a redirect the item has come back to is removed.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'A redirect you made yourself, changed or deleted is never overwritten. If another rule already answers the old address, nothing is made. A redirect that would loop, or lead through more than ten answers, is not made.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'The old address of a post is only known exactly when the permalinks are made of its own fields (name, date, ID, parent). Permalinks with a category, tag or author are not followed, and neither are plain permalinks. The children of a page or a term whose address moved with it are not followed either; the 404 log shows them.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'Deleting a post or a term for good removes the redirects that were made for it.', 'magnero-seo' ) . '</li></ul></div>';
	}

	/**
	 * A checkbox row of the settings of the automatic redirects. A box that is not ticked posts nothing, which is read as off.
	 *
	 * @param string $field    The field name.
	 * @param string $label    The label of the row.
	 * @param bool   $checked  Whether the box is ticked.
	 * @param string $words    The words beside the box.
	 * @param bool   $disabled Whether the box cannot be changed.
	 */
	private function auto_check( string $field, string $label, bool $checked, string $words, bool $disabled ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="magneroseo_auto[' . esc_attr( $field ) . ']" value="1"' . ( $checked ? ' checked="checked"' : '' ) . ( $disabled ? ' disabled="disabled"' : '' ) . ' form="' . esc_attr( self::AUTO_FORM ) . '" /> ' . esc_html( $words ) . '</label></td></tr>';
	}

	/**
	 * Prints the card of the server rules: the download of the redirect rules as text for Apache or nginx, and what it can and cannot say. The text is only
	 * downloaded, to be read and pasted by hand; nothing is written to a server file.
	 */
	private function render_export(): void {
		// A dialog that is a card on the page without the script, and opens from the toolbar of the list with it. Its controls belong to the form of the
		// download, so they keep working in the dialog and in the card.
		Ui::layer_open( 'magneroseo-server-rules', __( 'Server rules', 'magnero-seo' ) );

		echo '<p>' . esc_html__( 'Download the rules as text for your web server, so the server can answer them before WordPress starts. Magnero SEO never changes a server file: you read the text and paste it yourself.', 'magnero-seo' ) . '</p>';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="magneroseo-export-format">' . esc_html__( 'Server', 'magnero-seo' ) . '</label></th><td><select id="magneroseo-export-format" name="magneroseo_format" form="' . esc_attr( self::EXPORT_FORM ) . '">';
		echo '<option value="' . esc_attr( ServerRules::APACHE ) . '">' . esc_html__( 'Apache (.htaccess)', 'magnero-seo' ) . '</option>';
		echo '<option value="' . esc_attr( ServerRules::NGINX ) . '">' . esc_html__( 'nginx', 'magnero-seo' ) . '</option>';
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-export-after">' . esc_html__( 'Start after rule number', 'magnero-seo' ) . '</label></th><td><input type="number" min="0" id="magneroseo-export-after" name="magneroseo_export_after" value="0" form="' . esc_attr( self::EXPORT_FORM ) . '" /><p class="description">' . esc_html__( 'A file holds up to 1000 rules. Leave 0 for the first file. When a file says more rules follow, enter the number it names to get the next one.', 'magnero-seo' ) . '</p></td></tr>';
		echo '</table>';
		echo '<p>' . esc_html__( 'Only rules a server can answer exactly as Magnero SEO does are written: exact rules for plain paths of this site, that are on, with no schedule, and that go to this site. Every other rule is counted in the first lines of the file and left out. The server counts no hits, and it keeps answering while the plugin is off.', 'magnero-seo' ) . '</p>';

		Ui::layer_foot();

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';
		echo '<button type="submit" class="button button-primary" form="' . esc_attr( self::EXPORT_FORM ) . '">' . esc_html__( 'Download the text', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );
	}

	/**
	 * The arguments of the address that ask for a search, a filter, an order or a cursor: only the known ones, each only when it is a short text.
	 * Read only, to choose what to show; the list query judges them strictly and a change is never made from the address.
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
	 * The fields of the list query that the arguments of the address ask for, in the types the query reads.
	 *
	 * @param array<string, string> $args The arguments of the address (see filter_args()).
	 * @return array<array-key, mixed>
	 */
	private static function list_fields( array $args ): array {
		$fields = array();

		foreach ( self::FILTER_ARGS as $name => $field ) {
			if ( isset( $args[ $name ] ) ) {
				$fields[ $field ] = $args[ $name ];
			}
		}

		return ListQuery::coerce( $fields );
	}

	/**
	 * The sentence of a search that was not valid: what the list query said, in its own fixed words.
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

		return array() === $texts ? __( 'The search or one of the filters is not valid, so no rule is shown.', 'magnero-seo' ) : implode( ' ', $texts );
	}

	/**
	 * Prints the form that adds a rule or changes the one the address names.
	 *
	 * @param array<string, string> $values The values to show: what was typed in a refused form, else the stored rule, else the defaults.
	 */
	private function render_editor( array $values ): void {
		$editing = self::query_id( 'magneroseo_edit' );
		$title   = $editing > 0
			? sprintf(
				/* translators: %d: the number of a redirect rule */
				__( 'Change rule %d', 'magnero-seo' ),
				$editing
			)
			: __( 'Add a rule', 'magnero-seo' );

		// The detail of one rule, as the original design lays out a rule dialog: a heading with its sentence, groups of fields and a foot with the buttons.
		// A dialog that is a card on the page without the script. A rule that is asked for by an address (to change it, or to show a refused form again) says so
		// with the marker below, which the script reads to open the dialog; the dialog is never opened from the address itself.
		if ( $editing > 0 || self::retrying() ) {
			echo '<span hidden data-magneroseo-initial-layer="magneroseo-rule-editor"></span>';
		}

		Ui::layer_open( 'magneroseo-rule-editor', $title );

		echo '<p class="description">' . esc_html__( 'The rule is saved to this site. It answers a visit only while it is switched on, inside its schedule and while the Redirects module is on.', 'magnero-seo' ) . '</p>';

		if ( self::retrying() ) {
			echo '<p class="magneroseo-field-error" role="alert">' . esc_html__( 'The rule was not saved. Check the fields below and try again.', 'magnero-seo' ) . '</p>';
		}

		if ( $editing > 0 ) {
			echo '<input type="hidden" name="magneroseo_rule_id" value="' . esc_attr( (string) $editing ) . '" form="' . esc_attr( self::RULE_FORM ) . '" />';
		}

		echo '<h4>' . esc_html__( 'Which visits', 'magnero-seo' ) . '</h4><table class="form-table" role="presentation">';

		$this->field_text( 'source', __( 'Source', 'magnero-seo' ), $values['source'], __( 'The address that is redirected: a path of this site such as /old-page/, or for the other match types the piece or the pattern to look for. Write the path only, without the domain or a query.', 'magnero-seo' ) );
		$this->field_select(
			'match_type',
			__( 'Match type', 'magnero-seo' ),
			$values['match_type'],
			array(
				MatchRule::EXACT       => __( 'Exact path', 'magnero-seo' ),
				MatchRule::STARTS_WITH => __( 'Path starts with', 'magnero-seo' ),
				MatchRule::ENDS_WITH   => __( 'Path ends with', 'magnero-seo' ),
				MatchRule::CONTAINS    => __( 'Path contains', 'magnero-seo' ),
				MatchRule::REGEX       => __( 'Regular expression', 'magnero-seo' ),
			),
			__( 'A regular expression may use $1, $2 and so on in the target for what its groups matched.', 'magnero-seo' )
		);
		$this->field_check( 'ignore_case', __( 'Case', 'magnero-seo' ), '1' === $values['ignore_case'], __( 'Ignore upper and lower case in the path.', 'magnero-seo' ) );
		$this->field_text( 'query', __( 'Query', 'magnero-seo' ), $values['query'], __( 'The query string a visit must carry for the rule to apply, without the question mark. Leave it empty for no query.', 'magnero-seo' ) );
		$this->field_select(
			'query_mode',
			__( 'Query handling', 'magnero-seo' ),
			$values['query_mode'],
			array(
				MatchRule::QUERY_EXACT             => __( 'Match the query exactly', 'magnero-seo' ),
				MatchRule::QUERY_IGNORE            => __( 'Ignore the query and drop it', 'magnero-seo' ),
				MatchRule::QUERY_IGNORE_AND_PASS   => __( 'Ignore the query and pass it on to the target', 'magnero-seo' ),
				MatchRule::QUERY_IGNORE_EXCEPT_UTM => __( 'Ignore the query and pass on only its utm_ parameters', 'magnero-seo' ),
			)
		);
		echo '</table><h4>' . esc_html__( 'Where they go', 'magnero-seo' ) . '</h4><table class="form-table" role="presentation">';

		$this->field_text( 'target', __( 'Target', 'magnero-seo' ), $values['target'], __( 'Where the visitor is sent: a path of this site such as /new-page/, or a full http(s) address. A full address of another site is sent only when its host is on the list of allowed sites. Leave it empty for a 410.', 'magnero-seo' ) );
		$this->field_select(
			'status',
			__( 'Status', 'magnero-seo' ),
			$values['status'],
			array(
				'301' => __( '301 Moved permanently', 'magnero-seo' ),
				'302' => __( '302 Found', 'magnero-seo' ),
				'307' => __( '307 Temporary redirect', 'magnero-seo' ),
				'308' => __( '308 Permanent redirect', 'magnero-seo' ),
				'410' => __( '410 Gone (no target)', 'magnero-seo' ),
			)
		);
		echo '</table><h4>' . esc_html__( 'When it applies', 'magnero-seo' ) . '</h4><table class="form-table" role="presentation">';

		$this->field_check( 'enabled', __( 'State', 'magnero-seo' ), '1' === $values['enabled'], __( 'The rule is in force.', 'magnero-seo' ) );
		$this->field_time( 'starts_at', __( 'Starts', 'magnero-seo' ), $values['starts_at'], __( 'The rule is not in force before this time. Empty for no start. Times are in the time zone of the site.', 'magnero-seo' ) );
		$this->field_time( 'ends_at', __( 'Ends', 'magnero-seo' ), $values['ends_at'], __( 'The rule is no longer in force from this time. Empty for no end.', 'magnero-seo' ) );

		echo '</table>';

		Ui::layer_foot();

		echo '<p class="magneroseo-actions">';

		// The foot is delete, cancel, save, as in the original dialog; the delete is the operation of the list form, with its own question. A rule that is
		// being changed is left by its link (the address of the plain screen); a new one is left by closing the dialog, which only the script can do.
		if ( $editing > 0 ) {
			$this->action_button( 'delete:' . $editing, __( 'Delete', 'magnero-seo' ), true );

			echo '<a class="button" href="' . esc_url( $this->screen_url( array() ) ) . '">' . esc_html__( 'Cancel', 'magnero-seo' ) . '</a>';
		} else {
			echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Cancel', 'magnero-seo' ) . '</button>';
		}

		echo '<button type="submit" class="button button-primary" name="magneroseo_op" value="save" form="' . esc_attr( self::RULE_FORM ) . '">' . esc_html( $editing > 0 ? __( 'Save the rule', 'magnero-seo' ) : __( 'Add the rule', 'magnero-seo' ) ) . '</button>';
		echo '</p>';

		Ui::layer_close( true );
	}

	/**
	 * The values the rule form shows: after a refusal what was typed (kept for that one page), else the stored rule of the address, else the
	 * defaults of a new rule (an exact, case sensitive rule that is in force, a 301).
	 *
	 * @return array<string, string>
	 */
	private function prefill(): array {
		$values = array(
			'source'      => '',
			'match_type'  => MatchRule::EXACT,
			'ignore_case' => '0',
			'query'       => '',
			'query_mode'  => MatchRule::QUERY_EXACT,
			'target'      => '',
			'status'      => '301',
			'enabled'     => '1',
			'starts_at'   => '',
			'ends_at'     => '',
		);

		$editing = self::query_id( 'magneroseo_edit' );

		if ( $editing > 0 ) {
			$read = $this->rules->get( $editing );

			if ( null !== $read['rule'] && $read['rule']['valid'] ) {
				$rule   = $read['rule'];
				$zone   = wp_timezone();
				$values = array(
					'source'      => $rule['source'],
					'match_type'  => $rule['match_type'],
					'ignore_case' => $rule['ignore_case'] ? '1' : '0',
					'query'       => $rule['query'],
					'query_mode'  => $rule['query_mode'],
					'target'      => $rule['target'],
					'status'      => (string) $rule['status'],
					'enabled'     => $rule['enabled'] ? '1' : '0',
					'starts_at'   => self::utc_to_local( $rule['starts_at'], $zone ),
					'ends_at'     => self::utc_to_local( $rule['ends_at'], $zone ),
				);
			}
		}

		$kept = $this->recall();

		if ( null !== $kept ) {
			foreach ( $kept as $field => $text ) {
				if ( isset( $values[ $field ] ) ) {
					$values[ $field ] = 'ignore_case' === $field || 'enabled' === $field ? ( '' === $text ? '0' : '1' ) : $text;
				}
			}

			// A checkbox that was not ticked posts nothing, so its absence from what was kept is its state.
			foreach ( array( 'ignore_case', 'enabled' ) as $flag ) {
				if ( ! isset( $kept[ $flag ] ) ) {
					$values[ $flag ] = '0';
				}
			}
		}

		return $values;
	}

	/**
	 * What a refused form had in it, once: only when the address says that a refusal sent the browser here, and dropped as it is read.
	 *
	 * @return array<string, string>|null
	 */
	private function recall(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A flag in the address that only asks the page to show the form again; nothing is changed by it.
		if ( ! isset( $_GET['magneroseo_retry'] ) ) {
			return null;
		}

		$key  = OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id();
		$kept = get_transient( $key );

		delete_transient( $key );

		if ( ! is_array( $kept ) || ! is_array( $kept['rule'] ?? null ) ) {
			return null;
		}

		$values = array();

		foreach ( $kept['rule'] as $field => $text ) {
			if ( is_string( $field ) && is_string( $text ) && in_array( $field, Management::FIELDS, true ) ) {
				$values[ $field ] = $text;
			}
		}

		return $values;
	}

	/**
	 * Whether the address says that a refusal sent the browser here (the flag only asks the page to show the form again, and says nothing about what was typed).
	 */
	private static function retrying(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A flag in the address that only asks the page to show the form again; nothing is changed by it.
		return isset( $_GET['magneroseo_retry'] );
	}

	// ---------------------------------------------------------------- small pieces of the form

	/**
	 * A text row of the rule form.
	 *
	 * @param string $field The field name.
	 * @param string $label The label.
	 * @param string $value The value shown.
	 * @param string $help  The note under the field.
	 */
	private function field_text( string $field, string $label, string $value, string $help ): void {
		$id = 'magneroseo-rule-' . $field;

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" class="large-text" id="' . esc_attr( $id ) . '" name="magneroseo_rule[' . esc_attr( $field ) . ']" value="' . esc_attr( $value ) . '" form="' . esc_attr( self::RULE_FORM ) . '" autocomplete="off" spellcheck="false" /><p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * A select row of the rule form.
	 *
	 * @param string                   $field   The field name.
	 * @param string                   $label   The label.
	 * @param string                   $value   The value that is chosen.
	 * @param array<array-key, string> $choices Value to words.
	 * @param string                   $help    The note under the field, empty for none.
	 */
	private function field_select( string $field, string $label, string $value, array $choices, string $help = '' ): void {
		$id = 'magneroseo-rule-' . $field;

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><select id="' . esc_attr( $id ) . '" name="magneroseo_rule[' . esc_attr( $field ) . ']" form="' . esc_attr( self::RULE_FORM ) . '">';

		foreach ( $choices as $choice => $words ) {
			echo '<option value="' . esc_attr( (string) $choice ) . '"' . ( (string) $choice === $value ? ' selected="selected"' : '' ) . '>' . esc_html( $words ) . '</option>';
		}

		echo '</select>' . ( '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>' ) . '</td></tr>';
	}

	/**
	 * A checkbox row of the rule form. A box that is not ticked posts nothing, which the service reads as false.
	 *
	 * @param string $field   The field name.
	 * @param string $label   The label of the row.
	 * @param bool   $checked Whether the box is ticked.
	 * @param string $words   The words beside the box.
	 */
	private function field_check( string $field, string $label, bool $checked, string $words ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="magneroseo_rule[' . esc_attr( $field ) . ']" value="1"' . ( $checked ? ' checked="checked"' : '' ) . ' form="' . esc_attr( self::RULE_FORM ) . '" /> ' . esc_html( $words ) . '</label></td></tr>';
	}

	/**
	 * A date and time row of the rule form, in the time zone of the site.
	 *
	 * @param string $field The field name.
	 * @param string $label The label.
	 * @param string $value The value shown, "Y-m-d\TH:i:s" or empty.
	 * @param string $help  The note under the field.
	 */
	private function field_time( string $field, string $label, string $value, string $help ): void {
		$id = 'magneroseo-rule-' . $field;

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><input type="datetime-local" step="1" id="' . esc_attr( $id ) . '" name="magneroseo_rule[' . esc_attr( $field ) . ']" value="' . esc_attr( $value ) . '" form="' . esc_attr( self::RULE_FORM ) . '" /><p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	// ---------------------------------------------------------------- words

	/**
	 * The second line of the source cell: the match type, the case and the query.
	 *
	 * @param array<string, mixed> $rule The rule.
	 * @phpstan-param RuleView $rule
	 */
	private function source_note( array $rule ): string {
		$parts = array(
			match ( $rule['match_type'] ) {
				MatchRule::STARTS_WITH => __( 'starts with', 'magnero-seo' ),
				MatchRule::ENDS_WITH => __( 'ends with', 'magnero-seo' ),
				MatchRule::CONTAINS => __( 'contains', 'magnero-seo' ),
				MatchRule::REGEX => __( 'regular expression', 'magnero-seo' ),
				default => __( 'exact', 'magnero-seo' ),
			},
		);

		if ( $rule['ignore_case'] ) {
			$parts[] = __( 'any case', 'magnero-seo' );
		}

		if ( '' !== $rule['query'] ) {
			/* translators: %s: the query a rule needs */
			$parts[] = sprintf( __( 'query: %s', 'magnero-seo' ), $rule['query'] );
		}

		$parts[] = match ( $rule['query_mode'] ) {
			MatchRule::QUERY_IGNORE => __( 'query dropped', 'magnero-seo' ),
			MatchRule::QUERY_IGNORE_AND_PASS => __( 'query passed on', 'magnero-seo' ),
			MatchRule::QUERY_IGNORE_EXCEPT_UTM => __( 'utm_ passed on', 'magnero-seo' ),
			default => __( 'query exact', 'magnero-seo' ),
		};

		return implode( ' · ', $parts );
	}

	/**
	 * The lines of the schedule of a rule: when it starts and when it ends.
	 *
	 * @param array<string, mixed> $rule The rule.
	 * @return string[]
	 * @phpstan-param RuleView $rule
	 */
	private function schedule_notes( array $rule ): array {
		$notes = array();

		if ( null !== $rule['starts_at'] ) {
			/* translators: %s: a date and time */
			$notes[] = sprintf( __( 'from %s', 'magnero-seo' ), $this->local_time( $rule['starts_at'] ) );
		}

		if ( null !== $rule['ends_at'] ) {
			/* translators: %s: a date and time */
			$notes[] = sprintf( __( 'until %s', 'magnero-seo' ), $this->local_time( $rule['ends_at'] ) );
		}

		return $notes;
	}

	/**
	 * A stored UTC time in the time zone of the site, for people.
	 *
	 * @param string $utc An exact UTC "Y-m-d H:i:s" text.
	 */
	private function local_time( string $utc ): string {
		$local = self::utc_to_local( $utc, wp_timezone() );

		return '' === $local ? $utc : str_replace( 'T', ' ', $local );
	}

	/**
	 * The badge class of a state word of a rule.
	 *
	 * @param string $state One of the Management::STATE_ words.
	 */
	private static function state_class( string $state ): string {
		return match ( $state ) {
			Management::STATE_ACTIVE => 'is-success',
			Management::STATE_SCHEDULED, Management::STATE_EXPIRED => 'is-warning',
			default => 'is-neutral',
		};
	}

	/**
	 * The words of a state of a rule.
	 *
	 * @param string $state One of the Management::STATE_ words.
	 */
	private static function state_word( string $state ): string {
		return match ( $state ) {
			Management::STATE_ACTIVE => __( 'In force', 'magnero-seo' ),
			Management::STATE_SCHEDULED => __( 'Not started', 'magnero-seo' ),
			Management::STATE_EXPIRED => __( 'Ended', 'magnero-seo' ),
			default => __( 'Off', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a list that could not be read.
	 *
	 * @param string $status The status word of the service.
	 */
	private static function list_problem( string $status ): string {
		return match ( $status ) {
			Management::FORBIDDEN => __( 'You are not allowed to manage the redirect rules.', 'magnero-seo' ),
			'schema' => __( 'The redirect tables are not ready, so no rule can be shown yet.', 'magnero-seo' ),
			'corrupt' => __( 'The list of rules could not be read because a stored rule is damaged.', 'magnero-seo' ),
			default => __( 'The rules could not be read because of a database problem. Try again in a moment.', 'magnero-seo' ),
		};
	}

	// ---------------------------------------------------------------- addresses and numbers

	/**
	 * The address of the Redirects screen.
	 *
	 * @param array<string, string> $args    The arguments to add.
	 * @param bool                  $updated Whether the address is where a change sends the browser: WordPress then shows the messages that were kept for it.
	 */
	private function screen_url( array $args, bool $updated = false ): string {
		$args['page'] = $this->navigation->slug( 'redirects' );

		if ( $updated ) {
			$args['settings-updated'] = 'true';
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * A positive whole number of the address (read only, never a change): digits only, no sign, no leading zero, within PHP_INT_MAX; 0 when
	 * the argument is absent or is not that.
	 *
	 * @param string $key The argument.
	 */
	private static function query_id( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation: the number only chooses what to show and nothing is changed by it.
		$value = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : null;

		return self::posted_id( $value ) ?? 0;
	}

	/**
	 * A positive whole number: an int or a text of digits (no sign, no leading zero, at most 19 digits and within PHP_INT_MAX).
	 *
	 * @param mixed $value Anything that was posted or asked for.
	 */
	public static function posted_id( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : null;
		}

		if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', $value ) ) {
			return null;
		}

		return 19 === strlen( $value ) && strcmp( $value, (string) PHP_INT_MAX ) > 0 ? null : (int) $value;
	}

	/**
	 * A date and time typed in a browser field (the time zone of the site) as an exact UTC "Y-m-d H:i:s" text, or null when it is not an
	 * exact "Y-m-d\TH:i" or "Y-m-d\TH:i:s" text of a time that exists.
	 *
	 * @param string       $value The typed text.
	 * @param DateTimeZone $zone  The time zone of the site.
	 */
	public static function local_to_utc( string $value, DateTimeZone $zone ): ?string {
		foreach ( array( 'Y-m-d\TH:i:s', 'Y-m-d\TH:i' ) as $format ) {
			$time = DateTimeImmutable::createFromFormat( '!' . $format, $value, $zone );

			if ( $time instanceof DateTimeImmutable && $time->format( $format ) === $value ) {
				return $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			}
		}

		return null;
	}

	/**
	 * A stored UTC time as the text of a browser field in the time zone of the site, empty for none.
	 *
	 * @param string|null  $utc  An exact UTC "Y-m-d H:i:s" text, or null.
	 * @param DateTimeZone $zone The time zone of the site.
	 */
	public static function utc_to_local( ?string $utc, DateTimeZone $zone ): string {
		if ( null === $utc || ! Schedule::is_timestamp( $utc ) ) {
			return '';
		}

		$time = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new DateTimeZone( 'UTC' ) );

		return $time instanceof DateTimeImmutable ? $time->setTimezone( $zone )->format( 'Y-m-d\TH:i:s' ) : '';
	}

	/**
	 * Strict byte validator for a posted regex redirect source: keeps printable ASCII (0x21-0x7E, up to MatchRule::MAX_PATTERN_BYTES) verbatim so PCRE constructs with angle brackets (named groups, lookbehinds) survive, and rejects everything else as empty.
	 *
	 * @param string $raw The unslashed posted source.
	 */
	public static function sanitize_regex_pattern( string $raw ): string {
		$trimmed = trim( $raw );

		if ( '' === $trimmed || strlen( $trimmed ) > MatchRule::MAX_PATTERN_BYTES ) {
			return '';
		}

		return 1 === preg_match( '/\A[\x21-\x7E]+\z/', $trimmed ) ? $trimmed : '';
	}
}
