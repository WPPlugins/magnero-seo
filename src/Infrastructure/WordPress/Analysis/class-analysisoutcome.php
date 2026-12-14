<?php
/**
 * What analysing one post came to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\AnalysisResult;

/**
 * The outcome of AnalysisService::analyze(): analyzed (a new result was stored), unchanged (the stored result is current), skipped
 * (the post is not eligible; `reason` says why), blocked (a stored result of a later version is not replaced, or the stored policy cannot be
 * read: `reason` says which), failed or forbidden (only from Actions: the user may not work on that post).
 *
 * Two more come from a save (ANA-07), which never runs an analysis in its own request: queued (a background run of the post was asked for; WordPress keeps one event per post, so
 * saves in a row make one run) and deferred (no way to ask for one is wired, or asking failed: the keyphrases were saved and the result stays as it was until the queue or a
 * person analyses the post; `reason` says why). Neither has a result.
 */
final class AnalysisOutcome {

	public const ANALYZED  = 'analyzed';
	public const UNCHANGED = 'unchanged';
	public const SKIPPED   = 'skipped';
	public const BLOCKED   = 'blocked';
	public const FAILED    = 'failed';
	public const FORBIDDEN = 'forbidden';
	public const QUEUED    = 'queued';
	public const DEFERRED  = 'deferred';

	/**
	 * Creates the outcome.
	 *
	 * @param string              $status One of the status constants.
	 * @param string              $reason Code of the reason for skipped, blocked and failed; empty otherwise.
	 * @param AnalysisResult|null $result The result that is stored now, when there is one.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $reason = '',
		public readonly ?AnalysisResult $result = null,
	) {
	}
}
