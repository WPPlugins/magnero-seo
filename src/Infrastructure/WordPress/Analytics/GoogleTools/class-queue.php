<?php
/**
 * The operations on the stored queue of the Google tools.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use Closure;
use MagneroSEO\Domain\Analytics\GoogleTools\CentralToolOperation;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\QueueState;

/**
 * A thin, named layer over the queue document (QueueState) and its store: each method is one pure change of the document, applied by compare-and-swap on the exact stored bytes and repeated
 * from a fresh read when it loses a race (Store::update). The callbacks hold no request and no clock of their own, so repeating them is harmless. A method answers true only when its change was
 * APPLIED; a queue that is newer, damaged or unavailable is never written (the change is refused and the caller treats the queue as not usable), and a change that has nothing to do is false.
 *
 * The fence of a run: the changes that belong to a run that holds the lease (begin, settle, skip, exhaust) are applied only while the document still names that run as the owner with a lease that has
 * not run out, so a run that lost its lease (its time ran out and another run took over) records nothing. The unit it was sending stays marked as sending and is tried again after the time it was
 * marked with: at least once, never claimed to be exactly once. The budget and the cooldown are not fenced by a lease (they belong to the endpoint, not to a run).
 *
 * The authority of a run for one unit (begin_run(), authorizes(), settle_run(), exhaust_run()): the lease alone does not say that the unit is still the run's. A job can be cancelled while its request
 * is out (the unit becomes cancelled, the lease is untouched), a watched item can be removed (its unit is cancelled in a job that goes on), and a unit whose time ran out can be marked again by
 * another run. begin_run() therefore hands the run a Permit made from the very document that its mark wrote, and the other three compare the document, read fresh, against it with the one predicate
 * QueueState::run_unit_word(). They answer a fixed WORD, not a bool, so that the caller can tell "applied" from "the lease was lost", "the job or the unit changed" and "the queue could not be read or
 * written"; nothing is ever applied on a word other than "applied". The check and a later write are two reads of one row, not one atomic action: what is between them is named where it matters
 * (Runner).
 *
 * Central Google tools (queue document version 2, see QueueState): start_central(), bind_central() and wait_central() are the only changes of the operation record of a central unit. Each is ONE compare-and-swap
 * under the permit's full claim (lease, actor, job, unit, attempt, identity and the record the permit froze); start_central() and bind_central() hand back a NEW permit made only from the document the applied
 * change wrote, and the permit that was used becomes obsolete ("broker_changed") for everything else. The first start is recorded BEFORE the first signed request (with its deadline, first start + 900 seconds, never
 * extended), the receipt is bound once from the first checked answer, a pending answer is put back with wait_central() (no provider try is spent, at least 10 seconds apart, never after the deadline), and a unit with a
 * start but no receipt is never started again by itself. Settling a unit with a terminal state (settle_run(), skip(), exhaust(), cancel) clears the record. The queue makes no request, reads no clock (the time is a
 * parameter), sleeps and polls nothing; the transitions keep the words applied / unchanged (a word of the change) / store_failed / queue_unreadable apart, and only "applied" or an empty word means the document was written.
 * A document that is version 1 is moved to version 2 in memory when read and is written as version 2 only by the first change that really changes it. Nothing here calls these methods yet: no runner, factory, screen
 * or tool uses them, and the existing worker (which only knows direct jobs) must not be given a central job.
 */
final class Queue {

	/**
	 * The word of a fenced change that was applied.
	 */
	public const APPLIED = 'applied';

	/**
	 * The word of a queue that could not be read (newer, damaged or unavailable): nothing is permitted on it.
	 */
	public const UNREADABLE = 'queue_unreadable';

	/**
	 * The word of a fenced change that was not proven stored (a write that failed or lost its race four times): the run does not claim it, and does not repeat it.
	 */
	public const UNPROVEN = 'store_failed';

	/**
	 * Creates the layer.
	 *
	 * @param Store $store The store of the queue document.
	 *
	 * @phpstan-param Store<QueueState> $store
	 */
	public function __construct( private readonly Store $store ) {
	}

	/**
	 * The queue document as it is stored.
	 *
	 * @param bool $fresh Whether to read the database row (the basis of a decision) or the options cache (a page).
	 * @return array{state: string, doc: QueueState|null, raw: string|null}
	 */
	public function read( bool $fresh = true ): array {
		return $this->store->read( $fresh );
	}

