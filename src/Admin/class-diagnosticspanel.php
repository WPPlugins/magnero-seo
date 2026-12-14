<?php
/**
 * The HTTP phase of the site audit, the robots.txt and sitemap diagnosis and the visible breadcrumb: a section of the audit screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Analysis\Audit\AuditCatalog;
use MagneroSEO\Domain\Diagnostics\Limits;
use MagneroSEO\Domain\Diagnostics\Result;
use MagneroSEO\Domain\Diagnostics\Status;
use MagneroSEO\Infrastructure\WordPress\Diagnostics\Management;

/**
 * The content of the diagnostics section. It prints content only; the audit screen calls it where the card of the checks that are not run used to be (AuditPanel::LIVE_ACTION),
 * and showing the section reads the stored state and nothing else: no request to any server, no write, nothing scheduled, nothing queued. The stored-source checks of the audit
 * and the HTTP checks are shown APART, and inside the HTTP checks what was observed, what could not be decided, what cannot be done here and what was not run are four different
 * things (Status): a check that did not run is never shown as passed.
 *
 * Every change is a POST with its own nonce, answered by the same management service the MCP tools use (it asks the person's rights for every call): the switches, the rules, the
 * import, the explicit checks, the live run and the breadcrumb choices go to one admin-post action that names its operation; the preview and the save of the rules post to the
 * screen itself, so that a refused text stays in the box instead of being lost in a redirect. A form carries the revision it was built from and the service refuses a change over
 * another one. Anything that sends a request or replaces authored text needs a ticked confirmation. A notice carries fixed words and counters, never a value, an address or an
 * answer of another server.
 *
 * Layout (the original design). The screen keeps its cards in the flow of the audit screen (the audit screen is not divided into tabs by this section): the HTTP phase with its seven live checks, the live
 * run, robots.txt, the sitemaps, the findings of the live phase, the visible breadcrumb and the limits. Forms are rows of a form (a name on the left, the field with its sentence on the right), tables are
 * the shared table with its focusable wrapper, the state of a thing is a badge, and the one real progress number (pages looked at of the pages planned) is a bar. No dialog or drawer is used: the original
 * has no dialog for any of these, and each form here posts and answers on the screen itself.
 *
 * The one write that a page view of this section can make is the one it always made: a POST of the rules editor to the screen itself (posted_here(): the button names the operation, the nonce of that
 * operation is verified first, then the management service judges and asks the rights of the person). A GET never reaches it: nothing is requested, written, queued or scheduled by showing the section.
 */
final class DiagnosticsPanel {

	/**
	 * The admin-post action of every change that redirects back.
	 */
	public const ACTION = ConnectionsPanel::ACTION . '_diagnostics';

	/**
	 * The prefix of the nonce action of an operation.
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The name of the posted array that holds the fields, and of the field that names an operation posted to the screen itself.
	 */
	public const FIELD = self::ACTION . '_input';
	public const HERE  = self::ACTION . '_here';

	/**
	 * The operations of the admin-post action.
	 */
	private const OPERATIONS = array( 'configure', 'crumbs', 'check_robots', 'check_sitemaps', 'check_page', 'live_start', 'live_tick', 'live_cancel', 'live_retry', 'rules_restore', 'import_preview', 'import_apply', 'ignore', 'unignore' );

	/**
	 * The query words of the notice after a change, and of the list of findings.
	 */
	private const DONE   = self::ACTION . '_done';
	private const ERROR  = self::ACTION . '_error';
	private const DETAIL = self::ACTION . '_detail';
	private const RULE   = self::ACTION . '_rule';
	private const STATUS = self::ACTION . '_status';
	private const PAGE   = self::ACTION . '_page';

	/**
	 * The query word that names the operation a request of a form of the general settings made, so that its notice is printed in the section of that screen the form stands in.
	 */
	private const OP = self::ACTION . '_op';

	/**
	 * The section of the general settings each operation of a form printed there belongs to.
	 */
	private const GENERAL_SECTIONS = array(
		'crumbs'        => 'breadcrumbs',
		'rules_restore' => 'robots',
	);

	/**
	 * The section of the general settings being printed, empty while the audit screen is printed.
	 *
	 * @var string
	 */
	private string $section = '';

	/**
	 * What the sections of the general settings are printed from, read once per request: the snapshot and the answer of a preview or a save of the rules posted to that screen (false until read).
	 *
	 * @var array{snapshot: array<string, mixed>, here: array<string, mixed>|null}|null|false
	 */
	private array|null|false $general = false;

	/**
	 * Creates the panel.
	 *
	 * @param Management $management The service that makes every change.
	 * @param string     $slug       The slug of the screen the section is shown on (the "page" argument), the audit screen when none is given.
	 */
	public function __construct( private readonly Management $management, private readonly string $slug = AdminNavigation::SLUG_PREFIX . 'audit' ) {
	}

