<?php
/**
 * The "Google Search Console" row of the Sitemap screen: the last submission, Google's own view of the sitemap, the "Submit to Google" button and the automatic submission.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\Route;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerSitemaps;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerSitemapStore;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use Throwable;
use WP_Rewrite;

/**
 * The admin layer of the sitemap submission to Search Console (BrokerSitemaps owns every decision and every request; this class owns the HTML, the nonces, the request reading and the redirects). It adds one row to the
 * settings table of the Sitemap screen through a hook of the screen (ROW_HOOK) and prints the empty forms its buttons point at after the settings form (FORMS_HOOK), because a form cannot sit inside the settings form.
 *
 * Who sees it: a person who may manage the connections (the same right that connects Google). Nobody else sees the row or can post its form.
 *
 * What it shows, from local state only: the property, the last result and the automatic switch. What Google says about the sitemap (when it was submitted and read, errors, warnings) is read live, one signed request, ONLY when
 * the person asks ("Check status in Google": a link with its own nonce) or right after a submission; the page of the screen never waits for the broker on its own.
 *
 * The address that is submitted is never read from a request: it is the address of the sitemap index of this site, made here from the site's own settings (Route::index()), and the broker judges it again.
 *
 * Automatic submission. On an admin screen of this plugin, for such a person, when an automatic submission is due (BrokerSitemaps::due(): the switch is on, the account allowed it and the address is not the one that was last
 * reached), the submission runs at the end of that request, after the page was sent (on servers that can finish the response first, the person does not wait for it). It runs only in a request of a logged-in person (the key of
 * the site signs for that person), so it happens the next time such a person opens a screen of the plugin after the property was chosen or the address changed.
 */
final class SitemapGooglePanel {

	/**
	 * The admin-post action of the forms, also the prefix of their nonces.
	 */
	public const ACTION = 'magneroseo_sitemap_gsc';

	/**
	 * The hook of the Sitemap screen that prints the row (inside its settings table).
	 */
	public const ROW_HOOK = 'magneroseo_sitemap_gsc_row';

	/**
	 * The hook of the Sitemap screen that prints the forms the buttons of the row point at (after, and outside, the settings form).
	 */
	public const FORMS_HOOK = 'magneroseo_sitemap_gsc_forms';

	/**
	 * The query argument that carries the result word of the last change.
	 */
	private const DONE_RESULT = 'magneroseo_sitemap_gsc_result';

	/**
	 * The query argument that asks for the live read of Google's view (its value is a nonce).
	 */
	private const CHECK = 'magneroseo_sitemap_gsc_check';

	/**
	 * The three changes a form may ask for.
	 */
	private const OPERATIONS = array( 'submit', 'auto_on', 'auto_off' );

	/**
	 * The closed list of result words of the query argument.
	 */
	private const RESULTS = array(
		'submitted',
		'auto_on',
		'auto_off',
		'reconnect',
		'address_refused',
		'forbidden',
		'not_connected',
		'needs_reconnect',
		'not_granted',
		'property_missing',
		'quota',
		'unavailable',
		'google_error',
		'auth_expired',
		'disabled',
		'malformed',
		'stale',
		'blocked',
		'invalid',
		'failed',
		'conflict',
	);

	/**
	 * The forms the buttons of this print point at.
	 *
	 * @var array<string, true>
	 */
	private array $aux = array();

	/**
	 * Creates the panel; reads, asks and writes nothing.
	 *
	 * @param BrokerSitemaps|null $service The sitemap submission service of the broker parts, none when the facade has none.
	 * @param Closure             $address function (): string, the address of the sitemap index of this site as the Sitemap screen shows it, the empty text while there is none (see address_from()).
	 * @param Closure|null        $can     function (): bool, whether the current person may manage the connections.
	 */
	public function __construct( private readonly ?BrokerSitemaps $service, private readonly Closure $address, private readonly ?Closure $can = null ) {
	}

