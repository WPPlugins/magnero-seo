<?php
/**
 * The MCP screen: the switches, the status of the connection, the tool catalog and an example client configuration.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\MCP\AuditLog;
use MagneroSEO\Domain\MCP\Catalog;
use MagneroSEO\Domain\MCP\Prefs;
use MagneroSEO\Domain\MCP\Tool;
use MagneroSEO\Infrastructure\WordPress\Localization\McpHelp;
use MagneroSEO\Infrastructure\WordPress\MCP\AuditStore;
use MagneroSEO\Infrastructure\WordPress\MCP\Channel;
use MagneroSEO\Infrastructure\WordPress\MCP\ClientConfig;
use MagneroSEO\Infrastructure\WordPress\MCP\Dependency;
use MagneroSEO\Infrastructure\WordPress\MCP\Handlers;
use MagneroSEO\Infrastructure\WordPress\MCP\PrefsStore;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use Throwable;

/**
 * The MCP screen. It shows, in this order: what the connection is made of (the adapter plugin, the secure channel, the application passwords, the
 * address of the endpoint), the two switches, the catalog of the tools that this build really offers, what is not built or not offered on purpose,
 * an example client configuration with placeholders and the short log of the changes made through MCP.
 *
 * - Only an administrator (the closure the bootstrap hands in) sees it or changes the switches. A change is a POST to admin-post.php (action "magneroseo_mcp"):
 *   the permission, POST only (a GET with a nonce is refused), the nonce, then only the two flags and the revision the form was printed from, read
 *   strictly as text. A save against another revision is refused as stale and the saved choice is shown; a newer or damaged stored value is never
 *   replaced. Opening the screen writes nothing and sends no request.
 * - Both switches are off until an administrator turns them on. The server answers only while the first one is on; changes need the second one too.
 * - No secret is on this page: not a password, not a token, not an encoded credential. The example configuration holds placeholders only, and the
 *   page says where the real one is made (the application passwords of the profile of the person who connects).
 * - The page says what was checked: a screen cannot prove that a client reached the endpoint, so it does not claim a live connection.
 *
 * Layout (the original design). The three groups are the tabs of the screen: Connection and access (the switches, what limits the access, the status, the example configuration), Capabilities (the tools by
 * module, the catalog, what is not built) and the Audit log. They are direct sections of the screen (the script turns them into tabs; without it they follow each other). The switches stay the two flags the
 * policy really has, for the whole server: a read and write choice for each module is not part of this build, so none is drawn.
 */
final class McpPanel {

	/**
	 * The admin-post action, which is also the action of the nonce.
	 */
	public const ACTION = 'magneroseo_mcp';

	/**
	 * The screens and their page slugs.
	 *
	 * @var AdminNavigation
	 */
	private AdminNavigation $navigation;

