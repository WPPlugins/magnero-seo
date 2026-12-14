<?php
/**
 * The ads.txt form that sits with the AdSense publisher ID: the switch, the lines the administrator adds and the state of the address.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\AdsTxt\Limits;
use MagneroSEO\Domain\AdsTxt\Lines;
use MagneroSEO\Domain\AdsTxt\Status;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Tracking\Result;
use MagneroSEO\Infrastructure\WordPress\AdsTxt\Management;

/**
 * The content of the ads.txt part of the AdSense forms. It prints content only, inside the AdSense section of the visitor measurement panel (the Analytics screen), in the AdSense drawer of the manual setup card and in the
 * verification codes part of the setup wizard (the three places where the AdSense publisher ID is typed): showing it reads the stored choices and looks at the web root for a file, and nothing else; no address is requested
 * and nothing is written.
 *
 * It owns one form target, with its own nonce and the connections permission (administrators only: what is in the file decides which companies may sell the ads of the site). The form carries the revision of the stored
 * choices it was built from, read fresh for the very page that prints it, and the service refuses a change over another one (compare and swap). The text of the lines is checked as a whole by the service and is never
 * repaired: the answer of a refusal is shown in fixed words with the number of the first wrong line, and nothing is saved.
 *
 * What the section says is what is STORED and what the plugin does when WordPress is asked. "Served" is never a statement that the address reaches WordPress: a web server that answers the address itself, or a cache,
 * comes first, so the section links to the address and asks the person to look.
 */
final class AdsTxtPanel {

	/**
	 * The admin-post action of the change (it is also the nonce action).
	 */
	public const ACTION = TrackingPanel::ACTION . '_ads_txt';

	/**
	 * The name of the posted array that holds the fields.
	 */
	public const FIELD = self::ACTION . '_input';

	/**
	 * The query words of the notice after a change (that it was done, the refusal, its detail word and the number of the wrong line).
	 */
	private const DONE   = self::ACTION . '_done';
	private const ERROR  = self::ACTION . '_error';
	private const DETAIL = self::ACTION . '_detail';
	private const LINE   = self::ACTION . '_line';

	/**
	 * The key of the form kept for a refused save in the transient of the refused forms of a user (OwnedData::FORM_TRANSIENT_PREFIX).
	 */
	private const KEPT = 'ads_txt';

	/**
	 * Returns whether the current user may manage the file.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * The snapshot of the request, read once (false until it was read).
	 *
	 * @var array<string, mixed>|null|false
	 */
	private array|null|false $snapshot = false;

	/**
	 * The form a refused save left behind, read once for the request (false until it was looked for): the switch and the text exactly as they were typed.
	 *
	 * @var array{enabled: bool, extra: string}|null|false
	 */
	private array|null|false $kept = false;

