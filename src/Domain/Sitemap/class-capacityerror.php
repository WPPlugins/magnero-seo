<?php
/**
 * Typed failure of a sitemap capacity.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use RuntimeException;

/**
 * Raised when something does not fit in the protocol or product limits: one entry that is larger than an empty file may
 * be, more entries or bytes than one file may hold, more child files than the index may name, or an index that is
 * larger than an index may be.
 *
 * It is final and typed: the reason is one of the constants below, the limit and the amount that was needed are plain
 * integers, and nothing in it carries a URL or any content. Nothing in this namespace retries after it.
 *
 * It says that the build stopped, not that nothing was produced. A Partition keeps no result after it (its finish()
 * refuses), but a writer that hands its document to a callback in pieces has already handed over every piece before the
 * failing entry, and those bytes cannot be taken back. A receiver that got pieces must discard them, and the server
 * must check a whole file (the window metadata against what the writer reports) before it sends the first byte.
 */
final class CapacityError extends RuntimeException {

	/**
	 * One entry alone, with the document overhead around it, is larger than a file may be.
	 */
	public const ENTRY_TOO_LARGE = 'entry_too_large';

	/**
	 * A document source yielded more entries than one file may hold.
	 */
	public const FILE_ENTRIES = 'file_entries';

	/**
	 * A document source yielded more bytes than one file may hold.
	 */
	public const FILE_BYTES = 'file_bytes';

	/**
	 * The entries need more child files than the index may name.
	 */
	public const WINDOWS = 'windows';

	/**
	 * An index source yielded more entries than an index may hold.
	 */
	public const INDEX_ENTRIES = 'index_entries';

	/**
	 * An index source yielded more bytes than an index file may hold.
	 */
	public const INDEX_BYTES = 'index_bytes';

	/**
	 * Creates the error; use the named constructors.
	 *
	 * @param string $message Plain description, no URL and no content.
	 * @param string $reason  One of the constants of this class.
	 * @param int    $limit   The limit that would have been exceeded.
	 * @param int    $needed  What the failing call needed: bytes, entries or files.
	 */
	private function __construct(
		string $message,
		public readonly string $reason,
		public readonly int $limit,
		public readonly int $needed,
	) {
		parent::__construct( $message );
	}

	/**
	 * One entry, with the document overhead, does not fit in an empty file.
	 *
	 * @param int $needed Bytes of the empty document plus the entry.
	 * @param int $limit  Bytes a file may hold.
	 */
	public static function entry_too_large( int $needed, int $limit ): self {
		return new self( 'One sitemap entry needs ' . $needed . ' bytes in a file and a file may hold ' . $limit . '.', self::ENTRY_TOO_LARGE, $limit, $needed );
	}

	/**
	 * A file would get more entries than it may hold.
	 *
	 * @param int $needed Entries the file would hold.
	 * @param int $limit  Entries a file may hold.
	 */
	public static function file_entries( int $needed, int $limit ): self {
		return new self( 'A sitemap file would hold ' . $needed . ' entries and may hold ' . $limit . '.', self::FILE_ENTRIES, $limit, $needed );
	}

	/**
	 * A file would get more bytes than it may hold.
	 *
	 * @param int $needed Bytes the file would hold, the closing tag included.
	 * @param int $limit  Bytes a file may hold.
	 */
	public static function file_bytes( int $needed, int $limit ): self {
		return new self( 'A sitemap file would hold ' . $needed . ' bytes and may hold ' . $limit . '.', self::FILE_BYTES, $limit, $needed );
	}

	/**
	 * The entries need more child files than the index may name.
	 *
	 * @param int $needed Child files that are needed.
	 * @param int $limit  Child files the index may name.
	 */
	public static function windows( int $needed, int $limit ): self {
		return new self( 'The entries need ' . $needed . ' sitemap files and an index may name ' . $limit . '.', self::WINDOWS, $limit, $needed );
	}

	/**
	 * An index would get more entries than it may hold.
	 *
	 * @param int $needed Entries the index would hold.
	 * @param int $limit  Entries an index may hold.
	 */
	public static function index_entries( int $needed, int $limit ): self {
		return new self( 'A sitemap index would hold ' . $needed . ' entries and may hold ' . $limit . '.', self::INDEX_ENTRIES, $limit, $needed );
	}

	/**
	 * An index would get more bytes than it may hold.
	 *
	 * @param int $needed Bytes the index would hold, the closing tag included.
	 * @param int $limit  Bytes an index file may hold.
	 */
	public static function index_bytes( int $needed, int $limit ): self {
		return new self( 'A sitemap index would hold ' . $needed . ' bytes and may hold ' . $limit . '.', self::INDEX_BYTES, $limit, $needed );
	}
}
