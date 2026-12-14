<?php
/**
 * The structured data box of the post editor: typed schema entries, a preview and the diagnostics.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Schema\Advanced\Entry;
use MagneroSEO\Domain\Schema\Advanced\FormInput;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PostDocument;
use MagneroSEO\Domain\Schema\Advanced\Types;
use MagneroSEO\Domain\Schema\Advanced\Values;
use MagneroSEO\Infrastructure\WordPress\Localization\SchemaChoiceLabels;
use MagneroSEO\Infrastructure\WordPress\Localization\SchemaIssueMessages;
use MagneroSEO\Infrastructure\WordPress\Localization\SchemaLabels;
use MagneroSEO\Infrastructure\WordPress\Localization\SchemaPreviewMessages;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Management;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Names;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Result;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use WP_Post;

/**
 * The structured data box of the post editor (a regular meta box, so it works in the classic and the block editor): the typed schema entries of the
 * post, each with the concrete fields of its type, a way to add an entry of any of the fourteen types and to remove one, the choice about the templates,
 * the saved result (the nodes the entries and the templates write for the post, and a fixed code for everything that is left out) and a preview of the
 * entries as they are being edited. It is a thin screen over PostManagement: it holds no rule of its own and writes nothing by itself.
 *
 * Saving. The box is part of the form of the editor. A save of the post carries it when it holds the nonce of THIS post (a save without it, such as a
 * quick edit, an import or the REST save of the block editor, changes nothing), and then one change is made through the service, which asks the WordPress
 * right on the post and the CONTENT permission again and compares the revision the form was made from: when somebody changed the entries meanwhile,
 * nothing is saved and the editor is told so. Invalid input refuses the whole change and says why; nothing is repaired or cut. The nonce proves that the
 * request came from this form; the service's rights decide.
 *
 * Layout (the original design, in the language of the approved editor). The entries are collapsible items with the name of the type, the identifier and a badge (off, how many required fields are
 * still missing, or ready); the way to add one, the choice about the templates and what the saved entries write are cards; all of the fourteen types of the advanced schema are offered, and nothing
 * else (no type is added or taken away here, and no field is invented). The fields of an entry are printed by render_fields(), which the Schema screen shares: its markup, names, ids and
 * form attribute are not touched by this layout. There is no raw JSON writer: the JSON text that the box shows is only ever the saved result or the preview of a dry run.
 *
 * Reading never writes. The box prints the saved state; the button "Preview these changes" submits the same form to a second address (admin-post) in a
 * new tab, which checks the nonce and the rights, reads the posted entries exactly as a save would, and prints what they would write, without storing
 * anything (a dry run). Without a script every control is a plain form control: repeating rows are printed with spare blank rows, an empty row is ignored
 * and a new entry is added by choosing its type and updating the post.
 *
 * Content that has to be visible (FAQ, HowTo, Recipe, and every offer) is written only when the shortcode of the entry is in the content of the post
 * or, for the entries that are not offers, the same text is in the visible text of the post; the box says which one an entry uses and prints the shortcode.
 * Content that a page builder or a theme prints from somewhere else is not seen. Nothing here promises any search appearance.
 */
final class SchemaEditor {

	/**
	 * The name of the posted array that holds everything of the box.
	 */
	public const INPUT = 'magneroseo_schema';

	/**
	 * The nonce field and the prefix of the nonce action (followed by the post ID).
	 */
	public const NONCE        = 'magneroseo_schema_nonce';
	public const NONCE_PREFIX = 'magneroseo_schema_save_';

	/**
	 * The admin-post action of the preview of the entries as they are being edited.
	 */
	public const PREVIEW_ACTION = 'magneroseo_schema_preview';

	/**
	 * The most issues one message lists.
	 */
	private const MAX_ISSUES = 8;

	/**
	 * The posts whose form was handled in this request, so that a second save_post of the same request changes nothing.
	 *
	 * @var array<int, true>
	 */
	private static array $handled = array();

	/**
	 * Creates the box.
	 *
	 * @param ObjectSupport      $support    Post type and taxonomy support list.
	 * @param Management         $management The services of the advanced schema.
	 * @param SettingsRepository $settings   The site settings (the state of the schema module).
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly Management $management,
		private readonly SettingsRepository $settings,
	) {
	}

	/**
	 * Hooks the box, the save and the preview target.
	 */
	public function register(): void {
		( new Notices() )->register();

		$hooks = array(
			array( 'add_meta_boxes', array( $this, 'add_box' ), 10, 1 ),
			array( 'save_post', array( $this, 'save_post' ), 20, 2 ),
			array( 'admin_post_' . self::PREVIEW_ACTION, array( $this, 'preview' ), 10, 0 ),
		);

		foreach ( $hooks as $hook ) {
			add_action( $hook[0], $hook[1], $hook[2], $hook[3] );
		}
	}

