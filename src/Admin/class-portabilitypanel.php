<?php
/**
 * The import, export, bulk editing and revision controls of the Data screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldValues;
use MagneroSEO\Domain\Portability\ImportHint;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Infrastructure\WordPress\Analysis\PanelKit;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Portability\BulkPlanner;
use MagneroSEO\Infrastructure\WordPress\Portability\ImportContinuation;
use MagneroSEO\Infrastructure\WordPress\Portability\Services;

/**
 * What the Data screen offers besides the check of the stored data version: the five things of the portability family, all through ONE facade (Services), which asks
 * the right of the person again for every call, so that this class only shows controls and relays what a person chose.
 *
 *  - import from another SEO plugin (posts, terms, settings, redirects), with the documented mapping of each source;
 *  - the settings file (export, and the preview of an import);
 *  - a CSV file of the SEO fields (export, upload, the preview of its rows part by part);
 *  - the bulk editor (SeoBulkListTable, a real WP_List_Table) and the field revisions of one object (SeoRevisionsPanel);
 *  - the operations: every one is a preview first, then a confirmation that names its digest and revision, a journal, and a rollback that takes back only the fields
 *    that still hold the value the operation wrote.
 *
 * The rules this screen keeps. A GET request never writes anything (a preview is a POST, the list of operations and the details of one are reads, an upload is a
 * POST). Every form posts to admin-post.php with its own action and its own nonce (the nonce is checked, with the permission, BEFORE a field is read; the fields have
 * no id of the core nonce field, so the settings form and the forms here never share one), every field has a unique id, no form is inside another, and every
 * printed value is escaped. A file that is sent in is read in memory from the temporary file PHP made for that upload (is_uploaded_file() first, a size limit before
 * the read); no path, no address and no option name is ever taken from a field. A file that is sent out is made by the facade and sent with the headers of an
 * attachment; nothing is written for it.
 *
 * Layout (the original design). The overview is one group of tabs (data-magneroseo-tabset): Import (step 1, the source and its form; step 2, the latest operation; the settings file
 * and the CSV file that wait to be previewed), Export (the two downloads), Bulk editor and revisions (the two entries of the pages below) and Queue (the operations, the history and a
 * dialog that says how an operation runs, from the limits the code really has). Without the script the tabs are cards one after the other. The three pages of the navigation
 * (overview, bulk editor, field revisions) are still links of one navigation that reload the screen, and the mapping of a source and the page of one operation keep their addresses (a
 * view, an operation, "check=1"). The page of an operation is one card (the state as a badge, the counts as numbers, the progress of what was written, the preview as tables) and its
 * steps are Ui layers that follow it: the journal (a dialog), the confirmation of the exact preview (a dialog that names the objects and the revision), the rollback (a dialog with the
 * check of what it would do now and the one button) and the release of the rollback (a dialog). Every form is printed whole inside its layer or card, never inside another form, so the
 * layers work as cards without the script.
 *
 * Where a result is shown. A form of a layer redirects back to the page of its operation with the fixed name of that layer ("mpl", one of OWNERS) and as the fragment; the page then
 * prints the notice of that request INSIDE the open layer, once, and opens the layer with the marker of the script (data-magneroseo-initial-layer). When the layer is not on the page any
 * more (the operation changed, so the button is gone), or for every other request, the notice is printed above the navigation: exactly one of the two places, never both. The same holds
 * for the restore of a revision, whose layer is the drawer of that revision (see SeoRevisionsPanel).
 */
final class PortabilityPanel {

	private const VIEWS = array( 'overview', 'mapping', 'bulk', 'revisions', 'operation' );

	/**
	 * The actions of the forms, and the method that handles each one.
	 */
	private const ACTIONS = array(
		'magneroseo_port_import'         => 'handle_import',
		'magneroseo_port_bundle_export'  => 'handle_bundle_export',
		'magneroseo_port_bundle_preview' => 'handle_bundle_preview',
		'magneroseo_port_csv_export'     => 'handle_csv_export',
		'magneroseo_port_csv_upload'     => 'handle_csv_upload',
		'magneroseo_port_csv_preview'    => 'handle_csv_preview',
		'magneroseo_port_csv_discard'    => 'handle_csv_discard',
		'magneroseo_port_confirm'        => 'handle_confirm',
		'magneroseo_port_resume'         => 'handle_resume',
		'magneroseo_port_cancel'         => 'handle_cancel',
		'magneroseo_port_rollback'       => 'handle_rollback',
		'magneroseo_port_release'        => 'handle_release',
		'magneroseo_port_bulk_edits'     => 'handle_bulk_edits',
		'magneroseo_port_bulk_set'       => 'handle_bulk_set',
		'magneroseo_port_bulk_next'      => 'handle_bulk_next',
		'magneroseo_port_import_next'    => 'handle_import_next',
		'magneroseo_port_hint_dismiss'   => 'handle_hint_dismiss',
	);

	/**
	 * The notice codes that are statuses of the facade.
	 */
	private const STATUSES = array( 'ok', 'partial', 'refused', 'failed', 'continue' );

	/**
	 * The layers of the page of an operation whose form can show the result of its own request ("mpl" of the address; the id of the layer is LAYER and the name).
	 */
	private const OWNERS = array( 'confirm', 'rollback', 'release' );

	/**
	 * The name of the drawer of one revision that owns the result of the restore that was asked in it (see SeoRevisionsPanel): "rev", the document and the number of the revision.
	 */
	private const REVISION_OWNER = '/^rev-(?:seo|focus|schema)-[1-9][0-9]{0,8}$/D';

	/**
	 * The start of the id of every layer of this screen.
	 */
	private const LAYER = 'magneroseo-port-layer-';

	/**
	 * The query argument that names the posts picked on the post list screen (post IDs, comma separated). Present and not valid is an error of the list, never "no selection".
	 */
	public const SELECTION_ARG = 'selection';

	/**
	 * The sentence of a status without a code word of its own.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function notices(): array {
		return array(
			'ok'       => array( 'success', __( 'Done.', 'magnero-seo' ) ),
			'partial'  => array( 'warning', __( 'Part of the work was done and the place was saved. Resume the operation to continue.', 'magnero-seo' ) ),
			'refused'  => array( 'error', __( 'Nothing was changed.', 'magnero-seo' ) ),
			'failed'   => array( 'error', __( 'Something went wrong. The operation is stored as it is; open it to see what was done.', 'magnero-seo' ) ),
			'continue' => array( 'warning', __( 'Nothing to change was found in this part, and there is more to look at. Continue from where this part ended.', 'magnero-seo' ) ),
		);
	}

	/**
	 * The screen of the revisions of the SEO documents, printed inside this panel.
	 *
	 * @var SeoRevisionsPanel
	 */
	private SeoRevisionsPanel $revisions;

	/**
	 * The layer that owns the notice of this request (one of OWNERS or a revision owner), or the empty text.
	 *
	 * @var string
	 */
	private string $owner = '';

	/**
	 * Whether the notice of this request has been printed (it is printed once, in the layer that owns it or above the navigation).
	 *
	 * @var bool
	 */
	private bool $noticed = false;

	/**
	 * Creates the panel.
	 *
	 * @param Services      $services The facade of the portability family.
	 * @param ObjectSupport $support  The supported post types and taxonomies.
	 */
	public function __construct(
		private readonly Services $services,
		private readonly ObjectSupport $support,
	) {
		$this->revisions = new SeoRevisionsPanel( $services, AdminNavigation::SLUG_PREFIX . AdminNavigation::TOOLS );
	}

