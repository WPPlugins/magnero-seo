<?php
/**
 * The advanced schema part of the Schema screen: the types, the templates, their entries and a preview.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Schema\Advanced\Condition;
use MagneroSEO\Domain\Schema\Advanced\Diagnostic;
use MagneroSEO\Domain\Schema\Advanced\Entry;
use MagneroSEO\Domain\Schema\Advanced\FormInput;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\Template;
use MagneroSEO\Domain\Schema\Advanced\Tokens;
use MagneroSEO\Domain\Schema\Advanced\Types;
use MagneroSEO\Infrastructure\WordPress\Localization\SchemaLabels;
use MagneroSEO\Infrastructure\WordPress\Localization\SchemaPreviewMessages;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Management;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Result;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;

/**
 * The advanced schema content of the Schema screen: what the fourteen types are and need, the named templates (create, change, switch off, delete), the
 * typed entries of each template, and a preview of what the templates would write for a post. It prints content only; the heading, the place in the menu
 * and the settings form belong to the settings page, which calls render() and, after its own form, render_forms(). It is a thin screen over
 * TemplateManagement: every rule (strict reading, revision, capacity, order of the templates, conflicts) lives in the service.
 *
 * Writes. Every change is a POST to one action ("magneroseo_schema_templates") that names its operation, with its own nonce, the permission of the screen
 * (an injected closure, the SETTINGS permission, administrators only today) and then the permission check of the service. A GET changes nothing (the edit
 * and add links and the notice are navigation). The page is made from a fresh read and its forms carry the revision of what they show: when somebody
 * changed the templates meanwhile, the service refuses the change as stale and nothing is saved. A refused form is kept for two minutes per user (the
 * existing form transient) so that what was typed is shown again with the reasons.
 *
 * The screen sits inside the settings form, and a form cannot hold a form: every control belongs to one of four forms printed after it (render_forms())
 * through its "form" attribute, and none of them is a setting. The four forms are kept apart on purpose: the buttons that delete share no form with a
 * text field, so the Enter key in a field can never delete anything.
 *
 * The template form and the entry form are dialogs (Ui::layer_open(), ids magneroseo-schema-template and magneroseo-schema-entry): cards on the page without the
 * script, layers with it. What the address asks for (a template to change, an entry or a type to add, or a refused form shown again) is announced to the script
 * with a marker (data-magneroseo-initial-layer) that names one of those two fixed ids; the address itself is never an instruction to the script.
 *
 * Nothing printed here promises a search appearance for any type: the minimums are the local rules of the product.
 */
final class SchemaPanel {

	/**
	 * The admin-post action of every change, which is also the action of the nonce.
	 */
	public const ACTION = 'magneroseo_schema_templates';

	/**
	 * The ids of the four forms the controls belong to: the delete buttons, the template, the entry of a template and the preview.
	 */
	public const LIST_FORM     = 'magneroseo-schema-list-form';
	public const TEMPLATE_FORM = 'magneroseo-schema-template-form';
	public const ENTRY_FORM    = 'magneroseo-schema-entry-form';
	public const PREVIEW_FORM  = 'magneroseo-schema-preview-form';

	/**
	 * The query words that choose what the page shows: the template being edited, the entry being edited, the type of a new entry and the retry marker.
	 */
	private const Q_TEMPLATE = 'magneroseo_tpl';
	private const Q_ENTRY    = 'magneroseo_entry';
	private const Q_NEW      = 'magneroseo_new';
	private const Q_RETRY    = 'magneroseo_retry';

	/**
	 * The query words of the preview: the template and the post it is made for. The preview only reads, so it is a GET of the Schema screen itself.
	 */
	private const Q_PREVIEW_TEMPLATE = 'magneroseo_preview_template';
	private const Q_PREVIEW_POST     = 'magneroseo_preview_post';

	/**
	 * The id of the form that asks for a preview. It is a GET form (a preview changes nothing), kept apart from the four forms that post.
	 */
	public const PREVIEW_VIEW_FORM = 'magneroseo-schema-preview-view';

	/**
	 * The most bytes of one posted field kept for the form that is shown again after a refusal.
	 */
	private const REMEMBER_BYTES = 8192;

	/**
	 * The revision of the template document the page was made from, for the forms that are printed after it.
	 *
	 * @var string
	 */
	private string $revision = '';

	/**
	 * What a refused form had in it, read once for the page (the transient is dropped as it is read).
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $recalled = null;

	/**
	 * Gives true while the current person may manage the templates.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * Creates the panel.
	 *
	 * @param Management         $management The services of the advanced schema.
	 * @param SettingsRepository $settings   The site settings (the state of the schema module).
	 * @param Closure|null       $can        Gives true while the current person may manage the templates: the same closure the service was given; manage_options when null.
	 */
	public function __construct(
		private readonly Management $management,
		private readonly SettingsRepository $settings,
		?Closure $can = null,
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
	 * The address of the Schema screen, with some arguments.
	 *
	 * @param array<string, string> $args   The arguments.
	 * @param bool                  $update Whether to add the marker that makes WordPress print the messages kept for the next page.
	 */
	public function screen_url( array $args = array(), bool $update = false ): string {
		$args['page'] = AdminNavigation::SLUG_PREFIX . 'schema';

		if ( $update ) {
			$args['settings-updated'] = 'true';
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Prints the advanced schema content of the screen. Only the screen that is the page reads the templates; any other page of the document says where
	 * they are.
	 *
	 * @param bool $active Whether the Schema screen is the page that was asked for.
	 */
	public function render( bool $active ): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		if ( ! $active ) {
			$this->section_open( 'library', __( 'Schema library', 'magnero-seo' ) );

			echo '<div class="magneroseo-card"><h3>' . esc_html__( 'Advanced schema', 'magnero-seo' ) . '</h3>';
			Ui::state( 'empty', __( 'The types and the templates are read when you open this screen', 'magnero-seo' ), __( 'They are shown when you open the Schema screen from the menu.', 'magnero-seo' ), __( 'Open Schema', 'magnero-seo' ), $this->screen_url(), true );
			echo '</div>';

			$this->section_close();

			return;
		}

		$snapshot = $this->management->templates->snapshot();

		if ( null === $snapshot ) {
			return;
		}

		$this->revision = $snapshot['revision'];
		$this->recalled = $this->recall();

		$editing = $this->edited_template( $snapshot );

		// The first two tabs of the original schema screen: the library (what the module says and the types) and the templates with their conditions (the table, the
		// entries of the template being edited and the two dialogs). The third, the site identity, is a section of the settings page. Each section is a part of the
		// screen, so what a dialog opens is inside the tab that holds it. The preview of a template on a post has no counterpart in the original design; it is a real
		// extension and comes last, after the template form, so every read and print keeps the order it had before the sections.
		$this->section_open( 'library', __( 'Schema library', 'magnero-seo' ) );
		$this->render_overview( $snapshot );
		$this->render_types( $editing, $snapshot['writable'] );
		$this->section_close();

		$this->section_open( 'templates', __( 'Templates & conditions', 'magnero-seo' ) );
		$this->render_templates( $snapshot, $editing );

		// Whether the entry dialog was really printed (not whether the address carries a word for it): the template dialog is announced only when it was not.
		$entry_dialog = null !== $editing && $snapshot['writable'] && $this->render_entries( $editing );

		if ( $snapshot['writable'] ) {
			$this->render_template_form( $editing, $entry_dialog );
			$this->render_preview();
		}

		$this->section_close();
	}

	/**
	 * Opens a section of the Schema screen. The script turns the sections of a screen into tabs; without it they follow each other, each under its heading.
	 *
	 * @param string $section Section id.
	 * @param string $label   Section heading.
	 */
	private function section_open( string $section, string $label ): void {
		echo '<section class="magneroseo-section" id="' . esc_attr( ( new AdminNavigation() )->section_dom_id( 'schema', $section ) ) . '" data-section="' . esc_attr( $section ) . '" data-label="' . esc_attr( $label ) . '"><h3 class="magneroseo-section-title">' . esc_html( $label ) . '</h3>';
	}

	/**
	 * Closes a section.
	 */
	private function section_close(): void {
		echo '</section>';
	}

	/**
	 * Prints the four forms the controls belong to. They are printed after the settings form, because a form cannot hold a form; each holds the action,
	 * the nonce and the revision the page was made from, and nothing the user can see.
	 */
	public function render_forms(): void {
		foreach ( array( self::LIST_FORM, self::TEMPLATE_FORM, self::ENTRY_FORM, self::PREVIEW_FORM ) as $id ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $id ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
			echo '<input type="hidden" name="magneroseo_revision" value="' . esc_attr( $this->revision ) . '" />';
			echo '</form>';
		}

		// The preview form only reads: it asks for the Schema screen again, with the template and the post in the address.
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) . '#magneroseo-schema-preview' ) . '" id="' . esc_attr( self::PREVIEW_VIEW_FORM ) . '"><input type="hidden" name="page" value="' . esc_attr( AdminNavigation::SLUG_PREFIX . 'schema' ) . '" /></form>';
	}

