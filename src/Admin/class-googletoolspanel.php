<?php
/**
 * The Google tools section: URL Inspection, the keyword watchlist and PageSpeed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Analytics\GoogleTools\InspectionResult;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\PageSpeedRequest;
use MagneroSEO\Domain\Analytics\GoogleTools\Results;
use MagneroSEO\Domain\Analytics\GoogleTools\Settings;
use MagneroSEO\Domain\Analytics\GoogleTools\WatchItem;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\KeyStore;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\Services as GoogleToolsServices;

/**
 * The content of the Google tools section. It prints content only (a screen calls render(); the screen that does so, and the link that leads to it, belong to the code that composes the admin: this class
 * names no menu and is attached to none), and showing it reads the stored state and nothing else: no request to Google, no token, no write, no queue.
 *
 * Every change is a POST to one action that names its operation, each with its own nonce, and every operation is a call of the very services the tools and the schedule use (the rights of the person, the
 * switches, the identity of the connection and the judged address are decided there, again, whatever this screen showed). The settings, the key, the schedules, the configured addresses and the clearing of data
 * need the administrator closure; everything else needs the reports closure and, for a post or a term, the right to edit that object. A form carries the revision of the document it was made from, and the service
 * refuses a change over another one.
 *
 * Disclosure. PageSpeed sends the address of a page, the strategy and the category and the stored API key to Google (PageSpeed Insights) when a measurement runs, and URL Inspection sends the address to the Search
 * Console API of the connected account; both are said here before anything can be switched on. The API key is a write-only field: it is never put into a page, a field, a notice or a link, and nothing about it
 * is shown but "stored" or "not stored". Every text from Google or from the pages (titles, canonical addresses, warnings) is escaped and is never fetched. No form is inside another form.
 *
 * Layout (the original design). The section is a tab of the Analytics screen. URL Inspection, the keyword watchlist and PageSpeed are detail drawers (Ui::layer_open(), fixed ids LAYER_*): cards in the flow of the
 * page without the script, layers with it, each opened by a button of the "More in this area" strip. The page prints a marker (data-magneroseo-initial-layer) for the drawer of a list page or an item history that the
 * address asks for, and the redirect after an operation of a tool carries the fixed id of its drawer as the fragment, so that a result or a refusal is seen where it was asked for. The settings, the queue and the limits
 * stay on the page as the tabs of one group.
 */
final class GoogleToolsPanel {

	/**
	 * The admin-post action of every change.
	 */
	public const ACTION = ConnectionsPanel::ACTION . '_gtools';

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
	private const OPERATIONS = array( 'configure', 'key_save', 'key_remove', 'key_discard', 'url_add', 'url_remove', 'watch_add', 'watch_update', 'watch_remove', 'watch_refresh', 'inspect', 'inspect_bulk', 'psi_run', 'process', 'cancel', 'clear', 'export', 'export_inspection' );

	/**
	 * The operations that need the administrator closure.
	 */
	private const MANAGE_OPERATIONS = array( 'configure', 'key_save', 'key_remove', 'key_discard', 'url_add', 'url_remove', 'clear' );

	/**
	 * The query words of the notice after a change, and of the navigation inside the section.
	 */
	private const DONE    = self::ACTION . '_done';
	private const ERROR   = self::ACTION . '_error';
	private const DETAIL  = self::ACTION . '_detail';
	private const COUNTS  = self::ACTION . '_counts';
	private const HISTORY = self::ACTION . '_history';
	private const IPAGE   = self::ACTION . '_ipage';
	private const PPAGE   = self::ACTION . '_ppage';
	private const TOOL    = self::ACTION . '_tool';

	/**
	 * The fixed ids of the detail drawers of the three tools (the ids their cards had before). The script opens a drawer only by one of these: a marker the page prints, or an address that names one.
	 */
	private const LAYER_INSPECTION = 'magneroseo-gtools-inspection-card';
	private const LAYER_WATCHLIST  = 'magneroseo-gtools-watchlist-card';
	private const LAYER_PAGESPEED  = 'magneroseo-gtools-pagespeed-card';

	/**
	 * The drawer that each operation of a tool goes back to, so that a result or a refusal is seen where it was asked for. An operation that is not here (the settings, the queue, the clearing of data) has none.
	 */
	private const OPERATION_LAYERS = array(
		'inspect'           => self::LAYER_INSPECTION,
		'inspect_bulk'      => self::LAYER_INSPECTION,
		'export_inspection' => self::LAYER_INSPECTION,
		'watch_add'         => self::LAYER_WATCHLIST,
		'watch_update'      => self::LAYER_WATCHLIST,
		'watch_remove'      => self::LAYER_WATCHLIST,
		'watch_refresh'     => self::LAYER_WATCHLIST,
		'export'            => self::LAYER_WATCHLIST,
		'psi_run'           => self::LAYER_PAGESPEED,
	);

	/**
	 * The tool each drawer belongs to (the key of Settings).
	 */
	private const LAYER_TOOLS = array(
		self::LAYER_INSPECTION => Settings::INSPECTION,
		self::LAYER_WATCHLIST  => Settings::WATCHLIST,
		self::LAYER_PAGESPEED  => Settings::PAGESPEED,
	);

	/**
	 * Returns whether the current user may read the reports (and so use the section).
	 *
	 * @var Closure
	 */
	private Closure $can_read;

	/**
	 * Returns whether the current user may manage the connections (the settings, the key, the schedules, the addresses, the clearing of data).
	 *
	 * @var Closure
	 */
	private Closure $can_manage;

	/**
	 * The fixed id of the drawer that carries the notice of a tool operation while this section is printed; an empty text when the notice stands on the screen (see notice_layer()).
	 *
	 * @var string
	 */
	private string $notice_layer = '';

	/**
	 * Creates the panel.
	 *
	 * @param GoogleToolsServices $tools      The services of the Google tools.
	 * @param Closure|null        $can_read   Returns whether the current user may use the section; manage_options when none is given.
	 * @param Closure|null        $can_manage Returns whether the current user may manage the connections; manage_options when none is given.
	 * @param Closure|null        $screen     Returns the address of the screen that renders the section (where a change goes back to); the Connections screen when none is given.
	 */
	public function __construct( private readonly GoogleToolsServices $tools, ?Closure $can_read = null, ?Closure $can_manage = null, private readonly ?Closure $screen = null ) {
		$this->can_read   = $can_read ?? static fn (): bool => current_user_can( 'manage_options' );
		$this->can_manage = $can_manage ?? static fn (): bool => current_user_can( 'manage_options' );
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The address a change goes back to.
	 */
	public function screen_url(): string {
		$url = null === $this->screen ? '' : ( $this->screen )();

		return ( is_string( $url ) && '' !== $url ? $url : add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'connections', admin_url( 'admin.php' ) ) ) . '#magneroseo-gtools';
	}

	/**
	 * The sentence for the answer of a call.
	 *
	 * @param string $code   A code of Result.
	 * @param string $detail Its detail word.
	 */
	public static function message( string $code, string $detail = '' ): string {
		return match ( $code ) {
			Result::FORBIDDEN => __( 'You are not allowed to do that.', 'magnero-seo' ),
			Result::DISABLED => __( 'This part of the Google tools is switched off, or the connections module is off. Nothing was sent, queued or stored.', 'magnero-seo' ),
			Result::INVALID => self::invalid_message( $detail ),
			Result::STALE => in_array( $detail, array( 'changed_before_token', 'changed_before_storing' ), true )
				? self::word_text( $detail )
				: ( in_array( $detail, array( 'target_changed', 'identity_changed', 'changed_before_sending', 'changed_while_sending', 'scope_changed' ), true )
					? __( 'The connection, the key, your rights or the page changed while this was running, so the answer was not stored or shown. Try again.', 'magnero-seo' )
					: __( 'The data changed after this page was opened, so nothing was changed. Reload the page and try again.', 'magnero-seo' ) ),
			Result::BLOCKED => self::word_text( $detail, __( 'A stored value was written by a newer version of this plugin, or it is damaged. It was left as it is and nothing was changed.', 'magnero-seo' ) ),
			Result::LOCKED => self::locked_message( $detail ),
			Result::NOT_CONNECTED => self::word_text( $detail, __( 'Search Console is not connected, or no property is chosen. Connect it on the Connections screen first.', 'magnero-seo' ) ),
			Result::AUTH => __( 'Google no longer accepts the authorization. Connect again on the Connections screen.', 'magnero-seo' ),
			Result::QUOTA => __( 'Google says the quota is used up. The unit is tried again later with a growing wait, and nothing is retried by itself right away.', 'magnero-seo' ),
			Result::PERMISSION => self::word_text( $detail, __( 'Google refused the request (the permission, or the API key).', 'magnero-seo' ) ),
			Result::BUSY => self::word_text( $detail, __( 'Another run is busy, or a budget is spent. Try again in a moment.', 'magnero-seo' ) ),
			Result::UNAVAILABLE => __( 'Google could not be reached or had a problem. It is tried again later with a growing wait.', 'magnero-seo' ),
			Result::UPGRADE => UpgradeNotice::text( UpgradeNotice::UPGRADE ),
			Result::KEYWORD_LIMIT => UpgradeNotice::text( UpgradeNotice::KEYWORD_LIMIT ),
			Result::MALFORMED => __( 'The answer of Google could not be read, so nothing was stored.', 'magnero-seo' ),
			Result::NOT_FOUND => self::word_text( $detail, __( 'It was not found.', 'magnero-seo' ) ),
			// A failure does not say that nothing was changed: a request may have been sent and a result may have been written. Without its word (a word that was lost or is not known) it says only what is true.
			Result::FAILED => self::word_text( $detail, __( 'The request could not be completed. It is not known whether anything was stored: look at the stored results before trying again.', 'magnero-seo' ) ),
			default => self::word_text( $detail, __( 'The request could not be completed. Nothing was changed.', 'magnero-seo' ) ),
		};
	}

