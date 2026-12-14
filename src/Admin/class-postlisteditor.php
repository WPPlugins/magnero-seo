<?php
/**
 * The SEO editor of the post list: the SEO fields of the posts picked in a post list, for a person who may edit those posts, without the Tools & data screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Analysis\PanelKit;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Portability\Services;
use Throwable;
use WP_Post_Type;

/**
 * A screen of its own, outside the Magnero SEO menu, that the row action and the native bulk action of a post list open for a person who is not an administrator (an administrator keeps
 * the bulk editor of the Tools & data screen, which stays for administrators only). It holds nothing but the SEO fields of the posts that were picked and the person's own operations of
 * them: no list of the whole site, no "set one field on every object", no import, export, CSV, settings file or revision screen, and no link to any of them.
 *
 * It has no write path of its own. Its form posts the edits typed into the same list table (SeoBulkListTable) to Services::bulk_preview_edits(), the one preview of the portability family;
 * the confirmation names the digest and the revision of that very preview (Services::confirm()), and the run is journalled, checked against the stored value the person saw, and taken back
 * field by field (Services::rollback()) exactly as from the Tools & data screen. What it keeps on every request:
 *
 *  - The page is registered with the core right "read" (an editor of a custom post type of its own may lack "edit_posts") and is hidden from every menu; nothing is hooked on a multisite
 *    network. It asks no right of the site as a whole: not "manage_options", and nothing here is a way into the Tools & data screen.
 *  - Every view and every form target asks the facade first whether the person may run a bulk edit at all (Services::can(): the WordPress right to edit posts, or the own right to edit posts of a
 *    supported post type), and the view and the
 *    preview of a selection ask, besides, the right of the post type to edit its posts (its own capability: a custom post type with capabilities of its own is judged by them).
 *  - The picked IDs are read whole or not at all (PortabilityPanel::parse_selection(): one to Capacity::BULK_PAGE_MAX different whole numbers). On a GET the selection is read from the raw query
 *    string of the request (PortabilityPanel::selection_request(), the same fail-closed rule as the bulk editor: a repeated, array-form, encoded or missing selection is present and invalid, never
 *    the whole list); a selection that cannot be read whole shows nothing and previews nothing, and there is no whole-list view here at all. The selection survives the filter in a hidden field. The rows are the facade's (Services::bulk_selection(): only a post of that very post type that the person may edit is a row). A preview is refused
 *    whole when an edited ID is not one of the picked IDs, is not a post of that post type, or is one the person may not edit now; the facade then asks the right on every post again.
 *  - An operation is shown, confirmed, resumed, cancelled, taken back or released here only when it is the person's OWN bulk edit of listed objects (kind "bulk", scope "edits", "mine" in
 *    the projection of the facade, which also leaves out every object the person may not see); any other operation is "not found" on this screen. The facade asks the owner rule and the
 *    right on every object again at every one of those calls.
 */
final class PostListEditor {

	/**
	 * The slug of the screen.
	 */
	public const SLUG = 'magneroseo-post-seo';

	/**
	 * The views of the screen; the first is the default.
	 */
	private const VIEWS = array( 'operations', 'edit', 'operation' );

	/**
	 * The actions of the forms, and the method that handles each one.
	 */
	private const ACTIONS = array(
		'magneroseo_pl_preview'  => 'handle_preview',
		'magneroseo_pl_confirm'  => 'handle_confirm',
		'magneroseo_pl_resume'   => 'handle_resume',
		'magneroseo_pl_cancel'   => 'handle_cancel',
		'magneroseo_pl_rollback' => 'handle_rollback',
		'magneroseo_pl_release'  => 'handle_release',
	);

	/**
	 * The notice codes that are statuses of the facade.
	 */
	private const STATUSES = array( 'ok', 'partial', 'refused', 'failed', 'continue' );

