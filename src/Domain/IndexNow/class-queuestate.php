<?php
/**
 * The stored queue of IndexNow: the pages that wait, the batch a run has taken and what holds the sending back.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

/**
 * One immutable, versioned document of its own. It holds numbers and fixed words only: the IDs of the pages that wait (never an address, a title
 * or a text of a page), the lease of the run that took the head of the list, the retry state of that batch, the reason sending is stopped and a
 * few lifetime counters. Every change is a new value that the store writes by compare-and-swap on the exact stored text, so two writers never both
 * succeed from the same state.
 *
 *  - items: the waiting pages, oldest first, each once. At most Limits::MAX_PENDING: a page that does not fit is refused by add() and counted by
 *    the caller; nothing already waiting is ever swapped out.
 *  - lease: a run that takes a batch writes its token, the time the batch is its own until, how many pages it took (always the head of the list,
 *    because pages are only ever appended at the end) and a fingerprint of those pages. Only the holder of that token can settle the batch, only
 *    while the list still starts with the very pages it took and only under the epoch it was taken in. A run that crashed leaves a lease that
 *    simply expires; a later run takes the same head again (the notification is at-least-once, never exactly-once).
 *  - retry: the failed tries of the head batch, the earliest time of the next try and the fixed word of the last failure.
 *  - halt: sending is stopped because of something only a person can fix (the key is refused, the key file is not reachable); the pages stay. A
 *    manual retry, a new key or switching the module on again lifts it.
 *  - epoch: the epoch of the configuration the lease was taken under (see Config). A change of it makes every lease stale. It only ever moves
 *    forward: a writer that works under an older epoch than the one stored is a stale writer and changes nothing (with_epoch() ignores an epoch that is
 *    not newer).
 *  - generation: counts the changes that make a decision taken earlier about what to add stale (the queue was emptied, or the epoch moved). A run
 *    that decided to add pages while the generation was one number adds nothing when it finds another: nothing is added after a clear or a switch.
 *
 *  A lease says who owns a batch (owns(): the token, the epoch and the very pages) and until when (held(): the same and not expired). Settling a batch
 *  asks only for the first, because pages that really were sent are really done even if the lease ran out and nobody took the batch over; starting a
 *  send asks for the second, because a run whose lease ran out must not send what another run may be sending.
 *
 * Pure: no WordPress call, no clock (the time is an argument), no random (the token is an argument).
 */
final class QueueState {

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	public const ABSENT  = 'absent';
	public const CURRENT = 'current';
	public const NEWER   = 'newer';
	public const INVALID = 'invalid';

	/**
	 * Why no run can take a batch right now (block()): nothing waits, another run holds the head, the retry time has not come, sending is halted.
	 */
	public const CLAIMABLE = '';
	public const EMPTY     = 'empty';
	public const LEASED    = 'leased';
	public const NOT_DUE   = 'not_due';
	public const HALTED    = 'halted';

	/**
	 * The lifetime counters, in their stored order.
	 */
	public const TOTALS = array( 'received', 'verifying', 'failed', 'skipped', 'refused' );

	/**
	 * The largest counter value.
	 */
	private const MAX_COUNT = 2000000000;

	/**
	 * Creates the state from checked values.
	 *
	 * @param int                                                                           $revision   The revision, counting every change.
	 * @param int                                                                           $epoch      The epoch of the configuration.
	 * @param int                                                                           $generation The generation (see the class comment).
	 * @param array<int, int>                                                               $items      The waiting pages.
	 * @param array{t: string, u: int, n: int, h: string, e: int}|null                      $lease    The lease of the batch a run has taken.
	 * @param array{a: int, n: int, c: string}|null                                         $retry    The retry state of the head batch.
	 * @param array{c: string, at: int}|null                                                $halt     Why sending is stopped.
	 * @param array{received: int, verifying: int, failed: int, skipped: int, refused: int} $totals The lifetime counters.
	 *
	 * @phpstan-param list<int> $items
	 */
	private function __construct(
		public readonly int $revision,
		public readonly int $epoch,
		public readonly int $generation,
		public readonly array $items,
		public readonly ?array $lease,
		public readonly ?array $retry,
		public readonly ?array $halt,
		public readonly array $totals,
	) {
	}

	/**
	 * An empty queue under an epoch.
	 *
	 * @param int $epoch The epoch of the configuration.
	 */
	public static function defaults( int $epoch = 0 ): self {
		return new self(
			0,
			max( 0, $epoch ),
			0,
			array(),
			null,
			null,
			null,
			array(
				'received'  => 0,
				'verifying' => 0,
				'failed'    => 0,
				'skipped'   => 0,
				'refused'   => 0,
			)
		);
	}

