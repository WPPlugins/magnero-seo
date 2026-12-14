<?php
/**
 * The pages with videos of the video sitemap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\PostDocument;
use MagneroSEO\Domain\SpecialSitemaps\PublicUrl;
use MagneroSEO\Domain\SpecialSitemaps\Report;
use MagneroSEO\Domain\SpecialSitemaps\Video;
use MagneroSEO\Domain\SpecialSitemaps\VideoConfig;
use MagneroSEO\Domain\SpecialSitemaps\VideoPage;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use RuntimeException;
use WP_Post;

/**
 * The source of the video sitemap: the published posts of the chosen post types that HAVE stored video metadata, in the order of their IDs, in windows of at
 * most 500 such posts, one window for each file.
 *
 * The candidates are the posts that have a row of the special document key (and, when the configuration says so, of the key of the schema document): one
 * prepared EXISTS keyset statement per window (Candidates::with_meta_after()), never the posts of the whole site, never get_posts( -1 ) and never a
 * hydrated list that is cut afterwards. The window of file N is found by N - 1 such statements that return IDs only (so a request for a late file costs a
 * few small statements, not a scan of the posts), then its rows are loaded in chunks within a byte budget measured on the database server (RowLoader::each(),
 * the memory of a window is one chunk, never the sum of them) and the stored documents are read through the bounded meta scope (Reader). A post with more
 * than one row of the SEO document key or of the special document key is never read as if its first row were a unique valid document (MetaFacts); more
 * than one row of the schema document key leaves the schema videos of that post out.
 *
 * The videos of a page are what an editor wrote: the authored videos of the special document and, when the configuration allows it, the VideoObject entries
 * of the stored schema document (SchemaVideos, read only; "from the schema document", never "emitted"). A video is written only when it is complete (title,
 * description, thumbnail, and the address of its file and/or player), not expired and its file or player is not the page itself. Nothing is invented: no
 * thumbnail, no player address, no endpoint is derived, nothing is fetched and no embed or shortcode is run to find metadata.
 *
 * The videos of one page are put together by one fixed policy and nothing is dropped without being counted: the authored videos in their stored order, then
 * the schema videos in their stored order; a video whose file and player addresses are the same as those of an earlier one is a duplicate and is left out
 * (video_duplicate); a page keeps at most 16 videos in that order and each one beyond is counted (video_over_limit). A page is judged by the shared indexing
 * policy (PostJudge) like every other output. A window may hold no accepted page (every post of it was refused): its file is then a valid file without any
 * url, and the report says why for each post. A count of the files that is over the most files a family may have is reported as truncated, and the server
 * fails the index with a fixed reason instead of listing only some of the files.
 *
 * A routed operation works on a guarded copy (with_guard()): the copy holds guarded copies of the four collaborators under the same guard, and proves its own boundaries with it (see files(), page() and evaluate()). A
 * copy made without a guard, or the original object, runs exactly as before.
 */
final class VideoSource {

	/**
	 * The fixed text of the refusal of a reentrant call of a guarded source.
	 */
	private const REENTERED = 'The video source is already being read.';

	/**
	 * Whether files() is running under a guard, so that a callback that asks it again is refused.
	 *
	 * @var bool
	 */
	private bool $counting = false;

	/**
	 * Whether page() is running under a guard, so that a callback that asks it again is refused.
	 *
	 * @var bool
	 */
	private bool $paging = false;

	/**
	 * Whether evaluate() is running under a guard, so that a callback that asks it again is refused.
	 *
	 * @var bool
	 */
	private bool $evaluating = false;

	/**
	 * Whether schema_key() is running under a guard, so that a callback that asks it again is refused.
	 *
	 * @var bool
	 */
	private bool $keying = false;

