<?php
/**
 * The stored history of IndexNow.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use Closure;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\IndexNow\History;

/**
 * The history document (History) in one non-autoloaded option, written by compare-and-swap like the queue (at most four attempts, never over a
 * newer or damaged document). The history is written after the queue row that settled a send and is best effort by design: a write that lost
 * every attempt leaves the queue as it is and the history without that row, and the caller says so instead of pretending it was recorded.
 */
final class HistoryStore {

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
	 * The stored history, from the row itself or the cache.
	 *
	 * @param bool $fresh Whether to read the database row (the basis of a write) or the options cache (a display).
	 * @return array{state: string, history: History|null, raw: string|null}
	 */
	public function read( bool $fresh = true ): array {
		$read = $fresh ? $this->docs->fresh() : $this->docs->cached();

		if ( Documents::ABSENT === $read['status'] ) {
			return array(
				'state'   => History::ABSENT,
				'history' => History::defaults(),
				'raw'     => null,
			);
		}

		$state = Documents::PRESENT === $read['status'] ? History::inspect( $read['document'] ) : History::INVALID;

		return array(
			'state'   => $state,
			'history' => History::CURRENT === $state ? History::from_stored( $read['document'] ) : null,
			'raw'     => $read['raw'],
		);
	}

	/**
	 * Changes the history.
	 *
	 * @param Closure(History): (History|null) $change Returns the new history, or null for no change.
	 * @return array{status: string, history: History|null} The outcome and the history as it is now (the new one when applied, null when none could be read).
	 */
	public function update( Closure $change ): array {
		$last = null;

		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			$read = $this->read();

			if ( null === $read['history'] ) {
				return array(
					'status'  => self::BLOCKED,
					'history' => null,
				);
			}

			$last = $read['history'];
			$next = $change( $last );

			if ( null === $next ) {
				return array(
					'status'  => self::UNCHANGED,
					'history' => $last,
				);
			}

			$written = $this->docs->write( $next->to_array(), $read['raw'] );

			if ( Documents::SAVED === $written ) {
				return array(
					'status'  => self::APPLIED,
					'history' => $next,
				);
			}

			if ( Documents::STALE !== $written ) {
				return array(
					'status'  => self::FAILED,
					'history' => $last,
				);
			}
		}

		return array(
			'status'  => self::CONFLICT,
			'history' => $last,
		);
	}
}
