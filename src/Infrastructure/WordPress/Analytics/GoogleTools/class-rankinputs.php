<?php
/**
 * What the rank tracker reads of the Google tools: the watched keywords and whether the watchlist is on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\Settings;
use MagneroSEO\Domain\Analytics\GoogleTools\WatchItem;
use MagneroSEO\Domain\Analytics\GoogleTools\Watchlist;

/**
 * The one read-only door of the rank tracker into the stored rows of the Google tools: the settings (is the watchlist switched on?) and the watchlist (which keywords, with which scope, added by whom). It reads the
 * two rows fresh, writes nothing and asks nobody anything; the rights, the connection and the plan are the tracker's own questions.
 *
 * A keyword is "tracked" (it gets a daily series) when it is a plain keyword: the web search type and no page, device or country scope. The report of the reports port filters by one query only, so a scoped keyword
 * cannot be read exactly; it keeps the window snapshots of the watchlist and the tracker says so instead of showing a series that is not its own.
 */
final class RankInputs {

	/**
	 * Creates the door.
	 *
	 * @param Store $settings  The store of the settings.
	 * @param Store $watchlist The store of the watchlist.
	 * @phpstan-param Store<Settings>  $settings
	 * @phpstan-param Store<Watchlist> $watchlist
	 */
	public function __construct( private readonly Store $settings, private readonly Store $watchlist ) {
	}

	/**
	 * The watched keywords; null when the watchlist is switched off or one of the rows cannot be read (newer or damaged): the tracker then does nothing and keeps what it has.
	 *
	 * @return list<array{id: int, query: string, enabled: bool, tracked: bool, created_by: int, label: string}>|null
	 */
	public function keywords(): ?array {
		$settings = $this->settings->read( true )['doc'];
		$list     = $this->watchlist->read( true )['doc'];

		if ( ! $settings instanceof Settings || ! $settings->enabled( Settings::WATCHLIST ) || ! $list instanceof Watchlist ) {
			return null;
		}

		$out = array();

		foreach ( $list->items() as $item ) {
			$out[] = array(
				'id'         => $item->id,
				'query'      => $item->query,
				'enabled'    => $item->enabled,
				'tracked'    => self::tracked( $item ),
				'created_by' => $item->created_by,
				'label'      => $item->label,
			);
		}

		return $out;
	}

	/**
	 * Whether a watched item gets a daily series: the web search type and no scope.
	 *
	 * @param WatchItem $item The item.
	 */
	public static function tracked( WatchItem $item ): bool {
		return 'web' === $item->type && null === $item->page && null === $item->device && null === $item->country;
	}
}
