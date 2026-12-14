<?php
/**
 * The registered name the visitor measurement stores its settings under.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Tracking;

/**
 * One stored row (an option name) that the code composing the plugin registers in the register of owned data: the settings (the module switch and the typed part of each provider; small and
 * autoloaded once it exists, because the module switch is read at every boot and the bootstrap of a page at every front end request). Nothing in this family writes a storage name: the name arrives here as a plain string
 * and is only checked for its shape. No default exists, so a site where the composition has not registered the name has no measurement services at all (the facade is absent), never a service under an unregistered name.
 * The family keeps nothing else: no cron event, no table, no secret, no cookie of its own and no per-visitor row.
 *
 * Registration is the caller's work and is not done here: the row has to be listed in the register of owned data (autoloaded), and the uninstaller has to delete it by its exact name.
 */
final class Names {

	/**
	 * Creates the value; use of().
	 *
	 * @param string $settings The row of the settings.
	 */
	private function __construct( public readonly string $settings ) {
	}

	/**
	 * Makes the value; null when the name is not a plain lower case name of 6 to 64 characters.
	 *
	 * @param string $settings The row of the settings.
	 */
	public static function of( string $settings ): ?self {
		return 1 === preg_match( '/^[a-z][a-z0-9_]{5,63}$/D', $settings ) ? new self( $settings ) : null;
	}
}
