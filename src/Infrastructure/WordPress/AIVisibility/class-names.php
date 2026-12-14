<?php
/**
 * The registered names the AI visibility family stores its data under.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AIVisibility;

/**
 * Two stored rows (option names), both given by the code that composes the plugin and registered in the register of owned data there. Nothing in this family writes a storage name: the names arrive here as plain strings
 * and are only checked for their shape and for being two different names. No default exists, so a site where the composition has not registered the names has no AI visibility services at all (the facade is absent),
 * never a service under an unregistered name. The family keeps no cron event, no table, no post meta, no user meta, no cookie and no file (the guide is virtual: nothing is written to the web root).
 *
 * - settings: the module switch, the guide (its switch, title, summary and groups) and the sampling choices (brand names, prompts, ceiling of an answer, days kept); authored data, small, and autoloaded once it exists because
 *   the module switch is read at every boot and the guide's address at every front end request;
 * - samples: the previews that wait for a consent and the samples that were taken (working data: no key, no request; the prompt as it was sent and the answer as plain text).
 *
 * Registration is the caller's work and is not done here: the two rows have to be listed in the register of owned data, and the uninstaller has to delete them by their exact names.
 */
final class Names {

	/**
	 * Creates the value; use of().
	 *
	 * @param string $settings The row of the settings.
	 * @param string $samples  The row of the previews and the samples.
	 */
	private function __construct(
		public readonly string $settings,
		public readonly string $samples,
	) {
	}

	/**
	 * Makes the value; null when a name is not a plain lower case name of 6 to 64 characters or the two names are the same.
	 *
	 * @param string $settings The row of the settings.
	 * @param string $samples  The row of the previews and the samples.
	 */
	public static function of( string $settings, string $samples ): ?self {
		foreach ( array( $settings, $samples ) as $name ) {
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{5,63}$/D', $name ) ) {
				return null;
			}
		}

		return $settings === $samples ? null : new self( $settings, $samples );
	}
}
