<?php
/**
 * The queue handler of the live (HTTP) phase of the site audit.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use Closure;
use MagneroSEO\Domain\Analysis\Audit\IgnoreList;
use MagneroSEO\Domain\Crawler\Budget as NetBudget;
use MagneroSEO\Domain\Crawler\RobotsRules;
use MagneroSEO\Domain\Crawler\Target;
use MagneroSEO\Domain\Diagnostics\Config;
use MagneroSEO\Domain\Diagnostics\Consistency;
use MagneroSEO\Domain\Diagnostics\Finding;
use MagneroSEO\Domain\Diagnostics\Limits;
use MagneroSEO\Domain\Diagnostics\LiveState;
use MagneroSEO\Domain\Diagnostics\LiveSummary;
use MagneroSEO\Domain\Diagnostics\Membership;
use MagneroSEO\Domain\Diagnostics\Observation;
use MagneroSEO\Domain\Diagnostics\Results;
use MagneroSEO\Domain\Diagnostics\RulesDocument;
use MagneroSEO\Domain\Diagnostics\SitemapReader;
use MagneroSEO\Domain\Diagnostics\Status;
use MagneroSEO\Domain\Diagnostics\VirtualRules;
use MagneroSEO\Infrastructure\Queue\Batch;
use MagneroSEO\Infrastructure\Queue\Budget;
use MagneroSEO\Infrastructure\Queue\Handler;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\WordPress\Analysis\AuditService;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Crawler\PostWalker;
use MagneroSEO\Infrastructure\WordPress\Crawler\Rights;
use MagneroSEO\Infrastructure\WordPress\Crawler\Store;
use WP_Post;

/**
 * The live phase of the audit (ANA-06): what the site REALLY serves, observed with real requests to the same site, one bounded tick at a time, as a job of the shared queue
 * (the same job document, the same lock, the same cron event and the same runner as the content analysis, the link scan and the stored audit: no second scheduler). It exists
 * only after somebody with the site permission starts it explicitly (a manual run: opening a screen, a status or a history never starts it), and only while the module is on and
 * the explicit opt-in to requests is on.
 *
 * A run goes through stages, and the stored position (LiveState) is the truth: the checkpoint of the queue only mirrors it.
 *
 *  1. robots: one request for the robots.txt at the root of the home origin (Probes::robots());
 *  2. sitemap and scan: the general sitemap index, then its child files, a few per tick, reduced to digests (Membership); the news and video indexes are checked after them. No
 *     claim that a page is absent from the sitemap is made unless every child file was scanned without a gap;
 *  3. objects: the published, password free posts of the types the product manages, in ID order, 25 planned per tick (a bounded keyset walk of IDs: no content, no meta, no
 *     cache priming), each observed with a request for its own address (Observer::page()), compared with the typed decision of the product (Consistency) and recorded;
 *  4. retries: an object whose request failed in a way that may pass (a timeout, a connection problem, a 429, a 5xx) is tried again later, at most three attempts in all, and is
 *     then reported as inconclusive: never as a pass and never as an absence.
 *
 * Every tick: at most five requests (every hop of a redirect, every retry counts), at most twenty seconds, one request start per two seconds to the origin through the shared host
 * rate, one network lease; no sleep: a closed host or a held lease ends the tick (the next tick tries again, at most Limits::WAIT_STAGES ticks in a row). The person who started the
 * job must still hold the site permission at the start of every tick and, for every object, the right to edit it before every request; the object is read again and must still be
 * public. A switch of the module or of the opt-in ends the run (its observations stay as history and are never read as current). A tick that is replayed after a crash resumes
 * from the stored position and counts nothing twice. A request that was in flight when the run was cancelled or a lease ended is not undone (at-least-once).
 *
 * The stored position moves only after what the step observed is stored. A step whose results or sitemap digests were not stored (the store answered FAILED, CONFLICT or TOO_LARGE) fails the batch
 * ("results_not_saved", "members_not_saved"), the shared runner repeats it after its wait and ends the job with that word after the third failure, and the repeat does the same work again without
 * counting a file or an object twice (a file that could not be used is kept by its place in the index, a finding about the sitemap as a whole is worked out again, never added to). A sitemap scan is
 * called complete only when the digests of every file the index named are recorded (Membership::covers()).
 *
 * Counters of the job: observed, skipped, ignored, attention, inconclusive, unavailable, requests, retried. The "processed" count of the job counts objects only.
 */
final class LiveHandler implements Handler {

	public const TYPE = 'site-audit-live';

	/**
	 * The failures of a request that may pass: the object is tried again later.
	 */
	private const TRANSIENT = array( 'timeout', 'connection_failed', 'tls_failed', 'dns_failed', 'transport_error' );

	/**
	 * The words that end a run for good: the person or the configuration changed, or this server cannot make a pinned request.
	 */
	private const HARD = array( 'not_enabled', 'not_permitted', 'unsupported_transport', 'unsupported_proxy', 'external_blocked', 'rate_unreadable' );

