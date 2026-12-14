<?php
/**
 * The link checker section of the links and audit screens.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Crawler\Limits;
use MagneroSEO\Domain\Crawler\Reason;
use MagneroSEO\Domain\Crawler\Result;
use MagneroSEO\Infrastructure\WordPress\Crawler\Management;

/**
 * The content of the link checker section. It prints content only; a screen (the links or the audit screen) calls render() where it wants the section, and
 * nothing here sends anything: showing the section reads the stored state and nothing else (no request to any server, no write, nothing scheduled, nothing
 * queued). What a person sees is decided by the management service: the results of sources they may edit, and the whole queue only for an administrator.
 *
 * Every change is a POST to one admin-post action that names its operation (configure, start, scan, process, cancel, resume, ignore, unignore, recheck,
 * redirect, clear), with its own nonce, and is answered by the same management service the tools use; the capability is asked by that service for every
 * operation and, for every result or post a form names, for that one object. A form carries the revision it was built from, and the service refuses a
 * change over another one. No form takes an address to fetch, an option name or any text that reaches a query: the posts to check are a list of numbers,
 * a result is named by its identifier, and the only free text (the target of a redirect rule) goes to the redirect rule validation and is never fetched.
 * A notice carries fixed words and counters, never a value, an address or an answer of another server.
 */
final class CrawlerPanel {

	/**
	 * The admin-post action of every change.
	 */
	public const ACTION = ConnectionsPanel::ACTION . '_linkcheck';

	/**
	 * The prefix of the nonce action of an operation: the prefix and the operation (the three bulk operations on rows share the one "bulk").
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The name of the posted array that holds the fields.
	 */
	public const FIELD = self::ACTION . '_input';

	/**
	 * The operations, each with its own nonce (ignore, unignore and recheck are buttons of one bulk form and share the nonce "bulk").
	 */
	private const OPERATIONS = array( 'configure', 'start', 'scan', 'process', 'cancel', 'resume', 'ignore', 'unignore', 'recheck', 'redirect', 'clear' );

	/**
	 * The operations of the bulk form.
	 */
	private const BULK = array( 'ignore', 'unignore', 'recheck' );

	/**
	 * The query words of the notice after a change, and of the navigation of the result list.
	 */
	private const DONE     = self::ACTION . '_done';
	private const ERROR    = self::ACTION . '_error';
	private const DETAIL   = self::ACTION . '_detail';
	private const COUNTS   = self::ACTION . '_counts';
	private const VIEW     = self::ACTION . '_view';
	private const CATEGORY = self::ACTION . '_category';
	private const PAGE     = self::ACTION . '_page';
	private const NEXT     = self::ACTION . '_next';

	/**
	 * Creates the panel.
	 *
	 * @param Management $management The service that makes every change.
	 * @param string     $slug       The slug of the screen the section is shown on (the "page" argument), the links screen when none is given.
	 */
	public function __construct( private readonly Management $management, private readonly string $slug = AdminNavigation::SLUG_PREFIX . 'links' ) {
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The address of the screen the section lives on.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', $this->slug, admin_url( 'admin.php' ) ) . '#magneroseo-linkcheck';
	}