	/**
	 * Creates the editor.
	 *
	 * @param ObjectSupport $support   The supported post types.
	 * @param Lazy          $services  The handle of the portability facade (built when the screen or one of its forms is used).
	 * @param bool          $supported Whether this site may use the portability family (false on a multisite network).
	 *
	 * @phpstan-param Lazy<Services> $services
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly Lazy $services,
		private readonly bool $supported,
	) {
	}

	/**
	 * The address of the editor for the picked posts of one post type (a GET of a screen that only reads).
	 *
	 * @param string          $type The post type.
	 * @param array<int, int> $ids  The post IDs.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public static function url( string $type, array $ids ): string {
		return self::page_url(
			array(
				'view'                          => 'edit',
				'type'                          => $type,
				PortabilityPanel::SELECTION_ARG => implode( ',', $ids ),
			)
		);
	}

	/**
	 * Hooks the hidden screen and the form targets; nothing on a multisite network.
	 */
	public function register(): void {
		if ( ! $this->supported ) {
			return;
		}

		add_action( 'admin_menu', array( $this, 'add_page' ) );

		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( $this, $method ) );
		}
	}

	/**
	 * Registers the screen under a parent that is no menu (so it is in no menu), with the lowest right of the admin ("read"): the core right to edit posts is not the right of a person who
	 * edits only a custom post type of its own, so it cannot be the door. The screen asks every other right itself (the facade, the post type of the selection and every object).
	 */
	public function add_page(): void {
		$hook = add_submenu_page( 'options.php', __( 'SEO fields', 'magnero-seo' ), __( 'SEO fields', 'magnero-seo' ), 'read', self::SLUG, array( $this, 'render' ) );

		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, array( $this, 'on_load' ) );
		}
	}

	/**
	 * The screen is being loaded: the menu of the post list it was opened from stays the current one.
	 */
	public function on_load(): void {
		add_filter( 'parent_file', array( $this, 'parent_file' ) );
	}

	/**
	 * The menu of the post type of the selection, when it is a supported one that the person may edit.
	 *
	 * @param mixed $parent_file The parent file core chose.
	 * @return mixed
	 */
	public function parent_file( mixed $parent_file ): mixed {
		$type = PanelKit::query( 'type' ) ?? '';

		if ( ! $this->may_edit_type( $type, get_current_user_id() ) ) {
			return $parent_file;
		}

		return 'post' === $type ? 'edit.php' : 'edit.php?post_type=' . $type;
	}

	/**
	 * Prints the screen. A GET: nothing here writes.
	 */
	public function render(): void {
		$user   = get_current_user_id();
		$facade = $this->facade();

		echo '<div class="wrap magneroseo-post-seo"><h1>' . esc_html__( 'SEO fields', 'magnero-seo' ) . '</h1>';

		if ( null === $facade || ! $facade->can( Operation::KIND_BULK, $user ) ) {
			echo '<p>' . esc_html( Code::message( Code::NOT_PERMITTED ) ) . '</p></div>';

			return;
		}

		$this->print_notice();

		$view = PanelKit::query_choice( 'view', self::VIEWS );

		if ( 'operation' === $view ) {
			$this->render_operation( $facade, $user, (string) ( PanelKit::query( 'op' ) ?? '' ) );
		} elseif ( 'edit' === $view ) {
			$this->render_edit( $facade, $user );
		} else {
			$this->render_operations( $facade, $user );
		}

		echo '</div>';
	}

	// ------------------------------------------------------------------ the views.

	/**
	 * The SEO fields of the picked posts that the person may edit, in the list table of the bulk editor, and the form that previews what was typed.
	 *
	 * @param Services $facade The facade.
	 * @param int      $user   The user.
	 */
	private function render_edit( Services $facade, int $user ): void {
		$type = PanelKit::query( 'type' ) ?? '';

		// The selection is read from the raw query string of the request (never from a parsed copy, which keeps one value of a repeated name): present and not valid, or not present at all, is an
		// error of this screen, never "the whole list" (this screen has no list of the whole site).
		$request = PortabilityPanel::selection_request();
		$ids     = $request['present'] ? $request['ids'] : null;

		echo '<p><a href="' . esc_url( self::page_url( array() ) ) . '">' . esc_html__( 'Your SEO edits', 'magnero-seo' ) . '</a></p>';

		// A selection that cannot be read whole, or a post type that is not supported or that the person may not edit, shows nothing: never a guess, never a part of the selection.
		if ( null === $ids || ! $this->may_edit_type( $type, $user ) ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html__( 'The posts you picked are not a valid selection of a post list you may edit, so nothing is shown and nothing was changed. Pick the posts again in the post list.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		$missing = PanelKit::query_choice( 'missing', array_merge( array( '' ), SeoBulkListTable::EDITABLE ) );
		$page    = $facade->bulk_selection( $user, $type, $ids );

		if ( 'ok' !== $page['status'] ) {
			echo '<p>' . esc_html( (string) $page['message'] ) . '</p>';

			return;
		}

		// The "missing" filter narrows the rows that were read (a selection is one bounded read, not a walk), and the selection travels through it in a hidden field rebuilt from the parsed list.
		if ( '' !== $missing ) {
			$page['rows'] = array_values(
				array_filter(
					$page['rows'],
					static fn ( array $row ): bool => '' !== $row['blocked'] || ! isset( $row['doc'][ $missing ] )
				)
			);
		}

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="view" value="edit" /><input type="hidden" name="type" value="' . esc_attr( $type ) . '" /><input type="hidden" name="' . esc_attr( PortabilityPanel::SELECTION_ARG ) . '" value="' . esc_attr( implode( ',', $ids ) ) . '" />';
		echo '<p><strong>' . esc_html( sprintf( /* translators: 1: post type, 2: number of picked posts */ __( 'Posts: %1$s (%2$d picked)', 'magnero-seo' ), $type, count( $ids ) ) ) . '</strong> <label for="magneroseo-pl-missing">' . esc_html__( 'Only where this field is not set', 'magnero-seo' ) . '</label> <select id="magneroseo-pl-missing" name="missing"><option value="">' . esc_html__( 'Any', 'magnero-seo' ) . '</option>';

		foreach ( SeoBulkListTable::EDITABLE as $field ) {
			echo '<option value="' . esc_attr( $field ) . '"' . selected( $field, $missing, false ) . '>' . esc_html( $field ) . '</option>';
		}

		echo '</select> ';
		submit_button( __( 'Show', 'magnero-seo' ), 'secondary', '', false, array( 'id' => 'magneroseo-pl-filter-submit' ) );
		echo '</p></form>';

		echo '<p class="description">' . esc_html__( 'Only the posts you picked and may edit are shown. Nothing is written from here: the changed fields are previewed first, you confirm that exact preview, it is journalled, and it can be taken back field by field. A field that somebody else changed since this page was opened is left as it is and reported.', 'magnero-seo' ) . '</p>';

		if ( array() === $page['rows'] ) {
			echo '<p>' . esc_html__( 'None of the posts you picked is one you may edit.', 'magnero-seo' ) . '</p>';
		} else {
			if ( ! class_exists( 'WP_List_Table', false ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
			}

			$table = new SeoBulkListTable( $page['rows'], Item::OBJECT_POST );

			$table->prepare_items();

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			PanelKit::print_form_fields( 'magneroseo_pl_preview' );
			echo '<input type="hidden" name="type" value="' . esc_attr( $type ) . '" /><input type="hidden" name="' . esc_attr( PortabilityPanel::SELECTION_ARG ) . '" value="' . esc_attr( implode( ',', $ids ) ) . '" />';
			$table->display();
			echo '<p><label for="magneroseo-pl-mode">' . esc_html__( 'A field that already has a value', 'magnero-seo' ) . '</label> <select id="magneroseo-pl-mode" name="mode"><option value="overwrite">' . esc_html__( 'Replace it with what I typed', 'magnero-seo' ) . '</option><option value="keep">' . esc_html__( 'Keep it', 'magnero-seo' ) . '</option></select> ';
			submit_button( __( 'Preview the changes', 'magnero-seo' ), 'primary', '', false, array( 'id' => 'magneroseo-pl-preview-submit' ) );
			echo '</p></form>';
		}

		if ( (int) $page['forbidden'] > 0 || (int) $page['unreadable'] > 0 ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: 1: number of posts you may not edit, 2: number of posts whose SEO data cannot be read */ __( 'Not listed or not editable: %1$d of the picked posts you may not edit (not named), %2$d whose stored SEO data cannot be read safely (shown without fields).', 'magnero-seo' ), (int) $page['forbidden'], (int) $page['unreadable'] ) ) . '</p>';
		}
	}

	/**
	 * The person's own SEO edits of listed objects (a read).
	 *
	 * @param Services $facade The facade.
	 * @param int      $user   The user.
	 */
	private function render_operations( Services $facade, int $user ): void {
		$list = array();

		foreach ( (array) ( $facade->operations( $user )['operations'] ?? array() ) as $operation ) {
			if ( self::ours( $operation ) ) {
				$list[] = $operation;
			}
		}

		echo '<h2>' . esc_html__( 'Your SEO edits', 'magnero-seo' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'To edit the SEO fields of posts, pick them in a post list and choose "Edit SEO fields".', 'magnero-seo' ) . '</p>';

		if ( array() === $list ) {
			echo '<p>' . esc_html__( 'You have no SEO edit yet.', 'magnero-seo' ) . '</p>';

			return;
		}

		echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'Your SEO edits', 'magnero-seo' ) . '"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Status', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Objects', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Written', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Updated', 'magnero-seo' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( $list as $operation ) {
			$counts = (array) $operation['counts'];

			echo '<tr><td>' . esc_html( (string) $operation['status'] ) . '</td><td>' . esc_html( (string) ( $counts['objects'] ?? 0 ) ) . '</td><td>' . esc_html( (string) ( $counts['applied'] ?? 0 ) ) . '</td><td>' . esc_html( PanelKit::time( (int) $operation['updated'] ) ) . '</td>';
			echo '<td><a href="' . esc_url(
				self::page_url(
					array(
						'view' => 'operation',
						'op'   => (string) $operation['id'],
					)
				)
			) . '">' . esc_html__( 'Open', 'magnero-seo' ) . '</a></td></tr>';
		}

		echo '</tbody></table></div>';
	}

	/**
	 * One of the person's own SEO edits, with the controls its state allows (a read).
	 *
	 * @param Services $facade The facade.
	 * @param int      $user   The user.
	 * @param string   $id     The operation id.
	 */
	private function render_operation( Services $facade, int $user, string $id ): void {
		echo '<p><a href="' . esc_url( self::page_url( array() ) ) . '">' . esc_html__( 'Your SEO edits', 'magnero-seo' ) . '</a></p>';

		$found = 1 === preg_match( '/^[0-9a-f]{32}$/D', $id ) ? $facade->operation( $user, $id ) : array();
		$op    = $found['operation'] ?? null;

		if ( ! is_array( $op ) || ! self::ours( $op ) ) {
			echo '<p>' . esc_html( Code::message( Code::NOT_FOUND ) ) . '</p>';

			return;
		}

		$counts = (array) $op['counts'];

		echo '<h2>' . esc_html( sprintf( /* translators: %s: status of the operation */ __( 'SEO edit (%s)', 'magnero-seo' ), (string) $op['status'] ) ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: objects, 2: written, 3: uncertain, 4: conflicts, 5: blocked, 6: failed, 7: taken back, 8: given up, 9: hidden */
				__( 'Objects: %1$d. Written: %2$d. Uncertain (a write that may have happened and could not be judged): %3$d. Left as they were because they changed: %4$d. Blocked: %5$d. Failed: %6$d. Taken back: %7$d. Rollback given up: %8$d. Objects you may not see: %9$d.', 'magnero-seo' ),
				(int) ( $counts['objects'] ?? 0 ),
				(int) ( $counts['applied'] ?? 0 ),
				(int) ( $counts['uncertain'] ?? 0 ),
				(int) ( $counts['conflict'] ?? 0 ),
				(int) ( $counts['blocked'] ?? 0 ),
				(int) ( $counts['failed'] ?? 0 ),
				(int) ( $counts['undone'] ?? 0 ) + (int) ( $counts['undo_partial'] ?? 0 ),
				(int) ( $counts['released'] ?? 0 ),
				(int) $op['hidden']
			)
		) . '</p>';

		if ( '' !== $op['code'] ) {
			echo '<p class="description">' . esc_html( (string) $op['message'] ) . '</p>';
		}

		foreach ( (array) ( $found['warnings'] ?? array() ) as $warning ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( (string) ( $warning['message'] ?? '' ) ) . '</p></div>';
		}

		PortabilityPanel::render_items( (array) $op['items'] );
		$this->render_controls( $op );

		if ( '1' === ( PanelKit::query( 'check' ) ?? '' ) && ! empty( ( (array) $op['can'] )['rollback'] ) ) {
			$this->render_rollback_check( $facade, $user, $id );
		}
	}

	/**
	 * The controls an operation allows (the projection of the facade says which; the facade asks again when a form is posted). There is no "next part": an edit of listed objects has none.
	 *
	 * @param array<string, mixed> $op The projection of the operation.
	 */
	private function render_controls( array $op ): void {
		$id  = (string) $op['id'];
		$can = (array) $op['can'];

		if ( ! empty( $can['confirm'] ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			PanelKit::print_form_fields( 'magneroseo_pl_confirm' );
			echo '<input type="hidden" name="op" value="' . esc_attr( $id ) . '" /><input type="hidden" name="digest" value="' . esc_attr( (string) $op['digest'] ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $op['revision'] ) . '" /><p>';
			submit_button( __( 'Confirm this preview and run it', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => 'magneroseo-pl-confirm-submit' ) );
			echo '</p></form>';
		}

		if ( ! empty( $can['resume'] ) ) {
			$this->simple_form( 'magneroseo_pl_resume', $id, __( 'Resume', 'magnero-seo' ), 'secondary' );
		}

		if ( ! empty( $can['cancel'] ) ) {
			$this->simple_form( 'magneroseo_pl_cancel', $id, __( 'Cancel', 'magnero-seo' ), 'secondary' );
		}

		if ( ! empty( $can['rollback'] ) ) {
			echo '<p><a href="' . esc_url(
				self::page_url(
					array(
						'view'  => 'operation',
						'op'    => $id,
						'check' => '1',
					)
				)
			) . '">' . esc_html__( 'Check what a rollback would do', 'magnero-seo' ) . '</a></p>';
			$this->simple_form( 'magneroseo_pl_rollback', $id, __( 'Take back what this edit wrote', 'magnero-seo' ), 'secondary' );
		}

		if ( ! empty( $can['release'] ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			PanelKit::print_form_fields( 'magneroseo_pl_release' );
			echo '<input type="hidden" name="op" value="' . esc_attr( $id ) . '" /><p><input type="checkbox" id="magneroseo-pl-release-confirm" name="confirm" value="1" /> <label for="magneroseo-pl-release-confirm">' . esc_html__( 'I give up the rollback of this edit. What it wrote stays as it is, and it is not counted as taken back.', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Give up the rollback', 'magnero-seo' ), 'link-delete', 'submit', false, array( 'id' => 'magneroseo-pl-release-submit' ) );
			echo '</p></form>';
		}
	}

	/**
	 * What a rollback would do right now (a read; no object the person may not edit is read or named).
	 *
	 * @param Services $facade The facade.
	 * @param int      $user   The user.
	 * @param string   $id     The operation id.
	 */
	private function render_rollback_check( Services $facade, int $user, string $id ): void {
		$check = $facade->rollback_preview( $user, $id );

		echo '<h3>' . esc_html__( 'What a rollback would do now', 'magnero-seo' ) . '</h3>';

		if ( 'ok' !== $check['status'] ) {
			echo '<p>' . esc_html( (string) $check['message'] ) . '</p>';

			return;
		}

		echo '<ul class="magneroseo-list">';

		foreach ( (array) $check['items'] as $item ) {
			$fields = array();

			foreach ( (array) $item['fields'] as $field ) {
				$fields[] = $field['field'] . ': ' . $field['result'];
			}

			echo '<li>' . esc_html( sprintf( /* translators: 1: item number, 2: what would happen, 3: the fields and what would become of each */ __( 'Object %1$d: %2$s %3$s', 'magnero-seo' ), (int) $item['index'], (string) $item['state'], implode( ', ', $fields ) ) ) . '</li>';
		}

		echo '</ul>';

		if ( (int) $check['hidden'] > 0 ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: %d: number of objects */ __( '%d more objects are part of the rollback that you may not edit; they are not shown.', 'magnero-seo' ), (int) $check['hidden'] ) ) . '</p>';
		}
	}

	/**
	 * A form with one button for an operation.
	 *
	 * @param string $action The action.
	 * @param string $id     The operation id.
	 * @param string $label  The label of the button.
	 * @param string $type   The button type.
	 */
	private function simple_form( string $action, string $id, string $label, string $type ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( $action );
		echo '<input type="hidden" name="op" value="' . esc_attr( $id ) . '" /><p>';
		submit_button( $label, $type, 'submit', false, array( 'id' => 'magneroseo-pl-' . substr( $action, 14 ) . '-submit' ) );
		echo '</p></form>';
	}

	// ------------------------------------------------------------------ the form targets.

	/**
	 * Previews the edits typed into the list table of the picked posts. The selection, the post type and every edited ID are checked before the facade is asked; the facade then plans the
	 * preview with the right of the person on every post, as for the bulk editor.
	 */
	public function handle_preview(): void {
		list( $facade, $user ) = $this->begin( 'magneroseo_pl_preview' );

		$type = PanelKit::posted( 'type' );
		$type = is_string( $type ) ? $type : '';
		$text = PanelKit::posted( PortabilityPanel::SELECTION_ARG );
		$ids  = is_string( $text ) ? PortabilityPanel::parse_selection( $text ) : null;

		if ( null === $ids || ! is_string( $text ) || ! $this->may_edit_type( $type, $user ) ) {
			$this->finish( self::refusal( Code::INVALID_REQUEST ), array() );
		}

		$back = array(
			'view'                          => 'edit',
			'type'                          => $type,
			PortabilityPanel::SELECTION_ARG => $text,
		);
		$raw  = PanelKit::posted( 'edits' );

		// The edits must be a list of objects, none more than the selection holds, and every one of them an array of fields: a form of any other shape is refused whole, never read in part.
		if ( ! is_array( $raw ) || count( $raw ) > count( $ids ) ) {
			$this->finish( self::refusal( Code::INVALID_REQUEST ), $back );
		}

		// Every edited ID must be one of the picked IDs, a post of that very post type, and one the person may edit now: an edit of anything else refuses the whole form (it is never dropped
		// silently, and the scope of the form is never wider than the selection). A key that is not a whole number stays a text key in PHP and is refused the same way.
		foreach ( $raw as $key => $fields ) {
			if ( ! is_int( $key ) || ! is_array( $fields ) || ! in_array( $key, $ids, true ) || get_post_type( $key ) !== $type || ! user_can( $user, 'edit_post', $key ) ) {
				$this->finish( self::refusal( Code::INVALID_REQUEST ), $back );
			}
		}

		$this->finish( $facade->bulk_preview_edits( $user, Item::OBJECT_POST, '', PortabilityPanel::posted_edits(), (string) PanelKit::posted_choice( 'mode', Provider::MODES ) ), $back );
	}

	/**
	 * Confirms exactly the preview the person saw (its digest and its revision) and runs it.
	 */
	public function handle_confirm(): void {
		// The digest and the revision are read inside the callback, after the permission and the nonce.
		$this->operate(
			'magneroseo_pl_confirm',
			static function ( Services $facade, int $user, string $id ): array {
				$digest   = PanelKit::posted( 'digest' );
				$revision = PanelKit::posted( 'revision' );

				return $facade->confirm( $user, $id, is_string( $digest ) ? $digest : '', is_string( $revision ) && ctype_digit( $revision ) ? (int) $revision : 0 );
			}
		);
	}

	/**
	 * Continues a run that stopped.
	 */
	public function handle_resume(): void {
		$this->operate( 'magneroseo_pl_resume', static fn ( Services $facade, int $user, string $id ): array => $facade->resume( $user, $id ) );
	}

	/**
	 * Cancels an operation.
	 */
	public function handle_cancel(): void {
		$this->operate( 'magneroseo_pl_cancel', static fn ( Services $facade, int $user, string $id ): array => $facade->cancel( $user, $id ) );
	}

	/**
	 * Takes back what an operation wrote.
	 */
	public function handle_rollback(): void {
		$this->operate( 'magneroseo_pl_rollback', static fn ( Services $facade, int $user, string $id ): array => $facade->rollback( $user, $id ) );
	}

	/**
	 * Gives up the rollback of an operation, only when the person said so on purpose.
	 */
	public function handle_release(): void {
		$this->operate(
			'magneroseo_pl_release',
			static fn ( Services $facade, int $user, string $id ): array => '1' === PanelKit::posted( 'confirm' ) ? $facade->release( $user, $id ) : self::refusal( Code::INVALID_REQUEST )
		);
	}

	// ------------------------------------------------------------------ helpers.

	/**
	 * The start of a handler: the permission to run a bulk edit, then the nonce; the facade and the user.
	 *
	 * @param string $action The action (also the nonce action).
	 * @return array{0: Services, 1: int}
	 */
	private function begin( string $action ): array {
		$user   = get_current_user_id();
		$facade = $this->facade();

		PanelKit::authorize( $action, null !== $facade && $facade->can( Operation::KIND_BULK, $user ) );

		if ( null === $facade ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		return array( $facade, $user );
	}

	/**
	 * A form target that acts on one operation: the operation is read first with the right of the person, and only the person's own edit of listed objects is acted on here.
	 *
	 * @param string   $action The action (also the nonce action).
	 * @param callable $run    What is done with it: called with the facade, the user and the operation id, it answers the answer of the facade.
	 * @phpstan-param callable(Services, int, string): array<string, mixed> $run
	 */
	private function operate( string $action, callable $run ): never {
		list( $facade, $user ) = $this->begin( $action );

		$id = PanelKit::posted( 'op' );
		$id = is_string( $id ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $id ) ? $id : '';
		$op = '' === $id ? null : ( $facade->operation( $user, $id )['operation'] ?? null );

		if ( ! is_array( $op ) || ! self::ours( $op ) ) {
			$this->finish( self::refusal( Code::NOT_FOUND ), array() );
		}

		$this->finish( $run( $facade, $user, $id ), array( 'op' => $id ) );
	}

	/**
	 * Ends a handler: back to this screen with what happened. An operation that was made or acted on is opened.
	 *
	 * @param array<string, mixed>  $result The answer of the facade.
	 * @param array<string, string> $args   The query arguments of the screen to go back to.
	 */
	private function finish( array $result, array $args ): never {
		$operation = $result['operation'] ?? null;

		if ( is_array( $operation ) && is_string( $operation['id'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $operation['id'] ) ) {
			$args = array(
				'view' => 'operation',
				'op'   => $operation['id'],
			);
		} elseif ( isset( $args['op'] ) ) {
			$args['view'] = 'operation';
		}

		$args['mps'] = in_array( $result['status'] ?? '', self::STATUSES, true ) ? (string) $result['status'] : 'failed';
		$args['mpc'] = preg_replace( '/[^a-z0-9_]/', '', (string) ( $result['code'] ?? '' ) ) ?? '';

		wp_safe_redirect( self::page_url( $args ) );
		exit;
	}

	/**
	 * A refusal of this screen, in the form of an answer of the facade.
	 *
	 * @param string $code A Code word.
	 * @return array<string, mixed>
	 */
	private static function refusal( string $code ): array {
		return array(
			'status' => 'refused',
			'code'   => $code,
		);
	}

	/**
	 * The notice of the request, from the status and the word of the last form.
	 */
	private function print_notice(): void {
		$status = PanelKit::query( 'mps' );
		$code   = (string) ( PanelKit::query( 'mpc' ) ?? '' );

		if ( null === $status || ! in_array( $status, self::STATUSES, true ) ) {
			return;
		}

		$type = match ( $status ) {
			'ok'                  => 'success',
			'partial', 'continue' => 'warning',
			default               => 'error',
		};
		$message = match ( $status ) {
			'ok' => __( 'Done.', 'magnero-seo' ),
			'partial' => __( 'Part of the work was done and the place was saved. Resume the edit to continue.', 'magnero-seo' ),
			'refused' => __( 'Nothing was changed.', 'magnero-seo' ),
			'continue' => __( 'Nothing to change was found.', 'magnero-seo' ),
			default => __( 'Something went wrong. The edit is stored as it is; open it to see what was done.', 'magnero-seo' ),
		};

		if ( 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $code ) && Code::is_known( $code ) ) {
			$message = Code::message( $code );
		}

		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline" role="status"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Whether a projected operation is one this screen acts on: the person's own bulk edit of listed objects (never a "set" over a whole list, an import, a CSV file, a settings file, a
	 * restore or anybody else's operation).
	 *
	 * @param mixed $op The projection of an operation.
	 */
	private static function ours( mixed $op ): bool {
		if ( ! is_array( $op ) || ! is_string( $op['id'] ?? null ) || '' === $op['id'] || true === ( $op['denied'] ?? false ) ) {
			return false;
		}

		$request = $op['request'] ?? null;

		return Operation::KIND_BULK === ( $op['kind'] ?? null ) && true === ( $op['mine'] ?? null ) && is_array( $request ) && 'bulk' === ( $request['op'] ?? null ) && 'edits' === ( $request['scope'] ?? null );
	}

	/**
	 * Whether a post type is supported and the person holds its own right to edit its posts (the capability of that post type, which a custom post type may name for itself).
	 *
	 * @param string $type The post type.
	 * @param int    $user The user.
	 */
	private function may_edit_type( string $type, int $user ): bool {
		return self::holds_type_right( $this->support, $type, $user );
	}

	/**
	 * Whether a post type is supported and the person holds its own right to edit its posts (the capability of that post type, which a custom post type may name for itself). The post list
	 * integration asks the same question before it offers the row action and the bulk action, so that a link is never offered for a screen that would refuse it.
	 *
	 * @param ObjectSupport $support The supported post types.
	 * @param string        $type    The post type.
	 * @param int           $user    The user.
	 */
	public static function holds_type_right( ObjectSupport $support, string $type, int $user ): bool {
		if ( '' === $type || $user < 1 || ! $support->supports_post_type( $type ) ) {
			return false;
		}

		$object = get_post_type_object( $type );

		return $object instanceof WP_Post_Type && is_string( $object->cap->edit_posts ?? null ) && user_can( $user, $object->cap->edit_posts );
	}

	/**
	 * The address of this screen with query arguments.
	 *
	 * @param array<string, string> $args The arguments.
	 */
	private static function page_url( array $args ): string {
		return PanelKit::url( self::SLUG, $args );
	}

	/**
	 * The facade, or null when it cannot be built (nothing is shown or done then).
	 */
	private function facade(): ?Services {
		try {
			$services = $this->services->get();
		} catch ( Throwable ) {
			return null;
		}

		return $services instanceof Services ? $services : null;
	}
}
