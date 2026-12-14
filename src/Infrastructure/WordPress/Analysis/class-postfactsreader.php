<?php
/**
 * Reads the stored facts of a post for the audit.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\Audit\PostFacts;
use MagneroSEO\Domain\Analysis\Finding;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use WP_Post;

/**
 * Builds the PostFacts of a published post without any request and without reading the body: the head values from the shared
 * resolver, the stored content analysis (if one exists) and the stored link document (if one exists, with the link graph state).
 * What is not stored is reported as null, which the audit treats as "not checked".
 */
final class PostFactsReader {

	/**
	 * Creates the reader.
	 *
	 * @param PostSubjects  $subjects The head values of a post.
	 * @param AnalysisStore $analysis Stored analysis results.
	 * @param LinkService   $links    Stored link documents and the scan state.
	 */
	public function __construct(
		private readonly PostSubjects $subjects,
		private readonly AnalysisStore $analysis,
		private readonly LinkService $links,
	) {
	}

	/**
	 * The facts of a post.
	 *
	 * @param WP_Post $post The post.
	 */
	public function read( WP_Post $post ): PostFacts {
		$id   = (int) $post->ID;
		$head = $this->subjects->head( $post );
		$own  = (string) ( ObjectFacts::post_url( $post ) ?? '' );

		$declared = (string) ( $head['declared_url'] ?? '' );
		$custom   = '' !== $declared && '' !== $own && untrailingslashit( $declared ) !== untrailingslashit( $own );
		$offsite  = $custom && $this->host( $declared ) !== $this->host( home_url() );

		$result = $this->analysis->get( $id );
		$reuse  = $result?->finding( 'keyword_reuse' );
		$doc    = $this->links->document( $id );
		$state  = $this->links->state();
		$orphan = null;

		if ( null !== $doc && $doc->scanned_at > 0 && null !== $state && $state->is_complete() ) {
			$orphan = (int) get_option( 'page_on_front' ) === $id ? false : $doc->is_orphan( $state->generation );
		}

		return new PostFacts(
			id: $id,
			title_length: mb_strlen( $head['title'], 'UTF-8' ),
			description_length: mb_strlen( $head['description'], 'UTF-8' ),
			noindex: $head['noindex'],
			canonical_custom: $custom,
			canonical_offsite: $offsite,
			words: $result?->words,
			analysis_label: $result?->label,
			keyword_reused: null === $reuse ? null : Finding::GOOD !== $reuse->status,
			links: null !== $doc && $doc->scanned_at > 0 ? $doc->stats : null,
			orphan: $orphan,
		);
	}

	/**
	 * The lower-case host of an address, empty when it has none.
	 *
	 * @param string $url An absolute address.
	 */
	private function host( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}
}