	/**
	 * Adds a job.
	 *
	 * @param array $job The job.
	 * @param int   $now The time.
	 * @return array{ok: bool, word: string, added: int, job: int} Whether it was added, the fixed word of a refusal ("busy", "full", "duplicate", "invalid", "queue_unavailable", "queue_conflict"), the units added and the id of the job.
	 *
	 * @phpstan-param array{kind: string, origin: string, actor: int, ident: array<string, mixed>, units: list<array{k: string, id: int, sg: string, cg: string}>} $job
	 */
	public function enqueue( array $job, int $now ): array {
		$word  = '';
		$added = 0;
		$done  = $this->store->update(
			static function ( QueueState $queue ) use ( $job, $now, &$word, &$added ): ?QueueState {
				$made  = $queue->with_job( $job, $now );
				$word  = $made['word'];
				$added = $made['added'];

				return $made['state'];
			}
		);

		if ( Store::APPLIED === $done['status'] && null !== $done['doc'] ) {
			$jobs = $done['doc']->jobs();
			$last = array() === $jobs ? array( 'id' => 0 ) : $jobs[ count( $jobs ) - 1 ];

			return array(
				'ok'    => true,
				'word'  => '',
				'added' => $added,
				'job'   => (int) $last['id'],
			);
		}

		return array(
			'ok'    => false,
			'word'  => Store::UNCHANGED === $done['status'] && '' !== $word ? $word : ( Store::CONFLICT === $done['status'] ? 'queue_conflict' : 'queue_unavailable' ),
			'added' => 0,
			'job'   => 0,
		);
	}

	/**
	 * Takes the lease for a run.
	 *
	 * @param string $owner The token of the run (32 hexadecimal characters).
	 * @param int    $now   The time.
	 */
	public function claim( string $owner, int $now ): bool {
		return $this->applied( static fn ( QueueState $queue ): ?QueueState => $queue->with_lease( $owner, $now ) );
	}

	/**
	 * Renews the lease of a run; false when the run does not own it any more.
	 *
	 * @param string $owner The token of the run.
	 * @param int    $now   The time.
	 */
	public function renew( string $owner, int $now ): bool {
		return $this->applied( static fn ( QueueState $queue ): ?QueueState => $queue->with_lease_renewed( $owner, $now ) );
	}

	/**
	 * Gives the lease back, only while the run owns it.
	 *
	 * @param string $owner The token of the run.
	 */
	public function release( string $owner ): bool {
		return $this->applied( static fn ( QueueState $queue ): ?QueueState => $queue->without_lease( $owner ) );
	}

	/**
	 * Whether the run holds the lease right now (read from the row itself).
	 *
	 * @param string $owner The token of the run.
	 * @param int    $now   The time.
	 */
	public function held( string $owner, int $now ): bool {
		$read = $this->store->read( true );

		return null !== $read['doc'] && $read['doc']->held_by( $owner, $now );
	}

	/**
	 * Marks a unit sending (a try is counted), before its request leaves, while the run holds the lease.
	 *
	 * @param string $owner The token of the run.
	 * @param int    $job   The id of the job.
	 * @param int    $unit  The number of the unit.
	 * @param int    $now   The time.
	 */
	public function begin( string $owner, int $job, int $unit, int $now ): bool {
		return $this->applied(
			static fn ( QueueState $queue ): ?QueueState => $queue->held_by( $owner, $now ) ? $queue->with_unit_begun( $job, $unit, $now ) : null
		);
	}

	/**
	 * Settles a unit that was sending, while the run holds the lease.
	 *
	 * @param string   $owner    The token of the run.
	 * @param int      $job      The id of the job.
	 * @param int      $unit     The number of the unit.
	 * @param string   $state    A state of QueueState (DONE, FAILED, SKIPPED, CANCELLED, or PENDING for a retry).
	 * @param string   $word     The fixed word of what happened.
	 * @param int      $now      The time.
	 * @param int|null $retry_at The time of the next try, for PENDING only.
	 * @param bool     $refund   Whether the try counted when the unit was marked sending is given back (a unit held back locally, nothing sent), for PENDING only.
	 */
	public function settle( string $owner, int $job, int $unit, string $state, string $word, int $now, ?int $retry_at = null, bool $refund = false ): bool {
		return $this->applied(
			static fn ( QueueState $queue ): ?QueueState => $queue->held_by( $owner, $now ) ? $queue->with_unit_settled( $job, $unit, $state, $word, $now, $retry_at, $refund ) : null
		);
	}

