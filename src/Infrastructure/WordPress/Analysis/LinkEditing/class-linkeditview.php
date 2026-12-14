<?php
/**
 * The forms and lists of link editing on the links screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use Closure;
use MagneroSEO\Admin\Kses;
use MagneroSEO\Admin\Ui;
use MagneroSEO\Domain\Analysis\LinkEditing\Capacity;
use MagneroSEO\Domain\Analysis\LinkEditing\EditRequest;
use MagneroSEO\Domain\Analysis\LinkEditing\ObjectRow;
use MagneroSEO\Domain\Analysis\LinkEditing\Operation;
use MagneroSEO\Domain\Analysis\LinkEditing\Rule;
use MagneroSEO\Domain\Analysis\LinkEditing\RuleSet;
use MagneroSEO\Infrastructure\WordPress\Analysis\Actions;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates;
use MagneroSEO\Infrastructure\WordPress\Analysis\PanelKit;
use WP_Post;

/**
 * Three tabs of the links screen, all through the one door of the requests (Actions):
 *
 *  - "Edit links": a form that asks for a change (the address of links, a phrase, the saved rules) and the posts. Sending it is a GET and CHANGES NOTHING: it shows the exact
 *    preview (every post with the bytes that would change and what is left alone and why). A second, separate form with a nonce stores that preview so that it can be confirmed;
 *  - "Changes": the list of stored operations and one of them in detail, with the forms that act on it (confirm, run the next batch, resume, cancel, roll back, give up the
 *    rollback). Every one of them is a POST with a nonce and the capability asked first; the confirmations name the digest and the revision the preview showed;
 *  - "Automatic links": the rules and their site-wide settings (site-wide work), with the output-time switch (off by default).
 *
 * Reading these pages never starts a job and never writes anything. Every post is listed only for a person who has the content permission and may edit that post; every
 * text printed is escaped; every form has an id of its own.
 *
 * Layout (the original design). The three tabs are the "batch link editing" detail of the original, split by what each part is for: the fields and the exact preview (Edit links), the list of operations
 * and the one that is open (Changes), the rules and their settings (Automatic links). Forms are rows of a form, tables are the shared table, the numbers of a preview and of an operation are real counts
 * shown as numbers, and the state of a thing is a badge. The one layer is the detail of an operation on the "Changes" tab: a drawer with the fixed id OPERATION_LAYER that the page opens by itself (a
 * marker that names that id) when the address names an operation that exists, with the notice of the last request printed inside it (or, when no drawer is printed, on the tab); without the script it is
 * a card in the flow. This is routing only: it changes no handler, no field, no query word and no read. The "Edit links" tab has no layer: it is a form whose preview is a GET of the same screen.
 */
final class LinkEditView {

	/**
	 * The fixed id of the drawer of an operation.
	 */
	public const OPERATION_LAYER = 'magneroseo-link-edit-operation';

	public const PREVIEW     = 'magneroseo-link-edit-preview';
	public const APPLY       = 'magneroseo-link-edit-apply';
	public const STEP        = 'magneroseo-link-edit-step';
	public const CANCEL      = 'magneroseo-link-edit-cancel';
	public const RESUME      = 'magneroseo-link-edit-resume';
	public const ROLLBACK    = 'magneroseo-link-edit-rollback';
	public const RELEASE     = 'magneroseo-link-edit-release';
	public const RULE        = 'magneroseo-link-rule-save';
	public const RULE_DELETE = 'magneroseo-link-rule-delete';
	public const SETTINGS    = 'magneroseo-link-rules-settings';

	/**
	 * The query arguments that carry the notice, the refusal code and the refused fields after a form was handled.
	 */
	public const NOTICE_ARG = 'magneroseo-link-notice';
	public const CODE_ARG   = 'magneroseo-link-code';
	public const ERROR_ARG  = 'magneroseo-link-fields';

	/**
	 * The fields of a request for a change, as the form names them. The page of found posts is "found_page" on the screen (a form field called "page" would replace the
	 * "page" of the admin address, which names the screen) and "page" in the request.
	 */
	private const FIELDS = array( 'kind', 'source_mode', 'source_ids', 'found_page', 'old_post_id', 'old_url', 'new_post_id', 'new_url', 'phrase', 'case', 'max', 'rule_ids' );

	/**
	 * The handlers of the forms by admin-post action.
	 */
	private const HANDLERS = array(
		self::PREVIEW     => 'handle_preview',
		self::APPLY       => 'handle_apply',
		self::STEP        => 'handle_step',
		self::CANCEL      => 'handle_cancel',
		self::RESUME      => 'handle_resume',
		self::ROLLBACK    => 'handle_rollback',
		self::RELEASE     => 'handle_release',
		self::RULE        => 'handle_rule_save',
		self::RULE_DELETE => 'handle_rule_delete',
		self::SETTINGS    => 'handle_settings',
	);

	/**
	 * Creates the view.
	 *
	 * @param Actions $actions The permission-checked operations.
	 * @param string  $slug    The admin page slug of the links screen.
	 * @param Gates   $gates   Who may do what.
	 */
	public function __construct(
		private readonly Actions $actions,
		private readonly string $slug,
		private readonly Gates $gates,
	) {
	}

	/**
	 * Hooks the form targets once.
	 */
	public function register(): void {
		foreach ( self::HANDLERS as $action => $method ) {
			if ( false === has_action( 'admin_post_' . $action, array( $this, $method ) ) ) {
				add_action( 'admin_post_' . $action, array( $this, $method ) );
			}
		}
	}

	/**
	 * The tabs this view adds to the screen: view id => label.
	 *
	 * @return array<string, string>
	 */
	public function tabs(): array {
		return array(
			'edit'    => __( 'Edit links', 'magnero-seo' ),
			'history' => __( 'Changes', 'magnero-seo' ),
			'rules'   => __( 'Automatic links', 'magnero-seo' ),
		);
	}

	/**
	 * Prints one of the tabs.
	 *
	 * @param string $view edit, history or rules.
	 */
	public function render( string $view ): void {
		if ( ! $this->actions->link_edit_wired() ) {
			echo '<div class="magneroseo-card">';
			Ui::state( 'disconnected', LinkEditMessages::code( 'not_wired' ), '', '', '', true );
			echo '</div>';

			return;
		}

		// The "Changes" tab prints the notice itself: inside the drawer of the open operation, or on the tab when there is no drawer. Every other tab prints it first, as before.
		if ( 'history' === $view ) {
			$this->render_history();

			return;
		}

		$this->print_notice();

		if ( 'rules' === $view ) {
			$this->render_rules();

			return;
		}

		$this->render_edit();
	}

	/**
	 * Form target: stores a preview (the request is read again from the posted fields and the preview is built again by the server; nothing posted stands in for it).
	 */
	public function handle_preview(): void {
		PanelKit::authorize( self::PREVIEW, $this->gates->can_content() );

		$input = $this->input_from( 'posted' );
		$out   = $this->actions->link_edit_preview( $input, true );

		if ( $out->ok && null !== $out->operation ) {
			$this->back( 'history', 'previewed', array( 'edit_op' => $out->operation->id ) );
		}

		// Back to the form with the same fields: the preview of the form (a GET) shows post by post why nothing could be stored.
		$this->back( 'edit', 'refused', $this->query_of( $input ) + array( self::CODE_ARG => $out->code ) );
	}