	/**
	 * The form target: one change or one preview, then back to the screen with a message.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the schema templates.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes a template.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Templates are changed with the forms of the Schema screen only.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		// Tags are stripped while percent-encoding (e.g. template URLs) and line breaks stay intact; every field is read below as text and judged strictly by the service.
		$post      = map_deep( wp_unslash( $_POST ), 'wp_strip_all_tags' );
		$operation = isset( $post['magneroseo_op'] ) && is_string( $post['magneroseo_op'] ) ? $post['magneroseo_op'] : '';
		$revision  = isset( $post['magneroseo_revision'] ) && is_string( $post['magneroseo_revision'] ) ? $post['magneroseo_revision'] : '';

		if ( 'preview' === $operation ) {
			$this->preview( $post );
		}

		$outcome = $this->run( $operation, $post, $revision );

		add_settings_error( SettingsRepository::OPTION, 'magneroseo_schema_' . $outcome['code'], $outcome['message'], $outcome['ok'] ? 'success' : 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		if ( null !== $outcome['remember'] ) {
			set_transient( OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id(), $outcome['remember'], 120 );
		}

		// A change of a template (made, saved, an entry added or deleted) comes back to the Templates tab, where that template and its entries are shown; anything else to the first tab.
		$fragment = isset( $outcome['args'][ self::Q_TEMPLATE ] ) ? '#' . ( new AdminNavigation() )->section_dom_id( 'schema', 'templates' ) : '';

		wp_safe_redirect( $this->screen_url( $outcome['args'], true ) . $fragment );
		exit;
	}

	/**
	 * Does what the posted form asks and says what happened.
	 *
	 * @param string                  $operation The operation: save_template, save_entry or a delete with the identifiers after a colon.
	 * @param array<array-key, mixed> $post      The posted fields, without the slashes WordPress added.
	 * @param string                  $revision  The revision the form was made from.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private function run( string $operation, array $post, string $revision ): array {
		$parts = explode( ':', $operation );
		$verb  = $parts[0];

		if ( 'save_template' === $verb ) {
			return $this->save_template( $post, $revision );
		}

		if ( 'save_entry' === $verb ) {
			return $this->save_entry( $post, $revision );
		}

		if ( 'delete_template' === $verb && isset( $parts[1] ) ) {
			return $this->outcome( $this->management->templates->delete( $parts[1], $revision ), __( 'The template was deleted.', 'magnero-seo' ), array(), null );
		}

		if ( 'delete_entry' === $verb && isset( $parts[1], $parts[2] ) ) {
			return $this->outcome( $this->management->templates->delete_entry( $parts[1], $parts[2], $revision ), __( 'The entry was deleted.', 'magnero-seo' ), array( self::Q_TEMPLATE => $parts[1] ), null );
		}

		return array(
			'ok'       => false,
			'code'     => 'unknown_operation',
			'message'  => __( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ),
			'args'     => array(),
			'remember' => null,
		);
	}

	/**
	 * Creates or changes a template from the template form.
	 *
	 * @param array<array-key, mixed> $post     The posted fields.
	 * @param string                  $revision The revision the form was made from.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private function save_template( array $post, string $revision ): array {
		$fields = is_array( $post['magneroseo_template'] ?? null ) ? $post['magneroseo_template'] : array();
		$id     = isset( $post[ self::Q_TEMPLATE ] ) && is_string( $post[ self::Q_TEMPLATE ] ) ? $post[ self::Q_TEMPLATE ] : '';
		$input  = array(
			'name'       => is_string( $fields['name'] ?? null ) ? trim( $fields['name'] ) : '',
			'enabled'    => isset( $fields['enabled'] ) && is_scalar( $fields['enabled'] ) && '1' === (string) $fields['enabled'],
			'priority'   => is_string( $fields['priority'] ?? null ) && '' !== trim( $fields['priority'] ) ? trim( $fields['priority'] ) : (string) Limits::PRIORITY_DEFAULT,
			'conditions' => self::conditions_from_form( $fields['conditions'] ?? null ),
		);

		$before  = '' === $id ? $this->template_ids() : array();
		$result  = '' === $id ? $this->management->templates->create( $input, $revision ) : $this->management->templates->update( $id, $input, $revision );
		$created = '' === $id && $result->ok() ? array_values( array_diff( $this->template_ids(), $before ) ) : array();

		// A new template is opened after it is created, so that the message ("Add its entries below") points at its entries.
		$args    = '' === $id ? ( array() === $created ? array() : array( self::Q_TEMPLATE => $created[0] ) ) : array( self::Q_TEMPLATE => $id );
		$message = '' === $id ? __( 'The template was created. Add its entries below.', 'magnero-seo' ) : __( 'The template was saved.', 'magnero-seo' );

		return $this->outcome( $result, $message, $args, array( 'template' => self::bounded( $fields ) ) + ( '' === $id ? array() : array( 'tpl' => $id ) ) );
	}

	/**
	 * Where a note of a preview comes from, said to a person: the post itself or a template with its id, and the entry with its id ("Template t1, entry e1"), instead of the
	 * internal reference "template:t1 / e1".
	 *
	 * @param array<array-key, mixed> $diagnostic A note of a preview.
	 */
	public static function origin_text( array $diagnostic ): string {
		$origin = (string) ( $diagnostic['origin'] ?? '' );
		$entry  = (string) ( $diagnostic['entry'] ?? '' );
		$from   = $origin;

		if ( str_starts_with( $origin, Diagnostic::ORIGIN_TEMPLATE ) ) {
			/* translators: %s: identifier of a schema template */
			$from = sprintf( __( 'Template %s', 'magnero-seo' ), substr( $origin, strlen( Diagnostic::ORIGIN_TEMPLATE ) ) );
		} elseif ( Diagnostic::ORIGIN_POST === $origin ) {
			$from = __( 'This post', 'magnero-seo' );
		}

		/* translators: 1: where a schema entry comes from (this post or a template), 2: identifier of the entry */
		return '' === $entry ? $from : sprintf( __( '%1$s, entry %2$s', 'magnero-seo' ), $from, $entry );
	}

	/**
	 * The identifiers of the stored templates, in their order; empty when they cannot be read.
	 *
	 * @return list<string>
	 */
	private function template_ids(): array {
		$snapshot = $this->management->templates->snapshot();
		$ids      = array();

		foreach ( null === $snapshot ? array() : $snapshot['templates'] as $template ) {
			if ( is_string( $template['id'] ?? null ) ) {
				$ids[] = $template['id'];
			}
		}

		return $ids;
	}