	/**
	 * Creates the handler.
	 *
	 * @param Store          $config    The stored configuration.
	 * @param Store          $state     The stored live state.
	 * @param Store          $results   The stored observations.
	 * @param Store          $members   The stored sitemap digests.
	 * @param Store          $rules     The stored authored rules.
	 * @param Requester      $requester The one place that sends.
	 * @param Probes         $probes    The probes of the site as a whole.
	 * @param Observer       $observer  The observer of one page.
	 * @param ExpectedReader $expected  What the product decided about an object.
	 * @param Inventory      $inventory The sitemap endpoints.
	 * @param PostWalker     $walker    The bounded walk over the public posts.
	 * @param AuditService   $audit     The audit service (the ignore list).
	 * @param Rights         $rights    Who may do what, for the person a job belongs to.
	 * @param Context        $context   The time and the random source.
	 * @param Closure|null   $count     Returns how many posts the run will look at, null for unknown.
	 *
	 * @phpstan-param Store<Config>        $config
	 * @phpstan-param Store<LiveState>     $state
	 * @phpstan-param Store<Results>       $results
	 * @phpstan-param Store<Membership>    $members
	 * @phpstan-param Store<RulesDocument> $rules
	 * @phpstan-param (Closure(): int)|null $count
	 */
	public function __construct(
		private readonly Store $config,
		private readonly Store $state,
		private readonly Store $results,
		private readonly Store $members,
		private readonly Store $rules,
		private readonly Requester $requester,
		private readonly Probes $probes,
		private readonly Observer $observer,
		private readonly ExpectedReader $expected,
		private readonly Inventory $inventory,
		private readonly PostWalker $walker,
		private readonly AuditService $audit,
		private readonly Rights $rights,
		private readonly Context $context,
		private readonly ?Closure $count = null,
	) {
	}

	/**
	 * The job type.
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * The live phase takes no parameters.
	 *
	 * @param array<string, int|bool|string> $params Requested parameters.
	 * @return array<string, int|bool|string>|null
	 */
	public function params( array $params ): ?array {
		return array() === $params ? array() : null;
	}

	/**
	 * The first checkpoint and the number of posts the run will look at.
	 *
	 * @param array<string, int|bool|string> $params Normalised parameters.
	 * @return array{cursor: int, stage: string, total: int|null}
	 */
	public function begin( array $params ): array {
		return array(
			'cursor' => 0,
			'stage'  => LiveState::ROBOTS,
			'total'  => null === $this->count ? null : max( 0, (int) ( $this->count )() ),
		);
	}

	/**
	 * Runs one tick of the live phase.
	 *
	 * @param Job    $job    The job.
	 * @param Budget $budget What this batch may spend of the queue's own budget.
	 */
	public function process( Job $job, Budget $budget ): Batch {
		$now    = $this->context->now();
		$config = $this->config->read()['document'];
		$ignore = $this->audit->ignore_list();

		if ( ! $config instanceof Config ) {
			return Batch::failed( 'config_unreadable' );
		}

		if ( null === $ignore ) {
			return Batch::failed( 'ignore_unreadable' );
		}

		// A row that cannot be read (or is newer than this build) cannot take the observations: the run fails whole instead of observing what it could never keep.
		if ( ! $this->results->read()['document'] instanceof Results || ! $this->members->read()['document'] instanceof Membership ) {
			return Batch::failed( 'results_unreadable' );
		}

		if ( ! $config->enabled || ! $config->http ) {
			return $this->halt( $job, 'not_enabled' );
		}

		if ( ! $this->rights->site( $job->user ) ) {
			return $this->halt( $job, 'not_permitted' );
		}

		$problem = $this->requester->unsupported();

		if ( '' !== $problem ) {
			return $this->halt( $job, Status::is_word( $problem ) ? $problem : 'unsupported_transport' );
		}

		$state = $this->resume( $job, $config, $now );

		if ( 'finished' === $state ) {
			return Batch::ok( true, $job->cursor, $job->stage, 0 );
		}

		if ( ! $state instanceof LiveState || null === $state->run ) {
			return Batch::failed( 'state_unreadable' );
		}

		if ( $state->run['epoch'] !== $config->epoch ) {
			return $this->halt( $job, 'config_changed' );
		}

		$token = $this->context->random( 16 );

		if ( ! $this->requester->lease( $token ) ) {
			return $this->waiting( $job, $state );
		}

		try {
			return $this->work( $job, $state, $config, $budget, $ignore, $token, $now );
		} finally {
			$this->requester->release_lease( $token );
		}
	}

	/**
	 * Makes the run of a job the run in progress, once; the first call of a job starts it (and marks the observations of the run).
	 *
	 * @param Job    $job    The job.
	 * @param Config $config The configuration.
	 * @param int    $now    Unix time.
	 * @return LiveState|string The state with the run in progress, "finished" for a run that already ended (do not start it again), or "failed".
	 */
	private function resume( Job $job, Config $config, int $now ): LiveState|string {
		$done = $this->state->update(
			static function ( LiveState $state ) use ( $job, $config, $now ): ?LiveState {
				if ( $state->is_finished( $job->id ) || $state->is_run( $job->id ) ) {
					return null;
				}

				return $state->begin_run( $job->id, $config->epoch, $job->user, $now );
			}
		);

		if ( ! Store::settled( $done['status'] ) || ! $done['document'] instanceof LiveState ) {
			return 'failed';
		}

		if ( $done['document']->is_finished( $job->id ) ) {
			return 'finished';
		}

		if ( Store::APPLIED === $done['status'] ) {
			$this->results->update( static fn ( Results $results ): Results => $results->with_run( $job->id, $config->epoch, $now ) );
		}

		return $done['document'];
	}

	/**
	 * Ends a run for good: the run is dropped from the state (its observations stay as history) and the job fails with the word.
	 *
	 * @param Job    $job  The job.
	 * @param string $word The fixed word.
	 */
	private function halt( Job $job, string $word ): Batch {
		$this->state->update(
			static function ( LiveState $state ) use ( $job ): ?LiveState {
				return $state->is_run( $job->id ) ? $state->without_run() : null;
			}
		);

		return Batch::failed( $word );
	}