	/**
	 * Creates the panel.
	 *
	 * @param PrefsStore $prefs    The switches.
	 * @param AuditStore $audit    The audit log.
	 * @param Handlers   $services The services (only asked which parts are wired).
	 * @param Closure    $can      Gives true while the current person may administer the MCP server.
	 */
	public function __construct(
		private readonly PrefsStore $prefs,
		private readonly AuditStore $audit,
		private readonly Handlers $services,
		private readonly Closure $can,
	) {
		$this->navigation = new AdminNavigation();
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	// ---------------------------------------------------------------- the form target

	/**
	 * The form target: one change, then back to the screen with a message.
	 */
	public function handle(): void {
		if ( ! $this->allowed() ) {
			wp_die( esc_html__( 'You are not allowed to change the MCP settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes the switches.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'The MCP settings are changed with the form of the MCP screen only.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		$outcome = $this->run( map_deep( wp_unslash( $_POST ), 'sanitize_textarea_field' ),gmdate( 'Y-m-d\TH:i:s\Z' ), get_current_user_id() );

		add_settings_error( SettingsRepository::OPTION, self::ACTION . '_' . $outcome['code'], $outcome['message'], $outcome['ok'] ? 'success' : 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		wp_safe_redirect( add_query_arg( array( 'settings-updated' => 'true' ), $this->screen_url() ) );
		exit;
	}

	/**
	 * Does what the posted form asks and says what happened. The posted array is whatever the browser sent; only the fields below are read.
	 *
	 * @param array<array-key, mixed> $post The posted fields, without the slashes WordPress added.
	 * @param string                  $at   UTC time of the request, "Y-m-d\TH:i:s\Z".
	 * @param int                     $by   User ID of the person who posted.
	 * @return array{ok: bool, code: string, message: string}
	 */
	public function run( array $post, string $at, int $by ): array {
		if ( ! $this->allowed() ) {
			return self::result( false, 'forbidden', __( 'You are not allowed to change the MCP settings. Nothing was changed.', 'magnero-seo' ) );
		}

		$form     = is_array( $post['magneroseo_mcp'] ?? null ) ? $post['magneroseo_mcp'] : array();
		$revision = self::posted_number( $form['revision'] ?? null );

		if ( null === $revision ) {
			return self::result( false, 'invalid_input', __( 'Nothing was changed: the form is not valid.', 'magnero-seo' ) );
		}

		$basis = $this->prefs->fresh();

		if ( ! in_array( $basis['state'], array( Prefs::ABSENT, Prefs::CURRENT ), true ) ) {
			return self::result( false, 'blocked', __( 'The stored MCP settings were written by a newer version of the plugin, or are damaged, so they were left unchanged. The server stays off until that is resolved.', 'magnero-seo' ) );
		}

		if ( $basis['prefs']->revision !== $revision ) {
			return self::result( false, 'stale', __( 'The MCP settings were changed in another tab, or by another administrator, after this page was opened. Nothing was saved. The form now shows what is saved; make your change again.', 'magnero-seo' ) );
		}

		$enabled = '1' === ( $form['enabled'] ?? '' );
		$writes  = $enabled && '1' === ( $form['writes'] ?? '' );

		if ( $enabled === $basis['prefs']->enabled && $writes === $basis['prefs']->writes ) {
			return self::result( true, 'unchanged', __( 'Nothing was changed: the switches are already as in the form.', 'magnero-seo' ) );
		}

		return match ( $this->prefs->save( $basis['prefs']->with( $enabled, $writes, $at, $by ), $basis ) ) {
			PrefsStore::SAVED => self::result( true, 'saved', self::saved_words( $enabled, $writes ) ),
			PrefsStore::STALE => self::result( false, 'stale', __( 'The MCP settings were changed in another tab, or by another administrator, while this form was saved. Nothing was saved. Make your change again.', 'magnero-seo' ) ),
			PrefsStore::BLOCKED => self::result( false, 'blocked', __( 'The stored MCP settings were written by a newer version of the plugin, or are damaged, so they were left unchanged.', 'magnero-seo' ) ),
			default => self::result( false, 'failed', __( 'The MCP settings could not be saved. Nothing was changed. Try again in a moment.', 'magnero-seo' ) ),
		};
	}

	/**
	 * What a saved choice means, in words.
	 *
	 * @param bool $enabled Whether the server answers.
	 * @param bool $writes  Whether the tools may change something.
	 */
	private static function saved_words( bool $enabled, bool $writes ): string {
		if ( ! $enabled ) {
			return __( 'The MCP server is switched off. No tool answers.', 'magnero-seo' );
		}

		return $writes
			? __( 'The MCP server is on and its tools may change this site. Every change needs the permission of the signed-in user and is logged below.', 'magnero-seo' )
			: __( 'The MCP server is on and read-only: its tools read and preview, but change nothing.', 'magnero-seo' );
	}

	/**
	 * Builds an outcome.
	 *
	 * @param bool   $ok      Whether the change worked.
	 * @param string $code    A short code of the outcome.
	 * @param string $message The sentence for the administrator.
	 * @return array{ok: bool, code: string, message: string}
	 */
	private static function result( bool $ok, string $code, string $message ): array {
		return array(
			'ok'      => $ok,
			'code'    => $code,
			'message' => $message,
		);
	}

	/**
	 * A whole number of the form, read strictly: digits only, at most ten, null for anything else.
	 *
	 * @param mixed $value The posted value.
	 */
	public static function posted_number( mixed $value ): ?int {
		return is_string( $value ) && 1 === preg_match( '/^[0-9]{1,10}$/D', $value ) ? (int) $value : null;
	}

	/**
	 * Whether the current person may administer the MCP server: the closure answered exactly true. A closure that throws is a no.
	 */
	private function allowed(): bool {
		try {
			return true === ( $this->can )();
		} catch ( Throwable ) {
			return false;
		}
	}

	// ---------------------------------------------------------------- the page

	/**
	 * The address of the screen.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', $this->navigation->slug( 'mcp' ), admin_url( 'admin.php' ) );
	}

	/**
	 * Prints the content of the screen.
	 */
	public function render(): void {
		if ( ! $this->allowed() ) {
			Ui::state( 'locked', __( 'You are not allowed to see or change the MCP settings', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ) );

			return;
		}

		$dependency = ( new Dependency() )->status();

		$this->render_intro();

		// Three groups, as the tabs of the original design: what the server is and who may use it, what it can do, and what it did. They are sections of the screen (the script turns them into tabs).
		$this->section_open( 'connection', __( 'Connection and access', 'magnero-seo' ) );

		$this->render_form();
		$this->render_limits();
		$this->render_status( $dependency );
		$this->render_config();

		echo '</section>';
		$this->section_open( 'capabilities', __( 'Capabilities', 'magnero-seo' ) );

		$this->render_modules();
		$this->render_tools();
		$this->render_boundaries();

		echo '</section>';
		$this->section_open( 'audit', __( 'Audit log', 'magnero-seo' ) );

		$this->render_audit();

		echo '</section>';
	}

	/**
	 * Opens a section of the screen (a tab of the original design): the same markup as every section of the settings page, so that the script's tabs find it.
	 *
	 * @param string $section Section id.
	 * @param string $label   Name of the tab.
	 */
	private function section_open( string $section, string $label ): void {
		echo '<section class="magneroseo-section" id="' . esc_attr( $this->navigation->section_dom_id( 'mcp', $section ) ) . '" data-section="' . esc_attr( $section ) . '" data-label="' . esc_attr( $label ) . '"><h3 class="magneroseo-section-title">' . esc_html( $label ) . '</h3>';
		// The id the tab panel had before the tabs became sections (a bookmarked address that names it still reaches the tab; the fragment code reveals the section that holds it).
		echo '<span id="' . esc_attr( 'magneroseo-mcp-' . $section ) . '"></span>';
	}

	/**
	 * Prints what MCP is and the default: the note above the tabs of the original design.
	 */
	private function render_intro(): void {
		echo '<p class="magneroseo-note">' . esc_html__( 'The Model Context Protocol lets an AI assistant call a fixed list of tools on this site. Everything is off until you turn it on, and it starts read-only. The assistant signs in as a WordPress user with an application password and can do exactly what that user may do, never more: the tools ask the same permissions as the screens of this plugin, and a tool that changes one post or term also asks for the right to edit that very item.', 'magnero-seo' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Magnero SEO does not ship an MCP server of its own. It registers its tools with the WordPress Abilities API and with the official MCP Adapter plugin, which does the protocol work.', 'magnero-seo' ) . '</p>';
	}

	/**
	 * Prints the dependency, the channel, the authentication and the endpoint.
	 *
	 * @param array{abilities: bool, adapter: bool, transport: bool, version: string, minimum: string, ready: bool, problem: string} $dependency The state of the adapter.
	 */
	private function render_status( array $dependency ): void {
		$prefs   = $this->prefs->prefs();
		$channel = new Channel();
		$wired   = array();
		$total   = 0;

		foreach ( Catalog::tools() as $tool ) {
			++$total;

			if ( $this->services->wired( $tool ) ) {
				$wired[] = $tool;
			}
		}

		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'Status', 'magnero-seo' ) . '</h3><dl class="magneroseo-facts">';
		$adapter = $dependency['ready']
			? sprintf(
				/* translators: %s: version of the MCP Adapter plugin */
				__( 'Ready: version %s is active.', 'magnero-seo' ),
				$dependency['version']
			)
			: Dependency::describe( $dependency['problem'] );

		$this->fact( __( 'MCP Adapter plugin', 'magnero-seo' ), $adapter );
		$this->fact( __( 'Server switch', 'magnero-seo' ), $prefs->enabled ? __( 'On', 'magnero-seo' ) : __( 'Off (the default)', 'magnero-seo' ) );
		$this->fact( __( 'Changes', 'magnero-seo' ), $prefs->writes ? __( 'Allowed (the tools may change this site)', 'magnero-seo' ) : __( 'Read-only (the default)', 'magnero-seo' ) );
		$this->fact( __( 'This page was served over HTTPS', 'magnero-seo' ), $channel->https() ? __( 'Yes', 'magnero-seo' ) : __( 'No. Requests from outside are refused unless they use HTTPS, in every environment.', 'magnero-seo' ) );
		$this->fact( __( 'Authentication', 'magnero-seo' ), __( 'An application password of a WordPress user (Users, Profile, Application Passwords), sent by the client as HTTP Basic authentication. WordPress normally offers application passwords over HTTPS, with a local-environment exception. Magnero SEO still requires HTTPS for HTTP requests in every environment. A valid password signs in that user and nothing more.', 'magnero-seo' ) );
		$this->fact( __( 'Endpoint address (configured)', 'magnero-seo' ), rest_url( Catalog::ROUTE_NAMESPACE . '/' . Catalog::ROUTE ) );
		$this->fact( __( 'Registration and connection', 'magnero-seo' ), __( 'Not checked on this page. The adapter registers the server during a REST request, which an admin page never runs, so this page cannot say that the server is registered or that a client can connect. Only a real request from the client shows that.', 'magnero-seo' ) );
		$this->fact(
			__( 'Tools in this build', 'magnero-seo' ),
			sprintf(
				/* translators: 1: number of tools that are registered, 2: number of tools in the catalog */
				__( '%1$d of %2$d tools are registered while the server is on; the others belong to parts that are not wired into this site and are marked below.', 'magnero-seo' ),
				count( $wired ),
				$total
			)
		);
		echo '</dl>';

		if ( ! $dependency['ready'] ) {
			echo '<h4>' . esc_html__( 'How to install the adapter', 'magnero-seo' ) . '</h4><ol class="magneroseo-list">';

			foreach ( Dependency::steps() as $step ) {
				echo '<li>' . esc_html( $step ) . '</li>';
			}

			echo '</ol>';
		}

		echo '<p class="description">' . esc_html__( 'This screen only reads what is installed and saved. It cannot prove that a client reached the endpoint: that is shown by a real request from the client.', 'magnero-seo' ) . '</p></div>';
	}

	/**
	 * Prints one line of the status.
	 *
	 * @param string $label The name.
	 * @param string $value The value.
	 */
	private function fact( string $label, string $value ): void {
		echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
	}

	/**
	 * Prints the form with the two switches.
	 */
	private function render_form(): void {
		$basis   = $this->prefs->fresh();
		$blocked = ! in_array( $basis['state'], array( Prefs::ABSENT, Prefs::CURRENT ), true );
		$prefs   = $basis['prefs'];

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="magneroseo-mcp-form" class="magneroseo-card">';
		echo '<header><h3>' . esc_html__( 'Switches', 'magnero-seo' ) . '</h3><span class="magneroseo-badge ' . esc_attr( $prefs->enabled ? 'is-success' : 'is-neutral' ) . '">' . esc_html( $prefs->enabled ? __( 'Saved: on', 'magnero-seo' ) : __( 'Saved: off', 'magnero-seo' ) ) . '</span></header>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
		echo '<input type="hidden" name="magneroseo_mcp[revision]" value="' . esc_attr( (string) $prefs->revision ) . '" />';

		if ( $blocked ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored MCP settings were written by a newer version of the plugin, or are damaged. They are left as they are and cannot be changed from here; the server stays off.', 'magnero-seo' ) . '</p></div>';
		}

		// The rows of the original design: the name on the left, the switch with its sentence on the right. The two fields, their names and the revision are those the form always had.
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Server switch', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="magneroseo_mcp[enabled]" value="1"' . checked( $prefs->enabled, true, false ) . disabled( $blocked, true, false ) . ' /> ' . esc_html__( 'Turn the MCP server on (the tools can read and preview)', 'magnero-seo' ) . '</label></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Changes', 'magnero-seo' ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="magneroseo_mcp[writes]" value="1"' . checked( $prefs->writes, true, false ) . disabled( $blocked, true, false ) . ' /> ' . esc_html__( 'Also allow the tools to change this site (needs the server on)', 'magnero-seo' ) . '</label></td></tr>';
		echo '</table>';
		echo '<p class="description">' . esc_html__( 'A change needs both switches, a signed-in user who holds the permission of that tool, and an HTTPS request. Deletions, clearing and bulk changes also need an explicit confirmation in the call. Where a tool has a dry run it validates and previews without writing and needs only the first switch.', 'magnero-seo' ) . '</p>';

		if ( '' !== $prefs->updated_at ) {
			$who = get_userdata( $prefs->updated_by );

			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: date and time (UTC) of the last change, 2: name of the person who made it */
					__( 'Last changed %1$s by %2$s.', 'magnero-seo' ),
					$prefs->updated_at,
					false === $who ? __( 'a person who no longer exists', 'magnero-seo' ) : $who->display_name
				)
			) . '</p>';
		}

		echo '<p class="magneroseo-actions"><button type="submit" class="button button-primary"' . disabled( $blocked, true, false ) . '>' . esc_html__( 'Save MCP settings', 'magnero-seo' ) . '</button></p></form>';
	}

	/**
	 * Prints what limits the access, in the rows of the original design: the connection key, the right to the item, the previews and confirmations, and the reach of the two switches. Every number is counted
	 * from the catalog of this build; the connection key is never shown (it is made in the profile of the person who connects), and nothing here is a control.
	 */
	private function render_limits(): void {
		$items   = 0;
		$dry     = 0;
		$confirm = 0;

		foreach ( Catalog::tools() as $tool ) {
			if ( null !== $tool->target ) {
				++$items;
			}

			if ( $tool->is_write() && $tool->has_dry_run() ) {
				++$dry;
			}

			if ( $tool->is_write() && $tool->destructive ) {
				++$confirm;
			}
		}

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'What limits the access', 'magnero-seo' ) . '</h3></header><table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Connection key', 'magnero-seo' ) . '</th><td>' . esc_html__( 'An application password of the connecting user, made in the profile of that user. It is never shown, stored or asked for on this page.', 'magnero-seo' ) . ' <a class="magneroseo-link" href="' . esc_url( get_edit_profile_url() . '#application-passwords-section' ) . '">' . esc_html__( 'Application passwords of your profile', 'magnero-seo' ) . '</a></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Right to the item', 'magnero-seo' ) . '</th><td><span class="magneroseo-badge is-neutral">' . esc_html__( 'Checked for each item', 'magnero-seo' ) . '</span> ' . esc_html( sprintf( /* translators: %d: number of tools that act on one post or term */ __( 'Tools that act on one post or term: %d. Each also asks for the right to edit that very item; the right of the user is never exceeded.', 'magnero-seo' ), $items ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Previews and confirmation', 'magnero-seo' ) . '</th><td>' . esc_html( sprintf( /* translators: 1: number of changing tools with a dry run, 2: number of tools that need an explicit confirmation */ __( 'Changing tools with a dry run: %1$d. Tools that need an explicit confirmation in the call: %2$d.', 'magnero-seo' ), $dry, $confirm ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Reach of the switches', 'magnero-seo' ) . '</th><td>' . esc_html__( 'The two switches above apply to the whole server. A separate read and write choice for each module is not available in this build; the tools by module are listed under Capabilities.', 'magnero-seo' ) . '</td></tr>';
		echo '</table></div>';
	}

	/**
	 * Prints the modules and what each offers, counted from the catalog of this build: the tools that read, the tools that change and the tools that are wired into this site. It is a description, not a policy.
	 */
	private function render_modules(): void {
		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Tools by module', 'magnero-seo' );
		Ui::tip( __( 'What each module offers through MCP, counted from the catalog of this build. The two switches apply to every module alike; the access a person needs is shown for each tool below.', 'magnero-seo' ), __( 'Tools by module', 'magnero-seo' ), 'magneroseo-mcp-modules-about' );
		echo '</h3></header>';
		Ui::table_open( __( 'Tools of the MCP server by module', 'magnero-seo' ) );
		echo '<thead><tr><th scope="col">' . esc_html__( 'Module', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Read tools', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Change tools', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Wired into this site', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( Catalog::FAMILIES as $family => $name ) {
			$reads   = 0;
			$changes = 0;
			$wired   = 0;

			foreach ( Catalog::of_family( $family ) as $tool ) {
				if ( $tool->is_write() ) {
					++$changes;
				} else {
					++$reads;
				}

				if ( $this->services->wired( $tool ) ) {
					++$wired;
				}
			}

			echo '<tr><td>' . esc_html( McpHelp::text( $name ) ) . '</td><td>' . esc_html( (string) $reads ) . '</td><td>' . esc_html( (string) $changes ) . '</td><td>' . esc_html( (string) $wired ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '</div>';
	}

	/**
	 * Prints the catalog of the tools by family.
	 */
	private function render_tools(): void {
		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'Tools', 'magnero-seo' );
		Ui::tip( __( 'Every tool has a fixed name and a fixed input schema that refuses unknown fields. Lists are paged and bulk calls are capped. None takes SQL, an option name, a hook name or a file, and none takes an address for the server to request: the address fields of a few tools (a link, a redirect target, a location, a schema entry, the video, thumbnail and audio addresses of a post) are only text that is checked and stored, the address of the public SEO output tool is only read to find the page of this site it names (nothing is requested from it), and the link checker asks only addresses that are already in the stored content of posts, after a write call started it. The person who calls a tool needs the access shown in the Access column, whatever the switches say. The Status column says only whether the tool is wired into this site, so that the server registers it while it is on; it says nothing about a client, a connection or the right of a person.', 'magnero-seo' ), __( 'Tools', 'magnero-seo' ), 'magneroseo-mcp-tools-about' );
		echo '</h3>';

		foreach ( Catalog::FAMILIES as $family => $name ) {
			echo '<details class="magneroseo-details"><summary><strong>' . esc_html( McpHelp::text( $name ) ) . '</strong> <span class="description">(' . esc_html( (string) count( Catalog::of_family( $family ) ) ) . ')</span></summary>';
			echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr__( 'Tools of the MCP server', 'magnero-seo' ) . '"><table class="widefat striped magneroseo-table"><thead><tr><th scope="col">' . esc_html__( 'Tool', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Kind', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'What it does', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Access', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Status', 'magnero-seo' ) . '</th></tr></thead><tbody>';

			foreach ( Catalog::of_family( $family ) as $tool ) {
				// The state of the original table (its last column), from the one answer of the services that this row always asked for: wired into this site, or not. It is no claim about a client or a connection.
				$wired = $this->services->wired( $tool );

				echo '<tr><td><code>' . esc_html( $tool->tool_name() ) . '</code></td><td>' . esc_html( self::kind( $tool ) ) . '</td><td>' . esc_html( McpHelp::text( $tool->label ) ) . '</td><td>' . esc_html( self::access( $tool ) ) . '</td>';
				echo '<td><span class="magneroseo-badge ' . esc_attr( $wired ? 'is-neutral' : 'is-warning' ) . '">' . esc_html( $wired ? __( 'Wired', 'magnero-seo' ) : __( 'Not wired into this site', 'magnero-seo' ) ) . '</span></td></tr>';
			}

			echo '</tbody></table></div></details>';
		}

		echo '</div>';
	}

	/**
	 * Prints what is not built and what is refused on purpose, and the limits of the guarantees.
	 */
	private function render_boundaries(): void {
		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'Not built, and not offered on purpose', 'magnero-seo' ) . '</h3><h4>' . esc_html__( 'Not built yet', 'magnero-seo' ) . '</h4><ul class="magneroseo-list">';

		foreach ( Catalog::REMAINING as $line ) {
			echo '<li>' . esc_html( McpHelp::text( $line ) ) . '</li>';
		}

		echo '</ul><h4>' . esc_html__( 'Never offered', 'magnero-seo' ) . '</h4><ul class="magneroseo-list">';

		foreach ( Catalog::NOT_EXPOSED as $line ) {
			echo '<li>' . esc_html( McpHelp::text( $line ) ) . '</li>';
		}

		echo '</ul><h4>' . esc_html__( 'What the guarantees are', 'magnero-seo' ) . '</h4><ul class="magneroseo-list">';
		echo '<li>' . esc_html__( 'Local and shop changes, roles, the setup guide and the Google connections carry a real revision: a change based on an older read is refused atomically.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'The settings, the SEO data of a post or term, redirect rules and the 404 log have no stored revision that a write route checks. The history of earlier SEO field values (kept only for the SEO fields of a post or term and for the focus keyphrases and schema entries of a post, to look back at and restore) is a separate record for restoring: it does not give these write routes an expected revision or an atomic compare-and-swap. A preview returns a fingerprint and the change is refused when the stored data no longer has it. That detects a change made in between; it is not an atomic lock and not exactly-once.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'The log below is written after the operation, not with it. If the entry cannot be written the answer says so; the operation is not undone and must not be repeated blindly.', 'magnero-seo' ) . '</li>';
		echo '<li>' . esc_html__( 'A repeated call is as safe as its tool: creating again makes another record, changing again to the same value changes nothing more, deleting again finds nothing.', 'magnero-seo' ) . '</li></ul></div>';
	}

	/**
	 * Prints the example client configuration, with placeholders only.
	 */
	private function render_config(): void {
		$endpoint = rest_url( Catalog::ROUTE_NAMESPACE . '/' . Catalog::ROUTE );

		echo '<div class="magneroseo-card"><h3>' . esc_html__( 'Connect a client', 'magnero-seo' );
		Ui::tip( __( 'Create an application password in the profile of the user who will connect, then put it into the client yourself. The examples below contain placeholders only; this page never shows a password or a token. Replace the placeholder with the Base64 text of “username:application password”, and keep that file private.', 'magnero-seo' ), __( 'Connect a client', 'magnero-seo' ), 'magneroseo-mcp-connect-about' );
		echo '</h3>';
		echo '<h4>' . esc_html__( 'Project file of a client that connects over HTTP', 'magnero-seo' ) . '</h4>';
		Ui::code( ClientConfig::json( $endpoint ), __( 'Example client configuration', 'magnero-seo' ) );
		echo '<h4>' . esc_html__( 'Or from a terminal', 'magnero-seo' ) . '</h4>';
		Ui::code( ClientConfig::command( $endpoint ), __( 'Example command', 'magnero-seo' ) );
		echo '<p class="description">' . esc_html__( 'A client that cannot send an HTTP header can use the proxy described in the guides of the MCP Adapter plugin. The first call of every client is “initialize”, then “tools/list”.', 'magnero-seo' ) . '</p></div>';
	}

	/**
	 * Prints the short log of the changes made through MCP.
	 */
	private function render_audit(): void {
		$log = $this->audit->log();

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Changes made through MCP', 'magnero-seo' ) . '</h3></header>';

		if ( null === $log ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The stored log was written by a newer version of the plugin, or is damaged, so it is not shown and not changed.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		echo '<p class="description">' . esc_html__( 'The newest 50 changes that were handed to a service: the time (UTC), the tool, the user ID, the site ID, the result and how many records it touched. Reads, previews and refused calls are not logged, and no value, address or name is ever kept.', 'magnero-seo' ) . '</p>';

		if ( array() === $log->entries ) {
			Ui::state( 'empty', __( 'Nothing has been changed through MCP yet.', 'magnero-seo' ), '', '', '', true );
			echo '</div>';

			return;
		}

		Ui::table_open( __( 'Log of the changes made through the MCP server', 'magnero-seo' ) );
		echo '<thead><tr><th scope="col">' . esc_html__( 'Time (UTC)', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Tool', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'User', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Site', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Result', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Records', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( array_reverse( $log->entries ) as $entry ) {
			echo '<tr><td>' . esc_html( $entry['t'] ) . '</td><td><code>' . esc_html( Catalog::NAMESPACE . '-' . $entry['op'] ) . '</code></td><td>' . esc_html( (string) $entry['u'] ) . '</td><td>' . esc_html( (string) $entry['b'] ) . '</td><td><span class="magneroseo-badge ' . esc_attr( AuditLog::OK === $entry['s'] ? 'is-success' : 'is-danger' ) . '">' . esc_html( AuditLog::OK === $entry['s'] ? __( 'Done', 'magnero-seo' ) : __( 'Failed', 'magnero-seo' ) ) . '</span></td><td>' . esc_html( (string) $entry['n'] ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '</div>';
	}

	// ---------------------------------------------------------------- the words

	/**
	 * What kind of call a tool is.
	 *
	 * @param Tool $tool The tool.
	 */
	private static function kind( Tool $tool ): string {
		if ( ! $tool->is_write() ) {
			return __( 'Read', 'magnero-seo' );
		}

		$words = array( __( 'Change', 'magnero-seo' ) );

		if ( $tool->has_dry_run() ) {
			$words[] = __( 'dry run', 'magnero-seo' );
		}

		if ( $tool->destructive ) {
			$words[] = __( 'confirmation', 'magnero-seo' );
		}

		return implode( ', ', $words );
	}

	/**
	 * Who may call a tool, in words.
	 *
	 * @param Tool $tool The tool.
	 */
	private static function access( Tool $tool ): string {
		$parts = array();

		if ( Tool::OBJECT_POST === $tool->target ) {
			$parts[] = __( 'the right to edit that post', 'magnero-seo' );
		} elseif ( Tool::OBJECT_TERM === $tool->target ) {
			$parts[] = __( 'the right to edit that term', 'magnero-seo' );
		} elseif ( null !== $tool->capability ) {
			$parts[] = __( 'the right to edit posts', 'magnero-seo' );
		}

		if ( null !== $tool->permission ) {
			$only = ! Permission::is_delegable( $tool->permission ) || ! Permission::is_available( $tool->permission );

			$parts[] = RolesPanel::label( $tool->permission ) . ( $only ? ' (' . __( 'administrators only', 'magnero-seo' ) . ')' : '' );
		}

		return implode( ' + ', $parts );
	}
}