	/**
	 * Hooks the form target and the place of the section on the audit screen.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( AuditPanel::LIVE_ACTION, array( $this, 'render' ) );
	}

	/**
	 * The address of the screen the section lives on.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', $this->slug, admin_url( 'admin.php' ) ) . '#magneroseo-diagnostics';
	}

	/**
	 * The sentence for the answer of a call.
	 *
	 * @param string $code   A code of Result.
	 * @param string $detail Its detail word.
	 */
	public static function message( string $code, string $detail = '' ): string {
		return match ( $code ) {
			Result::FORBIDDEN => __( 'You are not allowed to do that. Nothing was changed.', 'magnero-seo' ),
			Result::DISABLED => 'http_off' === $detail
				? __( 'Requests are not allowed yet. Tick "Allow this site to request its own pages" and confirm it first. Nothing was sent.', 'magnero-seo' )
				: __( 'The diagnostics module is switched off. Nothing was changed, queued, scheduled or sent. Switch it on first.', 'magnero-seo' ),
			Result::INVALID => self::invalid_message( $detail ),
			Result::STALE => __( 'The data changed after this page was opened, so nothing was changed. Reload the page and try again.', 'magnero-seo' ),
			Result::BLOCKED => __( 'A stored value of the diagnostics was written by a newer version of this plugin, or it is damaged. Nothing is used from it, and it was not changed.', 'magnero-seo' ),
			Result::NOTHING => 'no_job' === $detail ? __( 'There is no live run to continue.', 'magnero-seo' ) : __( 'There was nothing to change.', 'magnero-seo' ),
			Result::BUSY => 'already_active' === $detail
				? __( 'A live run is already queued or in progress.', 'magnero-seo' )
				: __( 'Another request or run is working right now (or the site asked to wait). Nothing was changed; try again in a moment.', 'magnero-seo' ),
			Result::UNAVAILABLE => '' === $detail ? __( 'This cannot be done here. Nothing was sent.', 'magnero-seo' ) : self::code_text( $detail ),
			Result::NOT_FOUND => __( 'That does not exist (or is not a public page of this site). Nothing was changed.', 'magnero-seo' ),
			default => __( 'The request could not be completed. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * The words of a fixed code of an observation, a finding or a refusal: one sentence for every fixed word; the screen and the notices use no other text.
	 *
	 * @param string $word The fixed word.
	 */
	public static function code_text( string $word ): string {
		return match ( $word ) {
			'' => '',
			'module_off' => __( 'The diagnostics module is off.', 'magnero-seo' ),
			'http_off' => __( 'Requests are not allowed (the opt-in is off).', 'magnero-seo' ),
			'not_run' => __( 'Not run yet.', 'magnero-seo' ),
			'older_configuration' => __( 'Observed under an earlier configuration: shown as history, not as current.', 'magnero-seo' ),
			'not_found' => __( 'The server answered 404 (not found).', 'magnero-seo' ),
			'gone' => __( 'The server answered 410 (gone).', 'magnero-seo' ),
			'unauthorized' => __( 'The server asked for a login (401): nothing can be said about the page.', 'magnero-seo' ),
			'forbidden' => __( 'The server refused this request (403): it may be a firewall; nothing can be said about the page.', 'magnero-seo' ),
			'rate_limited' => __( 'The server asked to slow down (429).', 'magnero-seo' ),
			'client_error' => __( 'The server refused the request with another 4xx answer.', 'magnero-seo' ),
			'server_error' => __( 'The server had a problem (5xx): nothing can be said about the page.', 'magnero-seo' ),
			'transport_error' => __( 'The request ended without a usable answer.', 'magnero-seo' ),
			'timeout' => __( 'The server did not answer in time.', 'magnero-seo' ),
			'connection_failed' => __( 'The connection could not be made or broke.', 'magnero-seo' ),
			'tls_failed' => __( 'The certificate or the secure connection could not be verified.', 'magnero-seo' ),
			'dns_failed' => __( 'The name could not be resolved (or its answer could not be judged completely).', 'magnero-seo' ),
			'unsafe_address' => __( 'The address is a private, local or reserved network address (a development site is one), so it is never asked.', 'magnero-seo' ),
			'unsupported_transport' => __( 'This server cannot make a pinned, verified request (the cURL transport of WordPress is needed), so nothing is asked.', 'magnero-seo' ),
			'unsupported_proxy' => __( 'This site sends requests through a proxy, which cannot be pinned and is not bypassed, so nothing is asked.', 'magnero-seo' ),
			'pin_failed' => __( 'The connection did not go to the address that was judged safe. The check stopped itself.', 'magnero-seo' ),
			'external_blocked' => __( 'This site blocks requests to other servers (WP_HTTP_BLOCK_EXTERNAL) and this host is not on its list.', 'magnero-seo' ),
			'unsupported_port' => __( 'Only the standard ports (80 for http, 443 for https) are used.', 'magnero-seo' ),
			'unsupported_scheme' => __( 'Only http and https addresses are used.', 'magnero-seo' ),
			'invalid_url', 'url_unusable' => __( 'The address is not usable.', 'magnero-seo' ),
			'sensitive_query' => __( 'The address has a query word that may carry a secret, so it is never requested.', 'magnero-seo' ),
			'origin_mismatch' => __( 'The address is not on the site, so it is never requested.', 'magnero-seo' ),
			'not_enabled' => __( 'The module or the opt-in was switched off.', 'magnero-seo' ),
			'not_permitted' => __( 'The person lost the right to do this.', 'magnero-seo' ),
			'budget' => __( 'The budget of this run (five requests, twenty seconds) was spent.', 'magnero-seo' ),
			'lease_lost', 'lease' => __( 'Another worker holds the network lease.', 'magnero-seo' ),
			'rate_wait' => __( 'The host is waiting between two requests.', 'magnero-seo' ),
			'rate_unreadable' => __( 'The stored host rates cannot be used.', 'magnero-seo' ),
			'live_running' => __( 'A live run is in progress; an explicit check waits for it.', 'magnero-seo' ),
			'redirect_not_followed' => __( 'The answer is a redirect that was not followed to its end.', 'magnero-seo' ),
			'redirect_loop' => __( 'The redirects lead back to an address already visited.', 'magnero-seo' ),
			'redirect_too_many' => __( 'There are more redirects than are followed (five).', 'magnero-seo' ),
			'redirect_offsite' => __( 'The address redirects to another site (not followed).', 'magnero-seo' ),
			'redirect_unusable' => __( 'A redirect leads somewhere that cannot be used or is not safe.', 'magnero-seo' ),
			'budget_stopped' => __( 'The redirects were not followed to the end (budget).', 'magnero-seo' ),
			'redirects' => __( 'The address the product advertises redirects.', 'magnero-seo' ),
			'page_not_ok' => __( 'The page did not answer with a success status.', 'magnero-seo' ),
			'not_html' => __( 'The answer is not an HTML page.', 'magnero-seo' ),
			'empty_body' => __( 'The answer has no body.', 'magnero-seo' ),
			'not_parsed' => __( 'The answer could not be read.', 'magnero-seo' ),
			'head_truncated' => __( 'The page was cut before the end of its head: nothing is said about what follows.', 'magnero-seo' ),
			'head_not_closed' => __( 'The end of the head was not found in the source.', 'magnero-seo' ),
			'body_truncated' => __( 'The page was cut at the bound that is read: its end is unknown.', 'magnero-seo' ),
			'canonical_missing' => __( 'The page prints no canonical link, but the product decided one.', 'magnero-seo' ),
			'canonical_multiple' => __( 'The page prints more than one canonical link.', 'magnero-seo' ),
			'canonical_differs' => __( 'The canonical link is not the one the product decided.', 'magnero-seo' ),
			'canonical_conflicts_noindex' => __( 'The page is noindex but its canonical link points elsewhere.', 'magnero-seo' ),
			'title_missing' => __( 'The head has no title element.', 'magnero-seo' ),
			'title_multiple' => __( 'The head has more than one title element.', 'magnero-seo' ),
			'title_differs' => __( 'The title is not the one the product decided.', 'magnero-seo' ),
			'x_robots_unavailable' => __( 'The X-Robots-Tag header could not be read, so the comparison with it is not made.', 'magnero-seo' ),
			'robots_noindex_unexpected' => __( 'The page asks not to be indexed (robots tag or header), but the product decided it may be.', 'magnero-seo' ),
			'robots_noindex_missing' => __( 'The product decided noindex, but the page does not say so.', 'magnero-seo' ),
			'robots_nofollow_unexpected' => __( 'The page asks that its links not be followed, but the product decided otherwise.', 'magnero-seo' ),
			'robots_nofollow_missing' => __( 'The product decided nofollow, but the page does not say so.', 'magnero-seo' ),
			'robots_not_fully_read' => __( 'The robots directives could not be read completely, so their absence is not stated.', 'magnero-seo' ),
			'noindex_disallowed' => __( 'The page is noindex, but robots.txt keeps crawlers away from it, so a crawler cannot read the noindex.', 'magnero-seo' ),
			'robots_txt_unknown' => __( 'No robots.txt was read, so whether it keeps crawlers away from this noindex page is unknown.', 'magnero-seo' ),
			'robots_rules_undecided' => __( 'The robots.txt rules could not be matched completely against this page.', 'magnero-seo' ),
			'jsonld_over_budget' => __( 'The structured data is over the bounds that are read (size, depth or nodes): it is not judged.', 'magnero-seo' ),
			'jsonld_invalid' => __( 'A block of structured data is not valid JSON.', 'magnero-seo' ),
			'schema_missing' => __( 'The product expects structured data on this page, but none was found.', 'magnero-seo' ),
			'no_page_node' => __( 'The structured data names no page address to compare.', 'magnero-seo' ),
			'schema_url_differs' => __( 'The address of the page node of the structured data is not the canonical one.', 'magnero-seo' ),
			'page_not_https' => __( 'The page is not served over https, so there is no mixed content to look for.', 'magnero-seo' ),
			'mixed_content' => __( 'The source of the https page references insecure http:// resources (counted in the parsed source only, not in what a browser executed).', 'magnero-seo' ),
			'sitemap_not_served' => __( 'The product does not serve a sitemap, so there is no expectation.', 'magnero-seo' ),
			'sitemap_not_scanned' => __( 'The sitemap was not scanned in this run.', 'magnero-seo' ),
			'sitemap_partial' => __( 'The sitemap was scanned in part only, so absence is not stated.', 'magnero-seo' ),
			'sitemap_failed' => __( 'The sitemap could not be scanned.', 'magnero-seo' ),
			'sitemap_unexpected_member' => __( 'The page is in the sitemap, but the product decided it should not be.', 'magnero-seo' ),
			'sitemap_missing_member' => __( 'The page should be in the sitemap but was not found in the complete scan.', 'magnero-seo' ),
			'sitemap_truncated' => __( 'A sitemap file was cut at the bound that is read.', 'magnero-seo' ),
			'sitemap_type' => __( 'A sitemap file is served with a content type that is not XML.', 'magnero-seo' ),
			'sitemap_nested_index' => __( 'A child of the sitemap index is an index itself.', 'magnero-seo' ),
			'sitemap_child_failed' => __( 'Some child files of the sitemap index could not be used.', 'magnero-seo' ),
			'xml_unavailable' => __( 'The XML reader of PHP is not available, so sitemap files cannot be read.', 'magnero-seo' ),
			'body_too_large' => __( 'A document is larger than the bound that is read.', 'magnero-seo' ),
			'xml_doctype_refused' => __( 'A sitemap document declares a DOCTYPE or an entity and was refused whole.', 'magnero-seo' ),
			'invalid_xml' => __( 'A sitemap document is not valid XML.', 'magnero-seo' ),
			'not_sitemap' => __( 'A document is not a sitemap or a sitemap index.', 'magnero-seo' ),
			'too_many_entries' => __( 'A sitemap file names more than 50,000 addresses.', 'magnero-seo' ),
			'robots_not_served' => __( 'The site answers 404 for /robots.txt at its root.', 'magnero-seo' ),
			'robots_truncated' => __( 'The robots.txt is larger than the bound that is read.', 'magnero-seo' ),
			'robots_html' => __( 'What is served at /robots.txt is an HTML page, not a text file.', 'magnero-seo' ),
			'robots_type' => __( 'The robots.txt is served with a content type that is not text/plain.', 'magnero-seo' ),
			'robots_blocks_all' => __( 'The robots.txt keeps every crawler (or Googlebot) away from the whole site.', 'magnero-seo' ),
			'sitemap_line_missing' => __( 'A Sitemap line the product expects is not in the robots.txt that is served.', 'magnero-seo' ),
			'virtual_rules_not_served' => __( 'The authored rules are not in the robots.txt that is served (a physical file or another layer may serve it; nothing says who served it).', 'magnero-seo' ),
			default => $word,
		};
	}

	/**
	 * The label of a status.
	 *
	 * @param string $status A Status word.
	 */
	public static function status_text( string $status ): string {
		return match ( $status ) {
			Status::ATTENTION => __( 'Needs attention', 'magnero-seo' ),
			Status::INCONCLUSIVE => __( 'Inconclusive', 'magnero-seo' ),
			Status::UNAVAILABLE => __( 'Unavailable', 'magnero-seo' ),
			Status::NOT_RUN => __( 'Not run', 'magnero-seo' ),
			Status::PASS => __( 'Fine', 'magnero-seo' ),
			default => $status,
		};
	}

	/**
	 * What a live check does, one sentence per rule.
	 *
	 * @param string $rule A live rule id.
	 */
	public static function rule_text( string $rule ): string {
		return match ( $rule ) {
			'live_status_codes' => __( 'Status, robots directives and crawl block: the HTTP status of the page, its robots meta tag and X-Robots-Tag against the decision of the product, and whether robots.txt keeps crawlers away from a noindex page', 'magnero-seo' ),
			'live_robots_txt' => __( 'Served robots.txt: what the site answers at /robots.txt, compared with what WordPress generates and with the lines the product adds', 'magnero-seo' ),
			'live_canonical' => __( 'Head identity: the canonical link and the title element the page prints, against the decision of the product', 'magnero-seo' ),
			'live_sitemap_status' => __( 'Served sitemap: its status and content, and whether each page is in it as the product expects', 'magnero-seo' ),
			'live_redirect_chains' => __( 'Redirects: whether the address the product advertises redirects, and how the chain ends', 'magnero-seo' ),
			'live_structured_data' => __( 'Structured data: the JSON-LD the page prints, and whether its page node has the canonical address', 'magnero-seo' ),
			'live_mixed_content' => __( 'Mixed content: insecure http:// resources in the source of an https page', 'magnero-seo' ),
			default => $rule,
		};
	}

	/**
	 * Prints the section.
	 */
	public function render(): void {
		$snapshot = $this->management->snapshot();

		if ( null === $snapshot ) {
			return;
		}

		$here = $this->posted_here();

		// A rules save that was posted to this screen and worked has just replaced the stored rules, after the snapshot above was read: the revision that the editor below carries and the list of earlier
		// revisions must be those of the rules that are stored now, or the next save from the same page would be refused as stale. So the snapshot is read once more, and only then (a preview, a refused save
		// and every GET read it once). The fresh snapshot is the only authority from here on: when it is null (the person may no longer look at the diagnostics) nothing of the old one is shown, exactly as
		// when the first snapshot is null; and the scope below is taken from it, because a snapshot of the own scope has no robots or sitemap part to print.
		if ( null !== $here && 'rules_save' === $here['op'] && $here['result'] instanceof Result && $here['result']->ok() ) {
			$snapshot = $this->management->snapshot();

			if ( null === $snapshot ) {
				return;
			}
		}

		$site = 'site' === $snapshot['scope'];

		echo '<div class="magneroseo-card" id="magneroseo-diagnostics"><header><h3>' . esc_html__( 'HTTP phase of the audit, robots.txt and sitemap', 'magnero-seo' );
		Ui::tip( __( 'The stored audit above decides from stored data and asks no server. This section is the HTTP phase: it asks THIS site, over a connection that is pinned to the address that was judged public, what it really serves (robots.txt, the sitemap, the pages) and compares it with what the product decided. It is off until you switch it on and allow requests, and even then it asks nothing by itself: a run starts only when somebody with permission starts it. It never asks addresses on private networks (a development site is one: it says so), never sends a login, a cookie or a referrer, waits between requests and stops at five requests and twenty seconds a run. Nothing here says what a search engine selected, indexed or ranked.', 'magnero-seo' ), __( 'HTTP phase of the audit, robots.txt and sitemap', 'magnero-seo' ), 'magneroseo-diagnostics-about' );
		echo '</h3>';
		$this->render_badge( $snapshot );
		echo '</header>';

		$this->render_notice();

		if ( in_array( $snapshot['config_state'], array( 'newer', 'invalid' ), true ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div></div>';

			return;
		}

		if ( false === $snapshot['transport']['supported'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( self::code_text( (string) $snapshot['transport']['reason'] ) ) . '</p></div>';
		}

		$this->render_checks( $snapshot );

		if ( $site ) {
			$this->render_settings( $snapshot );
		}

		echo '</div>';

		if ( $site ) {
			$this->render_live( $snapshot );
			$this->render_robots( $snapshot, $here );
			$this->render_sitemaps( $snapshot );
		}

		$this->render_findings();
		$this->render_crumbs( $snapshot, $site );
		$this->render_limits( $snapshot );
	}

	/**
	 * Prints the part of the section that stands in a section of the general settings: "breadcrumbs" (the choices of the visible breadcrumb) or "robots" (the facts of robots.txt that need no request,
	 * the editor of the virtual rules with its preview and save, and the earlier revisions with their restore). They are the very forms of the audit screen (the same fields, operations, nonces, revision
	 * and service calls), printed outside every other form; the editor posts to the general settings themselves, and every other form carries the section it stands in, so that its request returns
	 * there with its notice. What the service gives is read once for the request, and only when a section is printed (the general settings print it only while they are the page).
	 *
	 * @param string $section breadcrumbs or robots.
	 */
	public function render_general( string $section ): void {
		$state = $this->general_state();

		if ( null === $state ) {
			Ui::state( 'locked', __( 'You are not allowed to use the diagnostics', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ), '', '', true );

			return;
		}

		$snapshot      = $state['snapshot'];
		$site          = 'site' === $snapshot['scope'];
		$this->section = $section;

		if ( $section === ( self::GENERAL_SECTIONS[ $this->query_word( self::OP ) ] ?? '' ) ) {
			$this->render_notice();
		}

		if ( in_array( $snapshot['config_state'], array( 'newer', 'invalid' ), true ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div>';
			$this->section = '';

			return;
		}

		// The module is switched on where its other switches are (the requests and their confirmation belong to the same form): it is said here, never switched.
		if ( true !== $snapshot['config']['enabled'] ) {
			echo '<p class="magneroseo-note" data-state="warning">' . esc_html( 'breadcrumbs' === $section ? __( 'The diagnostics module is off: the choices are saved, but no breadcrumb is printed until the module is switched on in the switches of the site audit.', 'magnero-seo' ) : __( 'The diagnostics module is off: the rules are saved, but nothing is added to robots.txt until the module is switched on in the switches of the site audit.', 'magnero-seo' ) ) . ' <a class="magneroseo-link" href="' . esc_url( $this->screen_url() ) . '">' . esc_html__( 'Open the site audit', 'magnero-seo' ) . '</a></p>';
		}

		if ( 'breadcrumbs' === $section ) {
			$this->render_crumbs( $snapshot, $site );
		} elseif ( ! $site ) {
			Ui::state( 'locked', __( 'Only an administrator can change the robots.txt rules', 'magnero-seo' ), '', '', '', true );
		} else {
			$this->render_general_robots( $snapshot, $state['here'] );
		}

		$this->section = '';
	}

	/**
	 * What the sections of the general settings are printed from, once per request: the snapshot, and the answer of a preview or a save of the rules that was posted to that screen. A save that worked
	 * has replaced the stored rules after the first snapshot was read, so the snapshot is read once more then (as on the audit screen); null when the person may not look at the diagnostics.
	 *
	 * @return array{snapshot: array<string, mixed>, here: array<string, mixed>|null}|null
	 */
	private function general_state(): ?array {
		if ( false !== $this->general ) {
			return $this->general;
		}

		$snapshot = $this->management->snapshot();
		$here     = null === $snapshot ? null : $this->posted_here();

		if ( null !== $here && 'rules_save' === $here['op'] && $here['result'] instanceof Result && $here['result']->ok() ) {
			$snapshot = $this->management->snapshot();
		}

		$this->general = null === $snapshot ? null : array(
			'snapshot' => $snapshot,
			'here'     => $here,
		);

		return $this->general;
	}

	/**
	 * The robots.txt part of the general settings: what WordPress would generate and the hint of a physical file (no request), then the editor of the rules and their revisions.
	 *
	 * @param array<string, mixed>      $snapshot What the service gave.
	 * @param array<string, mixed>|null $here     What a preview or a save posted to the general settings answered.
	 */
	private function render_general_robots( array $snapshot, ?array $here ): void {
		$robots = $snapshot['robots'];
		$rules  = is_array( $robots['rules'] ) ? $robots['rules'] : array();

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'robots.txt', 'magnero-seo' ) . '</h3></header>';
		echo '<dl class="magneroseo-facts">';
		echo '<div><dt>' . esc_html__( 'Address', 'magnero-seo' ) . '</dt><dd>' . esc_html( (string) ( $robots['url'] ?? '' ) ) . '</dd></div>';

		// A physical file is served by the web server as it is: the virtual rules never reach a visitor then. The hint is said as a hint, and "could not be looked at" is never shown as "no file".
		$physical = null === $robots['physical'] ? array( 'is-neutral', __( 'Could not be looked at.', 'magnero-seo' ) ) : ( true === $robots['physical'] ? array( 'is-warning', __( 'A robots.txt file exists next to WordPress: the web server may serve it instead of WordPress, and then these rules are not served.', 'magnero-seo' ) ) : array( 'is-neutral', __( 'No robots.txt file next to WordPress.', 'magnero-seo' ) ) );

		echo '<div><dt>' . esc_html__( 'Physical file (a hint, not a proof)', 'magnero-seo' ) . '</dt><dd><span class="magneroseo-badge ' . esc_attr( $physical[0] ) . '">' . esc_html( $physical[1] ) . '</span></dd></div>';
		echo '<div><dt>' . esc_html__( 'Generated by WordPress now', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: bytes, 2: Sitemap lines */ __( '%1$s bytes, %2$s Sitemap lines', 'magnero-seo' ), number_format_i18n( (int) $robots['generated']['bytes'] ), number_format_i18n( count( $robots['generated']['sitemaps'] ) ) ) ) . '</dd></div>';
		echo '</dl>';

		$this->render_rules( $rules, $here );
		echo '<p class="description">' . esc_html__( 'What the site really serves at /robots.txt, the import from an address and the live checks are on the site audit.', 'magnero-seo' ) . ' <a class="magneroseo-link" href="' . esc_url( $this->screen_url() ) . '">' . esc_html__( 'Open the site audit', 'magnero-seo' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * The form target: checks the operation and its nonce, then makes the one change and goes back to the screen. The capability of every operation (and of every post a form
	 * names) is asked by the management service; here only the floor is asked, so that a visitor never reaches the nonce.
	 */
	public function handle(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to use the diagnostics.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs a diagnostics action.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Method check precedes nonce verification.
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$operation = $this->posted_operation();

		if ( null === $operation ) {
			wp_die( esc_html__( 'The link you followed has expired.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $operation );

		$input    = $this->posted_fields( $operation );
		$revision = $this->posted_number( 'revision', $operation );
		$confirm  = isset( $input['confirm'] );

		$result = match ( $operation ) {
			'configure' => $this->management->configure( isset( $input['enabled'] ), isset( $input['http'] ), $this->number_of( $input, 'gap' ), $revision, $confirm ),
			'crumbs' => $this->management->crumbs( isset( $input['on'] ), $this->text_of( $input, 'home' ), $this->text_of( $input, 'separator' ), $revision ),
			'check_robots' => $this->management->check_robots( $confirm ),
			'check_sitemaps' => $this->management->check_sitemaps( $confirm ),
			'check_page' => $this->management->check_page( $this->number_of( $input, 'post' ) ?? 0, $confirm ),
			'live_start' => $this->management->live_start( $confirm ),
			'live_tick' => $this->management->live_tick( $confirm ),
			'live_cancel' => $this->management->live_cancel( $this->text_of( $input, 'job' ) ),
			'live_retry' => $this->management->live_retry( $this->text_of( $input, 'job' ) ),
			'rules_restore' => $this->management->rules_restore( $this->number_of( $input, 'rev' ) ?? 0, $revision, false, $confirm ),
			'import_preview' => $this->management->import_preview( $this->text_of( $input, 'url' ), $confirm ),
			'import_apply' => $this->management->import_apply( $this->text_of( $input, 'digest' ), $revision, false, $confirm ),
			'ignore' => $this->management->ignore( 'ignore_post' === $this->text_of( $input, 'what' ) ? 'ignore_post' : 'ignore_rule', $this->text_of( $input, 'rule' ), $this->number_of( $input, 'post' ) ?? 0 ),
			default => $this->management->ignore( 'unignore_post' === $this->text_of( $input, 'what' ) ? 'unignore_post' : 'unignore_rule', $this->text_of( $input, 'rule' ), $this->number_of( $input, 'post' ) ?? 0 ),
		};

		$this->back( $result, $operation );
	}

	/**
	 * The badge of the section.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_badge( array $snapshot ): void {
		$class = 'is-neutral';
		$text  = __( 'Off', 'magnero-seo' );

		if ( true === $snapshot['config']['enabled'] ) {
			$class = true === $snapshot['config']['http'] && true === $snapshot['transport']['supported'] ? 'is-success' : 'is-warning';
			$text  = 'is-success' === $class ? __( 'On', 'magnero-seo' ) : __( 'Needs attention', 'magnero-seo' );
		}

		echo '<span class="magneroseo-badge ' . esc_attr( $class ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * The notice after a change or a refusal, from the fixed words of the query string.
	 */
	private function render_notice(): void {
		$done   = $this->query_word( self::DONE );
		$error  = $this->query_word( self::ERROR );
		$detail = $this->query_word( self::DETAIL );

		// Inside a section of the general settings a notice stays where it is printed (WordPress moves a notice that is not inline to the top of the page).
		$inline = '' === $this->section ? '' : ' inline';

		if ( '' !== $error ) {
			echo '<div class="notice notice-error' . esc_attr( $inline ) . '"><p>' . esc_html( self::message( $error, $detail ) ) . '</p></div>';

			return;
		}

		$text = match ( $done ) {
			'configure' => __( 'The settings were saved.', 'magnero-seo' ),
			'crumbs' => __( 'The breadcrumb choices were saved.', 'magnero-seo' ),
			'check_robots' => __( 'The robots.txt that the site serves was requested and judged. The result is below.', 'magnero-seo' ),
			'check_sitemaps' => 'partial' === $detail ? __( 'The sitemaps were requested in part (the budget of the run ended). The result is below.', 'magnero-seo' ) : __( 'The sitemap indexes were requested and judged. The result is below.', 'magnero-seo' ),
			'check_page' => __( 'The page was requested and compared. The findings are below.', 'magnero-seo' ),
			'live_start' => __( 'A live run was queued. It starts on the next tick of the shared queue; nothing was sent yet.', 'magnero-seo' ),
			'live_tick' => __( 'One bounded tick was run. The progress is below.', 'magnero-seo' ),
			'live_cancel' => __( 'The live run was cancelled (a request that was in flight is not undone).', 'magnero-seo' ),
			'live_retry' => __( 'The live run was queued again from its checkpoint.', 'magnero-seo' ),
			'rules_restore' => __( 'The rules of the earlier revision are current again, as a new revision.', 'magnero-seo' ),
			'import_preview' => __( 'The text was fetched and checked. Nothing was written: review the preview below and apply it, or ignore it.', 'magnero-seo' ),
			'import_apply' => __( 'The imported text is now the current rules, as a new revision.', 'magnero-seo' ),
			'ignore' => __( 'The finding is ignored.', 'magnero-seo' ),
			'unignore' => __( 'The finding is not ignored any more.', 'magnero-seo' ),
			default => '',
		};

		if ( '' !== $text ) {
			echo '<div class="notice notice-success' . esc_attr( $inline ) . '"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * The seven live checks, apart from the stored ones: what was observed, or why it was not.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_checks( array $snapshot ): void {
		echo '<h4>' . esc_html__( 'Live checks (what the site really serves)', 'magnero-seo' );
		Ui::tip( __( 'Fine means it was observed and agrees with the decision of the product. Inconclusive means something was observed but not completely or not reliably enough to decide. Unavailable means the check cannot be made here (and why). Not run means it did not run yet. None of the four is ever shown as fine.', 'magnero-seo' ), __( 'Live checks (what the site really serves)', 'magnero-seo' ), 'magneroseo-diagnostics-checks-about' );
		echo '</h4>';
		Ui::table_open( __( 'Checks of the site', 'magnero-seo' ) );
		echo '<thead><tr><th scope="col">' . esc_html__( 'Check', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'State', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Needs attention', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Inconclusive', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Unavailable', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Fine', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $snapshot['checks'] as $check ) {
			$counts = is_array( $check['counts'] ) ? $check['counts'] : array();
			$note   = '' !== $check['reason'] ? self::code_text( (string) $check['reason'] ) : ( '' !== $check['gate'] && Status::NOT_RUN !== $check['status'] ? self::code_text( (string) $check['gate'] ) : '' );

			echo '<tr><td><strong>' . esc_html( (string) $check['rule'] ) . '</strong><br /><span class="description">' . esc_html( self::rule_text( (string) $check['rule'] ) ) . '</span></td><td>';
			$this->badge( (string) $check['status'] );
			echo '<br /><span class="description">' . esc_html( $note ) . '</span></td>';

			foreach ( array( Status::ATTENTION, Status::INCONCLUSIVE, Status::UNAVAILABLE, Status::PASS ) as $word ) {
				echo '<td>' . ( array() === $counts ? '&ndash;' : esc_html( number_format_i18n( (int) ( $counts[ $word ] ?? 0 ) ) ) ) . '</td>';
			}

			echo '</tr>';
		}

		echo '</tbody>';
		Ui::table_close();

		$stored = $snapshot['stored'];

		if ( ( $stored['finished'] ?? 0 ) > 0 ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: 1: time, 2: posts, 3: critical, 4: warnings, 5: hints */ __( 'For comparison, the STORED audit above finished %1$s: %2$s posts, %3$s critical findings, %4$s warnings, %5$s hints (decided from stored data, no request).', 'magnero-seo' ), self::time_text( (int) $stored['finished'] ), number_format_i18n( (int) $stored['posts'] ), number_format_i18n( (int) $stored['critical'] ), number_format_i18n( (int) $stored['warning'] ), number_format_i18n( (int) $stored['info'] ) ) ) . '</p>';
		}
	}

	/**
	 * The switches (administrators).
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_settings( array $snapshot ): void {
		$config = $snapshot['config'];

		echo '<h4>' . esc_html__( 'Switches', 'magnero-seo' ) . '</h4>';
		$this->open_form( 'configure', (int) $config['revision'], 'configure' );
		// The rows of the original design: the name on the left, the field with its sentence on the right. The fields, their names, the revision and the confirmation are those the form always had.
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Module', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD . '[enabled]' ) . '" value="1"' . checked( true === $config['enabled'], true, false ) . ' /> ' . esc_html__( 'Switch the diagnostics module on (the virtual robots.txt rules, the live audit and the breadcrumb shortcode, block and PHP filter are hooked only while it is on)', 'magnero-seo' ) . '</label></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Requests', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD . '[http]' ) . '" value="1"' . checked( true === $config['http'], true, false ) . ' /> ' . esc_html__( 'Allow this site to request its own pages (robots.txt, sitemaps and public pages), and to fetch a robots.txt from an address I name, over the safe connection described above. Off by default.', 'magnero-seo' ) . '</label>';
		echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I confirm that requests may be sent (needed when you allow them).', 'magnero-seo' ) . '</label></p></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-diagnostics-gap">' . esc_html__( 'Seconds between two requests to one site', 'magnero-seo' ) . '</label></th><td><input type="number" id="magneroseo-diagnostics-gap" min="' . esc_attr( (string) Limits::GAP_MIN ) . '" max="' . esc_attr( (string) Limits::GAP_MAX ) . '" step="1" name="' . esc_attr( self::FIELD . '[gap]' ) . '" value="' . esc_attr( (string) $config['gap'] ) . '" class="small-text" /></td></tr>';
		echo '</table><p class="magneroseo-actions">';
		submit_button( __( 'Save', 'magnero-seo' ), 'secondary', 'submit', false );
		echo '</p></form>';
	}

	/**
	 * The live run: its job, its coverage and its buttons (administrators).
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_live( array $snapshot ): void {
		$live = $snapshot['live'];
		$job  = $live['job'];

		// The state of the run in the head, only from what the job says: none yet, queued or running, or failed. Any other state of a finished job has its words in the sentence below, not a badge here.
		if ( null === $job ) {
			$badge = array( 'is-neutral', __( 'Not started', 'magnero-seo' ) );
		} elseif ( in_array( (string) $job['status'], array( 'queued', 'running' ), true ) ) {
			$badge = array( 'is-warning', __( 'In progress', 'magnero-seo' ) );
		} elseif ( 'failed' === $job['status'] ) {
			$badge = array( 'is-danger', __( 'Failed', 'magnero-seo' ) );
		} else {
			$badge = null;
		}

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Live run', 'magnero-seo' ) . '</h3>' . ( null === $badge ? '' : '<span class="magneroseo-badge ' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span>' ) . '</header>';

		if ( true === $live['stale'] ) {
			echo '<p class="magneroseo-note">' . esc_html( self::code_text( 'older_configuration' ) ) . '</p>';
		}

		if ( null === $job ) {
			Ui::state( 'empty', __( 'No live run has been started.', 'magnero-seo' ), '', '', '', true );
		} else {
			echo '<dl class="magneroseo-facts"><div><dt>' . esc_html__( 'Job', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: status, 2: stage, 3: processed, 4: total */ __( '%1$s, stage %2$s, %3$s of %4$s pages looked at', 'magnero-seo' ), (string) $job['status'], (string) $job['stage'], number_format_i18n( (int) $job['processed'] ), null === $job['total'] ? '?' : number_format_i18n( (int) $job['total'] ) ) ) . '</dd></div>';

			if ( '' !== $job['error'] ) {
				echo '<div><dt>' . esc_html__( 'Stopped because', 'magnero-seo' ) . '</dt><dd>' . esc_html( self::code_text( (string) $job['error'] ) ) . '</dd></div>';
			}

			echo '</dl>';

			// The one progress number the job really has: pages looked at of the pages planned, drawn only when the total is known (a job without a total has no bar and no percentage).
			if ( null !== $job['total'] && (int) $job['total'] > 0 ) {
				echo '<progress max="' . esc_attr( (string) (int) $job['total'] ) . '" value="' . esc_attr( (string) min( (int) $job['processed'], (int) $job['total'] ) ) . '" aria-label="' . esc_attr__( 'Pages looked at in the live run', 'magnero-seo' ) . '"></progress>';
			}
		}

		if ( is_array( $live['run'] ) ) {
			$run = $live['run'];

			echo '<p class="description">' . esc_html( sprintf( /* translators: 1: stage, 2: pages retrying, 3: waits */ __( 'In progress: stage %1$s; %2$s pages wait for another attempt; %3$s ticks in a row had to wait.', 'magnero-seo' ), (string) $run['stage'], number_format_i18n( (int) $run['retrying'] ), number_format_i18n( (int) $run['waits'] ) ) ) . '</p>';
		}

		if ( is_array( $live['last'] ) ) {
			$last = $live['last'];

			echo '<p class="description">' . esc_html( sprintf( /* translators: 1: time, 2: pages planned, 3: pages observed, 4: pages left out, 5: sitemap state */ __( 'Last finished run: %1$s. %2$s pages planned, %3$s observed, %4$s left out (no longer public, no right, or not a page the product manages). The sitemap scan ended: %5$s. A page that was not observed is never counted as fine.', 'magnero-seo' ), self::time_text( (int) $last['end'] ), number_format_i18n( (int) $last['planned'] ), number_format_i18n( (int) ( $last['summary']['o'] ?? 0 ) ), number_format_i18n( (int) ( $last['summary']['k'] ?? 0 ) ), self::sitemap_state_text( (string) $last['sitemap'] ) ) ) . '</p>';
		}

		if ( array() !== $live['history'] ) {
			echo '<p class="description">' . esc_html__( 'Earlier runs (the last twelve are kept):', 'magnero-seo' ) . ' ';

			foreach ( array_reverse( $live['history'] ) as $line ) {
				echo esc_html( sprintf( /* translators: 1: time, 2: pages, 3: attention, 4: inconclusive, 5: unavailable */ __( '%1$s: %2$s pages, %3$s attention, %4$s inconclusive, %5$s unavailable; ', 'magnero-seo' ), self::time_text( (int) $line['at'] ), number_format_i18n( (int) $line['o'] ), number_format_i18n( (int) $line['a'] ), number_format_i18n( (int) $line['i'] ), number_format_i18n( (int) $line['u'] ) ) );
			}

			echo '</p>';
		}

		echo '<p class="description">' . esc_html( sprintf( /* translators: 1: pages per tick, 2: requests per tick, 3: seconds per tick, 4: gap */ __( 'A tick plans %1$d pages, makes at most %2$d requests (every redirect hop and retry counts) in at most %3$d seconds, and starts at most one request every %4$d seconds to this site, on the shared queue with one network worker. A page that cannot be reached is tried at most three times and is then reported as inconclusive, never as fine. A run of a very large site takes many ticks; completion on 10,000 pages has not been measured.', 'magnero-seo' ), Limits::OBJECTS_PER_TICK, Limits::TICK_REQUESTS, Limits::TICK_SECONDS, (int) $snapshot['config']['gap'] ) ) . '</p>';

		$active = null !== $job && in_array( (string) $job['status'], array( 'queued', 'running' ), true );

		echo '<div class="magneroseo-inline-actions">';

		if ( ! $active ) {
			$this->open_form( 'live_start', 0, 'live-start' );
			echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I confirm that this run may send requests to this site.', 'magnero-seo' ) . '</label> <button type="submit" class="button button-primary">' . esc_html__( 'Start a live run', 'magnero-seo' ) . '</button></form> ';
		} else {
			$this->open_form( 'live_tick', 0, 'live-tick' );
			echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I confirm that this tick may send requests.', 'magnero-seo' ) . '</label> <button type="submit" class="button">' . esc_html__( 'Run one tick now', 'magnero-seo' ) . '</button></form> ';
			$this->open_form( 'live_cancel', 0, 'live-cancel' );
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[job]' ) . '" value="' . esc_attr( (string) $job['id'] ) . '" /><button type="submit" class="button">' . esc_html__( 'Cancel the run', 'magnero-seo' ) . '</button></form> ';
		}

		if ( null !== $job && 'failed' === $job['status'] ) {
			$this->open_form( 'live_retry', 0, 'live-retry' );
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[job]' ) . '" value="' . esc_attr( (string) $job['id'] ) . '" /><button type="submit" class="button">' . esc_html__( 'Retry from the checkpoint', 'magnero-seo' ) . '</button></form> ';
		}

		echo '</div></div>';
	}

	/**
	 * The robots.txt: what is generated, what was served, the authored rules with their revisions, and the import (administrators).
	 *
	 * @param array<string, mixed>      $snapshot What the service gave.
	 * @param array<string, mixed>|null $here     What a preview or a save posted to this screen answered.
	 */
	private function render_robots( array $snapshot, ?array $here ): void {
		$robots = $snapshot['robots'];
		$rules  = is_array( $robots['rules'] ) ? $robots['rules'] : array();
		$served = is_array( $robots['served'] ) ? $robots['served'] : null;

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'robots.txt', 'magnero-seo' );
		Ui::tip( __( 'Three different things are shown on purpose, and none of them proves who served the file: the file that WordPress would generate, a hint whether a physical file may sit next to WordPress (a file the web server serves is served as it is, and a virtual line never reaches a visitor then), and what the site REALLY answers when it is asked, requested at the root of the home address (never in a sub folder, never at the address of WordPress). A virtual rule is "live" only when the served text contains it.', 'magnero-seo' ), __( 'robots.txt', 'magnero-seo' ), 'magneroseo-diagnostics-robots-about' );
		echo '</h3></header>';
		echo '<dl class="magneroseo-facts">';
		echo '<div><dt>' . esc_html__( 'Address that is requested', 'magnero-seo' ) . '</dt><dd>' . esc_html( (string) ( $robots['url'] ?? '' ) ) . '</dd></div>';

		// The physical-file diagnosis of the original design, with its badge: only what the hint says (a hint, not a proof), so that "could not be looked at" and "no file" are never shown as the same thing.
		$physical = null === $robots['physical'] ? array( 'is-neutral', __( 'Could not be looked at.', 'magnero-seo' ) ) : ( true === $robots['physical'] ? array( 'is-warning', __( 'A robots.txt file exists next to WordPress: the web server may serve it instead of WordPress.', 'magnero-seo' ) ) : array( 'is-neutral', __( 'No robots.txt file next to WordPress.', 'magnero-seo' ) ) );

		echo '<div><dt>' . esc_html__( 'Physical file (a hint, not a proof)', 'magnero-seo' ) . '</dt><dd><span class="magneroseo-badge ' . esc_attr( $physical[0] ) . '">' . esc_html( $physical[1] ) . '</span></dd></div>';
		echo '<div><dt>' . esc_html__( 'Generated by WordPress now', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: bytes, 2: Sitemap lines */ __( '%1$s bytes, %2$s Sitemap lines', 'magnero-seo' ), number_format_i18n( (int) $robots['generated']['bytes'] ), number_format_i18n( count( $robots['generated']['sitemaps'] ) ) ) ) . '</dd></div>';

		if ( array() !== $robots['expected'] ) {
			echo '<div><dt>' . esc_html__( 'Sitemap lines the product adds', 'magnero-seo' ) . '</dt><dd>' . esc_html( implode( ', ', array_map( 'strval', $robots['expected'] ) ) ) . '</dd></div>';
		} else {
			echo '<div><dt>' . esc_html__( 'Sitemap lines the product adds', 'magnero-seo' ) . '</dt><dd>' . esc_html__( 'None (a map that is off, or a private site, contributes no line).', 'magnero-seo' ) . '</dd></div>';
		}

		if ( null === $served ) {
			echo '<div><dt>' . esc_html__( 'Served', 'magnero-seo' ) . '</dt><dd>' . esc_html__( 'Not requested yet.', 'magnero-seo' ) . '</dd></div>';
		} elseif ( 'failed' === ( $served['state'] ?? '' ) ) {
			echo '<div><dt>' . esc_html__( 'Served', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: time, 2: reason */ __( '%1$s: no usable answer. %2$s', 'magnero-seo' ), self::time_text( (int) ( $served['at'] ?? 0 ) ), self::code_text( (string) ( $served['error'] ?? '' ) ) ) ) . '</dd></div>';
		} else {
			echo '<div><dt>' . esc_html__( 'Served', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: time, 2: status, 3: content type, 4: bytes, 5: digest, 6: Sitemap lines, 7: whether the authored block is in it */ __( '%1$s: HTTP %2$s, %3$s, %4$s bytes, digest %5$s, %6$s Sitemap lines, %7$s', 'magnero-seo' ), self::time_text( (int) ( $served['at'] ?? 0 ) ), (string) ( $served['status'] ?? 0 ), (string) ( $served['type'] ?? '' ), number_format_i18n( (int) ( $served['bytes'] ?? 0 ) ), substr( (string) ( $served['digest'] ?? '' ), 0, 12 ), number_format_i18n( (int) ( $served['sitemap_lines'] ?? 0 ) ), true === ( $served['own_block'] ?? false ) ? __( 'the block of the authored rules IS in it', 'magnero-seo' ) : __( 'the block of the authored rules is NOT in it', 'magnero-seo' ) ) ) . '</dd></div>';

			foreach ( is_array( $served['f'] ?? null ) ? $served['f'] : array() as $finding ) {
				echo '<div><dt>' . esc_html( self::status_text( (string) $finding['s'] ) ) . '</dt><dd>' . esc_html( self::code_text( (string) $finding['c'] ) . ( '' !== $finding['d'] ? ' (' . $finding['d'] . ')' : '' ) ) . '</dd></div>';
			}
		}

		echo '</dl>';
		echo '<div class="magneroseo-inline-actions">';
		$this->open_form( 'check_robots', 0, 'check-robots' );
		echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I confirm that one request may be sent.', 'magnero-seo' ) . '</label> <button type="submit" class="button">' . esc_html__( 'Check the served robots.txt now', 'magnero-seo' ) . '</button></form></div>';

		$this->render_rules( $rules, $here );
		$this->render_import( $rules, is_array( $robots['preview'] ?? null ) ? $robots['preview'] : null );
		echo '</div>';
	}

