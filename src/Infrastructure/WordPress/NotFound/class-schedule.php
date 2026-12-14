<?php
/**
 * The one scheduled event of the product: the cleanup of the 404 log.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\NotFound;

use MagneroSEO\Domain\OwnedData;

/**
 * The one scheduled event of the product: the hourly cleanup of the 404 log (OwnedData::CRON_NOTFOUND_CLEANUP). sync() schedules it while the
 * monitor is on and clears it when it is off; ensure() repairs a lost schedule (only writes when the event is missing); clear() removes every event
 * of the hook. Nothing here runs a cleanup or reads the table.
 */
final class Schedule {

	/**
	 * The hook of the event.
	 */
	public const HOOK = OwnedData::CRON_NOTFOUND_CLEANUP;

	/**
	 * The recurrence of the event (a schedule WordPress always has).
	 */
	public const RECURRENCE = 'hourly';

	/**
	 * How many seconds after it is first scheduled the event first runs.
	 */
	public const FIRST_RUN_DELAY = 120;

	/**
	 * Brings the schedule in step with the switch: on schedules the event when there is none, off clears it.
	 *
	 * @param bool $enabled Whether the 404 monitor is on.
	 */
	public function sync( bool $enabled ): void {
		if ( $enabled ) {
			$this->ensure();

			return;
		}

		$this->clear();
	}

	/**
	 * Schedules the recurring event when no event of the hook is scheduled.
	 */
	public function ensure(): void {
		if ( false !== wp_next_scheduled( self::HOOK ) ) {
			return;
		}

		wp_schedule_event( time() + self::FIRST_RUN_DELAY, self::RECURRENCE, self::HOOK );
	}

	/**
	 * Removes every scheduled event of the hook.
	 */
	public function clear(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Whether an event of the hook is scheduled.
	 */
	public function is_scheduled(): bool {
		return false !== wp_next_scheduled( self::HOOK );
	}
}
