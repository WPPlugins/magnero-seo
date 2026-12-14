<?php
/**
 * The option that stores the locations of the business.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Local;

use MagneroSEO\Domain\Local\LocationBook;

/**
 * The versioned location list (LocationBook) in one non-autoloaded option as canonical JSON (JsonOption). The caller names the option.
 * Reads never fail or repair: absent is empty, a newer or unreadable value is reported by state() and never replaced (BLOCKED).
 * A change is made from fresh() and written by compare-and-swap; a second writer gets STALE, so two additions cannot take the same ID.
 */
final class LocationRepository {

	/**
	 * The list was written.
	 */
	public const SAVED = 'saved';

	/**
	 * The stored value is of a newer version or damaged: nothing was written.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * Somebody changed the stored list since it was read: nothing was written.
	 */
	public const STALE = 'stale';

	/**
	 * The write did not end with the list stored as given.
	 */
	public const FAILED = 'failed';

	/**
	 * The storage.
	 *
	 * @var JsonOption
	 */
	private JsonOption $storage;

	/**
	 * The raw value the kept list was decoded from, valid while $kept is set.
	 *
	 * @var mixed
	 */
	private mixed $kept_raw = null;

	/**
	 * The kept decoded list and its state.
	 *
	 * @var array{state: string, book: LocationBook}|null
	 */
	private ?array $kept = null;

	/**
	 * Creates the repository.
	 *
	 * @param string $option The name of the option that holds the document.
	 */
	public function __construct( string $option ) {
		$this->storage = new JsonOption( $option, false );
	}

	/**
	 * What the stored value is for this build.
	 *
	 * @return string One of LocationBook::ABSENT, CURRENT, NEWER, INVALID.
	 */
	public function state(): string {
		return $this->view()['state'];
	}

	/**
	 * Whether the stored value can be read: nothing stored yet, or a current document.
	 */
	public function readable(): bool {
		return in_array( $this->state(), array( LocationBook::ABSENT, LocationBook::CURRENT ), true );
	}

	/**
	 * The list of locations: the stored one when it can be read, an empty one otherwise (check readable()).
	 */
	public function book(): LocationBook {
		return $this->view()['book'];
	}

	/**
	 * The stored list straight from the database, with the exact bytes it has: the basis of a change.
	 *
	 * @return array{state: string, book: LocationBook, raw: string|null}
	 */
	public function fresh(): array {
		$read = $this->storage->fresh();

		return $this->decode( $read ) + array( 'raw' => $read['raw'] );
	}

	/**
	 * Stores a list, based on a fresh() read.
	 *
	 * @param LocationBook                                               $book  The list to store.
	 * @param array{state: string, book: LocationBook, raw: string|null} $basis What fresh() returned before the change was made.
	 * @return string One of SAVED, BLOCKED, STALE, FAILED.
	 */
	public function save( LocationBook $book, array $basis ): string {
		if ( ! in_array( $basis['state'], array( LocationBook::ABSENT, LocationBook::CURRENT ), true ) ) {
			return self::BLOCKED;
		}

		return match ( $this->storage->write( $book->to_array(), $basis['raw'] ) ) {
			JsonOption::SAVED => self::SAVED,
			JsonOption::STALE => self::STALE,
			default => self::FAILED,
		};
	}

	/**
	 * The state and list of the cached stored value.
	 *
	 * @return array{state: string, book: LocationBook}
	 */
	private function view(): array {
		$raw = $this->storage->raw();

		if ( null === $this->kept || $raw !== $this->kept_raw ) {
			$this->kept_raw = $raw;
			$this->kept     = $this->decode( JsonOption::interpret( $raw ) );
		}

		return $this->kept;
	}

	/**
	 * The state and list of an interpreted stored value.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read What JsonOption read.
	 * @return array{state: string, book: LocationBook}
	 */
	private function decode( array $read ): array {
		$state = JsonOption::INVALID === $read['status'] ? LocationBook::INVALID : LocationBook::inspect( $read['document'] );

		return array(
			'state' => $state,
			'book'  => LocationBook::from_stored( $read['document'] ) ?? LocationBook::empty(),
		);
	}
}