	/**
	 * Settles a unit without a request (it is not eligible any more), while the run holds the lease.
	 *
	 * @param string $owner The token of the run.
	 * @param int    $job   The id of the job.
	 * @param int    $unit  The number of the unit.
	 * @param string $word  The fixed word.
	 * @param int    $now   The time.
	 */
	public function skip( string $owner, int $job, int $unit, string $word, int $now ): bool {
		return $this->applied(
			static fn ( QueueState $queue ): ?QueueState => $queue->held_by( $owner, $now ) ? $queue->with_unit_skipped( $job, $unit, $word, $now ) : null
		);
	}

	/**
	 * Gives a unit up that used all its tries, while the run holds the lease.
	 *
	 * @param string $owner The token of the run.
	 * @param int    $job   The id of the job.
	 * @param int    $unit  The number of the unit.
	 * @param int    $now   The time.
	 */
	public function exhaust( string $owner, int $job, int $unit, int $now ): bool {
		return $this->applied(
			static fn ( QueueState $queue ): ?QueueState => $queue->held_by( $owner, $now ) ? $queue->with_unit_exhausted( $job, $unit, $now ) : null
		);
	}

	/**
	 * Marks a unit sending (a try is counted) and makes the permit of the run for it, in one compare-and-swap. The change is applied only while the run holds the lease, the job still has the kind, origin,
	 * actor and identity that the run read, and the unit still names the object that the run read; the permit is made from the document that the change itself wrote, so it names the try that this very change
	 * counted. Nothing is permitted when the change was not applied.
	 *
	 * @param string               $owner The token of the run.
	 * @param array<string, mixed> $job   The job as the run read it.
	 * @param array<string, mixed> $unit  The unit as the run read it.
	 * @param int                  $now   The time.
	 * @return array{permit: Permit|null, word: string} The permit (null when none), and the fixed word: empty with a permit, otherwise "lease_lost", "job_changed" or "unit_changed" (the document is not what the run read: look again), "queue_unreadable" or "store_failed" (the queue could not be read or written: stop).
	 */
	public function begin_run( string $owner, array $job, array $unit, int $now ): array {
		$reason = '';
		$done   = $this->store->update(
			static function ( QueueState $queue ) use ( $owner, $job, $unit, $now, &$reason ): ?QueueState {
				$fresh  = $queue->job( $job['id'] );
				$reason = '';

				if ( ! $queue->held_by( $owner, $now ) ) {
					$reason = 'lease_lost';

					return null;
				}

				if ( null === $fresh || QueueState::ACTIVE !== $fresh['state'] || $fresh['kind'] !== $job['kind'] || $fresh['origin'] !== $job['origin'] || $fresh['actor'] !== $job['actor'] || $fresh['ident'] !== $job['ident'] ) {
					$reason = 'job_changed';

					return null;
				}

				foreach ( $fresh['units'] as $one ) {
					if ( $one['n'] === $unit['n'] ) {
						if ( $one['k'] !== $unit['k'] || $one['id'] !== $unit['id'] || $one['sg'] !== $unit['sg'] || $one['cg'] !== $unit['cg'] ) {
							$reason = 'job_changed';

							return null;
						}

						// The operation record of a central unit is read by the run too: one that was written, bound or cleared since is not what the run read (a unit of a direct or PageSpeed job has none).
						if ( $one['broker'] !== ( $unit['broker'] ?? null ) ) {
							$reason = 'unit_changed';

							return null;
						}

						break;
					}
				}

				$begun = $queue->with_unit_begun( $job['id'], $unit['n'], $now );

				if ( null === $begun ) {
					$reason = 'unit_changed';
				}

				return $begun;
			}
		);

		if ( Store::APPLIED === $done['status'] && null !== $done['doc'] ) {
			$made = $done['doc']->job( $job['id'] );
			$have = null === $made ? null : Permit::from_state( $owner, $made, $unit['n'] );

			if ( null !== $have ) {
				return array(
					'permit' => $have,
					'word'   => '',
				);
			}

			return array(
				'permit' => null,
				'word'   => 'unit_changed',
			);
		}

		return array(
			'permit' => null,
			'word'   => Store::UNCHANGED === $done['status'] ? ( '' !== $reason ? $reason : 'unit_changed' ) : $this->word_of( $done['status'] ),
		);
	}

