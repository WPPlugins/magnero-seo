<?php
/**
 * Finds the local target of internal links.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

/**
 * Answers, for a set of internal links, what their targets are on this site: from stored posts and own rules only, never by
 * requesting the address. The key of a link is TargetKey::of().
 */
interface TargetResolver {

	/**
	 * The local target of each link.
	 *
	 * @param array<string, LinkClass> $links Internal links by TargetKey::of().
	 * @return array<string, TargetInfo> A target for every key (UNRESOLVED when nothing is known).
	 */
	public function resolve( array $links ): array;
}
