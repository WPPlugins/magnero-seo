<?php
/**
 * An applier that makes its journal ready BEFORE the claim of the draft.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The extra door of an applier whose write is a journalled operation that has its own identifier (the portability engine). The plain Applier is handed a claim whose "op" the facade chose; an operation of the engine can not
 * have such an identifier (its identifier names the slot that keeps it), so the facade asks this applier for the identifier FIRST:
 *
 *  1. prepare(): the applier checks everything that can be known without writing (the kind, the person, the object, its document, the value) and makes a REAL journalled preview of the write, which holds the old value and the
 *     new one and writes NOTHING to the object. It answers the full identifier of that preview, or a definite "nothing was written" (UNAVAILABLE, CONFLICT or BLOCKED; never FAILED, never APPLIED), in which case the draft is not
 *     claimed at all. A preview that is never claimed (a crash, a lost claim) is harmless: it writes nothing and it expires.
 *  2. the facade CLAIMS the draft by compare-and-swap with THAT identifier as the "op" of the claim. Of two approvals only the one whose claim is stored goes on; the other one calls discard() for its own preview.
 *  3. apply(): only the holder of the claim is handed the draft, and it confirms exactly that operation. Every retry (a crash, a lost answer) is handed the SAME identifier and finds the SAME operation: an operation that is
 *     missing, evicted, unreadable or bound to another draft is never replaced by a new one, because nothing proves that the first one did not write.
 *
 * An applier that is not a PreparedApplier is used exactly as before (the facade chooses the identifier of the claim).
 *
 * @phpstan-import-type Draft from Drafts
 */
interface PreparedApplier extends Applier {

	/**
	 * Makes the journalled preview of the write of a PENDING draft for the person who approves it, writing nothing to the object.
	 *
	 * @param array $draft A stored draft that is pending and was approved against its digest (it has no claim yet).
	 * @param int   $user  The person who approves it.
	 * @return string|ApplyResult The identifier of the preview (32 hexadecimal characters), or UNAVAILABLE, CONFLICT or BLOCKED when it is known that nothing can be written.
	 *
	 * @phpstan-param Draft $draft
	 */
	public function prepare( array $draft, int $user ): string|ApplyResult;

	/**
	 * Drops a preview that prepare() made and that did not get the claim: only while it is still exactly the unconfirmed preview of that person. A preview that was confirmed, is running or is not theirs is left as it is. It never throws.
	 *
	 * @param string $op   The identifier prepare() answered.
	 * @param int    $user The person who approved it.
	 */
	public function discard( string $op, int $user ): void;
}