	/**
	 * The closure that makes the address of the sitemap index of this site, exactly as the Sitemap screen shows it: only while the sitemap is on, the site is visible to search engines and no other SEO plugin is in charge,
	 * from the home address of the site and its permalink setting (Route::index()); the empty text otherwise.
	 *
	 * @param SettingsRepository $settings  The settings of the product (the sitemap switch).
	 * @param PluginInspector    $inspector Who owns the front end (another SEO plugin may).
	 */
	public static function address_from( SettingsRepository $settings, PluginInspector $inspector ): Closure {
		return static function () use ( $settings, $inspector ): string {
			global $wp_rewrite;

			if ( ! $settings->get()->sitemap_enabled() || ! (bool) get_option( 'blog_public' ) || ! $inspector->owns_frontend() ) {
				return '';
			}

			try {
				return Route::index()->url( home_url( '/' ), $wp_rewrite instanceof WP_Rewrite && $wp_rewrite->using_permalinks() );
			} catch ( InvalidArgumentException ) {
				return '';
			}
		};
	}

	/**
	 * Hooks the form target, the row, its forms and the automatic submission. Nothing is sent and nothing is written here.
	 */
	public function register(): void {
		if ( null === $this->service ) {
			return;
		}

		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( self::ROW_HOOK, array( $this, 'render_row' ) );
		add_action( self::FORMS_HOOK, array( $this, 'render_forms' ) );
		add_action( 'admin_init', array( $this, 'maybe_submit_automatically' ) );
	}

	/**
	 * The address of the sitemap index of this site as the sitemap screen shows it, or the empty text while there is none (the sitemap is off, the site is hidden from search engines, or another SEO plugin is in charge).
	 */
	public function address(): string {
		try {
			$address = ( $this->address )();
		} catch ( Throwable ) {
			return '';
		}

		return is_string( $address ) ? $address : '';
	}

	// ---------------------------------------------------------------- the form target

