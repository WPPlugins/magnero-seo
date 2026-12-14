<?php
/**
 * Storage of the queue document with compare-and-swap writes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

/**
 * One stored text (the queue document) with atomic writes: create only when absent, replace only while it still equals what
 * the caller read. Two writers can therefore never both succeed from the same state.
 */
interface JobStore {

	/**
	 * The stored text, null when there is none.
	 *
	 * @phpstan-impure
	 */
	public function read(): ?string;

	/**
	 * Creates the text; false when one exists already.
	 *
	 * @param string $value Text to store.
	 *
	 * @phpstan-impure
	 */
	public function insert( string $value ): bool;

	/**
	 * Replaces the text only while it is exactly $expected.
	 *
	 * @param string $expected Text that must be stored right now.
	 * @param string $value    Replacement.
	 *
	 * @phpstan-impure
	 */
	public function replace( string $expected, string $value ): bool;

	/**
	 * Deletes the text only while it is exactly $expected.
	 *
	 * @param string $expected Text that must be stored right now.
	 *
	 * @phpstan-impure
	 */
	public function delete( string $expected ): bool;
}
