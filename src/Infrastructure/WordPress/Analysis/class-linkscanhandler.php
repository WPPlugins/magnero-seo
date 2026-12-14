<?php
/**
 * The queue handler of the link and image scan.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\Links\LinkGraphWriter;
use MagneroSEO\Domain\Analysis\Links\LinkStore;
use MagneroSEO\Infrastructure\Queue\Batch;
use MagneroSEO\Infrastructure\Queue\Budget;
use MagneroSEO\Infrastructure\Queue\Handler;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use Throwable;

/**
 * Scans the links and images of every public post in two stages, each a bounded batch at a time (LNK-01, LNK-02):
 *
 *  1. "extract": every post is scanned and registered in the incoming lists of its targets, under the generation that began with the job;
 *  2. "tally": every post's incoming list is made to belong to that generation and is counted as linked or orphan; when the last post
 *     is tallied the generation is marked completed, which is what makes incoming counts and the orphan report trustworthy.
 *
 * Counters: scanned, unchanged, skipped, failed, blocked (data of a newer version or damaged data, left as it is), superseded (posts whose scan was overtaken by another scan of the same post, or by a newer generation, and
 * stored nothing; they are also counted as failed), incomplete (1 when the scan ended with posts that failed or were blocked, and was therefore not marked complete), links_internal, links_external, anchors_weak, images_no_alt, images_weak_alt,
 * targets_attention (posts with a target that needs a look), linked and orphans.
 */
final class LinkScanHandler implements Handler {

	public const TYPE = 'link-scan';

	public const STAGE_EXTRACT = 'extract';
	public const STAGE_TALLY   = 'tally';

