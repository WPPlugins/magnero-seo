<?php
/**
 * The screen of the public SEO projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Presentation\BindingRules;
use MagneroSEO\Domain\Presentation\Fields;
use MagneroSEO\Infrastructure\WordPress\Presentation\Management;
use MagneroSEO\Infrastructure\WordPress\Presentation\Result;

/**
 * The content of the screen "Public SEO output" (it prints content only; the settings page calls render() for the screen, see the binding in the report of the projection). One form with the four switches of
 * the projection, and a read-only developer panel that says what the projection is and how to use it.
 *
 * Showing the screen reads the stored settings and the state of the site and nothing else (no write, no request to any address, no render of any page). A change is a POST to one admin-post action, with its own
 * nonce, the permission of the settings (administrators; the same closure the service was given) and the revision the form was built from: the service refuses a change over another revision, reads the whole
 * form before it writes anything and answers with a word, from which this class makes a notice. Everything is off until the owner says otherwise, a feature switch only counts while the module is on, and no
 * switch here turns the metadata, social or schema module on: the screen says which of them are on and that the projection only describes those.
 *
 * The developer panel is text: the address of the public route and of the preview route of this site, one example request for each with what it needs, the nine keys of the answer, what is sent for caching, the nine
 * fields and the blocks and attributes they can be bound to, an example of the binding a block holds, the kinds of page that are described and those that are not, and the limits. It holds no secret, no stored value of
 * any page and no address of another site; the example address is a placeholder. It does not claim support for any builder, any language plugin or multisite, and it says that a real page's robots tag carries more than the
 * projection's.
 *
 * Layout (the original design). Three tabs of one group (cards in the flow of the page without the script): the switches (the one form, in the rows of the original form), the status (what the projection is on this
 * site, as badges, from the state that was just read) and how to use it. The reference of how to use it is the detail drawers of the original design (Ui::layer_open(), read-only text and code: the public route, the
 * preview route, the block bindings, the pages and the limits), opened from a strip in that tab; "what it does not do" stays on the page. The code examples are Ui::code() blocks (named, focusable, escaped by Ui). The one
 * form, its nonce, its names and the service call are the ones it always had; the notice of a change is printed above the tabs. Showing the screen writes nothing, schedules nothing and keeps no transient.
 */
final class PresentationPanel {

	/**
	 * The admin-post action of the change and the prefix of the nonce.
	 */
	public const ACTION = 'magneroseo_presentation';

	/**
	 * The name of the posted array that holds the switches.
	 */
	public const FIELD = 'magneroseo_presentation_input';

	/**
	 * The query word of the notice after a change.
	 */
	private const NOTICE = 'magneroseo_presentation_notice';