	/**
	 * Creates the source. Nothing is read here.
	 *
	 * @param Candidates          $candidates The keyset statements.
	 * @param RowLoader           $loader     The loader of the post rows.
	 * @param Reader              $reader     The bounded meta reader.
	 * @param PostJudge           $judge      The shared judge.
	 * @param string              $doc_key    The meta key of the special document of a post.
	 * @param SchemaVideos|null   $schema     The read-only adapter of the schema document, null when there is none.
	 * @param OperationGuard|null $guard      The proof of a routed operation, null for none.
	 */
	public function __construct(
		private readonly Candidates $candidates,
		private readonly RowLoader $loader,
		private readonly Reader $reader,
		private readonly PostJudge $judge,
		private readonly string $doc_key,
		private readonly ?SchemaVideos $schema = null,
		private readonly ?OperationGuard $guard = null,
	) {
	}

	/**
	 * A copy of this source whose collaborators are their guarded copies under the SAME guard (a guard they had is replaced) and that proves its own boundaries with it; the schema adapter is the same object. Nothing is
	 * asked here, this source is not changed, and the copy has its own latches.
	 *
	 * @param OperationGuard $guard The proof of the operation.
	 */
	public function with_guard( OperationGuard $guard ): self {
		return new self( $this->candidates->with_guard( $guard ), $this->loader->with_guard( $guard ), $this->reader->with_guard( $guard ), $this->judge->with_guard( $guard ), $this->doc_key, $this->schema, $guard );
	}

