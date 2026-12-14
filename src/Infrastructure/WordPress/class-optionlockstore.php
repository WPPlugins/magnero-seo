<?php
/**
 * Option row backed migration lock store.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Migration\LockStore;
use MagneroSEO\Domain\OwnedData;

/**
 * The migration lock as one non-autoloaded option row. Every primitive is a single SQL statement on the
 * unique option_name index (see Rows), which is what makes taking, taking over and releasing atomic.
 *
 * One instance works in one site: the first use that finds a valid frame binds it (OptionRowFrame, which this instance alone owns; the constructor reads no environment), and in any other
 * frame, or when the frame moved during the statement, a read says null and a write says false. A false after a statement is "cannot say", never a rollback: the row may have been changed in
 * the site the statement ran in and stays there, and nothing here switches a site or cleans it up. Expiry does not delete a row by itself: a release that was denied may leave the row there even after it expired, and a later acquire may take it over by compare-and-swap on that exact value. The lock held by the Domain Lock is the caller's; this store
 * only refuses to follow the ambient site away from the one it began in. Known limits: see OptionRowFrame.
 */
final class OptionLockStore implements LockStore {

	/**
	 * The site frame of this instance. Assigned only when the store is made and when it is cloned (see __clone()), so it is not readonly.
	 *
	 * @var OptionRowFrame
	 */
	private OptionRowFrame $frame;

	/**
	 * Creates the store.
	 *
	 * @param OptionRowFrame|null $frame The frame of a composition that has already captured its site (pinned or closed): this store works on its own copy of it, never on the instance itself. None
	 *                                   gives the store a lazy helper of its own that binds at its first use. Neither case reads the environment here.
	 */
	public function __construct( ?OptionRowFrame $frame = null ) {
		$this->frame = null === $frame ? new OptionRowFrame() : clone $frame;
	}

	/**
	 * A clone gets its own helper, which keeps the frame of the original as it is now (a bound copy stays bound to the same site, an unbound copy binds by its own first use); it reads no environment and never shares the helper with the original.
	 */
	public function __clone(): void {
		$this->frame = clone $this->frame;
	}

	/**
	 * The stored lock value, or null when there is none (or when the frame is not the one of this instance, or moved during the read).
	 */
	public function read(): ?string {
		if ( null === $this->frame->enter() ) {
			return null;
		}

		$value = Rows::option( OwnedData::OPTION_MIGRATION_LOCK );

		return $this->frame->holds() ? $value : null;
	}

	/**
	 * Creates the lock row; false when it already exists (or when the frame is not the one of this instance, or moved during the statement).
	 *
	 * @param string $value Lock value to store.
	 */
	public function insert( string $value ): bool {
		if ( null === $this->frame->enter() ) {
			return false;
		}

		$inserted = Rows::insert_option( OwnedData::OPTION_MIGRATION_LOCK, $value );

		return $inserted && $this->frame->holds();
	}

	/**
	 * Replaces the lock value only while it still equals the expected one (false also when the frame is not the one of this instance, or moved during the statement).
	 *
	 * @param string $expected Value that must be stored right now.
	 * @param string $value    Replacement value.
	 */
	public function replace( string $expected, string $value ): bool {
		if ( null === $this->frame->enter() ) {
			return false;
		}

		$replaced = Rows::replace_option( OwnedData::OPTION_MIGRATION_LOCK, $expected, $value );

		return $replaced && $this->frame->holds();
	}

	/**
	 * Deletes the lock row only while it holds the expected value (false also when the frame is not the one of this instance, or moved during the statement).
	 *
	 * @param string $expected Value that must be stored right now.
	 */
	public function delete( string $expected ): bool {
		if ( null === $this->frame->enter() ) {
			return false;
		}

		$deleted = Rows::delete_option( OwnedData::OPTION_MIGRATION_LOCK, $expected );

		return $deleted && $this->frame->holds();
	}
}
