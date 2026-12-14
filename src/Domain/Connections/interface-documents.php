<?php
/**
 * The storage of one JSON document that is written by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * The storage of one canonical JSON document, as the connections need it: a read says what is stored (absent, present, invalid or unavailable, the
 * decoded document and the exact stored text); a write names the text it is based on and wins only while that is still what is stored; a delete names the
 * text it is based on as well. The real one is one option row, a test hands in a memory one. A value that is not a canonical document is "invalid"
 * and is never replaced by write(): a damaged or newer value is preserved as it is.
 *
 * "Absent" is a claim, made only by a storage that asked and was told there is no row. A storage that could not ask or could not be answered (the query failed or
 * was dropped, the answer is not what was asked, the stored value is larger than the storage will read) says "unavailable", never "absent": a reader must not take it
 * for an empty row, for a damaged one that may be reset, or for a lost compare-and-swap, and a caller that only knows the first four statuses treats it as it treats
 * "invalid" (not readable, nothing to build on, nothing replaced). A row that exists but holds no text (an SQL NULL) is "invalid" without bytes ("raw" null): there is
 * nothing to name in a compare-and-swap, so nothing is replaced or deleted on its account.
 */
interface Documents {

	/**
	 * Nothing is stored.
	 */
	public const ABSENT = 'absent';

	/**
	 * A canonical JSON document is stored.
	 */
	public const PRESENT = 'present';

	/**
	 * Something else is stored: not a text, not JSON, not an array or not in the canonical spelling.
	 */
	public const INVALID = 'invalid';

	/**
	 * The storage could not say what is stored: the query failed or was dropped, its answer was not what was asked, or the stored value is larger than the storage
	 * reads. Nothing is known about the row ("document" and "raw" are null), and it is neither absent nor invalid.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The document was written.
	 */
	public const SAVED = 'saved';

	/**
	 * The stored text is not the one the write was based on: nothing was written.
	 */
	public const STALE = 'stale';

	/**
	 * The write did not end with the document stored as given: the statement failed, the document cannot be written within the bound of the storage, or the stored bytes
	 * cannot be proved to be the ones that were written.
	 */
	public const FAILED = 'failed';

	/**
	 * What is stored, as the caches have it (UNAVAILABLE for a stored value larger than the storage reads).
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 *
	 * @phpstan-impure
	 */
	public function cached(): array;

	/**
	 * What is stored, read from the storage itself: the basis of a write. ABSENT only when the storage was asked and answered that there is no row; UNAVAILABLE when it
	 * could not be asked or answered.
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 *
	 * @phpstan-impure
	 */
	public function fresh(): array;

	/**
	 * Writes a document.
	 *
	 * @param array<array-key, mixed> $document     The document.
	 * @param string|null             $expected_raw The stored text the caller read from fresh(), null when it found nothing.
	 * @return string One of SAVED, STALE (the row holds other bytes, or exists although the caller found none), FAILED (the statement did not end as given, or the storage cannot say).
	 *
	 * @phpstan-impure
	 */
	public function write( array $document, ?string $expected_raw ): string;

	/**
	 * Deletes the row only while it still holds exactly the given text.
	 *
	 * @param string $expected_raw The stored text the caller read from fresh().
	 * @return bool Whether the row was deleted. False says only that this call did not delete it (the row holds other bytes, is gone already, or the statement failed): a caller that
	 *              must say "the row is gone" asks fresh() and takes only ABSENT for it.
	 *
	 * @phpstan-impure
	 */
	public function delete( string $expected_raw ): bool;
}