	/**
	 * A tick that could not do anything because the network lease or the host rate is held: it records the wait, so that the shared runner sees a changed checkpoint, and gives up
	 * after Limits::WAIT_STAGES such ticks in a row.
	 *
	 * @param Job       $job   The job.
	 * @param LiveState $state The state with the run.
	 */
	private function waiting( Job $job, LiveState $state ): Batch {
		$run = $state->run;

		if ( null === $run || $run['waits'] + 1 > Limits::WAIT_STAGES ) {
			return $this->halt( $job, 'rate_blocked' );
		}

		$waits = $run['waits'] + 1;
		$seq   = $run['seq'];
		$done  = $this->state->update( static fn ( LiveState $current ): LiveState => $current->advance( $job->id, $seq, array( 'waits' => $waits ), null ) );

		if ( ! Store::settled( $done['status'] ) ) {
			return Batch::failed( 'state_not_saved' );
		}

		return Batch::ok( false, self::mirror( $run ), 0 === $waits % 2 ? 'wait_a' : 'wait_b', 0 );
	}

	/**
	 * One tick of work for the stage the run is in.
	 *
	 * @param Job        $job    The job.
	 * @param LiveState  $state  The state with the run.
	 * @param Config     $config The configuration.
	 * @param Budget     $budget The queue's budget of the batch.
	 * @param IgnoreList $ignore The ignore list.
	 * @param string     $token  The token of the worker.
	 * @param int        $now    Unix time.
	 */
	private function work( Job $job, LiveState $state, Config $config, Budget $budget, IgnoreList $ignore, string $token, int $now ): Batch {
		$run    = $state->run;
		$origin = self::home_origin();

		if ( null === $run || null === $origin ) {
			return $this->halt( $job, 'url_unusable' );
		}

		$gate = new RequestGate( $job->user, $config->epoch, $origin, $token, new NetBudget( $now ), fn (): bool => $this->rights->site( $job->user ) );
		$out  = match ( $run['stage'] ) {
			LiveState::ROBOTS => $this->stage_robots( $gate ),
			LiveState::SITEMAP => $this->stage_sitemap( $job, $config, $gate, $now ),
			LiveState::SCAN => $this->stage_scan( $job, $run, $config, $gate, $now ),
			default => $this->stage_objects( $job, $run, $config, $gate, $budget, $ignore, $now ),
		};

		// A step whose results or digests were not stored does not move the stored position (the checkpoint): the batch fails, the shared runner repeats it after its wait (at most three times, and then
		// the job fails with this word), and the repeat does the same work again. What the step observed is not lost to a position that went on without it.
		if ( '' !== $out['fail'] ) {
			return Batch::failed( $out['fail'] );
		}

		if ( '' !== $out['stop'] && in_array( $out['stop'], self::HARD, true ) ) {
			return $this->halt( $job, $out['stop'] );
		}

		if ( '' !== $out['stop'] && ! $out['progress'] ) {
			return $this->waiting( $job, $state );
		}

		$set = $out['set'];

		if ( 0 !== $run['waits'] ) {
			$set['waits'] = 0;
		}

		$seq  = $run['seq'];
		$done = $this->state->update( static fn ( LiveState $current ): LiveState => $current->advance( $job->id, $seq, $set, $out['delta'] ) );

		if ( ! Store::settled( $done['status'] ) || ! $done['document'] instanceof LiveState || $done['document']->revision === $state->revision ) {
			return Batch::failed( 'state_not_saved' );
		}

		if ( $out['finished'] ) {
			return $this->finish( $job, $done['document'], $now, $out['processed'], $out['counters'] );
		}

		$after = $done['document']->run;

		return Batch::ok( false, null === $after ? self::mirror( $run ) : self::mirror( $after ), null === $after ? $run['stage'] : $after['stage'], $out['processed'], $out['counters'] );
	}

	/**
	 * Stage robots: one request for the served robots.txt of the site.
	 *
	 * @param RequestGate $gate What the caller binds to every request.
	 * @return array{set: array<string, mixed>, delta: LiveSummary|null, processed: int, progress: bool, stop: string, finished: bool, counters: array<string, int>, fail: string}
	 */
	private function stage_robots( RequestGate $gate ): array {
		$rules = $this->rules->read( false )['document'];
		$out   = $this->probes->robots( $gate, $rules instanceof RulesDocument ? $rules->current() : VirtualRules::empty(), true );

		if ( '' !== $out['stopped'] ) {
			return self::outcome( array(), 0, false, $out['stopped'] );
		}

		$observation = $out['observation'];
		$written     = $this->results->update( static fn ( Results $results ): Results => $results->with_robots( $observation ) );

		if ( ! Store::settled( $written['status'] ) ) {
			return self::failure( 'results_not_saved' );
		}

		return self::outcome( array( 'stage' => LiveState::SITEMAP ), 0, true, '', null, array( 'requests' => 1 ) );
	}

