<?php
/**
 * The stored queue of the link checker: the candidates that wait, the run that owns the queue and the target it is working on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

use Closure;

/**
 * One immutable, versioned document of its own. It holds numbers, hashes, host names and fixed words only (never a title or a text of a page, never a
 * body, never a message of another server); the address of a candidate is NOT stored here: it is derived again from the source post when the candidate
 * is checked, so a source that changed simply loses its candidates (the hash no longer matches). Every change is a new value that the store writes by
 * compare-and-swap on the exact stored text, so two writers never both succeed from the same state.
 *
 *  - items: the waiting candidates, in the order they were queued, each source post and address once (at most Limits::QUEUE_ITEMS). A candidate has the
 *    source post (p), the key of the address (k), the hash of the source it was found in (sh), the person who queued it and whose rights it is checked
 *    under (o), where it came from (i: p = posts named by a person, s = a step of the site scan, r = a recheck), the host of the address now (h), the
 *    failed tries (a), the earliest Unix time it may be tried (n), the fixed word of the last failure (c), the method it needs (m: H = HEAD, G = GET after
 *    a server that does not support HEAD) and the redirect chain in progress (x: the address to ask next and the requests done, each with its status, its
 *    address for display and its key), null for none.
 *  - run: the one run that owns the queue (a token, the time its lease ends, the epoch it started under) and, while it works on a candidate, which one
 *    (k): that is the per-target lease. Only the holder of the token can settle the candidate, only under the epoch it started in and only while the
 *    candidate is the one the lease names. A run that crashed leaves a lease that simply ends; the candidate is then tried again (at-least-once, never
 *    exactly-once: a request that was in flight may have been answered).
 *  - halt: the checker is stopped (a person cancelled, or something only a person can fix happened); the candidates stay. Resuming lifts it.
 *  - epoch: the epoch of the configuration the run started under (see Config). It only ever moves forward.
 *  - generation: counts the changes that make a decision taken earlier about what to add stale (the queue was emptied, or the epoch moved).
 *  - intake: a short summary of the last time candidates were queued, so that a refusal or a partial scan is still visible afterwards.
 *  - totals: lifetime counters.
 *
 * Pure: no WordPress call, no clock (the time is an argument), no random (the token is an argument).
 */
final class QueueState implements Document {

	use Versioned;

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	/**
	 * Why no run can take work right now (block()): nothing waits, the checker is stopped, another run owns the queue, nothing is due yet.
	 */
	public const CLAIMABLE = '';
	public const EMPTY     = 'empty';
	public const HALTED    = 'halted';
	public const LEASED    = 'leased';
	public const NOT_DUE   = 'not_due';

	/**
	 * Where a candidate came from.
	 */
	public const FROM_POSTS   = 'p';
	public const FROM_SCAN    = 's';
	public const FROM_RECHECK = 'r';

	/**
	 * The lifetime counters, in their stored order.
	 */
	public const TOTALS = array( 'queued', 'checked', 'retried', 'discarded', 'refused' );

	/**
	 * The keys of a candidate, in their stored order.
	 */
	private const ITEM_KEYS = array( 'p', 'k', 'sh', 'o', 'i', 'h', 'a', 'n', 'c', 'm', 'x' );

	/**
	 * The keys of the summary of the last intake, in their stored order.
	 */
	private const INTAKE_KEYS = array( 't', 's', 'n', 'q', 'd', 'f', 'x', 'r' );

	/**
	 * The largest counter value.
	 */
	private const MAX_COUNT = 2000000000;

