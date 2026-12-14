<?php
/**
 * The intake of the link checker: from named posts, a step of the site scan or a recheck to waiting candidates.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Crawler;

use Closure;
use MagneroSEO\Domain\Crawler\Config;
use MagneroSEO\Domain\Crawler\Limits;
use MagneroSEO\Domain\Crawler\QueueState;
use MagneroSEO\Domain\Crawler\Reason;
use MagneroSEO\Domain\Crawler\Result;
use MagneroSEO\Domain\Crawler\ResultState;
use MagneroSEO\Domain\Crawler\SourceScan;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use WP_Post;

/**
 * The only way work gets into the queue, and always on somebody's explicit word: a person (or a tool) names posts, asks for one bounded step of the site
 * scan, or asks for a recheck. Nothing here runs by itself: not at activation, not when the module is switched on, not when a post is saved, not when a
 * page is shown. It sends nothing to any other server: it only reads the stored content of the source posts.
 *
 *  - The caller has already judged the person's rights (per source post: the right to edit that post and the CONTENT permission; for a site scan step also
 *    the site permission), and passes the person (the candidates are checked later under that person's rights again) and the posts that passed. The intake
 *    judges what a source offers: published, password free, supported type, at most Limits::SOURCE_BYTES, at most Limits::LINKS_PER_POST links (the rest is
 *    counted and the read is reported as partial), no secret in a query, no local-only host, no private address.
 *  - A decision to add is fenced by the queue document itself: the queue is read first (its generation), the sources are read, and the candidates are
 *    added in one compare-and-swap whose callback refuses (STALE) when the generation moved (the queue was emptied) or when the queue's epoch is newer
 *    than the epoch of the configuration this call read (the switch changed). The management moves the queue to the new epoch BEFORE it writes the
 *    configuration (Management::configure()), so a call that read the old configuration meets a queue that is already ahead and refuses. What remains,
 *    stated plainly: the configuration is read once at the start and the queue is written at the end; the fence only works because the queue is moved
 *    first, and a failure between those two writes leaves the queue ahead of the configuration, in which case intakes and runs refuse (fail closed) until
 *    the switch is changed again.
 *  - Capacity is explicit: the queue holds at most Limits::QUEUE_ITEMS candidates and a candidate is admitted only while the history has a row left for its
 *    result. What does not fit is refused and counted (never dropped silently), and nothing that waits is swapped out.
 *  - A dry run reads and counts exactly as a real call and writes nothing.
 */
final class Intake {

	/**
	 * Creates the intake.
	 *
	 * @param Store        $config   The stored configuration.
	 * @param Store        $queue    The stored queue.
	 * @param Store        $results  The stored history.
	 * @param SourceReader $sources  The reader of source posts.
	 * @param Scheduler    $schedule The scheduler of the run.
	 * @param Context      $context  The time.
	 * @param PostWalker   $walker   The bounded, id-ordered walk over the published posts (the cursor of the site scan).
	 *
	 * @phpstan-param Store<Config>      $config
	 * @phpstan-param Store<QueueState>  $queue
	 * @phpstan-param Store<ResultState> $results
	 */
	public function __construct(
		private readonly Store $config,
		private readonly Store $queue,
		private readonly Store $results,
		private readonly SourceReader $sources,
		private readonly Scheduler $schedule,
		private readonly Context $context,
		private readonly PostWalker $walker,
	) {
	}

	/**
	 * Queues the candidates of named posts the caller has already judged the person's rights for.
	 *
	 * @param array<int, int> $post_ids The posts, each once, at most Limits::MANUAL_POSTS.
	 * @param int             $actor    The person the candidates are queued for.
	 * @param bool            $dry_run  Whether to only read and count.
	 * @param int             $skipped  How many named posts the caller left out because the person may not edit them (reported, never named).
	 * @phpstan-param list<int> $post_ids
	 */
	public function add_posts( array $post_ids, int $actor, bool $dry_run, int $skipped = 0 ): Result {
		if ( count( $post_ids ) > Limits::MANUAL_POSTS ) {
			return new Result( Result::INVALID, 'too_many' );
		}

		$scans = array();

		foreach ( $post_ids as $post_id ) {
			$scans[ $post_id ] = $this->sources->read( $post_id );
		}

		return $this->queue_scans( $scans, $actor, QueueState::FROM_POSTS, $dry_run, array( 'not_editable' => $skipped ), 0 );
	}

