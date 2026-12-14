<?php
/**
 * What scanning the links of one post came to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

/**
 * The outcome of LinkService::scan(): scanned (the post's link document was written), unchanged (nothing in it changed), skipped (the
 * post is not eligible; `reason` says why), blocked (a stored document or the scan state is of a newer version) failed or forbidden (only from
 * Actions: the user may not work on that post). `stats` are
 * the counters of the scan (see LinksDocument::STATS) when it ran.
 */
final class LinkOutcome {

	public const SCANNED   = 'scanned';
	public const UNCHANGED = 'unchanged';
	public const SKIPPED   = 'skipped';
	public const BLOCKED   = 'blocked';
	public const FAILED    = 'failed';
	public const FORBIDDEN = 'forbidden';

	/**
	 * Creates the outcome.
	 *
	 * @param string             $status One of the status constants.
	 * @param string             $reason Code of the reason for skipped, blocked and failed.
	 * @param array<string, int> $stats  Counters of the scan.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $reason = '',
		public readonly array $stats = array(),
	) {
	}
}
