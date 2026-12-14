<?php
/**
 * The main-site service of the network provisioning: start, resume, cancel, status, tick and ensure.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multisite\Provisioning;

use Closure;
use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Migration\Lock;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\Queue\CronScheduler;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\Queue\JobList;
use MagneroSEO\Infrastructure\Queue\Jobs;
use MagneroSEO\Infrastructure\Queue\OptionJobStore;
use MagneroSEO\Infrastructure\Queue\QueueLockStore;
use MagneroSEO\Infrastructure\Queue\QueueService;
use MagneroSEO\Infrastructure\Queue\Runner;
use MagneroSEO\Infrastructure\Queue\Scheduler as QueueScheduler;
use MagneroSEO\Infrastructure\Queue\SystemClock;
use MagneroSEO\Infrastructure\Queue\TickResult;
use MagneroSEO\Infrastructure\WordPress\Multisite\ProvisionSites;
use MagneroSEO\Infrastructure\WordPress\Multisite\ProvisioningHandler;
use MagneroSEO\Infrastructure\WordPress\Multisite\ProvisioningSites;
use MagneroSEO\Infrastructure\WordPress\Multisite\SiteContext;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;
use MagneroSEO\Infrastructure\WordPress\Redirects\Tables;
use Throwable;
use WP_Site;
use wpdb;

/**
 * Prepares the existing sites of ONE network in bounded, resumable batches on top of the queue the product already has, and answers one fixed picture of it. Nothing here authorises a person: the caller
 * (the activation hooks, the network admin hook, the network page, the cron callback) owns the permission. Nothing is cached between calls: every method decides the network and its main site from the
 * explicit current network, validates the main site, and builds the whole composition (queue, stores, scheduler, sites, handler) afresh INSIDE the protected main-site scope (SiteContext), because the queue
 * document, its lock and the wake belong to the main site. The network, the main site and the schema of a job are never taken from a form or a request: the job parameters bind them at start.
 *
 * The picture has exactly these keys: available (the main-site state could be read), code (the fixed outcome of the call), network and main (IDs, 0 when unknown), queue_state (a Document state, "unknown_fields" or
 * "unavailable"), job (the stored form of the newest provisioning job, null when none or when the queue is blocked), next_tick (Unix time of the wake, null when none) and automatic (whether WP-Cron runs). A code is
 * a fixed word and never an exception, a statement or stored text. A scope answer counts only when it says restored AND has no reason: a context that drifted, could not be given back or refused early is
 * "unavailable", never a successful operation, whatever the body did before (the value is not even read).
 *
 * Wake honesty. The generic QueueService ignores the answer of the scheduler, so a stored job does not prove a wake. After a start, a retry, a continue and a tick that leaves work, the service asks the scheduler
 * for the next wake and answers "started_unscheduled" / "unscheduled" when a stored active job has none: the job is stored and nothing says when it will run, and the page says exactly that.
 *
 * Blocking. A stored queue of a later version, a queue with a field of a later build, a damaged one, and any job of the provisioning type whose parameters are not exactly this build's contract (a later schema,
 * another network or main site, another key or a malformed upper bound) block every operation BEFORE the generic QueueService can mark, cancel or retry it; nothing is reset or overwritten. That guard is a read
 * followed by the call: it is not atomic against a writer of a later build in between, which the queue's own compare-and-swap still refuses to overwrite blindly. A job of an EARLIER schema in the known shape is
 * shown and may be cancelled, but its parameters are never handed to this build's handler: it is cancelled and reaped before a new scan of this schema starts.
 *
 * A finished scan with failed sites (the queue state "completed" with a failed counter above zero) is partial: resume() never reopens it, a NEW start() rescans every site (also the sites added while the plugin was off).
 * A cancel asks the queue and then clears the wake of the main site, unless another job that nobody asked to cancel is active; a batch in flight finishes and is not rolled back. A job that is cancelled but still
 * stored as running (its batch died) is reaped by the next tick, continue or visit of a network administrator: the queue applies a pending cancel before it runs anything, so it never blocks a later start forever.
 * No wake is requested for a job that nobody wants (see Scheduler). Continue runs ONE bounded batch itself (25 sites and 8 seconds, soft), so that it advances also where WP-Cron is switched off.
 */
final class Services {

	/**
	 * The wake that is requested before a batch runs, so that a fatal error or a crash in the batch still leaves a wake behind: a little more than the lifetime of the queue lock, which a crashed run leaves held.
	 */
	public const RECOVERY_DELAY = Lock::TTL + 30;

	/**
	 * The keys of the picture, in order.
	 */
	private const KEYS = array( 'available', 'code', 'network', 'main', 'queue_state', 'job', 'next_tick', 'automatic' );

	/**
	 * Operations that need the plugin to be network-active (a tick needs it only to run work: a cleanup of a cancelled job does not; status and cancel never need it).
	 */
	private const NEEDS_PLUGIN = array( 'start', 'resume', 'ensure' );

