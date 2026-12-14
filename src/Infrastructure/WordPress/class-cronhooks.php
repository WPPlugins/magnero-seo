<?php
/**
 * Removal of every scheduled event of the product's cron hooks, arguments included.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

/**
 * The one place that removes scheduled events of whole hooks, for the deactivation of the plugin and for its uninstall (retained data
 * included): wp_unschedule_hook() removes every event of a hook whatever its arguments, and what it answers is checked and read back, because
 * wp_next_scheduled( $hook ) without arguments finds only the event whose arguments are empty and so can never prove that an event with
 * arguments (the analysis of one post, for example) is gone. The proof is the stored schedule itself: every timestamp, every hook, every
 * argument signature of it.
 *
 * It unschedules and nothing else: no job, option, post meta or other stored data of the product is touched, so a site that keeps its data
 * keeps it. It never throws and schedules nothing.
 */
final class CronHooks {

	/**
	 * WordPress said that it could not remove the events (and some are still stored).
	 */
	public const UNSCHEDULE_FAILED = 'unschedule_failed';

	/**
	 * The removal was reported as done, but an event of the hook is still stored.
	 */
	public const STILL_SCHEDULED = 'still_scheduled';

	/**
	 * Removes every event of each hook, with any arguments, and reads the stored schedule back.
	 *
	 * @param string[] $hooks Exact hook names.
	 * @return array<string, string> The hooks that still have an event, each with the reason (UNSCHEDULE_FAILED or STILL_SCHEDULED); empty when every hook is gone.
	 */
	public function clear( array $hooks ): array {
		$problems = array();

		foreach ( $hooks as $hook ) {
			$result = wp_unschedule_hook( $hook, true );

			if ( $this->is_scheduled( $hook ) ) {
				$problems[ $hook ] = false === $result || is_wp_error( $result ) ? self::UNSCHEDULE_FAILED : self::STILL_SCHEDULED;
			}
		}

		return $problems;
	}

	/**
	 * Whether the stored schedule has at least one event of the hook, whatever its arguments.
	 *
	 * @param string $hook Exact hook name.
	 */
	public function is_scheduled( string $hook ): bool {
		$crons = _get_cron_array();

		if ( ! is_array( $crons ) ) {
			return false;
		}

		foreach ( $crons as $events ) {
			if ( is_array( $events ) && isset( $events[ $hook ] ) && array() !== $events[ $hook ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The hooks of a list that have at least one stored event, in the order of the list.
	 *
	 * @param string[] $hooks Exact hook names.
	 * @return string[]
	 */
	public function scheduled( array $hooks ): array {
		return array_values( array_filter( $hooks, fn ( string $hook ): bool => $this->is_scheduled( $hook ) ) );
	}
}
