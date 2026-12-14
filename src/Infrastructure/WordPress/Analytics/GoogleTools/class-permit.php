<?php
/**
 * The permit of a run to act for one queued unit.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\CentralToolOperation;
use MagneroSEO\Domain\Analytics\GoogleTools\QueueState;

/**
 * What a run holds from the moment the queue document says it marked a unit sending: the token of the run (its lease), the job and the unit, the number of the try that mark counted, and the
 * kind, origin, actor and identity of the job and the object of the unit as the document held them AT that mark. It is made in exactly one place, from the document that the mark itself wrote
 * (Queue::begin_run(), inside the compare-and-swap that applied the mark), never from an option, a request, a tool argument or an earlier read of the run, and it has no way to be changed or
 * widened: every field is read-only and the constructor is private. A unit that is not queued (a single inspection that a person started) has no permit and is judged by the Boundary alone.
 *
 * A permit proves nothing by itself. It is only what the run compares the queue document against, fresh, each time it must know that it may still send, record or publish for this unit
 * (Queue::authorizes() and Queue::settle_run(), which share the one predicate QueueState::run_unit_word()). A permit that was true a moment ago says nothing about now: the lease can run out,
 * the job can be cancelled, the unit can be put back and taken over by another run. It holds no secret, no token and no key.
 *
 * Central Google tools. The permit also freezes the unit's operation record (CentralToolOperation: null before the first start, "starting" once the start was recorded, "started" with the receipt once the first checked broker
 * answer was bound) and compares it like every other field: a change of the record (the queue's own start or receipt change, or any other) makes the permit obsolete ("broker_changed"). The queue therefore hands back
 * a NEW permit, made only from the document that the change itself wrote (Queue::start_central(), bind_central()); the old permit can write nothing new. The public values prove nothing by themselves: they are no
 * authority, and the lease, actor, job, unit, attempt, identity and record are compared in the queue's own compare-and-swap each time. central_action() only reads the frozen record (pure, no clock of its own, no queue).
 */
final class Permit {

	/**
	 * Creates the permit; use from_state().
	 *
	 * @param string                    $owner     The token of the run.
	 * @param int                       $job       The id of the job.
	 * @param int                       $unit      The number of the unit.
	 * @param int                       $attempt   The number of the try the mark counted.
	 * @param string                    $kind      The kind of the job.
	 * @param string                    $origin    Who made the job.
	 * @param int                       $actor     The person whose rights the job runs under.
	 * @param array<string, mixed>      $ident     The identity of the job.
	 * @param string                    $unit_kind The kind of the object of the unit ("post", "term", "url" or "item").
	 * @param int                       $unit_id   The ID of the object or item.
	 * @param string                    $strategy  The strategy of a PageSpeed unit, empty for the others.
	 * @param string                    $category  The category of a PageSpeed unit, empty for the others.
	 * @param array<string, mixed>|null $broker    The operation record of a central unit as the document held it, null for none (every direct and PageSpeed unit).
	 */
	private function __construct(
		public readonly string $owner,
		public readonly int $job,
		public readonly int $unit,
		public readonly int $attempt,
		public readonly string $kind,
		public readonly string $origin,
		public readonly int $actor,
		public readonly array $ident,
		public readonly string $unit_kind,
		public readonly int $unit_id,
		public readonly string $strategy,
		public readonly string $category,
		public readonly ?array $broker = null,
	) {
	}

	/**
	 * Makes the permit of a unit from a job of the queue document as it stands right after the mark was applied; null when the document does not show the unit as sending (nothing is permitted
	 * then).
	 *
	 * @param string               $owner The token of the run.
	 * @param array<string, mixed> $job   The job, from the document the mark wrote.
	 * @param int                  $unit  The number of the unit.
	 */
	public static function from_state( string $owner, array $job, int $unit ): ?self {
		foreach ( $job['units'] as $one ) {
			if ( $one['n'] !== $unit ) {
				continue;
			}

			if ( QueueState::SENDING !== $one['st'] || QueueState::ACTIVE !== $job['state'] ) {
				return null;
			}

			return new self( $owner, $job['id'], $one['n'], $one['a'], $job['kind'], $job['origin'], $job['actor'], $job['ident'], $one['k'], $one['id'], $one['sg'], $one['cg'], $one['broker'] );
		}

		return null;
	}

	/**
	 * What the queue document is compared against (see QueueState::run_unit_word()).
	 *
	 * @return array{job: int, unit: int, attempt: int, kind: string, origin: string, actor: int, ident: array<string, mixed>, k: string, id: int, sg: string, cg: string, broker: array<string, mixed>|null}
	 */
	public function claim(): array {
		return array(
			'job'     => $this->job,
			'unit'    => $this->unit,
			'attempt' => $this->attempt,
			'kind'    => $this->kind,
			'origin'  => $this->origin,
			'actor'   => $this->actor,
			'ident'   => $this->ident,
			'k'       => $this->unit_kind,
			'id'      => $this->unit_id,
			'sg'      => $this->strategy,
			'cg'      => $this->category,
			'broker'  => $this->broker,
		);
	}

	/**
	 * What the run may do with this unit by the operation record the permit froze: "start" (no record: the first start may be recorded and sent), "unknown" (a start was recorded but no receipt was bound: the answer
	 * is lost, nothing is started again by itself), "poll" (a receipt exists and the deadline has not passed: look at it, never start) or "expired" (the deadline passed: nothing is started or looked at). Not an
	 * authority: the queue's own check decides each change. A unit of a direct or PageSpeed job always says "start" (it has no record and this says nothing about it).
	 *
	 * @param int $now The time, given by the caller.
	 */
	public function central_action( int $now ): string {
		return CentralToolOperation::action( $this->broker, $now );
	}
}
