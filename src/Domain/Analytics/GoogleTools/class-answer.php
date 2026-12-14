<?php
/**
 * What one operation of the Google tools came to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

use MagneroSEO\Domain\Connections\Result;

/**
 * The answer of an operation as plain data for any transport (a screen, a tool): a Result (a fixed code and a short fixed detail word, never a value, a token, a
 * key or a message of another server), the data the caller may read, and whether the operation was handed to an outward step ("attempted": the logical hand-over to
 * the token and fetch steps or to a write of the stored rows that matters to the audit; it is no proof that a request reached Google). A dry run, a read and a
 * refusal before the outward step are never attempted.
 */
final class Answer {

	/**
	 * Creates the answer; the named constructors are the way in.
	 *
	 * @param Result               $result    The code and the detail.
	 * @param array<string, mixed> $data      What the caller may read.
	 * @param bool                 $attempted Whether the operation was handed to an outward or a stored step.
	 */
	private function __construct(
		public readonly Result $result,
		public readonly array $data,
		public readonly bool $attempted,
	) {
	}

	/**
	 * A success.
	 *
	 * @param array<string, mixed> $data      What the caller may read.
	 * @param bool                 $attempted Whether the operation was handed to an outward or a stored step.
	 * @param int                  $revision  The revision of the document the operation wrote, 0 for none.
	 * @param string               $detail    A short fixed word.
	 */
	public static function ok( array $data = array(), bool $attempted = false, int $revision = 0, string $detail = '' ): self {
		return new self( new Result( Result::OK, $detail, $revision ), $data, $attempted );
	}

	/**
	 * A refusal or a failure.
	 *
	 * @param string               $code      A code of Result.
	 * @param string               $detail    A short fixed word.
	 * @param bool                 $attempted Whether the operation had been handed to an outward or a stored step when it failed.
	 * @param array<string, mixed> $data      What the caller may read about it (fixed words and counters only).
	 */
	public static function no( string $code, string $detail = '', bool $attempted = false, array $data = array() ): self {
		return new self( new Result( $code, $detail ), $data, $attempted );
	}

	/**
	 * From an existing result.
	 *
	 * @param Result               $result    The result.
	 * @param bool                 $attempted Whether the operation had been handed to an outward or a stored step.
	 * @param array<string, mixed> $data      What the caller may read.
	 */
	public static function from( Result $result, bool $attempted = false, array $data = array() ): self {
		return new self( $result, $data, $attempted );
	}

	/**
	 * Whether it was done.
	 */
	public function is_ok(): bool {
		return $this->result->ok();
	}
}
