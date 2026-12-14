<?php
/**
 * Storage primitives of the migration lock.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Migration;

/**
 * The three atomic primitives the migration lock is built on. Each one is a single storage operation
 * (an insert that fails on an existing row, and updates/deletes conditioned on the exact current value), so
 * two callers can never both succeed for the same state.
 *
 * Every method talks to shared storage that other requests change at any time, so none of them is pure: two
 * calls with the same arguments may answer differently. The @phpstan-impure tags tell the static analysis so;
 * without them it would treat the second insert() of Lock::acquire() as unreachable.
 */
interface LockStore {

	/**
	 * The stored lock value, or null when there is none.
	 *
	 * @phpstan-impure
	 */
	public function read(): ?string;

	/**
	 * Creates the lock; false when a value already exists. Never overwrites.
	 *
	 * @param string $value Lock value to store.
	 *
	 * @phpstan-impure
	 */
	public function insert( string $value ): bool;

	/**
	 * Replaces $expected by $value; false when the stored value is not exactly $expected.
	 *
	 * @param string $expected Value that must be stored right now.
	 * @param string $value    Replacement value.
	 *
	 * @phpstan-impure
	 */
	public function replace( string $expected, string $value ): bool;

	/**
	 * Deletes the lock only while it holds exactly $expected; false otherwise.
	 *
	 * @param string $expected Value that must be stored right now.
	 *
	 * @phpstan-impure
	 */
	public function delete( string $expected ): bool;
}
