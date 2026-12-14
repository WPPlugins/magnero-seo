<?php
/**
 * The stored queue of IndexNow.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use Closure;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\IndexNow\QueueState;

/**
 * The queue document (QueueState) in one non-autoloaded option. Every change goes through update(): read the row itself, let the caller change the
 * state, write back only if the stored bytes are still the ones that were read (compare-and-swap on the exact bytes, one SQL statement), and try
 * again from a fresh read when they are not, at most four times. A document of a newer version or one that is not a queue document is never
 * written (BLOCKED). The callback may run more than once, so it must have no effect of its own.
 *
 * What this cannot do, and is honest about: the queue and the history are two rows, and a notification to another server is not part of either, so
 * a run that dies between the send and the write that settles it leaves the batch to be sent again by the next run (at-least-once). Nothing here
 * claims exactly-once, and a stale run can never settle a batch that another run now owns (QueueState::owns()).
 */
final class QueueStore {

	/**
	 * The outcomes of update().
	 */
	public const APPLIED   = 'applied';
	public const UNCHANGED = 'unchanged';
	public const CONFLICT  = 'conflict';
	public const BLOCKED   = 'blocked';
	public const FAILED    = 'failed';

	/**
	 * Most attempts of update().
	 */
	private const ATTEMPTS = 4;

	/**
	 * Creates the store.
	 *
	 * @param Documents $docs The storage of the option.
	 */
	public function __construct( private readonly Documents $docs ) {
	}

	/**
	 * The stored queue, from the row itself or the cache.
	 *
	 * @param int  $epoch The epoch of the configuration, for the empty queue of a site that has none stored yet.
	 * @param bool $fresh Whether to read the database row (the basis of a write) or the options cache (a display).
	 * @return array{state: string, queue: QueueState|null, raw: string|null}
	 */
	public function read( int $epoch = 0, bool $fresh = true ): array {
		return self::interpret( $fresh ? $this->docs->fresh() : $this->docs->cached(), $epoch );
	}

	/**
	 * Changes the queue.
	 *
	 * @param Closure(QueueState): (QueueState|null) $change Returns the new state, or null for no change.
	 * @param int                                    $epoch  The epoch of the configuration, for the empty queue of a site that has none stored yet.
	 * @return array{status: string, state: string, queue: QueueState|null} The outcome, the state of the stored document and the queue as it is now (the new one when applied, the last one read otherwise, null when none could be read).
	 */
	public function update( Closure $change, int $epoch = 0 ): array {
		$last  = null;
		$state = QueueState::ABSENT;

		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			$read  = $this->read( $epoch );
			$state = $read['state'];

			if ( null === $read['queue'] ) {
				return array(
					'status' => self::BLOCKED,
					'state'  => $state,
					'queue'  => null,
				);
			}

			$last = $read['queue'];
			$next = $change( $last );

			if ( null === $next ) {
				return array(
					'status' => self::UNCHANGED,
					'state'  => $state,
					'queue'  => $last,
				);
			}

			$written = $this->docs->write( $next->to_array(), $read['raw'] );

			if ( Documents::SAVED === $written ) {
				return array(
					'status' => self::APPLIED,
					'state'  => $state,
					'queue'  => $next,
				);
			}

			if ( Documents::STALE !== $written ) {
				return array(
					'status' => self::FAILED,
					'state'  => $state,
					'queue'  => $last,
				);
			}
		}

		return array(
			'status' => self::CONFLICT,
			'state'  => $state,
			'queue'  => $last,
		);
	}

	/**
	 * What a read of the storage is for this build.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read  What the storage said.
	 * @param int                                                                             $epoch The epoch an empty queue starts under.
	 * @return array{state: string, queue: QueueState|null, raw: string|null}
	 */
	private static function interpret( array $read, int $epoch ): array {
		if ( Documents::ABSENT === $read['status'] ) {
			return array(
				'state' => QueueState::ABSENT,
				'queue' => QueueState::defaults( $epoch ),
				'raw'   => null,
			);
		}

		$state = Documents::PRESENT === $read['status'] ? QueueState::inspect( $read['document'] ) : QueueState::INVALID;

		return array(
			'state' => $state,
			'queue' => QueueState::CURRENT === $state ? QueueState::from_stored( $read['document'] ) : null,
			'raw'   => $read['raw'],
		);
	}
}
