<?php
/**
 * One bounded run of the link checker: takes the queue, works on candidates one request at a time, settles what it learned.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Crawler;

use MagneroSEO\Domain\Crawler\Backoff;
use MagneroSEO\Domain\Crawler\Budget;
use MagneroSEO\Domain\Crawler\Candidate;
use MagneroSEO\Domain\Crawler\Config;
use MagneroSEO\Domain\Crawler\Limits;
use MagneroSEO\Domain\Crawler\QueueState;
use MagneroSEO\Domain\Crawler\RateState;
use MagneroSEO\Domain\Crawler\Reason;
use MagneroSEO\Domain\Crawler\Result;
use MagneroSEO\Domain\Crawler\ResultState;
use MagneroSEO\Domain\Crawler\StatusJudge;
use MagneroSEO\Domain\Crawler\Target;
use MagneroSEO\Infrastructure\Http\Crawler\Fetch;
use MagneroSEO\Infrastructure\Http\Crawler\FetchResponse;
use MagneroSEO\Infrastructure\Http\Crawler\Fetcher;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * The only place that sends. One run (the schedule's tick, or "process now"), in this order:
 *
 *  1. Gates, read from the stored rows themselves: the module is on, the server can make a pinned, verified, bounded request at all (nothing is sent
 *     otherwise), and no other run owns the queue. The run takes the queue by compare-and-swap (QueueState::claim_run: one run token, a lease of
 *     Limits::RUN_LEASE seconds).
 *  2. Steps, until the budget is spent (Limits::TICK_REQUESTS requests, Limits::TICK_SECONDS seconds, Limits::TICK_STEPS steps; a request waits no longer
 *     than what is left of the run, at most Limits::REQUEST_TIMEOUT): a step takes the first candidate that is due and whose host can take a request now
 *     (QueueState::begin, which also names the candidate in the lease: the per-target lease) and does ONE thing with it:
 *       - discards it when its source changed, is gone, or its person lost the right to work on it (the candidate is never checked);
 *       - answers it from a result for the same address that is less than Limits::REUSE_SECONDS old (never for a recheck, never for a chain);
 *       - makes one request for the robots file of its origin, or the next hop of that file's redirects, when there is no fresh answer;
 *       - finishes it as "not checked" when robots does not allow it or cannot be used;
 *       - makes one status request (HEAD; GET only when HEAD answered 405 or 501), a redirect becoming the next request of the chain;
 *       - retries it later (a failure that may pass, with the backoff, at most Limits::MAX_RETRIES retries) or records its result.
 *  3. BEFORE EVERY request (the robots file, a HEAD, a GET, a hop of a redirect), in this order: the person the candidate belongs to may still work on its
 *     source (the right to edit that post and the permission, and for a candidate of a site scan the site permission), the module is still on under the
 *     epoch the run started in, the run still owns the queue and the lease still names this candidate (renewed when little of it is left), and the host's
 *     rate state is taken by compare-and-swap (the gap since its last request has passed and nobody has a request in flight to it). A closed host is never
 *     waited for: the candidate is set aside until the host is ready (next_at) and another one is tried. The rate state is shared by every kind of request,
 *     so retries, rechecks, robots files and redirect hops all spend the same budget of the host.
 *  4. After the request the result is written to the history first and the queue is settled second, only while the run still owns the candidate (a run
 *     that lost its lease changes nothing of the run that replaced it). A candidate counts as finished, set aside or discarded only when the store says the queue change that
 *     settles it was written (the callback of a change only says what the new queue would be): a change that was refused, lost its race four times or was too large ends the run with the
 *     failure "queue_not_saved", counts nothing and leaves the candidate in the stored queue for the next run. A request that was in flight when a person cancelled, a switch was turned
 *     off or the lease ran out is not undone and its answer is not recorded: at-least-once, never exactly-once, and said so.
 *  5. The next run is asked for at the time the earliest candidate or host is ready (never sooner than Limits::MIN_DELAY, never later than
 *     Limits::MAX_DELAY), and not at all while the module is off or the checker is stopped.
 *
 * What never happens: a request from a page view, a save or an activation; a request without the gates above; a request on a transport that cannot pin the
 * connection (the run does not start); sending credentials, cookies or a Referer; waiting with sleep().
 */
final class Worker {

	/**
	 * The address of the transport probe: nothing is asked of it, it only lets the transport say what it cannot do.
	 */
	private const PROBE = 'https://www.example.com/';

