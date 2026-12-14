<?php
/**
 * The outcome of judging one 404 request: record this path, or skip it for a named reason.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\NotFound;

/**
 * What Policy::observe() decided about one request that ended in a 404. A recorded observation carries the canonical path (the only
 * thing that is ever stored about the request) and its hash; a skipped one carries a short reason word and nothing of the request:
 * no path, no query, no user agent, no address.
 */
final class Observation {

	/**
	 * The request is not a plain GET or HEAD page view of this site, or its target cannot be read exactly.
	 */
	public const REQUEST = 'request';

	/**
	 * The path is longer than Policy::MAX_PATH_BYTES.
	 */
	public const TOO_LONG = 'too_long';

	/**
	 * The path may hold personal data or a secret (Privacy).
	 */
	public const SENSITIVE = 'sensitive';

	/**
	 * The request comes from a crawler or a script (Bots).
	 */
	public const BOT = 'bot';

	/**
	 * Builds an observation; use record() and skip().
	 *
	 * @param bool   $record Whether the path is to be recorded.
	 * @param string $reason The reason word of a skipped request, empty for a recorded one.
	 * @param string $path   The canonical path of a recorded request, empty otherwise.
	 * @param string $hash   The hash of that path (lower case SHA-256 hex), empty otherwise.
	 */
	private function __construct(
		public readonly bool $record,
		public readonly string $reason,
		public readonly string $path,
		public readonly string $hash
	) {
	}

	/**
	 * A path to record.
	 *
	 * @param string $path The canonical path.
	 * @param string $hash The hash of the path.
	 */
	public static function record( string $path, string $hash ): self {
		return new self( true, '', $path, $hash );
	}

	/**
	 * A request that is not recorded.
	 *
	 * @param string $reason A reason word: one of the constants here or of Exclusions.
	 */
	public static function skip( string $reason ): self {
		return new self( false, $reason, '', '' );
	}
}
