<?php
/**
 * The changes of one post body, applied and taken back by exact comparison.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Document;

/**
 * An ordered list of non-overlapping Edit objects. Applying it to a body checks that every range still holds exactly the bytes that
 * were planned, and reverting it checks that every range still holds exactly the bytes that were written; either check failing gives
 * null and nothing else, never a guess. That is what lets one patch serve as the preview, the write and the journal of a change:
 * the planned text can only be written onto the text it was planned for, and only that written text can be taken back.
 */
final class Patch {

	/**
	 * Creates the patch; of() and from_array() are the way in.
	 *
	 * @param array<int, Edit> $edits The changes in ascending order of offset.
	 */
	private function __construct( private readonly array $edits ) {
	}

	/**
	 * A patch of changes, or null when they are not acceptable: out of order, overlapping, empty ranges, a change that changes
	 * nothing, or more than the capacity of one post.
	 *
	 * @param array<int, Edit> $edits The changes.
	 */
	public static function of( array $edits ): ?self {
		$edits    = array_values( $edits );
		$previous = 0;
		$bytes    = 0;

		if ( count( $edits ) > Capacity::EDITS ) {
			return null;
		}

		foreach ( $edits as $edit ) {
			if ( ! $edit instanceof Edit || $edit->offset < $previous || '' === $edit->before || $edit->before === $edit->after ) {
				return null;
			}

			$previous = $edit->end();
			$bytes   += $edit->bytes();
		}

		return $bytes > Capacity::PATCH_BYTES ? null : new self( $edits );
	}

	/**
	 * The patch that changes nothing.
	 */
	public static function none(): self {
		return new self( array() );
	}

	/**
	 * The changes.
	 *
	 * @return array<int, Edit>
	 */
	public function edits(): array {
		return $this->edits;
	}

	/**
	 * How many changes there are.
	 */
	public function count(): int {
		return count( $this->edits );
	}

	/**
	 * What the changes cost in a journal, in bytes.
	 */
	public function bytes(): int {
		$bytes = 0;

		foreach ( $this->edits as $edit ) {
			$bytes += $edit->bytes();
		}

		return $bytes;
	}

	/**
	 * The body with the changes made, or null when a range no longer holds the planned bytes.
	 *
	 * @param string $content The body the patch was planned for.
	 */
	public function apply( string $content ): ?string {
		$out    = '';
		$at     = 0;
		$length = strlen( $content );

		foreach ( $this->edits as $edit ) {
			$size = strlen( $edit->before );

			if ( $edit->offset < $at || $edit->offset + $size > $length || substr( $content, $edit->offset, $size ) !== $edit->before ) {
				return null;
			}

			$out .= substr( $content, $at, $edit->offset - $at ) . $edit->after;
			$at   = $edit->offset + $size;
		}

		return $out . substr( $content, $at );
	}

	/**
	 * The body as it was before the changes, or null when a changed range no longer holds exactly the bytes that were written.
	 *
	 * @param string $applied The body the changes were made on.
	 */
	public function revert( string $applied ): ?string {
		$out    = '';
		$at     = 0;
		$shift  = 0;
		$length = strlen( $applied );

		foreach ( $this->edits as $edit ) {
			$start = $edit->offset + $shift;
			$size  = strlen( $edit->after );

			if ( $start < $at || $start + $size > $length || substr( $applied, $start, $size ) !== $edit->after ) {
				return null;
			}

			$out   .= substr( $applied, $at, $start - $at ) . $edit->before;
			$at     = $start + $size;
			$shift += $size - strlen( $edit->before );
		}

		return $out . substr( $applied, $at );
	}

	/**
	 * The stored form: a list of [offset, before, after].
	 *
	 * @return array<int, array{0: int, 1: string, 2: string}>
	 */
	public function to_array(): array {
		$rows = array();

		foreach ( $this->edits as $edit ) {
			$rows[] = array( $edit->offset, $edit->before, $edit->after );
		}

		return $rows;
	}

	/**
	 * A patch read from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw Decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || ( array() !== $raw && ! array_is_list( $raw ) ) || count( $raw ) > Capacity::EDITS ) {
			return null;
		}

		$edits = array();

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || ! array_is_list( $row ) || 3 !== count( $row ) ) {
				return null;
			}

			$offset = Document::int( $row[0] );
			$before = $row[1];
			$after  = $row[2];

			if ( null === $offset || ! is_string( $before ) || ! is_string( $after ) ) {
				return null;
			}

			$edits[] = new Edit( $offset, $before, $after );
		}

		return self::of( $edits );
	}
}