	/**
	 * Creates the state from checked values.
	 *
	 * @param int                        $revision   The revision, counting every change.
	 * @param int                        $epoch      The epoch of the configuration.
	 * @param int                        $generation The generation (see the class comment).
	 * @param array<string, mixed>|null  $run        The run that owns the queue.
	 * @param array<string, mixed>|null  $halt       Why the checker is stopped.
	 * @param list<array<string, mixed>> $items      The waiting candidates.
	 * @param array<string, mixed>|null  $intake     The summary of the last intake.
	 * @param array<string, int>         $totals     The lifetime counters.
	 * @phpstan-param array{t: string, u: int, e: int, k: array{p: int, k: string}|null}|null $run
	 * @phpstan-param array{c: string, at: int}|null $halt
	 * @phpstan-param array{queued: int, checked: int, retried: int, discarded: int, refused: int} $totals
	 */
	private function __construct(
		public readonly int $revision,
		public readonly int $epoch,
		public readonly int $generation,
		public readonly ?array $run,
		public readonly ?array $halt,
		public readonly array $items,
		public readonly ?array $intake,
		public readonly array $totals,
	) {
	}

	/**
	 * An empty queue.
	 */
	public static function defaults(): self {
		return new self(
			0,
			0,
			0,
			null,
			null,
			array(),
			null,
			array(
				'queued'    => 0,
				'checked'   => 0,
				'retried'   => 0,
				'discarded' => 0,
				'refused'   => 0,
			)
		);
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'epoch', 'generation', 'run', 'halt', 'items', 'intake', 'totals' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		foreach ( array( 'revision', 'epoch', 'generation' ) as $counter ) {
			if ( ! is_int( $stored[ $counter ] ) || $stored[ $counter ] < 0 || $stored[ $counter ] > self::MAX_COUNT ) {
				return null;
			}
		}

		$items  = self::items_of( $stored['items'] );
		$run    = self::run_of( $stored['run'] );
		$halt   = self::halt_of( $stored['halt'] );
		$intake = self::intake_of( $stored['intake'] );
		$totals = self::totals_of( $stored['totals'] );

		if ( null === $items || false === $run || false === $halt || false === $intake || null === $totals ) {
			return null;
		}

		// A lease that names a candidate that is not in the list is a damaged document: the changes of this class never leave one.
		if ( null !== $run && null !== $run['k'] && null === self::position_in( $items, $run['k']['p'], $run['k']['k'] ) ) {
			return null;
		}

		return new self( $stored['revision'], $stored['epoch'], $stored['generation'], $run, $halt, $items, $intake, $totals );
	}

	/**
	 * The stored document.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'    => self::VERSION,
			'revision'   => $this->revision,
			'epoch'      => $this->epoch,
			'generation' => $this->generation,
			'run'        => $this->run,
			'halt'       => $this->halt,
			'items'      => $this->items,
			'intake'     => $this->intake,
			'totals'     => $this->totals,
		);
	}

	/**
	 * A new candidate, due at the given time.
	 *
	 * @param int    $post_id The source post.
	 * @param string $key     The key of the address (Target::key()).
	 * @param string $hash    The hash of the source.
	 * @param int    $actor   The person the candidate is queued for.
	 * @param string $origin  One of FROM_POSTS, FROM_SCAN, FROM_RECHECK.
	 * @param string $host    The host of the address.
	 * @param int    $due     The Unix time it may be tried from.
	 * @return array<string, mixed>
	 */
	public static function new_item( int $post_id, string $key, string $hash, int $actor, string $origin, string $host, int $due ): array {
		return array(
			'p'  => $post_id,
			'k'  => $key,
			'sh' => $hash,
			'o'  => $actor,
			'i'  => $origin,
			'h'  => $host,
			'a'  => 0,
			'n'  => max( 0, $due ),
			'c'  => '',
			'm'  => 'H',
			'x'  => null,
		);
	}