	/**
	 * Creates the worker.
	 *
	 * @param Store        $config   The stored configuration.
	 * @param Store        $queue    The stored queue.
	 * @param Store        $results  The stored history.
	 * @param Store        $rates    The stored host rates.
	 * @param RobotsGate   $robots   The robots gate.
	 * @param SourceReader $sources  The reader of source posts.
	 * @param Fetcher      $fetcher  The safe fetcher.
	 * @param Scheduler    $schedule The scheduler of the run.
	 * @param Context      $context  The time and the random source.
	 * @param Rights       $rights   Who may do what, for the person a candidate belongs to.
	 *
	 * @phpstan-param Store<Config>      $config
	 * @phpstan-param Store<QueueState>  $queue
	 * @phpstan-param Store<ResultState> $results
	 * @phpstan-param Store<RateState>   $rates
	 */
	public function __construct(
		private readonly Store $config,
		private readonly Store $queue,
		private readonly Store $results,
		private readonly Store $rates,
		private readonly RobotsGate $robots,
		private readonly SourceReader $sources,
		private readonly Fetcher $fetcher,
		private readonly Scheduler $schedule,
		private readonly Context $context,
		private readonly Rights $rights,
	) {
	}

	/**
	 * The callback of the cron event: one run, and the next one asked for when work is left. Nothing runs while the module is off, and the event is cleared
	 * then, so a switched-off module leaves no schedule behind.
	 */
	public function tick(): void {
		$config = $this->config->read()['document'];

		if ( ! $config instanceof Config || ! $config->enabled ) {
			$this->schedule->clear();

			return;
		}

		$this->run();
	}

	/**
	 * One run: the schedule's tick and "process now" are this same method.
	 */
	public function run(): Result {
		$result = null;

		try {
			$result = $this->execute();

			return $result;
		} finally {
			// A run that could not even start (this server cannot make a safe request, a stored value cannot be used) or that threw is not asked for again at
			// the usual pace: that would be a run every few seconds that does nothing. It is asked for again slowly, so the checker takes up again by itself
			// when the cause is gone.
			$this->rearm( null === $result || in_array( $result->code, array( Result::UNAVAILABLE, Result::BLOCKED, Result::FAILED ), true ) );
		}
	}

	/**
	 * Why this server cannot make a safe request at all, an empty text when it can. Nothing is sent to find out.
	 */
	public function unsupported(): string {
		$probe = Target::parse( self::PROBE );

		return is_string( $probe ) ? Reason::REASON_UNSUPPORTED_TRANSPORT : $this->fetcher->unsupported( Fetch::head( $probe, 1 ) );
	}