	/**
	 * What a stored value is for this version.
	 *
	 * @param mixed $stored The stored value, null when nothing is stored.
	 * @return string One of ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( mixed $stored ): string {
		if ( null === $stored ) {
			return self::ABSENT;
		}

		if ( ! is_array( $stored ) || ! isset( $stored['version'] ) || ! is_int( $stored['version'] ) || $stored['version'] < 1 ) {
			return self::INVALID;
		}

		if ( $stored['version'] > self::VERSION ) {
			return self::NEWER;
		}

		return null === self::from_stored( $stored ) ? self::INVALID : self::CURRENT;
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'epoch', 'generation', 'items', 'lease', 'retry', 'halt', 'totals' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		$revision   = $stored['revision'];
		$epoch      = $stored['epoch'];
		$generation = $stored['generation'];
		$items      = self::items_of( $stored['items'] );
		$lease      = self::lease_of( $stored['lease'] );
		$retry      = self::retry_of( $stored['retry'] );
		$halt       = self::halt_of( $stored['halt'] );
		$totals     = self::totals_of( $stored['totals'] );

		if ( ! is_int( $revision ) || $revision < 0 || $revision > self::MAX_COUNT || ! is_int( $epoch ) || $epoch < 0 || $epoch > self::MAX_COUNT || ! is_int( $generation ) || $generation < 0 || $generation > self::MAX_COUNT ) {
			return null;
		}

		if ( null === $items || false === $lease || false === $retry || false === $halt || null === $totals ) {
			return null;
		}

		if ( null !== $lease && $lease['n'] > count( $items ) ) {
			return null;
		}

		return new self( $revision, $epoch, $generation, $items, $lease, $retry, $halt, $totals );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, epoch: int, generation: int, items: list<int>, lease: array{t: string, u: int, n: int, h: string, e: int}|null, retry: array{a: int, n: int, c: string}|null, halt: array{c: string, at: int}|null, totals: array{received: int, verifying: int, failed: int, skipped: int, refused: int}}
	 */
	public function to_array(): array {
		return array(
			'version'    => self::VERSION,
			'revision'   => $this->revision,
			'epoch'      => $this->epoch,
			'generation' => $this->generation,
			'items'      => $this->items,
			'lease'      => $this->lease,
			'retry'      => $this->retry,
			'halt'       => $this->halt,
			'totals'     => $this->totals,
		);
	}

	/**
	 * How many pages wait.
	 */
	public function pending(): int {
		return count( $this->items );
	}

	/**
	 * How many more pages fit.
	 */
	public function free(): int {
		return max( 0, Limits::MAX_PENDING - count( $this->items ) );
	}

	/**
	 * Whether the pages that wait fill the queue.
	 */
	public function is_full(): bool {
		return count( $this->items ) >= Limits::MAX_PENDING;
	}

	/**
	 * The first pages of the list.
	 *
	 * @param int $count How many.
	 * @return list<int>
	 */
	public function head( int $count ): array {
		return array_slice( $this->items, 0, max( 0, $count ) );
	}

	/**
	 * Appends pages that are not waiting yet, in the given order, as many as fit. Nothing that waits is moved or removed. A page that is already
	 * waiting is a duplicate; the rest that does not fit is over capacity. The caller counts both and says so.
	 *
	 * @param array<int, int> $ids The pages, positive whole numbers.
	 * @return array{state: self, added: int, duplicate: int, over_capacity: int}
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function add( array $ids ): array {
		$known     = array_flip( $this->items );
		$items     = $this->items;
		$added     = 0;
		$duplicate = 0;
		$over      = 0;

		foreach ( $ids as $id ) {
			if ( isset( $known[ $id ] ) ) {
				++$duplicate;

				continue;
			}

			if ( count( $items ) >= Limits::MAX_PENDING ) {
				++$over;

				continue;
			}

			$known[ $id ] = true;
			$items[]      = $id;
			++$added;
		}

		return array(
			'state'         => 0 === $added ? $this : $this->changed( array( 'items' => $items ) ),
			'added'         => $added,
			'duplicate'     => $duplicate,
			'over_capacity' => $over,
		);
	}

	/**
	 * Why no run can take a batch at this time, an empty text when one can.
	 *
	 * @param int $now The Unix time.
	 */
	public function block( int $now ): string {
		if ( array() === $this->items ) {
			return self::EMPTY;
		}

		if ( null !== $this->halt ) {
			return self::HALTED;
		}

		if ( null !== $this->lease && $this->lease['u'] > $now ) {
			return self::LEASED;
		}

		if ( null !== $this->retry && $this->retry['n'] > $now ) {
			return self::NOT_DUE;
		}

		return self::CLAIMABLE;
	}

