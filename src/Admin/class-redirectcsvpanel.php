<?php
/**
 * The rule file (CSV) layer of the Redirects screen: upload, preview, discard and download.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Infrastructure\WordPress\Analysis\PanelKit;
use MagneroSEO\Infrastructure\WordPress\Portability\ImportContinuation;
use MagneroSEO\Infrastructure\WordPress\Portability\Services;
use MagneroSEO\Infrastructure\WordPress\Redirects\Repository;
use MagneroSEO\Infrastructure\WordPress\Redirects\RuleRows;

/**
 * The CSV entry of the Redirects screen: a file of redirect RULES (the columns of the rule form, one rule per row) that is sent in, read, previewed as a stored operation and only then
 * confirmed on the operation page, and a download of the same file for the rules that exist. It is not the CSV file of the SEO fields of the Data screen (another format, another right), and
 * it is not the Apache/nginx text of the server rules (its own card): nothing of those is touched here.
 *
 * - ONE facade, the lazy Portability Services handed in as a closure (null while the family is unavailable, for example on a network): every read and every change goes through its redirect_csv_*
 *   methods for the person who is logged in, after Services::can( KIND_REDIRECTS ) (never the right of the ordinary CSV file). Nothing here writes a rule, an option, a transient or a file.
 * - Four admin-post actions, each with its own nonce and POST only: upload, preview, discard, download. The permission and the nonce are checked before a field is read (PanelKit::authorize). A GET
 *   never uploads, previews, discards, starts a job or sends the file: the screen only reads the status of the waiting upload and one page of the export, as the facade answers them.
 * - The screen sits inside the settings form and a form cannot hold a form: render() prints controls whose "form" attribute names a form that render_forms() prints AFTER the settings form. A
 *   button that acts on one upload carries its identifier as its own name and value, so one form serves the preview and the discard of any identifier.
 * - The file that is sent in is read from the temporary file PHP made for that very upload (UPLOAD_ERR_OK, a size of 1 to Capacity::CSV_BYTES, is_uploaded_file(), a read of at most the limit plus
 *   one byte). A path, an address or a name of the server is never taken from a field, and the bytes are neither moved to a directory nor kept: the facade reads them in memory.
 * - An upload is not an import, and the screen makes no claim about what earlier parts of the same file already wrote: parts are previewed and confirmed one by one, so rules of an earlier confirmed part may
 *   exist while the upload is still current. The screen shows, from a fresh status of the facade, the name, the counts and the rows that were left out (a fixed sentence for every reason, never a cell or a
 *   message of a parser), and a separate preview button. The preview stores an operation; the person confirms it on the page of the operation (the Data screen), which owns the confirmation, the next part,
 *   the resume and the rollback. An upload that has expired only prevents NEW parts from being previewed: previews that were already stored stay independently confirmable. Nothing here deletes an upload
 *   by itself (an expired upload stays until it is replaced or discarded). A last stretch with nothing to write ends on this screen with its counts and says that this preview wrote nothing.
 * - A refused upload is not stored. What the address carries back is closed: an action word, a status word, a code word that Code knows, the number of rows left out and the line, the word of the
 *   reason and the column (a column of the rule header) of the first one. Nothing else of a request, a file or an answer is ever put in an address.
 * - The export is read a part at a time by the keyset cursor of the rules (a rule number and a size of 1 to Repository::MAX_PAGE, 100 when the address names neither). The part that is shown is the
 *   part that the download form sends; the download is a POST that reads the rules AGAIN, asks the right once more right before the attachment headers and never stores the bytes. A cursor or a size that is
 *   missing or malformed in a POST, or malformed in the address, is refused out loud and never turned into 0 or into the default.
 */
final class RedirectCsvPanel {

	/**
	 * The admin-post actions, which are also the actions of the nonces.
	 */
	public const ACTION_UPLOAD   = 'magneroseo_redirect_csv_upload';
	public const ACTION_PREVIEW  = 'magneroseo_redirect_csv_preview';
	public const ACTION_DISCARD  = 'magneroseo_redirect_csv_discard';
	public const ACTION_DOWNLOAD = 'magneroseo_redirect_csv_download';

	/**
	 * The element ids of the forms that render_forms() prints.
	 */
	public const FORM_UPLOAD   = 'magneroseo-redirect-csv-upload';
	public const FORM_PREVIEW  = 'magneroseo-redirect-csv-preview';
	public const FORM_DISCARD  = 'magneroseo-redirect-csv-discard';
	public const FORM_DOWNLOAD = 'magneroseo-redirect-csv-download';
	public const FORM_PART     = 'magneroseo-redirect-csv-part';

	/**
	 * The element id of the layer (also its fragment).
	 */
	public const LAYER = 'magneroseo-redirect-csv';

	/**
	 * The name of the file field.
	 */
	private const FIELD = 'magneroseo_redirect_csv';

	/**
	 * The arguments of the address that carry the notice of the form that was handled (every value is read back against a closed list or a number and printed escaped).
	 */
	private const ARG_ACTION = 'magneroseo_csv_a';
	private const ARG_STATUS = 'magneroseo_csv_s';
	private const ARG_CODE   = 'magneroseo_csv_c';
	private const ARG_ERRORS = 'magneroseo_csv_n';
	private const ARG_LINE   = 'magneroseo_csv_l';
	private const ARG_WORD   = 'magneroseo_csv_e';
	private const ARG_COLUMN = 'magneroseo_csv_f';
	private const ARG_COUNTS = 'magneroseo_csv_k';

	/**
	 * The arguments of the address that name the part of the export that is shown (not the cursor of the list of rules).
	 */
	private const ARG_AFTER = 'magneroseo_csv_after';
	private const ARG_LIMIT = 'magneroseo_csv_limit';

	/**
	 * The size of a part of the export when the address names none.
	 */
	private const DEFAULT_LIMIT = 100;

	/**
	 * The most rows left out of a file that are listed, and the most damaged rule numbers that are listed.
	 */
	private const SHOWN_ISSUES  = 50;
	private const SHOWN_DAMAGED = 20;

	/**
	 * The actions the notice of the address can belong to.
	 */
	private const NOTICE_ACTIONS = array( 'upload', 'preview', 'discard', 'download' );

	/**
	 * The status words of the notice of the address, and of an answer that carries an operation (the words the Data screen knows).
	 */
	private const NOTICE_STATUSES    = array( 'ok', 'refused', 'failed' );
	private const OPERATION_STATUSES = array( 'ok', 'partial', 'refused', 'failed', 'continue' );

