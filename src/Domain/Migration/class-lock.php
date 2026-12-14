<?php
/**
 * Single owner lock with an expiry.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Migration;

/**
 * A single-owner lock with an expiry. The value is "<owner>|<expiry timestamp>"; the owner is a random token
 * of this run, so an owner can only ever release the very value it wrote.
 *
 * - A live lock (expiry in the future) is never taken: acquire() answers false and nothing is written.
 * - An expired or unreadable lock is taken over with a compare-and-swap on that exact value, so when two
 *   callers race for a stale lock exactly one wins.
 * - release() deletes only the caller's own value. A run that overran its expiry and lost the lock to
 *   somebody else leaves the new owner's lock alone.
 * - owns() asks the store, so a run notices a takeover before it writes anything more.
 */
final class Lock {

	/**
	 * Seconds a lock stays live. A batch is at most a hundred small writes; this is far above that and short
	 * enough that a crashed run does not block the next one for long.
	 */
	public const TTL = 120;

	/**
	 * The value this instance wrote, null while it holds no lock.
	 *
	 * @var string|null
	 */
	private ?string $held = null;

	/**
	 * Creates a lock handle.
	 *
	 * @param LockStore $store Storage of the lock value.
	 * @param string    $owner Random owner token of this run.
	 */
	public function __construct( private readonly LockStore $store, private readonly string $owner ) {
	}

	/**
	 * Whether the string is a valid owner token (32 lowercase hex characters).
	 *
	 * @param string $owner Candidate owner token.
	 */
	public static function is_owner_token( string $owner ): bool {
		return preg_match( '/^[0-9a-f]{32}$/', $owner ) === 1;
	}

	/**
	 * Tries to take the lock; false when somebody else holds a live one.
	 *
	 * @param int $now Current Unix time.
	 */
	public function acquire( int $now ): bool {
		if ( null !== $this->held || ! self::is_owner_token( $this->owner ) ) {
			return false;
		}

		$value = self::format( $this->owner, $now + self::TTL );

		if ( $this->store->insert( $value ) ) {
			$this->held = $value;

			return true;
		}

		$current = $this->store->read();

		if ( null === $current ) {
			// The holder let go between our insert and our read: one more try, no loop.
			if ( $this->store->insert( $value ) ) {
				$this->held = $value;

				return true;
			}

			return false;
		}

		$expiry = self::expiry( $current );

		if ( null !== $expiry && $expiry > $now ) {
			return false;
		}

		// Expired, or not a lock value this build wrote: replace exactly that value, so one contender wins.
		if ( $this->store->replace( $current, $value ) ) {
			$this->held = $value;

			return true;
		}

		return false;
	}

	/**
	 * Whether this instance holds the lock and it has not expired at $now.
	 *
	 * @param int $now Current Unix time.
	 */
	public function held_at( int $now ): bool {
		if ( null === $this->held ) {
			return false;
		}

		$expiry = self::expiry( $this->held );

		return null !== $expiry && $expiry > $now;
	}

	/**
	 * Whether the lock is ours *right now*: held locally, not expired at $now, and the store still holds exactly
	 * our value. The local expiry alone is not enough: after a takeover the store holds somebody else's value
	 * while our own copy still looks fine. Every write of a run is preceded by this check.
	 *
	 * @param int $now Current Unix time.
	 */
	public function owns( int $now ): bool {
		return $this->held_at( $now ) && $this->store->read() === $this->held;
	}

	/**
	 * Gives the lock back. False when nothing was held, or when the lock no longer holds our value.
	 */
	public function release(): bool {
		if ( null === $this->held ) {
			return false;
		}

		$held       = $this->held;
		$this->held = null;

		return $this->store->delete( $held );
	}

	/**
	 * Builds the stored lock value.
	 *
	 * @param string $owner  Owner token.
	 * @param int    $expiry Expiry as a Unix timestamp.
	 */
	public static function format( string $owner, int $expiry ): string {
		return $owner . '|' . $expiry;
	}

	/**
	 * The expiry timestamp of a lock value, or null when it is not in the lock format.
	 *
	 * @param string $value Stored lock value.
	 */
	public static function expiry( string $value ): ?int {
		if ( preg_match( '/^[0-9a-f]{32}\|([0-9]{1,12})$/', $value, $match ) !== 1 ) {
			return null;
		}

		return (int) $match[1];
	}
}
