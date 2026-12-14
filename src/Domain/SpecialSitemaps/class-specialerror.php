<?php
/**
 * Typed failure of a special output.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use RuntimeException;

/**
 * What the writers and the sources of the news, video and podcast outputs raise when a document cannot be made inside its bounds or cannot be
 * trusted. The reason is one of the constants below, a fixed code; the message is a fixed sentence for that reason and never carries a query, a
 * path, an address, an identifier or anything an object holds. The server answers a failure with the reason code and nothing else.
 */
final class SpecialError extends RuntimeException {

	/**
	 * A document would hold more entries than its limit.
	 */
	public const CAPACITY_ENTRIES = 'capacity_entries';

	/**
	 * A document would take more bytes than its limit.
	 */
	public const CAPACITY_BYTES = 'capacity_bytes';

	/**
	 * One entry alone is over the byte limit of its document.
	 */
	public const ENTRY_TOO_LARGE = 'entry_too_large';

	/**
	 * The temporary stream of a document could not be written.
	 */
	public const SPOOL_FAILED = 'spool_failed';

	/**
	 * The document could not be made for another reason.
	 */
	public const RENDER_FAILED = 'render_failed';

	/**
	 * The posts of a source could not be read.
	 */
	public const SOURCE_FAILED = 'source_failed';

	/**
	 * The scan limit of a request ended before every post that decides the document was looked at: the document would only look complete.
	 */
	public const SCAN_LIMIT = 'scan_limit';

	/**
	 * More files than the family may have would be needed to list everything: an index that names only some of them would only look complete.
	 */
	public const CAPACITY_FILES = 'capacity_files';

	/**
	 * Creates the error; use the named constructors.
	 *
	 * @param string $message Fixed sentence of the reason.
	 * @param string $reason  One of the constants of this class.
	 */
	private function __construct( string $message, public readonly string $reason ) {
		parent::__construct( $message );
	}

	/**
	 * A document would hold more entries than its limit.
	 */
	public static function entries(): self {
		return new self( 'A special sitemap document would hold more entries than its limit.', self::CAPACITY_ENTRIES );
	}

	/**
	 * A document would take more bytes than its limit.
	 */
	public static function bytes(): self {
		return new self( 'A special sitemap document would take more bytes than its limit.', self::CAPACITY_BYTES );
	}

	/**
	 * One entry alone is over the byte limit.
	 */
	public static function entry_too_large(): self {
		return new self( 'One entry of a special sitemap document is over the byte limit of the document.', self::ENTRY_TOO_LARGE );
	}

	/**
	 * The temporary stream could not be written.
	 */
	public static function spool(): self {
		return new self( 'A special sitemap document could not be written to its temporary stream.', self::SPOOL_FAILED );
	}

	/**
	 * The document could not be made.
	 */
	public static function render(): self {
		return new self( 'A special sitemap document could not be made.', self::RENDER_FAILED );
	}

	/**
	 * The posts of a source could not be read.
	 */
	public static function source(): self {
		return new self( 'The posts of a special sitemap source could not be read.', self::SOURCE_FAILED );
	}

	/**
	 * The scan limit ended before every post that decides the document was looked at.
	 */
	public static function scan_limit(): self {
		return new self( 'A special sitemap request reached its scan limit before every post was looked at.', self::SCAN_LIMIT );
	}

	/**
	 * More files would be needed than the family may have.
	 */
	public static function files(): self {
		return new self( 'A special sitemap index would need more files than the family may have.', self::CAPACITY_FILES );
	}
}