	/**
	 * The editor of the authored virtual rules and their revisions.
	 *
	 * @param array<string, mixed>      $rules The state of the rules.
	 * @param array<string, mixed>|null $here  What a preview or a save posted to this screen answered.
	 */
	private function render_rules( array $rules, ?array $here ): void {
		$revision = (int) ( $rules['revision'] ?? 0 );
		$text     = (string) ( $rules['text'] ?? '' );

		if ( null !== $here ) {
			$text = $here['text'];
		}

		echo '<h4>' . esc_html__( 'Virtual rules', 'magnero-seo' );
		Ui::tip( __( 'Plain text of at most 64 KiB, added to the robots.txt that WordPress generates between two marker comments. Accepted: User-agent, Allow, Disallow (ASCII paths, write other bytes percent-encoded), Crawl-delay (1 to 30), Sitemap (an absolute http or https address) and comments. Anything else is refused whole, never repaired. The rules never write a file or an .htaccess, never remove or weaken a line of WordPress or of another plugin, and add nothing while the site asks search engines to stay away. They are saved as a numbered revision; the last twenty are kept and an earlier one can be restored.', 'magnero-seo' ), __( 'Virtual rules', 'magnero-seo' ), 'magneroseo-diagnostics-virtual-about' );
		echo '</h4>';
		// The example is robots.txt itself, so its lines are not translated.
		echo '<p class="description">' . esc_html__( 'A valid example: one directive per line, the name and the value separated by an ASCII colon (:).', 'magnero-seo' ) . '</p><pre class="magneroseo-code" role="region" tabindex="0" aria-label="' . esc_attr__( 'A valid example of virtual rules', 'magnero-seo' ) . '">' . esc_html( "User-agent: *\nDisallow: /private/\nAllow: /private/public/" ) . '</pre>';

		if ( null !== $here ) {
			$this->render_here( $here );
		}

		// The rows of the original (the virtual robots.txt as a row of a form). The form is the one that posts to the screen itself; the textarea keeps the refused or previewed text, and the first button is still Preview (which writes nothing), so Enter never saves.
		$this->open_here( $revision, 'rules-edit' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="magneroseo-diagnostics-rules-text">' . esc_html__( 'Virtual rules', 'magnero-seo' ) . '</label></th><td><textarea id="magneroseo-diagnostics-rules-text" name="' . esc_attr( self::FIELD . '[text]' ) . '" rows="12" class="large-text code" spellcheck="false">' . esc_textarea( $text ) . '</textarea>';
		echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I confirm that this text replaces the current rules (needed to save).', 'magnero-seo' ) . '</label></p></td></tr></table>';
		echo '<p class="magneroseo-actions"><button type="submit" name="' . esc_attr( self::HERE ) . '" value="rules_preview" class="button">' . esc_html__( 'Preview (writes nothing)', 'magnero-seo' ) . '</button> <button type="submit" name="' . esc_attr( self::HERE ) . '" value="rules_save" class="button button-primary">' . esc_html__( 'Save as a new revision', 'magnero-seo' ) . '</button></p></form>';

		$history = is_array( $rules['history'] ?? null ) ? $rules['history'] : array();

		if ( array() !== $history ) {
			// One compact table: number, date, kind of change and size, with one Restore per row. The confirmation is the one dialog the shared script opens for the button (data-magneroseo-confirm); the
			// form then posts the confirmation the service still requires. A restore writes a new revision, so the current rules stay in this list.
			$hows = array(
				'save'    => __( 'Saved', 'magnero-seo' ),
				'restore' => __( 'Restored', 'magnero-seo' ),
				'import'  => __( 'Imported', 'magnero-seo' ),
			);

			echo '<div class="magneroseo-revisions"><h4>' . esc_html__( 'Earlier revisions', 'magnero-seo' );
			Ui::tip( __( 'Restoring a revision makes its text the current rules again, as a new revision, so nothing is lost.', 'magnero-seo' ), __( 'Earlier revisions', 'magnero-seo' ), 'magneroseo-diagnostics-revisions-about' );
			echo ' <span class="magneroseo-badge is-neutral">' . esc_html( sprintf( /* translators: %s: number of the current revision */ __( 'Current: revision %s', 'magnero-seo' ), number_format_i18n( $revision ) ) ) . '</span></h4>';

			Ui::table_open( __( 'Earlier revisions of the virtual rules', 'magnero-seo' ), '', 'widefat striped magneroseo-table magneroseo-revisions-table' );
			echo '<thead><tr><th scope="col">' . esc_html__( 'Revision', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Date', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Change', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Size', 'magnero-seo' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Restore', 'magnero-seo' ) . '</span></th></tr></thead><tbody>';

			foreach ( $history as $entry ) {
				$rev = (int) $entry['rev'];

				echo '<tr><td>' . esc_html( number_format_i18n( $rev ) ) . '</td><td>' . esc_html( self::time_text( (int) $entry['at'] ) ) . '</td><td>' . esc_html( $hows[ (string) $entry['how'] ] ?? (string) $entry['how'] ) . '</td><td>' . esc_html( sprintf( /* translators: %s: number of bytes */ __( '%s bytes', 'magnero-seo' ), number_format_i18n( (int) $entry['bytes'] ) ) ) . '</td><td class="magneroseo-revisions-action">';
				$this->open_form( 'rules_restore', $revision, 'rules-restore-' . $rev );
				echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[rev]' ) . '" value="' . esc_attr( (string) $rev ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /><button type="submit" class="button button-small" data-magneroseo-confirm="' . esc_attr( sprintf( /* translators: %s: number of a revision */ __( 'Restore revision %s? Its text becomes the current rules as a new revision.', 'magnero-seo' ), number_format_i18n( $rev ) ) ) . '">' . esc_html__( 'Restore', 'magnero-seo' ) . '</button></form></td></tr>';
			}

			echo '</tbody>';
			Ui::table_close();
			echo '</div>';
		}
	}

	/**
	 * What a preview or a save posted to this screen answered.
	 *
	 * @param array<string, mixed> $here The answer.
	 */
	private function render_here( array $here ): void {
		$result = $here['result'];

		if ( ! $result instanceof Result ) {
			return;
		}

		if ( ! $result->ok() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( $result->code, $result->detail ) ) . '</p>';

			if ( is_array( $result->data['issues'] ?? null ) ) {
				echo '<ul>';

				foreach ( $result->data['issues'] as $issue ) {
					echo '<li>' . esc_html( sprintf( /* translators: 1: line number, 2: the reason */ __( 'Line %1$s: %2$s', 'magnero-seo' ), number_format_i18n( (int) $issue['line'] ), self::issue_text( (string) $issue['code'] ) ) ) . '</li>';
				}

				echo '</ul>';
			}

			echo '</div>';

			return;
		}

		if ( 'saved' === $result->detail ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'The rules were saved as a new revision.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		$data      = $result->data;
		$conflicts = is_array( $data['conflicts'] ?? null ) ? $data['conflicts'] : array();

		echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( /* translators: 1: directives, 2: bytes */ __( 'Valid: %1$s directives, %2$s bytes. Nothing was written.', 'magnero-seo' ), number_format_i18n( (int) ( $data['directives'] ?? 0 ) ), number_format_i18n( (int) ( $data['bytes'] ?? 0 ) ) ) ) . '</p>';

		if ( false === ( $data['public'] ?? true ) ) {
			echo '<p>' . esc_html__( 'The site asks search engines to stay away, so these rules are not added to the robots.txt now (nothing is ever added while the site is private).', 'magnero-seo' ) . '</p>';
		}

		if ( true === ( $data['blocks_all'] ?? false ) ) {
			echo '<p><strong>' . esc_html__( 'Warning: with these rules the robots.txt keeps every crawler away from the whole site.', 'magnero-seo' ) . '</strong></p>';
		}

		echo '<p>' . esc_html( self::conflict_text( (string) ( $conflicts['state'] ?? 'unknown' ), (int) ( $conflicts['checked'] ?? 0 ), (int) ( $conflicts['total'] ?? 0 ), count( is_array( $conflicts['ids'] ?? null ) ? $conflicts['ids'] : array() ) ) ) . '</p>';
		echo '<details class="magneroseo-details"><summary>' . esc_html__( 'The robots.txt that would be generated', 'magnero-seo' ) . '</summary><pre class="magneroseo-code" role="region" tabindex="0" aria-label="' . esc_attr__( 'The robots.txt that would be generated', 'magnero-seo' ) . '">' . esc_html( mb_substr( (string) ( $data['generated'] ?? '' ), 0, 8192, 'UTF-8' ) ) . '</pre></details></div>';
	}

