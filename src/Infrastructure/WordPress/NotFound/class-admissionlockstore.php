<?php
/**
 * Option row backed lock store of the 404 admission lock.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\NotFound;

use MagneroSEO\Domain\Migration\LockStore;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * The admission lock of the 404 monitor as one non-autoloaded option row (OwnedData::OPTION_NOTFOUND_ADMISSION_LOCK), the same kind of
 * store as the migration lock (OptionLockStore) with another key. Every primitive is a single SQL statement on the unique option_name
 * index (see Rows), which is what makes taking, taking over and releasing atomic.
 * Each primitive suppresses database error output only for its own call: contention may produce a driver deadlock.
 * SQL failures still return false/null, exceptions still reach Admission, and the caller's error setting is restored in finally.
 * No error text or lock value is logged; there is no retry.
 */
final class AdmissionLockStore implements LockStore {

	/**
	 * The stored lock value, or null when there is none.
	 */
	public function read(): ?string {
		global $wpdb;

		$previous = $wpdb->suppress_errors();

		try {
			return Rows::option( OwnedData::OPTION_NOTFOUND_ADMISSION_LOCK );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Creates the lock row; false when it already exists.
	 *
	 * @param string $value Lock value to store.
	 */
	public function insert( string $value ): bool {
		global $wpdb;

		$previous = $wpdb->suppress_errors();

		try {
			return Rows::insert_option( OwnedData::OPTION_NOTFOUND_ADMISSION_LOCK, $value );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Replaces the lock value only while it still equals the expected one.
	 *
	 * @param string $expected Value that must be stored right now.
	 * @param string $value    Replacement value.
	 */
	public function replace( string $expected, string $value ): bool {
		global $wpdb;

		$previous = $wpdb->suppress_errors();

		try {
			return Rows::replace_option( OwnedData::OPTION_NOTFOUND_ADMISSION_LOCK, $expected, $value );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Deletes the lock row only while it holds the expected value.
	 *
	 * @param string $expected Value that must be stored right now.
	 */
	public function delete( string $expected ): bool {
		global $wpdb;

		$previous = $wpdb->suppress_errors();

		try {
			return Rows::delete_option( OwnedData::OPTION_NOTFOUND_ADMISSION_LOCK, $expected );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}
}
