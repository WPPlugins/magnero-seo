<?php
/**
 * The catalogue of the permissions of the product, as plain data.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Access;

/**
 * The one list of what a person may be allowed to do with Magnero SEO, apart from the rights WordPress has on a single post or term
 * (those stay WordPress's own edit_post and edit_term checks and are never replaced by anything here). A pure catalogue: no WordPress call.
 *
 * - Delegable permissions can be granted to a WordPress role by the policy. Each one has a floor, an ordinary WordPress capability that the
 *   person must hold as well, so a grant never makes a subscriber or a customer an editor of anything: it only chooses among people who can
 *   already write content. No capability and no role is created, changed or removed by this product, so a grant cannot confer a WordPress
 *   permission that the role does not have.
 * - Administrator-only permissions (the policy itself, secrets, connection credentials, security settings) are never grantable: only a person
 *   with manage_options holds them, whatever any stored policy says.
 * - A permission is "available" while at least one screen or service of this build really follows it (AdminNavigation lists the screens). The
 *   others are catalogued so that the names stay stable, but they confer nothing: asking for one answers like an administrator-only permission,
 *   and a stored grant of one stays in the document without effect.
 * - Anything that is not in the catalogue is denied.
 */
final class Permission {

	/**
	 * Read the reports and the overview of the site (what is running, what is not). Never changes anything.
	 */
	public const REPORTS = 'reports';

	/**
	 * Use the new delegated content analysis (the checks and the focus keyword results) on content the person can already edit. The right on the object
	 * itself (edit_post, edit_term) is checked as well, always. The SEO fields that already exist (the box in the editor, the REST fields of a post or a
	 * term, the core meta) are not governed by this permission: they keep following the WordPress right on that object alone, until an explicit change says
	 * otherwise.
	 */
	public const CONTENT = 'content';

	/**
	 * Manage the redirect rules and the 404 log.
	 */
	public const REDIRECTS = 'redirects';

	/**
	 * Manage the business locations of Local SEO and the WooCommerce / shop SEO preferences.
	 */
	public const LOCAL = 'local';

	/**
	 * Change the site settings (modules, titles, sitemap, identity) and use the setup guide. Reserved: the settings document also holds the
	 * security options and is saved by one form and one REST route as a whole, so nothing below an administrator may hold this one yet.
	 */
	public const SETTINGS = 'settings';

	/**
	 * Grant or revoke the permissions of the roles.
	 */
	public const POLICY = 'policy';

	/**
	 * Reach stored secrets such as tokens.
	 */
	public const SECRETS = 'secrets';

	/**
	 * Change the credentials of connections to other services.
	 */
	public const CONNECTIONS = 'connections';

	/**
	 * Change the security and data protection settings (data retention, the data check and migration, the list of hosts a redirect may reach).
	 */
	public const SECURITY = 'security';

	/**
	 * The delegable permissions and, for each, its floor: the WordPress capability a person needs besides the grant.
	 */
	private const FLOORS = array(
		self::REPORTS   => 'edit_posts',
		self::CONTENT   => 'edit_posts',
		self::REDIRECTS => 'edit_others_posts',
		self::LOCAL     => 'edit_others_posts',
		self::SETTINGS  => 'edit_others_posts',
	);

	/**
	 * The permissions that only an administrator (manage_options) holds, and that no policy can give to anybody else.
	 */
	private const ADMIN_ONLY = array( self::POLICY, self::SECRETS, self::CONNECTIONS, self::SECURITY );

	/**
	 * The delegable permissions that a screen or service of this build follows. See the class comment; the screens that follow the policy are
	 * listed in AdminNavigation (a unit test keeps the two lists in step).
	 */
	private const AVAILABLE = array( self::REPORTS, self::CONTENT, self::REDIRECTS, self::LOCAL );

	/**
	 * Every permission of the catalogue, the delegable ones first, each group in the order of the constants.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( ...self::delegable(), ...self::ADMIN_ONLY );
	}

	/**
	 * The permissions a policy may grant to a role.
	 *
	 * @return list<string>
	 */
	public static function delegable(): array {
		return array_keys( self::FLOORS );
	}

	/**
	 * The permissions of the catalogue that are delegable and followed by something in this build.
	 *
	 * @return list<string>
	 */
	public static function available(): array {
		return self::AVAILABLE;
	}

	/**
	 * The permissions that only an administrator holds.
	 *
	 * @return list<string>
	 */
	public static function admin_only(): array {
		return self::ADMIN_ONLY;
	}

	/**
	 * Whether the name is in the catalogue.
	 *
	 * @param string $permission The permission.
	 */
	public static function is_known( string $permission ): bool {
		return isset( self::FLOORS[ $permission ] ) || in_array( $permission, self::ADMIN_ONLY, true );
	}

	/**
	 * Whether a policy may grant the permission to a role.
	 *
	 * @param string $permission The permission.
	 */
	public static function is_delegable( string $permission ): bool {
		return isset( self::FLOORS[ $permission ] );
	}

	/**
	 * Whether the permission is delegable and followed by something in this build.
	 *
	 * @param string $permission The permission.
	 */
	public static function is_available( string $permission ): bool {
		return in_array( $permission, self::AVAILABLE, true );
	}

	/**
	 * Whether the permission is one that no policy can give.
	 *
	 * @param string $permission The permission.
	 */
	public static function is_admin_only( string $permission ): bool {
		return in_array( $permission, self::ADMIN_ONLY, true );
	}

	/**
	 * The WordPress capability a person needs, besides the grant, to hold a delegable permission; null for any other name.
	 *
	 * @param string $permission The permission.
	 */
	public static function floor( string $permission ): ?string {
		return self::FLOORS[ $permission ] ?? null;
	}

	/**
	 * The WordPress capabilities that floors are made of, each once: what a role has to be asked about.
	 *
	 * @return list<string>
	 */
	public static function floors(): array {
		return array_values( array_unique( self::FLOORS ) );
	}
}
