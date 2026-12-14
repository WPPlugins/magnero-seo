<?php
/**
 * The links and images screen: the scan, the reports and the details of one post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Analysis\Links\Edge;
use MagneroSEO\Domain\Analysis\Links\LinksDocument;
use MagneroSEO\Infrastructure\Queue\StorageNames;
use MagneroSEO\Infrastructure\WordPress\Analysis\Actions;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates;
use MagneroSEO\Infrastructure\WordPress\Analysis\JobControls;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\LinkEditView;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkScanHandler;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkService;
use MagneroSEO\Infrastructure\WordPress\Analysis\Messages;
use MagneroSEO\Infrastructure\WordPress\Analysis\PanelKit;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;

/**
 * Screen "Links & images" of the Magnero SEO menu. It shows the background scan (start, progress, cancel, retry, errors), the state of
 * the link graph, four paginated reports built from stored documents (posts nothing links to, weak link texts, images without or with
 * weak alt text, link targets that need a look) and, for one post, its outgoing links with the local state of every target, the
 * links that point to it, its image inventory and suggested internal links.
 *
 * The reports are read-only on every GET and read-only for content on every POST: nothing in them changes a post's text, and no address is requested.
 * Rescanning one post is a POST with a nonce. Targets are checked against stored posts only, so a link is never called broken: it
 * is called unknown (see Messages::target_state()).
 *
 * Three more tabs come from LinkEditView when link editing is wired ("Edit links", "Changes", "Automatic links"): the preview and the list of operations are reads
 * (a GET changes nothing), and every change of a post is a POST with a nonce and the capability asked first, through the one door of the requests (Actions): a stored
 * preview, a confirmation that names its digest and revision, bounded batches, a journal and a rollback. This class only hands the tabs over.
 */
final class LinksPanel {

	public const RESCAN_ACTION = 'magneroseo-links-rescan';

	private const PER_PAGE = 20;

	private const VIEWS = array( 'overview', 'orphans', 'anchors', 'images', 'targets' );

	/**
	 * Creates the panel.
	 *
	 * @param JobControls       $jobs               The job box and its handler.
	 * @param LinkService       $links              The link service.
	 * @param AdminNavigation   $navigation         The screens (for the page slug).
	 * @param ObjectSupport     $support            Supported post types.
	 * @param StorageNames      $names              Storage names (meta key of the reports).
	 * @param bool              $redirects_checked  Whether own redirect rules are consulted when targets are resolved.
	 * @param Gates             $gates              Who may view the reports and change content work.
	 * @param Actions           $actions            The permission-checked operations.
	 * @param LinkEditView|null $edit             The forms and lists of link editing, null while it is not wired.
	 */
	public function __construct(
		private readonly JobControls $jobs,
		private readonly LinkService $links,
		private readonly AdminNavigation $navigation,
		private readonly ObjectSupport $support,
		private readonly StorageNames $names,
		private readonly bool $redirects_checked,
		private readonly Gates $gates,
		private readonly Actions $actions,
		private readonly ?LinkEditView $edit = null,
	) {
	}

	/**
	 * Hooks the form targets.
	 */
	public function register(): void {
		$this->jobs->register();

		add_action( 'admin_post_' . self::RESCAN_ACTION, array( $this, 'handle_rescan' ) );

		if ( null !== $this->edit ) {
			$this->edit->register();
		}
	}

	/**
	 * The admin page slug of this screen.
	 */
	public function slug(): string {
		return $this->navigation->slug( 'links' );
	}