	/**
	 * Creates the panel.
	 *
	 * @param Management   $management The service that makes every change and every read.
	 * @param Closure|null $can        Returns whether the current user may manage the file (the connections permission); manage_options when none is given.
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
	 * The sentence for the answer of a call.
	 *
	 * @param string $code   A code of Result.
	 * @param string $detail Its detail word.
	 * @param int    $line   The number of the wrong line, 0 for none.
	 */
	public static function message( string $code, string $detail = '', int $line = 0 ): string {
		return match ( $code ) {
			Result::FORBIDDEN => __( 'You are not allowed to do that.', 'magnero-seo' ),
			Result::INVALID => self::invalid_text( $detail, $line ),
			Result::STALE => __( 'The ads.txt settings were changed after this form was opened, so nothing was saved. Reload the screen and make the change again.', 'magnero-seo' ),
			Result::BLOCKED => __( 'The stored ads.txt settings were written by a newer version of this plugin, or they are damaged. Nothing was changed.', 'magnero-seo' ),
			default => __( 'The ads.txt settings could not be stored. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * The words that say in a list whether the plugin answers for ads.txt: "Not set up" while the part is not used, otherwise what the state is. Null when the person may not manage the file.
	 */
	public function summary(): ?string {
		$snapshot = $this->read();

		if ( null === $snapshot ) {
			return null;
		}

		return self::blocked( $snapshot ) ? __( 'Cannot be used', 'magnero-seo' ) : self::status_label( (string) $snapshot['status'], (string) $snapshot['file'] );
	}

	/**
	 * Whether a notice of a request that came back to this screen is waiting (the drawer that holds the form then opens).
	 */
	public function owns_notice(): bool {
		return '' !== $this->query_word( self::DONE ) || '' !== $this->query_word( self::ERROR );
	}

	/**
	 * Prints the part: the state, the line for the saved publisher ID, the warning when a file of the server exists, and the form.
	 *
	 * @param string $place Where the form returns to: AdminNavigation::CONNECTIONS_RETURN (the manual setup card), AdminNavigation::SETUP_RETURN (the setup wizard) or an empty text (the Analytics screen).
	 */
	public function render( string $place = '' ): void {
		$snapshot = $this->read();

		if ( null === $snapshot ) {
			return;
		}

		$place = AdminNavigation::CONNECTIONS_RETURN === $place || AdminNavigation::SETUP_RETURN === $place ? $place : '';
		$id    = 'magneroseo-ads-txt' . ( '' === $place ? '' : '-' . $place );
		$state = (string) $snapshot['state'];
		$file  = (string) $snapshot['file'];

		echo '<div class="magneroseo-ads-txt" id="' . esc_attr( $id ) . '"><h5>' . esc_html__( 'ads.txt', 'magnero-seo' ) . '</h5>';
		echo '<p class="description">' . esc_html__( 'The file that tells ad buyers which companies may sell the ads of your site. Magnero SEO can answer the address /ads.txt for you, without writing any file: it holds the Google AdSense line for the publisher ID above plus the lines you add here.', 'magnero-seo' ) . '</p>';

		$this->render_notice();

		if ( self::blocked( $snapshot ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div></div>';

			return;
		}

		$line = (string) $snapshot['line'];

		echo '<dl class="magneroseo-facts"><dt>' . esc_html__( 'State', 'magnero-seo' ) . '</dt><dd><span class="magneroseo-badge ' . esc_attr( Status::SERVING === $snapshot['status'] ? 'is-success' : 'is-neutral' ) . '">' . esc_html( self::status_label( (string) $snapshot['status'], $file ) ) . '</span></dd>';
		echo '<dt>' . esc_html__( 'The Google AdSense line', 'magnero-seo' ) . '</dt><dd><code>' . esc_html( '' === $line ? 'google.com, pub-…, DIRECT, f08c47fec0942fa0' : $line ) . '</code>';

		if ( '' === $line ) {
			echo '<br /><span class="description">' . esc_html__( 'Save your AdSense publisher ID above and its line appears here.', 'magnero-seo' ) . '</span>';
		}

		echo '</dd></dl>';

		if ( Status::FILE_PRESENT === $file ) {
			echo '<p class="magneroseo-note" data-state="warning" id="' . esc_attr( $id . '-file' ) . '">' . esc_html__( 'A file named ads.txt already exists in your web root. The server answers it before WordPress runs, so Magnero SEO cannot serve its own file at that address, and it never reads, changes or removes yours. Make sure your file holds the Google AdSense line above, or remove the file to let Magnero SEO answer.', 'magnero-seo' ) . '</p>';
		}

		if ( ! $snapshot['at_root'] ) {
			echo '<p class="magneroseo-note" data-state="warning" id="' . esc_attr( $id . '-root' ) . '">' . esc_html__( 'The address of this site has a folder in it, and an ads.txt file is read from the root of a domain, so Magnero SEO answers nothing at /ads.txt for this site.', 'magnero-seo' ) . '</p>';
		}

		// After a refusal the form shows what was typed, so that the number of the wrong line in the notice points at a line the person can see.
		$typed   = $this->recall();
		$enabled = null === $typed ? true === $snapshot['enabled'] : $typed['enabled'];
		$extra   = null === $typed ? (string) $snapshot['extra'] : $typed['extra'];

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( $place, (int) $snapshot['revision'] );
		echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[enabled]" value="1"' . checked( $enabled, true, false ) . ' /> ' . esc_html__( 'Let Magnero SEO answer /ads.txt (no file is written)', 'magnero-seo' ) . '</label></p>';
		echo '<p><label for="' . esc_attr( $id . '-extra' ) . '">' . esc_html__( 'Other lines for ads.txt (optional)', 'magnero-seo' ) . '</label><br /><textarea class="large-text code" rows="6" id="' . esc_attr( $id . '-extra' ) . '" name="' . esc_attr( self::FIELD ) . '[extra]" spellcheck="false" autocomplete="off">' . esc_textarea( self::with_leading_break( $extra ) ) . '</textarea></p>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: the most lines, 2: the most kilobytes */
				__( 'One record per line: advertising system, account ID, DIRECT or RESELLER and, optionally, the certification authority ID, for example "example.com, 12345, RESELLER, abc123". A line that starts with # is a comment, and variables such as CONTACT=… are allowed. The AdSense line is added for you, so do not repeat it. At most %1$d lines and %2$d KB; anything that looks like markup is refused.', 'magnero-seo' ),
				Limits::EXTRA_LINES,
				(int) ( Limits::EXTRA_BYTES / 1024 )
			)
		) . '</p>';
		echo '<p class="description">' . esc_html__( 'The file is plain text and a cache may keep it for up to an hour. This only says what Magnero SEO answers: a server or a cache in front of WordPress can still answer first, so open the address and look.', 'magnero-seo' ) . ' <a href="' . esc_url( (string) $snapshot['address'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open /ads.txt', 'magnero-seo' ) . '</a></p>';
		echo '<p class="magneroseo-actions">';
		submit_button( __( 'Save ads.txt', 'magnero-seo' ), 'secondary', 'submit', false, '' === $place ? array() : array( 'id' => $id . '-save' ) );
		echo '</p></form></div>';
	}

	/**
	 * The form target: checks the capability and the nonce, then makes the one change and goes back to the screen.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage ads.txt.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Method check precedes nonce verification.
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		$input  = $this->posted_fields();
		$extra  = is_string( $input['extra'] ?? null ) ? $input['extra'] : '';
		$result = $this->management->save( isset( $input['enabled'] ), $extra, $this->posted_number( 'revision' ) );

		// A refused save keeps what was typed for two minutes (one user, dropped as soon as the screen shows it), so that nothing has to be typed again and the wrong line can be found.
		if ( ! $result->ok() && Result::NOTHING !== $result->code && strlen( $extra ) <= Limits::EXTRA_BYTES * 2 ) {
			set_transient(
				OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id(),
				array(
					self::KEPT => array(
						'enabled' => isset( $input['enabled'] ),
						'extra'   => $extra,
					),
				),
				120
			);
		}

		$this->back( $result );
	}

	/**
	 * The form a refused save left behind, for the screen the browser was sent back to with the refusal; null when none was kept. It is deleted as it is read, so opening the screen again shows the stored lines.
	 *
	 * @return array{enabled: bool, extra: string}|null
	 */
	private function recall(): ?array {
		if ( false !== $this->kept ) {
			return $this->kept;
		}

		$this->kept = null;

		if ( '' === $this->query_word( self::ERROR ) ) {
			return null;
		}

		$key   = OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id();
		$found = get_transient( $key );

		if ( ! is_array( $found ) || ! is_array( $found[ self::KEPT ] ?? null ) ) {
			return null;
		}

		delete_transient( $key );

		$form = $found[ self::KEPT ];

		if ( is_bool( $form['enabled'] ?? null ) && is_string( $form['extra'] ?? null ) ) {
			$this->kept = array(
				'enabled' => $form['enabled'],
				'extra'   => $form['extra'],
			);
		}

		return $this->kept;
	}

	/**
	 * The text of a text area before it is escaped. A browser drops one line break that directly follows the opening tag, so a text that itself starts with a line break gets one more in front: the first line stays the
	 * first line, and the number of a wrong line in a notice counts the lines the person sees.
	 *
	 * @param string $text The text.
	 */
	private static function with_leading_break( string $text ): string {
		return ( '' !== $text && ( "\n" === $text[0] || "\r" === $text[0] ) ? "\n" : '' ) . $text;
	}

	/**
	 * The snapshot of the request, read once and only for a person who may manage the file; null otherwise.
	 *
	 * @return array<string, mixed>|null
	 */
	private function read(): ?array {
		if ( false === $this->snapshot ) {
			$this->snapshot = true === ( $this->can )() ? $this->management->snapshot() : null;
		}

		// The block above leaves only a snapshot or null here: false (not yet read) was replaced by one of them.
		return $this->snapshot;
	}

	/**
	 * Whether the stored settings of a snapshot cannot be used (newer, damaged or unreadable).
	 *
	 * @param array<string, mixed> $snapshot The snapshot.
	 */
	private static function blocked( array $snapshot ): bool {
		return in_array( (string) ( $snapshot['state'] ?? '' ), array( 'newer', 'invalid', 'unavailable' ), true );
	}

	/**
	 * What a state word says.
	 *
	 * @param string $status One of the words of Status.
	 * @param string $file   What the look at the web root found (a FILE_* word of Status).
	 */
	private static function status_label( string $status, string $file ): string {
		return match ( $status ) {
			Status::SERVING => __( 'Magnero SEO answers /ads.txt', 'magnero-seo' ),
			Status::NO_CONTENT => __( 'On, nothing to serve yet', 'magnero-seo' ),
			Status::FILE => __( 'A file in the web root answers', 'magnero-seo' ),
			Status::NOT_AT_ROOT => __( 'Not the root of a domain', 'magnero-seo' ),
			default => Status::FILE_PRESENT === $file ? __( 'Off: a file in the web root answers', 'magnero-seo' ) : __( 'Off', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the notice after a change or a refusal, from the fixed words of the query string.
	 */
	private function render_notice(): void {
		$error  = $this->query_word( self::ERROR );
		$detail = $this->query_word( self::DETAIL );

		if ( '' !== $error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( $error, $detail, $this->query_number( self::LINE ) ) ) . '</p></div>';

			return;
		}

		if ( '' !== $this->query_word( self::DONE ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'The ads.txt settings were saved.', 'magnero-seo' ) . '</p></div>';
		}
	}

	/**
	 * Redirects back to the screen with the fixed words of the answer, and ends the request. The form of the manual setup card or of the setup wizard returns there (a fixed address built by AdminNavigation from one
	 * fixed word, never from the request).
	 *
	 * @param Result $result What the management answered.
	 */
	private function back( Result $result ): void {
		$args = array();

		if ( $result->ok() || Result::NOTHING === $result->code ) {
			$args[ self::DONE ] = '1';
		} else {
			$args[ self::ERROR ] = $result->code;

			if ( '' !== $result->detail && 1 === preg_match( '/^[a-z_0-9]{1,40}$/D', $result->detail ) ) {
				$args[ self::DETAIL ] = $result->detail;
			}

			if ( isset( $result->data['line'] ) && is_int( $result->data['line'] ) && $result->data['line'] > 0 ) {
				$args[ self::LINE ] = $result->data['line'];
			}
		}

		$fallback = add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'analytics', admin_url( 'admin.php' ) ) . '#magneroseo-tracking';

		wp_safe_redirect( add_query_arg( $args, AdminNavigation::connections_return() ?? AdminNavigation::setup_return() ?? $fallback ) );
		exit;
	}

	/**
	 * Prints the hidden fields of the form: the action, the revision, the nonce and, for a form printed outside the Analytics screen, the place to return to.
	 *
	 * @param string $place    The place the form returns to, empty for the Analytics screen.
	 * @param int    $revision The revision the form was built from.
	 */
	private function hidden( string $place, int $revision ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '" />';
		echo wp_kses( AdminNavigation::return_field( $place ), Kses::admin() );

		if ( '' === $place ) {
			wp_nonce_field( self::ACTION );

			return;
		}

		// Outside the Analytics screen the nonce field carries no id: wp_nonce_field() would give it the id "_wpnonce", which other forms of that screen may use too. The handler reads the field by its name only.
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
	}

	/**
	 * The sentence of an invalid input, from the fixed word of the answer.
	 *
	 * @param string $detail The detail word.
	 * @param int    $line   The number of the wrong line, 0 for none.
	 */
	private static function invalid_text( string $detail, int $line ): string {
		return match ( $detail ) {
			Lines::TOO_LARGE => sprintf( /* translators: %d: the most kilobytes */ __( 'The lines are larger than the limit of %d KB. Nothing was saved.', 'magnero-seo' ), (int) ( Limits::EXTRA_BYTES / 1024 ) ),
			Lines::TOO_MANY => sprintf( /* translators: %d: the most lines */ __( 'There are more lines than the limit of %d. Nothing was saved.', 'magnero-seo' ), Limits::EXTRA_LINES ),
			Lines::LONG_LINE => sprintf( /* translators: 1: a line number, 2: the most characters of a line */ __( 'Line %1$d is longer than %2$d characters. Nothing was saved.', 'magnero-seo' ), $line, Limits::LINE_BYTES ),
			Lines::ENCODING => __( 'The text is not valid UTF-8. Nothing was saved.', 'magnero-seo' ),
			Lines::CONTROL => sprintf( /* translators: %d: a line number */ __( 'Line %d holds a control character. Nothing was saved.', 'magnero-seo' ), $line ),
			Lines::MARKUP => sprintf( /* translators: %d: a line number */ __( 'Line %d holds a character that is not allowed: < >, a double quote or a backslash. Nothing was saved.', 'magnero-seo' ), $line ),
			Lines::RECORD => sprintf( /* translators: %d: a line number */ __( 'Line %d is not a record: it needs three or four fields separated by commas (advertising system, account ID, DIRECT or RESELLER and, optionally, the certification authority ID). Nothing was saved.', 'magnero-seo' ), $line ),
			Lines::HOST => sprintf( /* translators: %d: a line number */ __( 'Line %d: the advertising system is not a valid host name, for example google.com. Nothing was saved.', 'magnero-seo' ), $line ),
			Lines::ACCOUNT => sprintf( /* translators: %d: a line number */ __( 'Line %d: the account ID may hold letters, digits and . _ : - only. Nothing was saved.', 'magnero-seo' ), $line ),
			Lines::RELATIONSHIP => sprintf( /* translators: %d: a line number */ __( 'Line %d: the third field must be DIRECT or RESELLER. Nothing was saved.', 'magnero-seo' ), $line ),
			Lines::CERTIFICATION => sprintf( /* translators: %d: a line number */ __( 'Line %d: the certification authority ID may hold letters, digits and . _ - only. Nothing was saved.', 'magnero-seo' ), $line ),
			Lines::VARIABLE => sprintf( /* translators: %d: a line number */ __( 'Line %d: this variable is not one of CONTACT, SUBDOMAIN, INVENTORYPARTNERDOMAIN, OWNERDOMAIN or MANAGERDOMAIN. Nothing was saved.', 'magnero-seo' ), $line ),
			Lines::VARIABLE_VALUE => sprintf( /* translators: %d: a line number */ __( 'Line %d: the value of the variable is not valid. Nothing was saved.', 'magnero-seo' ), $line ),
			default => __( 'The lines could not be read. Nothing was saved.', 'magnero-seo' ),
		};
	}

	/**
	 * The posted fields, unslashed.
	 *
	 * @return array<array-key, mixed>
	 */
	private function posted_fields(): array {
		// The nonce handle() accepted is verified again at the read: nothing is read without it.
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::ACTION ) ) {
			return array();
		}

		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_textarea_field' ) : array();

		return is_array( $posted ) ? $posted : array();
	}

	/**
	 * One posted whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param string $key The name of the field.
	 */
	private function posted_number( string $key ): int {
		// The nonce handle() accepted is verified again at the read: nothing is read without it.
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::ACTION ) ) {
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
	 * A whole number of the query string (0 when it is missing or not plain digits). Navigation only.
	 *
	 * @param string $key The query word.
	 */
	private function query_number( string $key ): int {
		$word = $this->query_word( $key );

		return 1 === preg_match( '/\A[1-9][0-9]{0,3}\z/', $word ) ? (int) $word : 0;
	}
}
