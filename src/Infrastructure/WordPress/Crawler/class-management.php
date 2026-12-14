<?php
/**
 * The one place that operates the link checker: the screen, the tools and the schedule all use these rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Crawler;

use Closure;
use MagneroSEO\Domain\Crawler\Config;
use MagneroSEO\Domain\Crawler\Limits;
use MagneroSEO\Domain\Crawler\QueueState;
use MagneroSEO\Domain\Crawler\RateState;
use MagneroSEO\Domain\Crawler\Reason;
use MagneroSEO\Domain\Crawler\Result;
use MagneroSEO\Domain\Crawler\ResultState;
use MagneroSEO\Domain\Crawler\RobotsLibrary;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * Configure, start checks, scan a step of the site, process now, cancel, resume, list and change results, recheck, clear and create a redirect, with
 * no transport: the admin screen and the MCP tools call the same methods under the same rules, and the queue's worker reuses none of the permission code
 * (it asks the person a candidate was queued for, itself, before every request).
 *
 * Every method asks WHO is asking first (the current person, never a parameter) and answers "forbidden" before it reads or changes anything:
 *
 *  - reading the status needs the REPORTS or the CONTENT permission; a person with the site permission sees the whole queue and history, anybody else sees
 *    the module's state and only the results of sources they may edit;
 *  - results are listed and changed per row: the right to edit the source post is asked for EVERY row that is read or changed, however many identifiers a
 *    bulk call names (a row of another person's post is not shown, not counted and not changed, and a call about it is answered like one about a row that
 *    does not exist); a result whose source post is gone is shown to the site permission only;
 *  - starting a check of named posts needs the CONTENT permission and, for each post, the right to edit it; a step of the site scan, processing the queue,
 *    configuring, cancelling, resuming and clearing need the site permission (administrators); the redirect action needs CONTENT, the right on the source
 *    and REDIRECTS (see RedirectAction).
 *
 * Every change names the revision of what it changes (a stored document at another revision is refused as stale and nothing is written); what destroys data
 * (clear) also needs an explicit confirmation; a dry run reads and counts exactly as a real call and writes nothing and sends nothing. Reading and showing
 * never start work: nothing here sends a request except process(), which is an explicit action. A page view, a status call and a listing send nothing and
 * schedule nothing.
 */
final class Management {

	/**
	 * What clear() can empty.
	 */
	public const CLEARABLE = array( 'queue', 'results', 'robots' );

	/**
	 * The views of the result list.
	 */
	public const VIEWS = array( 'open', 'ignored', 'all' );

	/**
	 * Creates the service.
	 *
	 * @param Store          $config   The stored configuration.
	 * @param Store          $queue    The stored queue.
	 * @param Store          $results  The stored history.
	 * @param Store          $robots   The stored robots library.
	 * @param Store          $rates    The stored host rates.
	 * @param Intake         $intake   The intake.
	 * @param Worker         $worker   The run.
	 * @param RedirectAction $redirect The redirect action.
	 * @param Scheduler      $schedule The scheduler of the run.
	 * @param Rights         $rights   Who may do what.
	 * @param Context        $context  The time.
	 * @param Closure        $exists   Takes a post ID and returns whether the post exists.
	 * @param Closure|null   $title    Takes a post ID and returns its title as plain text; none when null.
	 * @param Closure|null   $warm     Takes a list of post IDs and loads their rows into the caches with one query (no meta, no terms); none when null.
	 * @phpstan-param Store<Config>        $config
	 * @phpstan-param Store<QueueState>    $queue
	 * @phpstan-param Store<ResultState>   $results
	 * @phpstan-param Store<RobotsLibrary> $robots
	 * @phpstan-param Store<RateState>     $rates
	 * @phpstan-param Closure(int): bool        $exists
	 * @phpstan-param Closure(int): string|null $title
	 */
	public function __construct(
		private readonly Store $config,
		private readonly Store $queue,
		private readonly Store $results,
		private readonly Store $robots,
		private readonly Store $rates,
		private readonly Intake $intake,
		private readonly Worker $worker,
		private readonly RedirectAction $redirect,
		private readonly Scheduler $schedule,
		private readonly Rights $rights,
		private readonly Context $context,
		private readonly Closure $exists,
		private readonly ?Closure $title = null,
		private readonly ?Closure $warm = null,
	) {
	}