	/**
	 * Records the FIRST START of a central tool unit, before its first signed start request leaves: the first start time, the deadline (first start + 900 seconds, never extended) and the canonical request, written
	 * in one compare-and-swap that is applied only while the permit's claim still holds (the lease, the job, the actor, the identity, the very try and the operation record it froze: QueueState::run_unit_word()), the
	 * job is a central inspection or watchlist job, the unit has no record yet and the request is canonical for the kind. The permit that is returned is made only from the document that this very change wrote
	 * (never from an earlier read), so it freezes the new "starting" record; the permit that was passed in is obsolete from then on ("broker_changed"). Nothing is sent, read from the broker or waited for here.
	 *
	 * A caller that finds a record already (a "starting" without a receipt) does not call this: it never starts again by itself (Permit::central_action() says "unknown").
	 *
	 * @param Permit $permit The permit of the run.
	 * @param string $kind   "inspection" or "watch" (the kind of the job).
	 * @param array  $input  The canonical request (CentralToolOperation::input()).
	 * @param int    $now    The time, taken once by the caller (no clock is read here).
	 * @return array{permit: Permit|null, word: string} The new permit (null when none) and the word: "" when applied, else a word of QueueState::run_unit_word(), "not_central", "wrong_kind", "operation_exists", "invalid", "unit_changed", "queue_unreadable" or "store_failed". Only "" means the record was written.
	 *
	 * @phpstan-param array<string, mixed> $input
	 */
	public function start_central( Permit $permit, string $kind, array $input, int $now ): array {
		if ( null === CentralToolOperation::input( $kind, $input ) || CentralToolOperation::kind_of_job( $permit->kind ) !== $kind ) {
			return array(
				'permit' => null,
				'word'   => null === CentralToolOperation::input( $kind, $input ) ? 'invalid' : 'wrong_kind',
			);
		}

		return $this->central_change(
			$permit,
			static fn ( QueueState $queue ): array => $queue->with_central_started( $permit->owner, $now, $permit->claim(), $input )
		);
	}

	/**
	 * Binds the receipt of the first checked broker answer to the record of a central tool unit: the operation UUID, the six provenance values and the whole canonical echo (the frozen window of a watch included), in
	 * one compare-and-swap under the permit's claim (see start_central()). The receipt must be exactly this job's and this request's (provenance equal to the identity, echo equal to the canonical echo under the
	 * job's property); another operation id, property, request, window or provenance is refused ("receipt_mismatch") and nothing is changed. A receipt that is bound is never changed: the very same one is
	 * "unchanged". The returned permit freezes the new "started" record; the passed one is obsolete. No broker payload is stored, only the receipt. Nothing is sent here.
	 *
	 * @param Permit $permit       The permit of the run (it froze the "starting" record).
	 * @param string $operation_id The UUID the broker stated.
	 * @param array  $provenance   The six provenance values of the checked answer.
	 * @param array  $echo         The canonical echo of the checked answer.
	 * @param int    $now          The time, taken once by the caller.
	 * @return array{permit: Permit|null, word: string} The new permit and the word: "" when applied, else a word of QueueState::run_unit_word(), "not_central", "no_operation", "receipt_mismatch", "unchanged", "unit_changed", "queue_unreadable" or "store_failed".
	 *
	 * @phpstan-param array<string, mixed> $provenance
	 * @phpstan-param array<string, mixed> $echo
	 */
	public function bind_central( Permit $permit, string $operation_id, array $provenance, array $echo, int $now ): array {
		return $this->central_change(
			$permit,
			static fn ( QueueState $queue ): array => $queue->with_central_receipt( $permit->owner, $now, $permit->claim(), $operation_id, $provenance, $echo )
		);
	}

