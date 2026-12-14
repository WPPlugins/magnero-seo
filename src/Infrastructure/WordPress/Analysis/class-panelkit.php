<?php
/**
 * Small helpers shared by the analysis, links and audit panels.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

/**
 * Request and output helpers of the three panels: reading query arguments without touching $_GET, the one place that reads a posted
 * value, the capability and nonce check every handler starts with, addresses, notices, badges and pagination. A panel changes
 * nothing on a GET request; every change is a POST with a nonce and the manage_options capability (or the edit_post capability
 * of the post it changes).
 */
final class PanelKit {

	/**
	 * Query argument that carries the notice code after a form was handled.
	 */
	public const NOTICE_ARG = 'magneroseo-notice';

	/**
	 * The nonce action authorize() accepted in this request; posted() reads nothing before it is set.
	 */
	private static string $authorized = '';

	/**
	 * Notice codes: code => array(tone, text). Only these are ever shown, so a crafted address cannot print text.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function notices(): array {
		return array(
			'forbidden'            => array( 'error', __( 'You are not allowed to do that. Nothing was changed.', 'magnero-seo' ) ),
			'job_started'          => array( 'success', __( 'The job was started. It runs in small batches in the background; you can also run the next batch by hand.', 'magnero-seo' ) ),
			'job_already'          => array( 'warning', __( 'A job of this kind is already waiting or running.', 'magnero-seo' ) ),
			'job_invalid'          => array( 'error', __( 'The job could not be started because its settings were refused.', 'magnero-seo' ) ),
			'job_unsupported'      => array( 'error', __( 'This kind of job is not available.', 'magnero-seo' ) ),
			'job_blocked'          => array( 'error', __( 'The stored queue was written by a newer version of the plugin or is damaged, so nothing was changed.', 'magnero-seo' ) ),
			'job_failed'           => array( 'error', __( 'The change could not be saved because the queue was busy. Try again.', 'magnero-seo' ) ),
			'job_cancelled'        => array( 'success', __( 'The job was cancelled.', 'magnero-seo' ) ),
			'job_cancel_requested' => array( 'success', __( 'The job will stop after the batch that is running now.', 'magnero-seo' ) ),
			'job_unknown'          => array( 'error', __( 'That job no longer exists.', 'magnero-seo' ) ),
			'job_finished'         => array( 'warning', __( 'That job has already ended.', 'magnero-seo' ) ),
			'job_retried'          => array( 'success', __( 'The job continues from where it stopped.', 'magnero-seo' ) ),
			'job_not_failed'       => array( 'warning', __( 'Only a failed job can be retried.', 'magnero-seo' ) ),
			'job_retry_limit'      => array( 'error', __( 'This job was retried the most times allowed. Start a new job instead.', 'magnero-seo' ) ),
			'job_retry_active'     => array( 'warning', __( 'Another job of this kind is waiting or running.', 'magnero-seo' ) ),
			'tick_ran'             => array( 'success', __( 'One batch was run.', 'magnero-seo' ) ),
			'tick_idle'            => array( 'warning', __( 'There was nothing to run right now.', 'magnero-seo' ) ),
			'tick_busy'            => array( 'warning', __( 'Another batch is running right now. Nothing was changed.', 'magnero-seo' ) ),
			'tick_lost'            => array( 'warning', __( 'The batch took too long and was discarded; it will be repeated.', 'magnero-seo' ) ),
			'queue_reset'          => array( 'success', __( 'The damaged queue was cleared.', 'magnero-seo' ) ),
			'queue_not_damaged'    => array( 'warning', __( 'The stored queue is not damaged, so it was left as it is.', 'magnero-seo' ) ),
			'bad_request'          => array( 'error', __( 'The request was not understood. Nothing was changed.', 'magnero-seo' ) ),
			'focus_saved'          => array( 'success', __( 'The keyphrases were saved and the post was analysed again.', 'magnero-seo' ) ),
			'focus_cleared'        => array( 'success', __( 'The keyphrases were cleared.', 'magnero-seo' ) ),
			'focus_invalid'        => array( 'error', __( 'The keyphrases were refused; see the messages under the fields. Nothing was changed.', 'magnero-seo' ) ),
			'focus_forbidden'      => array( 'error', __( 'You are not allowed to edit that post.', 'magnero-seo' ) ),
			'focus_not_found'      => array( 'error', __( 'That post does not exist or is not analysed.', 'magnero-seo' ) ),
			'focus_blocked'        => array( 'error', __( 'The stored keyphrases were written by another version of the plugin, so nothing was changed.', 'magnero-seo' ) ),
			'focus_failed'         => array( 'error', __( 'The keyphrases could not be saved.', 'magnero-seo' ) ),
			'analyzed'             => array( 'success', __( 'The post was analysed.', 'magnero-seo' ) ),
			'analysis_skipped'     => array( 'warning', __( 'The post is not analysed (it must be published, without a password, of a supported type).', 'magnero-seo' ) ),
			'analysis_failed'      => array( 'error', __( 'The post could not be analysed.', 'magnero-seo' ) ),
			'ignored'              => array( 'success', __( 'The finding is ignored from now on.', 'magnero-seo' ) ),
			'unignored'            => array( 'success', __( 'The finding counts again.', 'magnero-seo' ) ),
			'ignore_full'          => array( 'error', __( 'The list of ignored findings is full. Remove some first.', 'magnero-seo' ) ),
			'ignore_failed'        => array( 'error', __( 'The ignore list could not be saved.', 'magnero-seo' ) ),
			'links_reindexed'      => array( 'success', __( 'The links of the post were read again.', 'magnero-seo' ) ),
			'links_skipped'        => array( 'warning', __( 'The post is not scanned (it must be published, without a password, of a supported type).', 'magnero-seo' ) ),
			'links_failed'         => array( 'error', __( 'The links of the post could not be read.', 'magnero-seo' ) ),
			'links_busy'           => array( 'warning', __( 'A batch of the queue or another scan is running right now, so the links of the post were not read. Nothing was changed; try again in a moment.', 'magnero-seo' ) ),
		);
	}

	/**
	 * A query argument of the current request as plain text, null when it is missing or not text. Read only.
	 *
	 * @param string $name Argument name.
	 */
	public static function query( string $name ): ?string {
		$query = wp_parse_url( add_query_arg( array() ), PHP_URL_QUERY );

		if ( ! is_string( $query ) ) {
			return null;
		}

		wp_parse_str( $query, $args );

		return isset( $args[ $name ] ) && is_string( $args[ $name ] ) ? $args[ $name ] : null;
	}