	/**
	 * The scope seam: the same envelope as SiteContext::run().
	 *
	 * @var Closure|null
	 */
	private readonly ?Closure $scope;

	/**
	 * The composition seam: builds the parts inside the main-site scope.
	 *
	 * @var Closure|null
	 */
	private readonly ?Closure $factory;

	/**
	 * Creates the service. Nothing is read here.
	 *
	 * @param string       $plugin  The exact plugin basename ("folder/file.php") that must be network-active.
	 * @param Closure|null $scope   Optional Closure(int $blog, Closure $body): array{value: mixed, reason: string, restored: bool}; null uses SiteContext::capture()->run(). The body may be called with one optional Closure(): bool that
	 *                              says whether the owned frame is still intact.
	 * @param Closure|null $factory Optional Closure(int $network, int $main, string $plugin): array with queue, jobs, scheduler, sites and handler; called inside the main-site scope; null composes the real parts.
	 *
	 * @phpstan-param (Closure(int, Closure): array{value: mixed, reason: string, restored: bool})|null $scope
	 * @phpstan-param (Closure(int, int, string): array<string, mixed>)|null $factory
	 */
	public function __construct( private readonly string $plugin, ?Closure $scope = null, ?Closure $factory = null ) {
		$this->scope   = $scope;
		$this->factory = $factory;
	}

	/**
	 * Starts a scan of every existing site (a NEW scan after a finished one), unless one is active.
	 *
	 * @return array{available: bool, code: string, network: int, main: int, queue_state: string, job: array<string, mixed>|null, next_tick: int|null, automatic: bool}
	 */
	public function start(): array {
		return $this->run( 'start' );
	}

	/**
	 * Continues: retries a failed batch from its checkpoint (at most five times) or takes the active scan, and runs one bounded batch of it. A finished scan with failed sites needs a new start().
	 *
	 * @return array{available: bool, code: string, network: int, main: int, queue_state: string, job: array<string, mixed>|null, next_tick: int|null, automatic: bool}
	 */
	public function resume(): array {
		return $this->run( 'resume' );
	}

	/**
	 * Asks the queue to cancel the active scan (a batch in flight finishes) and clears the wake of the main site.
	 *
	 * @return array{available: bool, code: string, network: int, main: int, queue_state: string, job: array<string, mixed>|null, next_tick: int|null, automatic: bool}
	 */
	public function cancel(): array {
		return $this->run( 'cancel' );
	}

	/**
	 * The picture of the queue; it starts, changes and schedules nothing.
	 *
	 * @return array{available: bool, code: string, network: int, main: int, queue_state: string, job: array<string, mixed>|null, next_tick: int|null, automatic: bool}
	 */
	public function status(): array {
		return $this->run( 'status' );
	}

	/**
	 * One bounded tick of the existing queue, as the wake runs it: a recovery wake first, then one batch, then the wake for the rest or none.
	 *
	 * @return array{available: bool, code: string, network: int, main: int, queue_state: string, job: array<string, mixed>|null, next_tick: int|null, automatic: bool}
	 */
	public function tick(): array {
		return $this->run( 'tick' );
	}

	/**
	 * Keeps the work of a network administrator's visit in order: starts an absent or older-schema queue, leaves a finished scan of this schema as it is, re-requests the wake of active work that has none, reaps a
	 * cancelled job and never writes a later schema.
	 *
	 * @return array{available: bool, code: string, network: int, main: int, queue_state: string, job: array<string, mixed>|null, next_tick: int|null, automatic: bool}
	 */
	public function ensure(): array {
		return $this->run( 'ensure' );
	}

	/**
	 * Whether a stored job of the provisioning type is exactly this build's contract: "current" (this schema), "older" (an earlier schema in the known shape, which this build shows and may cancel but never runs), "newer" (a
	 * later schema, whatever else it carries) or "foreign" (other keys, another network or main site, or a malformed upper bound).
	 *
	 * @param Job $job     The stored job.
	 * @param int $network The network this composition belongs to.
	 * @param int $main    The main site of that network.
	 */
	public static function contract( Job $job, int $network, int $main ): string {
		$params = $job->params;
		$schema = $params['schema'] ?? null;

		if ( is_int( $schema ) && $schema > Tables::SCHEMA_VERSION ) {
			return 'newer';
		}

		$keys = array_keys( $params );

		sort( $keys );

		if ( array( 'ceiling', 'main', 'network', 'schema' ) !== $keys || ! is_int( $schema ) || $schema < 1 || ( $params['network'] ?? null ) !== $network || ( $params['main'] ?? null ) !== $main || ! self::decimal( $params['ceiling'] ?? null ) ) {
			return 'foreign';
		}

		return $schema < Tables::SCHEMA_VERSION ? 'older' : 'current';
	}

