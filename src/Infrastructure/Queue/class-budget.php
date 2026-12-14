<?php
/**
 * Time and item budget of one batch.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

/**
 * What one batch may spend: at most MAX_ITEMS items and a number of seconds. A handler asks has_room() before each item and
 * always finishes the item it is on; the first item of a batch is always allowed so a batch makes progress.
 */
final class Budget {

	/**
	 * Most items of one batch, whatever is asked.
	 */
	public const MAX_ITEMS = 25;

	/**
	 * Longest time budget in seconds, whatever is asked.
	 */
	public const MAX_SECONDS = 20;

	/**
	 * The time the batch started.
	 *
	 * @var float
	 */
	private readonly float $started;

	/**
	 * Creates the budget; the batch starts now.
	 *
	 * @param Clock $clock   The clock.
	 * @param int   $items   Items allowed, clamped to 1..MAX_ITEMS.
	 * @param float $seconds Seconds allowed, clamped to 1..MAX_SECONDS.
	 */
	public function __construct( private readonly Clock $clock, private readonly int $items = self::MAX_ITEMS, private readonly float $seconds = 8.0 ) {
		$this->started = $clock->micro();
	}

	/**
	 * Items this batch may handle.
	 */
	public function items(): int {
		return max( 1, min( self::MAX_ITEMS, $this->items ) );
	}

	/**
	 * Seconds this batch may take.
	 */
	public function seconds(): float {
		return max( 1.0, min( (float) self::MAX_SECONDS, $this->seconds ) );
	}

	/**
	 * Whether another item may be started.
	 *
	 * @param int $handled Items handled so far in this batch.
	 */
	public function has_room( int $handled ): bool {
		if ( 0 === $handled ) {
			return true;
		}

		return $handled < $this->items() && ( $this->clock->micro() - $this->started ) < $this->seconds();
	}
}
