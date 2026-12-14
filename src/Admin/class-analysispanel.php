<?php
/**
 * The content analysis screen: the run, the results list and the details of one post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Analysis\AnalysisResult;
use MagneroSEO\Domain\Analysis\Finding;
use MagneroSEO\Domain\Analysis\Focus;
use MagneroSEO\Domain\Analysis\Keyphrase;
use MagneroSEO\Domain\Analysis\Policy\EffectivePolicy;
use MagneroSEO\Domain\Analysis\Policy\PolicyDocument;
use MagneroSEO\Domain\Analysis\Policy\RenderProvenance;
use MagneroSEO\Domain\Analysis\RuleCatalog;
use MagneroSEO\Infrastructure\Queue\StorageNames;
use MagneroSEO\Infrastructure\WordPress\Analysis\Actions;
use MagneroSEO\Infrastructure\WordPress\Analysis\AnalysisOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\AnalysisService;
use MagneroSEO\Infrastructure\WordPress\Analysis\ContentAnalysisHandler;
use MagneroSEO\Infrastructure\WordPress\Analysis\FocusOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates;
use MagneroSEO\Infrastructure\WordPress\Analysis\JobControls;
use MagneroSEO\Infrastructure\WordPress\Analysis\Messages;
use MagneroSEO\Infrastructure\WordPress\Analysis\PanelKit;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\PolicyOutcome;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;
use WP_Query;

/**
 * Screen "Content" of the Magnero SEO menu. It shows the background run (start, progress, cancel, retry, what went wrong), the analysis policy (which checks count, with what
 * weight, how the text of a page is read, and whether a save asks for a new analysis), a paginated list of the public posts with their stored result and filters (label, no
 * result yet, cornerstone, title search), and for one post every check with its evidence, where its text came from and how complete that text is, the other pages that use
 * its keyphrase (as the person who looks may see them), and a form for the focus keyphrases and the cornerstone mark.
 *
 * Nothing runs on a page view: the list is one bounded page of posts and reads stored results only. A GET request never changes data; saving keyphrases, analysing a post and
 * changing the policy are POST forms with a nonce, and the first two need the content right and the right to edit that very post (Actions); the policy is site-wide work (the
 * site-work right, the security permission) and is shown read-only to everybody else who may view the reports. Saving keyphrases only ASKS for a background analysis; the screen
 * says so and keeps showing the old result until it ran. A result that has no score is shown as "No score", never as a number.
 *
 * The details of one post are a drawer (Ui::layer_open(), id magneroseo-analysis-detail): a card on the page without the script, a layer with it. The link "Details" is an
 * address (analysis_post) that is read again by the server; a supported post is announced to the script with a marker (data-magneroseo-initial-layer) naming that fixed id,
 * except on the page that follows a change that worked. The address itself is never an instruction to the script.
 *
 * The screen prints its own notices for what the shared notice table of PanelKit has no sentence for (the policy, a queued analysis): it reads the same address argument, and only
 * a code of its own table is ever printed. Text shown is escaped where it is printed.
 *
 * @phpstan-type PolicyView array{state: string, wired: bool, writable: bool, revision: int, digest: string|null, render_mode: string|null, auto: bool|null, default: bool|null, rules: list<array{rule: string, group: string, enabled: bool, weight: int, default_weight: int, configurable: bool}>}
 */
final class AnalysisPanel {

	public const SAVE_ACTION    = 'magneroseo-focus-save';
	public const ANALYZE_ACTION = 'magneroseo-analyze-post';
	public const POLICY_ACTION  = 'magneroseo-analysis-policy';

	private const PER_PAGE = 20;

	private const LABELS = array( 'all', 'good', 'warning', 'problem', 'unavailable', 'none' );

	/**
	 * Creates the panel.
	 *
	 * @param JobControls     $jobs       The job box and its handler.
	 * @param AnalysisService $service    Analyses posts and saves keyphrases.
	 * @param AdminNavigation $navigation The screens (for the page slug).
	 * @param ObjectSupport   $support    Supported post types.
	 * @param StorageNames    $names      Storage names (meta keys of the filters).
	 * @param Gates           $gates      Who may view the reports and change content work.
	 * @param Actions         $actions    The permission-checked operations.
	 */
	public function __construct(
		private readonly JobControls $jobs,
		private readonly AnalysisService $service,
		private readonly AdminNavigation $navigation,
		private readonly ObjectSupport $support,
		private readonly StorageNames $names,
		private readonly Gates $gates,
		private readonly Actions $actions,
	) {
	}

