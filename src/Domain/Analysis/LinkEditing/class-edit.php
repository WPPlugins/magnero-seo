<?php
/**
 * One changed byte range of a post body.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

/**
 * "These exact bytes at this offset become those exact bytes." The offset is a byte position in the body BEFORE any change of the
 * patch. Everything outside the range is untouched by construction, which is what keeps Gutenberg comments, their attributes and every
 * other byte of a post as they were.
 */
final class Edit {

	/**
	 * Creates the change.
	 *
	 * @param int    $offset Byte offset in the original body.
	 * @param string $before The original bytes of the range (never empty).
	 * @param string $after  The bytes that replace them.
	 */
	public function __construct(
		public readonly int $offset,
		public readonly string $before,
		public readonly string $after,
	) {
	}

	/**
	 * The offset just after the original range.
	 */
	public function end(): int {
		return $this->offset + strlen( $this->before );
	}

	/**
	 * What the change costs in a journal, in bytes.
	 */
	public function bytes(): int {
		return strlen( $this->before ) + strlen( $this->after ) + 16;
	}
}
