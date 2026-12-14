<?php
/**
 * The IndexNow section of the Connections screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Connections\KeyMaterial;
use MagneroSEO\Domain\IndexNow\History;
use MagneroSEO\Domain\IndexNow\Limits;
use MagneroSEO\Domain\IndexNow\Origin;
use MagneroSEO\Domain\IndexNow\Result;
use MagneroSEO\Infrastructure\WordPress\IndexNow\Management;

/**
 * The content of the IndexNow section. It prints content only; the Connections screen calls render() under the Google part, and nothing here
 * sends anything: showing the section reads the stored state and nothing else (no request to any server, no write).
 *
 * Every change is a POST to one action that names its operation (prefs, generate, rotate, discard, check, enqueue, scan, process, retry,
 * clear_queue, clear_history), with its own nonce and the same capability closure as the Connections screen (administrators only, whatever the role
 * policy delegates). A form carries the revision it was built from, and the service refuses a change over another one. No form takes an address, an
 * option name or any text that reaches a query: the pages to announce are a list of numbers, and everything else is a switch, a number or a
 * confirmation. The key is never put into a page, a field, a notice or a link: the page shows the pattern of its address ("{key}.txt") and says that
 * the file is public while it is served. A notice carries fixed words and counters, never a value, an address or an answer of another server.
 *
 * Layout (the original design). IndexNow is a provider card of the Connections grid (ConnectionsPanel::provider_card()) with two layers that follow it: the dialog "IndexNow" (the switches, the key and the limits) and the drawer
 * "IndexNow queue and history" (the queue, adding pages and the history). Both are cards in the flow of the page without the script. Every form, field name, id and nonce is the one it always was.
 */
final class IndexNowPanel {

	/**
	 * The admin-post action of every change.
	 */
	public const ACTION = ConnectionsPanel::ACTION . '_indexnow';

	/**
	 * The prefix of the nonce action of an operation: the prefix and the operation.
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The name of the posted array that holds the fields.
	 */
	public const FIELD = self::ACTION . '_input';

	/**
	 * The operations, each with its own nonce.
	 */
	private const OPERATIONS = array( 'prefs', 'generate', 'rotate', 'discard', 'check', 'enqueue', 'scan', 'process', 'retry', 'clear_queue', 'clear_history' );

	/**
	 * The query words of the notice after a change: what was done, the refusal (a code of Result), its detail word and the counters.
	 */
	private const DONE   = self::ACTION . '_done';
	private const ERROR  = self::ACTION . '_error';
	private const DETAIL = self::ACTION . '_detail';
	private const COUNTS = self::ACTION . '_counts';

	/**
	 * The query word that names the layer a change was made in, so that the redirect returns to it with its notice there: "settings" (the dialog: switches, key, limits) or "queue" (the drawer: queue, adding pages,
	 * history). A closed list, read as one word; anything else is ignored. Navigation only.
	 */
	private const LAYER = self::ACTION . '_layer';

	/**
	 * The element ids of the two layers.
	 */
	private const LAYER_SETTINGS = 'magneroseo-indexnow';
	private const LAYER_QUEUE    = 'magneroseo-indexnow-queue';

	/**
	 * The layer each operation is made in.
	 */
	private const OPERATION_LAYERS = array(
		'prefs'         => 'settings',
		'generate'      => 'settings',
		'rotate'        => 'settings',
		'discard'       => 'settings',
		'check'         => 'settings',
		'enqueue'       => 'queue',
		'scan'          => 'queue',
		'process'       => 'queue',
		'retry'         => 'queue',
		'clear_queue'   => 'queue',
		'clear_history' => 'queue',
	);

	/**
	 * Rows of the history shown on the screen.
	 */
	private const HISTORY_ROWS = 20;

	/**
	 * Returns whether the current user may use this screen.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * The posted form, unslashed and cleaned as text; filled by handle() once the nonce of the operation is verified.
	 *
	 * @var array<array-key, mixed>
	 */
	private array $post = array();

