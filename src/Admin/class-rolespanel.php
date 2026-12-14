<?php
/**
 * The Roles & access screen: the role policy as a table of roles and permissions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Infrastructure\WordPress\Access\Administration;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;

/**
 * The Roles & access screen over Administration: which WordPress role may do which thing with Magnero SEO. run() reads one posted form and words the result.
 *
 * - Only an administrator (manage_options, the Permission::POLICY of the gate) sees the table or changes it; the policy is never editable by anybody
 *   else, hidden or not. A write is a POST to admin-post.php (action "magneroseo_roles"): the permission, POST only (a GET with a nonce is refused), the nonce,
 *   then only the fields below, as text. The answer is a settings message and a redirect back; opening the screen never writes.
 * - The table lists the permissions that something in this build follows. Those that are catalogued but followed by nothing yet, and those that only an
 *   administrator can hold, are listed in words and have no checkbox, so the screen never offers a switch that does nothing.
 * - Nothing here creates or changes a WordPress role or capability. A grant only chooses among people who can already do the matching work in WordPress.
 * - The form carries the revision of the policy it was printed from; a save against another revision is refused (stale) and the saved policy is shown.
 *
 * Layout (the original design): a note, then the matrix with the permissions as rows and the roles as columns, then what has no box and the access of the person who is looking. Of the abilities of the original
 * matrix, the reports and the redirects are permissions here (with the content analysis and Local & shop as real additions); the general settings and the service connections are listed under "Not offered here" in
 * words; the SEO fields of one's own or another's content follow the WordPress right on the item; and the schema templates, the import and export and the use of the MCP tools by role have no permission of their own,
 * so they are not drawn: a box that nothing follows would be a switch that does nothing.
 */
final class RolesPanel {

	/**
	 * The admin-post action, which is also the action of the nonce.
	 */
	public const ACTION = 'magneroseo_roles';

	/**
	 * The screens and their page slugs.
	 *
	 * @var AdminNavigation
	 */
	private AdminNavigation $navigation;