	/**
	 * Whether the current user may use the screen.
	 *
	 * @var Closure
	 */
	private Closure $can;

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
	 * The address of the screen.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'presentation', admin_url( 'admin.php' ) );
	}

	/**
	 * The sentence for the answer of a call.
	 *
	 * @param string $code A code of Result.
	 */
	public static function message( string $code ): string {
		return match ( $code ) {
			Result::OK => __( 'The settings were saved.', 'magnero-seo' ),
			Result::UNCHANGED => __( 'Nothing changed: the form holds what is stored.', 'magnero-seo' ),
			Result::FORBIDDEN => __( 'You are not allowed to do that.', 'magnero-seo' ),
			Result::INVALID => __( 'The form was refused. Nothing was changed.', 'magnero-seo' ),
			Result::STALE => __( 'The settings changed after this page was opened, so nothing was changed. Reload the page and try again.', 'magnero-seo' ),
			Result::BLOCKED => __( 'The stored settings were written by a newer version of this plugin, or they are damaged. Nothing is used from them, and they were not changed.', 'magnero-seo' ),
			default => __( 'The settings could not be saved.', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the screen.
	 */
	public function render(): void {
		if ( ! ( $this->can )() ) {
			Ui::state( 'locked', __( 'You are not allowed to manage these settings', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ) );

			return;
		}

		$snapshot = $this->management->snapshot();
		$status   = $this->management->status();

		if ( null === $snapshot || null === $status ) {
			Ui::state( 'locked', __( 'You are not allowed to manage these settings', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ) );

			return;
		}

		$this->print_notice();

		echo '<div class="magneroseo-card"><p>' . esc_html__( 'This gives the head of a page of this site (title, description, canonical address, robots, Open Graph and Twitter values and structured data) as data, for a headless front end or a developer, and lets a block show a value of it. It reads the very same decisions the real head uses, only for a page that a visitor may see, and it never fetches an address, renders a page or writes anything. Everything here is off until you switch it on.', 'magnero-seo' ) . '</p></div>';

		// The three tabs of one group: the switches (the one form), the status and the reference of how to use it (read-only, with its detail drawers).
		echo '<div class="magneroseo-presentation-tabs" data-magneroseo-tabset data-magneroseo-label="' . esc_attr__( 'Public SEO output', 'magnero-seo' ) . '">';

		if ( null === $snapshot['settings'] ) {
			echo '<div class="magneroseo-card" id="magneroseo-presentation-switches" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Switches', 'magnero-seo' ) . '">';
			Ui::state( 'error', __( 'The settings cannot be used', 'magnero-seo' ), self::message( Result::BLOCKED ), '', '', true );
			echo '</div>';
		} else {
			$this->form( (array) $snapshot['settings'], (string) $snapshot['revision'] );
		}

		$this->print_status( $status );
		$this->print_usage( $status );

		echo '</div>';
	}

	/**
	 * Handles the posted form.
	 */
	public function handle(): void {
		// The permission and the nonce first; nothing of the form is read before both passed.
		if ( ! ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes settings.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION, '_wpnonce_presentation' );

		$input    = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_textarea_field' ) : array();
		$revision = isset( $_POST['magneroseo_revision'] ) && is_string( $_POST['magneroseo_revision'] ) ? sanitize_text_field( wp_unslash( $_POST['magneroseo_revision'] ) ) : '';

		$patch = array();

		foreach ( array( 'enabled', 'rest', 'preview', 'blocks' ) as $switch ) {
			$patch[ $switch ] = self::flag( $input[ $switch ] ?? null );
		}

		$result = $this->management->update( $patch, $revision, false );

		wp_safe_redirect( add_query_arg( self::NOTICE, $result->code, $this->screen_url() ) );
		exit;
	}

	/**
	 * A checkbox: "1" is on, "0" or nothing is off, anything else is passed on as it is (and refused).
	 *
	 * @param mixed $value The posted value.
	 */
	private static function flag( mixed $value ): mixed {
		return '1' === $value ? true : ( null === $value || '0' === $value ? false : $value );
	}

	/**
	 * Prints the notice of the last change, once: a word of the address, matched against the fixed list.
	 */
	private function print_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: a word that is matched against a fixed list below and changes nothing.
		$code = isset( $_GET[ self::NOTICE ] ) && is_string( $_GET[ self::NOTICE ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE ] ) ) : '';

		if ( ! in_array( $code, array( Result::OK, Result::UNCHANGED, Result::FORBIDDEN, Result::INVALID, Result::STALE, Result::BLOCKED, Result::FAILED ), true ) ) {
			return;
		}

		$tone = in_array( $code, array( Result::OK, Result::UNCHANGED ), true ) ? 'success' : 'error';

		echo '<div class="notice notice-' . esc_attr( $tone ) . ' inline" role="status"><p>' . esc_html( self::message( $code ) ) . '</p></div>';
	}

	/**
	 * The form of the four switches: the first tab.
	 *
	 * @param array<string, mixed> $settings The switches as they are stored.
	 * @param string               $revision The revision the form is built from.
	 */
	private function form( array $settings, string $revision ): void {
		echo '<div class="magneroseo-card" id="magneroseo-presentation-switches" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Switches', 'magnero-seo' ) . '"><h3>' . esc_html__( 'Switches', 'magnero-seo' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="magneroseo_revision" value="' . esc_attr( $revision ) . '" />';

		wp_nonce_field( self::ACTION, '_wpnonce_presentation' );

		echo '<table class="form-table" role="presentation"><tbody>';

		$this->row_check( 'enabled', __( 'Switch the public SEO output on', 'magnero-seo' ), true === ( $settings['enabled'] ?? false ), __( 'Off by default. While it is off nothing below is registered: no route, no block source and no editor script. The three switches below only count while this one is on.', 'magnero-seo' ) );
		$this->row_check( 'rest', __( 'Public route: the head of an address', 'magnero-seo' ), true === ( $settings['rest'] ?? false ), __( 'Anybody can ask it for an address of this site and gets the head of that page, but only for a page that a visitor may see. A draft, private or password protected post, an address of another site and a closed site all give the same "not found". Nothing is requested from the address.', 'magnero-seo' ) );
		$this->row_check( 'preview', __( 'Preview route: the head of one object, for people who may edit it', 'magnero-seo' ), true === ( $settings['preview'] ?? false ), __( 'A separate route for signed in people. It needs the right to edit that very post or term and the content permission, and it describes a post that is not public as what it is, never as if it were published. Its answers are never cached.', 'magnero-seo' ) );
		$this->row_check( 'blocks', __( 'Block bindings: let a block show a value of the head', 'magnero-seo' ), true === ( $settings['blocks'] ?? false ), __( 'Registers the source "magnero-seo/seo" and a field selector in the block editor. A bound block shows the title, description, canonical address or a social text or image of its page, escaped, and shows nothing for a page that is not public. It never writes an SEO field.', 'magnero-seo' ) );

		echo '</tbody></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Save', 'magnero-seo' ) . '</button></p></form></div>';
	}

	/**
	 * One row with a switch.
	 *
	 * @param string $field   The field.
	 * @param string $label   The label.
	 * @param bool   $checked Whether it is on.
	 * @param string $help    The help text.
	 */
	private function row_check( string $field, string $label, bool $checked, string $help ): void {
		$id   = 'magneroseo-presentation-' . $field;
		$name = self::FIELD . '[' . $field . ']';

		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" />';
		echo '<label class="magneroseo-toggle-label" for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . ( $checked ? ' checked="checked"' : '' ) . ' /> <span class="magneroseo-switch-on">' . esc_html__( 'On', 'magnero-seo' ) . '</span><span class="magneroseo-switch-off">' . esc_html__( 'Off', 'magnero-seo' ) . '</span></label>';
		echo '<p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * What the projection is on this site, in words: the second tab.
	 *
	 * @param array<string, mixed> $status What the service says about the projection.
	 */
	private function print_status( array $status ): void {
		$effective = (array) $status['effective'];
		$site      = (array) $status['site'];

		echo '<div class="magneroseo-card" id="magneroseo-presentation-status" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Status', 'magnero-seo' ) . '"><h3>' . esc_html__( 'Status', 'magnero-seo' ) . '</h3>';

		Ui::table_open( __( 'State of the public SEO output', 'magnero-seo' ), '', 'widefat striped magneroseo-table' );
		echo '<tbody>';

		$this->row_state( __( 'Public route', 'magnero-seo' ), true === ( $effective['rest'] ?? false ) );
		$this->row_state( __( 'Preview route', 'magnero-seo' ), true === ( $effective['preview'] ?? false ) );
		$this->row_state( __( 'Block bindings source', 'magnero-seo' ), true === ( $effective['blocks'] ?? false ) );
		$this->row_state( __( 'Metadata module of the site (title, description, canonical address, robots)', 'magnero-seo' ), true === ( $site['metadata_module'] ?? false ) );
		$this->row_state( __( 'Social module of the site (Open Graph and Twitter)', 'magnero-seo' ), true === ( $site['social_module'] ?? false ) );
		$this->row_state( __( 'Schema module of the site (structured data)', 'magnero-seo' ), true === ( $site['schema_module'] ?? false ) );
		$this->row_state( __( 'The site asks search engines to index it', 'magnero-seo' ), true === ( $site['indexable'] ?? false ) );
		$this->row_state( __( 'No other SEO plugin owns the head', 'magnero-seo' ), false === ( $site['other_provider'] ?? true ) );

		echo '</tbody>';
		Ui::table_close();

		echo '<p class="description">' . esc_html__( 'The projection only describes the parts whose module is on: a part that is off is null in the answer. Nothing here switches those modules on or off. A closed site gives nothing to the public route, and while another SEO plugin owns the head the answer says so and does not present this plugin as the output provider.', 'magnero-seo' ) . '</p></div>';
	}

	/**
	 * One row of the status table: the state as a badge, with its words.
	 *
	 * @param string $label The label.
	 * @param bool   $on    Whether it is on.
	 */
	private function row_state( string $label, bool $on ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><span class="magneroseo-badge ' . ( $on ? 'is-success' : 'is-neutral' ) . '">' . esc_html( $on ? __( 'Yes', 'magnero-seo' ) : __( 'No', 'magnero-seo' ) ) . '</span></td></tr>';
	}

	/**
	 * The third tab: the reference of how to ask for the head of a page and how to bind a block, as text. The detail of each part is a drawer (a card on the page without the script) that a link of the strip opens.
	 *
	 * @param array<string, mixed> $status What the service says about the projection.
	 */
	private function print_usage( array $status ): void {
		$routes  = (array) $status['routes'];
		$catalog = (array) $status['catalog'];
		$limits  = (array) ( $catalog['limits'] ?? array() );
		$public  = (string) ( $routes['public'] ?? '' );
		$preview = (string) ( $routes['preview'] ?? '' );

		echo '<div class="magneroseo-card" id="magneroseo-presentation-usage" data-magneroseo-tabpanel data-label="' . esc_attr__( 'How to use it', 'magnero-seo' ) . '"><h3>' . esc_html__( 'How to use it', 'magnero-seo' );
		Ui::tip( __( 'A reference for developers. It is text and examples only: nothing here fetches an address, and the example address is a placeholder.', 'magnero-seo' ), __( 'How to use it', 'magnero-seo' ), 'magneroseo-presentation-usage-about' );
		echo '</h3>';

		echo '<p class="magneroseo-actions">';
		Ui::layer_link( 'magneroseo-presentation-public', __( 'The public route', 'magnero-seo' ) );
		// The drawers are named "-route-…": "magneroseo-presentation-preview" is already the id of the preview switch of the form.
		Ui::layer_link( 'magneroseo-presentation-route-preview', __( 'The preview route', 'magnero-seo' ) );
		Ui::layer_link( 'magneroseo-presentation-bindings', __( 'Block bindings', 'magnero-seo' ) );
		Ui::layer_link( 'magneroseo-presentation-scope', __( 'Pages and limits', 'magnero-seo' ) );
		echo '</p>';

		echo '<h4>' . esc_html__( 'What it does not do', 'magnero-seo' ) . '</h4>';
		$this->print_list( self::refused() );

		// The public route.
		Ui::layer_open( 'magneroseo-presentation-public', __( 'The public route', 'magnero-seo' ), 'drawer' );
		echo '<p>' . esc_html__( 'A GET request with the address of a page of this site. No sign-in is needed, and signing in changes nothing. The address is only read: this site never requests it.', 'magnero-seo' ) . '</p>';
		Ui::code( 'GET ' . $public . '?url=' . rawurlencode( home_url( '/example-page/' ) ), __( 'Example request of the public route', 'magnero-seo' ) );
		echo '<p>' . esc_html__( 'The answer has exactly nine keys: html (the head tags, escaped, in the order of the head), title, description, canonical, robots, social, schema, scope and revision. A part whose module is off is null. The scope says which page was described and, for each part, whether it is on, off, empty or unavailable. The revision changes when and only when a value of the answer changes.', 'magnero-seo' ) . '</p>';
		echo '<p>' . esc_html__( 'Statuses: 200 with the answer; 400 for an address that is not a valid address of this site; 404 for everything else that has no answer (a draft, private or protected post, another site, a closed site, an unknown address, an address that is not exactly the address of a page: all the same answer); 503 when another SEO plugin owns the head or the answer is over a limit or cannot be made. A 200 answer may be cached for a minute; every refusal is no-store.', 'magnero-seo' ) . '</p>';
		$this->close_layer();

		// The preview route and the status route.
		Ui::layer_open( 'magneroseo-presentation-route-preview', __( 'The preview route', 'magnero-seo' ), 'drawer' );
		echo '<p>' . esc_html__( 'A separate GET route for a signed in person (the login cookie with its REST nonce, or an application password). Name exactly one post or one term. It needs the right to edit that object and the content permission. Its answers are no-store and its refusals name the exact reason.', 'magnero-seo' ) . '</p>';
		Ui::code( 'GET ' . $preview . '?post_id=123' . "\n" . 'GET ' . $preview . '?term_id=45&taxonomy=category', __( 'Example requests of the preview route', 'magnero-seo' ) );
		echo '<p>' . esc_html__( 'A third route gives this very status (the switches, the modules of the site, the routes, the fields and the limits) to a signed in person who may read the reports. It says nothing about any page.', 'magnero-seo' ) . '</p>';
		Ui::code( 'GET ' . (string) ( $routes['status'] ?? '' ), __( 'Example request of the status route', 'magnero-seo' ) );
		$this->close_layer();

		// The block bindings and the fields.
		Ui::layer_open( 'magneroseo-presentation-bindings', __( 'Block bindings', 'magnero-seo' ), 'drawer' );
		echo '<p>' . esc_html__( 'Select a block in the editor and choose a field in its "Magnero SEO field" panel, or write the binding yourself. The value comes from the post the block is in (its own context, never the global post), is checked again when the page is shown, and is empty for a page that is not public. A field with no value for a public page leaves the block as you wrote it.', 'magnero-seo' ) . '</p>';
		Ui::code( '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"' . BindingRules::SOURCE . '","args":{"field":"description"}}}}} -->', __( 'Example of the binding a block holds', 'magnero-seo' ) );
		$this->print_fields();
		$this->close_layer();

		// The pages that are and are not described, and the limits.
		Ui::layer_open( 'magneroseo-presentation-scope', __( 'Pages and limits', 'magnero-seo' ), 'drawer' );
		echo '<h4>' . esc_html__( 'Pages that are described', 'magnero-seo' ) . '</h4>';
		$this->print_list( self::supported() );

		echo '<h4>' . esc_html__( 'Pages that are not described', 'magnero-seo' ) . '</h4>';
		$this->print_list( self::unsupported() );

		echo '<h4>' . esc_html__( 'Limits', 'magnero-seo' ) . '</h4>';
		$this->print_limits( $limits );
		$this->close_layer();

		echo '</div>';
	}

	/**
	 * Closes a drawer of the reference with its one button.
	 */
	private function close_layer(): void {
		Ui::layer_foot( 'drawer' );

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );
	}

	/**
	 * The kinds of page that the projection describes.
	 *
	 * @return list<string>
	 */
	private static function supported(): array {
		return array(
			__( 'Posts, pages and custom post types that are published and public, and the pages of a post that is split into pages.', 'magnero-seo' ),
			__( 'The front page and the page that shows the posts.', 'magnero-seo' ),
			__( 'The posts index of a site that shows its latest posts, and its pages.', 'magnero-seo' ),
			__( 'Term archives of public taxonomies, and their pages.', 'magnero-seo' ),
			__( 'Archives of public post types that have one, and their pages.', 'magnero-seo' ),
			__( 'Author archives, and their pages.', 'magnero-seo' ),
			__( 'Date archives: the first page, when a published post is there.', 'magnero-seo' ),
		);
	}

	/**
	 * The kinds of page that the projection does not describe.
	 *
	 * @return list<string>
	 */
	private static function unsupported(): array {
		return array(
			__( 'Search results, feeds, embeds and attachment pages.', 'magnero-seo' ),
			__( 'Pages of comments and several terms at once.', 'magnero-seo' ),
			__( 'The later pages of a date archive.', 'magnero-seo' ),
			__( 'Admin, login, REST and other internal paths, and preview addresses.', 'magnero-seo' ),
			__( 'Anything on another site.', 'magnero-seo' ),
		);
	}

	/**
	 * What the projection does not do.
	 *
	 * @return list<string>
	 */
	private static function refused(): array {
		return array(
			__( 'It does not fetch any address, render any page or run the head of a page.', 'magnero-seo' ),
			__( 'It does not write anything, and it does not schedule anything or keep a cache.', 'magnero-seo' ),
			__( 'It does not give a draft, private, scheduled, trashed or password protected post to the public route, to anybody.', 'magnero-seo' ),
			__( 'It does not claim to support every page builder, WPML, Polylang or multisite.', 'magnero-seo' ),
			__( 'The robots tag of a real page also carries directives of WordPress and of other code (for example max-image-preview), which no projection can know.', 'magnero-seo' ),
		);
	}

	/**
	 * The table of the nine fields and what each can be bound to.
	 */
	private function print_fields(): void {
		echo '<h4>' . esc_html__( 'Fields', 'magnero-seo' ) . '</h4>';
		Ui::table_open( __( 'Fields that a block can be bound to', 'magnero-seo' ), '', 'widefat striped magneroseo-table' );
		echo '<thead><tr><th>' . esc_html__( 'Field', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Kind', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Can be bound to', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( Fields::KINDS as $field => $kind ) {
			$targets = array();

			foreach ( BindingRules::BLOCKS as $block => $attributes ) {
				foreach ( $attributes as $attribute => $attribute_kind ) {
					if ( $attribute_kind === $kind ) {
						$targets[] = $block . ' ' . $attribute;
					}
				}
			}

			echo '<tr><td><code>' . esc_html( $field ) . '</code></td><td>' . esc_html( Fields::URL === $kind ? __( 'address', 'magnero-seo' ) : __( 'text', 'magnero-seo' ) ) . '</td><td>' . esc_html( implode( ', ', $targets ) ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
	}

	/**
	 * A list of fixed sentences (a text of this class, never of a stored page).
	 *
	 * @param array<array-key, mixed> $items The sentences.
	 */
	private function print_list( array $items ): void {
		echo '<ul class="magneroseo-list">';

		foreach ( $items as $item ) {
			if ( is_string( $item ) ) {
				echo '<li>' . esc_html( $item ) . '</li>';
			}
		}

		echo '</ul>';
	}

	/**
	 * The table of the limits.
	 *
	 * @param array<array-key, mixed> $limits The limits by name.
	 */
	private function print_limits( array $limits ): void {
		Ui::table_open( __( 'Limits of the public SEO output', 'magnero-seo' ), '', 'widefat striped magneroseo-table' );
		echo '<tbody>';

		foreach ( $limits as $name => $value ) {
			if ( is_int( $value ) ) {
				echo '<tr><th scope="row"><code>' . esc_html( (string) $name ) . '</code></th><td>' . esc_html( (string) $value ) . '</td></tr>';
			}
		}

		echo '</tbody>';
		Ui::table_close();
	}
}
