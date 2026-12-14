<?php
/**
 * The news articles of the rolling window.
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
use MagneroSEO\Domain\SpecialSitemaps\NewsConfig;
use MagneroSEO\Domain\SpecialSitemaps\NewsItem;
use MagneroSEO\Domain\SpecialSitemaps\NewsWindow;
use MagneroSEO\Domain\SpecialSitemaps\PostDocument;
use MagneroSEO\Domain\SpecialSitemaps\Report;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use RuntimeException;
use WP_Post;

/**
 * The source of the news sitemap: the posts of the chosen post types whose FIRST publication (the GMT publication date WordPress stores, never the date
 * of the last modification) lies in the rolling window of two days before the injected clock and not after it, newest first, judged one by one.
 *
 * How a request is read, all of it bounded: the posts come in batches of at most 500 from one prepared keyset statement over the window (Candidates::recent(),
 * keyset on the date and the ID, no offset, a LIMIT), their rows are loaded within a byte budget measured on the database server (RowLoader), and the stored SEO
 * document and the special document of each post are read through the bounded meta scope (Reader), so WordPress never loads every meta key of every post.
 * At most NEWS_SCAN_ROWS rows of the window are looked at for one request: a request that would need more says so (scan_capped), and the server then fails
 * the request with a fixed reason instead of answering with the part that was looked at, so a file or an index never only looks complete. The loading of
 * the rows is chunked within a byte budget (RowLoader::each(): the memory of a batch is one chunk, never the sum of them), and a post with more than one
 * row of the SEO document key, or of the special document key, is never read as if its first row were a unique valid document (MetaFacts).
 *
 * What a post has to be, in this order, the first failure being its reason: not excluded from the sitemaps by hand; the special document readable; not
 * marked "exclude" and, while the configuration says "marked", marked "include"; a real first publication date inside the window (the zero date or any date
 * that is not a real one is no date, and nothing is made up: the time of the request, the modification date or the date of the sitemap are never used); a
 * real article title (the stored title as plain text, never the SEO title or the title of the site), at most 400 characters; and the shared indexing policy
 * (PostJudge): public, indexable, its own canonical address on this site, no redirect rule of the product on its path, the shop's pages out. Everything
 * that is refused is counted in the report with its fixed word.
 *
 * The file of a page is the slice of that ordered list of accepted articles: collect() skips the accepted articles before the page and takes at most
 * 1,000, and says how many accepted articles it saw, so the 1,001st goes to the next file and an index can count the files. Nothing is cached here: a
 * copy of a file stops being correct at the age-out of its oldest article (NewsWindow::expires_at()) and at any change of a post, and whoever keeps one
 * has to end it there.
 *
 * A routed operation works on a guarded copy (with_guard()): the copy holds guarded copies of the four collaborators under the same guard, and proves its own boundaries with it (see collect() and evaluate()). A copy
 * made without a guard, or the original object, runs the walk exactly as before.
 */
final class NewsSource {

	/**
	 * The longest stored title that is turned into plain text, in raw bytes.
	 */
	private const TITLE_BYTES = 8192;

	/**
	 * The fixed text of the refusal of a reentrant call of a guarded source.
	 */
	private const REENTERED = 'The news source is already being read.';