	/**
	 * Creates the panel.
	 *
	 * @param Management   $management The service that makes every change.
	 * @param Closure|null $can        Returns whether the current user may use the screen; manage_options when none is given.
	 */
	public function __construct( private readonly Management $management, ?Closure $can = null ) {
		$this->can = $can ?? static fn (): bool => current_user_can( 'manage_options' );
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The address of the Connections screen, where the section lives.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'connections', admin_url( 'admin.php' ) ) . '#magneroseo-indexnow';
	}

	/**
	 * The sentence for the answer of a call, for any screen that shows one.
	 *
	 * @param string $code   A code of Result.
	 * @param string $detail Its detail word.
	 */
	public static function message( string $code, string $detail = '' ): string {
		return match ( $code ) {
			Result::FORBIDDEN => __( 'You are not allowed to do that.', 'magnero-seo' ),
			Result::DISABLED => __( 'IndexNow is switched off. Nothing was sent, queued or served. Switch it on in the IndexNow section first.', 'magnero-seo' ),
			Result::INVALID => self::invalid_message( $detail ),
			Result::STALE => 'queue_changed' === $detail
				? __( 'The queue was emptied, or IndexNow was switched or its key replaced, while the pages were being judged, so nothing was added. Try again.', 'magnero-seo' )
				: __( 'The data changed after this page was opened, so nothing was changed. Reload the page and try again.', 'magnero-seo' ),
			Result::BLOCKED => 'key_mismatch' === $detail
				? __( 'The stored key does not match the key the settings refer to (a change did not finish). Nothing is served or sent. Make a new key to repair it.', 'magnero-seo' )
				: __( 'A stored IndexNow value was written by a newer version of this plugin, or it is damaged. Nothing is used from it, and it was not changed.', 'magnero-seo' ),
			Result::LOCKED => self::locked_message( $detail ),
			Result::NO_KEY => __( 'There is no key yet. Make a key first.', 'magnero-seo' ),
			Result::ORIGIN => self::origin_message( $detail ),
			Result::NOTHING => 'changed' === $detail
				? __( 'The settings changed while the run was starting, so nothing was sent.', 'magnero-seo' )
				: self::nothing_message( $detail ),
			Result::BUSY => __( 'Another request is changing IndexNow right now. Try again in a moment.', 'magnero-seo' ),
			Result::UNAVAILABLE => self::word_text( $detail ),
			default => __( 'The request could not be completed. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the provider card of IndexNow and the two layers it opens: the dialog with the switches, the key and the limits, and the drawer with the queue, the pages that can be added and the history. The card says only
	 * what the snapshot of this request says. A change returns to the layer it was made in, with its notice there (the redirect names the layer; the page prints a marker for it).
	 */
	public function render(): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		$snapshot = $this->management->snapshot();

		if ( null === $snapshot ) {
			return;
		}

		$blocked = in_array( $snapshot['config_state'], array( 'newer', 'invalid' ), true );
		$word    = $this->result_layer();
		$target  = 'queue' === $word && ! $blocked ? 'queue' : 'settings';
		$badge   = $this->badge( $snapshot, $blocked );
		$links   = array( array( self::LAYER_SETTINGS, __( 'Configure', 'magnero-seo' ) ) );

		if ( ! $blocked ) {
			$links[] = array( self::LAYER_QUEUE, __( 'Queue and history', 'magnero-seo' ) );
		}

		ConnectionsPanel::provider_card( 'magneroseo-connections-indexnow', 'indexnow', __( 'IndexNow', 'magnero-seo' ), __( 'Tells the search engines that take part which of your public pages are new or changed. A hint, never a promise of indexing.', 'magnero-seo' ), $badge, $links, 'is-neutral' === $badge[0] );

		if ( '' !== $word ) {
			ConnectionsPanel::layer_marker( 'queue' === $target ? self::LAYER_QUEUE : self::LAYER_SETTINGS );
		}

		Ui::layer_open( self::LAYER_SETTINGS, __( 'IndexNow', 'magnero-seo' ) );

		echo '<p>' . esc_html__( 'IndexNow tells the search engines that take part in it (Bing and Yandex, for example; not every search engine does, and Google does not) which of your public pages are new or changed, so they can come back sooner. It is a hint: a "received" answer only means the service took the address. Nothing says a page was crawled, indexed or will rank, and this plugin never claims it.', 'magnero-seo' ) . '</p>';
		echo '<p class="magneroseo-note">' . esc_html__( 'It is off until you switch it on. Switching it on sends nothing by itself and never sends the whole site: pages are queued when a published page changes in a way search engines can see, or when you add them under Queue and history. Only public, indexable pages with their own canonical address are announced (not drafts, private, password protected, noindex or redirected pages).', 'magnero-seo' ) . '</p>';

		$this->render_notice( 'settings', $target );

		if ( $blocked ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div>';

			ConnectionsPanel::layer_finish();

			return;
		}

		$this->render_switches( $snapshot );
		$this->render_key( $snapshot );
		$this->render_limits( $snapshot );

		ConnectionsPanel::layer_finish();

		Ui::layer_open( self::LAYER_QUEUE, __( 'IndexNow queue and history', 'magnero-seo' ), 'drawer' );

		$this->render_notice( 'queue', $target );
		$this->render_queue( $snapshot );
		$this->render_add( $snapshot );
		$this->render_history();

		ConnectionsPanel::layer_finish( 'drawer' );
	}

	/**
	 * The form target: checks the capability, the operation and its nonce, then makes the one change and goes back to the screen.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the connections.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';

		if ( ! in_array( $operation, self::OPERATIONS, true ) ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $operation );

		$this->post = map_deep( wp_unslash( $_POST ), 'sanitize_textarea_field' );

		$input   = $this->posted_fields();
		$revision = $this->posted_number( 'revision' );
		$confirm  = isset( $input['confirm'] );
		$dry      = isset( $input['dry_run'] );

		$result = match ( $operation ) {
			'prefs' => $this->management->configure( isset( $input['enabled'] ), isset( $input['auto'] ), $revision ),
			'generate' => $this->management->generate_key( $revision ),
			'rotate' => $this->management->rotate_key( $revision, $confirm ),
			'discard' => $this->management->discard_key( $revision, $confirm ),
			'check' => $this->management->check_key(),
			'enqueue' => $dry ? $this->management->preview( $this->parse_ids( $this->text_of( $input, 'ids' ) ) ) : $this->management->enqueue( $this->parse_ids( $this->text_of( $input, 'ids' ) ) ),
			'scan' => $this->management->scan( $this->posted_number( 'after' ), $dry ),
			'process' => $this->management->process(),
			'retry' => $this->management->retry( $revision ),
			'clear_queue' => $this->management->clear( 'queue', $confirm, $revision ),
			default => $this->management->clear( 'history', $confirm, $revision ),
		};

		$this->back( $result, $operation, $dry );
	}

	/**
	 * The numbers of a list of page IDs typed by a person: every run of digits separated by commas, semicolons or white space that is a plain
	 * positive whole number, each once, at most one more than the manual bound (so that a list that is too long is refused, never cut).
	 *
	 * @param string $text The typed text.
	 * @return list<int>
	 */
	public static function parse_ids( string $text ): array {
		$ids   = array();
		$seen  = array();
		$split = preg_split( '/[\s,;]+/', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );

		foreach ( false === $split ? array() : $split as $part ) {
			if ( 1 !== preg_match( '/\A[1-9][0-9]{0,14}\z/', $part ) ) {
				continue;
			}

			$id = (int) $part;

			if ( ! isset( $seen[ $id ] ) ) {
				$seen[ $id ] = true;
				$ids[]       = $id;
			}

			if ( count( $ids ) > Limits::MANUAL_IDS ) {
				break;
			}
		}

		return $ids;
	}

	/**
	 * The text of a fixed word of the module (the reason of a refusal, a failure or a halt), for the screen and for the notices.
	 *
	 * @param string $word The fixed word.
	 */
	public static function word_text( string $word ): string {
		return match ( $word ) {
			'received' => __( 'The service received the addresses. That is all it says: nothing is said about crawling or indexing.', 'magnero-seo' ),
			'verification_pending' => __( 'The service received the addresses and will check the key file later. Keep the key file reachable.', 'magnero-seo' ),
			'rate_limited' => __( 'The service asked to slow down (too many requests). It is tried again later, with a growing wait.', 'magnero-seo' ),
			'server_error', 'timeout' => __( 'The service had a problem. It is tried again later, with a growing wait.', 'magnero-seo' ),
			'transport', 'redirect', 'answer_too_large' => __( 'The service could not be reached or did not answer in a usable way. It is tried again later, with a growing wait.', 'magnero-seo' ),
			'invalid_payload' => __( 'The service refused the request as malformed, so this batch was given up. Add the pages again if they still matter.', 'magnero-seo' ),
			'unexpected_status', 'payload_refused' => __( 'The service answered with something this plugin does not treat as a success, so this batch was given up.', 'magnero-seo' ),
			'key_rejected' => __( 'The service says the key is not valid for this site. Sending is stopped until the key file is reachable and correct; check it, or make a new key, then retry.', 'magnero-seo' ),
			'host_rejected' => __( 'The service says the addresses do not belong to this host. Sending is stopped; check the home address in the WordPress settings, then retry.', 'magnero-seo' ),
			'request_blocked' => __( 'The request was refused by the plugin\'s own allowlist. Sending is stopped.', 'magnero-seo' ),
			'key_missing' => __( 'The key file was not found on your site (404). Sending is stopped: the file must be reachable at the address in the IndexNow settings. Check for a caching or security layer that blocks ".txt" files, then retry.', 'magnero-seo' ),
			'key_wrong_body' => __( 'The key file on your site does not contain exactly the key. Sending is stopped. Check what serves that address, then retry.', 'magnero-seo' ),
			'key_redirect' => __( 'The key file address redirects to another address. IndexNow needs the file at exactly that address. Sending is stopped; remove the redirect, then retry.', 'magnero-seo' ),
			'key_request_blocked' => __( 'The check of the key file was refused by the plugin\'s own allowlist. Sending is stopped.', 'magnero-seo' ),
			'key_unreachable' => __( 'The key file on your site could not be reached. It is tried again later, with a growing wait.', 'magnero-seo' ),
			'max_attempts' => __( 'The batch failed too many times and was given up. Add the pages again when the problem is solved.', 'magnero-seo' ),
			'not_eligible' => __( 'None of the pages was still public, indexable and canonical, so nothing was sent.', 'magnero-seo' ),
			'judge_unavailable' => __( 'Page eligibility could not be checked. This check does not discard unsent pages. See the queue status before retrying.', 'magnero-seo' ),
			'reachable' => __( 'The key file is reachable and holds the key.', 'magnero-seo' ),
			default => __( 'Something stopped the sending. Nothing is claimed about the result.', 'magnero-seo' ),
		};
	}

	/**
	 * The text of the word of a page that was not queued.
	 *
	 * @param string $reason The fixed word.
	 */
	public static function reason_text( string $reason ): string {
		return match ( $reason ) {
			'not_found' => __( 'the page does not exist', 'magnero-seo' ),
			'unsupported_type' => __( 'a type Magnero SEO does not manage (attachments, for example)', 'magnero-seo' ),
			'site_private' => __( 'the site asks search engines not to index it', 'magnero-seo' ),
			'not_public' => __( 'not public (a draft, private, scheduled or password protected)', 'magnero-seo' ),
			'noindex' => __( 'marked noindex', 'magnero-seo' ),
			'canonical_elsewhere' => __( 'its canonical address names another page', 'magnero-seo' ),
			'no_canonical' => __( 'it declares no canonical address', 'magnero-seo' ),
			'outside_site' => __( 'its address is outside this site\'s HTTPS address', 'magnero-seo' ),
			'invalid_url' => __( 'its address cannot be sent', 'magnero-seo' ),
			'redirected' => __( 'a redirect rule redirects it', 'magnero-seo' ),
			'unreadable' => __( 'its SEO data could not be read within the safe limit', 'magnero-seo' ),
			'forbidden' => __( 'you may not edit it', 'magnero-seo' ),
			default => $reason,
		};
	}

	/**
	 * The layer the result of this request belongs to, so that its notice is printed in a layer that opens: the fixed word the redirect carries (a closed list: settings or queue), else, for an address that carries a
	 * result but no such word (an older link), the layer of the operation the result names (the dialog when it names none). An unknown word is not read as a layer; without a result it selects nothing. Navigation only.
	 */
	private function result_layer(): string {
		$word = $this->query_word( self::LAYER );

		if ( in_array( $word, array( 'settings', 'queue' ), true ) ) {
			return $word;
		}

		$done = $this->query_word( self::DONE );

		if ( '' === $done && '' === $this->query_word( self::ERROR ) ) {
			return '';
		}

		return self::OPERATION_LAYERS[ $done ] ?? 'settings';
	}

	/**
	 * The state of IndexNow for its card: the class and the words (the same judgement the badge of the section always made; a stored value that cannot be used is "Needs attention").
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 * @param bool                 $blocked  Whether a stored value was written by a newer version of this plugin or is damaged.
	 * @return array{0: string, 1: string}
	 */
	private function badge( array $snapshot, bool $blocked ): array {
		if ( $blocked ) {
			return array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) );
		}

		$halt  = null !== $snapshot['queue']['halt'];
		$class = 'is-neutral';
		$text  = __( 'Off', 'magnero-seo' );

		if ( true === $snapshot['enabled'] ) {
			$class = $halt || 'ready' !== $snapshot['key']['state'] || ! $snapshot['origin']['ok'] ? 'is-warning' : 'is-success';
			$text  = 'is-warning' === $class ? __( 'Needs attention', 'magnero-seo' ) : __( 'On', 'magnero-seo' );
		}

		return array( $class, $text );
	}

	/**
	 * The notice after a change or a refusal, from the fixed words and counters of the query string. It is printed once, in the layer the change was made in.
	 *
	 * @param string $layer  The layer that is asking: settings or queue.
	 * @param string $target The layer the notice belongs to on this request.
	 */
	private function render_notice( string $layer, string $target ): void {
		if ( $layer !== $target ) {
			return;
		}

		$done   = $this->query_word( self::DONE );
		$error  = $this->query_word( self::ERROR );
		$detail = $this->query_word( self::DETAIL );

		if ( '' !== $error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( $error, $detail ) ) . '</p></div>';

			return;
		}

		$text = match ( $done ) {
			'prefs' => 'unchanged' === $detail ? __( 'Nothing changed.', 'magnero-seo' ) : __( 'The IndexNow settings were saved.', 'magnero-seo' ),
			'generate' => __( 'The key was made. The key file is served while IndexNow is on.', 'magnero-seo' ),
			'rotate' => __( 'The key was replaced. The old key file address no longer works, and what was in flight under the old key is stale.', 'magnero-seo' ),
			'discard' => __( 'The unreadable key was removed and IndexNow was switched off. Make a new key to start again.', 'magnero-seo' ),
			'check' => __( 'The key file is reachable and holds the key.', 'magnero-seo' ),
			'enqueue' => 'preview' === $detail ? __( 'Check only: nothing was queued.', 'magnero-seo' ) : __( 'The pages were judged and the ones that may be announced were queued.', 'magnero-seo' ),
			'scan' => 'preview' === $detail ? __( 'Check only: nothing was queued.', 'magnero-seo' ) : __( 'One step of the public pages was judged and queued.', 'magnero-seo' ),
			'process' => __( 'One batch was processed. The result is in the history below.', 'magnero-seo' ),
			'retry' => __( 'The stop and the wait were lifted. The next run will try the queue again.', 'magnero-seo' ),
			'clear_queue' => __( 'The queue was emptied.', 'magnero-seo' ),
			'clear_history' => __( 'The history was cleared.', 'magnero-seo' ),
			default => '',
		};

		if ( '' === $text ) {
			return;
		}

		$counts = $this->counts_from_query();

		echo '<div class="notice notice-success inline"><p>' . esc_html( $text ) . '</p>';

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
		echo '<form id="magneroseo-indexnow-prefs-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'prefs', (int) $snapshot['revision'] );
		echo '<p><label class="magneroseo-toggle-label" for="magneroseo-indexnow-prefs-enabled"><input type="checkbox" id="magneroseo-indexnow-prefs-enabled" name="' . esc_attr( self::FIELD . '[enabled]' ) . '" value="1"' . checked( true === $snapshot['enabled'], true, false ) . ' /> ' . esc_html__( 'Switch IndexNow on (needs a key and an https:// home address)', 'magnero-seo' ) . '</label></p>';
		echo '<p><label class="magneroseo-toggle-label" for="magneroseo-indexnow-prefs-auto"><input type="checkbox" id="magneroseo-indexnow-prefs-auto" name="' . esc_attr( self::FIELD . '[auto]' ) . '" value="1"' . checked( true === $snapshot['auto'], true, false ) . ' /> ' . esc_html__( 'Queue a published page by itself when it changes in a way search engines can see (title, text, excerpt, address, password or its SEO fields). The pages you add by hand work whatever this says.', 'magnero-seo' ) . '</label></p>';
		echo '<p>';
		submit_button( __( 'Save', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-indexnow-prefs-submit' ) );
		echo '</p></form>';

		if ( ! $snapshot['origin']['ok'] ) {
			echo '<p class="magneroseo-note">' . esc_html( self::origin_message( (string) $snapshot['origin']['problem'] ) ) . '</p>';
		}
	}

	/**
	 * The key: its state, how it is stored and the actions on it.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_key( array $snapshot ): void {
		$key   = $snapshot['key'];
		$state = (string) $key['state'];
		$badge = match ( $state ) {
			'ready' => array( 'is-success', __( 'Ready', 'magnero-seo' ) ),
			'none' => array( 'is-neutral', __( 'No key yet', 'magnero-seo' ) ),
			default => array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) ),
		};

		echo '<section class="magneroseo-layer-section" id="magneroseo-indexnow-key"><h4>' . esc_html__( 'IndexNow key', 'magnero-seo' ) . ' <span class="magneroseo-badge ' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span>';
		Ui::tip( __( 'IndexNow proves that you control your site by fetching a small text file whose name and content are the key. While IndexNow is on, this plugin serves that file itself (no file is written to your server). The file is public by design: anybody who asks for its exact address gets it. The copy kept in the database is encrypted, and the key is never shown on this screen, in notices, tools or the history.', 'magnero-seo' ), __( 'IndexNow key', 'magnero-seo' ), 'magneroseo-indexnow-key-about' );
		echo '</h4>';

		$source = match ( $key['source'] ) {
			KeyMaterial::ENVIRONMENT => __( 'The encryption key comes from MAGNERO_SEO_SECRET_KEY.', 'magnero-seo' ),
			KeyMaterial::WP_CONFIG => __( 'The encryption key is derived from the six salts in wp-config.php.', 'magnero-seo' ),
			default => 'short' === $key['problem']
				? __( 'MAGNERO_SEO_SECRET_KEY is set but shorter than 32 characters, so it is not used.', 'magnero-seo' )
				: __( 'No encryption key is available. Define MAGNERO_SEO_SECRET_KEY (at least 32 characters) or set all six unique salts in wp-config.php.', 'magnero-seo' ),
		};

		echo '<dl class="magneroseo-facts"><dt>' . esc_html__( 'File address', 'magnero-seo' ) . '</dt><dd>' . ( '' === $snapshot['origin']['pattern'] ? esc_html__( 'Not available', 'magnero-seo' ) : '<code>' . esc_html( (string) $snapshot['origin']['pattern'] ) . '</code>' ) . '</dd>';
		echo '<dt>' . esc_html__( 'Storage', 'magnero-seo' ) . '</dt><dd>' . esc_html( $source ) . '</dd>';

		if ( (int) $key['generated_at'] > 0 ) {
			echo '<dt>' . esc_html__( 'Made', 'magnero-seo' ) . '</dt><dd>' . esc_html( self::time_text( (int) $key['generated_at'] ) ) . '</dd>';
		}

		echo '</dl>';

		if ( 'locked' === $state ) {
			echo '<p class="magneroseo-note">' . esc_html( self::locked_message( (string) $key['vault'] ) ) . '</p>';
		} elseif ( 'mismatch' === $state ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( Result::BLOCKED, 'key_mismatch' ) ) . '</p>';
		}

		$revision = (int) $snapshot['revision'];

		if ( 'none' === $state || ( 'mismatch' === $state && 'empty' === $key['vault'] ) ) {
			$this->action_form( 'generate', $revision, __( 'Make a key', 'magnero-seo' ), 'button button-primary' );
		}

		if ( 'ready' === $state && true === $snapshot['enabled'] ) {
			echo '<div class="magneroseo-inline-actions">';
			$this->action_form( 'check', $revision, __( 'Check that the key file is reachable', 'magnero-seo' ), 'button' );
			echo '</div>';
		}

		if ( 'ready' === $state || ( 'mismatch' === $state && 'open' === $key['vault'] ) ) {
			echo '<form id="magneroseo-indexnow-rotate-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'rotate', $revision );
			echo '<p><label for="magneroseo-indexnow-rotate-confirm"><input type="checkbox" id="magneroseo-indexnow-rotate-confirm" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Replace the key: the old key file address stops working at once and what is being sent under the old key is dropped from the run (the pages stay queued).', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Replace the key', 'magnero-seo' ), 'secondary magneroseo-button-danger', 'submit', false, array( 'id' => 'magneroseo-indexnow-rotate-submit' ) );
			echo '</p></form>';
		}

		if ( 'locked' === $state && in_array( $key['vault'], array( 'key_changed', 'corrupt' ), true ) ) {
			echo '<form id="magneroseo-indexnow-discard-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'discard', $revision );
			echo '<p><label for="magneroseo-indexnow-discard-confirm"><input type="checkbox" id="magneroseo-indexnow-discard-confirm" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'The encryption key is lost for good: delete the stored key and switch IndexNow off.', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Delete the unreadable key', 'magnero-seo' ), 'secondary magneroseo-button-danger', 'submit', false, array( 'id' => 'magneroseo-indexnow-discard-submit' ) );
			echo '</p></form>';
		}

		echo '</section>';
	}

	/**
	 * The queue: what waits, what stops it, and the actions on it.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_queue( array $snapshot ): void {
		$queue = $snapshot['queue'];

		echo '<section class="magneroseo-layer-section" id="magneroseo-indexnow-queue-state"><h4>' . esc_html__( 'Queue', 'magnero-seo' ) . '</h4>';

		if ( ! in_array( $queue['state'], array( 'absent', 'current' ), true ) ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( Result::BLOCKED ) ) . '</p></section>';

			return;
		}

		echo '<dl class="magneroseo-facts">';
		echo '<dt>' . esc_html__( 'Waiting', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: pages waiting, 2: the most pages that can wait */ __( '%1$s of at most %2$s pages', 'magnero-seo' ), number_format_i18n( (int) $queue['pending'] ), number_format_i18n( Limits::MAX_PENDING ) ) ) . '</dd>';

		if ( true === $queue['full'] ) {
			echo '<dt>' . esc_html__( 'Full', 'magnero-seo' ) . '</dt><dd>' . esc_html__( 'The queue is full: new pages are refused (and counted) until some are sent. Nothing waiting is ever dropped to make room.', 'magnero-seo' ) . '</dd>';
		}

		echo '<dt>' . esc_html__( 'Sent so far', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: received, 2: received with key check pending, 3: failed, 4: left out, 5: refused as the queue was full */ __( '%1$s received, %2$s received with the key check pending, %3$s given up, %4$s left out (no longer eligible), %5$s refused (queue full)', 'magnero-seo' ), number_format_i18n( (int) ( $queue['totals']['received'] ?? 0 ) ), number_format_i18n( (int) ( $queue['totals']['verifying'] ?? 0 ) ), number_format_i18n( (int) ( $queue['totals']['failed'] ?? 0 ) ), number_format_i18n( (int) ( $queue['totals']['skipped'] ?? 0 ) ), number_format_i18n( (int) ( $queue['totals']['refused'] ?? 0 ) ) ) ) . '</dd>';

		if ( null !== $queue['halt'] ) {
			echo '<dt>' . esc_html__( 'Stopped', 'magnero-seo' ) . '</dt><dd>' . esc_html( self::word_text( (string) $queue['halt']['word'] ) . ' (' . self::time_text( (int) $queue['halt']['at'] ) . ')' ) . '</dd>';
		}

		if ( null !== $queue['retry'] ) {
			echo '<dt>' . esc_html__( 'Next try', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: the time, 2: failed tries, 3: most tries */ __( '%1$s (failed tries: %2$d of %3$d)', 'magnero-seo' ), self::time_text( (int) $queue['retry']['next_at'] ), (int) $queue['retry']['attempts'], Limits::MAX_ATTEMPTS ) . ' ' . self::word_text( (string) $queue['retry']['word'] ) ) . '</dd>';
		}

		echo '<dt>' . esc_html__( 'Schedule', 'magnero-seo' ) . '</dt><dd>' . esc_html( null === $snapshot['schedule']['next'] ? __( 'No run is scheduled.', 'magnero-seo' ) : sprintf( /* translators: %s: the time of the next run */ __( 'Next run: %s', 'magnero-seo' ), self::time_text( (int) $snapshot['schedule']['next'] ) ) ) . '</dd></dl>';

		if ( false === $snapshot['schedule']['automatic'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'WP-Cron is switched off on this site (DISABLE_WP_CRON), so scheduled runs happen only when your server calls wp-cron.php. You can send a batch yourself with the button below.', 'magnero-seo' ) . '</p>';
		}

		$revision = (int) $queue['revision'];

		echo '<div class="magneroseo-inline-actions">';

		if ( true === $snapshot['enabled'] ) {
			$this->action_form( 'process', $revision, __( 'Send one batch now', 'magnero-seo' ), 'button button-primary' );
			$this->action_form( 'retry', $revision, __( 'Lift the stop and retry', 'magnero-seo' ), 'button' );
		}

		echo '</div>';

		if ( (int) $queue['pending'] > 0 ) {
			echo '<form id="magneroseo-indexnow-clear-queue-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'clear_queue', $revision );
			echo '<p><label for="magneroseo-indexnow-clear-queue-confirm"><input type="checkbox" id="magneroseo-indexnow-clear-queue-confirm" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Empty the queue (the pages are not sent).', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Empty the queue', 'magnero-seo' ), 'secondary magneroseo-button-danger', 'submit', false, array( 'id' => 'magneroseo-indexnow-clear-queue-submit' ) );
			echo '</p></form>';
		}

		echo '</section>';
	}

	/**
	 * The forms that add pages: by ID, and a bounded walk over the public pages.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_add( array $snapshot ): void {
		if ( true !== $snapshot['enabled'] ) {
			return;
		}

		$next = $this->query_number( self::ACTION . '_next' );

		echo '<section class="magneroseo-layer-section" id="magneroseo-indexnow-add"><h4>' . esc_html__( 'Add pages', 'magnero-seo' ) . '</h4>';
		echo '<p>' . esc_html( sprintf( /* translators: %d: most pages of one list */ __( 'Name pages by their ID (the number in the address of the edit screen), at most %d at a time. Each page is judged again by the same rules as the head and the sitemap before it is queued, and again when it is sent. You can edit only the pages you may edit.', 'magnero-seo' ), Limits::MANUAL_IDS ) ) . '</p>';
		echo '<form id="magneroseo-indexnow-enqueue-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'enqueue', 0 );
		echo '<p><label for="magneroseo-indexnow-enqueue-ids">' . esc_html__( 'Page IDs', 'magnero-seo' ) . '</label><br /><input type="text" class="large-text" id="magneroseo-indexnow-enqueue-ids" name="' . esc_attr( self::FIELD . '[ids]' ) . '" value="" autocomplete="off" spellcheck="false" placeholder="12, 40, 291" /></p>';
		echo '<p><label for="magneroseo-indexnow-enqueue-dry"><input type="checkbox" id="magneroseo-indexnow-enqueue-dry" name="' . esc_attr( self::FIELD . '[dry_run]' ) . '" value="1" /> ' . esc_html__( 'Only check: show what would be queued, change nothing.', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Add these pages', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => 'magneroseo-indexnow-enqueue-submit' ) );
		echo '</p></form>';

		echo '<h5>' . esc_html__( 'Existing public pages', 'magnero-seo' ) . '</h5>';
		echo '<p>' . esc_html( sprintf( /* translators: %d: pages of one step */ __( 'Nothing walks your site by itself. This adds the existing public pages in steps of %d (in the order of their IDs). Use it once after switching IndexNow on, if you want the existing pages announced; then continue from where the last step ended.', 'magnero-seo' ), Limits::SCAN_STEP ) ) . '</p>';
		echo '<form id="magneroseo-indexnow-scan-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'scan', 0 );
		echo '<p><label for="magneroseo-indexnow-scan-after">' . esc_html__( 'Start after the page ID', 'magnero-seo' ) . '</label> <input type="number" min="0" step="1" id="magneroseo-indexnow-scan-after" name="after" value="' . esc_attr( (string) $next ) . '" class="small-text" /> ';
		echo '<label for="magneroseo-indexnow-scan-dry"><input type="checkbox" id="magneroseo-indexnow-scan-dry" name="' . esc_attr( self::FIELD . '[dry_run]' ) . '" value="1" /> ' . esc_html__( 'Only check', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Add the next step', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-indexnow-scan-submit' ) );
		echo '</p></form></section>';
	}

	/**
	 * The latest rows of the history and the way to clear it.
	 */
	private function render_history(): void {
		$page = $this->management->history_page( 1 );

		if ( null === $page ) {
			return;
		}

		echo '<section class="magneroseo-layer-section" id="magneroseo-indexnow-history"><h4>' . esc_html__( 'History', 'magnero-seo' ) . '</h4>';
		echo '<p>' . esc_html( sprintf( /* translators: 1: most rows, 2: most days */ __( 'The last %1$d sends within %2$d days. A row holds counts and fixed words only: no key, no address and no answer of the service.', 'magnero-seo' ), Limits::HISTORY_ROWS, Limits::HISTORY_DAYS ) ) . '</p>';

		if ( false === $page['readable'] ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( Result::BLOCKED ) ) . '</p></section>';

			return;
		}

		if ( array() === $page['rows'] ) {
			echo '<p>' . esc_html__( 'Nothing was sent yet.', 'magnero-seo' ) . '</p></section>';

			return;
		}

		Ui::table_open( __( 'Recent submissions', 'magnero-seo' ) );
		echo '<thead><tr><th scope="col">' . esc_html__( 'When', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Result', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'HTTP', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Addresses', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Try', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Started by', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'What it means', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( array_slice( $page['rows'], 0, self::HISTORY_ROWS ) as $row ) {
			echo '<tr><td>' . esc_html( self::time_text( $row['t'] ) ) . '</td><td>' . esc_html( self::kind_text( $row['k'] ) ) . '</td><td>' . esc_html( 0 === $row['s'] ? '-' : (string) $row['s'] ) . '</td><td>' . esc_html( number_format_i18n( $row['n'] ) ) . '</td><td>' . esc_html( 0 === $row['a'] ? '-' : (string) $row['a'] ) . '</td><td>' . esc_html( History::MANUAL === $row['o'] ? __( 'a person', 'magnero-seo' ) : __( 'the schedule', 'magnero-seo' ) ) . '</td><td>' . esc_html( '' === $row['c'] ? '' : self::word_text( $row['c'] ) ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();

		echo '<form id="magneroseo-indexnow-clear-history-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'clear_history', (int) $page['revision'] );
		echo '<p><label for="magneroseo-indexnow-clear-history-confirm"><input type="checkbox" id="magneroseo-indexnow-clear-history-confirm" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Clear the history.', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Clear the history', 'magnero-seo' ), 'secondary magneroseo-button-danger', 'submit', false, array( 'id' => 'magneroseo-indexnow-clear-history-submit' ) );
		echo '</p></form></section>';
	}

	/**
	 * The limits, as the code enforces them.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_limits( array $snapshot ): void {
		$limits = $snapshot['limits'];

		echo '<section class="magneroseo-layer-section" id="magneroseo-indexnow-limits"><h4>' . esc_html__( 'Limits', 'magnero-seo' ) . '</h4><dl class="magneroseo-facts">';
		echo '<dt>' . esc_html__( 'One POST', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: most addresses, 2: most bytes */ __( 'at most %1$s addresses and %2$s bytes (a longer list is split into several POSTs)', 'magnero-seo' ), number_format_i18n( (int) $limits['max_urls_per_post'] ), number_format_i18n( (int) $limits['max_payload_bytes'] ) ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'One run', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: pages, 2: seconds */ __( 'at most %1$s pages, then %2$d seconds before the next run', 'magnero-seo' ), number_format_i18n( (int) $limits['urls_per_run'] ), (int) $limits['run_delay_seconds'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Retries', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: tries, 2: first wait in seconds, 3: longest wait in seconds */ __( 'A failed submission is retried with a growing wait (%2$d seconds, doubling, at most %3$d seconds; a service Retry-After is capped) and given up after %1$d failed tries. A local eligibility check that keeps failing pauses sending and retains unsent pages. These retry timings are the plugin\'s own policy.', 'magnero-seo' ), (int) $limits['max_attempts'], (int) $limits['backoff_base'], (int) $limits['backoff_cap'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Delivery', 'magnero-seo' ) . '</dt><dd>' . esc_html__( 'A batch is notified at least once: if a run stops between sending and recording, the next run may send the same pages again. It is never claimed to be exactly once.', 'magnero-seo' ) . '</dd>';
		echo '</dl></section>';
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
		echo '<form id="' . esc_attr( 'magneroseo-indexnow-' . str_replace( '_', '-', $operation ) . '-form' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form" data-magneroseo-nodirty>';
		$this->hidden( $operation, $revision );
		echo '<button type="submit" id="' . esc_attr( 'magneroseo-indexnow-' . str_replace( '_', '-', $operation ) . '-submit' ) . '" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form> ';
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

			if ( $dry && in_array( $operation, array( 'enqueue', 'scan' ), true ) ) {
				$args[ self::DETAIL ] = 'preview';
			}

			$counts = self::counts_to_query( $result->data );

			if ( '' !== $counts ) {
				$args[ self::COUNTS ] = $counts;
			}

			if ( 'scan' === $operation && isset( $result->data['next_after'] ) && (int) $result->data['next_after'] > 0 ) {
				$args[ self::ACTION . '_next' ] = (int) $result->data['next_after'];
			}
		} else {
			$args[ self::ERROR ] = $result->code;

			if ( '' !== $result->detail && 1 === preg_match( '/^[a-z_]{1,30}$/D', $result->detail ) ) {
				$args[ self::DETAIL ] = $result->detail;
			}
		}

		// The person returns to the layer the operation was made in, with its notice there: the redirect names it (a closed list) and ends with its id. screen_url() itself is the address of the dialog.
		$layer = self::OPERATION_LAYERS[ $operation ] ?? 'settings';

		$args[ self::LAYER ] = $layer;

		wp_safe_redirect( add_query_arg( $args, add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'connections', admin_url( 'admin.php' ) ) ) . '#' . ( 'queue' === $layer ? self::LAYER_QUEUE : self::LAYER_SETTINGS ) );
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
	 * The sentence of a list of counters of an enqueue, a check or a run.
	 *
	 * @param array<string, int> $counts The counters.
	 */
	private static function counts_text( array $counts ): string {
		$parts = array();
		$known = array(
			'judged'        => __( 'judged', 'magnero-seo' ),
			'eligible'      => __( 'may be announced', 'magnero-seo' ),
			'added'         => __( 'queued', 'magnero-seo' ),
			'duplicate'     => __( 'already waiting', 'magnero-seo' ),
			'over_capacity' => __( 'refused (queue full)', 'magnero-seo' ),
			'not_eligible'  => __( 'not announced', 'magnero-seo' ),
			'pending'       => __( 'waiting now', 'magnero-seo' ),
			'looked'        => __( 'looked at', 'magnero-seo' ),
			'received'      => __( 'received', 'magnero-seo' ),
			'verifying'     => __( 'received, key check pending', 'magnero-seo' ),
			'failed'        => __( 'given up', 'magnero-seo' ),
			'skipped'       => __( 'left out', 'magnero-seo' ),
			'cleared'       => __( 'removed', 'magnero-seo' ),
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
	 * The posted fields, as handle() cleaned them after the nonce check.
	 *
	 * @return array<array-key, mixed>
	 */
	private function posted_fields(): array {
		$posted = $this->post[ self::FIELD ] ?? array();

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
	 * One posted whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param string $key The name of the field.
	 */
	private function posted_number( string $key ): int {
		$text = is_string( $this->post[ $key ] ?? null ) ? $this->post[ $key ] : '';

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
	 * A whole number of the query string, zero when it is missing or not plain digits.
	 *
	 * @param string $key The query word.
	 */
	private function query_number( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the number is the place a bounded walk continues from, and it is only put into a field the person must still submit.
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
	 * The word for what a send came to.
	 *
	 * @param string $kind A kind of History.
	 */
	private static function kind_text( string $kind ): string {
		return match ( $kind ) {
			History::RECEIVED => __( 'Received', 'magnero-seo' ),
			History::VERIFYING => __( 'Received (key check pending)', 'magnero-seo' ),
			History::RETRY => __( 'Failed, will retry', 'magnero-seo' ),
			History::FAILED => __( 'Given up', 'magnero-seo' ),
			History::BLOCKED => __( 'Stopped', 'magnero-seo' ),
			History::SKIPPED => __( 'Nothing to send', 'magnero-seo' ),
			default => $kind,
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
			'too_many' => sprintf( /* translators: %d: most pages of one list */ __( 'That is too many pages at once (at most %d). Nothing was queued.', 'magnero-seo' ), Limits::MANUAL_IDS ),
			'key_exists' => __( 'A key exists already. Use "Replace the key" to make a new one.', 'magnero-seo' ),
			'opens' => __( 'The stored key opens, so there is nothing to delete.', 'magnero-seo' ),
			'not_locked' => __( 'The key store is not locked in a way that can be discarded (a newer version\'s data, or a missing encryption key, is never deleted).', 'magnero-seo' ),
			'nothing' => __( 'Nothing was chosen.', 'magnero-seo' ),
			'what' => __( 'Choose what to empty.', 'magnero-seo' ),
			default => __( 'The request was refused. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a key store that cannot be opened.
	 *
	 * @param string $state The state word of the store.
	 */
	private static function locked_message( string $state ): string {
		return match ( $state ) {
			'no_key' => __( 'The key store is locked: no encryption key is available, so nothing can be read or saved. Define MAGNERO_SEO_SECRET_KEY or the six salts in wp-config.php.', 'magnero-seo' ),
			'key_changed' => __( 'The stored key was encrypted with a different server key (the salts or MAGNERO_SEO_SECRET_KEY changed) or for another site address. Put the previous key or address back to unlock it. Nothing was changed or deleted. The key file is not served meanwhile.', 'magnero-seo' ),
			'corrupt' => __( 'The stored key is damaged and cannot be opened. It was left as it is, and the key file is not served.', 'magnero-seo' ),
			'newer' => __( 'The stored key was written by a newer version of this plugin. It was left as it is.', 'magnero-seo' ),
			'no_cipher' => __( 'This PHP has no libsodium, so the key cannot be stored.', 'magnero-seo' ),
			default => __( 'The key store cannot be used right now. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a home address that cannot be used.
	 *
	 * @param string $problem The problem word of Origin.
	 */
	private static function origin_message( string $problem ): string {
		return match ( $problem ) {
			Origin::NOT_HTTPS => __( 'The home address is not https://. IndexNow here works only for a site served over HTTPS; change the home address in Settings, General first.', 'magnero-seo' ),
			Origin::USERINFO => __( 'The home address holds a user name or password, which is never used.', 'magnero-seo' ),
			Origin::PORT => __( 'The home address has a port other than 443, which IndexNow here does not support.', 'magnero-seo' ),
			Origin::HOST => __( 'The home address host is not a plain public domain name (an IP address, a name without a dot or a non-ASCII name; write an internationalised name in its xn-- form).', 'magnero-seo' ),
			default => __( 'The home address cannot be used for IndexNow.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a run that had nothing to do.
	 *
	 * @param string $reason Why: empty, leased, not_due, halted or busy.
	 */
	private static function nothing_message( string $reason ): string {
		return match ( $reason ) {
			'empty' => __( 'Nothing is waiting in the queue.', 'magnero-seo' ),
			'leased', 'busy' => __( 'Another run is sending this batch right now.', 'magnero-seo' ),
			'lost' => __( 'This run no longer owned its batch (its time ran out, or the queue was emptied or taken over), so it sent nothing more. Nothing of the other run was touched.', 'magnero-seo' ),
			'not_due' => __( 'The next try is not due yet (see the wait above). Use "Lift the stop and retry" to try sooner.', 'magnero-seo' ),
			'halted' => __( 'Sending is stopped (see above). Fix the cause, then use "Lift the stop and retry".', 'magnero-seo' ),
			default => __( 'There was nothing to do.', 'magnero-seo' ),
		};
	}
}