	/**
	 * The form target: POST only, the right, the operation, its nonce, the closed body, then the one call of BrokerSitemaps and a fixed redirect with the result word.
	 */
	public function handle(): void {
		if ( null === $this->service || true !== $this->permitted() ) {
			wp_die( esc_html__( 'You are not allowed to manage the connections.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		// The word only picks which nonce to check; it is matched against the fixed list, and nothing else is read before check_admin_referer() below.
		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';

		if ( ! in_array( $operation, self::OPERATIONS, true ) ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( self::ACTION . '_' . $operation );

		// The body is exactly what the form sends: the action, the operation and the nonce, nothing else.
		$keys = array_keys( $_POST );

		sort( $keys );

		if ( array( '_wpnonce', 'action', 'operation' ) !== $keys ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 400 ) );
		}

		if ( 'auto_on' === $operation || 'auto_off' === $operation ) {
			$result = $this->service->set_auto( 'auto_on' === $operation );
			$word   = 'ok' === $result ? $operation : ( 'forbidden' === $result ? 'forbidden' : 'conflict' );
		} else {
			$address = $this->address();
			$word    = '' === $address ? 'invalid' : $this->service->submit( $address );
		}

		$this->back( $word );
	}

	/**
	 * The automatic submission, hooked on admin_init: on a screen of this plugin, for a person who may manage the connections, when it is due, the submission is queued for the end of the request.
	 */
	public function maybe_submit_automatically(): void {
		if ( null === $this->service || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the page word decides whether a screen of this plugin is open; nothing is changed by it.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( 'GET' !== $method || ! str_starts_with( $page, AdminNavigation::SLUG_PREFIX ) || true !== $this->permitted() ) {
			return;
		}

		$address = $this->address();

		if ( '' === $address || true !== $this->service->due( $address ) ) {
			return;
		}

		$service = $this->service;

		add_action(
			'shutdown',
			static function () use ( $service, $address ): void {
				// The page has been sent by now: finish the response first where the server can, so the person does not wait for the broker.
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
				}

				$service->submit( $address, true );
			}
		);
	}

	// ---------------------------------------------------------------- the row

	/**
	 * Prints the row (a table row of the settings table of the Sitemap screen). Nothing is printed for a person who may not manage the connections, or while the record cannot be read.
	 */
	public function render_row(): void {
		$state = null === $this->service || true !== $this->permitted() ? null : $this->service->state();

		if ( null === $state ) {
			return;
		}

		echo '<tr id="magneroseo-sitemap-google"><th scope="row">' . esc_html__( 'Google Search Console', 'magnero-seo' ) . '</th><td>';

		$done = self::done();

		if ( null !== $done ) {
			echo '<div class="notice ' . ( in_array( $done, array( 'submitted', 'auto_on', 'auto_off' ), true ) ? 'notice-success' : 'notice-error' ) . ' inline"><p>' . esc_html( self::message( $done ) ) . '</p></div>';
		}

		$address = $this->address();

		if ( ! $state['linked'] ) {
			echo '<p class="description">' . esc_html__( 'Connect your Google account and choose a Search Console property to send this sitemap to Google.', 'magnero-seo' ) . ' <a class="magneroseo-link" href="' . esc_url( BrokerLinkPanel::screen_url( BrokerConnectionPanel::CONNECTIONS ) ) . '">' . esc_html__( 'Open the Google connection', 'magnero-seo' ) . '</a></p>';
		} elseif ( '' === $address ) {
			echo '<p class="description">' . esc_html__( 'The address is shown here while the sitemap is on, the site is visible to search engines and no other SEO plugin is in charge.', 'magnero-seo' ) . '</p>';
		} else {
			$this->render_linked( $state, $address, $done );
		}

		echo '</td></tr>';
	}

	/**
	 * Prints the forms the buttons of the row point at: each is empty, hidden and has its own nonce.
	 */
	public function render_forms(): void {
		foreach ( array_keys( $this->aux ) as $operation ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( self::form_id( $operation ) ) . '" class="magneroseo-aux-form" hidden data-magneroseo-nodirty>';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" />';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION . '_' . $operation ) ) . '" />';
			echo '</form>';
		}

		$this->aux = array();
	}

	/**
	 * The fixed sentence of a result word.
	 *
	 * @param string $result The result word (anything outside the closed list gets the sentence of a failure).
	 */
	public static function message( string $result ): string {
		return match ( $result ) {
			'submitted' => __( 'The sitemap was sent to Google Search Console.', 'magnero-seo' ),
			'auto_on' => __( 'The sitemap will be sent to Google automatically.', 'magnero-seo' ),
			'auto_off' => __( 'The sitemap will not be sent to Google automatically.', 'magnero-seo' ),
			'reconnect' => __( 'Google did not allow sitemaps to be sent. Reconnect your Google account to allow sitemap submission.', 'magnero-seo' ),
			'address_refused' => __( 'Google Search Console cannot take this sitemap address. It must be the sitemap of this site, inside the chosen property.', 'magnero-seo' ),
			'forbidden' => __( 'You are not allowed to manage the connections.', 'magnero-seo' ),
			'not_connected' => __( 'No Search Console property is chosen for this site yet.', 'magnero-seo' ),
			'needs_reconnect' => __( 'The Google connection must be renewed first. Reconnect your Google account.', 'magnero-seo' ),
			'not_granted' => __( 'The Google account did not allow access to Search Console.', 'magnero-seo' ),
			'property_missing' => __( 'The chosen Search Console property is no longer available to this Google account.', 'magnero-seo' ),
			'quota' => __( 'Google or the connection service asked to wait. Try again in a few minutes.', 'magnero-seo' ),
			'unavailable', 'google_error' => __( 'Google or the connection service could not be reached. Nothing was changed; try again later.', 'magnero-seo' ),
			'auth_expired' => __( 'The request could not be verified. Check the clock of the server and try again.', 'magnero-seo' ),
			'disabled' => __( 'The Google connection is switched off.', 'magnero-seo' ),
			'conflict' => __( 'The setting changed while this was running. Reload the page and try again.', 'magnero-seo' ),
			default => __( 'The sitemap could not be sent. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the content of the row for a connected site with a sitemap address.
	 *
	 * @param array<string, mixed> $state   What the row shows (BrokerSitemaps::state()).
	 * @param string               $address The address of the sitemap index.
	 * @param string|null          $done    The result word of the last change, if any.
	 *
	 * @phpstan-param array{linked: bool, property: string|null, write: bool|null, auto: bool, last: array{address: string, at: int, code: string}|null} $state
	 */
	private function render_linked( array $state, string $address, ?string $done ): void {
		if ( null !== $state['property'] ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: the Search Console property, for example sc-domain:example.com */
					__( 'Property: %s', 'magnero-seo' ),
					$state['property']
				)
			) . '</p>';
		}

		if ( false === $state['write'] || 'reconnect' === $done ) {
			echo '<p class="description">' . esc_html__( 'Your Google connection may read Search Console but may not send sitemaps.', 'magnero-seo' ) . ' <a class="magneroseo-link" href="' . esc_url( BrokerLinkPanel::screen_url( BrokerConnectionPanel::CONNECTIONS ) ) . '">' . esc_html__( 'Reconnect to allow sitemap submission', 'magnero-seo' ) . '</a></p>';
		} else {
			echo '<p><button type="submit" form="' . esc_attr( $this->aux_form( 'submit' ) ) . '" class="button">' . esc_html__( 'Submit to Google', 'magnero-seo' ) . '</button> ';
			echo '<a class="button-link" href="' . esc_url( add_query_arg( array( self::CHECK => wp_create_nonce( self::ACTION . '_check' ) ), self::screen_url() ) ) . '">' . esc_html__( 'Check status in Google', 'magnero-seo' ) . '</a></p>';
		}

		$last = $state['last'];

		if ( null !== $last ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: date and time, 2: what came of it */
					__( 'Last attempt from here: %1$s. %2$s', 'magnero-seo' ),
					self::time( $last['at'] ),
					BrokerSitemapStore::SUBMITTED === $last['code'] ? __( 'The sitemap was sent.', 'magnero-seo' ) : self::message( $last['code'] )
				)
			) . '</p>';
		}

		if ( 'submitted' === $done || $this->check_asked() ) {
			$this->render_listing();
		}

		echo '<p class="description">' . esc_html( $state['auto'] ? __( 'The sitemap is sent to Google automatically: once after the property is chosen, and again when the sitemap address changes.', 'magnero-seo' ) : __( 'The sitemap is not sent to Google automatically.', 'magnero-seo' ) ) . ' ';
		echo '<button type="submit" form="' . esc_attr( $this->aux_form( $state['auto'] ? 'auto_off' : 'auto_on' ) ) . '" class="magneroseo-link-button">' . esc_html( $state['auto'] ? __( 'Turn it off', 'magnero-seo' ) : __( 'Turn it on', 'magnero-seo' ) ) . '</button></p>';
	}

	/**
	 * Reads Google's view of the sitemaps of this site (one signed request) and prints it.
	 */
	private function render_listing(): void {
		if ( null === $this->service ) {
			return;
		}

		$read = $this->service->listing();

		if ( 'ok' !== $read['result'] ) {
			echo '<p class="description">' . esc_html( self::message( $read['result'] ) ) . '</p>';

			return;
		}

		if ( array() === $read['sitemaps'] ) {
			echo '<p class="description">' . esc_html__( 'Google Search Console lists no sitemap of this site yet.', 'magnero-seo' ) . '</p>';

			return;
		}

		echo '<table class="widefat striped" role="presentation"><thead><tr><th scope="col">' . esc_html__( 'Address', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Submitted', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Read by Google', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Status', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $read['sitemaps'] as $item ) {
			$status = array();

			if ( $item['pending'] ) {
				$status[] = __( 'Waiting for Google', 'magnero-seo' );
			}

			if ( $item['errors'] > 0 ) {
				/* translators: %d: the number of errors Google found in the sitemap */
				$status[] = sprintf( __( 'Errors: %d', 'magnero-seo' ), $item['errors'] );
			}

			if ( $item['warnings'] > 0 ) {
				/* translators: %d: the number of warnings Google found in the sitemap */
				$status[] = sprintf( __( 'Warnings: %d', 'magnero-seo' ), $item['warnings'] );
			}

			if ( array() === $status ) {
				$status[] = null === $item['last_downloaded'] ? __( 'Not read yet', 'magnero-seo' ) : __( 'No problems found', 'magnero-seo' );
			}

			echo '<tr><td>' . esc_html( $item['path'] ) . '</td><td>' . esc_html( null === $item['last_submitted'] ? __( 'Not yet', 'magnero-seo' ) : self::time( $item['last_submitted'] ) ) . '</td><td>' . esc_html( null === $item['last_downloaded'] ? __( 'Not yet', 'magnero-seo' ) : self::time( $item['last_downloaded'] ) ) . '</td><td>' . esc_html( implode( ', ', $status ) ) . '</td></tr>';
		}

		echo '</tbody></table>';
	}

	// ---------------------------------------------------------------- small parts

	/**
	 * Whether the current person may manage the connections now.
	 *
	 * @phpstan-impure
	 */
	private function permitted(): bool {
		return null !== $this->can && true === ( $this->can )();
	}

	/**
	 * Whether the person asked for the live read of Google's view with a valid link (navigation only; nothing is changed by it).
	 */
	private function check_asked(): bool {
		$value = isset( $_GET[ self::CHECK ] ) && is_string( $_GET[ self::CHECK ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::CHECK ] ) ) : '';

		return '' !== $value && false !== wp_verify_nonce( $value, self::ACTION . '_check' );
	}

