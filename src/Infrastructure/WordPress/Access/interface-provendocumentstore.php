<?php
/**
 * A storage of one versioned JSON document that can also prove a read.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Access;

/**
 * A DocumentStore that can read its document from the storage itself and PROVE that the read ran. It is a separate, additive interface on purpose: DocumentStore keeps exactly the members it
 * always had, so every store that already implements it (a memory document of a test, the progress store of the setup guide) keeps working unchanged, and a store that can not prove a read does not
 * implement this interface and never passes for one that does. The one reader that needs the proof is the final authority check of a write (PolicyStore::proven()), which must never take
 * "the read failed" for "nothing is stored"; cached() and fresh() can not tell the two apart.
 *
 * What proven() promises, for an implementer:
 *
 *  - It reads the storage itself, never a cache, and never answers from the memo of an earlier read. It writes nothing.
 *  - The read is exact and bounded: the document is found by the exact bytes of its name, at most as many bytes as the format allows are moved (a longer value is not transferred, so nothing is decoded
 *    that was not bounded first), and a read that did not run, that failed, or whose answer is not exactly the one that was asked for (more than one row, a row of another name, a text that is not as
 *    long as it says) is not an answer.
 *  - The answer has the shape of cached() and fresh(), and the status is one of four words: "absent" (the storage answered and nothing is stored: the document is null and so is the text), "present" (a
 *    canonical document is stored: the decoded document and the exact stored text), "invalid" (the storage answered and what is stored is not a document of the format: the document is null, the text is
 *    the stored text, or null when it was not moved) or "unavailable" (the storage did not answer provably, or what is stored can not be judged within the bound: not absent, not invalid, not known; the
 *    document and the text are null). A caller treats "unavailable" as "not known, ask again later", never as "absent".
 */
interface ProvenDocumentStore extends DocumentStore {

	/**
	 * What is stored, read from the storage itself in this call by a bounded read that proves it ran.
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null} The status (absent, present, invalid or unavailable), the decoded document and the exact stored text.
	 */
	public function proven(): array;
}
