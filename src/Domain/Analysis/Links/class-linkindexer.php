<?php
/**
 * Keeps the incoming links of posts in step with the outgoing links of their sources.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

use Closure;

/**
 * The link graph in bounded pieces (LNK-01, LNK-02, LNK-04). Each post's document lists its outgoing edges; each target's document
 * lists, at most 100, the posts that link to it. There is no site-wide graph anywhere: indexing one post touches its own document
 * and the documents of the posts it links to or stopped linking to.
 *
 * A scan has a generation number. An inbound list that belongs to an older generation is dropped when it is next touched, so a new
 * full scan rebuilds every list without a separate "clear everything" pass; a post whose edges were registered under the current
 * generation is only compared with its previous edges (adds and removals), and registered completely when it was not.
 *
 * Every change that starts from one source (a scan, a forget) goes through LinkGraphWriter, which records in the source's own document
 * which posts are about to change before it changes any, and refuses a write once another scan or forget of the same source has
 * claimed it: an interrupted or overtaken run leaves nothing that the next one cannot take back. A document that is damaged (or of a newer
 * version) is never changed, and never taken for a missing one: the run stops, says which document it was, and leaves the bytes alone.
 */
final class LinkIndexer {

	/**
	 * The ordered writes of the graph.
	 *
	 * @var LinkGraphWriter
	 */
	private readonly LinkGraphWriter $writer;

	/**
	 * Creates the indexer.
	 *
	 * @param LinkStore    $store  The stored documents.
	 * @param Closure|null $tokens Makes the token of a claim; null for the random default (see LinkGraphWriter).
	 *
	 * @phpstan-param (Closure(): string)|null $tokens
	 */
	public function __construct( private readonly LinkStore $store, ?Closure $tokens = null ) {
		$this->writer = new LinkGraphWriter( $store, $tokens );
	}

	/**
	 * Registers the links of one source post in the lists of their targets, then stores its scan.
	 *
	 * The order is what makes a retry safe: the source's own document first records the posts that are about to change, then every target
	 * is changed, and the scan itself is stored LAST, after every target change succeeded. If any target could not be changed (a failed
	 * write, or a document of a newer version) the scan is not stored, the source's old links stay on record together with the journal of
	 * the posts that may have been changed, and the next attempt, with the same links or others, takes back whatever the stopped one left
	 * (adding a source that is listed already, or removing one that is gone, changes nothing). A source document of a newer version stops
	 * the call before any target is touched. A call that finds the source claimed by another scan meanwhile stops with the reason
	 * `superseded` and writes nothing more.
	 *
	 * @param int                                             $source     Source post id.
	 * @param Edge[]                                          $edges      Its outgoing links.
	 * @param array<int, array{src: string, codes: string[]}> $images     Its images with an alt problem.
	 * @param array<string, int>                              $stats      Its counters.
	 * @param int                                             $generation Current scan generation.
	 * @param int                                             $now        Unix time.
	 * @return array{status: string, reason: string, failed: array<int, int>} A LinkStore status (UPDATED, UNCHANGED, BLOCKED or FAILED); the reason when it is not a success (source_blocked, source_damaged, source_failed, target_blocked, target_damaged, target_failed, superseded, journal_full); the ids of the targets that could not be changed.
	 */
	public function index( int $source, array $edges, array $images, array $stats, int $generation, int $now ): array {
		$new_anchor = array();

		foreach ( $edges as $edge ) {
			if ( Edge::INTERNAL === $edge->kind && $edge->target > 0 && $edge->target !== $source && ! isset( $new_anchor[ $edge->target ] ) ) {
				$new_anchor[ $edge->target ] = $edge->anchor;
			}
		}

		return $this->writer->run(
			$source,
			$generation,
			static fn ( ?LinksDocument $old ): array => self::changes( $old, $new_anchor, $generation ),
			static fn ( ?LinksDocument $document ): LinksDocument => ( $document ?? LinksDocument::blank( $generation ) )->with_scan( $now, $generation, $edges, $images, $stats )
		);
	}

