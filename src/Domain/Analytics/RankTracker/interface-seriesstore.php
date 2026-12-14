<?php
/**
 * Where the daily points of the tracked keywords are kept.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\RankTracker;

/**
 * The narrow door of the rank tracker to its table (the repository over the database is the one implementation; a test uses a list in memory). A point is the day, the average position, the clicks and the
 * impressions of one keyword on one UTC day. A day that has no point means "no data": nothing in this interface turns a missing day into a position.
 */
interface SeriesStore {

	/**
	 * Writes points of a keyword; a day that is already there is written over.
	 *
	 * @param int                                                                      $keyword The keyword id.
	 * @param list<array{day: string, position: float, clicks: int, impressions: int}> $points  The points.
	 * @return int The points written.
	 */
	public function upsert( int $keyword, array $points ): int;

	/**
	 * The points of keywords between two days (both included), by keyword id, each oldest first.
	 *
	 * @param array<int, int> $keywords The keyword ids.
	 * @param string          $from     The first day.
	 * @param string          $to       The last day.
	 * @return array<int, list<array{day: string, position: float, clicks: int, impressions: int}>>
	 *
	 * @phpstan-param list<int> $keywords
	 */
	public function points_of( array $keywords, string $from, string $to ): array;

	/**
	 * Deletes every point of a keyword.
	 *
	 * @param int $keyword The keyword id.
	 */
	public function delete_keyword( int $keyword ): bool;

	/**
	 * Deletes the points of every keyword that is not in the list.
	 *
	 * @param array<int, int> $keep The keyword ids to keep.
	 *
	 * @phpstan-param list<int> $keep
	 */
	public function delete_except( array $keep ): bool;

	/**
	 * Deletes the points older than a day.
	 *
	 * @param string $day The first day that is kept.
	 */
	public function prune_before( string $day ): bool;

	/**
	 * The number of days stored for each keyword.
	 *
	 * @return array<int, int>
	 */
	public function day_counts(): array;
}
