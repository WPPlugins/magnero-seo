<?php
/**
 * The queue lock in one option row.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

use MagneroSEO\Domain\Migration\LockStore;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * The single-owner queue lock ("<owner>|<expiry>", see Domain\Migration\Lock) as one non-autoloaded option row; every primitive is
 * one SQL statement on the unique option name.
 *
 * Without a frame (the default, and what every caller that does not hand one in keeps) it works on the ambient site exactly as before and never checks which site that is. A composition that has
 * already captured its site (the main site of a network) hands the store its frame as the second constructor argument: the store keeps its own copy of it (a pinned one stays bound to that site, a
 * closed one answers as in any other frame, forever, an unbound one binds by its own first use), reads no environment when it is made and never shares the instance with the caller or with a clone of the store.
 * A framed store asks the frame to enter before the statement and checks that it still holds after it; in any other frame a read says null and a write says false, and nothing is sent to the database.
 * A false after a statement is "cannot say", never a rollback: the row may have been changed in the site the statement ran in and stays there. The frame changes no value, name or compare-and-swap rule.
 */
final class QueueLockStore implements LockStore {

	/**
	 * The site frame of this instance: its own helper, never shared; null when the store is not framed. Assigned only when the store is made and when it is cloned (see __clone()), so it is not readonly.
	 *
	 * @var OptionRowFrame|null
	 */
	private ?OptionRowFrame $frame;

	/**
	 * Creates the store.
	 *
	 * @param string              $option Option name (from StorageNames).
	 * @param OptionRowFrame|null $frame  The frame of a composition that has already captured its site: the store works on its own copy of it, never on the instance itself. None keeps the unframed behaviour.
	 */
	public function __construct( private readonly string $option, ?OptionRowFrame $frame = null ) {
		$this->frame = null === $frame ? null : clone $frame;
	}

	/**
	 * A clone of a framed store gets its own helper, which keeps the frame of the original as it is now; it reads no environment. An unframed store has nothing to copy.
	 */
	public function __clone(): void {
		if ( null !== $this->frame ) {
			$this->frame = clone $this->frame;
		}
	}

	/**
	 * The stored lock value, null when there is none (with a frame also null when the frame is not the one of this store or moved during the read).
	 */
	public function read(): ?string {
		if ( null !== $this->frame ) {
			if ( null === $this->frame->enter() ) {
				return null;
			}

			$value = Rows::option( $this->option );

			return $this->frame->holds() ? $value : null;
		}

		return Rows::option( $this->option );
	}

	/**
	 * Creates the lock row; false when it exists (with a frame also false when the frame is not the one of this store or moved during the statement).
	 *
	 * @param string $value Lock value.
	 */
	public function insert( string $value ): bool {
		if ( null !== $this->frame ) {
			if ( null === $this->frame->enter() ) {
				return false;
			}

			$inserted = Rows::insert_option( $this->option, $value );

			return $inserted && $this->frame->holds();
		}

		return Rows::insert_option( $this->option, $value );
	}

	/**
	 * Replaces the value only while it is exactly $expected (with a frame also false when the frame is not the one of this store or moved during the statement).
	 *
	 * @param string $expected Value that must be stored right now.
	 * @param string $value    Replacement.
	 */
	public function replace( string $expected, string $value ): bool {
		if ( null !== $this->frame ) {
			if ( null === $this->frame->enter() ) {
				return false;
			}

			$replaced = Rows::replace_option( $this->option, $expected, $value );

			return $replaced && $this->frame->holds();
		}

		return Rows::replace_option( $this->option, $expected, $value );
	}

	/**
	 * Deletes the row only while it holds exactly $expected (with a frame also false when the frame is not the one of this store or moved during the statement).
	 *
	 * @param string $expected Value that must be stored right now.
	 */
	public function delete( string $expected ): bool {
		if ( null !== $this->frame ) {
			if ( null === $this->frame->enter() ) {
				return false;
			}

			$deleted = Rows::delete_option( $this->option, $expected );

			return $deleted && $this->frame->holds();
		}

		return Rows::delete_option( $this->option, $expected );
	}
}