	/**
	 * Creates the handler.
	 *
	 * @param LinkService   $service Scans one post.
	 * @param PostScanner   $scanner Reads the next posts.
	 * @param ObjectSupport $support Supported post types.
	 */
	public function __construct(
		private readonly LinkService $service,
		private readonly PostScanner $scanner,
		private readonly ObjectSupport $support,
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
	 * Starts a new generation and counts the work: each post is handled once per stage.
	 *
	 * @param array<string, int|bool|string> $params Normalised parameters.
	 * @return array{cursor: int, stage: string, total: int|null}
	 */
	public function begin( array $params ): array {
		$this->service->begin_scan();

		return array(
			'cursor' => 0,
			'stage'  => self::STAGE_EXTRACT,
			'total'  => 2 * $this->scanner->count( $this->support->post_types() ),
		);
	}

	/**
	 * Handles the next posts of the current stage.
	 *
	 * @param Job    $job    The job.
	 * @param Budget $budget What this batch may spend.
	 */
	public function process( Job $job, Budget $budget ): Batch {
		$asked   = $budget->items();
		$posts   = $this->scanner->next( $this->support->post_types(), $job->cursor, $asked );
		$extract = self::STAGE_TALLY !== $job->stage;

		if ( array() === $posts ) {
			return $this->stage_done( $job, $extract, 0, $job->cursor, array() );
		}

		$counters = array();
		$handled  = 0;
		$cursor   = $job->cursor;

		foreach ( $posts as $post ) {
			if ( ! $budget->has_room( $handled ) ) {
				break;
			}

			try {
				if ( $extract ) {
					$this->extract( $post, $counters );
				} else {
					$this->tally( (int) $post->ID, $counters );
				}
			} catch ( Throwable ) {
				$this->bump( $counters, 'failed' );
			}

			$cursor = (int) $post->ID;
			++$handled;
		}

		$fetched = count( $posts );

		if ( $fetched === $handled && $fetched < $asked ) {
			return $this->stage_done( $job, $extract, $handled, $cursor, $counters );
		}

		return Batch::ok( false, $cursor, $job->stage, $handled, $counters );
	}

	/**
	 * The batch that ends a stage: the first stage hands over to the second, the second completes the scan.
	 *
	 * @param Job                $job      The job.
	 * @param bool               $extract  Whether the stage that ended is the first.
	 * @param int                $handled  Posts handled in this batch.
	 * @param int                $cursor   Last post id handled.
	 * @param array<string, int> $counters Counter increments.
	 */
	private function stage_done( Job $job, bool $extract, int $handled, int $cursor, array $counters ): Batch {
		if ( $extract ) {
			return Batch::ok( false, 0, self::STAGE_TALLY, $handled, $counters );
		}

		// A scan with a post that could not be registered (a failed write, or data of a newer version) is not marked complete: the
		// incoming counts and the orphan report would silently miss links.
		if ( ! self::completes( $job->counters, $counters ) ) {
			return Batch::ok( true, $cursor, $job->stage, $handled, array_merge( $counters, array( 'incomplete' => 1 ) ) );
		}

		return $this->service->complete_scan()
			? Batch::ok( true, $cursor, $job->stage, $handled, $counters )
			: Batch::failed( 'state_not_saved' );
	}

	/**
	 * Whether a scan may be marked complete: no post failed or was left as it is, in this batch or in any earlier one.
	 *
	 * @param array<string, int> $earlier Counters of the job so far.
	 * @param array<string, int> $batch   Counter increments of the last batch.
	 */
	public static function completes( array $earlier, array $batch ): bool {
		return 0 === ( $earlier['failed'] ?? 0 ) + ( $earlier['blocked'] ?? 0 ) + ( $batch['failed'] ?? 0 ) + ( $batch['blocked'] ?? 0 );
	}

	/**
	 * Scans one post of the first stage.
	 *
	 * @param \WP_Post           $post     The post.
	 * @param array<string, int> $counters Counter increments, changed in place.
	 */
	private function extract( \WP_Post $post, array &$counters ): void {
		$outcome = $this->service->scan( $post );

		$this->bump( $counters, $outcome->status );

		if ( LinkGraphWriter::SUPERSEDED === $outcome->reason ) {
			$this->bump( $counters, 'superseded' );
		}

		if ( array() === $outcome->stats ) {
			return;
		}

		$this->bump( $counters, 'links_internal', $outcome->stats['oi'] ?? 0 );
		$this->bump( $counters, 'links_external', $outcome->stats['oe'] ?? 0 );
		$this->bump( $counters, 'anchors_weak', $outcome->stats['aw'] ?? 0 );
		$this->bump( $counters, 'images_no_alt', $outcome->stats['ma'] ?? 0 );
		$this->bump( $counters, 'images_weak_alt', $outcome->stats['mw'] ?? 0 );

		if ( ( $outcome->stats['ou'] ?? 0 ) + ( $outcome->stats['ob'] ?? 0 ) + ( $outcome->stats['on'] ?? 0 ) + ( $outcome->stats['or'] ?? 0 ) > 0 ) {
			$this->bump( $counters, 'targets_attention' );
		}
	}

	/**
	 * Tallies one post of the second stage.
	 *
	 * @param int                $post_id  Post id.
	 * @param array<string, int> $counters Counter increments, changed in place.
	 */
	private function tally( int $post_id, array &$counters ): void {
		$result = $this->service->tally( $post_id );

		if ( 'orphan' === $result ) {
			$this->bump( $counters, 'orphans' );
		} elseif ( 'linked' === $result ) {
			$this->bump( $counters, 'linked' );
		} elseif ( LinkStore::BLOCKED === $result || LinkStore::DAMAGED === $result ) {
			$this->bump( $counters, 'blocked' );
		} else {
			$this->bump( $counters, 'failed' );
		}
	}

	/**
	 * Adds to a counter.
	 *
	 * @param array<string, int> $counters Counters, changed in place.
	 * @param string             $name     Counter name.
	 * @param int                $by       Amount.
	 */
	private function bump( array &$counters, string $name, int $by = 1 ): void {
		if ( $by > 0 ) {
			$counters[ $name ] = ( $counters[ $name ] ?? 0 ) + $by;
		}
	}
}