	/**
	 * The summary of an intake: when, where from, how many sources were looked at, how many candidates were queued, how many were already waiting, how many
	 * were refused because the queue or the history was full, how many sources were only partly read, and the refusals by fixed word (at most twelve).
	 *
	 * @param int                $now      The Unix time.
	 * @param string             $origin   One of FROM_POSTS, FROM_SCAN, FROM_RECHECK.
	 * @param int                $sources  Sources looked at.
	 * @param int                $queued   Candidates queued.
	 * @param int                $waiting  Candidates already waiting.
	 * @param int                $full     Candidates refused for lack of room.
	 * @param int                $partial  Sources read only in part.
	 * @param array<string, int> $refusals Refusals by word.
	 * @return array<string, mixed>
	 */
	public static function summary( int $now, string $origin, int $sources, int $queued, int $waiting, int $full, int $partial, array $refusals ): array {
		$pairs = array();

		foreach ( $refusals as $word => $count ) {
			if ( Reason::is_word( (string) $word ) && $count > 0 ) {
				$pairs[] = array( (string) $word, min( self::MAX_COUNT, $count ) );
			}
		}

		return array(
			't' => max( 0, $now ),
			's' => $origin,
			'n' => min( self::MAX_COUNT, max( 0, $sources ) ),
			'q' => min( self::MAX_COUNT, max( 0, $queued ) ),
			'd' => min( self::MAX_COUNT, max( 0, $waiting ) ),
			'f' => min( self::MAX_COUNT, max( 0, $full ) ),
			'x' => min( self::MAX_COUNT, max( 0, $partial ) ),
			'r' => array_slice( $pairs, 0, 12 ),
		);
	}

	/**
	 * How many candidates wait.
	 */
	public function pending(): int {
		return count( $this->items );
	}

	/**
	 * How many more candidates fit.
	 */
	public function free(): int {
		return max( 0, Limits::QUEUE_ITEMS - count( $this->items ) );
	}

