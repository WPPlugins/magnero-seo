<?php
/**
 * Non-blocking admission of one new path into the 404 table.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\NotFound;

use Closure;
use MagneroSEO\Domain\Migration\Lock;
use MagneroSEO\Domain\Migration\LockStore;
use Throwable;

/**
 * The turnstile that serializes the admission of new paths into the 404 table: the migration lock (Lock) over a store of its own
 * (AdmissionLockStore, one option row, atomic statements). enter() tries once and answers false at once when another request holds a live lock, so a
 * public request never waits or retries; leave() releases only this request's own value; a crashed holder expires after Lock::TTL seconds.
 * One lock at a time: a second enter() before leave() answers false.
 */
final class Admission {

	/**
	 * The lock held between enter() and leave(), null while none is.
	 *
	 * @var Lock|null
	 */
	private ?Lock $held = null;

	/**
	 * Creates the turnstile.
	 *
	 * @param LockStore    $store The storage of the lock value.
	 * @param Closure|null $clock Gives the current Unix time; null for time().
	 */
	public function __construct( private readonly LockStore $store, private readonly ?Closure $clock = null ) {
	}

	/**
	 * An admission over the real lock row of this site.
	 */
	public static function for_current_site(): self {
		return new self( new AdmissionLockStore() );
	}

	/**
	 * Tries to take the lock once, without waiting. False when another request holds a live one or when anything fails.
	 */
	public function enter(): bool {
		if ( null !== $this->held ) {
			return false;
		}

		try {
			$lock  = new Lock( $this->store, bin2hex( random_bytes( 16 ) ) );
			$taken = $lock->acquire( null === $this->clock ? time() : ( $this->clock )() );
		} catch ( Throwable ) {
			return false;
		}

		if ( $taken ) {
			$this->held = $lock;
		}

		return $taken;
	}

	/**
	 * Gives the lock back (only the request's own value is deleted); does nothing when none is held.
	 */
	public function leave(): void {
		$lock       = $this->held;
		$this->held = null;

		if ( null === $lock ) {
			return;
		}

		try {
			$lock->release();
		} catch ( Throwable ) {
			// A lock that cannot be released expires by itself.
			return;
		}
	}
}
