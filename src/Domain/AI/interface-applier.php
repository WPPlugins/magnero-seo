<?php
/**
 * The door through which an approved suggestion is written.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The only way a suggestion ever reaches a stored object. The family itself writes nothing to a post, a term, a schema document or an image: it decides WHAT may be written (a validated suggestion, approved by a person
 * against the digest they were shown, still fresh) and hands the write to the engine that already owns every write of this kind (the portability engine: a previewed, journalled operation with the old value, the rights,
 * the conflict check and the rollback). An implementation therefore writes through that engine, as an operation of its own kind, as the person who approved, and answers with the operation that can be taken back.
 *
 * The single-site composition supplies the shared portability writer. A caller without an available writer receives NullApplier, which writes nothing and says so (UNAVAILABLE): a draft stays pending, nothing is called applied, and no screen or tool shows a control that
 * pretends to write. What the engine has to be taught for the kinds of this family (an operation kind, the targets of the SEO document, of the typed schema entry and of the alternative text of an image, their source
 * word and their rights) is listed in docs/AI_IMPLEMENTATION_PROGRESS.md.
 *
 * THE CLAIM AND THE OPERATION. The family takes a CLAIM on a draft BEFORE it calls apply(): the draft is moved from pending to APPLYING by a compare-and-swap, and its "apply" row then holds {status: "applying", op, at, user}.
 * "op" is the operation identifier (32 hexadecimal characters) chosen BEFORE the call, and apply() is handed the draft WITH that row. The identifier is the IDEMPOTENCY KEY of the write: an implementation never writes one
 * identifier twice. While the claim holds, no other approval writes the draft and no rejection can take it (a draft that is being written cannot be rejected, because the object may already be changed).
 *
 * WHAT AN ANSWER MEANS. The answers UNAVAILABLE, CONFLICT and BLOCKED are a DEFINITE "nothing was written": an implementation answers them only when it can say so, and the claim is then given back (the draft is pending again,
 * and the next approval is a new attempt with a new identifier). APPLIED says the write was made and read back. Every other end (FAILED, an exception, a process that died, a word this build does not know) is UNCERTAIN: the
 * write may have happened, so the claim is KEPT (the draft stays APPLYING and cannot be rejected) and only a reconciliation can end it.
 *
 * RECONCILIATION. A claim that outlived its attempt (Limits::APPLY_LEASE) is NEVER resumed by itself and never by a retry that nobody asked for: a person approves again, with the digest they were shown, and the facade asks again
 * everything an approval asks (the right of that person, the object, the settings, the model and the prompts), except that the content of the object may differ from the one the draft was made from, because the write may be the
 * reason. It hands the draft with the SAME claim to apply() ONLY when is_idempotent() says that the implementation answers a repeated identifier with the result of the first write (APPLIED with the journal of that write)
 * and never writes twice. An implementation that does not say so is never asked again: the answer is "needs_reconciliation", nothing is sent to it and the draft stays APPLYING. This guarantee is part of the contract and has to
 * be PROVEN for a real implementation before it answers true.
 *
 * @phpstan-import-type Draft from Drafts
 */
interface Applier {

	/**
	 * Whether a suggestion of a kind can be written at all by this implementation (so that a screen shows the control, and a tool offers the call, only when there is something behind it).
	 *
	 * @param string $kind The kind.
	 */
	public function can_apply( string $kind ): bool;

	/**
	 * Whether this implementation answers an operation identifier it has already written with the result of that write and never writes it twice (the guarantee that makes a claim that outlived a crash safe to resume). False
	 * when it is not known: the facade never resumes a claim with it (see the class comment).
	 *
	 * @param string $kind The kind.
	 */
	public function is_idempotent( string $kind ): bool;

	/**
	 * Writes an approved suggestion as the person who approved it. It never throws: a failure is a word of the answer.
	 *
	 * @param array $draft A stored draft that is APPLYING: it was approved against its digest and was fresh when it was claimed; its "apply" row is the claim, whose "op" is the idempotency key of this write.
	 * @param int   $user  The person who approved it.
	 *
	 * @phpstan-param Draft $draft
	 */
	public function apply( array $draft, int $user ): ApplyResult;
}
