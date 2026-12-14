<?php
/**
 * The screens of the Magnero SEO admin area: ids, page slugs, state and sections.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use InvalidArgumentException;
use MagneroSEO\Admin\Setup\GoogleStep;
use MagneroSEO\Domain\Access\Permission;

/**
 * The one list of the screens of Settings → Magnero SEO, as plain data: no WordPress call, no output and no wording (the
 * labels are translated where they are printed). A screen is either ready (it has working controls or real facts of
 * this site) or planned (it is only announced: nothing on it is connected, saved or measured). A screen with a form
 * has fields of the one settings document; the others have none, so a request for one of them never changes data.
 *
 * Every screen is its own admin page (`magnero-seo-<id>`) and every page prints the same document, with the screen it was
 * asked for marked as current. Every screen also names the permission it belongs to (Permission) and says whether its
 * handlers follow the role policy through the gate. Only those screens may be opened by somebody who is not an administrator
 * (and only when the gate allows that person the permission): the menu, the page and the forms of a screen all ask the same
 * question, so a screen that is not followed is never offered to anybody but an administrator, whatever the policy says. The slug `magnero-seo` of the earlier Settings page is kept as an alias that only leads to
 * the new pages; it is not a screen.
 */
final class AdminNavigation {

	/**
	 * Page slug of the earlier Settings → Magnero SEO page, kept so that old links and the data check keep working.
	 */
	public const ALIAS_SLUG = 'magnero-seo';

	/**
	 * Prefix of the page slug of every screen.
	 */
	public const SLUG_PREFIX = 'magnero-seo-';

	/**
	 * The screen that opens first, and the one the top level menu entry leads to.
	 */
	public const DASHBOARD = 'dashboard';

	/**
	 * The screen of the data check, where the result of a data check is shown.
	 */
	public const TOOLS = 'tools';

	/**
	 * The general settings: their sections print the forms of other screens (technical, diagnostics, llms.txt), whose form targets send the person back here when the form says so.
	 */
	public const GENERAL = 'general';

	/**
	 * The hidden field of a form printed outside its own screen that names the place to return to. Its value is a section id of the general settings, or CONNECTIONS_RETURN, and nothing else.
	 */
	public const RETURN_FIELD = 'magneroseo_return';

	/**
	 * The field and the nonce action of the nonce that return_field() prints next to RETURN_FIELD: the return readers choose a redirect only for a request that carries it.
	 */
	public const RETURN_NONCE_FIELD  = '_magneroseo_return';
	public const RETURN_NONCE_ACTION = 'magneroseo_return';

	/**
	 * The one value of RETURN_FIELD that is not a section of the general settings: a form of another screen printed in the manual setup card of the Connections screen (the verification codes, the GA4
	 * measurement ID), whose form target then sends the person back to that card.
	 */
	public const CONNECTIONS_RETURN = 'connections';

	/**
	 * The other value of RETURN_FIELD that is not a section of the general settings: a form of another screen printed in the verification codes part of the Google step of the setup wizard (the same two
	 * forms as the manual setup card), whose form target then sends the person back to that part of the step.
	 */
	public const SETUP_RETURN = 'setup';

	/**
	 * A screen that has working controls or real facts of this site.
	 */
	public const READY = 'ready';

	/**
	 * A screen that is only announced.
	 */
	public const PLANNED = 'planned';

