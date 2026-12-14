<?php
/**
 * The two core site hooks of a multisite network: the schema of a new site and the table names of a deleted site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multisite;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaInstaller;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaResult;
use MagneroSEO\Infrastructure\WordPress\Redirects\TableSpec;
use Throwable;
use WP_Site;
use wpdb;

/**
 * Connects two core hooks of a network to the redirect and 404 tables, and nothing else.
 *
 * - wp_initialize_site (priority 200, after core's own setup at priority 10): a NEW site of a network where this plugin is
 *   network-active gets the schema installer, run freshly inside that site's context. Core must have set the site up
 *   first: the site has to be initialized (wp_is_site_initialized(), asked inside the protected target context, so that core's
 *   own switch of that function is not an extra unprotected one) or no schema work is done. The site row is read again
 *   (get_site()) and its raw blog_id and site_id must be canonical positive integers (an int or a decimal string within
 *   PHP_INT_MAX; a float, a bool, a sign, a space or an overflow is refused, so a lossy (int) cast never names another
 *   site). The activation is read for the network of THE SITE (get_network_option( network, 'active_sitewide_plugins' )), never
 *   inferred from the current network. Nothing of another site is copied: no setting, role, retention choice or credential.
 * - wpmu_drop_tables (priority 10): when core deletes a site it switches to it and then drops the tables in this list. The
 *   filter ONLY adds the two exact names of this plugin (Tables::names_for_prefix()) for that very site, and only when the
 *   site exists, is the current one, belongs to a network that has the plugin active and has the expected table prefix, and
 *   only for a database object that is a wpdb, with the same current site, switch stack, object and prefix before and after
 *   the lookups it makes. It executes no DROP statement itself, drops no other table, matches no wildcard and has nothing to do with the
 *   uninstall flow or its opt-in: core drops the tables of a deleted site anyway, this makes the product's own
 *   tables part of that list. An unknown or malformed context, or any exception, returns the incoming list unchanged.
 *
 * The context is switched only when it differs from the target and is given back with exactly one restore_current_blog() in a
 * finally block, also when the initialization probe or the installer throws, and also when the switch call itself threw after it
 * had already pushed this call's frame: that scope is the shared SiteContext (the one place that switches and restores; this class
 * has no switch algorithm of its own). The class captures the current site and the core switch stack at entry (it never writes a
 * core global); the lookups before the switch must leave that origin as it was (else context_changed, nothing is switched); before
 * the probe and before the installer the target must be current and the stack must be the origin plus this call's own entry, and after
 * them the same must still hold. If a callback changed the site or consumed, pushed or replaced entries of the stack, no restore is
 * attempted (it would unwind a foreign switch) and the report says context_restore_failed instead of a schema result: it never claims
 * a restore that did not happen. DDL the installer already ran is NOT rolled back, and what happens inside SchemaInstaller itself
 * (hidden routing to the same site ID, other effects) is not newly isolated here.
 *
 * This class is not network activation, not an upgrade or deactivation loop over existing sites and not the network
 * uninstall: a site that already existed when the plugin was network-activated is not provisioned by it. It composes no
 * service (no Bootstrap), registers no cron, network option, REST or MCP target selector and has no screen. The reports are
 * built per call from fixed codes only (no SQL, exception, setting or URL text) and nothing is cached.
 */
final class SiteLifecycle {

	/**
	 * The action that publishes the report of one new site after the context was given back.
	 */
	public const RESULT_ACTION = 'magneroseo_site_schema_result';

	/**
	 * Whether the two hooks were added in this request.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * The schema installer seam: runs inside the target context and answers a SchemaResult.
	 *
	 * @var Closure|null
	 */
	private readonly ?Closure $install;

	/**
	 * Builds the lifecycle of one plugin.
	 *
	 * @param string       $plugin  The already normalized exact plugin basename ("folder/file.php"). An empty or unsafe name opts nothing in.
	 * @param Closure|null $install Optional schema installer seam; null runs SchemaInstaller::for_current_site()->install(), built freshly inside the target context.
	 */
	public function __construct( private readonly string $plugin, ?Closure $install = null ) {
		$this->install = $install;
	}

	/**
	 * Adds the two core hooks, once per request, on a multisite network only.
	 *
	 * @param string $plugin_file The main plugin file (__FILE__ of the entry point).
	 */
	public static function register( string $plugin_file ): void {
		if ( self::$registered || ! is_multisite() ) {
			return;
		}

		$lifecycle = new self( plugin_basename( $plugin_file ) );

		if ( ! $lifecycle->usable() ) {
			return;
		}

		add_action( 'wp_initialize_site', array( $lifecycle, 'initialize' ), 200, 2 );
		add_filter( 'wpmu_drop_tables', array( $lifecycle, 'drop_tables' ), 10, 2 );

		self::$registered = true;
	}