	/**
	 * The question of the scheduler, asked again at every request for a wake and never cached: the main-site frame still holds, the exact plugin is network-active, the WHOLE fresh stored queue passes the guard (a later
	 * version, a field of a later build, a job of another type or another contract anywhere in it is no wake) and the active job is one that nobody asked to cancel and is exactly this build's contract. It has no effect.
	 *
	 * @param Jobs    $jobs    The job document of the provisioning queue.
	 * @param int     $network The network.
	 * @param int     $main    The main site.
	 * @param Closure $holds   Says whether the main-site frame still holds.
	 * @param Closure $active  Says whether the exact plugin is network-active.
	 *
	 * @phpstan-param Closure(): bool $holds
	 * @phpstan-param Closure(): bool $active
	 * @phpstan-return Closure(): bool
	 */
	public static function wake_question( Jobs $jobs, int $network, int $main, Closure $holds, Closure $active ): Closure {
		return static function () use ( $jobs, $network, $main, $holds, $active ): bool {
			if ( ! self::asks( $holds ) || ! self::asks( $active ) ) {
				return false;
			}

			$snapshot = $jobs->snapshot();

			if ( '' !== self::guard( $snapshot, $network, $main ) || null === $snapshot['list'] ) {
				return false;
			}

			$wanted = self::wanted( $snapshot['list'] );

			return null !== $wanted && 'current' === self::contract( $wanted, $network, $main ) && self::asks( $holds );
		};
	}

	/**
	 * Asks one question of the composition now; only the literal true is a yes. The question reads live state (the frame, the plugin), and the snapshot and the contract run between two asks, so each ask is a new
	 * question and none is concluded from an earlier answer.
	 *
	 * @phpstan-impure
	 *
	 * @param Closure $question The question.
	 *
	 * @phpstan-param Closure(): bool $question
	 */
	private static function asks( Closure $question ): bool {
		return true === $question();
	}

	/**
	 * Whether the newest job is a finished scan with failed sites.
	 *
	 * @param Job $job The job.
	 */
	public static function is_partial( Job $job ): bool {
		return Job::COMPLETED === $job->status && ( $job->counters['failed'] ?? 0 ) > 0;
	}

	/**
	 * One operation: the identity and the plugin are decided first, everything stored is touched only inside the main-site scope.
	 *
	 * @param string $operation start, resume, cancel, status, tick or ensure.
	 * @return array{available: bool, code: string, network: int, main: int, queue_state: string, job: array<string, mixed>|null, next_tick: int|null, automatic: bool}
	 */
	private function run( string $operation ): array {
		$identity = $this->identity( 'tick' === $operation );

		if ( '' !== $identity['code'] ) {
			return self::unavailable( $identity['network'], $identity['main'], $identity['code'] );
		}

		$network = $identity['network'];
		$main    = $identity['main'];

		if ( in_array( $operation, self::NEEDS_PLUGIN, true ) && ! $this->plugin_active( $network ) ) {
			return self::unavailable( $network, $main, 'plugin_inactive' );
		}

		$envelope = $this->in_main(
			$main,
			function ( ?Closure $intact = null ) use ( $operation, $network, $main ): array {
				return $this->operate( $operation, $network, $main, $intact );
			}
		);

		// A scope answer counts only when it says restored and gives no reason: a context that drifted, was not given back or refused early is not a successful operation, whatever the body did before.
		if ( true !== $envelope['restored'] ) {
			return self::unavailable( $network, $main, 'context_restore_failed' );
		}

		if ( '' !== $envelope['reason'] ) {
			return self::unavailable( $network, $main, in_array( $envelope['reason'], array( 'context_unavailable', 'context_changed' ), true ) ? $envelope['reason'] : 'failed' );
		}

		return self::is_picture( $envelope['value'] ) ? $envelope['value'] : self::unavailable( $network, $main, 'failed' );
	}

	/**
	 * Runs the body inside the main-site scope (the seam, or SiteContext) and checks the shape of the envelope that comes back.
	 *
	 * @param int     $main Main site of the network.
	 * @param Closure $body The work inside the scope.
	 * @return array{value: mixed, reason: string, restored: bool}
	 */
	private function in_main( int $main, Closure $body ): array {
		try {
			if ( null !== $this->scope ) {
				$envelope = ( $this->scope )( $main, $body );
			} else {
				$context  = SiteContext::capture();
				$envelope = array(
					'value'    => null,
					'reason'   => 'context_unavailable',
					'restored' => false,
				);

				if ( null !== $context ) {
					$envelope = $context->run( $main, $body );
				}
			}
		} catch ( Throwable ) {
			$envelope = null;
		}

		if ( ! is_array( $envelope ) || ! array_key_exists( 'value', $envelope ) || ! is_string( $envelope['reason'] ?? null ) || ! is_bool( $envelope['restored'] ?? null ) ) {
			return array(
				'value'    => null,
				'reason'   => 'context_unavailable',
				'restored' => false,
			);
		}

		return array(
			'value'    => $envelope['value'],
			'reason'   => $envelope['reason'],
			'restored' => $envelope['restored'],
		);
	}

