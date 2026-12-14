<?php
/**
 * Puts the rank tracker together: its table, its state row, its cron hook, its screen part and the two actions of the watchlist.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use MagneroSEO\Admin\RankPanel;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Analytics\Reports;
use MagneroSEO\Domain\Connections\Service;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\Queue\CronScheduler;
use MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker\SeriesCollector;
use MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker\SeriesInstaller;
use MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker\SeriesRepository;
use MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker\SeriesService;
use MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker\SeriesStateStore;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;
use Throwable;

/**
 * The one place that connects the rank tracker (the daily series of the watched keywords) to the plugin. It builds nothing until something needs it:
 *
 *  - register(): on every request it adds three hooks and nothing else (no row is read, no table is touched, no event is scheduled, no facade is built): the callback of the tracker's cron hook, and the listeners
 *    of "magneroseo_watch_added" and "magneroseo_watch_removed" that the watchlist fires after it stored a change. The listeners only ask for the tracker's own run or drop the points of the removed keyword.
 *  - service(): the tracker over the very objects of the one connections facade: the reports port (the router, direct or central: a report goes the way every report goes), the read-only door into the watchlist and
 *    its switch (RankInputs), the rights of the person each keyword was added by, the permit that opens the report permission for the
 *    tracker's own scheduled run only, the table (created and verified lazily by its own installer) and its state row. null when the Google tools do not exist on this site.
 *  - register_admin(): hooks the part of the watchlist drawer and its one form target, on admin requests only.
 *
 * Every entry point is wrapped so that a failure of the tracker is never a failure of the page, the cron run or the watchlist: it is caught, the tracker is simply not there for that call, and nothing is half written
 * (the series table and the state are rewritten by the next run).
 */
final class RankTrackerComposition {

	/**
	 * The tracker once built (null: not built yet, or it does not exist).
	 *
	 * @var SeriesService|null
	 */
	private ?SeriesService $service = null;

	/**
	 * Whether the build was tried already on this request (a failure is not tried again).
	 *
	 * @var bool
	 */
	private bool $tried = false;

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param ConnectionsComposition $connections The connections facade and the Google tools of this graph.
	 */
	private function __construct( private readonly ConnectionsComposition $connections ) {
	}

	/**
	 * The composition of a graph. Nothing is read, built, hooked or scheduled.
	 *
	 * @param ConnectionsComposition $connections The connections composition of the graph.
	 */
	public static function for_site( ConnectionsComposition $connections ): self {
		return new self( $connections );
	}

	/**
	 * Adds the callback of the cron hook and the two listeners of the watchlist's actions.
	 */
	public function register(): void {
		add_action( OwnedData::CRON_RANK_SERIES_TICK, array( $this, 'on_tick' ) );
		add_action( 'magneroseo_watch_added', array( $this, 'on_added' ) );
		add_action( 'magneroseo_watch_removed', array( $this, 'on_removed' ) );
		add_action( 'magneroseo_search_console_changed', array( $this, 'on_search_console_changed' ) );
	}

	/**
	 * Hooks the part of the watchlist drawer and its form target; returns the panel (null when the tracker cannot exist here).
	 *
	 * @param Closure $can_read function (): bool, whether the current person may read reports.
	 * @param Closure $screen   function (): string, the address of the screen of the Google tools section.
	 */
	public function register_admin( Closure $can_read, Closure $screen ): RankPanel {
		$panel = new RankPanel( fn (): ?SeriesService => $this->service(), $can_read, $screen );

		$panel->register();

		return $panel;
	}

	/**
	 * The cron callback: one bounded run. Never throws.
	 */
	public function on_tick(): void {
		try {
			$this->service()?->tick();
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * A keyword was added to the watchlist: ask for the tracker's run. Never throws.
	 */
	public function on_added(): void {
		try {
			$this->service()?->added();
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * A keyword was removed from the watchlist: its daily points go with it. Never throws.
	 *
	 * @param mixed $id The keyword id.
	 */
	public function on_removed( mixed $id = null ): void {
		try {
			if ( is_int( $id ) && $id > 0 ) {
				$this->service()?->removed( $id );
			}
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * The Search Console connection was disconnected or switched to another property: drop stored daily points and reset tracker state. Never throws.
	 */
	public function on_search_console_changed(): void {
		try {
			$this->service()?->reset();
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * The tracker of this request; null when the Google tools or the table name do not exist here.
	 */
	public function service(): ?SeriesService {
		if ( ! $this->connections->in_site() ) {
			return null;
		}

		if ( null !== $this->service || $this->tried ) {
			return $this->service;
		}

		$this->tried = true;

		try {
			$facade = $this->connections->get();
			$tools  = $facade->google_tools;
			$inputs = $tools?->rank_inputs;
			$repo   = SeriesRepository::for_current_site();

			if ( null === $tools || null === $inputs || null === $repo ) {
				return null;
			}

			$allows    = $this->connections->google()->allows;
			$permit    = $this->connections->read_permit();
			$installer = SeriesInstaller::for_current_site();
			$schedule  = new CronScheduler( OwnedData::CRON_RANK_SERIES_TICK );
			$state     = new SeriesStateStore( new OptionDocuments( OwnedData::OPTION_RANK_SERIES_STATE, false, SeriesStateStore::MAX_BYTES, OptionRowFrame::pinned() ) );
			$reports   = $facade->reports;

			$this->service = new SeriesService(
				$repo,
				new SeriesCollector(),
				static fn (): Reports => $reports,
				static fn (): ?array => $inputs->keywords(),
				static fn (): mixed => $state->read(),
				static fn ( array $document ): bool => $state->write( $document ),
				static fn (): int => time(),
				$permit,
				static fn ( int $user ): bool => $user > 0 && true === $allows( $user, Permission::REPORTS ),
				static fn (): bool => true === $permit->during(
					static function () use ( $reports ): bool {
						$status = $reports->status();

						return Reports::READY === ( $status[ Service::SEARCH_CONSOLE ]['state'] ?? '' );
					}
				),
				static function ( int $delay ) use ( $schedule ): void {
					$schedule->schedule( $delay );
				},
				static fn (): bool => $installer->ensure()
			);
		} catch ( Throwable ) {
			$this->service = null;
		}

		return $this->service;
	}
}