	/**
	 * A positive whole number from the query, a default for anything else (no sign, no decimals, no leading zero).
	 *
	 * @param string $name    Argument name.
	 * @param int    $fallback Value for a missing or malformed argument.
	 */
	public static function query_int( string $name, int $fallback = 0 ): int {
		$value = self::query( $name );

		return null !== $value && 1 === preg_match( '/^[1-9][0-9]{0,9}$/D', $value ) ? (int) $value : $fallback;
	}

	/**
	 * A word from a fixed list out of the query, the first of the list when the value is missing or not on it.
	 *
	 * @param string             $name    Argument name.
	 * @param array<int, string> $allowed Allowed values; the first is the default.
	 */
	public static function query_choice( string $name, array $allowed ): string {
		$value = self::query( $name );

		return null !== $value && in_array( $value, $allowed, true ) ? $value : $allowed[0];
	}

	/**
	 * A posted value exactly as sent, unslashed and not cleaned: the caller validates it strictly and refuses what is not exact.
	 * Every handler calls authorize() first.
	 *
	 * @param string $name Field name.
	 */
	public static function posted( string $name ): mixed {
		if ( '' === self::$authorized ) {
			return null;
		}

		// The nonce authorize() already accepted is checked again at the read; tags are stripped while percent-encoding (e.g. bulk-edited canonical/image URLs) and line breaks stay intact.
		check_admin_referer( self::$authorized );

		return isset( $_POST[ $name ] ) ? map_deep( wp_unslash( $_POST[ $name ] ), 'wp_strip_all_tags' ) : null;
	}

	/**
	 * A posted word from a fixed list, null for anything else.
	 *
	 * @param string             $name    Field name.
	 * @param array<int, string> $allowed Allowed values.
	 */
	public static function posted_choice( string $name, array $allowed ): ?string {
		$value = self::posted( $name );

		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : null;
	}

