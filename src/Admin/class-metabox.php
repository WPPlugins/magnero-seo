<?php
/**
 * SEO fields of the post editor and the term edit screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\CustomFields\Variables;
use MagneroSEO\Domain\Editor\Token;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\VersionDecision;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Provider;
use MagneroSEO\Infrastructure\WordPress\Hooks;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use WP_Post;
use WP_Screen;
use WP_Term;

/**
 * The SEO fields on the post editor (a regular metabox, so it works in the classic and the block editor)
 * and on the term screens, the edit one and the add one.
 *
 * Saving needs the form's nonce *and* edit access to that very object. The nonce only proves the request
 * came from our form; the capability decides, when the save starts and once more right before the write. A save without our nonce (quick edit, REST, import) changes nothing. A term that is
 * being added is saved once WordPress has made it (it then has an ID to check the right against), with the same checks and its own initial-write rule (below); a refusal is told in a notice and the term stays. The form accepts the
 * fields it has (MetaFields::fields()) and no others: the advanced robots directives and the schema choices are not fields of this form, so a submission that carries one is refused
 * whole whoever posts it (they have their own boxes, nonces and the content permission).
 *
 * What the form was printed from. The form posts every field it shows, not only the ones that were changed, so a form that was opened before somebody else changed the document would write
 * its old values over the new ones if it were applied to the document as it is when the save happens. The edit forms (the post box and the term edit screen) therefore carry one more
 * field outside the posted array, the basis (POST_BASIS, TERM_BASIS): an HMAC of the exact stored row the fields on the screen were read from (its state, its row number and its exact
 * text, Token), keyed by a secret of the site and by the object, the signed-in person and the site, and made from the SAME read of the database that gave the fields (MetaRepository::fresh(),
 * never the cached meta read), so the screen and its proof can not be of two moments. A save reads the row again, and writes only while that row is still the one the basis names: the
 * basis is checked against the row of that read, and the write itself is the conditional write of MetaRepository::patch_from() on those same bytes. A basis that is missing, is not shaped like
 * one, or is not the basis of the row as it is stored now (another save, another writer, a row removed and added again, another object, person or site) refuses the whole submission with a notice and writes nothing;
 * a fresh basis is never made from the row as it is found after the form was posted, and a refused write is never read again and applied to what is there now. What the form posted is judged
 * against the document as it is stored: a submission that would change nothing of it is no write and no notice, whoever posted it and whatever its basis (so a form that is saved a second time in the
 * same request by another plugin's save_post, or a form that set nothing, is not told off).
 *
 * A term that is being added has no stored document and so no basis: its fields are written by an explicit initial-write rule instead (save_new_term()): only as the first row of the new term, never
 * merged into or written over a row that another hook of the term's creation has stored meanwhile.
 *
 * The box and the term fields carry the stylesheet and the script of the shared interface (AdminAssets::enqueue_embedded()), only on the screens of a supported
 * post type or taxonomy: tabs, a preview made from the real page and the saved templates, the card of a shared page, the media library for the image fields. The
 * ids of the boxes, the names of the nonces and the save handlers are the ones they always were.
 */
final class Metabox {

	private const POST_NONCE = 'magneroseo_post_nonce';

	private const TERM_NONCE = 'magneroseo_term_nonce';

	private const TERM_ADD_NONCE = 'magneroseo_term_add_nonce';

	/**
	 * Name of the field of the post box that carries the basis the form was printed from (outside the posted magneroseo array).
	 */
	public const POST_BASIS = 'magneroseo_post_basis';

	/**
	 * Name of the field of the term edit screen that carries the basis the form was printed from (outside the posted magneroseo array).
	 */
	public const TERM_BASIS = 'magneroseo_term_basis';

	private const NOTICE_NO_BASIS = 'This form carries no valid record of the SEO fields it was opened with, so none of its SEO fields were saved. Reload the page and make your change again.';

	private const NOTICE_STALE = 'The SEO fields changed after this form was opened, so none of its SEO fields were saved. Reload the page to see the current values and make your change again.';

	private const NOTICE_TERM_HAS_DATA = 'Other code stored SEO fields for this term while it was being created, so the fields of this form were not saved. Open the term to change them.';

	private const NOTICE_BLOCKED = 'The stored SEO data is of a kind this form does not write, so nothing was saved.';

