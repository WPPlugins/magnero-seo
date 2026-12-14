<?php
/**
 * The advanced robots directives of one post or term, in its editor.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Technical\Directives;
use MagneroSEO\Infrastructure\WordPress\Hooks;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Technical\Management;
use MagneroSEO\Infrastructure\WordPress\Technical\Result;
use WP_Post;
use WP_Term;

/**
 * A box in the editor of every supported post type, and rows on the edit screen of every supported term, with the eight advanced robots directives (nosnippet, noimageindex, notranslate,
 * noarchive, max-snippet, max-video-preview, max-image-preview and unavailable_after) of that one object, each with its own typed control: a three state list for a switch (not chosen, yes,
 * no), a number field that takes -1 or a whole number, a list of the three image sizes and a field for a date and time with its zone. There is no free text of directives and no raw
 * value: what is posted is read by the service (Management) with the rules of the SEO document (MetaSchema), and a field that is not exactly valid refuses the whole form and is named in a
 * notice; nothing is repaired. A field that is "not chosen" inherits the site's choice; "no" says that this object does not ask for it, which lets it differ from a site choice and never
 * removes a restriction that WordPress, a theme or another plugin set. The box shows what holds for the object after the site choice and what the robots tag would carry.
 *
 * The service asks the right on THAT object first (the WordPress right on the post or term and the content permission), so a box is only printed, and a form is only read, for a person who may
 * change that object. A save needs the nonce of the box and carries the revision of the eight fields the form was built from; a document that changed since is refused as stale. It is hooked
 * whatever the module switch says (an editor may prepare choices while the module is off); the box says so, and nothing is printed on any page until the module is on. A stored SEO document of a
 * newer, unknown or damaged version is shown as blocked and never rewritten. Nothing in a box is a script or a nested form.
 *
 * Layout (the original design: the Advanced view of the editor, in the language of the field rows and cards of the approved editor). The eight controls are three cards, each with a short sentence:
 * the restrictions (the four three state switches), the preview limits (the two numbers and the image size) and the expiry (one date and time), then a card that says what the robots tag of the
 * page carries with the site choices, and a badge for the module at the top. A post and a term print the very same fields: the term screen only wraps them in a table row. The box id, the nonce,
 * the revision field, the names and the ids of the fields, the hooks and the service calls are the ones the box always had. A request that does not carry the nonce of the box (a quick edit, the REST
 * save of the block editor, an import, an autosave, a revision) is never read, so it never changes a stored choice.
 */
final class TechnicalEditor {

	/**
	 * The names of the posted nonce, the posted fields and the posted revision.
	 */
	private const NONCE    = 'magneroseo_technical_nonce';
	private const FIELD    = 'magneroseo_technical_robots';
	private const REVISION = 'magneroseo_technical_revision';

	/**
	 * Creates the editor.
	 *
	 * @param ObjectSupport $support    Post type and taxonomy support list.
	 * @param Management    $management The service that reads and changes the directives of an object.
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly Management $management,
	) {
	}

	/**
	 * Hooks the box, the term rows and the save handlers.
	 */
	public function register(): void {
		( new Notices() )->register();

		add_action( 'add_meta_boxes', array( $this, 'add_post_box' ) );
		add_action( 'save_post', array( $this, 'save_post' ), 11, 2 );
		Hooks::on_action( 'init', array( $this, 'register_term_hooks' ), 111 );
	}

	/**
	 * Hooks the term rows and the save handler of every supported taxonomy.
	 */
	public function register_term_hooks(): void {
		foreach ( $this->support->taxonomies() as $taxonomy ) {
			add_action( $taxonomy . '_edit_form_fields', array( $this, 'render_term_fields' ), 20 );
			add_action( 'edited_' . $taxonomy, array( $this, 'save_term' ), 20 );
		}
	}

	/**
	 * Adds the box to a supported post type.
	 *
	 * @param mixed $post_type Post type slug passed by core.
	 */
	public function add_post_box( mixed $post_type ): void {
		// The box is always printed (the filter defaults to false and nothing in the plugin answers it): in the block editor the sidebar script takes it over in the browser while its own part is usable (see Admin/class-metabox.php).
		$replaced = apply_filters( 'magneroseo_editor_sidebar_replaces_boxes', false, $post_type );

		if ( true === $replaced ) {
			return;
		}

		if ( is_string( $post_type ) && $this->support->supports_post_type( $post_type ) ) {
			add_meta_box( 'magneroseo_technical', __( 'Magnero SEO: advanced robots directives', 'magnero-seo' ), array( $this, 'render_post_box' ), $post_type, 'normal', 'default' );
		}
	}

