<?php
/**
 * Puts pages into the IndexNow queue, after judging each one.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use Closure;
use MagneroSEO\Domain\IndexNow\Judge;
use MagneroSEO\Domain\IndexNow\Limits;
use MagneroSEO\Domain\IndexNow\Origin;
use MagneroSEO\Domain\IndexNow\QueueState;
use MagneroSEO\Domain\IndexNow\Result;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Query;

/**
 * The one way a page enters the queue: from a meaningful change of a published page (the watcher), from a list of IDs a person or a tool names (the
 * manual action) and from the bounded walk over the existing public pages (the scan, one step at a time). All three do the same, in this order:
 *
 *  1. the module must be on, a key must exist and the home address must be a usable HTTPS origin (otherwise nothing is judged or written);
 *  2. the input is bounded (a manual list of at most MANUAL_IDS, a step of at most SCAN_STEP, a flush of the watcher of at most EVENT_BUFFER) and
 *     reduced to positive whole numbers, each once;
 *  3. every page is judged by the shared policy (the Judge), and only the ones that may be announced are queued; the others are counted by the
 *     fixed word of their refusal and never queued. A page whose judgement cannot be read (the judge threw, or its answer is not the complete map it
 *     promises) is neither: the whole call answers "unavailable" (judge_unavailable) before anything is written or scheduled, and a scan step does
 *     not advance;
 *  4. the queue document is changed by compare-and-swap, and only while it is still the generation it was when the judging began (a queue that was
 *     emptied or moved to a new epoch in between gets nothing from a decision taken before it: the call answers "stale" and adds nothing). A page
 *     that already waits is a duplicate, a page that does not fit under MAX_PENDING is refused and counted ("over capacity"); nothing that waits is
 *     ever dropped to make room;
 *  5. when something was queued the next run of the schedule is asked for (a single event, never by a page view that queued nothing).
 *
 * Enabling the module queues nothing and the product never walks the site by itself: the scan is an explicit, bounded action. A dry run does the
 * same judging and counting and writes nothing. No request is made to any other server, and no crawl.
 */
final class Intake {

	/**
	 * The sources of a call, each with its own bound on the input.
	 */
	public const MANUAL = 'manual';
	public const EVENT  = 'event';
	public const SCAN   = 'scan';

	/**
	 * Creates the intake.
	 *
	 * @param ConfigStore   $config   The stored configuration.
	 * @param QueueStore    $queue    The stored queue.
	 * @param Judge         $judge    The judge of a page.
	 * @param Scheduler     $schedule The scheduler of the run.
	 * @param ObjectSupport $support  The post types that carry Magnero SEO data (for the scan).
	 * @param Closure       $home     Returns the configured home address (home_url( '/' )).
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly QueueStore $queue,
		private readonly Judge $judge,
		private readonly Scheduler $schedule,
		private readonly ObjectSupport $support,
		private readonly Closure $home,
	) {
	}

	/**
	 * Judges a list of pages and queues the ones that may be announced.
	 *
	 * @param array<int, int> $ids     The IDs of the pages.
	 * @param string          $source  MANUAL, EVENT or SCAN (decides the bound on the input).
	 * @param bool            $dry_run Whether to only judge and count.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function add( array $ids, string $source = self::MANUAL, bool $dry_run = false ): Result {
		$automatic = self::EVENT === $source;
		$ready     = $this->ready( $automatic );

		if ( $ready instanceof Result ) {
			return $ready;
		}

		$list = self::clean( $ids );

		if ( count( $list ) > self::bound( $source ) ) {
			return new Result( Result::INVALID, 'too_many' );
		}

		return $this->queue_list( $list, $ready['origin'], $ready['epoch'], $dry_run, $automatic );
	}

	/**
	 * Looks at one step of the existing public pages, in the order of their IDs, from the page after $after, and queues the ones that may be
	 * announced. The answer says where the next step starts (next_after, 0 when the walk is done), so a person or a tool continues it explicitly.
	 *
	 * @param int  $after   The ID the step starts after, 0 for the beginning.
	 * @param bool $dry_run Whether to only judge and count.
	 */
	public function scan( int $after, bool $dry_run = false ): Result {
		$ready = $this->ready();

		if ( $ready instanceof Result ) {
			return $ready;
		}

		if ( $after < 0 ) {
			return new Result( Result::INVALID, 'after' );
		}

		$page   = $this->page_after( $after );
		$result = $this->queue_list( $page, $ready['origin'], $ready['epoch'], $dry_run );

		if ( ! $result->ok() ) {
			return $result;
		}

		$full = count( $page ) >= Limits::SCAN_STEP;
		$data = $result->data + array(
			'looked'     => count( $page ),
			'next_after' => $full ? (int) end( $page ) : 0,
			'done'       => $full ? 0 : 1,
		);

		return new Result( Result::OK, '', $result->revision, $data );
	}