	/**
	 * The meta key of the schema document this source reads for the videos of a post, null when it has no adapter (the schema videos are not available).
	 *
	 * Under a guard the latch is set first, the operation is proved at the entry and before the answer is handed on (also when there is no adapter and the answer is null), and the question to the adapter, when there is one,
	 * is one proved call; a refused operation gives the fixed RuntimeException of the guard and no key, and reentry from a callback is refused with a fixed RuntimeException before anything is asked.
	 *
	 * @throws RuntimeException With a fixed text when a guard proof fails or the call is reentrant.
	 */
	public function schema_key(): ?string {
		$schema = $this->schema;

		if ( null === $this->guard ) {
			return null === $schema ? null : $schema->key();
		}

		if ( $this->keying ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->keying = true;

		try {
			$this->guard->check();

			$key = null === $schema ? null : $this->guard->run( static fn (): string => $schema->key() );

			$this->guard->check();

			return $key;
		} finally {
			$this->keying = false;
		}
	}

	/**
	 * How many posts have stored video metadata and how many files they make (at most 100): the answer for the index of the video files.
	 *
	 * Under a guard the operation is proved before the first question, around the post types, the schema key and the count, and once more before the answer is handed on; a refused operation gives the fixed
	 * RuntimeException of the guard and no answer, and reentry from a callback is refused with a fixed RuntimeException before anything is asked.
	 *
	 * @param VideoConfig $config The configuration.
	 * @param Report      $report The report of the build; this call appends to it.
	 * @return array{candidates: int, files: int, truncated: bool} "truncated" is true when the posts would need more files than a family may have; "files" is then the most it may have.
	 * @throws InvalidArgumentException When a post type is not valid (a programming error).
	 * @throws SourceError              When the database fails or an answer is not what was asked for.
	 * @throws RuntimeException         With a fixed text when a guard proof fails or the call is reentrant.
	 */
	public function files( VideoConfig $config, Report $report ): array {
		if ( null === $this->guard ) {
			return $this->counted( $config, $report );
		}

		if ( $this->counting ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->counting = true;

		try {
			$this->guard->check();

			$answer = $this->counted( $config, $report );

			$this->guard->check();

			return $answer;
		} finally {
			$this->counting = false;
		}
	}

	/**
	 * The accepted pages of one window.
	 *
	 * Under a guard the operation is proved before the first question, around every call of a collaborator (the post types, the schema key, each keyset statement that finds the window, the loading of the rows, the
	 * duplicate look-up and the meta scan of each chunk), at the start of every chunk and every post, and once more before the window is handed on. A refusal at any of them stops the later statements, chunks and posts
	 * and gives the fixed RuntimeException of the guard and no window: the pages found before it are dropped with the call (the report that was passed in keeps what was appended before the refusal, and a caller that sees the
	 * refusal does not use it). Reentry from a callback is refused with a fixed RuntimeException before anything is asked.
	 *
	 * @param VideoConfig $config The configuration.
	 * @param Scope       $scope  The facts of the build.
	 * @param int         $page   The file, from 1.
	 * @param Report      $report The report of the build; this call appends to it.
	 * @return array{entries: array<int, VideoPage>, exists: bool, candidates: int} The accepted pages in the order of their IDs, whether the window exists (it has at least one candidate), and how many candidates it holds.
	 * @throws InvalidArgumentException When a post type or the page is not valid (a programming error).
	 * @throws SourceError              When the database fails or an answer is not what was asked for.
	 * @throws RuntimeException         With a fixed text when a guard proof fails or the call is reentrant.
	 */
	public function page( VideoConfig $config, Scope $scope, int $page, Report $report ): array {
		if ( null === $this->guard ) {
			return $this->windowed( $config, $scope, $page, $report );
		}

		if ( $this->paging ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->paging = true;

		try {
			$this->guard->check();

			$answer = $this->windowed( $config, $scope, $page, $report );

			$this->guard->check();

			return $answer;
		} finally {
			$this->paging = false;
		}
	}

	/**
	 * The count of files(); every call of a collaborator is made through proved().
	 *
	 * @param VideoConfig $config The configuration.
	 * @param Report      $report The report of the build; this call appends to it.
	 * @return array{candidates: int, files: int, truncated: bool}
	 * @throws InvalidArgumentException When a post type is not valid (a programming error).
	 * @throws SourceError              When the database fails or an answer is not what was asked for.
	 * @throws RuntimeException         With the fixed text of the guard when a proof fails.
	 */
	private function counted( VideoConfig $config, Report $report ): array {
		$types = $this->proved( fn (): array => $this->judge->usable_types( $config->post_types, $report ) );

		if ( array() === $types ) {
			return array(
				'candidates' => 0,
				'files'      => 0,
				'truncated'  => false,
			);
		}

		$keys  = $this->keys( $config );
		$count = $this->proved( fn (): int => $this->candidates->count_with_meta( $types, $keys ) );
		$files = (int) ceil( $count / Limits::VIDEO_POSTS_PER_FILE );

		return array(
			'candidates' => $count,
			'files'      => min( $files, Limits::VIDEO_MAX_FILES ),
			'truncated'  => $files > Limits::VIDEO_MAX_FILES,
		);
	}

	/**
	 * The window of page(); every call of a collaborator is made through proved().
	 *
	 * @param VideoConfig $config The configuration.
	 * @param Scope       $scope  The facts of the build.
	 * @param int         $page   The file, from 1.
	 * @param Report      $report The report of the build; this call appends to it.
	 * @return array{entries: array<int, VideoPage>, exists: bool, candidates: int}
	 * @throws InvalidArgumentException When a post type or the page is not valid (a programming error).
	 * @throws SourceError              When the database fails or an answer is not what was asked for.
	 * @throws RuntimeException         With the fixed text of the guard when a proof fails.
	 */
	private function windowed( VideoConfig $config, Scope $scope, int $page, Report $report ): array {
		$none  = array(
			'entries'    => array(),
			'exists'     => false,
			'candidates' => 0,
		);
		$types = $this->proved( fn (): array => $this->judge->usable_types( $config->post_types, $report ) );

		if ( array() === $types || $page < 1 || $page > Limits::VIDEO_MAX_FILES ) {
			return $none;
		}

		$keys   = $this->keys( $config );
		$cursor = 0;

		for ( $step = 1; $step < $page; ++$step ) {
			$ids = $this->proved( fn (): array => $this->candidates->with_meta_after( $types, $keys, $cursor, Limits::VIDEO_POSTS_PER_FILE ) );

			if ( count( $ids ) < Limits::VIDEO_POSTS_PER_FILE ) {
				return $none;
			}

			$cursor = $ids[ count( $ids ) - 1 ];
		}

		$ids = $this->proved( fn (): array => $this->candidates->with_meta_after( $types, $keys, $cursor, Limits::VIDEO_POSTS_PER_FILE ) );

		if ( array() === $ids ) {
			return $none;
		}

		$entries = array();
		$read    = $keys;
		$schema  = $config->from_schema ? $this->schema_key() : null;

		array_unshift( $read, MetaRepository::KEY );

		$loaded = $this->proved(
			function () use ( $ids, $read, $schema, &$entries, $config, $scope, $report ): array {
				return $this->loader->each(
					$ids,
					Limits::ROW_BUDGET,
					function ( array $chunk ) use ( $read, $schema, &$entries, $config, $scope, $report ): void {
						$this->prove();

						$duplicated = $this->proved( fn (): array => $this->candidates->duplicated( array_keys( $chunk ), $read ) );

						$this->proved(
							function () use ( $chunk, $read, $schema, &$entries, $duplicated, $config, $scope, $report ): void {
								$this->reader->scan(
									array_values( $chunk ),
									$read,
									Limits::META_BUDGET,
									function ( WP_Post $post, bool $readable ) use ( &$entries, $duplicated, $schema, $config, $scope, $report ): void {
										$this->prove();

										$post_id = (int) $post->ID;

										if ( ! $readable ) {
											$report->add( 'unreadable', $post_id );

											return;
										}

										$facts = MetaFacts::read( $post, $this->doc_key, $schema, $duplicated[ $post_id ] ?? array(), $this->guard );
										$entry = $this->evaluate( $post, $facts, $config, $scope, $report );

										if ( null !== $entry ) {
											$entries[ $post_id ] = $entry;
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

		ksort( $entries );

		return array(
			'entries'    => array_values( $entries ),
			'exists'     => true,
			'candidates' => count( $ids ),
		);
	}

	/**
	 * Judges one post whose stored meta is given. It is what a window does for each post, and what a preview does for the one post a person asks about
	 * (with the document as it would be after a change).
	 *
	 * Under a guard the operation is proved before the post is looked at, around the schema adapter and the shared judge (each one proved call) and before the answer is handed on; a refusal gives the fixed
	 * RuntimeException of the guard and no answer, and reentry from a callback is refused with a fixed RuntimeException.
	 *
	 * @param WP_Post     $post   The stored post.
	 * @param MetaFacts   $facts  What the stored meta of the post says.
	 * @param VideoConfig $config The configuration.
	 * @param Scope       $scope  The facts of the build.
	 * @param Report      $report The report of the build; this call appends to it.
	 * @return VideoPage|null The page with its videos, or null (the report has the reason).
	 * @throws RuntimeException With a fixed text when a guard proof fails or the call is reentrant.
	 */
	public function evaluate( WP_Post $post, MetaFacts $facts, VideoConfig $config, Scope $scope, Report $report ): ?VideoPage {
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

			$page = $this->evaluated( $post, $facts, $config, $scope, $report );

			$this->guard->check();

			return $page;
		} finally {
			$this->evaluating = false;
		}
	}

	/**
	 * The judgement of evaluate(); the schema adapter and the shared judge are the outside calls and are made through proved().
	 *
	 * @param WP_Post     $post   The stored post.
	 * @param MetaFacts   $facts  What the stored meta of the post says.
	 * @param VideoConfig $config The configuration.
	 * @param Scope       $scope  The facts of the build.
	 * @param Report      $report The report of the build; this call appends to it.
	 * @return VideoPage|null The page with its videos, or null (the report has the reason).
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 */
	private function evaluated( WP_Post $post, MetaFacts $facts, VideoConfig $config, Scope $scope, Report $report ): ?VideoPage {
		$post_id    = (int) $post->ID;
		$unreadable = PostDocument::BLOCKED === $facts->state || PostDocument::CORRUPT === $facts->state;
		$videos     = array();
		$identities = array();

		if ( $facts->seo_duplicated ) {
			$report->add( 'seo_doc_duplicate', $post_id );

			return null;
		}

		if ( $unreadable ) {
			$report->add( 'doc_unreadable', $post_id );
		} else {
			foreach ( $facts->document->videos() as $video ) {
				$this->take( $video, $post_id, $scope, $report, $videos, $identities );
			}
		}

		if ( $config->from_schema && null !== $this->schema ) {
			if ( $facts->schema_duplicated ) {
				$report->add( 'schema_doc_duplicate', $post_id );
			} else {
				$adapter = $this->schema;
				$read    = $this->proved( static fn (): array => $adapter->from_raw( $facts->schema_raw ) );

				foreach ( $read['videos'] as $video ) {
					$this->take( $video, $post_id, $scope, $report, $videos, $identities );
				}

				for ( $skipped = 0; $skipped < $read['skipped']; ++$skipped ) {
					$report->add( 'schema_video_invalid', $post_id );
				}

				for ( $dropped = 0; $dropped < $read['dropped']; ++$dropped ) {
					$report->add( 'schema_duration_dropped', $post_id, 'duration' );
				}
			}
		}

		if ( array() === $videos ) {
			if ( ! $unreadable ) {
				$report->add( 'video_none', $post_id );
			}

			return null;
		}

		$entry = $this->proved( fn (): Entry|string => $this->judge->judge( $post, $facts->seo, $scope ) );

		if ( ! $entry instanceof Entry ) {
			$report->add( $entry, $post_id );

			return null;
		}

		$kept = array();

		foreach ( $videos as $video ) {
			if ( ( null !== $video->content_url && PublicUrl::same_page( $video->content_url, $entry->loc ) ) || ( null !== $video->player_url && PublicUrl::same_page( $video->player_url, $entry->loc ) ) ) {
				$report->add( 'video_url_same_as_page', $post_id, 'content_url' );

				continue;
			}

			$kept[] = $video;
		}

		$total = count( $kept );

		for ( $over = Limits::VIDEOS_PER_POST; $over < $total; ++$over ) {
			$report->add( 'video_over_limit', $post_id );
		}

		$page = VideoPage::create( $post_id, $entry->loc, array_slice( $kept, 0, Limits::VIDEOS_PER_POST ) );

		if ( null === $page ) {
			$report->add( 'video_none', $post_id );
		}

		return $page;
	}

	/**
	 * The meta keys the candidates are made of and the documents are read from: the special document and, when the configuration asks for it, the schema document.
	 *
	 * @param VideoConfig $config The configuration.
	 * @return array<int, string>
	 * @throws RuntimeException With the fixed text of the guard when a proof fails (the schema key is asked only when the configuration reads the schema document).
	 */
	private function keys( VideoConfig $config ): array {
		$keys = array( $this->doc_key );

		if ( $config->from_schema ) {
			$schema_key = $this->schema_key();

			if ( null !== $schema_key ) {
				$keys[] = $schema_key;
			}
		}

		return $keys;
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
	 * Keeps a video that is complete, not expired and not a duplicate of an earlier one, and counts the ones that are not.
	 *
	 * @param Video               $video      The video.
	 * @param int                 $post_id    The post.
	 * @param Scope               $scope      The facts of the build.
	 * @param Report              $report     The report of the build.
	 * @param array<int, Video>   $videos     The videos kept so far; this call appends to it.
	 * @param array<string, bool> $identities The identities (file and player addresses) of the videos kept so far; this call appends to it.
	 */
	private function take( Video $video, int $post_id, Scope $scope, Report $report, array &$videos, array &$identities ): void {
		$missing = $video->missing();

		if ( array() !== $missing ) {
			$report->add( 'video_incomplete', $post_id, $missing[0] );

			return;
		}

		if ( $video->is_expired( $scope->now ) ) {
			$report->add( 'video_expired', $post_id, 'expires' );

			return;
		}

		$identity = ( $video->content_url ?? '' ) . "\n" . ( $video->player_url ?? '' );

		if ( isset( $identities[ $identity ] ) ) {
			$report->add( 'video_duplicate', $post_id );

			return;
		}

		$identities[ $identity ] = true;
		$videos[]                = $video;
	}
}
