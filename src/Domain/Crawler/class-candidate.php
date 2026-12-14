<?php
/**
 * One link of a source that may be checked.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * One link found in the content of a source post that passed every rule of the intake: an http or https address in the strict shape of Target, not local
 * only, no secret in its query, not a private address. Its key (Target::key()) names it for the queue and the history; whether it is on this site decides
 * whether the redirect action may ever be offered for it.
 */
final class Candidate {

	/**
	 * Creates the candidate.
	 *
	 * @param Target $target   The address.
	 * @param bool   $internal Whether the host is the host of this site.
	 */
	public function __construct(
		public readonly Target $target,
		public readonly bool $internal,
	) {
	}

	/**
	 * The key of the address.
	 */
	public function key(): string {
		return $this->target->key();
	}
}
