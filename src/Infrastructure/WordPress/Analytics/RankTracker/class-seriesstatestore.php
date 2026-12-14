<?php
/**
 * The stored work state of the rank tracker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker;

use MagneroSEO\Domain\Analytics\RankTracker\SeriesState;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;

/**
 * The one row of the tracker's state (OwnedData::OPTION_RANK_SERIES_STATE), kept the way every owned document of the product is kept: canonical JSON in a not autoloaded option row, read from the database itself
 * and written by compare and swap on the exact bytes that were read (OptionDocuments), never by a plain update_option(). A row that is missing, damaged, too large or unreadable answers null: the tracker then
 * starts from its defaults (the points in the series table are untouched and the next reads fill in what the state no longer says). A write that lost against another writer (STALE) or failed answers false and
 * writes nothing more: the next run works from what is stored, and re-reading a window is harmless (a day of a keyword is one row, written over).
 */
final class SeriesStateStore {

	/**
	 * The most bytes the row may hold: 600 keywords of at most about 90 bytes each, and the members.
	 */
	public const MAX_BYTES = 98304;

	/**
	 * Creates the store.
	 *
	 * @param OptionDocuments $documents The row.
	 */
	public function __construct( private readonly OptionDocuments $documents ) {
	}

	/**
	 * The stored document, or null when there is none that can be used.
	 *
	 * @return array<array-key, mixed>|null
	 */
	public function read(): ?array {
		$read = $this->documents->fresh();

		return Documents::PRESENT === $read['status'] ? $read['document'] : null;
	}

	/**
	 * Stores a document, over what is stored now.
	 *
	 * @param array<array-key, mixed> $document The document.
	 * @return bool Whether it was stored.
	 */
	public function write( array $document ): bool {
		$read = $this->documents->fresh();

		if ( Documents::UNAVAILABLE === $read['status'] ) {
			return false;
		}

		if ( Documents::PRESENT === $read['status'] && is_array( $read['document'] ) && is_int( $read['document']['v'] ?? null ) && $read['document']['v'] > SeriesState::VERSION ) {
			return false;
		}

		return Documents::SAVED === $this->documents->write( $document, $read['raw'] );
	}
}