	/**
	 * Saves an entry of a template from the entry form.
	 *
	 * @param array<array-key, mixed> $post     The posted fields.
	 * @param string                  $revision The revision the form was made from.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private function save_entry( array $post, string $revision ): array {
		$id     = isset( $post[ self::Q_TEMPLATE ] ) && is_string( $post[ self::Q_TEMPLATE ] ) ? $post[ self::Q_TEMPLATE ] : '';
		$posted = is_array( $post['magneroseo_entry_form'] ?? null ) ? $post['magneroseo_entry_form'] : array();
		$input  = FormInput::entry( $posted );
		$result = $this->management->templates->save_entry( $id, $input, $revision );
		$args   = array( self::Q_TEMPLATE => $id );

		if ( isset( $input['id'] ) && is_string( $input['id'] ) && '' !== $input['id'] ) {
			$args[ self::Q_ENTRY ] = $input['id'];
		} elseif ( isset( $input['type'] ) && is_string( $input['type'] ) && Types::has( $input['type'] ) ) {
			$args[ self::Q_NEW ] = $input['type'];
		}

		return $this->outcome(
			$result,
			__( 'The entry was saved.', 'magnero-seo' ),
			Result::OK === $result->code || Result::UNCHANGED === $result->code ? array( self::Q_TEMPLATE => $id ) : $args,
			array(
				'entry' => self::bounded( $posted ),
				'tpl'   => $id,
			)
		);
	}

	/**
	 * Shows a preview: what the templates would write for a post, and whether the chosen template applies. Reads only; it ends the request.
	 *
	 * @param array<array-key, mixed> $post The posted fields.
	 */
	private function preview( array $post ): never {
		$id      = isset( $post['magneroseo_preview_template'] ) && is_string( $post['magneroseo_preview_template'] ) ? $post['magneroseo_preview_template'] : '';
		$post_id = isset( $post['magneroseo_preview_post'] ) && is_string( $post['magneroseo_preview_post'] ) && 1 === preg_match( '/\A[1-9][0-9]{0,15}\z/', trim( $post['magneroseo_preview_post'] ) ) ? (int) trim( $post['magneroseo_preview_post'] ) : 0;
		$result  = $post_id > 0 ? $this->management->templates->preview( $id, $post_id ) : new Result( Result::INVALID );
		$html    = '<h1>' . esc_html__( 'Preview of a schema template', 'magnero-seo' ) . '</h1>';

		if ( Result::OK === $result->code ) {
			$applies = true === ( $result->data['applies'] ?? false );
			$html   .= '<p>' . esc_html( $applies ? __( 'This template applies to the post.', 'magnero-seo' ) : __( 'This template does not apply to the post (its conditions are not all met, it is off, or it has no condition).', 'magnero-seo' ) ) . '</p>';
			$html   .= self::preview_html( $result->data );
		} else {
			$html .= '<p>' . esc_html( Result::NOT_FOUND === $result->code ? __( 'The template or the post was not found.', 'magnero-seo' ) : __( 'Choose a template and give the ID of a post you may edit.', 'magnero-seo' ) ) . '</p>';
		}

		wp_die(
			wp_kses(
				$html,
				array(
					'h1'     => array(),
					'p'      => array( 'class' => true ),
					'pre'    => array(),
					'code'   => array(),
					'strong' => array(),
					'ul'     => array(),
					'li'     => array(),
				)
			),
			esc_html__( 'Preview', 'magnero-seo' ),
			array(
				'response'  => 200,
				'back_link' => true,
			)
		);
	}

	/**
	 * The preview data of a result as HTML. Every value is escaped.
	 *
	 * @param array<string, mixed> $data The data of the result.
	 */
	private static function preview_html( array $data ): string {
		$html  = '';
		$nodes = is_array( $data['nodes'] ?? null ) ? $data['nodes'] : array();

		if ( array() === $nodes ) {
			$html .= '<p>' . esc_html__( 'No advanced node would be written for this post.', 'magnero-seo' ) . '</p>';
		} else {
			$json  = wp_json_encode( $nodes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$html .= '<p>' . esc_html( sprintf( /* translators: %d: number of nodes */ _n( '%d node would be written:', '%d nodes would be written:', count( $nodes ), 'magnero-seo' ), count( $nodes ) ) ) . '</p><pre>' . esc_html( is_string( $json ) ? $json : '' ) . '</pre>';
		}

		$diagnostics = is_array( $data['diagnostics'] ?? null ) ? $data['diagnostics'] : array();

		if ( array() !== $diagnostics ) {
			$html .= '<p>' . esc_html__( 'What was left out or noted:', 'magnero-seo' ) . '</p><ul>';

			foreach ( $diagnostics as $diagnostic ) {
				if ( is_array( $diagnostic ) ) {
					$html .= '<li><strong>' . esc_html( self::origin_text( $diagnostic ) ) . '</strong> ' . ( '' === ( $diagnostic['field'] ?? '' ) ? '' : '<code>' . esc_html( (string) $diagnostic['field'] ) . '</code> ' ) . esc_html( SchemaPreviewMessages::diagnostic( (string) ( $diagnostic['code'] ?? '' ), (string) ( $diagnostic['message'] ?? '' ) ) ) . '</li>';
				}
			}

			$html .= '</ul>';
		}

		foreach ( is_array( $data['notes'] ?? null ) ? $data['notes'] : array() as $note ) {
			$html .= '<p class="description">' . esc_html( SchemaPreviewMessages::note( (string) $note ) ) . '</p>';
		}

		return $html;
	}

	/**
	 * The conditions of a template from the rows of the form: a kind, a slug and a number on each row; a row without a kind is a spare row.
	 *
	 * @param mixed $rows The posted rows.
	 * @return list<array<string, int|string>>
	 */
	private static function conditions_from_form( mixed $rows ): array {
		$out = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$kind    = is_array( $row ) && is_string( $row['kind'] ?? null ) ? trim( $row['kind'] ) : '';
			$subject = is_array( $row ) && is_string( $row['subject'] ?? null ) ? trim( $row['subject'] ) : '';
			$number  = is_array( $row ) && is_string( $row['id'] ?? null ) ? trim( $row['id'] ) : '';

			if ( '' === $kind ) {
				continue;
			}

			$out[] = match ( $kind ) {
				Condition::POST_TYPE => array(
					'kind'      => $kind,
					'post_type' => $subject,
				),
				Condition::TERM => array(
					'kind'     => $kind,
					'taxonomy' => $subject,
					'term_id'  => $number,
				),
				default => array(
					'kind'    => $kind,
					'post_id' => $number,
				),
			};
		}

		return $out;
	}

	/**
	 * The outcome of a service answer: the settings message, where to go next and what to show again after a refusal.
	 *
	 * @param Result                    $result   What the service answered.
	 * @param string                    $success  The words of a change that was made.
	 * @param array<string, string>     $args     The address arguments after a success.
	 * @param array<string, mixed>|null $remember What the form had in it, kept for a refusal; null for none.
	 * @return array{ok: bool, code: string, message: string, args: array<string, string>, remember: array<string, mixed>|null}
	 */
	private function outcome( Result $result, string $success, array $args, ?array $remember ): array {
		if ( $result->ok() ) {
			return array(
				'ok'       => true,
				'code'     => $result->code,
				'message'  => Result::UNCHANGED === $result->code ? __( 'Nothing changed.', 'magnero-seo' ) : $success,
				'args'     => $args,
				'remember' => null,
			);
		}

		$args = array_merge( $args, array( self::Q_RETRY => '1' ) );

		return array(
			'ok'       => false,
			'code'     => $result->code,
			'message'  => implode( ' ', SchemaEditor::messages( $result ) ),
			'args'     => $args,
			'remember' => Result::INVALID === $result->code || Result::OVER_CAPACITY === $result->code ? $remember : null,
		);
	}

	/**
	 * A posted array as it is kept for the form that is shown again: text only, each at most REMEMBER_BYTES, at most two levels deep of arrays.
	 *
	 * @param array<array-key, mixed> $fields The posted fields.
	 * @return array<string, mixed>
	 */
	private static function bounded( array $fields ): array {
		$out = array();

		foreach ( $fields as $key => $value ) {
			if ( ! is_string( $key ) ) {
				continue;
			}

			if ( is_string( $value ) ) {
				$out[ $key ] = function_exists( 'mb_strcut' ) ? mb_strcut( $value, 0, self::REMEMBER_BYTES, 'UTF-8' ) : substr( $value, 0, self::REMEMBER_BYTES );
			} elseif ( is_array( $value ) ) {
				$out[ $key ] = self::bounded_list( $value, 0 );
			}
		}

		return $out;
	}

	/**
	 * A nested posted array, bounded in depth, size and length of its texts.
	 *
	 * @param array<array-key, mixed> $value The nested array.
	 * @param int                     $depth How deep it is.
	 * @return array<array-key, mixed>
	 */
	private static function bounded_list( array $value, int $depth ): array {
		$out = array();

		foreach ( array_slice( $value, 0, 100, true ) as $key => $item ) {
			if ( is_string( $item ) ) {
				$out[ $key ] = function_exists( 'mb_strcut' ) ? mb_strcut( $item, 0, self::REMEMBER_BYTES, 'UTF-8' ) : substr( $item, 0, self::REMEMBER_BYTES );
			} elseif ( is_array( $item ) && $depth < 4 ) {
				$out[ $key ] = self::bounded_list( $item, $depth + 1 );
			}
		}

		return $out;
	}

