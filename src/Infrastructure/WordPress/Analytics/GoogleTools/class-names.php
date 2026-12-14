<?php
/**
 * The registered names the Google tools store their data under.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

/**
 * Six stored rows (option names) and one cron hook, all given by the code that composes the plugin and registered in the register of owned data there. Nothing in this family
 * writes a storage name: the names arrive here as plain strings and are only checked for their shape and for being six different names. No default exists, so a site where the
 * composition has not registered the names has no Google tools services at all (the facade is absent), never a service under an unregistered name.
 *
 * - settings: the switches, the key pairing, the schedules and the configured addresses (small);
 * - watchlist: the watched keywords (authored data);
 * - history: the snapshots of the watched keywords (derived data);
 * - results: the last URL Inspection and PageSpeed results (derived data);
 * - queue: the jobs, the lease, the budgets and the cooldowns (working data);
 * - key: the encrypted PageSpeed API key (a secret row of the credential store, one row of its own; the store only takes the name of a row of the plugin, so this name has to begin with the
 *   plugin's prefix and of() refuses one that does not, rather than letting the construction of the services throw).
 *
 * Registration is the caller's work and is not done here: the six rows and the cron hook have to be listed in the register of owned data, the cron hook has to be hooked to the run (Worker::on_tick()), and
 * the uninstaller has to delete them by their exact names.
 */
final class Names {

	/**
	 * Creates the value; use of().
	 *
	 * @param string $settings  The row of the settings.
	 * @param string $watchlist The row of the watchlist.
	 * @param string $history   The row of the history.
	 * @param string $results   The row of the results.
	 * @param string $queue     The row of the queue.
	 * @param string $key       The row of the encrypted key.
	 * @param string $cron      The cron hook of the run.
	 */
	private function __construct(
		public readonly string $settings,
		public readonly string $watchlist,
		public readonly string $history,
		public readonly string $results,
		public readonly string $queue,
		public readonly string $key,
		public readonly string $cron,
	) {
	}

	/**
	 * Makes the value; null when a name is not a plain lower case name of 6 to 64 characters or two of the six rows have the same name.
	 *
	 * @param array{settings: string, watchlist: string, history: string, results: string, queue: string, key: string} $rows The six rows.
	 * @param string                                                                                                   $cron The cron hook.
	 */
	public static function of( array $rows, string $cron ): ?self {
		$names = array( $rows['settings'], $rows['watchlist'], $rows['history'], $rows['results'], $rows['queue'], $rows['key'] );

		foreach ( array_merge( $names, array( $cron ) ) as $name ) {
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{5,63}$/D', $name ) ) {
				return null;
			}
		}

		// The credential store only takes the name of a row of the plugin: it is refused here, so that building the services can never throw.
		return count( array_unique( $names ) ) === count( $names ) && ! in_array( $cron, $names, true ) && str_starts_with( $rows['key'], 'magneroseo_' )
			? new self( $rows['settings'], $rows['watchlist'], $rows['history'], $rows['results'], $rows['queue'], $rows['key'], $cron )
			: null;
	}
}