	/**
	 * The import of a robots.txt from an address, as a preview and an apply (administrators).
	 *
	 * @param array<string, mixed>      $rules   The state of the rules.
	 * @param array<string, mixed>|null $preview The preview that waits for its apply, null for none.
	 */
	private function render_import( array $rules, ?array $preview ): void {
		$revision = (int) ( $rules['revision'] ?? 0 );

		echo '<h4>' . esc_html__( 'Import from an address', 'magnero-seo' );
		Ui::tip( __( 'Fetches the robots.txt of an address you name, as a PREVIEW only (it never writes the rules). The request uses the same safe connection as the checks, http or https on the standard port, the certificate verified, no proxy, no cookie, no credential, at most five redirects (each judged again), at most 512 KiB; the text must pass the whole grammar and 64 KiB. Applying it needs the preview (valid for fifteen minutes, for you only), the revision and your confirmation.', 'magnero-seo' ), __( 'Import from an address', 'magnero-seo' ), 'magneroseo-diagnostics-import-about' );
		echo '</h4>';
		$this->open_form( 'import_preview', 0, 'import-preview' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="magneroseo-diagnostics-import-url">' . esc_html__( 'Address of the robots.txt', 'magnero-seo' ) . '</label></th><td><input type="url" id="magneroseo-diagnostics-import-url" name="' . esc_attr( self::FIELD . '[url]' ) . '" class="regular-text" placeholder="https://example.com/robots.txt" />';
		echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I confirm that one request may be sent to this address.', 'magnero-seo' ) . '</label></p></td></tr></table>';
		echo '<p class="magneroseo-actions"><button type="submit" class="button">' . esc_html__( 'Fetch a preview', 'magnero-seo' ) . '</button></p></form>';

		if ( null === $preview ) {
			return;
		}

		echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( /* translators: 1: host, 2: directives, 3: bytes, 4: seconds left */ __( 'A preview from %1$s is waiting: %2$s directives, %3$s bytes, valid for %4$s more seconds. Nothing was written.', 'magnero-seo' ), '' === $preview['host'] ? '?' : (string) $preview['host'], number_format_i18n( (int) $preview['directives'] ), number_format_i18n( (int) $preview['bytes'] ), number_format_i18n( (int) $preview['left'] ) ) ) . '</p><details><summary>' . esc_html__( 'The text', 'magnero-seo' ) . '</summary><pre>' . esc_html( (string) $preview['text'] ) . '</pre></details></div>';
		$this->open_form( 'import_apply', $revision, 'import-apply' );
		echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[digest]' ) . '" value="' . esc_attr( (string) $preview['digest'] ) . '" /><p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I confirm that the previewed text replaces the current rules.', 'magnero-seo' ) . '</label> <button type="submit" class="button">' . esc_html__( 'Apply the preview', 'magnero-seo' ) . '</button></p></form>';
	}

