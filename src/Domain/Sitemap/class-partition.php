<?php
/**
 * Cuts the accepted entries of a source into child file windows.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use InvalidArgumentException;
use LogicException;

/**
 * Greedy partition of a sorted stream of accepted entries into windows, one window per child file.
 *
 * The rule is direct: an entry is added to the open window unless that would take the window over the entry limit or
 * over the byte limit, counted with the exact serialized size (XmlWriter::url_bytes() for the entry, plus the header and
 * footer once per file); then the open window is closed first and the entry starts the next one. A new window is never
 * opened for nothing, so there is no empty window, and a source without accepted entries has no window at all.
 *
 * What it keeps is a handful of counters (the open window's entry count, bytes, boundary ids and latest lastmod) and the
 * metadata of the closed windows, at most Limits::$max_windows of them. It never keeps an entry, a loc or a document:
 * a source of any size is read once, in the order it yields, and may be a lazy generator. The result is a function of
 * the accepted entries and the limits alone: it does not matter whether the rows came from the database in batches of
 * 1, 500 or 1,000, or all at once.
 *
 * It does not decide what is accepted (that is the eligibility policy before an Entry exists), does not choose a
 * target (the caller passes the limits it wants), and keeps nothing between requests: there is no stored plan, no cache
 * and no automatic growth of the target. A caller that needs another target builds the windows again with other limits.
 *
 * Failure is final and typed: an entry that cannot fit an empty file, or windows beyond the index capacity, raise a
 * CapacityError and the partition takes no more entries. Nothing is retried and no partial list is returned.
 */
final class Partition {

	/**
	 * The closed windows, in order.
	 *
	 * @var Window[]
	 */
	private array $windows = array();

	/**
	 * Entries in the open window, 0 when there is none.
	 *
	 * @var int
	 */
	private int $count = 0;

	/**
	 * Bytes the open window has, overhead included; 0 when there is none.
	 *
	 * @var int
	 */
	private int $bytes = 0;

	/**
	 * The last id before the open window.
	 *
	 * @var int
	 */
	private int $after_id = 0;

	/**
	 * The id of the last entry accepted, 0 before the first.
	 *
	 * @var int
	 */
	private int $last_id = 0;

	/**
	 * The latest lastmod of the open window, null when none of its entries has one.
	 *
	 * @var string|null
	 */
	private ?string $lastmod = null;

	/**
	 * Whether the partition was finished or has failed; it takes no more entries.
	 *
	 * @var bool
	 */
	private bool $finished = false;

	/**
	 * Whether the partition has failed; it has no result.
	 *
	 * @var bool
	 */
	private bool $failed = false;

	/**
	 * Bytes of an empty file: the header and the footer.
	 *
	 * @var int
	 */
	private readonly int $overhead;

	/**
	 * Starts a partition.
	 *
	 * @param Limits $limits The limits of a child file and of the index.
	 * @param bool   $images Whether the files are written for images; only then may an entry carry images.
	 */
	public function __construct(
		private readonly Limits $limits,
		private readonly bool $images = false,
	) {
		$this->overhead = XmlWriter::urlset_overhead( $images );
	}

	/**
	 * The windows of a whole source.
	 *
	 * @param Entry[]|\Traversable<int, Entry> $entries The accepted entries in strictly ascending id order; a lazy generator is fine.
	 * @param Limits                           $limits  The limits of a child file and of the index.
	 * @param bool                             $images  Whether the files are written for images.
	 * @return Window[] The windows in order, empty when the source has no entry.
	 * @throws CapacityError            When an entry cannot fit an empty file or the windows outgrow the index.
	 * @throws InvalidArgumentException When the source yields something that is not an Entry, or entries that cannot be partitioned.
	 */
	public static function of( iterable $entries, Limits $limits, bool $images = false ): array {
		$partition = new self( $limits, $images );

		foreach ( $entries as $candidate ) {
			$partition->add( self::entry( $candidate ) );
		}

		return $partition->finish();
	}

