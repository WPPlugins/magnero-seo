<?php
/**
 * The applier of a site where the way to write a suggestion is not wired.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * Writes nothing and says so. It is what the family is given until the portability engine has been taught the kinds of this family (see Applier): a draft that is approved through it stays pending, and the answer is
 * UNAVAILABLE, never APPLIED.
 *
 * @phpstan-import-type Draft from Drafts
 */
final class NullApplier implements Applier {

	/**
	 * Whether a suggestion of a kind can be written: never.
	 *
	 * @param string $kind The kind.
	 */
	public function can_apply( string $kind ): bool {
		return false;
	}

	/**
	 * Whether a repeated operation is answered with the result of the first write: never, because there is no write.
	 *
	 * @param string $kind The kind.
	 */
	public function is_idempotent( string $kind ): bool {
		return false;
	}

	/**
	 * Does not write: the answer is UNAVAILABLE.
	 *
	 * @param array $draft A stored draft.
	 * @param int   $user  The person who approved it.
	 *
	 * @phpstan-param Draft $draft
	 */
	public function apply( array $draft, int $user ): ApplyResult {
		return new ApplyResult( ApplyResult::UNAVAILABLE, '', 'not_wired' );
	}
}
