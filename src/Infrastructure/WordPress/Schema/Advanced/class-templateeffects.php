<?php
/**
 * Reads what the templates make a page print, as a digest.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\Schema\Advanced\PostDocument;
use MagneroSEO\Domain\Schema\Advanced\TemplateDocument;
use MagneroSEO\Domain\Schema\Advanced\TemplateEffect;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use Throwable;

/**
 * The reader the sitemap modification tracker and the propagation of a change of the template library share: the digest (TemplateEffect::digest()) of the nodes that the templates make ONE post print,
 * through the very runtime a preview uses (AdvancedGraph::preview(), so the digest and the page cannot disagree about which templates apply, in which order and with which values), under the live
 * library or under a library that the caller names (the one before a commit, for the proof that a commit changed the page). It reads and never writes.
 *
 * The answer is a text, or null when the nodes could not be read (the post does not exist or has no address, or something threw). An empty text means that no template makes this page print a node:
 * the schema module is off, the library has no template that can change a page, the post says its templates are off, its schema document is unreadable (nothing is guessed from data that cannot be
 * read) or no template applies to it. The nodes of the shop and local modules, and the core graph, are not part of it: the preview does not ask them (see AdvancedGraph::preview()), so a change that only
 * they make is not seen here.
 *
 * Cost: while the module is off, or the library has no effective template, the answer is the empty text after one cached read and nothing is built. Otherwise one preview per post.
 */
final class TemplateEffects {

	/**
	 * Creates the reader.
	 *
	 * @param TemplateStore      $templates The storage of the template library.
	 * @param AdvancedGraph      $graph     The runtime a preview is made by.
	 * @param SettingsRepository $settings  The site settings (the schema switch).
	 */
	public function __construct(
		private readonly TemplateStore $templates,
		private readonly AdvancedGraph $graph,
		private readonly SettingsRepository $settings,
	) {
	}

	/**
	 * The digest of what the templates make a post print now, the live library, an empty text for none, null when the nodes could not be read.
	 *
	 * @param int $post_id The post ID.
	 */
	public function digest( int $post_id ): ?string {
		if ( $post_id < 1 || ! $this->settings->get()->schema_enabled() ) {
			return '';
		}

		$read = $this->templates->cached();

		if ( TemplateDocument::CURRENT !== $read['state'] || ! self::effective( $read['document'] ) ) {
			return '';
		}

		return $this->digest_with( $post_id, $read['document'] );
	}

	/**
	 * The digest of what the templates of a given library make a post print, whatever the schema switch says (a caller that compares two libraries, or the state before a switch, asks for exactly that).
	 * An empty text for none, null when the nodes could not be read.
	 *
	 * @param int              $post_id The post ID.
	 * @param TemplateDocument $library The library.
	 */
	public function digest_with( int $post_id, TemplateDocument $library ): ?string {
		if ( $post_id < 1 ) {
			return null;
		}

		if ( ! self::effective( $library ) ) {
			return '';
		}

		try {
			$preview = $this->graph->preview( $post_id, null, $library );
		} catch ( Throwable ) {
			return null;
		}

		return null === $preview ? null : TemplateEffect::digest( $preview['nodes'] );
	}

	/**
	 * The digest of what the templates of a given library make a post print under a given schema document of that post, both supplied by the caller (a caller that observed them itself): nothing of
	 * this reader's own settings, storage or cached reads is used. An empty text for a library without an effective template and for a document whose templates are off, null when the nodes could not
	 * be read. The preview behind it still reads the page facts by its own means; nothing about those is claimed fresh or atomic here.
	 *
	 * @param int              $post_id  The post ID.
	 * @param PostDocument     $document The schema document of the post.
	 * @param TemplateDocument $library  The library.
	 */
	public function digest_observed( int $post_id, PostDocument $document, TemplateDocument $library ): ?string {
		if ( $post_id < 1 ) {
			return null;
		}

		if ( ! self::effective( $library ) || PostDocument::TEMPLATES_OFF === $document->templates() ) {
			return '';
		}

		try {
			$preview = $this->graph->preview( $post_id, $document, $library );
		} catch ( Throwable ) {
			return null;
		}

		return null === $preview ? null : TemplateEffect::digest( $preview['nodes'] );
	}

	/**
	 * Whether any template of the library can change a page (TemplateEffect::effective()).
	 *
	 * @param TemplateDocument $library The library.
	 */
	public static function effective( TemplateDocument $library ): bool {
		foreach ( $library->all() as $template ) {
			if ( TemplateEffect::effective( $template ) ) {
				return true;
			}
		}

		return false;
	}
}