	/**
	 * How many candidates hold a redirect chain in progress.
	 */
	public function chains(): int {
		$count = 0;

		foreach ( $this->items as $item ) {
			if ( null !== $item['x'] ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Whether one more candidate may hold a redirect chain in progress.
	 */
	public function can_chain(): bool {
		return $this->chains() < Limits::CHAINS_IN_PROGRESS;
	}

	/**
	 * The candidate of a source post and an address key, null when it does not wait.
	 *
	 * @param int    $post_id The source post.
	 * @param string $key     The key of the address.
	 * @return array<string, mixed>|null
	 */
	public function item( int $post_id, string $key ): ?array {
		$at = self::position_in( $this->items, $post_id, $key );

		return null === $at ? null : $this->items[ $at ];
	}

	/**
	 * The candidate the run is working on now, null when it works on none.
	 *
	 * @return array<string, mixed>|null
	 */
	public function in_flight(): ?array {
		return null === $this->run || null === $this->run['k'] ? null : $this->item( $this->run['k']['p'], $this->run['k']['k'] );
	}

	/**
	 * The earliest time any candidate may be tried, null for an empty queue.
	 */
	public function next_due(): ?int {
		$due = null;

		foreach ( $this->items as $item ) {
			if ( null === $due || $item['n'] < $due ) {
				$due = $item['n'];
			}
		}

		return $due;
	}

	/**
	 * Adds candidates that do not wait yet, in the given order, as many as fit. A candidate that is already waiting for the same source is a duplicate; one
	 * that waits for an older state of the source is refreshed in place (new hash, new person, due now, tries reset) unless it is the one a run is working
	 * on. A candidate that does not fit in the queue, or for which the history of results would have no row left, is refused and counted by the caller;
	 * nothing that waits is ever swapped out.
	 *
	 * @param list<array<string, mixed>> $candidates  The candidates (see new_item()).
	 * @param array<string, true>        $rid_set     The identifiers of the rows the history has now (ResultState::rid_set()).
	 * @param int                        $result_free How many rows the history has room for now (ResultState::free()).
	 * @return array{state: self, added: int, duplicate: int, refreshed: int, over_queue: int, over_results: int}
	 */
	public function add( array $candidates, array $rid_set, int $result_free ): array {
		$items     = $this->items;
		$index     = array();
		$reserved  = 0;
		$added     = 0;
		$duplicate = 0;
		$refreshed = 0;
		$over_q    = 0;
		$over_r    = 0;
		$held      = null === $this->run ? null : $this->run['k'];

		foreach ( $items as $position => $item ) {
			$rid           = ResultState::rid( $item['p'], $item['k'] );
			$index[ $rid ] = $position;

			if ( ! isset( $rid_set[ $rid ] ) ) {
				++$reserved;
			}
		}

		$available = $result_free - $reserved;

		foreach ( $candidates as $item ) {
			$rid = ResultState::rid( $item['p'], $item['k'] );

			if ( isset( $index[ $rid ] ) ) {
				$current = $items[ $index[ $rid ] ];

				if ( ( null !== $held && $held['p'] === $item['p'] && $held['k'] === $item['k'] ) || $current['sh'] === $item['sh'] ) {
					++$duplicate;

					continue;
				}

				$items[ $index[ $rid ] ] = array_replace(
					$current,
					array(
						'sh' => $item['sh'],
						'o'  => $item['o'],
						'i'  => $item['i'],
						'h'  => $item['h'],
						'a'  => 0,
						'n'  => $item['n'],
						'c'  => '',
						'm'  => 'H',
						'x'  => null,
					)
				);
				++$refreshed;

				continue;
			}

			if ( count( $items ) >= Limits::QUEUE_ITEMS ) {
				++$over_q;

				continue;
			}

			$needs = isset( $rid_set[ $rid ] ) ? 0 : 1;

			if ( $needs > $available ) {
				++$over_r;

				continue;
			}

			$available    -= $needs;
			$index[ $rid ] = count( $items );
			$items[]       = $item;
			++$added;
		}

		$changed = $added + $refreshed > 0;

		return array(
			'state'        => $changed || $over_q + $over_r > 0 ? $this->changed(
				array(
					'items'  => $items,
					'totals' => $this->grown(
						array(
							'queued'  => $added,
							'refused' => $over_q + $over_r,
						)
					),
				)
			) : $this,
			'added'        => $added,
			'duplicate'    => $duplicate,
			'refreshed'    => $refreshed,
			'over_queue'   => $over_q,
			'over_results' => $over_r,
		);
	}

	/**
	 * Why no run can take work at this time, an empty text when one can.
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

		if ( null !== $this->run && $this->run['u'] > $now ) {
			return self::LEASED;
		}

		$due = $this->next_due();

		return null !== $due && $due > $now ? self::NOT_DUE : self::CLAIMABLE;
	}

	/**
	 * Takes the queue for one run. Null when nothing can be taken by a run: nothing waits, the checker is stopped or another run owns the queue. A lease
	 * that ended is replaced (the candidate it was working on is simply waiting again).
	 *
	 * @param string $token The 32 lower-case hexadecimal characters that name this run.
	 * @param int    $now   The Unix time.
	 */
	public function claim_run( string $token, int $now ): ?self {
		if ( array() === $this->items || null !== $this->halt || ( null !== $this->run && $this->run['u'] > $now ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $token ) ) {
			return null;
		}

		return $this->changed(
			array(
				'run' => array(
					't' => $token,
					'u' => $now + Limits::RUN_LEASE,
					'e' => $this->epoch,
					'k' => null,
				),
			)
		);
	}

	/**
	 * Whether a run owns the queue: its token is the lease and the lease was taken under this epoch. The clock is not asked: this is the question of a run
	 * that settles a request it has already made.
	 *
	 * @param string $token The token of the run.
	 */
	public function owns( string $token ): bool {
		return null !== $this->run && hash_equals( $this->run['t'], $token ) && $this->run['e'] === $this->epoch;
	}

	/**
	 * Whether the run still owns the candidate it works on: the queue is its own and the lease names exactly that candidate, which still waits.
	 *
	 * @param string $token   The token of the run.
	 * @param int    $post_id The source post.
	 * @param string $key     The key of the address.
	 */
	public function owns_item( string $token, int $post_id, string $key ): bool {
		return $this->owns( $token ) && null !== $this->run && null !== $this->run['k'] && $this->run['k']['p'] === $post_id && $this->run['k']['k'] === $key && null !== $this->item( $post_id, $key );
	}

	/**
	 * The queue with the lease of the run still its own and still live, renewed when too little of it is left for a request: the question of a run that is
	 * about to send. Null when the run does not own the queue, its lease ran out, or the checker is stopped. The same state when at least RENEW_MARGIN
	 * seconds are left; otherwise a state whose lease runs RUN_LEASE seconds from now.
	 *
	 * @param string $token The token of the run.
	 * @param int    $now   The Unix time.
	 */
	public function held( string $token, int $now ): ?self {
		$run = $this->run;

		if ( null === $run || ! $this->owns( $token ) || $run['u'] <= $now || null !== $this->halt ) {
			return null;
		}

		if ( $run['u'] - $now >= Limits::RENEW_MARGIN ) {
			return $this;
		}

		return $this->changed( array( 'run' => array_merge( $run, array( 'u' => $now + Limits::RUN_LEASE ) ) ) );
	}

	/**
	 * Takes the first candidate that is due and whose host can take a request, as the target of the run (the per-target lease). Null when the run does
	 * not own a live queue, is working on a candidate already, or no candidate qualifies.
	 *
	 * @param string  $token The token of the run.
	 * @param int     $now   The Unix time.
	 * @param Closure $ready Takes a host and returns whether it can take a request now.
	 * @phpstan-param Closure(string): bool $ready
	 */
	public function begin( string $token, int $now, Closure $ready ): ?self {
		$run = $this->run;

		if ( null === $run || ! $this->owns( $token ) || $run['u'] <= $now || null !== $run['k'] || null !== $this->halt ) {
			return null;
		}

		foreach ( $this->items as $item ) {
			if ( $item['n'] <= $now && true === $ready( $item['h'] ) ) {
				return $this->changed(
					array(
						'run' => array_merge(
							$run,
							array(
								'k' => array(
									'p' => $item['p'],
									'k' => $item['k'],
								),
							)
						),
					)
				);
			}
		}

		return null;
	}

	/**
	 * Settles a candidate that has its final result: it leaves the queue and the lease on it ends. Null when the run does not own the candidate (a stale
	 * holder changes nothing).
	 *
	 * @param string $token   The token of the run.
	 * @param int    $post_id The source post.
	 * @param string $key     The key of the address.
	 */
	public function settle_done( string $token, int $post_id, string $key ): ?self {
		return $this->leave( $token, $post_id, $key, 'checked' );
	}

	/**
	 * Settles a candidate that must not be checked any more (its source changed or is gone, or its person lost the right): it leaves the queue, counted as
	 * discarded.
	 *
	 * @param string $token   The token of the run.
	 * @param int    $post_id The source post.
	 * @param string $key     The key of the address.
	 */
	public function settle_discard( string $token, int $post_id, string $key ): ?self {
		return $this->leave( $token, $post_id, $key, 'discarded' );
	}

	/**
	 * Settles a candidate that is not finished: its fields change (tries, next time, last failure word, method, chain in progress) and the lease on it ends.
	 *
	 * @param string               $token   The token of the run.
	 * @param int                  $post_id The source post.
	 * @param string               $key     The key of the address.
	 * @param array<string, mixed> $changes The new values of some of a, n, c, m, x, h.
	 * @param bool                 $retry   Whether this is a retry after a failure (counted).
	 */
	public function settle_defer( string $token, int $post_id, string $key, array $changes, bool $retry ): ?self {
		if ( ! $this->owns_item( $token, $post_id, $key ) ) {
			return null;
		}

		$at = self::position_in( $this->items, $post_id, $key );

		if ( null === $at ) {
			return null;
		}

		$items   = $this->items;
		$current = $items[ $at ];
		$updated = array_replace( $current, array_intersect_key( $changes, array_flip( array( 'a', 'n', 'c', 'm', 'x', 'h' ) ) ) );

		// A candidate does not start a redirect chain when Limits::CHAINS_IN_PROGRESS candidates hold one already: the stored document would be refused when
		// it is read back. The caller asks can_chain() first and defers the candidate without a chain.
		if ( null !== $updated['x'] && null === $current['x'] && ! $this->can_chain() ) {
			return null;
		}

		$items[ $at ] = $updated;

		return $this->changed(
			array(
				'items'  => $items,
				'run'    => array_merge( (array) $this->run, array( 'k' => null ) ),
				'totals' => $retry ? $this->grown( array( 'retried' => 1 ) ) : $this->totals,
			)
		);
	}

	/**
	 * Ends the lease of a run (it is done, or it stops). The waiting candidates are not touched. Null when the run does not own the queue.
	 *
	 * @param string $token The token of the run.
	 */
	public function release_run( string $token ): ?self {
		return $this->owns( $token ) ? $this->changed( array( 'run' => null ) ) : null;
	}

	/**
	 * Stops the checker with a fixed word: any run loses its lease at once (it sends nothing more), the candidates stay.
	 *
	 * @param string $code The fixed word of the reason.
	 * @param int    $now  The Unix time.
	 */
	public function with_halt( string $code, int $now ): self {
		return Reason::is_word( $code ) ? $this->changed(
			array(
				'run'  => null,
				'halt' => array(
					'c'  => $code,
					'at' => max( 0, $now ),
				),
			)
		) : $this;
	}

	/**
	 * Lifts the stop.
	 */
	public function resumed(): self {
		return null === $this->halt ? $this : $this->changed( array( 'halt' => null ) );
	}

	/**
	 * Takes every waiting candidate out and ends every lease and stop. The epoch and the counters stay; the generation moves, so a decision taken before
	 * adds nothing afterwards.
	 */
	public function cleared(): self {
		return $this->changed(
			array(
				'generation' => min( self::MAX_COUNT, $this->generation + 1 ),
				'run'        => null,
				'halt'       => null,
				'items'      => array(),
				'intake'     => null,
			)
		);
	}

	/**
	 * The same candidates under a newer epoch: the lease ends (a run of the old epoch can no longer settle) and the generation moves. A stop stays until a
	 * person lifts it. An epoch that is not newer than the stored one changes nothing: the epoch never moves backwards.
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
				'run'        => null,
			)
		);
	}

	/**
	 * Records the summary of an intake.
	 *
	 * @param array<string, mixed> $summary The summary (see summary()).
	 */
	public function with_intake( array $summary ): self {
		return $this->changed( array( 'intake' => $summary ) );
	}

	/**
	 * Counts candidates that were refused (for lack of room) without any being added.
	 *
	 * @param int $count How many.
	 */
	public function with_refused( int $count ): self {
		return $count < 1 ? $this : $this->changed( array( 'totals' => $this->grown( array( 'refused' => $count ) ) ) );
	}

	/**
	 * Removes a candidate that the run owns, counting it.
	 *
	 * @param string $token   The token of the run.
	 * @param int    $post_id The source post.
	 * @param string $key     The key of the address.
	 * @param string $counter The counter to raise: "checked" or "discarded".
	 */
	private function leave( string $token, int $post_id, string $key, string $counter ): ?self {
		if ( ! $this->owns_item( $token, $post_id, $key ) ) {
			return null;
		}

		$at = self::position_in( $this->items, $post_id, $key );

		if ( null === $at ) {
			return null;
		}

		$items = $this->items;

		unset( $items[ $at ] );

		return $this->changed(
			array(
				'items'  => array_values( $items ),
				'run'    => array_merge( (array) $this->run, array( 'k' => null ) ),
				'totals' => $this->grown( array( $counter => 1 ) ),
			)
		);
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
			$fields['run'],
			$fields['halt'],
			$fields['items'],
			$fields['intake'],
			$fields['totals']
		);
	}

	/**
	 * The counters grown by a delta; an unknown name is ignored and no counter goes above its largest value.
	 *
	 * @param array<string, int> $delta The growth by name.
	 * @return array{queued: int, checked: int, retried: int, discarded: int, refused: int}
	 */
	private function grown( array $delta ): array {
		$totals = $this->totals;

		foreach ( self::TOTALS as $name ) {
			$totals[ $name ] = min( self::MAX_COUNT, $totals[ $name ] + max( 0, (int) ( $delta[ $name ] ?? 0 ) ) );
		}

		return $totals;
	}

	/**
	 * Where a candidate stands in a list, null when it is not there.
	 *
	 * @param list<array<string, mixed>> $items   The candidates.
	 * @param int                        $post_id The source post.
	 * @param string                     $key     The key of the address.
	 */
	private static function position_in( array $items, int $post_id, string $key ): ?int {
		foreach ( $items as $position => $item ) {
			if ( $item['p'] === $post_id && $item['k'] === $key ) {
				return $position;
			}
		}

		return null;
	}

	/**
	 * Reads the stored list of candidates: each exactly in the stored shape, each source and address once, at most the capacity; null otherwise.
	 *
	 * @param mixed $value The stored value.
	 * @return list<array<string, mixed>>|null
	 */
	private static function items_of( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > Limits::QUEUE_ITEMS ) {
			return null;
		}

		$seen   = array();
		$chains = 0;
		$items  = array();

		foreach ( $value as $item ) {
			$checked = self::item_of( $item );

			if ( null === $checked ) {
				return null;
			}

			$rid = ResultState::rid( $checked['p'], $checked['k'] );

			if ( isset( $seen[ $rid ] ) ) {
				return null;
			}

			$seen[ $rid ] = true;
			$chains      += null === $checked['x'] ? 0 : 1;
			$items[]      = $checked;
		}

		return $chains > Limits::CHAINS_IN_PROGRESS ? null : $items;
	}

	/**
	 * Reads one stored candidate strictly.
	 *
	 * @param mixed $item The stored value.
	 * @return array<string, mixed>|null
	 */
	private static function item_of( mixed $item ): ?array {
		if ( ! is_array( $item ) || self::ITEM_KEYS !== array_keys( $item ) ) {
			return null;
		}

		if ( ! is_int( $item['p'] ) || $item['p'] < 1 || ! is_string( $item['k'] ) || 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $item['k'] ) || ! is_string( $item['sh'] ) || 1 !== preg_match( '/\A[0-9a-f]{20}\z/', $item['sh'] ) ) {
			return null;
		}

		if ( ! is_int( $item['o'] ) || $item['o'] < 1 || ! in_array( $item['i'], array( self::FROM_POSTS, self::FROM_SCAN, self::FROM_RECHECK ), true ) || ! is_string( $item['h'] ) || ! RateState::is_host( $item['h'] ) ) {
			return null;
		}

		if ( ! is_int( $item['a'] ) || $item['a'] < 0 || $item['a'] > Limits::MAX_RETRIES + 1 || ! is_int( $item['n'] ) || $item['n'] < 0 || ! is_string( $item['c'] ) || ( '' !== $item['c'] && ! Reason::is_word( $item['c'] ) ) || ! in_array( $item['m'], array( 'H', 'G' ), true ) ) {
			return null;
		}

		$chain = self::chain_of( $item['x'] );

		if ( false === $chain ) {
			return null;
		}

		return array(
			'p'  => $item['p'],
			'k'  => $item['k'],
			'sh' => $item['sh'],
			'o'  => $item['o'],
			'i'  => $item['i'],
			'h'  => $item['h'],
			'a'  => $item['a'],
			'n'  => $item['n'],
			'c'  => $item['c'],
			'm'  => $item['m'],
			'x'  => $chain,
		);
	}