	/**
	 * The result word of the last change from the query string (navigation only: it picks a fixed sentence and changes nothing), or null.
	 */
	private static function done(): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the word is compared with a closed list and only picks a fixed sentence.
		$word = isset( $_GET[ self::DONE_RESULT ] ) && is_string( $_GET[ self::DONE_RESULT ] ) ? sanitize_key( wp_unslash( $_GET[ self::DONE_RESULT ] ) ) : '';

		return in_array( $word, self::RESULTS, true ) ? $word : null;
	}

	/**
	 * The address of the Sitemap screen.
	 */
	private static function screen_url(): string {
		return add_query_arg( array( 'page' => AdminNavigation::SLUG_PREFIX . 'sitemaps' ), admin_url( 'admin.php' ) );
	}

	/**
	 * Sends the browser back to the Sitemap screen with the result word and ends the request.
	 *
	 * @param string $word The result word (anything outside the closed list is "failed").
	 */
	private function back( string $word ): never {
		wp_safe_redirect( add_query_arg( array( self::DONE_RESULT => in_array( $word, self::RESULTS, true ) ? $word : 'failed' ), self::screen_url() ) . '#magneroseo-sitemap-google' );
		exit;
	}

	/**
	 * A time as the site shows times.
	 *
	 * @param int $at Unix seconds.
	 */
	private static function time( int $at ): string {
		$text = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $at );

		return is_string( $text ) ? $text : '';
	}

	/**
	 * The element id of the empty form of an operation (the target of the buttons that name it with the form attribute); the print of that form is noted.
	 *
	 * @param string $operation The operation.
	 */
	private function aux_form( string $operation ): string {
		$this->aux[ $operation ] = true;

		return self::form_id( $operation );
	}

	/**
	 * The element id of the empty form of an operation.
	 *
	 * @param string $operation The operation.
	 */
	private static function form_id( string $operation ): string {
		return 'magneroseo-sitemap-gsc-form-' . $operation;
	}
}