	/**
	 * Whether the module is on, a key exists and the home address is usable, or the answer that says why not. An automatic (event) call is also
	 * refused while the automatic queueing is off, before the key, the home address, the judge, the queue or the schedule is touched.
	 *
	 * @param bool $automatic Whether the call comes from the watcher (EVENT) and so needs the automatic queueing to be on.
	 * @return Result|array{origin: Origin, epoch: int}
	 */
	private function ready( bool $automatic = false ): Result|array {
		$stored = $this->config->fresh();

		if ( null === $stored['config'] ) {
			return new Result( Result::BLOCKED );
		}

		if ( ! $stored['config']->enabled ) {
			return new Result( Result::DISABLED );
		}

		if ( $automatic && ! $stored['config']->auto ) {
			return new Result( Result::NOTHING, 'automatic_off' );
		}

		if ( ! $stored['config']->has_key() ) {
			return new Result( Result::NO_KEY );
		}

		$inspected = Origin::inspect( (string) ( $this->home )() );

		if ( null === $inspected['origin'] ) {
			return new Result( Result::ORIGIN, $inspected['problem'] );
		}

		return array(
			'origin' => $inspected['origin'],
			'epoch'  => $stored['config']->epoch,
		);
	}

	/**
	 * Judges and queues a clean list of IDs.
	 *
	 * @param array<int, int> $ids       The IDs.
	 * @param Origin          $origin    The origin.
	 * @param int             $epoch     The epoch of the configuration.
	 * @param bool            $dry_run   Whether to only judge and count.
	 * @param bool            $automatic Whether the call comes from the watcher (EVENT): the queue is then only changed while the automatic queueing is on.
	 *
	 * @phpstan-param list<int> $ids
	 */
	private function queue_list( array $ids, Origin $origin, int $epoch, bool $dry_run, bool $automatic = false ): Result {
		// The generation of the queue before anything is judged: what is judged now may only be added to the queue it was judged for. A queue that was
		// emptied or moved to a new epoch meanwhile (a clear, a switch, a new key) has another generation and nothing is added to it.
		$before = $this->queue->read( $epoch );

		if ( null === $before['queue'] ) {
			return new Result( Result::BLOCKED, 'queue' );
		}

		$generation = $before['queue']->generation;
		$answers    = array();

		foreach ( array_chunk( $ids, Limits::JUDGE_BATCH ) as $round ) {
			$read = Judgement::read( $this->judge, $round, $origin );

			// One unknown answer ends the whole call before anything is written, scheduled or counted (also when earlier rounds were answered): an
			// unknown page is neither eligible nor refused.
			if ( null === $read ) {
				return new Result( Result::UNAVAILABLE, 'judge_unavailable' );
			}

			$answers += $read;
		}

		$eligible = array();
		$refused  = array();

		foreach ( $ids as $id ) {
			$verdict = $answers[ $id ];

			if ( null === $verdict['url'] ) {
				$refused[ $verdict['reason'] ] = ( $refused[ $verdict['reason'] ] ?? 0 ) + 1;

				continue;
			}

			$eligible[] = $id;
		}

		$tally = array(
			'added'         => 0,
			'duplicate'     => 0,
			'over_capacity' => 0,
		);

		if ( array() === $eligible ) {
			return $this->answer( $ids, $eligible, $refused, $tally, $before['queue'] );
		}

		if ( $dry_run ) {
			return $this->answer( $ids, $eligible, $refused, self::tally( $before['queue']->add( $eligible ) ), $before['queue'] );
		}

		$stale         = false;
		$automatic_off = false;
		$written       = $this->queue->update(
			function ( QueueState $state ) use ( $eligible, $generation, $epoch, $automatic, &$tally, &$stale, &$automatic_off ): ?QueueState {
				// Every attempt starts clean: a failed or stale earlier attempt must not leak its reason into this one.
				$stale         = false;
				$automatic_off = false;

				// The decision was taken for this generation of the queue and under this configuration: a queue that was emptied, a module that was
				// switched off or a key that was replaced since (even when no queue row existed to carry the change) gets nothing from it.
				$config = $this->config->fresh()['config'];

				if ( $state->generation !== $generation || null === $config || ! $config->enabled || $config->epoch !== $epoch ) {
					$stale = true;

					return null;
				}

				// An automatic call that sees the automatic queueing off (switched off while it judged) changes nothing.
				if ( $automatic && ! $config->auto ) {
					$automatic_off = true;

					return null;
				}

				$sum   = $state->add( $eligible );
				$tally = self::tally( $sum );
				$next  = $sum['state']->with_refused( $sum['over_capacity'] );

				return $next === $state ? null : $next;
			},
			$epoch
		);

		if ( $stale ) {
			return new Result( Result::STALE, 'queue_changed' );
		}

		if ( $automatic_off ) {
			return new Result( Result::NOTHING, 'automatic_off' );
		}

		$code = match ( $written['status'] ) {
			QueueStore::APPLIED, QueueStore::UNCHANGED => Result::OK,
			QueueStore::BLOCKED => Result::BLOCKED,
			QueueStore::CONFLICT => Result::BUSY,
			default => Result::FAILED,
		};

		if ( Result::OK !== $code ) {
			return new Result( $code );
		}

		if ( $tally['added'] > 0 ) {
			$this->schedule->schedule( Limits::TICK_DELAY );
		}

		return $this->answer( $ids, $eligible, $refused, $tally, $written['queue'] );
	}

