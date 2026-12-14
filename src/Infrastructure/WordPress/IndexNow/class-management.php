<?php
/**
 * The one place that changes IndexNow.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use Closure;
use MagneroSEO\Domain\IndexNow\Config;
use MagneroSEO\Domain\IndexNow\History;
use MagneroSEO\Domain\IndexNow\Key;
use MagneroSEO\Domain\IndexNow\KeyVault;
use MagneroSEO\Domain\IndexNow\Limits;
use MagneroSEO\Domain\IndexNow\Origin;
use MagneroSEO\Domain\IndexNow\QueueState;
use MagneroSEO\Domain\IndexNow\Result;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\MutationLock;

/**
 * Switch the module on and off, make, replace and discard the key, queue pages, send now, retry and clear, and read the status, with no transport:
 * the admin screen and the MCP tools use the same methods and the same rules. The caller is authorized by a closure the transport gives (the
 * connections permission, which is never delegated: only an administrator holds it); every call asks it first (FORBIDDEN: nothing was read or changed).
 *
 * - Nothing is on by default. Switching the module on needs a key and a usable HTTPS home address; it queues nothing and sends nothing by itself.
 * - A change is made from a fresh read, only when the caller's revision is the stored one (STALE otherwise), and is written by compare-and-swap. The
 *   changes that touch the key row and the configuration row together run under one lock (BUSY when it stays taken), in an order that fails closed:
 *   the new key is stored first, the configuration that refers to it second, and a failure of the second undoes the first.
 * - A new key, and switching the module on or off, change the epoch: the old key location stops being served at once, a run that took a batch under
 *   the old epoch can no longer settle it, and the sending is lifted from a halt that belonged to the old key.
 * - The pages a person names are checked one by one against the person's own right to edit them (a page that does not exist is judged by the
 *   intake, not by the right), even though the permission of the whole screen is administrator-only; and each page is judged by the shared indexing
 *   policy before it is queued.
 * - Retry and clear are destructive or lift a protection: they name the revision of the queue (or the history) they were based on and, for clear and
 *   key replacement, an explicit confirmation.
 * - The status never holds the key, its reference, its address (the address of the key file contains the key) or any answer of another server.
 */
final class Management {