	/**
	 * The run itself (see the class comment).
	 */
	private function execute(): Result {
		$now    = $this->context->now();
		$config = $this->config->read()['document'];

		if ( ! $config instanceof Config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( ! $config->enabled ) {
			return new Result( Result::DISABLED );
		}

		$problem = $this->unsupported();

		if ( '' !== $problem ) {
			return new Result( Result::UNAVAILABLE, $problem );
		}

		$token   = $this->context->random( 16 );
		$claimed = $this->claim( $token, $now, $config );

		if ( $claimed instanceof Result ) {
			return $claimed;
		}

		$budget = new Budget( $now );
		$stats  = array(
			'requests'  => 0,
			'robots'    => 0,
			'finished'  => 0,
			'retried'   => 0,
			'deferred'  => 0,
			'discarded' => 0,
		);
		$stop   = 'steps';

		try {
			for ( $steps = 0; $steps < Limits::TICK_STEPS; ++$steps ) {
				if ( ! $budget->can_start( $this->context->now() ) ) {
					$stop = 'budget';

					break;
				}

				$stop = $this->step( $token, $config, $budget, $stats );

				if ( 'continue' !== $stop ) {
					break;
				}

				$stop = 'steps';
			}
		} finally {
			// The queue is given back whatever happened; a lease that was taken over is not touched (release_run() answers null for it).
			$this->queue->update( static fn ( QueueState $queue ): ?QueueState => $queue->release_run( $token ) );
		}

		$queue    = $this->queue->read()['document'];
		$revision = $queue instanceof QueueState ? $queue->revision : 0;
		$data     = $stats + array( 'pending' => $queue instanceof QueueState ? $queue->pending() : 0 );
		$worked   = $stats['requests'] + $stats['finished'] + $stats['deferred'] + $stats['discarded'];

		// A queue change that was not stored ends the run with a failure that is visible. The counters above count only what was stored, the candidate that could not be settled is still in the stored
		// queue, and the next run is asked for slowly (run()), never at the pace of a run that works.
		if ( 'unsaved' === $stop ) {
			return new Result( Result::FAILED, 'queue_not_saved', $revision, $data );
		}

		if ( 0 === $worked ) {
			return new Result( Result::NOTHING, $stop, $revision, $data );
		}

		return new Result( Result::OK, 'steps' === $stop ? '' : $stop, $revision, $data );
	}

	/**
	 * Takes the queue for this run: brings it to the epoch of the configuration first (a switch ends every lease of the older epoch), then claims.
	 *
	 * @param string $token  The token of the run.
	 * @param int    $now    The Unix time.
	 * @param Config $config The configuration this run works under.
	 * @return Result|true The answer that says why nothing was taken, or true when the run owns the queue.
	 */
	private function claim( string $token, int $now, Config $config ): Result|bool {
		$refused = false;
		$done    = $this->queue->update(
			static function ( QueueState $queue ) use ( $token, $now, $config, &$refused ): ?QueueState {
				// The epoch only moves forward: a queue that is already under a newer epoch belongs to a newer configuration; this run takes nothing.
				if ( $queue->epoch > $config->epoch ) {
					$refused = true;

					return null;
				}

				$refused = false;
				$synced  = $queue->with_epoch( $config->epoch );

				return $synced->claim_run( $token, $now ) ?? ( $synced === $queue ? null : $synced );
			}
		);

		if ( $refused ) {
			return new Result( Result::NOTHING, 'changed' );
		}

		if ( Store::BLOCKED === $done['status'] ) {
			return new Result( Result::BLOCKED, 'queue' );
		}

		if ( Store::CONFLICT === $done['status'] ) {
			return new Result( Result::BUSY );
		}

		$queue = $done['document'];

		if ( ! Store::settled( $done['status'] ) || ! $queue instanceof QueueState ) {
			return new Result( Result::FAILED, 'queue' );
		}

		if ( ! $queue->owns( $token ) ) {
			$why = $queue->block( $now );

			return new Result( Result::NOTHING, '' === $why ? 'busy' : $why, $queue->revision );
		}

		return true;
	}

	/**
	 * One step: gates, the next candidate, its one piece of work.
	 *
	 * @param string             $token  The token of the run.
	 * @param Config             $config The configuration the run works under.
	 * @param Budget             $budget What the run may still spend.
	 * @param array<string, int> $stats  The counters of the run.
	 * @return string "continue", "idle" (nothing is due or every host is closed), "lost" (the run no longer owns the queue, or the configuration changed), "unsaved" (the queue change that settles the candidate was not stored) or "stopped" (the checker was stopped).
	 */
	private function step( string $token, Config $config, Budget $budget, array &$stats ): string {
		if ( '' !== $this->held( $token, $config ) ) {
			return 'lost';
		}

		$now   = $this->context->now();
		$rates = $this->rates->read()['document'];

		if ( ! $rates instanceof RateState ) {
			return $this->halt( 'store_blocked' );
		}

		$ready  = static fn ( string $host ): bool => $rates->ready( $host, $now );
		$picked = null;
		$done   = $this->queue->update(
			static function ( QueueState $queue ) use ( $token, $now, $ready, &$picked ): ?QueueState {
				$next   = $queue->begin( $token, $now, $ready );
				$picked = null === $next ? null : $next->in_flight();

				return $next;
			}
		);

		if ( ! Store::settled( $done['status'] ) ) {
			return 'lost';
		}

		return null === $picked ? 'idle' : $this->work( $token, $config, $picked, $budget, $stats );
	}

	/**
	 * Does one piece of work for the candidate the run has taken.
	 *
	 * @param string               $token  The token of the run.
	 * @param Config               $config The configuration the run works under.
	 * @param array<string, mixed> $item   The candidate.
	 * @param Budget               $budget What the run may still spend.
	 * @param array<string, int>   $stats  The counters of the run.
	 */
	private function work( string $token, Config $config, array $item, Budget $budget, array &$stats ): string {
		$now = $this->context->now();

		if ( ! $this->may_work( $item ) ) {
			return $this->discard( $token, $item, $stats );
		}

		$scan      = $this->sources->read( $item['p'] );
		$candidate = $scan->ok() && $scan->hash === $item['sh'] ? ( $scan->candidates[ $item['k'] ] ?? null ) : null;

		if ( null === $candidate ) {
			return $this->discard( $token, $item, $stats );
		}

		$chain  = $item['x'];
		$hops   = null === $chain ? array() : $chain['h'];
		$target = null === $chain ? $candidate->target : Target::parse( $chain['u'] );

		if ( is_string( $target ) ) {
			return $this->finish( $token, $item, $candidate, Reason::NOT_CHECKED, $target, 0, $hops, '', $stats );
		}

		if ( null === $chain && QueueState::FROM_RECHECK !== $item['i'] ) {
			$reused = $this->reuse( $token, $item, $candidate, $now, $stats );

			if ( null !== $reused ) {
				return $reused;
			}
		}

		$unsupported = $this->fetcher->unsupported( Fetch::head( $target, 1 ) );

		if ( '' !== $unsupported ) {
			$pair = StatusJudge::from_error( $unsupported );

			return $this->finish( $token, $item, $candidate, $pair['category'], $pair['reason'], 0, $hops, '', $stats );
		}

		$gate = $this->robots->check( $target, $now );

		switch ( $gate['status'] ) {
			case RobotsGate::BLOCKED:
				return $this->halt( 'store_blocked' );

			case RobotsGate::BLOCK:
				return $this->finish( $token, $item, $candidate, Reason::NOT_CHECKED, $gate['word'], 0, $hops, '', $stats );

			case RobotsGate::STOP:
				return Reason::is_retryable( Reason::NOT_CHECKED, $gate['word'] )
					? $this->retry( $token, $item, $candidate, Reason::NOT_CHECKED, $gate['word'], 0, null, $gate['until'], $hops, $target, $stats )
					: $this->finish( $token, $item, $candidate, Reason::NOT_CHECKED, $gate['word'], 0, $hops, '', $stats );

			case RobotsGate::FETCH:
				return $this->robots_step( $token, $config, $item, $candidate, $target, $gate, $budget, $stats );
		}

		return $this->status_step( $token, $config, $item, $candidate, $target, $hops, $gate['delay'], $budget, $stats );
	}

	/**
	 * Makes one request for the robots file (or the next hop of its redirects) that the address waits for.
	 *
	 * @param string               $token     The token of the run.
	 * @param Config               $config    The configuration the run works under.
	 * @param array<string, mixed> $item      The candidate.
	 * @param Candidate            $candidate The link.
	 * @param Target               $target    The address that waits for the robots file.
	 * @param array<string, mixed> $gate      The answer of RobotsGate::check() (FETCH).
	 * @param Budget               $budget    What the run may still spend.
	 * @param array<string, int>   $stats     The counters of the run.
	 */
	private function robots_step( string $token, Config $config, array $item, Candidate $candidate, Target $target, array $gate, Budget $budget, array &$stats ): string {
		$url = Target::parse( (string) $gate['url'] );

		if ( is_string( $url ) ) {
			return $this->finish( $token, $item, $candidate, Reason::NOT_CHECKED, Reason::REASON_ROBOTS_REDIRECT, 0, array(), '', $stats );
		}

		$ready = $this->prepare( $token, $config, $item, $url->host, $config->gap );

		if ( true !== $ready['ok'] ) {
			return $this->not_ready( $token, $item, $ready, $stats );
		}

		$budget->spend();
		++$stats['requests'];
		++$stats['robots'];

		$response = $this->fetcher->fetch( Fetch::robots( $url, $budget->timeout( $this->context->now() ) ) );
		$end      = $this->context->now();

		$this->release( $url->host, $token, $config->gap, $this->wait_after( $response ) );

		if ( ! $this->owns( $token, $item ) ) {
			return 'lost';
		}

		$absorbed = $this->robots->absorb( $target->origin(), $url, $gate['hops'], $response, $end );

		if ( 'blocked' === $absorbed['outcome'] ) {
			return $this->halt( 'store_blocked' );
		}

		if ( 'abort' === $absorbed['outcome'] ) {
			$next = $this->finish( $token, $item, $candidate, Reason::NOT_CHECKED, $absorbed['word'], 0, array(), '', $stats );

			return Reason::REASON_PIN_FAILED === $absorbed['word'] ? $this->halt( Reason::REASON_PIN_FAILED ) : $next;
		}

		// The answer (or the next hop) is in the library: the candidate waits for its next step, due at once; its host decides when that is.
		return $this->defer( $token, $item, array( 'n' => $end ), false, $stats );
	}

	/**
	 * Makes one status request for the address and settles what it learned.
	 *
	 * @param string                                    $token     The token of the run.
	 * @param Config                                    $config    The configuration the run works under.
	 * @param array<string, mixed>                      $item      The candidate.
	 * @param Candidate                                 $candidate The link.
	 * @param Target                                    $target    The address to ask about now (the link, or a hop of its redirect chain).
	 * @param list<array{0: int, 1: string, 2: string}> $hops      The requests of the chain so far.
	 * @param int                                       $delay     The crawl delay of the robots rules (a product extension), 0 for none.
	 * @param Budget                                    $budget    What the run may still spend.
	 * @param array<string, int>                        $stats     The counters of the run.
	 */
	private function status_step( string $token, Config $config, array $item, Candidate $candidate, Target $target, array $hops, int $delay, Budget $budget, array &$stats ): string {
		$gap   = max( $config->gap, min( Limits::CRAWL_DELAY_MAX, $delay ) );
		$ready = $this->prepare( $token, $config, $item, $target->host, $gap );

		if ( true !== $ready['ok'] ) {
			return $this->not_ready( $token, $item, $ready, $stats );
		}

		$budget->spend();
		++$stats['requests'];

		$timeout  = $budget->timeout( $this->context->now() );
		$response = $this->fetcher->fetch( 'G' === $item['m'] ? Fetch::status_get( $target, $timeout ) : Fetch::head( $target, $timeout ) );

		$this->release( $target->host, $token, $gap, $this->wait_after( $response ) );

		if ( ! $this->owns( $token, $item ) ) {
			return 'lost';
		}

		return $this->apply( $token, $item, $candidate, $target, $hops, $response, $stats );
	}

	/**
	 * Settles the answer of a status request: a retry, the GET fallback, the next hop of a redirect chain or the result.
	 *
	 * @param string                                    $token     The token of the run.
	 * @param array<string, mixed>                      $item      The candidate.
	 * @param Candidate                                 $candidate The link.
	 * @param Target                                    $target    The address that was asked.
	 * @param list<array{0: int, 1: string, 2: string}> $hops      The requests of the chain before this one.
	 * @param FetchResponse                             $response  The answer.
	 * @param array<string, int>                        $stats     The counters of the run.
	 */
	private function apply( string $token, array $item, Candidate $candidate, Target $target, array $hops, FetchResponse $response, array &$stats ): string {
		$now = $this->context->now();

		if ( '' !== $response->error ) {
			$pair = StatusJudge::from_error( $response->error );
			$next = Reason::is_retryable( $pair['category'], $pair['reason'] )
				? $this->retry( $token, $item, $candidate, $pair['category'], $pair['reason'], 0, null, 0, $hops, $target, $stats )
				: $this->finish( $token, $item, $candidate, $pair['category'], $pair['reason'], 0, $hops, '', $stats );

			return Reason::REASON_PIN_FAILED === $response->error ? $this->halt( Reason::REASON_PIN_FAILED ) : $next;
		}

		$status = $response->status;

		// HEAD first; GET only when the server says it does not support HEAD, and only for the same address (a 403 to a HEAD is a 403).
		if ( 'H' === $item['m'] && StatusJudge::needs_get( $status ) ) {
			return $this->defer(
				$token,
				$item,
				array(
					'm' => 'G',
					'n' => $now,
				),
				false,
				$stats
			);
		}

		if ( StatusJudge::is_redirect( $status ) ) {
			return $this->follow( $token, $item, $candidate, $target, $hops, $response, $stats );
		}

		$pair  = StatusJudge::classify( $status );
		$final = array() === $hops ? '' : $target->redacted();
		$chain = array() === $hops ? array() : array_merge( $hops, array( self::hop( $status, $target ) ) );

		if ( Reason::is_retryable( $pair['category'], $pair['reason'] ) ) {
			return $this->retry( $token, $item, $candidate, $pair['category'], $pair['reason'], $status, $response->retry_after, 0, $hops, $target, $stats );
		}

		if ( Reason::OK === $pair['category'] && array() !== $hops ) {
			return $this->finish( $token, $item, $candidate, Reason::REDIRECT, Reason::REASON_REDIRECTED, $status, $chain, $final, $stats );
		}

		return $this->finish( $token, $item, $candidate, $pair['category'], $pair['reason'], $status, $chain, $final, $stats );
	}

	/**
	 * Handles a redirect answer: the next hop is judged (an address like any other, never a loop, at most Limits::HOPS redirects) and becomes the next
	 * request of the candidate; a hop that cannot be followed ends the chain as "not checked" with its own word.
	 *
	 * @param string                                    $token     The token of the run.
	 * @param array<string, mixed>                      $item      The candidate.
	 * @param Candidate                                 $candidate The link.
	 * @param Target                                    $target    The address that answered.
	 * @param list<array{0: int, 1: string, 2: string}> $hops      The requests of the chain before this one.
	 * @param FetchResponse                             $response  The answer.
	 * @param array<string, int>                        $stats     The counters of the run.
	 */
	private function follow( string $token, array $item, Candidate $candidate, Target $target, array $hops, FetchResponse $response, array &$stats ): string {
		$now    = $this->context->now();
		$hops[] = self::hop( $response->status, $target );
		$next   = StatusJudge::next_hop( (string) $response->location, $target, $hops );

		if ( is_string( $next ) ) {
			return $this->finish( $token, $item, $candidate, Reason::NOT_CHECKED, $next, $response->status, $hops, '', $stats );
		}

		$queue = $this->queue->read()['document'];

		// The chain is kept in the queue between runs. When Limits::CHAINS_IN_PROGRESS candidates hold one already, this one starts again later instead.
		if ( null === $item['x'] && $queue instanceof QueueState && ! $queue->can_chain() ) {
			return $this->defer( $token, $item, array( 'n' => $now + Limits::TICK_DELAY ), false, $stats );
		}

		return $this->defer(
			$token,
			$item,
			array(
				'x' => array(
					'u' => $next->url(),
					'h' => $hops,
				),
				'h' => $next->host,
				'm' => 'H',
				'n' => $now,
			),
			false,
			$stats
		);
	}

	/**
	 * Answers a candidate from a recent result for the same address, without asking the other server again.
	 *
	 * @param string               $token     The token of the run.
	 * @param array<string, mixed> $item      The candidate.
	 * @param Candidate            $candidate The link.
	 * @param int                  $now       The Unix time.
	 * @param array<string, int>   $stats     The counters of the run.
	 * @return string|null "continue" (or another step word) when it was answered, null when there is nothing to reuse.
	 */
	private function reuse( string $token, array $item, Candidate $candidate, int $now, array &$stats ): ?string {
		$history = $this->results->read()['document'];
		$row     = $history instanceof ResultState ? $history->reusable( $item['k'], $now ) : null;

		if ( null === $row ) {
			return null;
		}

		$copy = ResultState::make_row( $item['p'], $item['k'], $candidate->target->url(), $candidate->target->fragment, $item['sh'], $candidate->internal, $row['cl'], $row['rs'], $row['st'], $row['at'], $row['ch'], $row['fu'] );

		return $this->settle_row( $token, $item, $copy, $now, $stats );
	}

	/**
	 * Records a final result for the candidate and takes it out of the queue.
	 *
	 * @param string                                    $token     The token of the run.
	 * @param array<string, mixed>                      $item      The candidate.
	 * @param Candidate                                 $candidate The link.
	 * @param string                                    $category  The category of Reason.
	 * @param string                                    $reason    The fixed word of Reason.
	 * @param int                                       $status    The HTTP status that decided it, 0 for none.
	 * @param list<array{0: int, 1: string, 2: string}> $hops      The requests of the redirect chain, empty for none.
	 * @param string                                    $final_url The final address of a chain for display, an empty text for none.
	 * @param array<string, int>                        $stats     The counters of the run.
	 */
	private function finish( string $token, array $item, Candidate $candidate, string $category, string $reason, int $status, array $hops, string $final_url, array &$stats ): string {
		$now = $this->context->now();
		$row = ResultState::make_row( $item['p'], $item['k'], $candidate->target->url(), $candidate->target->fragment, $item['sh'], $candidate->internal, $category, $reason, $status, $now, $hops, $final_url );

		return $this->settle_row( $token, $item, $row, $now, $stats );
	}

	/**
	 * Writes a result row (history first) and settles the queue (second), only while the run still owns the candidate.
	 *
	 * @param string               $token The token of the run.
	 * @param array<string, mixed> $item  The candidate.
	 * @param array<string, mixed> $row   The row of the result.
	 * @param int                  $now   The Unix time.
	 * @param array<string, int>   $stats The counters of the run.
	 */
	private function settle_row( string $token, array $item, array $row, int $now, array &$stats ): string {
		if ( ! $this->owns( $token, $item ) ) {
			return 'lost';
		}

		$outcome = '';
		$written = $this->results->update(
			static function ( ResultState $history ) use ( $row, $now, &$outcome ): ?ResultState {
				$answer  = $history->with_row( $row, $now );
				$outcome = $answer['outcome'];

				return ResultState::FULL === $outcome ? null : $answer['state'];
			}
		);

		if ( Store::BLOCKED === $written['status'] ) {
			return $this->halt( 'store_blocked' );
		}

		// A history that cannot take the result (every row ignored, or the stored text at its limit) stops the checker with a visible word: nothing is dropped.
		if ( Store::TOO_LARGE === $written['status'] || ResultState::FULL === $outcome ) {
			return $this->halt( 'results_full' );
		}

		// A result that was not stored (a refused write, a lost race) is a failure of the run, not a lost lease: the candidate stays in the queue and nothing is counted.
		if ( ! Store::settled( $written['status'] ) ) {
			return 'unsaved';
		}

		$taken = false;
		$done  = $this->queue->update(
			static function ( QueueState $queue ) use ( $token, $item, &$taken ): ?QueueState {
				$next  = $queue->settle_done( $token, $item['p'], $item['k'] );
				$taken = null !== $next;

				return $next;
			}
		);

		if ( ! $taken ) {
			return 'lost';
		}

		// The callback only said what the new queue would be; the candidate is finished when the store says that queue was written.
		if ( ! Store::settled( $done['status'] ) ) {
			return 'unsaved';
		}

		++$stats['finished'];

		return 'continue';
	}

	/**
	 * Handles a failure that may pass: the candidate waits (with the backoff, or until the stop that caused it ends) and its tries are counted; when the
	 * retries are used up the failure itself is recorded as the result (never as a broken link).
	 *
	 * @param string                                    $token       The token of the run.
	 * @param array<string, mixed>                      $item        The candidate.
	 * @param Candidate                                 $candidate   The link.
	 * @param string                                    $category    The category of the failure.
	 * @param string                                    $reason      The fixed word of the failure.
	 * @param int                                       $status      The HTTP status, 0 for none.
	 * @param int|null                                  $retry_after The seconds the server asked to wait.
	 * @param int                                       $until       The earliest Unix time the cause stops holding (a robots answer), 0 for none.
	 * @param list<array{0: int, 1: string, 2: string}> $hops        The requests of the chain before this one.
	 * @param Target                                    $target      The address that was asked.
	 * @param array<string, int>                        $stats       The counters of the run.
	 */
	private function retry( string $token, array $item, Candidate $candidate, string $category, string $reason, int $status, ?int $retry_after, int $until, array $hops, Target $target, array &$stats ): string {
		$failures = $item['a'] + 1;

		if ( Backoff::exhausted( $failures ) ) {
			$chain = array() === $hops ? array() : array_merge( $hops, array( self::hop( $status, $target ) ) );

			return $this->finish( $token, $item, $candidate, $category, $reason, $status, $chain, array() === $hops ? '' : $target->redacted(), $stats );
		}

		$now = $this->context->now();
		$due = max( $now + Backoff::delay( $failures, $retry_after ), $until );

		return $this->defer(
			$token,
			$item,
			array(
				'a' => $failures,
				'n' => $due,
				'c' => $reason,
			),
			true,
			$stats
		);
	}

	/**
	 * Sets a candidate aside (its fields change, the lease on it ends).
	 *
	 * @param string               $token   The token of the run.
	 * @param array<string, mixed> $item    The candidate.
	 * @param array<string, mixed> $changes The new values of some of a, n, c, m, x, h.
	 * @param bool                 $retry   Whether this is a retry after a failure (counted).
	 * @param array<string, int>   $stats   The counters of the run.
	 */
	private function defer( string $token, array $item, array $changes, bool $retry, array &$stats ): string {
		$taken = false;
		$done  = $this->queue->update(
			static function ( QueueState $queue ) use ( $token, $item, $changes, $retry, &$taken ): ?QueueState {
				$next  = $queue->settle_defer( $token, $item['p'], $item['k'], $changes, $retry );
				$taken = null !== $next;

				return $next;
			}
		);

		if ( ! $taken ) {
			return 'lost';
		}

		// The callback only said what the new queue would be; the candidate is set aside when the store says that queue was written.
		if ( ! Store::settled( $done['status'] ) ) {
			return 'unsaved';
		}

		++$stats['deferred'];
		$stats['retried'] += $retry ? 1 : 0;

		return 'continue';
	}

	/**
	 * Takes a candidate out of the queue without a result: its source changed or is gone, or its person may no longer work on it.
	 *
	 * @param string               $token The token of the run.
	 * @param array<string, mixed> $item  The candidate.
	 * @param array<string, int>   $stats The counters of the run.
	 */
	private function discard( string $token, array $item, array &$stats ): string {
		$taken = false;
		$done  = $this->queue->update(
			static function ( QueueState $queue ) use ( $token, $item, &$taken ): ?QueueState {
				$next  = $queue->settle_discard( $token, $item['p'], $item['k'] );
				$taken = null !== $next;

				return $next;
			}
		);

		if ( ! $taken ) {
			return 'lost';
		}

		// The callback only said what the new queue would be; the candidate is discarded when the store says that queue was written.
		if ( ! Store::settled( $done['status'] ) ) {
			return 'unsaved';
		}

		++$stats['discarded'];

		return 'continue';
	}

	/**
	 * Stops the checker with a fixed word: the run loses its lease, nothing more is sent, the candidates stay until a person resumes.
	 *
	 * @param string $code The fixed word.
	 */
	private function halt( string $code ): string {
		$now = $this->context->now();

		$this->queue->update( static fn ( QueueState $queue ): QueueState => $queue->with_halt( $code, $now ) );

		return 'stopped';
	}

	/**
	 * The gates before a request, in this order: the person may still work on the source, the configuration is the one the run started under, the run still
	 * owns the queue and its lease names this candidate, and the host can take a request now (its rate state is taken last).
	 *
	 * @param string               $token  The token of the run.
	 * @param Config               $config The configuration the run works under.
	 * @param array<string, mixed> $item   The candidate.
	 * @param string               $host   The host the request goes to.
	 * @param int                  $gap    The gap after this request, in seconds.
	 * @return array{ok: bool, why: string, wait: int} "ok", or why not: "forbidden", "lost" or "wait" with the seconds to wait.
	 */
	private function prepare( string $token, Config $config, array $item, string $host, int $gap ): array {
		if ( ! $this->may_work( $item ) ) {
			return self::verdict( false, 'forbidden' );
		}

		if ( '' !== $this->held( $token, $config ) || ! $this->owns( $token, $item ) ) {
			return self::verdict( false, 'lost' );
		}

		$now  = $this->context->now();
		$won  = false;
		$wait = 0;
		$done = $this->rates->update(
			static function ( RateState $rates ) use ( $host, $now, $gap, $token, &$won, &$wait ): ?RateState {
				$next = $rates->acquire( $host, $now, $gap, $token );
				$won  = null !== $next;
				$wait = $rates->wait( $host, $now );

				return $next;
			}
		);

		if ( Store::BLOCKED === $done['status'] ) {
			return self::verdict( false, 'blocked' );
		}

		if ( ! $won || ! Store::settled( $done['status'] ) ) {
			return self::verdict( false, 'wait', max( 1, $wait, Limits::MIN_DELAY ) );
		}

		return self::verdict( true );
	}

	/**
	 * What to do with a candidate whose request could not start.
	 *
	 * @param string                                  $token The token of the run.
	 * @param array<string, mixed>                    $item  The candidate.
	 * @param array{ok: bool, why: string, wait: int} $ready What prepare() answered.
	 * @param array<string, int>                      $stats The counters of the run.
	 */
	private function not_ready( string $token, array $item, array $ready, array &$stats ): string {
		return match ( $ready['why'] ) {
			'forbidden' => $this->discard( $token, $item, $stats ),
			'blocked' => $this->halt( 'store_blocked' ),
			'wait' => $this->defer( $token, $item, array( 'n' => $this->context->now() + $ready['wait'] ), false, $stats ),
			default => 'lost',
		};
	}

	/**
	 * Gives the host back after a request.
	 *
	 * @param string $host  The host.
	 * @param string $token The token of the run.
	 * @param int    $gap   The gap in seconds.
	 * @param int    $extra The extra seconds to wait.
	 */
	private function release( string $host, string $token, int $gap, int $extra ): void {
		$now = $this->context->now();

		$this->rates->update( static fn ( RateState $rates ): ?RateState => $rates->release( $host, $token, $now, $gap, $extra ) );
	}

	/**
	 * The extra seconds a host must rest after this answer: the Retry-After of a 429 or a 503, bounded.
	 *
	 * @param FetchResponse $response The answer.
	 */
	private function wait_after( FetchResponse $response ): int {
		return ( 429 === $response->status || 503 === $response->status ) && null !== $response->retry_after ? min( Limits::RETRY_AFTER_CAP, max( 0, $response->retry_after ) ) : 0;
	}

	/**
	 * Whether the person a candidate belongs to may still work on its source, now.
	 *
	 * @param array<string, mixed> $item The candidate.
	 */
	private function may_work( array $item ): bool {
		return $this->rights->post( $item['o'], $item['p'] ) && ( QueueState::FROM_SCAN !== $item['i'] || $this->rights->site( $item['o'] ) );
	}

	/**
	 * Whether the configuration is still the one the run started under and the run still owns the queue; the lease is renewed when little of it is left.
	 *
	 * @param string $token  The token of the run.
	 * @param Config $config The configuration the run works under.
	 * @return string An empty text when it may go on, "lost" otherwise.
	 */
	private function held( string $token, Config $config ): string {
		$now_config = $this->config->read()['document'];

		if ( ! $now_config instanceof Config || ! $now_config->enabled || $now_config->epoch !== $config->epoch ) {
			return 'lost';
		}

		$now  = $this->context->now();
		$kept = false;
		$done = $this->queue->update(
			static function ( QueueState $queue ) use ( $token, $now, &$kept ): ?QueueState {
				$held = $queue->held( $token, $now );
				$kept = null !== $held;

				return $held === $queue ? null : $held;
			}
		);

		return $kept && Store::settled( $done['status'] ) ? '' : 'lost';
	}

	/**
	 * Whether the run still owns the candidate it works on (read from the stored row).
	 *
	 * @param string               $token The token of the run.
	 * @param array<string, mixed> $item  The candidate.
	 */
	private function owns( string $token, array $item ): bool {
		$queue = $this->queue->read()['document'];

		return $queue instanceof QueueState && $queue->owns_item( $token, $item['p'], $item['k'] );
	}

	/**
	 * Asks for the next run when work is left and nothing stops it: at the time the earliest candidate and its host are ready, within the bounds.
	 *
	 * @param bool $slow Whether the last run could not make progress for a reason that is not about time: the next run is then asked for after the longest wait.
	 */
	private function rearm( bool $slow = false ): void {
		$config = $this->config->read()['document'];

		if ( ! $config instanceof Config || ! $config->enabled ) {
			return;
		}

		$queue = $this->queue->read()['document'];
		$rates = $this->rates->read()['document'];

		if ( ! $queue instanceof QueueState || array() === $queue->items || null !== $queue->halt ) {
			return;
		}

		$now  = $this->context->now();
		$when = null;

		foreach ( $queue->items as $item ) {
			$at   = max( $item['n'], $rates instanceof RateState ? $rates->ready_at( $item['h'], $now ) : $now );
			$when = null === $when ? $at : min( $when, $at );
		}

		$until = max( $when ?? $now, null !== $queue->run ? $queue->run['u'] : 0 );

		if ( $slow ) {
			$until = max( $until, $now + Limits::MAX_DELAY );
		}

		$this->schedule->schedule( max( Limits::MIN_DELAY, min( Limits::MAX_DELAY, $until - $now ) ) );
	}

	/**
	 * One request of a redirect chain as it is stored: the status, the address for display (a secret query left out, cut to Limits::HOP_URL_CHARS
	 * characters) and the key of the address.
	 *
	 * @param int    $status The HTTP status.
	 * @param Target $target The address that was asked.
	 * @return array{0: int, 1: string, 2: string}
	 */
	private static function hop( int $status, Target $target ): array {
		return array( max( 0, min( 599, $status ) ), mb_substr( $target->redacted(), 0, Limits::HOP_URL_CHARS, 'UTF-8' ), $target->key() );
	}

	/**
	 * A verdict of prepare().
	 *
	 * @param bool   $ok   Whether the request may start.
	 * @param string $why  Why not.
	 * @param int    $wait Seconds to wait.
	 * @return array{ok: bool, why: string, wait: int}
	 */
	private static function verdict( bool $ok, string $why = '', int $wait = 0 ): array {
		return array(
			'ok'   => $ok,
			'why'  => $why,
			'wait' => $wait,
		);
	}
}