	/**
	 * What the screen and the tools may show; null when the caller may not look at the results. Nothing is sent to any server and nothing is scheduled.
	 *
	 * @return array<string, mixed>|null
	 */
	public function snapshot(): ?array {
		$user = $this->rights->user();

		if ( ! $this->rights->reports( $user ) ) {
			return null;
		}

		$site    = $this->rights->site( $user );
		$cfg     = $this->config->read();
		$config  = $cfg['document'] instanceof Config ? $cfg['document'] : Config::defaults();
		$problem = $this->worker->unsupported();
		$now     = $this->context->now();
		$history = $this->results->read()['document'];
		$answer  = array(
			'config_state' => $cfg['state'],
			'enabled'      => $config->enabled,
			'revision'     => $config->revision,
			'gap'          => $config->gap,
			'scope'        => $site ? 'site' : 'own',
			'transport'    => array(
				'supported' => '' === $problem,
				'reason'    => $problem,
			),
			'schedule'     => array(
				'next'      => $this->schedule->next(),
				'automatic' => $this->schedule->is_automatic(),
			),
			'limits'       => Limits::to_array(),
			'counts'       => $history instanceof ResultState ? self::counts_of( $this->visible( $history, $user ) ) : array(),
		);

		if ( ! $site ) {
			return $answer;
		}

		$queue  = $this->queue->read();
		$robots = $this->robots->read();
		$rates  = $this->rates->read();
		$state  = $queue['document'];

		$answer['queue']   = array(
			'state'    => $queue['state'],
			'revision' => $state instanceof QueueState ? $state->revision : 0,
			'pending'  => $state instanceof QueueState ? $state->pending() : 0,
			'free'     => $state instanceof QueueState ? $state->free() : 0,
			'running'  => $state instanceof QueueState && null !== $state->run && $state->run['u'] > $now,
			'chains'   => $state instanceof QueueState ? $state->chains() : 0,
			'next_due' => $state instanceof QueueState ? $state->next_due() : null,
			'halt'     => $state instanceof QueueState && null !== $state->halt ? $state->halt : null,
			'totals'   => $state instanceof QueueState ? $state->totals : array(),
			'intake'   => $state instanceof QueueState ? $state->intake : null,
		);
		$answer['results'] = array(
			'state'    => $this->results->read()['state'],
			'revision' => $history instanceof ResultState ? $history->revision : 0,
			'rows'     => $history instanceof ResultState ? $history->count() : 0,
			'free'     => $history instanceof ResultState ? $history->free() : 0,
			'totals'   => $history instanceof ResultState ? array(
				'checked' => $history->checked,
				'evicted' => $history->evicted,
				'expired' => $history->expired,
			) : array(),
		);
		$answer['robots']  = array(
			'state'    => $robots['state'],
			'revision' => $robots['document'] instanceof RobotsLibrary ? $robots['document']->revision : 0,
			'origins'  => $robots['document'] instanceof RobotsLibrary ? $robots['document']->count() : 0,
			'evicted'  => $robots['document'] instanceof RobotsLibrary ? $robots['document']->evicted : 0,
		);
		$answer['rates']   = array(
			'state' => $rates['state'],
			'hosts' => $rates['document'] instanceof RateState ? count( $rates['document']->hosts ) : 0,
		);

		return $answer;
	}

