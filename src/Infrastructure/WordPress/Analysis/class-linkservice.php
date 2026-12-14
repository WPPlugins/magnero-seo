<?php
/**
 * Link and image scanning of posts as a service.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\HtmlExtractor;
use MagneroSEO\Domain\Analysis\Links\Edge;
use MagneroSEO\Domain\Analysis\Links\LinkGraphWriter;
use MagneroSEO\Domain\Analysis\Links\LinkIndexer;
use MagneroSEO\Domain\Analysis\Links\LinkScan;
use MagneroSEO\Domain\Analysis\Links\LinksDocument;
use MagneroSEO\Domain\Analysis\Links\LinksState;
use MagneroSEO\Domain\Analysis\Links\LinkStore;
use MagneroSEO\Domain\Analysis\Links\Suggestions;
use MagneroSEO\Domain\Analysis\Fold;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\Analysis\Rendering\ContentSource;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;
use WP_Query;

/**
 * Scans the links and images of one post, keeps the incoming lists of its targets in step, and answers questions about the link
 * graph from stored documents only (never a site-wide query on a page view). What the queue handler, an admin screen, a save hook
 * and later a REST route or a command call.
 *
 * The generation of a full scan lives in one small option document (LinksState); a scan of a single post uses the current
 * generation. Nothing here requests an address, changes post content or writes anywhere but the product's own meta and option.
 */
final class LinkService {

	/**
	 * Most candidate posts looked at for link suggestions.
	 */
	public const CANDIDATES = 200;

	/**
	 * Creates the service.
	 *
	 * @param LinkIndexer        $indexer The graph maintenance.
	 * @param LinkStore          $store   Stored documents.
	 * @param LocalTargets       $targets Finds the local target of internal links.
	 * @param OptionDocuments    $options Option documents.
	 * @param string             $state   Option name of the scan state (from StorageNames).
	 * @param ObjectSupport      $support Supported post types.
	 * @param FocusStore         $focus   Stored keyphrases.
	 * @param Clock              $clock   The clock.
	 * @param ContentSource|null $content The content source the content analysis reads too (ANA-02, ADM-10): the scan reads the same text of a post, so the two cannot disagree; null for the saved text with its shortcodes removed, as before.
	 * @param ContentLocale|null $locale  The locale of the content of a post (the language of the post for a multilingual integration); null for the site locale.
	 */
	public function __construct(
		private readonly LinkIndexer $indexer,
		private readonly LinkStore $store,
		private readonly LocalTargets $targets,
		private readonly OptionDocuments $options,
		private readonly string $state,
		private readonly ObjectSupport $support,
		private readonly FocusStore $focus,
		private readonly Clock $clock,
		private readonly ?ContentSource $content = null,
		private readonly ?ContentLocale $locale = null,
	) {
	}

	/**
	 * The scan state, null when the stored one is of a newer version or damaged.
	 */
	public function state(): ?LinksState {
		return LinksState::from_document( $this->options->read( $this->state ) );
	}

	/**
	 * What the stored scan state is (a Document constant).
	 */
	public function state_kind(): string {
		return LinksState::inspect( $this->options->read( $this->state ) );
	}

	/**
	 * Starts a new generation for a full scan. Internal: only the scan job calls it; no permission check.
	 *
	 * @return LinksState|null The new state, null when it could not be written.
	 */
	public function begin_scan(): ?LinksState {
		$now    = $this->clock->now();
		$result = null;

		$status = $this->options->update(
			$this->state,
			static function ( ?string $raw ) use ( $now, &$result ): string|false|null {
				$current = LinksState::from_document( $raw );

				if ( null === $current ) {
					return false;
				}

				$result = $current->begin( $now );

				return $result->to_document();
			}
		);

		return OptionDocuments::APPLIED === $status ? $result : null;
	}

	/**
	 * Marks the current generation as completed. Internal: only the scan job calls it; no permission check.
	 */
	public function complete_scan(): bool {
		$now = $this->clock->now();

		$status = $this->options->update(
			$this->state,
			static function ( ?string $raw ) use ( $now ): string|false|null {
				$current = LinksState::from_document( $raw );

				return null === $current ? false : $current->complete( $now )->to_document();
			}
		);

		return OptionDocuments::APPLIED === $status || OptionDocuments::UNCHANGED === $status;
	}

	/**
	 * Why a post is not scanned, or null when it is.
	 *
	 * @param WP_Post $post The post.
	 */
	public function ineligible( WP_Post $post ): ?string {
		if ( 'publish' !== $post->post_status ) {
			return 'not_published';
		}

		if ( '' !== (string) $post->post_password ) {
			return 'password_protected';
		}

		return $this->support->supports_post_type( (string) $post->post_type ) ? null : 'unsupported_type';
	}

