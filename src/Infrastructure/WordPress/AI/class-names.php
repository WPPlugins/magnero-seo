<?php
/**
 * The registered names the AI suggestions store their data under.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI;

/**
 * Four stored rows (option names), all given by the code that composes the plugin and registered in the register of owned data there. Nothing in this family writes a storage name: the names arrive here as plain
 * strings and are only checked for their shape and for being four different names. No default exists, so a site where the composition has not registered the names has no AI services at all (the facade is absent), never
 * a service under an unregistered name. The family keeps no cron event, no table, no post meta, no user meta and no cookie.
 *
 * - settings: the switch, the model, the pairing of the stored key, the ceiling of an answer, the post types, the caps of the budget, the typed prices and the days a draft is kept (authored data; small, and autoloaded once it
 *   exists because the module switch is read at every boot);
 * - key: the encrypted API key (a secret row of the credential store, one row of its own; the store only takes the name of a row of the plugin, so this name has to begin with the plugin's prefix and of() refuses one that
 *   does not, rather than letting the construction of the services throw);
 * - drafts: the previews, the drafts and the batches (working data: no key, no request, no content of a page, only digests, words and validated suggestions);
 * - ledger: the account of the token budget (working data: words and numbers only).
 *
 * Registration is the caller's work and is not done here: the four rows have to be listed in the register of owned data, and the uninstaller has to delete them by their exact names.
 */
final class Names {

	/**
	 * Creates the value; use of().
	 *
	 * @param string $settings The row of the settings.
	 * @param string $key      The row of the encrypted API key.
	 * @param string $drafts   The row of the previews, drafts and batches.
	 * @param string $ledger   The row of the budget ledger.
	 */
	private function __construct(
		public readonly string $settings,
		public readonly string $key,
		public readonly string $drafts,
		public readonly string $ledger,
	) {
	}

	/**
	 * Makes the value; null when a name is not a plain lower case name of 6 to 64 characters, two of the names are the same, or the key row does not begin with "magneroseo_".
	 *
	 * @param string $settings The row of the settings.
	 * @param string $key      The row of the encrypted API key.
	 * @param string $drafts   The row of the previews, drafts and batches.
	 * @param string $ledger   The row of the budget ledger.
	 */
	public static function of( string $settings, string $key, string $drafts, string $ledger ): ?self {
		$names = array( $settings, $key, $drafts, $ledger );

		foreach ( $names as $name ) {
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{5,63}$/D', $name ) ) {
				return null;
			}
		}

		return count( array_unique( $names ) ) === count( $names ) && str_starts_with( $key, 'magneroseo_' ) ? new self( $settings, $key, $drafts, $ledger ) : null;
	}
}