	/**
	 * The screens that read their own data when they are the page (the rules, the 404 log, the business locations, the shop settings, the roles, the setup
	 * guide, the content analysis, the links, the audit, the analytics, the connections, the MCP switches, the technical module, the news, video and podcast outputs, the public SEO output, the schema templates and the
	 * tools & data screen with its views): the script opens them by a full page load, because a page that was loaded for another screen has not read what they show, and the dirty-form guard of
	 * the settings form asks before that page load.
	 *
	 * The schema screen prints its template and entry panel only while it is the page, and the tools & data screen reads its view (`view`, `op`, `provider`, the paging of the bulk list) from the address
	 * of the request: a page that was loaded for another screen shows neither, so a link to either of them, and every link INSIDE them that names another view, another operation or another page of a
	 * list, is a request for the server. The script answers only the one link that asks for the very address that is open (it changes nothing then), leaves every other query and every fragment of
	 * these screens to the browser, and reloads the page itself when the history returns to such a screen that this page was not printed for. The general settings are one of them: they print the forms of the
	 * technical module, the diagnostics and the llms.txt guide, which read their own stored settings only while that screen is the page.
	 */
	private const RELOAD = array( 'general', 'redirects', '404', 'local', 'commerce', 'content', 'links', 'audit', 'analytics', 'connections', 'mcp', 'roles', 'setup', 'technical', 'special-sitemaps', 'presentation', 'schema', 'tools' );

	/**
	 * The screens that have a panel of their own (the content analysis, the links and images with the link checker, the site audit, the analytics, the connections, the MCP
	 * switches, the technical module, the news, video and podcast outputs and the public SEO output): each prints its content outside the settings form, from the data of its own services, and is printed only
	 * when it is the page. The link checker is a section of the links screen, not a screen of its own. The public SEO output is opened by administrators only (the settings permission, not followed by the gate).
	 */
	private const PANELS = array( 'content', 'links', 'audit', 'analytics', 'connections', 'mcp', 'technical', 'special-sitemaps', 'presentation' );

	/**
	 * The permission each screen belongs to: the one that decides who may open it. A screen that is not in GATED (the settings screens, the data check,
	 * the connections and the screens that are only planned) is opened by administrators only, whatever its permission says.
	 */
	private const PERMISSIONS = array(
		'dashboard'        => Permission::REPORTS,
		'setup'            => Permission::SETTINGS,
		'modules'          => Permission::SETTINGS,
		'general'          => Permission::SETTINGS,
		'titles'           => Permission::SETTINGS,
		'sitemaps'         => Permission::SETTINGS,
		'special-sitemaps' => Permission::SETTINGS,
		'schema'           => Permission::SETTINGS,
		'technical'        => Permission::SETTINGS,
		'presentation'     => Permission::SETTINGS,
		'redirects'        => Permission::REDIRECTS,
		'404'              => Permission::REDIRECTS,
		'local'            => Permission::LOCAL,
		'commerce'         => Permission::LOCAL,
		'roles'            => Permission::POLICY,
		'tools'            => Permission::SECURITY,
		'help'             => Permission::REPORTS,
		'analytics'        => Permission::REPORTS,
		'content'          => Permission::CONTENT,
		'links'            => Permission::CONTENT,
		'audit'            => Permission::REPORTS,
		'connections'      => Permission::CONNECTIONS,
		'mcp'              => Permission::SECRETS,
		'central'          => Permission::CONNECTIONS,
	);

	/**
	 * The screens whose page, forms and services ask the gate for their permission. Only these may be opened by somebody who is not an administrator,
	 * and only when the gate says so. Every other screen asks manage_options in its own handlers and is therefore shown to administrators only. A
	 * screen joins this list only when everything it does (the page, every form it posts, every service behind it) follows the gate. The content
	 * analysis, the links and the audit follow it (their panels, forms and the one door of their services, Actions, ask the same gate: the results need the
	 * reports permission or the content one, a change to one post needs the content one AND the person's own right to edit that post, and everything
	 * that changes the state of the whole site needs the security permission, which only an administrator holds). The analytics report follows it (its
	 * service asks the reports closure); the connections screen does not: it holds credentials and asks manage_options in every handler, and neither does the MCP screen, which asks the secrets permission that no role holds but an administrator.
	 * The technical screen (its verification codes need an administrator on top of the settings permission) and the screen of the news, video and podcast outputs hold site wide settings that only an
	 * administrator holds today, so they are opened by administrators only; the link checker is a section of the links screen, which follows the gate, and every operation of it asks the gate again. The Tools & data
	 * screen (the data check and the controls of the portability family: import, the settings file, CSV, the bulk editor, the field revisions and the journal of their operations) is opened by administrators only
	 * too: it holds the data check, which asks manage_options, and it is not followed by the gate. The facade behind the portability controls still asks the right of the person for every operation and every object, and
	 * a person who is not an administrator can use the same facade only through the MCP tools of that family (when the server is on), never through this screen.
	 */
	private const GATED = array( 'dashboard', 'setup', 'redirects', '404', 'local', 'commerce', 'content', 'links', 'audit', 'analytics', 'roles', 'help' );