	/**
	 * Puts a central tool unit whose operation is still pending back to pending to look at it again: the receipt stays, the deadline is not moved, the try counted when the unit was marked sending is given back (a
	 * pending answer is no provider retry and spends none) and the next look is at the earliest 10 seconds from $now and not before $retry_at, and never after the deadline ("deadline": nothing is scheduled; the
	 * caller ends the unit with a terminal state). One compare-and-swap under the permit's claim (the unit is no longer sending afterwards, so the permit is spent and no new one is made). Nothing is sent and
	 * nothing sleeps here.
	 *
	 * @param Permit   $permit   The permit of the run (it froze the "started" record).
	 * @param int      $now      The time, taken once by the caller.
	 * @param int|null $retry_at The time the broker asked to wait for, null for none.
	 * @return string "applied", a word of QueueState::run_unit_word(), "not_central", "no_receipt", "deadline", "unit_changed", "queue_unreadable" or "store_failed".
	 */
	public function wait_central( Permit $permit, int $now, ?int $retry_at = null ): string {
		$reason = '';
		$done   = $this->store->update(
			static function ( QueueState $queue ) use ( $permit, $now, $retry_at, &$reason ): ?QueueState {
				$made   = $queue->with_central_waiting( $permit->owner, $now, $permit->claim(), $retry_at );
				$reason = $made['word'];

				return $made['state'];
			}
		);

		return Store::UNCHANGED === $done['status'] ? ( '' !== $reason ? $reason : 'unit_changed' ) : $this->word_of( $done['status'] );
	}

	/**
	 * Why a run may not act for its unit, as the queue document says it NOW (read from the row itself, never from the options cache); an empty text when it may. Nothing is written, and no answer is
	 * kept: a "may" is only true at the moment it was read.
	 *
	 * @param Permit $permit The permit of the run.
	 * @param int    $now    The time.
	 * @return string "" or a word of QueueState::run_unit_word(), or "queue_unreadable" when the queue could not be read (a queue that is newer, damaged or unavailable permits nothing).
	 */
	public function authorizes( Permit $permit, int $now ): string {
		$read = $this->store->read( true );

		return null === $read['doc'] ? self::UNREADABLE : $read['doc']->run_unit_word( $permit->owner, $now, $permit->claim() );
	}

	/**
	 * Settles the unit of a permit by what came of it, only while the document still says the run may (QueueState::run_unit_word(): the lease, the job, the identity and the very try). Says what happened
	 * instead of whether the lease is still held: only "applied" means the unit was settled as asked.
	 *
	 * @param Permit   $permit   The permit of the run.
	 * @param string   $state    A state of QueueState (DONE, FAILED, SKIPPED, CANCELLED, or PENDING for a retry).
	 * @param string   $word     The fixed word of what happened.
	 * @param int      $now      The time.
	 * @param int|null $retry_at The time of the next try, for PENDING only.
	 * @param bool     $refund   Whether the try that was counted when the unit was marked sending is given back (nothing was sent), for PENDING only.
	 * @return string "applied", a word of QueueState::run_unit_word() (nothing was recorded: the run does not own the unit any more), "unit_changed" (the change had nothing to do), "queue_unreadable" or "store_failed".
	 */
	public function settle_run( Permit $permit, string $state, string $word, int $now, ?int $retry_at = null, bool $refund = false ): string {
		$reason = '';
		$done   = $this->store->update(
			static function ( QueueState $queue ) use ( $permit, $state, $word, $now, $retry_at, $refund, &$reason ): ?QueueState {
				$reason = $queue->run_unit_word( $permit->owner, $now, $permit->claim() );

				return '' === $reason ? $queue->with_unit_settled( $permit->job, $permit->unit, $state, $word, $now, $retry_at, $refund ) : null;
			}
		);

		return Store::UNCHANGED === $done['status'] ? ( '' !== $reason ? $reason : 'unit_changed' ) : $this->word_of( $done['status'] );
	}

	/**
	 * Gives a unit up that used all its tries (it was not sent again), only while the run holds the lease and the unit still waits with all its tries used. Says what happened.
	 *
	 * @param string $owner The token of the run.
	 * @param int    $job   The id of the job.
	 * @param int    $unit  The number of the unit.
	 * @param int    $now   The time.
	 * @return string "applied", "lease_lost" (nothing was recorded), "unit_changed" (the unit is not waiting with all its tries used any more), "queue_unreadable" or "store_failed".
	 */
	public function exhaust_run( string $owner, int $job, int $unit, int $now ): string {
		$reason = '';
		$done   = $this->store->update(
			static function ( QueueState $queue ) use ( $owner, $job, $unit, $now, &$reason ): ?QueueState {
				$reason = '';

				if ( ! $queue->held_by( $owner, $now ) ) {
					$reason = 'lease_lost';

					return null;
				}

				$fresh = $queue->job( $job );
				$units = null === $fresh ? array() : $fresh['units'];

				foreach ( $units as $one ) {
					if ( $one['n'] === $unit && $one['a'] >= Limits::MAX_ATTEMPTS ) {
						return $queue->with_unit_exhausted( $job, $unit, $now );
					}
				}

				$reason = 'unit_changed';

				return null;
			}
		);

		return Store::UNCHANGED === $done['status'] ? ( '' !== $reason ? $reason : 'unit_changed' ) : $this->word_of( $done['status'] );
	}