	/**
	 * The sentence of a fixed word of the services (a refusal, a unit's outcome, a reason), or the fallback when the word is not known.
	 *
	 * @param string $word     The fixed word.
	 * @param string $fallback The sentence for a word that is not known.
	 */
	public static function word_text( string $word, string $fallback = '' ): string {
		$stored = self::stored_text( $word );

		if ( '' !== $stored ) {
			return $stored;
		}

		$text = match ( $word ) {
			'ok' => __( 'Done.', 'magnero-seo' ),
			UpgradeNotice::UPGRADE, UpgradeNotice::KEYWORD_LIMIT => UpgradeNotice::text( $word ),
			'not_stored' => __( 'The answer was valid but could not be stored.', 'magnero-seo' ),
			'write_unproven' => __( 'Google answered, but it is not known whether the result was stored: the storing step failed in a way that does not say whether the stored row changed. Look at the stored results.', 'magnero-seo' ),
			'module_off' => __( 'The connections module is off.', 'magnero-seo' ),
			'disabled' => __( 'Switched off.', 'magnero-seo' ),
			'no_disclosure' => __( 'The PageSpeed disclosure was not accepted.', 'magnero-seo' ),
			'forbidden' => __( 'You may not do this (the reports permission, or the right to edit the page).', 'magnero-seo' ),
			'schedule_off' => __( 'The schedule was switched off or handed to another person.', 'magnero-seo' ),
			'identity_changed' => __( 'The connection, authorization, property or key is another one than the job was made under.', 'magnero-seo' ),
			'not_connected' => __( 'Search Console is not connected.', 'magnero-seo' ),
			'reauthorize' => __( 'Google no longer accepts the authorization; connect again.', 'magnero-seo' ),
			'no_property' => __( 'No Search Console property is chosen.', 'magnero-seo' ),
			'connection_blocked', 'settings_unreadable', 'watchlist_unreadable' => __( 'A stored value cannot be used (newer or damaged), or the connection identity cannot be made.', 'magnero-seo' ),
			'credentials_locked' => __( 'The secret store of the connections cannot be opened.', 'magnero-seo' ),
			'outside_property' => __( 'The address is not inside the chosen Search Console property.', 'magnero-seo' ),
			'item_gone' => __( 'The watched item no longer exists.', 'magnero-seo' ),
			'item_off' => __( 'The watched item is switched off.', 'magnero-seo' ),
			'item_removed' => __( 'The watched item was removed.', 'magnero-seo' ),
			'url_removed' => __( 'The configured address was withdrawn.', 'magnero-seo' ),
			'key_missing' => __( 'No PageSpeed key is stored.', 'magnero-seo' ),
			'key_locked' => __( 'The stored key cannot be opened (see the key state).', 'magnero-seo' ),
			'key_mismatch' => __( 'The stored key does not belong to the current settings. Save the key again.', 'magnero-seo' ),
			'key_changed' => __( 'The key was replaced or removed.', 'magnero-seo' ),
			'key_rejected' => __( 'Google refused the API key (or the PageSpeed API is not enabled for it).', 'magnero-seo' ),
			'not_found' => __( 'The object does not exist.', 'magnero-seo' ),
			'not_public' => __( 'It is not public (a draft, private, scheduled, password protected, or not in a public taxonomy).', 'magnero-seo' ),
			'unsupported' => __( 'This kind of page (an attachment, for example) is not sent.', 'magnero-seo' ),
			'site_private' => __( 'The site asks search engines to stay away, so nothing is sent.', 'magnero-seo' ),
			'home_not_public' => __( 'The home address is not a public address (a local, development or IP-address site is refused: there is no exemption).', 'magnero-seo' ),
			'outside_site' => __( 'The address is not on this site.', 'magnero-seo' ),
			'no_url' => __( 'WordPress gave no address for it.', 'magnero-seo' ),
			'invalid_url', 'invalid_target' => __( 'The address is not one that may be sent.', 'magnero-seo' ),
			'userinfo' => __( 'The address holds a user name or password.', 'magnero-seo' ),
			'port' => __( 'The address names a port.', 'magnero-seo' ),
			'host_not_public' => __( 'The host is not a public name.', 'magnero-seo' ),
			'path' => __( 'The path is not a plain public path.', 'magnero-seo' ),
			'query' => __( 'The query holds more than the plain permalink words.', 'magnero-seo' ),
			'secret_like' => __( 'The address looks signed or secret.', 'magnero-seo' ),
			'quota' => __( 'Google said the quota is used up.', 'magnero-seo' ),
			'unavailable' => __( 'Google had a problem or could not be reached.', 'magnero-seo' ),
			'permission' => __( 'Google refused the permission.', 'magnero-seo' ),
			'rejected' => __( 'Google rejected the request.', 'magnero-seo' ),
			'malformed' => __( 'The answer could not be read.', 'magnero-seo' ),
			'blocked' => __( 'The plugin\'s own allowlist refused the request.', 'magnero-seo' ),
			'busy' => __( 'The token service was busy.', 'magnero-seo' ),
			'token_failed' => __( 'The access token could not be had.', 'magnero-seo' ),
			'final_url_unknown' => __( 'Google did not say which address it ended on, so the answer was not accepted.', 'magnero-seo' ),
			'scope_changed' => __( 'Google ended on an address outside this site, so the answer was not accepted.', 'magnero-seo' ),
			'changed_before_token' => __( 'The unit was cancelled, or your rights, the connection or the page changed, before the request was prepared, so nothing was sent.', 'magnero-seo' ),
			'changed_before_sending', 'changed_while_sending' => __( 'Something changed while it ran, so the answer was not stored.', 'magnero-seo' ),
			'changed_before_storing' => __( 'Something changed after Google answered and before the answer was stored, so it was not stored or shown.', 'magnero-seo' ),
			'changed_after_write' => __( 'Something changed right after the answer was stored.', 'magnero-seo' ),
			'fenced' => __( 'A cleanup of a disconnected connection changed the stored results while the request was out, so the answer was discarded and not stored.', 'magnero-seo' ),
			'max_attempts' => __( 'It failed too many times and was given up.', 'magnero-seo' ),
			'exception' => __( 'An unexpected error stopped it. Where it stopped is not known, so a result may or may not have been stored.', 'magnero-seo' ),
			'queue_unreadable' => __( 'The queue could not be read (it is newer, damaged or unavailable), so the unit was held back or its answer was not used.', 'magnero-seo' ),
			'begin_failed' => __( 'The queue could not mark the next unit as sending, so the run stopped and nothing was sent for it.', 'magnero-seo' ),
			'settle_failed', 'store_failed' => __( 'The queue could not record the outcome of a unit, so the run stopped. That unit stays marked as sending and is tried again later, so its request may be sent again.', 'magnero-seo' ),
			'unsettled' => __( 'Units were run, but the queue did not take their outcome. They stay marked as sending and are tried again later, so their requests may be sent again.', 'magnero-seo' ),
			'job_gone' => __( 'The job no longer exists, so the outcome was not recorded.', 'magnero-seo' ),
			'job_closed' => __( 'The job was cancelled or had already finished, so the outcome was not recorded.', 'magnero-seo' ),
			'job_changed' => __( 'The job was changed or replaced while the unit ran, so the outcome was not recorded.', 'magnero-seo' ),
			'unit_gone', 'unit_not_sending', 'unit_changed' => __( 'The unit was cancelled, changed or settled by someone else while it ran, so the outcome was not recorded.', 'magnero-seo' ),
			'attempt_changed' => __( 'Another run took this unit over, so the outcome was not recorded.', 'magnero-seo' ),
			'cooldown' => __( 'The endpoint is cooling down after a problem; it is tried again later.', 'magnero-seo' ),
			'budget_minute' => __( 'The local budget of this minute is spent; it is tried again later.', 'magnero-seo' ),
			'budget_day' => __( 'The local budget of this day is spent; it is tried again tomorrow (Pacific Time).', 'magnero-seo' ),
			'queue_unavailable', 'queue_conflict', 'queue' => __( 'The queue could not be used right now.', 'magnero-seo' ),
			'leased' => __( 'Another run is processing the queue right now.', 'magnero-seo' ),
			'lease_lost' => __( 'This run lost its place and stopped.', 'magnero-seo' ),
			'full' => __( 'The queue is full.', 'magnero-seo' ),
			'cancelled' => __( 'Cancelled.', 'magnero-seo' ),
			'newer', 'invalid' => __( 'A stored value was written by a newer version of this plugin, or it is damaged. It was left as it is.', 'magnero-seo' ),
			default => '',
		};

		return '' === $text ? $fallback : $text;
	}

	/**
	 * The sentence of a unit that failed AFTER its result was written or tried: the words "stored_", "maybe_stored_" and "not_stored_" followed by the word of the check that failed. It says what is
	 * known of the row (written, not known, not written), that the caller got no answer and that the unit counts as failed; it never says that nothing was stored for the first two. Only the fixed sentence of
	 * a word that is known is added after it: the rest of the word is never printed, and a word that is not known adds nothing.
	 *
	 * @param string $word The fixed word.
	 * @return string The sentence, empty when the word is not one of these.
	 */
	private static function stored_text( string $word ): string {
		// The one refusal of the row itself: a cleanup of a disconnected connection changed the stored results (and raised their publication epoch) after the unit read it and before the write, so the write was
		// refused as a whole. It is not a check made after a write, and it must not be read as one.
		if ( 'not_stored_fenced' === $word ) {
			return __( 'Google answered, but the result was not stored: a cleanup of a disconnected connection changed the stored results while the request was out, so the answer was discarded, nothing of it is on the stored results, and the unit counts as failed. Run it again if the connection is still the one in use.', 'magnero-seo' );
		}

		if ( 1 !== preg_match( '/\A(maybe_stored|not_stored|stored)_([a-z0-9_]{1,30})\z/D', $word, $found ) ) {
			return '';
		}

		$state = match ( $found[1] ) {
			'stored' => __( 'Google answered and the result was stored, but a check made right after storing failed, so the answer is not shown and the unit counts as failed. The stored result stays in the stored results until it is replaced, dropped by the retention or removed.', 'magnero-seo' ),
			'maybe_stored' => __( 'Google answered, but it is not known whether the result was stored (the storing step failed in a way that does not say whether the row changed), and a check made right after it failed, so the answer is not shown and the unit counts as failed. Look at the stored results.', 'magnero-seo' ),
			default => __( 'Google answered, but the result was not stored, and a check made right after the attempt failed, so the answer is not shown and the unit counts as failed.', 'magnero-seo' ),
		};

		// A reason that is itself one of these words adds nothing (no nesting); an unknown reason adds nothing.
		$reason = 1 === preg_match( '/\A(?:maybe_stored|not_stored|stored)_/', $found[2] ) ? '' : self::word_text( $found[2] );

		return '' === $reason ? $state : $state . ' ' . $reason;
	}

	/**
	 * Prints the content of the section.
	 */
	public function render(): void {
		if ( true !== ( $this->can_read )() ) {
			return;
		}

		$snapshot = $this->tools->management->snapshot();

		if ( null === $snapshot ) {
			return;
		}

		// The tab of the screen that holds the tools: the same markup as every section of the settings page, so that the script's tabs find it. Its card keeps the id the addresses of this section use.
		echo '<section class="magneroseo-section" id="' . esc_attr( ( new AdminNavigation() )->section_dom_id( 'analytics', 'gtools' ) ) . '" data-section="gtools" data-label="' . esc_attr__( 'Google tools', 'magnero-seo' ) . '"><h3 class="magneroseo-section-title">' . esc_html__( 'Google tools', 'magnero-seo' ) . '</h3>';
		echo '<div class="magneroseo-card" id="magneroseo-gtools"><header><h3>' . esc_html__( 'Google tools: URL Inspection, keyword watchlist and PageSpeed', 'magnero-seo' );
		Ui::tip( __( 'Three tools that read from Google, each off until an administrator switches it on. URL Inspection shows the version of a page that Google has indexed (it is no live test and cannot ask Google to index anything). The keyword watchlist follows the average position of chosen queries in Search Console reports (not a live rank). PageSpeed runs Lighthouse through Google PageSpeed Insights with your own API key.', 'magnero-seo' ), __( 'Google tools: URL Inspection, keyword watchlist and PageSpeed', 'magnero-seo' ), 'magneroseo-gtools-about' );
		echo '</h3></header>';

		// The notice of a tool operation stands inside the drawer of that tool (once); any other notice, and a notice whose drawer is not printed, stands here.
		$this->notice_layer = $this->notice_layer( $snapshot );

		if ( '' === $this->notice_layer ) {
			$this->render_notice();
		}

		if ( 'current' !== $snapshot['state'] && 'absent' !== $snapshot['state'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::word_text( (string) $snapshot['state'], self::message( Result::BLOCKED ) ) ) . '</p></div></div></section>';

			return;
		}

		$manage = true === $snapshot['manage'] && true === ( $this->can_manage )();

		echo '</div>';

		// The three tools are the detail drawers of the original design ("More in this area"): the strip of their buttons stands here, and each tool that is on has its drawer (in the flow of the page without the
		// script, with all of its forms and its stored results; a layer with it). The drawers are printed in the order the tools were always read in. Their forms are the very forms they were, once each.
		$enabled = array(
			Settings::INSPECTION => true === $snapshot['enabled'][ Settings::INSPECTION ],
			Settings::WATCHLIST  => true === $snapshot['enabled'][ Settings::WATCHLIST ],
			Settings::PAGESPEED  => true === $snapshot['enabled'][ Settings::PAGESPEED ],
		);

		echo '<div class="magneroseo-section-heading"><h3>' . esc_html__( 'More in this area', 'magnero-seo' ) . '</h3><p>' . esc_html__( 'Open the detail of a tool: its form and its stored results.', 'magnero-seo' ) . '</p></div>';

		if ( ! in_array( true, $enabled, true ) ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'No tool is switched on. An administrator switches them on under Settings below.', 'magnero-seo' ) . '</p>';
		} else {
			echo '<p class="magneroseo-actions">';

			foreach ( array(
				Settings::INSPECTION => array( self::LAYER_INSPECTION, __( 'URL Inspection', 'magnero-seo' ) ),
				Settings::WATCHLIST  => array( self::LAYER_WATCHLIST, __( 'Keyword watchlist', 'magnero-seo' ) ),
				Settings::PAGESPEED  => array( self::LAYER_PAGESPEED, __( 'PageSpeed Insights', 'magnero-seo' ) ),
			) as $tool => $opener ) {
				if ( $enabled[ $tool ] ) {
					Ui::layer_link( $opener[0], $opener[1] );
				}
			}

			echo '</p>';
		}

		if ( $enabled[ Settings::INSPECTION ] ) {
			$this->render_inspection();
		}

		if ( $enabled[ Settings::WATCHLIST ] ) {
			$this->render_watchlist();
		}

		if ( $enabled[ Settings::PAGESPEED ] ) {
			$this->render_pagespeed( $snapshot );
		}

		// The page asked for a page of a list or for the history of an item: the drawer that holds it opens (a marker with the fixed id; the address is never an instruction to the script).
		$target = $this->target_layer();

		if ( '' !== $target && $enabled[ self::LAYER_TOOLS[ $target ] ] ) {
			echo '<span hidden data-magneroseo-initial-layer="' . esc_attr( $target ) . '"></span>';
		}

		// The settings (administrators), the queue and the limits stay on the page as the tabs of one group, each with its own card and its own forms. The settings come first: they are what switches the tools on.
		echo '<div class="magneroseo-gtools-tabs" data-magneroseo-tabset data-magneroseo-label="' . esc_attr__( 'Google tools', 'magnero-seo' ) . '">';