	/**
	 * The answer of a call: counters and fixed words only.
	 *
	 * @param array<int, int>                                       $ids      The IDs that were judged.
	 * @param array<int, int>                                       $eligible The IDs that may be announced.
	 * @param array<string, int>                                    $refused  The refusals by fixed word.
	 * @param array{added: int, duplicate: int, over_capacity: int} $tally    What the queue did with the eligible ones.
	 * @param QueueState|null                                       $queue    The queue as it is (or would be read) now.
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-param list<int> $eligible
	 */
	private function answer( array $ids, array $eligible, array $refused, array $tally, ?QueueState $queue ): Result {
		$data = array(
			'judged'        => count( $ids ),
			'eligible'      => count( $eligible ),
			'added'         => $tally['added'],
			'duplicate'     => $tally['duplicate'],
			'over_capacity' => $tally['over_capacity'],
			'not_eligible'  => array_sum( $refused ),
			'pending'       => null === $queue ? 0 : $queue->pending(),
		);

		ksort( $refused );

		foreach ( $refused as $reason => $count ) {
			$data[ 'refused_' . $reason ] = $count;
		}

		return new Result( Result::OK, '', null === $queue ? 0 : $queue->revision, $data );
	}

	/**
	 * The counters of one add().
	 *
	 * @param array{state: QueueState, added: int, duplicate: int, over_capacity: int} $sum What QueueState::add() answered.
	 * @return array{added: int, duplicate: int, over_capacity: int}
	 */
	private static function tally( array $sum ): array {
		return array(
			'added'         => $sum['added'],
			'duplicate'     => $sum['duplicate'],
			'over_capacity' => $sum['over_capacity'],
		);
	}

	/**
	 * The most IDs one call of a source may name.
	 *
	 * @param string $source MANUAL, EVENT or SCAN.
	 */
	private static function bound( string $source ): int {
		return match ( $source ) {
			self::EVENT => Limits::EVENT_BUFFER,
			self::SCAN => Limits::SCAN_STEP,
			default => Limits::MANUAL_IDS,
		};
	}

	/**
	 * Positive whole numbers, each once, in the order they were given.
	 *
	 * @param array<array-key, mixed> $ids The input.
	 * @return list<int>
	 */
	private static function clean( array $ids ): array {
		$seen  = array();
		$clean = array();

		foreach ( $ids as $id ) {
			if ( is_int( $id ) && $id > 0 && ! isset( $seen[ $id ] ) ) {
				$seen[ $id ] = true;
				$clean[]     = $id;
			}
		}

		return $clean;
	}

	/**
	 * One step of the IDs of the published, supported pages after an ID, in ascending order.
	 *
	 * @param int $after The ID the step starts after.
	 * @return list<int>
	 */
	private function page_after( int $after ): array {
		$types = array_values( array_diff( $this->support->post_types(), array( 'attachment' ) ) );

		if ( array() === $types ) {
			return array();
		}

		$where = static function ( string $clause ) use ( $after ): string {
			global $wpdb;

			return $clause . $wpdb->prepare( ' AND %i.ID > %d', $wpdb->posts, $after );
		};

		add_filter( 'posts_where', $where );

		try {
			$query = new WP_Query(
				array(
					'post_type'              => $types,
					'post_status'            => 'publish',
					'has_password'           => false,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'posts_per_page'         => Limits::SCAN_STEP,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'ignore_sticky_posts'    => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					'lazy_load_term_meta'    => false,
					'suppress_filters'       => false,
				)
			);
		} finally {
			remove_filter( 'posts_where', $where );
		}

		return self::clean( $query->posts );
	}
}