	/**
	 * Adds the box to a supported post type.
	 *
	 * @param mixed $post_type Post type slug passed by core.
	 */
	public function add_box( mixed $post_type ): void {
		// The box is always printed (the filter defaults to false and nothing in the plugin answers it): in the block editor the sidebar script takes it over in the browser while its own part is usable (see Admin/class-metabox.php).
		$replaced = apply_filters( 'magneroseo_editor_sidebar_replaces_boxes', false, $post_type );

		if ( true === $replaced ) {
			return;
		}

		if ( is_string( $post_type ) && $this->support->supports_post_type( $post_type ) ) {
			add_meta_box( 'magneroseo_schema', __( 'Magnero SEO — Structured data', 'magnero-seo' ), array( $this, 'render_box' ), $post_type, 'normal', 'default' );
		}
	}

	/**
	 * Prints the box of a post.
	 *
	 * @param mixed $post The post being edited.
	 */
	public function render_box( mixed $post ): void {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$snapshot = $this->management->posts->snapshot( $post->ID );

		if ( null === $snapshot ) {
			return;
		}

		wp_nonce_field( self::NONCE_PREFIX . $post->ID, self::NONCE );
		echo '<input type="hidden" name="' . esc_attr( self::INPUT . '[post_id]' ) . '" value="' . esc_attr( (string) $post->ID ) . '" />';
		echo '<input type="hidden" name="' . esc_attr( self::INPUT . '[revision]' ) . '" value="' . esc_attr( $snapshot['revision'] ) . '" />';

		echo '<div class="magneroseo-admin magneroseo-embedded magneroseo-schema-box">';
		echo '<p>' . esc_html__( 'Describe what this page really shows with typed structured data. Only what you enter here is written: no rating, price, review or author is made up. The fields are the local rules of Magnero SEO; they make no promise about what a search engine shows.', 'magnero-seo' ) . '</p>';

		$this->render_status( $snapshot );

		if ( $snapshot['writable'] ) {
			$entries = $snapshot['entries'];

			// The groups of the approved editor design: the entries of the post, then the way to add one, then the choice about the templates, then what is written.
			echo '<h4>' . esc_html__( 'Entries', 'magnero-seo' ) . '</h4>';
			echo '<p class="description">' . esc_html( sprintf( /* translators: 1: number of entries of the post, 2: most entries of a post */ __( '%1$d of %2$d entries.', 'magnero-seo' ), count( $entries ), Limits::ENTRIES_PER_POST ) ) . '</p>';

			foreach ( $entries as $stored ) {
				$read = Entry::read( $stored, false );

				if ( null !== $read['entry'] ) {
					$this->render_entry( $read['entry'] );
				}
			}

			$this->render_add( count( $entries ) );
			$this->render_templates_choice( $snapshot['templates'] );
		}

		$this->render_result( $post );
		echo '</div>';
	}

	/**
	 * Saves the box with the post: one change through the service, only for a request that carries the nonce of this post.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    The post being saved.
	 */
	public function save_post( mixed $post_id, mixed $post ): void {
		if ( ! is_int( $post_id ) || ! $post instanceof WP_Post || isset( self::$handled[ $post_id ] ) ) {
			return;
		}

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! $this->support->supports_post_type( $post->post_type ) ) {
			return;
		}

		$posted = $this->posted( $post_id );

		if ( null === $posted ) {
			return;
		}

		self::$handled[ $post_id ] = true;

		$revision = is_string( $posted['revision'] ?? null ) ? $posted['revision'] : '';
		$changes  = $this->changes( $posted );

		if ( array() === $changes ) {
			return;
		}

		$result = $this->management->posts->apply( $post_id, $changes, $revision );

