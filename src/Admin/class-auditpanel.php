<?php
/**
 * The site audit screen: site checks, the last post audit, history, ignore controls and the list of posts per rule.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Analysis\Audit\AuditCatalog;
use MagneroSEO\Domain\Analysis\Audit\AuditState;
use MagneroSEO\Domain\Analysis\Audit\IgnoreList;
use MagneroSEO\Domain\Analysis\Audit\PostIssues;
use MagneroSEO\Infrastructure\Queue\StorageNames;
use MagneroSEO\Infrastructure\WordPress\Analysis\Actions;
use MagneroSEO\Infrastructure\WordPress\Analysis\AuditService;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates;
use MagneroSEO\Infrastructure\WordPress\Analysis\JobControls;
use MagneroSEO\Infrastructure\WordPress\Analysis\Messages;
use MagneroSEO\Infrastructure\WordPress\Analysis\PanelKit;
use MagneroSEO\Infrastructure\WordPress\Analysis\SiteAuditHandler;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;

/**
 * Screen "Site audit" of the Magnero SEO menu (ANA-06). It separates what is checked from what is not:
 *
 *  - STORED-SOURCE checks, which are run: site-level checks worked out now from settings and the state of WordPress, and post-level
 *    checks worked out by the background audit from stored posts, the stored content analysis and the stored link scan. No request
 *    is made to the live site.
 *  - LIVE checks (what the live page or robots.txt really answers, status codes, redirect chains), which are NOT run in this build and
 *    are listed as not run, never as passed.
 *
 * It shows the background audit (start, progress, cancel, retry, errors), site findings, the counts of the last finished audit per
 * rule with the number of posts that could not be checked for lack of a scan, a short history of earlier audits, the ignored findings
 * with a way back, and, per rule, a paginated list of the posts that break it. Ignoring is a POST with a nonce and the content
 * permission; counts are as of the last audit and the lists hide ignored findings at once.
 */
final class AuditPanel {

	public const IGNORE_ACTION = 'magneroseo-audit-ignore';

	/**
	 * The action that prints the HTTP phase of the audit in place of the card of the checks that are not run: the diagnostics module hooks it only while it is registered (see
	 * render_live_checks()).
	 */
	public const LIVE_ACTION = 'magneroseo_audit_live_checks';

	private const PER_PAGE = 20;

	/**
	 * Creates the panel.
	 *
	 * @param JobControls     $jobs       The job box and its handler.
	 * @param AuditService    $audit      The audit service.
	 * @param AdminNavigation $navigation The screens (for page slugs).
	 * @param ObjectSupport   $support    Supported post types.
	 * @param StorageNames    $names      Storage names (meta key of the lists).
	 * @param Gates           $gates      Who may view the reports and change content work.
	 * @param Actions         $actions    The permission-checked operations.
	 */
	public function __construct(
		private readonly JobControls $jobs,
		private readonly AuditService $audit,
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

		add_action( 'admin_post_' . self::IGNORE_ACTION, array( $this, 'handle_ignore' ) );
	}

	/**
	 * The admin page slug of this screen.
	 */
	public function slug(): string {
		return $this->navigation->slug( 'audit' );
	}

	/**
	 * Prints the screen.
	 */
	public function render(): void {
		if ( ! $this->gates->can_reports() ) {
			Ui::state( 'locked', __( 'You are not allowed to view the site audit', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ) );

			return;
		}

		PanelKit::print_notice();

		$ignore = $this->audit->ignore_list();

		echo '<div class="magneroseo-card"><div id="magneroseo-jobs-audit" data-magneroseo-refresh="10" data-magneroseo-refresh-while="job">';

		$this->jobs->render(
			SiteAuditHandler::TYPE,
			__( 'Audit run', 'magnero-seo' ),
			__( 'Checks every published post from stored data: the title and description that would be printed, indexing and canonical decisions, and the stored content analysis and link scan. No request is made to the live site.', 'magnero-seo' ),
			array(
				'audited'  => __( 'Audited', 'magnero-seo' ),
				'clean'    => __( 'Without findings', 'magnero-seo' ),
				'critical' => __( 'Critical findings', 'magnero-seo' ),
				'warning'  => __( 'Warnings', 'magnero-seo' ),
				'info'     => __( 'Hints', 'magnero-seo' ),
				'ignored'  => __( 'Ignored findings', 'magnero-seo' ),
				'failed'   => __( 'Failed', 'magnero-seo' ),
				'blocked'  => __( 'Left as it is (newer data)', 'magnero-seo' ),
			)
		);

		echo '</div></div>';

		if ( null === $ignore ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored ignore list is damaged or was written by a newer version of this plugin, so findings cannot be ignored or restored here and the audit job is paused.', 'magnero-seo' ) . '</p></div>';
		}

		$rule = PanelKit::query( 'audit_rule' );

		if ( null !== $rule && AuditCatalog::has( $rule ) && AuditCatalog::PHASE_STORED === AuditCatalog::phase( $rule ) && AuditCatalog::SCOPE_POST === AuditCatalog::scope( $rule ) ) {
			$this->render_rule_list( $rule, $ignore ?? IgnoreList::blank() );
		}

		$this->render_site( $ignore ?? IgnoreList::blank() );
		$this->render_posts( $ignore ?? IgnoreList::blank() );
		$this->render_history();
		$this->render_live_checks();
	}

