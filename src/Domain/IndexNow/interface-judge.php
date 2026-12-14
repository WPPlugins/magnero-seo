<?php
/**
 * The question "may these pages be announced to IndexNow, and under which address".
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

/**
 * The one seam between the queue and the rest of the product: the real judge asks the shared indexing policy (Targets); a test hands in one that
 * answers a fixed table. It is asked when pages are queued and again when they are sent, and it must answer from the stored state of the pages at that
 * moment, never from a copy kept earlier. It makes no request to any other server and no crawl.
 *
 * The question is asked for a bounded list at once, not page by page, so that the judge can read what it needs for all of them together and within a
 * budget (the real one loads the post rows with one query and the stored SEO documents with the bounded readers of the sitemap, and never lets
 * WordPress load every meta key of every page).
 */
interface Judge {

	/**
	 * Judges a list of pages.
	 *
	 * @param array<int, int> $post_ids The IDs of the pages: at most Limits::JUDGE_BATCH.
	 * @param Origin          $origin   The site origin the addresses must be on.
	 * @return array<int, array{url: string|null, reason: string}> One answer for every ID given, by ID: the address to announce, or null and a fixed word that says why not.
	 *
	 * @phpstan-param list<int> $post_ids
	 */
	public function check_many( array $post_ids, Origin $origin ): array;
}
