<?php
/**
 * The incremental, bounded cleanup of the 404 log, run by WP-Cron.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\NotFound;

use Closure;
use Throwable;

/**
 * The cron callback of the 404 cleanup (Schedule::HOOK): one round of Store::prune() with at most RUN_LIMIT rows of work; the next hourly run takes
 * what is left. Capacity is also kept by the recorder, so this is housekeeping. It does nothing while the monitor is off, never throws and logs
 * nothing. The table holds UTC, so the cutoff is gmdate().
 */
final class Cleanup {

	/**
	 * The most rows one run removes, expired and over capacity together.
	 */
	public const RUN_LIMIT = 2000;

	/**
	 * Creates the cleanup.
	 *
	 * @param Store         $store    The 404 store.
	 * @param SettingsStore $settings The monitor settings.
	 * @param Closure|null  $clock    Gives the current time as a Unix timestamp; null for time().
	 */
	public function __construct( private readonly Store $store, private readonly SettingsStore $settings, private readonly ?Closure $clock = null ) {
	}

	/**
	 * The callback of the cron event: one round, whose answer nobody reads.
	 */
	public function scheduled(): void {
		$this->run();
	}

	/**
	 * Runs one round.
	 *
	 * @return array{status: string, expired: int, over_capacity: int, more: bool}
	 */
	public function run(): array {
		$idle = array(
			'status'        => 'off',
			'expired'       => 0,
			'over_capacity' => 0,
			'more'          => false,
		);

		try {
			$settings = $this->settings->get();

			if ( ! $settings->enabled() ) {
				return $idle;
			}

			$now = null === $this->clock ? time() : ( $this->clock )();

			if ( ! is_int( $now ) ) {
				return array_replace( $idle, array( 'status' => 'failed' ) );
			}

			$cutoff = gmdate( 'Y-m-d H:i:s', $now - $settings->ttl_days() * 86400 );
			$done   = $this->store->prune( $cutoff, $settings->max_rows(), self::RUN_LIMIT );

			return array(
				'status'        => (string) $done['status'],
				'expired'       => $done['expired'],
				'over_capacity' => $done['over_capacity'],
				'more'          => $done['more'],
			);
		} catch ( Throwable ) {
			return array_replace( $idle, array( 'status' => 'failed' ) );
		}
	}
}
