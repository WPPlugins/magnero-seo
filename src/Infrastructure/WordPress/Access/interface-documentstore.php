<?php
/**
 * The storage of one versioned JSON document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Access;

/**
 * The storage of one versioned JSON document that is written by compare-and-swap: the real one is one option (JsonDocument), a test hands in a
 * memory one. A read says what is stored (status absent, present or invalid, the decoded document and the exact stored text); a write names the
 * text it is based on and wins only while that is still what is stored.
 *
 * A store that can also PROVE a read (read the storage itself, bounded, and answer "unavailable" when it could not be read, which cached() and fresh() can not tell from a missing document) implements
 * the additive interface ProvenDocumentStore, which extends this one; the real store (JsonDocument) does. The members of this interface are exactly the ones it always had, so every store that
 * implements it keeps working unchanged (a memory document of a test, the progress store of the setup guide), and a store that is only a DocumentStore is never taken for one that proves its reads:
 * PolicyStore::proven() answers "unavailable" for it.
 */
interface DocumentStore {

	/**
	 * What is stored, as the caches have it.
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	public function cached(): array;

	/**
	 * What is stored, read from the storage itself: the basis of a write.
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	public function fresh(): array;

	/**
	 * Writes a document.
	 *
	 * @param array<array-key, mixed> $document     The document.
	 * @param string|null             $expected_raw The stored text the caller read from fresh(), null when it found nothing.
	 * @return string One of the SAVED, STALE and FAILED words of JsonDocument.
	 */
	public function write( array $document, ?string $expected_raw ): string;
}
