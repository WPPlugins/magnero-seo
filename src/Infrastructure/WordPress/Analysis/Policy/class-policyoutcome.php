<?php
/**
 * What reading or changing the analysis policy came to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Policy;

use MagneroSEO\Domain\Analysis\Policy\EffectivePolicy;

/**
 * The outcome of PolicyService::save() (and of its dry run): saved (the document was written, with its new revision), unchanged (nothing in the request differs from the
 * stored policy; nothing was written), invalid (`errors` has one code per refused field; nothing was written), forbidden (the user may not change the policy), stale (the
 * revision named is not the stored one; read again), blocked (the stored document is of a later version or damaged and is never overwritten), unavailable (the storage name was
 * not given to this build: nothing can be stored, and nothing was) or failed (the write was refused or not proven; the stored document is as it was). A refusal changes nothing.
 *
 * With `dry_run` the answer is what a save WOULD do: the same statuses (saved means "would be saved"), no write.
 */
final class PolicyOutcome {

	public const SAVED       = 'saved';
	public const UNCHANGED   = 'unchanged';
	public const INVALID     = 'invalid';
	public const FORBIDDEN   = 'forbidden';
	public const STALE       = 'stale';
	public const BLOCKED     = 'blocked';
	public const UNAVAILABLE = 'unavailable';
	public const FAILED      = 'failed';

	/**
	 * Creates the outcome.
	 *
	 * @param string                $status  One of the status constants.
	 * @param array<string, string> $errors  Refusal code per field, for invalid.
	 * @param EffectivePolicy|null  $policy  The policy that is in force after the call (the new one after a save; with a dry run, the one that would be).
	 * @param array<int, string>    $changed What changed (rule ids, "render_mode", "auto").
	 * @param bool                  $dry_run Whether nothing was written because it was a dry run.
	 *
	 * @phpstan-param list<string> $changed
	 */
	public function __construct(
		public readonly string $status,
		public readonly array $errors = array(),
		public readonly ?EffectivePolicy $policy = null,
		public readonly array $changed = array(),
		public readonly bool $dry_run = false,
	) {
	}

	/**
	 * Whether the policy was (or, with a dry run, would be) changed.
	 */
	public function is_changed(): bool {
		return self::SAVED === $this->status;
	}
}