	/**
	 * Takes the head of the list for one run. Null when nothing can be taken (see block()). A lease that expired is replaced.
	 *
	 * @param string $token The 32 lower-case hexadecimal characters that name this run.
	 * @param int    $now   The Unix time.
	 * @param int    $count The most pages to take.
	 */
	public function claim( string $token, int $now, int $count ): ?self {
		if ( self::CLAIMABLE !== $this->block( $now ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $token ) ) {
			return null;
		}

		$taken = min( max( 1, $count ), count( $this->items ) );

		return $this->changed(
			array(
				'lease' => array(
					't' => $token,
					'u' => $now + Limits::LEASE_SECONDS,
					'n' => $taken,
					'h' => self::fingerprint( $this->head( $taken ) ),
					'e' => $this->epoch,
				),
			)
		);
	}

	/**
	 * Whether a run owns the batch it took: its token is the lease, the lease was taken under this epoch and the list still starts with the very
	 * pages the lease names. The clock is not asked (see the class comment): this is the question of a run that settles a batch it has sent.
	 *
	 * @param string $token The token of the run.
	 */
	public function owns( string $token ): bool {
		$lease = $this->lease;

		if ( null === $lease || ! hash_equals( $lease['t'], $token ) || $lease['e'] !== $this->epoch || $lease['n'] > count( $this->items ) ) {
			return false;
		}

		return hash_equals( $lease['h'], self::fingerprint( $this->head( $lease['n'] ) ) );
	}

	/**
	 * The queue with the lease of the run still its own and still live, renewed when too little of it is left for a request: the question of a run
	 * that is about to send. Null when the run does not own the batch, or its lease has run out (another run may take it over any moment: nothing may
	 * be sent on it). The same state when at least RENEW_MARGIN seconds are left; otherwise a state whose lease runs LEASE_SECONDS from now.
	 *
	 * @param string $token The token of the run.
	 * @param int    $now   The Unix time.
	 */
	public function held( string $token, int $now ): ?self {
		$lease = $this->lease;

		if ( null === $lease || ! $this->owns( $token ) || $lease['u'] <= $now ) {
			return null;
		}

		if ( $lease['u'] - $now >= Limits::RENEW_MARGIN ) {
			return $this;
		}

		return $this->changed( array( 'lease' => array_merge( $lease, array( 'u' => $now + Limits::LEASE_SECONDS ) ) ) );
	}

	/**
	 * Settles a batch that ended well (or ended for good): the first $consumed pages leave the list, the lease, the retry state and the halt go,
	 * and the counters grow. Null when the run does not own the batch any more (a stale finish changes nothing).
	 *
	 * @param string             $token    The token of the run.
	 * @param int                $consumed How many pages of the head are done.
	 * @param array<string, int> $delta The growth of the counters, by name.
	 */
	public function finish( string $token, int $consumed, array $delta ): ?self {
		if ( ! $this->owns( $token ) || $consumed < 0 || $consumed > ( $this->lease['n'] ?? 0 ) ) {
			return null;
		}

		return $this->changed(
			array(
				'items'  => array_slice( $this->items, $consumed ),
				'lease'  => null,
				'retry'  => null,
				'halt'   => null,
				'totals' => $this->grown( $delta ),
			)
		);
	}

	/**
	 * Settles a batch that failed for a reason that may pass: the first $consumed pages leave the list, the lease goes and the retry state says
	 * how often the rest failed, when to try again and why.
	 *
	 * @param string             $token    The token of the run.
	 * @param int                $consumed How many pages of the head are done.
	 * @param array<string, int> $delta    The growth of the counters, by name.
	 * @param int                $attempts The failed tries of the rest of the batch, from 1.
	 * @param int                $next     The earliest Unix time of the next try.
	 * @param string             $code     The fixed word of the failure.
	 */
	public function defer( string $token, int $consumed, array $delta, int $attempts, int $next, string $code ): ?self {
		if ( ! $this->owns( $token ) || $consumed < 0 || $consumed > ( $this->lease['n'] ?? 0 ) || 1 !== preg_match( '/\A[a-z0-9_]{1,40}\z/', $code ) ) {
			return null;
		}

		return $this->changed(
			array(
				'items'  => array_slice( $this->items, $consumed ),
				'lease'  => null,
				'retry'  => array(
					'a' => max( 1, min( 1000, $attempts ) ),
					'n' => max( 0, $next ),
					'c' => $code,
				),
				'totals' => $this->grown( $delta ),
			)
		);
	}