	/**
	 * A posted positive whole number, null unless it is exactly one (no sign, no decimals, no leading zero, no spaces).
	 *
	 * @param string $name Field name.
	 */
	public static function posted_int( string $name ): ?int {
		$value = self::posted( $name );

		return is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,9}$/D', $value ) ? (int) $value : null;
	}

	/**
	 * A posted checkbox: '1' is on, '0' or a missing field is off, anything else is null (refused).
	 *
	 * @param string $name Field name.
	 */
	public static function posted_flag( string $name ): ?bool {
		$value = self::posted( $name );

		if ( null === $value || '0' === $value ) {
			return false;
		}

		return '1' === $value ? true : null;
	}

	/**
	 * The start of every handler: the permission, then the method (a posted form only: 405 otherwise), then the nonce. All three must pass or the request ends.
	 *
	 * @param string $action  Nonce action.
	 * @param bool   $allowed Whether the current user has the permission this handler needs (from Gates).
	 */
	public static function authorize( string $action, bool $allowed ): void {
		if ( ! $allowed ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: every handler served here is a posted form.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && empty( $_POST ) ) ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( $action );

		self::$authorized = $action;
	}

	/**
	 * The address of a panel page with query arguments.
	 *
	 * @param string                    $slug Admin page slug.
	 * @param array<string, string|int> $args Query arguments.
	 */
	public static function url( string $slug, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Sends the browser back to a panel with a notice code, and ends the request.
	 *
	 * @param string                    $slug   Admin page slug.
	 * @param string                    $notice A key of notices().
	 * @param array<string, string|int> $args   Further query arguments.
	 */
	public static function back( string $slug, string $notice, array $args = array() ): never {
		wp_safe_redirect( self::url( $slug, array_merge( $args, array( self::NOTICE_ARG => $notice ) ) ) );
		exit;
	}

	/**
	 * Prints the notice of the current request, if its code is a known one.
	 */
	public static function print_notice(): void {
		$code    = self::query( self::NOTICE_ARG );
		$notices = self::notices();

		if ( null === $code || ! isset( $notices[ $code ] ) ) {
			return;
		}

		echo '<div class="notice notice-' . esc_attr( $notices[ $code ][0] ) . ' inline" role="status"><p>' . esc_html( $notices[ $code ][1] ) . '</p></div>';
	}

	/**
	 * Prints a badge.
	 *
	 * @param string $text Visible text.
	 * @param string $tone '', is-success, is-warning or is-danger.
	 */
	public static function print_badge( string $text, string $tone = '' ): void {
		echo '<span class="magneroseo-badge' . ( '' === $tone ? '' : ' ' . esc_attr( $tone ) ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Prints the hidden fields of a handled form: the action and the nonce (without an id, so several forms on one page stay valid).
	 *
	 * @param string $action Nonce and admin-post action.
	 */
	public static function print_form_fields( string $action ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
	}

	/**
	 * Prints the page links of a list.
	 *
	 * @param int                       $total    Number of items.
	 * @param int                       $per_page Items per page.
	 * @param int                       $page     Current page, 1-based.
	 * @param string                    $slug     Admin page slug.
	 * @param array<string, string|int> $args     Query arguments to keep.
	 */
	public static function print_pagination( int $total, int $per_page, int $page, string $slug, array $args ): void {
		$pages = max( 1, (int) ceil( $total / max( 1, $per_page ) ) );

		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', self::url( $slug, $args ) ),
				'format'    => '',
				'current'   => min( $page, $pages ),
				'total'     => $pages,
				'type'      => 'plain',
				'prev_text' => __( 'Previous', 'magnero-seo' ),
				'next_text' => __( 'Next', 'magnero-seo' ),
			)
		);

		$count = sprintf(
			/* translators: %s: number of items */
			_n( '%s item', '%s items', $total, 'magnero-seo' ),
			number_format_i18n( $total )
		);

		echo '<div class="tablenav"><div class="tablenav-pages"><span class="displaying-num">' . esc_html( $count ) . '</span> ' . ( is_string( $links ) ? wp_kses_post( $links ) : '' ) . '</div></div>';
	}

	/**
	 * A date and time in the site's own time zone and format.
	 *
	 * @param int $time Unix time, 0 for none.
	 */
	public static function time( int $time ): string {
		return $time < 1 ? '–' : wp_date( 'Y-m-d H:i', $time );
	}

	/**
	 * A short "x ago" or "in x" text.
	 *
	 * @param int $time Unix time.
	 * @param int $now  Unix time now.
	 */
	public static function relative( int $time, int $now ): string {
		$span = human_time_diff( $time, $now );

		return $time > $now
			/* translators: %s: a span such as "2 minutes" */
			? sprintf( __( 'in %s', 'magnero-seo' ), $span )
			/* translators: %s: a span such as "2 minutes" */
			: sprintf( __( '%s ago', 'magnero-seo' ), $span );
	}
}