	/**
	 * The sentence for the answer of a call, for any screen that shows one.
	 *
	 * @param string $code   A code of Result.
	 * @param string $detail Its detail word.
	 */
	public static function message( string $code, string $detail = '' ): string {
		return match ( $code ) {
			Result::FORBIDDEN => __( 'You are not allowed to do that. Nothing was changed.', 'magnero-seo' ),
			Result::DISABLED => __( 'The link checker is switched off. Nothing was queued, scheduled or sent. Switch it on first.', 'magnero-seo' ),
			Result::INVALID => self::invalid_message( $detail ),
			Result::STALE => 'queue_changed' === $detail
				? __( 'The queue was emptied, or the checker was switched or stopped, while the posts were being read, so nothing was added. Try again.', 'magnero-seo' )
				: ( 'source_changed' === $detail ? __( 'The link is no longer in its post, or the post changed since the check, so the result is outdated. Check it again first.', 'magnero-seo' ) : __( 'The data changed after this page was opened, so nothing was changed. Reload the page and try again.', 'magnero-seo' ) ),
			Result::BLOCKED => __( 'A stored value of the link checker was written by a newer version of this plugin, or it is damaged. Nothing is used from it, and it was not changed.', 'magnero-seo' ),
			Result::NOTHING => self::nothing_message( $detail ),
			Result::BUSY => __( 'Another request or run is changing the link checker right now. Try again in a moment.', 'magnero-seo' ),
			Result::UNAVAILABLE => self::unavailable_message( $detail ),
			Result::NOT_FOUND => __( 'That result does not exist. Nothing was changed.', 'magnero-seo' ),
			default => __( 'The request could not be completed. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * The words of a reason of a result, a fixed sentence for every fixed word of Reason; the screen and the notices use no other text.
	 *
	 * @param string $word The fixed word.
	 */
	public static function reason_text( string $word ): string {
		return match ( $word ) {
			Reason::REASON_OK => __( 'The address answered.', 'magnero-seo' ),
			Reason::REASON_REDIRECTED => __( 'The address redirects and the end of the chain answered.', 'magnero-seo' ),
			Reason::REASON_NOT_FOUND => __( 'The page was not found (404).', 'magnero-seo' ),
			Reason::REASON_GONE => __( 'The page is gone (410).', 'magnero-seo' ),
			Reason::REASON_UNAUTHORIZED => __( 'The server asks for a login (401). The page may be fine for a person.', 'magnero-seo' ),
			Reason::REASON_FORBIDDEN => __( 'The server refuses this visitor (403). The page may be fine for a person.', 'magnero-seo' ),
			Reason::REASON_CLIENT_ERROR => __( 'The server refused the request with another 4xx answer. The page may be fine for a person.', 'magnero-seo' ),
			Reason::REASON_RATE_LIMITED => __( 'The server asked to slow down (429). It is tried again later.', 'magnero-seo' ),
			Reason::REASON_SERVER_ERROR => __( 'The server had a problem (5xx). Nothing is claimed about the page.', 'magnero-seo' ),
			Reason::REASON_TIMEOUT => __( 'The server did not answer in time.', 'magnero-seo' ),
			Reason::REASON_CONNECTION_FAILED => __( 'The connection could not be made or broke.', 'magnero-seo' ),
			Reason::REASON_TLS_FAILED => __( 'The certificate or the secure connection could not be verified.', 'magnero-seo' ),
			Reason::REASON_DNS_FAILED => __( 'The name could not be resolved (or its answer could not be judged completely).', 'magnero-seo' ),
			Reason::REASON_TRANSPORT_ERROR => __( 'The request ended without a usable answer.', 'magnero-seo' ),
			Reason::REASON_INVALID_URL => __( 'The address is not a valid web address (or has a character it may not have).', 'magnero-seo' ),
			Reason::REASON_UNSUPPORTED_SCHEME => __( 'Only http and https addresses are checked.', 'magnero-seo' ),
			Reason::REASON_UNSUPPORTED_PORT => __( 'Only the standard ports (80 for http, 443 for https) are used.', 'magnero-seo' ),
			Reason::REASON_UNSUPPORTED_IDN => __( 'The host is not written in plain ASCII; write an internationalised name in its xn-- form to have it checked.', 'magnero-seo' ),
			Reason::REASON_UNSAFE_ADDRESS => __( 'The address points to a private, local or reserved network address (or its DNS answer was not safe), so it is never asked.', 'magnero-seo' ),
			Reason::REASON_LOCAL_ONLY => __( 'The host exists only inside a network (no dot, .local, .internal and the like), so it is never asked.', 'magnero-seo' ),
			Reason::REASON_SENSITIVE_QUERY => __( 'The address has a query word that may carry a secret or a one-time value (a token, a key, a signature, a nonce, a preview), so it is never stored or asked.', 'magnero-seo' ),
			Reason::REASON_UNSAFE_REDIRECT => __( 'A redirect leads somewhere that is not safe or not a web address, so it was not followed.', 'magnero-seo' ),
			Reason::REASON_REDIRECT_LOOP => __( 'The redirects lead back to an address already visited.', 'magnero-seo' ),
			Reason::REASON_TOO_MANY_REDIRECTS => __( 'There are more redirects than the checker follows (five).', 'magnero-seo' ),
			Reason::REASON_REDIRECT_INVALID => __( 'A redirect has no usable Location.', 'magnero-seo' ),
			Reason::REASON_ROBOTS_DISALLOWED => __( 'The robots.txt of the site does not allow this checker to ask for this address, so it was not checked.', 'magnero-seo' ),
			Reason::REASON_ROBOTS_UNREACHABLE => __( 'The robots.txt of the site could not be fetched; it is tried again later, and nothing is asked meanwhile.', 'magnero-seo' ),
			Reason::REASON_ROBOTS_DENIED => __( 'The robots.txt of the site answered 401 or 403; the checker is more careful than the standard and does not ask for this address.', 'magnero-seo' ),
			Reason::REASON_ROBOTS_THROTTLED => __( 'The server of the site asked to slow down when its robots.txt was fetched; it is tried again later.', 'magnero-seo' ),
			Reason::REASON_ROBOTS_TOO_LARGE => __( 'The robots.txt of the site is larger than the checker reads, so it was not used and the address was not asked.', 'magnero-seo' ),
			Reason::REASON_ROBOTS_INCOMPLETE => __( 'The robots.txt of the site could not be read completely, so the address was not asked.', 'magnero-seo' ),
			Reason::REASON_ROBOTS_REDIRECT => __( 'The robots.txt of the site redirects somewhere unsafe, in a loop or through too many hops, so the address was not asked.', 'magnero-seo' ),
			Reason::REASON_UNSUPPORTED_TRANSPORT => __( 'This server cannot make a pinned, verified request (the cURL transport of WordPress is needed), so nothing is asked.', 'magnero-seo' ),
			Reason::REASON_UNSUPPORTED_PROXY => __( 'This site sends requests through a proxy, which cannot be pinned and is not bypassed, so nothing is asked.', 'magnero-seo' ),
			Reason::REASON_PIN_FAILED => __( 'The connection did not go to the address that was judged safe. The checker stopped itself.', 'magnero-seo' ),
			Reason::REASON_EXTERNAL_BLOCKED => __( 'This site blocks requests to other servers (WP_HTTP_BLOCK_EXTERNAL) and this host is not on its list.', 'magnero-seo' ),
			'source_changed' => __( 'the link is no longer in its post', 'magnero-seo' ),
			'not_editable' => __( 'posts you may not edit', 'magnero-seo' ),
			'source_missing' => __( 'the post does not exist', 'magnero-seo' ),
			'not_published' => __( 'not published', 'magnero-seo' ),
			'password_protected' => __( 'password protected', 'magnero-seo' ),
			'unsupported_type' => __( 'a type Magnero SEO does not manage', 'magnero-seo' ),
			'source_too_large' => __( 'content larger than the checker reads (refused whole, not cut)', 'magnero-seo' ),
			'dom_unavailable' => __( 'the HTML reader of PHP is not available', 'magnero-seo' ),
			'no_address' => __( 'no usable address', 'magnero-seo' ),
			'store_blocked' => __( 'a stored value is newer or damaged and was left as it is', 'magnero-seo' ),
			'results_full' => __( 'the history of results is full (every row is ignored or the stored text is at its limit)', 'magnero-seo' ),
			'cancelled' => __( 'cancelled by a person', 'magnero-seo' ),
			'step_budget' => __( 'the step stopped at its limit of content read; continue with the next step', 'magnero-seo' ),
			default => $word,
		};
	}

	/**
	 * The label of a category.
	 *
	 * @param string $category One of Reason::CATEGORIES.
	 */
	public static function category_text( string $category ): string {
		return match ( $category ) {
			Reason::BROKEN => __( 'Broken', 'magnero-seo' ),
			Reason::UNAVAILABLE => __( 'Unavailable', 'magnero-seo' ),
			Reason::RESTRICTED => __( 'Restricted', 'magnero-seo' ),
			Reason::THROTTLED => __( 'Throttled', 'magnero-seo' ),
			Reason::NOT_CHECKED => __( 'Not checked', 'magnero-seo' ),
			Reason::REDIRECT => __( 'Redirects', 'magnero-seo' ),
			Reason::OK => __( 'Fine', 'magnero-seo' ),
			default => $category,
		};
	}

	/**
	 * The numbers of a list of post IDs typed by a person: every run of digits separated by commas, semicolons or white space that is a plain positive
	 * whole number, each once, at most one more than the limit (so that a list that is too long is refused, never cut).
	 *
	 * @param string $text The typed text.
	 * @return list<int>
	 */
	public static function parse_ids( string $text ): array {
		$ids   = array();
		$seen  = array();
		$parts = preg_split( '/[\s,;]+/', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );

		foreach ( false === $parts ? array() : $parts as $part ) {
			if ( 1 !== preg_match( '/\A[1-9][0-9]{0,14}\z/', $part ) ) {
				continue;
			}

			$id = (int) $part;

			if ( ! isset( $seen[ $id ] ) ) {
				$seen[ $id ] = true;
				$ids[]       = $id;
			}

			if ( count( $ids ) > Limits::MANUAL_POSTS ) {
				break;
			}
		}

		return $ids;
	}

	/**
	 * Prints the content of the section.
	 */
	public function render(): void {
		$snapshot = $this->management->snapshot();

		if ( null === $snapshot ) {
			return;
		}

		$site = 'site' === $snapshot['scope'];

		echo '<div class="magneroseo-card" id="magneroseo-linkcheck"><header><h3>' . esc_html__( 'Link checker', 'magnero-seo' );
		Ui::tip( __( 'The link checker asks other servers whether the links in your content still work. It is off until you switch it on, and even then it asks nothing by itself: a check starts only when somebody with permission queues the links of posts, one explicit step at a time. It never checks addresses on private networks, never sends a login, a cookie or a referrer, obeys the robots.txt of the other site and waits between requests to one site. A timeout, a server error or a refusal by robots.txt is never called "broken": only a 404 or a 410 is.', 'magnero-seo' ), __( 'Link checker', 'magnero-seo' ), 'magneroseo-linkcheck-about' );
		echo '</h3>';
		$this->render_badge( $snapshot );
		echo '</header>';

		$this->render_notice();

		if ( in_array( $snapshot['config_state'], array( 'newer', 'invalid' ), true ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div></div>';

			return;
		}

		if ( false === $snapshot['transport']['supported'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( self::reason_text( (string) $snapshot['transport']['reason'] ) ) . '</p></div>';
		}

		if ( $site ) {
			$this->render_switches( $snapshot );
		}

		echo '</div>';

		if ( $site && isset( $snapshot['queue'] ) ) {
			$this->render_state( $snapshot );
		}

		if ( true === $snapshot['enabled'] ) {
			$this->render_start( $site );
		}

		$this->render_results();

		if ( $site && isset( $snapshot['queue'] ) ) {
			$this->render_clear( $snapshot );
		}

		$this->render_limits( $snapshot );
	}

	/**
	 * The form target: checks the operation and its nonce, then makes the one change and goes back to the screen. The capability of every operation (and of
	 * every post or result a form names) is asked by the management service; here only the floor is asked, so that a visitor never reaches the nonce.
	 */
	public function handle(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to use the link checker.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs a link checker action.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Method check precedes nonce verification.
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$operation = $this->posted_operation();

		if ( null === $operation ) {
			wp_die( esc_html__( 'The link you followed has expired.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::nonce_action( $operation ) );

		$input    = $this->posted_fields( $operation );
		$revision = $this->posted_number( 'revision', $operation );
		$confirm  = isset( $input['confirm'] );
		$dry      = isset( $input['dry_run'] );

		$result = match ( $operation ) {
			'configure' => $this->management->configure( isset( $input['enabled'] ), $this->number_of( $input, 'gap' ), $revision ),
			'start' => $this->management->start_posts( self::parse_ids( $this->text_of( $input, 'ids' ) ), $dry ),
			'scan' => $this->management->scan_step( $this->posted_number( 'after', $operation ), $dry ),
			'process' => $this->management->process(),
			'cancel' => $this->management->cancel( $revision ),
			'resume' => $this->management->resume( $revision ),
			'ignore' => $this->management->ignore( $this->posted_ids( $input ), true, $revision ),
			'unignore' => $this->management->ignore( $this->posted_ids( $input ), false, $revision ),
			'recheck' => $this->management->recheck( $this->posted_ids( $input ), $dry ),
			'redirect' => $dry
				? $this->management->redirect_preview( $this->text_of( $input, 'result' ), $this->text_of( $input, 'target' ), $this->number_of( $input, 'status' ) ?? 0 )
				: $this->management->redirect_create( $this->text_of( $input, 'result' ), $this->text_of( $input, 'target' ), $this->number_of( $input, 'status' ) ?? 0, $confirm ),
			default => $this->management->clear( $this->text_of( $input, 'what' ), $confirm, $revision ),
		};

		$this->back( $result, $operation, $dry );
	}

	/**
	 * The badge of the section.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_badge( array $snapshot ): void {
		$class = 'is-neutral';
		$text  = __( 'Off', 'magnero-seo' );

		if ( true === $snapshot['enabled'] ) {
			$halt  = isset( $snapshot['queue'] ) && null !== ( $snapshot['queue']['halt'] ?? null );
			$class = $halt || false === $snapshot['transport']['supported'] ? 'is-warning' : 'is-success';
			$text  = 'is-warning' === $class ? __( 'Needs attention', 'magnero-seo' ) : __( 'On', 'magnero-seo' );
		}

		echo '<span class="magneroseo-badge ' . esc_attr( $class ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * The notice after a change or a refusal, from the fixed words and counters of the query string.
	 */
	private function render_notice(): void {
		$done   = $this->query_word( self::DONE );
		$error  = $this->query_word( self::ERROR );
		$detail = $this->query_word( self::DETAIL );

		if ( '' !== $error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( self::message( $error, $detail ) ) . '</p></div>';

			return;
		}

		$text = match ( $done ) {
			'configure' => 'unchanged' === $detail ? __( 'Nothing changed.', 'magnero-seo' ) : __( 'The link checker settings were saved.', 'magnero-seo' ),
			'start' => 'preview' === $detail ? __( 'Check only: nothing was queued.', 'magnero-seo' ) : __( 'The links of the posts were read and queued for checking.', 'magnero-seo' ),
			'scan' => 'preview' === $detail ? __( 'Check only: nothing was queued.', 'magnero-seo' ) : __( 'One step of the posts of the site was read and queued.', 'magnero-seo' ),
			'process' => __( 'One bounded run was made. The results are in the list below.', 'magnero-seo' ),
			'cancel' => __( 'The link checker was stopped. The waiting links stay queued.', 'magnero-seo' ),
			'resume' => __( 'The stop was lifted.', 'magnero-seo' ),
			'ignore' => __( 'The results are ignored.', 'magnero-seo' ),
			'unignore' => __( 'The results are no longer ignored.', 'magnero-seo' ),
			'recheck' => 'preview' === $detail ? __( 'Check only: nothing was queued.', 'magnero-seo' ) : __( 'The results were queued to be checked again. They wait their turn behind the rate of each site.', 'magnero-seo' ),
			'redirect' => 'preview' === $detail ? __( 'Check only: the rule is valid and nothing was written.', 'magnero-seo' ) : __( 'The redirect rule was created.', 'magnero-seo' ),
			'clear' => __( 'It was emptied.', 'magnero-seo' ),
			default => '',
		};

		if ( '' === $text ) {
			return;
		}

		echo '<div class="notice notice-success"><p>' . esc_html( $text ) . '</p>';

		if ( 'partial' === $detail ) {
			echo '<p>' . esc_html__( 'At least one post was only partly read (more links than the limit, or content the reader had to cut): its results are NOT complete.', 'magnero-seo' ) . '</p>';
		}

		$counts = $this->counts_from_query();

		if ( array() !== $counts ) {
			echo '<p>' . esc_html( self::counts_text( $counts ) ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * The switches of the module.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_switches( array $snapshot ): void {
		echo '<form id="magneroseo-linkcheck-configure-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'configure', (int) $snapshot['revision'] );
		echo '<p><label class="magneroseo-toggle-label" for="magneroseo-linkcheck-enabled"><input type="checkbox" id="magneroseo-linkcheck-enabled" name="' . esc_attr( self::FIELD . '[enabled]' ) . '" value="1"' . checked( true === $snapshot['enabled'], true, false ) . ' /> ' . esc_html__( 'Switch the link checker on', 'magnero-seo' ) . '</label></p>';
		echo '<p><label for="magneroseo-linkcheck-gap">' . esc_html__( 'Seconds between two requests to one site', 'magnero-seo' ) . '</label> <input type="number" min="' . esc_attr( (string) Limits::GAP_MIN ) . '" max="' . esc_attr( (string) Limits::GAP_MAX ) . '" step="1" id="magneroseo-linkcheck-gap" name="' . esc_attr( self::FIELD . '[gap]' ) . '" value="' . esc_attr( (string) $snapshot['gap'] ) . '" class="small-text" /></p>';
		echo '<p>';
		submit_button( __( 'Save', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-linkcheck-configure-submit' ) );
		echo '</p></form>';
	}

	/**
	 * The state of the queue and the buttons that run, stop and resume it (administrators).
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_state( array $snapshot ): void {
		$queue = $snapshot['queue'];

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Queue', 'magnero-seo' ) . '</h3></header>';

		if ( ! in_array( $queue['state'], array( 'absent', 'current' ), true ) ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div>';

			return;
		}

		$totals = $queue['totals'];

		echo '<dl class="magneroseo-facts">';
		echo '<dt>' . esc_html__( 'Waiting', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: links waiting, 2: the most links that can wait */ __( '%1$s of at most %2$s links', 'magnero-seo' ), number_format_i18n( (int) $queue['pending'] ), number_format_i18n( Limits::QUEUE_ITEMS ) ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'So far', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: queued, 2: checked, 3: retried, 4: discarded because the post changed or the right was lost, 5: refused for lack of room */ __( '%1$s queued, %2$s checked, %3$s retried, %4$s discarded (post changed or right lost), %5$s refused (no room)', 'magnero-seo' ), number_format_i18n( (int) ( $totals['queued'] ?? 0 ) ), number_format_i18n( (int) ( $totals['checked'] ?? 0 ) ), number_format_i18n( (int) ( $totals['retried'] ?? 0 ) ), number_format_i18n( (int) ( $totals['discarded'] ?? 0 ) ), number_format_i18n( (int) ( $totals['refused'] ?? 0 ) ) ) ) . '</dd>';

		if ( is_array( $queue['halt'] ) ) {
			echo '<dt>' . esc_html__( 'Stopped', 'magnero-seo' ) . '</dt><dd>' . esc_html( self::reason_text( (string) $queue['halt']['c'] ) . ' (' . self::time_text( (int) $queue['halt']['at'] ) . ')' ) . '</dd>';
		}

		if ( true === $queue['running'] ) {
			echo '<dt>' . esc_html__( 'Running', 'magnero-seo' ) . '</dt><dd>' . esc_html__( 'A run owns the queue right now.', 'magnero-seo' ) . '</dd>';
		}

		if ( is_array( $queue['intake'] ) ) {
			echo '<dt>' . esc_html__( 'Last intake', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: the time, 2: posts or results looked at, 3: links queued, 4: links already waiting, 5: refused for lack of room, 6: posts only partly read */ __( '%1$s: %2$s looked at, %3$s queued, %4$s already waiting, %5$s refused (no room), %6$s partly read', 'magnero-seo' ), self::time_text( (int) $queue['intake']['t'] ), number_format_i18n( (int) $queue['intake']['n'] ), number_format_i18n( (int) $queue['intake']['q'] ), number_format_i18n( (int) $queue['intake']['d'] ), number_format_i18n( (int) $queue['intake']['f'] ), number_format_i18n( (int) $queue['intake']['x'] ) ) ) . '</dd>';
		}

		echo '<dt>' . esc_html__( 'Schedule', 'magnero-seo' ) . '</dt><dd>' . esc_html( null === $snapshot['schedule']['next'] ? __( 'No run is scheduled.', 'magnero-seo' ) : sprintf( /* translators: %s: the time of the next run */ __( 'Next run: %s', 'magnero-seo' ), self::time_text( (int) $snapshot['schedule']['next'] ) ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Robots files kept', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: origins kept, 2: the most origins */ __( '%1$s of at most %2$s sites (the oldest is dropped, and counted, when a new one needs room)', 'magnero-seo' ), number_format_i18n( (int) $snapshot['robots']['origins'] ), number_format_i18n( Limits::ROBOTS_ORIGINS ) ) ) . '</dd></dl>';

		if ( false === $snapshot['schedule']['automatic'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'WP-Cron is switched off on this site (DISABLE_WP_CRON), so scheduled runs happen only when your server calls wp-cron.php. You can run the checker yourself with the button below.', 'magnero-seo' ) . '</p>';
		}

		$revision = (int) $queue['revision'];

		echo '<div class="magneroseo-inline-actions">';

		if ( true === $snapshot['enabled'] ) {
			$this->action_form( 'process', $revision, __( 'Run the checker once now', 'magnero-seo' ), 'button button-primary' );
		}

		if ( is_array( $queue['halt'] ) ) {
			$this->action_form( 'resume', $revision, __( 'Lift the stop', 'magnero-seo' ), 'button' );
		} elseif ( (int) $queue['pending'] > 0 ) {
			$this->action_form( 'cancel', $revision, __( 'Stop the checker', 'magnero-seo' ), 'button' );
		}

		echo '</div></div>';
	}

	/**
	 * The forms that queue links: the links of named posts, and (administrators) a bounded step over the posts of the site.
	 *
	 * @param bool $site Whether the person may do work on the whole site.
	 */
	private function render_start( bool $site ): void {
		$next = $this->query_number( self::NEXT );

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Check links', 'magnero-seo' ) . '</h3></header>';
		echo '<p>' . esc_html( sprintf( /* translators: 1: most posts of one list, 2: most links of one post */ __( 'Name posts by their ID (the number in the address of the edit screen), at most %1$d at a time. Their published, password-free content is read (no request is made yet) and up to %2$d links per post are queued; a post with more links, or with content the reader cannot take whole, is reported as partly read and never shown as complete. You can queue only posts you may edit.', 'magnero-seo' ), Limits::MANUAL_POSTS, Limits::LINKS_PER_POST ) ) . '</p>';
		echo '<form id="magneroseo-linkcheck-start-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'start', 0 );
		echo '<p><label for="magneroseo-linkcheck-start-ids">' . esc_html__( 'Post IDs', 'magnero-seo' ) . '</label><br /><input type="text" class="large-text" id="magneroseo-linkcheck-start-ids" name="' . esc_attr( self::FIELD . '[ids]' ) . '" value="" autocomplete="off" spellcheck="false" placeholder="12, 40, 291" /></p>';
		echo '<p><label for="magneroseo-linkcheck-start-dry"><input type="checkbox" id="magneroseo-linkcheck-start-dry" name="' . esc_attr( self::FIELD . '[dry_run]' ) . '" value="1" /> ' . esc_html__( 'Only check: show what would be queued, change nothing.', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Queue these posts', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => 'magneroseo-linkcheck-start-submit' ) );
		echo '</p></form>';

		if ( $site ) {
			echo '<h4>' . esc_html__( 'Posts of the site', 'magnero-seo' ) . '</h4>';
			echo '<p>' . esc_html( sprintf( /* translators: %d: posts of one step */ __( 'Nothing walks your site by itself. This reads the published posts in steps of %d (in the order of their IDs) and queues their links; continue from where the last step ended.', 'magnero-seo' ), Limits::SCAN_STEP ) ) . '</p>';
			echo '<form id="magneroseo-linkcheck-scan-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'scan', 0 );
			echo '<p><label for="magneroseo-linkcheck-scan-after">' . esc_html__( 'Start after the post ID', 'magnero-seo' ) . '</label> <input type="number" min="0" step="1" id="magneroseo-linkcheck-scan-after" name="after" value="' . esc_attr( (string) $next ) . '" class="small-text" /> ';
			echo '<label for="magneroseo-linkcheck-scan-dry"><input type="checkbox" id="magneroseo-linkcheck-scan-dry" name="' . esc_attr( self::FIELD . '[dry_run]' ) . '" value="1" /> ' . esc_html__( 'Only check', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Queue the next step', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-linkcheck-scan-submit' ) );
			echo '</p></form>';
		}

		echo '</div>';
	}

	/**
	 * The result list: filters, the rows the person may see, the bulk buttons and the pages.
	 */
	private function render_results(): void {
		$view     = $this->query_choice( self::VIEW, Management::VIEWS );
		$category = $this->query_choice( self::CATEGORY, array_merge( array( '' ), Reason::CATEGORIES ) );
		$page     = max( 1, $this->query_number( self::PAGE ) );
		$answer   = $this->management->results_page( $page, $view, $category );

		if ( null === $answer ) {
			return;
		}

		// The numbers of the results, as the original puts its numbers above the list: the same counts the note used to name, one card each.
		Ui::metrics_open();

		foreach ( Reason::CATEGORIES as $name ) {
			Ui::metric( self::category_text( $name ), number_format_i18n( (int) ( $answer['counts'][ $name ] ?? 0 ) ) );
		}

		Ui::metric( __( 'Ignored', 'magnero-seo' ), number_format_i18n( (int) ( $answer['counts']['ignored'] ?? 0 ) ) );
		Ui::metrics_close();

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Results', 'magnero-seo' );
		Ui::tip( __( 'Only the results of links in posts you may edit are shown. "Broken" means the server answered 404 or 410; everything else that is not fine has its own word and is never called broken.', 'magnero-seo' ), __( 'Results', 'magnero-seo' ), 'magneroseo-linkcheck-results-about' );
		echo '</h3></header>';

		$this->render_filters( $answer['view'], $answer['category'] );

		if ( array() === $answer['rows'] ) {
			echo '<p>' . esc_html__( 'There are no results to show.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		// The bulk bar of the original list, above the table: the script shows it while a row is ticked and keeps its buttons off until then; without the script it is always
		// there. The form is the one it always was (the ticked boxes belong to it through their "form" attribute).
		echo '<form id="magneroseo-linkcheck-bulk" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-selectionbar magneroseo-bulk" data-magneroseo-selectionbar="magneroseo-linkcheck-results">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . 'bulk' ) ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $answer['revision'] ) . '" />';
		echo '<button type="submit" name="operation" value="ignore" class="button" data-magneroseo-needs-selection="magneroseo-linkcheck-results">' . esc_html__( 'Ignore the ticked results', 'magnero-seo' ) . '</button> ';
		echo '<button type="submit" name="operation" value="unignore" class="button" data-magneroseo-needs-selection="magneroseo-linkcheck-results">' . esc_html__( 'Stop ignoring', 'magnero-seo' ) . '</button> ';
		echo '<button type="submit" name="operation" value="recheck" class="button" data-magneroseo-needs-selection="magneroseo-linkcheck-results">' . esc_html__( 'Check the ticked results again', 'magnero-seo' ) . '</button> ';
		echo '<label for="magneroseo-linkcheck-bulk-dry"><input type="checkbox" id="magneroseo-linkcheck-bulk-dry" name="' . esc_attr( self::FIELD . '[dry_run]' ) . '" value="1" /> ' . esc_html__( 'Only check (recheck)', 'magnero-seo' ) . '</label> ';
		echo '<span class="magneroseo-result-count" data-magneroseo-selection-status="magneroseo-linkcheck-results" role="status"></span></form>';

		Ui::table_open( __( 'Results of the link check', 'magnero-seo' ), 'magneroseo-linkcheck-results', 'widefat striped magneroseo-table' );
		echo '<thead><tr><th class="check-column" scope="col"><span class="screen-reader-text">' . esc_html__( 'Pick', 'magnero-seo' ) . '</span></th><th scope="col">' . esc_html__( 'Post', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Link', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Result', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Checked', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Details', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $answer['rows'] as $row ) {
			$this->render_row( $row );
		}

		echo '</tbody>';
		Ui::table_close();

		// The dialogs of the rows that can become a redirect rule (the original's "fix" dialog), printed after the table: each one holds its own form and its own field ids.
		foreach ( $answer['rows'] as $row ) {
			if ( true === $row['can_redirect'] ) {
				$this->render_redirect_form( $row );
			}
		}

		$this->render_pages( $answer );
		echo '</div>';
	}

	/**
	 * One result row.
	 *
	 * @param array<string, mixed> $row The row the service gave.
	 */
	private function render_row( array $row ): void {
		$id   = (string) $row['id'];
		$edit = get_edit_post_link( (int) $row['post_id'], 'raw' );
		$post = '' !== (string) $row['source_title'] ? (string) $row['source_title'] : '#' . $row['post_id'];

		echo '<tr><td class="check-column"><input type="checkbox" form="magneroseo-linkcheck-bulk" name="' . esc_attr( self::FIELD . '[ids][]' ) . '" value="' . esc_attr( $id ) . '" aria-label="' . esc_attr__( 'Pick this result', 'magnero-seo' ) . '" /></td>';
		echo '<td>' . ( is_string( $edit ) && '' !== $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $post ) . '</a>' : esc_html( $post ) ) . '</td>';
		echo '<td><code>' . esc_html( (string) $row['url'] . ( '' === (string) $row['fragment'] ? '' : '#' . $row['fragment'] ) ) . '</code>' . ( true === $row['internal'] ? ' <span class="magneroseo-badge is-neutral">' . esc_html__( 'this site', 'magnero-seo' ) . '</span>' : '' ) . ( true === $row['ignored'] ? ' <span class="magneroseo-badge is-neutral">' . esc_html__( 'ignored', 'magnero-seo' ) . '</span>' : '' ) . '</td>';

		$tone = match ( $row['category'] ) {
			Reason::BROKEN => 'is-error',
			Reason::OK, Reason::REDIRECT => 'is-success',
			default => 'is-warning',
		};

		echo '<td><span class="magneroseo-badge ' . esc_attr( $tone ) . '">' . esc_html( self::category_text( (string) $row['category'] ) ) . '</span>' . ( 0 === (int) $row['status'] ? '' : ' ' . esc_html( (string) $row['status'] ) ) . '<br />' . esc_html( self::reason_text( (string) $row['reason'] ) ) . '</td>';
		echo '<td>' . esc_html( self::time_text( (int) $row['checked_at'] ) ) . '</td><td>';

		foreach ( $row['chain'] as $hop ) {
			echo '<div><code>' . esc_html( $hop['status'] . ' ' . $hop['url'] ) . '</code></div>';
		}

		if ( '' !== (string) $row['final_url'] ) {
			echo '<div>' . esc_html__( 'Final address:', 'magnero-seo' ) . ' <code>' . esc_html( (string) $row['final_url'] ) . '</code></div>';
		}

		if ( true === $row['queued'] ) {
			echo '<div>' . esc_html( null === $row['next_at'] ? __( 'Waiting to be checked again.', 'magnero-seo' ) : sprintf( /* translators: 1: the time, 2: failed tries so far */ __( 'Waiting to be checked again, due from %1$s (failed tries: %2$d).', 'magnero-seo' ), self::time_text( (int) $row['next_at'] ), (int) $row['attempts'] ) ) . '</div>';
		}

		if ( (int) $row['redirect_rule'] > 0 ) {
			echo '<div>' . esc_html( sprintf( /* translators: %d: the number of the redirect rule */ __( 'Redirect rule #%d was created from this link.', 'magnero-seo' ), (int) $row['redirect_rule'] ) ) . '</div>';
		}

		if ( true === $row['can_redirect'] ) {
			echo '<div>';
			Ui::layer_link( 'magneroseo-linkcheck-redirect-dialog-' . str_replace( '.', '-', $id ), __( 'Redirect this address', 'magnero-seo' ) );
			echo '</div>';
		}

		echo '</td></tr>';
	}

	/**
	 * The form that makes a redirect rule from a broken link of this site, as the dialog of the original design's "fix" view: a card on the page without the script, a layer with
	 * it, opened from its row. The form wraps the whole dialog (a form cannot be opened in the body of a layer and closed in its foot); there is no refused form to show again (a
	 * refusal is a notice), so the dialog has no marker.
	 *
	 * @param array<string, mixed> $row The row the service gave.
	 */
	private function render_redirect_form( array $row ): void {
		$id  = (string) $row['id'];
		$key = str_replace( '.', '-', $id );

		echo '<form id="' . esc_attr( 'magneroseo-linkcheck-redirect-' . $key ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'redirect', 0 );
		echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[result]' ) . '" value="' . esc_attr( $id ) . '" />';

		Ui::layer_open( 'magneroseo-linkcheck-redirect-dialog-' . $key, __( 'Redirect this address', 'magnero-seo' ) );

		echo '<p><code>' . esc_html( (string) $row['url'] . ( '' === (string) $row['fragment'] ? '' : '#' . $row['fragment'] ) ) . '</code></p>';
		echo '<p><label for="' . esc_attr( 'magneroseo-linkcheck-target-' . $key ) . '">' . esc_html__( 'Redirect to', 'magnero-seo' ) . '</label> <input type="text" id="' . esc_attr( 'magneroseo-linkcheck-target-' . $key ) . '" name="' . esc_attr( self::FIELD . '[target]' ) . '" value="" class="regular-text" autocomplete="off" spellcheck="false" placeholder="/new-page/" /> ';
		echo '<select name="' . esc_attr( self::FIELD . '[status]' ) . '" aria-label="' . esc_attr__( 'Status of the rule', 'magnero-seo' ) . '"><option value="301">301</option><option value="302">302</option><option value="307">307</option><option value="308">308</option><option value="410">410</option></select></p>';
		echo '<p><label for="' . esc_attr( 'magneroseo-linkcheck-dry-' . $key ) . '"><input type="checkbox" id="' . esc_attr( 'magneroseo-linkcheck-dry-' . $key ) . '" name="' . esc_attr( self::FIELD . '[dry_run]' ) . '" value="1" /> ' . esc_html__( 'Only check', 'magnero-seo' ) . '</label> ';
		echo '<label for="' . esc_attr( 'magneroseo-linkcheck-confirm-' . $key ) . '"><input type="checkbox" id="' . esc_attr( 'magneroseo-linkcheck-confirm-' . $key ) . '" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Create the rule', 'magnero-seo' ) . '</label> ';
		echo '</p>';

		Ui::layer_foot();

		echo '<p class="magneroseo-actions"><button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Cancel', 'magnero-seo' ) . '</button><button type="submit" class="button button-primary">' . esc_html__( 'Redirect this address', 'magnero-seo' ) . '</button></p>';

		Ui::layer_close( true );

		echo '</form>';
	}

	/**
	 * The filters of the list, as plain links (navigation only: nothing changes).
	 *
	 * @param string $view     The view that is shown.
	 * @param string $category The category that is shown.
	 */
	private function render_filters( string $view, string $category ): void {
		// The filter pills of the original list: two groups of links (navigation only), the one that is open marked as the current page of its group.
		echo '<div class="magneroseo-toolbar"><div class="magneroseo-toolbar-group"><div class="magneroseo-filters" role="group" aria-label="' . esc_attr__( 'Show', 'magnero-seo' ) . '">';

		foreach ( array(
			'open'    => __( 'Open', 'magnero-seo' ),
			'ignored' => __( 'Ignored', 'magnero-seo' ),
			'all'     => __( 'All', 'magnero-seo' ),
		) as $name => $label ) {
			echo '<a href="' . esc_url( $this->list_url( $name, $category, 1 ) ) . '"' . ( $view === $name ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}

		echo '</div><div class="magneroseo-filters" role="group" aria-label="' . esc_attr__( 'Category', 'magnero-seo' ) . '">';
		echo '<a href="' . esc_url( $this->list_url( $view, '', 1 ) ) . '"' . ( '' === $category ? ' aria-current="true"' : '' ) . '>' . esc_html__( 'Every category', 'magnero-seo' ) . '</a>';

		foreach ( Reason::CATEGORIES as $name ) {
			echo '<a href="' . esc_url( $this->list_url( $view, $name, 1 ) ) . '"' . ( $category === $name ? ' aria-current="true"' : '' ) . '>' . esc_html( self::category_text( $name ) ) . '</a>';
		}

		echo '</div></div></div>';
	}

	/**
	 * The previous and next page links.
	 *
	 * @param array<string, mixed> $answer What the service gave.
	 */
	private function render_pages( array $answer ): void {
		$page  = (int) $answer['page'];
		$pages = (int) $answer['pages'];

		if ( $pages < 2 ) {
			return;
		}

		// The foot of the list: the page and the number of results (the service counts them), and the way to the other pages.
		echo '<div class="magneroseo-table-footer"><p class="magneroseo-result-count">' . esc_html( sprintf( /* translators: 1: the page, 2: the number of pages, 3: the number of results */ __( 'Page %1$d of %2$d (%3$d results)', 'magnero-seo' ), $page, $pages, (int) $answer['total'] ) ) . '</p><nav class="magneroseo-pager" aria-label="' . esc_attr__( 'Pages', 'magnero-seo' ) . '">';

		if ( $page > 1 ) {
			echo '<a class="button button-small" href="' . esc_url( $this->list_url( (string) $answer['view'], (string) $answer['category'], $page - 1 ) ) . '">' . esc_html__( 'Previous', 'magnero-seo' ) . '</a> ';
		}

		if ( $page < $pages ) {
			echo '<a class="button button-small" href="' . esc_url( $this->list_url( (string) $answer['view'], (string) $answer['category'], $page + 1 ) ) . '">' . esc_html__( 'Next', 'magnero-seo' ) . '</a>';
		}

		echo '</nav></div>';
	}

	/**
	 * The address of the list with a view, a category and a page.
	 *
	 * @param string $view     The view.
	 * @param string $category The category.
	 * @param int    $page     The page.
	 */
	private function list_url( string $view, string $category, int $page ): string {
		return add_query_arg(
			array(
				self::VIEW     => $view,
				self::CATEGORY => $category,
				self::PAGE     => $page,
			),
			$this->screen_url()
		);
	}

	/**
	 * The forms that empty the queue, the results or the robots library (administrators).
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_clear( array $snapshot ): void {
		$revisions = array(
			'queue'   => (int) $snapshot['queue']['revision'],
			'results' => (int) $snapshot['results']['revision'],
			'robots'  => (int) $snapshot['robots']['revision'],
		);
		$labels    = array(
			'queue'   => __( 'Empty the queue (the waiting links are not checked).', 'magnero-seo' ),
			'results' => __( 'Empty the results (the whole history, the ignored rows included).', 'magnero-seo' ),
			'robots'  => __( 'Empty the robots library.', 'magnero-seo' ),
		);

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Empty', 'magnero-seo' ) . '</h3></header>';
		echo '<p>' . esc_html__( 'Switching the checker off keeps all of this. Emptying removes it for good.', 'magnero-seo' ) . '</p>';

		foreach ( $labels as $what => $label ) {
			echo '<form id="' . esc_attr( 'magneroseo-linkcheck-clear-' . $what . '-form' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'clear', $revisions[ $what ] );
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[what]' ) . '" value="' . esc_attr( $what ) . '" />';
			echo '<p><label for="' . esc_attr( 'magneroseo-linkcheck-clear-' . $what . '-confirm' ) . '"><input type="checkbox" id="' . esc_attr( 'magneroseo-linkcheck-clear-' . $what . '-confirm' ) . '" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html( $label ) . '</label> ';
			submit_button( __( 'Empty', 'magnero-seo' ), 'secondary magneroseo-button-danger', 'submit', false, array( 'id' => 'magneroseo-linkcheck-clear-' . $what . '-submit' ) );
			echo '</p></form>';
		}

		echo '</div>';
	}

	/**
	 * The limits, as the code enforces them.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_limits( array $snapshot ): void {
		$limits = $snapshot['limits'];

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Limits', 'magnero-seo' ) . '</h3></header><dl class="magneroseo-facts">';
		echo '<dt>' . esc_html__( 'One run', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: requests, 2: seconds */ __( 'at most %1$d requests and %2$d seconds; a request waits at most %3$d seconds, no more than what is left of the run', 'magnero-seo' ), (int) $limits['requests_per_run'], (int) $limits['seconds_per_run'], (int) $limits['request_timeout'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'One site', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: gap in seconds, 2: concurrency */ __( 'one request at a time, at least %1$d seconds apart (the robots.txt of the site and its redirects count as requests; a Crawl-delay of the site, up to %2$d seconds, is honoured as an extension, not as a rule of the standard)', 'magnero-seo' ), (int) $snapshot['gap'], (int) $limits['crawl_delay_max'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Answers', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: robots bytes, 2: status body bytes, 3: header bytes, 4: redirects */ __( 'a robots.txt up to %1$s bytes, a status answer is read up to %2$s bytes and thrown away, headers up to %3$s bytes, at most %4$d redirects', 'magnero-seo' ), number_format_i18n( (int) $limits['robots_bytes'] ), number_format_i18n( (int) $limits['status_body_bytes'] ), number_format_i18n( (int) $limits['header_bytes'] ), (int) $limits['redirect_hops'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Retries', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: retries, 2: first wait in seconds, 3: longest wait in seconds */ __( 'a failure that may pass is tried again up to %1$d times, waiting %2$d seconds first and doubling, never more than %3$d seconds (a Retry-After is honoured within that cap), then recorded as the result (never as broken)', 'magnero-seo' ), (int) $limits['max_retries'], (int) $limits['backoff_base'], (int) $limits['backoff_cap'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Room', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: queue, 2: results, 3: days */ __( 'the queue holds at most %1$s links, the results at most %2$s rows for %3$d days; what does not fit is refused and counted, never dropped silently', 'magnero-seo' ), number_format_i18n( (int) $limits['queue_items'] ), number_format_i18n( (int) $limits['result_rows'] ), (int) $limits['result_days'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Delivery', 'magnero-seo' ) . '</dt><dd>' . esc_html__( 'A request that was in flight when a run is cancelled or its time ends is not undone, and its answer is not recorded: a link may be asked again. It is never claimed to be exactly once.', 'magnero-seo' ) . '</dd>';
		echo '</dl></div>';
	}

	/**
	 * The hidden fields every form carries.
	 *
	 * @param string $operation The operation.
	 * @param int    $revision  The revision the form is made from, 0 for none.
	 */
	private function hidden( string $operation, int $revision ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $operation ) ) . '" />';
		echo '<input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '" />';
	}

	/**
	 * One small POST form with a button.
	 *
	 * @param string $operation The operation.
	 * @param int    $revision  The revision the form is made from.
	 * @param string $label     The button text.
	 * @param string $classes   The classes of the button.
	 */
	private function action_form( string $operation, int $revision, string $label, string $classes ): void {
		echo '<form id="' . esc_attr( 'magneroseo-linkcheck-' . $operation . '-form' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form">';
		$this->hidden( $operation, $revision );
		echo '<button type="submit" id="' . esc_attr( 'magneroseo-linkcheck-' . $operation . '-submit' ) . '" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	/**
	 * Sends the browser back to the screen with a notice and ends the request.
	 *
	 * @param Result $result    The answer.
	 * @param string $operation The operation that was made.
	 * @param bool   $dry       Whether it was a check only.
	 */
	private function back( Result $result, string $operation, bool $dry ): never {
		$args = array();

		if ( $result->ok() ) {
			$args[ self::DONE ] = $operation;

			if ( '' !== $result->detail && 1 === preg_match( '/^[a-z_]{1,30}$/D', $result->detail ) ) {
				$args[ self::DETAIL ] = $result->detail;
			}

			if ( $dry && in_array( $operation, array( 'start', 'scan', 'recheck', 'redirect' ), true ) && 'partial' !== $result->detail ) {
				$args[ self::DETAIL ] = 'preview';
			}

			$counts = self::counts_to_query( $result->data );

			if ( '' !== $counts ) {
				$args[ self::COUNTS ] = $counts;
			}

			if ( 'scan' === $operation && isset( $result->data['next_after'] ) && (int) $result->data['next_after'] > 0 ) {
				$args[ self::NEXT ] = (int) $result->data['next_after'];
			}
		} else {
			$args[ self::ERROR ] = $result->code;

			if ( '' !== $result->detail && 1 === preg_match( '/^[a-z_]{1,30}$/D', $result->detail ) ) {
				$args[ self::DETAIL ] = $result->detail;
			}
		}

		wp_safe_redirect( add_query_arg( $args, $this->screen_url() ) );
		exit;
	}

	/**
	 * The counters of an answer as one short query value: "name.number" pairs joined by commas, names and numbers only.
	 *
	 * @param array<string, int|string> $data The data of the answer.
	 */
	private static function counts_to_query( array $data ): string {
		$pairs = array();

		foreach ( $data as $name => $value ) {
			if ( is_int( $value ) && $value >= 0 && 1 === preg_match( '/^[a-z_]{1,40}$/D', (string) $name ) && 'next_after' !== $name ) {
				$pairs[] = $name . '.' . $value;
			}
		}

		return implode( ',', array_slice( $pairs, 0, 24 ) );
	}

	/**
	 * The counters of the query string, validated word by word.
	 *
	 * @return array<string, int>
	 */
	private function counts_from_query(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a change changes nothing, and the value is read as plain "name.number" pairs.
		$raw = isset( $_GET[ self::COUNTS ] ) && is_string( $_GET[ self::COUNTS ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::COUNTS ] ) ) : '';
		$out = array();

		foreach ( explode( ',', $raw ) as $pair ) {
			if ( 1 === preg_match( '/^([a-z_]{1,40})\.([0-9]{1,10})$/D', $pair, $found ) ) {
				$out[ $found[1] ] = (int) $found[2];
			}
		}

		return array_slice( $out, 0, 24, true );
	}

	/**
	 * The sentence of a list of counters of an intake, a run or a change.
	 *
	 * @param array<string, int> $counts The counters.
	 */
	private static function counts_text( array $counts ): string {
		$parts = array();
		$known = array(
			'looked'               => __( 'looked at', 'magnero-seo' ),
			'read'                 => __( 'read', 'magnero-seo' ),
			'candidates'           => __( 'links found', 'magnero-seo' ),
			'added'                => __( 'queued', 'magnero-seo' ),
			'refreshed'            => __( 'refreshed (the post changed)', 'magnero-seo' ),
			'duplicate'            => __( 'already waiting', 'magnero-seo' ),
			'refused_queue_full'   => __( 'refused (queue full)', 'magnero-seo' ),
			'refused_history_full' => __( 'refused (no room for the result)', 'magnero-seo' ),
			'partial_sources'      => __( 'posts only partly read', 'magnero-seo' ),
			'not_web_links'        => __( 'not web links (mailto, tel, javascript, fragments)', 'magnero-seo' ),
			'pending'              => __( 'waiting now', 'magnero-seo' ),
			'requests'             => __( 'requests made', 'magnero-seo' ),
			'robots'               => __( 'of them for robots.txt files', 'magnero-seo' ),
			'finished'             => __( 'results recorded', 'magnero-seo' ),
			'retried'              => __( 'retried later', 'magnero-seo' ),
			'deferred'             => __( 'set aside', 'magnero-seo' ),
			'discarded'            => __( 'discarded (post changed or right lost)', 'magnero-seo' ),
			'changed'              => __( 'changed', 'magnero-seo' ),
			'not_found'            => __( 'not found', 'magnero-seo' ),
			'refused_forbidden'    => __( 'refused (not yours to edit)', 'magnero-seo' ),
			'cleared'              => __( 'removed', 'magnero-seo' ),
		);

		foreach ( $counts as $name => $count ) {
			if ( isset( $known[ $name ] ) ) {
				$parts[] = $known[ $name ] . ': ' . number_format_i18n( $count );
			} elseif ( str_starts_with( $name, 'refused_' ) ) {
				$parts[] = self::reason_text( substr( $name, 8 ) ) . ': ' . number_format_i18n( $count );
			}
		}

		return implode( '; ', $parts );
	}

	/**
	 * The operation the request names, or null when it names none that exists.
	 */
	private function posted_operation(): ?string {
		// The operation is the one whose nonce the request carries: the posted operation field is not read before a nonce is verified.
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		foreach ( array_diff( self::OPERATIONS, self::BULK ) as $operation ) {
			if ( false !== wp_verify_nonce( $nonce, self::NONCE_PREFIX . $operation ) ) {
				return $operation;
			}
		}

		// The bulk operations share one nonce: the posted operation only picks one of them, after that nonce verified.
		if ( false === wp_verify_nonce( $nonce, self::NONCE_PREFIX . 'bulk' ) ) {
			return null;
		}

		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';

		return in_array( $operation, self::BULK, true ) ? $operation : null;
	}

	/**
	 * The nonce action of an operation: the bulk operations share one.
	 *
	 * @param string $operation The operation.
	 */
	private static function nonce_action( string $operation ): string {
		return self::NONCE_PREFIX . ( in_array( $operation, self::BULK, true ) ? 'bulk' : $operation );
	}

	/**
	 * The posted fields, unslashed; empty unless the nonce of the operation verifies.
	 *
	 * @param string $operation The operation whose nonce handle() accepted.
	 * @return array<array-key, mixed>
	 */
	private function posted_fields( string $operation ): array {
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::nonce_action( $operation ) ) ) {
			return array();
		}

		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_textarea_field' ) : array();

		return is_array( $posted ) ? $posted : array();
	}

	/**
	 * The result identifiers of the bulk form: the ticked ones, as text; anything else is left out (the service parses every identifier strictly).
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @return list<string>
	 */
	private function posted_ids( array $input ): array {
		$out = array();

		foreach ( is_array( $input['ids'] ?? null ) ? $input['ids'] : array() as $id ) {
			if ( is_string( $id ) ) {
				$out[] = $id;
			}
		}

		return $out;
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
		$text = $this->text_of( $input, $key );

		return 1 === preg_match( '/\A[0-9]{1,6}\z/', $text ) ? (int) $text : null;
	}

	/**
	 * One posted whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param string $key       The name of the field.
	 * @param string $operation The operation whose nonce handle() accepted.
	 */
	private function posted_number( string $key, string $operation ): int {
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::nonce_action( $operation ) ) ) {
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
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a change changes nothing, and the value is read as one word of a fixed list.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * A word of the query string that must be one of a fixed list, the first of the list otherwise.
	 *
	 * @param string             $key     The query word.
	 * @param array<int, string> $allowed The words.
	 * @phpstan-param list<string> $allowed
	 */
	private function query_choice( string $key, array $allowed ): string {
		$word = $this->query_word( $key );

		return in_array( $word, $allowed, true ) ? $word : $allowed[0];
	}

	/**
	 * A whole number of the query string, zero when it is missing or not plain digits.
	 *
	 * @param string $key The query word.
	 */
	private function query_number( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the number is a page of a list or the place a bounded walk continues from; it is only put into a field the person must still submit.
		$text = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';

		return 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) ? (int) $text : 0;
	}

	/**
	 * The time as the site shows it.
	 *
	 * @param int $time The Unix time.
	 */
	private static function time_text( int $time ): string {
		return (string) wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), $time );
	}

	/**
	 * The sentence for a field that was refused.
	 *
	 * @param string $field The detail word of the answer.
	 */
	private static function invalid_message( string $field ): string {
		return match ( $field ) {
			'confirm' => __( 'Tick the box to confirm.', 'magnero-seo' ),
			'too_many' => sprintf( /* translators: %d: most posts of one list */ __( 'That is too many posts at once (at most %d). Nothing was queued.', 'magnero-seo' ), Limits::MANUAL_POSTS ),
			'ids' => __( 'Pick at least one result (at most 100). Nothing was changed.', 'magnero-seo' ),
			'nothing' => __( 'Nothing was chosen.', 'magnero-seo' ),
			'gap' => __( 'The gap between two requests is out of range.', 'magnero-seo' ),
			'what' => __( 'Choose what to empty.', 'magnero-seo' ),
			'not_broken' => __( 'Only a link whose address answered 404 or 410 can be redirected.', 'magnero-seo' ),
			'not_internal' => __( 'Only a broken link to an address on this site can be redirected. A broken link to another site is never turned into a local rule.', 'magnero-seo' ),
			'already_redirected' => __( 'A redirect rule was already created from this link.', 'magnero-seo' ),
			'duplicate' => __( 'A rule for this address already exists.', 'magnero-seo' ),
			'self_redirect' => __( 'The target is the address itself: the rule would redirect a visitor back to where they were.', 'magnero-seo' ),
			'invalid_rule', 'invalid_status', 'rule', 'required', 'invalid_type', 'unknown_key' => __( 'The redirect rule was refused (check the target and the status). Nothing was changed.', 'magnero-seo' ),
			default => __( 'The request was refused. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a call that had nothing to do.
	 *
	 * @param string $reason Why: empty, halted, leased, busy, not_due, changed, already_stopped, not_stopped, idle, budget, lost.
	 */
	private static function nothing_message( string $reason ): string {
		return match ( $reason ) {
			'empty' => __( 'Nothing is waiting in the queue.', 'magnero-seo' ),
			'leased', 'busy' => __( 'Another run is working on the queue right now.', 'magnero-seo' ),
			'halted' => __( 'The checker is stopped. Lift the stop first.', 'magnero-seo' ),
			'not_due', 'idle' => __( 'Nothing is due right now: every waiting link is waiting for its time, or for the rate of its site.', 'magnero-seo' ),
			'changed', 'lost' => __( 'The settings changed, or the run lost the queue, so nothing more was done.', 'magnero-seo' ),
			'already_stopped' => __( 'The checker is already stopped.', 'magnero-seo' ),
			'not_stopped' => __( 'The checker is not stopped.', 'magnero-seo' ),
			default => __( 'There was nothing to do.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a call that needs something this site does not have.
	 *
	 * @param string $detail The detail word.
	 */
	private static function unavailable_message( string $detail ): string {
		return match ( $detail ) {
			'redirects_off' => __( 'The redirects module is not running on this site, so a rule would never apply. Switch the redirects on first.', 'magnero-seo' ),
			'schema' => __( 'The redirect tables are not ready, so no rule can be created.', 'magnero-seo' ),
			default => '' === $detail ? __( 'This is not available right now.', 'magnero-seo' ) : self::reason_text( $detail ),
		};
	}
}