	/**
	 * The screens in menu order: the ready ones first, then the planned ones, each in the order of the information
	 * architecture of the design. `form` tells whether the screen holds fields of the settings form.
	 */
	private const SCREENS = array(
		'dashboard'        => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'setup'            => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'modules'          => array(
			'status'   => self::READY,
			'form'     => true,
			'sections' => array(),
		),
		// The general settings stand outside the settings form: each section has its own Save (the Privacy & system one posts the settings form), so the bar of the settings form is not shown there.
		'general'          => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array( 'links', 'breadcrumbs', 'webmaster', 'robots', 'llms', 'data' ),
		),
		'titles'           => array(
			'status'   => self::READY,
			'form'     => true,
			'sections' => array( 'global', 'home', 'types', 'social' ),
		),
		'sitemaps'         => array(
			'status'   => self::READY,
			'form'     => true,
			'sections' => array( 'settings', 'types' ),
		),
		'special-sitemaps' => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'schema'           => array(
			'status'   => self::READY,
			'form'     => true,
			'sections' => array(),
		),
		'technical'        => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'presentation'     => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'redirects'        => array(
			'status'   => self::READY,
			'form'     => true,
			'sections' => array( 'rules', 'status', 'hosts' ),
		),
		'404'              => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array( 'log', 'settings' ),
		),
		'local'            => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'commerce'         => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'content'          => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'links'            => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'audit'            => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'analytics'        => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'connections'      => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'roles'            => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'tools'            => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'help'             => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'mcp'              => array(
			'status'   => self::READY,
			'form'     => false,
			'sections' => array(),
		),
		'central'          => array(
			'status'   => self::PLANNED,
			'form'     => false,
			'sections' => array(),
		),
	);

	/**
	 * The ids of all screens, in menu order.
	 *
	 * @return string[]
	 */
	public function ids(): array {
		return array_map( 'strval', array_keys( self::SCREENS ) );
	}

	/**
	 * Whether the screen reads its data when it is the page, so that the script must not open it without a page load.
	 *
	 * @param string $id Screen id.
	 */
	public function reloads( string $id ): bool {
		return in_array( $id, self::RELOAD, true );
	}

	/**
	 * The ids of the ready screens that have a panel of their own, in menu order.
	 *
	 * @return string[]
	 */
	public function panel_ids(): array {
		return array_values( array_filter( $this->ids(), fn ( string $id ): bool => in_array( $id, self::PANELS, true ) && $this->is_ready( $id ) ) );
	}

	/**
	 * The permission a screen belongs to; an empty text for an id that is no screen.
	 *
	 * @param string $id Screen id.
	 */
	public function permission( string $id ): string {
		return self::PERMISSIONS[ $id ] ?? '';
	}

	/**
	 * Whether everything the screen does asks the gate for its permission, so that somebody who is not an administrator may open it when the gate
	 * allows that person the permission. False for an id that is no screen.
	 *
	 * @param string $id Screen id.
	 */
	public function follows_gate( string $id ): bool {
		return in_array( $id, self::GATED, true );
	}

	/**
	 * The ids of the screens that follow the gate, in menu order.
	 *
	 * @return string[]
	 */
	public function gated_ids(): array {
		return array_values( array_filter( $this->ids(), fn ( string $id ): bool => $this->follows_gate( $id ) ) );
	}

	/**
	 * The ids of the ready screens, in menu order.
	 *
	 * @return string[]
	 */
	public function ready_ids(): array {
		return $this->with_status( self::READY );
	}

	/**
	 * The ids of the planned screens, in menu order.
	 *
	 * @return string[]
	 */
	public function planned_ids(): array {
		return $this->with_status( self::PLANNED );
	}

	/**
	 * The ids of the screens that hold fields of the settings form, in menu order.
	 *
	 * @return string[]
	 */
	public function form_ids(): array {
		return array_values( array_filter( $this->ids(), fn ( string $id ): bool => self::SCREENS[ $id ]['form'] ) );
	}

	/**
	 * Whether the id names a screen.
	 *
	 * @param string $id Screen id.
	 */
	public function has( string $id ): bool {
		return isset( self::SCREENS[ $id ] );
	}

	/**
	 * Whether the screen is ready.
	 *
	 * @param string $id Screen id.
	 */
	public function is_ready( string $id ): bool {
		return $this->has( $id ) && self::READY === self::SCREENS[ $id ]['status'];
	}

	/**
	 * Whether the screen is only announced.
	 *
	 * @param string $id Screen id.
	 */
	public function is_planned( string $id ): bool {
		return $this->has( $id ) && self::PLANNED === self::SCREENS[ $id ]['status'];
	}

	/**
	 * Whether the screen holds fields of the settings form.
	 *
	 * @param string $id Screen id.
	 */
	public function has_form( string $id ): bool {
		return $this->has( $id ) && self::SCREENS[ $id ]['form'];
	}

	/**
	 * The ids of the sections of a screen, in order; none when the screen is not divided.
	 *
	 * @param string $id Screen id.
	 * @return string[]
	 */
	public function sections( string $id ): array {
		return $this->has( $id ) ? self::SCREENS[ $id ]['sections'] : array();
	}

	/**
	 * The admin page slug of a screen.
	 *
	 * @param string $id Screen id.
	 * @throws InvalidArgumentException When the id names no screen.
	 */
	public function slug( string $id ): string {
		if ( ! $this->has( $id ) ) {
			throw new InvalidArgumentException( 'Unknown Magnero SEO screen.' );
		}

		return self::SLUG_PREFIX . $id;
	}

	/**
	 * The screen of an admin page slug, or null when the slug is no screen (the earlier page slug included).
	 *
	 * @param string $slug Admin page slug.
	 */
	public function screen_for_slug( string $slug ): ?string {
		if ( ! str_starts_with( $slug, self::SLUG_PREFIX ) ) {
			return null;
		}

		$id = substr( $slug, strlen( self::SLUG_PREFIX ) );

		return $this->has( $id ) ? $id : null;
	}

	/**
	 * The page slugs of all screens, in menu order.
	 *
	 * @return string[]
	 */
	public function slugs(): array {
		return array_map( fn ( string $id ): string => self::SLUG_PREFIX . $id, $this->ids() );
	}

	/**
	 * The element id of the area of a screen, for example magneroseo-screen-titles.
	 *
	 * @param string $id Screen id.
	 */
	public function screen_dom_id( string $id ): string {
		return 'magneroseo-screen-' . $id;
	}

	/**
	 * The element id of a section of a screen, for example magneroseo-section-titles-global.
	 *
	 * @param string $id      Screen id.
	 * @param string $section Section id.
	 */
	public function section_dom_id( string $id, string $section ): string {
		return 'magneroseo-section-' . $id . '-' . $section;
	}

	/**
	 * The hidden field that a form printed in a section of the general settings (or in the manual setup card of the Connections screen) carries, so that its form target sends the person back there. An empty
	 * text for any other value.
	 *
	 * @param string $section Section id of the general settings, CONNECTIONS_RETURN or SETUP_RETURN.
	 */
	public static function return_field( string $section ): string {
		return self::CONNECTIONS_RETURN === $section || self::SETUP_RETURN === $section || in_array( $section, self::SCREENS[ self::GENERAL ]['sections'], true ) ? '<input type="hidden" name="' . esc_attr( self::RETURN_FIELD ) . '" value="' . esc_attr( $section ) . '" /><input type="hidden" name="' . esc_attr( self::RETURN_NONCE_FIELD ) . '" value="' . esc_attr( wp_create_nonce( self::RETURN_NONCE_ACTION ) ) . '" />' : '';
	}

	/**
	 * The address a form target sends the person back to when the posted form came from the manual setup card of the Connections screen (the address of that screen, ending with the id of the card), null for
	 * any other form. Only the one fixed word is accepted, and the address is built here: nothing of the request becomes part of it. It is read by a form target after its nonce and its permission were
	 * checked; it chooses where to go, never what is changed.
	 */
	public static function connections_return(): ?string {
		if ( ! isset( $_POST[ self::RETURN_NONCE_FIELD ] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::RETURN_NONCE_FIELD ] ) ), self::RETURN_NONCE_ACTION ) ) {
			return null;
		}

		$place = isset( $_POST[ self::RETURN_FIELD ] ) && is_string( $_POST[ self::RETURN_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::RETURN_FIELD ] ) ) : '';

		return self::CONNECTIONS_RETURN === $place ? add_query_arg( 'page', self::SLUG_PREFIX . 'connections', admin_url( 'admin.php' ) ) . '#' . ManualSetupCard::ID : null;
	}

	/**
	 * The address a form target sends the person back to when the posted form came from the verification codes part of the Google step of the setup wizard (that step with the part open, ending with the id of
	 * the part), null for any other form. Only the one fixed word is accepted, and the address is built here: nothing of the request becomes part of it. It is read by a form target after its nonce and its
	 * permission were checked; it chooses where to go, never what is changed.
	 */
	public static function setup_return(): ?string {
		if ( ! isset( $_POST[ self::RETURN_NONCE_FIELD ] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::RETURN_NONCE_FIELD ] ) ), self::RETURN_NONCE_ACTION ) ) {
			return null;
		}

		$place = isset( $_POST[ self::RETURN_FIELD ] ) && is_string( $_POST[ self::RETURN_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::RETURN_FIELD ] ) ) : '';

		return self::SETUP_RETURN === $place ? GoogleStep::codes_url() : null;
	}

	/**
	 * The address a form target sends the person back to when the posted form came from a section of the general settings (the address of that screen, ending with the id of the section), null for any other
	 * form. Only an exact section id of that screen is accepted. It is read by a form target after its nonce and its permission were checked; it chooses where to go, never what is changed.
	 */
	public static function general_return(): ?string {
		if ( ! isset( $_POST[ self::RETURN_NONCE_FIELD ] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::RETURN_NONCE_FIELD ] ) ), self::RETURN_NONCE_ACTION ) ) {
			return null;
		}

		$section = isset( $_POST[ self::RETURN_FIELD ] ) && is_string( $_POST[ self::RETURN_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::RETURN_FIELD ] ) ) : '';

		return in_array( $section, self::SCREENS[ self::GENERAL ]['sections'], true ) ? self::general_url( $section ) : null;
	}

	/**
	 * The address of a section of the general settings: the address of that screen, ending with the id of the section (a form of a section that posts to the page itself posts here).
	 *
	 * @param string $section Section id of the general settings.
	 */
	public static function general_url( string $section ): string {
		return add_query_arg( 'page', self::SLUG_PREFIX . self::GENERAL, admin_url( 'admin.php' ) ) . '#magneroseo-section-' . self::GENERAL . '-' . $section;
	}

	/**
	 * The ids of the screens that have a state.
	 *
	 * @param string $status READY or PLANNED.
	 * @return string[]
	 */
	private function with_status( string $status ): array {
		return array_values( array_filter( $this->ids(), static fn ( string $id ): bool => self::SCREENS[ $id ]['status'] === $status ) );
	}
}
