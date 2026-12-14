<?php
/**
 * The episodes of the podcast feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Domain\SpecialSitemaps\EpisodeItem;
use MagneroSEO\Domain\SpecialSitemaps\Fields;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\PodcastConfig;
use MagneroSEO\Domain\SpecialSitemaps\PostDocument;
use MagneroSEO\Domain\SpecialSitemaps\Report;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use RuntimeException;
use WP_Post;

/**
 * The source of the podcast feed: the published posts of the one episode post type that HAVE stored episode fields, judged one by one, the 500 newest
 * accepted episodes by the publication date of the episode itself.
 *
 * One scan decides everything, in one fixed order, so that the retention and the duplicate rule cannot disagree: the posts that have episode fields are walked in
 * the order of their IDs (one prepared EXISTS keyset statement for each batch of at most 500, Candidates::with_meta_after(); never a hydrated list that is cut
 * afterwards), their rows are loaded in chunks within a byte budget measured on the database server (RowLoader::each(): the memory of a batch is one chunk,
 * never the sum of them) and their documents are read through the bounded meta scope (Reader). At most EPISODE_SCAN_ROWS posts are looked at. The feed keeps
 * the 500 accepted episodes with the newest publication date of the episode (the date stored in the episode fields, not the date of the post; a tie goes to
 * the larger ID): an accepted episode that is older than the 500 that are kept is dropped as it is found, and "retention_cut" says that this happened. Because
 * every post is looked at before the answer is made, the 500 are the 500 newest of what was looked at. When the scan limit ends the walk before every post
 * was looked at ("scan_capped"), nothing can be said about the posts that were not looked at, so the answer says so and the server fails the request with a
 * fixed reason: a feed is never made from a part of the posts and presented as the newest of all.
 *
 * What an episode has to be: complete (title, address of the media file, its KNOWN positive length in bytes, its media type, the publication date with time and
 * zone, and the GUID that an authorized change made once; a feed never makes one and never writes a zero or an estimated length), published at a moment that is
 * not in the future, and the post itself public, indexable and canonical (PostJudge: drafts, scheduled, private and password protected posts, noindex, a
 * canonical that names another page, a redirected path and a private site are all out). A post with more than one row of the SEO document key or of the
 * special document key is never read as if its first row were a unique valid document (MetaFacts).
 *
 * A GUID or a media address that two episodes share is a duplicate: because the walk is in the order of the IDs, the first post that has it is the one with the
 * smaller ID and keeps it, and every later post that has it is out and counted (duplicate_guid, duplicate_enclosure). The addresses and GUIDs of the accepted
 * episodes are remembered for the whole scan, also those of the episodes that were dropped by the retention, so the rule does not depend on what was kept.
 *
 * "stored" is how many posts of the type have episode fields at all, so the difference to the episodes of the feed is what is not listed, for any reason, and
 * is never presented as the whole catalog. Nothing is cached here.
 *
 * A routed operation works on a guarded copy (with_guard()): the copy holds guarded copies of the four collaborators under the same guard, and proves its own boundaries with it (see feed() and evaluate()). A copy made
 * without a guard, or the original object, runs exactly as before.
 */
final class PodcastSource {

	/**
	 * The fixed text of the refusal of a reentrant call of a guarded source.
	 */
	private const REENTERED = 'The podcast source is already being read.';

	/**
	 * Whether feed() is running under a guard, so that a callback that asks it again is refused.
	 *
	 * @var bool
	 */
	private bool $feeding = false;

	/**
	 * Whether evaluate() is running under a guard, so that a callback that asks it again is refused.
	 *
	 * @var bool
	 */
	private bool $evaluating = false;

	/**
	 * Creates the source. Nothing is read here.
	 *
	 * @param Candidates          $candidates The keyset statements.
	 * @param RowLoader           $loader     The loader of the post rows.
	 * @param Reader              $reader     The bounded meta reader.
	 * @param PostJudge           $judge      The shared judge.
	 * @param string              $doc_key    The meta key of the special document of a post.
	 * @param OperationGuard|null $guard      The proof of a routed operation, null for none.
	 */
	public function __construct(
		private readonly Candidates $candidates,
		private readonly RowLoader $loader,
		private readonly Reader $reader,
		private readonly PostJudge $judge,
		private readonly string $doc_key,
		private readonly ?OperationGuard $guard = null,
	) {
	}