	/**
	 * Settles a batch that cannot go on until a person acts: the first $consumed pages leave the list, the lease goes and sending is halted with
	 * a fixed word. The pages that are left stay.
	 *
	 * @param string             $token    The token of the run.
	 * @param int                $consumed How many pages of the head are done.
	 * @param array<string, int> $delta    The growth of the counters, by name.
	 * @param string             $code     The fixed word of the reason.
	 * @param int                $now      The Unix time.
	 */
	public function halt_with( string $token, int $consumed, array $delta, string $code, int $now ): ?self {
		if ( ! $this->owns( $token ) || $consumed < 0 || $consumed > ( $this->lease['n'] ?? 0 ) || 1 !== preg_match( '/\A[a-z0-9_]{1,40}\z/', $code ) ) {
			return null;
		}

		return $this->changed(
			array(
				'items'  => array_slice( $this->items, $consumed ),
				'lease'  => null,
				'retry'  => null,
				'halt'   => array(
					'c'  => $code,
					'at' => max( 0, $now ),
				),
				'totals' => $this->grown( $delta ),
			)
		);
	}

	/**
	 * Gives a batch back without any change of the list or the retry state (the run found it must not send).
	 *
	 * @param string $token The token of the run.
	 */
	public function release( string $token ): ?self {
		return $this->owns( $token ) ? $this->changed( array( 'lease' => null ) ) : null;
	}

	/**
	 * Lifts the halt and the retry wait, so that the next run may take the head at once. The lease is left as it is.
	 */
	public function retry_now(): self {
		return null === $this->halt && null === $this->retry ? $this : $this->changed(
			array(
				'retry' => null,
				'halt'  => null,
			)
		);
	}

	/**
	 * Takes every waiting page out and ends every lease, retry wait and halt. The epoch and the counters stay.
	 */
	public function cleared(): self {
		return $this->changed(
			array(
				'generation' => min( self::MAX_COUNT, $this->generation + 1 ),
				'items'      => array(),
				'lease'      => null,
				'retry'      => null,
				'halt'       => null,
			)
		);
	}

	/**
	 * The same pages under a newer epoch: the lease, the retry wait and the halt end (a run that took a batch under the old epoch can no longer
	 * settle it) and the generation moves. The waiting pages stay. An epoch that is not newer than the stored one changes nothing and gives the same
	 * state: the epoch never moves backwards, so a writer that still works under an old configuration cannot undo what a newer one did.
	 *
	 * @param int $epoch The new epoch of the configuration.
	 */
	public function with_epoch( int $epoch ): self {
		if ( $epoch <= $this->epoch ) {
			return $this;
		}

		return $this->changed(
			array(
				'epoch'      => min( self::MAX_COUNT, $epoch ),
				'generation' => min( self::MAX_COUNT, $this->generation + 1 ),
				'lease'      => null,
				'retry'      => null,
				'halt'       => null,
			)
		);
	}

	/**
	 * Counts pages that were refused because the queue was full.
	 *
	 * @param int $count How many.
	 */
	public function with_refused( int $count ): self {
		return $count < 1 ? $this : $this->changed( array( 'totals' => $this->grown( array( 'refused' => $count ) ) ) );
	}

	/**
	 * A fingerprint of a list of pages: 16 hexadecimal characters.
	 *
	 * @param array<int, int> $ids The pages.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public static function fingerprint( array $ids ): string {
		return substr( hash( 'sha256', implode( ',', $ids ) ), 0, 16 );
	}

	/**
	 * A copy with some fields replaced and the revision raised.
	 *
	 * @param array<string, mixed> $changes The fields by property name.
	 */
	private function changed( array $changes ): self {
		$fields = array_merge( get_object_vars( $this ), $changes );

		return new self(
			min( self::MAX_COUNT, $this->revision + 1 ),
			$fields['epoch'],
			$fields['generation'],
			$fields['items'],
			$fields['lease'],
			$fields['retry'],
			$fields['halt'],
			$fields['totals']
		);
	}