	/**
	 * The work of one operation, inside the main-site scope: composes the parts afresh, guards the stored state and then does the one thing. The frame is asked to be intact between the outside steps.
	 *
	 * @param string       $operation The operation.
	 * @param int          $network   The network.
	 * @param int          $main      The main site.
	 * @param Closure|null $intact    Says whether the owned frame still holds, when the scope gives one.
	 * @return array{available: bool, code: string, network: int, main: int, queue_state: string, job: array<string, mixed>|null, next_tick: int|null, automatic: bool}
	 */
	private function operate( string $operation, int $network, int $main, ?Closure $intact = null ): array {
		$parts = $this->parts( $network, $main );

		if ( null === $parts || ( null !== $intact && true !== $intact() ) ) {
			return self::unavailable( $network, $main, null === $parts ? 'unavailable' : 'context_changed' );
		}

		$guard = self::guard( $parts['jobs']->snapshot(), $network, $main );

		if ( '' !== $guard ) {
			return $this->picture( $parts, $network, $main, $guard );
		}

		if ( null !== $intact && true !== $intact() ) {
			return self::unavailable( $network, $main, 'context_changed' );
		}

		$code = match ( $operation ) {
			'start'  => $this->do_start( $parts, $network, $main ),
			'resume' => $this->do_resume( $parts, $network, $main ),
			'cancel' => $this->do_cancel( $parts ),
			'tick'   => $this->do_tick( $parts, $network, $main ),
			'ensure' => $this->do_ensure( $parts, $network, $main ),
			default  => 'ok',
		};

		return $this->picture( $parts, $network, $main, $code );
	}

	/**
	 * Starts a scan unless one is active: first reconciles a cancelled or older job, then reads the upper bound once, and only then asks the queue.
	 *
	 * @param array<string, mixed> $parts   The parts.
	 * @param int                  $network The network.
	 * @param int                  $main    The main site.
	 */
	private function do_start( array $parts, int $network, int $main ): string {
		$blocked = $this->reconcile( $parts, $network, $main );

		if ( '' !== $blocked ) {
			return $blocked;
		}

		if ( true !== $parts['sites']->ready() ) {
			return 'not_ready';
		}

		$ceiling = $parts['sites']->ceiling();

		if ( null === $ceiling || $ceiling < 0 ) {
			return 'upper_unknown';
		}

		$started = $parts['queue']->start(
			ProvisioningHandler::TYPE,
			array(
				'network' => $network,
				'main'    => $main,
				'schema'  => Tables::SCHEMA_VERSION,
				'ceiling' => (string) $ceiling,
			),
			max( 0, get_current_user_id() )
		);

		if ( QueueService::STARTED === $started['status'] ) {
			// The queue ignores the answer of the scheduler: a stored job is not a wake. Only a wake that the scheduler reports counts.
			return null === $parts['scheduler']->next() ? 'started_unscheduled' : 'started';
		}

		return match ( $started['status'] ) {
			QueueService::ALREADY => 'already_active',
			QueueService::BLOCKED => 'blocked_invalid',
			QueueService::INVALID, QueueService::UNSUPPORTED => 'invalid_parameters',
			default => 'failed',
		};
	}

	/**
	 * Continues: a cancelled job is settled, a failed batch of the newest scan is retried, the active scan is taken, and one bounded batch runs in each case where there is work.
	 *
	 * @param array<string, mixed> $parts   The parts.
	 * @param int                  $network The network.
	 * @param int                  $main    The main site.
	 */
	private function do_resume( array $parts, int $network, int $main ): string {
		$list = $this->list( $parts );

		if ( null === $list ) {
			return 'blocked_invalid';
		}

		$active = $list->active( ProvisioningHandler::TYPE );

		if ( null !== $active ) {
			if ( $active->cancel ) {
				return $this->settle_cancel( $parts );
			}

			if ( 'older' === self::contract( $active, $network, $main ) ) {
				return 'stale_schema';
			}

			return self::continued( $this->do_tick( $parts, $network, $main ), 'resumed' );
		}

		$latest = $list->latest( ProvisioningHandler::TYPE );

		if ( null === $latest ) {
			return 'nothing_to_resume';
		}

		if ( Job::FAILED === $latest->status ) {
			if ( 'older' === self::contract( $latest, $network, $main ) ) {
				return 'stale_schema';
			}

			return match ( $parts['queue']->retry( $latest->id ) ) {
				QueueService::QUEUED      => self::continued( $this->do_tick( $parts, $network, $main ), 'retried' ),
				QueueService::RETRY_LIMIT => 'retry_limit',
				QueueService::ALREADY     => 'already_active',
				QueueService::BLOCKED     => 'blocked_invalid',
				QueueService::UNKNOWN, QueueService::NOT_FAILED => 'nothing_to_resume',
				default                   => 'failed',
			};
		}

		return self::is_partial( $latest ) ? 'new_start_required' : 'nothing_to_resume';
	}