	/**
	 * Hooks the form targets.
	 */
	public function register(): void {
		$this->jobs->register();

		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::ANALYZE_ACTION, array( $this, 'handle_analyze' ) );
		add_action( 'admin_post_' . self::POLICY_ACTION, array( $this, 'handle_policy' ) );
	}

	/**
	 * The admin page slug of this screen.
	 */
	public function slug(): string {
		return $this->navigation->slug( 'content' );
	}

	/**
	 * Prints the screen.
	 */
	public function render(): void {
		if ( ! $this->gates->can_reports() ) {
			Ui::state( 'locked', __( 'You are not allowed to view the content analysis', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ) );

			return;
		}

		$this->print_notice();

		echo '<div class="magneroseo-card"><div id="magneroseo-jobs-analysis" data-magneroseo-refresh="10" data-magneroseo-refresh-while="job">';

		$this->jobs->render(
			ContentAnalysisHandler::TYPE,
			__( 'Analysis run', 'magnero-seo' ),
			__( 'Checks the text, title, description, links and images of every published post with transparent rules, in small background batches, under the analysis policy below. The text is read the way the policy says (the rendered page, or the saved text), and each result says which and how complete it is. The score is a weighted checklist, not a prediction of rankings.', 'magnero-seo' ),
			array(
				'analyzed'    => __( 'Analysed', 'magnero-seo' ),
				'unchanged'   => __( 'Unchanged', 'magnero-seo' ),
				'skipped'     => __( 'Skipped', 'magnero-seo' ),
				'failed'      => __( 'Failed', 'magnero-seo' ),
				'blocked'     => __( 'Left as it is (newer data)', 'magnero-seo' ),
				'too_large'   => __( 'Skipped (too large to read in a batch)', 'magnero-seo' ),
				'forbidden'   => __( 'Left out (no right to edit the post)', 'magnero-seo' ),
				'partial'     => __( 'Text not complete', 'magnero-seo' ),
				'good'        => __( 'Good', 'magnero-seo' ),
				'warning'     => __( 'Warning', 'magnero-seo' ),
				'problem'     => __( 'Problem', 'magnero-seo' ),
				'unavailable' => __( 'No score', 'magnero-seo' ),
			)
		);

		echo '</div></div>';

		$this->render_policy();

		$detail = PanelKit::query_int( 'analysis_post' );

		if ( $detail > 0 ) {
			$this->render_detail( $detail );
		}

		$this->render_list();
	}

	/**
	 * Form target: saves the keyphrases and the cornerstone mark of a post.
	 */
	public function handle_save(): void {
		PanelKit::authorize( self::SAVE_ACTION, $this->gates->can_content() );

		$post_id = PanelKit::posted_int( 'post' );
		$flag    = PanelKit::posted_flag( 'cornerstone' );

		if ( null === $post_id || null === $flag ) {
			PanelKit::back( $this->slug(), 'bad_request' );
		}

		$outcome = $this->actions->save_focus( $post_id, PanelKit::posted( 'primary' ) ?? '', PanelKit::posted( 'extra' ) ?? '', $flag );
		$args    = array( 'analysis_post' => $post_id );

		if ( FocusOutcome::INVALID === $outcome->status ) {
			$pairs = array();

			foreach ( $outcome->errors as $field => $code ) {
				$pairs[] = $field . ':' . $code;
			}

			$args['fe'] = implode( ',', $pairs );
		}

		// A save never runs an analysis, so the notice of the shared table ("... and the post was analysed again") is not used: the screen says what was asked for.
		PanelKit::back(
			$this->slug(),
			match ( $outcome->status ) {
				FocusOutcome::SAVED => $this->saved_notice( $outcome ),
				FocusOutcome::CLEARED => 'focus_cleared',
				FocusOutcome::INVALID => 'focus_invalid',
				FocusOutcome::FORBIDDEN => 'focus_forbidden',
				FocusOutcome::NOT_FOUND => 'focus_not_found',
				FocusOutcome::BLOCKED => 'focus_blocked',
				default => 'focus_failed',
			},
			$args
		);
	}

	/**
	 * Form target: analyses one post again.
	 */
	public function handle_analyze(): void {
		PanelKit::authorize( self::ANALYZE_ACTION, $this->gates->can_content() );

		$post_id = PanelKit::posted_int( 'post' );

		if ( null === $post_id ) {
			PanelKit::back( $this->slug(), 'bad_request' );
		}

		$outcome = $this->actions->analyze_post( $post_id );

		PanelKit::back(
			$this->slug(),
			match ( $outcome->status ) {
				AnalysisOutcome::ANALYZED, AnalysisOutcome::UNCHANGED => 'analyzed',
				AnalysisOutcome::SKIPPED => 'analysis_skipped',
				AnalysisOutcome::BLOCKED => 'policy_unreadable' === $outcome->reason ? 'policy_blocked' : 'focus_blocked',
				AnalysisOutcome::FORBIDDEN => 'forbidden',
				default => 'analysis_failed',
			},
			array( 'analysis_post' => $post_id )
		);
	}

	/**
	 * Form target: changes the analysis policy (site-wide work). The form sends the revision it was made from; the answer to "someone else changed it meanwhile" is a refusal
	 * and nothing is saved. With "start from the defaults" the other fields are not sent on, so a reset really is one. Nothing is recomputed by a change.
	 */
	public function handle_policy(): void {
		PanelKit::authorize( self::POLICY_ACTION, $this->gates->can_site_work() );

		$revision = $this->posted_revision();
		$mode     = PanelKit::posted_choice( 'render_mode', EffectivePolicy::RENDER_MODES );
		$auto     = PanelKit::posted_flag( 'auto' );
		$reset    = PanelKit::posted_flag( 'reset' );

		if ( null === $revision || null === $mode || null === $auto || null === $reset ) {
			PanelKit::back( $this->slug(), 'bad_request' );
		}

		$rules = array();
		$ids   = PolicyDocument::configurable();

		foreach ( $ids as $id ) {
			$enabled = PanelKit::posted_flag( 'rule_enabled_' . $id );
			$weight  = PanelKit::posted( 'rule_weight_' . $id );

			if ( null === $enabled || ! is_string( $weight ) ) {
				PanelKit::back( $this->slug(), 'bad_request' );
			}

			$rules[] = array(
				'rule'    => $id,
				'enabled' => $enabled,
				// A weight that is not exactly a whole number is handed on as it was sent: the policy refuses it with the code of the field.
				'weight'  => 1 === preg_match( '/^(?:0|[1-9][0-9]{0,2})$/D', $weight ) ? (int) $weight : $weight,
			);
		}

		$outcome = $reset
			? $this->actions->analysis_policy_save( null, true, null, null, $revision, false )
			: $this->actions->analysis_policy_save( $rules, false, $mode, $auto, $revision, false );

		$args = array();

		if ( PolicyOutcome::INVALID === $outcome->status ) {
			$pairs = array();

			foreach ( $outcome->errors as $field => $code ) {
				$pairs[] = $this->error_field( $field, $ids ) . ':' . $code;
			}

			$args['pe'] = implode( ',', array_slice( $pairs, 0, 40 ) );
		}

		PanelKit::back( $this->slug(), 'policy_' . $outcome->status, $args );
	}

	/**
	 * The revision the policy form was made from: a whole number, exactly (0 when nothing was stored), null for anything else.
	 */
	private function posted_revision(): ?int {
		$value = PanelKit::posted( 'expected_revision' );

		return is_string( $value ) && 1 === preg_match( '/^(?:0|[1-9][0-9]{0,9})$/D', $value ) ? (int) $value : null;
	}

	/**
	 * The name of the field of a refusal of the policy as the address carries it: the id of a rule for "rules.N" and "rules.N.weight", the name itself for the others.
	 *
	 * @param string             $field A field of a PolicyOutcome error.
	 * @param array<int, string> $ids   The rules of the form, in the order they were sent.
	 */
	private function error_field( string $field, array $ids ): string {
		if ( 1 === preg_match( '/^rules\.([0-9]{1,3})(?:\.[a-z]+)?$/D', $field, $found ) ) {
			return $ids[ (int) $found[1] ] ?? 'rules';
		}

		return 1 === preg_match( '/^[a-z_]{1,40}$/D', $field ) ? $field : 'rules';
	}

	/**
	 * The notice code for a save of keyphrases: what the save asked for next.
	 *
	 * @param FocusOutcome $outcome The outcome.
	 */
	private function saved_notice( FocusOutcome $outcome ): string {
		return match ( $outcome->result?->status ) {
			AnalysisOutcome::QUEUED => 'focus_queued',
			AnalysisOutcome::DEFERRED => 'focus_deferred',
			default => 'focus_saved_only',
		};
	}

	/**
	 * The notices of this screen that the shared table does not have: code => array(tone, text). Only these are printed from the address, as only the codes of a table are.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private function notices(): array {
		$tones = array(
			PolicyOutcome::SAVED       => 'success',
			PolicyOutcome::UNCHANGED   => 'warning',
			PolicyOutcome::INVALID     => 'error',
			PolicyOutcome::FORBIDDEN   => 'error',
			PolicyOutcome::STALE       => 'error',
			PolicyOutcome::BLOCKED     => 'error',
			PolicyOutcome::UNAVAILABLE => 'warning',
			PolicyOutcome::FAILED      => 'error',
		);

		$notices = array();

		foreach ( $tones as $status => $tone ) {
			$notices[ 'policy_' . $status ] = array( $tone, Messages::policy_status( $status ) );
		}

		$notices['policy_unreadable'] = array( 'error', Messages::code( 'policy_unreadable' ) );
		$notices['focus_queued']      = array( 'success', __( 'The keyphrases were saved.', 'magnero-seo' ) . ' ' . Messages::analysis_request( 'queued' ) );
		$notices['focus_deferred']    = array( 'warning', Messages::analysis_request( 'deferred' ) );
		$notices['focus_saved_only']  = array( 'success', __( 'The keyphrases were saved. The post is not analysed (it must be published, without a password, of a supported type), so no analysis was asked for.', 'magnero-seo' ) );

		return $notices;
	}

	/**
	 * Prints the notice of the current request: one of this screen's own, or else the shared one.
	 */
	private function print_notice(): void {
		$code = PanelKit::query( PanelKit::NOTICE_ARG );
		$own  = $this->notices();

		if ( null !== $code && isset( $own[ $code ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $own[ $code ][0] ) . ' inline" role="status"><p>' . esc_html( $own[ $code ][1] ) . '</p></div>';

			if ( 'policy_invalid' === $code ) {
				$this->render_policy_errors();
			}

			return;
		}

		PanelKit::print_notice();
	}

	/**
	 * Prints the paginated list of posts with their stored results.
	 */
	private function render_list(): void {
		$label       = PanelKit::query_choice( 'label', self::LABELS );
		$cornerstone = '1' === PanelKit::query( 'cornerstone' );
		$search      = sanitize_text_field( (string) PanelKit::query( 's' ) );
		$page        = PanelKit::query_int( 'paged', 1 );

		$args   = array(
			'label' => $label,
			's'     => $search,
		);
		$query  = $this->list_query( $label, $cornerstone, $search, $page );
		$policy = $this->service->policy();

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Posts', 'magnero-seo' ) . '</h3></header>';

		$this->render_filters( $label, $cornerstone, $search );

		if ( $cornerstone ) {
			$args['cornerstone'] = '1';
		}

		if ( array() === $query->posts ) {
			echo '<p>' . esc_html__( 'No post matches. Start an analysis run above, or change the filter.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		Ui::table_open( __( 'Analysed posts', 'magnero-seo' ), 'magneroseo-analysis-table', 'widefat striped magneroseo-table' );
		echo '<thead><tr>';

		foreach ( array( __( 'Title', 'magnero-seo' ), __( 'Type', 'magnero-seo' ), __( 'Score', 'magnero-seo' ), __( 'Checks', 'magnero-seo' ), __( 'Words', 'magnero-seo' ), __( 'Keyphrase', 'magnero-seo' ), __( 'Analysed', 'magnero-seo' ), '' ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$this->render_row( $post, array_merge( $args, array( 'paged' => $page ) ), $policy );
			}
		}

		echo '</tbody>';
		Ui::table_close();

		// The foot of the list: the way to the other pages (the pager of the screens, unchanged).
		echo '<div class="magneroseo-table-footer">';
		PanelKit::print_pagination( (int) $query->found_posts, self::PER_PAGE, $page, $this->slug(), $args );
		echo '</div></div>';
	}

	/**
	 * The query for one page of the list.
	 *
	 * @param string $label       One of LABELS.
	 * @param bool   $cornerstone Whether only cornerstones are listed.
	 * @param string $search      Title search text.
	 * @param int    $page        Page, 1-based.
	 */
	private function list_query( string $label, bool $cornerstone, string $search, int $page ): WP_Query {
		$meta = array();

		if ( 'none' === $label ) {
			$meta[] = array(
				'key'     => $this->names->analysis_meta,
				'compare' => 'NOT EXISTS',
			);
		} elseif ( 'all' !== $label ) {
			$meta[] = array(
				'key'     => $this->names->analysis_meta,
				'value'   => '"lb":"' . $label . '"',
				'compare' => 'LIKE',
			);
		}

		if ( $cornerstone ) {
			$meta[] = array(
				'key'     => $this->names->focus_meta,
				'value'   => '"c":true',
				'compare' => 'LIKE',
			);
		}

		$args = array(
			'post_type'              => $this->support->post_types(),
			'post_status'            => 'publish',
			'has_password'           => false,
			'orderby'                => 'ID',
			'order'                  => 'DESC',
			'posts_per_page'         => self::PER_PAGE,
			'paged'                  => $page,
			'ignore_sticky_posts'    => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => true,
			'lazy_load_term_meta'    => false,
		);

		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		if ( array() !== $meta ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The list filter of an admin screen: one bounded page per request, on the product's own meta keys, only when a filter is chosen.
			$args['meta_query'] = $meta;
		}

		return new WP_Query( $args );
	}

	/**
	 * Prints the filter form (a GET form: it only reads).
	 *
	 * @param string $label       Chosen label filter.
	 * @param bool   $cornerstone Whether only cornerstones are listed.
	 * @param string $search      Title search text.
	 */
	private function render_filters( string $label, bool $cornerstone, string $search ): void {
		$choices = array(
			'all'         => __( 'All results', 'magnero-seo' ),
			'good'        => __( 'Good', 'magnero-seo' ),
			'warning'     => __( 'Warning', 'magnero-seo' ),
			'problem'     => __( 'Problem', 'magnero-seo' ),
			'unavailable' => __( 'No score', 'magnero-seo' ),
			'none'        => __( 'Not analysed yet', 'magnero-seo' ),
		);

		// The toolbar of the original list: the search first, then the choices. Still a GET form with the same names, so a filter is an address that can be shared.
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="magneroseo-toolbar"><input type="hidden" name="page" value="' . esc_attr( $this->slug() ) . '" /><div class="magneroseo-toolbar-group">';
		echo '<span class="magneroseo-search"><label class="screen-reader-text" for="magneroseo-search">' . esc_html__( 'Title contains', 'magnero-seo' ) . '</label><input type="search" id="magneroseo-search" name="s" value="' . esc_attr( $search ) . '" maxlength="100" placeholder="' . esc_attr__( 'Title contains', 'magnero-seo' ) . '" autocomplete="off" /></span> ';
		echo '<label class="screen-reader-text" for="magneroseo-label">' . esc_html__( 'Show', 'magnero-seo' ) . '</label><select id="magneroseo-label" name="label">';

		foreach ( $choices as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $label, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}

		echo '</select> <label class="magneroseo-toggle-label"><input type="checkbox" name="cornerstone" value="1"' . checked( $cornerstone, true, false ) . ' /> ' . esc_html__( 'Cornerstone only', 'magnero-seo' ) . '</label> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'magnero-seo' ) . '</button></div></form>';
	}

	/**
	 * Prints one row of the list.
	 *
	 * @param WP_Post                   $post   The post.
	 * @param array<string, string|int> $args   Query arguments to keep on the details link.
	 * @param EffectivePolicy|null      $policy The policy in force, null when the stored one cannot be read.
	 */
	private function render_row( WP_Post $post, array $args, ?EffectivePolicy $policy ): void {
		$id     = (int) $post->ID;
		$result = $this->service->result( $id );
		$focus  = $this->service->focus( $id );
		$title  = wp_strip_all_tags( get_the_title( $post ) );
		$type   = get_post_type_object( (string) $post->post_type );

		echo '<tr><td>' . esc_html( '' === $title ? __( '(no title)', 'magnero-seo' ) : $title );

		if ( current_user_can( 'edit_post', $id ) ) {
			$edit = get_edit_post_link( $id, 'raw' );

			if ( is_string( $edit ) && '' !== $edit ) {
				echo ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'magnero-seo' ) . '</a>';
			}
		}

		echo '</td><td>' . esc_html( null === $type ? (string) $post->post_type : $type->labels->singular_name ) . '</td>';

		if ( null === $result ) {
			echo '<td>–</td><td>–</td><td>–</td>';
		} else {
			$counts = $result->counts();

			echo '<td>';
			PanelKit::print_badge( $this->score_text( $result ), Messages::tone( $result->label ) );
			echo '</td>';
			echo '<td>' . esc_html( sprintf( /* translators: 1: good, 2: warning, 3: problem checks */ __( '%1$d good, %2$d warning, %3$d problem', 'magnero-seo' ), $counts['good'], $counts['warning'], $counts['problem'] ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $result->words ) ) . '</td>';
		}

		echo '<td>' . ( null !== $focus && null !== $focus->primary ? esc_html( $focus->primary->text ) : '–' );

		if ( null !== $focus && $focus->cornerstone ) {
			echo ' ';
			PanelKit::print_badge( __( 'Cornerstone', 'magnero-seo' ), 'is-success' );
		}

		echo '</td>';
		echo '<td>' . esc_html( null === $result ? '–' : PanelKit::time( $result->analyzed_at ) . $this->age_note( $result, $policy ) ) . '</td>';
		echo '<td><a class="button button-small" href="' . esc_url( PanelKit::url( $this->slug(), array_merge( $args, array( 'analysis_post' => $id ) ) ) ) . '">' . esc_html__( 'Details', 'magnero-seo' ) . '</a></td></tr>';
	}

	/**
	 * Prints the details of one post: every check, and the keyphrase form.
	 *
	 * @param int $id Post id.
	 */
	private function render_detail( int $id ): void {
		$post = get_post( $id );

		if ( ! $post instanceof WP_Post || ! $this->support->supports_post_type( (string) $post->post_type ) ) {
			echo '<div class="magneroseo-card"><p>' . esc_html__( 'That post does not exist or is not analysed.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		$title = wp_strip_all_tags( get_the_title( $post ) );

		// The detail of one post as the drawer of the original design: a card on the page without the script, a layer with it. It exists only for a post of a supported
		// type (checked above), and the marker that opens it is not printed for the page that follows a change that worked, so that its notice and the list stay in view.
		if ( ! in_array( PanelKit::query( PanelKit::NOTICE_ARG ), array( 'analyzed', 'focus_queued', 'focus_deferred', 'focus_saved_only', 'focus_cleared' ), true ) ) {
			echo '<span hidden data-magneroseo-initial-layer="magneroseo-analysis-detail"></span>';
		}

		Ui::layer_open( 'magneroseo-analysis-detail', sprintf( /* translators: %s: post title */ __( 'Details: %s', 'magnero-seo' ), '' === $title ? __( '(no title)', 'magnero-seo' ) : $title ), 'drawer' );

		$reason = $this->service->ineligible( $post );

		if ( null !== $reason ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( Messages::code( $reason ) ) . ' ' . esc_html__( 'Only published posts without a password are analysed.', 'magnero-seo' ) . '</p></div>';
		}

		$result = $this->service->result( $id );

		if ( null === $result ) {
			echo '<p>' . esc_html__( 'This post has no stored result yet.', 'magnero-seo' ) . '</p>';
		} else {
			$this->render_result( $result );
		}

		$this->render_reuse( $id );
		$this->render_forms( $post );

		Ui::layer_foot( 'drawer' );

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );
	}

	/**
	 * The words of the score of a result: the number and its band, or "No score" for a result in which no check counts (never a number that is not there).
	 *
	 * @param AnalysisResult $result The stored result.
	 */
	private function score_text( AnalysisResult $result ): string {
		return $result->has_score() ? (string) $result->score . ' · ' . Messages::status( $result->label ) : Messages::result_label( $result->label );
	}

	/**
	 * What to add to the time of a result in the list: it was made by older rules, or under another policy than the one in force now.
	 *
	 * @param AnalysisResult       $result The stored result.
	 * @param EffectivePolicy|null $policy The policy in force, null when the stored one cannot be read.
	 */
	private function age_note( AnalysisResult $result, ?EffectivePolicy $policy ): string {
		if ( $result->is_stale() ) {
			return ' · ' . __( 'older rules', 'magnero-seo' );
		}

		if ( null !== $policy && ! $result->matches_policy( $policy ) ) {
			return ' · ' . __( 'other policy', 'magnero-seo' );
		}

		return true === $this->service->dependencies_changed( $result ) ? ' · ' . __( 'dependencies changed', 'magnero-seo' ) : '';
	}

	/**
	 * Prints the score and every check of a result.
	 *
	 * @param AnalysisResult $result The stored result.
	 */
	private function render_result( AnalysisResult $result ): void {
		echo '<p>';
		PanelKit::print_badge( $this->score_text( $result ), Messages::tone( $result->label ) );
		echo ' ' . esc_html( sprintf( /* translators: 1: time, 2: number of words */ __( 'Analysed %1$s, %2$s words.', 'magnero-seo' ), PanelKit::time( $result->analyzed_at ), number_format_i18n( $result->words ) ) ) . '</p>';

		if ( ! $result->has_score() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'No check counts for this post: every check was switched off by the analysis policy, or none of them applied. There is no score, and none is shown as 0 or 100.', 'magnero-seo' ) . '</p></div>';
		}

		if ( $result->is_stale() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This result was made by older rules. Analyse the post again to update it.', 'magnero-seo' ) . '</p></div>';
		}

		$this->render_policy_state( $result );
		$this->render_provenance( $result );

		echo '<p class="description">' . esc_html__( 'The score is the weighted share of the checks below that pass. It is a checklist summary, not a ranking prediction, and a hint does not count.', 'magnero-seo' ) . '</p>';

		foreach ( RuleCatalog::groups() as $group ) {
			$findings = $result->in_group( $group );

			if ( array() === $findings ) {
				continue;
			}

			echo '<h4>' . esc_html( Messages::group( $group ) ) . '</h4>';
			echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'Checks of the post', 'magnero-seo' ) . '"><table class="magneroseo-table striped"><thead><tr><th>' . esc_html__( 'Check', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Status', 'magnero-seo' ) . '</th><th>' . esc_html__( 'What was found', 'magnero-seo' ) . '</th></tr></thead><tbody>';

			foreach ( $findings as $finding ) {
				echo '<tr><td>' . esc_html( Messages::rule( $finding->id ) ) . '</td><td>';
				PanelKit::print_badge( Messages::status( $finding->status ), Messages::tone( $finding->status ) );
				echo '</td><td>' . esc_html( Messages::finding( $finding ) ) . '</td></tr>';
			}

			echo '</tbody></table></div>';
		}
	}

	/**
	 * Prints whether the result was made under the policy in force now, and which checks the policy had switched off when it was made.
	 *
	 * @param AnalysisResult $result The stored result.
	 */
	private function render_policy_state( AnalysisResult $result ): void {
		$policy = $this->service->policy();

		if ( null === $policy ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( Messages::code( 'policy_unreadable' ) ) . '</p></div>';
		} elseif ( ! $result->is_stale() && ! $result->matches_policy( $policy ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( '' === $result->policy_digest ? __( 'This result does not record the analysis policy it was made under. Analyse the post again to apply the policy in force now.', 'magnero-seo' ) : __( 'This result was made under another analysis policy than the one in force now. Analyse the post again to apply the current policy.', 'magnero-seo' ) ) . '</p></div>';
		}

		if ( array() === $result->disabled ) {
			return;
		}

		$names = array_map( static fn ( string $id ): string => Messages::rule( $id ), $result->disabled );

		echo '<p class="description">' . esc_html( sprintf( /* translators: %s: names of the checks */ __( 'Switched off by the policy when this result was made (they are not in the table or in the score): %s.', 'magnero-seo' ), implode( ', ', $names ) ) ) . '</p>';
	}

	/**
	 * Prints where the text of a result came from and how complete it is, with what is missing when it is not complete. "Full" is explained, not just claimed.
	 *
	 * @param AnalysisResult $result The stored result.
	 */
	private function render_provenance( AnalysisResult $result ): void {
		$render = $result->render;

		if ( null === $render ) {
			echo '<p class="description">' . esc_html__( 'This result does not record where its text came from (it was made by an older version), so how complete it is cannot be said.', 'magnero-seo' ) . '</p>';

			return;
		}

		echo '<p>' . esc_html__( 'Text read:', 'magnero-seo' ) . ' ' . esc_html( Messages::render_adapter( $render->adapter ) . ( '' === $render->provider ? '' : ' ' . $render->provider ) ) . ' ';
		PanelKit::print_badge( Messages::coverage( $render->coverage ), Messages::coverage_tone( $render->coverage ) );
		echo '</p>';

		$reason = Messages::coverage_reason( $render->reason );

		if ( '' !== $reason ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $reason ) . '</p></div>';
		}

		if ( true === $this->service->dependencies_changed( $result ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Something this text was rendered with has changed since this result was made: the theme, a plugin, WordPress, or a shared item such as a reusable block, a template part, a navigation menu, a builder template or global widget, or the definition of a field. The result may no longer describe the page; analyse the post again (or start the analysis run for every post). Values that fields and options hold are not watched.', 'magnero-seo' ) . '</p></div>';
		}

		if ( $render->is_stored() ) {
			echo '<p class="description">' . esc_html__( 'The policy reads the saved text only: the shortcodes were removed and nothing was rendered, so what shortcodes, blocks that print at run time and page builders output is not analysed.', 'magnero-seo' ) . '</p>';
		} elseif ( $render->is_full() ) {
			echo '<p class="description">' . esc_html__( 'Full means the blocks and shortcodes of the content were expanded the way a visitor would get them, with no request to any address. It does not mean a page view: the theme template, the header and the footer, and what other plugins add around the content were not part of it.', 'magnero-seo' ) . '</p>';
		}
	}

	/**
	 * Prints the other pages that use the focus keyphrase of a post, as the person who looks may see them. The stored result holds only the number of public pages; this list
	 * is made when the page is shown, for this person, and nothing of it is stored.
	 *
	 * @param int $id Post id.
	 */
	private function render_reuse( int $id ): void {
		$answer = $this->actions->keyword_reuse( $id );
		$reuse  = $answer['reuse'];

		// No keyphrase, no such post or no right: nothing is listed and nothing says why (a post the person may not see is not mentioned).
		if ( 'ok' !== $answer['status'] || null === $reuse ) {
			return;
		}

		echo '<h4>' . esc_html__( 'Other pages with this keyphrase', 'magnero-seo' ) . '</h4>';

		if ( array() === $reuse['matches'] ) {
			echo '<p>' . esc_html( $reuse['complete'] ? __( 'No other page that you may see uses this focus keyphrase.', 'magnero-seo' ) : __( 'No other page was found, but the look-up did not cover every page, so this does not say that no other page uses it.', 'magnero-seo' ) ) . '</p>';
		} else {
			echo '<ul>';

			foreach ( $reuse['matches'] as $match ) {
				$status = get_post_status_object( $match['status'] );
				$title  = '' === $match['title'] ? __( '(no title)', 'magnero-seo' ) : $match['title'];

				echo '<li>' . esc_html( $title ) . ' <span class="description">(' . esc_html( null === $status ? $match['status'] : $status->label ) . ')</span>';

				if ( current_user_can( 'edit_post', $match['id'] ) ) {
					$edit = get_edit_post_link( $match['id'], 'raw' );

					if ( is_string( $edit ) && '' !== $edit ) {
						echo ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'magnero-seo' ) . '</a>';
					}
				}

				echo '</li>';
			}

			echo '</ul>';
		}

		if ( $reuse['capped'] ) {
			echo '<p class="description">' . esc_html__( 'More pages use it than are listed here.', 'magnero-seo' ) . '</p>';
		} elseif ( ! $reuse['complete'] ) {
			echo '<p class="description">' . esc_html__( 'The look-up stopped before it had looked at every page, so the list can be incomplete.', 'magnero-seo' ) . '</p>';
		}

		if ( $reuse['limited'] ) {
			echo '<p class="description">' . esc_html__( 'Some drafts and private pages were not checked against your rights, so they are not listed.', 'magnero-seo' ) . '</p>';
		}

		echo '<p class="description">' . esc_html__( 'The saved result counts public pages only. This list is made for you each time it is shown: drafts, pending and private pages appear only where you may edit them.', 'magnero-seo' ) . '</p>';
	}

	/**
	 * Prints the analysis policy: how it stands and, for an administrator, the form that changes it (one revision-checked save: a form made from an older revision is refused).
	 * Everybody who may view the reports sees it, read-only.
	 */
	private function render_policy(): void {
		$view = $this->actions->analysis_policy();

		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'Analysis policy', 'magnero-seo' ) . '</h3>';

		if ( null === $view ) {
			echo '<p>' . esc_html__( 'The analysis policy is not available here, so the default policy is in use.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		if ( ! $view['wired'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( Messages::policy_status( 'unavailable' ) ) . '</p></div>';
		} elseif ( null === $view['digest'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( Messages::policy_status( 'blocked' ) ) . '</p></div></div>';

			return;
		}

		$editable = $view['writable'] && $this->gates->can_site_work();

		echo '<p>' . esc_html( $view['revision'] > 0 ? sprintf( /* translators: %d: revision number of the stored policy */ __( 'A policy of this site is stored (revision %d).', 'magnero-seo' ), $view['revision'] ) : __( 'No policy of this site is stored: the default policy is in use.', 'magnero-seo' ) ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Changing the policy recomputes nothing. A result made under another policy is marked so and is replaced when the post is analysed again (start the analysis run to do it for every post).', 'magnero-seo' ) . '</p>';

		if ( $editable ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			PanelKit::print_form_fields( self::POLICY_ACTION );
			echo '<input type="hidden" name="expected_revision" value="' . esc_attr( (string) $view['revision'] ) . '" />';
		}

		$this->render_policy_settings( $view, $editable );
		$this->render_policy_rules( $view, $editable );

		if ( $editable ) {
			echo '<p><label><input type="checkbox" name="reset" value="1" /> ' . esc_html__( 'Start from the default policy (every setting above is then ignored)', 'magnero-seo' ) . '</label></p>';
			echo '<div class="magneroseo-card-foot"><button type="submit" class="button button-primary">' . esc_html__( 'Save policy', 'magnero-seo' ) . '</button></div></form>';
		}

		echo '</div>';
	}

	/**
	 * Prints the two settings of the policy that are not rules: how the text of a post is read, and whether a save asks for a new analysis.
	 *
	 * @param array<string, mixed> $view     The policy as Actions gives it.
	 * @param bool                 $editable Whether the form is shown.
	 *
	 * @phpstan-param PolicyView $view
	 */
	private function render_policy_settings( array $view, bool $editable ): void {
		$mode = (string) $view['render_mode'];
		$auto = true === $view['auto'];

		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'How the text is read', 'magnero-seo' ) . '</th><td>';

		if ( $editable ) {
			echo '<select name="render_mode" aria-label="' . esc_attr__( 'How the text is read', 'magnero-seo' ) . '">';

			foreach ( EffectivePolicy::RENDER_MODES as $choice ) {
				echo '<option value="' . esc_attr( $choice ) . '"' . selected( $mode, $choice, false ) . '>' . esc_html( Messages::render_mode( $choice ) ) . '</option>';
			}

			echo '</select>';
		} else {
			echo esc_html( Messages::render_mode( $mode ) );
		}

		echo '<p class="description">' . esc_html__( 'Rendered: blocks and shortcodes are expanded as for a visitor (a page builder renders through its own code, and the result says how complete that was). Saved text: the text as stored, shortcodes removed; nothing runs.', 'magnero-seo' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Analyse after a save', 'magnero-seo' ) . '</th><td>';

		if ( $editable ) {
			echo '<input type="hidden" name="auto" value="0" /><label class="magneroseo-toggle-label"><input type="checkbox" name="auto" value="1"' . checked( $auto, true, false ) . ' /> ' . esc_html__( 'Ask for a new analysis in the background when a post is saved (nothing is analysed while it is being saved)', 'magnero-seo' ) . '</label>';
		} else {
			echo esc_html( $auto ? __( 'Yes, in the background.', 'magnero-seo' ) : __( 'No.', 'magnero-seo' ) );
		}

		echo '</td></tr></tbody></table>';
	}

	/**
	 * Prints the rules of the policy: which count and with what weight. The notes that never weigh anything are named below the table.
	 *
	 * @param array<string, mixed> $view     The policy as Actions gives it.
	 * @param bool                 $editable Whether the form is shown.
	 *
	 * @phpstan-param PolicyView $view
	 */
	private function render_policy_rules( array $view, bool $editable ): void {
		$notes = array();

		echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'Checks and their weights', 'magnero-seo' ) . '"><table class="magneroseo-table striped"><thead><tr>';

		foreach ( array( __( 'Check', 'magnero-seo' ), __( 'Group', 'magnero-seo' ), __( 'Counts', 'magnero-seo' ), __( 'Weight (0 to 100)', 'magnero-seo' ), __( 'Default weight', 'magnero-seo' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $view['rules'] as $rule ) {
			$id   = $rule['rule'];
			$name = Messages::rule( $id );

			if ( ! $rule['configurable'] ) {
				$notes[] = $name;

				continue;
			}

			echo '<tr><td>' . esc_html( $name ) . '</td><td>' . esc_html( Messages::group( $rule['group'] ) ) . '</td><td>';

			if ( $editable ) {
				echo '<input type="hidden" name="rule_enabled_' . esc_attr( $id ) . '" value="0" /><input type="checkbox" name="rule_enabled_' . esc_attr( $id ) . '" value="1" aria-label="' . esc_attr( $name ) . '"' . checked( $rule['enabled'], true, false ) . ' />';
				echo '</td><td><input type="number" class="small-text" name="rule_weight_' . esc_attr( $id ) . '" min="0" max="100" step="1" value="' . esc_attr( (string) $rule['weight'] ) . '" aria-label="' . esc_attr( sprintf( /* translators: %s: name of a check */ __( 'Weight of %s', 'magnero-seo' ), $name ) ) . '" />';
			} else {
				PanelKit::print_badge( $rule['enabled'] ? __( 'On', 'magnero-seo' ) : __( 'Off', 'magnero-seo' ), $rule['enabled'] ? 'is-success' : '' );
				echo '</td><td>' . esc_html( (string) $rule['weight'] );
			}

			echo '</td><td>' . esc_html( (string) $rule['default_weight'] ) . '</td></tr>';
		}

		echo '</tbody></table></div>';

		if ( array() !== $notes ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: %s: names of the notes */ __( 'These are notes, not checks: they say why a group of checks did not apply or is not complete, never weigh anything and cannot be switched off: %s.', 'magnero-seo' ), implode( ', ', $notes ) ) ) . '</p>';
		}
	}

	/**
	 * Prints the refusals of the last policy form, from the address (codes only, never text that was posted).
	 */
	private function render_policy_errors(): void {
		$raw = PanelKit::query( 'pe' );

		if ( null === $raw || 1 !== preg_match( '/^[a-z_]{1,40}:[a-z_]{1,24}(?:,[a-z_]{1,40}:[a-z_]{1,24}){0,39}$/D', $raw ) ) {
			return;
		}

		echo '<div class="notice notice-error inline"><ul>';

		foreach ( explode( ',', $raw ) as $pair ) {
			[ $field, $code ] = explode( ':', $pair, 2 );

			if ( RuleCatalog::has( $field ) ) {
				$name = Messages::rule( $field );
			} elseif ( 'render_mode' === $field ) {
				$name = __( 'How the text is read', 'magnero-seo' );
			} elseif ( 'auto' === $field ) {
				$name = __( 'Analyse after a save', 'magnero-seo' );
			} else {
				$name = __( 'Policy', 'magnero-seo' );
			}

			echo '<li>' . esc_html( $name . ': ' . Messages::policy_error( $code ) ) . '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * Prints the keyphrase form and the analyse-again form of a post.
	 *
	 * @param WP_Post $post The post.
	 */
	private function render_forms( WP_Post $post ): void {
		$id    = (int) $post->ID;
		$focus = $this->service->focus( $id );

		echo '<h4>' . esc_html__( 'Keyphrases', 'magnero-seo' ) . '</h4>';
		$this->render_form_errors();

		if ( ! $this->gates->can_work_on( $id ) ) {
			echo '<p>' . esc_html__( 'You are not allowed to change the keyphrases of this post here.', 'magnero-seo' ) . '</p>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			PanelKit::print_form_fields( self::SAVE_ACTION );
			echo '<input type="hidden" name="post" value="' . esc_attr( (string) $id ) . '" />';
			echo '<table class="form-table" role="presentation"><tbody>';
			echo '<tr><th scope="row"><label for="magneroseo-primary">' . esc_html__( 'Focus keyphrase', 'magnero-seo' ) . '</label></th><td><input type="text" class="regular-text" id="magneroseo-primary" name="primary" maxlength="' . esc_attr( (string) Keyphrase::MAX_CHARS ) . '" value="' . esc_attr( null !== $focus && null !== $focus->primary ? $focus->primary->text : '' ) . '" /><p class="description">' . esc_html( sprintf( /* translators: 1: most words, 2: most characters */ __( 'Up to %1$d words and %2$d characters, plain text, no markup.', 'magnero-seo' ), Keyphrase::MAX_WORDS, Keyphrase::MAX_CHARS ) ) . '</p></td></tr>';
			echo '<tr><th scope="row"><label for="magneroseo-extra">' . esc_html__( 'Additional keyphrases', 'magnero-seo' ) . '</label></th><td><textarea id="magneroseo-extra" name="extra" rows="3" class="large-text" maxlength="600">' . esc_textarea( null === $focus ? '' : implode( "\n", array_map( static fn ( Keyphrase $phrase ): string => $phrase->text, $focus->extra ) ) ) . '</textarea><p class="description">' . esc_html( sprintf( /* translators: %d: most additional keyphrases */ __( 'One per line, up to %d.', 'magnero-seo' ), Focus::MAX_EXTRA ) ) . '</p></td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'Cornerstone', 'magnero-seo' ) . '</th><td><input type="hidden" name="cornerstone" value="0" /><label><input type="checkbox" name="cornerstone" value="1"' . checked( null !== $focus && $focus->cornerstone, true, false ) . ' /> ' . esc_html__( 'This is a pillar page: it is expected to be the most complete page of its subject.', 'magnero-seo' ) . '</label></td></tr>';
			echo '</tbody></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Save and analyse again', 'magnero-seo' ) . '</button></p></form>';
		}

		if ( ! $this->gates->can_work_on( $id ) ) {
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( self::ANALYZE_ACTION );
		echo '<input type="hidden" name="post" value="' . esc_attr( (string) $id ) . '" /><p><button type="submit" class="button">' . esc_html__( 'Analyse this post again', 'magnero-seo' ) . '</button></p></form>';
	}

	/**
	 * Prints the refusals of the last save, from the address (codes only, never text that was posted).
	 */
	private function render_form_errors(): void {
		$raw = PanelKit::query( 'fe' );

		if ( null === $raw || 1 !== preg_match( '/^(?:(?:primary|extra|cornerstone):[a-z_]{1,20})(?:,(?:primary|extra|cornerstone):[a-z_]{1,20}){0,2}$/D', $raw ) ) {
			return;
		}

		$fields = array(
			'primary'     => __( 'Focus keyphrase', 'magnero-seo' ),
			'extra'       => __( 'Additional keyphrases', 'magnero-seo' ),
			'cornerstone' => __( 'Cornerstone', 'magnero-seo' ),
		);

		echo '<div class="notice notice-error inline"><ul>';

		foreach ( explode( ',', $raw ) as $pair ) {
			[ $field, $code ] = explode( ':', $pair, 2 );

			echo '<li>' . esc_html( $fields[ $field ] . ': ' . $this->error_text( $code ) ) . '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * The sentence for a refusal code of the keyphrase form.
	 *
	 * @param string $code The code.
	 */
	private function error_text( string $code ): string {
		return match ( $code ) {
			Keyphrase::ERROR_TYPE => __( 'The value is not text.', 'magnero-seo' ),
			Keyphrase::ERROR_ENCODING => __( 'The text is not valid UTF-8.', 'magnero-seo' ),
			Keyphrase::ERROR_MARKUP => __( 'Markup (the characters < and >) is not allowed.', 'magnero-seo' ),
			Keyphrase::ERROR_CONTROL => __( 'Control characters are not allowed.', 'magnero-seo' ),
			Keyphrase::ERROR_EMPTY => __( 'A keyphrase needs at least one word.', 'magnero-seo' ),
			Keyphrase::ERROR_LONG => __( 'A keyphrase is too long.', 'magnero-seo' ),
			Keyphrase::ERROR_WORDS => __( 'A keyphrase has too many words.', 'magnero-seo' ),
			Focus::ERROR_EXTRA_COUNT => __( 'There are too many additional keyphrases.', 'magnero-seo' ),
			Focus::ERROR_DUPLICATE => __( 'Two keyphrases are the same.', 'magnero-seo' ),
			Focus::ERROR_FLAG => __( 'The cornerstone value was not understood.', 'magnero-seo' ),
			default => __( 'The value was refused.', 'magnero-seo' ),
		};
	}
}
