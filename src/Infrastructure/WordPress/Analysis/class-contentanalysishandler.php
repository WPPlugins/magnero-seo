<?php
/**
 * The queue handler of the content analysis.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Infrastructure\Queue\Batch;
use MagneroSEO\Infrastructure\Queue\Budget;
use MagneroSEO\Infrastructure\Queue\Handler;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\PolicyService;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaRows;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaScope;
use Throwable;
use WP_Post;

/**
 * Analyses every public post of the supported types, a bounded batch at a time (ANA-07): at most 25 posts, a few seconds and a byte budget, then the checkpoint
 * (the last post id) is saved and the job continues on the next tick; a crash leaves the job at its last checkpoint and the next tick repeats that batch, which is safe
 * because an analysis whose inputs did not change is not written again. This is the one queue of the plugin: a recompute after a change of the policy is this job, started by a
 * person with the site-work right, and nothing else schedules a full re-analysis.
 *
 * What a batch does, in order, and what it asks again at each boundary:
 *
 *  - the job must carry the person who started it (a user above 0, "actor_missing" otherwise: the system is no stand-in) and that person must still hold the site-work right
 *    (Gates::can_site_work_as()), else the batch fails with "actor_not_allowed" and nothing is analysed; the right to edit each post is asked again for that person at its turn
 *    (a post they may not edit is left out and counted as "forbidden");
 *  - the policy is read again (a change applies from the next batch) and must be readable ("policy_unreadable" otherwise);
 *  - the posts come from PostScanner::page(): ascending, after the cursor, only those whose text fits the byte budget, loaded without filling the meta cache and without any
 *    filter on WP_Query; a post that alone is above the budget is counted as "too_large" and the cursor moves past it, so it is never silently lost and never stalls the job;
 *    a page that could not be read fails the batch with "scan_<reason>" and the cursor does not move;
 *  - the few meta keys the analysis names (the product's own meta document, the featured image, the builder markers) are read from rows measured on the database server and
 *    answered to the ordinary single reads for the time of the batch (MetaScope), so the meta of a post with a megabyte of builder data is not loaded to read them; what other
 *    code (the resolver, a builder's renderer) reads is not bounded by this, and the analysis itself reads the focus and the result by exact, bounded reads;
 *  - every post is checked again for eligibility by the service (published, no password, supported type) at its turn, and the budget of the batch is asked before each post.
 *
 * One post that cannot be analysed is counted as failed and skipped; it does not fail the job. Counters: analyzed, unchanged, skipped, failed, blocked, forbidden, too_large (a post
 * above the byte budget: its text, or the meta values the analysis names, measured on the database server), partial (a result whose text is not known to be complete, see RenderProvenance) and the label of every stored result (good, warning, problem,
 * unavailable: the last when no check counted).
 */
final class ContentAnalysisHandler implements Handler {

	public const TYPE = 'content-analysis';

	/**
	 * The most bytes of the values of one scoped meta key for the posts of a batch.
	 */
	private const META_BYTES = 1048576;

	/**
	 * The meta keys a batch names: the product's own meta document, the featured image, and the markers of the builders.
	 */
	private const SCOPED_KEYS = array( MetaRepository::KEY, '_thumbnail_id', '_elementor_edit_mode', '_et_pb_use_builder' );

	/**
	 * Creates the handler.
	 *
	 * @param AnalysisService    $service Analyses one post.
	 * @param PostScanner        $scanner Reads the next posts.
	 * @param ObjectSupport      $support Supported post types.
	 * @param Gates|null         $gates   Who may do what (the rights of the person who started the job); null: no batch is made ("actor_missing"), because nobody's right can be checked.
	 * @param PolicyService|null $policy  The analysis policy, read again at the start of every batch; null for none.
	 */
	public function __construct(
		private readonly AnalysisService $service,
		private readonly PostScanner $scanner,
		private readonly ObjectSupport $support,
		private readonly ?Gates $gates = null,
		private readonly ?PolicyService $policy = null,
	) {
	}

	/**
	 * The job type.
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * The scan takes no parameters.
	 *
	 * @param array<string, int|bool|string> $params Requested parameters.
	 * @return array<string, int|bool|string>|null
	 */
	public function params( array $params ): ?array {
		return array() === $params ? array() : null;
	}

	/**
	 * The first checkpoint and the number of posts to scan.
	 *
	 * @param array<string, int|bool|string> $params Normalised parameters.
	 * @return array{cursor: int, stage: string, total: int|null}
	 */
	public function begin( array $params ): array {
		return array(
			'cursor' => 0,
			'stage'  => 'scan',
			'total'  => $this->scanner->count( $this->support->post_types() ),
		);
	}

