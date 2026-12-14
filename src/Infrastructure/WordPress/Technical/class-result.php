<?php
/**
 * The answer of a service of the technical module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use MagneroSEO\Domain\Issue;

/**
 * What a service answers: a code, the data of a read or the preview of a change, the issues of a refused input and the revision of the document as it is (or as it was
 * stored, for a change that was made). The code is a word, never a message; the screens and the tools make their own sentences from it. The data never holds more than
 * the service chose to give.
 */
final class Result {

	public const OK        = 'ok';
	public const UNCHANGED = 'unchanged';
	public const FORBIDDEN = 'forbidden';
	public const NOT_FOUND = 'not_found';
	public const INVALID   = 'invalid';
	public const STALE     = 'stale';
	public const BLOCKED   = 'blocked';
	public const FAILED    = 'failed';

	/**
	 * Creates the answer.
	 *
	 * @param string               $code     One of the code constants.
	 * @param array<string, mixed> $data     What the caller may read.
	 * @param array<int, Issue>    $issues   The issues of a refused input.
	 * @param string               $revision The revision of the document, empty when there is none to tell.
	 * @phpstan-param list<Issue> $issues
	 */
	public function __construct(
		public readonly string $code,
		public readonly array $data = array(),
		public readonly array $issues = array(),
		public readonly string $revision = '',
	) {
	}

	/**
	 * Whether the call worked: a read, a change that was made, a change that changed nothing.
	 */
	public function is_ok(): bool {
		return self::OK === $this->code || self::UNCHANGED === $this->code;
	}
}