	/**
	 * Hooks the form targets.
	 */
	public function register(): void {
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( $this, $method ) );
		}

		$this->revisions->register();

		add_action( 'admin_notices', array( $this, 'print_import_hint' ) );
	}

	/**
	 * The notice "Found SEO data from Rank Math on N posts. Import it (preview first)": for a person who may run an import, on the dashboard of WordPress and on the screens of the product other than the
	 * import screen itself, once per source that has data the product does not have and that was not dismissed. The look is bounded and cached (ImportHintStore), the link leads to the import with that
	 * source chosen (nothing is previewed or written by following it), and the dismissal is a posted form with its own nonce.
	 */
	public function print_import_hint(): void {
		$user = get_current_user_id();

		if ( $user < 1 || ! $this->on_hint_screen() ) {
			return;
		}

		foreach ( $this->services->import_hint( $user ) as $row ) {
			$link = $this->url( array( 'provider' => $row['provider'] ) );

			if ( $row['posts'] >= ImportHint::COUNT_CAP ) {
				/* translators: 1: name of the other SEO plugin, 2: number of posts (the count stops there, more may exist) */
				$text = sprintf( __( 'Found SEO data from %1$s on %2$d+ posts.', 'magnero-seo' ), $row['label'], ImportHint::COUNT_CAP );
			} elseif ( $row['posts'] >= 1 ) {
				/* translators: 1: name of the other SEO plugin, 2: number of posts */
				$text = sprintf( _n( 'Found SEO data from %1$s on %2$d post.', 'Found SEO data from %1$s on %2$d posts.', $row['posts'], 'magnero-seo' ), $row['label'], $row['posts'] );
			} else {
				/* translators: %s: name of the other SEO plugin */
				$text = sprintf( __( 'Found SEO data from %s.', 'magnero-seo' ), $row['label'] );
			}

			echo '<div class="notice notice-info"><p>' . esc_html( $text ) . ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Import it (preview first) →', 'magnero-seo' ) . '</a></p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			PanelKit::print_form_fields( 'magneroseo_port_hint_dismiss' );
			echo '<input type="hidden" name="provider" value="' . esc_attr( $row['provider'] ) . '" />';
			echo '<p><button type="submit" class="button-link">' . esc_html__( 'Do not show this again', 'magnero-seo' ) . '</button></p></form></div>';
		}
	}

	/**
	 * Whether the current admin page is one that shows the import hint: the dashboard of WordPress or a screen of the product, not the import screen (it lists the sources itself).
	 */
	private function on_hint_screen(): bool {
		global $pagenow;

		$page = PanelKit::query( 'page' );

		if ( 'index.php' === $pagenow && null === $page ) {
			return true;
		}

		return null !== $page && ( AdminNavigation::ALIAS_SLUG === $page || str_starts_with( $page, AdminNavigation::SLUG_PREFIX ) ) && AdminNavigation::SLUG_PREFIX . AdminNavigation::TOOLS !== $page;
	}

	/**
	 * Dismisses the notice of one source. A posted form with its nonce and import capability; the person goes back where the dismissal was asked.
	 */
	public function handle_hint_dismiss(): void {
		$user = get_current_user_id();

		PanelKit::authorize( 'magneroseo_port_hint_dismiss', $user > 0 && $this->services->can( Operation::KIND_IMPORT, $user ) );

		$provider = PanelKit::posted_choice( 'provider', Provider::ALL );

		if ( null !== $provider ) {
			$this->services->dismiss_import_hint( $user, $provider );
		}

		wp_safe_redirect( wp_get_referer() ? (string) wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Prints the controls. A GET: nothing here writes.
	 */
	public function render(): void {
		$user = get_current_user_id();
		$view = PanelKit::query_choice( 'view', self::VIEWS );
		$id   = (string) ( PanelKit::query( 'op' ) ?? '' );
		$mpl  = (string) ( PanelKit::query( 'mpl' ) ?? '' );

		// A layer that owns the notice of this request can only be on the page of an operation or on the page of the revisions; anywhere else the notice is printed above the navigation.
		$this->owner = in_array( $mpl, self::OWNERS, true ) || 1 === preg_match( self::REVISION_OWNER, $mpl ) ? $mpl : '';

		$defer = '' !== $this->owner && ( ( 'operation' === $view && '' !== $id ) || 'revisions' === $view );

		echo '<div class="magneroseo-portability">';
		echo '<h2>' . esc_html__( 'Import, export and bulk editing', 'magnero-seo' ) . '</h2>';

		if ( $defer ) {
			// The page is made first and the notice is placed afterwards: in the layer that owns it when that layer is on the page, above the navigation when it is not.
			ob_start();
		} else {
			$this->print_notice();
		}

		// The three pages of this screen are links of one navigation; the mapping of a source and the page of one operation belong to the overview.
		echo '<nav class="magneroseo-tabs" aria-label="' . esc_attr__( 'Pages of this screen', 'magnero-seo' ) . '">';

		foreach ( array(
			'overview'  => __( 'Import and export', 'magnero-seo' ),
			'bulk'      => __( 'Bulk editor', 'magnero-seo' ),
			'revisions' => __( 'Field revisions', 'magnero-seo' ),
		) as $page => $label ) {
			echo '<a class="magneroseo-tab" href="' . esc_url( $this->url( array( 'view' => $page ) ) ) . '"' . ( ( in_array( $view, array( 'bulk', 'revisions' ), true ) ? $view : 'overview' ) === $page ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}

		echo '</nav>';

		if ( '' !== $id && 'operation' === $view ) {
			$this->render_operation( $user, $id );
		} elseif ( 'mapping' === $view ) {
			$this->render_mapping( $user );
		} elseif ( 'bulk' === $view ) {
			$this->render_bulk( $user );
		} elseif ( 'revisions' === $view ) {
			$this->revisions->render(
				$user,
				function (): void {
					$this->print_notice();
				}
			);
		} else {
			$this->render_overview( $user );
		}

		if ( $defer ) {
			$page = (string) ob_get_clean();

			$this->print_notice();

			echo wp_kses( $page, Kses::admin() );
		}

		echo '</div>';
	}

	// ------------------------------------------------------------------ the pages.

	/**
	 * The overview, one group of tabs (the facade is read in the order it always was: the sources, the permissions, the CSV file that waits, the operations and the short history).
	 *
	 * @param int $user The user.
	 */
	private function render_overview( int $user ): void {
		$found      = $this->services->providers( $user );
		$can_bundle = $this->services->can( Operation::KIND_SETTINGS, $user );
		$can_csv    = $this->services->can( Operation::KIND_CSV, $user );
		$csv        = $can_csv ? $this->services->csv_status( $user ) : array();
		$list       = $this->services->operations( $user );
		$history    = $this->services->history( $user );

		echo '<div data-magneroseo-tabset data-magneroseo-label="' . esc_attr__( 'Import, export and operations', 'magnero-seo' ) . '">';

		$this->render_tab_import( $found, $can_bundle, $can_csv, $csv, $list );
		$this->render_tab_export( $can_bundle, $can_csv );
		$this->render_tab_bulk();
		$this->render_tab_queue( $list, $history );

		echo '</div>';
	}

	/**
	 * The first tab: the source and its form (step 1), the latest operation (step 2), the settings file and the CSV file that are sent in.
	 *
	 * @param array<string, mixed> $found      What Services::providers() answered.
	 * @param bool                 $can_bundle Whether the person may use the settings file.
	 * @param bool                 $can_csv    Whether the person may use the CSV file.
	 * @param array<string, mixed> $csv        What Services::csv_status() answered (empty when the person may not use the CSV file).
	 * @param array<string, mixed> $answer     What Services::operations() answered.
	 */
	private function render_tab_import( array $found, bool $can_bundle, bool $can_csv, array $csv, array $answer ): void {
		echo '<div id="magneroseo-port-tab-import" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Import', 'magnero-seo' ) . '">';
		echo '<div class="magneroseo-cards">';

		$this->render_source_card( $found );
		$this->render_latest_card( $answer );

		echo '</div>';

		$this->render_bundle_import( $can_bundle );
		$this->render_csv_import( $can_csv, $csv );

		echo '</div>';
	}

	/**
	 * The second tab: the two downloads.
	 *
	 * @param bool $can_bundle Whether the person may use the settings file.
	 * @param bool $can_csv    Whether the person may use the CSV file.
	 */
	private function render_tab_export( bool $can_bundle, bool $can_csv ): void {
		echo '<div id="magneroseo-port-tab-export" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Export', 'magnero-seo' ) . '">';

		$this->render_bundle_export( $can_bundle );
		$this->render_csv_export( $can_csv );

		echo '</div>';
	}

	/**
	 * The third tab: the entries of the bulk editor and of the field revisions, which are pages of their own (a link reloads the screen, as it always did).
	 */
	private function render_tab_bulk(): void {
		echo '<div id="magneroseo-port-tab-bulk" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Bulk editor and revisions', 'magnero-seo' ) . '">';
		echo '<div class="magneroseo-cards">';

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Bulk editor', 'magnero-seo' );
		Ui::tip( __( 'Edit the SEO title, the description, the canonical address and the robots choices of many objects in one table, or set one field on every matching object. Nothing is written from the table: the changes are previewed first.', 'magnero-seo' ), __( 'Bulk editor', 'magnero-seo' ), 'magneroseo-port-bulk-about' );
		echo '</h3></header>';
		echo '<p class="magneroseo-actions"><a class="button button-primary" href="' . esc_url( $this->url( array( 'view' => 'bulk' ) ) ) . '">' . esc_html__( 'Open the bulk editor', 'magnero-seo' ) . '</a></p></div>';

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Field revisions', 'magnero-seo' );
		Ui::tip( __( 'See what the last edits of one post or term changed, and preview putting a field back. A restore is a preview first and can itself be taken back.', 'magnero-seo' ), __( 'Field revisions', 'magnero-seo' ), 'magneroseo-port-revisions-about' );
		echo '</h3></header>';
		echo '<p class="magneroseo-actions"><a class="button button-primary" href="' . esc_url( $this->url( array( 'view' => 'revisions' ) ) ) . '">' . esc_html__( 'Open the field revisions of an object', 'magnero-seo' ) . '</a></p></div>';

		echo '</div></div>';
	}

	/**
	 * The fourth tab: the operations and the short history, and the dialog that says how an operation runs.
	 *
	 * @param array<string, mixed> $answer  What Services::operations() answered.
	 * @param array<string, mixed> $history What Services::history() answered.
	 */
	private function render_tab_queue( array $answer, array $history ): void {
		echo '<div id="magneroseo-port-tab-queue" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Queue', 'magnero-seo' ) . '">';

		$this->render_operations( $answer, $history );

		echo '</div>';
	}

	/**
	 * Step 1 of the import: the sources that were found, and the form that previews an import from one of them.
	 *
	 * @param array<string, mixed> $found What Services::providers() answered.
	 */
	private function render_source_card( array $found ): void {
		echo '<div class="magneroseo-card" id="magneroseo-port-source"><span class="magneroseo-eyebrow">' . esc_html__( 'Step 1 · Source', 'magnero-seo' ) . '</span>';
		echo '<h3>' . esc_html__( 'Import from another SEO plugin', 'magnero-seo' ) . '</h3>';

		if ( 'ok' !== $found['status'] ) {
			Ui::state( 'error', __( 'The sources cannot be listed', 'magnero-seo' ), (string) $found['message'], '', '', true );
			echo '</div>';

			return;
		}

		echo '<p class="description">' . esc_html__( 'Reads what Yoast SEO, Rank Math, SEOPress or All in One SEO stored, without running them and without changing or removing anything of them. Every import starts as a preview that lists what would change and what cannot be converted; nothing is written until you confirm that exact preview, and it can be taken back field by field.', 'magnero-seo' ) . '</p>';

		Ui::table_open( __( 'Sources that can be imported', 'magnero-seo' ) );
		echo '<thead><tr><th>' . esc_html__( 'Source', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Posts', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Terms', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Settings', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Redirects', 'magnero-seo' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( $found['providers'] as $row ) {
			echo '<tr><td>' . esc_html( $row['label'] ) . '</td>';

			foreach ( array( 'posts', 'terms', 'settings', 'redirects' ) as $scope ) {
				echo '<td>' . esc_html( $row[ $scope ] ? __( 'Found', 'magnero-seo' ) : __( 'Nothing found', 'magnero-seo' ) ) . '</td>';
			}

			echo '<td><a href="' . esc_url(
				$this->url(
					array(
						'view'     => 'mapping',
						'provider' => $row['provider'],
					)
				)
			) . '">' . esc_html__( 'What becomes what', 'magnero-seo' ) . '</a></td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_import' );
		echo '<p><label for="magneroseo-port-provider">' . esc_html__( 'Source', 'magnero-seo' ) . '</label> <select id="magneroseo-port-provider" name="provider">';

		// The link of the import notice names the source it found: it is the one chosen here (a choice only, nothing is previewed by it).
		$chosen = PanelKit::query_choice( 'provider', Provider::ALL );

		foreach ( Provider::ALL as $provider ) {
			echo '<option value="' . esc_attr( $provider ) . '"' . selected( $chosen, $provider, false ) . '>' . esc_html( Provider::label( $provider ) ) . '</option>';
		}

		echo '</select> <label for="magneroseo-port-scope">' . esc_html__( 'What to import', 'magnero-seo' ) . '</label> <select id="magneroseo-port-scope" name="scope">';
		echo '<option value="posts">' . esc_html__( 'SEO fields of posts', 'magnero-seo' ) . '</option>';
		echo '<option value="terms">' . esc_html__( 'SEO fields of terms', 'magnero-seo' ) . '</option>';
		echo '<option value="settings">' . esc_html__( 'Site settings (titles and noindex choices)', 'magnero-seo' ) . '</option>';
		echo '<option value="redirects">' . esc_html__( 'Redirect rules', 'magnero-seo' ) . '</option>';
		echo '</select> <label for="magneroseo-port-taxonomy">' . esc_html__( 'Taxonomy (terms only)', 'magnero-seo' ) . '</label> <select id="magneroseo-port-taxonomy" name="taxonomy">';

		foreach ( $this->support->taxonomies() as $taxonomy ) {
			echo '<option value="' . esc_attr( $taxonomy ) . '">' . esc_html( $taxonomy ) . '</option>';
		}

		echo '</select></p><p><label for="magneroseo-port-mode">' . esc_html__( 'A field that already has a value', 'magnero-seo' ) . '</label> <select id="magneroseo-port-mode" name="mode">';
		echo '<option value="keep">' . esc_html__( 'Keep it (the imported value is reported)', 'magnero-seo' ) . '</option>';
		echo '<option value="overwrite">' . esc_html__( 'Replace it with the imported value', 'magnero-seo' ) . '</option></select></p>';
		echo '<p><input type="checkbox" id="magneroseo-port-targets-focus" name="targets[]" value="focus" checked="checked" /> <label for="magneroseo-port-targets-focus">' . esc_html__( 'Also import focus keyphrases and the cornerstone mark', 'magnero-seo' ) . '</label><br />';
		echo '<input type="checkbox" id="magneroseo-port-targets-schema" name="targets[]" value="schema" /> <label for="magneroseo-port-targets-schema">' . esc_html__( 'Also import FAQ and How-to structured data as typed schema entries', 'magnero-seo' ) . '</label><br />';
		echo '<input type="checkbox" id="magneroseo-port-accept" name="accept_semantic" value="1" /> <label for="magneroseo-port-accept">' . esc_html__( 'Accept template variables whose output is close but not identical (the excerpt, the page number)', 'magnero-seo' ) . '</label></p>';
		echo '<p>';
		submit_button( __( 'Preview the import', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-port-import-submit' ) );
		echo '</p></form></div>';
	}

	/**
	 * Step 2 of the import: the latest operation of the kinds that bring data in (a preview that waits, a run, a finished one), read from the list of operations that the overview already read.
	 * Nothing is counted here that the operation does not say itself.
	 *
	 * @param array<string, mixed> $answer What Services::operations() answered.
	 */
	private function render_latest_card( array $answer ): void {
		$latest = null;

		foreach ( (array) ( $answer['operations'] ?? array() ) as $operation ) {
			if ( is_array( $operation ) && in_array( (string) ( $operation['kind'] ?? '' ), array( Operation::KIND_IMPORT, Operation::KIND_REDIRECTS, Operation::KIND_CSV, Operation::KIND_SETTINGS ), true ) ) {
				$latest = $operation;

				break;
			}
		}

		echo '<div class="magneroseo-card" id="magneroseo-port-latest"><span class="magneroseo-eyebrow">' . esc_html__( 'Step 2 · Review and apply', 'magnero-seo' ) . '</span>';

		if ( null === $latest ) {
			Ui::state( 'empty', __( 'Start with a preview', 'magnero-seo' ), __( 'You will see here how many objects would change, which stay as they are and which cannot be converted.', 'magnero-seo' ), '', '', true );
			echo '</div>';

			return;
		}

		$counts  = (array) $latest['counts'];
		$status  = (string) $latest['status'];
		$objects = (int) ( $counts['objects'] ?? 0 );
		$applied = (int) ( $counts['applied'] ?? 0 );

		echo '<header><h3>' . esc_html( self::kind_label( (string) $latest['kind'] ) ) . '</h3>';
		PanelKit::print_badge( self::status_label( $status ), self::status_tone( $status ) );
		echo '</header>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: number of objects of the operation, 2: number of objects written, 3: time of its last change */
				__( '%1$d objects, %2$d written, last change %3$s.', 'magnero-seo' ),
				$objects,
				$applied,
				PanelKit::time( (int) $latest['updated'] )
			)
		) . '</p>';

		$this->print_progress( 'magneroseo-port-latest-progress', $applied, $objects );

		echo '<p class="magneroseo-actions"><a class="button button-secondary" href="' . esc_url(
			$this->url(
				array(
					'view' => 'operation',
					'op'   => (string) $latest['id'],
				)
			)
		) . '">' . esc_html__( 'Open the operation', 'magnero-seo' ) . '</a></p></div>';
	}

	/**
	 * The import of a settings file: the form that previews it.
	 *
	 * @param bool $can Whether the person may use the settings file.
	 */
	private function render_bundle_import( bool $can ): void {
		echo '<div class="magneroseo-card" id="magneroseo-port-bundle-import"><header><h3>' . esc_html__( 'Import a settings file', 'magnero-seo' ) . '</h3></header>';

		if ( ! $can ) {
			Ui::state( 'locked', __( 'You are not allowed to use the settings file', 'magnero-seo' ), Code::message( Code::NOT_PERMITTED ), '', '', true );
			echo '</div>';

			return;
		}

		echo '<p class="description">' . esc_html__( 'A file that holds only what earlier releases wrote is still written and read in that same format (version 1); a file that holds the choices of those three modules is version 2 and needs this release or a later one to be read. An import reads the whole file first and refuses it entirely when anything in it is not valid, then shows what would change, what stays as you set it and what was not copied.', 'magnero-seo' ) . '</p>';

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_bundle_preview' );
		echo '<p><label for="magneroseo-port-bundle-file">' . esc_html__( 'Settings file to import', 'magnero-seo' ) . '</label> <input type="file" id="magneroseo-port-bundle-file" name="magneroseo_bundle" accept=".json,application/json" /> ';
		echo '<label for="magneroseo-port-bundle-mode">' . esc_html__( 'A setting that already has a value', 'magnero-seo' ) . '</label> <select id="magneroseo-port-bundle-mode" name="mode"><option value="keep">' . esc_html__( 'Keep it', 'magnero-seo' ) . '</option><option value="overwrite">' . esc_html__( 'Replace it', 'magnero-seo' ) . '</option></select> ';
		submit_button( __( 'Preview the import', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-port-bundle-preview-submit' ) );
		echo '</p></form></div>';
	}

	/**
	 * The download of the settings file.
	 *
	 * @param bool $can Whether the person may use the settings file.
	 */
	private function render_bundle_export( bool $can ): void {
		echo '<div class="magneroseo-card" id="magneroseo-port-bundle-export"><header><h3>' . esc_html__( 'Settings file', 'magnero-seo' ) . '</h3></header>';

		if ( ! $can ) {
			Ui::state( 'locked', __( 'You are not allowed to use the settings file', 'magnero-seo' ), Code::message( Code::NOT_PERMITTED ), '', '', true );
			echo '</div>';

			return;
		}

		echo '<p class="description">' . esc_html__( 'One versioned file of what you configured: the settings, the 404 monitor, the Local SEO and shop preferences, the template library of the advanced schema, the redirect rules and, when they are stored on this site, the portable choices of the technical module (robots, previous and next links, image text, attachment pages, feeds), of the link checker (the pause between two requests to one site) and of the news, video and podcast outputs (their post types and publishing choices). It never holds a secret, a token, a password, the connections or the identity of the site, and it never copies the switch that turns a module on, a verification code, the publisher or podcast channel details or the state of the link checker: those stay as they are on the site that imports the file.', 'magnero-seo' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_bundle_export' );
		echo '<p><input type="checkbox" id="magneroseo-port-bundle-docs" name="documents" value="1" checked="checked" /> <label for="magneroseo-port-bundle-docs">' . esc_html__( 'Include the settings documents (leave it off to continue with the next redirect rules)', 'magnero-seo' ) . '</label> ';
		echo '<label for="magneroseo-port-bundle-after">' . esc_html__( 'Redirect rules after the ID', 'magnero-seo' ) . '</label> <input type="number" class="small-text" id="magneroseo-port-bundle-after" name="after" min="0" value="0" /> ';
		submit_button( __( 'Download the settings file', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-port-bundle-export-submit' ) );
		echo '</p></form></div>';
	}

	/**
	 * The download of a CSV file of the SEO fields of posts or terms.
	 *
	 * @param bool $can Whether the person may use the CSV file.
	 */
	private function render_csv_export( bool $can ): void {
		echo '<div class="magneroseo-card" id="magneroseo-port-csv-export"><header><h3>' . esc_html__( 'CSV file of the SEO fields', 'magnero-seo' ) . '</h3></header>';

		if ( ! $can ) {
			Ui::state( 'locked', __( 'You are not allowed to use the CSV file', 'magnero-seo' ), Code::message( Code::NOT_PERMITTED ), '', '', true );
			echo '</div>';

			return;
		}

		echo '<p class="description">' . esc_html__( 'UTF-8 with a byte order mark; each object is named by its type and its ID. An empty cell leaves the field as it is, the word {unset} unsets it, and a cell that a spreadsheet could read as a formula starts with one apostrophe (the import takes it away again). Only the rows you may edit are exported and imported, at most a thousand rows and half a megabyte at a time.', 'magnero-seo' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_csv_export' );
		echo '<p><label for="magneroseo-port-csv-kind">' . esc_html__( 'Export', 'magnero-seo' ) . '</label> <select id="magneroseo-port-csv-kind" name="kind">';

		foreach ( $this->support->post_types() as $post_type ) {
			echo '<option value="post:' . esc_attr( $post_type ) . '">' . esc_html( $post_type ) . '</option>';
		}

		foreach ( $this->support->taxonomies() as $taxonomy ) {
			echo '<option value="term:' . esc_attr( $taxonomy ) . '">' . esc_html( $taxonomy ) . '</option>';
		}

		echo '</select> <label for="magneroseo-port-csv-after">' . esc_html__( 'After the ID', 'magnero-seo' ) . '</label> <input type="number" class="small-text" id="magneroseo-port-csv-after" name="after" min="0" value="0" /> ';
		echo '<label for="magneroseo-port-csv-rows">' . esc_html__( 'Rows', 'magnero-seo' ) . '</label> <input type="number" class="small-text" id="magneroseo-port-csv-rows" name="rows" min="1" max="' . esc_attr( (string) Capacity::CSV_ROWS ) . '" value="' . esc_attr( (string) Capacity::CSV_ROWS ) . '" /> ';
		submit_button( __( 'Download CSV', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-port-csv-export-submit' ) );
		echo '</p></form></div>';
	}

	/**
	 * The import of a CSV file: the upload, the state of the file that waits, and the forms that preview or discard it.
	 *
	 * @param bool                 $can    Whether the person may use the CSV file.
	 * @param array<string, mixed> $status What Services::csv_status() answered (read by the overview; empty when the person may not use the CSV file).
	 */
	private function render_csv_import( bool $can, array $status ): void {
		echo '<div class="magneroseo-card" id="magneroseo-port-csv-import"><header><h3>' . esc_html__( 'Import a CSV file', 'magnero-seo' ) . '</h3></header>';

		if ( ! $can ) {
			Ui::state( 'locked', __( 'You are not allowed to use the CSV file', 'magnero-seo' ), Code::message( Code::NOT_PERMITTED ), '', '', true );
			echo '</div>';

			return;
		}

		echo '<p class="description">' . esc_html__( 'UTF-8 with a byte order mark; each object is named by its type and its ID. An empty cell leaves the field as it is, the word {unset} unsets it, and a cell that a spreadsheet could read as a formula starts with one apostrophe (the import takes it away again). Only the rows you may edit are exported and imported, at most a thousand rows and half a megabyte at a time.', 'magnero-seo' ) . '</p>';

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_csv_upload' );
		echo '<p><label for="magneroseo-port-csv-file">' . esc_html__( 'CSV file to import', 'magnero-seo' ) . '</label> <input type="file" id="magneroseo-port-csv-file" name="magneroseo_csv" accept=".csv,text/csv" /> ';
		submit_button( __( 'Read the file', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-port-csv-upload-submit' ) );
		echo '</p></form>';

		$upload = isset( $status['status'] ) && 'ok' === $status['status'] ? ( $status['upload'] ?? null ) : null;

		// What the waiting row is, told as it is: a row that is newer, damaged or unreadable is never shown as "nothing waits".
		$this->render_csv_state( $status );

		if ( ! is_array( $upload ) ) {
			echo '</div>';

			return;
		}

		echo '<div class="magneroseo-note"><p>';
		echo esc_html(
			sprintf(
				/* translators: 1: file name, 2: number of rows that can be imported, 3: number of rows of the file that cannot, 4: time the file is dropped */
				__( 'The file %1$s waits: %2$d rows can be imported, %3$d rows were left out. It is kept privately until %4$s.', 'magnero-seo' ),
				'' === $upload['name'] ? '-' : (string) $upload['name'],
				(int) $upload['rows'],
				(int) $upload['error_count'],
				PanelKit::time( (int) $upload['expires'] )
			)
		);
		echo '</p>';

		if ( array() !== $upload['errors'] ) {
			echo '<ul class="magneroseo-list">';

			foreach ( array_slice( $upload['errors'], 0, 20 ) as $error ) {
				echo '<li>' . esc_html(
					sprintf(
						/* translators: 1: line number, 2: reason, 3: column name */
						__( 'Line %1$d: %2$s %3$s', 'magnero-seo' ),
						(int) $error['l'],
						Code::message( (string) $error['c'] ),
						'' === $error['f'] ? '' : '(' . $error['f'] . ')'
					)
				) . '</li>';
			}

			echo '</ul>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_csv_preview' );
		echo '<input type="hidden" name="upload" value="' . esc_attr( (string) $upload['id'] ) . '" /><input type="hidden" name="offset" value="0" />';
		echo '<p><label for="magneroseo-port-csv-mode">' . esc_html__( 'A field that already has a value', 'magnero-seo' ) . '</label> <select id="magneroseo-port-csv-mode" name="mode"><option value="overwrite">' . esc_html__( 'Replace it with the file', 'magnero-seo' ) . '</option><option value="keep">' . esc_html__( 'Keep it', 'magnero-seo' ) . '</option></select> ';
		submit_button( __( 'Preview the first rows', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-port-csv-preview-submit' ) );
		echo '</p></form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_csv_discard' );
		echo '<input type="hidden" name="upload" value="' . esc_attr( (string) $upload['id'] ) . '" /><p>';
		submit_button( __( 'Discard the file', 'magnero-seo' ), 'link-delete', 'submit', false, array( 'id' => 'magneroseo-port-csv-discard-submit' ) );
		echo '</p></form></div></div>';
	}

	/**
	 * The notice of the state of the waiting CSV upload, from the additive "state" of the facade's status. Nothing here writes: a GET shows the state, and the only control is
	 * a form (its own nonce and action, handled by handle_csv_discard()) that discards the EXPIRED upload of the person themself by its identifier, as the facade judges it
	 * again on the snapshot it deletes. Nothing is ever deleted by showing this.
	 *
	 *  - "newer" and "corrupt": the stored upload is kept exactly as it is (nothing of this screen can repair or remove it), and the person is told that a new file is blocked by it;
	 *  - "unavailable": it is not known whether a file waits, and it is not said that none does;
	 *  - "foreign": a file of somebody else waits; no name, no count, no error, no identifier of it is shown, and the file of this person would replace it;
	 *  - "expired": the person's own earlier file is no longer within its time; the form is shown only when the facade gave the identifier of that upload.
	 *
	 * @param array<string, mixed> $status What Services::csv_status() answered.
	 */
	private function render_csv_state( array $status ): void {
		$state = is_string( $status['state'] ?? null ) ? $status['state'] : '';

		$notices = array(
			'newer'       => array( 'warning', __( 'A waiting upload was stored by a newer version of Magnero SEO, or holds data this version does not know. It is kept exactly as it is. A new file cannot be sent in until it is gone, and nothing on this screen can remove it.', 'magnero-seo' ) ),
			'corrupt'     => array( 'warning', __( 'The waiting upload cannot be read as an upload of this version. It is kept exactly as it is. A new file cannot be sent in until it is gone, and nothing on this screen can remove it.', 'magnero-seo' ) ),
			'unavailable' => array( 'warning', __( 'The waiting upload could not be read from the database right now, or it is larger than a read allows, so it is not known whether a file waits. Nothing was changed. Try again later.', 'magnero-seo' ) ),
			'foreign'     => array( 'info', __( 'A file that somebody else sent in is waiting. Its name, its rows and its errors are not shown to you. A file you send in replaces it.', 'magnero-seo' ) ),
			'expired'     => array( 'info', __( 'The file you sent in earlier is no longer within its time, and no preview uses it. It stays stored until it is replaced or discarded.', 'magnero-seo' ) ),
		);

		if ( ! isset( $notices[ $state ] ) ) {
			return;
		}

		echo '<div class="notice notice-' . esc_attr( $notices[ $state ][0] ) . ' inline" role="status"><p>' . esc_html( $notices[ $state ][1] ) . '</p></div>';

		$expired = $status['expired_upload'] ?? null;

		if ( 'expired' !== $state || ! is_array( $expired ) || ! is_string( $expired['id'] ?? null ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $expired['id'] ) ) {
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_csv_discard' );
		echo '<input type="hidden" name="upload" value="' . esc_attr( $expired['id'] ) . '" /><p>';
		submit_button( __( 'Discard the expired file', 'magnero-seo' ), 'link-delete', 'submit', false, array( 'id' => 'magneroseo-port-csv-discard-expired-submit' ) );
		echo '</p></form>';
	}

	/**
	 * The bulk editor: the filters of the list (a GET), the list table with one editable row for every eligible object, and the form that sets one field on every
	 * matching object (a dialog of the page: a card without the script). A GET: nothing here writes; a preview is a POST.
	 *
	 * @param int $user The user.
	 */
	private function render_bulk( int $user ): void {
		echo '<p><a href="' . esc_url( $this->url( array() ) ) . '">' . esc_html__( 'Back', 'magnero-seo' ) . '</a></p>';

		if ( ! $this->services->can( Operation::KIND_BULK, $user ) || ! self::holds_generic_right( Operation::KIND_BULK, $user ) ) {
			Ui::state( 'locked', __( 'You are not allowed to use the bulk editor', 'magnero-seo' ), Code::message( Code::NOT_PERMITTED ) );

			return;
		}

		$kinds = array();

		foreach ( $this->support->post_types() as $post_type ) {
			$kinds[ 'post:' . $post_type ] = $post_type;
		}

		foreach ( $this->support->taxonomies() as $taxonomy ) {
			$kinds[ 'term:' . $taxonomy ] = $taxonomy;
		}

		echo '<div class="magneroseo-card" id="magneroseo-bulk-card"><header><h3>' . esc_html__( 'Bulk editor', 'magnero-seo' ) . '</h3>';

		if ( array() === $kinds ) {
			echo '</header>';
			Ui::state( 'empty', __( 'There is no post type or taxonomy that carries SEO fields.', 'magnero-seo' ), '', '', '', true );
			echo '</div>';

			return;
		}

		$selection = self::selection_request();

		// The whole-list "set one field" control (and its layer, below) belongs to the ordinary list only: a request that names a selection, valid or not, may preview and change the selected rows only.
		if ( $selection['present'] ) {
			echo '</header>';
		} else {
			echo '<p class="magneroseo-actions">';
			Ui::layer_link( self::LAYER . 'bulk-set', __( 'Set one field on every matching object', 'magnero-seo' ) );
			echo '</p></header>';
		}

		$kind = PanelKit::query_choice( 'kind', array_keys( $kinds ) );

		// A named selection is a selection of posts of the one type the link named. Anything else (a value that is not a valid list, a kind that is not a supported post type, a term kind) is an error here:
		// the list never falls back to the whole site for a selection that was asked for.
		if ( $selection['present'] && ( null === $selection['ids'] || ! str_starts_with( $kind, 'post:' ) || PanelKit::query( 'kind' ) !== $kind ) ) {
			Ui::state( 'error', __( 'The selection cannot be shown', 'magnero-seo' ), __( 'The posts named in the link are not a valid selection (at most one hundred distinct post IDs of one supported post type). Nothing is listed and nothing was changed.', 'magnero-seo' ), '', '', true );
			echo '<p class="magneroseo-actions"><a class="button" href="' . esc_url( $this->url( array( 'view' => 'bulk' ) ) ) . '">' . esc_html__( 'Show the whole list', 'magnero-seo' ) . '</a></p></div>';

			return;
		}

		$selected = $selection['present'] ? $selection['ids'] : null;
		$part     = explode( ':', $kind, 2 );
		$type     = 'term' === $part[0] ? Item::OBJECT_TERM : Item::OBJECT_POST;
		$subtype  = (string) ( $part[1] ?? '' );
		$per_page = max( Capacity::BULK_PAGE_MIN, min( Capacity::BULK_PAGE_MAX, PanelKit::query_int( 'per', 20 ) ) );
		$missing  = PanelKit::query_choice( 'missing', array_merge( array( '' ), SeoBulkListTable::EDITABLE ) );
		$after    = PanelKit::query_int( 'after', 0 );

		echo '<p class="description">' . esc_html__( 'Edit the SEO fields of many objects at once. Only objects you may edit are listed, a page at a time (the list never loads the whole site). Nothing is written from here: the changed fields are previewed first, you confirm that exact preview, it is journalled, and it can be taken back field by field. A field that somebody else changed since this page was opened is left as it is and reported.', 'magnero-seo' ) . '</p>';

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( AdminNavigation::SLUG_PREFIX . AdminNavigation::TOOLS ) . '" /><input type="hidden" name="view" value="bulk" />';
		echo '<p><label for="magneroseo-bulk-kind">' . esc_html__( 'List', 'magnero-seo' ) . '</label> ';

		if ( null !== $selected ) {
			// The selection is kept through the filter: the kind is fixed and the IDs travel in a hidden field (rebuilt from the parsed list, never the raw value).
			echo '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '" /><input type="hidden" name="' . esc_attr( self::SELECTION_ARG ) . '" value="' . esc_attr( implode( ',', $selected ) ) . '" /><strong id="magneroseo-bulk-kind">' . esc_html( sprintf( /* translators: 1: post type, 2: number of picked posts */ __( 'Posts: %1$s (%2$d picked)', 'magnero-seo' ), $subtype, count( $selected ) ) ) . '</strong> ';
		} else {
			echo '<select id="magneroseo-bulk-kind" name="kind">';

			foreach ( $kinds as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $value, $kind, false ) . '>' . esc_html( ( str_starts_with( $value, 'term:' ) ? __( 'Terms: ', 'magnero-seo' ) : __( 'Posts: ', 'magnero-seo' ) ) . $label ) . '</option>';
			}

			echo '</select> <label for="magneroseo-bulk-per">' . esc_html__( 'Per page', 'magnero-seo' ) . '</label> <input type="number" class="small-text" id="magneroseo-bulk-per" name="per" min="' . esc_attr( (string) Capacity::BULK_PAGE_MIN ) . '" max="' . esc_attr( (string) Capacity::BULK_PAGE_MAX ) . '" value="' . esc_attr( (string) $per_page ) . '" /> ';
		}

		echo '<label for="magneroseo-bulk-missing">' . esc_html__( 'Only where this field is not set', 'magnero-seo' ) . '</label> <select id="magneroseo-bulk-missing" name="missing"><option value="">' . esc_html__( 'Any', 'magnero-seo' ) . '</option>';

		foreach ( SeoBulkListTable::EDITABLE as $field ) {
			echo '<option value="' . esc_attr( $field ) . '"' . selected( $field, $missing, false ) . '>' . esc_html( $field ) . '</option>';
		}

		echo '</select> ';
		submit_button( __( 'Show', 'magnero-seo' ), 'secondary', '', false, array( 'id' => 'magneroseo-bulk-filter-submit' ) );
		echo '</p></form>';

		$page = null === $selected ? $this->services->bulk_list( $user, $type, $subtype, $after, $per_page, $missing ) : $this->services->bulk_selection( $user, $subtype, $selected );

		// The "missing" filter of a selection narrows the rows that were read (a selection is one bounded read, not a walk).
		if ( null !== $selected && 'ok' === $page['status'] && '' !== $missing ) {
			$page['rows'] = array_values(
				array_filter(
					$page['rows'],
					static fn ( array $row ): bool => '' !== $row['blocked'] || ! isset( $row['doc'][ $missing ] )
				)
			);
		}

		if ( 'ok' !== $page['status'] ) {
			Ui::state( 'error', __( 'The list cannot be shown', 'magnero-seo' ), (string) $page['message'], '', '', true );
			echo '</div>';

			if ( null === $selected ) {
				$this->render_bulk_set_layer( $type, $subtype );
			}

			return;
		}

		if ( array() === $page['rows'] ) {
			Ui::state( 'empty', __( 'No object to show.', 'magnero-seo' ), '', '', '', true );
		} else {
			if ( ! class_exists( 'WP_List_Table', false ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
			}

			$table = new SeoBulkListTable( $page['rows'], $type );

			$table->prepare_items();

			echo '<div id="magneroseo-bulk-rows">';
			Ui::list_tools( 'magneroseo-bulk-rows', __( 'Filter the rows on this page', 'magnero-seo' ) );

			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			PanelKit::print_form_fields( 'magneroseo_port_bulk_edits' );
			echo '<input type="hidden" name="type" value="' . esc_attr( $type ) . '" /><input type="hidden" name="subtype" value="' . esc_attr( $subtype ) . '" />';
			echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'Objects of this page of the list', 'magnero-seo' ) . '">';
			$table->display();
			echo '</div>';
			echo '<p><label for="magneroseo-bulk-edits-mode">' . esc_html__( 'A field that already has a value', 'magnero-seo' ) . '</label> <select id="magneroseo-bulk-edits-mode" name="mode"><option value="overwrite">' . esc_html__( 'Replace it with what I typed', 'magnero-seo' ) . '</option><option value="keep">' . esc_html__( 'Keep it', 'magnero-seo' ) . '</option></select> ';
			submit_button( __( 'Preview the changes', 'magnero-seo' ), 'primary', '', false, array( 'id' => 'magneroseo-bulk-edits-submit' ) );
			echo '</p></form></div>';
		}

		// The list is read a keyset page at a time: there is a place to continue from and no total, so there are two links and no page numbers. A selection is one read and has no pages.
		echo '<p class="magneroseo-actions">';

		if ( null !== $selected ) {
			echo '<a class="button" href="' . esc_url(
				$this->url(
					array(
						'view' => 'bulk',
						'kind' => $kind,
					)
				)
			) . '">' . esc_html__( 'Show the whole list', 'magnero-seo' ) . '</a> ';
		} elseif ( $after > 0 ) {
			echo '<a class="button" href="' . esc_url(
				$this->url(
					array(
						'view'    => 'bulk',
						'kind'    => $kind,
						'per'     => (string) $per_page,
						'missing' => $missing,
					)
				)
			) . '">' . esc_html__( 'First page', 'magnero-seo' ) . '</a> ';
		}

		if ( null === $selected && null !== $page['next'] ) {
			echo '<a class="button" href="' . esc_url(
				$this->url(
					array(
						'view'    => 'bulk',
						'kind'    => $kind,
						'per'     => (string) $per_page,
						'missing' => $missing,
						'after'   => (string) (int) $page['next'],
					)
				)
			) . '">' . esc_html__( 'Next page', 'magnero-seo' ) . '</a>';
		}

		echo '</p>';

		if ( (int) $page['forbidden'] > 0 || (int) $page['unreadable'] > 0 ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: 1: number of objects you may not edit, 2: number of objects whose SEO data cannot be read */ __( 'Not listed or not editable on this page: %1$d objects you may not edit (not named), %2$d objects whose stored SEO data cannot be read safely (shown without fields).', 'magnero-seo' ), (int) $page['forbidden'], (int) $page['unreadable'] ) ) . '</p>';
		}

		echo '</div>';

		if ( null === $selected ) {
			$this->render_bulk_set_layer( $type, $subtype );
		}
	}

	/**
	 * The dialog that sets one field on every matching object of the chosen list (a card on the page without the script). The form is printed whole inside it, outside every other form.
	 *
	 * @param string $type    Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param string $subtype The post type or the taxonomy.
	 */
	private function render_bulk_set_layer( string $type, string $subtype ): void {
		Ui::layer_open( self::LAYER . 'bulk-set', __( 'Set one field on every matching object', 'magnero-seo' ) );

		echo '<p class="description">' . esc_html__( 'Previews one part (at most a hundred objects) of the objects of the chosen list, from the ID you give. When the part is finished, open it and use "Preview the next part": the value is kept privately and the next part starts where this one ended. If nothing in the stretch that was looked at needs a change, the preview is a scan-only one (it writes nothing): confirm it to go on. In "keep" mode only objects that do not have the field set are changed.', 'magnero-seo' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_bulk_set' );
		echo '<input type="hidden" name="type" value="' . esc_attr( $type ) . '" /><input type="hidden" name="subtype" value="' . esc_attr( $subtype ) . '" />';
		echo '<p><label for="magneroseo-bulk-set-field">' . esc_html__( 'Field', 'magnero-seo' ) . '</label> <select id="magneroseo-bulk-set-field" name="field">';

		foreach ( MetaSchema::FIELDS as $field ) {
			echo '<option value="' . esc_attr( $field ) . '">' . esc_html( $field ) . '</option>';
		}

		echo '</select> <label for="magneroseo-bulk-set-value">' . esc_html__( 'Value (true or false for a switch; {unset} unsets)', 'magnero-seo' ) . '</label> <input type="text" class="regular-text" id="magneroseo-bulk-set-value" name="value" value="" /> ';
		echo '<label for="magneroseo-bulk-set-mode">' . esc_html__( 'Mode', 'magnero-seo' ) . '</label> <select id="magneroseo-bulk-set-mode" name="mode"><option value="keep">' . esc_html__( 'Keep what is set', 'magnero-seo' ) . '</option><option value="overwrite">' . esc_html__( 'Replace', 'magnero-seo' ) . '</option></select> ';
		echo '<label for="magneroseo-bulk-set-after">' . esc_html__( 'After the ID', 'magnero-seo' ) . '</label> <input type="number" class="small-text" id="magneroseo-bulk-set-after" name="after" min="0" value="0" /> ';
		submit_button( __( 'Preview this part', 'magnero-seo' ), 'secondary', '', false, array( 'id' => 'magneroseo-bulk-set-submit' ) );
		echo '</p></form>';

		Ui::layer_foot();

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );
	}

	/**
	 * The mapping of one source.
	 *
	 * @param int $user The user.
	 */
	private function render_mapping( int $user ): void {
		$provider = (string) ( PanelKit::query( 'provider' ) ?? '' );
		$mapping  = $this->services->mapping( $user, $provider );

		echo '<p><a href="' . esc_url( $this->url( array() ) ) . '">' . esc_html__( 'Back', 'magnero-seo' ) . '</a></p>';

		if ( 'ok' !== $mapping['status'] ) {
			Ui::state( 'error', __( 'The mapping cannot be shown', 'magnero-seo' ), (string) $mapping['message'] );

			return;
		}

		echo '<div class="magneroseo-card" id="magneroseo-port-mapping"><span class="magneroseo-eyebrow">' . esc_html__( 'Step 1 · Source', 'magnero-seo' ) . '</span><h3>' . esc_html( (string) $mapping['label'] );
		Ui::tip( __( 'What each stored value of the source becomes. "Converted" says the value is changed on the way and how; "Not imported" is a loss that every preview reports, never a silent drop.', 'magnero-seo' ), (string) $mapping['label'], 'magneroseo-port-mapping-about' );
		echo '</h3>';

		Ui::list_tools( 'magneroseo-port-mapping-table', __( 'Filter the rows on this page', 'magnero-seo' ) );
		Ui::table_open( __( 'Parts of the settings file', 'magnero-seo' ), 'magneroseo-port-mapping-table' );
		echo '<thead><tr><th>' . esc_html__( 'Part', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Stored as', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Becomes', 'magnero-seo' ) . '</th><th>' . esc_html__( 'How', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Note', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $mapping['rows'] as $row ) {
			echo '<tr><td>' . esc_html( $row['scope'] ) . '</td><td><code>' . esc_html( $row['source'] ) . '</code></td><td>' . esc_html( $row['target'] ) . '</td><td>' . esc_html( $row['kind'] ) . '</td><td>' . esc_html( $row['note'] ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '</div>';
	}

	/**
	 * The operations and the short history, and the dialog that says how an operation runs.
	 *
	 * @param array<string, mixed> $answer  What Services::operations() answered.
	 * @param array<string, mixed> $history What Services::history() answered.
	 */
	private function render_operations( array $answer, array $history ): void {
		echo '<div class="magneroseo-card" id="magneroseo-port-operations"><header><h3>' . esc_html__( 'Operations', 'magnero-seo' ) . '</h3><p class="magneroseo-actions">';
		Ui::layer_link( self::LAYER . 'queue', __( 'How operations run', 'magnero-seo' ) );
		echo '</p></header>';

		if ( array() === ( $answer['operations'] ?? array() ) ) {
			Ui::state( 'empty', __( 'There is no operation yet.', 'magnero-seo' ), __( 'A preview of an import, a CSV file, a bulk edit or a restore is listed here once it is made.', 'magnero-seo' ), '', '', true );
		} else {
			Ui::list_tools( 'magneroseo-port-operations-table', __( 'Filter the operations on this page', 'magnero-seo' ) );
			Ui::table_open( __( 'Operations', 'magnero-seo' ), 'magneroseo-port-operations-table' );
			echo '<thead><tr><th>' . esc_html__( 'Kind', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Source', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Status', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Objects', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Written', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Updated', 'magnero-seo' ) . '</th><th></th></tr></thead><tbody>';

			foreach ( $answer['operations'] as $operation ) {
				$counts = $operation['counts'];
				$status = (string) $operation['status'];

				echo '<tr><td>' . esc_html( self::kind_label( (string) $operation['kind'] ) ) . '</td><td>' . esc_html( '' === $operation['provider'] ? '-' : Provider::label( (string) $operation['provider'] ) ) . '</td><td>';
				PanelKit::print_badge( self::status_label( $status ), self::status_tone( $status ) );
				echo '</td><td>' . esc_html( (string) $counts['objects'] ) . '</td><td>' . esc_html( (string) $counts['applied'] ) . '</td><td>' . esc_html( PanelKit::time( (int) $operation['updated'] ) ) . '</td>';
				echo '<td><a href="' . esc_url(
					$this->url(
						array(
							'view' => 'operation',
							'op'   => (string) $operation['id'],
						)
					)
				) . '">' . esc_html__( 'Open', 'magnero-seo' ) . '</a></td></tr>';
			}

			echo '</tbody>';
			Ui::table_close();
		}

		echo '</div>';

		$this->render_history( $history );
		$this->render_queue_layer();
	}

	/**
	 * The short history of the finished operations (counts and words only).
	 *
	 * @param array<string, mixed> $history What Services::history() answered.
	 */
	private function render_history( array $history ): void {
		if ( 'ok' !== $history['status'] ) {
			echo '<div class="magneroseo-card" id="magneroseo-port-history">';
			Ui::state( 'error', __( 'The history cannot be shown', 'magnero-seo' ), (string) $history['message'], '', '', true );
			echo '</div>';

			return;
		}

		if ( array() === $history['history'] ) {
			return;
		}

		echo '<div class="magneroseo-card" id="magneroseo-port-history"><header><h3>' . esc_html__( 'History', 'magnero-seo' ) . '</h3></header>';
		Ui::table_open( __( 'History of the operations', 'magnero-seo' ) );
		echo '<thead><tr><th>' . esc_html__( 'Time', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Kind', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Status', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Objects', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Written', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Uncertain', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Left as it was', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Taken back', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Given up', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( array_slice( $history['history'], 0, 25 ) as $entry ) {
			echo '<tr><td>' . esc_html( PanelKit::time( (int) $entry['t'] ) ) . '</td><td>' . esc_html( self::kind_label( (string) $entry['k'] ) ) . '</td><td>' . esc_html( self::status_label( (string) $entry['s'] ) ) . '</td><td>' . esc_html( (string) $entry['n'] ) . '</td><td>' . esc_html( (string) $entry['w'] ) . '</td><td>' . esc_html( (string) $entry['x'] ) . '</td><td>' . esc_html( (string) $entry['c'] ) . '</td><td>' . esc_html( (string) $entry['u'] ) . '</td><td>' . esc_html( (string) $entry['r'] ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '</div>';
	}

	/**
	 * The dialog that says how an operation runs: only limits and rules that the code of the portability family really has.
	 */
	private function render_queue_layer(): void {
		Ui::layer_open( self::LAYER . 'queue', __( 'How operations run', 'magnero-seo' ) );

		echo '<ul class="magneroseo-list">';
		echo '<li>' . esc_html( sprintf( /* translators: %d: most objects of one operation */ __( 'An operation holds at most %d objects. A larger job is a series of operations, each with its own preview, confirmation and journal.', 'magnero-seo' ), Capacity::OBJECTS ) ) . '</li>';
		echo '<li>' . esc_html( sprintf( /* translators: 1: objects written together, 2: seconds one request works */ __( 'Objects are written %1$d at a time. One request works for at most %2$d seconds, saves its place and stops; "Resume" continues from that place.', 'magnero-seo' ), Capacity::BATCH, Capacity::RUN_BUDGET ) ) . '</li>';
		echo '<li>' . esc_html( sprintf( /* translators: %d: hours a preview may be confirmed */ __( 'A preview can be confirmed for %d hours. After that it is not run.', 'magnero-seo' ), intdiv( Capacity::PREVIEW_TTL, 3600 ) ) ) . '</li>';
		echo '<li>' . esc_html__( 'Every operation has its own journal, so a rollback takes back only the fields that operation wrote, and only while they still hold the value it wrote.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html( sprintf( /* translators: %d: most operations kept at once */ __( 'At most %d operations are kept at once.', 'magnero-seo' ), Capacity::SLOTS ) ) . '</li>';
		echo '</ul>';

		Ui::layer_foot();

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );
	}

	/**
	 * The details of one operation: one card (state, numbers, progress, the preview), the controls its state allows, and the layers of its steps.
	 *
	 * @param int    $user The user.
	 * @param string $id   The operation id.
	 */
	private function render_operation( int $user, string $id ): void {
		$found = $this->services->operation( $user, $id );
		$op    = $found['operation'];

		echo '<p><a href="' . esc_url( $this->url( array() ) ) . '">' . esc_html__( 'Back', 'magnero-seo' ) . '</a></p>';

		if ( ! is_array( $op ) ) {
			Ui::state( 'error', __( 'This operation cannot be shown', 'magnero-seo' ), (string) $found['message'] );

			return;
		}

		$counts  = (array) $op['counts'];
		$status  = (string) $op['status'];
		$can     = (array) $op['can'];
		$items   = (array) $op['items'];
		$objects = (int) $counts['objects'];
		$applied = (int) $counts['applied'];

		echo '<div class="magneroseo-card" id="magneroseo-port-operation"><span class="magneroseo-eyebrow">' . esc_html__( 'Step 2 · Review and apply', 'magnero-seo' ) . '</span>';
		echo '<header><h3>' . esc_html( sprintf( /* translators: 1: kind of operation, 2: its status */ __( 'Operation: %1$s (%2$s)', 'magnero-seo' ), self::kind_label( (string) $op['kind'] ), self::status_label( $status ) ) ) . '</h3>';
		PanelKit::print_badge( self::status_label( $status ), self::status_tone( $status ) );
		echo '</header>';

		if ( '' !== $op['code'] ) {
			echo '<p class="description">' . esc_html( (string) $op['message'] ) . '</p>';
		}

		$this->print_progress( 'magneroseo-port-progress', $applied, $objects );

		Ui::metrics_open();
		Ui::metric( __( 'Objects', 'magnero-seo' ), (string) $objects );
		Ui::metric( __( 'Written', 'magnero-seo' ), (string) $applied, '', $applied > 0 ? 'success' : '' );
		Ui::metric( __( 'Uncertain', 'magnero-seo' ), (string) (int) $counts['uncertain'], __( 'A write that may have happened and could not be judged.', 'magnero-seo' ), (int) $counts['uncertain'] > 0 ? 'warning' : '' );
		Ui::metric( __( 'Left as they were', 'magnero-seo' ), (string) (int) $counts['conflict'], __( 'They changed since the preview.', 'magnero-seo' ), (int) $counts['conflict'] > 0 ? 'warning' : '' );
		Ui::metric( __( 'Blocked', 'magnero-seo' ), (string) (int) $counts['blocked'], '', (int) $counts['blocked'] > 0 ? 'warning' : '' );
		Ui::metric( __( 'Failed', 'magnero-seo' ), (string) (int) $counts['failed'], '', (int) $counts['failed'] > 0 ? 'danger' : '' );
		Ui::metric( __( 'Taken back', 'magnero-seo' ), (string) ( (int) $counts['undone'] + (int) $counts['undo_partial'] ) );
		Ui::metric( __( 'Rollback given up', 'magnero-seo' ), (string) (int) $counts['released'] );

		if ( (int) $op['hidden'] > 0 ) {
			Ui::metric( __( 'Not shown to you', 'magnero-seo' ), (string) (int) $op['hidden'], __( 'Objects you may not see.', 'magnero-seo' ) );
		}

		Ui::metrics_close();

		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: objects, 2: written, 3: uncertain, 4: conflicts, 5: blocked, 6: failed, 7: taken back, 8: given up, 9: hidden */
				__( 'Objects: %1$d. Written: %2$d. Uncertain (a write that may have happened and could not be judged): %3$d. Left as they were because they changed: %4$d. Blocked: %5$d. Failed: %6$d. Taken back: %7$d. Rollback given up: %8$d. Objects you may not see: %9$d.', 'magnero-seo' ),
				$objects,
				$applied,
				(int) $counts['uncertain'],
				(int) $counts['conflict'],
				(int) $counts['blocked'],
				(int) $counts['failed'],
				(int) $counts['undone'] + (int) $counts['undo_partial'],
				(int) $counts['released'],
				(int) $op['hidden']
			)
		) . '</p>';

		foreach ( (array) ( $found['warnings'] ?? array() ) as $warning ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( (string) $warning['message'] ) . '</p></div>';
		}

		$this->render_request( (array) $op['request'] );
		$this->render_scan_note( $op );

		echo '<div class="magneroseo-actions">';

		if ( array() !== $items ) {
			$this->opener( 'journal', __( 'Open the journal', 'magnero-seo' ), 'button button-secondary' );
		}

		if ( ! empty( $can['confirm'] ) ) {
			$this->opener( 'confirm', __( 'Confirm this preview and run it', 'magnero-seo' ), 'button button-primary' );
		}

		if ( ! empty( $can['resume'] ) ) {
			$this->simple_form( 'magneroseo_port_resume', (string) $op['id'], __( 'Resume', 'magnero-seo' ), 'secondary' );
		}

		if ( ! empty( $can['cancel'] ) ) {
			$this->simple_form( 'magneroseo_port_cancel', (string) $op['id'], __( 'Cancel', 'magnero-seo' ), 'secondary' );
		}

		if ( ! empty( $can['rollback'] ) ) {
			$this->opener( 'rollback', __( 'Take back what this operation wrote', 'magnero-seo' ), 'button button-secondary' );
		}

		if ( ! empty( $can['release'] ) ) {
			$this->opener( 'release', __( 'Give up the rollback', 'magnero-seo' ), 'button button-link-delete' );
		}

		echo '</div></div>';

		$this->render_next( $op );

		// The layers of the steps. Each is a card on the page without the script; the one that owns the notice of this request (or the one the address "check=1" asks for) is opened by the marker.
		$check = '1' === ( PanelKit::query( 'check' ) ?? '' );
		$open  = '' !== $this->owner ? $this->owner : ( $check ? 'rollback' : '' );
		$shown = array();

		if ( array() !== $items ) {
			$this->render_journal_layer( $items );
			$shown[] = 'journal';
		}

		if ( ! empty( $can['confirm'] ) ) {
			$this->render_confirm_layer( $op );
			$shown[] = 'confirm';
		}

		$checked = false;

		if ( ! empty( $can['rollback'] ) ) {
			$checked = $this->render_rollback_layer( $user, $op, $check );
			$shown[] = 'rollback';
		}

		if ( ! empty( $can['release'] ) ) {
			$this->render_release_layer( (string) $op['id'] );
			$shown[] = 'release';
		}

		if ( '' !== $open && in_array( $open, $shown, true ) ) {
			echo '<span hidden data-magneroseo-initial-layer="' . esc_attr( self::LAYER . $open ) . '"></span>';
		}

		// The check of a rollback is a read the address can ask for; when the rollback layer is not on the page, the check is printed here instead, once.
		if ( $check && ! $checked ) {
			echo '<div class="magneroseo-card" id="magneroseo-port-rollback-check">';
			$this->render_rollback_check( $user, (string) $op['id'] );
			echo '</div>';
		}
	}

	/**
	 * A progress bar of what was written, with its words. It says only the two numbers of the operation, and nothing when the operation holds no object.
	 *
	 * @param string $id      Element id.
	 * @param int    $applied Objects written.
	 * @param int    $objects Objects of the operation.
	 */
	private function print_progress( string $id, int $applied, int $objects ): void {
		if ( $objects < 1 ) {
			return;
		}

		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( sprintf( /* translators: 1: number of objects written, 2: number of objects of the operation */ __( 'Written: %1$d of %2$d objects', 'magnero-seo' ), $applied, $objects ) ) . '</label> <progress id="' . esc_attr( $id ) . '" max="' . esc_attr( (string) $objects ) . '" value="' . esc_attr( (string) min( $applied, $objects ) ) . '"></progress></p>';
	}

	/**
	 * What opens a layer of this screen: the link to it where it stands on the page (which the script hides) and the button that opens it as a layer.
	 *
	 * @param string $key     The name of the layer (the end of its id).
	 * @param string $label   Words of the link and of the button.
	 * @param string $classes Classes of the button.
	 */
	private function opener( string $key, string $label, string $classes ): void {
		echo '<a class="magneroseo-link" href="#' . esc_attr( self::LAYER . $key ) . '" data-magneroseo-fallback>' . esc_html( $label ) . '</a>';
		Ui::layer_button( self::LAYER . $key, $label, $classes );
	}

	/**
	 * Prints the notice of this request inside a layer, when that layer is the one that owns it.
	 *
	 * @param string $key The name of the layer.
	 */
	private function layer_notice( string $key ): void {
		if ( $key === $this->owner ) {
			$this->print_notice();
		}
	}

	/**
	 * The journal of the operation (the objects the person may see), a dialog.
	 *
	 * @param array<int, array<string, mixed>> $items The visible items.
	 */
	private function render_journal_layer( array $items ): void {
		Ui::layer_open( self::LAYER . 'journal', __( 'Operation journal', 'magnero-seo' ) );

		$this->render_items( $items );

		Ui::layer_foot();

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );
	}

	/**
	 * The confirmation of the exact preview, a dialog: the form carries the digest and the revision of the preview that was read for this very page.
	 *
	 * @param array<string, mixed> $op The projection of the operation.
	 */
	private function render_confirm_layer( array $op ): void {
		$counts = (array) $op['counts'];

		Ui::layer_open( self::LAYER . 'confirm', __( 'Confirm this preview', 'magnero-seo' ) );

		$this->layer_notice( 'confirm' );

		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: number of objects of the preview, 2: revision of the preview, 3: hours the preview can be confirmed */
				__( 'This runs exactly the preview on this page: %1$d objects, as they were read in revision %2$d. If anything about the preview changed meanwhile, the confirmation is refused and nothing is written. A preview can be confirmed for %3$d hours.', 'magnero-seo' ),
				(int) $counts['objects'],
				(int) $op['revision'],
				intdiv( Capacity::PREVIEW_TTL, 3600 )
			)
		) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_confirm' );
		echo '<input type="hidden" name="op" value="' . esc_attr( (string) $op['id'] ) . '" /><input type="hidden" name="digest" value="' . esc_attr( (string) $op['digest'] ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $op['revision'] ) . '" /><p>';
		submit_button( __( 'Confirm this preview and run it', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => 'magneroseo-port-confirm-submit' ) );
		echo '</p></form>';

		Ui::layer_foot();

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );
	}

	/**
	 * The rollback, a dialog: what it takes back, the check of what it would do now (a read: the link reloads the page and the page opens this layer) and the one button.
	 *
	 * @param int                  $user  The user.
	 * @param array<string, mixed> $op    The projection of the operation.
	 * @param bool                 $check Whether the address asked for the check.
	 * @return bool Whether the check was printed in the dialog.
	 */
	private function render_rollback_layer( int $user, array $op, bool $check ): bool {
		$id = (string) $op['id'];

		Ui::layer_open( self::LAYER . 'rollback', __( 'Take back what this operation wrote', 'magnero-seo' ) );

		$this->layer_notice( 'rollback' );

		echo '<p>' . esc_html__( 'Takes back only the fields that still hold the value this operation wrote. A field that was changed since is left as it is and reported; nothing is forced.', 'magnero-seo' ) . '</p>';

		if ( $check ) {
			$this->render_rollback_check( $user, $id );
		} else {
			echo '<p><a href="' . esc_url(
				$this->url(
					array(
						'view'  => 'operation',
						'op'    => $id,
						'check' => '1',
					)
				)
			) . '">' . esc_html__( 'Check what a rollback would do', 'magnero-seo' ) . '</a></p>';
		}

		$this->simple_form( 'magneroseo_port_rollback', $id, __( 'Take back what this operation wrote', 'magnero-seo' ), 'secondary' );

		Ui::layer_foot();

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );

		return $check;
	}

	/**
	 * The release of the rollback, a dialog: the person says on purpose that they give it up.
	 *
	 * @param string $id The operation id.
	 */
	private function render_release_layer( string $id ): void {
		Ui::layer_open( self::LAYER . 'release', __( 'Give up the rollback', 'magnero-seo' ) );

		$this->layer_notice( 'release' );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_release' );
		echo '<input type="hidden" name="op" value="' . esc_attr( $id ) . '" /><p><input type="checkbox" id="magneroseo-port-release-confirm" name="confirm" value="1" /> <label for="magneroseo-port-release-confirm">' . esc_html__( 'I give up the rollback of this operation. What it wrote stays as it is, and it is not counted as taken back.', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Give up the rollback', 'magnero-seo' ), 'link-delete', 'submit', false, array( 'id' => 'magneroseo-port-release-submit' ) );
		echo '</p></form>';

		Ui::layer_foot();

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );
	}

	/**
	 * The summary of what was asked for and found (counts and words; values of settings only where the operation is about settings).
	 *
	 * @param array<string, mixed> $request The request summary of the operation.
	 */
	private function render_request( array $request ): void {
		if ( 'redirectcsv' === ( $request['op'] ?? null ) ) {
			$this->render_redirect_file( $request );
		}

		$stats = $request['stats'] ?? array();

		if ( is_array( $stats ) && array() !== $stats ) {
			echo '<h4>' . esc_html__( 'What was found', 'magnero-seo' ) . '</h4><ul class="magneroseo-list">';

			foreach ( $stats as $name => $value ) {
				if ( is_array( $value ) ) {
					foreach ( $value as $word => $count ) {
						echo '<li>' . esc_html( (string) $name . ' / ' . (string) $word . ': ' . ( is_scalar( $count ) ? (string) $count : '' ) ) . '</li>';
					}

					continue;
				}

				echo '<li>' . esc_html( (string) $name . ': ' . ( is_scalar( $value ) ? (string) $value : '' ) ) . '</li>';
			}

			echo '</ul>';
		}

		$sections = $request['sections'] ?? array();

		if ( is_array( $sections ) && array() !== $sections ) {
			echo '<h4>' . esc_html__( 'Parts of the file', 'magnero-seo' ) . '</h4>';

			if ( isset( $request['version'] ) && is_int( $request['version'] ) ) {
				echo '<p class="description">' . esc_html( sprintf( /* translators: %d: version of the settings file */ __( 'Settings file format: version %d.', 'magnero-seo' ), $request['version'] ) ) . '</p>';
			}

			echo '<ul class="magneroseo-list">';

			foreach ( $sections as $name => $status ) {
				echo '<li><code>' . esc_html( (string) $name ) . '</code>: ' . esc_html( self::section_state( (string) $status ) ) . '</li>';
			}

			echo '</ul>';
		}

		$changes = $request['changes'] ?? array();

		if ( is_array( $changes ) && array() !== $changes ) {
			echo '<h4>' . esc_html__( 'Settings that would change', 'magnero-seo' ) . '</h4>';
			Ui::table_open( __( 'Settings that would change', 'magnero-seo' ) );
			echo '<thead><tr><th>' . esc_html__( 'Setting', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Now', 'magnero-seo' ) . '</th><th>' . esc_html__( 'After', 'magnero-seo' ) . '</th></tr></thead><tbody>';

			foreach ( $changes as $change ) {
				echo '<tr><td><code>' . esc_html( (string) ( $change['f'] ?? '' ) ) . '</code></td><td>' . esc_html( self::show( $change['b'] ?? null ) ) . '</td><td>' . esc_html( self::show( $change['a'] ?? null ) ) . '</td></tr>';
			}

			echo '</tbody>';
			Ui::table_close();

			if ( ! empty( $request['more'] ) ) {
				echo '<p class="description">' . esc_html( sprintf( /* translators: %d: number of settings left out of the list */ __( 'And %d more settings that are not listed here.', 'magnero-seo' ), (int) $request['more'] ) ) . '</p>';
			}
		}

		$kept = $request['kept'] ?? array();

		if ( is_array( $kept ) && array() !== $kept ) {
			echo '<h4>' . esc_html__( 'Kept as you set them', 'magnero-seo' ) . '</h4><ul class="magneroseo-list">';

			foreach ( array_slice( $kept, 0, 50 ) as $path ) {
				echo '<li><code>' . esc_html( (string) $path ) . '</code></li>';
			}

			echo '</ul>';
		}

		$errors = $request['errors'] ?? array();

		if ( is_array( $errors ) && array() !== $errors ) {
			echo '<h4>' . esc_html__( 'Left out', 'magnero-seo' ) . '</h4><ul class="magneroseo-list">';

			foreach ( array_slice( $errors, 0, 50 ) as $error ) {
				$where = isset( $error['l'] ) ? sprintf( /* translators: %d: line */ __( 'line %d', 'magnero-seo' ), (int) $error['l'] ) : sprintf( /* translators: %d: object ID */ __( 'object %d', 'magnero-seo' ), (int) ( $error['id'] ?? 0 ) );

				echo '<li>' . esc_html( $where . ': ' . Code::message( (string) ( $error['c'] ?? '' ) ) . ( '' === ( $error['f'] ?? '' ) ? '' : ' (' . (string) $error['f'] . ')' ) ) . '</li>';
			}

			echo '</ul>';
		}

		$refused = $request['refused'] ?? array();

		if ( is_array( $refused ) && array() !== $refused ) {
			echo '<h4>' . esc_html__( 'Fields that are not restored', 'magnero-seo' ) . '</h4><ul class="magneroseo-list">';

			foreach ( $refused as $field ) {
				echo '<li>' . esc_html( (string) ( $field['f'] ?? '' ) . ': ' . Code::message( (string) ( $field['c'] ?? '' ) ) ) . '</li>';
			}

			echo '</ul>';
		}

		$ignored = $request['ignored'] ?? array();

		if ( is_array( $ignored ) && array() !== $ignored ) {
			echo '<h4>' . esc_html__( 'Not copied from the file', 'magnero-seo' ) . '</h4><ul class="magneroseo-list">';

			foreach ( $ignored as $note ) {
				echo '<li>' . esc_html( (string) ( $note['field'] ?? '' ) . ' ' . Code::message( (string) ( $note['code'] ?? '' ) ) ) . '</li>';
			}

			echo '</ul>';
		}
	}

	/**
	 * The file a redirect import part was taken from: its plain name, the records this part holds out of the file, and what the file itself lost.
	 *
	 * Only the values of the projected request are shown (each one already checked by the view and escaped here); the stored upload and the operation are not read again, nothing is counted
	 * here and the link only leads back to the Redirects screen, where the stored file's own issues are listed. The rejected records of the file are told apart from the rules this part skipped
	 * (the "skipped" counter below), and never added to it.
	 *
	 * @param array<string, mixed> $request The projected request summary of the operation.
	 */
	private function render_redirect_file( array $request ): void {
		$name   = isset( $request['file'] ) && is_string( $request['file'] ) ? $request['file'] : '';
		$first  = isset( $request['offset'] ) && is_int( $request['offset'] ) ? $request['offset'] : null;
		$last   = isset( $request['next_row'] ) && is_int( $request['next_row'] ) ? $request['next_row'] : null;
		$total  = isset( $request['file_rows'] ) && is_int( $request['file_rows'] ) ? $request['file_rows'] : null;
		$errors = isset( $request['file_errors'] ) && is_int( $request['file_errors'] ) ? $request['file_errors'] : null;

		echo '<h4>' . esc_html__( 'The rule file', 'magnero-seo' ) . '</h4><ul class="magneroseo-list">';

		if ( '' !== $name ) {
			echo '<li>' . esc_html( sprintf( /* translators: %s: plain name of the uploaded file */ __( 'File: %s', 'magnero-seo' ), $name ) ) . '</li>';
		}

		if ( null !== $first && null !== $last && null !== $total && $first < $last && $last <= $total ) {
			echo '<li>' . esc_html(
				sprintf(
					/* translators: 1: number of the first accepted record of this part, 2: number of the last accepted record of this part, 3: number of accepted records of the file */
					__( 'This part holds accepted records %1$d to %2$d of %3$d.', 'magnero-seo' ),
					$first + 1,
					$last,
					$total
				)
			) . '</li>';
		}

		if ( null !== $errors ) {
			echo '<li>' . esc_html(
				sprintf(
					/* translators: %d: number of records the file itself lost when it was read */
					_n( '%d record of the file was rejected when it was read. It is not part of any part and is not counted as skipped below.', '%d records of the file were rejected when it was read. They are not part of any part and are not counted as skipped below.', $errors, 'magnero-seo' ),
					$errors
				)
			) . '</li>';
		}

		echo '</ul>';
		echo '<p class="description"><a href="' . esc_url( PanelKit::url( AdminNavigation::SLUG_PREFIX . 'redirects', array() ) . '#magneroseo-redirect-csv' ) . '">' . esc_html__( 'Open the Redirects screen for the issues of the stored file', 'magnero-seo' ) . '</a></p>';
	}

	/**
	 * The items the person may see.
	 *
	 * @param array<int, array<string, mixed>> $items The visible items.
	 */
	public static function render_items( array $items ): void {
		if ( array() === $items ) {
			return;
		}

		echo '<h4>' . esc_html__( 'Objects', 'magnero-seo' ) . '</h4>';
		Ui::list_tools( 'magneroseo-port-items', __( 'Filter the objects on this page', 'magnero-seo' ) );
		Ui::table_open( __( 'Objects of the preview', 'magnero-seo' ), 'magneroseo-port-items' );
		echo '<thead><tr><th>#</th><th>' . esc_html__( 'Object', 'magnero-seo' ) . '</th><th>' . esc_html__( 'State', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Rollback', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Fields', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $items as $item ) {
			$what = Item::OBJECT_SITE === $item['object_type'] ? (string) $item['key'] : ( (string) $item['object_type'] . ' ' . ( (int) $item['object_id'] > 0 ? '#' . (int) $item['object_id'] : '' ) );

			echo '<tr><td>' . esc_html( (string) $item['index'] ) . '</td><td>' . esc_html( trim( $what . ' (' . (string) $item['target'] . ')' ) ) . '</td><td>' . esc_html( (string) $item['state'] . ( '' === $item['code'] ? '' : ' - ' . (string) $item['message'] ) ) . '</td><td>' . esc_html( (string) $item['undo'] ) . '</td><td>';

			foreach ( (array) $item['fields'] as $field ) {
				echo '<details class="magneroseo-details"><summary>' . esc_html( (string) $field['field'] ) . ( '' === $field['undo'] ? '' : ' - ' . esc_html( (string) $field['undo'] ) ) . '</summary><p>' . esc_html__( 'Before:', 'magnero-seo' ) . ' <code>' . esc_html( self::show( $field['before'] ) ) . '</code><br />' . esc_html__( 'After:', 'magnero-seo' ) . ' <code>' . esc_html( self::show( $field['after'] ) ) . '</code></p></details>';
			}

			foreach ( (array) $item['losses'] as $loss ) {
				echo '<p class="description">' . esc_html( (string) $loss['message'] . ( '' === $loss['field'] ? '' : ' (' . (string) $loss['field'] . ( '' === $loss['detail'] ? '' : ': ' . (string) $loss['detail'] ) . ')' ) ) . '</p>';
			}

			echo '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
	}

	/**
	 * What a SCAN-ONLY part of a bulk "set" is, said before its controls: it looked at objects and found nothing to write, so it holds no object and writes nothing; the counts are
	 * what was looked at, what needed no change and what could not be changed (refused: not written, not retried, and a reason to stop and read). Confirming it writes nothing: it only
	 * records that you saw these counts and lets the next part go on from where this one ended. Cancelling drops it. A GET: nothing here writes.
	 *
	 * @param array<string, mixed> $op The projection of the operation.
	 */
	private function render_scan_note( array $op ): void {
		$proceed = (array) ( $op['proceed'] ?? array() );

		if ( empty( $proceed['scan'] ) ) {
			return;
		}

		// A scan-only part of a source import, a redirect import or a CSV file: the same note, in the unit of its family (objects, source rules or rows of the file).
		if ( Operation::KIND_BULK !== (string) ( $op['kind'] ?? '' ) ) {
			echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Scan only: nothing is written in this part.', 'magnero-seo' ) . '</strong> ' . esc_html( self::import_scan_text( (string) ( $op['kind'] ?? '' ), (int) ( $proceed['looked_at'] ?? 0 ), (int) ( $proceed['unchanged'] ?? 0 ), (int) ( $proceed['refused'] ?? 0 ) ) ) . '</p></div>';

			return;
		}

		echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Scan only: no content changes in this part.', 'magnero-seo' ) . '</strong> ' . esc_html(
			sprintf(
				/* translators: 1: number of objects looked at, 2: number of objects that needed no change, 3: number of objects that could not be changed */
				__( '%1$d objects were looked at: %2$d needed no change and %3$d could not be changed (refused, not written, not retried; the lists below name the ones you may see). There is nothing to take back. Confirming records that you saw these counts and lets the next part go on from where this scan ended; cancelling drops it.', 'magnero-seo' ),
				(int) ( $proceed['looked_at'] ?? 0 ),
				(int) ( $proceed['unchanged'] ?? 0 ),
				(int) ( $proceed['refused'] ?? 0 )
			)
		) . '</p></div>';
	}

	/**
	 * The form that previews the next part of a job that is larger than one operation.
	 *
	 * @param array<string, mixed> $op The projection of the operation.
	 */
	private function render_next( array $op ): void {
		$next    = $op['next'] ?? null;
		$request = (array) $op['request'];

		if ( ! is_array( $next ) || ! in_array( (string) $op['status'], array( Operation::PREVIEW, Operation::COMPLETED ), true ) ) {
			return;
		}

		$kind = (string) $op['kind'];

		// The next part of a bulk "set" is made by the server from what the finished part stored: only the operation, its digest and its revision are posted.
		if ( Operation::KIND_BULK === $kind && 'set' === ( $request['scope'] ?? '' ) && Operation::COMPLETED === (string) $op['status'] ) {
			$this->render_next_set( $op );

			return;
		}

		// The next part of a source import, a redirect import or a CSV file is made by the server too, from what the finished part stored (Services::import_next()): nothing of the source, the
		// mode, the file or the cursor is posted, so a part cannot be skipped, and a part that was not confirmed (or was cancelled) is never continued.
		if ( in_array( $kind, array( Operation::KIND_IMPORT, Operation::KIND_REDIRECTS, Operation::KIND_CSV ), true ) ) {
			$this->render_next_import( $op );
		}
	}

	/**
	 * The form that previews the next part of a finished bulk "set". A GET: nothing here writes. The value of the part is private to the operation and is not shown or posted; what is
	 * posted is the operation, its digest and its revision (the acknowledgment that this is the part that was read), and, only when some items of the part were not written, some
	 * objects were looked at and refused when it was planned (they are never items: acknowledge_label() names each kind once, with its own number) or some items are not shown to this
	 * person, the acknowledgment that they stay unresolved. Whether the part can continue is the projection's answer ("can.next", "proceed"); the facade asks it again, with the rights of
	 * the person, when the form is posted.
	 *
	 * @param array<string, mixed> $op The projection of the finished operation.
	 */
	private function render_next_set( array $op ): void {
		$next    = (array) ( $op['next'] ?? array() );
		$request = (array) ( $op['request'] ?? array() );
		$can     = (array) ( $op['can'] ?? array() );
		$proceed = (array) ( $op['proceed'] ?? array() );
		$after   = (int) ( $next['after'] ?? 0 );

		echo '<div class="magneroseo-card" id="magneroseo-port-next"><header><h3>' . esc_html__( 'The next part of this bulk set', 'magnero-seo' ) . '</h3></header>';

		if ( empty( $can['next'] ) ) {
			echo '<p class="description">' . esc_html( self::next_reason( (string) ( $proceed['reason'] ?? '' ), $after ) ) . '</p></div>';

			return;
		}

		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: the list (a post type or a taxonomy), 2: the field, 3: the mode (keep or overwrite), 4: the ID the part continues after */
				__( 'Previews the next part (at most a hundred objects) of the list "%1$s" after the ID %4$d: the field %2$s in the mode %3$s, with the same value as this part. The value is kept privately by this operation, so you do not type it again and it is not shown here. The next part is a new preview of its own: nothing is written until you confirm that exact preview, it has its own journal and its own rollback, and this operation is not changed. If nothing in the next stretch of the list needs a change, the next part is a scan-only preview (it writes nothing) that you confirm to go on. Objects that were looked at and refused when this part was planned are never part of it, and the next part does not go back to them: when there are any, or when objects of this part were not written, you are asked to acknowledge that first. Looking at the next part again makes another preview.', 'magnero-seo' ),
				(string) ( $request['subtype'] ?? '' ),
				(string) ( $request['field'] ?? '' ),
				(string) ( $request['mode'] ?? '' ),
				$after
			)
		) . '</p>';

		// The two kinds of object that the next part leaves behind are two numbers that are never added twice: the items that were not written ("items") and the objects that were looked at
		// and refused when the part was planned, which are never items ("refused": an ordinary part that also has items can have them, a scan-only part has only them).
		$items   = (int) ( $proceed['items'] ?? 0 );
		$refused = (int) ( $proceed['refused'] ?? 0 );
		$hidden  = (int) ( $op['hidden'] ?? 0 );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_bulk_next' );
		echo '<input type="hidden" name="op" value="' . esc_attr( (string) $op['id'] ) . '" /><input type="hidden" name="digest" value="' . esc_attr( (string) $op['digest'] ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $op['revision'] ) . '" />';

		if ( $items > 0 || $refused > 0 || $hidden > 0 ) {
			echo '<p><input type="checkbox" id="magneroseo-port-bulk-next-ack" name="acknowledge" value="1" /> <label for="magneroseo-port-bulk-next-ack">' . esc_html( self::acknowledge_label( ! empty( $proceed['scan'] ), $items, $refused, $hidden ) ) . '</label></p>';
		}

		echo '<p>';
		submit_button( __( 'Preview the next part', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-port-bulk-next-submit' ) );
		echo '</p></form></div>';
	}

	/**
	 * The sentence beside the acknowledgment box of the next part of a bulk "set": what the next part leaves behind, each kind said once with its own number, so that nothing is added twice
	 * and nothing is called by the other's name. The items of the part that were not written (a conflict, a block, a failure, an uncertain write, a skipped object, or one still pending or
	 * claimed); the objects that were looked at and refused when the part was planned (never items: in an ordinary part that also has items they are only counted in the summary of its
	 * request, in a scan-only part they are all it has); and the items of the part that this person may not see. Only a kind above zero is named; the numbers are the ones of the
	 * projection ("proceed.items", "proceed.refused", "hidden"). Plain text: the caller escapes it.
	 *
	 * @param bool $scan    Whether the part is a scan-only part.
	 * @param int  $items   The items that were not written.
	 * @param int  $refused The objects that were looked at and refused.
	 * @param int  $hidden  The items of the part that the person may not see.
	 */
	private static function acknowledge_label( bool $scan, int $items, int $refused, int $hidden ): string {
		$parts = array();

		if ( $items > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of objects of this part that were not written */
				__( '%d objects of this part were not written (a conflict, a block, a failure, an uncertain write or a skipped object).', 'magnero-seo' ),
				$items
			);
		}

		if ( $refused > 0 ) {
			$parts[] = $scan
				? sprintf(
					/* translators: %d: number of objects that were looked at in this scan and could not be changed */
					__( '%d objects looked at in this scan could not be changed (refused).', 'magnero-seo' ),
					$refused
				)
				: sprintf(
					/* translators: %d: number of objects that were looked at for this part and could not be changed */
					__( '%d objects that were looked at for this part were refused (they could not be changed); they are not among the objects of this part.', 'magnero-seo' ),
					$refused
				);
		}

		if ( $hidden > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of objects of this part that you may not see */
				__( '%d objects of it are not shown to you.', 'magnero-seo' ),
				$hidden
			);
		}

		$parts[] = __( 'The next part does not go back to any of them: they stay as they are until you deal with them. Continue anyway.', 'magnero-seo' );

		return implode( ' ', $parts );
	}

	/**
	 * The form that previews the next part of a finished source import, redirect import or CSV file preview. Nothing here writes. Only the operation, its digest and its revision are
	 * posted (and, when needed, the acknowledgment that the unresolved entries stay unresolved): the source, the mode, the documents, the taxonomy, the uploaded file and the place the part
	 * ended at are what the stored operation kept, read by the facade and never typed or posted, so a part cannot be skipped or asked with other settings. Whether the part can continue
	 * is the projection's answer ("can.next", "proceed"); the facade asks it again, with the rights of the person, when the form is posted. A part that was not confirmed (or that was
	 * cancelled or taken back) shows the reason and no form.
	 *
	 * @param array<string, mixed> $op The projection of the operation.
	 */
	private function render_next_import( array $op ): void {
		$can     = (array) ( $op['can'] ?? array() );
		$proceed = (array) ( $op['proceed'] ?? array() );
		$kind    = (string) ( $op['kind'] ?? '' );

		echo '<div class="magneroseo-card" id="magneroseo-port-next"><header><h3>' . esc_html(
			match ( $kind ) {
				Operation::KIND_REDIRECTS => __( 'The next part of this redirect import', 'magnero-seo' ),
				Operation::KIND_CSV => __( 'The next part of this file', 'magnero-seo' ),
				default => __( 'The next part of this import', 'magnero-seo' ),
			}
		) . '</h3></header>';

		if ( empty( $can['next'] ) ) {
			echo '<p class="description">' . esc_html( self::import_next_reason( (string) ( $proceed['reason'] ?? '' ) ) ) . '</p></div>';

			return;
		}

		echo '<p class="description">' . esc_html__( 'Previews the next part of this job from where this part ended. What to import (the source, the mode, the documents, the taxonomy or the uploaded file) and the place are what this operation recorded, so nothing is typed again and no part can be skipped. The next part is a new preview of its own: nothing is written until you confirm that exact preview, and this operation is not changed. If nothing in the next stretch needs a change, the next part is a scan-only preview (it writes nothing) that you confirm to go on. Entries that were looked at and refused when this part was planned are never part of it, and the next part does not go back to them: when there are any, or when items of this part were not written, you are asked to acknowledge that first. Looking at the next part again makes another preview.', 'magnero-seo' ) . '</p>';

		$items   = (int) ( $proceed['items'] ?? 0 );
		$refused = (int) ( $proceed['refused'] ?? 0 );
		$hidden  = (int) ( $op['hidden'] ?? 0 );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_import_next' );
		echo '<input type="hidden" name="op" value="' . esc_attr( (string) $op['id'] ) . '" /><input type="hidden" name="digest" value="' . esc_attr( (string) $op['digest'] ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $op['revision'] ) . '" />';

		if ( $items > 0 || $refused > 0 || $hidden > 0 ) {
			echo '<p><input type="checkbox" id="magneroseo-port-import-next-ack" name="acknowledge" value="1" /> <label for="magneroseo-port-import-next-ack">' . esc_html( self::import_acknowledge_label( $kind, $items, $refused, $hidden ) ) . '</label></p>';
		}

		echo '<p>';
		submit_button( __( 'Preview the next part', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-port-import-next-submit' ) );
		echo '</p></form></div>';
	}

	/**
	 * The sentence beside the acknowledgment box of the next part of a source import, a redirect import or a CSV file: what the next part leaves behind, each kind said once with its own
	 * number and in the unit of its family, so that nothing is added twice and no number is called by another's name (the entries that were refused are never items, and for the redirects
	 * they are counted apart from the rules that were checked). Only a kind above zero is named; the numbers are the ones of the projection ("proceed.items", "proceed.refused", "hidden").
	 * Plain text: the caller escapes it.
	 *
	 * @param string $kind    An Operation kind: import, redirects or csv.
	 * @param int    $items   The items that were not written.
	 * @param int    $refused The entries that were looked at and refused, in the unit of the family.
	 * @param int    $hidden  The items of the part that the person may not see.
	 */
	private static function import_acknowledge_label( string $kind, int $items, int $refused, int $hidden ): string {
		$parts = array();

		if ( $items > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of items of this part that were not written */
				__( '%d items of this part were not written (a conflict, a block, a failure, an uncertain write or a skipped item).', 'magnero-seo' ),
				$items
			);
		}

		if ( $refused > 0 ) {
			$parts[] = match ( $kind ) {
				Operation::KIND_REDIRECTS => sprintf(
					/* translators: %d: number of source entries or rules that were skipped */
					__( '%d source entries or rules were skipped when this part was planned (not valid here, a duplicate, a loop, a chain that is too long, or a record the reader could not use); they are not among the items of this part.', 'magnero-seo' ),
					$refused
				),
				Operation::KIND_CSV => sprintf(
					/* translators: %d: number of rows of the file that were refused */
					__( '%d rows of the file were refused when this part was planned (the object is missing, you may not edit it, its document cannot be read, or the row is not valid); they are not among the items of this part.', 'magnero-seo' ),
					$refused
				),
				default => sprintf(
					/* translators: %d: number of objects of the source that could not be imported */
					__( '%d objects of the source could not be imported when this part was planned (refused, not allowed to you, or too large to take back); they are not among the items of this part.', 'magnero-seo' ),
					$refused
				),
			};
		}

		if ( $hidden > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of items of this part that you may not see */
				__( '%d items of it are not shown to you.', 'magnero-seo' ),
				$hidden
			);
		}

		$parts[] = __( 'The next part does not go back to any of them: they stay as they are until you deal with them. Continue anyway.', 'magnero-seo' );

		return implode( ' ', $parts );
	}

	/**
	 * What a SCAN-ONLY part of a source import, a redirect import or a CSV file says about what it looked at, in the unit of its family (objects, source rules, rows of the file). The three
	 * numbers are never presented as parts of one whole, because they are not: an object that the source holds nothing for is looked at and needs nothing, and the redirect reader drops
	 * some raw entries before they become rules and counts those as skipped only. Plain text: the caller escapes it.
	 *
	 * @param string $kind      An Operation kind: import, redirects or csv.
	 * @param int    $looked    What was looked at.
	 * @param int    $unchanged What needed no change.
	 * @param int    $refused   What could not be imported.
	 */
	private static function import_scan_text( string $kind, int $looked, int $unchanged, int $refused ): string {
		$tail = __( 'There is nothing to take back. Confirming records that you saw these counts and lets the next part go on from where this scan ended; cancelling drops it.', 'magnero-seo' );

		$head = match ( $kind ) {
			Operation::KIND_REDIRECTS => sprintf(
				/* translators: 1: number of source rules that were checked, 2: number of them that already exist exactly as they are, 3: number of source entries or rules that were skipped */
				__( '%1$d source rules were checked: %2$d of them already exist exactly as they are. %3$d source entries or rules were skipped and are not imported (not valid here, a duplicate, a loop, a chain that is too long, or a record the reader could not use); they are counted on their own, because the reader drops some records before they become rules, so this number can be larger than the first.', 'magnero-seo' ),
				$looked,
				$unchanged,
				$refused
			),
			Operation::KIND_CSV => sprintf(
				/* translators: 1: number of rows of the file that were looked at, 2: number of them that needed no change, 3: number of them that could not be applied */
				__( '%1$d rows of the file were looked at: %2$d needed no change and %3$d could not be applied (the object is missing, you may not edit it, its document cannot be read, or the row is not valid; counted, not written, not retried; the lists below name the ones you may see).', 'magnero-seo' ),
				$looked,
				$unchanged,
				$refused
			),
			default => sprintf(
				/* translators: 1: number of objects that were looked at, 2: number of the ones with data from the source that needed no change, 3: number of objects that could not be imported */
				__( '%1$d objects were looked at (an object that the source holds nothing for needs nothing and is among them). Of the ones with data from the source, %2$d needed no change and %3$d could not be imported (refused, not allowed to you, or too large to take back; counted, not written, not retried; the lists below name the ones you may see).', 'magnero-seo' ),
				$looked,
				$unchanged,
				$refused
			),
		};

		return $head . ' ' . $tail;
	}

	/**
	 * Why the next part of a source import, a redirect import or a CSV file cannot be made, in words (a word of ImportContinuation::REASONS).
	 *
	 * @param string $reason The word.
	 */
	private static function import_next_reason( string $reason ): string {
		return match ( $reason ) {
			'not_continuable' => __( 'This operation is not a part of a source import, a redirect import or a CSV file, so it has no next part of this kind.', 'magnero-seo' ),
			'not_completed' => __( 'The next part can be previewed once this part has been confirmed and has finished.', 'magnero-seo' ),
			'no_next' => __( 'This was the last part: there is nothing left to look at.', 'magnero-seo' ),
			'unresolved_rows' => __( 'Some items of this part were not written, or entries were looked at and refused when it was planned. Tick the box that says they stay unresolved to continue.', 'magnero-seo' ),
			'changed_meanwhile' => __( 'This operation changed while the next part was being made, so nothing was stored. Open it again.', 'magnero-seo' ),
			'scan_unavailable' => __( 'The next stretch has nothing to write and more to look at, but it could not be recorded as a scan-only part, so nothing was stored.', 'magnero-seo' ),
			'scan_invalid' => __( 'The scan this operation recorded does not agree with itself (its counts, its marker or its place), so it cannot continue by itself. Start a new preview from the Data screen, or from the command line or the MCP tool at the place it reached.', 'magnero-seo' ),
			'summary_invalid' => __( 'The counts this operation recorded of what it looked at are missing or do not add up, so it cannot continue by itself and what it refused cannot be told. Start a new preview from the Data screen, or from the command line or the MCP tool at the place it reached.', 'magnero-seo' ),
			'request_invalid', 'cursor_invalid', 'items_disagree' => __( 'What this operation stored is not valid for a next part (its request, its place or its journal do not agree), so it cannot continue by itself. Start a new preview from the Data screen, or from the command line or the MCP tool at the place it reached.', 'magnero-seo' ),
			default => __( 'The next part cannot be made from this operation.', 'magnero-seo' ),
		};
	}

	/**
	 * Why the next part of a bulk "set" cannot be made, in words (a word of BulkPlanner::REASONS).
	 *
	 * @param string $reason The word.
	 * @param int    $after  The ID the part would continue after.
	 */
	private static function next_reason( string $reason, int $after ): string {
		return match ( $reason ) {
			'no_next' => __( 'This was the last part: there is nothing left to look at.', 'magnero-seo' ),
			'not_completed' => __( 'The next part can be previewed once this part has been confirmed and has finished.', 'magnero-seo' ),
			'value_not_stored' => $after > 0
				? sprintf(
					/* translators: %d: the ID the part would continue after */
					__( 'This part did not keep the value it set (it was made before the next part could continue from it, or the value was too large to keep), so it cannot continue by itself. Use "Set one field on every matching object" in the bulk editor, type the value again and start after the ID %d.', 'magnero-seo' ),
					$after
				)
				: __( 'The value of this part was not kept (it was made before the next part could continue from it, or the value was too large to keep), so it cannot continue by itself. Use "Set one field on every matching object" in the bulk editor and type the value again.', 'magnero-seo' ),
			'unresolved_rows' => __( 'Some objects of this part were not written, or were looked at and refused when it was planned and could not be changed. Tick the box that says they stay unresolved to continue.', 'magnero-seo' ),
			'summary_invalid' => $after > 0
				? sprintf(
					/* translators: %d: the ID the part would continue after */
					__( 'The counts this operation recorded of the objects it looked at (planned, left as they were, refused) are missing or do not add up, so it cannot continue by itself and its refused objects cannot be told. Use "Set one field on every matching object" in the bulk editor, type the value again and start after the ID %d.', 'magnero-seo' ),
					$after
				)
				: __( 'The counts this operation recorded of the objects it looked at (planned, left as they were, refused) are missing or do not add up, so it cannot continue by itself and its refused objects cannot be told. Use "Set one field on every matching object" in the bulk editor and type the value again.', 'magnero-seo' ),
			'changed_meanwhile' => __( 'This operation changed while the next part was being made, so nothing was stored. Open it again.', 'magnero-seo' ),
			'scan_invalid' => __( 'The scan this operation recorded does not agree with itself (its counts, its place or its value), so it cannot continue by itself. Start a new bulk set.', 'magnero-seo' ),
			'request_invalid', 'cursor_invalid', 'value_invalid', 'items_disagree' => __( 'What this operation stored is not valid for a next part (its request, its place or its value does not agree with its journal), so it cannot continue by itself. Start a new bulk set.', 'magnero-seo' ),
			default => __( 'The next part cannot be made from this operation.', 'magnero-seo' ),
		};
	}

	/**
	 * What a rollback would do right now (a read).
	 *
	 * @param int    $user The user.
	 * @param string $id   The operation id.
	 */
	private function render_rollback_check( int $user, string $id ): void {
		$check = $this->services->rollback_preview( $user, $id );

		echo '<h4>' . esc_html__( 'What a rollback would do now', 'magnero-seo' ) . '</h4>';

		if ( 'ok' !== $check['status'] ) {
			echo '<p>' . esc_html( (string) $check['message'] ) . '</p>';

			return;
		}

		echo '<ul class="magneroseo-list">';

		foreach ( $check['items'] as $item ) {
			$fields = array();

			foreach ( $item['fields'] as $field ) {
				$fields[] = $field['field'] . ': ' . $field['result'];
			}

			echo '<li>' . esc_html( sprintf( /* translators: 1: item number, 2: what would happen */ __( 'Object %1$d: %2$s %3$s', 'magnero-seo' ), (int) $item['index'], (string) $item['state'], implode( ', ', $fields ) ) ) . '</li>';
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
		submit_button( $label, $type, 'submit', false, array( 'id' => 'magneroseo-port-' . substr( $action, 16 ) . '-submit' ) );
		echo '</p></form>';
	}

	// ------------------------------------------------------------------ the form targets.

	/**
	 * Previews an import from another SEO plugin.
	 */
	public function handle_import(): void {
		$user = $this->begin( 'magneroseo_port_import', Operation::KIND_IMPORT );

		$provider = (string) PanelKit::posted_choice( 'provider', Provider::ALL );
		$scope    = (string) PanelKit::posted_choice( 'scope', Provider::SCOPES );
		$mode     = (string) PanelKit::posted_choice( 'mode', Provider::MODES );
		$targets  = array();
		$posted   = PanelKit::posted( 'targets' );

		foreach ( is_array( $posted ) ? $posted : array() as $target ) {
			if ( is_string( $target ) && in_array( $target, Provider::TARGETS, true ) ) {
				$targets[] = $target;
			}
		}

		$params = array(
			'mode'            => $mode,
			'accept_semantic' => '1' === PanelKit::posted( 'accept_semantic' ),
			'targets'         => array_merge( array( Provider::TARGET_SEO ), $targets ),
			'taxonomy'        => (string) ( is_string( PanelKit::posted( 'taxonomy' ) ) ? PanelKit::posted( 'taxonomy' ) : '' ),
			'after'           => PanelKit::posted_int( 'after' ) ?? 0,
		);

		$this->finish( $this->services->preview_import( $user, $provider, $scope, $params ), array(), true, true );
	}

	/**
	 * Sends the settings file.
	 */
	public function handle_bundle_export(): void {
		$user      = $this->begin( 'magneroseo_port_bundle_export', Operation::KIND_SETTINGS );
		$documents = '1' === PanelKit::posted( 'documents' );
		$made      = $this->services->export_bundle( $user, $documents, PanelKit::posted_int( 'after' ) ?? 0 );

		if ( 'ok' !== $made['status'] ) {
			$this->finish( $made );
		}

		$this->send( 'application/json', 'magnero-seo-settings-' . gmdate( 'Ymd' ) . '-part-' . (int) $made['part'] . '.json', (string) $made['json'] );
	}

	/**
	 * Previews the import of a settings file.
	 */
	public function handle_bundle_preview(): void {
		$user  = $this->begin( 'magneroseo_port_bundle_preview', Operation::KIND_SETTINGS );
		$bytes = $this->uploaded( 'magneroseo_port_bundle_preview', 'magneroseo_bundle', Capacity::BUNDLE_BYTES );

		if ( null === $bytes ) {
			$this->finish(
				array(
					'status' => 'refused',
					'code'   => Code::BUNDLE_INVALID,
				)
			);
		}

		$this->finish( $this->services->preview_bundle( $user, $bytes['bytes'], (string) PanelKit::posted_choice( 'mode', Provider::MODES ) ) );
	}

	/**
	 * Sends a CSV file of the SEO fields.
	 */
	public function handle_csv_export(): void {
		$user = $this->begin( 'magneroseo_port_csv_export', Operation::KIND_CSV );
		$kind = PanelKit::posted( 'kind' );
		$part = is_string( $kind ) ? explode( ':', $kind, 2 ) : array();
		$type = 'term' === ( $part[0] ?? '' ) ? Item::OBJECT_TERM : Item::OBJECT_POST;
		$made = $this->services->csv_export( $user, $type, Item::OBJECT_TERM === $type ? (string) ( $part[1] ?? '' ) : '', PanelKit::posted_int( 'after' ) ?? 0, PanelKit::posted_int( 'rows' ) ?? Capacity::CSV_ROWS );

		if ( 'ok' !== $made['status'] ) {
			$this->finish( $made );
		}

		$this->send( 'text/csv', 'magnero-seo-' . ( $part[1] ?? 'content' ) . '-' . gmdate( 'Ymd' ) . '.csv', (string) $made['csv'] );
	}

	/**
	 * Reads the CSV file that was sent in.
	 */
	public function handle_csv_upload(): void {
		$user = $this->begin( 'magneroseo_port_csv_upload', Operation::KIND_CSV );
		$file = $this->uploaded( 'magneroseo_port_csv_upload', 'magneroseo_csv', Capacity::CSV_BYTES );

		if ( null === $file ) {
			$this->finish(
				array(
					'status' => 'refused',
					'code'   => Code::UPLOAD_INVALID,
				)
			);
		}

		$this->finish( $this->services->csv_upload( $user, $file['bytes'], $file['name'] ) );
	}

	/**
	 * Previews a part of the rows of the file.
	 */
	public function handle_csv_preview(): void {
		$user   = $this->begin( 'magneroseo_port_csv_preview', Operation::KIND_CSV );
		$upload = PanelKit::posted( 'upload' );
		$offset = PanelKit::posted( 'offset' );

		$this->finish( $this->services->csv_preview( $user, is_string( $upload ) ? $upload : '', is_string( $offset ) && ctype_digit( $offset ) ? (int) $offset : 0, (string) PanelKit::posted_choice( 'mode', Provider::MODES ) ), array(), true, true );
	}

	/**
	 * Discards the file that waits.
	 */
	public function handle_csv_discard(): void {
		$user   = $this->begin( 'magneroseo_port_csv_discard', Operation::KIND_CSV );
		$upload = PanelKit::posted( 'upload' );

		$this->finish( $this->services->csv_discard( $user, is_string( $upload ) ? $upload : '' ), array(), false );
	}

	/**
	 * Confirms exactly one preview and runs it. A refusal is shown inside the confirmation dialog it was asked in.
	 */
	public function handle_confirm(): void {
		$user = get_current_user_id();

		PanelKit::authorize( 'magneroseo_port_confirm', $user > 0 );

		$digest   = PanelKit::posted( 'digest' );
		$revision = PanelKit::posted( 'revision' );

		$this->finish( $this->services->confirm( $user, $this->posted_id(), is_string( $digest ) ? $digest : '', is_string( $revision ) && ctype_digit( $revision ) ? (int) $revision : 0 ), array( 'op' => $this->posted_id() ), true, false, 'confirm' );
	}

	/**
	 * Continues a run that stopped.
	 */
	public function handle_resume(): void {
		$user = get_current_user_id();

		PanelKit::authorize( 'magneroseo_port_resume', $user > 0 );

		$this->finish( $this->services->resume( $user, $this->posted_id() ), array( 'op' => $this->posted_id() ) );
	}

	/**
	 * Cancels an operation.
	 */
	public function handle_cancel(): void {
		$user = get_current_user_id();

		PanelKit::authorize( 'magneroseo_port_cancel', $user > 0 );

		$this->finish( $this->services->cancel( $user, $this->posted_id() ), array( 'op' => $this->posted_id() ) );
	}

	/**
	 * Takes back what an operation wrote. The result is shown inside the rollback dialog it was asked in.
	 */
	public function handle_rollback(): void {
		$user = get_current_user_id();

		PanelKit::authorize( 'magneroseo_port_rollback', $user > 0 );

		$this->finish( $this->services->rollback( $user, $this->posted_id() ), array( 'op' => $this->posted_id() ), true, false, 'rollback' );
	}

	/**
	 * Gives up the rollback of an operation, only when the person said so on purpose. The result is shown inside the dialog it was asked in.
	 */
	public function handle_release(): void {
		$user = get_current_user_id();

		PanelKit::authorize( 'magneroseo_port_release', $user > 0 );

		if ( '1' !== PanelKit::posted( 'confirm' ) ) {
			$this->finish(
				array(
					'status' => 'refused',
					'code'   => Code::INVALID_REQUEST,
				),
				array( 'op' => $this->posted_id() ),
				true,
				false,
				'release'
			);
		}

		$this->finish( $this->services->release( $user, $this->posted_id() ), array( 'op' => $this->posted_id() ), true, false, 'release' );
	}

	/**
	 * Previews the edits typed into the list table.
	 */
	public function handle_bulk_edits(): void {
		$user  = $this->begin( 'magneroseo_port_bulk_edits', Operation::KIND_BULK );
		$type  = 'term' === PanelKit::posted( 'type' ) ? Item::OBJECT_TERM : Item::OBJECT_POST;
		$sub   = PanelKit::posted( 'subtype' );
		$sub   = is_string( $sub ) ? $sub : '';
		$typed = self::posted_edits();

		$this->finish( $this->services->bulk_preview_edits( $user, $type, Item::OBJECT_TERM === $type ? $sub : '', $typed, (string) PanelKit::posted_choice( 'mode', Provider::MODES ) ) );
	}

	/**
	 * The edits typed into the list table of the bulk editor, as the facade takes them: for each object the fields whose input differs from what the person saw (name "edits[ID][field]" and the hidden
	 * copy "saw[ID][field]"). A field that was not posted, or that holds what the person saw, is not an edit; an object with no edit is not listed. Only called after a handler has checked the permission
	 * and the nonce; it decides nothing about rights (the facade asks the right on every object) and the caller that has a selection judges the IDs against it first.
	 *
	 * @return list<array{id: int, set: array<string, mixed>, saw: array<string, mixed>}>
	 */
	public static function posted_edits(): array {
		$typed = array();
		$edits = PanelKit::posted( 'edits' );
		$saw   = PanelKit::posted( 'saw' );

		foreach ( is_array( $edits ) ? $edits : array() as $id => $fields ) {
			// The same canonical ID as a selection takes (parse_selection(): up to the 19 digits of PHP_INT_MAX, and the digits survive the cast back): an ID beyond the integer range is a text key that
			// is clamped by the cast, so it does not give its own digits back and is not an edit; a valid ID that a selection holds is never dropped here.
			if ( ! is_array( $fields ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ) || (string) (int) $id !== (string) $id ) {
				continue;
			}

			$set  = array();
			$seen = array();

			foreach ( SeoBulkListTable::EDITABLE as $field ) {
				$posted = $fields[ $field ] ?? null;
				$was    = is_array( $saw ) && is_array( $saw[ $id ] ?? null ) ? ( $saw[ $id ][ $field ] ?? null ) : null;

				// A field that was not posted, or that holds what the person saw, is not an edit.
				if ( ! is_string( $posted ) || ! is_string( $was ) || $posted === $was ) {
					continue;
				}

				$set[ $field ]  = self::typed( $field, $posted, true );
				$seen[ $field ] = self::typed( $field, $was, true );
			}

			if ( array() !== $set ) {
				$typed[] = array(
					'id'  => (int) $id,
					'set' => $set,
					'saw' => $seen,
				);
			}
		}

		return $typed;
	}

	/**
	 * Previews one part of "set this field on every matching object".
	 */
	public function handle_bulk_set(): void {
		$user  = $this->begin( 'magneroseo_port_bulk_set', Operation::KIND_BULK );
		$type  = 'term' === PanelKit::posted( 'type' ) ? Item::OBJECT_TERM : Item::OBJECT_POST;
		$sub   = PanelKit::posted( 'subtype' );
		$field = (string) PanelKit::posted_choice( 'field', MetaSchema::FIELDS );
		$value = PanelKit::posted( 'value' );

		$this->finish( $this->services->bulk_preview_set( $user, $type, is_string( $sub ) ? $sub : '', $field, self::typed( $field, is_string( $value ) ? $value : '', false ), (string) PanelKit::posted_choice( 'mode', Provider::MODES ), PanelKit::posted_int( 'after' ) ?? 0 ) );
	}

	/**
	 * Previews the next part of a finished bulk "set". Nothing but the operation, its digest and its revision is posted (and, when some of its objects were not written, the
	 * acknowledgment that they stay unresolved): the type, the field, the mode, the value and the place to continue after are what the stored operation kept, read by the facade,
	 * never taken from the form. The permission of the kind and the nonce are asked first; every other question (the owner or administrator rule, the status, the digest and the
	 * revision, the rights on the objects) is the facade's. A refusal goes back to the operation it was asked about with its fixed reason; a stored preview is opened.
	 */
	public function handle_bulk_next(): void {
		$user     = $this->begin( 'magneroseo_port_bulk_next', Operation::KIND_BULK );
		$digest   = PanelKit::posted( 'digest' );
		$revision = PanelKit::posted( 'revision' );

		$this->finish( $this->services->bulk_next( $user, $this->posted_id(), is_string( $digest ) ? $digest : '', is_string( $revision ) && ctype_digit( $revision ) ? (int) $revision : 0, '1' === PanelKit::posted( 'acknowledge' ) ), array( 'op' => $this->posted_id() ) );
	}

	/**
	 * Previews the next part of a finished source import, redirect import or CSV file preview. Nothing but the operation, its digest and its revision is posted (and the acknowledgment):
	 * the source, the mode, the documents, the taxonomy, the file and the place to continue after are what the stored operation kept, read by the facade, never taken from the form. The
	 * nonce is checked first, with the permission to run at least one of the three kinds (which kind the operation is is the facade's question, asked of the operation it reads); every
	 * other question (the kind right, the owner or administrator rule, the status, the digest, the revision, the rights on the objects) is the facade's. A refusal goes back to the operation
	 * it was asked about with its fixed reason; a stored preview is opened.
	 */
	public function handle_import_next(): void {
		$user    = get_current_user_id();
		$allowed = $this->services->can( Operation::KIND_IMPORT, $user ) || $this->services->can( Operation::KIND_REDIRECTS, $user ) || $this->services->can( Operation::KIND_CSV, $user );

		if ( ! $allowed ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs this action.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		PanelKit::authorize( 'magneroseo_port_import_next', true );

		$digest   = PanelKit::posted( 'digest' );
		$revision = PanelKit::posted( 'revision' );

		$this->finish( $this->services->import_next( $user, $this->posted_id(), is_string( $digest ) ? $digest : '', is_string( $revision ) && ctype_digit( $revision ) ? (int) $revision : 0, '1' === PanelKit::posted( 'acknowledge' ) ), array( 'op' => $this->posted_id() ), true, true );
	}

	// ------------------------------------------------------------------ helpers.

	/**
	 * The start of a handler: the permission of the kind of operation, then the nonce; the user.
	 *
	 * @param string $action The action (also the nonce action).
	 * @param string $kind   An Operation kind.
	 */
	private function begin( string $action, string $kind ): int {
		$user    = get_current_user_id();
		$allowed = $this->services->can( $kind, $user ) && self::holds_generic_right( $kind, $user );

		if ( ! $allowed ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs this action.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		PanelKit::authorize( $action, true );

		return $user;
	}

	/**
	 * Whether a person holds the right that these generic Tools & data handlers have always asked for a kind. The bulk kind is open to a person who edits only a supported custom post type of their own
	 * (the hidden post list editor, PostListEditor), but these handlers are the whole-site bulk editor: they keep asking the global right to edit posts, so that widening never reaches them. Every
	 * other kind keeps exactly the answer of the facade.
	 *
	 * @param string $kind An Operation kind.
	 * @param int    $user The user.
	 */
	private static function holds_generic_right( string $kind, int $user ): bool {
		return Operation::KIND_BULK !== $kind || user_can( $user, 'edit_posts' );
	}

	/**
	 * Ends a handler: back to the screen with what happened. An operation that was made or acted on is opened.
	 *
	 * @param array<string, mixed>  $result The answer of the facade.
	 * @param array<string, string> $args   Extra query arguments.
	 * @param bool                  $open   Whether the operation of the answer is opened.
	 * @param bool                  $import Whether the answer is one of a source import, a redirect import or a CSV file: its fixed reason is then a word of ImportContinuation::REASONS (argument "mpi") and the counts of the parts it passed over go under "mpq", so that a word that the two families share is never explained in the words of the other.
	 * @param string                $owner  The layer of the page of the operation that asked (one of OWNERS): the address names it ("mpl", and as the fragment), so that the notice is shown inside it; the empty text for none.
	 */
	private function finish( array $result, array $args = array(), bool $open = true, bool $import = false, string $owner = '' ): never {
		$operation = $result['operation'] ?? null;

		if ( $open && is_array( $operation ) && is_string( $operation['id'] ?? null ) ) {
			$args = array(
				'view' => 'operation',
				'op'   => $operation['id'],
			);
		} elseif ( isset( $args['op'] ) ) {
			$args['view'] = 'operation';
		}

		$args['mps'] = in_array( $result['status'] ?? '', self::STATUSES, true ) ? (string) $result['status'] : 'failed';
		$args['mpc'] = preg_replace( '/[^a-z0-9_]/', '', (string) ( $result['code'] ?? '' ) ) ?? '';

		// The notice of the next part of a bulk "set": the fixed reason of a refusal (a word of BulkPlanner::REASONS) and the counts of the parts that were passed over (counts only,
		// never a value or an object).
		$reason = $result['reason'] ?? null;

		if ( ! $import && is_string( $reason ) && in_array( $reason, BulkPlanner::REASONS, true ) ) {
			$args['mpr'] = $reason;
		}

		// The same for a source import, a redirect import and a CSV file, with its own words (a word of ImportContinuation::REASONS) under its own argument.
		if ( $import && is_string( $reason ) && in_array( $reason, ImportContinuation::REASONS, true ) ) {
			$args['mpi'] = $reason;
		}

		$passed = $result['passed'] ?? null;

		if ( is_array( $passed ) && is_int( $passed['parts'] ?? null ) && is_int( $passed['looked_at'] ?? null ) && is_int( $passed['refused'] ?? null ) ) {
			$args[ $import ? 'mpq' : 'mpp' ] = $passed['parts'] . '-' . $passed['looked_at'] . '-' . $passed['refused'];
		}

		// A layer of the page of the operation owns the notice of the request that was asked in it: its name goes into the address and into the fragment, and only for a page of an operation.
		$fragment = '';

		if ( '' !== $owner && in_array( $owner, self::OWNERS, true ) && 'operation' === ( $args['view'] ?? '' ) ) {
			$args['mpl'] = $owner;
			$fragment    = '#' . self::LAYER . $owner;
		}

		wp_safe_redirect( $this->url( $args ) . $fragment );
		exit;
	}

	/**
	 * Sends a file to the browser and ends the request (nothing is stored).
	 *
	 * @param string $type     The media type.
	 * @param string $filename The file name (plain characters).
	 * @param string $body     The bytes.
	 */
	private function send( string $type, string $filename, string $body ): never {
		nocache_headers();
		header( 'Content-Type: ' . $type . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . preg_replace( '/[^A-Za-z0-9._\-]/', '', $filename ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A CSV or JSON attachment with nosniff, never a page: HTML escaping would corrupt the file the facade made.

		exit;
	}

	/**
	 * The bytes and the name of a file that was sent in, read in memory from the temporary file of that very upload.
	 *
	 * @param string $action The action (also the nonce action) of the form.
	 * @param string $field  The name of the file field.
	 * @param int    $max    The most bytes.
	 * @return array{bytes: string, name: string}|null Null when there is no valid upload, it is too big, or it cannot be read.
	 */
	private function uploaded( string $action, string $field, int $max ): ?array {
		// begin() checked the nonce already; checked again here so the file is never read without it.
		check_admin_referer( $action );

		$file = null;

		if ( isset( $_FILES[ $field ] ) && is_array( $_FILES[ $field ] ) ) {
			$file = array(
				'error'    => isset( $_FILES[ $field ]['error'] ) ? (int) $_FILES[ $field ]['error'] : null,
				'size'     => isset( $_FILES[ $field ]['size'] ) ? (int) $_FILES[ $field ]['size'] : null,
				'name'     => isset( $_FILES[ $field ]['name'] ) && is_string( $_FILES[ $field ]['name'] ) ? sanitize_file_name( wp_unslash( $_FILES[ $field ]['name'] ) ) : '',
				'tmp_name' => isset( $_FILES[ $field ]['tmp_name'] ) && is_string( $_FILES[ $field ]['tmp_name'] ) ? sanitize_text_field( $_FILES[ $field ]['tmp_name'] ) : null,
			);
		}

		if ( null === $file || UPLOAD_ERR_OK !== ( $file['error'] ?? null ) || ! is_string( $file['tmp_name'] ?? null ) || ! is_uploaded_file( $file['tmp_name'] ) || ! is_int( $file['size'] ?? null ) || $file['size'] < 1 || $file['size'] > $max ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the temporary file that PHP made for this very upload (is_uploaded_file() above, the size limit above); it is not a path or an address from a field.
		$bytes = file_get_contents( $file['tmp_name'], false, null, 0, $max + 1 );

		return is_string( $bytes ) && strlen( $bytes ) <= $max ? array(
			'bytes' => $bytes,
			'name'  => is_string( $file['name'] ?? null ) ? $file['name'] : '',
		) : null;
	}

	/**
	 * The operation id of a posted form: 32 lower case hex digits, or the empty text.
	 */
	private function posted_id(): string {
		$id = PanelKit::posted( 'op' );

		return is_string( $id ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $id ) ? $id : '';
	}

	/**
	 * The notice of the request, from the status and the word of the last form. It is printed once: in the layer that owns it when the page has that layer, otherwise above the navigation.
	 */
	private function print_notice(): void {
		if ( $this->noticed ) {
			return;
		}

		$this->noticed = true;

		$status = PanelKit::query( 'mps' );
		$code   = (string) ( PanelKit::query( 'mpc' ) ?? '' );

		if ( null === $status || ! in_array( $status, self::STATUSES, true ) ) {
			return;
		}

		$notice  = self::notices()[ $status ];
		$message = 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $code ) && Code::is_known( $code ) ? Code::message( $code ) : $notice[1];
		$reason  = (string) ( PanelKit::query( 'mpr' ) ?? '' );
		$import  = (string) ( PanelKit::query( 'mpi' ) ?? '' );

		// A refusal of the next part of a bulk "set" says why in its own words (a word of BulkPlanner::REASONS, never a value); so does one of a source import, a redirect import or a CSV
		// file, in the words of its own family (a word of ImportContinuation::REASONS, argument "mpi").
		if ( in_array( $reason, BulkPlanner::REASONS, true ) ) {
			$message = self::next_reason( $reason, 0 );
		} elseif ( in_array( $import, ImportContinuation::REASONS, true ) ) {
			$message = self::import_next_reason( $import );
		}

		echo '<div class="notice notice-' . esc_attr( $notice[0] ) . ' inline" role="status"><p>' . esc_html( $message ) . '</p></div>';

		// The parts that the next part passed over before it found something to write (counts only).
		$passed = array();

		if ( 1 === preg_match( '/^([0-9]{1,3})-([0-9]{1,9})-([0-9]{1,9})$/D', (string) ( PanelKit::query( 'mpp' ) ?? '' ), $passed ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html(
				sprintf(
					/* translators: 1: number of parts passed over, 2: number of objects looked at in them, 3: number of objects among them that were refused (counted, not named) */
					__( 'Before this part, %1$d part(s) with nothing to write were passed over: %2$d objects were looked at, %3$d of them could not be changed (counted, not named).', 'magnero-seo' ),
					(int) $passed[1],
					(int) $passed[2],
					(int) $passed[3]
				)
			) . '</p></div>';
		}

		// The same for the parts of a source import, a redirect import or a CSV file that were passed over (counts only: the entries are objects, source rules or rows of the file).
		$skipped = array();

		if ( 1 === preg_match( '/^([0-9]{1,3})-([0-9]{1,9})-([0-9]{1,9})$/D', (string) ( PanelKit::query( 'mpq' ) ?? '' ), $skipped ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html(
				sprintf(
					/* translators: 1: number of parts passed over, 2: number of entries of the source looked at in them (objects, source rules or rows of the file), 3: number of entries among them that could not be imported (counted, not named) */
					__( 'Before this part, %1$d part(s) with nothing to write were passed over: %2$d entries of the source were looked at, %3$d of them could not be imported (counted, not named).', 'magnero-seo' ),
					(int) $skipped[1],
					(int) $skipped[2],
					(int) $skipped[3]
				)
			) . '</p></div>';
		}
	}

	/**
	 * The strict reading of the value of the selection argument: a comma separated list of one to Capacity::BULK_PAGE_MAX distinct positive whole numbers of the integer range of PHP (canonical digits: no sign,
	 * no space, no leading zero, no empty part, nothing that does not survive the cast back to the same digits), in the order given. Anything else is null; nothing is cast, trimmed, merged or cut.
	 *
	 * @param string $raw The value.
	 * @return list<int>|null
	 */
	public static function parse_selection( string $raw ): ?array {
		$parts = explode( ',', $raw, Capacity::BULK_PAGE_MAX + 2 );

		if ( count( $parts ) > Capacity::BULK_PAGE_MAX ) {
			return null;
		}

		$ids = array();

		foreach ( $parts as $part ) {
			// Up to the 19 digits of PHP_INT_MAX; a number beyond the range is clamped by the cast and so does not give its own digits back.
			if ( 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', $part ) || (string) (int) $part !== $part ) {
				return null;
			}

			$id = (int) $part;

			if ( in_array( $id, $ids, true ) ) {
				return null;
			}

			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * The most bytes of a query string and the most fields in it that are inspected for the selection; a request over either bound cannot be proven to name no selection and is read as an invalid one.
	 */
	private const QUERY_MAX_BYTES  = 8192;
	private const QUERY_MAX_FIELDS = 256;

	/**
	 * Whether the request names a selection, and what it names, read from the raw query string of the request (never from a parsed copy: PHP and WordPress keep one value of a repeated name, and that
	 * would silently pick one of two). A request is "present" when any field of it is named selection, in any spelling that PHP would read as that name (percent-encoded, with a bracket suffix); it is valid
	 * only when exactly ONE field is named exactly selection, with one string value that parse_selection() accepts. A repeated name, an array form, a value that is missing or empty, a query over the
	 * bounds: present and not valid, never "no selection".
	 *
	 * @param string $query The raw query string (what follows the question mark, without a fragment).
	 * @return array{present: bool, ids: list<int>|null}
	 */
	public static function selection_from_query( string $query ): array {
		$absent  = array(
			'present' => false,
			'ids'     => null,
		);
		$invalid = array(
			'present' => true,
			'ids'     => null,
		);

		if ( strlen( $query ) > self::QUERY_MAX_BYTES ) {
			return $invalid;
		}

		if ( '' === $query ) {
			return $absent;
		}

		$fields = explode( '&', $query, self::QUERY_MAX_FIELDS + 2 );

		if ( count( $fields ) > self::QUERY_MAX_FIELDS ) {
			return $invalid;
		}

		$hits  = 0;
		$exact = null;

		foreach ( $fields as $field ) {
			$cut     = strpos( $field, '=' );
			$decoded = urldecode( false === $cut ? $field : substr( $field, 0, $cut ) );

			// PHP drops the leading spaces of a name, ends it at a null byte and reads everything from the first bracket on as the keys of an array. That normalized base only tells that the field IS the
			// selection; the field is valid only when the name as it was decoded is exactly the selection argument, so a name PHP would rewrite is never read as the plain one.
			$name = ltrim( $decoded, ' ' );
			$nul  = strpos( $name, "\0" );
			$name = false === $nul ? $name : substr( $name, 0, $nul );
			$open = strpos( $name, '[' );
			$base = false === $open ? $name : substr( $name, 0, $open );

			if ( self::SELECTION_ARG !== $base ) {
				continue;
			}

			++$hits;

			if ( self::SELECTION_ARG === $decoded ) {
				$exact = false === $cut ? '' : urldecode( substr( $field, $cut + 1 ) );
			}
		}

		if ( 0 === $hits ) {
			return $absent;
		}

		return array(
			'present' => true,
			'ids'     => 1 === $hits && null !== $exact ? self::parse_selection( $exact ) : null,
		);
	}

	/**
	 * The selection of the current request (the raw query string of the address that was asked for).
	 *
	 * @return array{present: bool, ids: list<int>|null}
	 */
	public static function selection_request(): array {
		// Without a string address of the request nothing proves that no selection was named: the page fails closed (a selection that is present and not valid), it is never the whole list.
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
			return array(
				'present' => true,
				'ids'     => null,
			);
		}

		// Tags are stripped but percent-encoding is kept: selection_from_query() reads the raw encoded names.
		$uri = wp_strip_all_tags( wp_unslash( $_SERVER['REQUEST_URI'] ) );

		if ( ! is_string( $uri ) ) {
			return array(
				'present' => true,
				'ids'     => null,
			);
		}

		$mark = strpos( $uri, '?' );

		if ( false === $mark ) {
			return self::selection_from_query( '' );
		}

		$query = substr( $uri, $mark + 1 );
		$frag  = strpos( $query, '#' );

		return self::selection_from_query( false === $frag ? $query : substr( $query, 0, $frag ) );
	}

	/**
	 * The address of this screen with query arguments.
	 *
	 * @param array<string, string> $args The arguments.
	 */
	private function url( array $args ): string {
		return PanelKit::url( AdminNavigation::SLUG_PREFIX . AdminNavigation::TOOLS, $args );
	}

	/**
	 * What a kind of operation is called on this screen.
	 *
	 * @param string $kind An Operation kind.
	 */
	private static function kind_label( string $kind ): string {
		return match ( $kind ) {
			Operation::KIND_IMPORT => __( 'Import from a plugin', 'magnero-seo' ),
			Operation::KIND_REDIRECTS => __( 'Redirect import', 'magnero-seo' ),
			Operation::KIND_CSV => __( 'CSV file', 'magnero-seo' ),
			Operation::KIND_BULK => __( 'Bulk edit', 'magnero-seo' ),
			Operation::KIND_SETTINGS => __( 'Settings file', 'magnero-seo' ),
			Operation::KIND_RESTORE => __( 'Restore', 'magnero-seo' ),
			Operation::KIND_AI => __( 'AI suggestions', 'magnero-seo' ),
			default => $kind,
		};
	}

	/**
	 * What a status of an operation is called on this screen.
	 *
	 * @param string $status An Operation status.
	 */
	private static function status_label( string $status ): string {
		return match ( $status ) {
			Operation::PREVIEW => __( 'Preview', 'magnero-seo' ),
			Operation::APPLYING => __( 'Running', 'magnero-seo' ),
			Operation::COMPLETED => __( 'Completed', 'magnero-seo' ),
			Operation::CANCELLED => __( 'Cancelled', 'magnero-seo' ),
			Operation::ROLLING_BACK => __( 'Rolling back', 'magnero-seo' ),
			Operation::ROLLED_BACK => __( 'Taken back', 'magnero-seo' ),
			Operation::RELEASED => __( 'Rollback given up', 'magnero-seo' ),
			default => $status,
		};
	}

	/**
	 * The tone of the badge of a status.
	 *
	 * @param string $status An Operation status.
	 */
	private static function status_tone( string $status ): string {
		return match ( $status ) {
			Operation::COMPLETED => 'is-success',
			Operation::PREVIEW, Operation::APPLYING, Operation::ROLLING_BACK => 'is-warning',
			default => 'is-neutral',
		};
	}

	/**
	 * The typed value of a field that a person typed: a switch is a boolean when it says exactly true or false, and everything else stays a text; an empty text
	 * unsets the field in the list table ($blank_unsets: the person cleared what they saw), and the word {unset} unsets it anywhere. Whether the value is valid is judged
	 * by the facade, never here.
	 *
	 * @param string $field        A field of the SEO document.
	 * @param string $text         What was typed.
	 * @param bool   $blank_unsets Whether an empty text means "not set".
	 */
	private static function typed( string $field, string $text, bool $blank_unsets ): mixed {
		if ( ( $blank_unsets && '' === $text ) || FieldValues::UNSET_WORD === $text ) {
			return null;
		}

		if ( in_array( $field, MetaSchema::BOOL_FIELDS, true ) && in_array( $text, array( 'true', 'false' ), true ) ) {
			return 'true' === $text;
		}

		return $text;
	}

	/**
	 * What became of one part of a settings file, in words (the status word of the preview).
	 *
	 * @param string $status The status word.
	 */
	private static function section_state( string $status ): string {
		return match ( $status ) {
			'changed' => __( 'would change', 'magnero-seo' ),
			'kept' => __( 'kept as you set it', 'magnero-seo' ),
			'unchanged' => __( 'already as the file says', 'magnero-seo' ),
			default => $status,
		};
	}

	/**
	 * A stored value as text for a person: a switch as true or false, "not set" for null, a long text cut with a mark.
	 *
	 * @param mixed $value The value.
	 */
	private static function show( mixed $value ): string {
		if ( null === $value ) {
			return __( '(not set)', 'magnero-seo' );
		}

		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		$text = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );

		return mb_strlen( $text, 'UTF-8' ) > 400 ? mb_substr( $text, 0, 400, 'UTF-8' ) . '…' : $text;
	}
}