	/**
	 * Stage sitemap: the general index (and the decision what is left to scan).
	 *
	 * @param Job         $job    The job.
	 * @param Config      $config The configuration.
	 * @param RequestGate $gate   What the caller binds to every request.
	 * @param int         $now    Unix time.
	 * @return array{set: array<string, mixed>, delta: LiveSummary|null, processed: int, progress: bool, stop: string, finished: bool, counters: array<string, int>, fail: string}
	 */
	private function stage_sitemap( Job $job, Config $config, RequestGate $gate, int $now ): array {
		$general = null;
		$extras  = array();

		foreach ( $this->inventory->endpoints() as $endpoint ) {
			if ( ! $endpoint['serving'] ) {
				continue;
			}

			if ( Inventory::GENERAL === $endpoint['kind'] ) {
				$general = $endpoint;
			} elseif ( Inventory::NEWS === $endpoint['kind'] || Inventory::VIDEO === $endpoint['kind'] ) {
				$extras[] = $endpoint;
			}
		}

		$entries  = array();
		$children = array();
		$findings = array();
		$partial  = false;
		$scanning = false;
		$requests = 0;
		$index    = str_repeat( '0', 16 );

		if ( null !== $general ) {
			$probe = $this->probes->endpoint( $general, $gate );

			if ( '' !== $probe['stopped'] ) {
				return self::outcome( array(), 0, false, $probe['stopped'] );
			}

			$requests = 1;
			$index    = Membership::key_of( $general['url'] );
			$entries  = array( $probe['entry'] );
			$parsed   = $probe['parsed'];

			if ( null !== $probe['finding'] && Status::PASS !== $probe['finding']->status ) {
				$findings[] = $probe['finding'];
			}

			if ( null !== $parsed && $parsed['ok'] ) {
				$scanning = true;
				$listed   = SitemapReader::INDEX === $parsed['kind'] ? $parsed['children'] : array( $general['url'] );

				foreach ( $listed as $child ) {
					if ( strlen( $child ) <= 300 ) {
						$children[] = $child;
					} else {
						$partial = true;
					}
				}

				$partial = $partial || $parsed['over'];
			}
		}

		$units       = count( $children ) + count( $extras );
		$observation = self::sitemap_observation( $job, $now, $config->epoch, $entries, $children, 0, array(), $partial, $units > 0 || array() !== $findings ? $findings : self::sitemap_findings( array(), 0, 0, false ) );

		$word = null === $general ? Membership::NONE : ( $scanning ? Membership::SCANNING : Membership::FAILED );

		$written = $this->results->update( static fn ( Results $results ): Results => $results->with_sitemap( $observation ) );

		if ( ! Store::settled( $written['status'] ) ) {
			return self::failure( 'results_not_saved' );
		}

		$started = $this->members->update(
			static function ( Membership $members ) use ( $index, $config, $now, $word ): Membership {
				$next = $members->begin( $index, $config->epoch, $now );

				return Membership::SCANNING === $word ? $next : $next->with_state( $word );
			}
		);

		if ( ! Store::settled( $started['status'] ) ) {
			return self::failure( 'members_not_saved' );
		}

		return self::outcome(
			array(
				'stage' => $units > 0 ? LiveState::SCAN : LiveState::OBJECTS,
				'sm'    => array(
					'i' => 0,
					'n' => $units,
				),
			),
			0,
			true,
			'',
			null,
			array( 'requests' => $requests )
		);
	}