	/**
	 * Creates the service.
	 *
	 * @param ConfigStore  $config    The stored configuration.
	 * @param QueueStore   $queue     The stored queue.
	 * @param HistoryStore $history   The stored history.
	 * @param KeyVault     $vault     The encrypted key store.
	 * @param Intake       $intake    The intake of pages.
	 * @param Worker       $worker    The run that sends.
	 * @param Submitter    $submitter The requests (only the check of the key file is asked of it here).
	 * @param Scheduler    $schedule  The scheduler of the run.
	 * @param MutationLock $lock      The lock around the changes of the key row and the configuration row.
	 * @param Context      $context   The request facts (time, random).
	 * @param Closure      $authorize Returns whether the caller may manage the connections.
	 * @param Closure      $home      Returns the configured home address (home_url( '/' )).
	 * @param Closure      $can_edit  Takes a post ID and returns whether the current person may edit it, null when the post does not exist.
	 * @param Closure|null $warm      Takes a list of post IDs and loads their rows into the caches with one query (no meta, no terms), so that asking the right of each is not a query each; null for none.
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly QueueStore $queue,
		private readonly HistoryStore $history,
		private readonly KeyVault $vault,
		private readonly Intake $intake,
		private readonly Worker $worker,
		private readonly Submitter $submitter,
		private readonly Scheduler $schedule,
		private readonly MutationLock $lock,
		private readonly Context $context,
		private readonly Closure $authorize,
		private readonly Closure $home,
		private readonly Closure $can_edit,
		private readonly ?Closure $warm = null,
	) {
	}

	/**
	 * What the screen and the tools may show, with no key and no address that holds it; null when the caller may not manage the connections. Nothing
	 * is sent to any server.
	 *
	 * @return array<string, mixed>|null
	 */
	public function snapshot(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$stored    = $this->config->fresh();
		$config    = $stored['config'] ?? Config::defaults();
		$inspected = Origin::inspect( (string) ( $this->home )() );
		$vault     = $this->vault->read();
		$queue     = $this->queue->read( $config->epoch );
		$history   = $this->history->read();
		$state     = $queue['queue'];
		$last      = null === $history['history'] ? null : $history['history']->latest();
		$origin    = $inspected['origin'];

		return array(
			'config_state' => $stored['state'],
			'enabled'      => $config->enabled,
			'auto'         => $config->auto,
			'revision'     => $config->revision,
			'key'          => array(
				'state'        => self::key_state( $config, $vault ),
				'vault'        => $vault['state'],
				'source'       => $this->vault->key_source(),
				'problem'      => $this->vault->key_problem(),
				'generated_at' => $config->key_at,
			),
			'origin'       => array(
				'ok'      => null !== $origin,
				'problem' => $inspected['problem'],
				'host'    => null === $origin ? '' : $origin->host,
				'pattern' => null === $origin ? '' : $origin->base() . '{key}.txt',
			),
			'queue'        => array(
				'state'    => $queue['state'],
				'revision' => null === $state ? 0 : $state->revision,
				'pending'  => null === $state ? 0 : $state->pending(),
				'free'     => null === $state ? 0 : $state->free(),
				'full'     => null !== $state && $state->is_full(),
				'leased'   => null !== $state && null !== $state->lease && $state->lease['u'] > $this->context->now(),
				'retry'    => null === $state || null === $state->retry ? null : array(
					'attempts' => $state->retry['a'],
					'next_at'  => $state->retry['n'],
					'word'     => $state->retry['c'],
				),
				'halt'     => null === $state || null === $state->halt ? null : array(
					'word' => $state->halt['c'],
					'at'   => $state->halt['at'],
				),
				'totals'   => null === $state ? array() : $state->totals,
			),
			'history'      => array(
				'state'    => $history['state'],
				'revision' => null === $history['history'] ? 0 : $history['history']->revision,
				'rows'     => null === $history['history'] ? 0 : count( $history['history']->rows ),
				'last'     => $last,
			),
			'schedule'     => array(
				'next'      => $this->schedule->next(),
				'automatic' => $this->schedule->is_automatic(),
			),
			'limits'       => Limits::to_array(),
		);
	}

	/**
	 * Switches the module on or off and the automatic queueing on or off.
	 *
	 * @param bool|null $enabled  The module switch, null to leave it.
	 * @param bool|null $auto     The automatic queueing switch, null to leave it.
	 * @param int       $revision The revision of the configuration the caller based the change on.
	 */
	public function configure( ?bool $enabled, ?bool $auto, int $revision ): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		if ( null === $enabled && null === $auto ) {
			return new Result( Result::INVALID, 'nothing' );
		}

