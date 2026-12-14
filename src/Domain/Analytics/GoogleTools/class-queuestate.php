<?php
/**
 * The one bounded job document of the Google tools: jobs, units, the lease, the budgets and the cooldowns.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

use DateTimeImmutable;
use DateTimeZone;
use MagneroSEO\Domain\Connections\Service;

/**
 * A pure state machine over plain data; every change is a function of the document that returns the next document (or null for "nothing to change"), so that the store can repeat it
 * on a fresh read when it loses a race, and the function holds no call to Google, to a clock or to a history (the callbacks of the store must be pure). The document keeps:
 *
 *  - JOBS (at most Limits::MAX_JOBS, at most Limits::MAX_ACTIVE_JOBS not finished): a job is a kind ("inspection", "watchlist" or "pagespeed"), who made it (its origin: "manual" or "schedule",
 *    and the actor, the person whose rights it runs under), the identity it was made under (for Search Console work the whole report binding as plain data, for PageSpeed the site and the
 *    binding of the key) and its units. A unit is ONE outward request: an object (a post, a term, a configured address) or a watchlist item, and for PageSpeed the strategy and the category.
 *    A unit is pending, sending, done, failed, skipped or cancelled; it has the number of tries it was sent, the time it may be tried next and the fixed word of what happened.
 *    A job is active until no unit is pending or sending; then it is done (all units done), partial (some done) or failed (none), or cancelled when it was cancelled;
 *  - the LEASE of the run that processes the units (an owner token and an expiry), so that two runs never process the same unit and a run that lost its lease can settle nothing;
 *  - the BUDGETS: for each endpoint and scope (a property, a key) the requests of the current minute and of the current Pacific day, kept below the provider quota;
 *  - the COOLDOWNS: for an endpoint and a scope, until when nothing is sent because the provider said the quota is used up or the service had a problem;
 *  - the schedule markers (when the next scheduled job of each kind is due).
 *
 * A unit is marked sending BEFORE the request leaves and counts a try then, so a run that dies in between leaves a unit whose request may have been sent and is tried again only after
 * the time it was marked with (at least once: nothing here claims exactly once). The revision grows by one with every change. A stored value that is not exactly what to_array() writes is
 * not a QueueState: from_stored() answers null and the caller keeps what is stored and refuses to replace it.
 *
 * VERSION 2 (central Google tools). A version 1 document (direct and PageSpeed jobs only) is validated with exactly the old strict rule and moved IN MEMORY to the version 2 shape (every unit gets "broker" null);
 * reading writes nothing, and only the first change that really changes something writes version 2 (by the store's compare-and-swap, on the bytes that were read): the lease, budgets, due times, actors, attempts
 * and the direct identity arrays are kept as they were. A version above 2 is "newer" and anything else is "invalid"; neither is ever reset or replaced. In version 2 a job's identity is either the old direct one or
 * a CentralToolIdentity (inspection and watchlist jobs only), and a unit has "broker": null or, only while it waits (pending or sending) and only in a central job, one CentralToolOperation record (the first
 * start, its deadline and the receipt). A terminal unit never keeps one, so the byte bound of the document (Limits::QUEUE_BYTES) follows from the counts. The document and its pure changes know no clock,
 * no request and no store.
 */
final class QueueState implements Document {

	/**
	 * The version of the document that is written, and the one version that is still read and moved to it in memory.
	 */
	public const VERSION        = 2;
	public const LEGACY_VERSION = 1;

	/**
	 * The kinds of job.
	 */
	public const INSPECTION = 'inspection';
	public const WATCHLIST  = 'watchlist';
	public const PAGESPEED  = 'pagespeed';
	public const KINDS      = array( self::INSPECTION, self::WATCHLIST, self::PAGESPEED );

	/**
	 * Who made a job.
	 */
	public const MANUAL   = 'manual';
	public const SCHEDULE = 'schedule';

	/**
	 * The states of a job.
	 */
	public const ACTIVE    = 'active';
	public const DONE      = 'done';
	public const PARTIAL   = 'partial';
	public const FAILED    = 'failed';
	public const CANCELLED = 'cancelled';

	/**
	 * The states of a unit.
	 */
	public const PENDING = 'pending';
	public const SENDING = 'sending';
	public const SKIPPED = 'skipped';

	/**
	 * Creates the value.
	 *
	 * @param array<string, mixed> $data The normalized document.
	 */
	private function __construct( private readonly array $data ) {
	}

	/**
	 * The queue of a site that has no job.
	 */
	public static function defaults(): self {
		return new self(
			array(
				'version'  => self::VERSION,
				'revision' => 0,
				'next_job' => 1,
				'lease'    => null,
				'jobs'     => array(),
				'budget'   => array(),
				'cooldown' => array(),
				'due'      => array(
					self::WATCHLIST => 0,
					self::PAGESPEED => 0,
				),
			)
		);
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		$keys = array( 'version', 'revision', 'next_job', 'lease', 'jobs', 'budget', 'cooldown', 'due' );

		if ( ! Shape::exact( $document, $keys ) || ( self::VERSION !== $document['version'] && self::LEGACY_VERSION !== $document['version'] ) || ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! Shape::whole( $document['next_job'], 1, 2147483647 ) ) {
			return null;
		}

		$lease    = self::read_lease( $document['lease'] );
		$jobs     = self::read_jobs( $document['jobs'], $document['next_job'], self::LEGACY_VERSION === $document['version'] );
		$budget   = self::read_budget( $document['budget'] );
		$cooldown = self::read_cooldown( $document['cooldown'] );
		$due      = $document['due'];

		if ( false === $lease || null === $jobs || null === $budget || null === $cooldown || ! Shape::exact( $due, array( self::WATCHLIST, self::PAGESPEED ) ) || ! Shape::whole( $due[ self::WATCHLIST ], 0, 4102444800 ) || ! Shape::whole( $due[ self::PAGESPEED ], 0, 4102444800 ) ) {
			return null;
		}

		return new self(
			array(
				'version'  => self::VERSION,
				'revision' => $document['revision'],
				'next_job' => $document['next_job'],
				'lease'    => $lease,
				'jobs'     => $jobs,
				'budget'   => $budget,
				'cooldown' => $cooldown,
				'due'      => array(
					self::WATCHLIST => $due[ self::WATCHLIST ],
					self::PAGESPEED => $due[ self::PAGESPEED ],
				),
			)
		);
	}

	/**
	 * Which state a stored value is in by its version: "current" for version 1 (moved to version 2 in memory by from_stored(); the stored row is not touched) and version 2, "newer" for a larger whole number, "invalid"
	 * for anything else. Pure: nothing is written and nothing is reset.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function state_of( array $document ): string {
		$stored = $document['version'] ?? null;

		if ( ! is_int( $stored ) ) {
			return 'invalid';
		}

		if ( self::VERSION === $stored || self::LEGACY_VERSION === $stored ) {
			return 'current';
		}

		return $stored > self::VERSION ? 'newer' : 'invalid';
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * The revision: grows by one with every change.
	 */
	public function revision(): int {
		/**
		 * Written by this class only.
		 *
		 * @var int $revision
		 */
		$revision = $this->data['revision'];

		return $revision;
	}

	/**
	 * The Pacific day of a time: its label and the time the next one starts (the quotas of Google reset at midnight Pacific Time).
	 *
	 * @param int $now The Unix time.
	 * @return array{label: string, resets: int}
	 */
	public static function pacific_day( int $now ): array {
		$start = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( new DateTimeZone( WatchQuery::TIMEZONE ) )->setTime( 0, 0 );

		return array(
			'label'  => $start->format( 'Y-m-d' ),
			'resets' => $start->modify( '+1 day' )->getTimestamp(),
		);
	}

	/**
	 * The wait before the next try of a unit that was sent $attempts times: doubling from Limits::BACKOFF_BASE up to Limits::BACKOFF_CAP; a Retry-After of the provider is honoured within the same cap.
	 *
	 * @param int $attempts    The tries so far (at least 1).
	 * @param int $retry_after The seconds the provider asked to wait, 0 for none.
	 */
	public static function backoff( int $attempts, int $retry_after ): int {
		$own = min( Limits::BACKOFF_CAP, Limits::BACKOFF_BASE * ( 2 ** max( 0, min( 20, $attempts - 1 ) ) ) );

		return $retry_after > 0 ? max( 1, min( Limits::BACKOFF_CAP, $retry_after ) ) : $own;
	}