	/**
	 * Asks the queue to cancel the active scan and clears the wake of the main site, unless another job that nobody asked to cancel is active.
	 *
	 * @param array<string, mixed> $parts The parts (the network, the main site and the contract are bound by the composition).
	 */
	private function do_cancel( array $parts ): string {
		$list = $this->list( $parts );

		if ( null === $list ) {
			return 'blocked_invalid';
		}

		// The job that still wants to run is the one to stop; a job that is already flagged is only waiting to be reaped.
		$active = self::wanted( $list ) ?? $list->active( ProvisioningHandler::TYPE );

		if ( null === $active ) {
			$this->clear_if_idle( $parts );

			return 'nothing_to_cancel';
		}

		$out = $parts['queue']->cancel( $active->id );

		if ( in_array( $out, array( QueueService::CANCELLED, QueueService::REQUESTED, QueueService::FINISHED, QueueService::UNKNOWN ), true ) ) {
			$this->clear_if_idle( $parts );
		}

		return match ( $out ) {
			QueueService::CANCELLED => 'cancelled',
			QueueService::REQUESTED => 'cancel_requested',
			QueueService::FINISHED, QueueService::UNKNOWN => 'nothing_to_cancel',
			QueueService::BLOCKED   => 'blocked_invalid',
			default                 => 'failed',
		};
	}

	/**
	 * One bounded tick: a recovery wake before a batch of work, the batch, then the wake for the rest or none. A job that is only waiting to be cancelled is reaped without a wake.
	 *
	 * @param array<string, mixed> $parts   The parts.
	 * @param int                  $network The network.
	 * @param int                  $main    The main site.
	 */
	private function do_tick( array $parts, int $network, int $main ): string {
		$list = $this->list( $parts );

		if ( null === $list ) {
			return 'blocked_invalid';
		}

		$active = $list->active( ProvisioningHandler::TYPE );

		if ( null === $active ) {
			$parts['scheduler']->clear();

			return 'nothing_to_do';
		}

		if ( $active->cancel ) {
			return $this->settle_cancel( $parts );
		}

		if ( 'older' === self::contract( $active, $network, $main ) ) {
			$parts['scheduler']->clear();

			return 'stale_schema';
		}

		if ( ! $this->plugin_active( $network ) ) {
			$parts['scheduler']->clear();

			return 'plugin_inactive';
		}

		// The wake is requested BEFORE the batch, so that a fatal error inside it leaves one behind.
		if ( true !== $parts['scheduler']->schedule( self::RECOVERY_DELAY ) ) {
			return 'schedule_failed';
		}

		$result = $parts['queue']->tick();

		// Nothing remains: the recovery wake is not needed any more. A busy or lost run keeps it, because the run that holds the lock may still die.
		if ( ! $result->more && in_array( $result->outcome, array( TickResult::IDLE, TickResult::RAN, TickResult::BLOCKED ), true ) ) {
			$this->clear_if_idle( $parts );
		}

		if ( $result->more && null === $parts['scheduler']->next() ) {
			return 'unscheduled';
		}

		return match ( $result->outcome ) {
			TickResult::RAN  => 'ticked',
			TickResult::IDLE => 'idle',
			TickResult::BUSY => 'busy',
			TickResult::LOST => 'lost',
			default          => 'blocked_invalid',
		};
	}

	/**
	 * What a network administrator's visit may do: start an absent or older-schema queue, settle a cancelled job, re-request a missing wake, otherwise nothing. It never runs a batch.
	 *
	 * @param array<string, mixed> $parts   The parts.
	 * @param int                  $network The network.
	 * @param int                  $main    The main site.
	 */
	private function do_ensure( array $parts, int $network, int $main ): string {
		$list = $this->list( $parts );

		if ( null === $list ) {
			return 'blocked_invalid';
		}

		$latest = $list->latest( ProvisioningHandler::TYPE );

		if ( null === $latest ) {
			return $this->do_start( $parts, $network, $main );
		}

		$active = $list->active( ProvisioningHandler::TYPE );

		if ( null === $active ) {
			return 'older' === self::contract( $latest, $network, $main ) ? $this->do_start( $parts, $network, $main ) : 'unchanged';
		}

		if ( 'older' === self::contract( $active, $network, $main ) ) {
			return $this->do_start( $parts, $network, $main );
		}

		if ( $active->cancel ) {
			return $this->settle_cancel( $parts );
		}

		if ( null !== self::pending_tick( $parts['scheduler'] ) ) {
			return 'unchanged';
		}

		return true === $parts['scheduler']->schedule( 1 ) && null !== self::pending_tick( $parts['scheduler'] ) ? 'resumed' : 'schedule_failed';
	}

	/**
	 * The next requested tick of a scheduler, read live from it on every call. The Scheduler interface does not say that next() depends on state that schedule() and clear() change; the read after a request for a wake
	 * is a new observation and must run, so this is declared impure here and nothing is remembered between two calls.
	 *
	 * @param QueueScheduler $scheduler The scheduler of the parts.
	 *
	 * @phpstan-impure
	 */
	private static function pending_tick( QueueScheduler $scheduler ): ?int {
		return $scheduler->next();
	}

