<?php
/**
 * Uninstall retention rule.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * The uninstall retention rule, kept apart from WordPress so the service and its tests agree: data is
 * kept unless a current settings document says, with an exact boolean true, that it may be deleted.
 *
 * A missing, damaged, unversioned or newer settings document never opts in: its flag, if any, is not a
 * value this build can vouch for, and keeping data is the safe reading.
 */
final class Retention {

	/**
	 * Whether the stored settings document opts in to deleting data on uninstall.
	 *
	 * @param mixed $raw_settings Raw stored settings value, any type.
	 */
	public static function delete_on_uninstall( mixed $raw_settings ): bool {
		return is_array( $raw_settings )
			&& ( $raw_settings['version'] ?? null ) === Settings::VERSION
			&& ( $raw_settings['delete_data_on_uninstall'] ?? false ) === true;
	}
}