	/**
	 * What a refused form had in it, once: only when the address says that a refusal sent the browser here, and dropped as it is read.
	 *
	 * @return array<string, mixed>|null
	 */
	private function recall(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A flag in the address that only asks the page to show the form again; nothing is changed by it.
		if ( ! isset( $_GET[ self::Q_RETRY ] ) ) {
			return null;
		}

		$key  = OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id();
		$kept = get_transient( $key );

		delete_transient( $key );

		return is_array( $kept ) ? $kept : null;
	}

	/**
	 * A word of the address, cleaned. Navigation only: nothing is changed by a request that carries it.
	 *
	 * @param string $key The query word.
	 */
	private static function query( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the edit and add links change nothing, and the value is matched against a fixed shape below.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * The template the address asks to edit, or null for the form that adds one.
	 *
	 * @param array<string, mixed> $snapshot What the service read.
	 */
	private function edited_template( array $snapshot ): ?Template {
		$id = self::query( self::Q_TEMPLATE );

		if ( 1 !== preg_match( Limits::ID_PATTERN, $id ) ) {
			return null;
		}

		foreach ( $snapshot['templates'] as $summary ) {
			if ( $summary['id'] === $id ) {
				$full = $this->management->templates->get( $id );

				if ( null === $full ) {
					return null;
				}

				unset( $full['specificity'] );

				// A stored template is read the way it is stored: a variable it names that is no longer registered stays in it (dormant) and is shown, so that the form never drops it silently.
				return Template::read( $full, '', false, true, null )['template'];
			}
		}

		return null;
	}

	/**
	 * Prints what the module does and why nothing would be printed.
	 *
	 * @param array<string, mixed> $snapshot What the service read.
	 */
	private function render_overview( array $snapshot ): void {
		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'Advanced schema', 'magnero-seo' );
		Ui::tip( __( 'Typed structured data for the content of a post: Product, LocalBusiness, FAQPage, HowTo, Recipe, VideoObject, Event, JobPosting, Course, Book, SoftwareApplication, Car, Dataset and Movie. Entries are written in the editor of each post; templates apply entries to many posts by conditions. Everything is written into the one graph of the page, next to the page, the article and the owner of the site.', 'magnero-seo' ) . ' ' . __( 'The minimums below are the local rules of Magnero SEO. An entry that meets them is valid structured data of this product; that says nothing about whether any search engine shows anything for the page, and no type is marked as eligible for any appearance.', 'magnero-seo' ), __( 'Advanced schema', 'magnero-seo' ), 'magneroseo-schema-advanced-about' );
		echo '</h3>';

		$schema_on = $this->settings->get()->schema_enabled();
		$entries   = 0;

		foreach ( $snapshot['templates'] as $template ) {
			$entries += count( $template['entries'] );
		}

		if ( ! $schema_on ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The Schema module is off, so nothing is printed on the site. Entries and templates can still be prepared.', 'magnero-seo' ) . '</p>';
		}

		if ( ! $snapshot['writable'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored templates were written by a newer version of this plugin, or they are damaged. Nothing from them is used, and nothing can be saved here until that is resolved. The stored data was not changed.', 'magnero-seo' ) . '</p></div>';
		}

		echo '</div>';

		Ui::metrics_open();
		Ui::metric( __( 'Schema module', 'magnero-seo' ), $schema_on ? __( 'On', 'magnero-seo' ) : __( 'Off', 'magnero-seo' ), $schema_on ? '' : __( 'Nothing is printed on the site.', 'magnero-seo' ), $schema_on ? 'success' : 'warning' );
		Ui::metric( __( 'Templates', 'magnero-seo' ), (string) count( $snapshot['templates'] ), sprintf( /* translators: %d: most templates */ __( 'of %d that fit', 'magnero-seo' ), Limits::TEMPLATES ) );
		Ui::metric( __( 'Entries in templates', 'magnero-seo' ), (string) $entries, __( 'Entries of the posts themselves are written in the editor.', 'magnero-seo' ) );
		Ui::metrics_close();
	}

	/**
	 * Prints the library of the types as cards: what each needs, whether its content has to be visible and whether a shop or local module can write the same entity.
	 * The cards come from the service's own catalog (Types), so a type that the service has is a card and a type it lacks is not. When a template is being edited, a
	 * card is the way to add an entry of its type to that template (a link to the entry form, which is the same one the list of types below the entries leads to);
	 * the card of the type that is open is marked.
	 *
	 * @param Template|null $editing  The template being edited, null for none.
	 * @param bool          $writable Whether the stored templates can be changed.
	 */
	private function render_types( ?Template $editing, bool $writable ): void {
		// The address words are read in lower case (sanitize_key), so the types are compared in lower case too.
		$open = self::query( self::Q_NEW );

		if ( '' === $open && null !== $editing ) {
			$entry = $editing->entry( self::query( self::Q_ENTRY ) );
			$open  = null === $entry ? '' : strtolower( $entry->type );
		}

		// The library of the original design: a heading with the number of types the service has (the cards come from its catalog, nothing is added to make a round number).
		$count = count( Types::names() );

		echo '<div class="magneroseo-card" id="magneroseo-schema-types"><header><h3>' . esc_html__( 'The types', 'magnero-seo' );
		Ui::tip( __( 'FAQPage, HowTo and Recipe entries, and every offer (price, currency, availability), are written only when their content is shown on the page: by the shortcode of the entry in the content of the post or, for the entries that are not offers, the same text in the visible text of the post. Content that a page builder, a theme or a dynamic field prints from elsewhere is not seen, and an entry that cannot be checked is not written. A Product or LocalBusiness entry is left out when the shop or local module already writes that entity for the page.', 'magnero-seo' ), __( 'The types', 'magnero-seo' ), 'magneroseo-schema-types-about' );
		echo '</h3><span class="magneroseo-badge">' . esc_html(
			sprintf(
				/* translators: %d: number of schema types in the library */
				_n( '%d type', '%d types', $count, 'magnero-seo' ),
				$count
			)
		) . '</span></header>';

		if ( $writable && null === $editing ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'To add an entry of a type to a template, open the template with its Edit link on the Templates tab, then choose the type here.', 'magnero-seo' ) . '</p>';
		}

		echo '<div class="magneroseo-schema-cards">';

		foreach ( Types::names() as $type ) {
			$spec     = Types::describe( $type ) ?? array();
			$required = array();

			foreach ( Types::fields( $type ) as $field ) {
				if ( true === ( $field['required'] ?? false ) ) {
					$required[] = (string) $field['name'];
				}
			}

			foreach ( (array) ( $spec['any_of'] ?? array() ) as $group ) {
				$required[] = (string) $group;
			}

			$shown = Types::is_content( $type ) ? __( 'Yes', 'magnero-seo' ) : ( array() !== Types::proof( $type ) ? __( 'Offers only', 'magnero-seo' ) : __( 'Checked when you choose', 'magnero-seo' ) );
			$auto  = match ( Types::automatic( $type ) ) {
				'product' => __( 'Shop module', 'magnero-seo' ),
				'local' => __( 'Local SEO module', 'magnero-seo' ),
				default => '—',
			};
			$title    = 'magneroseo-type-' . strtolower( $type );
			$selected = '' !== $open && strtolower( $type ) === $open;

			echo '<article class="magneroseo-schema-card' . ( $selected ? ' is-selected' : '' ) . '"' . ( $selected ? ' aria-current="true"' : '' ) . ' aria-labelledby="' . esc_attr( $title ) . '">';
			// The acceptance reference of the type (SCX-01…) is an internal requirement id, so the card does not show it.
			echo '<header><h4 id="' . esc_attr( $title ) . '">' . esc_html( SchemaLabels::text( $type ) ) . '</h4>' . ( $selected ? '<span class="magneroseo-badge is-primary">' . esc_html__( 'Open', 'magnero-seo' ) . '</span>' : '' ) . '</header>';
			echo '<dl class="magneroseo-facts"><div><dt>' . esc_html__( 'Needs', 'magnero-seo' ) . '</dt><dd>' . esc_html( array() === $required ? '—' : implode( ', ', $required ) ) . '</dd></div>';
			echo '<div><dt>' . esc_html__( 'Content shown', 'magnero-seo' ) . '</dt><dd>' . esc_html( $shown ) . '</dd></div>';
			echo '<div><dt>' . esc_html__( 'Also by', 'magnero-seo' ) . '</dt><dd>' . esc_html( $auto ) . '</dd></div></dl>';

			if ( $writable && null !== $editing && count( $editing->entries ) < Limits::ENTRIES_PER_TEMPLATE ) {
				$add_url = $this->screen_url(
					array(
						self::Q_TEMPLATE => $editing->id,
						self::Q_NEW      => $type,
					)
				);

				echo '<p class="magneroseo-actions"><a class="button button-small" href="' . esc_url( $add_url . '#magneroseo-schema-entry' ) . '" aria-describedby="' . esc_attr( $title ) . '">' . esc_html(
					sprintf(
						/* translators: %s: the name of a template */
						__( 'Add to "%s"', 'magnero-seo' ),
						$editing->name
					)
				) . '</a></p>';
			}

			echo '</article>';
		}

		echo '</div></div>';
	}

