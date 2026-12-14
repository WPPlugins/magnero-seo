<?php
/**
 * Where the facts of the topics come from.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * The one port through which the notifications read what the rest of the product knows. An implementation reads STORED data only: it makes no request to the network, writes nothing, schedules nothing and
 * runs no audit, scan or analysis. It answers every topic with what the source says at that moment, with its own state (CURRENT, STALE or UNKNOWN) and never invents a number: a source that is off, was never run or
 * cannot be read gives UNKNOWN for its topic.
 */
interface FactsSource {

	/**
	 * The facts of every topic as they are now.
	 *
	 * @param int $now The Unix time of the measurement.
	 */
	public function read( int $now ): Facts;
}