	/**
	 * Form target: ignores or restores a finding.
	 */
	public function handle_ignore(): void {
		// The coarse gate lets either kind of user in; Actions decides per operation (post right or site-work right).
		PanelKit::authorize( self::IGNORE_ACTION, $this->gates->can_content() || $this->gates->can_site_work() );

		$operation = PanelKit::posted_choice( 'operation', AuditService::OPERATIONS );
		$rule      = PanelKit::posted( 'rule' );
		$post_id   = PanelKit::posted_int( 'post' );
		$args      = array();

		if ( null === $operation || ! is_string( $rule ) || ! AuditCatalog::has( $rule ) ) {
			PanelKit::back( $this->slug(), 'bad_request' );
		}

		if ( str_ends_with( $operation, '_post' ) && null === $post_id ) {
			PanelKit::back( $this->slug(), 'bad_request' );
		}

		$back = PanelKit::posted( 'back_rule' );

		if ( is_string( $back ) && AuditCatalog::has( $back ) ) {
			$args['audit_rule'] = $back;
		}

		$status = $this->actions->ignore( $operation, $rule, $post_id ?? 0 );

		PanelKit::back(
			$this->slug(),
			match ( $status ) {
				AuditService::IGNORE_SAVED => str_starts_with( $operation, 'un' ) ? 'unignored' : 'ignored',
				AuditService::IGNORE_FULL => 'ignore_full',
				AuditService::IGNORE_INVALID => 'bad_request',
				Actions::FORBIDDEN => 'forbidden',
				default => 'ignore_failed',
			},
			$args
		);
	}