	/**
	 * Prints the table of the templates.
	 *
	 * @param array<string, mixed> $snapshot What the service read.
	 * @param Template|null        $editing  The template being edited, null for none.
	 */
	private function render_templates( array $snapshot, ?Template $editing ): void {
		echo '<div class="magneroseo-card" id="magneroseo-schema-templates-card"><header><h3>' . esc_html__( 'Templates', 'magnero-seo' ) . '</h3>';

		// The way to a new template (the primary action of the original schema screen). While a template is being edited, the dialog of the form is that template's, so a
		// new one is asked for with the plain address of the screen; otherwise the dialog opens from the button, and without the script the link leads to the form.
		if ( $snapshot['writable'] ) {
			if ( null !== $editing ) {
				echo '<a class="button button-primary" href="' . esc_url( $this->screen_url() . '#magneroseo-schema-template' ) . '">' . esc_html__( 'Add a template', 'magnero-seo' ) . '</a>';
			} else {
				echo '<a class="button button-primary" href="#magneroseo-schema-template" data-magneroseo-fallback>' . esc_html__( 'Add a template', 'magnero-seo' ) . '</a>';

				Ui::layer_button( 'magneroseo-schema-template', __( 'Add a template', 'magnero-seo' ), 'button button-primary' );
			}
		}

		echo '</header>';
		echo '<p>' . esc_html__( 'A template applies its entries to every post that meets ALL its conditions (a template without a condition applies to nothing). When several templates apply to a post they are used in this order: the more specific first (a post counts 100, a term 10, a post type 1, added up), then the higher priority, then the identifier. For each type only the first template in that order that has an entry of the type is used, and a post that has an entry of the type itself, or that ignores the templates, is not given the template entries. Placeholders: ', 'magnero-seo' );
		echo wp_kses( self::placeholders( $this->management->templates->registered() ), Kses::admin() );
		echo ' ' . esc_html__( '(write {{ and }} for a literal brace). Nothing of a post is ever stored in a template.', 'magnero-seo' ) . '</p>';

		if ( array() === $snapshot['templates'] ) {
			Ui::state( 'empty', __( 'No template yet', 'magnero-seo' ), __( 'Create the first one with the "Add a template" button above.', 'magnero-seo' ), '', '', true );
			echo '</div>';

			return;
		}

		Ui::table_open( __( 'Templates', 'magnero-seo' ), 'magneroseo-schema-templates' );
		// The columns of the original template table first (the template, its types, its condition), then the ones only the real templates have.
		echo '<thead><tr><th>' . esc_html__( 'Name', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Entries', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Conditions', 'magnero-seo' ) . '</th><th>' . esc_html__( 'State', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Priority', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Specificity', 'magnero-seo' ) . '</th><th>' . esc_html__( 'ID', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Actions', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $snapshot['templates'] as $template ) {
			$conditions = array();

			foreach ( $template['conditions'] as $condition ) {
				$conditions[] = self::condition_text( (array) $condition );
			}

			$types = array();

			foreach ( $template['entries'] as $entry ) {
				$types[] = SchemaLabels::text( (string) $entry['type'] );
			}

			echo '<tr><td><strong>' . esc_html( (string) $template['name'] ) . '</strong></td><td>';

			if ( array() === $types ) {
				echo '—';
			}

			foreach ( $types as $label ) {
				echo '<span class="magneroseo-badge">' . esc_html( $label ) . '</span> ';
			}

			echo '</td><td>' . esc_html( array() === $conditions ? __( 'none (applies to nothing)', 'magnero-seo' ) : implode( '; ', $conditions ) ) . '</td><td><span class="magneroseo-badge ' . esc_attr( $template['enabled'] ? 'is-success' : 'is-neutral' ) . '">' . esc_html( $template['enabled'] ? __( 'On', 'magnero-seo' ) : __( 'Off', 'magnero-seo' ) ) . '</span></td><td>' . esc_html( (string) $template['priority'] ) . '</td><td>' . esc_html( (string) $template['specificity'] ) . '</td><td><code>' . esc_html( (string) $template['id'] ) . '</code></td>';
			echo '<td class="magneroseo-row-actions"><a class="button button-small" href="' . esc_url( $this->screen_url( array( self::Q_TEMPLATE => (string) $template['id'] ) ) . '#magneroseo-schema-template' ) . '">' . esc_html__( 'Edit', 'magnero-seo' ) . '</a> ';
			echo '<button type="submit" class="button button-small magneroseo-button-danger" name="magneroseo_op" value="' . esc_attr( 'delete_template:' . $template['id'] ) . '" form="' . esc_attr( self::LIST_FORM ) . '" data-magneroseo-confirm="' . esc_attr__( 'Delete this template with all its entries? This cannot be undone.', 'magnero-seo' ) . '">' . esc_html__( 'Delete', 'magnero-seo' ) . '</button></td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '</div>';
	}

	/**
	 * The placeholders as escaped code elements: the fixed names and the variables of the ACF mappings that are registered now (a variable only has a value on a post of a type its mapping covers).
	 *
	 * @param string[] $variables The variable names of the registered mappings.
	 */
	private static function placeholders( array $variables ): string {
		$out = array();

		foreach ( array_merge( Tokens::NAMES, $variables ) as $name ) {
			$out[] = '<code>{' . esc_html( $name ) . '}</code>';
		}

		return implode( ' ', $out );
	}

	/**
	 * A condition as words.
	 *
	 * @param array<array-key, mixed> $condition The condition as plain data.
	 */
	private static function condition_text( array $condition ): string {
		return match ( $condition['kind'] ?? '' ) {
			Condition::POST_TYPE => sprintf( /* translators: %s: a post type slug */ __( 'post type %s', 'magnero-seo' ), (string) ( $condition['post_type'] ?? '' ) ),
			Condition::TERM => sprintf( /* translators: 1: a taxonomy slug, 2: a term ID */ __( 'term %1$s #%2$s', 'magnero-seo' ), (string) ( $condition['taxonomy'] ?? '' ), (string) ( $condition['term_id'] ?? '' ) ),
			default => sprintf( /* translators: %s: a post ID */ __( 'post #%s', 'magnero-seo' ), (string) ( $condition['post_id'] ?? '' ) ),
		};
	}

	/**
	 * Prints the form that creates a template, or changes the one the address names.
	 *
	 * @param Template|null $editing      The template being edited, null for a new one.
	 * @param bool          $entry_dialog Whether the entry dialog was printed in this render (then the template dialog is not announced to the script).
	 */
	private function render_template_form( ?Template $editing, bool $entry_dialog = false ): void {
		$recall = $this->recalled;
		$kept   = null !== $recall && is_array( $recall['template'] ?? null ) ? $recall['template'] : null;
		$form   = self::TEMPLATE_FORM;
		$name   = null !== $kept && is_string( $kept['name'] ?? null ) ? $kept['name'] : ( null === $editing ? '' : $editing->name );
		$on     = null !== $kept ? isset( $kept['enabled'] ) : ( null === $editing || $editing->enabled );
		$prio   = null !== $kept && is_string( $kept['priority'] ?? null ) ? $kept['priority'] : (string) ( null === $editing ? Limits::PRIORITY_DEFAULT : $editing->priority );
		$rows   = array();

		if ( null !== $kept && is_array( $kept['conditions'] ?? null ) ) {
			foreach ( $kept['conditions'] as $row ) {
				$rows[] = is_array( $row ) ? $row : array();
			}
		} elseif ( null !== $editing ) {
			foreach ( $editing->conditions as $condition ) {
				$rows[] = array(
					'kind'    => $condition->kind,
					'subject' => $condition->subject,
					'id'      => $condition->id > 0 ? (string) $condition->id : '',
				);
			}
		}

		// The template dialog of the original design: a card on the page without the script, a layer with it. The address that asks for it (an Edit link, or a refused
		// form shown again) is announced to the script with the marker; right after a successful save the dialog stays closed.
		if ( $this->template_layer_open( $editing, $entry_dialog ) ) {
			echo '<span hidden data-magneroseo-initial-layer="magneroseo-schema-template"></span>';
		}

		Ui::layer_open( 'magneroseo-schema-template', null === $editing ? __( 'Add a template', 'magnero-seo' ) : sprintf( /* translators: %s: the identifier of a template */ __( 'Edit template %s', 'magnero-seo' ), $editing->id ) );

		echo '<p>' . esc_html( sprintf( /* translators: 1: most templates, 2: most conditions of a template */ __( 'At most %1$d templates and %2$d conditions in each; nothing is cut. All the conditions of a template must hold.', 'magnero-seo' ), Limits::TEMPLATES, Limits::CONDITIONS ) ) . '</p>';

		if ( null !== $editing ) {
			echo '<input type="hidden" name="' . esc_attr( self::Q_TEMPLATE ) . '" value="' . esc_attr( $editing->id ) . '" form="' . esc_attr( $form ) . '" />';
		}

		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="magneroseo-tpl-name">' . esc_html__( 'Name', 'magnero-seo' ) . ' <span aria-hidden="true">*</span></label></th><td><input type="text" class="regular-text" id="magneroseo-tpl-name" name="magneroseo_template[name]" value="' . esc_attr( $name ) . '" maxlength="' . esc_attr( (string) Limits::NAME_CHARS ) . '" required form="' . esc_attr( $form ) . '" autocomplete="off" /></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'State', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="magneroseo_template[enabled]" value="1"' . checked( $on, true, false ) . ' form="' . esc_attr( $form ) . '" /> ' . esc_html__( 'The template is on', 'magnero-seo' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-tpl-priority">' . esc_html__( 'Priority', 'magnero-seo' ) . '</label></th><td><input type="number" class="small-text" id="magneroseo-tpl-priority" name="magneroseo_template[priority]" value="' . esc_attr( $prio ) . '" min="0" max="' . esc_attr( (string) Limits::PRIORITY_MAX ) . '" form="' . esc_attr( $form ) . '" /><p class="description">' . esc_html__( 'From 0 to 1000. Among templates of the same specificity, the higher number is used first.', 'magnero-seo' ) . '</p></td></tr>';
		echo '<tr><th scope="row" id="magneroseo-tpl-conditions-label">' . esc_html__( 'Conditions', 'magnero-seo' ) . '</th><td>';

		$count = min( Limits::CONDITIONS, count( $rows ) + 2 );

		// The slugs the site really has, offered as suggestions in the fields (a field that is not matched is still posted as typed and judged by the service).
		echo '<datalist id="magneroseo-tpl-post-types">';

		foreach ( get_post_types( array( 'public' => true ), 'names' ) as $slug ) {
			echo '<option value="' . esc_attr( (string) $slug ) . '"></option>';
		}

		echo '</datalist><datalist id="magneroseo-tpl-taxonomies">';

		foreach ( get_taxonomies( array( 'public' => true ), 'names' ) as $slug ) {
			echo '<option value="' . esc_attr( (string) $slug ) . '"></option>';
		}

		echo '</datalist>';

		// The rows that are not needed yet are printed hidden and posted empty (an empty row is ignored); the script adds them one at a time.
		echo '<div class="magneroseo-conditions" role="group" aria-labelledby="magneroseo-tpl-conditions-label" data-magneroseo-conditions data-magneroseo-kind-type="' . esc_attr( Condition::POST_TYPE ) . '" data-magneroseo-kind-term="' . esc_attr( Condition::TERM ) . '" data-magneroseo-kind-post="' . esc_attr( Condition::POST ) . '">';

		for ( $index = 0; $index < Limits::CONDITIONS; ++$index ) {
			$row = $rows[ $index ] ?? array();

			$this->render_condition_row( $index, $row, $form, $index >= $count );
		}

		echo '</div><p class="magneroseo-actions"><button type="button" class="button button-small" data-magneroseo-condition-add hidden>' . esc_html__( 'Add a condition', 'magnero-seo' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'All the conditions of a template must hold together; there is no "or". To apply entries to one kind of post or to another, make two templates. Post type: the slug, for example page. Term: the taxonomy slug and the ID of the term, for example category and 12. Post: the ID of one post. An empty row is ignored. At most one post type, one post and four terms.', 'magnero-seo' ) . '</p></td></tr></table>';

		Ui::layer_foot();

		echo '<p class="magneroseo-actions">';

		// A template that is being changed is left by its link (the plain address of the screen); a new one is left by closing the dialog, which only the script can do.
		if ( null !== $editing ) {
			echo '<a class="button" href="' . esc_url( $this->screen_url() ) . '">' . esc_html__( 'Cancel', 'magnero-seo' ) . '</a>';
		} else {
			echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Cancel', 'magnero-seo' ) . '</button>';
		}

		echo '<button type="submit" class="button button-primary" name="magneroseo_op" value="save_template" form="' . esc_attr( $form ) . '">' . esc_html( null === $editing ? __( 'Add the template', 'magnero-seo' ) : __( 'Save the template', 'magnero-seo' ) ) . '</button>';
		echo '</p>';

		Ui::layer_close( true );
	}

	/**
	 * Whether the template dialog is announced to the script as the one to open. The invariant: the template marker is printed only when no entry dialog was
	 * printed in this render ($entry_dialog is the result of render_entries(), which is true exactly when the entry marker and its layer were echoed), so the
	 * page never carries both markers. Given that, it is announced when a refused template form is shown again, or when the address asks to change a template and
	 * it is not the page WordPress returns to after a change. Navigation only; it reads what the page already reads and keeps nothing between renders.
	 *
	 * @param Template|null $editing      The template being edited, null for none.
	 * @param bool          $entry_dialog Whether the entry dialog was printed in this render.
	 */
	private function template_layer_open( ?Template $editing, bool $entry_dialog ): bool {
		if ( $entry_dialog ) {
			return false;
		}

		if ( null !== $this->recalled && is_array( $this->recalled['template'] ?? null ) ) {
			return true;
		}

		if ( null === $editing ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: WordPress adds this flag to the address a change returns to; nothing is changed by it.
		return ! isset( $_GET['settings-updated'] );
	}

	/**
	 * Prints one row of conditions of the template form.
	 *
	 * @param int                     $index  The position of the row.
	 * @param array<array-key, mixed> $row    The values of the row: kind, subject, id.
	 * @param string                  $form   The ID of the form the controls belong to.
	 * @param bool                    $hidden Whether the row is a spare one that is printed hidden (posted empty, which the service ignores).
	 */
	private function render_condition_row( int $index, array $row, string $form, bool $hidden = false ): void {
		$kind = is_string( $row['kind'] ?? null ) ? $row['kind'] : '';
		$base = 'magneroseo_template[conditions][' . $index . ']';
		$list = Condition::TERM === $kind ? 'magneroseo-tpl-taxonomies' : 'magneroseo-tpl-post-types';
		$name = array(
			''                   => __( '— none —', 'magnero-seo' ),
			Condition::POST_TYPE => __( 'Post type', 'magnero-seo' ),
			Condition::TERM      => __( 'Term', 'magnero-seo' ),
			Condition::POST      => __( 'Post', 'magnero-seo' ),
		);

		echo '<div class="magneroseo-condition-row" data-magneroseo-condition' . ( $hidden ? ' hidden' : '' ) . '>';
		echo '<select name="' . esc_attr( $base . '[kind]' ) . '" aria-label="' . esc_attr__( 'Kind of condition', 'magnero-seo' ) . '" form="' . esc_attr( $form ) . '" data-magneroseo-condition-kind>';

		foreach ( $name as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $kind, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select> <input type="text" class="regular-text" name="' . esc_attr( $base . '[subject]' ) . '" value="' . esc_attr( is_string( $row['subject'] ?? null ) ? $row['subject'] : '' ) . '" placeholder="' . esc_attr__( 'post type or taxonomy slug', 'magnero-seo' ) . '" aria-label="' . esc_attr__( 'Post type or taxonomy slug', 'magnero-seo' ) . '" form="' . esc_attr( $form ) . '" list="' . esc_attr( $list ) . '" autocomplete="off" data-magneroseo-condition-subject /> ';
		echo '<input type="text" inputmode="numeric" class="small-text" name="' . esc_attr( $base . '[id]' ) . '" value="' . esc_attr( is_string( $row['id'] ?? null ) ? $row['id'] : '' ) . '" placeholder="ID" aria-label="' . esc_attr__( 'Term ID or post ID', 'magnero-seo' ) . '" form="' . esc_attr( $form ) . '" autocomplete="off" data-magneroseo-condition-id /> ';
		echo '<button type="button" class="button button-small" data-magneroseo-condition-remove aria-label="' . esc_attr__( 'Remove this condition', 'magnero-seo' ) . '" hidden>' . esc_html__( 'Remove', 'magnero-seo' ) . '</button></div>';
	}

	/**
	 * Prints the entries of the template being edited, the links that add one of each type and the form of the entry the address names.
	 *
	 * @param Template $template The template.
	 * @return bool Whether the entry dialog was printed (the entry form of an entry or a type, with its marker).
	 */
	private function render_entries( Template $template ): bool {
		echo '<div class="magneroseo-card"><h3>' . esc_html( sprintf( /* translators: %s: the name of a template */ __( 'Entries of the template "%s"', 'magnero-seo' ), $template->name ) ) . '</h3>';

		if ( array() === $template->entries ) {
			Ui::state( 'empty', __( 'No entry yet', 'magnero-seo' ), __( 'Add one by choosing its type: a card of the types above or a link below.', 'magnero-seo' ), '', '', true );
		} else {
			Ui::table_open( __( 'Entries of the template', 'magnero-seo' ), 'magneroseo-schema-entries' );
			echo '<thead><tr><th>' . esc_html__( 'ID', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Type', 'magnero-seo' ) . '</th><th>' . esc_html__( 'State', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Missing', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Actions', 'magnero-seo' ) . '</th></tr></thead><tbody>';

			foreach ( $template->entries as $entry ) {
				$missing = $entry->missing();

				echo '<tr><td><code>' . esc_html( $entry->id ) . '</code></td><td>' . esc_html( SchemaLabels::text( Types::label( $entry->type ) ) ) . '</td><td><span class="magneroseo-badge ' . esc_attr( $entry->enabled ? 'is-success' : 'is-neutral' ) . '">' . esc_html( $entry->enabled ? __( 'On', 'magnero-seo' ) : __( 'Off', 'magnero-seo' ) ) . '</span></td><td>' . esc_html( array() === $missing ? '—' : implode( ', ', $missing ) ) . '</td>';
				$edit_url = $this->screen_url(
					array(
						self::Q_TEMPLATE => $template->id,
						self::Q_ENTRY    => $entry->id,
					)
				);

				echo '<td class="magneroseo-row-actions"><a class="button button-small" href="' . esc_url( $edit_url . '#magneroseo-schema-entry' ) . '">' . esc_html__( 'Edit', 'magnero-seo' ) . '</a> ';
				echo '<button type="submit" class="button button-small magneroseo-button-danger" name="magneroseo_op" value="' . esc_attr( 'delete_entry:' . $template->id . ':' . $entry->id ) . '" form="' . esc_attr( self::LIST_FORM ) . '" data-magneroseo-confirm="' . esc_attr__( 'Delete this entry? This cannot be undone.', 'magnero-seo' ) . '">' . esc_html__( 'Delete', 'magnero-seo' ) . '</button></td></tr>';
			}

			echo '</tbody>';
			Ui::table_close();
		}

		if ( count( $template->entries ) < Limits::ENTRIES_PER_TEMPLATE ) {
			echo '<p>' . esc_html__( 'Add an entry of the type:', 'magnero-seo' ) . ' ';

			foreach ( Types::names() as $type ) {
				$add_url = $this->screen_url(
					array(
						self::Q_TEMPLATE => $template->id,
						self::Q_NEW      => $type,
					)
				);

				echo '<a class="magneroseo-link" href="' . esc_url( $add_url . '#magneroseo-schema-entry' ) . '">' . esc_html( SchemaLabels::text( $type ) ) . '</a> ';
			}

			echo '</p>';
		} else {
			echo '<p>' . esc_html( sprintf( /* translators: %d: most entries of a template */ __( 'The template has the most entries it takes (%d).', 'magnero-seo' ), Limits::ENTRIES_PER_TEMPLATE ) ) . '</p>';
		}

		$rendered = $this->render_entry_form( $template );

		echo '</div>';

		return $rendered;
	}

	/**
	 * Prints the form of the entry the address names (to edit it or to add one of a type), or nothing.
	 *
	 * @param Template $template The template.
	 * @return bool Whether the dialog was printed: true exactly when its marker and its layer were echoed, false when there is no type to show.
	 */
	private function render_entry_form( Template $template ): bool {
		$recall   = $this->recalled;
		$kept     = null !== $recall && is_array( $recall['entry'] ?? null ) ? $recall['entry'] : null;
		$entry_id = self::query( self::Q_ENTRY );
		$new      = isset( $_GET[ self::Q_NEW ] ) && is_string( $_GET[ self::Q_NEW ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::Q_NEW ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: it picks the type of the form that is shown, matched against the fixed list of types.
		$entry    = '' === $entry_id ? null : $template->entry( $entry_id );
		$type     = null !== $entry ? $entry->type : ( Types::has( $new ) ? $new : '' );

		if ( null === $entry && '' === $type && null !== $kept && is_string( $kept['type'] ?? null ) && Types::has( $kept['type'] ) ) {
			$type = $kept['type'];
		}

		if ( '' === $type ) {
			return false;
		}

		$values     = null !== $entry ? $entry->values : array();
		$enabled    = null === $entry || $entry->enabled;
		$visibility = null !== $entry ? $entry->visibility : Types::default_visibility( $type, true );

		if ( null !== $kept ) {
			// What a refused form held is shown back as it was typed; whether it is acceptable is the business of the write, which judges it against the registry.
			$read       = Entry::read( FormInput::entry( $kept ), true, '', false, null );
			$values     = null !== $read['entry'] ? $read['entry']->values : $values;
			$enabled    = isset( $kept['enabled'] );
			$visibility = is_string( $kept['visibility'] ?? null ) ? $kept['visibility'] : $visibility;
		}

		$form = self::ENTRY_FORM;
		$base = 'magneroseo_entry_form';

		// The entry dialog of the original design (its schema modal): a card on the page without the script, a layer with it. It exists only when the address names
		// an entry or a type to add, or a refused entry form is shown again, so the marker is printed with it, always.
		echo '<span hidden data-magneroseo-initial-layer="magneroseo-schema-entry"></span>';

		Ui::layer_open( 'magneroseo-schema-entry', null === $entry ? sprintf( /* translators: %s: a schema type */ __( 'New entry of the type %s', 'magnero-seo' ), SchemaLabels::text( $type ) ) : sprintf( /* translators: 1: a schema type, 2: the identifier of an entry */ __( 'Entry %2$s (%1$s)', 'magnero-seo' ), SchemaLabels::text( $type ), $entry->id ) );

		echo '<input type="hidden" name="' . esc_attr( self::Q_TEMPLATE ) . '" value="' . esc_attr( $template->id ) . '" form="' . esc_attr( $form ) . '" />';
		echo '<input type="hidden" name="' . esc_attr( $base . '[type]' ) . '" value="' . esc_attr( $type ) . '" form="' . esc_attr( $form ) . '" />';

		if ( null !== $entry ) {
			echo '<input type="hidden" name="' . esc_attr( $base . '[id]' ) . '" value="' . esc_attr( $entry->id ) . '" form="' . esc_attr( $form ) . '" />';
		}

		echo '<p>' . esc_html__( 'Text and address fields may use placeholders (see above); an entry of a template cannot hold an offer, and its content can only be compared with the text of the post. Fill what the posts really show.', 'magnero-seo' ) . '</p>';
		echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( $base . '[enabled]' ) . '" value="1"' . checked( $enabled, true, false ) . ' form="' . esc_attr( $form ) . '" /> ' . esc_html__( 'The entry is on', 'magnero-seo' ) . '</label></p>';

		SchemaEditor::render_fields( Types::fields( $type ), $values, $base . '[fields]', 'magneroseo-tpl-entry', true, $form );

		$words = array(
			'none'      => __( 'Not compared with the page (written with a note)', 'magnero-seo' ),
			'post_text' => __( 'The same text is in the visible text of the post', 'magnero-seo' ),
		);

		echo '<p><label for="magneroseo-tpl-entry-visibility"><strong>' . esc_html__( 'Visible on the page', 'magnero-seo' ) . '</strong></label><br /><select id="magneroseo-tpl-entry-visibility" name="' . esc_attr( $base . '[visibility]' ) . '" form="' . esc_attr( $form ) . '">';

		foreach ( Types::visibility_choices( $type, true ) as $choice ) {
			echo '<option value="' . esc_attr( $choice ) . '"' . selected( $visibility, $choice, false ) . '>' . esc_html( $words[ $choice ] ?? $choice ) . '</option>';
		}

		echo '</select></p>';

		Ui::layer_foot();

		echo '<p class="magneroseo-actions"><a class="button" href="' . esc_url( $this->screen_url( array( self::Q_TEMPLATE => $template->id ) ) ) . '">' . esc_html__( 'Cancel', 'magnero-seo' ) . '</a><button type="submit" class="button button-primary" name="magneroseo_op" value="save_entry" form="' . esc_attr( $form ) . '">' . esc_html__( 'Save the entry', 'magnero-seo' ) . '</button></p>';

		Ui::layer_close( true );

		return true;
	}

	/**
	 * Prints the preview form: choose a template and give a post.
	 */
	private function render_preview(): void {
		$form = self::PREVIEW_VIEW_FORM;

		echo '<div class="magneroseo-card" id="magneroseo-schema-preview"><h3>' . esc_html__( 'Preview a template on a post', 'magnero-seo' );
		Ui::tip( __( 'Shows whether a template applies to a post and what the templates would write for it, with a sentence for everything that is left out. It only reads: nothing is saved, and the result is shown right below.', 'magnero-seo' ), __( 'Preview a template on a post', 'magnero-seo' ), 'magneroseo-schema-preview-about' );
		echo '</h3>';

		$snapshot = $this->management->templates->snapshot();

		if ( null === $snapshot || array() === $snapshot['templates'] ) {
			Ui::state( 'empty', __( 'Create a template first', 'magnero-seo' ), __( 'A preview needs a template to apply to a post.', 'magnero-seo' ), '', '', true );
			echo '</div>';

			return;
		}

		$chosen  = self::query( self::Q_PREVIEW_TEMPLATE );
		$post_id = self::query( self::Q_PREVIEW_POST );

		echo '<div class="magneroseo-toolbar"><div class="magneroseo-toolbar-group"><label for="magneroseo-preview-template">' . esc_html__( 'Template', 'magnero-seo' ) . '</label> <select id="magneroseo-preview-template" name="' . esc_attr( self::Q_PREVIEW_TEMPLATE ) . '" form="' . esc_attr( $form ) . '">';

		foreach ( $snapshot['templates'] as $template ) {
			echo '<option value="' . esc_attr( (string) $template['id'] ) . '"' . selected( $chosen, (string) $template['id'], false ) . '>' . esc_html( $template['id'] . ' — ' . $template['name'] ) . '</option>';
		}

		echo '</select> <label for="magneroseo-preview-post">' . esc_html__( 'Post ID', 'magnero-seo' ) . '</label> <input type="text" inputmode="numeric" class="small-text" id="magneroseo-preview-post" name="' . esc_attr( self::Q_PREVIEW_POST ) . '" value="' . esc_attr( 1 === preg_match( '/\A[1-9][0-9]{0,15}\z/', $post_id ) ? $post_id : '' ) . '" form="' . esc_attr( $form ) . '" autocomplete="off" /> ';
		echo '<button type="submit" class="button" form="' . esc_attr( $form ) . '">' . esc_html__( 'Preview', 'magnero-seo' ) . '</button></div></div>';

		if ( '' !== $chosen || '' !== $post_id ) {
			$preview_post = 1 === preg_match( '/\A[1-9][0-9]{0,15}\z/', $post_id ) ? (int) $post_id : 0;

			$this->render_preview_result( $chosen, $preview_post );
		}

		echo '</div>';
	}

	/**
	 * Prints the result of a preview below its form: whether the template applies, the nodes it would write as JSON (a block that scrolls and can be copied) and
	 * what was left out or noted. It reads what the service reads for the POST preview; it writes nothing.
	 *
	 * @param string $id      The template.
	 * @param int    $post_id The post, 0 when the address gave none that can be read.
	 */
	private function render_preview_result( string $id, int $post_id ): void {
		$result = $post_id > 0 ? $this->management->templates->preview( $id, $post_id ) : new Result( Result::INVALID );

		echo '<div class="magneroseo-preview-result" id="magneroseo-schema-result" tabindex="-1" role="region" aria-label="' . esc_attr__( 'Result of the preview', 'magnero-seo' ) . '">';

		if ( Result::OK !== $result->code ) {
			Ui::state(
				'error',
				Result::NOT_FOUND === $result->code ? __( 'The template or the post was not found', 'magnero-seo' ) : __( 'The preview needs a template and a post', 'magnero-seo' ),
				__( 'Choose a template and give the ID of a post you may edit.', 'magnero-seo' ),
				'',
				'',
				true
			);
			echo '</div>';

			return;
		}

		$applies = true === ( $result->data['applies'] ?? false );

		echo '<p><span class="magneroseo-badge ' . esc_attr( $applies ? 'is-success' : 'is-neutral' ) . '">' . esc_html( $applies ? __( 'Applies', 'magnero-seo' ) : __( 'Does not apply', 'magnero-seo' ) ) . '</span> ' . esc_html( $applies ? __( 'This template applies to the post.', 'magnero-seo' ) : __( 'This template does not apply to the post (its conditions are not all met, it is off, or it has no condition).', 'magnero-seo' ) ) . '</p>';

		$nodes = is_array( $result->data['nodes'] ?? null ) ? $result->data['nodes'] : array();

		if ( array() === $nodes ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'No advanced node would be written for this post.', 'magnero-seo' ) . '</p>';
		} else {
			$json = wp_json_encode( $nodes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

			echo '<p>' . esc_html( sprintf( /* translators: %d: number of nodes */ _n( '%d node would be written:', '%d nodes would be written:', count( $nodes ), 'magnero-seo' ), count( $nodes ) ) ) . '</p>';
			Ui::code( is_string( $json ) ? $json : '', __( 'JSON-LD that the templates would write', 'magnero-seo' ), 'magneroseo-schema-json' );
			echo '<p class="magneroseo-actions"><button type="button" class="button button-small" data-magneroseo-copy="magneroseo-schema-json" hidden>' . esc_html__( 'Copy the JSON', 'magnero-seo' ) . '</button></p>';
		}

		$diagnostics = is_array( $result->data['diagnostics'] ?? null ) ? $result->data['diagnostics'] : array();

		if ( array() !== $diagnostics ) {
			echo '<h4>' . esc_html__( 'What was left out or noted', 'magnero-seo' ) . '</h4><ul class="magneroseo-list">';

			foreach ( $diagnostics as $diagnostic ) {
				if ( is_array( $diagnostic ) ) {
					echo '<li><strong>' . esc_html( self::origin_text( $diagnostic ) ) . '</strong> ' . ( '' === ( $diagnostic['field'] ?? '' ) ? '' : '<code>' . esc_html( (string) $diagnostic['field'] ) . '</code> ' ) . esc_html( SchemaPreviewMessages::diagnostic( (string) ( $diagnostic['code'] ?? '' ), (string) ( $diagnostic['message'] ?? '' ) ) ) . '</li>';
				}
			}

			echo '</ul>';
		}

		foreach ( is_array( $result->data['notes'] ?? null ) ? $result->data['notes'] : array() as $note ) {
			echo '<p class="description">' . esc_html( SchemaPreviewMessages::note( (string) $note ) ) . '</p>';
		}

		echo '</div>';
	}
}