	/**
	 * Looks at one bounded step of the published posts after a post ID and queues the candidates of the ones the person may work on.
	 *
	 * @param int     $after   The ID the step starts after, 0 for the beginning.
	 * @param int     $actor   The person the candidates are queued for.
	 * @param bool    $dry_run Whether to only read and count.
	 * @param Closure $allowed Takes a post ID and returns whether the person may do content work on that post.
	 * @phpstan-param Closure(int): bool $allowed
	 */
	public function scan_step( int $after, int $actor, bool $dry_run, Closure $allowed ): Result {
		if ( $after < 0 ) {
			return new Result( Result::INVALID, 'after' );
		}

		$walk      = $this->walker->next( $after, Limits::SCAN_STEP );
		$scans     = array();
		$forbidden = 0;
		$bytes     = 0;
		$last      = $after;
		$cut       = 0;

		foreach ( $walk['ids'] as $post_id ) {
			// The step reads content one post at a time under a byte budget (a row limit is not a memory limit): when the budget is spent the step stops here
			// and says so, and the next step continues after the last post that was read.
			if ( $bytes >= Limits::SCAN_STEP_BYTES ) {
				$cut = 1;

				break;
			}

			$last = $post_id;

			if ( true !== $allowed( $post_id ) ) {
				++$forbidden;

				continue;
			}

			$post = get_post( $post_id );

			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$bytes            += strlen( (string) $post->post_content );
			$scans[ $post_id ] = $this->sources->read_post( $post );
		}

		// A full page of rows (or a step that stopped at its budget) means there may be more: the next step starts after the last post that was looked at. A short
		// page is the end of the walk.
		$next = 1 === $cut ? $last : ( $walk['looked'] >= Limits::SCAN_STEP ? $walk['last'] : 0 );

		return $this->queue_scans(
			$scans,
			$actor,
			QueueState::FROM_SCAN,
			$dry_run,
			array(
				'not_editable' => $forbidden,
				'step_budget'  => $cut,
			),
			$next,
			$walk['looked']
		);
	}

	/**
	 * Queues a recheck of results: each named result is read again from its source, and the candidate is queued when the link is still in the source.
	 *
	 * @param array<int, string> $rids    The identifiers of the results (the caller judged the person's right on each source).
	 * @param int                $actor   The person the candidates are queued for.
	 * @param bool               $dry_run Whether to only read and count.
	 * @phpstan-param list<string> $rids
	 */
	public function recheck( array $rids, int $actor, bool $dry_run ): Result {
		$scans   = array();
		$wanted  = array();
		$missing = 0;

		foreach ( $rids as $rid ) {
			$parts = ResultState::parse_rid( $rid );

			if ( null === $parts ) {
				++$missing;

				continue;
			}

			$wanted[ $parts[0] ][ $parts[1] ] = true;
			$scans[ $parts[0] ]               = $scans[ $parts[0] ] ?? $this->sources->read( $parts[0] );
		}

		// Only the addresses that were named are queued, not every link of the source.
		foreach ( $scans as $post_id => $scan ) {
			if ( $scan->ok() ) {
				$scans[ $post_id ] = new SourceScan( SourceScan::OK, $scan->hash, array_intersect_key( $scan->candidates, $wanted[ $post_id ] ), count( $wanted[ $post_id ] ), 0, 0, 0, array(), false );
			}
		}

		return $this->queue_scans( $scans, $actor, QueueState::FROM_RECHECK, $dry_run, array( 'unknown' => $missing ), 0, count( $rids ), $wanted );
	}