	/**
	 * Removes a post from the incoming lists of everything it links to (a post that was deleted, trashed or unpublished). Its own
	 * document keeps its record of links, marked as not registered.
	 *
	 * Interrupted at any point, it leaves the journal of the posts that may still list the source, so the next forget, and the next scan with
	 * whatever links the post has by then, finish the job.
	 *
	 * @param int $source Source post id.
	 * @return array{touched: int, failed: array<int, int>, complete: bool} How many target documents were looked at, the ids of those that could not be changed, and whether the source is now fully forgotten.
	 */
	public function forget_source( int $source ): array {
		$touched = 0;
		$result  = $this->writer->run(
			$source,
			0,
			static function ( ?LinksDocument $old ) use ( &$touched ): array {
				$touched = 0;
				$writes  = array();

				foreach ( null === $old ? array() : $old->edges as $edge ) {
					if ( Edge::INTERNAL === $edge->kind && $edge->target > 0 ) {
						++$touched;

						$writes[ $edge->target ] = null;
					}
				}

				// A source that is marked as not registered and has no journal is in no list; there is nothing to take out.
				if ( null === $old || ( 0 === $old->edges_generation && array() === $old->journal ) ) {
					return array();
				}

				foreach ( $old->journal as $target ) {
					$writes[ $target ] = null;
				}

				return $writes;
			},
			static fn ( ?LinksDocument $document ): ?LinksDocument => null === $document ? null : $document->unregistered()
		);

		return array(
			'touched'  => $touched,
			'failed'   => $result['failed'],
			'complete' => LinkStore::UPDATED === $result['status'] || LinkStore::UNCHANGED === $result['status'],
		);
	}

	/**
	 * The posts whose incoming list may hold an entry of a source that the source's record of links does not account for: what a scan or a
	 * forget that stopped left to be taken back. Empty when nothing is pending. Read fresh from the store.
	 *
	 * @param int $source Source post id.
	 * @return array<int, int> Post ids, ascending; empty for a document that cannot be read as well (damaged or newer), whose journal nobody can see.
	 */
	public function pending( int $source ): array {
		$read = $this->writer->fresh( $source );

		return null === $read['document'] ? array() : $read['document']->journal;
	}

	/**
	 * Makes the inbound list of a post belong to the generation (an older list is dropped) and says whether anything links to it.
	 *
	 * @param int $post_id    Post id.
	 * @param int $generation Current scan generation.
	 * @return string 'orphan' when nothing links to it, 'linked' otherwise, 'unscanned' when the post has no document, 'superseded' when its list already belongs to a newer generation (it is left as it is), or a LinkStore status (BLOCKED, DAMAGED, FAILED) when it could not be written.
	 */
	public function tally( int $post_id, int $generation ): string {
		$result = 'linked';

		$status = $this->store->update(
			$post_id,
			static function ( ?LinksDocument $document ) use ( $generation, &$result ): ?LinksDocument {
				if ( null === $document ) {
					$result = 'unscanned';

					return null;
				}

				if ( $document->generation > $generation ) {
					$result = LinkGraphWriter::SUPERSEDED;

					return null;
				}

				if ( $document->generation === $generation ) {
					$result = $document->is_orphan( $generation ) ? 'orphan' : 'linked';

					return null;
				}

				$reset  = $document->reset_inbound( $generation );
				$result = $reset->is_orphan( $generation ) ? 'orphan' : 'linked';

				return $reset;
			}
		);

		return LinkStore::BLOCKED === $status || LinkStore::DAMAGED === $status || LinkStore::FAILED === $status ? $status : $result;
	}

	/**
	 * The posts to change for a scan: the new links that are not registered with the same anchor, and the posts the source no longer links to.
	 * A post of the journal is never taken as registered: it is registered again, or taken out.
	 *
	 * @param LinksDocument|null $old        The stored document of the source.
	 * @param array<int, string> $new_anchor The anchor of each internal target of the new links.
	 * @param int                $generation Current scan generation.
	 * @return array<int, string|null> Post id => the anchor to register, or null to take the source out of the list.
	 */
	private static function changes( ?LinksDocument $old, array $new_anchor, int $generation ): array {
		$old_anchor = array();
		$pending    = null === $old ? array() : $old->journal;
		$full       = null === $old || $old->edges_generation !== $generation;

		foreach ( null === $old ? array() : $old->edges as $edge ) {
			if ( Edge::INTERNAL === $edge->kind && $edge->target > 0 ) {
				$old_anchor[ $edge->target ] = $edge->anchor;
			}
		}

		$writes = array();

		foreach ( $new_anchor as $target => $anchor ) {
			if ( ! $full && isset( $old_anchor[ $target ] ) && $old_anchor[ $target ] === $anchor && ! in_array( $target, $pending, true ) ) {
				continue;
			}

			$writes[ $target ] = $anchor;
		}

		foreach ( array_unique( array_merge( array_keys( $old_anchor ), $pending ) ) as $target ) {
			if ( ! isset( $new_anchor[ $target ] ) ) {
				$writes[ $target ] = null;
			}
		}

		return $writes;
	}
}