	/**
	 * Prints the site-level findings.
	 *
	 * @param IgnoreList $ignore The ignore list.
	 */
	private function render_site( IgnoreList $ignore ): void {
		$findings = array_values( array_filter( $this->audit->site_findings(), static fn ( string $rule ): bool => ! $ignore->is_ignored( $rule ) ) );

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Site checks', 'magnero-seo' );
		Ui::tip( __( 'Worked out now from settings and the state of WordPress. Nothing is requested from the live site.', 'magnero-seo' ), __( 'Site checks', 'magnero-seo' ), 'magneroseo-audit-site-about' );
		echo '</h3></header>';

		if ( array() === $findings ) {
			echo '<p>' . esc_html__( 'No site-level finding.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		$this->render_severity_filter( 'magneroseo-audit-site' );

		Ui::table_open( __( 'Findings of the site', 'magnero-seo' ), 'magneroseo-audit-site', 'widefat striped magneroseo-table' );
		echo '<thead><tr><th>' . esc_html__( 'Severity', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Finding', 'magnero-seo' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( $findings as $rule ) {
			echo '<tr' . ( '' === Messages::audit_tone( AuditCatalog::severity( $rule ) ) ? ' data-magneroseo-state="info"' : '' ) . '><td>';
			PanelKit::print_badge( Messages::audit_severity( AuditCatalog::severity( $rule ) ), Messages::audit_tone( AuditCatalog::severity( $rule ) ) );
			echo '</td><td><strong>' . esc_html( Messages::audit_rule( $rule ) ) . '</strong><br /><span class="description">' . esc_html( Messages::audit_help( $rule ) ) . '</span></td><td>';
			$this->print_ignore_button( 'ignore_rule', $rule, 0, __( 'Ignore', 'magnero-seo' ) );
			echo '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '</div>';
	}

	/**
	 * Prints the severity filter of a table of findings: a filter of the rows on the page (the script shows it), as the filter pills of the original audit list. A row that
	 * has a critical or a warning badge counts as "needs attention" by the script; a hint carries its own state word.
	 *
	 * @param string $table The id of the table the filter works on.
	 */
	private function render_severity_filter( string $table ): void {
		echo '<div class="magneroseo-toolbar" data-magneroseo-filter="' . esc_attr( $table ) . '" data-magneroseo-filter-items="tbody tr" hidden>';
		echo '<div class="magneroseo-toolbar-group"><div class="magneroseo-filters" role="group" aria-label="' . esc_attr__( 'Filter the findings on this page by severity', 'magnero-seo' ) . '">';
		echo '<button type="button" data-magneroseo-filter-value="all" aria-pressed="true">' . esc_html__( 'All', 'magnero-seo' ) . '</button>';
		echo '<button type="button" data-magneroseo-filter-value="attention" aria-pressed="false">' . esc_html__( 'Critical and warnings', 'magnero-seo' ) . '</button>';
		echo '<button type="button" data-magneroseo-filter-value="info" aria-pressed="false">' . esc_html__( 'Hints', 'magnero-seo' ) . '</button></div></div>';
		echo '<p class="magneroseo-result-count magneroseo-toolbar-end" data-magneroseo-filter-count role="status"></p></div>';
	}

	/**
	 * Prints the counts of the last finished post audit.
	 *
	 * @param IgnoreList $ignore The ignore list.
	 */
	private function render_posts( IgnoreList $ignore ): void {
		$state = $this->audit->state();

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Post checks (last finished audit)', 'magnero-seo' ) . '</h3></header>';

		if ( null === $state ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored audit state is damaged or was written by a newer version of this plugin, so it is shown nowhere and left as it is.', 'magnero-seo' ) . '</p></div></div>';

			return;
		}

		if ( null === $state->last ) {
			echo '<p>' . esc_html__( 'No audit has finished yet. Start one above.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		$last    = $state->last;
		$summary = $last['summary'];

		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: end time, 2: posts audited, 3: posts without findings */
				__( 'Finished %1$s: %2$s posts audited, %3$s without findings.', 'magnero-seo' ),
				PanelKit::time( $last['end'] ),
				number_format_i18n( $summary->posts ),
				number_format_i18n( $summary->clean )
			)
		) . '</p>';

		$this->print_unavailable_notice( $summary->unavailable );

		$rules = array_values( array_filter( AuditCatalog::order( array_keys( $summary->rules ) ), static fn ( string $rule ): bool => ! $ignore->is_ignored( $rule ) ) );

		// The numbers of the last finished audit, as the original audit puts its summary above the list: only what the state already holds (no score is made).
		Ui::metrics_open();
		Ui::metric( __( 'Audited', 'magnero-seo' ), number_format_i18n( $summary->posts ) );
		Ui::metric( __( 'Without findings', 'magnero-seo' ), number_format_i18n( $summary->clean ) );
		Ui::metric( __( 'Checks with findings', 'magnero-seo' ), number_format_i18n( count( $rules ) ), __( 'Not ignored; counts are as of the last finished audit.', 'magnero-seo' ) );
		Ui::metrics_close();

		if ( array() === $rules ) {
			echo '<p>' . esc_html__( 'No post breaks a rule that is not ignored.', 'magnero-seo' ) . '</p>';
		} else {
			$this->render_severity_filter( 'magneroseo-audit-posts' );

			Ui::table_open( __( 'Findings of the posts', 'magnero-seo' ), 'magneroseo-audit-posts', 'widefat striped magneroseo-table' );
			echo '<thead><tr><th>' . esc_html__( 'Severity', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Category', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Finding', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Posts', 'magnero-seo' ) . '</th><th></th></tr></thead><tbody>';

			foreach ( $rules as $rule ) {
				echo '<tr' . ( '' === Messages::audit_tone( AuditCatalog::severity( $rule ) ) ? ' data-magneroseo-state="info"' : '' ) . '><td>';
				PanelKit::print_badge( Messages::audit_severity( AuditCatalog::severity( $rule ) ), Messages::audit_tone( AuditCatalog::severity( $rule ) ) );
				echo '</td><td>' . esc_html( Messages::audit_category( AuditCatalog::category( $rule ) ) ) . '</td><td><strong>' . esc_html( Messages::audit_rule( $rule ) ) . '</strong><br /><span class="description">' . esc_html( Messages::audit_help( $rule ) ) . '</span></td>';
				echo '<td>' . esc_html( number_format_i18n( $summary->count_of( $rule ) ) ) . '</td><td class="magneroseo-row-actions"><a class="button button-small" href="' . esc_url( PanelKit::url( $this->slug(), array( 'audit_rule' => $rule ) ) ) . '">' . esc_html__( 'Posts', 'magnero-seo' ) . '</a> ';
				$this->print_ignore_button( 'ignore_rule', $rule, 0, __( 'Ignore', 'magnero-seo' ) );
				echo '</td></tr>';
			}

			echo '</tbody>';
			Ui::table_close();
		}

		$this->render_ignored( $ignore );

		echo '<p class="description">' . esc_html__( 'Counts are as of the last finished audit; lists of posts hide ignored findings at once. Findings ignored for a single post are left out of the counts from the next audit on.', 'magnero-seo' ) . '</p></div>';
	}

	/**
	 * Prints how many posts lacked an input, so that "nothing found" is not read as "checked and fine".
	 *
	 * @param array<string, int> $unavailable Posts lacking an input, by name.
	 */
	private function print_unavailable_notice( array $unavailable ): void {
		$lines = array();

		if ( ( $unavailable['analysis'] ?? 0 ) > 0 ) {
			$lines[] = sprintf(
				/* translators: %s: number of posts */
				_n( '%s post has no content analysis result, so the content checks (thin text, analysis score, reused keyphrase) were not run for it.', '%s posts have no content analysis result, so the content checks (thin text, analysis score, reused keyphrase) were not run for them.', $unavailable['analysis'], 'magnero-seo' ),
				number_format_i18n( $unavailable['analysis'] )
			);
		}

		if ( ( $unavailable['links'] ?? 0 ) > 0 ) {
			$lines[] = sprintf(
				/* translators: %s: number of posts */
				_n( '%s post has no link scan, so the link and image checks were not run for it.', '%s posts have no link scan, so the link and image checks were not run for them.', $unavailable['links'], 'magnero-seo' ),
				number_format_i18n( $unavailable['links'] )
			);
		}

		if ( ( $unavailable['graph'] ?? 0 ) > 0 ) {
			$lines[] = sprintf(
				/* translators: %s: number of posts */
				_n( 'For %s post the link graph was not complete, so the "no other post links here" check was not run.', 'For %s posts the link graph was not complete, so the "no other post links here" check was not run.', $unavailable['graph'], 'magnero-seo' ),
				number_format_i18n( $unavailable['graph'] )
			);
		}

		if ( array() === $lines ) {
			return;
		}

		echo '<div class="notice notice-warning inline">';

		foreach ( $lines as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}

		echo '<p>' . esc_html__( 'Run the Content analysis and the Link and image scan first, then audit again.', 'magnero-seo' ) . '</p></div>';
	}

	/**
	 * Prints the ignored findings, each with a way back.
	 *
	 * @param IgnoreList $ignore The ignore list.
	 */
	private function render_ignored( IgnoreList $ignore ): void {
		if ( array() === $ignore->rules && array() === $ignore->objects ) {
			return;
		}

		echo '<h4>' . esc_html__( 'Ignored findings', 'magnero-seo' ) . '</h4><ul class="magneroseo-list">';

		foreach ( $ignore->rules as $rule ) {
			echo '<li>' . esc_html( Messages::audit_rule( $rule ) ) . ' – ' . esc_html__( 'everywhere', 'magnero-seo' ) . ' ';
			$this->print_ignore_button( 'unignore_rule', $rule, 0, __( 'Count again', 'magnero-seo' ) );
			echo '</li>';
		}

		foreach ( $ignore->objects as $pair ) {
			$title = wp_strip_all_tags( get_the_title( $pair['post'] ) );

			echo '<li>' . esc_html( Messages::audit_rule( $pair['rule'] ) ) . ' – ' . esc_html( '' === $title ? '#' . $pair['post'] : $title ) . ' ';
			$this->print_ignore_button( 'unignore_post', $pair['rule'], $pair['post'], __( 'Count again', 'magnero-seo' ) );
			echo '</li>';
		}

		echo '</ul>';
	}

	/**
	 * Prints the history of earlier audits.
	 */
	private function render_history(): void {
		$state = $this->audit->state();

		if ( null === $state || array() === $state->history ) {
			return;
		}

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Earlier audits', 'magnero-seo' ) . '</h3></header>';
		Ui::table_open( __( 'Earlier audits', 'magnero-seo' ), 'magneroseo-audit-history', 'widefat striped magneroseo-table' );
		echo '<thead><tr><th>' . esc_html__( 'Finished', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Posts', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Critical', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Warnings', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Hints', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( array_reverse( $state->history ) as $line ) {
			echo '<tr><td>' . esc_html( PanelKit::time( $line['at'] ) ) . '</td><td>' . esc_html( number_format_i18n( $line['posts'] ) ) . '</td><td>' . esc_html( number_format_i18n( $line['critical'] ) ) . '</td><td>' . esc_html( number_format_i18n( $line['warning'] ) ) . '</td><td>' . esc_html( number_format_i18n( $line['info'] ) ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '<p class="description">' . esc_html__( 'Counts include site-level findings of that moment. The last twelve audits are kept.', 'magnero-seo' ) . '</p></div>';
	}

	/**
	 * Prints the checks that need a live request and are not run. While the diagnostics module is registered it hooks LIVE_ACTION and prints the HTTP phase instead (what was
	 * really observed, and what was not run, unsupported or incomplete, each apart); without it this card stays, and it is true.
	 */
	private function render_live_checks(): void {
		if ( has_action( self::LIVE_ACTION ) ) {
			// The name is the value of self::LIVE_ACTION, written out because the hook-name check of the plugin tools reads literal names only.
			do_action( 'magneroseo_audit_live_checks' );

			return;
		}

		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'Checks that are not run', 'magnero-seo' );
		Ui::tip( __( 'These checks need a real request to the live site. This version makes none, so they are not run and are never shown as passed. They are planned (consistency self-check and bounded link crawling).', 'magnero-seo' ), __( 'Checks that are not run', 'magnero-seo' ), 'magneroseo-audit-not-run-about' );
		echo '</h3><ul class="magneroseo-list">';

		foreach ( AuditCatalog::HTTP_CHECKS as $check ) {
			echo '<li>';
			PanelKit::print_badge( __( 'Not run', 'magnero-seo' ), 'is-soon' );
			echo ' ' . esc_html( Messages::live_check( $check ) ) . '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * Prints the paginated list of posts that break a rule.
	 *
	 * @param string     $rule   A per-post rule id.
	 * @param IgnoreList $ignore The ignore list.
	 */
	private function render_rule_list( string $rule, IgnoreList $ignore ): void {
		$page   = PanelKit::query_int( 'paged', 1 );
		$result = $this->rule_page( $rule, $ignore, $page );

		echo '<div class="magneroseo-card"><header><h3>' . esc_html( Messages::audit_rule( $rule ) ) . '</h3><a class="button" href="' . esc_url( PanelKit::url( $this->slug() ) ) . '">' . esc_html__( 'Back to the audit', 'magnero-seo' ) . '</a></header><p class="description">' . esc_html( Messages::audit_help( $rule ) ) . '</p>';

		if ( array() === $result['posts'] ) {
			echo '<p>' . esc_html__( 'No post breaks this rule (or all of them are ignored).', 'magnero-seo' ) . '</p></div>';

			return;
		}

		Ui::table_open( __( 'Posts with findings', 'magnero-seo' ), 'magneroseo-audit-rule-posts', 'widefat striped magneroseo-table' );
		echo '<thead><tr><th>' . esc_html__( 'Title', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Type', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Other findings', 'magnero-seo' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( $result['posts'] as $post ) {
			$this->render_rule_row( $post, $rule );
		}

		echo '</tbody>';
		Ui::table_close();

		// The foot of the list: the way to the other pages (the pager of the screens, unchanged).
		echo '<div class="magneroseo-table-footer">';
		PanelKit::print_pagination( $result['total'], self::PER_PAGE, $page, $this->slug(), array( 'audit_rule' => $rule ) );
		echo '</div></div>';
	}

	/**
	 * One page of the list of a rule: the posts that break it, newest id first, PER_PAGE of them, without the posts that were ignored for this rule, and the total of
	 * the list. The ignored posts (at most IgnoreList::MAX_OBJECTS for all rules together) are left out by SkipWindow with a bounded window, the database is not given
	 * post__not_in.
	 *
	 * @param string     $rule   A per-post rule id.
	 * @param IgnoreList $ignore The ignore list.
	 * @param int        $page   Page, 1-based.
	 * @return array{posts: array<int, WP_Post>, total: int}
	 */
	private function rule_page( string $rule, IgnoreList $ignore, int $page ): array {
		$ignored = array();

		foreach ( $ignore->objects as $pair ) {
			if ( $pair['rule'] === $rule ) {
				$ignored[] = $pair['post'];
			}
		}

		$filter = array(
			'post_type'    => $this->support->post_types(),
			'post_status'  => 'publish',
			'has_password' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The list filter of an admin screen: one bounded page per request, on the product's own meta key.
			'meta_query'   => array(
				array(
					'key'     => $this->names->audit_meta,
					'value'   => PostIssues::fragment( $rule ),
					'compare' => 'LIKE',
				),
			),
		);

		return SkipWindow::query( $filter, $ignored, $page, self::PER_PAGE, IgnoreList::MAX_OBJECTS );
	}

	/**
	 * Prints one row of the list of a rule.
	 *
	 * @param WP_Post $post The post.
	 * @param string  $rule The rule the list is about.
	 */
	private function render_rule_row( WP_Post $post, string $rule ): void {
		$id     = (int) $post->ID;
		$title  = wp_strip_all_tags( get_the_title( $post ) );
		$type   = get_post_type_object( (string) $post->post_type );
		$issues = $this->audit->post_issues( $id );
		$others = array();

		foreach ( null === $issues ? array() : $issues->rules as $other ) {
			if ( $other !== $rule ) {
				$others[] = Messages::audit_rule( $other );
			}
		}

		echo '<tr><td>' . esc_html( '' === $title ? __( '(no title)', 'magnero-seo' ) : $title );

		if ( current_user_can( 'edit_post', $id ) ) {
			$edit = get_edit_post_link( $id, 'raw' );

			if ( is_string( $edit ) && '' !== $edit ) {
				echo ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'magnero-seo' ) . '</a>';
			}
		}

		echo '</td><td>' . esc_html( null === $type ? (string) $post->post_type : $type->labels->singular_name ) . '</td><td>' . esc_html( implode( '; ', $others ) ) . '</td><td class="magneroseo-row-actions">';
		echo '<a class="button button-small" href="' . esc_url( PanelKit::url( $this->navigation->slug( 'content' ), array( 'analysis_post' => $id ) ) ) . '">' . esc_html__( 'Content analysis', 'magnero-seo' ) . '</a> ';
		echo '<a class="button button-small" href="' . esc_url( PanelKit::url( $this->navigation->slug( 'links' ), array( 'links_post' => $id ) ) ) . '">' . esc_html__( 'Links', 'magnero-seo' ) . '</a> ';
		$this->print_ignore_button( 'ignore_post', $rule, $id, __( 'Ignore for this post', 'magnero-seo' ), $rule );
		echo '</td></tr>';
	}

	/**
	 * Prints a small form with one button that ignores or restores a finding: a post operation needs the content right and the right to
	 * edit that post, a site operation needs the site-work right (nothing is printed for a user who lacks it).
	 *
	 * @param string $operation One of AuditService::OPERATIONS.
	 * @param string $rule      Audit rule id.
	 * @param int    $post_id   Post id for the post operations, 0 otherwise.
	 * @param string $label     Button text.
	 * @param string $back_rule Rule list to return to, empty for the audit overview.
	 */
	private function print_ignore_button( string $operation, string $rule, int $post_id, string $label, string $back_rule = '' ): void {
		$allowed = str_ends_with( $operation, '_post' ) ? $this->gates->can_work_on( $post_id ) : $this->gates->can_site_work();

		if ( ! $allowed ) {
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form" data-magneroseo-nodirty>';
		PanelKit::print_form_fields( self::IGNORE_ACTION );
		echo '<input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" /><input type="hidden" name="rule" value="' . esc_attr( $rule ) . '" />';

		if ( $post_id > 0 ) {
			echo '<input type="hidden" name="post" value="' . esc_attr( (string) $post_id ) . '" />';
		}

		if ( '' !== $back_rule ) {
			echo '<input type="hidden" name="back_rule" value="' . esc_attr( $back_rule ) . '" />';
		}

		echo '<button type="submit" class="button button-small">' . esc_html( $label ) . '</button></form>';
	}
}
