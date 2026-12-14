<?php
/**
 * The Local SEO screen: the stored business locations, their form and the module preferences.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Local\BusinessTypes;
use MagneroSEO\Domain\Local\Hours;
use MagneroSEO\Domain\Local\Location;
use MagneroSEO\Domain\Local\LocationBook;
use MagneroSEO\Domain\Local\Payments;
use MagneroSEO\Domain\Schema\SiteEntity;
use MagneroSEO\Infrastructure\WordPress\Local\LocalPrefsStore;
use MagneroSEO\Infrastructure\WordPress\Local\LocalShortcodes;
use MagneroSEO\Infrastructure\WordPress\Local\LocationManagement;
use MagneroSEO\Infrastructure\WordPress\Local\LocationRepository;
use MagneroSEO\Infrastructure\WordPress\Local\ManagementResult;
use MagneroSEO\Infrastructure\WordPress\Localization\LocalBusinessLabels;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Modules\Registry;

/**
 * The content of the Local SEO screen: what the module does on this site, the stored locations, the form that adds or changes one and
 * the module preferences. It prints content only; the heading and the place in the menu belong to the settings page, which calls
 * render(). The forms post to admin-post.php, so they sit outside the settings form.
 *
 * Every change is a POST to one action ("magneroseo_local") that names its operation (save, delete, primary, prefs), with its own nonce and
 * the screen's capability (an injected closure; manage_options by default); a GET changes nothing (the edit link and the notice are navigation, read strictly). A location is read as
 * posted and judged by Location::from_input(), which reports every problem at once and repairs nothing; then the logo ID and the page ID
 * are checked against WordPress. A refusal is shown on the answer page with its reasons and a way back, and stores nothing. A change is
 * made from a fresh read of the stored list and written by compare-and-swap; it is refused when the form's revision is not the stored one
 * or when somebody wrote in between.
 *
 * The form of a location is a dialog (Ui::layer_open(), id magneroseo-local-form): a card on the page without the script, a layer with it, holding ONE form with two tabs
 * (business information, opening hours) that are one save with one revision. A location the address asks to edit is announced to the script with a marker
 * (data-magneroseo-initial-layer) naming that fixed id; the address itself is never an instruction to the script.
 *
 * The preferences form carries a revision of its own ("prefs_revision", the revision of the stored preferences that LocationManagement::preferences_view() gave in the same fresh read as the values the form
 * shows; it is not the revision of the list of locations) and saves through LocationManagement::save_preferences_from(): a form that was opened before another change to the preferences was saved is
 * refused and writes nothing, and a form that carries no such revision, or a damaged one, is refused too. The panel has no other way to write the preferences.
 */
final class LocalPanel {

	/**
	 * The admin-post action of every change.
	 */
	public const ACTION = 'magneroseo_local';

	/**
	 * The prefix of the nonce action of an operation: the prefix and the operation.
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The name of the posted array that holds the fields of a location or the preferences.
	 */
	public const FIELD = self::ACTION . '_input';

	/**
	 * The name of the posted field that holds the revision of the stored preferences the preferences form was made from (the list of locations has its own, "revision").
	 */
	public const PREFS_REVISION = 'prefs_revision';

	/**
	 * The operations, each with its own nonce.
	 */
	private const OPERATIONS = array( 'save', 'delete', 'primary', 'prefs' );

	/**
	 * The query word of the notice after a change.
	 */
	private const DONE = self::ACTION . '_done';

	/**
	 * The query word of the location that is being edited.
	 */
	private const EDIT = self::ACTION . '_edit';

	/**
	 * The service that validates and makes every change; the same one any other transport uses.
	 *
	 * @var LocationManagement
	 */
	private LocationManagement $management;