	/**
	 * Scans the links and images of a post and registers its links in the lists of their targets. Internal: no permission check; a request goes through Actions.
	 *
	 * @param WP_Post $post The post.
	 */
	public function scan( WP_Post $post ): LinkOutcome {
		$reason = $this->ineligible( $post );

		if ( null !== $reason ) {
			return new LinkOutcome( LinkOutcome::SKIPPED, $reason );
		}

		$state = $this->state();

		if ( null === $state ) {
			return new LinkOutcome( LinkOutcome::BLOCKED, 'state_unreadable' );
		}

		if ( ! HtmlExtractor::available() ) {
			return new LinkOutcome( LinkOutcome::FAILED, 'dom_unavailable' );
		}

		$content = HtmlExtractor::extract( null === $this->content ? strip_shortcodes( (string) $post->post_content ) : $this->content->html( $post )->html );
		$result  = LinkScan::run( $content, (string) ( ObjectFacts::post_url( $post ) ?? '' ), home_url(), (int) $post->ID, $this->targets );
		$indexed = $this->indexer->index( (int) $post->ID, $result['edges'], $result['images'], $result['stats'], $state->generation, $this->clock->now() );

		return match ( $indexed['status'] ) {
			LinkStore::UPDATED => new LinkOutcome( LinkOutcome::SCANNED, '', $result['stats'] ),
			LinkStore::UNCHANGED => new LinkOutcome( LinkOutcome::UNCHANGED, '', $result['stats'] ),
			LinkStore::BLOCKED => new LinkOutcome( LinkOutcome::BLOCKED, self::blocked_reason( $indexed['reason'] ) ),
			default => new LinkOutcome( LinkOutcome::FAILED, self::failure_reason( $indexed['reason'] ) ),
		};
	}

	/**
	 * The reason code of a scan that was stopped by a document it must not change, from the reason of the graph write: a post this one links to
	 * with link data of a newer version, a document (of this post or of a target) that is damaged, or, for everything else, a newer version.
	 *
	 * @param string $reason The reason of LinkIndexer::index().
	 */
	public static function blocked_reason( string $reason ): string {
		return match ( $reason ) {
			'target_blocked' => 'target_blocked',
			LinkGraphWriter::SOURCE_DAMAGED => LinkGraphWriter::SOURCE_DAMAGED,
			LinkGraphWriter::TARGET_DAMAGED => LinkGraphWriter::TARGET_DAMAGED,
			default => 'newer_version',
		};
	}

	/**
	 * The reason code of a scan that failed, from the reason of the graph write.
	 *
	 * A scan that was overtaken by another scan of the same post (or by a newer generation) is its own word: nothing outdated was stored, and
	 * the post is scanned again by whichever scan came last. A journal that outgrew its limit is another: the leftovers of earlier incomplete
	 * scans are being cleaned and the scan is repeated safely.
	 *
	 * @param string $reason The reason of LinkIndexer::index().
	 */
	public static function failure_reason( string $reason ): string {
		return match ( $reason ) {
			'target_failed' => 'target_not_updated',
			LinkGraphWriter::SUPERSEDED => LinkGraphWriter::SUPERSEDED,
			LinkGraphWriter::JOURNAL_FULL => LinkGraphWriter::JOURNAL_FULL,
			default => 'not_stored',
		};
	}

	/**
	 * Scans a post by id; a post that is gone or no longer eligible is removed from the incoming lists of its targets. Internal: no permission check; a request goes through Actions.
	 *
	 * @param int $post_id Post id.
	 */
	public function scan_id( int $post_id ): LinkOutcome {
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		if ( ! $post instanceof WP_Post ) {
			$this->forget( $post_id );

			return new LinkOutcome( LinkOutcome::SKIPPED, 'not_found' );
		}

		$outcome = $this->scan( $post );

		if ( LinkOutcome::SKIPPED === $outcome->status ) {
			$this->forget( $post_id );
		}

		return $outcome;
	}

	/**
	 * Makes the incoming list of a post belong to the current generation and says whether anything links to it.
	 *
	 * @param int $post_id Post id.
	 * @return string 'orphan', 'linked', 'unscanned', or a LinkStore status (BLOCKED, DAMAGED, FAILED) when the document could not be written.
	 */
	public function tally( int $post_id ): string {
		$state = $this->state();

		return null === $state ? LinkStore::BLOCKED : $this->indexer->tally( $post_id, $state->generation );
	}

	/**
	 * Removes a post from the incoming lists of everything it links to.
	 *
	 * @param int $post_id Post id.
	 * @return array{touched: int, failed: array<int, int>, complete: bool} How many target documents were looked at, the ids of those that could not be changed, and whether the post is now fully forgotten.
	 */
	public function forget( int $post_id ): array {
		return $this->indexer->forget_source( $post_id );
	}