	/**
	 * Analyses the next posts.
	 *
	 * @param Job    $job    The job.
	 * @param Budget $budget What this batch may spend.
	 */
	public function process( Job $job, Budget $budget ): Batch {
		// A batch renders and analyses pages: it is the work of the person who started the job, never anonymous. A job without a person (the system, user 0), or a handler that cannot ask
		// the rights, fails closed.
		if ( null === $this->gates || $job->user < 1 ) {
			return Batch::failed( 'actor_missing' );
		}

		if ( ! $this->gates->can_site_work_as( $job->user ) ) {
			return Batch::failed( 'actor_not_allowed' );
		}

		$gates = $this->gates;
		$actor = $job->user;

		if ( null !== $this->policy ) {
			$this->policy->refresh();

			if ( null === $this->policy->effective() ) {
				return Batch::failed( 'policy_unreadable' );
			}
		}

		$asked = $budget->items();
		$page  = $this->scanner->page( $this->support->post_types(), $job->cursor, $asked );

		if ( '' !== $page['error'] ) {
			return Batch::failed( 'scan_' . $page['error'] );
		}

		$counters = array();
		$handled  = 0;
		$cursor   = $job->cursor;

		foreach ( $page['skipped'] as $skipped ) {
			$counters[ $skipped['reason'] ] = ( $counters[ $skipped['reason'] ] ?? 0 ) + 1;
			$cursor                         = max( $cursor, $skipped['id'] );
			++$handled;
		}

		$analysed = 0;
		$posts    = $page['posts'];
		$scope    = null;

		// A first post whose scoped meta values are, alone, above the byte budget is diagnosed and passed over (never read without a bound), so it neither stalls the job nor is lost silently.
		while ( array() !== $posts ) {
			$prepared = $this->scope( $posts );

			if ( ! $prepared['oversized'] ) {
				$scope = $prepared['scope'];

				break;
			}

			$first                 = array_shift( $posts );
			$counters['too_large'] = ( $counters['too_large'] ?? 0 ) + 1;
			$cursor                = max( $cursor, (int) $first->ID );

			++$handled;
		}

		if ( array() !== $posts ) {
			$covered = null === $scope ? count( $posts ) : $scope->covered();
			$work    = function () use ( $posts, $covered, $budget, $gates, $actor, &$counters, &$handled, &$cursor, &$analysed ): void {
				foreach ( array_slice( $posts, 0, $covered ) as $post ) {
					if ( ! $budget->has_room( $handled ) ) {
						break;
					}

					// The right to edit THIS post is asked again at its turn, for the person who started the job: a post they may no longer (or never could) edit is left out and counted.
					if ( $gates->can_edit_post( $actor, (int) $post->ID ) ) {
						$this->count( $counters, $this->analyse( $post ) );
					} else {
						$counters['forbidden'] = ( $counters['forbidden'] ?? 0 ) + 1;
					}

					$cursor = (int) $post->ID;
					++$handled;
					++$analysed;
				}
			};

			if ( null === $scope ) {
				$work();
			} else {
				$scope->run( $work );
			}
		}

		return Batch::ok( $page['exhausted'] && count( $posts ) === $analysed, $cursor, $job->stage, $handled, $counters );
	}

	/**
	 * Analyses one post; whatever it throws is a failed outcome.
	 *
	 * @param WP_Post $post The post.
	 */
	private function analyse( WP_Post $post ): AnalysisOutcome {
		try {
			return $this->service->analyze( $post );
		} catch ( Throwable ) {
			return new AnalysisOutcome( AnalysisOutcome::FAILED, 'analysis_error' );
		}
	}

	/**
	 * Adds an outcome to the counters of the batch.
	 *
	 * @param array<string, int> $counters The counters, added to.
	 * @param AnalysisOutcome    $outcome  The outcome.
	 */
	private function count( array &$counters, AnalysisOutcome $outcome ): void {
		$counters[ $outcome->status ] = ( $counters[ $outcome->status ] ?? 0 ) + 1;

		if ( null === $outcome->result ) {
			return;
		}

		$counters[ $outcome->result->label ] = ( $counters[ $outcome->result->label ] ?? 0 ) + 1;

		if ( null !== $outcome->result->render && ! $outcome->result->render->is_full() && ! $outcome->result->render->is_stored() ) {
			$counters['partial'] = ( $counters['partial'] ?? 0 ) + 1;
		}
	}

	/**
	 * The scope that answers the reads of the scoped keys of these posts from measured rows: null when none can be made (then the reads are the ordinary ones of WordPress), and
	 * "oversized" when the values of the FIRST post alone do not fit the budget (told by a second try with that post alone, so a value that merely grew between the two statements
	 * of the first try is not taken for a huge one).
	 *
	 * @param array<int, WP_Post> $posts The posts of the batch, ascending, at least one.
	 * @return array{scope: MetaScope|null, oversized: bool}
	 *
	 * @phpstan-param list<WP_Post> $posts
	 */
	private function scope( array $posts ): array {
		global $wpdb;

		$rows = new MetaRows( $wpdb );

		try {
			return array(
				'scope'     => MetaScope::prepare( $rows, $posts, self::SCOPED_KEYS, self::META_BYTES ),
				'oversized' => false,
			);
		} catch ( SourceError $error ) {
			return array(
				'scope'     => null,
				'oversized' => SourceError::MEMORY_BUDGET === $error->reason && $this->does_not_fit( $rows, $posts[0] ),
			);
		} catch ( Throwable ) {
			return array(
				'scope'     => null,
				'oversized' => false,
			);
		}
	}

	/**
	 * Whether the scoped meta values of one post alone are above the byte budget: the same reading as the scope, for that post only, fails on the budget again.
	 *
	 * @param MetaRows $rows The reader.
	 * @param WP_Post  $post The post.
	 */
	private function does_not_fit( MetaRows $rows, WP_Post $post ): bool {
		try {
			MetaScope::prepare( $rows, array( $post ), self::SCOPED_KEYS, self::META_BYTES );
		} catch ( SourceError $error ) {
			return SourceError::MEMORY_BUDGET === $error->reason;
		} catch ( Throwable ) {
			return false;
		}

		return false;
	}
}