	/**
	 * The length of a cooldown that follows the $count-th problem in a row of an endpoint: the provider's Retry-After within the bounds, else doubling from Limits::COOLDOWN_BASE up to Limits::COOLDOWN_CAP.
	 *
	 * @param int $count       The problems in a row (at least 1).
	 * @param int $retry_after The seconds the provider asked to wait, 0 for none.
	 */
	public static function cooldown_length( int $count, int $retry_after ): int {
		if ( $retry_after > 0 ) {
			return max( Limits::COOLDOWN_MIN, min( Limits::COOLDOWN_CAP, $retry_after ) );
		}

		return min( Limits::COOLDOWN_CAP, Limits::COOLDOWN_BASE * ( 2 ** max( 0, min( 20, $count - 1 ) ) ) );
	}

	/**
	 * The lease, null when there is none.
	 *
	 * @return array{owner: string, since: int, expires: int}|null
	 */
	public function lease(): ?array {
		/**
		 * Written by this class only.
		 *
		 * @var array{owner: string, since: int, expires: int}|null $lease
		 */
		$lease = $this->data['lease'];

		return $lease;
	}

	/**
	 * Whether a run holds the lease right now.
	 *
	 * @param string $owner The token of the run.
	 * @param int    $now   The time.
	 */
	public function held_by( string $owner, int $now ): bool {
		$lease = $this->lease();

		return null !== $lease && $lease['owner'] === $owner && $lease['expires'] > $now;
	}

	/**
	 * Why a run may NOT act for one unit it marked sending, as the document says now; an empty text when it may. The run proves, from the document and nothing it remembers, that
	 *
	 *  - it still owns the lease and the lease has not run out ("lease_lost" otherwise);
	 *  - the job exists ("job_gone") and is not finished or cancelled ("job_closed");
	 *  - the job is still the one the run began under: the same kind, origin, actor and identity (the whole identity array, field by field), and the unit still names the same object (or item),
	 *    strategy and category ("job_changed");
	 *  - the unit exists ("unit_gone"), is still sending ("unit_not_sending": it was settled, cancelled or put back) and is still the very try the run counted when it marked the unit
	 *    ("attempt_changed": another run took the unit over and counted its own try).
	 *
	 * It is a pure function of the document it is given: no clock (the time is a parameter), no request, no store. It changes nothing and says nothing of whether anything was sent; it is the
	 * predicate the fenced changes of a run (Queue::settle_run(), exhaust_run()) and the reader of its authority (Queue::authorizes()) share, so that "may this run record or publish for this
	 * unit" has one definition. The answer is the document as read at that moment: nothing here makes a check and a later write one atomic action.
	 *
	 * @param string                                                                                                                                                                                         $owner The token of the run.
	 * @param int                                                                                                                                                                                            $now   The time.
	 * @param array{job: int, unit: int, attempt: int, kind: string, origin: string, actor: int, ident: array<string, mixed>, k: string, id: int, sg: string, cg: string, broker: array<string, mixed>|null} $claim What the run captured when it marked the unit sending, or when its last change of the operation record was applied ("broker_changed" when the record is not that one any more).
	 */
	public function run_unit_word( string $owner, int $now, array $claim ): string {
		if ( ! $this->held_by( $owner, $now ) ) {
			return 'lease_lost';
		}

		$job = $this->job( $claim['job'] );

		if ( null === $job ) {
			return 'job_gone';
		}

		if ( self::ACTIVE !== $job['state'] ) {
			return 'job_closed';
		}

		if ( $job['kind'] !== $claim['kind'] || $job['origin'] !== $claim['origin'] || $job['actor'] !== $claim['actor'] || $job['ident'] !== $claim['ident'] ) {
			return 'job_changed';
		}

		foreach ( $job['units'] as $unit ) {
			if ( $unit['n'] !== $claim['unit'] ) {
				continue;
			}

			if ( $unit['k'] !== $claim['k'] || $unit['id'] !== $claim['id'] || $unit['sg'] !== $claim['sg'] || $unit['cg'] !== $claim['cg'] ) {
				return 'job_changed';
			}

			if ( self::SENDING !== $unit['st'] ) {
				return 'unit_not_sending';
			}

			if ( $unit['a'] !== $claim['attempt'] ) {
				return 'attempt_changed';
			}

			// The operation record of a central unit is part of what the run captured: a record that was written, bound or cleared since (by this run's own change or any other) makes the old claim obsolete.
			return $unit['broker'] === ( $claim['broker'] ?? null ) ? '' : 'broker_changed';
		}

		return 'unit_gone';
	}

	/**
	 * The jobs, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function jobs(): array {
		/**
		 * Written by this class only.
		 *
		 * @var list<array<string, mixed>> $jobs
		 */
		$jobs = $this->data['jobs'];