	/**
	 * Form target: confirms the stored preview that the posted digest and revision name.
	 */
	public function handle_apply(): void {
		PanelKit::authorize( self::APPLY, $this->gates->can_content() );

		$id       = $this->posted_operation();
		$digest   = PanelKit::posted( 'digest' );
		$revision = PanelKit::posted_int( 'revision' );

		if ( null === $id || ! is_string( $digest ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $digest ) || null === $revision ) {
			$this->back( 'history', 'bad_request' );
		}

		if ( true !== PanelKit::posted_flag( 'confirm' ) ) {
			$this->back( 'history', 'confirm_missing', array( 'edit_op' => $id ) );
		}

		$this->finish_operation( $id, $this->actions->link_edit_apply( $id, $digest, $revision ), 'applied' );
	}

	/**
	 * Form target: runs the next batch of an operation now.
	 */
	public function handle_step(): void {
		$this->operation_call( self::STEP, 'stepped', false, fn ( string $id ) => $this->actions->link_edit_step( $id ) );
	}

	/**
	 * Form target: stops an operation (or discards a preview).
	 */
	public function handle_cancel(): void {
		$this->operation_call( self::CANCEL, 'cancelled', false, fn ( string $id ) => $this->actions->link_edit_cancel( $id ) );
	}

	/**
	 * Form target: continues a run that stopped.
	 */
	public function handle_resume(): void {
		$this->operation_call( self::RESUME, 'resumed', false, fn ( string $id ) => $this->actions->link_edit_resume( $id ) );
	}

	/**
	 * Form target: starts the rollback of an operation (needs the confirmation box).
	 */
	public function handle_rollback(): void {
		$this->operation_call( self::ROLLBACK, 'rollback_started', true, fn ( string $id ) => $this->actions->link_edit_rollback( $id ) );
	}

	/**
	 * Form target: gives up the rollback of an operation (needs the confirmation box).
	 */
	public function handle_release(): void {
		$this->operation_call( self::RELEASE, 'released', true, fn ( string $id ) => $this->actions->link_edit_release( $id ) );
	}

	/**
	 * Form target: saves one rule.
	 */
	public function handle_rule_save(): void {
		PanelKit::authorize( self::RULE, $this->gates->can_site_work() );

		$id    = PanelKit::posted( 'rule' );
		$on    = PanelKit::posted_flag( 'enabled' );
		$input = array(
			'phrase'  => PanelKit::posted( 'phrase' ),
			'post_id' => PanelKit::posted( 'post_id' ),
			'case'    => PanelKit::posted( 'case' ),
			'mode'    => PanelKit::posted( 'mode' ),
			'max'     => PanelKit::posted( 'max' ),
			'enabled' => null === $on ? 'x' : ( $on ? '1' : '0' ),
		);

		$saved = $this->actions->link_rule_save( $input, is_string( $id ) ? $id : '' );

		if ( $saved['ok'] ) {
			$this->back( 'rules', 'rule_saved' );
		}

		$this->back( 'rules', 'refused', array( self::CODE_ARG => $saved['code'] ) + $this->errors_query( $saved['errors'] ) );
	}

	/**
	 * Form target: removes one rule.
	 */
	public function handle_rule_delete(): void {
		PanelKit::authorize( self::RULE_DELETE, $this->gates->can_site_work() );

		$id = PanelKit::posted( 'rule' );

		if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{8}$/D', $id ) ) {
			$this->back( 'rules', 'bad_request' );
		}

		$deleted = $this->actions->link_rule_delete( $id );

		if ( $deleted['ok'] ) {
			$this->back( 'rules', 'rule_deleted' );
		}