	/**
	 * Makes room for a new scan: a job that is cancelled but still stored as active is reaped, an active job of an earlier schema is cancelled and reaped, and an active job of this schema blocks the start.
	 *
	 * @param array<string, mixed> $parts   The parts.
	 * @param int                  $network The network.
	 * @param int                  $main    The main site.
	 * @return string "" when no active job is left, else the fixed code that says why the start must wait.
	 */
	private function reconcile( array $parts, int $network, int $main ): string {
		$list = $this->list( $parts );

		if ( null === $list ) {
			return 'blocked_invalid';
		}

		$active = $list->active( ProvisioningHandler::TYPE );

		if ( null === $active ) {
			return '';
		}

		if ( ! $active->cancel ) {
			if ( 'older' !== self::contract( $active, $network, $main ) ) {
				return 'already_active';
			}

			$out = $parts['queue']->cancel( $active->id );

			if ( ! in_array( $out, array( QueueService::CANCELLED, QueueService::REQUESTED, QueueService::FINISHED, QueueService::UNKNOWN ), true ) ) {
				return QueueService::BLOCKED === $out ? 'blocked_invalid' : 'failed';
			}
		}

		// A queued job is cancelled at once; one that was running keeps its flag until the queue reaps it. The queue reaps a pending cancel BEFORE it picks anything, so no batch of the older schema is handed
		// to this build's handler; and it is asked only while the fresh list shows a job that is flagged (a job that is active and not flagged, because the cancel lost a race, is never ticked here).
		$fresh = $this->list( $parts );

		if ( null === $fresh ) {
			return 'blocked_invalid';
		}

		$left = $fresh->active( ProvisioningHandler::TYPE );

		if ( null !== $left && $left->cancel ) {
			$parts['queue']->tick();

			$fresh = $this->list( $parts );

			// A queue that cannot be read after the reap is not a queue without an active job.
			if ( null === $fresh ) {
				return 'blocked_invalid';
			}

			$left = $fresh->active( ProvisioningHandler::TYPE );
		}

		return null === $left ? '' : 'stale_cancelling';
	}

	/**
	 * Lets the queue apply a pending cancel (it does so before it runs anything, so no batch runs here) and clears the wake when nothing wanted is left.
	 *
	 * @param array<string, mixed> $parts The parts.
	 */
	private function settle_cancel( array $parts ): string {
		$parts['queue']->tick();

		$this->clear_if_idle( $parts );

		$after = $this->list( $parts );

		return null !== $after && null === $after->active( ProvisioningHandler::TYPE ) ? 'cancelled' : 'cancel_pending';
	}

	/**
	 * Clears the wake of the main site unless an active job that nobody asked to cancel is stored right now (read fresh: a scan started meanwhile keeps its wake). Unreadable state clears nothing.
	 *
	 * @param array<string, mixed> $parts The parts.
	 */
	private function clear_if_idle( array $parts ): void {
		$list = $this->list( $parts );

		if ( null === $list ) {
			return;
		}

		if ( null === self::wanted( $list ) ) {
			$parts['scheduler']->clear();
		}
	}

	/**
	 * The first active job of the type that nobody asked to cancel (the one that still wants a wake), null when there is none. A cancelled job that is still stored as active does not count, and it does not hide
	 * a job that started beside it.
	 *
	 * @param JobList $stored The stored list.
	 */
	private static function wanted( JobList $stored ): ?Job {
		foreach ( $stored->jobs() as $job ) {
			if ( ProvisioningHandler::TYPE === $job->type && $job->is_active() && ! $job->cancel ) {
				return $job;
			}
		}

		return null;
	}

	/**
	 * The code of an operation that ran one bounded batch: the given word when the batch ran, otherwise what the tick said (busy, idle, lost, unscheduled, schedule_failed, ...).
	 *
	 * @param string $tick The code of the tick.
	 * @param string $word The word when the batch ran.
	 */
	private static function continued( string $tick, string $word ): string {
		return 'ticked' === $tick ? $word : $tick;
	}

	/**
	 * The stored list, read fresh; null when it is not a usable one.
	 *
	 * @param array<string, mixed> $parts The parts.
	 *
	 * @phpstan-impure
	 */
	private function list( array $parts ): ?JobList {
		return $parts['jobs']->snapshot()['list'];
	}

	/**
	 * Whether the stored queue and every provisioning job in it may be touched: "" when yes, else the fixed blocking code.
	 *
	 * @param array{state: string, list: JobList|null} $snapshot The stored queue as Jobs::snapshot() read it.
	 * @param int                                      $network  The network.
	 * @param int                                      $main     The main site.
	 */
	private static function guard( array $snapshot, int $network, int $main ): string {
		if ( in_array( $snapshot['state'], array( Document::NEWER, JobList::UNKNOWN_FIELDS ), true ) ) {
			return 'blocked_newer';
		}

		if ( null === $snapshot['list'] ) {
			return 'blocked_invalid';
		}

		foreach ( $snapshot['list']->jobs() as $job ) {
			// This queue belongs to the provisioning alone: a job of another or a later type could be picked by the queue and marked as unsupported, so a queue that holds one is left exactly as it is.
			if ( ProvisioningHandler::TYPE !== $job->type ) {
				return 'blocked_foreign';
			}

			$verdict = self::contract( $job, $network, $main );

			if ( 'newer' === $verdict ) {
				return 'blocked_newer';
			}

			if ( 'foreign' === $verdict ) {
				return 'blocked_foreign';
			}
		}

		return '';
	}