	/**
	 * Reads a stored redirect chain in progress: null for none, false when it is not exactly one.
	 *
	 * @param mixed $value The stored value.
	 * @return array{u: string, h: list<array{0: int, 1: string, 2: string}>}|null|false
	 */
	private static function chain_of( mixed $value ): array|null|false {
		if ( null === $value ) {
			return null;
		}

		if ( ! is_array( $value ) || array( 'u', 'h' ) !== array_keys( $value ) || ! is_string( $value['u'] ) || strlen( $value['u'] ) < 8 || strlen( $value['u'] ) > Limits::URL_BYTES || 1 !== preg_match( '#\Ahttps?://#', $value['u'] ) ) {
			return false;
		}

		if ( ! is_array( $value['h'] ) || ! array_is_list( $value['h'] ) || count( $value['h'] ) > Limits::HOPS ) {
			return false;
		}

		$hops = array();

		foreach ( $value['h'] as $hop ) {
			if ( ! is_array( $hop ) || 3 !== count( $hop ) || ! array_is_list( $hop ) || ! is_int( $hop[0] ) || $hop[0] < 0 || $hop[0] > 599 || ! is_string( $hop[1] ) || mb_strlen( $hop[1], 'UTF-8' ) > Limits::HOP_URL_CHARS || ! is_string( $hop[2] ) || 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $hop[2] ) ) {
				return false;
			}

			$hops[] = array( $hop[0], $hop[1], $hop[2] );
		}

