<?php
/**
 * Metadata of one child sitemap file.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use InvalidArgumentException;

/**
 * What a partition knows about one child file, and nothing else: no entry, no URL.
 *
 * A window covers the accepted entries whose ids are greater than after_id and not greater than last_id. The ids in
 * between that are not accepted (filtered out, deleted, not visible) are simply not in the window: gaps are normal, and
 * every accepted entry of the source belongs to exactly one window. The first window starts after id 0; every other
 * window starts after the last id of the window before it. count is the number of accepted entries in the window and
 * bytes is the exact length of the serialized file, header and footer included. lastmod is the latest lastmod of its
 * entries, null when none of them has one.
 *
 * The windows of a source are a function of the accepted entries and the limits only. They do not depend on how the rows
 * were read, and one inserted or removed entry can move the boundary of every window after it, so a window is only
 * meaningful together with the windows of the same build; its position in that list, counted from one, is its page.
 */
final class Window {

	/**
	 * Creates the window; use create().
	 *
	 * @param int         $after_id The last id before the window, 0 for the first window.
	 * @param int         $last_id  The id of the last entry of the window.
	 * @param int         $count    Accepted entries in the window.
	 * @param int         $bytes    Bytes of the serialized file.
	 * @param string|null $lastmod  Latest canonical lastmod of its entries, null when none has one.
	 */
	private function __construct(
		public readonly int $after_id,
		public readonly int $last_id,
		public readonly int $count,
		public readonly int $bytes,
		public readonly ?string $lastmod,
	) {
	}

	/**
	 * A window of the given metadata. It must be possible: ids that rise, at least one entry and no more entries than
	 * ids between the boundaries, and counts and bytes inside the protocol hard limits.
	 *
	 * @param int         $after_id The last id before the window, 0 for the first window.
	 * @param int         $last_id  The id of the last entry of the window.
	 * @param int         $count    Accepted entries in the window, 1 to 50,000.
	 * @param int         $bytes    Bytes of the serialized file, 1 to 52,428,800.
	 * @param string|null $lastmod  Latest canonical lastmod of its entries, null when none has one.
	 * @throws InvalidArgumentException When the metadata cannot describe a file.
	 */
	public static function create( int $after_id, int $last_id, int $count, int $bytes, ?string $lastmod ): self {
		if ( $after_id < 0 || $last_id <= $after_id || $count < 1 || $count > $last_id - $after_id ) {
			throw new InvalidArgumentException( 'A window needs rising ids and at least one entry, and no more entries than ids.' );
		}

		if ( $count > Limits::MAX_ENTRIES || $bytes < 1 || $bytes > Limits::MAX_BYTES ) {
			throw new InvalidArgumentException( 'A window holds 1 to 50000 entries and 1 to 52428800 bytes.' );
		}

		if ( null !== $lastmod && ! Lastmod::is_valid( $lastmod ) ) {
			throw new InvalidArgumentException( 'The lastmod of a window must be a canonical lastmod or null.' );
		}

		return new self( $after_id, $last_id, $count, $bytes, $lastmod );
	}

	/**
	 * Whether an id belongs to this window: after the first boundary, up to and including the last id.
	 *
	 * @param int $id A keyset id.
	 */
	public function covers( int $id ): bool {
		return $id > $this->after_id && $id <= $this->last_id;
	}
}