		if ( $manage ) {
			echo '<div class="magneroseo-card" id="magneroseo-gtools-settings-card" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Settings', 'magnero-seo' ) . '">';
			$this->render_switches( $snapshot );
			$this->render_key( $snapshot );
			$this->render_urls( $snapshot );
			echo '</div>';
		}

		$this->render_queue( $snapshot, $manage );
		$this->render_limits( $snapshot );

		echo '</div></section>';
	}

	/**
	 * The drawer that carries the notice of the operation the address reports: the tool word of the query (a closed list of the three tools, put there by back()) names a drawer, and only a drawer that is
	 * printed (the state is readable and its tool is on) can carry it. An empty text means the notice stands on the screen. This is routing of what is shown: it authorizes nothing and writes nothing.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function notice_layer( array $snapshot ): string {
		if ( 'current' !== $snapshot['state'] && 'absent' !== $snapshot['state'] ) {
			return '';
		}

		$layer = array_search( $this->query_word( self::TOOL ), self::LAYER_TOOLS, true );

		return is_string( $layer ) && true === ( $snapshot['enabled'][ self::LAYER_TOOLS[ $layer ] ] ?? false ) ? $layer : '';
	}

	/**
	 * Prints the notice of the operation at the head of the drawer it belongs to; nothing for any other drawer, so that the notice is printed once.
	 *
	 * @param string $layer The fixed id of the drawer that is being printed.
	 */
	private function render_drawer_notice( string $layer ): void {
		if ( $layer === $this->notice_layer ) {
			$this->render_notice( true );
		}
	}

	/**
	 * The drawer that the address asks for: the one of the list a page of which was asked for (the page of the inspections or of the measurements) or of the history of an item. An empty text for none.
	 */
	private function target_layer(): string {
		if ( $this->query_number( self::HISTORY ) > 0 ) {
			return self::LAYER_WATCHLIST;
		}

		if ( $this->query_number( self::IPAGE ) > 0 ) {
			return self::LAYER_INSPECTION;
		}

		return $this->query_number( self::PPAGE ) > 0 ? self::LAYER_PAGESPEED : '';
	}

	/**
	 * Closes the drawer of a tool: the foot with the one button that closes it (the script shows it; without the script the drawer is a card on the page and nothing is closed).
	 */
	private function close_tool(): void {
		Ui::layer_foot( 'drawer' );
		echo '<button type="button" class="button magneroseo-button-quiet" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';
		Ui::layer_close( true );
	}

	/**
	 * The form target: checks the capability, the operation and its nonce, then makes the one change and goes back to the screen.
	 */
	public function handle(): void {
		if ( true !== ( $this->can_read )() ) {
			wp_die( esc_html__( 'You are not allowed to use the Google tools.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Method check precedes nonce verification.
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$operation = $this->posted_operation();

		if ( null === $operation ) {
			wp_die( esc_html__( 'The link you followed has expired.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $operation );

		if ( in_array( $operation, self::MANAGE_OPERATIONS, true ) && true !== ( $this->can_manage )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the Google tools settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		$input    = $this->posted_fields( $operation );
		$revision = $this->posted_number( 'revision', $operation );
		$confirm  = isset( $input['confirm'] );
		$dry      = isset( $input['dry_run'] );
		$manage   = $this->tools->management;
		$actions  = $this->tools->actions;
		$kind     = $this->word_of( $input, 'kind' );
		$id       = $this->number_of( $input, 'id' );

		if ( 'export' === $operation || 'export_inspection' === $operation ) {
			$this->export( $operation );
		}

		$answer = match ( $operation ) {
			'configure' => $manage->configure( $this->changes( $input ), $revision ),
			'key_save' => $manage->key_save( trim( $this->text_of( $input, 'api_key' ) ), $revision ),
			'key_remove' => $manage->key_remove( $revision, $confirm ),
			'key_discard' => $manage->key_discard( $revision, $confirm ),
			'url_add' => $manage->url_add( $this->text_of( $input, 'url' ), $revision ),
			'url_remove' => $manage->url_remove( $id, $revision, $confirm ),
			'watch_add' => $manage->watch_add( $this->watch_fields( $input ), $revision, $dry ),
			'watch_update' => $manage->watch_update( $this->number_of( $input, 'item' ), '1' === $this->text_of( $input, 'to' ), null, $revision ),
			'watch_remove' => $manage->watch_remove( $this->number_of( $input, 'item' ), $revision, $confirm ),
			'watch_refresh' => $actions->watch_refresh( $this->number_of( $input, 'item' ), $dry ),
			'inspect' => $actions->inspect( $kind, $id, $dry ),
			'inspect_bulk' => $actions->enqueue_inspections( self::parse_targets( $this->text_of( $input, 'targets' ) ), $dry ),
			'psi_run' => $actions->pagespeed_run( $kind, $id, $this->words_of( $input, 'strategies' ), $this->words_of( $input, 'categories' ), $dry ),
			'process' => $actions->process(),
			'cancel' => $manage->cancel( $this->number_of( $input, 'job' ), $confirm ),
			default => $manage->clear( $this->word_of( $input, 'what' ), $confirm ),
		};

		$this->back( $answer->result, $answer->data, $operation, $dry );
	}

	/**
	 * The objects of a typed list: words of the form "12", "post:12", "term:5" or "url:2", separated by commas or white space, each once; at most one more than a bulk takes (so that a list that is too long is refused,
	 * never cut). Anything that is not such a word is left out.
	 *
	 * @param string $text The typed text.
	 * @return list<array{kind: string, id: int}>
	 */
	public static function parse_targets( string $text ): array {
		$list  = array();
		$seen  = array();
		$words = preg_split( '/[\s,;]+/', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );

		foreach ( false === $words ? array() : $words as $word ) {
			if ( 1 !== preg_match( '/\A(?:(post|term|url):)?([1-9][0-9]{0,14})\z/', $word, $found ) ) {
				continue;
			}

			$kind = '' === $found[1] ? 'post' : $found[1];
			$key  = $kind . '|' . $found[2];

			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$list[]       = array(
					'kind' => $kind,
					'id'   => (int) $found[2],
				);
			}

			if ( count( $list ) > Limits::MAX_BULK ) {
				break;
			}
		}

		return $list;
	}

	/**
	 * The notice after a change or a refusal, from the fixed words and counters of the query string.
	 *
	 * @param bool $inline Whether it stands inside a drawer: it is then an inline notice, which WordPress leaves where it is printed (it moves the others to the top of the page, behind an open layer).
	 */
	private function render_notice( bool $inline = false ): void {
		$done   = $this->query_word( self::DONE );
		$error  = $this->query_word( self::ERROR );
		$detail = $this->query_word( self::DETAIL );
		$class  = $inline ? ' inline' : '';

		if ( '' !== $error ) {
			$counts = $this->counts_from_query();

			// A plan refusal is a calm, dismissible notice.
			$class .= UpgradeNotice::is_word( $error ) || UpgradeNotice::is_word( $detail ) ? ' is-dismissible' : '';

			echo '<div class="notice notice-error' . esc_attr( $class ) . '"><p>' . esc_html( self::message( $error, $detail ) );

			// A plan or keyword-limit refusal comes with the way out: the link to the plans (built and escaped by UpgradeNotice).
			if ( UpgradeNotice::is_word( $error ) || UpgradeNotice::is_word( $detail ) ) {
				echo ' ' . wp_kses( UpgradeNotice::link_html(), Kses::admin() );
			}

			echo '</p>';

			// A run that stopped (it lost its place, or the queue did not take an outcome) still tells how many units it ran and how many of them the queue did not record.
			if ( array() !== $counts ) {
				echo '<p>' . esc_html( self::counts_text( $counts ) ) . '</p>';
			}

			echo '</div>';

			return;
		}

		if ( '' === $done ) {
			return;
		}

		$text = match ( $done ) {
			'configure' => __( 'The settings were saved.', 'magnero-seo' ),
			'key_save' => __( 'The key was stored (write-only: it is never shown again).', 'magnero-seo' ),
			'key_remove' => __( 'The key was removed.', 'magnero-seo' ),
			'key_discard' => __( 'The unreadable key was deleted.', 'magnero-seo' ),
			'url_add' => __( 'The address was entitled.', 'magnero-seo' ),
			'url_remove' => __( 'The address was withdrawn.', 'magnero-seo' ),
			'watch_add' => 'preview' === $detail ? __( 'Check only: nothing was added.', 'magnero-seo' ) : __( 'The keyword is watched. Its position appears after a refresh.', 'magnero-seo' ),
			'watch_update' => __( 'The watched item was changed.', 'magnero-seo' ),
			'watch_remove' => __( 'The watched item and its history were removed.', 'magnero-seo' ),
			'watch_refresh', 'inspect_bulk', 'psi_run' => 'preview' === $detail ? __( 'Check only: nothing was queued or sent.', 'magnero-seo' ) : __( 'Queued. Nothing is sent by queueing: use "Process now", or the schedule, to send.', 'magnero-seo' ),
			'inspect' => match ( $detail ) {
				'preview' => __( 'Check only: nothing was sent.', 'magnero-seo' ),
				'not_stored' => __( 'Google answered, but the result could not be stored.', 'magnero-seo' ),
				'write_unproven' => __( 'Google answered, but it is not known whether the result was stored. Look at the stored results below.', 'magnero-seo' ),
				'queued' => __( 'Accepted and queued for the central Google service. It is not finished: the result appears below once the queue has processed it.', 'magnero-seo' ),
				default => __( 'The inspection finished. The stored result is below.', 'magnero-seo' ),
			},
			'process' => __( 'One batch was processed. The units show their outcome below.', 'magnero-seo' ),
			'cancel' => __( 'Cancelled. A request that was already being sent cannot be called back: the queue does not record its answer, and it is usually not stored, but a result that was written just before the cancel was seen can stay in the stored results.', 'magnero-seo' ),
			'clear' => __( 'The stored data was removed.', 'magnero-seo' ),
			default => '',
		};

		if ( '' === $text ) {
			return;
		}

		$counts = $this->counts_from_query();

		echo '<div class="notice notice-success' . esc_attr( $class ) . '"><p>' . esc_html( $text ) . '</p>';

		if ( array() !== $counts ) {
			echo '<p>' . esc_html( self::counts_text( $counts ) ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * The switches, the disclosure and the schedules (administrators).
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_switches( array $snapshot ): void {
		$on       = $snapshot['enabled'];
		$schedule = $snapshot['schedules'];
		$watch    = $schedule[ Settings::WATCHLIST ] ?? array();
		$speed    = $schedule[ Settings::PAGESPEED ] ?? array();
		$status   = $snapshot['connection']['state'];

		echo '<h4>' . esc_html__( 'Switches and schedules', 'magnero-seo' );
		Ui::tip( __( 'All three are off until you switch them on. Every request to Google also needs the Google connections module to be on. Switching a tool off cancels what waits for it.', 'magnero-seo' ), __( 'Switches and schedules', 'magnero-seo' ), 'magneroseo-gtools-switches-about' );
		echo '</h4>';
		echo '<form id="magneroseo-gtools-configure-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'configure', (int) $snapshot['revision'] );
		// The rows of the original design: the name of the tool on the left, its switch with the sentence that says what it does on the right. The fields, their names and ids are those the form always had.
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'URL Inspection', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label" for="magneroseo-gtools-inspection"><input type="checkbox" id="magneroseo-gtools-inspection" name="' . esc_attr( self::FIELD . '[inspection]' ) . '" value="1"' . checked( true === $on[ Settings::INSPECTION ], true, false ) . ' /> ' . esc_html__( 'URL Inspection: sends the public address of a page to the Search Console API of the connected account and shows what Google has indexed. Needs a connected Search Console property.', 'magnero-seo' ) . '</label></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Keyword watchlist', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label" for="magneroseo-gtools-watchlist"><input type="checkbox" id="magneroseo-gtools-watchlist" name="' . esc_attr( self::FIELD . '[watchlist]' ) . '" value="1"' . checked( true === $on[ Settings::WATCHLIST ], true, false ) . ' /> ' . esc_html__( 'Keyword watchlist: reads the average position of the keywords you watch from Search Console (the connected account), on demand or on a schedule.', 'magnero-seo' ) . '</label></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'PageSpeed Insights', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label" for="magneroseo-gtools-pagespeed"><input type="checkbox" id="magneroseo-gtools-pagespeed" name="' . esc_attr( self::FIELD . '[pagespeed]' ) . '" value="1"' . checked( true === $on[ Settings::PAGESPEED ], true, false ) . ' /> ' . esc_html__( 'PageSpeed: sends the public address of a page to Google PageSpeed Insights and shows the Lighthouse result.', 'magnero-seo' ) . '</label></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'PageSpeed disclosure', 'magnero-seo' ) . '</th><td><label for="magneroseo-gtools-ack"><input type="checkbox" id="magneroseo-gtools-ack" name="' . esc_attr( self::FIELD . '[ack]' ) . '" value="1"' . checked( (int) $snapshot['disclosure'] > 0, true, false ) . ' /> ' . esc_html__( 'I understand what PageSpeed sends: when a measurement runs, this site sends the public address of the page, the strategy and the category you chose, and your PageSpeed API key to Google, which processes them under its own terms. Nothing is sent until you switch PageSpeed on, store a key and run a measurement or switch on its schedule.', 'magnero-seo' ) . '</label></td></tr>';
		echo '</table>';

		echo '<h4>' . esc_html__( 'Schedules', 'magnero-seo' );
		Ui::tip( __( 'A schedule runs under your rights (you become its actor); if you lose the permission, or switch it off, its jobs stop. The schedule only runs while WP-Cron does.', 'magnero-seo' ), __( 'Schedules', 'magnero-seo' ), 'magneroseo-gtools-schedules-about' );
		echo '</h4>';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Keyword watchlist', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label" for="magneroseo-gtools-watch-on"><input type="checkbox" id="magneroseo-gtools-watch-on" name="' . esc_attr( self::FIELD . '[watchlist_schedule_on]' ) . '" value="1"' . checked( true === ( $watch['on'] ?? false ), true, false ) . ' /> ' . esc_html__( 'Refresh the watched keywords', 'magnero-seo' ) . '</label> ';
		$this->interval_select( 'watchlist_interval', (string) ( $watch['interval'] ?? 'daily' ), __( 'How often the watched keywords are refreshed', 'magnero-seo' ) );
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'PageSpeed Insights', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label" for="magneroseo-gtools-psi-on"><input type="checkbox" id="magneroseo-gtools-psi-on" name="' . esc_attr( self::FIELD . '[pagespeed_schedule_on]' ) . '" value="1"' . checked( true === ( $speed['on'] ?? false ), true, false ) . ' /> ' . esc_html( sprintf( /* translators: %d: most requests of one run */ __( 'Measure the configured addresses (at most %d requests a run)', 'magnero-seo' ), Limits::SCHEDULE_PSI_UNITS ) ) . '</label> ';
		$this->interval_select( 'pagespeed_interval', (string) ( $speed['interval'] ?? 'weekly' ), __( 'How often the configured addresses are measured', 'magnero-seo' ) );
		echo '<br />';

		foreach ( PageSpeedRequest::STRATEGIES as $strategy ) {
			echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[strategies][]' ) . '" value="' . esc_attr( $strategy ) . '"' . checked( in_array( $strategy, (array) ( $speed['strategies'] ?? array() ), true ), true, false ) . ' /> ' . esc_html( self::strategy_text( $strategy ) ) . '</label> ';
		}

		foreach ( PageSpeedRequest::CATEGORIES as $category ) {
			echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[categories][]' ) . '" value="' . esc_attr( $category ) . '"' . checked( in_array( $category, (array) ( $speed['categories'] ?? array() ), true ), true, false ) . ' /> ' . esc_html( self::category_text( $category ) ) . '</label> ';
		}

		echo '</td></tr></table><p class="magneroseo-actions">';
		submit_button( __( 'Save the switches and schedules', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => 'magneroseo-gtools-configure-submit' ) );
		echo '</p></form>';

		echo '<dl class="magneroseo-facts"><dt>' . esc_html__( 'Search Console', 'magnero-seo' ) . '</dt><dd>' . esc_html( self::connection_text( (string) $status ) . ( '' === (string) $snapshot['connection']['property'] ? '' : ' (' . $snapshot['connection']['property'] . ')' ) ) . '</dd></dl>';
	}

	/**
	 * The PageSpeed API key: its state and the write-only forms (administrators).
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_key( array $snapshot ): void {
		$key      = $snapshot['key'];
		$state    = (string) ( $key['state'] ?? KeyStore::NOT_STORED );
		$revision = (int) $snapshot['revision'];
		$badge    = match ( $state ) {
			KeyStore::STORED => array( 'is-success', __( 'Stored', 'magnero-seo' ) ),
			KeyStore::NOT_STORED => array( 'is-neutral', __( 'Not stored', 'magnero-seo' ) ),
			default => array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) ),
		};

		echo '<h4>' . esc_html__( 'PageSpeed API key', 'magnero-seo' ) . ' <span class="magneroseo-badge ' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span>';
		Ui::tip( __( 'The PageSpeed path of this plugin needs an API key from your own Google Cloud project; it is stored encrypted (its own row, the same cipher and server key as the Google secrets) and is write-only: it is never shown, logged, exported or put in a notice. Nothing here claims PageSpeed works without a key.', 'magnero-seo' ), __( 'PageSpeed API key', 'magnero-seo' ), 'magneroseo-gtools-key-about' );
		echo '</h4>';

		if ( KeyStore::LOCKED === $state ) {
			echo '<p class="magneroseo-note">' . esc_html( self::locked_message( (string) ( $key['vault'] ?? '' ) ) ) . '</p>';
		} elseif ( KeyStore::MISMATCH === $state || KeyStore::UNPAIRED === $state ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The stored key and the settings do not agree (a change did not finish). The key is not used. Save the key again, or remove it.', 'magnero-seo' ) . '</p>';
		}

		echo '<form id="magneroseo-gtools-key-save-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'key_save', $revision );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="magneroseo-gtools-api-key">' . esc_html__( 'API key (write-only)', 'magnero-seo' ) . '</label></th><td><input type="password" class="regular-text" id="magneroseo-gtools-api-key" name="' . esc_attr( self::FIELD . '[api_key]' ) . '" value="" autocomplete="new-password" spellcheck="false" maxlength="128" /><p class="magneroseo-actions">';
		submit_button( KeyStore::STORED === $state ? __( 'Replace the key', 'magnero-seo' ) : __( 'Store the key', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-gtools-key-save-submit' ) );
		echo '</p></td></tr></table></form>';

		if ( in_array( $state, array( KeyStore::STORED, KeyStore::MISMATCH, KeyStore::UNPAIRED ), true ) ) {
			echo '<form id="magneroseo-gtools-key-remove-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'key_remove', $revision );
			echo '<p><label for="magneroseo-gtools-key-remove-confirm"><input type="checkbox" id="magneroseo-gtools-key-remove-confirm" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Remove the key: every stored measurement and queued job of this key stops being reachable.', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Remove the key', 'magnero-seo' ), 'secondary magneroseo-button-danger', 'submit', false, array( 'id' => 'magneroseo-gtools-key-remove-submit' ) );
			echo '</p></form>';
		}

		if ( KeyStore::LOCKED === $state && in_array( (string) ( $key['vault'] ?? '' ), array( 'key_changed', 'corrupt' ), true ) ) {
			echo '<form id="magneroseo-gtools-key-discard-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'key_discard', $revision );
			echo '<p><label for="magneroseo-gtools-key-discard-confirm"><input type="checkbox" id="magneroseo-gtools-key-discard-confirm" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'The encryption key is lost for good: delete the unreadable stored key.', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Delete the unreadable key', 'magnero-seo' ), 'secondary magneroseo-button-danger', 'submit', false, array( 'id' => 'magneroseo-gtools-key-discard-submit' ) );
			echo '</p></form>';
		}
	}

	/**
	 * The configured addresses (administrators).
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_urls( array $snapshot ): void {
		$revision = (int) $snapshot['revision'];

		echo '<h4>' . esc_html__( 'Configured addresses', 'magnero-seo' ) . '</h4>';
		echo '<p>' . esc_html( sprintf( /* translators: %d: most addresses */ __( 'Addresses of this site that are not a post or a term (the home page, an archive) and that you entitle for URL Inspection and PageSpeed, at most %d. Each is judged like every address: a public host name, no port, no user name, no fragment, no signed or secret-like path or query; a local, development or IP-address site is refused.', 'magnero-seo' ), Limits::MAX_URLS ) ) . '</p>';

		foreach ( (array) $snapshot['urls'] as $entry ) {
			echo '<form class="magneroseo-inline-form" data-magneroseo-nodirty id="' . esc_attr( 'magneroseo-gtools-url-' . (int) $entry['id'] . '-form' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'url_remove', $revision );
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[id]' ) . '" value="' . esc_attr( (string) (int) $entry['id'] ) . '" />';
			echo '<code>' . esc_html( (string) $entry['url'] ) . '</code> <label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Confirm', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Withdraw', 'magnero-seo' ), 'secondary magneroseo-button-danger', 'submit', false );
			echo '</form><br />';
		}

		echo '<form id="magneroseo-gtools-url-add-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'url_add', $revision );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="magneroseo-gtools-url">' . esc_html__( 'Address', 'magnero-seo' ) . '</label></th><td><input type="url" class="large-text" id="magneroseo-gtools-url" name="' . esc_attr( self::FIELD . '[url]' ) . '" value="" maxlength="2000" autocomplete="off" spellcheck="false" /><p class="magneroseo-actions">';
		submit_button( __( 'Entitle this address', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-gtools-url-add-submit' ) );
		echo '</p></td></tr></table></form>';
	}

	/**
	 * URL Inspection: the single run, the bulk queue and the stored results.
	 */
	private function render_inspection(): void {
		// The detail drawer of the original design (a card in the flow of the page without the script, a layer with it); its id is the one the old card had, so that an address that named the card names the drawer.
		Ui::layer_open( self::LAYER_INSPECTION, __( 'URL Inspection', 'magnero-seo' ), 'drawer' );
		$this->render_drawer_notice( self::LAYER_INSPECTION );
		echo '<p>' . esc_html__( 'Asks Google about the INDEXED version of one public address under the connected Search Console property. It is not a live test of the page and it cannot ask Google to index it. A verdict that says a page is not indexed is a result; a quota answer or a problem of Google is a failure with its own sentence. An unknown value stays unknown: it is never shown as indexed or healthy. Canonical addresses are shown as text and never fetched.', 'magnero-seo' ) . '</p>';
		echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: 1: documented per-property daily quota, 2: documented per-minute quota, 3: local daily budget, 4: local per-minute budget */ __( 'Google documents %1$s requests a day and %2$s a minute for one property (13 October 2026 figures, no promise of Google); this plugin keeps its own lower budget of %3$s a day and %4$s a minute and cools down after a quota answer.', 'magnero-seo' ), number_format_i18n( Limits::INSPECTION_PROVIDER_DAY ), number_format_i18n( Limits::INSPECTION_PROVIDER_MINUTE ), number_format_i18n( Limits::INSPECTION_DAY ), number_format_i18n( Limits::INSPECTION_MINUTE ) ) ) . '</p>';

		echo '<form id="magneroseo-gtools-inspect-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'inspect', 0 );
		echo '<table class="form-table" role="presentation">';
		$this->object_rows( 'inspect' );
		echo '</table><p class="magneroseo-actions"><label for="magneroseo-gtools-inspect-dry"><input type="checkbox" id="magneroseo-gtools-inspect-dry" name="' . esc_attr( self::FIELD . '[dry_run]' ) . '" value="1" /> ' . esc_html__( 'Only check', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Inspect now', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => 'magneroseo-gtools-inspect-submit' ) );
		echo '</p></form>';

		echo '<form id="magneroseo-gtools-inspect-bulk-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'inspect_bulk', 0 );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="magneroseo-gtools-bulk-targets">' . esc_html( sprintf( /* translators: %d: most objects */ __( 'Queue several (at most %d): post IDs, or term:ID and url:ID for terms and configured addresses', 'magnero-seo' ), Limits::MAX_BULK ) ) . '</label></th><td><textarea class="large-text" rows="2" id="magneroseo-gtools-bulk-targets" name="' . esc_attr( self::FIELD . '[targets]' ) . '" autocomplete="off" spellcheck="false" placeholder="12, 40, term:5"></textarea></td></tr></table><p class="magneroseo-actions">';
		echo '<label for="magneroseo-gtools-bulk-dry"><input type="checkbox" id="magneroseo-gtools-bulk-dry" name="' . esc_attr( self::FIELD . '[dry_run]' ) . '" value="1" /> ' . esc_html__( 'Only check', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Queue these', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-gtools-inspect-bulk-submit' ) );
		echo '</p></form>';

		$page   = max( 1, $this->query_number( self::IPAGE ) );
		$answer = $this->tools->management->inspection_list( $page );

		if ( ! $answer->is_ok() ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( $answer->result->code, $answer->result->detail ) ) . '</p>';
			$this->close_tool();

			return;
		}

		$rows = (array) $answer->data['rows'];

		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'No stored result yet for the current connection.', 'magnero-seo' ) . '</p>';
			$this->close_tool();

			return;
		}

		echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'Stored URL Inspection results', 'magnero-seo' ) . '"><table class="widefat striped magneroseo-table"><thead><tr><th scope="col">' . esc_html__( 'Page', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Verdict (indexed version)', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Coverage', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'States', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Canonicals (text only)', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Observed', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$r = (array) $row['result'];

			echo '<tr><td>' . esc_html( (string) $row['object']['label'] ) . '<br /><code>' . esc_html( (string) $row['url'] ) . '</code><br /><small>' . esc_html( $this->object_text( (string) $row['object']['kind'], (int) $row['object']['id'] ) ) . '</small></td>';
			echo '<td><span class="magneroseo-badge ' . esc_attr( self::verdict_class( (string) $r['verdict'] ) ) . '">' . esc_html( self::verdict_text( (string) $r['verdict'] ) ) . '</span>' . ( true === $r['index_status'] ? '' : '<br /><small>' . esc_html__( 'No index status in the answer', 'magnero-seo' ) . '</small>' ) . '</td>';
			echo '<td>' . esc_html( '' === (string) $r['coverage'] ? __( 'Unknown', 'magnero-seo' ) : (string) $r['coverage'] ) . '</td>';
			echo '<td>' . esc_html( sprintf( /* translators: 1: robots.txt state, 2: indexing state, 3: page fetch state, 4: crawling user agent, 5: last crawl time */ __( 'robots.txt: %1$s; indexing: %2$s; fetch: %3$s; crawled as: %4$s; last crawl: %5$s', 'magnero-seo' ), self::state_text( (string) $r['robots'] ), self::state_text( (string) $r['indexing'] ), self::state_text( (string) $r['fetch'] ), self::state_text( (string) $r['crawled_as'] ), null === $r['last_crawl'] ? __( 'unknown', 'magnero-seo' ) : self::time_text( (int) $r['last_crawl'] ) ) ) . '</td>';
			echo '<td>' . esc_html( sprintf( /* translators: 1: the canonical Google chose, 2: the canonical the page declares */ __( 'Google chose: %1$s; the page declares: %2$s', 'magnero-seo' ), '' === (string) $r['google_canonical'] ? __( 'unknown', 'magnero-seo' ) : (string) $r['google_canonical'], '' === (string) $r['user_canonical'] ? __( 'unknown', 'magnero-seo' ) : (string) $r['user_canonical'] ) );

			if ( '' !== (string) $r['link'] ) {
				echo '<br /><a href="' . esc_url( (string) $r['link'] ) . '" rel="noopener noreferrer" target="_blank">' . esc_html__( 'Open in Search Console', 'magnero-seo' ) . '</a>';
			}

			echo '</td><td>' . esc_html( self::time_text( (int) $row['observed_at'] ) ) . ( true === $row['stale'] ? '<br /><small>' . esc_html__( 'Old: ask again for a newer one.', 'magnero-seo' ) . '</small>' : '' ) . '</td></tr>';
		}

		echo '</tbody></table></div>';
		$this->pager( self::IPAGE, $page, (int) $answer->data['total'], (int) $answer->data['per_page'] );
		echo '<div class="magneroseo-inline-actions">';
		$this->row_form( 'export_inspection', 0, 0, __( 'Export the stored results (JSON)', 'magnero-seo' ), 'button' );
		echo '</div>';
		$this->close_tool();
	}

	/**
	 * The watchlist: the items with their newest snapshot and trend, the forms, the history of one item.
	 */
	private function render_watchlist(): void {
		$view = $this->tools->management->watchlist_view();

		Ui::layer_open( self::LAYER_WATCHLIST, __( 'Keyword watchlist', 'magnero-seo' ), 'drawer' );
		$this->render_drawer_notice( self::LAYER_WATCHLIST );
		echo '<p>' . esc_html__( 'Each item is a query with its scope (page, device, country, search type, window). What is shown is the average position of that query in the selected Search Console report, over days of Pacific Time and finalized data only (the newest days are left out on purpose): it is not a live rank. Search Console returns the top rows only and withholds rare and private queries, so "no data" means no row came back, never a position of 0. A change is shown only between two snapshots of the same connection and window length. The history is sparse: only the refreshes you or the schedule ran.', 'magnero-seo' ) . '</p>';

		if ( ! $view->is_ok() ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( $view->result->code, $view->result->detail ) ) . '</p>';
			$this->close_tool();

			return;
		}

		$revision = (int) $view->data['revision'];
		$items    = (array) $view->data['items'];

		if ( 'ready' !== $view->data['identity'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Search Console is not ready (not connected, no property, or the module is off), so no snapshot of any connection is shown.', 'magnero-seo' ) . '</p>';
		}

		if ( false === ( $view->data['history_available'] ?? true ) ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The stored history cannot be read, so no snapshot is shown (this is not an empty history).', 'magnero-seo' ) . '</p>';
		}

		if ( array() === $items ) {
			echo '<p>' . esc_html__( 'No keyword is watched yet.', 'magnero-seo' ) . '</p>';
		} else {
			echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'Watched keywords', 'magnero-seo' ) . '"><table class="widefat striped magneroseo-table"><thead><tr><th scope="col">' . esc_html__( 'Query and scope', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Average position', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Change', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Clicks and impressions', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Observed (Pacific window)', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'magnero-seo' ) . '</th></tr></thead><tbody>';

			foreach ( $items as $item ) {
				$latest = $item['latest'];
				$trend  = (array) $item['trend'];

				echo '<tr><td>' . esc_html( (string) $item['query'] ) . ( '' === (string) $item['label'] ? '' : ' <em>' . esc_html( (string) $item['label'] ) . '</em>' ) . '<br /><small>' . esc_html( $this->scope_text( (array) $item ) ) . ( true === $item['enabled'] ? '' : ' ' . esc_html__( '(switched off)', 'magnero-seo' ) ) . '</small></td>';

				if ( null === $latest ) {
					echo '<td>' . esc_html__( 'Not read yet', 'magnero-seo' ) . '</td><td>-</td><td>-</td><td>-</td>';
				} elseif ( 'data' !== $latest['state'] ) {
					echo '<td>' . esc_html__( 'No data', 'magnero-seo' ) . '</td><td>-</td><td>-</td><td>' . esc_html( self::time_text( (int) $latest['observed_at'] ) . ' (' . $latest['window_start'] . ' - ' . $latest['window_end'] . ')' ) . '</td>';
				} else {
					echo '<td>' . esc_html( number_format_i18n( (float) $latest['position'], 1 ) ) . '</td><td><span class="magneroseo-badge ' . esc_attr( self::trend_class( $trend ) ) . '">' . esc_html( self::trend_text( $trend ) ) . '</span></td><td>' . esc_html( sprintf( /* translators: 1: clicks, 2: impressions */ __( '%1$s clicks, %2$s impressions', 'magnero-seo' ), number_format_i18n( (float) $latest['clicks'] ), number_format_i18n( (float) $latest['impressions'] ) ) ) . '</td><td>' . esc_html( self::time_text( (int) $latest['observed_at'] ) . ' (' . $latest['window_start'] . ' - ' . $latest['window_end'] . ')' ) . '</td>';
				}

				echo '<td>';
				$this->row_form( 'watch_refresh', 0, (int) $item['id'], __( 'Refresh', 'magnero-seo' ), 'button button-small' );
				$this->row_form( 'watch_update', $revision, (int) $item['id'], true === $item['enabled'] ? __( 'Switch off', 'magnero-seo' ) : __( 'Switch on', 'magnero-seo' ), 'button button-small', array( 'to' => true === $item['enabled'] ? '0' : '1' ) );
				echo '<a class="button button-small" href="' . esc_url( add_query_arg( self::HISTORY, (int) $item['id'], remove_query_arg( array( self::DONE, self::ERROR, self::DETAIL, self::COUNTS, self::TOOL ) ) ) . '#magneroseo-gtools-watchlist-card' ) . '">' . esc_html__( 'History', 'magnero-seo' ) . '</a> ';
				echo '<form class="magneroseo-inline-form" data-magneroseo-nodirty id="' . esc_attr( 'magneroseo-gtools-watch-remove-' . (int) $item['id'] . '-form' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				$this->hidden( 'watch_remove', $revision );
				echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[item]' ) . '" value="' . esc_attr( (string) (int) $item['id'] ) . '" /><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Confirm', 'magnero-seo' ) . '</label> ';
				submit_button( __( 'Remove', 'magnero-seo' ), 'secondary magneroseo-button-danger button-small', 'submit', false );
				echo '</form></td></tr>';
			}

			echo '</tbody></table></div>';
			$this->render_history();
			echo '<div class="magneroseo-inline-actions">';
			$this->row_form( 'watch_refresh', 0, 0, __( 'Refresh all enabled items', 'magnero-seo' ), 'button button-primary' );
			$this->row_form( 'export', 0, 0, __( 'Export the history (JSON)', 'magnero-seo' ), 'button' );
			echo '</div>';
		}

		// The rank tracker (daily positions, 7 and 28 day change, sparkline and chart of each keyword) prints here, from its own stored series; it listens to this action and adds no state to this panel.
		do_action( 'magneroseo_gtools_watchlist_series' );

		echo '<h4>' . esc_html__( 'Watch a keyword', 'magnero-seo' ) . '</h4>';
		echo '<form id="magneroseo-gtools-watch-add-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'watch_add', $revision );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="magneroseo-gtools-watch-query">' . esc_html__( 'Query', 'magnero-seo' ) . '</label></th><td><input type="text" class="regular-text" id="magneroseo-gtools-watch-query" name="' . esc_attr( self::FIELD . '[query]' ) . '" value="" maxlength="200" autocomplete="off" /></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-gtools-watch-label">' . esc_html__( 'Label', 'magnero-seo' ) . '</label></th><td><input type="text" id="magneroseo-gtools-watch-label" name="' . esc_attr( self::FIELD . '[label]' ) . '" value="" maxlength="60" autocomplete="off" /></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-gtools-watch-page">' . esc_html__( 'Only this page (exact public address, optional)', 'magnero-seo' ) . '</label></th><td><input type="url" class="large-text" id="magneroseo-gtools-watch-page" name="' . esc_attr( self::FIELD . '[page]' ) . '" value="" maxlength="1000" autocomplete="off" /></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-gtools-watch-device">' . esc_html__( 'Device', 'magnero-seo' ) . '</label></th><td><select id="magneroseo-gtools-watch-device" name="' . esc_attr( self::FIELD . '[device]' ) . '"><option value="">' . esc_html__( 'All devices', 'magnero-seo' ) . '</option>';

		foreach ( WatchItem::DEVICES as $device ) {
			echo '<option value="' . esc_attr( $device ) . '">' . esc_html( ucfirst( strtolower( $device ) ) ) . '</option>';
		}

		echo '</select></td></tr><tr><th scope="row"><label for="magneroseo-gtools-watch-country">' . esc_html__( 'Country (3 letters, optional)', 'magnero-seo' ) . '</label></th><td><input type="text" id="magneroseo-gtools-watch-country" class="small-text" name="' . esc_attr( self::FIELD . '[country]' ) . '" value="" maxlength="3" autocomplete="off" /></td></tr>';
		echo '<tr><th scope="row"><label for="magneroseo-gtools-watch-type">' . esc_html__( 'Search type', 'magnero-seo' ) . '</label></th><td><select id="magneroseo-gtools-watch-type" name="' . esc_attr( self::FIELD . '[search_type]' ) . '">';

		foreach ( WatchItem::TYPES as $type ) {
			echo '<option value="' . esc_attr( $type ) . '">' . esc_html( $type ) . '</option>';
		}

		echo '</select></td></tr><tr><th scope="row"><label for="magneroseo-gtools-watch-days">' . esc_html__( 'Window', 'magnero-seo' ) . '</label></th><td><select id="magneroseo-gtools-watch-days" name="' . esc_attr( self::FIELD . '[days]' ) . '">';

		foreach ( Limits::WATCH_DAYS as $days ) {
			echo '<option value="' . esc_attr( (string) $days ) . '"' . selected( WatchItem::DEFAULT_DAYS, $days, false ) . '>' . esc_html( sprintf( /* translators: %d: days */ __( '%d days', 'magnero-seo' ), $days ) ) . '</option>';
		}

		echo '</select></td></tr></table><p class="magneroseo-actions"><label for="magneroseo-gtools-watch-dry"><input type="checkbox" id="magneroseo-gtools-watch-dry" name="' . esc_attr( self::FIELD . '[dry_run]' ) . '" value="1" /> ' . esc_html__( 'Only check', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Watch this keyword', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-gtools-watch-add-submit' ) );
		echo '</p></form>';
		$this->close_tool();
	}

	/**
	 * The snapshots of the one item the query string names.
	 */
	private function render_history(): void {
		$item = $this->query_number( self::HISTORY );

		if ( $item < 1 ) {
			return;
		}

		$answer = $this->tools->management->watchlist_history( $item, 20 );

		if ( ! $answer->is_ok() ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( $answer->result->code, $answer->result->detail ) ) . '</p>';

			return;
		}

		$rows = (array) $answer->data['snapshots'];

		echo '<h4>' . esc_html( sprintf( /* translators: %d: the id of the item */ __( 'History of item %d (newest first)', 'magnero-seo' ), $item ) ) . '</h4>';

		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'No snapshot for the current connection.', 'magnero-seo' ) . '</p>';

			return;
		}

		echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'History of the watched keyword', 'magnero-seo' ) . '"><table class="widefat striped magneroseo-table"><thead><tr><th scope="col">' . esc_html__( 'Observed', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Window (Pacific Time days)', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Position', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Clicks', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Impressions', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( self::time_text( (int) $row['observed_at'] ) ) . '</td><td>' . esc_html( $row['window_start'] . ' - ' . $row['window_end'] ) . '</td>';
			echo 'data' === $row['state']
				? '<td>' . esc_html( number_format_i18n( (float) $row['position'], 1 ) ) . '</td><td>' . esc_html( number_format_i18n( (float) $row['clicks'] ) ) . '</td><td>' . esc_html( number_format_i18n( (float) $row['impressions'] ) ) . '</td></tr>'
				: '<td colspan="3">' . esc_html__( 'No data (no row came back)', 'magnero-seo' ) . '</td></tr>';
		}

		echo '</tbody></table></div>';
	}

	/**
	 * PageSpeed: the run form and the stored measurements.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 */
	private function render_pagespeed( array $snapshot ): void {
		Ui::layer_open( self::LAYER_PAGESPEED, __( 'PageSpeed Insights', 'magnero-seo' ), 'drawer' );
		$this->render_drawer_notice( self::LAYER_PAGESPEED );
		echo '<p>' . esc_html__( 'Runs Lighthouse through Google PageSpeed Insights for the public address of a page of this site, with your own API key. Every strategy and every category is a request and a Lighthouse run of its own with its own time: the runs are never one measurement. The lab result and the field data are kept apart; field data that Google does not return is shown as not available, never as a failure or a zero, and Google has announced it plans to remove it from this API. A score of "no score" means Lighthouse gave none. The score is no guarantee of performance.', 'magnero-seo' ) . '</p>';
		echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: 1: local daily budget, 2: local per-minute budget */ __( 'No provider quota is claimed here: this plugin keeps its own budget of %1$s requests a day and %2$s a minute, honours the answers of Google (a quota answer cools the endpoint down), and never sends a draft, a private or password-protected page, a local or private address, a port or an address that looks signed.', 'magnero-seo' ), number_format_i18n( Limits::PAGESPEED_DAY ), number_format_i18n( Limits::PAGESPEED_MINUTE ) ) ) . '</p>';

		if ( (int) $snapshot['disclosure'] < 1 || KeyStore::STORED !== (string) ( $snapshot['key']['state'] ?? 'not_stored' ) ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Measurements need the disclosure accepted and a stored key (administrators set both under Settings on this page).', 'magnero-seo' ) . '</p>';
		}

		echo '<form id="magneroseo-gtools-psi-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'psi_run', 0 );
		echo '<table class="form-table" role="presentation">';
		$this->object_rows( 'psi' );
		echo '<tr><th scope="row">' . esc_html__( 'Device', 'magnero-seo' ) . '</th><td>';

		foreach ( PageSpeedRequest::STRATEGIES as $strategy ) {
			echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[strategies][]' ) . '" value="' . esc_attr( $strategy ) . '"' . checked( 'MOBILE' === $strategy, true, false ) . ' /> ' . esc_html( self::strategy_text( $strategy ) ) . '</label> ';
		}

		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Categories', 'magnero-seo' ) . '</th><td>';

		foreach ( PageSpeedRequest::CATEGORIES as $category ) {
			echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[categories][]' ) . '" value="' . esc_attr( $category ) . '"' . checked( 'PERFORMANCE' === $category, true, false ) . ' /> ' . esc_html( self::category_text( $category ) ) . '</label> ';
		}

		echo '</td></tr></table><p class="magneroseo-actions"><label for="magneroseo-gtools-psi-dry"><input type="checkbox" id="magneroseo-gtools-psi-dry" name="' . esc_attr( self::FIELD . '[dry_run]' ) . '" value="1" /> ' . esc_html__( 'Only check', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Queue the measurement', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => 'magneroseo-gtools-psi-submit' ) );
		echo '</p></form>';

		$page   = max( 1, $this->query_number( self::PPAGE ) );
		$answer = $this->tools->management->pagespeed_list( $page );

		if ( ! $answer->is_ok() ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( $answer->result->code, $answer->result->detail ) ) . '</p>';
			$this->close_tool();

			return;
		}

		$rows = (array) $answer->data['rows'];

		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'No stored measurement yet for the current key.', 'magnero-seo' ) . '</p>';
			$this->close_tool();

			return;
		}

		echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'Stored PageSpeed measurements', 'magnero-seo' ) . '"><table class="widefat striped magneroseo-table"><thead><tr><th scope="col">' . esc_html__( 'Page', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Run', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Lab result', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Field data (kept apart)', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Observed', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$r = (array) $row['result'];

			echo '<tr><td>' . esc_html( (string) $row['object']['label'] ) . '<br /><code>' . esc_html( (string) $row['url'] ) . '</code>' . ( '' !== (string) $r['final_url'] && (string) $r['final_url'] !== (string) $row['url'] ? '<br /><small>' . esc_html( sprintf( /* translators: %s: the address Google ended on */ __( 'Ended on: %s', 'magnero-seo' ), (string) $r['final_url'] ) ) . '</small>' : '' ) . '</td>';
			echo '<td>' . esc_html( self::strategy_text( (string) $r['strategy'] ) . ' / ' . self::category_text( (string) $r['category'] ) ) . '</td><td>' . wp_kses( $this->lab_html( $r, (string) ( $row['state'] ?? '' ) ), array( 'br' => array() ) ) . '</td><td>' . wp_kses( $this->field_html( (array) $r['field'] ), array( 'br' => array() ) ) . '</td>';
			echo '<td>' . esc_html( self::time_text( (int) $row['observed_at'] ) ) . ( true === $row['stale'] ? '<br /><small>' . esc_html__( 'Old: measure again for a newer one.', 'magnero-seo' ) . '</small>' : '' ) . '</td></tr>';
		}

		echo '</tbody></table></div>';
		$this->pager( self::PPAGE, $page, (int) $answer->data['total'], (int) $answer->data['per_page'] );
		$this->close_tool();
	}

	/**
	 * The queue: what waits, the cooldowns, the schedule, the jobs and the actions.
	 *
	 * @param array<string, mixed> $snapshot What the service gave.
	 * @param bool                 $manage   Whether the person manages the connections.
	 */
	private function render_queue( array $snapshot, bool $manage ): void {
		$queue = $snapshot['queue'];

		echo '<div class="magneroseo-card" id="magneroseo-gtools-queue-card" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Queue', 'magnero-seo' ) . '"><h3>' . esc_html__( 'Queue', 'magnero-seo' ) . '</h3>';

		if ( ! in_array( $queue['state'], array( 'absent', 'current' ), true ) ) {
			echo '<p class="magneroseo-note">' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div>';

			return;
		}

		echo '<dl class="magneroseo-facts"><dt>' . esc_html__( 'Waiting', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: units waiting, 2: jobs that are not finished */ __( '%1$s units in %2$s jobs', 'magnero-seo' ), number_format_i18n( (int) $queue['pending'] ), number_format_i18n( (int) $queue['active_jobs'] ) ) ) . '</dd>';

		foreach ( (array) $queue['cooldowns'] as $cooling ) {
			echo '<dt>' . esc_html__( 'Cooling down', 'magnero-seo' ) . '</dt><dd>' . esc_html( self::endpoint_text( (string) $cooling['endpoint'] ) . ': ' . self::word_text( (string) $cooling['word'], (string) $cooling['word'] ) . ' (' . self::time_text( (int) $cooling['until'] ) . ')' ) . '</dd>';
		}

		echo '<dt>' . esc_html__( 'Next run', 'magnero-seo' ) . '</dt><dd>' . esc_html( null === $snapshot['cron']['next'] ? __( 'No run is scheduled.', 'magnero-seo' ) : self::time_text( (int) $snapshot['cron']['next'] ) ) . '</dd></dl>';

		if ( false === $snapshot['cron']['automatic'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'WP-Cron is switched off on this site (DISABLE_WP_CRON), so scheduled runs happen only when your server calls wp-cron.php. Use "Process now".', 'magnero-seo' ) . '</p>';
		}

		echo '<div class="magneroseo-inline-actions">';
		$this->row_form( 'process', 0, 0, __( 'Process now', 'magnero-seo' ), 'button button-primary' );
		echo '</div>';
		echo '<p class="magneroseo-note">' . esc_html__( 'Delivery is at least once: if a run stops between sending and recording, the next run may send the same unit again. A request that has been sent cannot be called back, and nothing here claims it was received once. A unit is tried at most three times, with a growing wait.', 'magnero-seo' ) . '</p>';

		$jobs = $this->tools->management->jobs( 1 );

		if ( $jobs->is_ok() && array() !== (array) $jobs->data['rows'] ) {
			echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'Jobs of the queue', 'magnero-seo' ) . '"><table class="widefat striped magneroseo-table"><thead><tr><th scope="col">' . esc_html__( 'Job', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Kind', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'State', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Units', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Created', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'magnero-seo' ) . '</th></tr></thead><tbody>';

			foreach ( (array) $jobs->data['rows'] as $job ) {
				$counts = (array) $job['counts'];

				echo '<tr><td>' . esc_html( (string) (int) $job['id'] ) . '</td><td>' . esc_html( (string) $job['kind'] . ' / ' . (string) $job['origin'] ) . '</td><td>' . esc_html( self::job_state_text( (string) $job['state'] ) ) . '</td><td>' . esc_html( sprintf( /* translators: 1: waiting, 2: done, 3: failed, 4: skipped, 5: cancelled */ __( '%1$d waiting, %2$d done, %3$d failed, %4$d skipped, %5$d cancelled', 'magnero-seo' ), (int) $counts['pending'] + (int) $counts['sending'], (int) $counts['done'], (int) $counts['failed'], (int) $counts['skipped'], (int) $counts['cancelled'] ) ) . '</td><td>' . esc_html( self::time_text( (int) $job['created_at'] ) ) . '</td><td>';

				$words = array();

				foreach ( (array) $job['units'] as $unit ) {
					if ( '' !== (string) $unit['word'] && 'ok' !== (string) $unit['word'] ) {
						$words[ (string) $unit['word'] ] = true;
					}
				}

				foreach ( array_keys( $words ) as $word ) {
					echo '<small>' . esc_html( self::word_text( (string) $word, (string) $word ) ) . '</small><br />';
				}

				if ( 'active' === $job['state'] ) {
					echo '<form class="magneroseo-inline-form" data-magneroseo-nodirty id="' . esc_attr( 'magneroseo-gtools-cancel-' . (int) $job['id'] . '-form' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
					$this->hidden( 'cancel', 0 );
					echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[job]' ) . '" value="' . esc_attr( (string) (int) $job['id'] ) . '" /><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Confirm', 'magnero-seo' ) . '</label> ';
					submit_button( __( 'Cancel', 'magnero-seo' ), 'secondary magneroseo-button-danger button-small', 'submit', false );
					echo '</form>';
				}

				echo '</td></tr>';
			}

			echo '</tbody></table></div>';
		} else {
			echo '<p>' . esc_html__( 'No job yet.', 'magnero-seo' ) . '</p>';
		}

		if ( $manage ) {
			foreach ( array(
				'inspection'    => __( 'Remove the stored URL Inspection results', 'magnero-seo' ),
				'pagespeed'     => __( 'Remove the stored PageSpeed measurements', 'magnero-seo' ),
				'history'       => __( 'Remove the watchlist history', 'magnero-seo' ),
				'finished_jobs' => __( 'Remove the finished jobs', 'magnero-seo' ),
			) as $what => $label ) {
				echo '<form class="magneroseo-inline-form is-block" data-magneroseo-nodirty id="' . esc_attr( 'magneroseo-gtools-clear-' . str_replace( '_', '-', $what ) . '-form' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				$this->hidden( 'clear', 0 );
				echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[what]' ) . '" value="' . esc_attr( $what ) . '" /><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html( $label ) . '</label> ';
				submit_button( __( 'Remove', 'magnero-seo' ), 'secondary magneroseo-button-danger button-small', 'submit', false );
				echo '</form>';
			}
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

		echo '<div class="magneroseo-card" id="magneroseo-gtools-limits-card" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Limits', 'magnero-seo' ) . '"><h3>' . esc_html__( 'Limits', 'magnero-seo' ) . '</h3><dl class="magneroseo-facts">';
		echo '<dt>' . esc_html__( 'Stored', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: inspections, 2: PageSpeed results, 3: days, 4: watched items, 5: snapshots of an item, 6: days of history */ __( 'at most %1$d inspection results and %2$d PageSpeed results (kept %3$d days), %4$d watched items with %5$d snapshots each (kept %6$d days)', 'magnero-seo' ), (int) $limits['stored']['inspections'], (int) $limits['stored']['pagespeed'], (int) $limits['stored']['days'], (int) $limits['watchlist']['items'], (int) $limits['watchlist']['snapshots'], (int) $limits['watchlist']['history_days'] ) ) . '</dd>';
		if ( 'central' === ( $snapshot['backend'] ?? 'direct' ) ) {
			echo '<dt>' . esc_html__( 'Stored (central Google service)', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: inspections, 2: watch series, 3: snapshots in all, 4: snapshots of an item */ __( 'at most %1$d inspection results, %2$d watch series and %3$d snapshots in all (%4$d for an item)', 'magnero-seo' ), (int) $limits['stored']['inspections'], (int) $limits['watchlist']['series'], (int) $limits['watchlist']['snaps_total'], (int) $limits['watchlist']['snapshots'] ) ) . '</dd>';
		}

		echo '<dt>' . esc_html__( 'Queue', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: jobs, 2: active jobs, 3: units of a job, 4: units waiting, 5: tries */ __( 'at most %1$d jobs (%2$d not finished), %3$d units a job, %4$d units waiting, %5$d tries a unit', 'magnero-seo' ), (int) $limits['queue']['jobs'], (int) $limits['queue']['active_jobs'], (int) $limits['queue']['units_per_job'], (int) $limits['queue']['pending_units'], (int) $limits['queue']['attempts'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Export', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: records, 2: bytes */ __( 'at most %1$s records and %2$s bytes', 'magnero-seo' ), number_format_i18n( (int) $limits['watchlist']['export_rows'] ), number_format_i18n( (int) $limits['watchlist']['export_bytes'] ) ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Search Console days', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: %d: days */ __( 'Pacific Time calendar days; the window ends %d days before today (the newest days are not final)', 'magnero-seo' ), (int) $limits['watchlist']['lag_days'] ) ) . '</dd>';
		echo '</dl></div>';
	}

	/**
	 * The rows of a form that name an object: its kind and its ID (the caller opens and closes the table).
	 *
	 * @param string $prefix The prefix of the field ids.
	 */
	private function object_rows( string $prefix ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( 'magneroseo-gtools-' . $prefix . '-kind' ) . '">' . esc_html__( 'Object', 'magnero-seo' ) . '</label></th><td><select id="' . esc_attr( 'magneroseo-gtools-' . $prefix . '-kind' ) . '" name="' . esc_attr( self::FIELD . '[kind]' ) . '">';

		foreach ( Results::KINDS as $kind ) {
			echo '<option value="' . esc_attr( $kind ) . '">' . esc_html( self::kind_text( $kind ) ) . '</option>';
		}

		echo '</select></td></tr><tr><th scope="row"><label for="' . esc_attr( 'magneroseo-gtools-' . $prefix . '-id' ) . '">' . esc_html__( 'ID', 'magnero-seo' ) . '</label></th><td><input type="number" min="1" step="1" class="small-text" id="' . esc_attr( 'magneroseo-gtools-' . $prefix . '-id' ) . '" name="' . esc_attr( self::FIELD . '[id]' ) . '" value="" /></td></tr>';
	}

	/**
	 * A select of the intervals of a schedule.
	 *
	 * @param string $field   The name of the field.
	 * @param string $current The interval now.
	 * @param string $label   What the select sets, the name a screen reader says for it.
	 */
	private function interval_select( string $field, string $current, string $label ): void {
		$id = 'magneroseo-gtools-' . str_replace( '_', '-', $field );

		echo '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><select id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $field . ']' ) . '">';

		foreach ( array_keys( Limits::INTERVALS ) as $interval ) {
			echo '<option value="' . esc_attr( $interval ) . '"' . selected( $current, $interval, false ) . '>' . esc_html( 'daily' === $interval ? __( 'daily', 'magnero-seo' ) : __( 'weekly', 'magnero-seo' ) ) . '</option>';
		}

		echo '</select>';
	}

	/**
	 * One small POST form with a button (never inside another form).
	 *
	 * @param string               $operation The operation.
	 * @param int                  $revision  The revision the form is made from, 0 for none.
	 * @param int                  $item      The id of the item it names, 0 for none.
	 * @param string               $label     The button text.
	 * @param string               $classes   The classes of the button.
	 * @param array<string,string> $more      More hidden fields of the posted array.
	 */
	private function row_form( string $operation, int $revision, int $item, string $label, string $classes, array $more = array() ): void {
		echo '<form class="magneroseo-inline-form" data-magneroseo-nodirty method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( $operation, $revision );
		echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[item]' ) . '" value="' . esc_attr( (string) $item ) . '" />';

		foreach ( $more as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[' . $name . ']' ) . '" value="' . esc_attr( $value ) . '" />';
		}

		echo '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form> ';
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
	 * Previous and next links of a list.
	 *
	 * @param string $word     The query word of the page.
	 * @param int    $page     The page now.
	 * @param int    $total    The rows in all.
	 * @param int    $per_page The rows of a page.
	 */
	private function pager( string $word, int $page, int $total, int $per_page ): void {
		$base = remove_query_arg( array( self::DONE, self::ERROR, self::DETAIL, self::COUNTS, self::TOOL ) );

		// The foot of a list in the original design: what is shown on one side (the range of the rows and how many there are), the two links on the other. The links and their addresses are as they were.
		echo '<div class="magneroseo-table-footer"><span>' . esc_html( sprintf( /* translators: 1: first row shown, 2: last row shown, 3: rows in all */ __( '%1$s–%2$s of %3$s', 'magnero-seo' ), number_format_i18n( min( $total, ( $page - 1 ) * $per_page + 1 ) ), number_format_i18n( min( $total, $page * $per_page ) ), number_format_i18n( $total ) ) ) . '</span><span class="magneroseo-inline-actions">';

		if ( $page > 1 ) {
			echo '<a class="button button-small" href="' . esc_url( add_query_arg( $word, $page - 1, $base ) . '#magneroseo-gtools' ) . '">' . esc_html__( 'Newer', 'magnero-seo' ) . '</a> ';
		}

		if ( $total > $page * $per_page ) {
			echo '<a class="button button-small" href="' . esc_url( add_query_arg( $word, $page + 1, $base ) . '#magneroseo-gtools' ) . '">' . esc_html__( 'Older', 'magnero-seo' ) . '</a>';
		}

		echo '</span></div>';
	}

	/**
	 * The JSON export of the watchlist history or of the stored inspections: a download, bounded by the service (the entitlement is asked anew there). It ends the request.
	 *
	 * @param string $operation "export" (the watchlist history) or "export_inspection".
	 */
	private function export( string $operation ): never {
		$answer = 'export_inspection' === $operation ? $this->tools->management->inspection_export() : $this->tools->management->watchlist_export();

		if ( ! $answer->is_ok() ) {
			$this->back( $answer->result, array(), $operation, false );
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . ( 'export_inspection' === $operation ? 'url-inspection-results.json' : 'watchlist-history.json' ) . '"' );

		echo wp_json_encode( $answer->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		exit;
	}

	/**
	 * Sends the browser back to the screen with a notice and ends the request.
	 *
	 * @param Result               $result    The answer.
	 * @param array<string, mixed> $data      The data of the answer (only counters are put in the address).
	 * @param string               $operation The operation that was made.
	 * @param bool                 $dry       Whether it was a check only.
	 */
	private function back( Result $result, array $data, string $operation, bool $dry ): never {
		$args = array();

		if ( $result->ok() ) {
			$args[ self::DONE ] = $operation;

			if ( $dry ) {
				$args[ self::DETAIL ] = 'preview';
			} elseif ( '' !== $result->detail && 1 === preg_match( '/^[a-z_]{1,30}$/D', $result->detail ) ) {
				$args[ self::DETAIL ] = $result->detail;
			}

			$counts = self::counts_to_query( $data );

			if ( '' !== $counts ) {
				$args[ self::COUNTS ] = $counts;
			}
		} else {
			$args[ self::ERROR ] = $result->code;

			// The same closed word charset as every word of the services (letters, digits and underscores, at most 40): a word with a digit is not dropped, because a dropped word would leave the notice with its
			// generic sentence, and a failed attempt must never read as "nothing was changed" only because its word was lost on the way.
			if ( '' !== $result->detail && 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $result->detail ) ) {
				$args[ self::DETAIL ] = $result->detail;
			}

			// A run that stopped keeps its counters in the notice (the units it ran and the units the queue did not record); no other failure puts counters in the address.
			$counts = 'process' === $operation ? self::counts_to_query( $data ) : '';

			if ( '' !== $counts ) {
				$args[ self::COUNTS ] = $counts;
			}
		}

		// The query is what it was. The fragment is the id of the drawer the operation belongs to (a fixed id from the list above), so that its result or its refusal is seen where it was asked for; an operation
		// that has no drawer keeps the fragment of the section.
		$base     = strstr( $this->screen_url(), '#', true );
		$fragment = self::OPERATION_LAYERS[ $operation ] ?? 'magneroseo-gtools';

		// The page cannot read a fragment, so the tool of that drawer is named in the query as one word of the closed list of the three tools: the notice is then printed inside that drawer and nowhere else.
		if ( isset( self::OPERATION_LAYERS[ $operation ] ) ) {
			$args[ self::TOOL ] = self::LAYER_TOOLS[ self::OPERATION_LAYERS[ $operation ] ];
		}

		wp_safe_redirect( add_query_arg( $args, false === $base ? $this->screen_url() : $base ) . '#' . $fragment );
		exit;
	}

	/**
	 * The changes the settings form posted: every switch as the form shows it, and the schedules.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @return array<string, mixed>
	 */
	private function changes( array $input ): array {
		$changes = array(
			'inspection'         => isset( $input['inspection'] ),
			'watchlist'          => isset( $input['watchlist'] ),
			'pagespeed'          => isset( $input['pagespeed'] ),
			'watchlist_schedule' => array( 'on' => isset( $input['watchlist_schedule_on'] ) ),
			'pagespeed_schedule' => array( 'on' => isset( $input['pagespeed_schedule_on'] ) ),
		);

		if ( isset( $input['ack'] ) ) {
			$changes['ack'] = true;
		}

		$watch = $this->word_of( $input, 'watchlist_interval' );
		$speed = $this->word_of( $input, 'pagespeed_interval' );

		if ( '' !== $watch ) {
			$changes['watchlist_schedule']['interval'] = $watch;
		}

		if ( '' !== $speed ) {
			$changes['pagespeed_schedule']['interval'] = $speed;
		}

		$strategies = $this->words_of( $input, 'strategies' );
		$categories = $this->words_of( $input, 'categories' );

		if ( array() !== $strategies ) {
			$changes['pagespeed_schedule']['strategies'] = $strategies;
		}

		if ( array() !== $categories ) {
			$changes['pagespeed_schedule']['categories'] = $categories;
		}

		return $changes;
	}

	/**
	 * The fields of the add form of the watchlist (empty ones are left out so that they mean "all").
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @return array<string, mixed>
	 */
	private function watch_fields( array $input ): array {
		$fields = array();

		foreach ( array( 'query', 'page', 'device', 'country', 'search_type', 'days', 'label' ) as $name ) {
			$value = $this->text_of( $input, $name );

			if ( '' !== $value ) {
				$fields[ $name ] = 'days' === $name && 1 === preg_match( '/^[0-9]{1,3}$/D', $value ) ? (int) $value : trim( $value );
			}
		}

		return $fields;
	}

	/**
	 * The lab result of a measurement as a small piece of text with line breaks only.
	 *
	 * @param array<string, mixed> $r     The stored result.
	 * @param string               $state The measurement state from the enclosing row.
	 */
	private function lab_html( array $r, string $state = '' ): string {
		$state = '' !== $state ? $state : (string) ( $r['state'] ?? '' );
		$score = null === $r['score'] ? esc_html__( 'No score', 'magnero-seo' ) : esc_html( (string) round( (float) $r['score'] * 100 ) . ' / 100' );
		$out   = $score;

		if ( 'runtime_error' === $state && is_array( $r['runtime_error'] ) ) {
			$out .= '<br />' . esc_html( sprintf( /* translators: 1: the error code, 2: its message */ __( 'Lighthouse reported an error: %1$s %2$s', 'magnero-seo' ), (string) $r['runtime_error']['code'], (string) $r['runtime_error']['message'] ) );
		}

		if ( in_array( (string) $r['captcha'], array( 'needed', 'blocked', 'unknown' ), true ) ) {
			$out .= '<br />' . esc_html__( 'Google asked for a captcha or blocked the run.', 'magnero-seo' );
		}

		foreach ( (array) $r['metrics'] as $metric ) {
			$out .= '<br />' . esc_html( (string) $metric['id'] . ': ' . ( '' !== (string) $metric['display'] ? (string) $metric['display'] : ( null === $metric['value'] ? __( 'no value', 'magnero-seo' ) : (string) $metric['value'] ) ) );
		}

		foreach ( (array) $r['warnings'] as $warning ) {
			$out .= '<br />' . esc_html( (string) $warning );
		}

		return $out;
	}

	/**
	 * The field data of a measurement as a small piece of text with line breaks only.
	 *
	 * @param array<string, mixed> $field The stored field data.
	 */
	private function field_html( array $field ): string {
		if ( true !== $field['available'] ) {
			return esc_html__( 'Not available (Google returned none).', 'magnero-seo' );
		}

		$out = esc_html( sprintf( /* translators: 1: "page" or "origin", 2: the overall category */ __( 'Real users (%1$s level), overall: %2$s', 'magnero-seo' ), 'origin' === $field['level'] ? __( 'origin', 'magnero-seo' ) : __( 'page', 'magnero-seo' ), '' === (string) $field['overall'] ? __( 'unknown', 'magnero-seo' ) : (string) $field['overall'] ) );

		foreach ( (array) $field['metrics'] as $metric ) {
			$out .= '<br />' . esc_html( (string) $metric['id'] . ': ' . ( null === $metric['percentile'] ? __( 'no value', 'magnero-seo' ) : (string) $metric['percentile'] ) . ' (' . (string) $metric['category'] . ')' );
		}

		return $out;
	}

	/**
	 * The scope of a watched item as one line.
	 *
	 * @param array<string, mixed> $item The view of the item.
	 */
	private function scope_text( array $item ): string {
		$parts = array(
			null === $item['page'] ? __( 'all pages', 'magnero-seo' ) : (string) $item['page'],
			null === $item['device'] ? __( 'all devices', 'magnero-seo' ) : ucfirst( strtolower( (string) $item['device'] ) ),
			null === $item['country'] ? __( 'all countries', 'magnero-seo' ) : (string) $item['country'],
			(string) $item['search_type'],
			sprintf( /* translators: %d: days */ __( '%d days', 'magnero-seo' ), (int) $item['days'] ),
		);

		return implode( ' | ', $parts );
	}

	/**
	 * The sentence of a trend.
	 *
	 * @param array<string, mixed> $trend The trend of an item.
	 */
	private static function trend_text( array $trend ): string {
		if ( null !== $trend['delta'] ) {
			return match ( (string) $trend['direction'] ) {
				'improved' => sprintf( /* translators: %s: positions */ __( 'Better by %s positions', 'magnero-seo' ), number_format_i18n( abs( (float) $trend['delta'] ), 1 ) ),
				'declined' => sprintf( /* translators: %s: positions */ __( 'Worse by %s positions', 'magnero-seo' ), number_format_i18n( abs( (float) $trend['delta'] ), 1 ) ),
				default => __( 'About the same', 'magnero-seo' ),
			};
		}

		return match ( (string) $trend['reason'] ) {
			'no_previous' => __( 'No earlier snapshot to compare', 'magnero-seo' ),
			'previous_no_data' => __( 'The earlier read had no data', 'magnero-seo' ),
			'incomparable_window' => __( 'The windows cannot be compared', 'magnero-seo' ),
			default => __( 'No comparison', 'magnero-seo' ),
		};
	}

	/**
	 * The badge class of a trend: green for a better position, red for a worse one, neutral for the same or for no comparison. Only a difference between two stored snapshots is coloured.
	 *
	 * @param array<string, mixed> $trend The trend of an item.
	 */
	private static function trend_class( array $trend ): string {
		if ( null === $trend['delta'] ) {
			return 'is-neutral';
		}

		return match ( (string) $trend['direction'] ) {
			'improved' => 'is-success',
			'declined' => 'is-danger',
			default => 'is-neutral',
		};
	}

	/**
	 * The badge class of a verdict word: Google's own verdict, never an estimate. An unknown verdict stays neutral.
	 *
	 * @param string $verdict A verdict word or "unknown".
	 */
	private static function verdict_class( string $verdict ): string {
		return match ( $verdict ) {
			'PASS' => 'is-success',
			'PARTIAL' => 'is-warning',
			'FAIL' => 'is-danger',
			default => 'is-neutral',
		};
	}

	/**
	 * The sentence of the connection state.
	 *
	 * @param string $state The state word.
	 */
	private static function connection_text( string $state ): string {
		return match ( $state ) {
			'ready' => __( 'Connected, with a property', 'magnero-seo' ),
			'off' => __( 'The Google connections module is off', 'magnero-seo' ),
			'not_connected' => __( 'Not connected', 'magnero-seo' ),
			'reauthorize' => __( 'Must connect again', 'magnero-seo' ),
			'no_property' => __( 'Connected, no property chosen', 'magnero-seo' ),
			'not_ready' => __( 'The central Google connection is not ready', 'magnero-seo' ),
			default => $state,
		};
	}

	/**
	 * The word of a verdict.
	 *
	 * @param string $verdict A verdict word or "unknown".
	 */
	private static function verdict_text( string $verdict ): string {
		return match ( $verdict ) {
			'PASS' => __( 'Pass', 'magnero-seo' ),
			'PARTIAL' => __( 'Partial', 'magnero-seo' ),
			'FAIL' => __( 'Fail', 'magnero-seo' ),
			'NEUTRAL' => __( 'Neutral', 'magnero-seo' ),
			default => __( 'Unknown', 'magnero-seo' ),
		};
	}

	/**
	 * A state word of an inspection as plain words.
	 *
	 * @param string $state The word of Google or "unknown".
	 */
	private static function state_text( string $state ): string {
		return InspectionResult::UNKNOWN === $state ? __( 'unknown', 'magnero-seo' ) : strtolower( str_replace( '_', ' ', $state ) );
	}

	/**
	 * The kind of an object.
	 *
	 * @param string $kind "post", "term" or "url".
	 */
	private static function kind_text( string $kind ): string {
		return match ( $kind ) {
			'term' => __( 'Term (category or tag archive)', 'magnero-seo' ),
			'url' => __( 'Configured address', 'magnero-seo' ),
			default => __( 'Post or page', 'magnero-seo' ),
		};
	}

	/**
	 * An object as text.
	 *
	 * @param string $kind "post", "term" or "url".
	 * @param int    $id   The ID.
	 */
	private function object_text( string $kind, int $id ): string {
		return $kind . ':' . $id;
	}

	/**
	 * The name of a strategy.
	 *
	 * @param string $strategy A strategy word.
	 */
	private static function strategy_text( string $strategy ): string {
		return 'DESKTOP' === $strategy ? __( 'Desktop', 'magnero-seo' ) : __( 'Mobile', 'magnero-seo' );
	}

	/**
	 * The name of a category.
	 *
	 * @param string $category A category word.
	 */
	private static function category_text( string $category ): string {
		return match ( $category ) {
			'ACCESSIBILITY' => __( 'Accessibility', 'magnero-seo' ),
			'BEST_PRACTICES' => __( 'Best practices', 'magnero-seo' ),
			'SEO' => __( 'SEO', 'magnero-seo' ),
			default => __( 'Performance', 'magnero-seo' ),
		};
	}

	/**
	 * The name of an endpoint.
	 *
	 * @param string $endpoint An endpoint word.
	 */
	private static function endpoint_text( string $endpoint ): string {
		return match ( $endpoint ) {
			'inspection' => __( 'URL Inspection', 'magnero-seo' ),
			'search' => __( 'Search Analytics', 'magnero-seo' ),
			default => __( 'PageSpeed', 'magnero-seo' ),
		};
	}

	/**
	 * The state of a job.
	 *
	 * @param string $state A state word.
	 */
	private static function job_state_text( string $state ): string {
		return match ( $state ) {
			'active' => __( 'Running or waiting', 'magnero-seo' ),
			'done' => __( 'Done', 'magnero-seo' ),
			'partial' => __( 'Partly done', 'magnero-seo' ),
			'failed' => __( 'Failed', 'magnero-seo' ),
			'cancelled' => __( 'Cancelled', 'magnero-seo' ),
			default => $state,
		};
	}

	/**
	 * The sentence for a field or an object that was refused.
	 *
	 * @param string $field The detail word of the answer.
	 */
	private static function invalid_message( string $field ): string {
		return match ( $field ) {
			'confirm' => __( 'Tick the box to confirm.', 'magnero-seo' ),
			'key' => __( 'The key has not the shape of a PageSpeed API key (16 to 128 letters, digits, hyphens or underscores). Nothing was stored.', 'magnero-seo' ),
			'disclosure' => __( 'Accept the PageSpeed disclosure before switching PageSpeed on.', 'magnero-seo' ),
			'schedule_needs_family' => __( 'A schedule can be switched on only while its tool is on.', 'magnero-seo' ),
			'schedule_needs_key_and_url' => __( 'The PageSpeed schedule needs a stored key and a configured address.', 'magnero-seo' ),
			'schedule' => __( 'The schedule is not valid (the interval, the strategies or the categories).', 'magnero-seo' ),
			'query' => __( 'The query is empty, too long (200 characters) or holds characters that are not allowed.', 'magnero-seo' ),
			'page' => __( 'The page is not an exact public address of this kind of site (see the rules above).', 'magnero-seo' ),
			'device' => __( 'The device is not one of desktop, mobile or tablet.', 'magnero-seo' ),
			'country' => __( 'The country is not three letters.', 'magnero-seo' ),
			'search_type' => __( 'The search type is not web, image, video or news.', 'magnero-seo' ),
			'days' => __( 'The window is not 7, 14, 28 or 90 days.', 'magnero-seo' ),
			'limit' => __( 'The limit is reached: 500 watched keywords or 20 configured addresses. Nothing was added.', 'magnero-seo' ),
			'duplicate' => __( 'It exists already (the same scope).', 'magnero-seo' ),
			'too_many' => __( 'That is too many objects at once. Nothing was queued.', 'magnero-seo' ),
			'nothing' => __( 'Nothing to do.', 'magnero-seo' ),
			'object' => __( 'The object is not valid.', 'magnero-seo' ),
			'strategies' => __( 'Choose mobile, desktop or both.', 'magnero-seo' ),
			'categories' => __( 'Choose at least one category.', 'magnero-seo' ),
			'no_key' => __( 'No key is stored.', 'magnero-seo' ),
			'not_locked' => __( 'The stored key opens, or it is locked in a way that cannot be discarded.', 'magnero-seo' ),
			'what' => __( 'Choose what to remove.', 'magnero-seo' ),
			default => self::word_text( $field, __( 'The request was refused. Nothing was changed.', 'magnero-seo' ) ),
		};
	}

	/**
	 * The sentence for a key store that cannot be opened.
	 *
	 * @param string $state The state word of the store.
	 */
	private static function locked_message( string $state ): string {
		return match ( $state ) {
			'no_key' => __( 'The key store is locked: no encryption key is available. Define MAGNERO_SEO_SECRET_KEY or the six salts in wp-config.php.', 'magnero-seo' ),
			'key_changed' => __( 'The stored key was encrypted with a different server key or for another site address. Put the previous one back to unlock it; nothing was changed or deleted.', 'magnero-seo' ),
			'corrupt' => __( 'The stored key is damaged and cannot be opened. It was left as it is.', 'magnero-seo' ),
			'newer' => __( 'The stored key was written by a newer version of this plugin. It was left as it is.', 'magnero-seo' ),
			'no_cipher' => __( 'This PHP has no libsodium, so the key cannot be stored.', 'magnero-seo' ),
			default => __( 'The key store cannot be used right now. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * The counters of an answer as one short query value: "name.number" pairs joined by commas.
	 *
	 * @param array<string, mixed> $data The data of the answer.
	 */
	private static function counts_to_query( array $data ): string {
		$pairs = array();

		foreach ( array( 'queued', 'already_waiting', 'would_queue', 'processed' ) as $name ) {
			if ( isset( $data[ $name ] ) && is_int( $data[ $name ] ) && $data[ $name ] >= 0 ) {
				$pairs[] = $name . '.' . $data[ $name ];
			}
		}

		if ( isset( $data['refused'] ) && is_array( $data['refused'] ) ) {
			$pairs[] = 'refused.' . count( $data['refused'] );
		}

		// The units of a run that were executed and NOT recorded by the queue (the run lost its place, the job or the unit was cancelled, changed or taken over, or the queue could not be written): a run
		// is never told as all done while one of these is above zero.
		$run = isset( $data['counts'] ) && is_array( $data['counts'] ) ? $data['counts'] : array();

		foreach ( array( 'lease_lost', 'discarded', 'unsettled' ) as $name ) {
			if ( isset( $run[ $name ] ) && is_int( $run[ $name ] ) && $run[ $name ] > 0 ) {
				$pairs[] = $name . '.' . $run[ $name ];
			}
		}

		return implode( ',', $pairs );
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

		return array_slice( $out, 0, 8, true );
	}

	/**
	 * The sentence of a list of counters.
	 *
	 * @param array<string, int> $counts The counters.
	 */
	private static function counts_text( array $counts ): string {
		$known = array(
			'queued'          => __( 'queued', 'magnero-seo' ),
			'already_waiting' => __( 'already waiting', 'magnero-seo' ),
			'would_queue'     => __( 'would be queued', 'magnero-seo' ),
			'processed'       => __( 'processed', 'magnero-seo' ),
			'refused'         => __( 'refused', 'magnero-seo' ),
			'lease_lost'      => __( 'run but not recorded (the run lost its place)', 'magnero-seo' ),
			'discarded'       => __( 'run but not recorded (the job or the unit was cancelled, changed or taken over)', 'magnero-seo' ),
			'unsettled'       => __( 'run but not recorded (the queue could not be written)', 'magnero-seo' ),
		);
		$parts = array();

		foreach ( $counts as $name => $count ) {
			if ( isset( $known[ $name ] ) ) {
				$parts[] = $known[ $name ] . ': ' . number_format_i18n( $count );
			}
		}

		return implode( '; ', $parts );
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
	 * @param string $operation The operation whose nonce handle() accepted.
	 * @return array<array-key, mixed>
	 */
	private function posted_fields( string $operation ): array {
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $operation ) ) {
			return array();
		}

		// Tags are stripped while percent-encoding (e.g. inspected/watched URLs) and line breaks stay intact; the service judges every field strictly.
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
	 * One field of the posted array as a fixed word (letters, digits, underscores and hyphens); empty when it is anything else.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 */
	private function word_of( array $input, string $key ): string {
		$text = $this->text_of( $input, $key );

		return 1 === preg_match( '/^[A-Za-z0-9_-]{1,40}$/D', $text ) ? $text : '';
	}

	/**
	 * One field of the posted array as a list of fixed words.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 * @return list<string>
	 */
	private function words_of( array $input, string $key ): array {
		$list  = is_array( $input[ $key ] ?? null ) ? $input[ $key ] : array();
		$words = array();

		foreach ( $list as $word ) {
			if ( is_string( $word ) && 1 === preg_match( '/^[A-Z_]{1,20}$/D', $word ) ) {
				$words[] = $word;
			}
		}

		return array_values( array_unique( $words ) );
	}

	/**
	 * One field of the posted array as a whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 */
	private function number_of( array $input, string $key ): int {
		return 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $this->text_of( $input, $key ) ) ? (int) $this->text_of( $input, $key ) : 0;
	}

	/**
	 * One posted whole number from zero up (outside the posted array); zero when it is missing or not plain digits.
	 *
	 * @param string $key       The name of the field.
	 * @param string $operation The operation whose nonce handle() accepted.
	 */
	private function posted_number( string $key, string $operation ): int {
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $operation ) ) {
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
	 * A whole number of the query string, zero when it is missing or not plain digits.
	 *
	 * @param string $key The query word.
	 */
	private function query_number( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the number selects which stored rows are shown and changes nothing.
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
}