	/**
	 * Prints the box of a post.
	 *
	 * @param mixed $post The post being edited.
	 */
	public function render_post_box( mixed $post ): void {
		if ( $post instanceof WP_Post ) {
			wp_nonce_field( 'magneroseo_technical_post_' . $post->ID, self::NONCE );
			$this->render( 'post', (int) $post->ID, false );
		}
	}

	/**
	 * Prints the rows of a term.
	 *
	 * @param mixed $term The term being edited.
	 */
	public function render_term_fields( mixed $term ): void {
		if ( $term instanceof WP_Term ) {
			wp_nonce_field( 'magneroseo_technical_term_' . $term->term_id, self::NONCE );
			$this->render( 'term', (int) $term->term_id, true );
		}
	}

	/**
	 * Saves the posted directives of a post.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    The post being saved.
	 */
	public function save_post( mixed $post_id, mixed $post = null ): void {
		if ( ! is_int( $post_id ) || ! $post instanceof WP_Post || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( $this->support->supports_post_type( $post->post_type ) ) {
			$this->save( 'post', $post_id, 'magneroseo_technical_post_' . $post_id );
		}
	}

	/**
	 * Saves the posted directives of a term.
	 *
	 * @param mixed $term_id Term ID.
	 */
	public function save_term( mixed $term_id ): void {
		if ( is_int( $term_id ) ) {
			$this->save( 'term', $term_id, 'magneroseo_technical_term_' . $term_id );
		}
	}

	/**
	 * Reads the posted form of one object and hands it to the service; says why when it was refused. A request that does not carry the nonce of the box is not a save of the box and is left
	 * alone: nothing is read from it.
	 *
	 * @param string $type   "post" or "term".
	 * @param int    $id     The object.
	 * @param string $action The nonce action of the object.
	 */
	private function save( string $type, int $id, string $action ): void {
		$nonce = isset( $_POST[ self::NONCE ] ) && is_string( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';

		if ( '' === $nonce || false === wp_verify_nonce( $nonce, $action ) || ! isset( $_POST[ self::FIELD ] ) || ! is_array( $_POST[ self::FIELD ] ) ) {
			return;
		}

		$posted = map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_textarea_field' );

		if ( ! is_array( $posted ) ) {
			return;
		}

		$revision = isset( $_POST[ self::REVISION ] ) && is_string( $_POST[ self::REVISION ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::REVISION ] ) ) : '';
		$fields   = array();

		foreach ( MetaSchema::ROBOTS_FIELDS as $field ) {
			if ( array_key_exists( $field, $posted ) ) {
				$fields[ $field ] = in_array( $field, MetaSchema::BOOL_FIELDS, true ) ? self::tri( $posted[ $field ] ) : $posted[ $field ];
			}
		}

		$result = $this->management->update_object_robots( $type, $id, $fields, $revision, false );

		if ( $result->is_ok() ) {
			return;
		}

		if ( array() === $result->issues ) {
			Notices::add_technical_status( $result->code );

			return;
		}

		Notices::add_meta_issues( $result->issues, $fields );
	}

	/**
	 * Prints the controls of one object.
	 *
	 * @param string $type    "post" or "term".
	 * @param int    $id      The object.
	 * @param bool   $as_rows Whether the object is a term (the controls are wrapped in a table row) or a post.
	 */
	private function render( string $type, int $id, bool $as_rows ): void {
		$result = $this->management->object_robots( $type, $id );

		if ( Result::BLOCKED === $result->code ) {
			echo wp_kses( $this->wrap( $as_rows, esc_html__( 'Advanced robots directives', 'magnero-seo' ), '<div class="notice notice-error inline"><p>' . esc_html( TechnicalPanel::message( Result::BLOCKED ) ) . '</p></div>' ), Kses::admin() );

			return;
		}

		if ( ! $result->is_ok() ) {
			return;
		}

		$data    = $result->data;
		$fields  = (array) $data['fields'];
		$enabled = true === ( $data['module_enabled'] ?? false );
		$html    = '<input type="hidden" name="' . esc_attr( self::REVISION ) . '" value="' . esc_attr( $result->revision ) . '" />';

		// The state of the module, as a badge; while it is off the choices are kept and nothing is written on a page.
		$html .= '<p><strong>' . esc_html__( 'The technical module', 'magnero-seo' ) . '</strong> <span class="magneroseo-badge ' . ( $enabled ? 'is-success' : 'is-neutral' ) . '">' . esc_html( $enabled ? __( 'On', 'magnero-seo' ) : __( 'Off', 'magnero-seo' ) ) . '</span></p>';

		if ( ! $enabled ) {
			$html .= '<p class="magneroseo-note">' . esc_html__( 'The technical module is off, so nothing is written on the page yet. What you choose here is kept.', 'magnero-seo' ) . '</p>';
		}

		// Restrictions: the four switches, each not chosen (the site decides), yes or no.
		$html .= $this->card_open( __( 'Restrictions', 'magnero-seo' ), __( 'Each choice is not chosen, yes or no. "Not chosen" lets the site decide; "no" says that this page does not ask for it.', 'magnero-seo' ), 'restrictions' );

		foreach ( array(
			'robots_nosnippet'    => __( 'nosnippet: no text or video snippet', 'magnero-seo' ),
			'robots_noimageindex' => __( 'noimageindex: do not index images on the page', 'magnero-seo' ),
			'robots_notranslate'  => __( 'notranslate: do not offer a translation', 'magnero-seo' ),
			'robots_noarchive'    => __( 'noarchive: historical, Google does not use it', 'magnero-seo' ),
		) as $field => $label ) {
			$html .= $this->control(
				$field,
				$label,
				'<select id="' . esc_attr( 'magneroseo-technical-' . $field ) . '" name="' . esc_attr( self::FIELD . '[' . $field . ']' ) . '">'
					. $this->options(
						array(
							''  => __( 'Not chosen (the site decides)', 'magnero-seo' ),
							'1' => __( 'Yes, restrict', 'magnero-seo' ),
							'0' => __( 'No, do not ask for it', 'magnero-seo' ),
						),
						isset( $fields[ $field ] ) && is_bool( $fields[ $field ] ) ? ( $fields[ $field ] ? '1' : '0' ) : ''
					)
					. '</select>'
			);
		}

		$html .= '</div>';

		// Preview limits: the two numbers and the image size.
		$html .= $this->card_open( __( 'Preview limits', 'magnero-seo' ), __( 'How much of this page a search engine may show. Where another source sets a limit, the more restrictive one stays.', 'magnero-seo' ), 'limits' );

		foreach ( array(
			'robots_max_snippet'       => __( 'max-snippet: the most characters of a text snippet', 'magnero-seo' ),
			'robots_max_video_preview' => __( 'max-video-preview: the most seconds of a video preview', 'magnero-seo' ),
		) as $field => $label ) {
			$html .= $this->control(
				$field,
				$label,
				'<input type="text" inputmode="numeric" size="10" maxlength="8" id="' . esc_attr( 'magneroseo-technical-' . $field ) . '" name="' . esc_attr( self::FIELD . '[' . $field . ']' ) . '" value="' . esc_attr( isset( $fields[ $field ] ) && is_string( $fields[ $field ] ) ? $fields[ $field ] : '' ) . '" />',
				/* translators: %d: the largest number that is accepted. */
				sprintf( __( 'Empty: not chosen. -1: no limit. 0: none. A whole number up to %d is the limit.', 'magnero-seo' ), Directives::NUMBER_MAX )
			);
		}

		$html .= $this->control(
			'robots_max_image_preview',
			__( 'max-image-preview: the largest image preview', 'magnero-seo' ),
			'<select id="magneroseo-technical-robots_max_image_preview" name="' . esc_attr( self::FIELD . '[robots_max_image_preview]' ) . '">'
				. $this->options(
					array(
						'' => __( 'Not chosen (the site decides)', 'magnero-seo' ),
					) + array_combine( Directives::IMAGE_PREVIEWS, Directives::IMAGE_PREVIEWS ),
					isset( $fields['robots_max_image_preview'] ) && is_string( $fields['robots_max_image_preview'] ) ? $fields['robots_max_image_preview'] : ''
				)
				. '</select>'
		);

		$html .= '</div>';

		// Expiry: one moment with its zone, stored in UTC.
		$html .= $this->card_open( __( 'Expiry', 'magnero-seo' ), __( 'After this moment a search engine may stop showing the page. Leave it empty for no expiry.', 'magnero-seo' ), 'expiry' );
		$html .= $this->control(
			'robots_unavailable_after',
			__( 'unavailable_after: the moment the page stops being shown', 'magnero-seo' ),
			'<input type="text" size="28" maxlength="25" id="magneroseo-technical-robots_unavailable_after" name="' . esc_attr( self::FIELD . '[robots_unavailable_after]' ) . '" value="' . esc_attr( isset( $fields['robots_unavailable_after'] ) && is_string( $fields['robots_unavailable_after'] ) ? $fields['robots_unavailable_after'] : '' ) . '" />',
			__( 'Empty: not chosen. A date and time with its zone, such as 2026-12-31T23:59:59Z or 2026-12-31T23:59:59+02:00. Stored in UTC.', 'magnero-seo' )
		);
		$html .= '</div>';

		// What the robots tag of this page carries with the site choices (made by the service; nothing is guessed here).
		$tag = (array) ( $data['tag'] ?? array() );

		$html .= $this->card_open( __( 'Robots tag of this page', 'magnero-seo' ), '', 'tag' );
		$html .= '<p>' . esc_html(
			array() === $tag
				? __( 'With the site choices, this page adds no advanced directive to its robots tag.', 'magnero-seo' )
				/* translators: %s: the directives, separated by commas. */
				: sprintf( __( 'With the site choices, this page adds to its robots tag: %s.', 'magnero-seo' ), implode( ', ', array_map( 'strval', $tag ) ) )
		) . '</p></div>';

		echo wp_kses( $this->wrap( $as_rows, esc_html__( 'Advanced robots directives', 'magnero-seo' ), $html ), Kses::admin() );
	}

	/**
	 * Opens a card of the box: its title and, in the question mark next to it, its sentence. The caller closes it with a closing div.
	 *
	 * @param string $title The title.
	 * @param string $text  The sentence of the question mark, plain; empty for none.
	 * @param string $key   The fixed name of the card, for the id of its sentence.
	 */
	private function card_open( string $title, string $text, string $key ): string {
		return '<div class="magneroseo-card"><header><h4>' . esc_html( $title ) . Ui::tip_html( $text, $title, 'magneroseo-technical-box-' . $key . '-about' ) . '</h4></header>';
	}

	/**
	 * One labelled control with its help: the same field row for a post and for a term.
	 *
	 * @param string $field   The field (for the label).
	 * @param string $label   The label.
	 * @param string $control The control, already escaped.
	 * @param string $help    The help text, plain.
	 */
	private function control( string $field, string $label, string $control, string $help = '' ): string {
		return '<div class="magneroseo-field"><label for="' . esc_attr( 'magneroseo-technical-' . $field ) . '">' . esc_html( $label ) . '</label>' . $control . ( '' === $help ? '' : '<p class="magneroseo-field-hint">' . esc_html( $help ) . '</p>' ) . '</div>';
	}

	/**
	 * The title and the controls as the screen needs them: a table row for a term, a plain block for a post.
	 *
	 * @param bool   $as_rows Whether the object is a term.
	 * @param string $title   The title, already escaped.
	 * @param string $inside  The controls, already escaped.
	 */
	private function wrap( bool $as_rows, string $title, string $inside ): string {
		return $as_rows
			? '<tr class="form-field"><th scope="row">' . $title . '</th><td><div class="magneroseo-admin magneroseo-embedded magneroseo-technical-box">' . $inside . '</div></td></tr>'
			: '<div class="magneroseo-admin magneroseo-embedded magneroseo-technical-box">' . $inside . '</div>';
	}

	/**
	 * The options of a list, escaped, with one selected.
	 *
	 * @param array<int|string, string> $options  The words and what they say.
	 * @param string                    $selected The word that is chosen.
	 */
	private function options( array $options, string $selected ): string {
		$list = '';

		foreach ( $options as $value => $text ) {
			$list .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}

		return $list;
	}

	/**
	 * A three state select: "" is not chosen (null), "1" true and "0" false; anything else is passed on as it is (and refused).
	 *
	 * @param mixed $value The posted value.
	 */
	private static function tri( mixed $value ): mixed {
		return match ( $value ) {
			'' => null,
			'1' => true,
			'0' => false,
			default => $value,
		};
	}
}
