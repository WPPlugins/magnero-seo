<?php
/**
 * What was read from one source post: its hash and the links that may be checked.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * The outcome of reading one source post for the intake, as plain data. A source that cannot be used has a status that says why (and nothing else); a
 * source that was read has its hash, the candidates (at most Limits::LINKS_PER_POST, each address once, in the order of the content), how many links it
 * had, how many were not web links (mailto, tel, javascript, data, fragments, empty), how many were refused with a fixed word each, how many did not fit
 * under the cap and whether the read is partial. A partial read is never reported as complete: the extractor cut the content or the links, or links were
 * left out under the cap.
 */
final class SourceScan {

	public const OK                 = 'ok';
	public const NOT_FOUND          = 'source_missing';
	public const NOT_PUBLISHED      = 'not_published';
	public const PASSWORD_PROTECTED = 'password_protected';
	public const UNSUPPORTED_TYPE   = 'unsupported_type';
	public const TOO_LARGE          = 'source_too_large';
	public const NO_DOM             = 'dom_unavailable';
	public const NO_ADDRESS         = 'no_address';

	/**
	 * Creates the outcome.
	 *
	 * @param string                   $status     One of the status constants.
	 * @param string                   $hash       The hash of the source (20 hexadecimal characters), empty unless the status is OK.
	 * @param array<string, Candidate> $candidates The candidates by key.
	 * @param int                      $links      The anchors with an address that the content had.
	 * @param int                      $skipped    Anchors that are not web links.
	 * @param int                      $duplicate  Anchors whose address was already a candidate.
	 * @param int                      $over_cap   Candidates that did not fit under Limits::LINKS_PER_POST.
	 * @param array<string, int>       $refused    Anchors that were refused, by fixed word.
	 * @param bool                     $partial    Whether the read is partial.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $hash = '',
		public readonly array $candidates = array(),
		public readonly int $links = 0,
		public readonly int $skipped = 0,
		public readonly int $duplicate = 0,
		public readonly int $over_cap = 0,
		public readonly array $refused = array(),
		public readonly bool $partial = false,
	) {
	}

	/**
	 * Whether the source was read.
	 */
	public function ok(): bool {
		return self::OK === $this->status;
	}
}
