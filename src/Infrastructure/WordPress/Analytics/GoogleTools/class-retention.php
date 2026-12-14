<?php
/**
 * The local cleanup of the stored results and history of the Google tools, by age.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\History;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\Results;
use Throwable;

/**
 * Drops what is older than its retention from the two derived rows of the family (the stored results and the history of the watched keywords), and says when the next expiry is. It is a holder of the
 * two stores the rest of the family already uses (no second row, no second name, no second scheduler) and it asks nobody: no request to Google, no token, no budget, no clock of its own (the caller gives
 * the time), no authority (what it removes is only what the retention of the document already removes on the next write), and it reads nothing on construction.
 *
 * The sweep() method is one pure change per row, each applied by the compare-and-swap of its own store (Store::update(): repeated from a fresh read when it loses a race, so a result or a snapshot that was written
 * meanwhile is never lost). The two rows are independent: a row that could not be read or written is reported with its own word and never stops, resets or hides the outcome of the other. Nothing is
 * created: a row that is absent stays absent (no default document is written), a row that is newer, damaged or unavailable is preserved as it is, and the entries that stay are kept exactly as they
 * are (the grant identity of a result or snapshot included). The history is cut by AGE ONLY: no series is dropped because a watchlist read earlier does not list it (a stale list would erase a series that was
 * added meanwhile), and the authored watchlist, the key and the configuration are not touched.
 *
 * delay() says in how many seconds the next sweep is worth asking for, from a fresh read of the two rows that writes nothing: the first second at which an entry is older than its retention (Results::next_expiry(),
 * History::next_expiry(): the time of the entry plus the days plus ONE second, because an entry is kept while it is at least "now" minus the days), never sooner than Limits::RETENTION_MIN_DELAY from now (expiries
 * that fall close together are cleaned by one tick, so the chain of ticks stays sparse), and Limits::RETENTION_RETRY for a row whose cleanup is unfinished (an expiry that has passed and is still stored, or a row that
 * could not be read). A row that is newer or damaged is never retried (it cannot be written, and a loop over it would be an empty tick forever), and nothing is asked for when no entry is stored. This is a request for
 * a tick of the one existing cron hook, not a promise about the time something is deleted: WP-Cron runs on the next request of the site after the time, and not at all where it is switched off.
 */
final class Retention {

	/**
	 * Creates the holder.
	 *
	 * @param Store $results The store of the results.
	 * @param Store $history The store of the history.
	 *
	 * @phpstan-param Store<Results> $results
	 * @phpstan-param Store<History> $history
	 */
	public function __construct(
		private readonly Store $results,
		private readonly Store $history,
	) {
	}

	/**
	 * Removes what is past its retention from each of the two rows, and says what came of each row.
	 *
	 * @param int $now The time.
	 * @return array{results: string, history: string} The word of each row: "pruned" (entries were removed, the write was proved), "unchanged" (nothing was past its retention, or the row is absent: nothing was written), "newer" or "invalid" (the row
	 *                                                  is not a document of this build: it is preserved), "unavailable" (the row could not be read: it is not empty and it is not written), "conflict" (the write kept losing its race) and "failed" (the write did
	 *                                                  not end as given, or the cleanup threw): for the last three nothing is claimed about the row.
	 */
	public function sweep( int $now ): array {
		return array(
			'results' => $this->sweep_results( $now ),
			'history' => $this->sweep_history( $now ),
		);
	}

	/**
	 * In how many seconds the next sweep is worth asking for. Nothing is written, and the rows are read fresh.
	 *
	 * @param int $now The time.
	 * @return int|null The seconds (at least Limits::RETENTION_MIN_DELAY for an expiry that lies ahead, Limits::RETENTION_RETRY for a cleanup that is unfinished), null when nothing needs one.
	 */
	public function delay( int $now ): ?int {
		$waits = array_filter(
			array(
				self::wait( $this->results, $now ),
				self::wait( $this->history, $now ),
			),
			static fn ( ?int $wait ): bool => null !== $wait
		);

		return array() === $waits ? null : min( $waits );
	}

	/**
	 * The cleanup of the results row.
	 *
	 * @param int $now The time.
	 */
	private function sweep_results( int $now ): string {
		try {
			$done = $this->results->update(
				static function ( Results $found ) use ( $now ): ?Results {
					$next = $found->pruned( $now );

					return $next === $found ? null : $next;
				}
			);
		} catch ( Throwable ) {
			return 'failed';
		}

		return self::word( $done );
	}

	/**
	 * The cleanup of the history row (by age only).
	 *
	 * @param int $now The time.
	 */
	private function sweep_history( int $now ): string {
		try {
			$done = $this->history->update(
				static function ( History $found ) use ( $now ): ?History {
					$next = $found->aged( $now );

					return $next === $found ? null : $next;
				}
			);
		} catch ( Throwable ) {
			return 'failed';
		}

		return self::word( $done );
	}

	/**
	 * The seconds one row asks for, from a fresh read.
	 *
	 * @param Store $store The store of the row.
	 * @param int   $now   The time.
	 *
	 * @phpstan-param Store<Results>|Store<History> $store
	 */
	private static function wait( Store $store, int $now ): ?int {
		try {
			$read = $store->read( true );
		} catch ( Throwable ) {
			return Limits::RETENTION_RETRY;
		}

		// A row that could not be read is not empty: its cleanup is unfinished and is tried again. A newer or damaged row has no document (it cannot be written, so it is never retried).
		if ( Store::UNAVAILABLE === $read['state'] ) {
			return Limits::RETENTION_RETRY;
		}

		$doc = $read['doc'];

		if ( ! $doc instanceof Results && ! $doc instanceof History ) {
			return null;
		}

		$expiry = $doc->next_expiry();

		if ( null === $expiry ) {
			return null;
		}

		// An expiry that has passed and is still stored means the cleanup did not finish (a lost race, a failed write, or nothing swept yet): again after the retry interval, not at once.
		return $expiry > $now ? max( $expiry - $now, Limits::RETENTION_MIN_DELAY ) : Limits::RETENTION_RETRY;
	}

	/**
	 * The word of one store update: what the stored row said and whether the change was applied. A row that is absent or has nothing past its retention is "unchanged" and is never written; a row that could
	 * not be used is never empty and never written.
	 *
	 * @param array{status: string, state: string, doc: object|null} $done What Store::update() answered.
	 */
	private static function word( array $done ): string {
		return match ( $done['status'] ) {
			Store::APPLIED => 'pruned',
			Store::UNCHANGED => 'unchanged',
			Store::BLOCKED => match ( $done['state'] ) {
				Store::NEWER => 'newer',
				Store::INVALID => 'invalid',
				default => 'unavailable',
			},
			Store::CONFLICT => 'conflict',
			default => 'failed',
		};
	}
}
