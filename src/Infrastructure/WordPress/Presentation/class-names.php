<?php
/**
 * The storage name of the public SEO projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use InvalidArgumentException;

/**
 * The one name the public SEO projection stores something under: the option of its settings document. It is given by the one place that owns the list of stored names (the register of
 * owned data), so that uninstall deletes exactly what is written; nothing in the projection names a row itself. The projection keeps nothing in post meta, nothing in a transient, no
 * cache and no queue, and it schedules nothing: a per-request memo is the only state, and it lives in memory for one request.
 *
 * The constructor refuses a name that is not a plain product name.
 */
final class Names {

	/**
	 * Creates the names.
	 *
	 * @param string $settings_option The option of the settings document (versioned canonical JSON, autoloaded: its switches are read at every boot).
	 * @throws InvalidArgumentException When the name is not a plain product name.
	 */
	public function __construct( public readonly string $settings_option ) {
		if ( 1 !== preg_match( '/^magneroseo_[a-z0-9_]{1,50}$/D', $settings_option ) ) {
			throw new InvalidArgumentException( 'A storage name is not a plain product name.' );
		}
	}
}
