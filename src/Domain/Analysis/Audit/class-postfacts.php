<?php
/**
 * The stored facts the per-post audit rules read.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Audit;

/**
 * What the audit knows about one published post without any request: the title and description the head would print, its
 * indexing and canonical decisions, and, when those scans exist, the stored content analysis and link scan. A value of null means
 * "that scan has not run for this post", which is reported as unavailable and never as a pass.
 */
final class PostFacts {

	/**
	 * Creates the facts.
	 *
	 * @param int                     $id                 Post id.
	 * @param int                     $title_length       Characters of the document title the head prints.
	 * @param int                     $description_length Characters of the meta description the head prints.
	 * @param bool                    $noindex            Whether the head asks not to index the post.
	 * @param bool                    $canonical_custom   Whether the post declares a canonical address other than its own.
	 * @param bool                    $canonical_offsite  Whether that address is on another host.
	 * @param int|null                $words              Words of the body from the stored analysis, null without one.
	 * @param string|null             $analysis_label     Label of the stored analysis (good, warning, problem), null without one.
	 * @param bool|null               $keyword_reused     Whether another post shares the focus keyphrase, null when unknown.
	 * @param array<string, int>|null $links              Counters of the stored link scan (LinksDocument::STATS), null without one.
	 * @param bool|null               $orphan             Whether nothing links to the post, null when the link graph is not complete.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $title_length,
		public readonly int $description_length,
		public readonly bool $noindex,
		public readonly bool $canonical_custom,
		public readonly bool $canonical_offsite,
		public readonly ?int $words = null,
		public readonly ?string $analysis_label = null,
		public readonly ?bool $keyword_reused = null,
		public readonly ?array $links = null,
		public readonly ?bool $orphan = null,
	) {
	}
}