	/**
	 * The counters grown by a delta; an unknown name is ignored and no counter goes above its largest value.
	 *
	 * @param array<string, int> $delta The growth by name.
	 * @return array{received: int, verifying: int, failed: int, skipped: int, refused: int}
	 */
	private function grown( array $delta ): array {
		$totals = $this->totals;

		foreach ( self::TOTALS as $name ) {
			$totals[ $name ] = min( self::MAX_COUNT, $totals[ $name ] + max( 0, (int) ( $delta[ $name ] ?? 0 ) ) );
		}

		return $totals;
	}

	/**
	 * Reads the stored list of pages: positive whole numbers, each once, at most the capacity; null otherwise.
	 *
	 * @param mixed $value The stored value.
	 * @return list<int>|null
	 */
	private static function items_of( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > Limits::MAX_PENDING ) {
			return null;
		}

		$seen = array();

		foreach ( $value as $id ) {
			if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) ) {
				return null;
			}

			$seen[ $id ] = true;
		}

		return $value;
	}

	/**
	 * Reads the stored lease: null for none, false when it is not exactly a lease.
	 *
	 * @param mixed $value The stored value.
	 * @return array{t: string, u: int, n: int, h: string, e: int}|null|false
	 */
	private static function lease_of( mixed $value ): array|null|false {
		if ( null === $value ) {
			return null;
		}

		if ( ! is_array( $value ) || array( 't', 'u', 'n', 'h', 'e' ) !== array_keys( $value ) ) {
			return false;
		}

		if ( ! is_string( $value['t'] ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $value['t'] ) || ! is_string( $value['h'] ) || 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $value['h'] ) ) {
			return false;
		}

		if ( ! is_int( $value['u'] ) || $value['u'] < 0 || ! is_int( $value['n'] ) || $value['n'] < 1 || $value['n'] > Limits::MAX_PENDING || ! is_int( $value['e'] ) || $value['e'] < 0 ) {
			return false;
		}

		return array(
			't' => $value['t'],
			'u' => $value['u'],
			'n' => $value['n'],
			'h' => $value['h'],
			'e' => $value['e'],
		);
	}

	/**
	 * Reads the stored retry state: null for none, false when it is not exactly one.
	 *
	 * @param mixed $value The stored value.
	 * @return array{a: int, n: int, c: string}|null|false
	 */
	private static function retry_of( mixed $value ): array|null|false {
		if ( null === $value ) {
			return null;
		}

		if ( ! is_array( $value ) || array( 'a', 'n', 'c' ) !== array_keys( $value ) ) {
			return false;
		}

		if ( ! is_int( $value['a'] ) || $value['a'] < 1 || $value['a'] > 1000 || ! is_int( $value['n'] ) || $value['n'] < 0 || ! is_string( $value['c'] ) || 1 !== preg_match( '/\A[a-z0-9_]{1,40}\z/', $value['c'] ) ) {
			return false;
		}

		return array(
			'a' => $value['a'],
			'n' => $value['n'],
			'c' => $value['c'],
		);
	}

	/**
	 * Reads the stored halt: null for none, false when it is not exactly one.
	 *
	 * @param mixed $value The stored value.
	 * @return array{c: string, at: int}|null|false
	 */
	private static function halt_of( mixed $value ): array|null|false {
		if ( null === $value ) {
			return null;
		}

		if ( ! is_array( $value ) || array( 'c', 'at' ) !== array_keys( $value ) ) {
			return false;
		}

		if ( ! is_string( $value['c'] ) || 1 !== preg_match( '/\A[a-z0-9_]{1,40}\z/', $value['c'] ) || ! is_int( $value['at'] ) || $value['at'] < 0 ) {
			return false;
		}

		return array(
			'c'  => $value['c'],
			'at' => $value['at'],
		);
	}

	/**
	 * Reads the stored counters: exactly the known names, whole numbers from zero.
	 *
	 * @param mixed $value The stored value.
	 * @return array{received: int, verifying: int, failed: int, skipped: int, refused: int}|null
	 */
	private static function totals_of( mixed $value ): ?array {
		if ( ! is_array( $value ) || self::TOTALS !== array_keys( $value ) ) {
			return null;
		}

		foreach ( $value as $count ) {
			if ( ! is_int( $count ) || $count < 0 || $count > self::MAX_COUNT ) {
				return null;
			}
		}

		return array(
			'received'  => $value['received'],
			'verifying' => $value['verifying'],
			'failed'    => $value['failed'],
			'skipped'   => $value['skipped'],
			'refused'   => $value['refused'],
		);
	}
}