	/**
	 * Counts one request of an endpoint against its budget, or says why it may not be sent and when it may.
	 *
	 * @param string $endpoint One of the Limits::ENDPOINT constants.
	 * @param string $scope    The scope of the budget (16 hexadecimal characters).
	 * @param int    $now      The time.
	 * @param int    $minute   The most requests of a minute.
	 * @param int    $day      The most requests of a Pacific day.
	 * @return array{word: string, retry_at: int}|null Null when the request was counted and may be sent.
	 */
	public function reserve( string $endpoint, string $scope, int $now, int $minute, int $day ): ?array {
		$refusal = null;
		$done    = $this->store->update(
			static function ( QueueState $queue ) use ( $endpoint, $scope, $now, $minute, $day, &$refusal ): ?QueueState {
				$refusal = $queue->refusal( $endpoint, $scope, $now, $minute, $day );

				return null === $refusal ? $queue->with_reserved( $endpoint, $scope, $now, $minute, $day ) : null;
			}
		);

		if ( Store::APPLIED === $done['status'] ) {
			return null;
		}

		return $refusal ?? array(
			'word'     => 'queue_unavailable',
			'retry_at' => $now + 60,
		);
	}

	/**
	 * Why a request of an endpoint may not be sent now, without counting it (a preview).
	 *
	 * @param string $endpoint One of the Limits::ENDPOINT constants.
	 * @param string $scope    The scope of the budget.
	 * @param int    $now      The time.
	 * @param int    $minute   The most requests of a minute.
	 * @param int    $day      The most requests of a Pacific day.
	 * @return array{word: string, retry_at: int}|null
	 */
	public function peek( string $endpoint, string $scope, int $now, int $minute, int $day ): ?array {
		$read = $this->store->read( true );

		if ( null === $read['doc'] ) {
			return array(
				'word'     => 'queue_unavailable',
				'retry_at' => $now + 60,
			);
		}

		return $read['doc']->refusal( $endpoint, $scope, $now, $minute, $day );
	}

	/**
	 * Sets a cooldown of an endpoint after the provider said the quota is used up or the service had a problem.
	 *
	 * @param string $endpoint    One of the Limits::ENDPOINT constants.
	 * @param string $scope       The scope.
	 * @param int    $now         The time.
	 * @param int    $retry_after The seconds the provider asked to wait, 0 for none.
	 * @param string $word        The fixed word of the problem.
	 */
	public function cool( string $endpoint, string $scope, int $now, int $retry_after, string $word ): bool {
		return $this->applied( static fn ( QueueState $queue ): ?QueueState => $queue->with_cooldown( $endpoint, $scope, $now, $retry_after, $word ) );
	}

	/**
	 * Clears the cooldown of an endpoint (a request was answered).
	 *
	 * @param string $endpoint One of the Limits::ENDPOINT constants.
	 * @param string $scope    The scope.
	 */
	public function warm( string $endpoint, string $scope ): bool {
		return $this->applied( static fn ( QueueState $queue ): ?QueueState => $queue->with_cooldown_cleared( $endpoint, $scope ) );
	}

	/**
	 * Cancels one active job; with an actor, only a job of that person.
	 *
	 * @param int      $id    The id of the job.
	 * @param string   $word  The fixed word of the reason.
	 * @param int      $now   The time.
	 * @param int|null $actor Only a job of this person, null for any.
	 */
	public function cancel( int $id, string $word, int $now, ?int $actor ): bool {
		return $this->applied(
			static function ( QueueState $queue ) use ( $id, $word, $now, $actor ): ?QueueState {
				$job = $queue->job( $id );

				return null === $job || ( null !== $actor && $job['actor'] !== $actor ) ? null : $queue->with_job_cancelled( $id, $word, $now );
			}
		);
	}