	/**
	 * Stage scan: the next child files of the general index (and then the other indexes), a few per tick.
	 *
	 * @param Job                  $job    The job.
	 * @param array<string, mixed> $run    The run.
	 * @param Config               $config The configuration.
	 * @param RequestGate          $gate   What the caller binds to every request.
	 * @param int                  $now    Unix time.
	 * @return array{set: array<string, mixed>, delta: LiveSummary|null, processed: int, progress: bool, stop: string, finished: bool, counters: array<string, int>, fail: string}
	 */
	private function stage_scan( Job $job, array $run, Config $config, RequestGate $gate, int $now ): array {
		$results = $this->results->read()['document'];
		$seen    = $results instanceof Results && is_array( $results->sitemap ) ? $results->sitemap : null;

		// The observation of this run is gone (a clear, a newer run): start the stage again from the index rather than scan what is not there.
		if ( null === $seen || ( $seen['run'] ?? '' ) !== $job->id ) {
			return self::outcome( array( 'stage' => LiveState::SITEMAP ), 0, true );
		}

		$extras = array();

		foreach ( $this->inventory->endpoints() as $endpoint ) {
			if ( $endpoint['serving'] && ( Inventory::NEWS === $endpoint['kind'] || Inventory::VIDEO === $endpoint['kind'] ) ) {
				$extras[] = $endpoint;
			}
		}

		$children = is_array( $seen['children'] ?? null ) ? array_values( $seen['children'] ) : array();
		$entries  = is_array( $seen['endpoints'] ?? null ) ? array_values( $seen['endpoints'] ) : array();
		$partial  = (bool) ( $seen['partial'] ?? false );
		$findings = array();
		$files    = array();
		$at       = $run['sm']['i'];
		$units    = $run['sm']['n'];
		$stop     = '';
		$done     = 0;

		// The files that could not be used are kept by their place in the index (a set), not as a running sum: a tick whose position could not be stored is repeated and meets the same file again, and a
		// file counted twice would make the scan look worse than it is.
		$bad_at = is_array( $seen['bad_at'] ?? null ) ? array_values( array_unique( array_map( 'intval', $seen['bad_at'] ) ) ) : array();

		foreach ( is_array( $seen['f'] ?? null ) ? $seen['f'] : array() as $stored ) {
			$finding = Finding::from_array( $stored );

			if ( null !== $finding ) {
				$findings[] = $finding;
			}
		}

		while ( $at < $units && $done < Limits::SITEMAP_PER_TICK ) {
			if ( $at < count( $children ) ) {
				$child = $this->probes->child( (string) $children[ $at ], $gate );

				if ( '' !== $child['stopped'] ) {
					$stop = $child['stopped'];

					break;
				}

				$files[] = $child;
				$partial = $partial || $child['over'];

				if ( ! $child['ok'] ) {
					$bad_at[] = $at;
				}
			} else {
				$extra = $extras[ $at - count( $children ) ] ?? null;

				if ( null !== $extra ) {
					$probe = $this->probes->endpoint( $extra, $gate );

					if ( '' !== $probe['stopped'] ) {
						$stop = $probe['stopped'];

						break;
					}

					$entries = self::replaced( $entries, $probe['entry'] );

					if ( null !== $probe['finding'] && Status::PASS !== $probe['finding']->status ) {
						$findings[] = $probe['finding'];
					}
				}
			}

			++$at;
			++$done;
		}

		$bad_at   = array_values( array_unique( $bad_at ) );
		$bad      = count( $bad_at );
		$findings = self::unique( $findings );
		$finished = $at >= $units;

		// The findings about the sitemap as a whole are worked out again from what the files and the other indexes said, never added to what an earlier tick of this very position already wrote.
		if ( $finished ) {
			$findings = self::sitemap_findings( self::without_summary( $findings ), $bad, count( $children ), $partial );
		}

		$expected = array_map( static fn ( mixed $child ): string => Membership::key_of( (string) $child ), $children );

		// The digests are stored before the observation, and neither before the position: a tick whose digests were not stored fails and writes nothing else, so that its repeat counts nothing twice;
		// a tick whose observation was not stored left the digests as they are (a file is recorded by its key, so recording it again changes nothing). The scan is called complete only when every file the
		// index named is recorded (Membership::covers()), so a file that never made it into the record is a gap, never a proof of absence.
		$kept = $this->members->update(
			static function ( Membership $members ) use ( $files, $now, $finished, $bad, $partial, $expected ): ?Membership {
				$next = $members;

				foreach ( $files as $file ) {
					$next = $next->with_file( $file['key'], $now, $file['status'], $file['count'], $file['over'], $file['digests'] );
				}

				if ( $finished && Membership::FAILED !== $next->state ) {
					$next = $next->with_state( 0 === $bad && ! $partial && $next->covers( $expected ) ? Membership::COMPLETE : Membership::PARTIAL );
				}

				return $next === $members ? null : $next;
			}
		);

		if ( ! Store::settled( $kept['status'] ) ) {
			return self::failure( 'members_not_saved' );
		}

		$observation = self::sitemap_observation( $job, (int) ( $seen['at'] ?? $now ), $config->epoch, $entries, $children, $bad, $bad_at, $partial, $findings );
		$written     = $this->results->update( static fn ( Results $current ): Results => $current->with_sitemap( $observation ) );

		if ( ! Store::settled( $written['status'] ) ) {
			return self::failure( 'results_not_saved' );
		}

		return self::outcome(
			array(
				'stage' => $finished ? LiveState::OBJECTS : LiveState::SCAN,
				'sm'    => array(
					'i' => $at,
					'n' => $units,
				),
			),
			0,
			$done > 0 || '' === $stop,
			$stop,
			null,
			array( 'requests' => $done )
		);
	}

	/**
	 * Stage objects: the retries that are due, the next planned objects, and the end of the run.
	 *
	 * @param Job                  $job    The job.
	 * @param array<string, mixed> $run    The run.
	 * @param Config               $config The configuration.
	 * @param RequestGate          $gate   What the caller binds to every request.
	 * @param Budget               $budget The queue's budget of the batch.
	 * @param IgnoreList           $ignore The ignore list.
	 * @param int                  $now    Unix time.
	 * @return array{set: array<string, mixed>, delta: LiveSummary|null, processed: int, progress: bool, stop: string, finished: bool, counters: array<string, int>, fail: string}
	 */
	private function stage_objects( Job $job, array $run, Config $config, RequestGate $gate, Budget $budget, IgnoreList $ignore, int $now ): array {
		$cursor    = $run['cursor'];
		$delta     = LiveSummary::blank();
		$rows      = array();
		$remaining = array();
		$handled   = 0;
		$retried   = 0;
		$stop      = '';
		$exhausted = false;
		$members   = $this->members->read()['document'];
		$members   = $members instanceof Membership ? $members : Membership::defaults();
		$results   = $this->results->read()['document'];
		$robots    = $results instanceof Results && is_array( $results->robots ) ? $results->robots : null;

		// First the retries that are due, within the room of the tick; the others keep waiting.
		foreach ( $run['retry'] as $item ) {
			if ( '' !== $stop || $item[2] > $now || ! $budget->has_room( $handled ) ) {
				$remaining[] = $item;

				continue;
			}

			$one = $this->observe( $item[0], $item[1], $job, $gate, $ignore, $members, $robots );

			if ( 'stop' === $one['outcome'] ) {
				$stop        = $one['word'];
				$remaining[] = $item;

				continue;
			}

			++$handled;
			++$retried;

			$this->collect( $one, $item[0], $delta, $rows, $remaining, $now );
		}

		// Then the next objects after the cursor.
		$ask = max( 1, min( Limits::OBJECTS_PER_TICK - $handled, $budget->items() ) );

		if ( '' === $stop && $handled < Limits::OBJECTS_PER_TICK ) {
			$page      = $this->walker->next( $cursor, $ask );
			$last      = $cursor;
			$completed = true;

			foreach ( $page['ids'] as $id ) {
				if ( ! $budget->has_room( $handled ) ) {
					$stop      = 'budget';
					$completed = false;

					break;
				}

				$one = $this->observe( $id, 0, $job, $gate, $ignore, $members, $robots );

				if ( 'stop' === $one['outcome'] ) {
					$stop      = $one['word'];
					$completed = false;

					break;
				}

				++$handled;

				$last = $id;

				$this->collect( $one, $id, $delta, $rows, $remaining, $now );
			}

			$cursor    = $completed ? max( $cursor, $page['last'] ) : max( $cursor, $last );
			$exhausted = $completed && $page['looked'] < $ask;
		} elseif ( '' === $stop ) {
			$stop = 'budget';
		}

		$remaining = array_slice( $remaining, 0, Limits::RETRY_ITEMS );

		$written = $this->results->update(
			static function ( Results $current ) use ( $rows, $now ): ?Results {
				$next = $current;

				foreach ( $rows as $row ) {
					$next = $next->with_row( $row[0], $now, $row[1] );
				}

				return $next === $current ? null : $next;
			}
		);

		// What the objects of this tick showed is stored before the walk goes on: a tick whose results were not stored fails, the cursor and the retries stay where they were, and the repeat observes the
		// same objects again (a row is replaced by its object, so nothing is counted twice).
		if ( ! Store::settled( $written['status'] ) ) {
			return self::failure( 'results_not_saved' );
		}

		$finished = $exhausted && array() === $remaining;

		// Everything is observed and only retries that are not due yet are left: nothing to do until they are (no request, no work).
		if ( $exhausted && array() !== $remaining && 0 === $handled && '' === $stop ) {
			$stop = 'rate_wait';
		}

		$out             = self::outcome(
			array(
				'cursor' => $cursor,
				'retry'  => $remaining,
				'stage'  => $exhausted && array() !== $remaining ? LiveState::RETRIES : LiveState::OBJECTS,
			),
			$handled,
			$handled > 0 || '' === $stop,
			$stop,
			$delta,
			array(
				'observed'     => $delta->objects,
				'skipped'      => $delta->skipped,
				'ignored'      => $delta->ignored,
				'attention'    => $delta->total_of( Status::ATTENTION ),
				'inconclusive' => $delta->total_of( Status::INCONCLUSIVE ),
				'unavailable'  => $delta->total_of( Status::UNAVAILABLE ),
				'retried'      => $retried,
			)
		);
		$out['finished'] = $finished;

		return $out;
	}