	private const NOTICE_UNREADABLE = 'The stored SEO data could not be read just now, so nothing was saved.';

	private const NOTICE_FAILED = 'The SEO data could not be saved.';

	/**
	 * The settings, read only for the preview (the templates and the separator); made when first needed.
	 *
	 * @var SettingsRepository|null
	 */
	private ?SettingsRepository $repository = null;

	/**
	 * Creates the metabox.
	 *
	 * @param ObjectSupport  $support   Post type and taxonomy support list.
	 * @param Access         $access    Capability checks.
	 * @param MetaRepository $post_meta Post meta repository.
	 * @param MetaRepository $term_meta Term meta repository.
	 * @param Provider|null  $custom    The reader of the mapped ACF fields, used for the preview of the post being edited; none when null (the preview then carries no field value).
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly Access $access,
		private readonly MetaRepository $post_meta,
		private readonly MetaRepository $term_meta,
		private readonly ?Provider $custom = null,
	) {
	}

	/**
	 * Hooks the metabox, the term fields, the styles and script of the box and the save handlers.
	 */
	public function register(): void {
		( new Notices() )->register();

		add_action( 'add_meta_boxes', array( $this, 'add_post_box' ) );
		add_action( 'save_post', array( $this, 'save_post' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		Hooks::on_action( 'init', array( $this, 'register_term_hooks' ), 110 );
	}

	/**
	 * Hooks the term form fields (edit and add) and the save handlers of every supported taxonomy.
	 */
	public function register_term_hooks(): void {
		foreach ( $this->support->taxonomies() as $taxonomy ) {
			add_action( $taxonomy . '_edit_form_fields', array( $this, 'render_term_fields' ), 10, 2 );
			add_action( $taxonomy . '_add_form_fields', array( $this, 'render_new_term_fields' ) );
			add_action( 'edited_' . $taxonomy, array( $this, 'save_term' ) );
			add_action( 'created_' . $taxonomy, array( $this, 'save_new_term' ) );
		}
	}

	/**
	 * Loads the stylesheets and the script of the shared interface on the screens that print the SEO fields: the edit screen of a post of a supported type and the
	 * screens of a supported taxonomy. Nothing is loaded anywhere else. The media library is loaded for somebody who may upload, for the two image fields.
	 *
	 * @param mixed $hook Hook suffix of the admin page that is loading.
	 */
	public function enqueue( mixed $hook ): void {
		unset( $hook );

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen instanceof WP_Screen ) {
			return;
		}

		$on_post = 'post' === $screen->base && $this->support->supports_post_type( (string) $screen->post_type );
		$on_term = in_array( $screen->base, array( 'term', 'edit-tags' ), true ) && '' !== (string) $screen->taxonomy && in_array( (string) $screen->taxonomy, $this->support->taxonomies(), true );

		if ( ! $on_post && ! $on_term ) {
			return;
		}

		if ( current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}

		// Another box of the same screen may have loaded them already (its inline data would then be printed twice).
		if ( wp_script_is( AdminAssets::SCRIPT_UI, 'enqueued' ) ) {
			return;
		}

		( new AdminAssets( dirname( __DIR__, 2 ) . '/magnero-seo.php', defined( 'MAGNERO_SEO_VERSION' ) ? (string) MAGNERO_SEO_VERSION : '0' ) )->enqueue_embedded();
	}

	/**
	 * The settings repository for the preview.
	 */
	private function settings(): SettingsRepository {
		$this->repository ??= new SettingsRepository();

		return $this->repository;
	}

	/**
	 * Adds the SEO metabox to a supported post type.
	 *
	 * @param mixed $post_type Post type slug passed by core.
	 */
	public function add_post_box( mixed $post_type ): void {
		/**
		 * Whether the server leaves the classic boxes out of a post type. It does not by default: the boxes are always printed, so the SEO surface never depends on a script.
		 * The sidebar of the block editor no longer answers this filter; its script takes a box over in the browser (hides it, disables its controls and strips its nonce) only while
		 * its own part is usable, and a box it once held is shown read-only until the page is reloaded (see EditorAssets). The filter stays, with the default false, for code that must
		 * keep the SEO fields box, the structured data box and the advanced robots directives box out of a type; all three ask the same question.
		 *
		 * @param bool   $replaces  Whether the box is left out of the type; false unless other code answers true.
		 * @param string $post_type The post type slug the box would be added to.
		 */
		$replaced = apply_filters( 'magneroseo_editor_sidebar_replaces_boxes', false, $post_type );

		if ( true === $replaced ) {
			return;
		}

		if ( is_string( $post_type ) && $this->support->supports_post_type( $post_type ) ) {
			add_meta_box( 'magneroseo_meta', 'Magnero SEO', array( $this, 'render_post_box' ), $post_type, 'normal', 'default' );
		}
	}

	/**
	 * Prints the metabox fields of a post.
	 *
	 * @param mixed $post The post being edited.
	 */
	public function render_post_box( mixed $post ): void {
		if ( ! $post instanceof WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		// One read of the row gives the fields that are shown and the basis that goes with them.
		$shown = $this->shown( $this->post_meta, 'post', $post->ID );

		wp_nonce_field( 'magneroseo_save_post_meta_' . $post->ID, self::POST_NONCE );
		$this->print_basis( self::POST_BASIS, $shown['token'] );
		MetaFields::render( $shown['document'], false, $this->post_context( $post ) );
	}

	/**
	 * Prints the SEO fields on the term edit screen: one row that spans the table, holding the same tabs as the post box.
	 *
	 * @param mixed $term     The term being edited.
	 * @param mixed $taxonomy The taxonomy of the term (WordPress passes it as the second argument).
	 */
	public function render_term_fields( mixed $term, mixed $taxonomy = '' ): void {
		if ( ! $term instanceof WP_Term || ! current_user_can( 'edit_term', $term->term_id ) ) {
			return;
		}

		// One read of the row gives the fields that are shown and the basis that goes with them.
		$shown = $this->shown( $this->term_meta, 'term', $term->term_id );

		wp_nonce_field( 'magneroseo_save_term_meta_' . $term->term_id, self::TERM_NONCE );
		echo '<tr class="form-field"><td colspan="2"><h2>Magnero SEO</h2>';
		$this->print_basis( self::TERM_BASIS, $shown['token'] );
		MetaFields::render( $shown['document'], true, $this->term_context( $term, is_string( $taxonomy ) && '' !== $taxonomy ? $taxonomy : (string) $term->taxonomy ) );
		echo '</td></tr>';
	}

	/**
	 * Prints the SEO fields on the screen that adds a term. The preview follows the name that is typed there; the fields are saved once the term exists, with the same
	 * checks of the nonce, the right and the fields as on the edit screen, but with no basis (there is no stored document of a term that did not exist), by the initial-write rule of save_new_term().
	 *
	 * @param mixed $taxonomy The taxonomy a term is being added to.
	 */
	public function render_new_term_fields( mixed $taxonomy ): void {
		if ( ! is_string( $taxonomy ) || '' === $taxonomy || ! in_array( $taxonomy, $this->support->taxonomies(), true ) ) {
			return;
		}

		$taxonomy_object = get_taxonomy( $taxonomy );

		if ( ! is_object( $taxonomy_object ) || ! isset( $taxonomy_object->cap->edit_terms ) || ! current_user_can( (string) $taxonomy_object->cap->edit_terms ) ) {
			return;
		}

		wp_nonce_field( 'magneroseo_add_term_meta', self::TERM_ADD_NONCE );
		echo '<div class="form-field"><h2>Magnero SEO</h2>';
		MetaFields::render( array(), true, $this->term_context( null, $taxonomy ) );
		echo '</div>';
	}

	/**
	 * The document a form shows and the basis it is printed with, from ONE read of the row of the database (MetaRepository::fresh(), never the cached meta read), so the fields on the screen and
	 * the proof that goes with them can not be of two moments: a cached document older than the row the basis is made from would let a person save over a document they never saw. A row that is
	 * never written (a document of a newer or unknown version, a damaged one, several rows, a read that proved nothing) is shown as it always was, from the cached read, and has no basis: a form
	 * posted from it is refused (see store()).
	 *
	 * @param MetaRepository $repository Repository of the object type.
	 * @param string         $type       Object type: post or term.
	 * @param int            $id         Post or term ID.
	 * @return array{document: array<string, string|bool>, token: string|null}
	 */
	private function shown( MetaRepository $repository, string $type, int $id ): array {
		$basis = $repository->fresh( $id );

		if ( MetaRepository::FRESH_ROW !== $basis['state'] && MetaRepository::FRESH_ABSENT !== $basis['state'] ) {
			return array(
				'document' => $repository->get( $id ),
				'token'    => null,
			);
		}

		return array(
			'document' => $basis['document'],
			'token'    => $this->token( $type, $id, $basis ),
		);
	}

	/**
	 * Prints the field that carries the basis of a form (nothing for a document that has none).
	 *
	 * @param string      $field Name of the posted field.
	 * @param string|null $token The basis, null for none.
	 */
	private function print_basis( string $field, ?string $token ): void {
		if ( null !== $token ) {
			MetaFields::print_basis( $field, $token );
		}
	}

	/**
	 * The basis of the row that MetaRepository::fresh() read: the HMAC of its state, its row number and its exact text (Token), keyed by a secret that is made for this object, this signed-in
	 * person and this site, so a basis of another post or term, another person or another site (a blog of a network) is never the basis of this one. It never carries the stored text.
	 *
	 * @param string               $type  Object type: post or term.
	 * @param int                  $id    Post or term ID.
	 * @param array<string, mixed> $basis What MetaRepository::fresh() answered (a row or no row).
	 */
	private function token( string $type, int $id, array $basis ): string {
		$state = is_string( $basis['state'] ?? null ) ? $basis['state'] : '';
		$row   = is_int( $basis['meta_id'] ?? null ) ? $basis['meta_id'] : 0;
		$raw   = is_string( $basis['raw'] ?? null ) ? $basis['raw'] : null;
		$site  = get_option( 'siteurl' );

		$key = hash_hmac(
			'sha256',
			implode( "\0", array( 'magneroseo-classic-form', $type, (string) $id, (string) get_current_user_id(), (string) get_current_blog_id(), is_string( $site ) ? $site : '' ) ),
			wp_salt( 'nonce' )
		);

		return Token::of( $id, $state, $row, $raw, $key );
	}

	/**
	 * What the preview of a post is made from: the real values of the post (made by the builder the head output uses, so a title, an excerpt or an author name is what
	 * the page really has), the templates that apply when its own fields are empty (its type's, then the site's) and the field of the editor that holds its title.
	 *
	 * @param WP_Post $post The post being edited.
	 * @return array<string, mixed>
	 */
	private function post_context( WP_Post $post ): array {
		$settings = $this->settings()->get();
		$site     = Text::from_html( (string) get_bloginfo( 'name' ) );
		$context  = ObjectContexts::singular(
			$post,
			$settings,
			array(
				'site_title'  => $site,
				'locale'      => get_locale(),
				'site_public' => (bool) get_option( 'blog_public' ),
			),
			1,
			'',
			null,
			false,
			false,
			$this->custom
		);

		$values = array(
			'title'      => $context->title,
			'site_title' => $context->site_title,
			'page'       => $context->page_text,
			'excerpt'    => $context->is_restricted() ? '' : $context->excerpt,
			'term'       => '',
			'author'     => $context->is_restricted() ? '' : $context->author,
		);

		// The plain text of the mapped fields of this page (a public page only, through the reader): the variables of the mappings, and no other key.
		if ( ! $context->is_restricted() ) {
			foreach ( Variables::only_names( array_keys( $context->custom ) ) as $name ) {
				$values[ $name ] = $context->custom[ $name ];
			}
		}

		return array(
			'preview'               => array(
				'values' => $values,
				'url'    => (string) $context->url,
				'sample' => $context->title,
			),
			'title_fallbacks'       => array( $settings->post_type_template( $post->post_type, 'title' ), $settings->title_template() ),
			'description_fallbacks' => array( $settings->post_type_template( $post->post_type, 'description' ), $settings->description_template() ),
			'separator'             => $settings->separator(),
			'title_source'          => 'title',
			'site'                  => $site,
			'variables'             => $settings->acf_tokens( $post->post_type ),
		);
	}

	/**
	 * What the preview of a term is made from: its real values (or only the site's when the term is being added, and then the name that is typed), the templates that
	 * apply when its own fields are empty (its taxonomy's, then the site's) and the field of the screen that holds its name.
	 *
	 * @param WP_Term|null $term     The term being edited, null on the screen that adds one.
	 * @param string       $taxonomy The taxonomy.
	 * @return array<string, mixed>
	 */
	private function term_context( ?WP_Term $term, string $taxonomy ): array {
		$settings = $this->settings()->get();
		$site     = Text::from_html( (string) get_bloginfo( 'name' ) );
		$preview  = array(
			'values' => array(
				'title'      => '',
				'site_title' => $site,
				'page'       => '',
				'excerpt'    => '',
				'term'       => '',
				'author'     => '',
			),
			'url'    => '',
			'sample' => '',
		);

		if ( null !== $term ) {
			$link    = get_term_link( $term );
			$context = ObjectContexts::term(
				$term,
				array(
					'site_title'  => $site,
					'locale'      => get_locale(),
					'site_public' => (bool) get_option( 'blog_public' ),
				),
				1,
				'',
				is_string( $link ) ? $link : null
			);
			$preview = array(
				'values' => array(
					'title'      => $context->title,
					'site_title' => $context->site_title,
					'page'       => $context->page_text,
					'excerpt'    => $context->excerpt,
					'term'       => $context->term,
					'author'     => '',
				),
				'url'    => (string) $context->url,
				'sample' => $context->title,
			);
		}

		return array(
			'preview'               => $preview,
			'title_fallbacks'       => array( $settings->taxonomy_template( $taxonomy, 'title' ), $settings->title_template() ),
			'description_fallbacks' => array( $settings->taxonomy_template( $taxonomy, 'description' ), $settings->description_template() ),
			'separator'             => $settings->separator(),
			'title_source'          => null === $term ? 'tag-name' : 'name',
			'site'                  => $site,
		);
	}

	/**
	 * Saves the posted SEO fields of a post.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    The post being saved.
	 */
	public function save_post( mixed $post_id, mixed $post ): void {
		if ( ! is_int( $post_id ) || ! $post instanceof WP_Post ) {
			return;
		}

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( ! $this->support->supports_post_type( $post->post_type ) ) {
			return;
		}

		$posted = $this->posted_input( self::POST_NONCE, 'magneroseo_save_post_meta_' . $post_id, self::POST_BASIS );

		if ( null === $posted || ! $this->access->user_can_edit_post( get_current_user_id(), $post_id ) ) {
			return;
		}

		$this->store( $this->post_meta, 'post', $post_id, $posted );
	}

	/**
	 * Saves the posted SEO fields of a term.
	 *
	 * @param mixed $term_id Term ID.
	 */
	public function save_term( mixed $term_id ): void {
		if ( ! is_int( $term_id ) ) {
			return;
		}

		$posted = $this->posted_input( self::TERM_NONCE, 'magneroseo_save_term_meta_' . $term_id, self::TERM_BASIS );

		if ( null === $posted || ! $this->access->user_can_edit_term( get_current_user_id(), $term_id ) ) {
			return;
		}

		$this->store( $this->term_meta, 'term', $term_id, $posted );
	}

	/**
	 * Saves the posted SEO fields of a term that was just added. The term exists now, so the same two checks apply as on the edit screen: the nonce of the add form
	 * (it names no term, because there was none) and the right to edit that very term. A form that posted no fields, or an add that carried no nonce of ours (the quick
	 * add of another plugin, an import, the REST API), changes nothing.
	 *
	 * The form of a term that did not exist was printed from no stored document, so it has no basis to compare, and the initial write has a rule of its own instead: the fields are written
	 * only as the FIRST row of the new term (MetaRepository::patch_from() on a basis of "no row", which is a conditional insert that a competing one can not slip past). A row that is
	 * already there was stored by other code that hooked the creation of the term; it is that code's, so it is never merged into or written over by the fields of the form, and the person is
	 * told. A form that set nothing writes nothing and tells nothing, whatever is stored.
	 *
	 * @param mixed $term_id Term ID.
	 */
	public function save_new_term( mixed $term_id ): void {
		if ( ! is_int( $term_id ) ) {
			return;
		}

		$posted = $this->posted_input( self::TERM_ADD_NONCE, 'magneroseo_add_term_meta' );

		if ( null === $posted || ! $this->access->user_can_edit_term( get_current_user_id(), $term_id ) ) {
			return;
		}

		$patch = $this->submitted( $posted['fields'] );

		if ( null === $patch ) {
			return;
		}

		$basis = $this->writable( $this->term_meta, $term_id );

		if ( null === $basis ) {
			return;
		}

		// A form that set nothing changes nothing.
		if ( array() === MetaSchema::merge( array(), $patch ) ) {
			return;
		}

		if ( MetaRepository::FRESH_ABSENT !== $basis['state'] ) {
			Notices::add( array( self::NOTICE_TERM_HAS_DATA ) );

			return;
		}

		// The right is asked again right before the write: what was true when the form was posted is not what the write rests on.
		if ( ! $this->may_edit( 'term', $term_id ) ) {
			return;
		}

		$written = $this->term_meta->patch_from( $term_id, $basis, $patch );

		$this->tell( $written['status'], self::NOTICE_TERM_HAS_DATA );
	}

	/**
	 * Applies the posted fields as a partial patch: fields missing from the form stay as they are, an empty field is unset. Invalid input rejects the whole submission and says why.
	 *
	 * The patch is applied to the row as ONE fresh read of the database gives it, and only while the basis that came with the form is the basis of that very row (see the class comment): the write is
	 * MetaRepository::patch_from() on that read, never patch() (which would read again and apply the form's old values to a document that is no longer the one the form showed). A submission that
	 * changes nothing of the document as it is stored is neither written nor refused, whatever its basis.
	 *
	 * @param MetaRepository                      $repository Repository of the object type.
	 * @param string                              $type       Object type: post or term.
	 * @param int                                 $id         Post or term ID.
	 * @param array{fields: mixed, basis: string} $posted     The posted magneroseo array and the posted basis (an empty text when none was posted).
	 */
	private function store( MetaRepository $repository, string $type, int $id, array $posted ): void {
		// The templates of a post may use the variables of the ACF mappings registered for ITS post type; a term takes none.
		$post_type = 'post' === $type ? get_post_type( $id ) : false;
		$patch     = $this->submitted( $posted['fields'], is_string( $post_type ) ? $this->settings()->get()->acf_tokens( $post_type ) : array() );

		if ( null === $patch ) {
			return;
		}

		$basis = $this->writable( $repository, $id );

		if ( null === $basis ) {
			return;
		}

		// What would change nothing is no write and no refusal: nobody's document is at risk from it.
		if ( MetaSchema::merge( $basis['document'], $patch ) === $basis['document'] ) {
			return;
		}

		if ( ! Token::well_formed( $posted['basis'] ) ) {
			Notices::add( array( self::NOTICE_NO_BASIS ) );

			return;
		}

		if ( ! Token::matches( $this->token( $type, $id, $basis ), $posted['basis'] ) ) {
			Notices::add( array( self::NOTICE_STALE ) );

			return;
		}

		// The right is asked again right before the write: what was true when the form was posted is not what the write rests on.
		if ( ! $this->may_edit( $type, $id ) ) {
			return;
		}

		$written = $repository->patch_from( $id, $basis, $patch );

		$this->tell( $written['status'], self::NOTICE_STALE );
	}

	/**
	 * Whether the signed-in person may edit the object now (WordPress's own right on that very post or term). It is asked when the save starts and once more right before the conditional write, which
	 * is the last thing between the right and the row: a person who lost the right in between (the read of the row, the check of the basis) writes nothing. The answer is not atomic with the statement that
	 * follows it, and no repository method takes the right with the write; what the conditional write itself guarantees is the row, not the person.
	 *
	 * @param string $type Object type: post or term.
	 * @param int    $id   Post or term ID.
	 */
	private function may_edit( string $type, int $id ): bool {
		return 'term' === $type
			? $this->access->user_can_edit_term( get_current_user_id(), $id )
			: $this->access->user_can_edit_post( get_current_user_id(), $id );
	}

	/**
	 * The patch of a posted magneroseo array, validated and normalised, or null when nothing is to be written: nothing usable was posted (no notice), or the submission was refused whole (with
	 * a notice). The form has the fields of MetaFields::fields() and no others: a field of the document that this form does not show (the advanced robots directives and the schema choices have forms
	 * and rights of their own) is not a field of this submission, whoever posts it, and a submission that carries one is refused whole, as an invalid one is. No posted name is put into the notice.
	 *
	 * @param mixed    $fields    Raw posted magneroseo array.
	 * @param string[] $variables The variable names of the ACF mappings that the templates of the object may use (those registered for the type of the post; none for a term).
	 * @return array<string, string|bool|null>|null
	 */
	private function submitted( mixed $fields, array $variables = array() ): ?array {
		$patch = MetaFields::patch_from_post( $fields );

		if ( null === $patch ) {
			return null;
		}

		if ( array() !== array_diff( array_map( 'strval', array_keys( $patch ) ), MetaFields::fields() ) ) {
			Notices::add( array( 'The submission has fields that this form does not have, so nothing was saved.' ) );

			return null;
		}

		$issues = MetaSchema::validate( $patch, $variables );

		if ( array() !== $issues ) {
			// The same patch and the same variable names the validation just used; a recognized issue is kept as a descriptor and gets the language of the person when it is shown.
			Notices::add_meta_issues( $issues, $patch, $variables );

			return null;
		}

		return MetaSchema::normalize_patch( $patch );
	}

	/**
	 * The row of an object as ONE read of the database gives it, when a form save may go on with it; otherwise the person is told and the answer is null. A stored document of a newer, unknown or
	 * damaged version is never rewritten by a form save, and a read that proved nothing is never taken for "no row".
	 *
	 * @param MetaRepository $repository Repository of the object type.
	 * @param int            $id         Post or term ID.
	 * @return array{state: string, blocker: VersionDecision|null, meta_id: int, raw: string|null, document: array<string, string|bool>}|null
	 */
	private function writable( MetaRepository $repository, int $id ): ?array {
		$basis = $repository->fresh( $id );

		if ( MetaRepository::FRESH_BLOCKED === $basis['state'] ) {
			// The canonical English sentence of the domain is what is kept for the next page; Notices::render() gives it the language of the person at the moment it is shown.
			$message = null === $basis['blocker'] ? '' : $basis['blocker']->message();

			Notices::add( array( '' === $message ? self::NOTICE_BLOCKED : $message ) );

			return null;
		}

		if ( MetaRepository::FRESH_UNAVAILABLE === $basis['state'] ) {
			Notices::add( array( self::NOTICE_UNREADABLE ) );

			return null;
		}

		return $basis;
	}

	/**
	 * Tells the person why a write that was tried did not happen; says nothing for one that was written or changed nothing.
	 *
	 * @param string $status The status MetaRepository::patch_from() answered (one of its WRITE_ constants).
	 * @param string $stale  What to say when the row was not the one the write was based on.
	 */
	private function tell( string $status, string $stale ): void {
		$message = match ( $status ) {
			MetaRepository::WRITE_WRITTEN, MetaRepository::WRITE_UNCHANGED => '',
			MetaRepository::WRITE_STALE => $stale,
			MetaRepository::WRITE_BLOCKED => self::NOTICE_BLOCKED,
			default => self::NOTICE_FAILED,
		};

		if ( '' !== $message ) {
			Notices::add( array( $message ) );
		}
	}

	/**
	 * The unslashed magneroseo[...] form input and the posted basis, or null when the request carries no valid nonce for $action or
	 * posted no fields. The nonce is read, unslashed and sanitized once, and verified here before any other
	 * form data is touched; capability checks stay with the callers.
	 *
	 * @param string $nonce_field Name of the posted nonce field.
	 * @param string $action      Nonce action.
	 * @param string $basis_field Name of the posted basis field, empty for a form that has none (the form that adds a term).
	 * @return array{fields: mixed, basis: string}|null
	 */
	private function posted_input( string $nonce_field, string $action, string $basis_field = '' ): ?array {
		$nonce = isset( $_POST[ $nonce_field ] ) && is_string( $_POST[ $nonce_field ] )
			? sanitize_text_field( wp_unslash( $_POST[ $nonce_field ] ) )
			: '';

		if ( '' === $nonce || wp_verify_nonce( $nonce, $action ) === false ) {
			return null;
		}

		if ( ! isset( $_POST[ MetaFields::INPUT ] ) ) {
			return null;
		}

		$basis = '' !== $basis_field && isset( $_POST[ $basis_field ] ) && is_string( $_POST[ $basis_field ] )
			? sanitize_text_field( wp_unslash( $_POST[ $basis_field ] ) )
			: '';

		// Tags are stripped while percent-encoding (e.g. canonical/image URLs) and line breaks stay intact; MetaSchema::validate() rejects any invalid submission.
		$fields = is_array( $_POST[ MetaFields::INPUT ] ) ? map_deep( wp_unslash( $_POST[ MetaFields::INPUT ] ), 'wp_strip_all_tags' ) : array();

		return array(
			'fields' => $fields,
			'basis'  => $basis,
		);
	}
}