	/**
	 * Prints the screen.
	 */
	public function render(): void {
		if ( ! $this->gates->can_reports() ) {
			Ui::state( 'locked', __( 'You are not allowed to view the link and image reports', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ) );

			return;
		}

		PanelKit::print_notice();

		$edit_tabs = null === $this->edit ? array() : $this->edit->tabs();

		// The tabs of link editing have their own page: the scan box and the reports are not shown with them.
		if ( null !== $this->edit && array() !== $edit_tabs ) {
			$chosen = PanelKit::query( 'view' );

			if ( null !== $chosen && isset( $edit_tabs[ $chosen ] ) ) {
				$this->render_tabs( $chosen );
				$this->edit->render( $chosen );

				return;
			}
		}

		echo '<div class="magneroseo-card"><div id="magneroseo-jobs-links" data-magneroseo-refresh="10" data-magneroseo-refresh-while="job">';

		$this->jobs->render(
			LinkScanHandler::TYPE,
			__( 'Link and image scan', 'magnero-seo' ),
			__( 'Reads the stored text of every published post: the links (inside the site and out), their texts and attributes, what each internal link points at, which posts link to which, and the alt text of images. Nothing is changed in your content.', 'magnero-seo' ),
			array(
				'scanned'           => __( 'Scanned', 'magnero-seo' ),
				'unchanged'         => __( 'Unchanged', 'magnero-seo' ),
				'skipped'           => __( 'Skipped', 'magnero-seo' ),
				'failed'            => __( 'Failed', 'magnero-seo' ),
				'blocked'           => __( 'Left as it is (newer data)', 'magnero-seo' ),
				'links_internal'    => __( 'Internal links', 'magnero-seo' ),
				'links_external'    => __( 'External links', 'magnero-seo' ),
				'anchors_weak'      => __( 'Weak link texts', 'magnero-seo' ),
				'images_no_alt'     => __( 'Images without alt', 'magnero-seo' ),
				'images_weak_alt'   => __( 'Images with weak alt', 'magnero-seo' ),
				'targets_attention' => __( 'Posts with targets to check', 'magnero-seo' ),
				'linked'            => __( 'Posts with incoming links', 'magnero-seo' ),
				'orphans'           => __( 'Posts nothing links to', 'magnero-seo' ),
			)
		);

		echo '</div>';

		$this->render_state();

		echo '</div>';

		$detail = PanelKit::query_int( 'links_post' );

		if ( $detail > 0 ) {
			$this->render_detail( $detail );
		}

		$view = PanelKit::query_choice( 'view', self::VIEWS );

		$this->render_tabs( $view );

		if ( 'overview' === $view ) {
			$this->render_overview();

			return;
		}

		$this->render_report( $view );
	}

	/**
	 * Form target: scans one post again.
	 */
	public function handle_rescan(): void {
		PanelKit::authorize( self::RESCAN_ACTION, $this->gates->can_content() );

		$post_id = PanelKit::posted_int( 'post' );

		if ( null === $post_id ) {
			PanelKit::back( $this->slug(), 'bad_request' );
		}

		$outcome = $this->actions->scan_post( $post_id );

		PanelKit::back(
			$this->slug(),
			self::notice_for( $outcome ),
			array( 'links_post' => $post_id )
		);
	}

	/**
	 * The notice code of the outcome of a requested scan. A scan that did not start because the queue lock was held (a batch of the queue is running, or another
	 * scan) is its own word: nothing was changed and trying again in a moment is the right answer, which is not the same as "could not be read".
	 *
	 * @param LinkOutcome $outcome What the scan came to.
	 */
	public static function notice_for( LinkOutcome $outcome ): string {
		return match ( true ) {
			LinkOutcome::SCANNED === $outcome->status, LinkOutcome::UNCHANGED === $outcome->status => 'links_reindexed',
			LinkOutcome::SKIPPED === $outcome->status => 'links_skipped',
			LinkOutcome::FORBIDDEN === $outcome->status => 'forbidden',
			LinkOutcome::FAILED === $outcome->status && Actions::BUSY === $outcome->reason => 'links_busy',
			default => 'links_failed',
		};
	}