	/**
	 * Core's wp_initialize_site, after core's own setup: provisions the schema of the new site and publishes the report.
	 *
	 * @param WP_Site             $site Site that was just created.
	 * @param array<string,mixed> $args Arguments of the creation (not read: nothing of them is copied).
	 */
	public function initialize( WP_Site $site, array $args = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- The hook passes two arguments; the creation arguments are deliberately not used.
		do_action( self::RESULT_ACTION, $this->provision( $site ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- A class constant, fixed to 'magneroseo_site_schema_result' (the plugin prefix); the sniff cannot read constants.
	}

	/**
	 * Provisions the schema of one site when every condition holds, and says what happened. Nothing is thrown: a lookup,
	 * the probe or the installer that throws is a failed report with the fixed reason "exception" (never its text).
	 *
	 * @param WP_Site $site The site as the hook delivered it.
	 * @return array{blog: int, network: int, status: string, reason: string, marker: string, changes: list<string>, problems: list<string>, observations: list<string>}
	 */
	public function provision( WP_Site $site ): array {
		$blog    = self::id( $site->blog_id );
		$network = self::id( $site->site_id );

		if ( null === $blog || null === $network ) {
			return self::report( $blog ?? 0, $network ?? 0, 'skipped', 'site_malformed' );
		}

		try {
			return $this->provision_site( $blog, $network );
		} catch ( Throwable ) {
			return self::report( $blog, $network, 'failed', 'exception' );
		}
	}

	/**
	 * The checks and the run of one site with valid raw IDs: the origin is snapshotted first, the lookups may not move it, and the
	 * initialization probe and the installer both run inside the protected target context.
	 *
	 * @param int $blog    The site ID.
	 * @param int $network The network ID of the site.
	 * @return array{blog: int, network: int, status: string, reason: string, marker: string, changes: list<string>, problems: list<string>, observations: list<string>}
	 */
	private function provision_site( int $blog, int $network ): array {
		if ( ! is_multisite() ) {
			return self::report( $blog, $network, 'skipped', 'not_multisite' );
		}

		$context = SiteContext::capture();

		if ( null === $context ) {
			return self::report( $blog, $network, 'failed', 'context_unavailable' );
		}

		$fresh = get_site( $blog );

		if ( ! $fresh instanceof WP_Site || self::id( $fresh->blog_id ) !== $blog || self::id( $fresh->site_id ) !== $network ) {
			return self::report( $blog, $network, 'skipped', 'site_stale' );
		}

		if ( ! $this->network_active( $network ) ) {
			return self::report( $blog, $network, 'skipped', 'plugin_inactive' );
		}

		if ( ! $context->holds() ) {
			return self::report( $blog, $network, 'failed', 'context_changed' );
		}

		$run    = $context->run( $blog, fn ( Closure $intact ): SchemaResult|string => $this->install_in_target( $blog, $intact ) );
		$value  = $run['value'];
		$result = $value instanceof SchemaResult ? $value : null;

		if ( ! $run['restored'] ) {
			return self::report( $blog, $network, 'failed', 'context_restore_failed', $result );
		}

		if ( '' !== $run['reason'] ) {
			return self::report( $blog, $network, 'failed', $run['reason'] );
		}

		if ( 'site_uninitialized' === $value ) {
			return self::report( $blog, $network, 'skipped', 'site_uninitialized' );
		}

		if ( null === $result ) {
			return self::report( $blog, $network, 'failed', is_string( $value ) ? $value : 'no_result' );
		}

		return self::report( $blog, $network, $result->status, 'schema_result', $result );
	}

	/**
	 * Core's wpmu_drop_tables: the incoming list, plus this plugin's two exact table names for the site that is being deleted.
	 *
	 * @param array<int|string, mixed> $tables  Table names core is about to drop (kept as they are, in their order).
	 * @param int                      $site_id The site that is being deleted; core made it the current one.
	 * @return array<int|string, mixed>
	 */
	public function drop_tables( array $tables, int $site_id ): array {
		try {
			$own = $this->own_tables( $site_id );
		} catch ( Throwable ) {
			return $tables;
		}

		foreach ( $own as $name ) {
			if ( ! in_array( $name, $tables, true ) ) {
				$tables[] = $name;
			}
		}

		return $tables;
	}

	/**
	 * Whether this instance carries a usable plugin basename: a non-empty "segment/segment" path of plain characters, no dot-leading segment.
	 */
	private function usable(): bool {
		return strlen( $this->plugin ) <= 255 && 1 === preg_match( '#^[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$#D', $this->plugin );
	}

	/**
	 * Whether the exact plugin is network-active in this network (the option of THAT network, never the current one by assumption).
	 *
	 * @param int $network The network ID.
	 */
	private function network_active( int $network ): bool {
		if ( ! $this->usable() ) {
			return false;
		}

		$active = get_network_option( $network, 'active_sitewide_plugins', array() );

		return is_array( $active ) && isset( $active[ $this->plugin ] );
	}

	/**
	 * A raw site or network ID as a positive integer, or null: an int above zero, or a canonical decimal string (no sign, space or leading zero) within PHP_INT_MAX. A float, a bool or any other type is refused.
	 *
	 * @param mixed $raw The raw property of the WP_Site object.
	 */
	private static function id( mixed $raw ): ?int {
		if ( is_int( $raw ) ) {
			return $raw > 0 ? $raw : null;
		}

		if ( ! is_string( $raw ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $raw ) ) {
			return null;
		}

		$max = (string) PHP_INT_MAX;

		if ( strlen( $raw ) > strlen( $max ) || ( strlen( $raw ) === strlen( $max ) && strcmp( $raw, $max ) > 0 ) ) {
			return null;
		}

		return (int) $raw;
	}

	/**
	 * Asks whether core set the site up and runs the installer, inside the target context that SiteContext::run() proved (the target current and this call's own frame on
	 * the stack, so core's initialization probe does no switch of its own). The target and the owned stack are verified again between the two questions.
	 *
	 * @param int     $blog   The target site.
	 * @param Closure $intact Answers whether the target and the owned stack are still in place.
	 * @return SchemaResult|string The schema result, or a fixed word: site_uninitialized, context_unavailable or no_result.
	 */
	private function install_in_target( int $blog, Closure $intact ): SchemaResult|string {
		if ( true !== wp_is_site_initialized( $blog ) ) {
			return 'site_uninitialized';
		}

		if ( ! $intact() ) {
			return 'context_unavailable';
		}

		$answer = null === $this->install ? SchemaInstaller::for_current_site()->install() : ( $this->install )();

		return $answer instanceof SchemaResult ? $answer : 'no_result';
	}

	/**
	 * The two table names to add for a site that core is deleting, or none when the context cannot be established.
	 *
	 * @param int $site_id The site that is being deleted.
	 * @return list<string>
	 */
	private function own_tables( int $site_id ): array {
		global $wpdb;

		$db      = $wpdb;
		$context = SiteContext::capture();

		if ( $site_id < 1 || ! is_multisite() || ! $db instanceof wpdb || null === $context || get_current_blog_id() !== $site_id ) {
			return array();
		}

		$site = get_site( $site_id );

		if ( ! $site instanceof WP_Site || self::id( $site->blog_id ) !== $site_id ) {
			return array();
		}

		$network = self::id( $site->site_id );

		if ( null === $network || ! $this->network_active( $network ) ) {
			return array();
		}

		$prefix = $db->get_blog_prefix( $site_id );

		if ( ! is_string( $prefix ) || $prefix !== $db->prefix ) {
			return array();
		}

		try {
			$names = array();

			foreach ( OwnedData::registry()['tables'] as $entry ) {
				$name = $prefix . $entry;

				TableSpec::identifier( $name, 64 );

				$names[] = $name;
			}
		} catch ( InvalidArgumentException ) {
			return array();
		}

		// The lookups above are outside code: the answer only stands when they left the deleted site current, the stack as it was and the same database object with the same prefix.
		if ( ! $context->holds() || get_current_blog_id() !== $site_id || ( $GLOBALS['wpdb'] ?? null ) !== $db || $db->prefix !== $prefix ) {
			return array();
		}

		return $names;
	}

	/**
	 * Shapes one report: fixed words and codes only.
	 *
	 * @param int               $blog    The site (0 when its raw ID was not valid).
	 * @param int               $network The network (0 when its raw ID was not valid).
	 * @param string            $status  skipped, failed, or the status of the schema result.
	 * @param string            $reason  A fixed reason word.
	 * @param SchemaResult|null $result  The schema result, when the installer answered one.
	 * @return array{blog: int, network: int, status: string, reason: string, marker: string, changes: list<string>, problems: list<string>, observations: list<string>}
	 */
	private static function report( int $blog, int $network, string $status, string $reason, ?SchemaResult $result = null ): array {
		$codes = array(
			'marker'       => '',
			'changes'      => array(),
			'problems'     => array(),
			'observations' => array(),
		);

		if ( null !== $result ) {
			$codes = $result->to_array();
		}

		return array(
			'blog'         => $blog,
			'network'      => $network,
			'status'       => $status,
			'reason'       => $reason,
			'marker'       => $codes['marker'],
			'changes'      => $codes['changes'],
			'problems'     => $codes['problems'],
			'observations' => $codes['observations'],
		);
	}
}
