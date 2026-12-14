<?php
/**
 * The report permission of the rank tracker's own scheduled run.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker;

use Closure;

/**
 * The reports of the connections facade ask "may the current person read reports?" before they fetch anything, and a cron run has no current person. This object is the one extra way to a yes, and it is as narrow
 * as it can be: it is open ONLY while the rank tracker's run is inside during(), which the tracker enters only after it has checked, for the run, that the family is on, the connection is ready and that at least
 * one person who added a watched keyword still holds the reports right now (the same rule the queue of the Google tools applies to the person each job was made by). Outside during() it answers no, so nothing
 * else on the site (a request of a visitor, a REST call, another cron event) is ever let in by it.
 *
 * It is an instance, never static state: the composition makes one and gives it both to the closure of the report permission and to the tracker.
 */
final class ScheduledReadPermit {

	/**
	 * How many nested runs are inside during() now (0: closed).
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Whether the permit is open now.
	 */
	public function open(): bool {
		return $this->depth > 0;
	}

	/**
	 * Runs a callback with the permit open and closes it again afterwards, whatever the callback does.
	 *
	 * @param Closure $run function (): mixed.
	 */
	public function during( Closure $run ): mixed {
		++$this->depth;

		try {
			return $run();
		} finally {
			--$this->depth;
		}
	}
}