	/**
	 * The posts whose incoming list may hold an entry of a post that its own record of links does not account for: what a scan or a forget that
	 * stopped (a failed write, a lost lock, a crash) left to be taken back by the next one. Empty when the graph of the post is settled. Read fresh from
	 * the store, so it is for diagnostics and tests, not for a page view.
	 *
	 * @param int $post_id Post id.
	 * @return array<int, int> Post ids, ascending.
	 */
	public function pending_targets( int $post_id ): array {
		return $this->indexer->pending( $post_id );
	}

	/**
	 * The stored link document of a post.
	 *
	 * @param int $post_id Post id.
	 */
	public function document( int $post_id ): ?LinksDocument {
		return $this->store->get( $post_id );
	}

	/**
	 * What the stored link document of a post is (a Document constant): absent, current, newer, or invalid for damaged text and for more than one row.
	 *
	 * @param int $post_id Post id.
	 */
	public function document_state( int $post_id ): string {
		return $this->store->state( $post_id );
	}

	/**
	 * The candidates of the suggestions out of the posts a query returned, newest change first: the post itself is left out, and at most CANDIDATES
	 * remain. The query asks for CANDIDATES + 1 posts, so whether or not the post is among them the pool is the CANDIDATES most recently changed other posts,
	 * in the order the query gave them.
	 *
	 * @param array<int, mixed> $posts  What the query returned (WP_Post objects).
	 * @param int               $source The post the suggestions are for.
	 * @return array<int, mixed>
	 */
	public static function pool( array $posts, int $source ): array {
		$kept = array();

		foreach ( $posts as $post ) {
			if ( ! is_object( $post ) || (int) ( $post->ID ?? 0 ) === $source ) {
				continue;
			}

			$kept[] = $post;

			if ( count( $kept ) >= self::CANDIDATES ) {
				break;
			}
		}

		return $kept;
	}

	/**
	 * Posts this post could link to, best first: a bounded set of the most recently changed public posts, ranked by shared words. The keyphrases of the post and of every candidate are read in the
	 * locale of that very post; with a language provider that is one answer per post (at most CANDIDATES + 1 posts), asked for in this request only, and none without a ContentLocale.
	 *
	 * @param int $post_id Post id.
	 * @param int $limit   Most suggestions.
	 * @return array<int, array{id: int, title: string, score: float, terms: array<int, string>}>
	 */
	public function suggestions( int $post_id, int $limit = 5 ): array {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post || null !== $this->ineligible( $post ) || ! HtmlExtractor::available() ) {
			return array();
		}

		$text   = HtmlExtractor::extract( strip_shortcodes( (string) $post->post_content ) )->text;
		$own    = $this->focus->get( $post_id, $this->turkish( $post ) );
		$doc    = $this->store->get( $post_id );
		$linked = array();

		foreach ( null === $doc ? array() : $doc->edges as $edge ) {
			if ( Edge::INTERNAL === $edge->kind && $edge->target > 0 ) {
				$linked[] = $edge->target;
			}
		}

		$query = new WP_Query(
			array(
				'post_type'              => $this->support->post_types(),
				'post_status'            => 'publish',
				'has_password'           => false,
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				// One more than the pool: the post itself may be among the most recently changed ones, and is taken out below without a query argument that excludes posts.
				'posts_per_page'         => self::CANDIDATES + 1,
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
				'update_post_meta_cache' => true,
				'lazy_load_term_meta'    => false,
			)
		);

		$candidates = array();
		$titles     = array();

		foreach ( self::pool( $query->posts, $post_id ) as $candidate ) {
			if ( ! $candidate instanceof WP_Post ) {
				continue;
			}

			$focus                          = $this->focus->get( (int) $candidate->ID, $this->turkish( $candidate ) );
			$title                          = wp_strip_all_tags( get_the_title( $candidate ) );
			$titles[ (int) $candidate->ID ] = $title;
			$candidates[]                   = array(
				'id'    => (int) $candidate->ID,
				'title' => $title,
				'focus' => null !== $focus && null !== $focus->primary ? $focus->primary->text : '',
				'slug'  => (string) $candidate->post_name,
			);
		}

		$ranked = Suggestions::rank( $text, null !== $own && null !== $own->primary ? $own->primary->text : '', $candidates, $linked, $post_id, $limit );

		return array_map(
			static fn ( array $row ): array => array(
				'id'    => $row['id'],
				'title' => $titles[ $row['id'] ] ?? '',
				'score' => $row['score'],
				'terms' => $row['terms'],
			),
			$ranked
		);
	}

	/**
	 * Whether the Turkish rule for the letter I applies to the keyphrases of a post: decided by the locale of THAT post (the site locale when no language is known for it, and without a
	 * ContentLocale). A candidate is read in its own locale, never in the one of the post the suggestions are asked for.
	 *
	 * @param WP_Post $post The post.
	 */
	private function turkish( WP_Post $post ): bool {
		return Fold::is_turkish( null === $this->locale ? get_locale() : $this->locale->of( $post ) );
	}
}
