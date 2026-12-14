<?php
/**
 * The core hooks of the network provisioning: network activation, a network administrator's visit, deactivation and the wake.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multisite\Provisioning;

use MagneroSEO\Admin\NetworkPanel;
use MagneroSEO\Domain\OwnedData;

/**
 * Connects the provisioning service to WordPress on a multisite network, and registers nothing on a single site.
 *
 * - activated_plugin (2 arguments): only for the exact plugin and only for a network-wide activation. Core writes active_sitewide_plugins BEFORE it fires this hook, so the service finds the activation
 *   already stored (it checks that the plugin is active in the current network, never assumes it) and starts the scan of the existing sites. The start is one queue job on the main site; there is no loop
 *   over the sites in this request. Core has checked the person who activated; this class checks nothing more and impersonates nobody (a command line activation starts as the system).
 * - update_site_option_active_sitewide_plugins (4 arguments): core fires it AFTER the option was written, also for a silent activation or deactivation (which the two hooks around it do not cover:
 *   deactivate_<plugin> and deactivated_plugin fire BEFORE the option is written). Only for the current network (the network ID the hook delivers must be the explicit current one, never one that
 *   was posted), only when both values are arrays and only when the exact plugin changed: absent to present starts the scan (a second start after activated_plugin finds the active job and changes
 *   nothing), present to absent cancels and clears the wake of the main site with the inactive state already stored, so that no wake is requested against the old one.
 * - admin_init: only in the NETWORK admin, never in an Ajax request, and only for a person who may manage network plugins (checked here, in this request): the service keeps the work in order (see
 *   Services::ensure()). A front end request, a site admin request and an unauthenticated request never reach it.
 * - deactivate_<plugin> (1 argument): only for a network-wide deactivation. It asks the queue to cancel and clears the wake of the main site while the stored activation still exists. That is all it
 *   claims: it does not clear the cron of the other families or of any other site and it is not the deactivation of the whole network (a separate task); a batch in flight finishes.
 * - the tick hook of the provisioning (no arguments): the wake of the main site. The service refuses a wrong or unknown main site and an inactive plugin and never creates a job from it.
 * - the network page (NetworkPanel): its menu and its form target.
 *
 * Registration reads no option and touches no queue: nothing runs on a front end request.
 */
final class Hooks {

	/**
	 * Whether the hooks were added in this request.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Creates the hooks of one plugin.
	 *
	 * @param string   $plugin   The already normalized exact plugin basename ("folder/file.php").
	 * @param Services $services The service; it holds no state between calls.
	 */
	public function __construct( private readonly string $plugin, private readonly Services $services ) {
	}

	/**
	 * Adds the hooks, once per request, on a multisite network only.
	 *
	 * @param string $file The main plugin file (__FILE__ of the entry point).
	 */
	public static function register( string $file ): void {
		if ( self::$registered || ! is_multisite() ) {
			return;
		}

		$plugin = plugin_basename( $file );

		if ( strlen( $plugin ) > 255 || 1 !== preg_match( '#^[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$#D', $plugin ) ) {
			return;
		}

		$services = new Services( $plugin );
		$hooks    = new self( $plugin, $services );

		add_action( 'activated_plugin', array( $hooks, 'activated' ), 10, 2 );
		add_action( 'update_site_option_active_sitewide_plugins', array( $hooks, 'activation_stored' ), 10, 4 );
		add_action( 'admin_init', array( $hooks, 'admin_init' ) );
		add_action( 'deactivate_' . $plugin, array( $hooks, 'deactivated' ), 10, 1 );
		add_action( OwnedData::CRON_NETWORK_PROVISION_TICK, array( $hooks, 'tick' ), 10, 0 );

		( new NetworkPanel( $services ) )->register();

		self::$registered = true;
	}

	/**
	 * Core's activated_plugin: a network-wide activation of this plugin starts the scan of the existing sites.
	 *
	 * @param string $plugin       The plugin that was activated.
	 * @param bool   $network_wide Whether it was activated for the whole network.
	 */
	public function activated( string $plugin, bool $network_wide = false ): void {
		if ( $plugin !== $this->plugin || true !== $network_wide ) {
			return;
		}

		$this->services->start();
	}

	/**
	 * Core's update_site_option_active_sitewide_plugins, after the option was written: a transition of this plugin in the CURRENT network starts the scan (activation) or cancels it (deactivation).
	 *
	 * @param mixed $option     The option name.
	 * @param mixed $value      The new value (plugin => time).
	 * @param mixed $old_value  The old value.
	 * @param mixed $network_id The network the option belongs to.
	 */
	public function activation_stored( mixed $option, mixed $value, mixed $old_value, mixed $network_id = null ): void {
		if ( 'active_sitewide_plugins' !== $option || ! is_array( $value ) || ! is_array( $old_value ) || ! is_int( $network_id ) || get_current_network_id() !== $network_id ) {
			return;
		}

		$now = isset( $value[ $this->plugin ] );

		if ( $now === isset( $old_value[ $this->plugin ] ) ) {
			return;
		}

		if ( $now ) {
			$this->services->start();

			return;
		}

		$this->services->cancel();
	}

	/**
	 * Core's admin_init: keeps the work in order on a visit of a network administrator.
	 */
	public function admin_init(): void {
		if ( ! is_network_admin() || wp_doing_ajax() || ! current_user_can( 'manage_network_plugins' ) ) {
			return;
		}

		$this->services->ensure();
	}

	/**
	 * Core's deactivate_<plugin>: a network-wide deactivation asks the queue to cancel and clears the wake of the main site.
	 *
	 * @param bool $network_wide Whether the plugin is deactivated for the whole network.
	 */
	public function deactivated( bool $network_wide = false ): void {
		if ( true !== $network_wide ) {
			return;
		}

		$this->services->cancel();
	}

	/**
	 * The wake of the provisioning: one bounded tick of the existing queue.
	 */
	public function tick(): void {
		$this->services->tick();
	}
}