	/**
	 * Observes one object: reads it again, checks the person's right and that it is still public, requests it and judges what came back.
	 *
	 * @param int                       $id       The post ID.
	 * @param int                       $attempts The attempts made so far (0 for the first).
	 * @param Job                       $job      The job.
	 * @param RequestGate               $gate     The gate of the tick (the right on the object is added).
	 * @param IgnoreList                $ignore   The ignore list.
	 * @param Membership                $members  The sitemap digests.
	 * @param array<string, mixed>|null $robots   The latest observation of the robots.txt (its rules), null when none was read.
	 * @return array{outcome: string, word: string, findings: Finding[], ignored: int, attempts: int}
	 */
	private function observe( int $id, int $attempts, Job $job, RequestGate $gate, IgnoreList $ignore, Membership $members, ?array $robots ): array {
		$post = get_post( $id );

		if ( ! $post instanceof WP_Post || ! $this->rights->object( $job->user, $id ) ) {
			return self::observed( 'skip' );
		}

		$expected = $this->expected->read( $post );

		if ( null === $expected ) {
			return self::observed( 'skip' );
		}

		// The right of the person on this object and the public state of the object are asked again before EVERY request of this object, hops included.
		$guard  = new RequestGate(
			$gate->user,
			$gate->epoch,
			$gate->origin,
			$gate->token,
			$gate->budget,
			function () use ( $job, $id ): bool {
				$current = get_post( $id );

				return $this->rights->site( $job->user ) && $this->rights->object( $job->user, $id ) && $current instanceof WP_Post && $this->expected->observable( $current );
			}
		);
		$result = $this->observer->page( $expected->url, $guard );
		$seen   = $result['observation'];

		if ( ! $seen->is_answered() && in_array( $seen->error, Probes::STOPS, true ) ) {
			return self::observed( 'stop', $seen->error );
		}

		if ( self::transient( $seen ) && $attempts + 1 < Limits::MAX_ATTEMPTS ) {
			return self::observed( 'defer', '', array(), 0, $attempts + 1 );
		}

		$target = Target::parse( $expected->url );
		$block  = $target instanceof Target ? self::blocked( $robots, $target->request_target() ) : null;

		$kept    = array();
		$ignored = 0;

		foreach ( Consistency::judge( $expected, $seen, $members->member( $expected->url ), $block ) as $finding ) {
			if ( $finding->attention() && $ignore->is_ignored( $finding->rule, $id ) ) {
				++$ignored;

				continue;
			}

			$kept[] = $finding;
		}

		return self::observed( 'done', '', $kept, $ignored, $attempts );
	}

	/**
	 * Adds the outcome of one observed object to the tick.
	 *
	 * @param array<string, mixed>          $one       The observation (outcome, word, findings, ignored, attempts).
	 * @param int                           $id        The post ID.
	 * @param LiveSummary                   $delta     The counts of the tick (updated).
	 * @param array<int, array<int, mixed>> $rows      The rows to write (updated).
	 * @param array<int, array<int, int>>   $remaining The objects that wait for another attempt (updated).
	 * @param int                           $now       Unix time.
	 *
	 * @phpstan-param array{outcome: string, word: string, findings: Finding[], ignored: int, attempts: int} $one
	 * @phpstan-param array<int, array{0: int, 1: Finding[]}> $rows
	 * @phpstan-param array<int, array{0: int, 1: int, 2: int}> $remaining
	 */
	private function collect( array $one, int $id, LiveSummary &$delta, array &$rows, array &$remaining, int $now ): void {
		if ( 'defer' === $one['outcome'] ) {
			$remaining[] = array( $id, $one['attempts'], $now + ( Limits::RETRY_DELAY * $one['attempts'] ) );

			return;
		}

		if ( 'skip' === $one['outcome'] ) {
			$delta  = $delta->with_skipped();
			$rows[] = array( $id, array() );

			return;
		}

		$delta  = $delta->with_object( $id, $one['findings'], $one['ignored'] );
		$rows[] = array( $id, $one['findings'] );
	}