		$this->back( 'rules', 'refused', array( self::CODE_ARG => $deleted['code'] ) );
	}

	/**
	 * Form target: saves the site-wide settings of the rules.
	 */
	public function handle_settings(): void {
		PanelKit::authorize( self::SETTINGS, $this->gates->can_site_work() );

		$render = PanelKit::posted_flag( 'render' );
		$most   = Rule::whole( PanelKit::posted( 'render_max' ), 1, Capacity::RENDER_LINKS );
		$each   = Rule::whole( PanelKit::posted( 'per_target' ), 1, RuleSet::MAX_PER_TARGET );

		if ( null === $render || null === $most || null === $each ) {
			$this->back( 'rules', 'bad_request' );
		}

		$saved = $this->actions->link_rules_settings( $render, $most, $each );

		if ( $saved['ok'] ) {
			$this->back( 'rules', 'settings_saved' );
		}

		$this->back( 'rules', 'refused', array( self::CODE_ARG => $saved['code'] ) );
	}

	/**
	 * Runs one of the simple operation forms: capability and nonce first, then the operation id, then (when needed) the confirmation box, then the call.
	 *
	 * @param string  $action       The admin-post action.
	 * @param string  $ok_notice    The notice of success.
	 * @param bool    $needs_ticked Whether the confirmation box must be ticked.
	 * @param Closure $call         Receives the operation id and returns the EditOutcome.
	 *
	 * @phpstan-param Closure(string): EditOutcome $call
	 */
	private function operation_call( string $action, string $ok_notice, bool $needs_ticked, Closure $call ): never {
		PanelKit::authorize( $action, $this->gates->can_content() || $this->gates->can_site_work() );

		$id = $this->posted_operation();

		if ( null === $id ) {
			$this->back( 'history', 'bad_request' );
		}

		if ( $needs_ticked && true !== PanelKit::posted_flag( 'confirm' ) ) {
			$this->back( 'history', 'confirm_missing', array( 'edit_op' => $id ) );
		}

		$this->finish_operation( $id, $call( $id ), $ok_notice );
	}

	/**
	 * Goes back to the history with the notice of an outcome.
	 *
	 * @param string      $id        The operation.
	 * @param EditOutcome $out       What the call came to.
	 * @param string      $ok_notice The notice of success.
	 */
	private function finish_operation( string $id, EditOutcome $out, string $ok_notice ): never {
		if ( $out->ok ) {
			$this->back( 'history', $ok_notice, null === $out->operation ? array() : array( 'edit_op' => $id ) );
		}

		$this->back(
			'history',
			'refused',
			array(
				'edit_op'      => $id,
				self::CODE_ARG => $out->code,
			)
		);
	}

	/**
	 * The operation id of the posted form, null when it is not one.
	 */
	private function posted_operation(): ?string {
		$id = PanelKit::posted( 'op' );

		return is_string( $id ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $id ) ? $id : null;
	}

	/**
	 * Sends the browser back to a tab with a notice, and ends the request.
	 *
	 * @param string                    $view   The tab.
	 * @param string                    $notice A key of LinkEditMessages::notices().
	 * @param array<string, string|int> $args   Further query arguments.
	 */
	private function back( string $view, string $notice, array $args = array() ): never {
		wp_safe_redirect(
			PanelKit::url(
				$this->slug,
				array_merge(
					$args,
					array(
						'view'           => $view,
						self::NOTICE_ARG => $notice,
					)
				)
			)
		);
		exit;
	}

	/**
	 * The fields of a request, from the query (a GET form) or from the posted form, as the input of EditRequest::from_input(): empty fields are left out, the two lists are split.
	 *
	 * @param string $source "query" or "posted".
	 * @return array<string, mixed>
	 */
	private function input_from( string $source ): array {
		$input = array();

		foreach ( self::FIELDS as $name ) {
			$value = 'query' === $source ? PanelKit::query( $name ) : PanelKit::posted( $name );

			if ( ! is_string( $value ) ) {
				continue;
			}

			$value = trim( $value );

			if ( '' === $value ) {
				continue;
			}

			if ( 'source_ids' === $name || 'rule_ids' === $name ) {
				$parts          = preg_split( '/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY );
				$input[ $name ] = false === $parts ? array() : $parts;

				continue;
			}

			$input[ 'found_page' === $name ? 'page' : $name ] = $value;
		}

		return $input;
	}

	/**
	 * The fields of a request as query arguments (the two lists joined by commas).
	 *
	 * @param array<string, mixed> $input The input of a request.
	 * @return array<string, string>
	 */
	private function query_of( array $input ): array {
		$args = array();

		foreach ( $input as $name => $value ) {
			$args[ 'page' === $name ? 'found_page' : $name ] = is_array( $value ) ? implode( ',', array_map( 'strval', $value ) ) : (string) $value;
		}

		return $args;
	}

	/**
	 * The refused fields of a rule as one query argument ("field:word,field:word"), fixed words only.
	 *
	 * @param array<string, string> $errors The refused fields.
	 * @return array<string, string>
	 */
	private function errors_query( array $errors ): array {
		$parts = array();

		foreach ( array_slice( $errors, 0, 8, true ) as $field => $word ) {
			if ( 1 === preg_match( '/^[a-z_]{1,16}$/D', (string) $field ) && 1 === preg_match( '/^[a-z_]{1,24}$/D', $word ) ) {
				$parts[] = $field . ':' . $word;
			}
		}

		return array() === $parts ? array() : array( self::ERROR_ARG => implode( ',', $parts ) );
	}

	/**
	 * Prints the notice of the request that was just handled.
	 */
	private function print_notice(): void {
		echo wp_kses( $this->notice_html(), Kses::admin() );
	}

	/**
	 * The notice of the request that was just handled, as escaped markup; an empty text when there is none. It is the notice print_notice() always printed (same words, same fixed codes), made a text so that
	 * the "Changes" tab can put it where it is seen: inside the drawer of an operation, or on the tab.
	 */
	private function notice_html(): string {
		$key     = PanelKit::query( self::NOTICE_ARG );
		$notices = LinkEditMessages::notices();

		if ( null === $key || ! isset( $notices[ $key ] ) ) {
			return '';
		}

		$text = $notices[ $key ][1];
		$code = PanelKit::query( self::CODE_ARG );

		if ( 'refused' === $key && null !== $code && 1 === preg_match( '/^[a-z0-9_]{1,24}$/D', $code ) ) {
			$text .= ' ' . LinkEditMessages::code( $code );
		}

		$fields = PanelKit::query( self::ERROR_ARG );

		if ( 'refused' === $key && null !== $fields && 1 === preg_match( '/^[a-z_:,]{1,200}$/D', $fields ) ) {
			$text .= ' ' . sprintf( /* translators: %s: the refused fields, such as "phrase:too_short" */ __( 'Refused fields: %s.', 'magnero-seo' ), $fields );
		}

		return '<div class="notice notice-' . esc_attr( $notices[ $key ][0] ) . ' inline" role="status"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Prints the "Edit links" tab: the form, and (when the form was sent) the exact preview.
	 */
	private function render_edit(): void {
		if ( ! $this->gates->can_content() ) {
			echo '<div class="magneroseo-card">';
			Ui::state( 'locked', __( 'You are not allowed to change the links inside posts.', 'magnero-seo' ), '', '', '', true );
			echo '</div>';

			return;
		}

		$sent  = null !== PanelKit::query( 'kind' );
		$input = $this->input_from( 'query' );

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Change links inside posts', 'magnero-seo' );
		Ui::tip( __( 'Nothing is written when you ask for a preview. The preview shows every post, the exact text that would change and what is left alone and why. You then save the preview and confirm it on the "Changes" tab; the posts are written in small batches, each only if its text is still exactly what you saw, and every change can be rolled back while the post has not been edited again. Only whole words in plain text become links; text inside links, headings, code, buttons, shortcodes and block settings is never touched, and no address is requested.', 'magnero-seo' ), __( 'Change links inside posts', 'magnero-seo' ), 'magneroseo-link-edit-about' );
		echo '</h3></header>';

		$this->print_request_form( $input );

		echo '</div>';

		if ( ! $sent ) {
			return;
		}

		$out = $this->actions->link_edit_preview( $input, false );

		if ( null !== $out->plan ) {
			$this->print_plan( $out, $input );

			return;
		}

		$errors = $out->data['errors'] ?? array();
		$text   = LinkEditMessages::code( $out->code );

		echo '<div class="notice notice-warning inline"><p>' . esc_html( $text ) . '</p>';

		if ( is_array( $errors ) && array() !== $errors ) {
			echo '<ul class="magneroseo-list">';

			foreach ( $errors as $field => $word ) {
				echo '<li>' . esc_html( (string) $field . ': ' . ( is_string( $word ) ? LinkEditMessages::code( $word ) : '' ) ) . '</li>';
			}

			echo '</ul>';
		}

		echo '</div>';
	}

	/**
	 * Prints the form of a request (a GET: sending it changes nothing).
	 *
	 * @param array<string, mixed> $input The fields as they were sent.
	 */
	private function print_request_form( array $input ): void {
		$value = static function ( string $name ) use ( $input ): string {
			$field = $input[ $name ] ?? '';

			return is_array( $field ) ? implode( ', ', array_map( 'strval', $field ) ) : (string) $field;
		};

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" id="magneroseo-link-edit-form">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $this->slug ) . '" /><input type="hidden" name="view" value="edit" />';
		echo '<table class="form-table" role="presentation"><tbody>';

		$kind = $value( 'kind' );

		echo '<tr><th scope="row"><label for="magneroseo-link-edit-kind">' . esc_html__( 'What to do', 'magnero-seo' ) . '</label></th><td><select name="kind" id="magneroseo-link-edit-kind">';

		foreach ( EditRequest::KINDS as $option ) {
			echo '<option value="' . esc_attr( $option ) . '"' . selected( $kind, $option, false ) . '>' . esc_html( LinkEditMessages::kind( $option ) ) . '</option>';
		}

		echo '</select></td></tr>';

		$this->print_row( 'magneroseo-link-edit-old-post', 'old_post_id', __( 'Old address: a post of this site (ID)', 'magnero-seo' ), $value( 'old_post_id' ), __( 'For "change the address of links". Give this or the old address below.', 'magnero-seo' ) );
		$this->print_row( 'magneroseo-link-edit-old-url', 'old_url', __( 'Old address: typed', 'magnero-seo' ), $value( 'old_url' ), __( 'Absolute http or https, or a path of this site such as /old-page/. Compared as an address, not as text; a trailing slash does not matter, a different query does.', 'magnero-seo' ) );
		$this->print_row( 'magneroseo-link-edit-new-post', 'new_post_id', __( 'New address / target: a post of this site (ID)', 'magnero-seo' ), $value( 'new_post_id' ), __( 'Must be published, public, indexable, not redirected by your rules and not canonical to another page. Needed for "link a phrase".', 'magnero-seo' ) );
		$this->print_row( 'magneroseo-link-edit-new-url', 'new_url', __( 'New address: another site', 'magnero-seo' ), $value( 'new_url' ), __( 'Only for "change the address of links": an absolute http or https address of another site. It is never requested.', 'magnero-seo' ) );
		$this->print_row( 'magneroseo-link-edit-phrase', 'phrase', __( 'Phrase', 'magnero-seo' ), $value( 'phrase' ), __( 'For "link a phrase": two to 80 characters, found as whole words. Case is decided below; the Turkish dotted and dotless I stay apart when the site language is Turkish.', 'magnero-seo' ) );

		echo '<tr><th scope="row"><label for="magneroseo-link-edit-case">' . esc_html__( 'Case', 'magnero-seo' ) . '</label></th><td><select name="case" id="magneroseo-link-edit-case">';
		echo '<option value="insensitive"' . selected( 'sensitive' !== $value( 'case' ), true, false ) . '>' . esc_html__( 'Ignore case', 'magnero-seo' ) . '</option>';
		echo '<option value="sensitive"' . selected( $value( 'case' ), 'sensitive', false ) . '>' . esc_html__( 'Match case', 'magnero-seo' ) . '</option></select></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-link-edit-max">' . esc_html__( 'Most links to the target per post', 'magnero-seo' ) . '</label></th><td><input type="number" min="1" max="5" step="1" name="max" id="magneroseo-link-edit-max" value="' . esc_attr( '' === $value( 'max' ) ? '1' : $value( 'max' ) ) . '" class="small-text" /></td></tr>';

		$this->print_row( 'magneroseo-link-edit-rule-ids', 'rule_ids', __( 'Rules to apply', 'magnero-seo' ), $value( 'rule_ids' ), __( 'For "apply the automatic link rules": rule IDs separated by commas (from the "Automatic links" tab); empty means every enabled rule.', 'magnero-seo' ) );

		echo '<tr><th scope="row"><label for="magneroseo-link-edit-mode">' . esc_html__( 'Which posts', 'magnero-seo' ) . '</label></th><td><select name="source_mode" id="magneroseo-link-edit-mode">';
		echo '<option value="ids"' . selected( $value( 'source_mode' ), 'ids', false ) . '>' . esc_html__( 'The posts I name (IDs below)', 'magnero-seo' ) . '</option>';
		echo '<option value="linking_old"' . selected( $value( 'source_mode' ), 'linking_old', false ) . '>' . esc_html__( 'Posts that link to the old post (from the last link scan)', 'magnero-seo' ) . '</option>';
		echo '<option value="search"' . selected( $value( 'source_mode' ), 'search', false ) . '>' . esc_html__( 'Posts whose text contains the old address or the phrase', 'magnero-seo' ) . '</option></select></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-link-edit-page">' . esc_html__( 'Page', 'magnero-seo' ) . '</label></th><td><input type="number" min="1" max="' . esc_attr( (string) Capacity::DISCOVERY_PAGES ) . '" step="1" name="found_page" id="magneroseo-link-edit-page" value="' . esc_attr( '' === $value( 'page' ) ? '1' : $value( 'page' ) ) . '" class="small-text" />';
		echo '<p class="description">' . esc_html( sprintf( /* translators: %d: most posts of one operation */ __( 'At most %d posts form one operation. Found posts are one page of that size, checked one by one against their real text; for more, make the next operation from the next page.', 'magnero-seo' ), Capacity::OBJECTS ) ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="magneroseo-link-edit-ids">' . esc_html__( 'Post IDs', 'magnero-seo' ) . '</label></th><td><textarea name="source_ids" id="magneroseo-link-edit-ids" rows="3" class="large-text code">' . esc_textarea( $value( 'source_ids' ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Post IDs separated by commas, spaces or lines. Only posts you may edit are previewed.', 'magnero-seo' ) . '</p></td></tr>';

		echo '</tbody></table><p class="magneroseo-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Show the preview (nothing is written)', 'magnero-seo' ) . '</button></p></form>';
	}

	/**
	 * Prints one text row of the request form.
	 *
	 * @param string $id          The id of the input.
	 * @param string $name        The name of the field.
	 * @param string $label       The label.
	 * @param string $value       The value.
	 * @param string $description What the field is for.
	 */
	private function print_row( string $id, string $name, string $label, string $value, string $description ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '" class="regular-text" autocomplete="off" /><p class="description">' . esc_html( $description ) . '</p></td></tr>';
	}

	/**
	 * Prints a preview that was just built (not stored), with the form that stores it.
	 *
	 * @param EditOutcome          $out   The outcome of the preview (with its plan).
	 * @param array<string, mixed> $input The fields of the request.
	 */
	private function print_plan( EditOutcome $out, array $input ): void {
		$plan = $out->plan;

		if ( null === $plan ) {
			return;
		}

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Preview', 'magnero-seo' ) . '</h3>';
		PanelKit::print_badge( $plan->is_refused() ? __( 'Refused', 'magnero-seo' ) : __( 'Nothing is written', 'magnero-seo' ), $plan->is_refused() ? 'is-warning' : 'is-neutral' );
		echo '</header>';

		if ( $plan->is_refused() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( LinkEditMessages::code( $plan->code ) ) . ( '' === $plan->detail ? '' : ' ' . esc_html( LinkEditMessages::code( $plan->detail ) ) ) . '</p></div>';
		} else {
			// The three real counts of the plan as numbers (the old sentence said the same three things): posts that would change, changes in all, and the bytes the journal of the operation would need.
			Ui::metrics_open();
			Ui::metric( __( 'Posts that would change', 'magnero-seo' ), number_format_i18n( $plan->planned() ) );
			Ui::metric( __( 'Changes in all', 'magnero-seo' ), number_format_i18n( $plan->edits() ) );
			Ui::metric( __( 'Bytes of the journal', 'magnero-seo' ), number_format_i18n( $plan->bytes ), __( 'Of its 256 KiB.', 'magnero-seo' ) );
			Ui::metrics_close();
		}

		if ( null !== $plan->target ) {
			echo '<p>' . esc_html( sprintf( /* translators: 1: post title, 2: address */ __( 'Links point to: %1$s (%2$s)', 'magnero-seo' ), '' === $plan->target->title ? __( '(no title)', 'magnero-seo' ) : $plan->target->title, $plan->target->url ) ) . '</p>';
		}

		foreach ( $plan->problems as $rule => $reason ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: 1: rule id, 2: why */ __( 'Rule %1$s was left out: %2$s', 'magnero-seo' ), $rule, LinkEditMessages::code( $reason ) ) ) . '</p>';
		}

		if ( $plan->more ) {
			$next = $this->query_of( $input );

			$next['found_page'] = (string) ( (int) ( $next['found_page'] ?? '1' ) + 1 );

			echo '<p>' . esc_html( sprintf( /* translators: %s: number of posts found */ __( '%s posts were found; this is one page of them. The rest is a separate operation:', 'magnero-seo' ), number_format_i18n( $plan->found ) ) ) . ' <a href="' . esc_url( PanelKit::url( $this->slug, array_merge( $next, array( 'view' => 'edit' ) ) ) ) . '">' . esc_html__( 'preview the next page', 'magnero-seo' ) . '</a></p>';
		}

		if ( $plan->capped ) {
			echo '<p class="description">' . esc_html__( 'The link facts list only the first posts that link here; run a link scan or use the text search for the rest.', 'magnero-seo' ) . '</p>';
		}

		$this->print_rows_table( $plan->rows, $plan->display, array() );

		if ( ! $plan->is_refused() && $plan->planned() > 0 ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="magneroseo-link-edit-save">';
			PanelKit::print_form_fields( self::PREVIEW );

			foreach ( $this->query_of( $input ) as $name => $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
			}

			echo '<p class="magneroseo-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Save this preview so that it can be confirmed', 'magnero-seo' ) . '</button> <span class="description">' . esc_html__( 'Nothing is written to any post by saving it.', 'magnero-seo' ) . '</span></p></form>';
		}

		echo '</div>';
	}

	/**
	 * Prints the table of the posts of a preview or an operation.
	 *
	 * @param array<int, ObjectRow>                                                                                                                       $rows    The rows.
	 * @param array<int, array{title: string, edit: string, fragments: array<int, array{prefix: string, before: string, after: string, suffix: string}>}> $display What to show for each post, by ID.
	 * @param array<int, bool>                                                                                                                            $stale   Posts whose text is no longer the previewed one, by ID.
	 */
	private function print_rows_table( array $rows, array $display, array $stale ): void {
		Ui::table_open( __( 'Posts of this change', 'magnero-seo' ) );
		echo '<thead><tr><th scope="col">' . esc_html__( 'Post', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Result', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Changes', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Left alone, and exact text', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$shown = $display[ $row->post ] ?? array(
				'title'     => '',
				'edit'      => '',
				'fragments' => array(),
			);

			echo '<tr><td>' . esc_html( '' === $shown['title'] ? '#' . $row->post : $shown['title'] . ' (#' . $row->post . ')' );

			if ( '' !== $shown['edit'] ) {
				echo ' <a href="' . esc_url( $shown['edit'] ) . '">' . esc_html__( 'Edit', 'magnero-seo' ) . '</a>';
			}

			echo '</td><td>';
			PanelKit::print_badge( LinkEditMessages::state( $row->state ), ObjectRow::APPLIED === $row->state || ObjectRow::PENDING === $row->state ? 'is-success' : ( ObjectRow::SKIPPED === $row->state ? '' : 'is-warning' ) );

			if ( '' !== $row->code ) {
				echo ' ' . esc_html( LinkEditMessages::code( $row->code ) );
			}

			if ( ! empty( $stale[ $row->post ] ) ) {
				echo ' ' . esc_html__( 'The text changed since the preview, so this post would be left as it is.', 'magnero-seo' );
			}

			$undo = LinkEditMessages::undo( $row->undo );

			if ( '' !== $undo ) {
				echo '<br />';
				PanelKit::print_badge( $undo, ObjectRow::UNDO_DONE === $row->undo ? 'is-success' : 'is-warning' );

				if ( '' !== $row->undo_code ) {
					echo ' ' . esc_html( LinkEditMessages::code( $row->undo_code ) );
				}
			}

			echo '</td><td>' . esc_html( number_format_i18n( $row->edits ) ) . '</td><td>';

			$left = array();

			foreach ( $row->skips as $reason => $count ) {
				$left[] = LinkEditMessages::skip( (string) $reason ) . ' ×' . number_format_i18n( $count );
			}

			if ( array() !== $left ) {
				echo '<p class="description">' . esc_html( implode( '; ', $left ) ) . '</p>';
			}

			if ( array() !== $shown['fragments'] ) {
				echo '<ul class="magneroseo-list">';

				foreach ( $shown['fragments'] as $fragment ) {
					echo '<li><code>' . esc_html( $fragment['prefix'] ) . '<del>' . esc_html( $fragment['before'] ) . '</del><ins>' . esc_html( $fragment['after'] ) . '</ins>' . esc_html( $fragment['suffix'] ) . '</code></li>';
				}

				echo '</ul>';

				if ( $row->edits > count( $shown['fragments'] ) ) {
					echo '<p class="description">' . esc_html( sprintf( /* translators: %s: number of changes that are not shown */ __( '%s more changes of this post are not shown here; all are written exactly as planned.', 'magnero-seo' ), number_format_i18n( $row->edits - count( $shown['fragments'] ) ) ) ) . '</p>';
				}
			}

			echo '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
	}

	/**
	 * Prints the "Changes" tab: the operations, and one of them in detail.
	 */
	private function render_history(): void {
		// The notice of the last request, as text. A request that was about an operation names it in the address, and the drawer of that operation carries the notice (so that it is seen where the operation
		// is, and not behind the layer); in every other case, and whenever no drawer ends up printed (below), the notice stands on the tab, once.
		$notice   = $this->notice_html();
		$selected = PanelKit::query( 'edit_op' );
		$selected = null !== $selected && 1 === preg_match( '/^[0-9a-f]{32}$/D', $selected ) ? $selected : null;
		$carried  = null !== $selected && '' !== $notice;

		if ( ! $carried ) {
			echo wp_kses( $notice, Kses::admin() );
		}

		if ( ! $this->gates->can_content() ) {
			echo $carried ? wp_kses( $notice, Kses::admin() ) : '';
			echo '<div class="magneroseo-card">';
			Ui::state( 'locked', __( 'You are not allowed to change the links inside posts.', 'magnero-seo' ), '', '', '', true );
			echo '</div>';

			return;
		}

		$operations = $this->actions->link_edit_operations();

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Changes of links', 'magnero-seo' );
		Ui::tip( __( 'A preview is kept for 24 hours. At most eight operations are kept. Operations that hold nothing to roll back (expired previews, cancelled or rolled back ones) are dropped first, oldest first, when room is needed. An operation that still holds a rollback is never dropped to make room: when eight of them run or hold a rollback, a new preview is refused until you roll one back or give up its rollback on purpose. The rollback of an operation is kept in the post itself (the exact changed text, a few kilobytes) until you roll it back or give it up; uninstalling the plugin removes it according to your data settings.', 'magnero-seo' ), __( 'Changes of links', 'magnero-seo' ), 'magneroseo-link-changes-about' );
		echo '</h3></header>';

		if ( null === $operations ) {
			echo $carried ? wp_kses( $notice, Kses::admin() ) : '';
			echo '<div class="notice notice-error inline"><p>' . esc_html( LinkEditMessages::code( 'ledger_blocked' ) ) . '</p></div></div>';

			return;
		}

		if ( array() === $operations ) {
			echo $carried ? wp_kses( $notice, Kses::admin() ) : '';
			Ui::state( 'empty', __( 'No change of links is waiting or kept. Start one on the "Edit links" tab.', 'magnero-seo' ), '', '', '', true );
			echo '</div>';

			return;
		}

		Ui::table_open( __( 'Changes of links', 'magnero-seo' ) );
		echo '<thead><tr><th scope="col">' . esc_html__( 'Started', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'What', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Status', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Posts', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Written', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Can be rolled back', 'magnero-seo' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Open', 'magnero-seo' ) . '</span></th></tr></thead><tbody>';

		foreach ( $operations as $op ) {
			$counts = $op->counts();

			echo '<tr><td>' . esc_html( PanelKit::time( $op->created ) ) . '</td><td>' . esc_html( LinkEditMessages::kind( $op->kind ) ) . '</td><td>';
			PanelKit::print_badge( LinkEditMessages::status( $op->status ), LinkEditMessages::tone( $op->status ) );
			echo '</td><td>' . esc_html( number_format_i18n( $counts['objects'] ) ) . '</td><td>' . esc_html( number_format_i18n( $counts['applied'] ) ) . '</td><td>' . esc_html( number_format_i18n( $op->promised() ) ) . '</td><td><a href="' . esc_url(
				PanelKit::url(
					$this->slug,
					array(
						'view'    => 'history',
						'edit_op' => $op->id,
					)
				)
			) . '">' . esc_html__( 'Open', 'magnero-seo' ) . '</a></td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '</div>';

		if ( null === $selected ) {
			return;
		}

		$op = $this->actions->link_edit_operation( $selected );

		if ( null === $op ) {
			// No drawer will be printed for an operation that does not exist: the notice that was kept for it stands here, with the refusal.
			echo $carried ? wp_kses( $notice, Kses::admin() ) : '';
			echo '<div class="notice notice-warning inline"><p>' . esc_html( LinkEditMessages::code( 'operation_not_found' ) ) . '</p></div>';

			return;
		}

		$this->render_operation( $op, $carried ? $notice : '' );
	}

	/**
	 * Prints one operation: its facts, the forms that act on it and its posts.
	 *
	 * @param Operation $op     The operation.
	 * @param string    $notice The notice of the request that led here, already built from escaped parts; empty for none.
	 */
	private function render_operation( Operation $op, string $notice = '' ): void {
		$details = $this->actions->link_edit_details( $op );

		if ( null === $details ) {
			// No drawer is printed, so the notice that was kept for it stands on the tab.
			echo wp_kses( $notice, Kses::admin() );

			return;
		}

		$counts = $op->counts();

		// The detail of the original design is a drawer (a card in the flow without the script). The notice of the request that led here is its first line, so that a result or a refusal is seen where the
		// operation is; the marker after it asks the shared script to open the drawer (a fixed id; nothing from the address is printed).
		Ui::layer_open( self::OPERATION_LAYER, LinkEditMessages::kind( $op->kind ), 'drawer' );
		echo wp_kses( $notice, Kses::admin() );
		echo '<p>';
		PanelKit::print_badge( LinkEditMessages::status( $op->status ), LinkEditMessages::tone( $op->status ) );
		echo '</p>';

		// The real counts of the operation as numbers (the two sentences that said them are the same facts); a number that is not known is not printed.
		Ui::metrics_open();
		Ui::metric( __( 'Posts in all', 'magnero-seo' ), number_format_i18n( $counts['objects'] ) );
		Ui::metric( __( 'Written', 'magnero-seo' ), number_format_i18n( $counts['applied'] ) );
		Ui::metric( __( 'Conflicts', 'magnero-seo' ), number_format_i18n( $counts['conflict'] ), '', $counts['conflict'] > 0 ? 'warning' : '' );
		Ui::metric( __( 'Blocked or failed', 'magnero-seo' ), number_format_i18n( $counts['blocked'] + $counts['failed'] ), '', $counts['blocked'] + $counts['failed'] > 0 ? 'warning' : '' );
		Ui::metric( __( 'Not changed', 'magnero-seo' ), number_format_i18n( $counts['skipped'] ) );
		Ui::metric( __( 'Can still be taken back', 'magnero-seo' ), number_format_i18n( $op->promised() ) );
		Ui::metric( __( 'Taken back', 'magnero-seo' ), number_format_i18n( $counts['undone'] ) );
		Ui::metric( __( 'Rollback conflicts', 'magnero-seo' ), number_format_i18n( $counts['undo_conflict'] + $counts['undo_failed'] ), '', $counts['undo_conflict'] + $counts['undo_failed'] > 0 ? 'warning' : '' );
		Ui::metrics_close();

		echo '<dl class="magneroseo-facts">';
		echo '<div><dt>' . esc_html__( 'Started', 'magnero-seo' ) . '</dt><dd>' . esc_html( PanelKit::time( $op->created ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Last change', 'magnero-seo' ) . '</dt><dd>' . esc_html( PanelKit::time( $op->updated ) ) . '</dd></div>';

		if ( Operation::PREVIEW === $op->status ) {
			echo '<div><dt>' . esc_html__( 'Can be confirmed until', 'magnero-seo' ) . '</dt><dd>' . esc_html( PanelKit::time( $op->expires ) ) . '</dd></div>';
		}

		echo '<div><dt>' . esc_html__( 'Digest and revision', 'magnero-seo' ) . '</dt><dd><code>' . esc_html( $op->digest ) . '</code> / ' . esc_html( (string) $op->revision ) . '</dd></div></dl>';

		if ( $counts['writing'] > 0 || $counts['undoing'] > 0 ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Some posts are in doubt: a batch was interrupted before it said how it ended. Use "Check the posts in doubt" (or run the next batch): each is settled by comparing its stored text with the planned and the written one, and nothing is written for that.', 'magnero-seo' ) . '</p></div>';
		}

		echo '<div class="magneroseo-actions">';
		$this->print_operation_forms( $op, $counts );
		echo '</div>';

		if ( $details['hidden'] > 0 ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: %s: number of posts */ __( '%s posts of this operation are not listed because you may not edit them.', 'magnero-seo' ), number_format_i18n( $details['hidden'] ) ) ) . '</p>';
		}

		$display = array();
		$stale   = array();

		foreach ( $details['shown'] as $post => $shown ) {
			$display[ $post ] = array(
				'title'     => $shown['title'],
				'edit'      => $shown['edit'],
				'fragments' => $shown['fragments'],
			);
		}

		// A post that is still waiting in a preview whose text is no longer the previewed one would be left as it is when the preview is confirmed.
		foreach ( $details['rows'] as $row ) {
			if ( Operation::PREVIEW === $op->status && ObjectRow::PENDING === $row->state && isset( $details['shown'][ $row->post ] ) && ! $details['shown'][ $row->post ]['current'] ) {
				$stale[ $row->post ] = true;
			}
		}

		$this->print_rows_table( $details['rows'], $display, $stale );

		// The foot of the drawer: the one button that closes it (the script shows it; without the script the drawer is a card on the page and nothing is closed).
		Ui::layer_foot( 'drawer' );
		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';
		Ui::layer_close( true );
		echo '<span hidden data-magneroseo-initial-layer="' . esc_attr( self::OPERATION_LAYER ) . '"></span>';
	}

	/**
	 * Prints the forms that act on an operation, by its status.
	 *
	 * @param Operation          $op     The operation.
	 * @param array<string, int> $counts The counts of the operation.
	 */
	private function print_operation_forms( Operation $op, array $counts ): void {
		if ( Operation::PREVIEW === $op->status && $op->expires >= time() ) {
			$this->print_form(
				$op,
				self::APPLY,
				'confirm-apply',
				__( 'Write these changes to the posts', 'magnero-seo' ),
				array(
					'digest'   => $op->digest,
					'revision' => (string) $op->revision,
				),
				__( 'Yes, write exactly the changes shown above to these posts.', 'magnero-seo' ),
				'button button-primary'
			);
			$this->print_form( $op, self::CANCEL, 'discard', __( 'Discard this preview', 'magnero-seo' ), array(), '', 'button' );
		}

		if ( $op->is_running() ) {
			$this->print_form( $op, self::STEP, 'step', __( 'Run the next batch now', 'magnero-seo' ), array(), '', 'button' );
			$this->print_form( $op, self::RESUME, 'resume', __( 'Resume (new run)', 'magnero-seo' ), array(), '', 'button' );
			$this->print_form( $op, self::CANCEL, 'stop', __( 'Stop', 'magnero-seo' ), array(), '', 'button' );
		}

		if ( ! $op->is_running() && ( $counts['writing'] > 0 || $counts['undoing'] > 0 ) ) {
			$this->print_form( $op, self::STEP, 'check', __( 'Check the posts in doubt', 'magnero-seo' ), array(), '', 'button' );
		}

		if ( in_array( $op->status, array( Operation::COMPLETED, Operation::CANCELLED, Operation::ROLLED_BACK ), true ) && $op->promised() > 0 ) {
			$this->print_form( $op, self::ROLLBACK, 'rollback', __( 'Roll back the written changes', 'magnero-seo' ), array(), __( 'Yes, take back what was written. A post that was edited since stays as it is.', 'magnero-seo' ), 'button' );
		}

		if ( in_array( $op->status, array( Operation::COMPLETED, Operation::CANCELLED, Operation::ROLLED_BACK, Operation::RELEASING ), true ) ) {
			$this->print_form( $op, self::RELEASE, 'release', __( 'Give up the rollback and remove this operation', 'magnero-seo' ), array(), __( 'Yes, remove the journal of this operation. No post is changed, but it can not be rolled back afterwards.', 'magnero-seo' ), 'button' );
		}
	}

	/**
	 * Prints one small POST form of an operation.
	 *
	 * @param Operation             $op      The operation.
	 * @param string                $action  The admin-post action (and nonce action).
	 * @param string                $suffix  What makes the id of the form unique among the forms of the operation.
	 * @param string                $label   The button.
	 * @param array<string, string> $hidden  Hidden fields.
	 * @param string                $confirm The text of the confirmation box, empty for none.
	 * @param string                $button  The class of the button.
	 */
	private function print_form( Operation $op, string $action, string $suffix, string $label, array $hidden, string $confirm, string $button ): void {
		$id = 'magneroseo-link-edit-' . $suffix . '-' . $op->id;

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $id ) . '" class="magneroseo-inline-form">';
		PanelKit::print_form_fields( $action );
		echo '<input type="hidden" name="op" value="' . esc_attr( $op->id ) . '" />';

		foreach ( $hidden as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}

		if ( '' !== $confirm ) {
			echo '<label for="' . esc_attr( $id . '-confirm' ) . '"><input type="checkbox" name="confirm" value="1" id="' . esc_attr( $id . '-confirm' ) . '" required="required" /> ' . esc_html( $confirm ) . '</label> ';
		}

		echo '<button type="submit" class="' . esc_attr( $button ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	/**
	 * Prints the "Automatic links" tab: the settings and the rules.
	 */
	private function render_rules(): void {
		$set = $this->actions->link_rules();

		if ( null === $set ) {
			echo '<div class="magneroseo-card"><div class="notice notice-error inline"><p>' . esc_html( LinkEditMessages::code( 'rules_blocked' ) ) . '</p></div></div>';

			return;
		}

		$site = $this->gates->can_site_work();

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Automatic links', 'magnero-seo' );
		Ui::tip( __( 'A rule says: when this phrase is found as whole words in the text of a post, it may be linked to this post. A rule changes nothing by itself. It is used in two separate ways. First, as the input of a preview on the "Edit links" tab ("apply the automatic link rules"): the same preview, confirmation, journal and rollback as any other change, which is the only way a rule ever changes stored text. Second, only when you switch it on below, to add links to the page that is sent to a visitor, without storing anything. Output-time linking is off by default, adds no more than the number you choose to one page, works only on the main content of a single published, indexable page, and never links inside links, headings, code, buttons, shortcodes or block settings, nor a page to itself.', 'magnero-seo' ), __( 'Automatic links', 'magnero-seo' ), 'magneroseo-link-auto-about' );
		echo '</h3>';
		PanelKit::print_badge( $set->render ? __( 'Saved: on', 'magnero-seo' ) : __( 'Saved: off', 'magnero-seo' ), $set->render ? 'is-success' : 'is-neutral' );
		echo '</header>';

		if ( $site ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="magneroseo-link-rules-settings">';
			PanelKit::print_form_fields( self::SETTINGS );
			// The rows of the original "automation" interior: the output-time switch (off by default), the most links added to one page, and the per-target limit. The fields, their names and ids are unchanged.
			echo '<input type="hidden" name="render" value="0" /><table class="form-table" role="presentation">';
			echo '<tr><th scope="row">' . esc_html__( 'Output-time linking', 'magnero-seo' ) . '</th><td><label for="magneroseo-link-rules-render"><input type="checkbox" name="render" value="1" id="magneroseo-link-rules-render"' . checked( $set->render, true, false ) . ' /> ' . esc_html__( 'Add the links of the enabled rules to pages while they are shown (nothing is stored)', 'magnero-seo' ) . '</label></td></tr>';
			echo '<tr><th scope="row"><label for="magneroseo-link-rules-max">' . esc_html__( 'Most links added to one page', 'magnero-seo' ) . '</label></th><td><input type="number" min="1" max="' . esc_attr( (string) Capacity::RENDER_LINKS ) . '" step="1" name="render_max" id="magneroseo-link-rules-max" value="' . esc_attr( (string) $set->render_max ) . '" class="small-text" /></td></tr>';
			echo '<tr><th scope="row"><label for="magneroseo-link-rules-target">' . esc_html__( 'Most links to one target in one post (existing links count)', 'magnero-seo' ) . '</label></th><td><input type="number" min="1" max="' . esc_attr( (string) RuleSet::MAX_PER_TARGET ) . '" step="1" name="per_target" id="magneroseo-link-rules-target" value="' . esc_attr( (string) $set->per_target ) . '" class="small-text" /></td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'Stored text', 'magnero-seo' ) . '</th><td><span class="magneroseo-badge is-success">' . esc_html__( 'Preview and confirmation required', 'magnero-seo' ) . '</span> <span class="description">' . esc_html__( 'A rule changes stored text only through a preview that you confirm.', 'magnero-seo' ) . '</span></td></tr></table>';
			echo '<p class="magneroseo-actions"><button type="submit" class="button">' . esc_html__( 'Save the settings', 'magnero-seo' ) . '</button></p></form>';
		} else {
			echo '<p>' . esc_html( sprintf( /* translators: 1: on or off, 2: links */ __( 'Output-time linking is %1$s; it adds at most %2$s links to a page. Only an administrator can change this.', 'magnero-seo' ), $set->render ? __( 'on', 'magnero-seo' ) : __( 'off', 'magnero-seo' ), number_format_i18n( $set->render_max ) ) ) . '</p>';
		}

		echo '</div><div class="magneroseo-card"><header><h3>' . esc_html( sprintf( /* translators: %d: number of rules */ _n( '%d rule', '%d rules', count( $set->rules ), 'magnero-seo' ), count( $set->rules ) ) ) . '</h3></header>';

		if ( array() === $set->rules ) {
			Ui::state( 'empty', __( 'There are no rules yet.', 'magnero-seo' ), '', '', '', true );
		}

		foreach ( $set->rules as $rule ) {
			$this->print_rule_form( $rule, $site );
		}

		if ( $site && count( $set->rules ) < Capacity::RULES ) {
			echo '<h4>' . esc_html__( 'Add a rule', 'magnero-seo' ) . '</h4>';
			$this->print_rule_form( null, true );
		}

		echo '</div>';
	}

	/**
	 * Prints the form of one rule (a new one when none is given), and the form that removes it.
	 *
	 * @param Rule|null $rule The rule, null for a new one.
	 * @param bool      $site Whether the user may change rules.
	 */
	private function print_rule_form( ?Rule $rule, bool $site ): void {
		$key   = null === $rule ? 'new' : $rule->id;
		$title = null === $rule ? '' : $this->rule_target_title( $rule->target );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="magneroseo-link-rule-' . esc_attr( $key ) . '" class="magneroseo-inline-form">';
		PanelKit::print_form_fields( self::RULE );
		echo '<input type="hidden" name="rule" value="' . esc_attr( null === $rule ? '' : $rule->id ) . '" />';

		// The fields of one rule on one wrapping line (a rule is a small form of its own, never a row of a table that would split its form).
		echo '<div class="magneroseo-actions">';

		if ( null !== $rule ) {
			echo '<code>' . esc_html( $rule->id ) . '</code> ';
		}

		echo '<label for="magneroseo-link-rule-' . esc_attr( $key ) . '-phrase">' . esc_html__( 'Phrase', 'magnero-seo' ) . '</label> <input type="text" name="phrase" id="magneroseo-link-rule-' . esc_attr( $key ) . '-phrase" value="' . esc_attr( null === $rule ? '' : $rule->phrase ) . '"' . ( $site ? '' : ' readonly="readonly"' ) . ' maxlength="320" /> ';
		echo '<label for="magneroseo-link-rule-' . esc_attr( $key ) . '-post">' . esc_html__( 'Target post ID', 'magnero-seo' ) . '</label> <input type="number" min="1" step="1" name="post_id" id="magneroseo-link-rule-' . esc_attr( $key ) . '-post" value="' . esc_attr( null === $rule ? '' : (string) $rule->target ) . '" class="small-text"' . ( $site ? '' : ' readonly="readonly"' ) . ' /> ';

		if ( '' !== $title ) {
			echo '<span class="description">' . esc_html( $title ) . '</span> ';
		}

		echo '<select name="case" id="magneroseo-link-rule-' . esc_attr( $key ) . '-case" aria-label="' . esc_attr__( 'Case', 'magnero-seo' ) . '"><option value="insensitive"' . selected( null === $rule ? 'insensitive' : $rule->case, 'insensitive', false ) . '>' . esc_html__( 'Ignore case', 'magnero-seo' ) . '</option><option value="sensitive"' . selected( null === $rule ? 'insensitive' : $rule->case, 'sensitive', false ) . '>' . esc_html__( 'Match case', 'magnero-seo' ) . '</option></select> ';
		echo '<select name="mode" id="magneroseo-link-rule-' . esc_attr( $key ) . '-mode" aria-label="' . esc_attr__( 'Occurrences', 'magnero-seo' ) . '"><option value="first"' . selected( null === $rule ? 'first' : $rule->mode, 'first', false ) . '>' . esc_html__( 'First occurrence only', 'magnero-seo' ) . '</option><option value="all"' . selected( null === $rule ? 'first' : $rule->mode, 'all', false ) . '>' . esc_html__( 'Up to this many', 'magnero-seo' ) . '</option></select> ';
		echo '<input type="number" min="1" max="' . esc_attr( (string) Rule::MAX_PER_POST ) . '" step="1" name="max" id="magneroseo-link-rule-' . esc_attr( $key ) . '-max" value="' . esc_attr( null === $rule ? '1' : (string) $rule->max ) . '" class="small-text" aria-label="' . esc_attr__( 'Most links per post', 'magnero-seo' ) . '" /> ';
		echo '<input type="hidden" name="enabled" value="0" /><label for="magneroseo-link-rule-' . esc_attr( $key ) . '-enabled"><input type="checkbox" name="enabled" value="1" id="magneroseo-link-rule-' . esc_attr( $key ) . '-enabled"' . checked( null === $rule ? true : $rule->enabled, true, false ) . ' /> ' . esc_html__( 'Enabled', 'magnero-seo' ) . '</label> ';

		if ( $site ) {
			echo '<button type="submit" class="button">' . esc_html( null === $rule ? __( 'Add the rule', 'magnero-seo' ) : __( 'Save', 'magnero-seo' ) ) . '</button>';
		}

		echo '</div></form>';

		if ( null !== $rule && $site ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="magneroseo-link-rule-delete-' . esc_attr( $rule->id ) . '" class="magneroseo-inline-form">';
			PanelKit::print_form_fields( self::RULE_DELETE );
			echo '<input type="hidden" name="rule" value="' . esc_attr( $rule->id ) . '" /><button type="submit" class="button-link-delete">' . esc_html__( 'Remove this rule', 'magnero-seo' ) . '</button></form>';
		}
	}

	/**
	 * The title of a rule target only when the target is publicly viewable or the current user may edit it, so a private, draft or password-protected post title is not disclosed.
	 *
	 * @param int $post_id Target post id.
	 */
	private function rule_target_title( int $post_id ): string {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return '';
		}

		$public = 'publish' === $post->post_status && '' === (string) $post->post_password && is_post_type_viewable( (string) $post->post_type );

		if ( ! $public && ! current_user_can( 'edit_post', $post_id ) ) {
			return '';
		}

		return wp_strip_all_tags( get_the_title( $post ) );
	}
}