	/**
	 * The picture, read fresh after the operation from ONE snapshot of the stored queue: the same snapshot that is guarded is the one the job is shown from, so a queue that became blocked meanwhile (a later
	 * version, a field of a later build, a job of another contract) shows no job and says why instead of the code of the operation.
	 *
	 * @param array<string, mixed> $parts   The parts.
	 * @param int                  $network The network.
	 * @param int                  $main    The main site.
	 * @param string               $code    The fixed outcome ("ok" for a plain read).
	 * @return array{available: bool, code: string, network: int, main: int, queue_state: string, job: array<string, mixed>|null, next_tick: int|null, automatic: bool}
	 */
	private function picture( array $parts, int $network, int $main, string $code ): array {
		$snapshot = $parts['jobs']->snapshot();
		$guard    = self::guard( $snapshot, $network, $main );
		$latest   = '' === $guard && null !== $snapshot['list'] ? $snapshot['list']->latest( ProvisioningHandler::TYPE ) : null;

		return array(
			'available'   => true,
			'code'        => '' === $guard ? $code : $guard,
			'network'     => $network,
			'main'        => $main,
			'queue_state' => $snapshot['state'],
			'job'         => null === $latest ? null : $latest->to_array(),
			'next_tick'   => $parts['scheduler']->next(),
			'automatic'   => $parts['scheduler']->is_automatic(),
		);
	}

	/**
	 * The parts of one operation, composed inside the main-site scope and checked to be what they must be; null when they are not.
	 *
	 * @param int $network The network.
	 * @param int $main    The main site.
	 * @return array{queue: QueueService, jobs: Jobs, scheduler: QueueScheduler, sites: ProvisionSites, handler: ProvisioningHandler}|null
	 */
	private function parts( int $network, int $main ): ?array {
		try {
			$parts = null === $this->factory ? $this->real_parts( $network, $main ) : ( $this->factory )( $network, $main, $this->plugin );
		} catch ( Throwable ) {
			return null;
		}

		if ( ! is_array( $parts ) || ! ( $parts['queue'] ?? null ) instanceof QueueService || ! ( $parts['jobs'] ?? null ) instanceof Jobs || ! ( $parts['scheduler'] ?? null ) instanceof QueueScheduler || ! ( $parts['sites'] ?? null ) instanceof ProvisionSites || ! ( $parts['handler'] ?? null ) instanceof ProvisioningHandler ) {
			return null;
		}

		return array(
			'queue'     => $parts['queue'],
			'jobs'      => $parts['jobs'],
			'scheduler' => $parts['scheduler'],
			'sites'     => $parts['sites'],
			'handler'   => $parts['handler'],
		);
	}

	/**
	 * The real parts: ONE pinned frame of the main site (every store and the scheduler work on their own copy of it), the framed job store, lock store and cron scheduler of the provisioning names, the site source
	 * of this network, the handler of this schema and the queue that already exists. No Bootstrap graph and no analysis factory is built.
	 *
	 * @param int $network The network.
	 * @param int $main    The main site (the current site inside the scope).
	 * @return array{queue: QueueService, jobs: Jobs, scheduler: QueueScheduler, sites: ProvisionSites, handler: ProvisioningHandler}|null
	 */
	private function real_parts( int $network, int $main ): ?array {
		$database = $GLOBALS['wpdb'] ?? null;

		if ( ! $database instanceof wpdb ) {
			return null;
		}

		$frame    = OptionRowFrame::pinned();
		$jobs     = new Jobs( new OptionJobStore( OwnedData::OPTION_NETWORK_PROVISION_JOBS, $frame ) );
		$cron     = new CronScheduler( OwnedData::CRON_NETWORK_PROVISION_TICK, $frame );
		$sites    = new ProvisioningSites( $database, $network, $main, $this->plugin );
		$handler  = new ProvisioningHandler( $sites, $network, $main, Tables::SCHEMA_VERSION );
		$handlers = array( ProvisioningHandler::TYPE => $handler );
		$clock    = new SystemClock();
		$lock     = static fn (): Lock => new Lock( new QueueLockStore( OwnedData::OPTION_NETWORK_PROVISION_LOCK, $frame ), bin2hex( random_bytes( 16 ) ) );

		$scheduler = new Scheduler( $cron, self::wake_question( $jobs, $network, $main, static fn (): bool => $frame->holds(), fn (): bool => $this->plugin_active( $network ) ) );
		$runner    = new Runner( $jobs, $clock, $lock, $handlers );

		return array(
			'queue'     => new QueueService( $jobs, $runner, $scheduler, $clock, $handlers, Job::new_id( ... ) ),
			'jobs'      => $jobs,
			'scheduler' => $scheduler,
			'sites'     => $sites,
			'handler'   => $handler,
		);
	}