	/**
	 * Switches the module on or off and changes the gap between two requests to one host. Switching it off clears only the scheduled event and stops
	 * every run at once; the queue, the results and the robots library are kept until somebody clears them.
	 *
	 * @param bool|null $enabled  The module switch, null to leave it.
	 * @param int|null  $gap      Seconds between two requests to one host, null to leave it.
	 * @param int       $revision The revision of the configuration the caller based the change on.
	 */
	public function configure( ?bool $enabled, ?int $gap, int $revision ): Result {
		if ( ! $this->rights->site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( null === $enabled && null === $gap ) {
			return new Result( Result::INVALID, 'nothing' );
		}

		if ( null !== $gap && ( $gap < Limits::GAP_MIN || $gap > Limits::GAP_MAX ) ) {
			return new Result( Result::INVALID, 'gap' );
		}

		// The module is not switched on where it could never make a safe request: the word says what is missing (no request is made to find out).
		if ( true === $enabled ) {
			$problem = $this->worker->unsupported();

			if ( '' !== $problem ) {
				return new Result( Result::UNAVAILABLE, $problem );
			}
		}

		$read = $this->config->read()['document'];

		if ( ! $read instanceof Config ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( $read->revision !== $revision ) {
			return new Result( Result::STALE, '', $read->revision );
		}

		$next = $read;

		if ( null !== $enabled && $enabled !== $read->enabled ) {
			$next = $next->with_enabled( $enabled );
		}

		if ( null !== $gap && $gap !== $read->gap ) {
			$next = $next->with_gap( $gap );
		}

		if ( $next === $read ) {
			return new Result( Result::OK, 'unchanged', $read->revision );
		}

		// THE FENCE COMES FIRST. A change of the switch makes a new epoch, and the queue is moved to it BEFORE the configuration is written: an intake or a
		// run that read the configuration under the old epoch and has not yet written to the queue then finds the queue ahead of its epoch and refuses
		// (stale), so nothing is queued or sent after the switch was seen to be off. The window that remains is honest and fails closed: a request that dies
		// (or a write that fails) between the two writes leaves the queue one epoch ahead of the configuration, and until the next change of the switch brings
		// the configuration to the same epoch, runs and intakes refuse (nothing is sent). The second write is checked against the revision that was read.
		if ( $next->epoch !== $read->epoch ) {
			$fenced = $this->queue->update(
				static fn ( QueueState $queue ): ?QueueState => $queue->epoch >= $next->epoch ? null : $queue->with_epoch( $next->epoch )
			);
			$fault  = self::queue_fault( $fenced['status'] );

			if ( null !== $fault ) {
				return $fault;
			}
		}

		$stale = false;
		$done  = $this->config->update(
			static function ( Config $config ) use ( $read, $next, &$stale ): ?Config {
				$stale = $config->revision !== $read->revision;

				return $stale ? null : $next;
			}
		);

		if ( Store::BLOCKED === $done['status'] ) {
			return new Result( Result::BLOCKED, 'config' );
		}

		if ( $stale ) {
			return new Result( Result::STALE, '', $done['document'] instanceof Config ? $done['document']->revision : 0 );
		}

		if ( Store::CONFLICT === $done['status'] ) {
			return new Result( Result::BUSY );
		}

		if ( Store::APPLIED !== $done['status'] ) {
			return new Result( Result::FAILED, 'config' );
		}

		$this->follow( $read, $next );

		return new Result( Result::OK, '', $next->revision );
	}

	/**
	 * Queues the links of named posts for checking. Nothing is sent by this call: the schedule (or "process now") sends.
	 *
	 * @param array<int, int> $post_ids The IDs of the source posts, each once, at most Limits::MANUAL_POSTS.
	 * @param bool            $dry_run  Whether to only read and count.
	 * @phpstan-param list<int> $post_ids
	 */
	public function start_posts( array $post_ids, bool $dry_run ): Result {
		$user = $this->rights->user();

		if ( ! $this->rights->content( $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$list = array();

		foreach ( $post_ids as $id ) {
			if ( is_int( $id ) && $id > 0 ) {
				$list[ $id ] = $id;
			}
		}

		$list = array_values( $list );

		// A list that is too long is refused whole by the intake: no right is asked for a list that is not going to be looked at.
		if ( count( $list ) > Limits::MANUAL_POSTS ) {
			return new Result( Result::INVALID, 'too_many' );
		}

		if ( null !== $this->warm && array() !== $list ) {
			( $this->warm )( $list );
		}

		$allowed   = array();
		$forbidden = 0;

		foreach ( $list as $id ) {
			if ( $this->rights->post( $user, $id ) ) {
				$allowed[] = $id;
			} else {
				++$forbidden;
			}
		}

		return $this->intake->add_posts( $allowed, $user, $dry_run, $forbidden );
	}

	/**
	 * Looks at one bounded step of the published posts of the site after a post ID and queues the links of the ones the caller may edit. An explicit
	 * action: nothing walks the site by itself.
	 *
	 * @param int  $after   The ID the step starts after, 0 for the beginning.
	 * @param bool $dry_run Whether to only read and count.
	 */
	public function scan_step( int $after, bool $dry_run ): Result {
		$user = $this->rights->user();

		if ( ! $this->rights->site( $user ) || ! $this->rights->content( $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$rights = $this->rights;

		return $this->intake->scan_step( $after, $user, $dry_run, static fn ( int $post_id ): bool => $rights->post( $user, $post_id ) );
	}

	/**
	 * Runs the checker once now (the same bounded run the schedule makes). It respects a stop, a host's wait and every gate: it does not lift or skip them.
	 */
	public function process(): Result {
		if ( ! $this->rights->site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->worker->run();
	}

	/**
	 * Stops the checker: a run that is working loses the queue at once and sends nothing more (a request that is already in flight is not undone and its
	 * answer is not recorded); the candidates stay; no event is scheduled.
	 *
	 * @param int $revision The revision of the queue the caller based the change on.
	 */
	public function cancel( int $revision ): Result {
		if ( ! $this->rights->site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$stale = false;
		$now   = $this->context->now();
		$done  = $this->queue->update(
			static function ( QueueState $queue ) use ( $revision, $now, &$stale ): ?QueueState {
				$stale = $queue->revision !== $revision;

				return $stale || null !== $queue->halt ? null : $queue->with_halt( 'cancelled', $now );
			}
		);

		$fault = self::queue_fault( $done['status'] );

		if ( null !== $fault ) {
			return $fault;
		}

		if ( $stale ) {
			return new Result( Result::STALE, '', $done['document'] instanceof QueueState ? $done['document']->revision : 0 );
		}

		$this->schedule->clear();

		return Store::UNCHANGED === $done['status']
			? new Result( Result::NOTHING, 'already_stopped', $done['document'] instanceof QueueState ? $done['document']->revision : 0 )
			: new Result( Result::OK, '', $done['document'] instanceof QueueState ? $done['document']->revision : 0 );
	}

	/**
	 * Lifts the stop and asks for a run soon when candidates wait.
	 *
	 * @param int $revision The revision of the queue the caller based the change on.
	 */
	public function resume( int $revision ): Result {
		if ( ! $this->rights->site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$stale = false;
		$done  = $this->queue->update(
			static function ( QueueState $queue ) use ( $revision, &$stale ): ?QueueState {
				$stale = $queue->revision !== $revision;

				return $stale || null === $queue->halt ? null : $queue->resumed();
			}
		);

		$fault = self::queue_fault( $done['status'] );

		if ( null !== $fault ) {
			return $fault;
		}

		$state = $done['document'];

		if ( $stale ) {
			return new Result( Result::STALE, '', $state instanceof QueueState ? $state->revision : 0 );
		}

		if ( Store::UNCHANGED === $done['status'] ) {
			return new Result( Result::NOTHING, 'not_stopped', $state instanceof QueueState ? $state->revision : 0 );
		}

		$config = $this->config->read()['document'];

		if ( $config instanceof Config && $config->enabled && $state instanceof QueueState && $state->pending() > 0 ) {
			$this->schedule->schedule( 5 );
		}

		return new Result( Result::OK, '', $state instanceof QueueState ? $state->revision : 0 );
	}

	/**
	 * One page of the results the caller may see, newest check first.
	 *
	 * @param int    $page     The page, from 1.
	 * @param string $view     "open" (not ignored), "ignored" or "all".
	 * @param string $category One of Reason::CATEGORIES, an empty text for every category.
	 * @param int    $post_id  Only the results of this source post, 0 for all of them.
	 * @return array{revision: int, total: int, page: int, pages: int, view: string, category: string, rows: list<array<string, mixed>>, counts: array<string, int>}|null Null when the caller may not look at the results.
	 */
	public function results_page( int $page, string $view = 'open', string $category = '', int $post_id = 0 ): ?array {
		$user = $this->rights->user();

		if ( ! $this->rights->reports( $user ) ) {
			return null;
		}

		$history  = $this->results->read()['document'];
		$view     = in_array( $view, self::VIEWS, true ) ? $view : 'open';
		$category = '' === $category || Reason::is_category( $category ) ? $category : '';
		$page     = max( 1, $page );

		if ( ! $history instanceof ResultState ) {
			return array(
				'revision' => 0,
				'total'    => 0,
				'page'     => $page,
				'pages'    => 1,
				'view'     => $view,
				'category' => $category,
				'rows'     => array(),
				'counts'   => array(),
			);
		}

		$visible = $this->visible( $history, $user );
		$order   = array();

		foreach ( $history->newest_first() as $rid ) {
			$row = $visible[ $rid ] ?? null;

			if ( null === $row || ( 'open' === $view && 1 === $row['ig'] ) || ( 'ignored' === $view && 1 !== $row['ig'] ) || ( '' !== $category && $row['cl'] !== $category ) || ( $post_id > 0 && $row['p'] !== $post_id ) ) {
				continue;
			}

			$order[] = $rid;
		}

		$total = count( $order );
		$queue = $this->queue->read()['document'];
		$items = array();

		if ( $queue instanceof QueueState ) {
			foreach ( $queue->items as $item ) {
				$items[ ResultState::rid( $item['p'], $item['k'] ) ] = $item;
			}
		}

		$rows = array();

		foreach ( array_slice( $order, ( $page - 1 ) * Limits::PAGE_ROWS, Limits::PAGE_ROWS ) as $rid ) {
			$rows[] = $this->view( $rid, $visible[ $rid ], $items[ $rid ] ?? null );
		}

		return array(
			'revision' => $history->revision,
			'total'    => $total,
			'page'     => $page,
			'pages'    => max( 1, (int) ceil( $total / Limits::PAGE_ROWS ) ),
			'view'     => $view,
			'category' => $category,
			'rows'     => $rows,
			'counts'   => self::counts_of( $visible ),
		);
	}

	/**
	 * Marks results as ignored or not ignored. Each row is judged for the caller on its own (the CONTENT permission and the right to edit its source).
	 *
	 * @param array<int, string> $rids     The identifiers, at most Limits::BULK_IDS, each once.
	 * @param bool               $ignored  Whether the rows are ignored.
	 * @param int                $revision The revision of the history the caller based the change on.
	 * @phpstan-param list<string> $rids
	 */
	public function ignore( array $rids, bool $ignored, int $revision ): Result {
		$user = $this->rights->user();

		if ( ! $this->rights->content( $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$list = $this->identifiers( $rids );

		if ( null === $list ) {
			return new Result( Result::INVALID, 'ids' );
		}

		$allowed   = $this->allowed_rows( $list, $user );
		$forbidden = count( $list ) - count( $allowed );
		$stale     = false;
		$changed   = 0;
		$missing   = 0;
		$done      = $this->results->update(
			static function ( ResultState $history ) use ( $allowed, $ignored, $revision, &$stale, &$changed, &$missing ): ?ResultState {
				$stale = $history->revision !== $revision;

				if ( $stale ) {
					return null;
				}

				$answer  = $history->with_ignored( $allowed, $ignored );
				$changed = $answer['changed'];
				$missing = $answer['missing'];

				return $answer['state'] === $history ? null : $answer['state'];
			}
		);

		$fault = self::results_fault( $done['status'] );

		if ( null !== $fault ) {
			return $fault;
		}

		$state = $done['document'];

		if ( $stale ) {
			return new Result( Result::STALE, '', $state instanceof ResultState ? $state->revision : 0 );
		}

		return new Result(
			Result::OK,
			'',
			$state instanceof ResultState ? $state->revision : 0,
			array(
				'changed'           => $changed,
				'not_found'         => $missing,
				'refused_forbidden' => $forbidden,
			)
		);
	}

	/**
	 * Queues results to be checked again. It sends nothing and it does not skip any rate or robots gate: the rows are queued like any other candidate and
	 * the run takes them in turn, host by host.
	 *
	 * @param array<int, string> $rids    The identifiers, at most Limits::BULK_IDS, each once.
	 * @param bool               $dry_run Whether to only read and count.
	 * @phpstan-param list<string> $rids
	 */
	public function recheck( array $rids, bool $dry_run ): Result {
		$user = $this->rights->user();

		if ( ! $this->rights->content( $user ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$list = $this->identifiers( $rids );

		if ( null === $list ) {
			return new Result( Result::INVALID, 'ids' );
		}

		$allowed   = $this->allowed_rows( $list, $user );
		$forbidden = count( $list ) - count( $allowed );
		$answer    = $this->intake->recheck( $allowed, $user, $dry_run );

		return $answer->ok() && $forbidden > 0 ? new Result( Result::OK, $answer->detail, $answer->revision, $answer->data + array( 'refused_forbidden' => $forbidden ) ) : $answer;
	}

	/**
	 * Empties the queue (it also ends the run that works on it and the stop), the results or the robots library. Needs the site permission, the revision of
	 * what is emptied and an explicit confirmation.
	 *
	 * @param string $what     One of CLEARABLE.
	 * @param bool   $confirm  The explicit confirmation.
	 * @param int    $revision The revision of what is emptied the caller based the change on.
	 */
	public function clear( string $what, bool $confirm, int $revision ): Result {
		if ( ! $this->rights->site( $this->rights->user() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! in_array( $what, self::CLEARABLE, true ) ) {
			return new Result( Result::INVALID, 'what' );
		}

		if ( true !== $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$stale   = false;
		$cleared = 0;

		if ( 'queue' === $what ) {
			$done = $this->queue->update(
				static function ( QueueState $queue ) use ( $revision, &$stale, &$cleared ): ?QueueState {
					$stale   = $queue->revision !== $revision;
					$cleared = $queue->pending();

					return $stale ? null : $queue->cleared();
				}
			);
		} elseif ( 'results' === $what ) {
			$done = $this->results->update(
				static function ( ResultState $history ) use ( $revision, &$stale, &$cleared ): ?ResultState {
					$stale   = $history->revision !== $revision;
					$cleared = $history->count();

					return $stale ? null : $history->cleared();
				}
			);
		} else {
			$done = $this->robots->update(
				static function ( RobotsLibrary $library ) use ( $revision, &$stale, &$cleared ): ?RobotsLibrary {
					$stale   = $library->revision !== $revision;
					$cleared = $library->count();

					return $stale ? null : $library->cleared();
				}
			);
		}

		if ( Store::BLOCKED === $done['status'] ) {
			return new Result( Result::BLOCKED, $what );
		}

		if ( Store::CONFLICT === $done['status'] ) {
			return new Result( Result::BUSY );
		}

		$state    = $done['document'];
		$revision = null === $state ? 0 : (int) ( $state->to_array()['revision'] ?? 0 );

		if ( $stale ) {
			return new Result( Result::STALE, '', $revision );
		}

		if ( ! Store::settled( $done['status'] ) ) {
			return new Result( Result::FAILED, $what );
		}

		if ( 'queue' === $what ) {
			$this->schedule->clear();
		}

		return new Result( Result::OK, '', $revision, array( 'cleared' => $cleared ) );
	}

	/**
	 * Builds and validates the redirect rule for a broken result of this site; nothing is written.
	 *
	 * @param string $rid    The identifier of the result.
	 * @param string $target The target of the rule.
	 * @param int    $status The status of the rule: 301, 302, 307, 308 or 410.
	 */
	public function redirect_preview( string $rid, string $target, int $status ): Result {
		return $this->redirect->preview( $this->rights->user(), $rid, $target, $status );
	}

	/**
	 * Creates the redirect rule for a broken result of this site through the redirect management.
	 *
	 * @param string $rid     The identifier of the result.
	 * @param string $target  The target of the rule.
	 * @param int    $status  The status of the rule.
	 * @param bool   $confirm The explicit confirmation.
	 */
	public function redirect_create( string $rid, string $target, int $status, bool $confirm ): Result {
		return $this->redirect->create( $this->rights->user(), $rid, $target, $status, $confirm );
	}

	/**
	 * What follows a change of the configuration: the queue is brought to the new epoch (a run of the old one loses its lease), the schedule is cleared
	 * while the module is off and asked for when candidates wait while it is on.
	 *
	 * @param Config $before The configuration before.
	 * @param Config $after  The configuration that was written.
	 */
	private function follow( Config $before, Config $after ): void {
		$state = null;

		if ( $after->epoch !== $before->epoch ) {
			$done  = $this->queue->update(
				static fn ( QueueState $queue ): ?QueueState => $queue->epoch >= $after->epoch ? null : $queue->with_epoch( $after->epoch )
			);
			$state = $done['document'];
		} else {
			$state = $this->queue->read()['document'];
		}

		if ( ! $after->enabled ) {
			$this->schedule->clear();

			return;
		}

		if ( $state instanceof QueueState && $state->pending() > 0 && null === $state->halt ) {
			$this->schedule->schedule( Limits::TICK_DELAY );
		}
	}

	/**
	 * The rows of the history the person may see: the right to edit the source post (a source that no longer exists is shown to the site permission only).
	 *
	 * @param ResultState $history The history.
	 * @param int         $user    The person.
	 * @return array<string, array<string, mixed>>
	 */
	private function visible( ResultState $history, int $user ): array {
		if ( array() === $history->rows ) {
			return array();
		}

		$site = $this->rights->site( $user );
		$ids  = array();

		foreach ( $history->rows as $row ) {
			$ids[ $row['p'] ] = $row['p'];
		}

		if ( null !== $this->warm ) {
			( $this->warm )( array_values( $ids ) );
		}

		$known = array();
		$out   = array();
		$old   = $this->context->now() - Limits::RESULT_DAYS * 86400;

		foreach ( $history->rows as $rid => $row ) {
			$post = $row['p'];

			// A row older than the retention is not shown even before the next write drops it (the history is kept for Limits::RESULT_DAYS days).
			if ( $row['at'] < $old ) {
				continue;
			}

			if ( ! isset( $known[ $post ] ) ) {
				$known[ $post ] = $this->rights->object( $user, $post ) || ( $site && true !== ( $this->exists )( $post ) );
			}

			if ( $known[ $post ] ) {
				$out[ $rid ] = $row;
			}
		}

		return $out;
	}

	/**
	 * The rows counted by category (the ignored ones apart).
	 *
	 * @param array<string, array<string, mixed>> $rows The rows.
	 * @return array<string, int>
	 */
	private static function counts_of( array $rows ): array {
		$counts = array_fill_keys( Reason::CATEGORIES, 0 );
		$ignore = 0;

		foreach ( $rows as $row ) {
			if ( 1 === $row['ig'] ) {
				++$ignore;

				continue;
			}

			++$counts[ $row['cl'] ];
		}

		$counts['ignored'] = $ignore;

		return $counts;
	}

	/**
	 * One row as the screen and the tools show it: fixed words, numbers and the addresses that were in the content of the site. The source post is named
	 * only because the caller was allowed to see this row.
	 *
	 * @param string                    $rid  The identifier.
	 * @param array<string, mixed>      $row  The stored row.
	 * @param array<string, mixed>|null $item The candidate that waits for this result, null when there is none.
	 * @return array<string, mixed>
	 */
	private function view( string $rid, array $row, ?array $item ): array {
		$chain = array();

		foreach ( $row['ch'] as $hop ) {
			$chain[] = array(
				'status' => $hop[0],
				'url'    => $hop[1],
			);
		}

		return array(
			'id'            => $rid,
			'post_id'       => $row['p'],
			'source_title'  => null === $this->title ? '' : (string) ( $this->title )( $row['p'] ),
			'url'           => $row['u'],
			'fragment'      => $row['fr'],
			'internal'      => 1 === $row['i'],
			'category'      => $row['cl'],
			'reason'        => $row['rs'],
			'status'        => $row['st'],
			'checked_at'    => $row['at'],
			'chain'         => $chain,
			'final_url'     => $row['fu'],
			'ignored'       => 1 === $row['ig'],
			'redirect_rule' => $row['rd'],
			'can_redirect'  => Reason::is_broken( $row['cl'] ) && 1 === $row['i'] && 0 === $row['rd'],
			'queued'        => null !== $item,
			'next_at'       => null === $item ? null : $item['n'],
			'attempts'      => null === $item ? 0 : $item['a'],
		);
	}

	/**
	 * The identifiers of a bulk call: each a well-formed identifier, each once, at most Limits::BULK_IDS and at least one; null otherwise.
	 *
	 * @param array<int, string> $rids The identifiers as they came.
	 * @phpstan-param list<string> $rids
	 * @return list<string>|null
	 */
	private function identifiers( array $rids ): ?array {
		$list = array();

		foreach ( $rids as $rid ) {
			if ( null === ResultState::parse_rid( $rid ) ) {
				return null;
			}

			$list[ $rid ] = $rid;
		}

		return array() === $list || count( $list ) > Limits::BULK_IDS ? null : array_values( $list );
	}

	/**
	 * The identifiers whose source the person may work on (the right to edit the post and the CONTENT permission), each judged on its own. A row that does
	 * not exist is not told apart from one the person may not know about.
	 *
	 * @param array<int, string> $rids The identifiers.
	 * @param int                $user The person.
	 * @phpstan-param list<string> $rids
	 * @return list<string>
	 */
	private function allowed_rows( array $rids, int $user ): array {
		$posts = array();

		foreach ( $rids as $rid ) {
			$parts = ResultState::parse_rid( $rid );

			if ( null !== $parts ) {
				$posts[ $parts[0] ] = $parts[0];
			}
		}

		if ( null !== $this->warm && array() !== $posts ) {
			( $this->warm )( array_values( $posts ) );
		}

		$known   = array();
		$allowed = array();

		foreach ( $rids as $rid ) {
			$parts = ResultState::parse_rid( $rid );

			if ( null === $parts ) {
				continue;
			}

			$known[ $parts[0] ] ??= $this->rights->post( $user, $parts[0] );

			if ( $known[ $parts[0] ] ) {
				$allowed[] = $rid;
			}
		}

		return $allowed;
	}

	/**
	 * The result for a queue write that did not end well, null when it did.
	 *
	 * @param string $status The status of Store::update().
	 */
	private static function queue_fault( string $status ): ?Result {
		return match ( $status ) {
			Store::BLOCKED => new Result( Result::BLOCKED, 'queue' ),
			Store::CONFLICT => new Result( Result::BUSY ),
			Store::FAILED, Store::TOO_LARGE => new Result( Result::FAILED, 'queue' ),
			default => null,
		};
	}

	/**
	 * The result for a history write that did not end well, null when it did.
	 *
	 * @param string $status The status of Store::update().
	 */
	private static function results_fault( string $status ): ?Result {
		return match ( $status ) {
			Store::BLOCKED => new Result( Result::BLOCKED, 'results' ),
			Store::CONFLICT => new Result( Result::BUSY ),
			Store::FAILED, Store::TOO_LARGE => new Result( Result::FAILED, 'results' ),
			default => null,
		};
	}
}
