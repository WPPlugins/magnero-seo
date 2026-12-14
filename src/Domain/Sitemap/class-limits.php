<?php
/**
 * Protocol hard limits and the product limits chosen inside them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use InvalidArgumentException;
use MagneroSEO\Domain\Url;

/**
 * The limits of a sitemap build: the protocol hard maxima as constants, and one immutable value that says what a
 * build may use inside them.
 *
 * The Sitemaps protocol (https://www.sitemaps.org/protocol.html) allows a urlset file and a sitemap index file at most
 * 50,000 entries and 52,428,800 bytes uncompressed, the whole serialized document counted: prefix, footer and the
 * escaped data. A loc must be shorter than 2,048 characters (2,047 is the longest accepted). Google's image sitemap
 * allows 1,000 images per URL. These numbers are fixed by the protocol; a value of this class can only go below them.
 *
 * What a product build uses is a choice inside the protocol: how many entries one child file should get (the default
 * is 2,000), and, for tests, lower byte and window limits. Nothing here is a database batch size: reading rows in
 * batches of 1, 500 or 1,000 never changes the files that are built.
 */
final class Limits {

	/**
	 * Protocol hard maximum of entries in one urlset file and in one sitemap index.
	 */
	public const MAX_ENTRIES = 50000;

	/**
	 * Protocol hard maximum of uncompressed UTF-8 bytes of one urlset file or sitemap index, the whole document.
	 */
	public const MAX_BYTES = 52428800;

	/**
	 * Longest loc accepted, in characters (the protocol wants fewer than 2,048). The same limit as Url::MAX_LENGTH.
	 */
	public const MAX_LOC_LENGTH = Url::MAX_LENGTH;

	/**
	 * Most distinct images one URL may carry (Google image sitemap guideline).
	 */
	public const MAX_IMAGES = 1000;

	/**
	 * Entries a product child file gets by default. A product choice, not a protocol number.
	 */
	public const DEFAULT_TARGET_ENTRIES = 2000;

	/**
	 * Creates the limits; use protocol(), product() or custom().
	 *
	 * @param int $max_entries     Entries one urlset file may hold.
	 * @param int $max_bytes       Uncompressed UTF-8 bytes one urlset file may hold.
	 * @param int $max_windows     Child files, that is index entries, one index may name.
	 * @param int $max_index_bytes Uncompressed UTF-8 bytes the index file may hold.
	 */
	private function __construct(
		public readonly int $max_entries,
		public readonly int $max_bytes,
		public readonly int $max_windows,
		public readonly int $max_index_bytes,
	) {
	}

	/**
	 * The protocol hard maxima, everything at the limit. Fills each file as far as the protocol allows.
	 */
	public static function protocol(): self {
		return new self( self::MAX_ENTRIES, self::MAX_BYTES, self::MAX_ENTRIES, self::MAX_BYTES );
	}

	/**
	 * The product limits: the given number of entries per child file (default 2,000), the protocol maxima for bytes and
	 * for the index.
	 *
	 * @param int $target_entries Entries per child file, 1 to 50,000.
	 * @throws InvalidArgumentException When the target is below one or above the protocol maximum.
	 */
	public static function product( int $target_entries = self::DEFAULT_TARGET_ENTRIES ): self {
		return self::custom( $target_entries, self::MAX_BYTES );
	}

	/**
	 * Limits that may be lower than the protocol maxima, never higher.
	 *
	 * @param int $max_entries     Entries per urlset file, 1 to 50,000.
	 * @param int $max_bytes       Uncompressed UTF-8 bytes per urlset file, 1 to 52,428,800.
	 * @param int $max_windows     Child files one index may name, 1 to 50,000.
	 * @param int $max_index_bytes Uncompressed UTF-8 bytes of the index file, 1 to 52,428,800.
	 * @throws InvalidArgumentException When a value is below one or above its protocol maximum.
	 */
	public static function custom( int $max_entries, int $max_bytes, int $max_windows = self::MAX_ENTRIES, int $max_index_bytes = self::MAX_BYTES ): self {
		if ( $max_entries < 1 || $max_entries > self::MAX_ENTRIES ) {
			throw new InvalidArgumentException( 'The entries per file must be 1 to 50000.' );
		}

		if ( $max_bytes < 1 || $max_bytes > self::MAX_BYTES ) {
			throw new InvalidArgumentException( 'The bytes per file must be 1 to 52428800.' );
		}

		if ( $max_windows < 1 || $max_windows > self::MAX_ENTRIES ) {
			throw new InvalidArgumentException( 'The files of an index must be 1 to 50000.' );
		}

		if ( $max_index_bytes < 1 || $max_index_bytes > self::MAX_BYTES ) {
			throw new InvalidArgumentException( 'The bytes of an index must be 1 to 52428800.' );
		}

		return new self( $max_entries, $max_bytes, $max_windows, $max_index_bytes );
	}
}