	/**
	 * The sitemaps: what the product is expected to serve and what was observed (administrators).
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_sitemaps( array $snapshot ): void {
		$maps     = $snapshot['sitemaps'];
		$observed = is_array( $maps['observed'] ) ? $maps['observed'] : array();
		$by_kind  = array();

		foreach ( is_array( $observed['endpoints'] ?? null ) ? $observed['endpoints'] : array() as $entry ) {
			$by_kind[ (string) $entry['k'] ] = $entry;
		}

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Sitemaps', 'magnero-seo' );
		Ui::tip( __( 'The endpoints the product is expected to serve and name in robots.txt, and what the site answers when each index is requested (only the maps that are served are requested; a map that is off contributes no line; the podcast feed is an RSS feed and is not a sitemap). The pages in a sitemap are only judged by a live run that scans every child file; absence is stated only after a complete scan.', 'magnero-seo' ), __( 'Sitemaps', 'magnero-seo' ), 'magneroseo-diagnostics-sitemaps-about' );
		echo '</h3></header>';
		Ui::table_open( __( 'Sitemap lines of robots.txt', 'magnero-seo' ) );
		echo '<thead><tr><th scope="col">' . esc_html__( 'Map', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Expected', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'In robots.txt', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Observed', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $maps['inventory'] as $endpoint ) {
			$entry = $by_kind[ (string) $endpoint['kind'] ] ?? null;
			$seen  = null === $entry ? __( 'Not requested yet.', 'magnero-seo' ) : sprintf( /* translators: 1: status, 2: addresses, 3: reason */ __( 'HTTP %1$s, %2$s addresses. %3$s', 'magnero-seo' ), (string) $entry['st'], number_format_i18n( (int) $entry['n'] ), self::code_text( (string) $entry['rs'] ) );

			echo '<tr><td>' . esc_html( self::kind_text( (string) $endpoint['kind'] ) ) . '<br /><span class="description">' . esc_html( (string) $endpoint['url'] ) . '</span></td><td>' . esc_html( true === $endpoint['serving'] ? __( 'Served', 'magnero-seo' ) : __( 'Not served', 'magnero-seo' ) ) . '</td><td>' . esc_html( true === $endpoint['line'] ? __( 'Yes', 'magnero-seo' ) : __( 'No', 'magnero-seo' ) ) . '</td><td>' . esc_html( $seen ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();

		$members = $maps['membership'];

		echo '<p class="description">' . esc_html( sprintf( /* translators: 1: state, 2: files, 3: whether the scan is complete */ __( 'Scan of the general sitemap for pages: %1$s (%2$s child files read%3$s).', 'magnero-seo' ), self::sitemap_state_text( (string) $members['state'] ), number_format_i18n( (int) $members['files'] ), true === $members['exhaustive'] ? __( '; complete', 'magnero-seo' ) : __( '; not complete, so no page is called absent', 'magnero-seo' ) ) ) . '</p>';
		echo '<div class="magneroseo-inline-actions">';
		$this->open_form( 'check_sitemaps', 0, 'check-sitemaps' );
		echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I confirm that up to three requests may be sent.', 'magnero-seo' ) . '</label> <button type="submit" class="button">' . esc_html__( 'Check the sitemap indexes now', 'magnero-seo' ) . '</button></form></div></div>';
	}

	/**
	 * The findings per page of the live phase that the person may see, with a filter, a way to ignore one and a check of one page.
	 */
	private function render_findings(): void {
		$rule   = $this->query_word( self::RULE );
		$status = $this->query_word( self::STATUS );
		$page   = max( 1, $this->query_number( self::PAGE ) );
		$rule   = AuditCatalog::PHASE_HTTP === AuditCatalog::phase( $rule ) ? $rule : '';
		$status = in_array( $status, Status::ALL, true ) ? $status : '';
		$answer = $this->management->results_page( $page, $rule, $status );

		echo '<div class="magneroseo-card" id="magneroseo-diagnostics-findings"><header><h3>' . esc_html__( 'Findings of the live phase', 'magnero-seo' ) . '</h3></header>';

		if ( null === $answer ) {
			echo '<p>' . esc_html__( 'You may not view these findings.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		if ( true === $answer['stale'] ) {
			echo '<p class="magneroseo-note">' . esc_html( self::code_text( 'older_configuration' ) ) . '</p>';
		}

		echo '<p class="description">' . esc_html( sprintf( /* translators: 1: pages with findings, 2: pages kept at most, 3: pages that did not fit */ __( '%1$s pages with findings that you may edit. At most %2$s pages are kept; %3$s did not fit (the counts of the table above are complete anyway). Only pages whose findings are not fine are listed.', 'magnero-seo' ), number_format_i18n( (int) $answer['total'] ), number_format_i18n( Limits::RESULT_ROWS ), number_format_i18n( (int) $answer['dropped'] ) ) ) . '</p>';
		// The filter of the original list, as the toolbar of the shared list: it stays the server's own filter (a GET of the same screen with two words), never a filter of the rows on the page.
		echo '<div class="magneroseo-toolbar"><div class="magneroseo-toolbar-group"><form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( $this->slug ) . '" /><label>' . esc_html__( 'Check', 'magnero-seo' ) . ' <select name="' . esc_attr( self::RULE ) . '"><option value="">' . esc_html__( 'All', 'magnero-seo' ) . '</option>';

		foreach ( AuditCatalog::ids_in_phase( AuditCatalog::PHASE_HTTP ) as $id ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( $rule, $id, false ) . '>' . esc_html( $id ) . '</option>';
		}

		echo '</select></label> <label>' . esc_html__( 'State', 'magnero-seo' ) . ' <select name="' . esc_attr( self::STATUS ) . '"><option value="">' . esc_html__( 'All', 'magnero-seo' ) . '</option>';

		foreach ( array( Status::ATTENTION, Status::INCONCLUSIVE, Status::UNAVAILABLE ) as $word ) {
			echo '<option value="' . esc_attr( $word ) . '"' . selected( $status, $word, false ) . '>' . esc_html( self::status_text( $word ) ) . '</option>';
		}

		echo '</select></label> <button type="submit" class="button">' . esc_html__( 'Filter', 'magnero-seo' ) . '</button></form></div></div>';

		if ( array() === $answer['rows'] ) {
			Ui::state( 'empty', __( 'No page matches (or nothing was observed yet).', 'magnero-seo' ), '', '', '', true );
			echo '</div>';

			return;
		}

		Ui::table_open( __( 'Pages that were checked', 'magnero-seo' ) );
		echo '<thead><tr><th scope="col">' . esc_html__( 'Page', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Observed', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Findings', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $answer['rows'] as $row ) {
			echo '<tr><td><a href="' . esc_url( (string) get_edit_post_link( (int) $row['post_id'], 'raw' ) ) . '">' . esc_html( '' === $row['title'] ? '#' . $row['post_id'] : $row['title'] ) . '</a></td><td>' . esc_html( self::time_text( (int) $row['at'] ) ) . '</td><td><ul class="magneroseo-list">';

			foreach ( $row['findings'] as $finding ) {
				echo '<li>';
				$this->badge( (string) $finding['s'] );
				echo ' <strong>' . esc_html( (string) $finding['r'] ) . '</strong>: ' . esc_html( self::code_text( (string) $finding['c'] ) . ( '' !== $finding['d'] ? ' (' . $finding['d'] . ')' : '' ) ) . ' ';

				if ( Status::ATTENTION === $finding['s'] ) {
					$this->open_form( true === $finding['ignored'] ? 'unignore' : 'ignore', 0, 'ignore-' . (int) $row['post_id'] . '-' . $finding['r'] );
					echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[what]' ) . '" value="' . esc_attr( true === $finding['ignored'] ? 'unignore_post' : 'ignore_post' ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[rule]' ) . '" value="' . esc_attr( (string) $finding['r'] ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[post]' ) . '" value="' . esc_attr( (string) (int) $row['post_id'] ) . '" /><button type="submit" class="button button-small">' . esc_html( true === $finding['ignored'] ? __( 'Stop ignoring', 'magnero-seo' ) : __( 'Ignore on this page', 'magnero-seo' ) ) . '</button></form>';
				}

				echo '</li>';
			}

			echo '</ul></td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();

		// The pages of the list. The service has always answered with the page it gave and the number of pages (and clamps the page asked for), but the screen printed no way to reach another page. The links keep
		// the two filter words and change only the page word; they are plain GET links of the same screen and change nothing.
		$pager_base = remove_query_arg( array( self::DONE, self::ERROR, self::DETAIL ), $this->screen_url() );

		Ui::pager(
			(int) $answer['page'],
			(int) $answer['pages'],
			function ( int $number ) use ( $pager_base, $rule, $status ): string {
				$args = array( self::PAGE => $number );

				if ( '' !== $rule ) {
					$args[ self::RULE ] = $rule;
				}

				if ( '' !== $status ) {
					$args[ self::STATUS ] = $status;
				}

				return add_query_arg( $args, preg_replace( '/#.*$/', '', $pager_base ) ?? $pager_base ) . '#magneroseo-diagnostics-findings';
			}
		);

		$this->open_form( 'check_page', 0, 'check-page' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="magneroseo-diagnostics-check-post">' . esc_html__( 'Check one page now (the ID of a page you may edit):', 'magnero-seo' ) . '</label></th><td><input type="number" min="1" id="magneroseo-diagnostics-check-post" name="' . esc_attr( self::FIELD . '[post]' ) . '" class="small-text" />';
		echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I confirm that one request may be sent.', 'magnero-seo' ) . '</label></p></td></tr></table>';
		echo '<p class="magneroseo-actions"><button type="submit" class="button">' . esc_html__( 'Check', 'magnero-seo' ) . '</button></p></form></div>';
	}

	/**
	 * The visible breadcrumb: its switch and choices (administrators) and how to use it.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 * @param bool                 $site     Whether the person holds the site permission.
	 */
	private function render_crumbs( array $snapshot, bool $site ): void {
		$config = $snapshot['config']['breadcrumbs'];

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Visible breadcrumb', 'magnero-seo' );
		Ui::tip( __( 'A real breadcrumb trail for the page, built from the same hierarchy as the structured data (the parents of a page, the category of a post, the archive of a post type): [magnero_breadcrumbs], the block "Breadcrumb" and the PHP filter magnero_seo_breadcrumbs_html all call one service. The last item is the page itself as plain text with aria-current. A page that chose no breadcrumb for its structured data has none here either; the home page, a search, a 404 and anything the hierarchy cannot describe print nothing. It is off until you switch it on, never inserted into a theme by the product, and has no style of its own.', 'magnero-seo' ), __( 'Visible breadcrumb', 'magnero-seo' ), 'magneroseo-breadcrumb-about' );
		echo '</h3><span class="magneroseo-badge ' . esc_attr( true === $config['on'] ? 'is-success' : 'is-neutral' ) . '">' . esc_html( true === $config['on'] ? __( 'Saved: on', 'magnero-seo' ) : __( 'Saved: off', 'magnero-seo' ) ) . '</span></header>';

		if ( ! $site ) {
			echo '<p class="description">' . esc_html( true === $config['on'] ? __( 'The breadcrumb is on.', 'magnero-seo' ) : __( 'The breadcrumb is off.', 'magnero-seo' ) ) . '</p></div>';

			return;
		}

		$this->open_form( 'crumbs', (int) $snapshot['config']['revision'], 'crumbs' );
		// The rows of the original "breadcrumb" interior: the switch, the home label and the separator. The original's separator is a choice of four signs and it shows a sample trail; here the separator is the
		// free plain text the service accepts (no brackets, at most eight characters), and no sample is drawn, because a trail exists only for a real page.
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Breadcrumb', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD . '[on]' ) . '" value="1"' . checked( true === $config['on'], true, false ) . ' /> ' . esc_html__( 'Switch the visible breadcrumb on (the module must be on too)', 'magnero-seo' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-diagnostics-crumb-home">' . esc_html__( 'Label of the home item (empty for "Home")', 'magnero-seo' ) . '</label></th><td><input type="text" id="magneroseo-diagnostics-crumb-home" name="' . esc_attr( self::FIELD . '[home]' ) . '" value="' . esc_attr( (string) $config['home'] ) . '" maxlength="' . esc_attr( (string) Limits::LABEL_CHARS ) . '" class="regular-text" /></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-diagnostics-crumb-separator">' . esc_html__( 'Separator (plain text, no brackets)', 'magnero-seo' ) . '</label></th><td><input type="text" id="magneroseo-diagnostics-crumb-separator" name="' . esc_attr( self::FIELD . '[separator]' ) . '" value="' . esc_attr( (string) $config['separator'] ) . '" maxlength="' . esc_attr( (string) Limits::SEPARATOR_CHARS ) . '" class="small-text" /></td></tr>';
		echo '</table><p class="magneroseo-actions">';
		submit_button( __( 'Save', 'magnero-seo' ), 'secondary', 'submit', false, '' === $this->section ? array() : array( 'id' => 'magneroseo-diagnostics-crumbs-submit' ) );
		echo '</p></form></div>';
	}

	/**
	 * The numbers every bound of this section obeys.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_limits( array $snapshot ): void {
		$limits = $snapshot['limits'];

		echo '<details class="magneroseo-card"><summary>' . esc_html__( 'Limits', 'magnero-seo' ) . '</summary><ul class="magneroseo-list">';

		foreach ( $limits as $name => $value ) {
			echo '<li>' . esc_html( str_replace( '_', ' ', (string) $name ) . ': ' . number_format_i18n( (int) $value ) ) . '</li>';
		}

		echo '</ul></details>';
	}

	/**
	 * A badge of a status.
	 *
	 * @param string $status A Status word.
	 */
	private function badge( string $status ): void {
		$class = match ( $status ) {
			Status::ATTENTION => 'is-warning',
			Status::PASS => 'is-success',
			Status::INCONCLUSIVE, Status::UNAVAILABLE => 'is-neutral',
			default => 'is-soon',
		};

		echo '<span class="magneroseo-badge ' . esc_attr( $class ) . '">' . esc_html( self::status_text( $status ) ) . '</span>';
	}

	/**
	 * Opens a POST form to the admin-post action with its hidden fields.
	 *
	 * @param string $operation The operation.
	 * @param int    $revision  The revision the form is made from, 0 for none.
	 * @param string $id        A short id for the form.
	 */
	private function open_form( string $operation, int $revision, string $id ): void {
		echo '<form id="' . esc_attr( 'magneroseo-diagnostics-' . $id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $operation ) ) . '" />';
		echo '<input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '" />';
		echo wp_kses( AdminNavigation::return_field( $this->section ), Kses::admin() );
	}

	/**
	 * Opens a POST form to the screen itself, for the preview and the save of the rules (the button decides which operation is posted, and the nonce of that operation is checked when
	 * it arrives).
	 *
	 * @param int    $revision The revision the form is made from.
	 * @param string $id       A short id for the form.
	 */
	private function open_here( int $revision, string $id ): void {
		// In a section of the general settings the screen itself is that screen: the preview and the save are answered there (general_state()).
		$target = '' === $this->section ? $this->screen_url() : AdminNavigation::general_url( $this->section );

		echo '<form id="' . esc_attr( 'magneroseo-diagnostics-' . $id ) . '" method="post" action="' . esc_url( remove_query_arg( array( self::DONE, self::ERROR, self::DETAIL, self::OP ), $target ) ) . '">';
		echo '<input type="hidden" name="_wpnonce_preview" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . 'rules_preview' ) ) . '" /><input type="hidden" name="_wpnonce_save" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . 'rules_save' ) ) . '" />';
		echo '<input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '" />';
	}

	/**
	 * What a preview or a save posted to this screen answered: the nonce of the operation is checked, then the service judges, and the typed text is kept for the box.
	 *
	 * @return array<string, mixed>|null
	 */
	private function posted_here(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read only to know which nonce to check; the nonce of the operation is verified right after, before anything is done.
		$operation = isset( $_POST[ self::HERE ] ) && is_string( $_POST[ self::HERE ] ) ? sanitize_key( wp_unslash( $_POST[ self::HERE ] ) ) : '';

		if ( ! in_array( $operation, array( 'rules_preview', 'rules_save' ), true ) ) {
			return null;
		}

		$field = 'rules_save' === $operation ? '_wpnonce_save' : '_wpnonce_preview';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The value is only handed to wp_verify_nonce().
		$nonce = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';

		if ( false === wp_verify_nonce( $nonce, self::NONCE_PREFIX . $operation ) ) {
			wp_die( esc_html__( 'The link you followed has expired.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		$input = $this->posted_fields( $operation, $field );
		$text  = $this->text_of( $input, 'text' );

		return array(
			'op'     => $operation,
			'text'   => $text,
			'result' => 'rules_save' === $operation
				? $this->management->rules_save( $text, $this->posted_number( 'revision', $operation, $field ), false, isset( $input['confirm'] ) )
				: $this->management->rules_preview( $text ),
		);
	}

	/**
	 * Sends the browser back to the screen with a notice and ends the request.
	 *
	 * @param Result $result    The answer.
	 * @param string $operation The operation that was made.
	 */
	private function back( Result $result, string $operation ): never {
		$args = array();

		if ( $result->ok() ) {
			$args[ self::DONE ] = $operation;

			if ( '' !== $result->detail && 1 === preg_match( '/^[a-z_]{1,30}$/D', $result->detail ) ) {
				$args[ self::DETAIL ] = $result->detail;
			}
		} else {
			$args[ self::ERROR ] = $result->code;

			if ( '' !== $result->detail && 1 === preg_match( '/^[a-z_]{1,30}$/D', $result->detail ) ) {
				$args[ self::DETAIL ] = $result->detail;
			}
		}

		// A form of the general settings returns to its section there, and names its operation so that the notice is printed in that section.
		$general = AdminNavigation::general_return();

		if ( null !== $general ) {
			$args[ self::OP ] = $operation;
		}

		wp_safe_redirect( add_query_arg( $args, $general ?? $this->screen_url() ) );
		exit;
	}

	/**
	 * The operation the request names, or null when it names none that exists.
	 */
	private function posted_operation(): ?string {
		// The operation is the one whose nonce the request carries: the posted operation field is not read before a nonce is verified.
		foreach ( self::OPERATIONS as $operation ) {
			if ( isset( $_POST['_wpnonce'] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $operation ) ) {
				return $operation;
			}
		}

		return null;
	}

	/**
	 * The posted fields, unslashed; empty unless the nonce of the operation verifies.
	 *
	 * @param string $operation The operation whose nonce was accepted.
	 * @param string $field     The name of the field that carries the nonce.
	 * @return array<array-key, mixed>
	 */
	private function posted_fields( string $operation, string $field = '_wpnonce' ): array {
		if ( ! isset( $_POST[ $field ] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ), self::NONCE_PREFIX . $operation ) ) {
			return array();
		}

		// Tags are stripped while percent-encoding (e.g. robots.txt rules and import URLs) and line breaks stay intact; the service judges every value strictly.
		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'wp_strip_all_tags' ) : array();

		return is_array( $posted ) ? $posted : array();
	}

	/**
	 * One field of the posted array as text; empty when it is missing or not a text.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 */
	private function text_of( array $input, string $key ): string {
		return is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
	}

	/**
	 * One field of the posted array as a plain whole number; null when it is missing or not plain digits.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 */
	private function number_of( array $input, string $key ): ?int {
		return 1 === preg_match( '/\A[0-9]{1,15}\z/', $this->text_of( $input, $key ) ) ? (int) $this->text_of( $input, $key ) : null;
	}

	/**
	 * One posted whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param string $key       The name of the field.
	 * @param string $operation The operation whose nonce was accepted.
	 * @param string $field     The name of the field that carries the nonce.
	 */
	private function posted_number( string $key, string $operation, string $field = '_wpnonce' ): int {
		if ( ! isset( $_POST[ $field ] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ), self::NONCE_PREFIX . $operation ) ) {
			return 0;
		}

		$text = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';

		return 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) ? (int) $text : 0;
	}

	/**
	 * A word of the query string, cleaned. Navigation only: nothing is changed by a request that carries it.
	 *
	 * @param string $key The query word.
	 */
	private function query_word( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a change and the filter of a list change nothing, and the value is read as one word.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * A whole number of the query string, zero when it is missing or not plain digits.
	 *
	 * @param string $key The query word.
	 */
	private function query_number( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the number is a page of a list.
		$text = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';

		return 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) ? (int) $text : 0;
	}

	/**
	 * The time as the site shows it.
	 *
	 * @param int $time The Unix time.
	 */
	private static function time_text( int $time ): string {
		return 0 === $time ? '-' : (string) wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), $time );
	}

	/**
	 * The words of a sitemap scan state.
	 *
	 * @param string $state The state word.
	 */
	private static function sitemap_state_text( string $state ): string {
		return match ( $state ) {
			'complete' => __( 'complete', 'magnero-seo' ),
			'partial', 'scanning' => __( 'partial (a file failed, was cut, was too large or was not reached)', 'magnero-seo' ),
			'failed' => __( 'the index could not be used', 'magnero-seo' ),
			default => __( 'not scanned', 'magnero-seo' ),
		};
	}

	/**
	 * The name of a sitemap endpoint kind.
	 *
	 * @param string $kind The kind.
	 */
	private static function kind_text( string $kind ): string {
		return match ( $kind ) {
			'general' => __( 'General sitemap index', 'magnero-seo' ),
			'news' => __( 'News sitemap index', 'magnero-seo' ),
			'video' => __( 'Video sitemap index', 'magnero-seo' ),
			default => __( 'WordPress core sitemap index', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for the answer of the check of noindex pages against a robots.txt.
	 *
	 * @param string $state   The state word.
	 * @param int    $checked Pages checked.
	 * @param int    $total   Noindex pages of the stored audit.
	 * @param int    $found   Pages in conflict.
	 */
	private static function conflict_text( string $state, int $checked, int $total, int $found ): string {
		return match ( $state ) {
			'conflict' => sprintf( /* translators: 1: pages in conflict, 2: pages checked */ __( 'Warning: %1$s of the %2$s noindex pages checked would be kept away from crawlers by this robots.txt, so a crawler could not read their noindex.', 'magnero-seo' ), number_format_i18n( $found ), number_format_i18n( $checked ) ),
			'none_found' => sprintf( /* translators: 1: pages checked, 2: noindex pages of the stored audit */ __( 'No conflict found among the %1$s example noindex pages of the stored audit (it counted %2$s in all). This says nothing about the others; the live run checks every page.', 'magnero-seo' ), number_format_i18n( $checked ), number_format_i18n( $total ) ),
			default => __( 'Whether a noindex page would be kept away from crawlers is unknown: there is no stored audit with noindex pages to take examples from, or the rules could not be matched completely. This is not the same as "no conflict".', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a refusal of the rules grammar.
	 *
	 * @param string $code The fixed code.
	 */
	private static function issue_text( string $code ): string {
		return match ( $code ) {
			'too_large' => __( 'the text is larger than 64 KiB', 'magnero-seo' ),
			'bad_encoding' => __( 'the text is not valid UTF-8', 'magnero-seo' ),
			'control_character' => __( 'the text has a control character', 'magnero-seo' ),
			'too_many_lines' => __( 'there are too many lines or sitemap lines', 'magnero-seo' ),
			'line_too_long' => __( 'the line is too long', 'magnero-seo' ),
			'markup_character' => __( 'the line has a character of markup', 'magnero-seo' ),
			'reserved_comment' => __( 'the comment imitates the marker of the product', 'magnero-seo' ),
			'no_colon' => __( 'the line is not a directive: an ASCII colon (:) is required between the name and the value; a full-width colon or an invisible character pasted with the text can cause this', 'magnero-seo' ),
			'inline_comment' => __( 'a comment after a directive is not accepted; put it on its own line', 'magnero-seo' ),
			'unsupported_directive' => __( 'the directive is not accepted', 'magnero-seo' ),
			'bad_agent' => __( 'the user agent is not a plain token', 'magnero-seo' ),
			'rule_without_agent' => __( 'a rule before any User-agent line', 'magnero-seo' ),
			'bad_path' => __( 'the path must be empty or start with / or *, ASCII only (percent-encode other bytes), no space', 'magnero-seo' ),
			'bad_number' => __( 'Crawl-delay is a whole number from 1 to 30', 'magnero-seo' ),
			'bad_sitemap' => __( 'the Sitemap address must be an absolute http or https address', 'magnero-seo' ),
			'too_many_sitemaps' => __( 'too many Sitemap lines', 'magnero-seo' ),
			default => $code,
		};
	}

	/**
	 * The sentence for a field that was refused.
	 *
	 * @param string $field The detail word of the answer.
	 */
	private static function invalid_message( string $field ): string {
		return match ( $field ) {
			'confirm' => __( 'Tick the box to confirm.', 'magnero-seo' ),
			'nothing' => __( 'Nothing was chosen.', 'magnero-seo' ),
			'gap' => __( 'The gap between two requests is out of range.', 'magnero-seo' ),
			'home' => __( 'The home label must be plain text (no brackets) of at most 40 characters.', 'magnero-seo' ),
			'separator' => __( 'The separator must be plain text (no brackets) of at most 8 characters.', 'magnero-seo' ),
			'rules' => __( 'The rules text is refused, so nothing was changed.', 'magnero-seo' ),
			'url' => __( 'The address is not an http or https address on the standard port.', 'magnero-seo' ),
			'too_large' => __( 'The text is larger than the bound, so it was refused whole.', 'magnero-seo' ),
			'preview' => __( 'There is no valid preview for that digest (it may have expired).', 'magnero-seo' ),
			'full' => __( 'The list of ignored findings is full.', 'magnero-seo' ),
			'rule' => __( 'That check cannot be ignored.', 'magnero-seo' ),
			default => __( 'The request was refused. Nothing was changed.', 'magnero-seo' ),
		};
	}
}