	/**
	 * Returns whether the current user may use this screen (the guard of the render and of the handler).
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
	 * @param LocationRepository      $locations  The stored locations.
	 * @param LocalPrefsStore         $prefs      The stored preferences, which hold the module switch.
	 * @param SettingsRepository      $settings   The site settings (the schema switch and the identity of the site).
	 * @param PluginInspector         $inspector  Detector of other SEO plugins.
	 * @param Registry                $modules    The module registry, for what the module is doing.
	 * @param LocationManagement|null $management The management service; the panel builds one that uses $can when none is given.
	 * @param Closure|null            $can        Returns whether the current user may use the screen (for example the Local grant of the roles gate); manage_options when none is given.
	 */
	public function __construct(
		private readonly LocationRepository $locations,
		private readonly LocalPrefsStore $prefs,
		private readonly SettingsRepository $settings,
		private readonly PluginInspector $inspector,
		private readonly Registry $modules,
		?LocationManagement $management = null,
		?Closure $can = null,
	) {
		$this->can        = $can ?? static fn (): bool => current_user_can( 'manage_options' );
		$this->management = $management ?? new LocationManagement( $locations, $prefs, $this->can );
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The address of the screen.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'local', admin_url( 'admin.php' ) );
	}

	/**
	 * Prints the content of the screen.
	 */
	public function render(): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		$this->render_notice();
		$this->render_status();

		if ( ! $this->locations->readable() ) {
			return;
		}

		// The locations, the preferences and the shortcodes are the tabs of one group. The location form is a dialog (its own id, magneroseo-local-form) printed between
		// the first two panels, so the stored lists are read in the order they always were; it is not a panel, and the link that edits a location opens it.
		echo '<div class="magneroseo-local-tabs" data-magneroseo-tabset data-magneroseo-label="' . esc_attr__( 'Local SEO', 'magnero-seo' ) . '">';

		$this->render_locations();
		$this->render_form();
		$this->render_prefs();
		$this->render_shortcodes();

		echo '</div>';
	}

	/**
	 * The form target: checks the capability, the operation and its nonce, then makes the one change and goes back to the screen.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes local SEO settings.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';

		if ( ! in_array( $operation, self::OPERATIONS, true ) ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $operation );

		// Tags are stripped while percent-encoding (e.g. location URLs) and line breaks stay intact; Location::from_input() and LocalPrefs::from_input() judge every value strictly.
		$this->post = map_deep( wp_unslash( $_POST ), 'wp_strip_all_tags' );

		$result = match ( $operation ) {
			'save' => $this->save_location(),
			'delete' => $this->management->delete( $this->posted_number( 'location_id' ), (string) $this->posted_text( 'revision' ) ),
			'primary' => $this->management->set_primary( $this->posted_number( 'location_id' ), (string) $this->posted_text( 'revision' ) ),
			default => $this->management->save_preferences_from( $this->preferences_input(), (string) $this->posted_text( self::PREFS_REVISION ) ),
		};

		if ( ! $result->ok() ) {
			$this->refuse_result( $result );
		}

		wp_safe_redirect( add_query_arg( self::DONE, $operation, $this->screen_url() ) );
		exit;
	}

	/**
	 * Adds or changes a location from the posted form.
	 */
	private function save_location(): ManagementResult {
		$input = $this->posted_fields();
		$id    = $this->posted_number( 'location_id' );

		// An unchecked box is not posted at all, so its absence is the answer "off"; every other field is judged as posted.
		$input['output']   = isset( $input['output'] ) ? '1' : '0';
		$input['payments'] = isset( $input['payments'] ) && is_array( $input['payments'] ) ? array_values( $input['payments'] ) : array();

		$revision = (string) $this->posted_text( 'revision' );

		return $id > 0 ? $this->management->update( $id, $input, $revision ) : $this->management->create( $input, $revision );
	}

	/**
	 * The posted preferences as the booleans and the choice the preferences take.
	 *
	 * @return array<string, mixed>
	 */
	private function preferences_input(): array {
		$posted = $this->posted_fields();

		return array(
			'enabled'           => isset( $posted['enabled'] ),
			'output_home'       => isset( $posted['output_home'] ),
			'output_pages'      => isset( $posted['output_pages'] ),
			'shortcodes'        => isset( $posted['shortcodes'] ),
			'link_organization' => isset( $posted['link_organization'] ),
			'map_provider'      => $posted['map_provider'] ?? 'none',
		);
	}

	/**
	 * Ends the request with the reason a change was not made. Nothing was stored.
	 *
	 * @param ManagementResult $result The refusal.
	 */
	private function refuse_result( ManagementResult $result ): never {
		match ( $result->code ) {
			ManagementResult::FORBIDDEN => wp_die( esc_html__( 'You are not allowed to manage these settings.', 'magnero-seo' ), '', array( 'response' => 403 ) ),
			ManagementResult::INVALID => $this->refuse( $result->issues ),
			ManagementResult::NOT_FOUND => $this->refuse( array( new Issue( 'location_id', 'not_found', __( 'No location has this ID.', 'magnero-seo' ) ) ) ),
			default => $this->refuse_write( $result->code ),
		};
	}

	/**
	 * Ends the request with the reason a write was not made.
	 *
	 * @param string $result One of the codes ManagementResult::STALE, BLOCKED or FAILED.
	 */
	private function refuse_write( string $result ): never {
		$message = match ( $result ) {
			ManagementResult::STALE => __( 'The stored data was changed after this form was opened, so nothing was saved. Go back, reload the screen and make the change again.', 'magnero-seo' ),
			ManagementResult::BLOCKED => $this->blocked_text(),
			default => __( 'The data could not be stored. Nothing was changed.', 'magnero-seo' ),
		};

		wp_die(
			esc_html( $message ),
			'',
			array(
				'response'  => 409,
				'back_link' => true,
			)
		);
	}

	/**
	 * Ends the request with the reasons of a refusal and a way back. Nothing was stored.
	 *
	 * @param Issue[] $issues The reasons.
	 */
	private function refuse( array $issues ): never {
		$html = '<p>' . esc_html__( 'Nothing was saved. Fix the following and try again.', 'magnero-seo' ) . '</p><ul>';

		foreach ( $issues as $issue ) {
			$html .= '<li><strong>' . esc_html( $this->field_label( $issue->path ) ) . '</strong>: ' . esc_html( $issue->message ) . '</li>';
		}

		wp_die(
			wp_kses(
				$html . '</ul>',
				array(
					'p'      => array(),
					'ul'     => array(),
					'li'     => array(),
					'strong' => array(),
				)
			),
			'',
			array(
				'response'  => 400,
				'back_link' => true,
			)
		);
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
	 * One posted text, cleaned; empty when it is missing or not a text.
	 *
	 * @param string $key The name of the field.
	 */
	private function posted_text( string $key ): ?string {
		$value = is_string( $this->post[ $key ] ?? null ) ? $this->post[ $key ] : '';

		return '' === $value ? null : $value;
	}

	/**
	 * One posted whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param string $key The name of the field.
	 */
	private function posted_number( string $key ): int {
		$text = $this->posted_text( $key );

		return null !== $text && preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) === 1 ? (int) $text : 0;
	}

	/**
	 * A word of the query string, cleaned. Navigation only: nothing is changed by a request that carries it.
	 *
	 * @param string $key The query word.
	 */
	private function query_value( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the edit link and the notice after a change change nothing, and the value is read as a plain whole number or one word of a fixed list.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * The notice after a change.
	 */
	private function render_notice(): void {
		$text = match ( $this->query_value( self::DONE ) ) {
			'saved' => __( 'The location was saved.', 'magnero-seo' ),
			'deleted' => __( 'The location was deleted.', 'magnero-seo' ),
			'primary' => __( 'The primary location was changed.', 'magnero-seo' ),
			'prefs' => __( 'The preferences were saved.', 'magnero-seo' ),
			default => '',
		};

		if ( '' !== $text ) {
			echo '<div class="notice notice-success"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * What the module does on this site, and why it would print nothing.
	 */
	private function render_status(): void {
		$reason = $this->modules->status()['local']['reason'] ?? '';
		$count  = $this->locations->book()->count();
		$why    = $this->silence_reasons();
		$class  = match ( $reason ) {
			Registry::REGISTERED => 'is-success',
			Registry::DISABLED => 'is-neutral',
			Registry::REGISTRATION_FAILED => 'is-danger',
			default => 'is-warning',
		};
		$word = match ( $reason ) {
			Registry::REGISTERED => __( 'Running', 'magnero-seo' ),
			Registry::DISABLED => __( 'Off', 'magnero-seo' ),
			Registry::REGISTRATION_FAILED => __( 'Failed to start', 'magnero-seo' ),
			default => __( 'Not running', 'magnero-seo' ),
		};

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Local business', 'magnero-seo' );
		Ui::tip( __( 'While the Local SEO module is on, the stored locations are written as LocalBusiness structured data (JSON-LD) on the home page and on the page named as the location\'s own, and the shortcodes and blocks below show them to visitors. Nothing is measured or promised about search results.', 'magnero-seo' ), __( 'Local business', 'magnero-seo' ), 'magneroseo-local-about' );
		echo '</h3><span class="magneroseo-badge ' . esc_attr( $class ) . '">' . esc_html( $word ) . '</span></header>';

		echo '<dl class="magneroseo-facts">';
		echo '<dt>' . esc_html__( 'Locations stored', 'magnero-seo' ) . '</dt><dd>' . esc_html( sprintf( /* translators: 1: number of locations, 2: most locations */ __( '%1$d of %2$d', 'magnero-seo' ), $count, LocationBook::MAX_LOCATIONS ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Site identity', 'magnero-seo' ) . '</dt><dd>' . esc_html( $this->identity_text() ) . '</dd>';
		echo '</dl>';

		if ( array() !== $why ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'No structured data is printed right now:', 'magnero-seo' ) . ' ' . esc_html( implode( ' ', $why ) ) . '</p>';
		}

		if ( ! $this->locations->readable() || ! $this->prefs->readable() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $this->blocked_text() ) . '</p></div>';
		}

		echo '</div>';
	}

	/**
	 * Why the module would print no structured data now, one sentence each.
	 *
	 * @return string[]
	 */
	private function silence_reasons(): array {
		$reasons = array();
		$status  = $this->modules->status()['local'] ?? null;

		if ( ! $this->prefs->enabled() ) {
			$reasons[] = __( 'The Local SEO module is switched off under Preferences.', 'magnero-seo' );
		} elseif ( null === $status || ! $status['active'] ) {
			$reasons[] = __( 'The module is on but not running yet; it starts with the next page load.', 'magnero-seo' );
		}

		if ( ! $this->settings->get()->schema_enabled() ) {
			$reasons[] = __( 'The Schema module is off, and no structured data is printed while it is.', 'magnero-seo' );
		}

		if ( array() !== $this->inspector->conflicts() ) {
			$reasons[] = __( 'Another SEO plugin is active and owns the page head.', 'magnero-seo' );
		}

		if ( 0 === $this->locations->book()->count() ) {
			$reasons[] = __( 'No location is stored yet.', 'magnero-seo' );
		}

		return $reasons;
	}

	/**
	 * What the site identity says, in one sentence: whether the locations name an organization as their parent.
	 */
	private function identity_text(): string {
		$settings = $this->settings->get();

		if ( SiteEntity::ORGANIZATION === $settings->schema_site_type() ) {
			return __( 'Organization. A location names it as its parent organization when the preference below is on; the organization itself is described by the Schema module only.', 'magnero-seo' );
		}

		return __( 'No Organization is set under Schema, so a location names no parent organization.', 'magnero-seo' );
	}

	/**
	 * The table of the stored locations, with the actions of each.
	 */
	private function render_locations(): void {
		$book = $this->locations->book();

		echo '<div class="magneroseo-card" id="magneroseo-local-locations" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Locations', 'magnero-seo' ) . '"><header><h3>' . esc_html__( 'Locations', 'magnero-seo' ) . '</h3>';

		// The primary action of the original locations tab: the dialog of the location form opens from this button, and without the script the link leads to the form where
		// it stands on the page. While a location is being changed the dialog is that location's, so a new one is asked for with the plain address of the screen.
		if ( null !== $this->edited_location( $book ) ) {
			echo '<a class="button button-primary" href="' . esc_url( $this->screen_url() . '#magneroseo-local-form' ) . '">' . esc_html__( 'Add a location', 'magnero-seo' ) . '</a>';
		} else {
			echo '<a class="button button-primary" href="#magneroseo-local-form" data-magneroseo-fallback>' . esc_html__( 'Add a location', 'magnero-seo' ) . '</a>';

			Ui::layer_button( 'magneroseo-local-form', __( 'Add a location', 'magnero-seo' ), 'button button-primary' );
		}

		echo '</header>';

		if ( 0 === $book->count() ) {
			Ui::state( 'empty', __( 'No location is stored yet', 'magnero-seo' ), __( 'Add the first one with Add a location.', 'magnero-seo' ), __( 'Add a location', 'magnero-seo' ), $this->screen_url() . '#magneroseo-local-form' );
			echo '</div>';

			return;
		}

		Ui::table_open( __( 'Locations', 'magnero-seo' ), 'magneroseo-local-table' );
		// The columns of the original locations table first (the place with its type and state, the address), then the ones only the real records have.
		echo '<thead><tr><th>' . esc_html__( 'Name', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Address', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Telephone', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Page', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Structured data', 'magnero-seo' ) . '</th><th>' . esc_html__( 'ID', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Actions', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $book->all() as $location ) {
			$primary = $book->primary_id() === $location->id;

			echo '<tr><td><strong>' . esc_html( $location->name ) . '</strong><br />' . esc_html( LocalBusinessLabels::words( $location->type ) ) . ( $primary ? ' <span class="magneroseo-badge is-success">' . esc_html__( 'Primary', 'magnero-seo' ) . '</span>' : '' ) . '</td>';
			echo '<td>' . esc_html( implode( ', ', $location->address_lines() ) ) . '</td>';
			echo '<td>' . esc_html( $location->phone ) . '</td>';
			echo '<td>' . esc_html( $this->page_text( $location ) ) . '</td>';
			echo '<td><span class="magneroseo-badge ' . esc_attr( $location->output ? 'is-success' : 'is-neutral' ) . '">' . esc_html( $location->output ? __( 'Written', 'magnero-seo' ) : __( 'Off for this location', 'magnero-seo' ) ) . '</span></td>';
			echo '<td>' . esc_html( (string) $location->id ) . '</td>';
			echo '<td class="magneroseo-row-actions">';
			echo '<a class="button button-small" href="' . esc_url( add_query_arg( self::EDIT, $location->id, $this->screen_url() ) . '#magneroseo-local-form' ) . '">' . esc_html__( 'Edit', 'magnero-seo' ) . '</a> ';

			if ( ! $primary ) {
				$this->action_form( 'primary', $location->id, $book->revision(), __( 'Make primary', 'magnero-seo' ), 'button button-small' );
			}

			$this->action_form( 'delete', $location->id, $book->revision(), __( 'Delete', 'magnero-seo' ), 'button button-small magneroseo-button-danger' );

			echo '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '<p class="description">' . esc_html__( 'The primary location is the one written on the home page. The first location counts until another one is chosen.', 'magnero-seo' ) . '</p></div>';
	}

	/**
	 * The page a location names as its own, as words for the table.
	 *
	 * @param Location $location The location.
	 */
	private function page_text( Location $location ): string {
		if ( $location->page_id < 1 ) {
			return '';
		}

		$title = get_the_title( $location->page_id );

		return '' === $title ? (string) $location->page_id : $title . ' (#' . $location->page_id . ')';
	}

	/**
	 * One small POST form of a row: a button that changes one location.
	 *
	 * @param string $operation The operation, "primary" or "delete".
	 * @param int    $id        The location ID.
	 * @param string $revision  The revision of the list the form is made from.
	 * @param string $label     The button text.
	 * @param string $classes   The classes of the button.
	 */
	private function action_form( string $operation, int $id, string $revision, string $label, string $classes ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form" data-magneroseo-nodirty>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" /><input type="hidden" name="location_id" value="' . esc_attr( (string) $id ) . '" /><input type="hidden" name="revision" value="' . esc_attr( $revision ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $operation ) ) . '" />';
		echo '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	/**
	 * The form that adds a location, or changes the one named by the query string.
	 */
	private function render_form(): void {
		$book    = $this->locations->book();
		$editing = $this->edited_location( $book );
		$values  = null === $editing ? $this->blank_values() : $editing->to_array();
		$types   = array();

		foreach ( BusinessTypes::all() as $type ) {
			$types[ $type ] = LocalBusinessLabels::words( $type );
		}

		$title = null === $editing ? __( 'Add a location', 'magnero-seo' ) : sprintf( /* translators: %d: location ID */ __( 'Edit location %d', 'magnero-seo' ), $editing->id );

		// The location dialog of the original design (its "new location" modal): a card on the page without the script, a layer with it. A location that the address names
		// (and that exists) is announced to the script with the marker, which opens the dialog; a new location is opened by the button or the link to #magneroseo-local-form.
		if ( null !== $editing ) {
			echo '<span hidden data-magneroseo-initial-layer="magneroseo-local-form"></span>';
		}

		if ( $book->count() >= LocationBook::MAX_LOCATIONS && null === $editing ) {
			Ui::layer_open( 'magneroseo-local-form', $title );
			echo '<p>' . esc_html( sprintf( /* translators: %d: most locations */ __( 'The list is full: it takes at most %d locations. Delete one to add another.', 'magnero-seo' ), LocationBook::MAX_LOCATIONS ) ) . '</p>';
			Ui::layer_close();

			return;
		}

		// ONE form holds the whole dialog (identity, address and hours are one save with one revision, only shown in two tabs); the row actions of the table are separate forms.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="save" /><input type="hidden" name="location_id" value="' . esc_attr( (string) ( null === $editing ? 0 : $editing->id ) ) . '" /><input type="hidden" name="revision" value="' . esc_attr( $book->revision() ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . 'save' ) ) . '" />';

		Ui::layer_open( 'magneroseo-local-form', $title );

		echo '<p>' . esc_html__( 'Only what you enter here is ever written as structured data or shown to visitors: nothing is taken from the site title, an account or another plugin. Name, street, city and country are required.', 'magnero-seo' ) . '</p>';
		echo '<div class="magneroseo-local-form-tabs" data-magneroseo-tabset data-magneroseo-label="' . esc_attr__( 'Location details', 'magnero-seo' ) . '">';
		echo '<div data-magneroseo-tabpanel data-label="' . esc_attr__( 'Business information', 'magnero-seo' ) . '"><h4>' . esc_html__( 'About the business', 'magnero-seo' ) . '</h4><table class="form-table" role="presentation">';

		$this->text_row( 'name', __( 'Name', 'magnero-seo' ), $values, 'text', true, __( 'The public name of the business at this place.', 'magnero-seo' ) );
		$this->select_row( 'type', __( 'Business type', 'magnero-seo' ), $values, $types );
		$this->text_row( 'url', __( 'Website', 'magnero-seo' ), $values, 'url', false, __( 'An absolute http or https address. Empty writes no address.', 'magnero-seo' ) );
		$this->text_row( 'phone', __( 'Telephone', 'magnero-seo' ), $values, 'tel', false, __( 'With the country code if you can, for example +90 212 555 01 23: digits, spaces, dots, hyphens and brackets, 7 to 15 digits.', 'magnero-seo' ) );
		$this->image_row( 'logo_id', __( 'Logo image ID', 'magnero-seo' ), $values, __( 'The logo, chosen from the Media Library. Without the picker, read the number after post= in the address bar of the image. It is checked against the Media Library when it is printed. Empty or 0 means no logo.', 'magnero-seo' ) );
		$this->text_row( 'price_range', __( 'Price range', 'magnero-seo' ), $values, 'text', false, __( 'For example $$ or 20-60 EUR. Up to 40 characters.', 'magnero-seo' ) );
		$this->text_row( 'currencies', __( 'Currencies accepted', 'magnero-seo' ), $values, 'text', false, __( 'Codes of three capital letters (ISO 4217) separated by commas or spaces, for example TRY, EUR. Up to 10.', 'magnero-seo' ), array(), is_array( $values['currencies'] ?? null ) ? implode( ', ', $values['currencies'] ) : '' );
		$this->payments_row( $values );

		echo '</table><h4>' . esc_html__( 'Address and position', 'magnero-seo' ) . '</h4><table class="form-table" role="presentation">';

		$this->text_row( 'street', __( 'Street address', 'magnero-seo' ), $values, 'text', true );
		$this->text_row( 'locality', __( 'City or town', 'magnero-seo' ), $values, 'text', true );
		$this->text_row( 'region', __( 'Region or state', 'magnero-seo' ), $values );
		$this->text_row( 'postal_code', __( 'Postal code', 'magnero-seo' ), $values );
		$this->text_row(
			'country',
			__( 'Country code', 'magnero-seo' ),
			$values,
			'text',
			true,
			__( 'Two letters, for example TR, GB or US (ISO 3166-1 alpha-2). The format is checked, not a list of countries.', 'magnero-seo' ),
			array(
				'maxlength' => '2',
				'size'      => '3',
			)
		);
		$this->text_row( 'latitude', __( 'Latitude', 'magnero-seo' ), $values, 'text', false, __( 'A plain decimal from -90 to 90, for example 41.0082. Latitude and longitude go together or not at all.', 'magnero-seo' ), array( 'inputmode' => 'decimal' ) );
		$this->text_row( 'longitude', __( 'Longitude', 'magnero-seo' ), $values, 'text', false, __( 'A plain decimal from -180 to 180, for example 28.9784.', 'magnero-seo' ), array( 'inputmode' => 'decimal' ) );
		echo '</table><h4>' . esc_html__( 'Where it is written', 'magnero-seo' ) . '</h4><table class="form-table" role="presentation">';

		$this->number_row( 'page_id', __( 'Page of this location', 'magnero-seo' ), $values, __( 'The ID of the page or post that stands for this location, for example its contact page. The location is written as structured data on that page. Empty or 0 means none.', 'magnero-seo' ) );

		echo '<tr><th scope="row">' . esc_html__( 'Structured data', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[output]" value="1"' . checked( (bool) ( $values['output'] ?? true ), true, false ) . ' /> ' . esc_html__( 'Write this location as structured data', 'magnero-seo' ) . '</label></td></tr>';
		echo '</table></div>';

		// The second tab of the same form: the hours of the week and the exceptions (their script hooks are the ones the rows always had).
		echo '<div data-magneroseo-tabpanel data-label="' . esc_attr__( 'Opening hours', 'magnero-seo' ) . '"><table class="form-table" role="presentation">';

		$this->hours_rows( $values );

		echo '</table></div></div>';

		Ui::layer_foot();

		echo '<p class="magneroseo-actions">';

		// A location that is being changed is left by its link (the plain address of the screen); a new one is left by closing the dialog, which only the script can do.
		if ( null !== $editing ) {
			echo '<a class="button" href="' . esc_url( $this->screen_url() ) . '">' . esc_html__( 'Cancel', 'magnero-seo' ) . '</a>';
		} else {
			echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Cancel', 'magnero-seo' ) . '</button>';
		}

		submit_button( null === $editing ? __( 'Add location', 'magnero-seo' ) : __( 'Save location', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => 'magneroseo-local-save' ) );

		echo '</p>';

		Ui::layer_close( true );

		echo '</form>';
	}

	/**
	 * The location the query string asks to edit, or null for the form that adds one.
	 *
	 * @param LocationBook $book The stored list.
	 */
	private function edited_location( LocationBook $book ): ?Location {
		$text = $this->query_value( self::EDIT );

		return preg_match( '/\A[1-9][0-9]{0,15}\z/', $text ) === 1 ? $book->get( (int) $text ) : null;
	}

	/**
	 * The values of the form that adds a location.
	 *
	 * @return array<string, mixed>
	 */
	private function blank_values(): array {
		$values = array_fill_keys( Location::INPUT_KEYS, '' );

		$values['type']       = BusinessTypes::DEFAULT;
		$values['currencies'] = array();
		$values['payments']   = array();
		$values['logo_id']    = 0;
		$values['page_id']    = 0;
		$values['output']     = true;

		return $values;
	}

	/**
	 * Prints a text input row of the location form.
	 *
	 * @param string                $key      The field.
	 * @param string                $label    The label.
	 * @param array<string, mixed>  $values   The values of the form.
	 * @param string                $type     The input type.
	 * @param bool                  $required Whether the field is required.
	 * @param string                $help     A note under the input.
	 * @param array<string, string> $attrs   More attributes, name to value.
	 * @param string|null           $text     The text to show instead of the value of the field.
	 */
	private function text_row( string $key, string $label, array $values, string $type = 'text', bool $required = false, string $help = '', array $attrs = array(), ?string $text = null ): void {
		$id      = 'magneroseo-local-' . str_replace( '_', '-', $key );
		$current = null === $text ? $values[ $key ] ?? '' : $text;

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . ( $required ? ' <span aria-hidden="true">*</span>' : '' ) . '</label></th><td><input type="' . esc_attr( $type ) . '" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $key . ']' ) . '" value="' . esc_attr( is_scalar( $current ) ? (string) $current : '' ) . '"' . ( $required ? ' required' : '' );

		foreach ( $attrs as $name => $value ) {
			echo ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}

		echo ' autocomplete="off" />' . ( '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>' ) . '</td></tr>';
	}

	/**
	 * Prints a whole number input row.
	 *
	 * @param string               $key    The field.
	 * @param string               $label  The label.
	 * @param array<string, mixed> $values The values of the form.
	 * @param string               $help   A note under the input.
	 */
	private function number_row( string $key, string $label, array $values, string $help ): void {
		$id      = 'magneroseo-local-' . str_replace( '_', '-', $key );
		$current = (int) ( is_int( $values[ $key ] ?? null ) ? $values[ $key ] : 0 );

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><input type="number" class="small-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $key . ']' ) . '" value="' . esc_attr( $current > 0 ? (string) $current : '' ) . '" min="0" step="1" /><p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * Prints the row of a field that holds an image of the Media Library: the number field (the one writer) with the picture and the buttons of the media
	 * picker. The field is the same one the form posted before, with the same name and rules.
	 *
	 * @param string               $key    The field.
	 * @param string               $label  The label.
	 * @param array<string, mixed> $values The values of the form.
	 * @param string               $help   A note under the field.
	 */
	private function image_row( string $key, string $label, array $values, string $help ): void {
		$id      = 'magneroseo-local-' . str_replace( '_', '-', $key );
		$current = (int) ( is_int( $values[ $key ] ?? null ) ? $values[ $key ] : 0 );

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		Ui::media_picker( $id, self::FIELD . '[' . $key . ']', (string) $current, 'id' );
		echo '<p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * Prints a select row.
	 *
	 * @param string                $key     The field.
	 * @param string                $label   The label.
	 * @param array<string, mixed>  $values  The values of the form.
	 * @param array<string, string> $choices Value to label.
	 */
	private function select_row( string $key, string $label, array $values, array $choices ): void {
		$id = 'magneroseo-local-' . str_replace( '_', '-', $key );

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><select id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $key . ']' ) . '">';

		foreach ( $choices as $value => $choice ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) ( $values[ $key ] ?? '' ), (string) $value, false ) . '>' . esc_html( $choice ) . '</option>';
		}

		echo '</select></td></tr>';
	}

	/**
	 * Prints the payment methods as checkboxes.
	 *
	 * @param array<string, mixed> $values The values of the form.
	 */
	private function payments_row( array $values ): void {
		$ticked = is_array( $values['payments'] ?? null ) ? $values['payments'] : array();

		echo '<tr><th scope="row">' . esc_html__( 'Payment methods', 'magnero-seo' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Payment methods', 'magnero-seo' ) . '</legend><div class="magneroseo-choices">';

		foreach ( Payments::ids() as $id ) {
			echo '<label class="magneroseo-choice"><input type="checkbox" name="' . esc_attr( self::FIELD . '[payments][]' ) . '" value="' . esc_attr( $id ) . '"' . checked( in_array( $id, $ticked, true ), true, false ) . ' /> ' . esc_html( $this->payment_label( $id ) ) . '</label>';
		}

		echo '</div><p class="description">' . esc_html__( 'Only a ticked method is stated.', 'magnero-seo' ) . '</p></fieldset></td></tr>';
	}

	/**
	 * Prints the opening hours rows: one text per day and the exceptions.
	 *
	 * @param array<string, mixed> $values The values of the form.
	 */
	private function hours_rows( array $values ): void {
		global $wp_locale;

		$sunday_first = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );

		echo '<tr><th scope="row">' . esc_html__( 'Opening hours', 'magnero-seo' ) . '</th><td><p class="description">' . esc_html__( 'For each day write closed, 24h, or intervals on a 24-hour clock such as 09:00-12:00, 13:00-18:00 (up to four, not overlapping). A closing time earlier than the opening time closes the next day: 18:00-03:00 opens at 18:00 and closes at 03:00 the day after, and belongs to the day it opens. A closing time equal to the opening time is refused; write 24h for a whole day. Closed means that nothing opens that day: it does not cancel the night before that runs past midnight. Leave a day empty to say nothing about it.', 'magnero-seo' ) . '</p></td></tr>';

		foreach ( Hours::DAYS as $day ) {
			$index = (int) array_search( $day, $sunday_first, true );
			$name  = is_object( $wp_locale ) && method_exists( $wp_locale, 'get_weekday' ) ? (string) $wp_locale->get_weekday( $index ) : ucfirst( $day );

			$this->text_row(
				'hours_' . $day,
				$name,
				$values,
				'text',
				false,
				'',
				array(
					'placeholder'               => '09:00-12:00, 13:00-18:00',
					'data-magneroseo-hours-day' => $day,
				)
			);
		}

		echo '<tr><th scope="row"><label for="magneroseo-local-hours-exceptions">' . esc_html__( 'Exceptions and holidays', 'magnero-seo' ) . '</label></th><td><textarea class="large-text code" id="magneroseo-local-hours-exceptions" name="' . esc_attr( self::FIELD . '[hours_exceptions]' ) . '" rows="6" spellcheck="false" autocomplete="off" data-magneroseo-hours-exceptions="' . esc_attr( (string) Hours::MAX_EXCEPTIONS ) . '">' . esc_textarea( is_string( $values['hours_exceptions'] ?? null ) ? $values['hours_exceptions'] : '' ) . '</textarea>';
		echo '<p class="description">' . esc_html( sprintf( /* translators: %d: most exceptions */ __( 'One per line: date | state | note, for example 2026-12-25 | closed | Christmas Day, or 2026-12-31 | 09:00-13:00. The state is closed, 24h or intervals (an interval may close the next day, such as 18:00-03:00, and must not overlap the date next to it); the note is optional. Up to %d lines; a date that has passed is kept but no longer written.', 'magnero-seo' ), Hours::MAX_EXCEPTIONS ) ) . '</p></td></tr>';
	}

	/**
	 * The preferences form.
	 */
	private function render_prefs(): void {
		// ONE fresh read gives the values of the form and the revision it carries, so the form never shows one document and vouches for another.
		$view  = $this->management->preferences_view();
		$prefs = null === $view ? null : $view['preferences'];

		echo '<div class="magneroseo-card" id="magneroseo-local-preferences" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Preferences', 'magnero-seo' ) . '"><h3>' . esc_html__( 'Preferences', 'magnero-seo' ) . '</h3>';

		if ( null === $view || null === $prefs ) {
			Ui::state( 'error', __( 'The preferences cannot be used', 'magnero-seo' ), $this->blocked_text(), __( 'Reload the screen', 'magnero-seo' ), $this->screen_url(), true );
			echo '</div>';

			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="prefs" /><input type="hidden" name="' . esc_attr( self::PREFS_REVISION ) . '" value="' . esc_attr( $view['revision'] ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . 'prefs' ) ) . '" />';
		echo '<table class="form-table" role="presentation">';

		$this->checkbox_row( 'enabled', __( 'Local SEO module', 'magnero-seo' ), $prefs->enabled, __( 'Switch the module on: structured data, shortcodes and blocks work only while it is on.', 'magnero-seo' ) );
		$this->checkbox_row( 'output_home', __( 'Home page', 'magnero-seo' ), $prefs->output_home, __( 'Write the primary location as structured data on the home page.', 'magnero-seo' ) );
		$this->checkbox_row( 'output_pages', __( 'Location pages', 'magnero-seo' ), $prefs->output_pages, __( 'Write a location as structured data on the page that is named as its own.', 'magnero-seo' ) );
		$this->checkbox_row( 'link_organization', __( 'Parent organization', 'magnero-seo' ), $prefs->link_organization, __( 'Name the Organization of the site identity as the parent of each location (a reference only), when the identity is an Organization.', 'magnero-seo' ) );
		$this->checkbox_row( 'shortcodes', __( 'Shortcodes and blocks', 'magnero-seo' ), $prefs->shortcodes, __( 'Let the shortcodes and the blocks below show the stored locations to visitors.', 'magnero-seo' ) );

		echo '<tr><th scope="row"><label for="magneroseo-local-map-provider">' . esc_html__( 'Map link', 'magnero-seo' ) . '</label></th><td><select id="magneroseo-local-map-provider" name="' . esc_attr( self::FIELD . '[map_provider]' ) . '">';

		foreach ( array(
			'none'          => __( 'No map link', 'magnero-seo' ),
			'openstreetmap' => __( 'OpenStreetMap', 'magnero-seo' ),
			'google'        => __( 'Google Maps', 'magnero-seo' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $prefs->map_provider, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select><p class="description">' . esc_html__( 'A plain link to the public website of the provider, opened in a new tab by the visitor. No map is embedded, no script is loaded, no key or account is used and nothing is sent from this site.', 'magnero-seo' ) . '</p></td></tr>';
		echo '</table><p>';
		submit_button( __( 'Save preferences', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-local-prefs-save' ) );
		echo '</p></form></div>';
	}

	/**
	 * Prints a checkbox row of the preferences form.
	 *
	 * @param string $key     The preference.
	 * @param string $label   The row label.
	 * @param bool   $checked Whether it is on.
	 * @param string $text    The text next to the box.
	 */
	private function checkbox_row( string $key, string $label, bool $checked, string $text ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD . '[' . $key . ']' ) . '" value="1"' . checked( $checked, true, false ) . ' /> ' . esc_html( $text ) . '</label></td></tr>';
	}

	/**
	 * What the shortcodes are and what they take.
	 */
	private function render_shortcodes(): void {
		echo '<div class="magneroseo-card" id="magneroseo-local-shortcodes" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Shortcodes and blocks', 'magnero-seo' ) . '"><h3>' . esc_html__( 'Shortcodes and blocks', 'magnero-seo' ) . '</h3><p>' . esc_html__( 'Put these in a page or post to show the stored locations to visitors. They print plain text and links only.', 'magnero-seo' ) . '</p><ul class="magneroseo-list">';
		echo '<li><code>[' . esc_html( LocalShortcodes::INFO ) . ' id="1" show="name,address,phone,url,hours,payments,map"]</code> ' . esc_html__( 'One location (the primary one without id), the parts you name.', 'magnero-seo' ) . '</li>';
		echo '<li><code>[' . esc_html( LocalShortcodes::HOURS ) . ' id="1"]</code> ' . esc_html__( 'The opening hours of one location.', 'magnero-seo' ) . '</li>';
		echo '<li><code>[' . esc_html( LocalShortcodes::LOCATIONS ) . ']</code> ' . esc_html__( 'Every location with its address, telephone number and page link.', 'magnero-seo' ) . '</li>';
		echo '</ul>';
		echo '<p>' . esc_html__( 'The same three parts are blocks of the block editor: Local business info, Local business hours and Local business locations. A block keeps only the choice of the location and of the parts; nothing of the business is copied into the post, so a change here shows on every page at once. Blocks and shortcodes follow the same preference above and the module switch.', 'magnero-seo' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The sentence that says why nothing can be saved: the stored value is newer or damaged.
	 */
	private function blocked_text(): string {
		return __( 'The stored local business data was written by a newer version of this plugin, or it is damaged. Nothing from it is printed or shown, and nothing can be saved here until that is resolved. The stored data was not changed.', 'magnero-seo' );
	}

	/**
	 * The label of a field for a refusal.
	 *
	 * @param string $path The path of the issue.
	 */
	private function field_label( string $path ): string {
		return match ( true ) {
			'name' === $path => __( 'Name', 'magnero-seo' ),
			'type' === $path => __( 'Business type', 'magnero-seo' ),
			'url' === $path => __( 'Website', 'magnero-seo' ),
			'phone' === $path => __( 'Telephone', 'magnero-seo' ),
			'street' === $path => __( 'Street address', 'magnero-seo' ),
			'locality' === $path => __( 'City or town', 'magnero-seo' ),
			'region' === $path => __( 'Region or state', 'magnero-seo' ),
			'postal_code' === $path => __( 'Postal code', 'magnero-seo' ),
			'country' === $path => __( 'Country code', 'magnero-seo' ),
			'latitude' === $path => __( 'Latitude', 'magnero-seo' ),
			'longitude' === $path => __( 'Longitude', 'magnero-seo' ),
			'logo_id' === $path => __( 'Logo image ID', 'magnero-seo' ),
			'price_range' === $path => __( 'Price range', 'magnero-seo' ),
			'currencies' === $path => __( 'Currencies accepted', 'magnero-seo' ),
			'payments' === $path => __( 'Payment methods', 'magnero-seo' ),
			'hours_exceptions' === $path => __( 'Exceptions and holidays', 'magnero-seo' ),
			str_starts_with( $path, 'hours_' ) => __( 'Opening hours', 'magnero-seo' ),
			'page_id' === $path => __( 'Page of this location', 'magnero-seo' ),
			'output' === $path => __( 'Structured data', 'magnero-seo' ),
			'map_provider' === $path => __( 'Map link', 'magnero-seo' ),
			'location_id' === $path => __( 'Location', 'magnero-seo' ),
			'revision' === $path => __( 'Version of the form', 'magnero-seo' ),
			default => __( 'Locations', 'magnero-seo' ),
		};
	}

	/**
	 * The words of a payment method.
	 *
	 * @param string $id A payment method id.
	 */
	private function payment_label( string $id ): string {
		return match ( $id ) {
			'cash' => __( 'Cash', 'magnero-seo' ),
			'credit_card' => __( 'Credit card', 'magnero-seo' ),
			'debit_card' => __( 'Debit card', 'magnero-seo' ),
			'bank_transfer' => __( 'Bank transfer', 'magnero-seo' ),
			'mobile' => __( 'Mobile payment', 'magnero-seo' ),
			'cheque' => __( 'Cheque', 'magnero-seo' ),
			default => $id,
		};
	}
}