	/**
	 * Finishes the run: the observations of objects the run did not reach again go, the run becomes the last run (the lease is released with the tick).
	 *
	 * @param Job                $job      The job.
	 * @param LiveState          $state    The state after the last batch.
	 * @param int                $now      Unix time.
	 * @param int                $handled  Items handled by the last batch.
	 * @param array<string, int> $counters The counters of the last batch.
	 */
	private function finish( Job $job, LiveState $state, int $now, int $handled, array $counters ): Batch {
		$run = $state->run;

		if ( null === $run ) {
			return Batch::failed( 'state_unreadable' );
		}

		$results = $this->results->read()['document'];
		$members = $this->members->read()['document'];
		$site    = array();

		foreach ( array( 'robots', 'sitemap' ) as $part ) {
			$observation = $results instanceof Results ? $results->$part : null;

			foreach ( is_array( $observation ) && is_array( $observation['f'] ?? null ) ? $observation['f'] : array() as $stored ) {
				$finding = Finding::from_array( $stored );

				if ( null !== $finding && Status::PASS !== $finding->status ) {
					$site[] = $finding;
				}
			}
		}

		$since   = $run['at'];
		$planned = null === $job->total ? 0 : $job->total;
		$sitemap = 'none';

		if ( $members instanceof Membership ) {
			$sitemap = match ( $members->state ) {
				Membership::COMPLETE => 'complete',
				Membership::FAILED => 'failed',
				Membership::NONE => 'none',
				default => 'partial',
			};
		}

		$cleared = $this->results->update( static fn ( Results $current ): Results => $current->without_older( $since ) );

		// The observations of objects the run did not reach again go before the run is called finished; when they could not be dropped the batch fails and the repeat finishes the run (the walk is at its end).
		if ( ! Store::settled( $cleared['status'] ) ) {
			return Batch::failed( 'results_not_saved' );
		}

		$done = $this->state->update( static fn ( LiveState $current ): LiveState => $current->finish( $job->id, $now, $site, $planned, $sitemap ) );

		if ( ! Store::settled( $done['status'] ) ) {
			return Batch::failed( 'state_not_saved' );
		}

		return Batch::ok( true, $run['cursor'], LiveState::OBJECTS, $handled, $counters );
	}

	/**
	 * The findings of the sitemap as a whole once its scan ended.
	 *
	 * @param Finding[] $found    The findings so far (the index and the other indexes).
	 * @param int       $bad      Child files that could not be used.
	 * @param int       $children Child files of the index.
	 * @param bool      $partial  Whether a file was over its capacity or cut, or a child address was too long to keep.
	 * @return Finding[]
	 */
	private static function sitemap_findings( array $found, int $bad, int $children, bool $partial ): array {
		$rule = 'live_sitemap_status';

		if ( $bad > 0 ) {
			$found[] = new Finding( $rule, Status::ATTENTION, 'sitemap_child_failed', $bad . ' / ' . $children );
		}

		if ( $partial ) {
			$found[] = new Finding( $rule, Status::INCONCLUSIVE, 'sitemap_partial' );
		}

		return array() === $found ? array( new Finding( $rule, Status::PASS ) ) : $found;
	}

	/**
	 * The findings of a scan without the ones that sum it up (a child file that failed, a partial scan, the pass): what the files and the other indexes said, to which the summary is added once.
	 *
	 * @param Finding[] $findings The findings so far.
	 * @return Finding[]
	 */
	private static function without_summary( array $findings ): array {
		return array_values(
			array_filter(
				$findings,
				static fn ( Finding $finding ): bool => Status::PASS !== $finding->status && ! in_array( $finding->code, array( 'sitemap_child_failed', 'sitemap_partial' ), true )
			)
		);
	}

	/**
	 * The findings without a second copy of the same finding (a tick that is repeated meets the same index again).
	 *
	 * @param Finding[] $findings The findings.
	 * @return Finding[]
	 */
	private static function unique( array $findings ): array {
		$seen   = array();
		$unique = array();

		foreach ( $findings as $finding ) {
			$signature = implode( "\0", $finding->to_array() );

			if ( ! isset( $seen[ $signature ] ) ) {
				$seen[ $signature ] = true;
				$unique[]           = $finding;
			}
		}

		return $unique;
	}

	/**
	 * The endpoints with one entry put in place of the entry of the same kind (a tick that is repeated asks the same index again).
	 *
	 * @param array<int, array<string, mixed>> $entries The endpoints so far.
	 * @param array<string, mixed>             $entry   The new entry.
	 * @return array<int, array<string, mixed>>
	 */
	private static function replaced( array $entries, array $entry ): array {
		$kept = array();

		foreach ( $entries as $current ) {
			if ( ( $current['k'] ?? null ) !== ( $entry['k'] ?? '' ) ) {
				$kept[] = $current;
			}
		}

		$kept[] = $entry;

		return $kept;
	}

