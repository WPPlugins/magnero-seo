<?php
/**
 * The registered names the notifications store their data under.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

/**
 * Four stored rows (option names) and one cron hook, all given by the code that composes the plugin and registered in the register of owned data there. Nothing in this family writes a storage name: the names
 * arrive here as plain strings and are only checked for their shape and for being five different names. No default exists, so a site where the composition has not registered the names has no notification services
 * at all (the facade is absent), never a service under an unregistered name.
 *
 * - settings: the switches, the schedule, the recipients and the pairing of the Slack webhook (authored data; small, and autoloaded once it exists because the module switch is read at every boot);
 * - outbox: the deliveries, their leases and the marks of what was already planned (working data);
 * - history: the settled deliveries (derived data: fixed words and counters only);
 * - key: the encrypted Slack webhook (a secret row of the credential store, one row of its own; the store only takes the name of a row of the plugin, so this name has to begin with the plugin's prefix and of()
 *   refuses one that does not, rather than letting the construction of the services throw);
 * - cron: the hook of the run.
 *
 * Registration is the caller's work and is not done here: the four rows and the cron hook have to be listed in the register of owned data, the cron hook has to be hooked to the run (Worker::tick()), and the
 * uninstaller has to delete them by their exact names.
 */
final class Names {

	/**
	 * Creates the value; use of().
	 *
	 * @param string $settings The row of the settings.
	 * @param string $outbox   The row of the outbox.
	 * @param string $history  The row of the history.
	 * @param string $key      The row of the encrypted webhook.
	 * @param string $cron     The cron hook of the run.
	 */
	private function __construct(
		public readonly string $settings,
		public readonly string $outbox,
		public readonly string $history,
		public readonly string $key,
		public readonly string $cron,
	) {
	}

	/**
	 * Makes the value; null when a name is not a plain lower case name of 6 to 64 characters, two of the four rows have the same name, the hook is one of them, or the key row does not begin with "magneroseo_".
	 *
	 * @param array{settings: string, outbox: string, history: string, key: string} $rows The four rows.
	 * @param string                                                                $cron The cron hook.
	 */
	public static function of( array $rows, string $cron ): ?self {
		$names = array( $rows['settings'], $rows['outbox'], $rows['history'], $rows['key'] );

		foreach ( array_merge( $names, array( $cron ) ) as $name ) {
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{5,63}$/D', $name ) ) {
				return null;
			}
		}

		return count( array_unique( $names ) ) === count( $names ) && ! in_array( $cron, $names, true ) && str_starts_with( $rows['key'], 'magneroseo_' )
			? new self( $rows['settings'], $rows['outbox'], $rows['history'], $rows['key'], $cron )
			: null;
	}
}