		return $jobs;
	}

	/**
	 * One job, null when there is none of this id.
	 *
	 * @param int $id The id.
	 * @return array<string, mixed>|null
	 */
	public function job( int $id ): ?array {
		foreach ( $this->jobs() as $job ) {
			if ( $job['id'] === $id ) {
				return $job;
			}
		}

		return null;
	}

	/**
	 * The units that wait (pending or sending) and the jobs that are not finished.
	 *
	 * @return array{pending: int, active_jobs: int}
	 */
	public function counts(): array {
		$pending = 0;
		$active  = 0;

		foreach ( $this->jobs() as $job ) {
			if ( self::ACTIVE === $job['state'] ) {
				++$active;
			}

			foreach ( $job['units'] as $unit ) {
				if ( self::PENDING === $unit['st'] || self::SENDING === $unit['st'] ) {
					++$pending;
				}
			}
		}

		return array(
			'pending'     => $pending,
			'active_jobs' => $active,
		);
	}

	/**
	 * When the next scheduled job of a kind is due, 0 for never.
	 *
	 * @param string $kind WATCHLIST or PAGESPEED.
	 */
	public function due( string $kind ): int {
		/**
		 * Written by this class only.
		 *
		 * @var array<string, int> $due
		 */
		$due = $this->data['due'];

		return $due[ $kind ] ?? 0;
	}

	/**
	 * The next unit a run may send: the first unit of the oldest active job (of this person and this kind when they are given) that is pending or sending and whose time has come.
	 *
	 * @param int         $now   The time.
	 * @param int|null    $actor Only the jobs of this person, null for every person.
	 * @param string|null $kind  Only the jobs of this kind, null for every kind.
	 * @return array{job: int, unit: int}|null
	 */
	public function next_unit( int $now, ?int $actor = null, ?string $kind = null ): ?array {
		foreach ( $this->jobs() as $job ) {
			if ( self::ACTIVE !== $job['state'] || ( null !== $actor && $job['actor'] !== $actor ) || ( null !== $kind && $job['kind'] !== $kind ) ) {
				continue;
			}

			foreach ( $job['units'] as $unit ) {
				if ( ( self::PENDING === $unit['st'] || self::SENDING === $unit['st'] ) && $unit['nx'] <= $now ) {
					return array(
						'job'  => $job['id'],
						'unit' => $unit['n'],
					);
				}
			}
		}

		return null;
	}

	/**
	 * The time the next unit is due (a unit that is pending or sending of an active job), null when none waits.
	 */
	public function next_due(): ?int {
		$next = null;

		foreach ( $this->jobs() as $job ) {
			if ( self::ACTIVE !== $job['state'] ) {
				continue;
			}

			foreach ( $job['units'] as $unit ) {
				if ( ( self::PENDING === $unit['st'] || self::SENDING === $unit['st'] ) && ( null === $next || $unit['nx'] < $next ) ) {
					$next = $unit['nx'];
				}
			}
		}

		return $next;
	}

	/**
	 * With the lease taken by a run; null when another run holds it (its expiry has not passed).
	 *
	 * @param string $owner The token of the run (32 hexadecimal characters).
	 * @param int    $now   The time.
	 */
	public function with_lease( string $owner, int $now ): ?self {
		$lease = $this->lease();

		if ( ! Shape::hex( $owner, 32 ) || ( null !== $lease && $lease['expires'] > $now && $lease['owner'] !== $owner ) ) {
			return null;
		}

		return $this->changed(
			array(
				'lease' => array(
					'owner'   => $owner,
					'since'   => $now,
					'expires' => $now + Limits::LEASE_SECONDS,
				),
			)
		);
	}

	/**
	 * With the lease of a run renewed; null when the run does not own it any more (another run took it over, or it was released).
	 *
	 * @param string $owner The token of the run.
	 * @param int    $now   The time.
	 */
	public function with_lease_renewed( string $owner, int $now ): ?self {
		$lease = $this->lease();

		if ( null === $lease || $lease['owner'] !== $owner ) {
			return null;
		}

		return $this->changed(
			array(
				'lease' => array(
					'owner'   => $owner,
					'since'   => $lease['since'],
					'expires' => $now + Limits::LEASE_SECONDS,
				),
			)
		);
	}

	/**
	 * Without the lease, only while the run owns it; null otherwise.
	 *
	 * @param string $owner The token of the run.
	 */
	public function without_lease( string $owner ): ?self {
		$lease = $this->lease();

		return null !== $lease && $lease['owner'] === $owner ? $this->changed( array( 'lease' => null ) ) : null;
	}

	/**
	 * With a job added.
	 *
	 * @param array{kind: string, origin: string, actor: int, ident: array<string, mixed>, units: list<array{k: string, id: int, sg: string, cg: string}>} $job The job (no id yet): the units carry the object (kind and id) or the item, and the strategy and the category of PageSpeed.
	 * @param int                                                                                                                                          $now The time.
	 * @return array{state: self|null, word: string, added: int} The new queue (null when nothing was added), a fixed word ("" for a job that was added, "invalid", "busy" for too many jobs that are not finished, "full" for too many units waiting, "duplicate" when every unit was waiting already) and the number of units added.
	 */
	public function with_job( array $job, int $now ): array {
		$refuse = static fn ( string $word ): array => array(
			'state' => null,
			'word'  => $word,
			'added' => 0,
		);

		// A central identity is for inspection and watchlist jobs only and must be exactly canonical; a direct identity is judged as before.
		// The same rules as the reader (read_job(), from_stored()) for every member that is newly stored, so that a central job never writes a document its own reader would refuse: a kind with an operation kind, a
		// known origin, an actor that is a whole number of at least 1, a valid identity, a time inside the reader's bound (it becomes "at" and the "nx" of every unit), and room to grow the next job id and the revision
		// (both are at most 2147483647 once written; the new id is the stored next id and the stored next id grows by one). Only these few members are checked, never the whole document again.
		if ( CentralToolIdentity::is_marked( $job['ident'] ) && (
			null === CentralToolOperation::kind_of_job( $job['kind'] )
			|| ! Shape::word( $job['origin'], array( self::MANUAL, self::SCHEDULE ) )
			|| ! Shape::whole( $job['actor'], 1, 2147483647 )
			|| ! Shape::whole( $now, 0, 4102444800 )
			|| ! Shape::whole( $this->data['next_job'], 1, 2147483646 )
			|| ! Shape::whole( $this->data['revision'], 0, 2147483646 )
			|| null === CentralToolIdentity::from_array( $job['ident'] )
		) ) {
			return $refuse( 'invalid' );
		}

		$counts = $this->counts();

		if ( $counts['active_jobs'] >= Limits::MAX_ACTIVE_JOBS ) {
			return $refuse( 'busy' );
		}

		/**
		 * Written by this class only.
		 *
		 * @var int $next
		 */
		$next    = $this->data['next_job'];
		$waiting = $this->waiting_keys( $job['kind'], $job['ident'] );
		$units   = array();

		foreach ( $job['units'] as $unit ) {
			$key = $unit['k'] . '|' . $unit['id'] . '|' . $unit['sg'] . '|' . $unit['cg'];

			if ( isset( $waiting[ $key ] ) ) {
				continue;
			}

			$waiting[ $key ] = true;
			$units[]         = array(
				'n'      => count( $units ),
				'st'     => self::PENDING,
				'k'      => $unit['k'],
				'id'     => $unit['id'],
				'sg'     => $unit['sg'],
				'cg'     => $unit['cg'],
				'a'      => 0,
				'nx'     => $now,
				'w'      => '',
				'ts'     => 0,
				'broker' => null,
			);
		}

		if ( array() === $units ) {
			return $refuse( 'duplicate' );
		}

		if ( count( $units ) > Limits::MAX_UNITS_PER_JOB ) {
			return $refuse( 'invalid' );
		}

		if ( $counts['pending'] + count( $units ) > Limits::MAX_PENDING_UNITS ) {
			return $refuse( 'full' );
		}

		// A central job's units must be units the reader accepts too (the object, strategy and category of its kind), so that nothing is written that would not be read back.
		if ( CentralToolIdentity::is_marked( $job['ident'] ) ) {
			foreach ( $units as $made ) {
				if ( null === self::read_unit( $made, $job['kind'], $job['ident'], false ) ) {
					return $refuse( 'invalid' );
				}
			}
		}

		$new = array(
			'id'     => $next,
			'kind'   => $job['kind'],
			'origin' => $job['origin'],
			'actor'  => $job['actor'],
			'at'     => $now,
			'end'    => 0,
			'state'  => self::ACTIVE,
			'ident'  => $job['ident'],
			'units'  => $units,
		);

		$jobs   = $this->jobs();
		$jobs[] = $new;

		$state = $this->changed(
			array(
				'next_job' => $next + 1,
				'jobs'     => $jobs,
			)
		);

		return array(
			'state' => $state->pruned( $now ),
			'word'  => '',
			'added' => count( $units ),
		);
	}

	/**
	 * With a unit marked sending (a try counted) before its request leaves; null when the unit is not one a run may send now (it was settled, cancelled or its time has not come).
	 *
	 * @param int $job  The id of the job.
	 * @param int $unit The number of the unit.
	 * @param int $now  The time.
	 */
	public function with_unit_begun( int $job, int $unit, int $now ): ?self {
		return $this->with_unit(
			$job,
			$unit,
			static fn ( array $old ): ?array => ( ( self::PENDING === $old['st'] || self::SENDING === $old['st'] ) && $old['nx'] <= $now )
				? array_merge(
					$old,
					array(
						'st' => self::SENDING,
						'a'  => $old['a'] + 1,
						'nx' => $now + Limits::LEASE_SECONDS,
					)
				)
				: null,
			$now
		);
	}

	/**
	 * With a unit that was sending settled: done, failed, skipped or cancelled, or (for a retry) pending again at a later time. Null when the unit is not sending any more (it was
	 * cancelled meanwhile: nothing of the run that sent it is recorded).
	 *
	 * @param int      $job      The id of the job.
	 * @param int      $unit     The number of the unit.
	 * @param string   $state    DONE, FAILED, SKIPPED, CANCELLED or PENDING (a retry).
	 * @param string   $word     The fixed word of what happened.
	 * @param int      $now      The time.
	 * @param int|null $retry_at The time of the next try, for PENDING only.
	 * @param bool     $refund   Whether the try that was counted when the unit was marked sending is given back (for a unit that was held back locally before anything was sent), for PENDING only.
	 */
	public function with_unit_settled( int $job, int $unit, string $state, string $word, int $now, ?int $retry_at = null, bool $refund = false ): ?self {
		$word = 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $word ) ? $word : 'unknown';

		if ( ! in_array( $state, array( self::DONE, self::FAILED, self::SKIPPED, self::CANCELLED, self::PENDING ), true ) ) {
			return null;
		}

		return $this->with_unit(
			$job,
			$unit,
			static function ( array $old ) use ( $state, $word, $now, $retry_at, $refund ): ?array {
				if ( self::SENDING !== $old['st'] ) {
					return null;
				}

				$retry = self::PENDING === $state ? max( $now, (int) $retry_at ) : $old['nx'];

				// A started central operation is never looked at sooner than the poll floor, whatever the caller asked for; its record (and its deadline) stay as they are for a retry, and go with a terminal state.
				if ( self::PENDING === $state && is_array( $old['broker'] ) && CentralToolOperation::STARTED === $old['broker']['state'] ) {
					$retry = max( $retry, $now + Limits::CENTRAL_POLL_FLOOR );
				}

				return array_merge(
					$old,
					array(
						'st'     => $state,
						'a'      => self::PENDING === $state && $refund ? max( 0, $old['a'] - 1 ) : $old['a'],
						'w'      => $word,
						'nx'     => $retry,
						'ts'     => self::PENDING === $state ? 0 : $now,
						'broker' => self::PENDING === $state ? $old['broker'] : null,
					)
				);
			},
			$now
		);
	}

	/**
	 * With a unit that has not been sent settled without a request (skipped: the target is gone, not eligible any more, the identity changed); null when it is not pending.
	 *
	 * @param int    $job  The id of the job.
	 * @param int    $unit The number of the unit.
	 * @param string $word The fixed word.
	 * @param int    $now  The time.
	 */
	public function with_unit_skipped( int $job, int $unit, string $word, int $now ): ?self {
		$word = 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $word ) ? $word : 'unknown';

		return $this->with_unit(
			$job,
			$unit,
			static fn ( array $old ): ?array => self::PENDING === $old['st'] || self::SENDING === $old['st']
				? array_merge(
					$old,
					array(
						'st'     => self::SKIPPED,
						'w'      => $word,
						'ts'     => $now,
						'broker' => null,
					)
				)
				: null,
			$now
		);
	}

	/**
	 * With a unit that has used all its tries given up (failed, word "max_attempts") without another request; null when it is not waiting.
	 *
	 * @param int $job  The id of the job.
	 * @param int $unit The number of the unit.
	 * @param int $now  The time.
	 */
	public function with_unit_exhausted( int $job, int $unit, int $now ): ?self {
		return $this->with_unit(
			$job,
			$unit,
			static fn ( array $old ): ?array => self::PENDING === $old['st'] || self::SENDING === $old['st']
				? array_merge(
					$old,
					array(
						'st'     => self::FAILED,
						'w'      => 'max_attempts',
						'ts'     => $now,
						'broker' => null,
					)
				)
				: null,
			$now
		);
	}

	/**
	 * With the operation record of a central unit written, BEFORE its first signed start request leaves: the first start time, the deadline (first_started + 900, never extended afterwards) and the canonical request.
	 * Applied only while the run's claim (run_unit_word(): the lease, the job, the actor, the identity, the very try and the record it captured) still holds, the job is a central inspection or watchlist job, the unit
	 * has no record yet (a record that exists is never replaced: "operation_exists") and the request is exactly canonical for the kind ("invalid"). Pure: the time is a parameter.
	 *
	 * @param string               $owner The token of the run.
	 * @param int                  $now   The time.
	 * @param array<string, mixed> $claim What the run captured (Permit::claim()).
	 * @param mixed                $input The canonical request.
	 * @return array{state: self|null, word: string} The new queue (null when nothing was changed) and "" or the fixed word of the refusal: a word of run_unit_word(), "not_central", "operation_exists", "invalid" or "unit_changed".
	 *
	 * @phpstan-param array{job: int, unit: int, attempt: int, kind: string, origin: string, actor: int, ident: array<string, mixed>, k: string, id: int, sg: string, cg: string, broker: array<string, mixed>|null} $claim
	 */
	public function with_central_started( string $owner, int $now, array $claim, mixed $input ): array {
		$found = $this->central_unit( $owner, $now, $claim );

		if ( is_string( $found ) ) {
			return self::refused_with( $found );
		}

		if ( null !== $found['unit']['broker'] ) {
			return self::refused_with( 'operation_exists' );
		}

		$operation = CentralToolOperation::starting( $found['kind'], $input, $now );

		if ( null === $operation ) {
			return self::refused_with( 'invalid' );
		}

		return $this->central_applied(
			$claim,
			static fn ( array $old ): array => array_merge( $old, array( 'broker' => $operation ) ),
			$now
		);
	}

	/**
	 * With the receipt of the first checked broker answer bound to the record of a central unit: the operation UUID, the six provenance values and the whole canonical echo (the frozen window of a watch included).
	 * Applied only while the run's claim holds and the record is "starting" with no receipt; the receipt must be exactly this job's and this request's (CentralToolOperation::with_receipt(): provenance equal to the
	 * identity, echo equal to the canonical echo under the job's property, else "receipt_mismatch"). A receipt that is already bound is never changed: the very same one is "unchanged" (nothing to write), another is
	 * "receipt_mismatch". After this change the operation id, echo and window cannot be changed by anything.
	 *
	 * @param string               $owner        The token of the run.
	 * @param int                  $now          The time.
	 * @param array<string, mixed> $claim        What the run captured (Permit::claim()).
	 * @param mixed                $operation_id The UUID the broker stated.
	 * @param mixed                $provenance   The six provenance values the broker stated.
	 * @param mixed                $echo         The canonical echo.
	 * @return array{state: self|null, word: string} The new queue (null when nothing was changed) and "" or the word of the refusal: a word of run_unit_word(), "not_central", "no_operation", "receipt_mismatch", "unchanged" or "unit_changed".
	 *
	 * @phpstan-param array{job: int, unit: int, attempt: int, kind: string, origin: string, actor: int, ident: array<string, mixed>, k: string, id: int, sg: string, cg: string, broker: array<string, mixed>|null} $claim
	 */
	public function with_central_receipt( string $owner, int $now, array $claim, mixed $operation_id, mixed $provenance, mixed $echo ): array {
		$found = $this->central_unit( $owner, $now, $claim );

		if ( is_string( $found ) ) {
			return self::refused_with( $found );
		}

		$operation = $found['unit']['broker'];

		if ( ! is_array( $operation ) ) {
			return self::refused_with( 'no_operation' );
		}

		$wanted = array(
			'operation_id' => $operation_id,
			'provenance'   => $provenance,
			'echo'         => $echo,
		);

		if ( CentralToolOperation::STARTED === $operation['state'] ) {
			return self::refused_with( $operation['receipt'] === $wanted ? 'unchanged' : 'receipt_mismatch' );
		}

		$bound = CentralToolOperation::with_receipt( $operation, $operation_id, $provenance, $echo, $found['job']['ident'] );

		if ( null === $bound ) {
			return self::refused_with( 'receipt_mismatch' );
		}

		return $this->central_applied(
			$claim,
			static fn ( array $old ): array => array_merge( $old, array( 'broker' => $bound ) ),
			$now
		);
	}

	/**
	 * With a central unit that was sending put back to pending to look at its receipt again: the record stays as it is (the deadline is not moved), the try that was counted when the unit was marked sending is given
	 * back (a pending answer is no provider retry and spends none), and the next look is at the earliest Limits::CENTRAL_POLL_FLOOR seconds from now and not before the time the broker asked for. Applied only
	 * while the run's claim holds and the record is "started". Past the deadline no look is scheduled ("deadline": the caller ends the unit with a terminal state instead of waiting).
	 *
	 * @param string               $owner    The token of the run.
	 * @param int                  $now      The time.
	 * @param array<string, mixed> $claim    What the run captured (Permit::claim()).
	 * @param int|null             $retry_at The time the broker asked to wait for, null for none.
	 * @return array{state: self|null, word: string} The new queue (null when nothing was changed) and "" or the word of the refusal: a word of run_unit_word(), "not_central", "no_receipt", "deadline" or "unit_changed".
	 *
	 * @phpstan-param array{job: int, unit: int, attempt: int, kind: string, origin: string, actor: int, ident: array<string, mixed>, k: string, id: int, sg: string, cg: string, broker: array<string, mixed>|null} $claim
	 */
	public function with_central_waiting( string $owner, int $now, array $claim, ?int $retry_at = null ): array {
		$found = $this->central_unit( $owner, $now, $claim );

		if ( is_string( $found ) ) {
			return self::refused_with( $found );
		}

		$operation = $found['unit']['broker'];

		if ( ! is_array( $operation ) || CentralToolOperation::STARTED !== $operation['state'] ) {
			return self::refused_with( 'no_receipt' );
		}

		$at = CentralToolOperation::poll_after( $operation, $now, $retry_at );

		if ( null === $at ) {
			return self::refused_with( 'deadline' );
		}

		return $this->central_applied(
			$claim,
			static fn ( array $old ): array => array_merge(
				$old,
				array(
					'st' => self::PENDING,
					'a'  => max( 0, $old['a'] - 1 ),
					'w'  => 'pending',
					'nx' => $at,
					'ts' => 0,
				)
			),
			$now
		);
	}

	/**
	 * With a job cancelled: every unit that waits (pending or sending) is cancelled in this document. A request that is being sent cannot be called back, and this change does not stop the run that sends it:
	 * the queue never records that unit as settled by that run (run_unit_word() refuses it), and the run does not write its result when its look before the write sees the job closed, but the queue row and the
	 * result row are two rows, so a run that passed that look can still write between the look and the write, or between the write and its look after it (see the Runner). A cancel therefore does not promise
	 * that a result of a unit that was being sent is stored nowhere. Null when there is no such active job.
	 *
	 * @param int    $id   The id of the job.
	 * @param string $word The fixed word of the reason.
	 * @param int    $now  The time.
	 */
	public function with_job_cancelled( int $id, string $word, int $now ): ?self {
		return $this->cancelled_where( static fn ( array $job ): bool => $job['id'] === $id, $word, $now );
	}

	/**
	 * With every active job of a kind (or of every kind) cancelled; null when there is none.
	 *
	 * @param string|null $kind  A kind of job, null for all.
	 * @param string      $word  The fixed word of the reason.
	 * @param int         $now   The time.
	 * @param int|null    $actor Only the jobs of this person, null for every person.
	 */
	public function with_jobs_cancelled( ?string $kind, string $word, int $now, ?int $actor = null ): ?self {
		return $this->cancelled_where( static fn ( array $job ): bool => ( null === $kind || $job['kind'] === $kind ) && ( null === $actor || $job['actor'] === $actor ), $word, $now );
	}

	/**
	 * With every active job of ONE grant cancelled, whatever property it was made for: the jobs of Search Console work whose identity has exactly this service, site, client, authorization and
	 * scope (a field by field, strict comparison; the property is not compared). Every unit that waits (pending or sending) of those jobs is cancelled in this document with the word, so that a
	 * run that took one of them finds its job closed (run_unit_word(): "job_closed") and records nothing for it. A job of PageSpeed (which has no grant), a job of another grant (another
	 * authorization, client, site or scope: a connection made after the disconnect included), and a job that is already finished are not touched. Null when there is none to cancel. A request
	 * that is already on its way cannot be called back, and a run that passed its last look before this change can still write between that look and its write: this is the document, not
	 * that run (see the Runner). Pure.
	 *
	 * @param array{service: string, site: int, client: string, authorization: string, scope: string} $grant The grant (the parts of a report binding without its property).
	 * @param string                                                                                  $word  The fixed word of the reason.
	 * @param int                                                                                     $now   The time.
	 */
	public function with_grant_cancelled( array $grant, string $word, int $now ): ?self {
		return $this->cancelled_where(
			static fn ( array $job ): bool => self::PAGESPEED !== $job['kind'] && ! CentralToolIdentity::is_marked( $job['ident'] )
				&& $job['ident']['service'] === $grant['service'] && $job['ident']['site'] === $grant['site'] && $job['ident']['client'] === $grant['client']
				&& $job['ident']['authorization'] === $grant['authorization'] && $job['ident']['scope'] === $grant['scope'],
			$word,
			$now
		);
	}

	/**
	 * With the waiting units of one object (or item) of one kind of job cancelled, in every active job; a job whose last waiting unit this was is finished (done, partial or failed by its other units).
	 * Null when no such unit waits.
	 *
	 * @param string $kind      The kind of job.
	 * @param string $unit_kind The kind of the unit ("post", "term", "url" or "item").
	 * @param int    $id        The ID of the object or item.
	 * @param string $word      The fixed word of the reason.
	 * @param int    $now       The time.
	 */
	public function with_units_cancelled( string $kind, string $unit_kind, int $id, string $word, int $now ): ?self {
		$word    = 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $word ) ? $word : 'cancelled';
		$changed = false;
		$jobs    = array();

		foreach ( $this->jobs() as $job ) {
			if ( self::ACTIVE !== $job['state'] || $job['kind'] !== $kind ) {
				$jobs[] = $job;

				continue;
			}

			$units = array();
			$hit   = false;

			foreach ( $job['units'] as $unit ) {
				if ( ( self::PENDING === $unit['st'] || self::SENDING === $unit['st'] ) && $unit['k'] === $unit_kind && $unit['id'] === $id ) {
					$hit     = true;
					$units[] = array_merge(
						$unit,
						array(
							'st'     => self::CANCELLED,
							'w'      => $word,
							'ts'     => $now,
							'broker' => null,
						)
					);

					continue;
				}

				$units[] = $unit;
			}

			if ( ! $hit ) {
				$jobs[] = $job;

				continue;
			}

			$changed = true;
			$jobs[]  = self::settled_job( array_merge( $job, array( 'units' => $units ) ), $now );
		}

		return $changed ? $this->changed( array( 'jobs' => $jobs ) )->pruned( $now ) : null;
	}

	/**
	 * With the finished jobs removed.
	 *
	 * @param int $now The time.
	 */
	public function with_finished_cleared( int $now ): ?self {
		$jobs = array_values( array_filter( $this->jobs(), static fn ( array $job ): bool => self::ACTIVE === $job['state'] ) );

		return count( $jobs ) === count( $this->jobs() ) ? null : $this->changed( array( 'jobs' => $jobs ) )->pruned( $now );
	}

	/**
	 * With the next scheduled job of a kind due at a time.
	 *
	 * @param string $kind WATCHLIST or PAGESPEED.
	 * @param int    $time The time, 0 for never.
	 */
	public function with_due( string $kind, int $time ): ?self {
		if ( ! in_array( $kind, array( self::WATCHLIST, self::PAGESPEED ), true ) || $this->due( $kind ) === $time ) {
			return null;
		}

		/**
		 * Written by this class only.
		 *
		 * @var array<string, int> $due
		 */
		$due          = $this->data['due'];
		$due[ $kind ] = max( 0, $time );

		return $this->changed( array( 'due' => $due ) );
	}

	/**
	 * Why a request of an endpoint may not be sent now, and when it may: a cooldown of the provider's problem first, then the budget of the minute and of the Pacific day. Nothing changes.
	 *
	 * @param string $endpoint One of the Limits::ENDPOINT constants.
	 * @param string $scope    The scope of the budget (16 hexadecimal characters: the identity).
	 * @param int    $now      The time.
	 * @param int    $minute   The most requests of a minute.
	 * @param int    $day      The most requests of a Pacific day.
	 * @return array{word: string, retry_at: int}|null Null when the request may be sent.
	 */
	public function refusal( string $endpoint, string $scope, int $now, int $minute, int $day ): ?array {
		foreach ( $this->cooldowns() as $cooling ) {
			if ( $cooling['e'] === $endpoint && $cooling['s'] === $scope && $cooling['until'] > $now ) {
				return array(
					'word'     => 'cooldown',
					'retry_at' => $cooling['until'],
				);
			}
		}

		$today = self::pacific_day( $now );
		$when  = intdiv( $now, 60 );

		foreach ( $this->buckets() as $bucket ) {
			if ( $bucket['e'] !== $endpoint || $bucket['s'] !== $scope ) {
				continue;
			}

			if ( $bucket['d'] === $today['label'] && $bucket['dc'] >= $day ) {
				return array(
					'word'     => 'budget_day',
					'retry_at' => $today['resets'],
				);
			}

			if ( $bucket['m'] === $when && $bucket['mc'] >= $minute ) {
				return array(
					'word'     => 'budget_minute',
					'retry_at' => ( $when + 1 ) * 60,
				);
			}
		}

		return null;
	}

	/**
	 * With one request of an endpoint counted against its budget; null when it may not be sent now (see refusal()).
	 *
	 * @param string $endpoint One of the Limits::ENDPOINT constants.
	 * @param string $scope    The scope of the budget (16 hexadecimal characters).
	 * @param int    $now      The time.
	 * @param int    $minute   The most requests of a minute.
	 * @param int    $day      The most requests of a Pacific day.
	 */
	public function with_reserved( string $endpoint, string $scope, int $now, int $minute, int $day ): ?self {
		if ( null !== $this->refusal( $endpoint, $scope, $now, $minute, $day ) || ! Shape::hex( $scope, 16 ) ) {
			return null;
		}

		$today   = self::pacific_day( $now );
		$when    = intdiv( $now, 60 );
		$buckets = array();
		$found   = false;

		foreach ( $this->buckets() as $bucket ) {
			if ( $bucket['e'] === $endpoint && $bucket['s'] === $scope ) {
				$found  = true;
				$bucket = array(
					'e'  => $endpoint,
					's'  => $scope,
					'm'  => $when,
					'mc' => ( $bucket['m'] === $when ? $bucket['mc'] : 0 ) + 1,
					'd'  => $today['label'],
					'dc' => ( $bucket['d'] === $today['label'] ? $bucket['dc'] : 0 ) + 1,
				);
			}

			$buckets[] = $bucket;
		}

		if ( ! $found ) {
			$buckets[] = array(
				'e'  => $endpoint,
				's'  => $scope,
				'm'  => $when,
				'mc' => 1,
				'd'  => $today['label'],
				'dc' => 1,
			);
		}

		return $this->changed( array( 'budget' => $buckets ) )->pruned( $now );
	}

	/**
	 * With a cooldown of an endpoint set after the provider said the quota is used up or the service had a problem. The count of problems in a row grows with each one.
	 *
	 * @param string $endpoint    One of the Limits::ENDPOINT constants.
	 * @param string $scope       The scope (16 hexadecimal characters).
	 * @param int    $now         The time.
	 * @param int    $retry_after The seconds the provider asked to wait, 0 for none.
	 * @param string $word        The fixed word of the problem.
	 */
	public function with_cooldown( string $endpoint, string $scope, int $now, int $retry_after, string $word ): ?self {
		if ( ! Shape::hex( $scope, 16 ) || ! in_array( $endpoint, array( Limits::ENDPOINT_INSPECTION, Limits::ENDPOINT_SEARCH, Limits::ENDPOINT_PAGESPEED ), true ) ) {
			return null;
		}

		$word  = 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $word ) ? $word : 'unknown';
		$count = 1;
		$kept  = array();

		foreach ( $this->cooldowns() as $cooling ) {
			if ( $cooling['e'] === $endpoint && $cooling['s'] === $scope ) {
				$count = $cooling['n'] + 1;

				continue;
			}

			$kept[] = $cooling;
		}

		$kept[] = array(
			'e'     => $endpoint,
			's'     => $scope,
			'until' => $now + self::cooldown_length( $count, $retry_after ),
			'n'     => min( 20, $count ),
			'w'     => $word,
		);

		return $this->changed( array( 'cooldown' => $kept ) );
	}

	/**
	 * With the cooldown of an endpoint cleared (a request was answered); null when there was none.
	 *
	 * @param string $endpoint One of the Limits::ENDPOINT constants.
	 * @param string $scope    The scope.
	 */
	public function with_cooldown_cleared( string $endpoint, string $scope ): ?self {
		$kept = array_values( array_filter( $this->cooldowns(), static fn ( array $cooling ): bool => $cooling['e'] !== $endpoint || $cooling['s'] !== $scope ) );

		return count( $kept ) === count( $this->cooldowns() ) ? null : $this->changed( array( 'cooldown' => $kept ) );
	}

	/**
	 * The cooldowns now in force or kept for the screen.
	 *
	 * @return list<array{e: string, s: string, until: int, n: int, w: string}>
	 */
	public function cooldowns(): array {
		/**
		 * Written by this class only.
		 *
		 * @var list<array{e: string, s: string, until: int, n: int, w: string}> $cooldown
		 */
		$cooldown = $this->data['cooldown'];

		return $cooldown;
	}

	/**
	 * The budget buckets.
	 *
	 * @return list<array{e: string, s: string, m: int, mc: int, d: string, dc: int}>
	 */
	public function buckets(): array {
		/**
		 * Written by this class only.
		 *
		 * @var list<array{e: string, s: string, m: int, mc: int, d: string, dc: int}> $budget
		 */
		$budget = $this->data['budget'];

		return $budget;
	}

	/**
	 * A copy with the retention applied: finished jobs older than the retention (and the oldest finished jobs beyond the bound) are removed, and so are budget buckets of earlier days and
	 * cooldowns that ended more than an hour ago. Active jobs are never removed. The revision is not raised again (the caller's change raised it).
	 *
	 * @param int $now The time.
	 */
	public function pruned( int $now ): self {
		$oldest = $now - Limits::FINISHED_JOB_DAYS * 86400;
		$jobs   = array_values( array_filter( $this->jobs(), static fn ( array $job ): bool => self::ACTIVE === $job['state'] || $job['end'] >= $oldest ) );
		$size   = count( $jobs );

		while ( $size > Limits::MAX_JOBS ) {
			$victim = null;

			foreach ( $jobs as $index => $job ) {
				if ( self::ACTIVE !== $job['state'] && ( null === $victim || $job['end'] < $jobs[ $victim ]['end'] ) ) {
					$victim = $index;
				}
			}

			if ( null === $victim ) {
				break;
			}

			unset( $jobs[ $victim ] );

			$jobs = array_values( $jobs );
			$size = count( $jobs );
		}

		$today     = self::pacific_day( $now );
		$yesterday = self::pacific_day( $now - 86400 );
		$budget    = array_values( array_filter( $this->buckets(), static fn ( array $bucket ): bool => $bucket['d'] === $today['label'] || $bucket['d'] === $yesterday['label'] ) );
		$cooldown  = array_values( array_filter( $this->cooldowns(), static fn ( array $cooling ): bool => $cooling['until'] > $now - 3600 ) );

		return new self(
			array_merge(
				$this->data,
				array(
					'jobs'     => $jobs,
					'budget'   => $budget,
					'cooldown' => $cooldown,
				)
			)
		);
	}

	/**
	 * With the retention applied as a change of its own (the revision grows); null when there is nothing to remove.
	 *
	 * @param int $now The time.
	 */
	public function with_retention( int $now ): ?self {
		$next = $this->pruned( $now );

		return $next->data === $this->data ? null : $next->changed( array() );
	}

	/**
	 * A copy with some fields replaced and the revision raised by one.
	 *
	 * @param array<string, mixed> $patch The replaced fields.
	 */
	private function changed( array $patch ): self {
		$data             = array_merge( $this->data, $patch );
		$data['revision'] = $this->revision() + 1;

		return new self( $data );
	}

	/**
	 * The keys of the units of the active jobs of a kind and an identity that still wait: a unit that waits already is never added twice.
	 *
	 * @param string               $kind  The kind of job.
	 * @param array<string, mixed> $ident The identity of the job.
	 * @return array<string, bool>
	 */
	private function waiting_keys( string $kind, array $ident ): array {
		$keys = array();

		foreach ( $this->jobs() as $job ) {
			if ( self::ACTIVE !== $job['state'] || $job['kind'] !== $kind || $job['ident'] !== $ident ) {
				continue;
			}

			foreach ( $job['units'] as $unit ) {
				if ( self::PENDING === $unit['st'] || self::SENDING === $unit['st'] ) {
					$keys[ $unit['k'] . '|' . $unit['id'] . '|' . $unit['sg'] . '|' . $unit['cg'] ] = true;
				}
			}
		}

		return $keys;
	}

	/**
	 * The result of a change that was not made.
	 *
	 * @param string $word The fixed word.
	 * @return array{state: null, word: string}
	 */
	private static function refused_with( string $word ): array {
		return array(
			'state' => null,
			'word'  => $word,
		);
	}

	/**
	 * The job, the unit and the operation kind of a central unit that the run's claim still holds for (run_unit_word(): lease, job, actor, identity, the very try, the record), or the word that says why not.
	 *
	 * @param string               $owner The token of the run.
	 * @param int                  $now   The time.
	 * @param array<string, mixed> $claim What the run captured.
	 * @return array{job: array<string, mixed>, unit: array<string, mixed>, kind: string}|string
	 *
	 * @phpstan-param array{job: int, unit: int, attempt: int, kind: string, origin: string, actor: int, ident: array<string, mixed>, k: string, id: int, sg: string, cg: string, broker: array<string, mixed>|null} $claim
	 */
	private function central_unit( string $owner, int $now, array $claim ): array|string {
		$word = $this->run_unit_word( $owner, $now, $claim );

		if ( '' !== $word ) {
			return $word;
		}

		$job  = $this->job( $claim['job'] );
		$kind = null === $job ? null : CentralToolOperation::kind_of_job( $job['kind'] );

		if ( null === $job || null === $kind || ! CentralToolIdentity::is_marked( $job['ident'] ) ) {
			return 'not_central';
		}

		foreach ( $job['units'] as $unit ) {
			if ( $unit['n'] === $claim['unit'] ) {
				return array(
					'job'  => $job,
					'unit' => $unit,
					'kind' => $kind,
				);
			}
		}

		return 'unit_gone';
	}

	/**
	 * Applies a pure change to the unit of a claim and returns it in the shape of the central changes.
	 *
	 * @param array<string, mixed> $claim  What the run captured.
	 * @param \Closure             $change Takes the unit, returns the new unit.
	 * @param int                  $now    The time.
	 * @return array{state: self|null, word: string}
	 *
	 * @phpstan-param array{job: int, unit: int, attempt: int, kind: string, origin: string, actor: int, ident: array<string, mixed>, k: string, id: int, sg: string, cg: string, broker: array<string, mixed>|null} $claim
	 * @phpstan-param \Closure(array<string, mixed>): array<string, mixed> $change
	 */
	private function central_applied( array $claim, \Closure $change, int $now ): array {
		$next = $this->with_unit( $claim['job'], $claim['unit'], $change, $now );

		return null === $next
			? self::refused_with( 'unit_changed' )
			: array(
				'state' => $next,
				'word'  => '',
			);
	}

	/**
	 * With one unit changed by a pure function; the state of its job is worked out again. Null when the job or the unit does not exist or the function refuses (returns null).
	 *
	 * @param int                                                         $job    The id of the job.
	 * @param int                                                         $unit   The number of the unit.
	 * @param \Closure(array<string, mixed>): (array<string, mixed>|null) $change Takes the unit, returns the new unit or null for no change.
	 * @param int                                                         $now    The time.
	 */
	private function with_unit( int $job, int $unit, \Closure $change, int $now ): ?self {
		$jobs  = array();
		$found = false;

		foreach ( $this->jobs() as $one ) {
			if ( $one['id'] !== $job ) {
				$jobs[] = $one;

				continue;
			}

			if ( self::ACTIVE !== $one['state'] ) {
				return null;
			}

			$units = array();

			foreach ( $one['units'] as $old ) {
				if ( $old['n'] === $unit ) {
					$new = $change( $old );

					if ( null === $new ) {
						return null;
					}

					$found   = true;
					$units[] = $new;

					continue;
				}

				$units[] = $old;
			}

			$jobs[] = self::settled_job( array_merge( $one, array( 'units' => $units ) ), $now );
		}

		return $found ? $this->changed( array( 'jobs' => $jobs ) )->pruned( $now ) : null;
	}

	/**
	 * A job with its state worked out from its units: active while a unit waits; otherwise done, partial or failed (a job that was cancelled stays cancelled).
	 *
	 * @param array<string, mixed> $job The job.
	 * @param int                  $now The time.
	 * @return array<string, mixed>
	 */
	private static function settled_job( array $job, int $now ): array {
		$done    = 0;
		$waiting = 0;

		foreach ( $job['units'] as $unit ) {
			if ( self::PENDING === $unit['st'] || self::SENDING === $unit['st'] ) {
				++$waiting;
			} elseif ( self::DONE === $unit['st'] ) {
				++$done;
			}
		}

		if ( $waiting > 0 ) {
			return array_merge(
				$job,
				array(
					'state' => self::ACTIVE,
					'end'   => 0,
				)
			);
		}

		$state = count( $job['units'] ) === $done ? self::DONE : ( $done > 0 ? self::PARTIAL : self::FAILED );

		return array_merge(
			$job,
			array(
				'state' => $state,
				'end'   => $now,
			)
		);
	}

	/**
	 * With the active jobs a test picks cancelled.
	 *
	 * @param \Closure $pick Whether a job is cancelled.
	 * @param string   $word The fixed word of the reason.
	 * @param int      $now  The time.
	 *
	 * @phpstan-param \Closure(array<string, mixed>): bool $pick
	 */
	private function cancelled_where( \Closure $pick, string $word, int $now ): ?self {
		$word    = 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $word ) ? $word : 'cancelled';
		$changed = false;
		$jobs    = array();

		foreach ( $this->jobs() as $job ) {
			if ( self::ACTIVE !== $job['state'] || ! $pick( $job ) ) {
				$jobs[] = $job;

				continue;
			}

			$changed = true;
			$units   = array();

			foreach ( $job['units'] as $unit ) {
				$waits   = self::PENDING === $unit['st'] || self::SENDING === $unit['st'];
				$units[] = $waits ? array_merge(
					$unit,
					array(
						'st'     => self::CANCELLED,
						'w'      => $word,
						'ts'     => $now,
						'broker' => null,
					)
				) : $unit;
			}

			$jobs[] = array_merge(
				$job,
				array(
					'state' => self::CANCELLED,
					'end'   => $now,
					'units' => $units,
				)
			);
		}

		return $changed ? $this->changed( array( 'jobs' => $jobs ) )->pruned( $now ) : null;
	}

	/**
	 * Reads the stored lease. False when it is not valid, null when there is none.
	 *
	 * @param mixed $value The stored value.
	 * @return array{owner: string, since: int, expires: int}|null|false
	 */
	private static function read_lease( mixed $value ): array|null|false {
		if ( null === $value ) {
			return null;
		}

		if ( ! Shape::exact( $value, array( 'owner', 'since', 'expires' ) ) || ! Shape::hex( $value['owner'], 32 ) || ! Shape::whole( $value['since'], 0, 4102444800 ) || ! Shape::whole( $value['expires'], 0, 4102444800 ) ) {
			return false;
		}

		return array(
			'owner'   => (string) $value['owner'],
			'since'   => $value['since'],
			'expires' => $value['expires'],
		);
	}

	/**
	 * Reads the stored jobs; null when they are not exactly what with_job() writes.
	 *
	 * @param mixed $value  The stored list.
	 * @param int   $next   The stored next id (every job id is below it).
	 * @param bool  $legacy Whether the document is version 1 (direct and PageSpeed jobs only, units without "broker"): it is read by exactly the old rule and given the version 2 shape.
	 * @return list<array<string, mixed>>|null
	 */
	private static function read_jobs( mixed $value, int $next, bool $legacy ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > Limits::MAX_JOBS ) {
			return null;
		}

		$jobs    = array();
		$last    = 0;
		$active  = 0;
		$pending = 0;

		foreach ( $value as $stored ) {
			$job = self::read_job( $stored, $next, $legacy );

			// The jobs are kept oldest first, each id once.
			if ( null === $job || $job['id'] <= $last ) {
				return null;
			}

			$last = $job['id'];

			if ( self::ACTIVE === $job['state'] ) {
				++$active;
			}

			foreach ( $job['units'] as $unit ) {
				if ( self::PENDING === $unit['st'] || self::SENDING === $unit['st'] ) {
					++$pending;
				}
			}

			$jobs[] = $job;
		}

		return $active <= Limits::MAX_ACTIVE_JOBS && $pending <= Limits::MAX_PENDING_UNITS ? $jobs : null;
	}

	/**
	 * Reads one stored job.
	 *
	 * @param mixed $job    The stored job.
	 * @param int   $next   The next job id.
	 * @param bool  $legacy Whether the document is version 1 (only a direct identity and units without "broker").
	 * @return array<string, mixed>|null
	 */
	private static function read_job( mixed $job, int $next, bool $legacy ): ?array {
		$keys = array( 'id', 'kind', 'origin', 'actor', 'at', 'end', 'state', 'ident', 'units' );

		if ( ! Shape::exact( $job, $keys ) || ! Shape::whole( $job['id'], 1, 2147483647 ) || $job['id'] >= $next || ! Shape::word( $job['kind'], self::KINDS ) || ! Shape::word( $job['origin'], array( self::MANUAL, self::SCHEDULE ) ) || ! Shape::whole( $job['actor'], 0, 2147483647 ) || ! Shape::whole( $job['at'], 0, 4102444800 ) || ! Shape::whole( $job['end'], 0, 4102444800 ) || ! Shape::word( $job['state'], array( self::ACTIVE, self::DONE, self::PARTIAL, self::FAILED, self::CANCELLED ) ) ) {
			return null;
		}

		$kind    = (string) $job['kind'];
		$central = ! $legacy && CentralToolIdentity::is_marked( $job['ident'] );

		// A central identity belongs to an inspection or watchlist job of a positive actor; a marked value that is not one is invalid and is never read as a direct identity.
		if ( $central ) {
			$ident = null !== CentralToolOperation::kind_of_job( $kind ) && Shape::whole( $job['actor'], 1, 2147483647 ) ? CentralToolIdentity::from_array( $job['ident'] ) : null;
		} else {
			$ident = self::read_ident( $job['ident'], self::PAGESPEED === $kind );
		}

		$list = $job['units'];

		if ( null === $ident || ! is_array( $list ) || ! array_is_list( $list ) || array() === $list || count( $list ) > Limits::MAX_UNITS_PER_JOB || ( self::ACTIVE === $job['state'] ) !== ( 0 === $job['end'] ) ) {
			return null;
		}

		$units = array();

		foreach ( $list as $index => $stored ) {
			$unit = self::read_unit( $stored, $kind, $central ? $ident : null, $legacy );

			if ( null === $unit || $unit['n'] !== $index ) {
				return null;
			}

			$units[] = $unit;
		}

		return array(
			'id'     => $job['id'],
			'kind'   => $kind,
			'origin' => (string) $job['origin'],
			'actor'  => $job['actor'],
			'at'     => $job['at'],
			'end'    => $job['end'],
			'state'  => (string) $job['state'],
			'ident'  => $ident,
			'units'  => $units,
		);
	}

	/**
	 * Reads the stored identity of a job.
	 *
	 * @param mixed $value      The stored identity.
	 * @param bool  $pagespeed  Whether the job is a PageSpeed job.
	 * @return array{service: string, site: int, client: string, authorization: string, scope: string, property: string, key: string}|null
	 */
	private static function read_ident( mixed $value, bool $pagespeed ): ?array {
		if ( ! Shape::exact( $value, array( 'service', 'site', 'client', 'authorization', 'scope', 'property', 'key' ) ) || ! Shape::whole( $value['site'], 0, 2147483647 ) ) {
			return null;
		}

		if ( $pagespeed ) {
			$valid = 'pagespeed' === $value['service'] && '' === $value['client'] && '' === $value['authorization'] && '' === $value['scope'] && '' === $value['property'] && Shape::hex( $value['key'], 16 );
		} else {
			$valid = 'search_console' === $value['service'] && Shape::hex( $value['client'], 16 ) && Shape::hex( $value['authorization'], 16 ) && '' === $value['key']
				&& is_string( $value['scope'] ) && 1 === preg_match( '#^[\x21-\x7e ]{0,300}$#D', $value['scope'] )
				&& is_string( $value['property'] ) && '' !== $value['property'] && Service::is_property( Service::SEARCH_CONSOLE, $value['property'] );
		}

		return $valid
			? array(
				'service'       => (string) $value['service'],
				'site'          => $value['site'],
				'client'        => (string) $value['client'],
				'authorization' => (string) $value['authorization'],
				'scope'         => (string) $value['scope'],
				'property'      => (string) $value['property'],
				'key'           => (string) $value['key'],
			)
			: null;
	}

	/**
	 * Reads one stored unit of a job of a kind.
	 *
	 * @param mixed                     $unit    The stored unit.
	 * @param string                    $kind    The kind of its job.
	 * @param array<string, mixed>|null $central The valid central identity of its job, null for a direct job.
	 * @param bool                      $legacy  Whether the document is version 1 (no "broker" member: the unit is given "broker" null).
	 * @return array{n: int, st: string, k: string, id: int, sg: string, cg: string, a: int, nx: int, w: string, ts: int, broker: array<string, mixed>|null}|null
	 */
	private static function read_unit( mixed $unit, string $kind, ?array $central, bool $legacy ): ?array {
		$keys = array( 'n', 'st', 'k', 'id', 'sg', 'cg', 'a', 'nx', 'w', 'ts' );

		if ( ! $legacy ) {
			$keys[] = 'broker';
		}

		if ( ! Shape::exact( $unit, $keys ) || ! Shape::whole( $unit['n'], 0, Limits::MAX_UNITS_PER_JOB ) || ! Shape::word( $unit['st'], array( self::PENDING, self::SENDING, self::DONE, self::FAILED, self::SKIPPED, self::CANCELLED ) ) ) {
			return null;
		}

		if ( self::WATCHLIST === $kind ) {
			$shape = 'item' === $unit['k'] && '' === $unit['sg'] && '' === $unit['cg'];
		} elseif ( self::PAGESPEED === $kind ) {
			$shape = Shape::word( $unit['k'], Results::KINDS ) && Shape::word( $unit['sg'], PageSpeedRequest::STRATEGIES ) && Shape::word( $unit['cg'], PageSpeedRequest::CATEGORIES );
		} else {
			$shape = Shape::word( $unit['k'], Results::KINDS ) && '' === $unit['sg'] && '' === $unit['cg'];
		}

		$valid = $shape && Shape::whole( $unit['id'], 1, 9007199254740991 ) && Shape::whole( $unit['a'], 0, Limits::MAX_ATTEMPTS + 1 )
			&& Shape::whole( $unit['nx'], 0, 4102444800 ) && is_string( $unit['w'] ) && 1 === preg_match( '/^[a-z0-9_]{0,40}$/D', $unit['w'] ) && Shape::whole( $unit['ts'], 0, 4102444800 );

		if ( ! $valid ) {
			return null;
		}

		// Only a unit that waits, in a central job, may hold an operation record, and only one that is canonical for the job's identity and kind: this is what bounds the document (Limits::QUEUE_BYTES).
		$broker = $legacy ? null : $unit['broker'];

		if ( null !== $broker ) {
			$waits = QueueState::PENDING === $unit['st'] || QueueState::SENDING === $unit['st'];
			$read  = null === $central || ! $waits ? null : CentralToolOperation::read( $broker, $central );

			if ( null === $read || CentralToolOperation::kind_of_job( $kind ) !== $read['kind'] ) {
				return null;
			}
		}

		return array(
			'n'      => $unit['n'],
			'st'     => (string) $unit['st'],
			'k'      => (string) $unit['k'],
			'id'     => $unit['id'],
			'sg'     => (string) $unit['sg'],
			'cg'     => (string) $unit['cg'],
			'a'      => $unit['a'],
			'nx'     => $unit['nx'],
			'w'      => (string) $unit['w'],
			'ts'     => $unit['ts'],
			'broker' => $broker,
		);
	}

	/**
	 * Reads the stored budget buckets.
	 *
	 * @param mixed $value The stored list.
	 * @return list<array{e: string, s: string, m: int, mc: int, d: string, dc: int}>|null
	 */
	private static function read_budget( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > 24 ) {
			return null;
		}

		$endpoints = array( Limits::ENDPOINT_INSPECTION, Limits::ENDPOINT_SEARCH, Limits::ENDPOINT_PAGESPEED );
		$clean     = array();

		foreach ( $value as $bucket ) {
			$valid = Shape::exact( $bucket, array( 'e', 's', 'm', 'mc', 'd', 'dc' ) ) && Shape::word( $bucket['e'], $endpoints ) && Shape::hex( $bucket['s'], 16 )
				&& Shape::whole( $bucket['m'], 0, 68000000 ) && Shape::whole( $bucket['mc'], 0, 100000 )
				&& is_string( $bucket['d'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $bucket['d'] ) && Shape::whole( $bucket['dc'], 0, 1000000 );

			if ( ! $valid ) {
				return null;
			}

			$clean[] = array(
				'e'  => (string) $bucket['e'],
				's'  => (string) $bucket['s'],
				'm'  => $bucket['m'],
				'mc' => $bucket['mc'],
				'd'  => (string) $bucket['d'],
				'dc' => $bucket['dc'],
			);
		}

		return $clean;
	}

	/**
	 * Reads the stored cooldowns.
	 *
	 * @param mixed $value The stored list.
	 * @return list<array{e: string, s: string, until: int, n: int, w: string}>|null
	 */
	private static function read_cooldown( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > 24 ) {
			return null;
		}

		$endpoints = array( Limits::ENDPOINT_INSPECTION, Limits::ENDPOINT_SEARCH, Limits::ENDPOINT_PAGESPEED );
		$clean     = array();

		foreach ( $value as $cooling ) {
			$valid = Shape::exact( $cooling, array( 'e', 's', 'until', 'n', 'w' ) ) && Shape::word( $cooling['e'], $endpoints ) && Shape::hex( $cooling['s'], 16 )
				&& Shape::whole( $cooling['until'], 0, 4102444800 ) && Shape::whole( $cooling['n'], 1, 20 ) && is_string( $cooling['w'] ) && 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $cooling['w'] );

			if ( ! $valid ) {
				return null;
			}

			$clean[] = array(
				'e'     => (string) $cooling['e'],
				's'     => (string) $cooling['s'],
				'until' => $cooling['until'],
				'n'     => $cooling['n'],
				'w'     => (string) $cooling['w'],
			);
		}

		return $clean;
	}
}