	/**
	 * The words a row that was left out of a file can carry: the codes of the reader of the file and of the two parsers of a rule.
	 */
	private const ISSUE_WORDS = array(
		'invalid_value',
		'too_long',
		'unknown_column',
		'duplicate_column',
		'unknown_key',
		'required',
		'invalid_type',
		'invalid_status',
		'invalid_match_type',
		'invalid_query_mode',
		'invalid_rule',
		'invalid_schedule',
		'self_redirect',
	);

	/**
	 * The method that handles each action.
	 */
	private const ACTIONS = array(
		self::ACTION_UPLOAD   => 'handle_upload',
		self::ACTION_PREVIEW  => 'handle_preview',
		self::ACTION_DISCARD  => 'handle_discard',
		self::ACTION_DOWNLOAD => 'handle_download',
	);

	/**
	 * Gives the facade of the portability family, or null while it is unavailable.
	 *
	 * @var Closure
	 */
	private Closure $services;

	/**
	 * Creates the panel. Nothing is read and nothing is created here: the closure is asked only when a screen or a form needs the facade.
	 *
	 * @param Closure $services Gives the Portability Services of this site, or null while the family is unavailable (for example on a network).
	 */
	public function __construct( Closure $services ) {
		$this->services = $services;
	}

	/**
	 * Hooks the form targets (only hooks: nothing is read).
	 */
	public function register(): void {
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( $this, $method ) );
		}
	}

	// ---------------------------------------------------------------- the page

	/**
	 * Prints the entry card and the layer of the CSV file. Only the Redirects screen that is the page calls this: it reads the status of the waiting upload and one part of the export, and
	 * nothing is changed by a GET. The controls point at the forms that render_forms() prints.
	 */
	public function render(): void {
		$user     = get_current_user_id();
		$services = $this->facade();
		$notice   = self::notice();
		$cursor   = self::cursor();

		echo '<div class="magneroseo-card" id="magneroseo-redirect-csv-entry"><header><h3>' . esc_html__( 'CSV file of the rules', 'magnero-seo' ) . '</h3>';

		Ui::layer_link( self::LAYER, __( 'Import or export a CSV file', 'magnero-seo' ) );

		echo '</header><p>' . esc_html__( 'Send in a file of redirect rules to preview it, or download the rules that exist as a file. Nothing changes until you confirm a preview on the page of its operation. The Apache and nginx text of the server rules is separate.', 'magnero-seo' ) . '</p></div>';

		// A result of a form of this layer, or a part of the export that the address names, opens the layer for a person with the script.
		if ( null !== $notice || self::cursor_asked() ) {
			echo '<span hidden data-magneroseo-initial-layer="' . esc_attr( self::LAYER ) . '"></span>';
		}

		Ui::layer_open( self::LAYER, __( 'Redirect rules as a CSV file', 'magnero-seo' ) );

		$this->render_notice( $notice );

		if ( null === $services ) {
			Ui::state( 'error', __( 'The rule file is not available', 'magnero-seo' ), __( 'The service that reads and writes rule files is not available on this site, so nothing can be sent in or downloaded here. The rules can still be managed one by one.', 'magnero-seo' ), '', '', true );
		} elseif ( $user < 1 || ! $services->can( Operation::KIND_REDIRECTS, $user ) ) {
			Ui::state( 'locked', __( 'You are not allowed to use the rule file', 'magnero-seo' ), Code::message( Code::NOT_PERMITTED ), '', '', true );
		} else {
			$this->render_import( $services, $user );
			$this->render_export( $services, $user, $cursor );
		}

		Ui::layer_foot();

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );
	}

	/**
	 * Prints the real forms the controls of the layer belong to. They are printed after the settings form, because a form cannot hold a form; each holds the action and the nonce and nothing the
	 * person can see, except the part of the export that the download sends.
	 */
	public function render_forms(): void {
		$target = admin_url( 'admin-post.php' );

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( $target ) . '" id="' . esc_attr( self::FORM_UPLOAD ) . '">';
		PanelKit::print_form_fields( self::ACTION_UPLOAD );
		echo '</form>';

		foreach ( array(
			self::FORM_PREVIEW => self::ACTION_PREVIEW,
			self::FORM_DISCARD => self::ACTION_DISCARD,
		) as $id => $action ) {
			echo '<form method="post" action="' . esc_url( $target ) . '" id="' . esc_attr( $id ) . '">';
			PanelKit::print_form_fields( $action );
			echo '</form>';
		}

		// The download sends the part that the screen shows: a part the address names badly sends nothing, and the handler refuses a download without it.
		$cursor = self::cursor();

		echo '<form method="post" action="' . esc_url( $target ) . '" id="' . esc_attr( self::FORM_DOWNLOAD ) . '">';
		PanelKit::print_form_fields( self::ACTION_DOWNLOAD );

		if ( $cursor['valid'] ) {
			echo '<input type="hidden" name="after" value="' . esc_attr( (string) $cursor['after'] ) . '" /><input type="hidden" name="limit" value="' . esc_attr( (string) $cursor['limit'] ) . '" />';
		}

		echo '</form>';

		// Choosing the part to look at only reads: a GET form, so that the part is an address that can be shared.
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) . '#' . self::LAYER ) . '" id="' . esc_attr( self::FORM_PART ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( AdminNavigation::SLUG_PREFIX . 'redirects' ) . '" />';
		echo '</form>';
	}

	// ---------------------------------------------------------------- the import

	/**
	 * Prints the import: the file field and the state of the upload that waits.
	 *
	 * @param Services $services The facade.
	 * @param int      $user     The user.
	 */
	private function render_import( Services $services, int $user ): void {
		// The id names the section (aria-labelledby), so it is on the text of the heading, not on the heading with its question mark.
		echo '<section class="magneroseo-csv-section" aria-labelledby="magneroseo-redirect-csv-import-title"><h4><span id="magneroseo-redirect-csv-import-title">' . esc_html__( 'Import rules from a file', 'magnero-seo' ) . '</span>';

		Ui::tip(
			sprintf(
				/* translators: 1: largest file size in kilobytes, 2: most records of a file */
				__( 'UTF-8 CSV with a header row, one rule per row; source and status are required. Up to %2$s rows and %1$s KB. Cells that start like a spreadsheet formula are protected and restored on import. Existing rules are never replaced.', 'magnero-seo' ),
				number_format_i18n( intdiv( Capacity::CSV_BYTES, 1024 ) ),
				number_format_i18n( Capacity::CSV_ROWS )
			),
			__( 'Import rules from a file', 'magnero-seo' ),
			'magneroseo-redirect-csv-import-about'
		);

		echo '</h4>';

		echo '<p><label for="magneroseo-redirect-csv-file">' . esc_html__( 'CSV file to import', 'magnero-seo' ) . '</label> ';
		echo '<input type="file" id="magneroseo-redirect-csv-file" name="' . esc_attr( self::FIELD ) . '" accept=".csv,text/csv" form="' . esc_attr( self::FORM_UPLOAD ) . '" /> ';
		echo '<button type="submit" class="button" form="' . esc_attr( self::FORM_UPLOAD ) . '">' . esc_html__( 'Read the file', 'magnero-seo' ) . '</button></p>';

		$this->render_status( $services->redirect_csv_status( $user ) );

		echo '</section>';
	}

	/**
	 * Prints what the facade says about the upload that waits, as it is: a row that is newer, damaged, unreadable or of another site is never shown as "nothing waits".
	 *
	 * @param array<string, mixed> $status What Services::redirect_csv_status() answered.
	 */
	private function render_status( array $status ): void {
		$state = is_string( $status['state'] ?? null ) ? $status['state'] : '';

		if ( 'ok' !== ( $status['status'] ?? '' ) ) {
			$text = match ( $state ) {
				'newer' => __( 'A waiting rule file was stored by a newer version of Magnero SEO, or holds data this version does not know. It is kept exactly as it is, and a new file cannot be sent in until it is gone.', 'magnero-seo' ),
				'corrupt' => __( 'The waiting rule file cannot be read as one of this version. It is kept exactly as it is, and a new file cannot be sent in until it is gone.', 'magnero-seo' ),
				'unavailable' => __( 'The waiting rule file could not be read from the database right now, so it is not known whether a file waits. Nothing was changed. Try again later.', 'magnero-seo' ),
				'other_site' => __( 'The waiting rule file belongs to another site of this installation. It is kept exactly as it is, and a new file cannot be sent in until it is gone.', 'magnero-seo' ),
				default => '',
			};

			if ( '' === $text ) {
				$code = is_string( $status['code'] ?? null ) ? $status['code'] : '';
				$text = '' !== $code && Code::is_known( $code ) ? Code::message( $code ) : __( 'It is not known whether a rule file waits. Nothing was changed.', 'magnero-seo' );
			}

			echo '<div class="notice notice-warning inline" role="status"><p>' . esc_html( $text ) . '</p></div>';

			return;
		}

		if ( 'current' === $state && is_array( $status['upload'] ?? null ) ) {
			$this->render_upload( $status['upload'] );

			return;
		}

		if ( 'foreign' === $state ) {
			echo '<div class="notice notice-info inline" role="status"><p>' . esc_html__( 'A file that somebody else sent in is waiting. Its details are not shown to you, and a file you send in cannot replace it until its owner discards it or it expires.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		if ( 'expired' === $state ) {
			echo '<div class="notice notice-info inline" role="status"><p>' . esc_html__( 'The file you sent in earlier has expired, so no new part can be previewed from it. Previews that were already made stay open on their own pages and can still be confirmed. The expired file stays stored until it is replaced or discarded.', 'magnero-seo' ) . '</p></div>';

			$expired = is_array( $status['expired_upload'] ?? null ) ? $status['expired_upload'] : array();
			$id      = is_string( $expired['id'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $expired['id'] ) ? $expired['id'] : '';

			if ( '' !== $id ) {
				echo '<p><button type="submit" class="button" name="upload" value="' . esc_attr( $id ) . '" form="' . esc_attr( self::FORM_DISCARD ) . '">' . esc_html__( 'Discard the expired file', 'magnero-seo' ) . '</button></p>';
			}

			return;
		}

		if ( 'absent' === $state ) {
			echo '<p class="description">' . esc_html__( 'No file is waiting.', 'magnero-seo' ) . '</p>';

			return;
		}

		echo '<div class="notice notice-warning inline" role="status"><p>' . esc_html__( 'It is not known whether a rule file waits. Nothing was changed.', 'magnero-seo' ) . '</p></div>';
	}

	/**
	 * Prints the file that waits: its name and time, the numbers, the rows that were left out and the two buttons.
	 *
	 * @param array<string, mixed> $upload The metadata of the current upload (no rule).
	 */
	private function render_upload( array $upload ): void {
		$id      = is_string( $upload['id'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $upload['id'] ) ? $upload['id'] : '';
		$name    = is_string( $upload['name'] ?? null ) ? $upload['name'] : '';
		$total   = self::count_of( $upload['total'] ?? null );
		$rows    = self::count_of( $upload['rows'] ?? null );
		$left    = self::count_of( $upload['error_count'] ?? null );
		$errors  = is_array( $upload['errors'] ?? null ) ? array_values( $upload['errors'] ) : array();
		$expires = is_int( $upload['expires'] ?? null ) ? $upload['expires'] : 0;

		echo '<div class="magneroseo-note"><p>' . esc_html(
			sprintf(
				/* translators: 1: file name, 2: preview expiry time */
				__( 'The file %1$s is available for previews until %2$s. Each part is confirmed separately.', 'magnero-seo' ),
				'' === $name ? '-' : $name,
				PanelKit::time( $expires )
			)
		) . '</p>';

		Ui::metrics_open();
		Ui::metric( __( 'Rows in the file', 'magnero-seo' ), number_format_i18n( $total ) );
		Ui::metric( __( 'Rules that can be previewed', 'magnero-seo' ), number_format_i18n( $rows ), '', $rows > 0 ? 'success' : '' );
		Ui::metric( __( 'Rows left out', 'magnero-seo' ), number_format_i18n( $left ), $left > 0 ? __( 'These rows are not part of the preview.', 'magnero-seo' ) : '', $left > 0 ? 'warning' : '' );
		Ui::metrics_close();

		if ( $left > 0 ) {
			$this->render_issues( $errors, $left );
		}

		if ( '' !== $id && $rows > 0 ) {
			echo '<p class="description">' . esc_html__( 'A preview covers up to 100 rules at a time and checks them against the rules that exist. You confirm it on the next screen; nothing is written before that.', 'magnero-seo' ) . '</p>';
			echo '<p><button type="submit" class="button button-primary" name="upload" value="' . esc_attr( $id ) . '" form="' . esc_attr( self::FORM_PREVIEW ) . '">' . esc_html__( 'Preview the rules', 'magnero-seo' ) . '</button> ';
			echo '<button type="submit" class="button" name="upload" value="' . esc_attr( $id ) . '" form="' . esc_attr( self::FORM_DISCARD ) . '">' . esc_html__( 'Discard the file', 'magnero-seo' ) . '</button></p>';
		}

		echo '</div>';
	}

	/**
	 * Prints the rows that were left out of the file: the line, the column and a fixed sentence for the reason (never a cell and never a message of a parser).
	 *
	 * @param array<int, mixed> $errors The described rows, in the order of the file (the first ones only).
	 * @param int               $left   The number of rows left out, listed or not.
	 */
	private function render_issues( array $errors, int $left ): void {
		$shown = array_slice( $errors, 0, self::SHOWN_ISSUES );
		$rows  = array();

		foreach ( $shown as $error ) {
			$issue = self::issue_of( $error );

			if ( null !== $issue ) {
				$rows[] = $issue;
			}
		}

		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'The rows that were left out are counted but not described.', 'magnero-seo' ) . '</p>';

			return;
		}

		echo '<h5>' . esc_html__( 'Rows that are left out', 'magnero-seo' ) . '</h5>';

		Ui::table_open( __( 'Rows left out of the file', 'magnero-seo' ), 'magneroseo-redirect-csv-issues' );

		echo '<thead><tr><th scope="col">' . esc_html__( 'Line', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Column', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Reason', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $rows as $issue ) {
			echo '<tr><td>' . esc_html( (string) $issue['line'] ) . '</td><td>' . ( '' === $issue['column'] ? '&ndash;' : '<code>' . esc_html( $issue['column'] ) . '</code>' ) . '</td><td>' . esc_html( self::issue_text( $issue['code'] ) ) . '</td></tr>';
		}

		echo '</tbody>';

		Ui::table_close();

		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: number of rows listed above, 2: number of rows left out of the file */
				_n( 'Showing %1$s of the %2$s rows that are left out.', 'Showing the first %1$s of the %2$s rows that are left out.', count( $rows ), 'magnero-seo' ),
				number_format_i18n( count( $rows ) ),
				number_format_i18n( $left )
			)
		);

		if ( $left > count( $rows ) ) {
			echo ' ' . esc_html(
				sprintf(
					/* translators: %s: number of rows left out of the file that are not listed */
					__( '%s more are left out and not listed here (only the first rows are described).', 'magnero-seo' ),
					number_format_i18n( $left - count( $rows ) )
				)
			);
		}

		echo '</p>';
	}

	// ---------------------------------------------------------------- the export

	/**
	 * Prints the export: the part of the rules that is shown, how to move through the parts, and the download of that part.
	 *
	 * @param Services                                   $services The facade.
	 * @param int                                        $user     The user.
	 * @param array{after: int, limit: int, valid: bool} $cursor   The part the address names.
	 */
	private function render_export( Services $services, int $user, array $cursor ): void {
		// The id names the section (aria-labelledby), so it is on the text of the heading, not on the heading with its question mark.
		echo '<section class="magneroseo-csv-section" aria-labelledby="magneroseo-redirect-csv-export-title"><h4><span id="magneroseo-redirect-csv-export-title">' . esc_html__( 'Export the rules as a file', 'magnero-seo' ) . '</span>';
		Ui::tip( __( 'The part shown here is the part you download, in rule order and with the columns the import reads. The rules are read again when you download.', 'magnero-seo' ), __( 'Export the rules as a file', 'magnero-seo' ), 'magneroseo-redirect-csv-export-about' );
		echo '</h4>';

		if ( ! $cursor['valid'] ) {
			Ui::state(
				'error',
				__( 'This part is not valid', 'magnero-seo' ),
				sprintf(
					/* translators: %d: most rules of a part */
					__( 'The rule number and the size of a part are whole numbers, and a part holds 1 to %d rules. Nothing was read.', 'magnero-seo' ),
					Repository::MAX_PAGE
				),
				__( 'Show the first part', 'magnero-seo' ),
				self::part_url( 0, self::DEFAULT_LIMIT ),
				true
			);

			$this->render_part_form( 0, self::DEFAULT_LIMIT, false );

			echo '</section>';

			return;
		}

		$made = $services->redirect_csv_export( $user, $cursor['after'], $cursor['limit'] );
		$ok   = 'ok' === ( $made['status'] ?? '' ) && is_string( $made['csv'] ?? null ) && '' !== $made['csv'];

		$this->render_part_form( $cursor['after'], $cursor['limit'], $ok );

		if ( ! $ok ) {
			$this->render_export_problem( $made, $cursor );
			echo '</section>';

			return;
		}

		$rows    = self::count_of( $made['rows'] ?? null );
		$damaged = is_array( $made['damaged'] ?? null ) ? array_values( array_filter( $made['damaged'], 'is_int' ) ) : array();
		$next    = is_int( $made['next_after'] ?? null ) && $made['next_after'] > 0 ? $made['next_after'] : null;

		Ui::metrics_open();
		Ui::metric( __( 'Rules in this part', 'magnero-seo' ), number_format_i18n( $rows ) );
		Ui::metric( __( 'Rules that cannot be exported', 'magnero-seo' ), number_format_i18n( count( $damaged ) ), count( $damaged ) > 0 ? __( 'They are stored in a form this version cannot read, so they are not in the file.', 'magnero-seo' ) : '', count( $damaged ) > 0 ? 'warning' : '' );
		Ui::metrics_close();

		if ( array() !== $damaged ) {
			$listed = array_slice( $damaged, 0, self::SHOWN_DAMAGED );

			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: comma separated rule numbers */
					__( 'Rule numbers that are not in the file: %s', 'magnero-seo' ),
					implode( ', ', array_map( 'strval', $listed ) )
				)
			);

			if ( count( $damaged ) > count( $listed ) ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: %s: number of rule numbers that are not listed */
						__( 'and %s more.', 'magnero-seo' ),
						number_format_i18n( count( $damaged ) - count( $listed ) )
					)
				);
			}

			echo '</p>';
		}

		echo '<p class="magneroseo-actions">';

		if ( $cursor['after'] > 0 ) {
			echo '<a class="magneroseo-link" href="' . esc_url( self::part_url( 0, $cursor['limit'] ) ) . '">' . esc_html__( 'First part', 'magnero-seo' ) . '</a> ';
		}

		if ( null !== $next ) {
			echo '<a class="magneroseo-link" href="' . esc_url( self::part_url( $next, $cursor['limit'] ) ) . '">' . esc_html(
				sprintf(
					/* translators: %s: rule number the next part continues after */
					__( 'Next part (after rule %s)', 'magnero-seo' ),
					number_format_i18n( $next )
				)
			) . '</a>';
		} else {
			echo '<span class="description">' . esc_html__( 'This is the last part.', 'magnero-seo' ) . '</span>';
		}

		echo '</p>';

		echo '<p class="description">' . esc_html__( 'Looking at the next part only reads it; it does not download anything. The download button sends the part above.', 'magnero-seo' ) . '</p>';
		echo '<p><button type="submit" class="button button-primary" form="' . esc_attr( self::FORM_DOWNLOAD ) . '">' . esc_html__( 'Download this part', 'magnero-seo' ) . '</button></p>';

		echo '</section>';
	}

	/**
	 * Prints the controls that choose the part to look at (they read only: a GET form) and, beside them, the word of what the download is.
	 *
	 * @param int  $after    The rule number the part continues after.
	 * @param int  $limit    The size of the part.
	 * @param bool $can_send Whether the part that is shown can be downloaded.
	 */
	private function render_part_form( int $after, int $limit, bool $can_send ): void {
		echo '<p><label for="magneroseo-redirect-csv-after">' . esc_html__( 'After rule number', 'magnero-seo' ) . '</label> ';
		echo '<input type="number" class="small-text" id="magneroseo-redirect-csv-after" name="' . esc_attr( self::ARG_AFTER ) . '" min="0" value="' . esc_attr( (string) $after ) . '" form="' . esc_attr( self::FORM_PART ) . '" /> ';
		echo '<label for="magneroseo-redirect-csv-limit">' . esc_html__( 'Rules in a part', 'magnero-seo' ) . '</label> ';
		echo '<input type="number" class="small-text" id="magneroseo-redirect-csv-limit" name="' . esc_attr( self::ARG_LIMIT ) . '" min="1" max="' . esc_attr( (string) Repository::MAX_PAGE ) . '" value="' . esc_attr( (string) $limit ) . '" form="' . esc_attr( self::FORM_PART ) . '" /> ';
		echo '<button type="submit" class="button" form="' . esc_attr( self::FORM_PART ) . '">' . esc_html__( 'Show this part', 'magnero-seo' ) . '</button></p>';

		if ( ! $can_send ) {
			echo '<p class="description">' . esc_html__( 'There is no part to download from here.', 'magnero-seo' ) . '</p>';
		}
	}

	/**
	 * Prints why a part of the export could not be shown, in the words of the answer: no rules is not an error, and a failed read is never called "no rules".
	 *
	 * @param array<string, mixed>                       $made   What Services::redirect_csv_export() answered.
	 * @param array{after: int, limit: int, valid: bool} $cursor The part that was asked for.
	 */
	private function render_export_problem( array $made, array $cursor ): void {
		$code = is_string( $made['code'] ?? null ) ? $made['code'] : '';

		if ( Code::NOTHING_TO_DO === $code ) {
			Ui::state(
				'empty',
				$cursor['after'] > 0 ? __( 'There are no more rules after this point', 'magnero-seo' ) : __( 'There are no rules to export yet', 'magnero-seo' ),
				$cursor['after'] > 0 ? __( 'Go back to the first part.', 'magnero-seo' ) : __( 'Add a rule, or send in a file, and it can be exported.', 'magnero-seo' ),
				$cursor['after'] > 0 ? __( 'First part', 'magnero-seo' ) : '',
				$cursor['after'] > 0 ? self::part_url( 0, $cursor['limit'] ) : '',
				true
			);

			return;
		}

		if ( Code::NOT_PERMITTED === $code ) {
			Ui::state( 'locked', __( 'You are not allowed to export the rules', 'magnero-seo' ), Code::message( Code::NOT_PERMITTED ), '', '', true );

			return;
		}

		Ui::state(
			'error',
			__( 'This part of the rules cannot be shown', 'magnero-seo' ),
			'' !== $code && Code::is_known( $code ) ? Code::message( $code ) : __( 'The rules could not be read right now. Nothing was changed. Try again later.', 'magnero-seo' ),
			__( 'Try again', 'magnero-seo' ),
			self::part_url( $cursor['after'], $cursor['limit'] ),
			true
		);
	}

	// ---------------------------------------------------------------- the notice of a handled form

	/**
	 * Reads the notice that the address carries back, or null when there is none. Every value is judged against a closed list or a number; nothing else of the address is used.
	 *
	 * @return array{action: string, status: string, code: string, errors: int, line: int, word: string, column: string, counts: array<int, int>|null}|null
	 */
	private static function notice(): ?array {
		$action = PanelKit::query( self::ARG_ACTION );
		$status = PanelKit::query( self::ARG_STATUS );

		if ( null === $action || null === $status || ! in_array( $action, self::NOTICE_ACTIONS, true ) || ! in_array( $status, self::NOTICE_STATUSES, true ) ) {
			return null;
		}

		$code   = (string) ( PanelKit::query( self::ARG_CODE ) ?? '' );
		$word   = (string) ( PanelKit::query( self::ARG_WORD ) ?? '' );
		$column = (string) ( PanelKit::query( self::ARG_COLUMN ) ?? '' );
		$line   = PanelKit::query_int( self::ARG_LINE );
		$parts  = array();
		$counts = null;

		if ( 1 === preg_match( '/^(0|[1-9][0-9]{0,2})-(0|[1-9][0-9]{0,2})-(0|[1-9][0-9]{0,2})$/D', (string) ( PanelKit::query( self::ARG_COUNTS ) ?? '' ), $parts ) ) {
			$read = self::counts_text( (int) $parts[1], (int) $parts[2], (int) $parts[3] );

			// Counts that are not the counts of a last stretch (a bound, or looked at is not unchanged plus refused) are rejected, not shown.
			$counts = null === $read ? null : array( (int) $parts[1], (int) $parts[2], (int) $parts[3] );
		}

		return array(
			'action' => $action,
			'status' => $status,
			'code'   => self::known_code( $code ),
			'errors' => min( PanelKit::query_int( self::ARG_ERRORS ), Capacity::CSV_ROWS ),
			'line'   => $line > Capacity::CSV_BYTES + 1 ? 0 : $line,
			'word'   => in_array( $word, self::ISSUE_WORDS, true ) ? $word : '',
			'column' => in_array( $column, RuleRows::COLUMNS, true ) ? $column : '',
			'counts' => $counts,
		);
	}

	/**
	 * Prints the notice of the form that was handled, once, inside the layer.
	 *
	 * @param array{action: string, status: string, code: string, errors: int, line: int, word: string, column: string, counts: array<int, int>|null}|null $notice The notice of the address.
	 */
	private function render_notice( ?array $notice ): void {
		if ( null === $notice ) {
			return;
		}

		$tone    = 'ok' === $notice['status'] ? 'success' : 'error';
		$message = '' !== $notice['code'] ? Code::message( $notice['code'] ) : ( 'failed' === $notice['status'] ? __( 'Something went wrong. Nothing was confirmed.', 'magnero-seo' ) : __( 'Nothing was changed.', 'magnero-seo' ) );

		if ( 'ok' === $notice['status'] ) {
			$message = match ( $notice['action'] ) {
				'upload' => __( 'The file was uploaded and read. Its details are below.', 'magnero-seo' ),
				'discard' => __( 'The waiting file was discarded.', 'magnero-seo' ),
				default => __( 'Done.', 'magnero-seo' ),
			};
		}

		// The last stretch of a preview had nothing to write: the counts say what was looked at, and no rule was imported.
		if ( 'preview' === $notice['action'] && Code::NOTHING_TO_DO === $notice['code'] && null !== $notice['counts'] ) {
			$tone    = 'warning';
			$message = sprintf(
				/* translators: 1: number of rules looked at, 2: number of them that already exist exactly as in the file, 3: number of them that were refused */
				__( 'Nothing would be written: %1$d rules were looked at, %2$d of them already exist exactly as in the file and %3$d were refused. This preview wrote nothing.', 'magnero-seo' ),
				$notice['counts'][0],
				$notice['counts'][1],
				$notice['counts'][2]
			);
		}

		echo '<div class="notice notice-' . esc_attr( $tone ) . ' inline" role="status"><p>' . esc_html( $message ) . '</p>';

		// The rows of a refused file that could not be read: how many, and the first one in a fixed sentence.
		if ( 'ok' !== $notice['status'] && 'upload' === $notice['action'] && $notice['errors'] > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: number of rows that cannot be read */
					_n( '%s row cannot be read.', '%s rows cannot be read.', $notice['errors'], 'magnero-seo' ),
					number_format_i18n( $notice['errors'] )
				)
			) . '</p>';

			if ( $notice['line'] > 0 && '' !== $notice['word'] ) {
				echo '<p>' . esc_html(
					sprintf(
						/* translators: 1: line number, 2: column name or a dash, 3: reason */
						__( 'First issue: line %1$d, column %2$s. %3$s', 'magnero-seo' ),
						$notice['line'],
						'' === $notice['column'] ? '-' : $notice['column'],
						self::issue_text( $notice['word'] )
					)
				) . '</p>';
			}
		}

		echo '</div>';
	}

	/**
	 * The fixed sentence of the reason a row was left out (never a cell and never the message of a parser).
	 *
	 * @param string $word A word of ISSUE_WORDS.
	 */
	private static function issue_text( string $word ): string {
		return match ( $word ) {
			'invalid_value' => __( 'The row does not have as many cells as the header.', 'magnero-seo' ),
			'too_long' => __( 'A cell is longer than a cell may be.', 'magnero-seo' ),
			'unknown_column' => __( 'The header names a column that a rule does not have.', 'magnero-seo' ),
			'duplicate_column' => __( 'The header names the same column twice.', 'magnero-seo' ),
			'unknown_key' => __( 'The row has a field that a rule does not have.', 'magnero-seo' ),
			'required' => __( 'A required column is missing or a required value is empty: source and status are required.', 'magnero-seo' ),
			'invalid_type' => __( 'A cell is not of the kind this column takes.', 'magnero-seo' ),
			'invalid_status' => __( 'The status is not 301, 302, 307, 308 or 410.', 'magnero-seo' ),
			'invalid_match_type' => __( 'The match type is not exact, contains, starts_with, ends_with or regex.', 'magnero-seo' ),
			'invalid_query_mode' => __( 'The query mode is not exact, ignore, ignore_and_pass or ignore_except_utm.', 'magnero-seo' ),
			'invalid_rule' => __( 'The source, the target or the match of the rule is not valid.', 'magnero-seo' ),
			'invalid_schedule' => __( 'The schedule of the rule is not valid.', 'magnero-seo' ),
			'self_redirect' => __( 'The target is the source itself, so the rule would send a visitor back to the page they asked for.', 'magnero-seo' ),
			default => __( 'The row cannot be read as a rule.', 'magnero-seo' ),
		};
	}

	/**
	 * A described row of the status, kept only when it is exactly a line, a column of the rule header (or none) and a word of ISSUE_WORDS.
	 *
	 * @param mixed $error One entry of the errors of the status.
	 * @return array{line: int, column: string, code: string}|null
	 */
	private static function issue_of( mixed $error ): ?array {
		if ( ! is_array( $error ) || array( 'line', 'column', 'code' ) !== array_keys( $error ) || ! is_int( $error['line'] ) || ! is_string( $error['column'] ) || ! is_string( $error['code'] ) ) {
			return null;
		}

		if ( $error['line'] < 1 || $error['line'] > Capacity::CSV_BYTES + 1 || ! in_array( $error['code'], self::ISSUE_WORDS, true ) || ( '' !== $error['column'] && ! in_array( $error['column'], RuleRows::COLUMNS, true ) ) ) {
			return null;
		}

		return array(
			'line'   => $error['line'],
			'column' => $error['column'],
			'code'   => $error['code'],
		);
	}

	// ---------------------------------------------------------------- the form targets

	/**
	 * Reads the file that was sent in and hands it to the facade. The facade reads the file in memory and stores what it holds for previews; the panel itself writes no rule.
	 */
	public function handle_upload(): void {
		list( $services, $user ) = $this->begin( self::ACTION_UPLOAD );

		$file = self::uploaded( self::FIELD, Capacity::CSV_BYTES );

		if ( is_string( $file ) ) {
			$this->back(
				'upload',
				array(
					'status' => 'refused',
					'code'   => $file,
				)
			);
		}

		$this->back( 'upload', $services->redirect_csv_upload( $user, $file['bytes'], $file['name'] ) );
	}

	/**
	 * Stores the preview of the first part of the waiting file and opens its operation; a last stretch with nothing to write comes back here with its counts.
	 */
	public function handle_preview(): void {
		list( $services, $user ) = $this->begin( self::ACTION_PREVIEW );

		$id = self::posted_upload();

		if ( '' === $id ) {
			$this->back(
				'preview',
				array(
					'status' => 'refused',
					'code'   => Code::INVALID_REQUEST,
				)
			);
		}

		$result    = $services->redirect_csv_preview( $user, $id );
		$operation = $result['operation'] ?? null;
		$op        = is_array( $operation ) && is_string( $operation['id'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $operation['id'] ) ? $operation['id'] : '';

		if ( '' !== $op ) {
			// The page of the operation owns the confirmation, the next part, the resume and the rollback: the preview goes there with the notice it already knows how to show.
			$args = array(
				'view' => 'operation',
				'op'   => $op,
				'mps'  => is_string( $result['status'] ?? null ) && in_array( $result['status'], self::OPERATION_STATUSES, true ) ? $result['status'] : 'failed',
				'mpc'  => self::known_code( $result['code'] ?? null ),
			);

			$reason = $result['reason'] ?? null;

			if ( is_string( $reason ) && in_array( $reason, ImportContinuation::REASONS, true ) ) {
				$args['mpi'] = $reason;
			}

			wp_safe_redirect( PanelKit::url( AdminNavigation::SLUG_PREFIX . AdminNavigation::TOOLS, $args ) );
			exit;
		}

		$this->back( 'preview', $result );
	}

	/**
	 * Discards the waiting file by the identifier of the button that was pressed (the facade judges the owner and the right on the snapshot it deletes).
	 */
	public function handle_discard(): void {
		list( $services, $user ) = $this->begin( self::ACTION_DISCARD );

		$id = self::posted_upload();

		if ( '' === $id ) {
			$this->back(
				'discard',
				array(
					'status' => 'refused',
					'code'   => Code::INVALID_REQUEST,
				)
			);
		}

		$this->back( 'discard', $services->redirect_csv_discard( $user, $id ) );
	}

	/**
	 * Sends one part of the rules as a CSV file. The rules are read now; a part that is missing or malformed is refused and never turned into a default.
	 */
	public function handle_download(): void {
		list( $services, $user ) = $this->begin( self::ACTION_DOWNLOAD );

		$after = self::posted_number( 'after', '/^(?:0|[1-9][0-9]{0,9})$/D' );
		$limit = self::posted_number( 'limit', '/^[1-9][0-9]{0,2}$/D' );

		if ( null === $after || null === $limit || $limit > Repository::MAX_PAGE ) {
			$this->back(
				'download',
				array(
					'status' => 'refused',
					'code'   => Code::INVALID_REQUEST,
				)
			);
		}

		$made = $services->redirect_csv_export( $user, $after, $limit );

		if ( 'ok' !== ( $made['status'] ?? '' ) || ! is_string( $made['csv'] ?? null ) || '' === $made['csv'] ) {
			$this->back(
				'download',
				$made,
				array(
					self::ARG_AFTER => $after,
					self::ARG_LIMIT => $limit,
				)
			);
		}

		// The right is asked once more right before the headers of an attachment, after every read and the encoding.
		if ( ! $services->can( Operation::KIND_REDIRECTS, $user ) ) {
			$this->back(
				'download',
				array(
					'status' => 'refused',
					'code'   => Code::NOT_PERMITTED,
				)
			);
		}

		$name = is_string( $made['filename'] ?? null ) ? preg_replace( '/[^A-Za-z0-9._\-]/', '', $made['filename'] ) : '';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . ( '' === $name || null === $name ? 'magnero-seo-redirects.csv' : $name ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $made['csv'] ) );

		echo $made['csv']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A text/csv attachment with nosniff, never a page: HTML escaping would corrupt the CSV bytes the facade made.
		exit;
	}

	/**
	 * The start of every handler: POST only, then the facade, then the permission and the nonce (both before a field is read).
	 *
	 * @param string $action The action (also the nonce action).
	 * @return array{0: Services, 1: int} The facade and the user.
	 */
	private function begin( string $action ): array {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'The rule file is handled with the forms of the Redirects screen only.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$services = $this->facade();

		if ( null === $services ) {
			wp_die( esc_html__( 'The rule file is not available on this site. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 503 ) );
		}

		$user = get_current_user_id();

		PanelKit::authorize( $action, $user > 0 && $services->can( Operation::KIND_REDIRECTS, $user ) );

		return array( $services, $user );
	}

	/**
	 * Sends the browser back to the layer with what happened, as closed words and numbers, and ends the request.
	 *
	 * @param string                    $action The action that was handled (one of NOTICE_ACTIONS).
	 * @param array<string, mixed>      $result The answer of the facade, or a refusal made here.
	 * @param array<string, int|string> $extra  More arguments of the address (the part of the export that was asked for).
	 */
	private function back( string $action, array $result, array $extra = array() ): never {
		$status = $result['status'] ?? '';
		$args   = array(
			self::ARG_ACTION => $action,
			self::ARG_STATUS => 'ok' === $status || 'refused' === $status ? (string) $status : 'failed',
		);

		$code = self::known_code( $result['code'] ?? null );

		if ( '' !== $code ) {
			$args[ self::ARG_CODE ] = $code;
		}

		// What a refused file says about itself: how many rows could not be read and the first of them (a line, a word and a column of the header), nothing of a cell.
		$errors = $result['error_count'] ?? null;

		if ( 'ok' !== $status && is_int( $errors ) && $errors > 0 ) {
			$args[ self::ARG_ERRORS ] = min( $errors, Capacity::CSV_ROWS );
			$first                    = self::issue_of( is_array( $result['errors'] ?? null ) ? ( array_values( $result['errors'] )[0] ?? null ) : null );

			if ( null !== $first ) {
				$args[ self::ARG_LINE ] = $first['line'];
				$args[ self::ARG_WORD ] = $first['code'];

				if ( '' !== $first['column'] ) {
					$args[ self::ARG_COLUMN ] = $first['column'];
				}
			}
		}

		// The counts of a last stretch that had nothing to write: numbers only, no rule, no line, no name. A summary that does not obey the rules of those counts is left out, never clamped.
		$summary = $result['summary'] ?? null;

		if ( Code::NOTHING_TO_DO === $code && is_array( $summary ) ) {
			$counts = self::counts_text( $summary['looked_at'] ?? null, $summary['unchanged'] ?? null, $summary['refused'] ?? null );

			if ( null !== $counts ) {
				$args[ self::ARG_COUNTS ] = $counts;
			}
		}

		wp_safe_redirect( PanelKit::url( AdminNavigation::SLUG_PREFIX . 'redirects', $args + $extra ) . '#' . self::LAYER );
		exit;
	}

	// ---------------------------------------------------------------- inputs

	/**
	 * A code word that goes into an address: only a word that Code knows and that is a short plain word, the empty text for anything else.
	 *
	 * @param mixed $code The value.
	 */
	private static function known_code( mixed $code ): string {
		return is_string( $code ) && 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $code ) && Code::is_known( $code ) ? $code : '';
	}

	/**
	 * The counts of a last stretch with nothing to write as "looked at-unchanged-refused": whole numbers of 0 to Capacity::REDIRECTS_PER_OPERATION, the first one the sum of the other two.
	 * Null when they are anything else.
	 *
	 * @param mixed $looked    Rules looked at.
	 * @param mixed $unchanged Rules that already exist exactly as in the file.
	 * @param mixed $refused   Rules that were refused.
	 */
	private static function counts_text( mixed $looked, mixed $unchanged, mixed $refused ): ?string {
		foreach ( array( $looked, $unchanged, $refused ) as $count ) {
			if ( ! is_int( $count ) || $count < 0 || $count > Capacity::REDIRECTS_PER_OPERATION ) {
				return null;
			}
		}

		return $looked === $unchanged + $refused ? $looked . '-' . $unchanged . '-' . $refused : null;
	}

	/**
	 * The facade, or null while the family is unavailable.
	 */
	private function facade(): ?Services {
		$services = ( $this->services )();

		return $services instanceof Services ? $services : null;
	}

	/**
	 * The identifier of the upload a button of a form sent: 32 lower case hex digits, or the empty text.
	 */
	private static function posted_upload(): string {
		$id = PanelKit::posted( 'upload' );

		return is_string( $id ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $id ) ? $id : '';
	}

	/**
	 * A posted whole number that matches the pattern exactly, null for anything else (missing, an array, a sign, a decimal, a leading zero, spaces).
	 *
	 * @param string $name    The field.
	 * @param string $pattern The pattern of the exact text.
	 */
	private static function posted_number( string $name, string $pattern ): ?int {
		$value = PanelKit::posted( $name );

		return is_string( $value ) && 1 === preg_match( $pattern, $value ) ? (int) $value : null;
	}

	/**
	 * A count of the facade: a whole number of at least zero, zero for anything else.
	 *
	 * @param mixed $value The value.
	 */
	private static function count_of( mixed $value ): int {
		return is_int( $value ) && $value > 0 ? $value : 0;
	}

	/**
	 * The bytes and the name of a file that was sent in, read in memory from the temporary file of that very upload, or the code word of what is wrong with it.
	 *
	 * @param string $field The name of the file field.
	 * @param int    $max   The most bytes.
	 * @return array{bytes: string, name: string}|string The file, or Code::UPLOAD_TOO_LARGE or Code::UPLOAD_INVALID.
	 */
	private static function uploaded( string $field, int $max ): array|string {
		// The nonce was already checked by begin(); checked again here so the file is never read without it.
		check_admin_referer( self::ACTION_UPLOAD );

		if ( ! isset( $_FILES[ $field ] ) || ! is_array( $_FILES[ $field ] ) ) {
			return Code::UPLOAD_INVALID;
		}

		$file = array(
			'error'    => isset( $_FILES[ $field ]['error'] ) ? (int) $_FILES[ $field ]['error'] : null,
			'size'     => isset( $_FILES[ $field ]['size'] ) ? (int) $_FILES[ $field ]['size'] : null,
			'name'     => isset( $_FILES[ $field ]['name'] ) && is_string( $_FILES[ $field ]['name'] ) ? sanitize_file_name( wp_unslash( $_FILES[ $field ]['name'] ) ) : '',
			'tmp_name' => isset( $_FILES[ $field ]['tmp_name'] ) && is_string( $_FILES[ $field ]['tmp_name'] ) ? sanitize_text_field( $_FILES[ $field ]['tmp_name'] ) : null,
		);

		$error = $file['error'] ?? null;

		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return Code::UPLOAD_TOO_LARGE;
		}

		if ( UPLOAD_ERR_OK !== $error || ! is_string( $file['tmp_name'] ?? null ) || ! is_uploaded_file( $file['tmp_name'] ) || ! is_int( $file['size'] ?? null ) || $file['size'] < 1 ) {
			return Code::UPLOAD_INVALID;
		}

		if ( $file['size'] > $max ) {
			return Code::UPLOAD_TOO_LARGE;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the temporary file that PHP made for this very upload (is_uploaded_file() above, the size limit above); it is not a path or an address from a field.
		$bytes = file_get_contents( $file['tmp_name'], false, null, 0, $max + 1 );

		if ( ! is_string( $bytes ) ) {
			return Code::UPLOAD_INVALID;
		}

		return strlen( $bytes ) <= $max ? array(
			'bytes' => $bytes,
			'name'  => is_string( $file['name'] ?? null ) ? $file['name'] : '',
		) : Code::UPLOAD_TOO_LARGE;
	}

	/**
	 * The part of the export the address names: a rule number and a size, each exactly a whole number (0 and 100 when the address names none). A malformed value is not valid, and is never turned
	 * into the default.
	 *
	 * @return array{after: int, limit: int, valid: bool}
	 */
	private static function cursor(): array {
		$after = self::raw_query( self::ARG_AFTER );
		$limit = self::raw_query( self::ARG_LIMIT );

		$after_ok = null === $after || ( is_string( $after ) && 1 === preg_match( '/^(?:0|[1-9][0-9]{0,9})$/D', $after ) );
		$limit_ok = null === $limit || ( is_string( $limit ) && 1 === preg_match( '/^[1-9][0-9]{0,2}$/D', $limit ) && (int) $limit <= Repository::MAX_PAGE );
		$valid    = $after_ok && $limit_ok;

		return array(
			'after' => $valid && is_string( $after ) ? (int) $after : 0,
			'limit' => $valid && is_string( $limit ) ? (int) $limit : self::DEFAULT_LIMIT,
			'valid' => $valid,
		);
	}

	/**
	 * Whether the address names a part of the export at all (valid or not).
	 */
	private static function cursor_asked(): bool {
		return null !== self::raw_query( self::ARG_AFTER ) || null !== self::raw_query( self::ARG_LIMIT );
	}

	/**
	 * An argument of the address exactly as sent (read only, to choose what to show; a change is never made from it), null when it is missing.
	 *
	 * @param string $name The argument.
	 */
	private static function raw_query( string $name ): mixed {
		// A value that is not a text becomes the empty text, which cursor() judges as malformed, as before.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation: the value only chooses which part of the export is shown, and nothing is changed from a GET.
		return isset( $_GET[ $name ] ) ? ( is_string( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '' ) : null;
	}

	/**
	 * The address of a part of the export, in the layer.
	 *
	 * @param int $after The rule number the part continues after.
	 * @param int $limit The size of the part.
	 */
	private static function part_url( int $after, int $limit ): string {
		return PanelKit::url(
			AdminNavigation::SLUG_PREFIX . 'redirects',
			array(
				self::ARG_AFTER => $after,
				self::ARG_LIMIT => $limit,
			)
		) . '#' . self::LAYER;
	}
}