	/**
	 * Cancels every active job of a kind (or of every kind); with an actor, only the jobs of that person.
	 *
	 * @param string|null $kind  A kind of job, null for all.
	 * @param string      $word  The fixed word of the reason.
	 * @param int         $now   The time.
	 * @param int|null    $actor Only the jobs of this person, null for every person.
	 */
	public function cancel_all( ?string $kind, string $word, int $now, ?int $actor = null ): bool {
		return $this->applied( static fn ( QueueState $queue ): ?QueueState => $queue->with_jobs_cancelled( $kind, $word, $now, $actor ) );
	}

	/**
	 * Cancels the waiting units of one object or item in every active job of a kind (a watched item that was removed).
	 *
	 * @param string $kind      The kind of job.
	 * @param string $unit_kind The kind of the unit ("post", "term", "url" or "item").
	 * @param int    $id        The ID.
	 * @param string $word      The fixed word of the reason.
	 * @param int    $now       The time.
	 */
	public function cancel_units( string $kind, string $unit_kind, int $id, string $word, int $now ): bool {
		return $this->applied( static fn ( QueueState $queue ): ?QueueState => $queue->with_units_cancelled( $kind, $unit_kind, $id, $word, $now ) );
	}

	/**
	 * Removes the finished jobs.
	 *
	 * @param int $now The time.
	 */
	public function clear_finished( int $now ): bool {
		return $this->applied( static fn ( QueueState $queue ): ?QueueState => $queue->with_finished_cleared( $now ) );
	}

	/**
	 * Applies the retention (finished jobs past their days, old budgets and cooldowns).
	 *
	 * @param int $now The time.
	 */
	public function retention( int $now ): bool {
		return $this->applied( static fn ( QueueState $queue ): ?QueueState => $queue->with_retention( $now ) );
	}

	/**
	 * Sets the time the next scheduled job of a kind is due.
	 *
	 * @param string $kind QueueState::WATCHLIST or QueueState::PAGESPEED.
	 * @param int    $time The time, 0 for never.
	 */
	public function set_due( string $kind, int $time ): bool {
		return $this->applied( static fn ( QueueState $queue ): ?QueueState => $queue->with_due( $kind, $time ) );
	}

	/**
	 * One change of the operation record of a central unit, applied by compare-and-swap, with the new permit made ONLY from the document that the applied change itself wrote (Store::update() answers that document only
	 * for APPLIED, i.e. after the exact-bytes write succeeded): a change that was refused, unchanged, blocked or not proven yields no permit and no claim.
	 *
	 * @param Permit  $permit The permit of the run.
	 * @param Closure $change Takes the queue document, returns array{state: QueueState|null, word: string} (a pure change).
	 * @return array{permit: Permit|null, word: string}
	 *
	 * @phpstan-param Closure(QueueState): array{state: QueueState|null, word: string} $change
	 */
	private function central_change( Permit $permit, Closure $change ): array {
		$reason = '';
		$done   = $this->store->update(
			static function ( QueueState $queue ) use ( $change, &$reason ): ?QueueState {
				$made   = $change( $queue );
				$reason = $made['word'];

				return $made['state'];
			}
		);

		if ( Store::APPLIED === $done['status'] && null !== $done['doc'] ) {
			$job  = $done['doc']->job( $permit->job );
			$next = null === $job ? null : Permit::from_state( $permit->owner, $job, $permit->unit );

			return array(
				'permit' => $next,
				'word'   => null === $next ? 'unit_changed' : '',
			);
		}

		return array(
			'permit' => null,
			'word'   => Store::UNCHANGED === $done['status'] ? ( '' !== $reason ? $reason : 'unit_changed' ) : $this->word_of( $done['status'] ),
		);
	}

	/**
	 * The fixed word of the outcome of a store update that was not "unchanged": "applied", "queue_unreadable" (the queue is newer, damaged or unavailable: nothing was written) or "store_failed" (a write that
	 * failed or lost its race on every try: nothing is claimed).
	 *
	 * @param string $status A status of Store (APPLIED, BLOCKED, CONFLICT or FAILED).
	 */
	private function word_of( string $status ): string {
		return match ( $status ) {
			Store::APPLIED => self::APPLIED,
			Store::BLOCKED => self::UNREADABLE,
			default => self::UNPROVEN,
		};
	}

	/**
	 * Applies a pure change and says whether it was applied.
	 *
	 * @param \Closure(QueueState): (QueueState|null) $change The change.
	 */
	private function applied( \Closure $change ): bool {
		return Store::APPLIED === $this->store->update( $change )['status'];
	}
}