		return array(
			'u' => $value['u'],
			'h' => $hops,
		);
	}

	/**
	 * Reads the stored run: null for none, false when it is not exactly a run.
	 *
	 * @param mixed $value The stored value.
	 * @return array{t: string, u: int, e: int, k: array{p: int, k: string}|null}|null|false
	 */
	private static function run_of( mixed $value ): array|null|false {
		if ( null === $value ) {
			return null;
		}

		if ( ! is_array( $value ) || array( 't', 'u', 'e', 'k' ) !== array_keys( $value ) ) {
			return false;
		}

		if ( ! is_string( $value['t'] ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $value['t'] ) || ! is_int( $value['u'] ) || $value['u'] < 0 || ! is_int( $value['e'] ) || $value['e'] < 0 ) {
			return false;
		}

		$lease = $value['k'];

		if ( null !== $lease && ( ! is_array( $lease ) || array( 'p', 'k' ) !== array_keys( $lease ) || ! is_int( $lease['p'] ) || $lease['p'] < 1 || ! is_string( $lease['k'] ) || 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $lease['k'] ) ) ) {
			return false;
		}

		return array(
			't' => $value['t'],
			'u' => $value['u'],
			'e' => $value['e'],
			'k' => null === $lease ? null : array(
				'p' => $lease['p'],
				'k' => $lease['k'],
			),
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

		if ( ! is_array( $value ) || array( 'c', 'at' ) !== array_keys( $value ) || ! Reason::is_word( $value['c'] ) || ! is_int( $value['at'] ) || $value['at'] < 0 ) {
			return false;
		}

		return array(
			'c'  => $value['c'],
			'at' => $value['at'],
		);
	}

	/**
	 * Reads the stored summary of the last intake: null for none, false when it is not exactly one.
	 *
	 * @param mixed $value The stored value.
	 * @return array<string, mixed>|null|false
	 */
	private static function intake_of( mixed $value ): array|null|false {
		if ( null === $value ) {
			return null;
		}

		if ( ! is_array( $value ) || self::INTAKE_KEYS !== array_keys( $value ) || ! in_array( $value['s'], array( self::FROM_POSTS, self::FROM_SCAN, self::FROM_RECHECK ), true ) ) {
			return false;
		}

		foreach ( array( 't', 'n', 'q', 'd', 'f', 'x' ) as $field ) {
			if ( ! is_int( $value[ $field ] ) || $value[ $field ] < 0 || $value[ $field ] > self::MAX_COUNT ) {
				return false;
			}
		}

		if ( ! is_array( $value['r'] ) || ! array_is_list( $value['r'] ) || count( $value['r'] ) > 12 ) {
			return false;
		}

		$pairs = array();

		foreach ( $value['r'] as $pair ) {
			if ( ! is_array( $pair ) || 2 !== count( $pair ) || ! array_is_list( $pair ) || ! Reason::is_word( $pair[0] ) || ! is_int( $pair[1] ) || $pair[1] < 0 || $pair[1] > self::MAX_COUNT ) {
				return false;
			}

			$pairs[] = array( $pair[0], $pair[1] );
		}

		return array(
			't' => $value['t'],
			's' => $value['s'],
			'n' => $value['n'],
			'q' => $value['q'],
			'd' => $value['d'],
			'f' => $value['f'],
			'x' => $value['x'],
			'r' => $pairs,
		);
	}

	/**
	 * Reads the stored counters: exactly the known names, whole numbers from zero.
	 *
	 * @param mixed $value The stored value.
	 * @return array{queued: int, checked: int, retried: int, discarded: int, refused: int}|null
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
			'queued'    => $value['queued'],
			'checked'   => $value['checked'],
			'retried'   => $value['retried'],
			'discarded' => $value['discarded'],
			'refused'   => $value['refused'],
		);
	}
}
