<?php
/**
 * One stored document handed to a migration stage.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Migration;

/**
 * One stored document handed to a migration stage: where it sits (the stage's own cursor value), what it
 * holds, and the opaque token the stage needs to write it back only if it is still unchanged.
 */
final class Record {

	/**
	 * Creates a record.
	 *
	 * @param int    $cursor    The position within the stage (ascending); the stage resumes after it.
	 * @param mixed  $value     The stored value, already decoded.
	 * @param string $token     Whatever the stage compares against when it writes (the raw stored form).
	 * @param int    $object_id The owning object (post or term id), 0 when the record belongs to no object.
	 */
	public function __construct(
		public readonly int $cursor,
		public readonly mixed $value,
		public readonly string $token,
		public readonly int $object_id = 0,
	) {
	}
}