	/**
	 * The explicit current network and its main site, validated: the main site must exist and belong to that network. The tick must also run in the main site itself (the wake is an event of its own cron).
	 *
	 * @param bool $in_main_site Whether the current site must be the main site.
	 * @return array{network: int, main: int, code: string} The code is "" when the identity is valid.
	 */
	private function identity( bool $in_main_site ): array {
		if ( ! is_multisite() ) {
			return self::identity_failure( 0, 0, 'not_multisite' );
		}

		$network = self::id( get_current_network_id() );

		if ( null === $network ) {
			return self::identity_failure( 0, 0, 'network_unknown' );
		}

		$main = self::id( get_main_site_id( $network ) );

		if ( null === $main ) {
			return self::identity_failure( $network, 0, 'main_unknown' );
		}

		$site = get_site( $main );

		if ( ! $site instanceof WP_Site || self::id( $site->blog_id ) !== $main || self::id( $site->site_id ) !== $network ) {
			return self::identity_failure( $network, 0, 'main_unknown' );
		}

		if ( $in_main_site && get_current_blog_id() !== $main ) {
			return self::identity_failure( $network, $main, 'wrong_site' );
		}

		return array(
			'network' => $network,
			'main'    => $main,
			'code'    => '',
		);
	}

	/**
	 * A failed identity.
	 *
	 * @param int    $network The network, 0 when unknown.
	 * @param int    $main    The main site, 0 when unknown.
	 * @param string $code    The fixed code.
	 * @return array{network: int, main: int, code: string}
	 */
	private static function identity_failure( int $network, int $main, string $code ): array {
		return array(
			'network' => $network,
			'main'    => $main,
			'code'    => $code,
		);
	}

	/**
	 * Whether the exact plugin is network-active in THAT network (never the current one by assumption).
	 *
	 * @param int $network The network ID.
	 */
	private function plugin_active( int $network ): bool {
		$active = get_network_option( $network, 'active_sitewide_plugins', array() );

		return is_array( $active ) && isset( $active[ $this->plugin ] );
	}

	/**
	 * The picture of a call that could not read the main-site state.
	 *
	 * @param int    $network The network, 0 when unknown.
	 * @param int    $main    The main site, 0 when unknown.
	 * @param string $code    The fixed code.
	 * @return array{available: bool, code: string, network: int, main: int, queue_state: string, job: array<string, mixed>|null, next_tick: int|null, automatic: bool}
	 */
	private static function unavailable( int $network, int $main, string $code ): array {
		return array(
			'available'   => false,
			'code'        => $code,
			'network'     => $network,
			'main'        => $main,
			'queue_state' => 'unavailable',
			'job'         => null,
			'next_tick'   => null,
			'automatic'   => false,
		);
	}

	/**
	 * Whether a value has exactly the keys and types of the picture.
	 *
	 * @param mixed $value The value a scope answered.
	 *
	 * @phpstan-assert-if-true array{available: bool, code: string, network: int, main: int, queue_state: string, job: array<string, mixed>|null, next_tick: int|null, automatic: bool} $value
	 */
	private static function is_picture( mixed $value ): bool {
		return is_array( $value )
			&& array_keys( $value ) === self::KEYS
			&& is_bool( $value['available'] )
			&& is_string( $value['code'] )
			&& is_int( $value['network'] )
			&& is_int( $value['main'] )
			&& is_string( $value['queue_state'] )
			&& ( null === $value['job'] || is_array( $value['job'] ) )
			&& ( null === $value['next_tick'] || is_int( $value['next_tick'] ) )
			&& is_bool( $value['automatic'] );
	}

	/**
	 * A raw site or network ID as a positive integer, or null: an int above zero, or a canonical decimal string within PHP_INT_MAX. Nothing else (a float, a bool, a sign, a space, an overflow) is accepted.
	 *
	 * @param mixed $raw The raw value.
	 */
	private static function id( mixed $raw ): ?int {
		if ( is_int( $raw ) ) {
			return $raw > 0 ? $raw : null;
		}

		if ( ! is_string( $raw ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $raw ) || ! self::decimal( $raw ) ) {
			return null;
		}

		return (int) $raw;
	}

	/**
	 * Whether a value is a canonical decimal string of 0 to PHP_INT_MAX (no sign, no space, no leading zero).
	 *
	 * @param mixed $value The value.
	 */
	private static function decimal( mixed $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) ) {
			return false;
		}

		$max = (string) PHP_INT_MAX;

		return strlen( $value ) < strlen( $max ) || ( strlen( $value ) === strlen( $max ) && strcmp( $value, $max ) <= 0 );
	}
}