	/**
	 * Adds the next accepted entry.
	 *
	 * @param Entry $entry The next entry; its id must be greater than the id of the one before.
	 * @throws CapacityError            When the entry cannot fit an empty file or the windows outgrow the index; the partition is then finished.
	 * @throws InvalidArgumentException When the entry has no id, is out of order or has images this partition is not made for.
	 * @throws LogicException           When the partition was finished or has failed.
	 */
	public function add( Entry $entry ): void {
		$id   = $this->checked_id( $entry );
		$size = XmlWriter::url_bytes( $entry );
		$need = $this->overhead + $size;

		if ( $need > $this->limits->max_bytes ) {
			$error = CapacityError::entry_too_large( $need, $this->limits->max_bytes );

			$this->mark_failed();

			throw $error;
		}

		if ( $this->count > 0 && ( $this->count >= $this->limits->max_entries || $this->bytes + $size > $this->limits->max_bytes ) ) {
			$this->close_window();
		}

		if ( 0 === $this->count ) {
			$this->open_window();
		}

		$this->last_id = $id;
		++$this->count;
		$this->bytes += $size;

		if ( null !== $entry->lastmod && ( null === $this->lastmod || strcmp( $entry->lastmod, $this->lastmod ) > 0 ) ) {
			$this->lastmod = $entry->lastmod;
		}
	}

	/**
	 * Closes the open window and returns every window in order. The partition takes no more entries afterwards.
	 *
	 * @return Window[] The windows in order, empty when no entry was added.
	 * @throws LogicException When the partition has failed: a failed partition has no result.
	 */
	public function finish(): array {
		if ( $this->failed ) {
			throw new LogicException( 'The partition has failed and has no result.' );
		}

		if ( $this->count > 0 ) {
			$this->close_window();
		}

		$this->finished = true;

		return $this->windows;
	}

	/**
	 * Checks the entry before anything is measured or changed and returns its id.
	 *
	 * @param Entry $entry The entry about to be added.
	 * @throws InvalidArgumentException When the entry has no id, is out of order or has images this partition is not made for.
	 * @throws LogicException           When the partition was finished or has failed.
	 */
	private function checked_id( Entry $entry ): int {
		if ( $this->finished ) {
			throw new LogicException( 'The partition is finished and takes no more entries.' );
		}

		if ( null === $entry->id ) {
			throw new InvalidArgumentException( 'A partition entry needs a keyset id.' );
		}

		if ( $entry->id <= $this->last_id ) {
			throw new InvalidArgumentException( 'The entries of a partition must come in strictly ascending id order.' );
		}

		if ( array() !== $entry->images && ! $this->images ) {
			throw new InvalidArgumentException( 'An entry with images needs a partition made for images.' );
		}

		return $entry->id;
	}

	/**
	 * Starts the next window at the last accepted id, or fails when the index could not name it.
	 *
	 * @throws CapacityError When one more window would outgrow the index.
	 */
	private function open_window(): void {
		if ( count( $this->windows ) >= $this->limits->max_windows ) {
			$error = CapacityError::windows( count( $this->windows ) + 1, $this->limits->max_windows );

			$this->mark_failed();

			throw $error;
		}

		$this->after_id = $this->last_id;
		$this->bytes    = $this->overhead;
	}

	/**
	 * Moves the open window to the closed windows and resets the counters.
	 */
	private function close_window(): void {
		$this->windows[] = Window::create( $this->after_id, $this->last_id, $this->count, $this->bytes, $this->lastmod );
		$this->count     = 0;
		$this->bytes     = 0;
		$this->lastmod   = null;
	}

	/**
	 * Marks the partition as failed: it takes no more entries and has no result.
	 */
	private function mark_failed(): void {
		$this->finished = true;
		$this->failed   = true;
	}

	/**
	 * Narrows what a source yielded to an Entry.
	 *
	 * @param mixed $candidate What the source yielded.
	 * @throws InvalidArgumentException When it is not an Entry.
	 */
	private static function entry( mixed $candidate ): Entry {
		if ( ! $candidate instanceof Entry ) {
			throw new InvalidArgumentException( 'A partition source must yield Entry values only.' );
		}

		return $candidate;
	}
}