	/**
	 * A copy of this source whose collaborators are their guarded copies under the SAME guard (a guard they had is replaced) and that proves its own boundaries with it. Nothing is asked here, this source is not
	 * changed, and the copy has its own latches.
	 *
	 * @param OperationGuard $guard The proof of the operation.
	 */
	public function with_guard( OperationGuard $guard ): self {
		return new self( $this->candidates->with_guard( $guard ), $this->loader->with_guard( $guard ), $this->reader->with_guard( $guard ), $this->judge->with_guard( $guard ), $this->doc_key, $guard );
	}

	/**
	 * The episodes of the feed.
	 *
	 * Under a guard the operation is proved before the first question, around every call of a collaborator (the post types, the count, each keyset statement, the loading of each batch, the duplicate look-up and the meta
	 * scan of each chunk), at the start of every chunk and every post, and once more before the feed is handed on. A refusal at any of them stops the later statements, chunks and posts and gives the fixed RuntimeException
	 * of the guard and no feed: the episodes found before it, and the retention state, are dropped with the call (the report that was passed in keeps what was appended before the refusal, and a caller that sees the
	 * refusal does not use it). Reentry into this method of the same source is refused with a fixed RuntimeException before anything is asked.
	 *
	 * @param PodcastConfig $config The configuration.
	 * @param Scope         $scope  The facts of the build.
	 * @param Report        $report The report of the build; this call appends to it.
	 * @return array{items: array<int, EpisodeItem>, shown: int, stored: int, scanned: int, retention_cut: bool, scan_capped: bool} The episodes newest first; "retention_cut" is true when accepted episodes older than the 500 kept were dropped; "scan_capped" is true when the scan limit ended the walk before every post was looked at (the episodes are then not the newest of all).
	 * @throws InvalidArgumentException When the post type is not valid (a programming error).
	 * @throws SourceError              When the database fails or an answer is not what was asked for.
	 * @throws RuntimeException         With a fixed text when a guard proof fails or the call is reentrant.
	 */
	public function feed( PodcastConfig $config, Scope $scope, Report $report ): array {
		if ( null === $this->guard ) {
			return $this->fed( $config, $scope, $report );
		}

		if ( $this->feeding ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->feeding = true;

		try {
			$this->guard->check();

			$answer = $this->fed( $config, $scope, $report );

			$this->guard->check();

			return $answer;
		} finally {
			$this->feeding = false;
		}
	}

	/**
	 * The scan of feed(); every call of a collaborator is made through proved().
	 *
	 * @param PodcastConfig $config The configuration.
	 * @param Scope         $scope  The facts of the build.
	 * @param Report        $report The report of the build; this call appends to it.
	 * @return array{items: array<int, EpisodeItem>, shown: int, stored: int, scanned: int, retention_cut: bool, scan_capped: bool}
	 * @throws InvalidArgumentException When the post type is not valid (a programming error).
	 * @throws SourceError              When the database fails or an answer is not what was asked for.
	 * @throws RuntimeException         With the fixed text of the guard when a proof fails.
	 */
	private function fed( PodcastConfig $config, Scope $scope, Report $report ): array {
		$types = $this->proved( fn (): array => $this->judge->usable_types( '' === $config->post_type ? array() : array( $config->post_type ), $report ) );

		if ( array() === $types ) {
			return self::result( array(), 0, 0, false, false );
		}

		$stored  = $this->proved( fn (): int => $this->candidates->count_with_meta( $types, array( $this->doc_key ) ) );
		$state   = array(
			'items' => array(),
			'guids' => array(),
			'urls'  => array(),
			'cut'   => false,
		);
		$after   = 0;
		$scanned = 0;
		$capped  = false;

		while ( true ) {
			$ids = $this->proved( fn (): array => $this->candidates->with_meta_after( $types, array( $this->doc_key ), $after, Limits::BATCH_ROWS ) );

			if ( array() === $ids ) {
				break;
			}

			$this->walk( $ids, $config, $scope, $report, $state );

			$scanned += count( $ids );
			$after    = $ids[ count( $ids ) - 1 ];

			if ( count( $ids ) < Limits::BATCH_ROWS ) {
				break;
			}

			if ( $scanned >= Limits::EPISODE_SCAN_ROWS ) {
				// The limit is reached: it only counts as "capped" when a row is left after the cursor that was not looked at (one row is asked for to know).
				$left   = $this->proved( fn (): array => $this->candidates->with_meta_after( $types, array( $this->doc_key ), $after, 1 ) );
				$capped = array() !== $left;

				break;
			}
		}

		$list = array_values( $state['items'] );

		usort(
			$list,
			static function ( EpisodeItem $a, EpisodeItem $b ): int {
				if ( $a->published !== $b->published ) {
					return $b->published <=> $a->published;
				}

				return $b->id <=> $a->id;
			}
		);

		return self::result( $list, $stored, $scanned, $state['cut'], $capped );
	}

	/**
	 * Judges one post whose stored meta is given. It is what the batch does for each post, and what a preview does for the one post a person asks about
	 * (with the document as it would be after a change).
	 *
	 * @param WP_Post       $post   The stored post.
	 * @param MetaFacts     $facts  What the stored meta of the post says.
	 * @param PodcastConfig $config The configuration.
	 * @param Scope         $scope  The facts of the build.
	 * @param Report        $report The report of the build; this call appends to it.
	 * @return EpisodeItem|null The feed item, or null (the report has the reason).
	 * @throws RuntimeException With a fixed text when a guard proof fails or the call is reentrant (a guarded source only: it is proved before the post is looked at, around the judge and before the answer is handed on).
	 */
	public function evaluate( WP_Post $post, MetaFacts $facts, PodcastConfig $config, Scope $scope, Report $report ): ?EpisodeItem {
		if ( null === $this->guard ) {
			return $this->evaluated( $post, $facts, $config, $scope, $report );
		}

		if ( $this->evaluating ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->evaluating = true;

		try {
			$this->guard->check();

			$item = $this->evaluated( $post, $facts, $config, $scope, $report );

			$this->guard->check();

			return $item;
		} finally {
			$this->evaluating = false;
		}
	}

	/**
	 * The judgement of evaluate(); the question to the shared judge is the one outside call and is made through proved().
	 *
	 * @param WP_Post       $post   The stored post.
	 * @param MetaFacts     $facts  What the stored meta of the post says.
	 * @param PodcastConfig $config The configuration.
	 * @param Scope         $scope  The facts of the build.
	 * @param Report        $report The report of the build; this call appends to it.
	 * @return EpisodeItem|null The feed item, or null (the report has the reason).
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 */
	private function evaluated( WP_Post $post, MetaFacts $facts, PodcastConfig $config, Scope $scope, Report $report ): ?EpisodeItem {
		$post_id = (int) $post->ID;

		if ( PostDocument::BLOCKED === $facts->state || PostDocument::CORRUPT === $facts->state ) {
			$report->add( 'doc_unreadable', $post_id );

			return null;
		}

		$episode = $facts->document->episode();

		if ( null === $episode ) {
			$report->add( 'episode_missing', $post_id );

			return null;
		}

		$missing = $episode->missing();

		if ( array() !== $missing ) {
			if ( in_array( 'guid', $missing, true ) ) {
				$report->add( 'guid_missing', $post_id, 'guid' );
			} else {
				$report->add( 'episode_incomplete', $post_id, $missing[0] );
			}

			return null;
		}

		$published = null === $episode->published ? null : Fields::seconds( $episode->published );

		if ( null === $published ) {
			$report->add( 'date_invalid', $post_id, 'published' );

			return null;
		}

		if ( $published > $scope->now ) {
			$report->add( 'date_future', $post_id, 'published' );

			return null;
		}

		if ( $facts->seo_duplicated ) {
			$report->add( 'seo_doc_duplicate', $post_id );

			return null;
		}

		$entry = $this->proved( fn (): Entry|string => $this->judge->judge( $post, $facts->seo, $scope ) );

		if ( ! $entry instanceof Entry ) {
			$report->add( $entry, $post_id );

			return null;
		}

		$item = EpisodeItem::create( $post_id, $entry->loc, $episode, $published );

		if ( null === $item ) {
			$report->add( 'episode_invalid', $post_id );
		}

		return $item;
	}

	/**
	 * Judges the posts of one batch of IDs in the order of their IDs and admits the accepted episodes to the feed under construction.
	 *
	 * @param array<int, int> $ids    The IDs of the batch, ascending.
	 * @param PodcastConfig   $config The configuration.
	 * @param Scope           $scope  The facts of the build.
	 * @param Report          $report The report of the build.
	 * @param array           $state  The feed under construction (episodes by post ID, the GUIDs and the media addresses that were seen, whether the retention cut something); this call changes it.
	 *
	 * @phpstan-param array{items: array<int, EpisodeItem>, guids: array<string, bool>, urls: array<string, bool>, cut: bool} $state
	 */
	private function walk( array $ids, PodcastConfig $config, Scope $scope, Report $report, array &$state ): void {
		$keys   = array( MetaRepository::KEY, $this->doc_key );
		$loaded = $this->proved(
			function () use ( $ids, $keys, $config, $scope, $report, &$state ): array {
				return $this->loader->each(
					$ids,
					Limits::ROW_BUDGET,
					function ( array $chunk ) use ( $keys, $config, $scope, $report, &$state ): void {
						$this->prove();

						$duplicated = $this->proved( fn (): array => $this->candidates->duplicated( array_keys( $chunk ), $keys ) );

						$this->proved(
							function () use ( $chunk, $keys, $duplicated, $config, $scope, $report, &$state ): void {
								$this->reader->scan(
									array_values( $chunk ),
									$keys,
									Limits::META_BUDGET,
									function ( WP_Post $post, bool $readable ) use ( $duplicated, $config, $scope, $report, &$state ): void {
										$this->prove();

										$post_id = (int) $post->ID;

										if ( ! $readable ) {
											$report->add( 'unreadable', $post_id );

											return;
										}

										$facts = MetaFacts::read( $post, $this->doc_key, null, $duplicated[ $post_id ] ?? array(), $this->guard );
										$item  = $this->evaluate( $post, $facts, $config, $scope, $report );

										if ( null !== $item ) {
											self::admit( $item, $state, $report );
										}
									}
								);
							}
						);
					}
				);
			}
		);

		foreach ( array_diff( $ids, $loaded ) as $id ) {
			$report->add( 'not_found', $id );
		}
	}

	/**
	 * Proves the operation once; nothing when there is no guard.
	 *
	 * @throws RuntimeException With the fixed text of the guard when the proof fails.
	 */
	private function prove(): void {
		if ( null !== $this->guard ) {
			$this->guard->check();
		}
	}

	/**
	 * Makes one call of a collaborator: straight when there is no guard, between the two proofs of the guard when there is one.
	 *
	 * @template T
	 * @param Closure $call The call.
	 * @return T What the call gave.
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 *
	 * @phpstan-param Closure(): T $call
	 * @phpstan-impure
	 */
	private function proved( Closure $call ): mixed {
		return null === $this->guard ? $call() : $this->guard->run( $call );
	}

	/**
	 * Admits an accepted episode to the feed under construction, or refuses it as a duplicate. The walk is in the order of the IDs, so a GUID or a media
	 * address that was seen before belongs to a post with a smaller ID: this episode is out. The 500 episodes with the newest publication date are kept: when
	 * the feed is over 500 the oldest one leaves (its GUID and address stay remembered).
	 *
	 * @param EpisodeItem $item   The episode.
	 * @param array       $state  The feed under construction; this call changes it.
	 * @param Report      $report The report of the build.
	 *
	 * @phpstan-param array{items: array<int, EpisodeItem>, guids: array<string, bool>, urls: array<string, bool>, cut: bool} $state
	 */
	private static function admit( EpisodeItem $item, array &$state, Report $report ): void {
		if ( isset( $state['guids'][ $item->guid ] ) ) {
			$report->add( 'duplicate_guid', $item->id );

			return;
		}

		if ( isset( $state['urls'][ $item->audio_url ] ) ) {
			$report->add( 'duplicate_enclosure', $item->id );

			return;
		}

		$state['guids'][ $item->guid ]     = true;
		$state['urls'][ $item->audio_url ] = true;
		$state['items'][ $item->id ]       = $item;

		if ( count( $state['items'] ) <= Limits::EPISODES ) {
			return;
		}

		$oldest = null;

		foreach ( $state['items'] as $kept ) {
			if ( null === $oldest || $kept->published < $oldest->published || ( $kept->published === $oldest->published && $kept->id < $oldest->id ) ) {
				$oldest = $kept;
			}
		}

		if ( null !== $oldest ) {
			unset( $state['items'][ $oldest->id ] );

			$state['cut'] = true;
		}
	}

	/**
	 * The answer of feed().
	 *
	 * @param array<int, EpisodeItem> $items   The episodes of the feed, newest first.
	 * @param int                     $stored  How many posts of the type have episode fields.
	 * @param int                     $scanned How many posts were looked at.
	 * @param bool                    $cut     Whether accepted episodes older than the ones kept were dropped.
	 * @param bool                    $capped  Whether the scan limit ended the walk before every post was looked at.
	 * @return array{items: array<int, EpisodeItem>, shown: int, stored: int, scanned: int, retention_cut: bool, scan_capped: bool}
	 */
	private static function result( array $items, int $stored, int $scanned, bool $cut, bool $capped ): array {
		return array(
			'items'         => $items,
			'shown'         => count( $items ),
			'stored'        => $stored,
			'scanned'       => $scanned,
			'retention_cut' => $cut,
			'scan_capped'   => $capped,
		);
	}
}
