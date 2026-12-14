<?php
/**
 * The storage name of the technical module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use InvalidArgumentException;

/**
 * The one name the technical module stores something under: the option of its settings document. It is given by the one place that owns the list of stored names (the
 * register of owned data), so that uninstall deletes exactly what is written; nothing in the technical module names a row itself. The module keeps nothing in post meta
 * (the advanced robots directives of an object are fields of the SEO document the product already stores), nothing in a transient apart from the one-shot notices every admin
 * screen shares, and it schedules nothing.
 *
 * The constructor refuses a name that is not a plain product name.
 */
final class Names {

	/**
	 * Creates the names.
	 *
	 * @param string $settings_option The option of the settings document (versioned canonical JSON, autoloaded: its switch is read at every boot).
	 * @throws InvalidArgumentException When the name is not a plain product name.
	 */
	public function __construct( public readonly string $settings_option ) {
		if ( 1 !== preg_match( '/^magneroseo_[a-z0-9_]{1,50}$/D', $settings_option ) ) {
			throw new InvalidArgumentException( 'A storage name is not a plain product name.' );
		}
	}
}
