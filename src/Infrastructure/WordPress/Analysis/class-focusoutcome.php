<?php
/**
 * What saving the keyphrases of a post came to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

/**
 * The outcome of AnalysisService::save_focus(): saved, cleared, invalid (`errors` has one code per refused field), forbidden (the
 * user may not edit the post, or lost the right before the write), not_found (no such supported post), blocked (a stored document of another
 * version, or a damaged one, stays as it is) or failed. A refusal changes nothing.
 *
 * Three more answers exist for a save that carried the basis its edits were made on (a FocusExpectation): conflict (the stored document is no longer that basis;
 * nothing was written), unchanged (the keyphrases asked for are what is stored; nothing was written) and unavailable (the database did not answer provably, or the right of the
 * person could not be proven: nothing was written and the same request may be asked again). `note` is then a fixed word that says what is known (see FocusStore); it is empty for the others.
 */
final class FocusOutcome {

	public const SAVED       = 'saved';
	public const CLEARED     = 'cleared';
	public const INVALID     = 'invalid';
	public const FORBIDDEN   = 'forbidden';
	public const NOT_FOUND   = 'not_found';
	public const BLOCKED     = 'blocked';
	public const FAILED      = 'failed';
	public const CONFLICT    = 'conflict';
	public const UNCHANGED   = 'unchanged';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * Creates the outcome.
	 *
	 * @param string                $status One of the status constants.
	 * @param array<string, string> $errors Refusal code per field (primary, extra, cornerstone), for invalid.
	 * @param AnalysisOutcome|null  $result What the save asked for next: the background analysis of the post (queued or deferred) or why none was asked for (skipped). A save never runs an analysis in its own request.
	 * @param string                $note   A fixed word that says what is known when the status is not a good one, empty for none (never a stored value).
	 */
	public function __construct(
		public readonly string $status,
		public readonly array $errors = array(),
		public readonly ?AnalysisOutcome $result = null,
		public readonly string $note = '',
	) {
	}

	/**
	 * Whether the focus was changed (saved or cleared).
	 */
	public function is_changed(): bool {
		return self::SAVED === $this->status || self::CLEARED === $this->status;
	}
}