		// A refusal is kept as a closed status record and each issue that SchemaIssueMessages knows as a descriptor; any other issue stays the classic string (path and message). Notices::render() says the status and the descriptors in the language of the page that shows them.
		if ( ! $result->ok() ) {
			Notices::add_schema_issues( $result->code, array_slice( $result->issues, 0, self::MAX_ISSUES ) );
		}
	}

	/**
	 * The preview of the entries as they are being edited: a dry run that stores nothing. The form of the editor is posted here by the preview button.
	 */
	public function preview(): void {
		// The post ID is read first only to know which post the nonce of this form belongs to; nothing else of the form is read before the nonce and the capability of that post are checked.
		$raw     = isset( $_POST[ self::INPUT ]['post_id'] ) && is_string( $_POST[ self::INPUT ]['post_id'] ) ? sanitize_text_field( wp_unslash( $_POST[ self::INPUT ]['post_id'] ) ) : '';
		$post_id = 1 === preg_match( '/\A[1-9][0-9]{0,15}\z/', $raw ) ? (int) $raw : 0;
		$nonce   = isset( $_POST[ self::NONCE ] ) && is_string( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		$posted  = $post_id > 0 && current_user_can( 'edit_post', $post_id ) && false !== wp_verify_nonce( $nonce, self::NONCE_PREFIX . $post_id ) ? $this->posted( $post_id ) : null;

		if ( null === $posted ) {
			wp_die( esc_html__( 'The preview needs the form of the editor of a post you may edit. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		$changes = $this->changes( $posted );
		$result  = $this->management->posts->preview( $post_id, $changes );

		if ( Result::FORBIDDEN === $result->code ) {
			wp_die( esc_html__( 'You are not allowed to edit this post. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		$html = '<h1>' . esc_html__( 'Preview of the structured data of this post', 'magnero-seo' ) . '</h1><p>' . esc_html__( 'This is a preview of the entries as you edited them. Nothing was saved. Close this tab and update the post to save them.', 'magnero-seo' ) . '</p>';

		if ( Result::OK === $result->code ) {
			$html .= self::preview_html( $result->data );
		} else {
			$html .= '<p>' . esc_html( self::result_text( $result ) ) . '</p>' . self::issues_html( $result->issues );
		}

		wp_die( wp_kses( $html, self::allowed_html() ), esc_html__( 'Preview', 'magnero-seo' ), array( 'response' => 200 ) );
	}

	/**
	 * The words of a result, one sentence each, for a notice: empty for a change that was made or that changed nothing.
	 *
	 * @param Result $result What the service answered.
	 * @return string[]
	 */
	public static function messages( Result $result ): array {
		if ( $result->ok() ) {
			return array();
		}

		$messages = array( self::result_text( $result ) );

		foreach ( array_slice( $result->issues, 0, self::MAX_ISSUES ) as $issue ) {
			if ( $issue instanceof Issue ) {
				$messages[] = ( '' === $issue->path ? '' : $issue->path . ': ' ) . SchemaIssueMessages::message( $issue );
			}
		}

		return $messages;
	}

	/**
	 * The sentence of a code of a result that did not end well, in the language of the moment: the one sentence for each code that the editor and the panel share, and the generic one for any other code.
	 * Notices::render() asks for it when a stored refusal is shown, so the language is the one of the page that shows it.
	 *
	 * @param string $code A code of Result.
	 */
	public static function message( string $code ): string {
		return match ( $code ) {
			Result::FORBIDDEN => __( 'You are not allowed to change the structured data of this post. Nothing was changed.', 'magnero-seo' ),
			Result::INVALID => __( 'The structured data was not saved. Fix the following and try again.', 'magnero-seo' ),
			Result::NOT_FOUND => __( 'The post or the entry was not found. Nothing was changed.', 'magnero-seo' ),
			Result::STALE => __( 'The structured data of this post was changed after this form was opened, so nothing was saved. Reload the editor and make the change again.', 'magnero-seo' ),
			Result::BLOCKED => __( 'The stored structured data of this post is of a newer version or damaged, so it was not changed.', 'magnero-seo' ),
			Result::OVER_CAPACITY => __( 'The change would take the structured data of this post over its limits (16 entries and 64 KiB). Nothing was saved and nothing was cut.', 'magnero-seo' ),
			default => __( 'The structured data could not be saved. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the fields of one level of an entry as form controls. The panel of the templates uses the same function, so an entry has one look
	 * wherever it is edited.
	 *
	 * @param list<array<string, mixed>> $specs  The field specs of the level.
	 * @param array<string, mixed>       $values The stored values of the level.
	 * @param string                     $name   The name of the posted array of the level, for example magneroseo_schema[entries][e1][fields].
	 * @param string                     $id     The prefix of the element IDs.
	 * @param bool                       $tokens Whether the entry belongs to a template (an address or a date may then be a placeholder, so it is a plain text input).
	 * @param string                     $form   The ID of the form the controls belong to, empty for the form they are in.
	 */
	public static function render_fields( array $specs, array $values, string $name, string $id, bool $tokens, string $form = '' ): void {
		foreach ( $specs as $spec ) {
			$key = (string) $spec['name'];

			self::render_field( $spec, $values[ $key ] ?? null, $name . '[' . $key . ']', $id . '-' . $key, $tokens, $form );
		}
	}

	/**
	 * The posted array of the box when the nonce of this post is valid, else null. The nonce is read, unslashed and sanitized once and verified before
	 * any other form data is touched; the rights are the service's.
	 *
	 * @param int $post_id The post ID.
	 * @return array<array-key, mixed>|null
	 */
	private function posted( int $post_id ): ?array {
		$nonce = isset( $_POST[ self::NONCE ] ) && is_string( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';

		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::NONCE_PREFIX . $post_id ) ) {
			return null;
		}

		// Tags are stripped while percent-encoding (e.g. schema URLs) and line breaks stay intact; Entry::read() still judges each value strictly.
		$posted = isset( $_POST[ self::INPUT ] ) && is_array( $_POST[ self::INPUT ] ) ? map_deep( wp_unslash( $_POST[ self::INPUT ] ), 'wp_strip_all_tags' ) : null;

		return is_array( $posted ) ? $posted : null;
	}

	/**
	 * The change a posted box asks for: the entries that were posted (read as a form, then strictly by the service), the ones to remove, the type to add
	 * and the choice about the templates.
	 *
	 * @param array<array-key, mixed> $posted The posted array of the box.
	 * @return array<string, mixed>
	 */
	private function changes( array $posted ): array {
		$changes = array();
		$entries = is_array( $posted['entries'] ?? null ) ? $posted['entries'] : array();

		foreach ( $entries as $id => $entry ) {
			if ( ! is_string( $id ) || 1 !== preg_match( Limits::ID_PATTERN, $id ) || ! is_array( $entry ) || '1' !== (string) ( $entry['present'] ?? '' ) ) {
				continue;
			}

			if ( '1' === (string) ( $entry['remove'] ?? '' ) ) {
				$changes['remove'][] = $id;

				continue;
			}

			$input       = FormInput::entry( $entry );
			$input['id'] = $id;

			$changes['upsert'][] = $input;
		}

		if ( isset( $posted['add'] ) && is_string( $posted['add'] ) && Types::has( $posted['add'] ) ) {
			$changes['add'][] = $posted['add'];
		}

		if ( isset( $posted['templates'] ) && is_string( $posted['templates'] ) && in_array( $posted['templates'], array( PostDocument::TEMPLATES_INHERIT, PostDocument::TEMPLATES_OFF ), true ) ) {
			$changes['templates'] = $posted['templates'];
		}

		return $changes;
	}

	/**
	 * What is wrong with the box as a whole, before the entries: the state of the module, an unreadable document.
	 *
	 * @param array<string, mixed> $snapshot What the service read.
	 */
	private function render_status( array $snapshot ): void {
		if ( ! $this->settings->get()->schema_enabled() ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The Schema module is off, so nothing is printed on the site. You can still prepare entries here.', 'magnero-seo' ) . '</p>';
		}

		if ( ! $snapshot['writable'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored structured data of this post was written by a newer version of this plugin, or it is damaged. Nothing from it is printed, and nothing can be saved here until that is resolved. The stored data was not changed.', 'magnero-seo' ) . '</p></div>';
		}
	}

	/**
	 * Prints one entry.
	 *
	 * @param Entry $entry The entry.
	 */
	private function render_entry( Entry $entry ): void {
		$base    = self::INPUT . '[entries][' . $entry->id . ']';
		$id      = 'magneroseo-schema-' . $entry->id;
		$missing = $entry->missing();

		// The state of the entry, from what it holds (the states of the entry badge of the approved editor design): off, how many required fields it still lacks, or ready.
		$state = match ( true ) {
			! $entry->enabled => '<span class="magneroseo-badge is-neutral">' . esc_html__( 'Off', 'magnero-seo' ) . '</span>',
			array() !== $missing => '<span class="magneroseo-badge is-warning">' . esc_html( sprintf( /* translators: %d: number of fields an entry still lacks */ __( '%d missing', 'magnero-seo' ), count( $missing ) ) ) . '</span>',
			default => '<span class="magneroseo-badge is-success">' . esc_html__( 'Ready', 'magnero-seo' ) . '</span>',
		};

		echo wp_kses( '<details class="magneroseo-details magneroseo-schema-entry" open="open"><summary><strong>' . esc_html( SchemaLabels::text( Types::label( $entry->type ) ) ) . '</strong> <code>' . esc_html( $entry->id ) . '</code>' . ( $entry->enabled ? '' : ' <em>' . esc_html__( '(off)', 'magnero-seo' ) . '</em>' ) . ' ' . $state . '</summary>', Kses::admin() );
		echo '<input type="hidden" name="' . esc_attr( $base . '[present]' ) . '" value="1" /><input type="hidden" name="' . esc_attr( $base . '[type]' ) . '" value="' . esc_attr( $entry->type ) . '" />';
		echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( $base . '[enabled]' ) . '" value="1"' . checked( $entry->enabled, true, false ) . ' /> ' . esc_html__( 'Write this entry as structured data', 'magnero-seo' ) . '</label></p>';

		self::render_fields( Types::fields( $entry->type ), $entry->values, $base . '[fields]', $id, false );
		$this->render_visibility( $entry, $base, $id );

		if ( array() !== $missing ) {
			echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: %s: names of the fields that are still missing */ __( 'Not written yet: still missing %s.', 'magnero-seo' ), implode( ', ', $missing ) ) ) . '</p>';
		}

		echo '<p><label><input type="checkbox" name="' . esc_attr( $base . '[remove]' ) . '" value="1" /> ' . esc_html__( 'Remove this entry when I update the post (it cannot be restored)', 'magnero-seo' ) . '</label></p>';
		echo '</details>';
	}

	/**
	 * Prints how an entry proves that its content is on the page, with the shortcode of the entry.
	 *
	 * @param Entry  $entry The entry.
	 * @param string $base  The name of the posted array of the entry.
	 * @param string $id    The prefix of the element IDs.
	 */
	private function render_visibility( Entry $entry, string $base, string $id ): void {
		$words = array(
			Types::VISIBILITY_NONE      => __( 'Not compared with the page (written with a note)', 'magnero-seo' ),
			Types::VISIBILITY_SHORTCODE => __( 'The shortcode of this entry is in the content', 'magnero-seo' ),
			Types::VISIBILITY_POST_TEXT => __( 'The same text is in the visible text of the post', 'magnero-seo' ),
		);

		echo '<p><label for="' . esc_attr( $id . '-visibility' ) . '"><strong>' . esc_html__( 'Visible on the page', 'magnero-seo' ) . '</strong></label><br /><select id="' . esc_attr( $id . '-visibility' ) . '" name="' . esc_attr( $base . '[visibility]' ) . '">';

		foreach ( Types::visibility_choices( $entry->type, false ) as $choice ) {
			echo '<option value="' . esc_attr( $choice ) . '"' . selected( $entry->visibility, $choice, false ) . '>' . esc_html( $words[ $choice ] ) . '</option>';
		}

		echo '</select></p>';
		echo '<p class="description">' . esc_html__( 'Shortcode to paste in the content:', 'magnero-seo' ) . ' <code>[' . esc_html( Names::SHORTCODE ) . ' id="' . esc_html( $entry->id ) . '"]</code> ' . esc_html__( 'It prints this entry for visitors. FAQ, HowTo and Recipe entries, and every offer (price, currency, availability), are written only when their content is shown: an offer only through the shortcode. Content that a page builder or a theme prints from elsewhere is not seen.', 'magnero-seo' ) . '</p>';
	}

	/**
	 * Prints the control that adds an entry of a type.
	 *
	 * @param int $count How many entries the post has.
	 */
	private function render_add( int $count ): void {
		echo '<div class="magneroseo-card magneroseo-schema-add"><header><h4>' . esc_html__( 'Add another schema', 'magnero-seo' ) . '</h4></header>';

		if ( $count >= Limits::ENTRIES_PER_POST ) {
			echo '<p>' . esc_html( sprintf( /* translators: %d: most entries of a post */ __( 'This post has the most entries it takes (%d). Remove one to add another.', 'magnero-seo' ), Limits::ENTRIES_PER_POST ) ) . '</p></div>';

			return;
		}

		echo '<p><label for="magneroseo-schema-add"><strong>' . esc_html__( 'Add an entry', 'magnero-seo' ) . '</strong></label><br /><select id="magneroseo-schema-add" name="' . esc_attr( self::INPUT . '[add]' ) . '"><option value="">' . esc_html__( '— none —', 'magnero-seo' ) . '</option>';

		foreach ( Types::names() as $type ) {
			echo '<option value="' . esc_attr( $type ) . '">' . esc_html( SchemaLabels::text( Types::label( $type ) ) ) . '</option>';
		}

		echo '</select></p><p class="description">' . esc_html( sprintf( /* translators: 1: most entries of a post, 2: most KiB of a post document */ __( 'Choose a type and update the post: the entry is added with empty fields to fill in. A post takes at most %1$d entries and %2$d KiB; nothing is cut.', 'magnero-seo' ), Limits::ENTRIES_PER_POST, (int) ( Limits::POST_DOCUMENT_BYTES / 1024 ) ) ) . '</p></div>';
	}

	/**
	 * Prints the choice about the templates.
	 *
	 * @param string $current The stored choice.
	 */
	private function render_templates_choice( string $current ): void {
		echo '<div class="magneroseo-card"><fieldset class="magneroseo-schema-templates"><legend><strong>' . esc_html__( 'Templates', 'magnero-seo' ) . '</strong></legend>';
		echo '<label><input type="radio" name="' . esc_attr( self::INPUT . '[templates]' ) . '" value="' . esc_attr( PostDocument::TEMPLATES_INHERIT ) . '"' . checked( $current, PostDocument::TEMPLATES_INHERIT, false ) . ' /> ' . esc_html__( 'Use the schema templates that apply to this post', 'magnero-seo' ) . '</label><br />';
		echo '<label><input type="radio" name="' . esc_attr( self::INPUT . '[templates]' ) . '" value="' . esc_attr( PostDocument::TEMPLATES_OFF ) . '"' . checked( $current, PostDocument::TEMPLATES_OFF, false ) . ' /> ' . esc_html__( 'Ignore every template on this post', 'magnero-seo' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'An entry of this post replaces the template entries of the same type. Templates are managed on the Schema screen.', 'magnero-seo' ) . '</p></fieldset></div>';
	}

	/**
	 * Prints the saved result: the nodes and the diagnostics, and the button that previews the entries as they are being edited.
	 *
	 * @param WP_Post $post The post.
	 */
	private function render_result( WP_Post $post ): void {
		$result = $this->management->posts->diagnostics( $post->ID );

		echo '<div class="magneroseo-card magneroseo-schema-result"><header><h4>' . esc_html__( 'What the saved entries write', 'magnero-seo' ) . '</h4></header>';

		if ( Result::OK !== $result->code ) {
			echo '<p>' . esc_html( self::result_text( $result ) ) . '</p></div>';

			return;
		}

		// The preview of this box is posted to admin-post in a new tab: the whole form, one address, nothing stored. The button carries the action by name too, because
		// the form of the classic editor has an "action" field of its own that would otherwise win over the address.
		echo '<p><button type="submit" class="button" name="action" value="' . esc_attr( self::PREVIEW_ACTION ) . '" formaction="' . esc_url( admin_url( 'admin-post.php?action=' . self::PREVIEW_ACTION ) ) . '" formmethod="post" formtarget="_blank" formnovalidate="formnovalidate">' . esc_html__( 'Preview these changes', 'magnero-seo' ) . '</button> <span class="description">' . esc_html__( 'Opens a new tab with what the entries above would write. Nothing is saved.', 'magnero-seo' ) . '</span></p>';

		echo wp_kses( self::preview_html( $result->data ), self::allowed_html() );
		echo '</div>';
	}

	/**
	 * The preview of a service answer as HTML: the nodes as JSON text, the diagnostics and the notes. Every value is escaped.
	 *
	 * @param array<string, mixed> $data The data of a preview result.
	 */
	private static function preview_html( array $data ): string {
		$html  = '';
		$nodes = is_array( $data['nodes'] ?? null ) ? $data['nodes'] : array();

		if ( false === ( $data['public'] ?? true ) ) {
			$html .= '<p>' . esc_html__( 'This post is not public, so nothing is printed on the site until it is.', 'magnero-seo' ) . '</p>';
		}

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
				if ( ! is_array( $diagnostic ) ) {
					continue;
				}

				$html .= '<li><strong>' . esc_html( SchemaPanel::origin_text( $diagnostic ) . ( '' === ( $diagnostic['type'] ?? '' ) ? '' : ' (' . (string) $diagnostic['type'] . ')' ) ) . '</strong> ' . ( '' === ( $diagnostic['field'] ?? '' ) ? '' : '<code>' . esc_html( (string) $diagnostic['field'] ) . '</code> ' ) . esc_html( SchemaPreviewMessages::diagnostic( (string) ( $diagnostic['code'] ?? '' ), (string) ( $diagnostic['message'] ?? '' ) ) ) . '</li>';
			}

			$html .= '</ul>';
		}

		foreach ( is_array( $data['notes'] ?? null ) ? $data['notes'] : array() as $note ) {
			$html .= '<p class="description">' . esc_html( SchemaPreviewMessages::note( (string) $note ) ) . '</p>';
		}

		return $html;
	}

	/**
	 * The issues of a refusal as an HTML list.
	 *
	 * @param array<int, mixed> $issues The issues.
	 */
	private static function issues_html( array $issues ): string {
		$html = '';

		foreach ( array_slice( $issues, 0, self::MAX_ISSUES ) as $issue ) {
			if ( $issue instanceof Issue ) {
				$html .= '<li><code>' . esc_html( '' === $issue->path ? '-' : $issue->path ) . '</code> ' . esc_html( SchemaIssueMessages::message( $issue ) ) . '</li>';
			}
		}

		return '' === $html ? '' : '<ul>' . $html . '</ul>';
	}

	/**
	 * The tags a preview page may hold.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function allowed_html(): array {
		return array(
			'h1'     => array(),
			'h4'     => array(),
			'p'      => array( 'class' => true ),
			'pre'    => array(),
			'code'   => array(),
			'strong' => array(),
			'ul'     => array(),
			'li'     => array(),
		);
	}

	/**
	 * The sentence of a result that did not end well.
	 *
	 * @param Result $result What the service answered.
	 */
	private static function result_text( Result $result ): string {
		return self::message( $result->code );
	}

	/**
	 * Prints one field of an entry as a form control.
	 *
	 * @param array<string, mixed> $spec   The field spec.
	 * @param mixed                $value  The stored value.
	 * @param string               $name   The name of the posted value.
	 * @param string               $id     The element ID.
	 * @param bool                 $tokens Whether the entry belongs to a template.
	 * @param string               $form   The ID of the form the control belongs to, empty for none.
	 */
	private static function render_field( array $spec, mixed $value, string $name, string $id, bool $tokens, string $form ): void {
		$kind     = (string) $spec['kind'];
		$label    = (string) $spec['label'];
		$required = true === ( $spec['required'] ?? false );
		$mark     = $required ? ' <span aria-hidden="true">*</span>' : '';
		$attr     = '' === $form ? '' : ' form="' . esc_attr( $form ) . '"';

		if ( 'object' === $kind ) {
			echo wp_kses( '<fieldset class="magneroseo-schema-group"><legend>' . esc_html( SchemaLabels::text( $label ) ) . $mark . '</legend>', Kses::admin() );

			self::render_fields( (array) $spec['fields'], is_array( $value ) ? $value : array(), $name, $id, $tokens, $form );

			echo '</fieldset>';

			return;
		}

		if ( 'list' === $kind ) {
			self::render_list( $spec, is_array( $value ) ? $value : array(), $name, $id, $tokens, $form );

			return;
		}

		if ( 'bool' === $kind ) {
			echo wp_kses( '<p><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( true === $value, true, false ) . $attr . ' /> ' . esc_html( SchemaLabels::text( $label ) ) . '</label></p>', Kses::admin() );

			return;
		}

		echo wp_kses( '<p><label for="' . esc_attr( $id ) . '">' . esc_html( SchemaLabels::text( $label ) ) . $mark . '</label><br />', Kses::admin() );

		self::render_control( $spec, $kind, is_scalar( $value ) ? (string) $value : '', $name, $id, $tokens, $attr );

		echo '</p>';
	}

	/**
	 * Prints the input of a scalar field.
	 *
	 * @param array<string, mixed> $spec   The field spec (or the spec of an item).
	 * @param string               $kind   The kind of the value.
	 * @param string               $value  The stored value as text.
	 * @param string               $name   The name of the posted value.
	 * @param string               $id     The element ID.
	 * @param bool                 $tokens Whether the entry belongs to a template.
	 * @param string               $attr   The form attribute of the control, already escaped, empty for none.
	 */
	private static function render_control( array $spec, string $kind, string $value, string $name, string $id, bool $tokens, string $attr ): void {
		$max = isset( $spec['max'] ) ? ' maxlength="' . esc_attr( (string) (int) $spec['max'] ) . '"' : '';

		if ( 'enum' === $kind || 'currency' === $kind ) {
			$words = 'enum' === $kind ? array_values( (array) $spec['of'] ) : array_values( array_unique( array_merge( Values::ACTIVE_CURRENCIES, '' !== $value ? array( $value ) : array() ) ) );

			echo wp_kses( '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $attr . '><option value="">' . esc_html__( '—', 'magnero-seo' ) . '</option>', Kses::admin() );

			foreach ( $words as $word ) {
				echo '<option value="' . esc_attr( (string) $word ) . '"' . selected( $value, (string) $word, false ) . '>' . esc_html( SchemaChoiceLabels::label( $spec, (string) $word ) ) . '</option>';
			}

			echo '</select>';

			return;
		}

		if ( 'longtext' === $kind ) {
			echo wp_kses( '<textarea class="large-text" rows="3" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $max . $attr . '>' . esc_textarea( $value ) . '</textarea>', Kses::admin() );

			return;
		}

		$type = match ( true ) {
			$tokens => 'text',
			'url' === $kind => 'url',
			'date' === $kind => 'date',
			'int' === $kind => 'number',
			default => 'text',
		};
		$hint = match ( $kind ) {
			'datetime', 'when' => ' placeholder="2026-10-13T09:00:00+03:00"',
			'duration' => ' placeholder="PT30M"',
			'price' => ' placeholder="19.90" inputmode="decimal"',
			'decimal' => ' inputmode="decimal"',
			'time' => ' placeholder="09:00"',
			default => '',
		};
		$size = 'number' === $type ? ' min="' . esc_attr( (string) (int) ( $spec['min'] ?? 0 ) ) . '" max="' . esc_attr( (string) (int) ( $spec['max'] ?? 2147483647 ) ) . '"' : '';

		echo wp_kses( '<input type="' . esc_attr( $type ) . '" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . $max . $size . $hint . $attr . ' autocomplete="off" />', Kses::admin() );
	}

	/**
	 * Prints a list field: a text with one value on each line for a list of plain values, or the rows of a list of objects with spare blank rows.
	 *
	 * @param array<string, mixed>    $spec   The field spec of the list.
	 * @param array<array-key, mixed> $items  The stored items.
	 * @param string                  $name   The name of the posted value.
	 * @param string                  $id     The element ID.
	 * @param bool                    $tokens Whether the entry belongs to a template.
	 * @param string                  $form   The ID of the form the controls belong to.
	 */
	private static function render_list( array $spec, array $items, string $name, string $id, bool $tokens, string $form ): void {
		$item     = (array) $spec['item'];
		$label    = (string) $spec['label'];
		$required = true === ( $spec['required'] ?? false );
		$mark     = $required ? ' <span aria-hidden="true">*</span>' : '';
		$max      = (int) ( $spec['max_items'] ?? 100 );
		$attr     = '' === $form ? '' : ' form="' . esc_attr( $form ) . '"';

		if ( 'object' !== $item['kind'] ) {
			$lines = array();

			foreach ( $items as $entry ) {
				$lines[] = is_scalar( $entry ) ? (string) $entry : '';
			}

			echo wp_kses( '<p><label for="' . esc_attr( $id ) . '">' . esc_html( SchemaLabels::text( $label ) ) . $mark . '</label><br />', Kses::admin() );
			echo wp_kses( '<textarea class="large-text" rows="3" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $attr . '>' . esc_textarea( implode( "\n", $lines ) ) . '</textarea><br /><span class="description">' . esc_html( sprintf( /* translators: %d: most items of a list */ __( 'One per line, at most %d.', 'magnero-seo' ), $max ) ) . '</span></p>', Kses::admin() );

			return;
		}

		$rows = min( $max, count( $items ) + 2 );

		echo wp_kses( '<fieldset class="magneroseo-schema-rows"><legend>' . esc_html( SchemaLabels::text( $label ) ) . $mark . '</legend>', Kses::admin() );

		for ( $index = 0; $index < $rows; ++$index ) {
			$row = isset( $items[ $index ] ) && is_array( $items[ $index ] ) ? $items[ $index ] : array();

			echo '<div class="magneroseo-schema-row">';

			self::render_fields( (array) $item['fields'], $row, $name . '[' . $index . ']', $id . '-' . $index, $tokens, $form );

			echo '</div>';
		}

		echo '<p class="description">' . esc_html( sprintf( /* translators: %d: most rows of a list */ __( 'Empty rows are ignored. At most %d; update to get more empty rows.', 'magnero-seo' ), $max ) ) . '</p></fieldset>';
	}
}
