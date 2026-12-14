<?php
/**
 * One background job: its parameters, checkpoint, counters and outcome.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

use MagneroSEO\Domain\Analysis\Document;

/**
 * An immutable job record. A job is a type (which handler runs it), small scalar parameters, a checkpoint (stage, cursor,
 * counters) that lets it resume after any interruption, and the bookkeeping of retries and outcome. It holds no content, no
 * URL, no title and no message of an exception: only codes and numbers.
 *
 * Stored form (short keys): id, t type, s status, p params, c cursor, g stage, n processed, m total (null when unknown), k counters,
 * a attempts at the current checkpoint, r user retries, e last error code, cr created, up updated, sa started, fi finished,
 * nx earliest next run, x cancel requested, u user id, rg run generation.
 *
 * The run generation is the number of runs that have taken the job: the runner adds one every time it marks the job as running, before it hands the batch to the
 * handler, and it writes the result of a batch only to a job that still has the generation that run took. It is how a run whose lease ended is told from the run
 * that took the job over, whether that run has written a checkpoint yet or not (the job stands at one checkpoint from the moment the second run marks it until that
 * run writes its own). It only grows, it is changed by nothing else (a cancel request, a retry of a person and a batch do not change it), and a job stored before it
 * existed (a queue document of the first version) has none: it is read at generation 0 and written back with it.
 *
 * A stored job is read only when it is exactly the stored form: every key is one of the keys above (a key of a later build is not dropped by a write of this one:
 * the queue that holds it is not read, see JobList), every value is in its bound, and "rg" is a whole number from 0 to MAX_COUNT or absent.
 */
final class Job {

	public const QUEUED    = 'queued';
	public const RUNNING   = 'running';
	public const COMPLETED = 'completed';
	public const CANCELLED = 'cancelled';
	public const FAILED    = 'failed';

	public const STATUSES = array( self::QUEUED, self::RUNNING, self::COMPLETED, self::CANCELLED, self::FAILED );

	/**
	 * Most parameters and counters of a job.
	 */
	public const MAX_PARAMS   = 6;
	public const MAX_COUNTERS = 16;

	/**
	 * The keys of the stored form, in the order they are written.
	 */
	public const KEYS = array( 'id', 't', 's', 'p', 'c', 'g', 'n', 'm', 'k', 'a', 'r', 'e', 'cr', 'up', 'sa', 'fi', 'nx', 'x', 'u', 'rg' );

	/**
	 * Largest counter value, so that a counter can never overflow.
	 */
	public const MAX_COUNT = 2000000000;

	/**
	 * Creates the record; create() and from_array() are the way in.
	 *
	 * @param string                         $id        16 hex characters.
	 * @param string                         $type      Handler type.
	 * @param string                         $status    One of STATUSES.
	 * @param array<string, int|bool|string> $params  Scalar parameters.
	 * @param int                            $cursor    Position of the checkpoint (for example the last post id handled).
	 * @param string                         $stage     Stage of the checkpoint.
	 * @param int                            $processed Items handled so far.
	 * @param int|null                       $total     Items expected, null when unknown.
	 * @param array<string, int>             $counters  Named counters.
	 * @param int                            $attempts  Failed attempts at the current checkpoint.
	 * @param int                            $retries   Times a user retried the job.
	 * @param string                         $error     Last error code, empty when none.
	 * @param int                            $created   Unix time created.
	 * @param int                            $updated   Unix time of the last change.
	 * @param int                            $started   Unix time the first batch started, 0 before.
	 * @param int                            $finished  Unix time it ended, 0 while active.
	 * @param int                            $next_run  Earliest Unix time of the next batch.
	 * @param bool                           $cancel    Whether a cancel was requested.
	 * @param int                            $user      Id of the user who started it, 0 for the system.
	 * @param int                            $run       The run generation: how many runs have taken the job.
	 */
	private function __construct(
		public readonly string $id,
		public readonly string $type,
		public readonly string $status,
		public readonly array $params,
		public readonly int $cursor,
		public readonly string $stage,
		public readonly int $processed,
		public readonly ?int $total,
		public readonly array $counters,
		public readonly int $attempts,
		public readonly int $retries,
		public readonly string $error,
		public readonly int $created,
		public readonly int $updated,
		public readonly int $started,
		public readonly int $finished,
		public readonly int $next_run,
		public readonly bool $cancel,
		public readonly int $user,
		public readonly int $run,
	) {
	}

	/**
	 * A new queued job.
	 *
	 * @param string                         $id     16 hex characters.
	 * @param string                         $type   Handler type.
	 * @param array<string, int|bool|string> $params Scalar parameters.
	 * @param int                            $cursor First cursor.
	 * @param string                         $stage  First stage.
	 * @param int|null                       $total  Items expected.
	 * @param int                            $user   User id.
	 * @param int                            $now    Unix time.
	 */
	public static function create( string $id, string $type, array $params, int $cursor, string $stage, ?int $total, int $user, int $now ): self {
		return new self( $id, $type, self::QUEUED, $params, $cursor, $stage, 0, $total, array(), 0, 0, '', $now, $now, 0, 0, $now, false, $user, 0 );
	}