		return $this->locked( fn (): Result => $this->configure_locked( $enabled, $auto, $revision ) );
	}

	/**
	 * Makes the first key. It refuses while a key exists (that is a replacement, see rotate_key()).
	 *
	 * @param int $revision The revision of the configuration the caller based the change on.
	 */
	public function generate_key( int $revision ): Result {
		$gate = $this->gate();

		return null !== $gate ? $gate : $this->locked( fn (): Result => $this->make_key( $revision, false ) );
	}

	/**
	 * Replaces the key: the old key location stops being served at once and everything in flight under the old key is stale.
	 *
	 * @param int  $revision The revision of the configuration the caller based the change on.
	 * @param bool $confirm  The explicit confirmation.
	 */
	public function rotate_key( int $revision, bool $confirm ): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		return $confirm ? $this->locked( fn (): Result => $this->make_key( $revision, true ) ) : new Result( Result::INVALID, 'confirm' );
	}

	/**
	 * Throws away a key store that cannot be opened (the server key was lost or the data is damaged) together with the key reference and switches
	 * the module off. It refuses a store that opens: that is a replacement.
	 *
	 * @param int  $revision The revision of the configuration the caller based the change on.
	 * @param bool $confirm  The explicit confirmation.
	 */
	public function discard_key( int $revision, bool $confirm ): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		return $confirm ? $this->locked( fn (): Result => $this->discard_locked( $revision ) ) : new Result( Result::INVALID, 'confirm' );
	}

	/**
	 * Fetches the key file of the site (one GET to the site's own host, exactly at the key location) and says whether it is there and holds the key.
	 * The module must be on: while it is off the file is not served.
	 */
	public function check_key(): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		$ready = $this->ready_key();

		if ( $ready instanceof Result ) {
			return $ready;
		}

		$problem = $this->submitter->verify_key( $ready['origin'], $ready['key'] );

		return '' === $problem ? new Result( Result::OK, 'reachable', $ready['revision'] ) : new Result( Result::UNAVAILABLE, $problem, $ready['revision'] );
	}

	/**
	 * Judges the named pages and says what an enqueue would do. Nothing is written.
	 *
	 * @param array<int, int> $ids The IDs of the pages.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function preview( array $ids ): Result {
		return $this->named( $ids, true );
	}

	/**
	 * Judges the named pages and queues the ones that may be announced.
	 *
	 * @param array<int, int> $ids The IDs of the pages.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function enqueue( array $ids ): Result {
		return $this->named( $ids, false );
	}

	/**
	 * Looks at one step of the existing public pages (an explicit, bounded action) and queues the ones that may be announced.
	 *
	 * @param int  $after   The ID the step starts after, 0 for the beginning.
	 * @param bool $dry_run Whether to only judge and count.
	 */
	public function scan( int $after, bool $dry_run ): Result {
		$gate = $this->gate();

		return null !== $gate ? $gate : $this->intake->scan( $after, $dry_run );
	}

	/**
	 * Sends one batch now (the same run the schedule makes). It respects a halt and a retry wait: it does not lift them (see retry()).
	 */
	public function process(): Result {
		$gate = $this->gate();

		return null !== $gate ? $gate : $this->worker->run( History::MANUAL );
	}

	/**
	 * Lifts the halt and the retry wait of the queue and asks for a run soon.
	 *
	 * @param int $revision The revision of the queue the caller based the change on.
	 */
	public function retry( int $revision ): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		$config = $this->config->fresh()['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		$stale = false;
		$done  = $this->queue->update(
			static function ( QueueState $state ) use ( $revision, &$stale ): ?QueueState {
				$stale = $state->revision !== $revision;

				return $stale ? null : $state->retry_now();
			},
			$config->epoch
		);

		$fault = self::queue_fault( $done['status'] );

		if ( null !== $fault ) {
			return $fault;
		}

		if ( $stale ) {
			return new Result( Result::STALE, '', null === $done['queue'] ? 0 : $done['queue']->revision );
		}

		if ( $config->enabled && null !== $done['queue'] && $done['queue']->pending() > 0 ) {
			$this->schedule->schedule( 5 );
		}

		return new Result( Result::OK, '', null === $done['queue'] ? 0 : $done['queue']->revision, array( 'pending' => null === $done['queue'] ? 0 : $done['queue']->pending() ) );
	}

	/**
	 * Empties the queue or the history.
	 *
	 * @param string $what     "queue" or "history".
	 * @param bool   $confirm  The explicit confirmation.
	 * @param int    $revision The revision of what is cleared the caller based the change on.
	 */
	public function clear( string $what, bool $confirm, int $revision ): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		if ( ! in_array( $what, array( 'queue', 'history' ), true ) ) {
			return new Result( Result::INVALID, 'what' );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		return 'queue' === $what ? $this->clear_queue( $revision ) : $this->clear_history( $revision );
	}

	/**
	 * One page of the queue: the IDs of the pages that wait, oldest first.
	 *
	 * @param int $page The page, from 1.
	 * @return array{readable: bool, revision: int, total: int, page: int, pages: int, ids: list<int>}|null Null when the caller may not manage the connections.
	 */
	public function queue_page( int $page ): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$config = $this->config->fresh()['config'] ?? Config::defaults();
		$state  = $this->queue->read( $config->epoch )['queue'];
		$page   = max( 1, $page );
		$total  = null === $state ? 0 : $state->pending();

		return array(
			'readable' => null !== $state,
			'revision' => null === $state ? 0 : $state->revision,
			'total'    => $total,
			'page'     => $page,
			'pages'    => max( 1, (int) ceil( $total / Limits::PAGE_ROWS ) ),
			'ids'      => null === $state ? array() : array_slice( $state->items, ( $page - 1 ) * Limits::PAGE_ROWS, Limits::PAGE_ROWS ),
		);
	}

	/**
	 * One page of the history, newest first.
	 *
	 * @param int $page The page, from 1.
	 * @return array{readable: bool, revision: int, total: int, page: int, pages: int, rows: list<array{t: int, k: string, s: int, n: int, a: int, c: string, o: string}>}|null Null when the caller may not manage the connections.
	 */
	public function history_page( int $page ): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$history = $this->history->read()['history'];
		$page    = max( 1, $page );
		$total   = null === $history ? 0 : count( $history->rows );

		return array(
			'readable' => null !== $history,
			'revision' => null === $history ? 0 : $history->revision,
			'total'    => $total,
			'page'     => $page,
			'pages'    => max( 1, (int) ceil( $total / Limits::PAGE_ROWS ) ),
			'rows'     => null === $history ? array() : $history->page( $page, Limits::PAGE_ROWS ),
		);
	}

	/**
	 * Whether the caller may manage the connections.
	 */
	private function allowed(): bool {
		return true === ( $this->authorize )();
	}

	/**
	 * The refusal of a caller that may not manage the connections, null when it may.
	 */
	private function gate(): ?Result {
		return $this->allowed() ? null : new Result( Result::FORBIDDEN );
	}

	/**
	 * Runs a change under the lock; BUSY when it stays taken.
	 *
	 * @param Closure $work The change.
	 *
	 * @phpstan-param Closure(): Result $work
	 */
	private function locked( Closure $work ): Result {
		$ran = $this->lock->run( $work );

		return $ran['ran'] && $ran['value'] instanceof Result ? $ran['value'] : new Result( Result::BUSY );
	}

	/**
	 * The change of the switches, under the lock.
	 *
	 * @param bool|null $enabled  The module switch, null to leave it.
	 * @param bool|null $auto     The automatic queueing switch, null to leave it.
	 * @param int       $revision The revision the caller read.
	 */
	private function configure_locked( ?bool $enabled, ?bool $auto, int $revision ): Result {
		$basis  = $this->config->fresh();
		$config = $basis['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( $config->revision !== $revision ) {
			return new Result( Result::STALE, '', $config->revision );
		}

		$next = $config;

		if ( null !== $enabled && $enabled !== $config->enabled ) {
			if ( $enabled ) {
				$ready = $this->ready_key( $config );

				if ( $ready instanceof Result ) {
					return $ready;
				}
			}

			$next = $next->with_enabled( $enabled );
		}

		if ( null !== $auto && $auto !== $config->auto ) {
			$next = $next->with_auto( $auto );
		}

		if ( $next === $config ) {
			return new Result( Result::OK, 'unchanged', $config->revision );
		}

		$code = $this->config->write( $next, $basis );

		if ( Result::OK !== $code ) {
			return new Result( $code );
		}

		$this->follow( $next, $config->epoch );

		return new Result( Result::OK, '', $next->revision );
	}

	/**
	 * Makes a key and puts it in service: the key row first, the configuration that refers to it second, and a failure of the second undoes the
	 * first. Under the lock.
	 *
	 * @param int  $revision The revision the caller read.
	 * @param bool $replace  Whether an existing key is replaced (true) or the first key is made (false).
	 */
	private function make_key( int $revision, bool $replace ): Result {
		$basis  = $this->config->fresh();
		$config = $basis['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( $config->revision !== $revision ) {
			return new Result( Result::STALE, '', $config->revision );
		}

		$inspected = Origin::inspect( (string) ( $this->home )() );

		if ( null === $inspected['origin'] ) {
			return new Result( Result::ORIGIN, $inspected['problem'] );
		}

		$stored = $this->vault->read();

		if ( $replace ? KeyVault::OPEN !== $stored['state'] : KeyVault::EMPTY !== $stored['state'] ) {
			return $this->vault_refusal( $stored['state'], $replace );
		}

		$key = $this->context->random( Limits::KEY_BYTES );

		if ( ! Key::is_valid( $key ) ) {
			return new Result( Result::FAILED, 'random' );
		}

		$put = $this->vault->put( $key, $stored );

		if ( KeyVault::SAVED !== $put ) {
			return KeyVault::STALE === $put ? new Result( Result::STALE ) : new Result( KeyVault::BLOCKED === $put ? Result::LOCKED : Result::FAILED, $stored['state'] );
		}

		$next = $config->with_key( Key::ref( $key ), $this->context->now() );
		$code = $this->config->write( $next, $basis );

		if ( Result::OK !== $code ) {
			$this->undo_key( $key, $stored['key'] );

			return new Result( $code );
		}

		$this->follow( $next, $config->epoch );

		return new Result( Result::OK, $replace ? 'rotated' : 'generated', $next->revision );
	}

	/**
	 * Undoes the write of a key whose configuration row could not be written: the previous key is put back, or the row is removed for a first key.
	 * It only acts while the row still holds the key this call wrote, so nothing somebody else wrote is overwritten.
	 *
	 * @param string      $written  The key that was written.
	 * @param string|null $previous The key that was stored before, null for none.
	 */
	private function undo_key( #[\SensitiveParameter] string $written, #[\SensitiveParameter] ?string $previous ): void {
		$now = $this->vault->read();

		if ( KeyVault::OPEN !== $now['state'] || null === $now['key'] || ! hash_equals( $now['key'], $written ) ) {
			return;
		}

		if ( null === $previous ) {
			$this->vault->remove( $now );

			return;
		}

		$this->vault->put( $previous, $now );
	}

	/**
	 * The discard of a key store that cannot be opened, under the lock.
	 *
	 * @param int $revision The revision the caller read.
	 */
	private function discard_locked( int $revision ): Result {
		$basis  = $this->config->fresh();
		$config = $basis['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( $config->revision !== $revision ) {
			return new Result( Result::STALE, '', $config->revision );
		}

		$stored = $this->vault->read();

		if ( ! in_array( $stored['state'], array( KeyVault::KEY_CHANGED, KeyVault::CORRUPT ), true ) ) {
			return new Result( Result::INVALID, KeyVault::OPEN === $stored['state'] ? 'opens' : 'not_locked' );
		}

		$gone = $this->vault->discard( $stored );

		if ( KeyVault::SAVED !== $gone ) {
			return KeyVault::STALE === $gone ? new Result( Result::STALE ) : new Result( Result::FAILED, 'discard' );
		}

		$next = $config->with_key( '', 0 );
		$next = $next->enabled ? $next->with_enabled( false ) : $next;
		$code = $this->config->write( $next, $basis );

		if ( Result::OK !== $code ) {
			return new Result( $code );
		}

		$this->follow( $next, $config->epoch );

		return new Result( Result::OK, 'discarded', $next->revision );
	}

	/**
	 * What follows a change of the configuration: the queue is brought to the new epoch (every lease, retry wait and halt of the old one ends), the
	 * schedule is cleared while the module is off and asked for when pages wait while it is on. The queue's epoch only moves forward: a change that is
	 * already stored under a newer epoch (another change got there first) is left as it is.
	 *
	 * @param Config $next  The configuration that was written.
	 * @param int    $epoch The epoch before the change.
	 */
	private function follow( Config $next, int $epoch ): void {
		$pending = 0;

		if ( $next->epoch !== $epoch ) {
			$done    = $this->queue->update(
				static fn ( QueueState $state ): ?QueueState => $state->epoch >= $next->epoch ? null : $state->with_epoch( $next->epoch ),
				$next->epoch
			);
			$pending = null === $done['queue'] ? 0 : $done['queue']->pending();
		} else {
			$pending = $this->queue->read( $next->epoch )['queue']?->pending() ?? 0;
		}

		if ( ! $next->enabled ) {
			$this->schedule->clear();

			return;
		}

		if ( $pending > 0 ) {
			$this->schedule->schedule( Limits::TICK_DELAY );
		}
	}

	/**
	 * The key, the origin and the revision of a module that is ready to talk about its key file, or the answer that says why it is not.
	 *
	 * @param Config|null $config The configuration to judge (read fresh when none is given; then the module must also be on).
	 * @return Result|array{origin: Origin, key: string, revision: int}
	 */
	private function ready_key( ?Config $config = null ): Result|array {
		$check = null === $config;

		if ( null === $config ) {
			$config = $this->config->fresh()['config'];
		}

		if ( null === $config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( $check && ! $config->enabled ) {
			return new Result( Result::DISABLED );
		}

		if ( ! $config->has_key() ) {
			return new Result( Result::NO_KEY );
		}

		$inspected = Origin::inspect( (string) ( $this->home )() );

		if ( null === $inspected['origin'] ) {
			return new Result( Result::ORIGIN, $inspected['problem'] );
		}

		$vault = $this->vault->read();

		if ( KeyVault::OPEN !== $vault['state'] || null === $vault['key'] ) {
			return new Result( Result::LOCKED, $vault['state'] );
		}

		if ( ! hash_equals( $config->key_ref, Key::ref( $vault['key'] ) ) ) {
			return new Result( Result::BLOCKED, 'key_mismatch' );
		}

		return array(
			'origin'   => $inspected['origin'],
			'key'      => $vault['key'],
			'revision' => $config->revision,
		);
	}

	/**
	 * The refusal for a key store that is not in the state a change needs.
	 *
	 * @param string $state   The state of the store.
	 * @param bool   $replace Whether a replacement was asked for.
	 */
	private function vault_refusal( string $state, bool $replace ): Result {
		if ( KeyVault::OPEN === $state ) {
			return new Result( Result::INVALID, 'key_exists' );
		}

		if ( KeyVault::EMPTY === $state && $replace ) {
			return new Result( Result::NO_KEY );
		}

		return new Result( Result::LOCKED, $state );
	}

	/**
	 * The pages a person names: each is checked against the person's own right to edit it, the rest is judged and queued by the intake.
	 *
	 * @param array<int, int> $ids     The IDs of the pages.
	 * @param bool            $dry_run Whether to only judge and count.
	 *
	 * @phpstan-param list<int> $ids
	 */
	private function named( array $ids, bool $dry_run ): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		$list = array();

		foreach ( $ids as $id ) {
			if ( is_int( $id ) && $id > 0 && ! isset( $list[ $id ] ) ) {
				$list[ $id ] = $id;
			}
		}

		$list = array_values( $list );

		// A list that is too long is refused whole by the intake: no right is asked for a list that is not going to be looked at.
		if ( count( $list ) > Limits::MANUAL_IDS ) {
			return $this->intake->add( $list, Intake::MANUAL, $dry_run );
		}

		if ( null !== $this->warm ) {
			( $this->warm )( $list );
		}

		$allowed   = array();
		$forbidden = 0;

		foreach ( $list as $id ) {
			// null: the page does not exist (the intake says so); false: it exists and the person may not edit it.
			if ( false === ( $this->can_edit )( $id ) ) {
				++$forbidden;

				continue;
			}

			$allowed[] = $id;
		}

		$result = $this->intake->add( $allowed, Intake::MANUAL, $dry_run );

		if ( ! $result->ok() || 0 === $forbidden ) {
			return $result;
		}

		return new Result( Result::OK, '', $result->revision, $result->data + array( 'refused_forbidden' => $forbidden ) );
	}

	/**
	 * Empties the queue.
	 *
	 * @param int $revision The revision of the queue the caller read.
	 */
	private function clear_queue( int $revision ): Result {
		$config = $this->config->fresh()['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		$stale   = false;
		$cleared = 0;
		$done    = $this->queue->update(
			static function ( QueueState $state ) use ( $revision, &$stale, &$cleared ): ?QueueState {
				$stale   = $state->revision !== $revision;
				$cleared = $state->pending();

				return $stale ? null : $state->cleared();
			},
			$config->epoch
		);

		$fault = self::queue_fault( $done['status'] );

		if ( null !== $fault ) {
			return $fault;
		}

		return $stale
			? new Result( Result::STALE, '', null === $done['queue'] ? 0 : $done['queue']->revision )
			: new Result( Result::OK, '', null === $done['queue'] ? 0 : $done['queue']->revision, array( 'cleared' => $cleared ) );
	}

	/**
	 * Empties the history.
	 *
	 * @param int $revision The revision of the history the caller read.
	 */
	private function clear_history( int $revision ): Result {
		$stale   = false;
		$cleared = 0;
		$done    = $this->history->update(
			static function ( History $history ) use ( $revision, &$stale, &$cleared ): ?History {
				$stale   = $history->revision !== $revision;
				$cleared = count( $history->rows );

				return $stale ? null : $history->cleared();
			}
		);

		if ( HistoryStore::BLOCKED === $done['status'] ) {
			return new Result( Result::BLOCKED, 'history' );
		}

		if ( HistoryStore::CONFLICT === $done['status'] ) {
			return new Result( Result::BUSY );
		}

		if ( HistoryStore::FAILED === $done['status'] ) {
			return new Result( Result::FAILED, 'history' );
		}

		return $stale
			? new Result( Result::STALE, '', null === $done['history'] ? 0 : $done['history']->revision )
			: new Result( Result::OK, '', null === $done['history'] ? 0 : $done['history']->revision, array( 'cleared' => $cleared ) );
	}

	/**
	 * The result for a queue write that did not end well, null when it did.
	 *
	 * @param string $status The status of QueueStore::update().
	 */
	private static function queue_fault( string $status ): ?Result {
		return match ( $status ) {
			QueueStore::BLOCKED => new Result( Result::BLOCKED, 'queue' ),
			QueueStore::CONFLICT => new Result( Result::BUSY ),
			QueueStore::FAILED => new Result( Result::FAILED, 'queue' ),
			default => null,
		};
	}

	/**
	 * The state of the key for the status: none, ready (the store opens and holds the key the configuration refers to), mismatch (the two rows
	 * disagree) or locked (the store cannot be opened).
	 *
	 * @param Config                                                             $config The configuration.
	 * @param array{state: string, key: string|null, raw: string|null, rev: int} $vault  What the key store read.
	 */
	private static function key_state( Config $config, array $vault ): string {
		if ( ! $config->has_key() ) {
			return KeyVault::EMPTY === $vault['state'] ? 'none' : ( KeyVault::OPEN === $vault['state'] ? 'mismatch' : 'locked' );
		}

		if ( KeyVault::OPEN !== $vault['state'] || null === $vault['key'] ) {
			return KeyVault::EMPTY === $vault['state'] ? 'mismatch' : 'locked';
		}

		return hash_equals( $config->key_ref, Key::ref( $vault['key'] ) ) ? 'ready' : 'mismatch';
	}
}