	/**
	 * The stored observation of the sitemap.
	 *
	 * @param Job                              $job      The job.
	 * @param int                              $at       Unix time the scan started.
	 * @param int                              $epoch    The configuration epoch the run asks under: an observation that carries an older epoch is shown as an older observation.
	 * @param array<int, array<string, mixed>> $entries  The endpoints that were requested.
	 * @param string[]                         $children The child addresses of the general index.
	 * @param int                              $bad      Child files that could not be used.
	 * @param array<int, int>                  $bad_at   The places in the index of the child files that could not be used (the set that $bad counts).
	 * @param bool                             $partial  Whether a file was over its capacity or cut.
	 * @param Finding[]                        $findings The findings about the sitemap as a whole.
	 * @return array<string, mixed>
	 */
	private static function sitemap_observation( Job $job, int $at, int $epoch, array $entries, array $children, int $bad, array $bad_at, bool $partial, array $findings ): array {
		return array(
			'at'        => $at,
			'run'       => $job->id,
			'epoch'     => $epoch,
			'endpoints' => $entries,
			'children'  => $children,
			'bad'       => $bad,
			'bad_at'    => $bad_at,
			'partial'   => $partial,
			'f'         => array_map( static fn ( Finding $finding ): array => $finding->to_array(), $findings ),
		);
	}

	/**
	 * The origin of the home address, null when it cannot be requested.
	 */
	private static function home_origin(): ?string {
		$target = Target::parse( home_url( '/' ) );

		return $target instanceof Target ? $target->origin() : null;
	}

	/**
	 * The checkpoint cursor that mirrors the position: the post cursor, or the position in the sitemap scan.
	 *
	 * @param array<string, mixed> $run The run.
	 */
	private static function mirror( array $run ): int {
		return LiveState::SCAN === $run['stage'] ? $run['sm']['i'] : $run['cursor'];
	}

	/**
	 * Whether the stored rules of the served robots.txt keep a neutral crawler and Googlebot away from a path.
	 *
	 * @param array<string, mixed>|null $robots The observation of the robots.txt.
	 * @param string                    $target The path and the query of the address.
	 * @return array{any: bool|null, googlebot: bool|null}|null Null when no usable robots.txt was read.
	 */
	private static function blocked( ?array $robots, string $target ): ?array {
		if ( null === $robots || ! is_array( $robots['rules'] ?? null ) ) {
			return null;
		}

		$any    = RobotsRules::from_stored( $robots['rules'] );
		$google = is_array( $robots['rules_g'] ?? null ) ? RobotsRules::from_stored( $robots['rules_g'] ) : null;

		if ( null === $any ) {
			return null;
		}

		$verdict = static function ( ?RobotsRules $rules ) use ( $target ): ?bool {
			$allowed = null === $rules ? null : $rules->allows( $target );

			return null === $allowed ? null : ! $allowed;
		};

		return array(
			'any'       => $verdict( $any ),
			'googlebot' => $verdict( $google ),
		);
	}

	/**
	 * Whether an observation is a failure that may pass: the object is tried again later.
	 *
	 * @param Observation $seen The observation.
	 */
	private static function transient( Observation $seen ): bool {
		if ( ! $seen->is_answered() ) {
			return in_array( $seen->error, self::TRANSIENT, true );
		}

		return 408 === $seen->status || 429 === $seen->status || ( $seen->status >= 500 && $seen->status < 600 );
	}

	/**
	 * The answer of observe().
	 *
	 * @param string    $outcome  done, defer, skip or stop.
	 * @param string    $word     The word of a stop.
	 * @param Finding[] $findings The findings that are kept.
	 * @param int       $ignored  Findings left out as ignored.
	 * @param int       $attempts The attempts made so far.
	 * @return array{outcome: string, word: string, findings: Finding[], ignored: int, attempts: int}
	 */
	private static function observed( string $outcome, string $word = '', array $findings = array(), int $ignored = 0, int $attempts = 0 ): array {
		return array(
			'outcome'  => $outcome,
			'word'     => $word,
			'findings' => $findings,
			'ignored'  => $ignored,
			'attempts' => $attempts,
		);
	}

	/**
	 * The answer of a stage.
	 *
	 * @param array<string, mixed> $set       The new position (the keys of LiveState::advance()).
	 * @param int                  $processed Objects handled.
	 * @param bool                 $progress  Whether the tick made progress (a stage that moved, a file scanned, an object handled).
	 * @param string               $stop      The word of a gate that stopped the tick, empty for none.
	 * @param LiveSummary|null     $delta     The counts of the tick.
	 * @param array<string, int>   $counters  The counters of the job.
	 * @return array{set: array<string, mixed>, delta: LiveSummary|null, processed: int, progress: bool, stop: string, finished: bool, counters: array<string, int>, fail: string}
	 */
	private static function outcome( array $set, int $processed, bool $progress, string $stop = '', ?LiveSummary $delta = null, array $counters = array() ): array {
		return array(
			'set'       => $set,
			'delta'     => $delta,
			'processed' => $processed,
			'progress'  => $progress,
			'stop'      => $stop,
			'finished'  => false,
			'counters'  => array_filter( $counters, static fn ( int $count ): bool => $count > 0 ),
			'fail'      => '',
		);
	}

	/**
	 * The answer of a stage whose results or digests were not stored: the batch fails with the word and the position of the run does not move.
	 *
	 * @param string $word The fixed word of the failure (lower-case letters, digits and underscores).
	 * @return array{set: array<string, mixed>, delta: LiveSummary|null, processed: int, progress: bool, stop: string, finished: bool, counters: array<string, int>, fail: string}
	 */
	private static function failure( string $word ): array {
		$out         = self::outcome( array(), 0, false );
		$out['fail'] = $word;

		return $out;
	}
}