	/**
	 * Adds the candidates of read sources to the queue (or counts what would be added).
	 *
	 * @param array<int, SourceScan>          $scans   The sources that were read, by post ID.
	 * @param int                             $actor   The person.
	 * @param string                          $origin  One of QueueState::FROM_POSTS, FROM_SCAN, FROM_RECHECK.
	 * @param bool                            $dry_run Whether to only count.
	 * @param array<string, int>              $left    Posts or results the caller left out before reading, by word.
	 * @param int                             $next    The ID the next step of a scan starts after, 0 for none (the end).
	 * @param int|null                        $looked  How many posts or results were looked at, null to count the sources.
	 * @param array<int, array<string, true>> $wanted For a recheck, the addresses that were named, by post: a named address that the source no longer has is refused.
	 */
	private function queue_scans( array $scans, int $actor, string $origin, bool $dry_run, array $left, int $next, ?int $looked = null, array $wanted = array() ): Result {
		$now      = $this->context->now();
		$settings = $this->config->read();
		$config   = $settings['document'];

		if ( ! $config instanceof Config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( ! $config->enabled ) {
			return new Result( Result::DISABLED );
		}

		$base = $this->queue->read();

		if ( ! $base['document'] instanceof QueueState ) {
			return new Result( Result::BLOCKED, 'queue' );
		}

		$history = $this->results->read();

		if ( ! $history['document'] instanceof ResultState ) {
			return new Result( Result::BLOCKED, 'results' );
		}

		$generation = $base['document']->generation;
		$rid_set    = $history['document']->rid_set();
		$free       = $history['document']->free();
		$items      = array();
		$refused    = array();
		$partial    = 0;
		$read       = 0;
		$found      = 0;
		$skipped    = 0;

		foreach ( $left as $word => $count ) {
			if ( $count > 0 ) {
				$refused[ $word ] = $count;
			}
		}

		foreach ( $scans as $post_id => $scan ) {
			if ( ! $scan->ok() ) {
				$refused[ $scan->status ] = ( $refused[ $scan->status ] ?? 0 ) + 1;

				continue;
			}

			++$read;
			$partial += $scan->partial ? 1 : 0;
			$skipped += $scan->skipped;

			foreach ( $scan->refused as $word => $count ) {
				$refused[ $word ] = ( $refused[ $word ] ?? 0 ) + $count;
			}

			foreach ( $scan->candidates as $key => $candidate ) {
				++$found;
				$items[] = QueueState::new_item( $post_id, $key, $scan->hash, $actor, $origin, $candidate->target->host, $now );
			}

			// A named address that the source no longer has was not found: the result is outdated.
			if ( isset( $wanted[ $post_id ] ) ) {
				$gone = count( array_diff_key( $wanted[ $post_id ], $scan->candidates ) );

				if ( $gone > 0 ) {
					$refused['source_changed'] = ( $refused['source_changed'] ?? 0 ) + $gone;
				}
			}
		}

		if ( $dry_run ) {
			$trial = $base['document']->add( $items, $rid_set, $free );

			return $this->answer( $trial, $base['document']->revision, $scans, $found, $partial, $skipped, $refused, $looked, $next, true );
		}

		$stale  = false;
		$stored = null;
		$done   = $this->queue->update(
			static function ( QueueState $queue ) use ( $generation, $config, $items, $rid_set, $free, $now, $origin, $scans, $partial, $refused, $looked, &$stale, &$stored ): ?QueueState {
				if ( $queue->generation !== $generation || $queue->epoch > $config->epoch ) {
					$stale = true;

					return null;
				}

				$stale  = false;
				$synced = $queue->with_epoch( $config->epoch );
				$added  = $synced->add( $items, $rid_set, $free );
				$stored = $added;
				$next   = $added['state'];
				$moved  = $added['added'] + $added['refreshed'] + $added['over_queue'] + $added['over_results'];

				if ( $moved > 0 || $partial > 0 || array() !== $refused ) {
					$next = $next->with_intake(
						QueueState::summary( $now, $origin, $looked ?? count( $scans ), $added['added'] + $added['refreshed'], $added['duplicate'], $added['over_queue'] + $added['over_results'], $partial, $refused )
					);
				}

				return $next === $queue ? null : $next;
			}
		);

		if ( Store::BLOCKED === $done['status'] ) {
			return new Result( Result::BLOCKED, 'queue' );
		}

		if ( $stale ) {
			return new Result( Result::STALE, 'queue_changed', $done['document'] instanceof QueueState ? $done['document']->revision : 0 );
		}

		if ( Store::CONFLICT === $done['status'] ) {
			return new Result( Result::BUSY );
		}

		if ( Store::TOO_LARGE === $done['status'] ) {
			return new Result( Result::FAILED, 'queue_full_bytes' );
		}

		if ( ! Store::settled( $done['status'] ) || null === $stored ) {
			return new Result( Result::FAILED, 'queue' );
		}

		if ( $stored['added'] + $stored['refreshed'] > 0 ) {
			$this->schedule->schedule( 5 );
		}

		$revision = $done['document'] instanceof QueueState ? $done['document']->revision : 0;

		return $this->answer( $stored, $revision, $scans, $found, $partial, $skipped, $refused, $looked, $next, false );
	}

	/**
	 * The answer of an intake: counters and fixed words only.
	 *
	 * @param array<string, mixed>   $added    The result of QueueState::add().
	 * @param int                    $revision The revision of the queue the next change must carry.
	 * @param array<int, SourceScan> $scans    The sources that were read.
	 * @param int                    $found    Candidates the sources offered.
	 * @param int                    $partial  Sources that were read only in part.
	 * @param int                    $skipped  Links that are not web links.
	 * @param array<string, int>     $refused  Refusals by word.
	 * @param int|null               $looked   How many posts or results were looked at.
	 * @param int                    $next     The ID the next step of a scan starts after.
	 * @param bool                   $dry      Whether this was a dry run.
	 * @phpstan-param array{state: QueueState, added: int, duplicate: int, refreshed: int, over_queue: int, over_results: int} $added
	 */
	private function answer( array $added, int $revision, array $scans, int $found, int $partial, int $skipped, array $refused, ?int $looked, int $next, bool $dry ): Result {
		$ok = 0;

		foreach ( $scans as $scan ) {
			$ok += $scan->ok() ? 1 : 0;
		}

		$data = array(
			'looked'               => $looked ?? count( $scans ),
			'read'                 => $ok,
			'candidates'           => $found,
			'added'                => $added['added'],
			'refreshed'            => $added['refreshed'],
			'duplicate'            => $added['duplicate'],
			'refused_queue_full'   => $added['over_queue'],
			'refused_history_full' => $added['over_results'],
			'partial_sources'      => $partial,
			'not_web_links'        => $skipped,
			'pending'              => $added['state']->pending(),
			'next_after'           => $next,
		);

		$count = 0;

		foreach ( $refused as $word => $number ) {
			if ( ++$count > 12 || ! Reason::is_word( (string) $word ) ) {
				continue;
			}

			$data[ 'refused_' . $word ] = $number;
		}

		return new Result( Result::OK, $partial > 0 ? 'partial' : ( $dry ? 'preview' : '' ), $revision, $data );
	}
}
