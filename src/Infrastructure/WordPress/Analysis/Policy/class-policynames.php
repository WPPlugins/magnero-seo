<?php
/**
 * The storage name of the analysis policy.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Policy;

use InvalidArgumentException;

/**
 * The exact option name of the analysis policy document. It is given by the one place that owns the list of stored names (the register of owned data), so that the
 * uninstall deletes exactly what is written; nothing here names a row itself. Without it the policy cannot be stored: the service reads the defaults and refuses every change
 * as "unavailable" instead of pretending that something was saved (see PolicyService).
 */
final class PolicyNames {

	/**
	 * Creates the names.
	 *
	 * @param string $option Option of the policy document (a non-autoloaded option).
	 * @throws InvalidArgumentException When the name is not a plain product option name.
	 */
	public function __construct( public readonly string $option ) {
		if ( 1 !== preg_match( '/^magneroseo_[a-z0-9_]{1,50}$/D', $option ) ) {
			throw new InvalidArgumentException( 'The policy option is not a plain product name.' );
		}
	}
}