	/**
	 * Prints how far the link graph can be trusted, and how links are read.
	 */
	private function render_state(): void {
		$state = $this->links->state();

		if ( null === $state ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored link scan state is damaged or was written by a newer version of this plugin, so link scans are paused and the stored link facts are left as they are.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		if ( $state->is_complete() ) {
			echo '<p>' . esc_html( sprintf( /* translators: %s: date and time */ __( 'The incoming links below come from a scan that finished on %s.', 'magnero-seo' ), PanelKit::time( $state->completed_at ) ) ) . '</p>';
		} else {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'No full scan has finished for the current run, so counts of incoming links and the list of posts nothing links to are not complete yet.', 'magnero-seo' ) . '</p></div>';
		}

		echo '<p class="description">' . esc_html__( 'Links are read from the stored text of posts. Menus, widgets and theme templates are not scanned, so "nothing links to this post" means no other post links to it in its text. No address is requested: a link to something this site does not know is reported as unknown, never as broken.', 'magnero-seo' ) . ' ';
		echo esc_html( $this->redirects_checked ? __( 'Your own redirect rules are consulted when a link target is resolved.', 'magnero-seo' ) : __( 'Your own redirect rules are not consulted.', 'magnero-seo' ) ) . '</p>';
	}

	/**
	 * Prints the tabs of the reports.
	 *
	 * @param string $view The current view.
	 */
	private function render_tabs( string $view ): void {
		$labels = array(
			'overview' => __( 'Overview', 'magnero-seo' ),
			'orphans'  => __( 'Nothing links here', 'magnero-seo' ),
			'anchors'  => __( 'Weak link texts', 'magnero-seo' ),
			'images'   => __( 'Image alt text', 'magnero-seo' ),
			'targets'  => __( 'Targets to check', 'magnero-seo' ),
		);

		if ( null !== $this->edit ) {
			$labels += $this->edit->tabs();
		}

		// The views are pages of their own (a link, not a button), so this is a navigation, with the one that is open marked as the current page.
		echo '<nav class="magneroseo-tabs" aria-label="' . esc_attr__( 'Link and image reports', 'magnero-seo' ) . '">';

		foreach ( $labels as $id => $label ) {
			echo '<a class="magneroseo-tab" href="' . esc_url( PanelKit::url( $this->slug(), array( 'view' => $id ) ) ) . '"' . ( $id === $view ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}

		echo '</nav>';
	}

	/**
	 * Prints what each report shows.
	 */
	private function render_overview(): void {
		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'What the reports show', 'magnero-seo' ) . '</h3><ul class="magneroseo-list">';
		echo '<li>' . esc_html__( 'Nothing links here: published posts that no other post links to in its text (the home page is left out). Needs a finished scan.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'Weak link texts: posts with links whose text is empty, generic ("click here", "devamı"), the address itself, or very long.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'Image alt text: posts with images that have no alt attribute or a weak one (too short, a file name, a generic word, too long). Empty alt text is decorative and is not listed.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'Targets to check: posts that link to something unpublished, in the trash, set to noindex, redirected, or unknown to this site.', 'magnero-seo' ) . '</li>';
		echo '</ul><p class="description">' . esc_html__( 'Open "Details" of a post to see all of its links, the posts that link to it, its images, and suggested internal links.', 'magnero-seo' ) . '</p></div>';
	}

	/**
	 * Prints one report: a filter on the stored documents, paginated.
	 *
	 * @param string $view One of orphans, anchors, images, targets.
	 */
	private function render_report( string $view ): void {
		$heading = match ( $view ) {
			'orphans' => __( 'Nothing links here', 'magnero-seo' ),
			'anchors' => __( 'Weak link texts', 'magnero-seo' ),
			'images' => __( 'Image alt text', 'magnero-seo' ),
			default => __( 'Targets to check', 'magnero-seo' ),
		};

		echo '<div class="magneroseo-card"><header><h3>' . esc_html( $heading ) . '</h3></header>';

		if ( 'orphans' === $view ) {
			$state = $this->links->state();

			if ( null === $state || ! $state->is_complete() ) {
				echo '<p>' . esc_html__( 'This report needs a finished scan. Start one above and come back when it has finished.', 'magnero-seo' ) . '</p></div>';

				return;
			}
		}

		$page   = PanelKit::query_int( 'paged', 1 );
		$result = $this->report_page( $view, $page );

		if ( array() === $result['posts'] ) {
			echo '<p>' . esc_html__( 'Nothing to show in this report.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		Ui::table_open( __( 'Posts of the report', 'magnero-seo' ), 'magneroseo-links-report', 'widefat striped magneroseo-table' );
		echo '<thead><tr><th>' . esc_html__( 'Title', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Type', 'magnero-seo' ) . '</th>';

		foreach ( $this->extra_headings( $view ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}

		echo '<th></th></tr></thead><tbody>';

		foreach ( $result['posts'] as $post ) {
			$this->render_row( $post, $view, $page );
		}

		echo '</tbody>';
		Ui::table_close();

		// The foot of the report: the way to the other pages (the pager of the screens, unchanged).
		echo '<div class="magneroseo-table-footer">';
		PanelKit::print_pagination( $result['total'], self::PER_PAGE, $page, $this->slug(), array( 'view' => $view ) );
		echo '</div></div>';
	}

	/**
	 * One page of a report: the posts that carry the stored finding, newest id first, PER_PAGE of them, and the total of the report. The front page is left out of
	 * the orphans report (the home page is not something that nothing links to): SkipWindow does that with a bounded window, the database is not given post__not_in.
	 *
	 * @param string $view One of orphans, anchors, images, targets.
	 * @param int    $page Page, 1-based.
	 * @return array{posts: array<int, WP_Post>, total: int}
	 */
	private function report_page( string $view, int $page ): array {
		$fragment = match ( $view ) {
			'orphans' => LinksDocument::FRAGMENT_ORPHAN,
			'anchors' => LinksDocument::FRAGMENT_ANCHOR,
			'images' => LinksDocument::FRAGMENT_IMAGE,
			default => LinksDocument::FRAGMENT_TARGET,
		};

		$filter = array(
			'post_type'    => $this->support->post_types(),
			'post_status'  => 'publish',
			'has_password' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The report filter of an admin screen: one bounded page per request, on the product's own meta key.
			'meta_query'   => array(
				array(
					'key'     => $this->names->links_meta,
					'value'   => $fragment,
					'compare' => 'LIKE',
				),
			),
		);

		$front = (int) get_option( 'page_on_front' );

		return SkipWindow::query( $filter, 'orphans' === $view && $front > 0 ? array( $front ) : array(), $page, self::PER_PAGE, 1 );
	}

	/**
	 * The extra column headings of a report.
	 *
	 * @param string $view One of orphans, anchors, images, targets.
	 * @return array<int, string>
	 */
	private function extra_headings( string $view ): array {
		return match ( $view ) {
			'orphans' => array( __( 'Links to other posts', 'magnero-seo' ), __( 'Scanned', 'magnero-seo' ) ),
			'anchors' => array( __( 'Weak link texts', 'magnero-seo' ), __( 'Examples', 'magnero-seo' ) ),
			'images' => array( __( 'Without alt', 'magnero-seo' ), __( 'Weak alt', 'magnero-seo' ), __( 'Examples', 'magnero-seo' ) ),
			default => array( __( 'Unknown', 'magnero-seo' ), __( 'Not public or in trash', 'magnero-seo' ), __( 'Noindex', 'magnero-seo' ), __( 'Redirected', 'magnero-seo' ) ),
		};
	}

	/**
	 * Prints one row of a report.
	 *
	 * @param WP_Post $post The post.
	 * @param string  $view One of orphans, anchors, images, targets.
	 * @param int     $page Current page.
	 */
	private function render_row( WP_Post $post, string $view, int $page ): void {
		$id       = (int) $post->ID;
		$document = $this->links->document( $id );
		$type     = get_post_type_object( (string) $post->post_type );

		echo '<tr>';
		$this->print_title_cell( $post );
		echo '<td>' . esc_html( null === $type ? (string) $post->post_type : $type->labels->singular_name ) . '</td>';

		foreach ( $this->extra_cells( $view, $document ) as $cell ) {
			echo '<td>' . esc_html( $cell ) . '</td>';
		}

		$args = array(
			'view'       => $view,
			'paged'      => $page,
			'links_post' => $id,
		);

		echo '<td><a class="button button-small" href="' . esc_url( PanelKit::url( $this->slug(), $args ) ) . '">' . esc_html__( 'Details', 'magnero-seo' ) . '</a></td></tr>';
	}

	/**
	 * The extra cells of a report row.
	 *
	 * @param string             $view     One of orphans, anchors, images, targets.
	 * @param LinksDocument|null $document The post's link document.
	 * @return array<int, string>
	 */
	private function extra_cells( string $view, ?LinksDocument $document ): array {
		if ( null === $document ) {
			return array( '–', '–' );
		}

		return match ( $view ) {
			'orphans' => array( number_format_i18n( $document->stat( 'oi' ) ), PanelKit::time( $document->scanned_at ) ),
			'anchors' => array( number_format_i18n( $document->stat( 'aw' ) ), $this->weak_anchor_examples( $document ) ),
			'images' => array( number_format_i18n( $document->stat( 'ma' ) ), number_format_i18n( $document->stat( 'mw' ) ), $this->image_examples( $document ) ),
			default => array( number_format_i18n( $document->stat( 'ou' ) ), number_format_i18n( $document->stat( 'ob' ) ), number_format_i18n( $document->stat( 'on' ) ), number_format_i18n( $document->stat( 'or' ) ) ),
		};
	}

	/**
	 * A few weak anchors of a post, for the report row.
	 *
	 * @param LinksDocument $document The post's link document.
	 */
	private function weak_anchor_examples( LinksDocument $document ): string {
		$examples = array();

		foreach ( $document->edges as $edge ) {
			if ( '' !== $edge->problem && count( $examples ) < 3 ) {
				$examples[] = '"' . $edge->anchor . '" (' . Messages::anchor_problem( $edge->problem ) . ')';
			}
		}

		return implode( '; ', $examples );
	}

	/**
	 * A few images with alt problems, for the report row.
	 *
	 * @param LinksDocument $document The post's link document.
	 */
	private function image_examples( LinksDocument $document ): string {
		$examples = array();

		foreach ( array_slice( $document->images, 0, 3 ) as $image ) {
			$examples[] = $image['src'] . ' (' . Messages::image_code( $image['codes'][0] ?? '' ) . ')';
		}

		return implode( '; ', $examples );
	}

	/**
	 * Prints the title cell of a post: its title and an edit link for a user who may edit it.
	 *
	 * @param WP_Post $post The post.
	 */
	private function print_title_cell( WP_Post $post ): void {
		$id    = (int) $post->ID;
		$title = wp_strip_all_tags( get_the_title( $post ) );

		echo '<td>' . esc_html( '' === $title ? __( '(no title)', 'magnero-seo' ) : $title );

		if ( current_user_can( 'edit_post', $id ) ) {
			$edit = get_edit_post_link( $id, 'raw' );

			if ( is_string( $edit ) && '' !== $edit ) {
				echo ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'magnero-seo' ) . '</a>';
			}
		}

		echo '</td>';
	}

	/**
	 * Prints the details of one post.
	 *
	 * @param int $id Post id.
	 */
	private function render_detail( int $id ): void {
		$post = get_post( $id );

		if ( ! $post instanceof WP_Post || ! $this->support->supports_post_type( (string) $post->post_type ) ) {
			echo '<div class="magneroseo-card"><p>' . esc_html__( 'That post does not exist or is not scanned.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		$title = wp_strip_all_tags( get_the_title( $post ) );

		// The detail of one post as the drawer of the original design: a card on the page without the script, a layer with it. It exists only for a post of a supported
		// type (checked above), and the marker that opens it is not printed for the page that follows a rescan that worked, so that its notice stays in view.
		if ( 'links_reindexed' !== PanelKit::query( PanelKit::NOTICE_ARG ) ) {
			echo '<span hidden data-magneroseo-initial-layer="magneroseo-links-detail"></span>';
		}

		Ui::layer_open( 'magneroseo-links-detail', sprintf( /* translators: %s: post title */ __( 'Details: %s', 'magnero-seo' ), '' === $title ? __( '(no title)', 'magnero-seo' ) : $title ), 'drawer' );

		$reason = $this->links->ineligible( $post );

		if ( null !== $reason ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( Messages::code( $reason ) ) . ' ' . esc_html__( 'Only published posts without a password are scanned.', 'magnero-seo' ) . '</p></div>';
		}

		$document = $this->links->document( $id );

		if ( null === $document ) {
			echo '<p>' . esc_html__( 'No link facts are stored for this post yet. Run a scan, or scan this post again.', 'magnero-seo' ) . '</p>';
		} else {
			$this->render_outgoing( $document );
			$this->render_incoming( $document );
			$this->render_images( $document );
		}

		if ( null === $reason ) {
			$this->render_suggestions( $id );
		}

		if ( $this->gates->can_work_on( $id ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			PanelKit::print_form_fields( self::RESCAN_ACTION );
			echo '<input type="hidden" name="post" value="' . esc_attr( (string) $id ) . '" /><p><button type="submit" class="button">' . esc_html__( 'Scan this post again', 'magnero-seo' ) . '</button></p></form>';
		}

		Ui::layer_foot( 'drawer' );

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );
	}

	/**
	 * Prints the outgoing links of a post.
	 *
	 * @param LinksDocument $document The post's link document.
	 */
	private function render_outgoing( LinksDocument $document ): void {
		echo '<h4>' . esc_html( sprintf( /* translators: 1: internal links, 2: external links */ __( 'Links from this post (%1$s inside the site, %2$s to other sites)', 'magnero-seo' ), number_format_i18n( $document->stat( 'oi' ) ), number_format_i18n( $document->stat( 'oe' ) ) ) ) . '</h4>';

		if ( array() === $document->edges ) {
			echo '<p>' . esc_html__( 'This post has no links to pages.', 'magnero-seo' ) . '</p>';

			return;
		}

		Ui::table_open( __( 'Weak link texts', 'magnero-seo' ), '', 'widefat striped magneroseo-table' );
		echo '<thead><tr><th>' . esc_html__( 'Address', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Link text', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Times', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Attributes', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Target', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $document->edges as $edge ) {
			echo '<tr><td>' . esc_html( $edge->url ) . '</td><td>' . esc_html( '' === $edge->anchor ? '–' : $edge->anchor );

			if ( '' !== $edge->problem ) {
				echo ' ';
				PanelKit::print_badge( Messages::anchor_problem( $edge->problem ), 'is-warning' );
			}

			echo '</td><td>' . esc_html( number_format_i18n( $edge->count ) ) . '</td><td>' . esc_html( implode( ', ', array_map( array( Messages::class, 'link_flag' ), $edge->flags ) ) ) . '</td><td>';

			if ( Edge::EXTERNAL === $edge->kind ) {
				echo esc_html__( 'Other site', 'magnero-seo' );
			} else {
				PanelKit::print_badge( Messages::target_state( $edge->state ), Messages::target_tone( $edge->state ) );

				if ( $edge->target > 0 ) {
					echo ' <a href="' . esc_url( PanelKit::url( $this->slug(), array( 'links_post' => $edge->target ) ) ) . '">' . esc_html( wp_strip_all_tags( get_the_title( $edge->target ) ) ) . '</a>';
				}
			}

			echo '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();

		if ( $document->stat( 'ov' ) > 0 ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: %s: number of links that are not listed */ __( '%s more links are counted but not listed.', 'magnero-seo' ), number_format_i18n( $document->stat( 'ov' ) ) ) ) . '</p>';
		}
	}

	/**
	 * Prints the incoming links of a post.
	 *
	 * @param LinksDocument $document The post's link document.
	 */
	private function render_incoming( LinksDocument $document ): void {
		$state = $this->links->state();
		$valid = null !== $state && $document->generation === $state->generation;

		echo '<h4>' . esc_html__( 'Links to this post from other posts', 'magnero-seo' ) . '</h4>';

		if ( ! $valid ) {
			echo '<p>' . esc_html__( 'The incoming links of this post are not known for the current run yet; a scan that finishes will fill them in.', 'magnero-seo' ) . '</p>';

			return;
		}

		if ( array() === $document->inbound ) {
			echo '<p>' . esc_html__( 'No other post links to this post in its text.', 'magnero-seo' ) . '</p>';

			return;
		}

		echo '<ul class="magneroseo-list">';

		foreach ( $document->inbound as $entry ) {
			echo '<li><a href="' . esc_url( PanelKit::url( $this->slug(), array( 'links_post' => $entry['source'] ) ) ) . '">' . esc_html( wp_strip_all_tags( get_the_title( $entry['source'] ) ) ) . '</a> – ' . esc_html( '' === $entry['anchor'] ? __( '(no link text)', 'magnero-seo' ) : $entry['anchor'] ) . '</li>';
		}

		echo '</ul>';

		if ( $document->inbound_capped ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: %d: most listed posts */ __( 'At least %d posts link here; only the first ones are listed.', 'magnero-seo' ), LinksDocument::MAX_INBOUND ) ) . '</p>';
		}
	}

	/**
	 * Prints the images of a post that have an alt problem.
	 *
	 * @param LinksDocument $document The post's link document.
	 */
	private function render_images( LinksDocument $document ): void {
		echo '<h4>' . esc_html( sprintf( /* translators: 1: images, 2: without alt, 3: weak alt, 4: decorative */ __( 'Images (%1$s: %2$s without alt, %3$s with weak alt, %4$s decorative)', 'magnero-seo' ), number_format_i18n( $document->stat( 'mi' ) ), number_format_i18n( $document->stat( 'ma' ) ), number_format_i18n( $document->stat( 'mw' ) ), number_format_i18n( $document->stat( 'md' ) ) ) ) . '</h4>';

		if ( array() === $document->images ) {
			echo '<p>' . esc_html__( 'No image needs an alt text change.', 'magnero-seo' ) . '</p>';

			return;
		}

		Ui::table_open( __( 'Images with a problem', 'magnero-seo' ), '', 'widefat striped magneroseo-table' );
		echo '<thead><tr><th>' . esc_html__( 'Image', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Problem', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $document->images as $image ) {
			echo '<tr><td>' . esc_html( $image['src'] ) . '</td><td>' . esc_html( implode( '; ', array_map( array( Messages::class, 'image_code' ), $image['codes'] ) ) ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '<p class="description">' . esc_html__( 'This is a report only. Alt text is not changed for you.', 'magnero-seo' ) . '</p>';
	}

	/**
	 * Prints suggested internal links for a post.
	 *
	 * @param int $id Post id.
	 */
	private function render_suggestions( int $id ): void {
		echo '<h4>' . esc_html__( 'Posts this post could link to', 'magnero-seo' ) . '</h4>';

		$suggestions = $this->links->suggestions( $id, 5 );

		if ( array() === $suggestions ) {
			echo '<p>' . esc_html__( 'No suggestion: no other recent post shares enough meaningful words with this text.', 'magnero-seo' ) . '</p>';
		} else {
			echo '<ul class="magneroseo-list">';

			foreach ( $suggestions as $suggestion ) {
				echo '<li><a href="' . esc_url( PanelKit::url( $this->slug(), array( 'links_post' => $suggestion['id'] ) ) ) . '">' . esc_html( '' === $suggestion['title'] ? __( '(no title)', 'magnero-seo' ) : $suggestion['title'] ) . '</a> – ' . esc_html( sprintf( /* translators: %s: shared words */ __( 'shared words: %s', 'magnero-seo' ), implode( ', ', $suggestion['terms'] ) ) ) . '</li>';
			}

			echo '</ul>';
		}

		echo '<p class="description">' . esc_html__( 'Suggestions compare meaningful words of the latest 200 public posts with this text. They are a starting point for an editor, not a promise that a link helps; no link is added for you.', 'magnero-seo' ) . '</p>';
	}
}