	/**
	 * A copy with some fields changed.
	 *
	 * @param array<string, mixed> $changes Property name => new value.
	 */
	public function with( array $changes ): self {
		return new self( ...array_merge( get_object_vars( $this ), $changes ) );
	}

	/**
	 * Whether the job still has work to do or is being worked on.
	 */
	public function is_active(): bool {
		return self::QUEUED === $this->status || self::RUNNING === $this->status;
	}

	/**
	 * A random job id.
	 */
	public static function new_id(): string {
		return bin2hex( random_bytes( 8 ) );
	}

	/**
	 * The stored form.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id' => $this->id,
			't'  => $this->type,
			's'  => $this->status,
			'p'  => $this->params,
			'c'  => $this->cursor,
			'g'  => $this->stage,
			'n'  => $this->processed,
			'm'  => $this->total,
			'k'  => $this->counters,
			'a'  => $this->attempts,
			'r'  => $this->retries,
			'e'  => $this->error,
			'cr' => $this->created,
			'up' => $this->updated,
			'sa' => $this->started,
			'fi' => $this->finished,
			'nx' => $this->next_run,
			'x'  => $this->cancel,
			'u'  => $this->user,
			'rg' => $this->run,
		);
	}

	/**
	 * Whether a decoded stored job has a key that is not one of the keys of the stored form: a field of a later build, which this build neither reads nor drops by writing (the queue document that
	 * holds the job is left exactly as it is, see JobList).
	 *
	 * @param mixed $raw Decoded value.
	 */
	public static function has_unknown_fields( mixed $raw ): bool {
		return is_array( $raw ) && ! array_is_list( $raw ) && array() !== array_diff_key( $raw, array_flip( self::KEYS ) );
	}

	/**
	 * A job read from its stored form, or null when the value is not exactly that form (a job with a key of a later build is not read; a job stored before the run generation existed is read at
	 * generation 0).
	 *
	 * @param mixed $raw Decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) || self::has_unknown_fields( $raw ) ) {
			return null;
		}

		$id     = $raw['id'] ?? null;
		$type   = $raw['t'] ?? null;
		$status = $raw['s'] ?? null;
		$stage  = $raw['g'] ?? null;
		$error  = $raw['e'] ?? null;

		if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{16}$/D', $id ) || ! is_string( $type ) || 1 !== preg_match( '/^[a-z][a-z0-9\-]{0,23}$/D', $type ) ) {
			return null;
		}

		if ( ! is_string( $status ) || ! in_array( $status, self::STATUSES, true ) || ! is_string( $stage ) || 1 !== preg_match( '/^[a-z0-9_]{0,24}$/D', $stage ) || ! is_string( $error ) || 1 !== preg_match( '/^[a-z0-9_]{0,40}$/D', $error ) ) {
			return null;
		}

		$params   = self::params( $raw['p'] ?? null );
		$counters = self::counters( $raw['k'] ?? null );
		$numbers  = array();

		foreach ( array( 'c', 'n', 'a', 'r', 'cr', 'up', 'sa', 'fi', 'nx', 'u' ) as $key ) {
			$numbers[ $key ] = Document::int( $raw[ $key ] ?? null );
		}

		$total = $raw['m'] ?? null;

		// A job stored before the run generation existed has no "rg": generation 0. One that has it has a whole number within the bound, and nothing else.
		$run = array_key_exists( 'rg', $raw ) ? Document::int( $raw['rg'], 0, self::MAX_COUNT ) : 0;

		if ( null === $params || null === $counters || null === $run || in_array( null, $numbers, true ) || ! is_bool( $raw['x'] ?? null ) || ( null !== $total && null === Document::int( $total ) ) ) {
			return null;
		}

		return new self( $id, $type, $status, $params, (int) $numbers['c'], $stage, (int) $numbers['n'], null === $total ? null : (int) $total, $counters, (int) $numbers['a'], (int) $numbers['r'], $error, (int) $numbers['cr'], (int) $numbers['up'], (int) $numbers['sa'], (int) $numbers['fi'], (int) $numbers['nx'], $raw['x'], (int) $numbers['u'], $run );
	}

	/**
	 * Validates stored parameters: at most MAX_PARAMS, short names, scalar values.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array<string, int|bool|string>|null
	 */
	public static function params( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || count( $raw ) > self::MAX_PARAMS || ( array() !== $raw && array_is_list( $raw ) ) ) {
			return null;
		}

		$params = array();

		foreach ( $raw as $name => $value ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,19}$/D', $name ) ) {
				return null;
			}

			if ( is_int( $value ) || is_bool( $value ) || ( is_string( $value ) && null !== Document::text( $value, 40 ) ) ) {
				$params[ $name ] = $value;
			} else {
				return null;
			}
		}

		return $params;
	}

	/**
	 * Validates stored counters: at most MAX_COUNTERS, short names, whole numbers up to MAX_COUNT.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array<string, int>|null
	 */
	public static function counters( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || count( $raw ) > self::MAX_COUNTERS || ( array() !== $raw && array_is_list( $raw ) ) ) {
			return null;
		}

		$counters = array();

		foreach ( $raw as $name => $value ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,23}$/D', $name ) || null === Document::int( $value, 0, self::MAX_COUNT ) ) {
				return null;
			}

			$counters[ $name ] = $value;
		}

		return $counters;
	}
}