	/**
	 * Creates the panel.
	 *
	 * @param Administration $policy The service of the role policy.
	 * @param Gate           $gate   The gate of the role policy.
	 */
	public function __construct( private readonly Administration $policy, private readonly Gate $gate ) {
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
		if ( ! $this->gate->allows( Permission::POLICY ) ) {
			wp_die( esc_html__( 'You are not allowed to change the role permissions.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes the policy.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'The role permissions are changed with the form of the Roles & access screen only.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		$outcome = $this->run( map_deep( wp_unslash( $_POST ), 'sanitize_textarea_field' ), time(), get_current_user_id() );

		add_settings_error( SettingsRepository::OPTION, 'magneroseo_roles_' . $outcome['code'], $outcome['message'], $outcome['ok'] ? 'success' : 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		wp_safe_redirect( add_query_arg( array( 'settings-updated' => 'true' ), $this->screen_url() ) );
		exit;
	}

	/**
	 * Does what the posted form asks and says what happened. The posted array is whatever the browser sent; only the fields below are read.
	 *
	 * @param array<array-key, mixed> $post The posted fields, without the slashes WordPress added.
	 * @param int                     $at   Unix time of the request.
	 * @param int                     $by   User ID of the person who posted.
	 * @return array{ok: bool, code: string, message: string}
	 */
	public function run( array $post, int $at, int $by ): array {
		$form = is_array( $post['magneroseo_roles'] ?? null ) ? $post['magneroseo_roles'] : array();
		$seen = array();

		foreach ( is_array( $form['seen'] ?? null ) ? $form['seen'] : array() as $role ) {
			if ( ! is_string( $role ) || strlen( $role ) > 64 ) {
				return self::result( false, 'invalid_input', __( 'Nothing was changed: the form is not valid.', 'magnero-seo' ) );
			}

			$seen[] = $role;
		}

		$grants = array();

		foreach ( is_array( $form['grant'] ?? null ) ? $form['grant'] : array() as $role => $permissions ) {
			if ( ! is_array( $permissions ) ) {
				return self::result( false, 'invalid_input', __( 'Nothing was changed: the form is not valid.', 'magnero-seo' ) );
			}

			$grants[ (string) $role ] = array_values( $permissions );
		}

		$revision = self::posted_number( $form['revision'] ?? null );

		if ( null === $revision ) {
			return self::result( false, 'invalid_input', __( 'Nothing was changed: the form is not valid.', 'magnero-seo' ) );
		}

		$saved = $this->policy->save( $grants, $seen, $revision, $at, $by );

		return match ( $saved['status'] ) {
			Administration::OK => $saved['changed']
				? self::result( true, 'saved', __( 'The role permissions were saved.', 'magnero-seo' ) )
				: self::result( true, 'unchanged', __( 'Nothing was changed: the permissions are already as in the form.', 'magnero-seo' ) ),
			Administration::FORBIDDEN => self::result( false, 'forbidden', __( 'You are not allowed to change the role permissions. Nothing was changed.', 'magnero-seo' ) ),
			Administration::STALE => self::result( false, 'stale', __( 'The role permissions were changed in another tab, or by another administrator, after this page was opened. Nothing was saved. The table now shows what is saved; make your change again.', 'magnero-seo' ) ),
			Administration::BLOCKED => self::result( false, 'blocked', __( 'The stored role permissions were written by a newer version of the plugin, or are damaged, so they were left unchanged. Until that is resolved only administrators hold any permission.', 'magnero-seo' ) ),
			Administration::INVALID => self::result( false, 'invalid_input', self::refusal( $saved['issues'] ) ),
			default => self::result( false, 'failed', __( 'The role permissions could not be saved. Nothing was changed. Try again in a moment.', 'magnero-seo' ) ),
		};
	}

	/**
	 * The sentence of a refused form: the fixed words of the service, which never carry what was posted.
	 *
	 * @param array<int, mixed> $issues The issues.
	 */
	private static function refusal( array $issues ): string {
		$texts = array();

		foreach ( $issues as $issue ) {
			if ( is_object( $issue ) && isset( $issue->message ) && is_string( $issue->message ) ) {
				$texts[] = $issue->message;
			}
		}

		return __( 'The role permissions were not saved.', 'magnero-seo' ) . ' ' . implode( ' ', $texts ) . ' ' . __( 'Nothing was changed.', 'magnero-seo' );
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

	// ---------------------------------------------------------------- the page

	/**
	 * The address of the screen.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', $this->navigation->slug( 'roles' ), admin_url( 'admin.php' ) );
	}

	/**
	 * Prints the content of the screen: what the screen does and does not do, the table, the permissions that cannot be granted, and the access of the
	 * person who is looking.
	 */
	public function render(): void {
		$snapshot = $this->policy->snapshot();

		// The note above the matrix of the original design: what the screen does and does not do.
		echo '<p class="magneroseo-note">' . esc_html__( 'Administrators (everyone who may manage options) always hold every permission and cannot lose it. Every other role starts with none. A permission you grant here only chooses among people who can already do the matching work in WordPress: it never gives a role a WordPress capability, and no role or capability is created, changed or removed by Magnero SEO.', 'magnero-seo' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'The right to edit one post or one term is always WordPress’s own check on that item. A permission below never replaces it.', 'magnero-seo' ) . '</p>';

		if ( Administration::OK !== $snapshot['status'] ) {
			Ui::state( 'locked', __( 'You are not allowed to change the role permissions.', 'magnero-seo' ) );

			return;
		}

		if ( null !== $snapshot['blocked'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored role permissions were written by a newer version of the plugin, or are damaged. They are left as they are and cannot be changed from here. Until that is resolved only administrators hold any permission.', 'magnero-seo' ) . '</p></div>';
		}

		$this->render_table( $snapshot );
		$this->render_unavailable();
		$this->render_own_access();
	}

	/**
	 * Prints the form: one row per permission that something follows, one column per role (the matrix of the original design).
	 *
	 * @param array<string, mixed> $snapshot What the service answered.
	 * @phpstan-param array{status: string, state: string, blocked: string|null, revision: int, updated_at: int, updated_by: int, roles: list<array{slug: string, name: string, admin: bool, floors: array<string, bool>, granted: list<string>}>, orphans: list<array{slug: string, granted: list<string>}>} $snapshot
	 */
	private function render_table( array $snapshot ): void {
		$columns = Permission::available();
		$blocked = null !== $snapshot['blocked'];

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="magneroseo-roles-form" class="magneroseo-card">';
		echo '<header><h3>' . esc_html__( 'Permissions of the roles', 'magnero-seo' ) . '</h3></header>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
		echo '<input type="hidden" name="magneroseo_roles[revision]" value="' . esc_attr( (string) $snapshot['revision'] ) . '" />';

		// The matrix of the original design: one row for each permission (its name and what it is for), one column for each role. A role keeps its boxes in the order of the permissions, and a permission that something follows is the only kind of row there is.
		Ui::table_open( __( 'Permissions of the roles', 'magnero-seo' ), '', 'widefat striped magneroseo-table magneroseo-roles' );
		echo '<thead><tr><th scope="col">' . esc_html__( 'Permission', 'magnero-seo' ) . '</th>';

		foreach ( $snapshot['roles'] as $role ) {
			echo '<th scope="col" class="magneroseo-roles-cell">' . esc_html( $role['name'] ) . ' <code>' . esc_html( $role['slug'] ) . '</code></th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $columns as $permission ) {
			echo '<tr><th scope="row">' . esc_html( self::label( $permission ) ) . '<p class="description">' . esc_html( self::meaning( $permission ) ) . '</p></th>';

			foreach ( $snapshot['roles'] as $role ) {
				echo '<td class="magneroseo-roles-cell">' . wp_kses( $this->cell( $role, $permission, $blocked ), Kses::admin() ) . '</td>';
			}

			echo '</tr>';
		}

		echo '</tbody>';
		Ui::table_close();

		foreach ( $snapshot['roles'] as $role ) {
			if ( ! $role['admin'] ) {
				echo '<input type="hidden" name="magneroseo_roles[seen][]" value="' . esc_attr( $role['slug'] ) . '" />';
			}
		}

		echo '<p class="description">' . esc_html__( 'Administrators are always allowed and are not listed in the policy. A role that lacks the WordPress capability a permission builds on cannot be given that permission.', 'magnero-seo' ) . '</p>';

		foreach ( $snapshot['orphans'] as $orphan ) {
			echo '<p class="magneroseo-note">' . esc_html(
				sprintf(
					/* translators: 1: the name of a role that no longer exists, 2: the permissions that were granted to it */
					__( 'The role “%1$s” does not exist on this site now. Its stored permissions (%2$s) are kept and have no effect.', 'magnero-seo' ),
					$orphan['slug'],
					implode( ', ', array_map( array( self::class, 'label' ), $orphan['granted'] ) )
				)
			) . '</p>';
		}

		if ( $snapshot['updated_at'] > 0 ) {
			$who = get_userdata( $snapshot['updated_by'] );

			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: date and time of the last change, 2: name of the person who made it */
					__( 'Last changed %1$s by %2$s.', 'magnero-seo' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $snapshot['updated_at'] ),
					false === $who ? __( 'a person who no longer exists', 'magnero-seo' ) : $who->display_name
				)
			) . '</p>';
		}

		echo '<p class="magneroseo-actions"><button type="submit" class="button button-primary"' . ( $blocked ? ' disabled="disabled"' : '' ) . '>' . esc_html__( 'Save role permissions', 'magnero-seo' ) . '</button></p></form>';
	}

	/**
	 * The cell of one role and one permission: a checkbox, or the words that say why there is none. Every part is escaped here.
	 *
	 * @param array<string, mixed> $role       The role.
	 * @param string               $permission The permission.
	 * @param bool                 $blocked    Whether the stored policy cannot be written.
	 * @phpstan-param array{slug: string, name: string, admin: bool, floors: array<string, bool>, granted: list<string>} $role
	 */
	private function cell( array $role, string $permission, bool $blocked ): string {
		if ( $role['admin'] ) {
			return esc_html__( 'Always', 'magnero-seo' );
		}

		$floor   = (string) Permission::floor( $permission );
		$granted = in_array( $permission, $role['granted'], true );
		$has     = true === ( $role['floors'][ $floor ] ?? false );
		$id      = 'magneroseo-roles-' . $role['slug'] . '-' . $permission;
		$name    = 'magneroseo_roles[grant][' . $role['slug'] . '][]';

		// A role that cannot hold the permission gets no box to tick; one that holds it from before keeps its box, so that the grant can be taken back.
		$disabled = $blocked || ( ! $has && ! $granted );
		$note     = $has ? '' : sprintf(
			/* translators: %s: a WordPress capability name */
			__( 'Needs %s', 'magnero-seo' ),
			$floor
		);

		return '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $permission ) . '"' . ( $granted ? ' checked="checked"' : '' ) . ( $disabled ? ' disabled="disabled"' : '' ) . ' />'
			. '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html(
				sprintf(
					/* translators: 1: the name of a permission, 2: the name of a role */
					__( '%1$s for %2$s', 'magnero-seo' ),
					self::label( $permission ),
					$role['name']
				)
			) . '</label>'
			. ( '' === $note ? '' : '<span class="description"> ' . esc_html( $note ) . ( $granted ? ' ' . esc_html__( '(inactive)', 'magnero-seo' ) : '' ) . '</span>' );
	}

	/**
	 * Prints what has no checkbox: the permissions that nothing follows yet and the ones only administrators hold.
	 */
	private function render_unavailable(): void {
		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Not offered here', 'magnero-seo' ) . '</h3></header><ul class="magneroseo-list">';

		foreach ( array_diff( Permission::delegable(), Permission::available() ) as $permission ) {
			echo '<li><strong>' . esc_html( self::label( $permission ) ) . '</strong> ' . esc_html__( 'Administrators only for now: the screens behind it do not follow this setting yet.', 'magnero-seo' ) . ' ' . esc_html( self::meaning( $permission ) ) . '</li>';
		}

		foreach ( Permission::admin_only() as $permission ) {
			echo '<li><strong>' . esc_html( self::label( $permission ) ) . '</strong> ' . esc_html__( 'Administrators only, always.', 'magnero-seo' ) . ' ' . esc_html( self::meaning( $permission ) ) . '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * Prints what the person who is looking holds now, as the gate answers it for them.
	 */
	private function render_own_access(): void {
		$user = get_current_user_id();

		echo '<div class="magneroseo-card"><header><h3>' . esc_html__( 'Your access', 'magnero-seo' ) . '</h3></header><dl class="magneroseo-facts">';

		foreach ( Permission::all() as $permission ) {
			$decision = $this->gate->decide( $user, $permission );

			echo '<div><dt>' . esc_html( self::label( $permission ) ) . '</dt><dd>' . esc_html( self::reason( $decision ) ) . '</dd></div>';
		}

		echo '</dl></div>';
	}

	// ---------------------------------------------------------------- the words

	/**
	 * The name of a permission.
	 *
	 * @param string $permission A Permission constant.
	 */
	public static function label( string $permission ): string {
		return match ( $permission ) {
			Permission::REPORTS => __( 'Reports', 'magnero-seo' ),
			Permission::CONTENT => __( 'Content analysis', 'magnero-seo' ),
			Permission::REDIRECTS => __( 'Redirects & 404', 'magnero-seo' ),
			Permission::LOCAL => __( 'Local & shop', 'magnero-seo' ),
			Permission::SETTINGS => __( 'Site settings & setup', 'magnero-seo' ),
			Permission::POLICY => __( 'Role permissions', 'magnero-seo' ),
			Permission::SECRETS => __( 'Secrets', 'magnero-seo' ),
			Permission::CONNECTIONS => __( 'Connections', 'magnero-seo' ),
			Permission::SECURITY => __( 'Security & data', 'magnero-seo' ),
			default => __( 'Unknown', 'magnero-seo' ),
		};
	}

	/**
	 * What a permission is for, in one sentence.
	 *
	 * @param string $permission A Permission constant.
	 */
	public static function meaning( string $permission ): string {
		return match ( $permission ) {
			Permission::REPORTS => __( 'Open the overview of the site, the help, the site audit and the search and visitor reports of connected accounts. Changes nothing.', 'magnero-seo' ),
			Permission::CONTENT => __( 'Open the content analysis and the links and images, and analyse, scan or ignore a finding for a post the person can already edit. Starting or stopping site-wide jobs and ignoring a finding for the whole site stay with administrators. The SEO fields of a post or a term keep following the WordPress right to edit that item.', 'magnero-seo' ),
			Permission::REDIRECTS => __( 'Manage the redirect rules and the 404 log.', 'magnero-seo' ),
			Permission::LOCAL => __( 'Manage the business locations and the shop SEO preferences.', 'magnero-seo' ),
			Permission::SETTINGS => __( 'Change the site settings (modules, titles, sitemap, identity) and use the setup guide. The settings document also holds the security options, so it is not delegated yet.', 'magnero-seo' ),
			Permission::POLICY => __( 'Grant or take back the permissions of the roles.', 'magnero-seo' ),
			Permission::SECRETS => __( 'Reach stored secrets such as access tokens.', 'magnero-seo' ),
			Permission::CONNECTIONS => __( 'Change the credentials of connections to other services.', 'magnero-seo' ),
			Permission::SECURITY => __( 'Change data retention, run the data check and migration, and choose the sites a redirect may reach.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The words for one answer of the gate.
	 *
	 * @param array{allowed: bool, reason: string, role: string} $decision The answer of the gate.
	 */
	private static function reason( array $decision ): string {
		return match ( $decision['reason'] ) {
			'admin' => __( 'Allowed: you are an administrator.', 'magnero-seo' ),
			'granted' => sprintf(
				/* translators: %s: the slug of a role */
				__( 'Allowed: granted to your role (%s).', 'magnero-seo' ),
				$decision['role']
			),
			'admin_only' => __( 'Not allowed: administrators only.', 'magnero-seo' ),
			'unavailable' => __( 'Not allowed: administrators only for now.', 'magnero-seo' ),
			'floor' => __( 'Not allowed: your role lacks the WordPress capability this builds on.', 'magnero-seo' ),
			'not_granted' => __( 'Not allowed: not granted to your role.', 'magnero-seo' ),
			default => __( 'Not allowed.', 'magnero-seo' ),
		};
	}
}
