<?php
/**
 * The approval of a suggestion: what it is bound to and when it is no longer valid.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

use MagneroSEO\Domain\Portability\Canon;

/**
 * The second consent of the family, the one that says "write THIS suggestion into THIS object", kept apart from the first (which said "send THIS payload and spend up to THIS much"). An approval names a draft by its digest:
 * SHA-256 of the identifier, the kind, the object, the digest of the suggestion and everything the suggestion was made from (the digests of the content and of the payload, the model, the version of the prompts and
 * the provider). The screen shows the digest, and the approval has to hand the same one back, so that the person approves what was shown and not something that changed in between.
 *
 * An approval is also refused, and the draft becomes STALE, when what the draft was made from is not what is now: the object's content has another digest (it was edited, or its status or its visibility changed), the
 * model of the settings is another one, or the prompts are of another version. A suggestion that was good for the old content is not approved on the strength of the old content. The right of the person on the object and the
 * state of the object at the moment of the write are judged again by the one that writes (the Applier), which is the last gate: this class only says when the draft is no longer the one that was reviewed.
 *
 * @phpstan-import-type Draft from Drafts
 */
final class Approval {

	/**
	 * The digest of a draft: the name of what a person approves, as 64 hexadecimal characters.
	 *
	 * @param array $draft A stored draft.
	 *
	 * @phpstan-param Draft $draft
	 */
	public static function digest( array $draft ): string {
		$made = Suggestion::from_stored( $draft['suggestion'] );

		return hash(
			'sha256',
			(string) Canon::encode(
				array(
					'id'         => $draft['id'],
					'kind'       => $draft['kind'],
					'otype'      => $draft['otype'],
					'oid'        => $draft['oid'],
					'suggestion' => null === $made ? '' : $made->digest(),
					'basis'      => $draft['basis'],
					'provider'   => Contract::PROVIDER,
				)
			)
		);
	}

	/**
	 * Why a draft is no longer the one that was reviewed, as a fixed word, or an empty text when it still is: "state" (it is not pending any more), "content" (the digest of the content of the object changed or the object
	 * is not eligible any more: the current digest is the empty text), "model" (the model of the settings is another one) or "prompt" (the prompts of the kind of the draft are of another version: Prompts::version() of its kind, so an image draft is judged against the image identity and a text draft against the text one).
	 *
	 * @param array  $draft           A stored draft.
	 * @param string $current_content The digest of the content of the object now, an empty text when the object cannot be sent now.
	 * @param string $current_model   The model of the settings now.
	 *
	 * @phpstan-param Draft $draft
	 */
	public static function stale_word( array $draft, string $current_content, string $current_model ): string {
		if ( Drafts::PENDING !== $draft['state'] ) {
			return 'state';
		}

		if ( '' === $current_content || $draft['basis']['content'] !== $current_content ) {
			return 'content';
		}

		if ( $draft['basis']['model'] !== $current_model ) {
			return 'model';
		}

		return Prompts::version( $draft['kind'] ) === $draft['basis']['prompt'] ? '' : 'prompt';
	}

	/**
	 * Why a draft that is being written (APPLYING) may not be reconciled now, as a fixed word, or an empty text when it may. It asks what stale_word() asks of a pending draft, EXCEPT that the content of the object may differ
	 * from the one the draft was made from: the write may be the reason, and handing the old suggestion to a changed object is not what is being reconciled (the applier answers the same operation with the result of the first
	 * write, or says it cannot). The object still has to be one that may be read for the person now (the right on it, its status, the post type that was chosen), so "content" here only says that it is not eligible.
	 *
	 * @param array  $draft         A stored draft.
	 * @param bool   $eligible      Whether the object can be read for the person now (the content reader gave content and not a refusal).
	 * @param string $current_model The model of the settings now.
	 *
	 * @phpstan-param Draft $draft
	 */
	public static function resume_word( array $draft, bool $eligible, string $current_model ): string {
		if ( Drafts::APPLYING !== $draft['state'] ) {
			return 'state';
		}

		if ( ! $eligible ) {
			return 'content';
		}

		if ( $draft['basis']['model'] !== $current_model ) {
			return 'model';
		}

		return Prompts::version( $draft['kind'] ) === $draft['basis']['prompt'] ? '' : 'prompt';
	}
}