	/**
	 * Whether collect() is running under a guard, so that a callback that asks it again is refused.
	 *
	 * @var bool
	 */
	private bool $collecting = false;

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
	 * Walks the window newest first, accepts the articles one by one and returns the slice of them that a file needs.
	 *
	 * Under a guard the operation is proved before the walk, around every call of a collaborator (the post types, each keyset statement, the loading of each batch, the duplicate look-up and the meta scan of each chunk), at the start of
	 * every chunk and every post, and once more before the result is handed on. A post that is judged after a refusal is never read, and a refused operation gives the fixed RuntimeException of the guard and no result: the articles found
	 * before it are dropped with the call (the report that was passed in keeps what was appended before the refusal, and a caller that sees the refusal does not use it). Reentry into this method of the same source is refused
	 * with a fixed RuntimeException before anything is asked.
	 *
	 * @param NewsConfig $config  The configuration.
	 * @param Scope      $scope   The facts of the build.
	 * @param int        $skip    How many accepted articles come before the slice.
	 * @param int        $take    How many accepted articles the slice holds at most (0 to only count).
	 * @param int        $stop_at The walk ends once it has seen this many accepted articles (the one that proves there are more than the slice holds, for a file; a bound, for a count).
	 * @param Report     $report  The report of the build; this call appends to it.
	 * @return array{items: array<int, NewsItem>, seen: int, scanned: int, exhausted: bool, scan_capped: bool}
	 * @throws InvalidArgumentException When a post type or a limit is not valid (a programming error).
	 * @throws SourceError              When the database fails or an answer is not what was asked for.
	 * @throws RuntimeException         With a fixed text when a guard proof fails or the call is reentrant.
	 */
	public function collect( NewsConfig $config, Scope $scope, int $skip, int $take, int $stop_at, Report $report ): array {
		if ( null === $this->guard ) {
			return $this->walked( $config, $scope, $skip, $take, $stop_at, $report );
		}

		if ( $this->collecting ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->collecting = true;

		try {
			$this->guard->check();

			$result = $this->walked( $config, $scope, $skip, $take, $stop_at, $report );

			$this->guard->check();

			return $result;
		} finally {
			$this->collecting = false;
		}
	}

	/**
	 * The walk of collect(), every call of a collaborator made through proved().
	 *
	 * @param NewsConfig $config  The configuration.
	 * @param Scope      $scope   The facts of the build.
	 * @param int        $skip    How many accepted articles come before the slice.
	 * @param int        $take    How many accepted articles the slice holds at most.
	 * @param int        $stop_at The walk ends once it has seen this many accepted articles.
	 * @param Report     $report  The report of the build; this call appends to it.
	 * @return array{items: array<int, NewsItem>, seen: int, scanned: int, exhausted: bool, scan_capped: bool}
	 * @throws InvalidArgumentException When a post type or a limit is not valid (a programming error).
	 * @throws SourceError              When the database fails or an answer is not what was asked for.
	 * @throws RuntimeException         With the fixed text of the guard when a proof fails.
	 */
	private function walked( NewsConfig $config, Scope $scope, int $skip, int $take, int $stop_at, Report $report ): array {
		$types     = $this->proved( fn (): array => $this->judge->usable_types( $config->post_types, $report ) );
		$items     = array();
		$seen      = 0;
		$scanned   = 0;
		$cursor    = null;
		$exhausted = false;
		$capped    = false;

		if ( array() === $types ) {
			$exhausted = true;
		}

		while ( ! $exhausted ) {
			$rows = $this->proved( fn (): array => $this->candidates->recent( $types, NewsWindow::floor( $scope->now ), $scope->now, $cursor, Limits::BATCH_ROWS ) );

			if ( array() === $rows ) {
				$exhausted = true;

				break;
			}

			$judged   = $this->judged( $rows, $config, $scope, $report );
			$scanned += count( $rows );
			$enough   = false;

			foreach ( $rows as $row ) {
				$item = $judged[ $row['id'] ] ?? null;

				if ( null === $item ) {
					continue;
				}

				++$seen;

				if ( $seen > $skip && count( $items ) < $take ) {
					$items[] = $item;
				}

				if ( $seen >= $stop_at ) {
					$enough = true;

					break;
				}
			}

			if ( $enough ) {
				break;
			}

			$last   = $rows[ count( $rows ) - 1 ];
			$cursor = array(
				'raw' => $last['raw'],
				'id'  => $last['id'],
			);

			if ( count( $rows ) < Limits::BATCH_ROWS ) {
				$exhausted = true;
			} elseif ( $scanned >= Limits::NEWS_SCAN_ROWS ) {
				// The limit is reached: it only counts as "capped" when a row of the window is left that was not looked at (one row is asked for to know).
				$left      = $this->proved( fn (): array => $this->candidates->recent( $types, NewsWindow::floor( $scope->now ), $scope->now, $cursor, 1 ) );
				$capped    = array() !== $left;
				$exhausted = ! $capped;

				break;
			}
		}

		return array(
			'items'       => $items,
			'seen'        => $seen,
			'scanned'     => $scanned,
			'exhausted'   => $exhausted,
			'scan_capped' => $capped,
		);
	}

	/**
	 * Judges one post whose stored meta is given. It is what the batch does for each post, and what a preview does for the one post a person asks about
	 * (with the document as it would be after a change).
	 *
	 * @param WP_Post    $post   The stored post.
	 * @param MetaFacts  $facts  What the stored meta of the post says.
	 * @param NewsConfig $config The configuration.
	 * @param Scope      $scope  The facts of the build.
	 * @param Report     $report The report of the build; this call appends to it.
	 * @return NewsItem|null The article, or null (the report has the reason).
	 * @throws RuntimeException With a fixed text when a guard proof fails or the call is reentrant (a guarded source only: it is proved before the post is looked at, around the judge and before the answer is handed on).
	 */
	public function evaluate( WP_Post $post, MetaFacts $facts, NewsConfig $config, Scope $scope, Report $report ): ?NewsItem {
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
	 * The article title of a post as plain text: the stored title with its markup and entities made plain; empty for a title that is not valid UTF-8 or
	 * has more than 8,192 raw bytes (checked before any markup is looked at).
	 *
	 * @param WP_Post $post The stored post.
	 */
	public static function title_of( WP_Post $post ): string {
		$raw = (string) $post->post_title;

		if ( strlen( $raw ) > self::TITLE_BYTES || ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			return '';
		}

		return Text::from_html( $raw );
	}

	/**
	 * The judgement of evaluate(); the question to the shared judge is the one outside call and is made through proved().
	 *
	 * @param WP_Post    $post   The stored post.
	 * @param MetaFacts  $facts  What the stored meta of the post says.
	 * @param NewsConfig $config The configuration.
	 * @param Scope      $scope  The facts of the build.
	 * @param Report     $report The report of the build; this call appends to it.
	 * @return NewsItem|null The article, or null (the report has the reason).
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 */
	private function evaluated( WP_Post $post, MetaFacts $facts, NewsConfig $config, Scope $scope, Report $report ): ?NewsItem {
		$post_id = (int) $post->ID;

		if ( PostDocument::BLOCKED === $facts->state || PostDocument::CORRUPT === $facts->state ) {
			$report->add( 'doc_unreadable', $post_id );

			return null;
		}

		$choice = $facts->document->news();

		if ( PostDocument::NEWS_EXCLUDE === $choice ) {
			$report->add( 'news_excluded', $post_id );

			return null;
		}

		if ( NewsConfig::INCLUSION_MARKED === $config->inclusion && PostDocument::NEWS_INCLUDE !== $choice ) {
			$report->add( 'news_not_included', $post_id );

			return null;
		}

		if ( $facts->seo_duplicated ) {
			$report->add( 'seo_doc_duplicate', $post_id );

			return null;
		}

		$published = NewsWindow::parse_gmt( (string) $post->post_date_gmt );

		if ( null === $published ) {
			$report->add( 'date_invalid', $post_id, 'publication_date' );

			return null;
		}

		if ( ! NewsWindow::contains( $published, $scope->now ) ) {
			$report->add( 'date_out_of_window', $post_id, 'publication_date' );

			return null;
		}

		$title = self::title_of( $post );

		if ( '' === $title ) {
			$report->add( 'title_invalid', $post_id, 'title' );

			return null;
		}

		$entry = $this->proved( fn (): Entry|string => $this->judge->judge( $post, $facts->seo, $scope ) );

		if ( ! $entry instanceof Entry ) {
			$report->add( $entry, $post_id );

			return null;
		}

		$item = NewsItem::create( $post_id, $entry->loc, $title, $published );

		if ( null === $item ) {
			$report->add( 'title_invalid', $post_id, 'title' );
		}

		return $item;
	}

	/**
	 * Judges the posts of one batch of rows, chunk by chunk: the rows of a chunk are loaded within the byte budget, their duplicate meta rows are looked for
	 * with one statement, their meta is read through the bounded scope, and the chunk is let go before the next one is read.
	 *
	 * Under a guard the loading, the duplicate look-up and the scan are each proved, and so is the start of every chunk and of every post; a refusal in a chunk or at a post stops the later chunks and posts (the
	 * exception passes through the loader and the scan, whose own cleanup still runs) and no result of the batch is handed on.
	 *
	 * @param array<int, array{id: int, raw: string}> $rows   The rows of the batch.
	 * @param NewsConfig                              $config The configuration.
	 * @param Scope                                   $scope  The facts of the build.
	 * @param Report                                  $report The report of the build.
	 * @return array<int, NewsItem|null> The article of each post that was judged, by ID (null for a post that was refused).
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 */
	private function judged( array $rows, NewsConfig $config, Scope $scope, Report $report ): array {
		$ids = array();

		foreach ( $rows as $row ) {
			$ids[] = $row['id'];
		}

		sort( $ids );

		$keys    = array( MetaRepository::KEY, $this->doc_key );
		$results = array();
		$loaded  = $this->proved(
			function () use ( $ids, $keys, &$results, $config, $scope, $report ): array {
				return $this->loader->each(
					$ids,
					Limits::ROW_BUDGET,
					function ( array $chunk ) use ( $keys, &$results, $config, $scope, $report ): void {
						$this->prove();

						$duplicated = $this->proved( fn (): array => $this->candidates->duplicated( array_keys( $chunk ), $keys ) );

						$this->proved(
							function () use ( $chunk, $keys, &$results, $duplicated, $config, $scope, $report ): void {
								$this->reader->scan(
									array_values( $chunk ),
									$keys,
									Limits::META_BUDGET,
									function ( WP_Post $post, bool $readable ) use ( &$results, $duplicated, $config, $scope, $report ): void {
										$this->prove();

										$post_id = (int) $post->ID;

										if ( ! $readable ) {
											$report->add( 'unreadable', $post_id );

											return;
										}

										$facts               = MetaFacts::read( $post, $this->doc_key, null, $duplicated[ $post_id ] ?? array(), $this->guard );
										$results[ $post_id ] = $this->evaluate( $post, $facts, $config, $scope, $report );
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

		return $results;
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
}
