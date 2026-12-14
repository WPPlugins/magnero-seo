<?php
/**
 * The working document of the propagation of schema changes to the sitemap lastmod.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

/**
 * What the bounded background work that carries a change of the schema output to the lastmod of the pages still has to do, and what the last piece of it did: a few tasks, first in first out, each
 * of them a plain value with its own position, so a crash, a retry or a second runner can continue it and none of them can do it twice. It is working state, never authored data: nothing in it is the
 * text of a post, a value of a template or a secret (only identifiers, selectors, counters and times).
 *
 * The kinds of a task:
 *
 *  - LIBRARY: the template library was committed. "rev" is the revision of the library the task was made for; "sel" are the selectors of the posts that the old and the new condition of every changed
 *    template can reach (TemplateEffect::selectors()); "at" is the time of the commit, the date every page that really changed gets.
 *  - TOGGLE (stored as "switch"): the schema module was switched on or off ("on" is the new state). The posts it walks are those that have a schema document of their own and those the effective templates of the live library
 *    reach, derived at the time of the walk ("sel" is empty).
 *  - TERM: a term that a template depends on was deleted. "ids" are the posts that had it, read before it went (at most Limits::PROPAGATION_IDS, "partial" when there were more).
 *
 * A task is PENDING (not started), RUNNING (a piece was done; "cursor" says where) or PAUSED (it needs a person: the library could not be read, or a run was stopped by a failure; "why" says which). The
 * cursor is the index of the scope being walked (a selector, or an ID of the snapshot) and the last post ID that was handled in it. Counters are totals of the task: seen, stamped, same, skipped, failed.
 *
 * What a stored value can be (from_array()): absent (never written), current (version 1 and every field in its place and in its bound), blocked (a version this build does not know) or corrupt (anything else:
 * a field that is missing or is not exactly what the table above says, a task over a bound, an identifier twice). A blocked or corrupt document is never replaced by a write. Pure: the storage, the
 * encoding and the size check belong to the adapter.
 *
 * @phpstan-type Selector array{kind: string, subject: string, id: int}
 * @phpstan-type Counts array{seen: int, stamped: int, same: int, skipped: int, failed: int}
 * @phpstan-type Task array{id: string, kind: string, at: int, user: int, rev: string, on: bool, sel: list<array{kind: string, subject: string, id: int}>, ids: list<int>, cursor: array{scope: int, after: int}, counts: array{seen: int, stamped: int, same: int, skipped: int, failed: int}, state: string, why: string, partial: bool}
 * @phpstan-type Last array{id: string, kind: string, at: int, done: int, why: string, partial: bool, counts: array{seen: int, stamped: int, same: int, skipped: int, failed: int}}
 */
final class PropagationState {

	public const ABSENT  = 'absent';
	public const CURRENT = 'current';
	public const BLOCKED = 'blocked';
	public const CORRUPT = 'corrupt';

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	public const LIBRARY = 'library';
	public const TOGGLE  = 'switch';
	public const TERM    = 'term';

	/**
	 * The kinds of a task.
	 */
	public const KINDS = array( self::LIBRARY, self::TOGGLE, self::TERM );

	public const PENDING = 'pending';
	public const RUNNING = 'running';
	public const PAUSED  = 'paused';

	/**
	 * The states of a task.
	 */
	public const STATES = array( self::PENDING, self::RUNNING, self::PAUSED );

	/**
	 * The largest time a task or a result may carry (the largest lastmod).
	 */
	private const MAX_TIME = 253402300799;

	/**
	 * The largest counter, epoch and cursor value.
	 */
	private const MAX_COUNT = 2000000000;

	/**
	 * The keys of the document, of a task, of its counters, of its cursor, of a result and of a selector, each in the order they are stored.
	 */
	private const KEYS         = array( 'v', 'epoch', 'tasks', 'last' );
	private const TASK_KEYS    = array( 'id', 'kind', 'at', 'user', 'rev', 'on', 'sel', 'ids', 'cursor', 'counts', 'state', 'why', 'partial' );
	private const COUNT_KEYS   = array( 'seen', 'stamped', 'same', 'skipped', 'failed' );
	private const CURSOR_KEYS  = array( 'scope', 'after' );
	private const LAST_KEYS    = array( 'id', 'kind', 'at', 'done', 'why', 'partial', 'counts' );
	private const SELECTOR_KEY = array( 'kind', 'subject', 'id' );

	/**
	 * Creates the document from tasks that were already accepted.
	 *
	 * @param int         $epoch The number of tasks that were ever announced (the next identifier is made of it).
	 * @param list<array> $tasks The tasks, in the order they are done.
	 * @param array|null  $last  What the last finished task did.
	 *
	 * @phpstan-param list<Task> $tasks
	 * @phpstan-param Last|null  $last
	 */
	private function __construct( private readonly int $epoch, private readonly array $tasks, private readonly ?array $last ) {
	}

	/**
	 * The document with no task and no result.
	 */
	public static function empty(): self {
		return new self( 0, array(), null );
	}

	/**
	 * Reads a stored value.
	 *
	 * @param mixed $stored The decoded stored value, null when nothing is stored.
	 * @return array{state: string, document: self}
	 */
	public static function from_array( mixed $stored ): array {
		if ( null === $stored ) {
			return array(
				'state'    => self::ABSENT,
				'document' => self::empty(),
			);
		}

		if ( ! is_array( $stored ) || array_is_list( $stored ) || ! is_int( $stored['v'] ?? null ) ) {
			return self::unreadable( self::CORRUPT );
		}

		if ( $stored['v'] > self::VERSION ) {
			return self::unreadable( self::BLOCKED );
		}

		if ( $stored['v'] < 1 || array_keys( $stored ) !== self::KEYS ) {
			return self::unreadable( self::CORRUPT );
		}

		$epoch = self::count_of( $stored['epoch'] );
		$list  = $stored['tasks'];
		$last  = $stored['last'];

		if ( null === $epoch || ! is_array( $list ) || ( array() !== $list && ! array_is_list( $list ) ) || count( $list ) > Limits::PROPAGATION_TASKS ) {
			return self::unreadable( self::CORRUPT );
		}

		$tasks = array();
		$seen  = array();

		foreach ( $list as $item ) {
			$task = self::task( $item );

			if ( null === $task || isset( $seen[ $task['id'] ] ) ) {
				return self::unreadable( self::CORRUPT );
			}

			$seen[ $task['id'] ] = true;
			$tasks[]             = $task;
		}

		if ( null !== $last ) {
			$last = self::result( $last );

			if ( null === $last ) {
				return self::unreadable( self::CORRUPT );
			}
		}

		return array(
			'state'    => self::CURRENT,
			'document' => new self( $epoch, $tasks, $last ),
		);
	}

	/**
	 * A new task.
	 *
	 * @param int                                                 $epoch   The epoch the task is announced in (it makes the identifier).
	 * @param string                                              $kind    One of KINDS.
	 * @param int                                                 $at      The time of the change, Unix seconds.
	 * @param int                                                 $user    The user that caused it, 0 for none.
	 * @param string                                              $rev     The revision of the library (LIBRARY), an empty text for the other kinds.
	 * @param bool                                                $on      The new state of the module (TOGGLE).
	 * @param list<array{kind: string, subject: string, id: int}> $sel     The selectors (LIBRARY).
	 * @param array                                               $ids     The snapshot of the posts (TERM).
	 * @param bool                                                $partial Whether the selectors or the snapshot are not all there was.
	 * @return array{id: string, kind: string, at: int, user: int, rev: string, on: bool, sel: list<array{kind: string, subject: string, id: int}>, ids: list<int>, cursor: array{scope: int, after: int}, counts: array{seen: int, stamped: int, same: int, skipped: int, failed: int}, state: string, why: string, partial: bool}
	 *
	 * @phpstan-param list<int> $ids
	 */
	public static function make( int $epoch, string $kind, int $at, int $user, string $rev, bool $on, array $sel, array $ids, bool $partial ): array {
		return array(
			'id'      => 'p' . $epoch,
			'kind'    => $kind,
			'at'      => $at,
			'user'    => $user,
			'rev'     => $rev,
			'on'      => $on,
			'sel'     => $sel,
			'ids'     => $ids,
			'cursor'  => array(
				'scope' => 0,
				'after' => 0,
			),
			'counts'  => array(
				'seen'    => 0,
				'stamped' => 0,
				'same'    => 0,
				'skipped' => 0,
				'failed'  => 0,
			),
			'state'   => self::PENDING,
			'why'     => '',
			'partial' => $partial,
		);
	}

	/**
	 * The task after a batch of work: the new position, the counters grown by what the batch did, running.
	 *
	 * @param array $task   The task as it is stored now.
	 * @param array $cursor The new position: the index of the scope and the last post ID handled in it.
	 * @param array $delta  What the batch did: the five counters.
	 * @return array
	 *
	 * @phpstan-param Task $task
	 * @phpstan-param array{scope: int, after: int} $cursor
	 * @phpstan-param Counts $delta
	 * @phpstan-return Task
	 */
	public static function advanced( array $task, array $cursor, array $delta ): array {
		return self::rebuild( $task, $task['at'], $task['rev'], $task['sel'], $cursor, self::summed( $task['counts'], $delta ), self::RUNNING, '', $task['partial'] );
	}

	/**
	 * The task stopped for a reason a person has to look at: the same position and counters, paused.
	 *
	 * @param array  $task The task as it is stored now.
	 * @param string $why  The fixed word of the reason: lower case letters, digits and underscores.
	 * @return array
	 *
	 * @phpstan-param Task $task
	 * @phpstan-return Task
	 */
	public static function paused( array $task, string $why ): array {
		return self::rebuild( $task, $task['at'], $task['rev'], $task['sel'], $task['cursor'], $task['counts'], self::PAUSED, $why, $task['partial'] );
	}

	/**
	 * The task started again from where it is: pending, without a reason.
	 *
	 * @param array $task The task as it is stored now.
	 * @return array
	 *
	 * @phpstan-param Task $task
	 * @phpstan-return Task
	 */
	public static function resumed( array $task ): array {
		return self::rebuild( $task, $task['at'], $task['rev'], $task['sel'], $task['cursor'], $task['counts'], self::PENDING, '', $task['partial'] );
	}

	/**
	 * The task made again for another library (or another time of the change): the new time, revision and selectors, the position at the start, the counters grown by what the batch did.
	 *
	 * @param array  $task    The task as it is stored now.
	 * @param int    $at      The new time of the change.
	 * @param string $rev     The revision of the library the task is made for now.
	 * @param array  $sel     The new selectors.
	 * @param bool   $partial Whether the selectors are not all there are.
	 * @param array  $delta   What the batch did: the five counters.
	 * @return array
	 *
	 * @phpstan-param Task $task
	 * @phpstan-param list<Selector> $sel
	 * @phpstan-param Counts $delta
	 * @phpstan-return Task
	 */
	public static function replanned( array $task, int $at, string $rev, array $sel, bool $partial, array $delta ): array {
		$start = array(
			'scope' => 0,
			'after' => 0,
		);

		return self::rebuild( $task, $at, $rev, $sel, $start, self::summed( $task['counts'], $delta ), self::PENDING, '', $partial );
	}

	/**
	 * The result of a task that ended: what is kept of it as "last".
	 *
	 * @param array  $task The task.
	 * @param int    $done The time it ended, Unix seconds.
	 * @param string $why  Why it ended other than by being done: a fixed word, an empty text for done.
	 * @return array{id: string, kind: string, at: int, done: int, why: string, partial: bool, counts: array{seen: int, stamped: int, same: int, skipped: int, failed: int}}
	 *
	 * @phpstan-param Task $task
	 */
	public static function ended( array $task, int $done, string $why ): array {
		return array(
			'id'      => $task['id'],
			'kind'    => $task['kind'],
			'at'      => $task['at'],
			'done'    => $done,
			'why'     => $why,
			'partial' => $task['partial'],
			'counts'  => $task['counts'],
		);
	}

	/**
	 * The number of tasks that were ever announced.
	 */
	public function epoch(): int {
		return $this->epoch;
	}

	/**
	 * The tasks, in the order they are done.
	 *
	 * @return list<array>
	 *
	 * @phpstan-return list<Task>
	 */
	public function tasks(): array {
		return $this->tasks;
	}

	/**
	 * What the last finished task did, null for none.
	 *
	 * @return array|null
	 *
	 * @phpstan-return Last|null
	 */
	public function last(): ?array {
		return $this->last;
	}

	/**
	 * The task that is done next: the first that is not paused, null when there is none.
	 *
	 * @return array|null
	 *
	 * @phpstan-return Task|null
	 */
	public function runnable(): ?array {
		foreach ( $this->tasks as $task ) {
			if ( self::PAUSED !== $task['state'] ) {
				return $task;
			}
		}

		return null;
	}

	/**
	 * The task of a kind that is already there (of any state), the first one, null for none.
	 *
	 * @param string $kind One of KINDS.
	 * @return array|null
	 *
	 * @phpstan-return Task|null
	 */
	public function of_kind( string $kind ): ?array {
		foreach ( $this->tasks as $task ) {
			if ( $kind === $task['kind'] ) {
				return $task;
			}
		}

		return null;
	}

	/**
	 * The task with an identifier, null for none.
	 *
	 * @param string $id The identifier.
	 * @return array|null
	 *
	 * @phpstan-return Task|null
	 */
	public function find( string $id ): ?array {
		foreach ( $this->tasks as $task ) {
			if ( $id === $task['id'] ) {
				return $task;
			}
		}

		return null;
	}

	/**
	 * The document with a task added at the end, or replacing the one with its identifier (it keeps its place).
	 *
	 * @param array $task The task.
	 * @return self|null Null when the document would hold more than Limits::PROPAGATION_TASKS tasks.
	 *
	 * @phpstan-param Task $task
	 */
	public function with_task( array $task ): ?self {
		$tasks    = array();
		$replaced = false;

		foreach ( $this->tasks as $existing ) {
			if ( $existing['id'] === $task['id'] ) {
				$tasks[]  = $task;
				$replaced = true;

				continue;
			}

			$tasks[] = $existing;
		}

		if ( ! $replaced ) {
			$tasks[] = $task;
		}

		return count( $tasks ) > Limits::PROPAGATION_TASKS ? null : new self( $this->epoch, $tasks, $this->last );
	}

	/**
	 * The document without a task.
	 *
	 * @param string $id The identifier of the task.
	 */
	public function without( string $id ): self {
		return new self( $this->epoch, array_values( array_filter( $this->tasks, static fn ( array $task ): bool => $task['id'] !== $id ) ), $this->last );
	}

	/**
	 * The document with the result of the last finished task.
	 *
	 * @param array $last The result (ended()).
	 *
	 * @phpstan-param Last $last
	 */
	public function with_last( array $last ): self {
		return new self( $this->epoch, $this->tasks, $last );
	}

	/**
	 * The document one announcement later: the epoch is one more, so the next task has an identifier no earlier task had.
	 */
	public function announced(): self {
		return new self( min( self::MAX_COUNT, $this->epoch + 1 ), $this->tasks, $this->last );
	}

	/**
	 * The document as plain data, in the order the keys are stored.
	 *
	 * @return array{v: int, epoch: int, tasks: list<array>, last: array|null}
	 *
	 * @phpstan-return array{v: int, epoch: int, tasks: list<Task>, last: Last|null}
	 */
	public function to_array(): array {
		return array(
			'v'     => self::VERSION,
			'epoch' => $this->epoch,
			'tasks' => $this->tasks,
			'last'  => $this->last,
		);
	}

	/**
	 * The revision of the document: 20 hexadecimal digits.
	 */
	public function revision(): string {
		return Canonical::revision( $this->to_array() );
	}

	/**
	 * The task with some of its parts changed and the rest as it was, in the order the keys are stored.
	 *
	 * @param array  $task    The task.
	 * @param int    $at      The time of the change.
	 * @param string $rev     The revision of the library.
	 * @param array  $sel     The selectors.
	 * @param array  $cursor  The position.
	 * @param array  $counts  The counters.
	 * @param string $state   One of STATES.
	 * @param string $why     The fixed word of the reason, an empty text for none.
	 * @param bool   $partial Whether the selectors or the snapshot are not all there was.
	 * @return array
	 *
	 * @phpstan-param Task $task
	 * @phpstan-param list<Selector> $sel
	 * @phpstan-param array{scope: int, after: int} $cursor
	 * @phpstan-param Counts $counts
	 * @phpstan-return Task
	 */
	private static function rebuild( array $task, int $at, string $rev, array $sel, array $cursor, array $counts, string $state, string $why, bool $partial ): array {
		return array(
			'id'      => $task['id'],
			'kind'    => $task['kind'],
			'at'      => $at,
			'user'    => $task['user'],
			'rev'     => $rev,
			'on'      => $task['on'],
			'sel'     => $sel,
			'ids'     => $task['ids'],
			'cursor'  => $cursor,
			'counts'  => $counts,
			'state'   => $state,
			'why'     => $why,
			'partial' => $partial,
		);
	}

	/**
	 * The counters of a task grown by what a batch did, each kept under the largest count.
	 *
	 * @param array $counts The counters.
	 * @param array $delta  What the batch did.
	 * @return array
	 *
	 * @phpstan-param Counts $counts
	 * @phpstan-param Counts $delta
	 * @phpstan-return Counts
	 */
	private static function summed( array $counts, array $delta ): array {
		return array(
			'seen'    => min( self::MAX_COUNT, $counts['seen'] + $delta['seen'] ),
			'stamped' => min( self::MAX_COUNT, $counts['stamped'] + $delta['stamped'] ),
			'same'    => min( self::MAX_COUNT, $counts['same'] + $delta['same'] ),
			'skipped' => min( self::MAX_COUNT, $counts['skipped'] + $delta['skipped'] ),
			'failed'  => min( self::MAX_COUNT, $counts['failed'] + $delta['failed'] ),
		);
	}

	/**
	 * Reads one task strictly: every key in its place and in its bound, and the fields that belong to the kind and only those.
	 *
	 * @param mixed $raw The candidate.
	 * @return array|null
	 *
	 * @phpstan-return Task|null
	 */
	private static function task( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || array_keys( $raw ) !== self::TASK_KEYS ) {
			return null;
		}

		$id     = $raw['id'];
		$kind   = $raw['kind'];
		$at     = $raw['at'];
		$user   = self::count_of( $raw['user'] );
		$rev    = $raw['rev'];
		$cursor = self::cursor( $raw['cursor'] );
		$counts = self::counts( $raw['counts'] );
		$sel    = self::selectors( $raw['sel'] );
		$ids    = self::post_ids( $raw['ids'] );

		if ( ! is_string( $id ) || 1 !== preg_match( '/\Ap[1-9][0-9]{0,9}\z/', $id ) || ! is_string( $kind ) || ! in_array( $kind, self::KINDS, true ) ) {
			return null;
		}

		if ( ! is_int( $at ) || $at < 1 || $at > self::MAX_TIME || null === $user || ! is_string( $rev ) || ! is_bool( $raw['on'] ) || ! is_bool( $raw['partial'] ) ) {
			return null;
		}

		if ( null === $cursor || null === $counts || null === $sel || null === $ids ) {
			return null;
		}

		if ( ! is_string( $raw['state'] ) || ! in_array( $raw['state'], self::STATES, true ) || ! is_string( $raw['why'] ) || 1 !== preg_match( '/\A[a-z0-9_]{0,40}\z/', $raw['why'] ) ) {
			return null;
		}

		// What belongs to a kind and nothing else: a library task has a revision and selectors; a switch task says the new state; a term task has the snapshot.
		$shape = match ( $kind ) {
			self::LIBRARY => 1 === preg_match( '/\A[0-9a-f]{20}\z/', $rev ) && array() === $ids && false === $raw['on'],
			self::TOGGLE => '' === $rev && array() === $sel && array() === $ids,
			default => '' === $rev && array() === $sel && false === $raw['on'],
		};

		if ( ! $shape ) {
			return null;
		}

		return array(
			'id'      => $id,
			'kind'    => $kind,
			'at'      => $at,
			'user'    => $user,
			'rev'     => $rev,
			'on'      => $raw['on'],
			'sel'     => $sel,
			'ids'     => $ids,
			'cursor'  => $cursor,
			'counts'  => $counts,
			'state'   => $raw['state'],
			'why'     => $raw['why'],
			'partial' => $raw['partial'],
		);
	}

	/**
	 * Reads the result of a finished task strictly.
	 *
	 * @param mixed $raw The candidate.
	 * @return array|null
	 *
	 * @phpstan-return Last|null
	 */
	private static function result( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || array_keys( $raw ) !== self::LAST_KEYS ) {
			return null;
		}

		$counts = self::counts( $raw['counts'] );

		if ( ! is_string( $raw['id'] ) || 1 !== preg_match( '/\Ap[1-9][0-9]{0,9}\z/', $raw['id'] ) || ! is_string( $raw['kind'] ) || ! in_array( $raw['kind'], self::KINDS, true ) ) {
			return null;
		}

		if ( ! is_int( $raw['at'] ) || $raw['at'] < 1 || $raw['at'] > self::MAX_TIME || ! is_int( $raw['done'] ) || $raw['done'] < 1 || $raw['done'] > self::MAX_TIME ) {
			return null;
		}

		if ( ! is_string( $raw['why'] ) || 1 !== preg_match( '/\A[a-z0-9_]{0,40}\z/', $raw['why'] ) || ! is_bool( $raw['partial'] ) || null === $counts ) {
			return null;
		}

		return array(
			'id'      => $raw['id'],
			'kind'    => $raw['kind'],
			'at'      => $raw['at'],
			'done'    => $raw['done'],
			'why'     => $raw['why'],
			'partial' => $raw['partial'],
			'counts'  => $counts,
		);
	}

	/**
	 * Reads the position of a task.
	 *
	 * @param mixed $raw The candidate.
	 * @return array{scope: int, after: int}|null
	 */
	private static function cursor( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || array_keys( $raw ) !== self::CURSOR_KEYS ) {
			return null;
		}

		$scope = self::count_of( $raw['scope'] );
		$after = self::count_of( $raw['after'] );

		return null === $scope || null === $after ? null : array(
			'scope' => $scope,
			'after' => $after,
		);
	}

	/**
	 * Reads the counters of a task.
	 *
	 * @param mixed $raw The candidate.
	 * @return array{seen: int, stamped: int, same: int, skipped: int, failed: int}|null
	 */
	private static function counts( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || array_keys( $raw ) !== self::COUNT_KEYS ) {
			return null;
		}

		$seen    = self::count_of( $raw['seen'] );
		$stamped = self::count_of( $raw['stamped'] );
		$same    = self::count_of( $raw['same'] );
		$skipped = self::count_of( $raw['skipped'] );
		$failed  = self::count_of( $raw['failed'] );

		if ( null === $seen || null === $stamped || null === $same || null === $skipped || null === $failed ) {
			return null;
		}

		return array(
			'seen'    => $seen,
			'stamped' => $stamped,
			'same'    => $same,
			'skipped' => $skipped,
			'failed'  => $failed,
		);
	}

	/**
	 * Reads the selectors of a task: at most Limits::PROPAGATION_SELECTORS, each of exactly a kind, a slug and an ID.
	 *
	 * @param mixed $raw The candidate.
	 * @return list<array{kind: string, subject: string, id: int}>|null
	 */
	private static function selectors( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && ! array_is_list( $raw ) ) || count( $raw ) > Limits::PROPAGATION_SELECTORS ) {
			return null;
		}

		$out = array();

		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) || array_keys( $item ) !== self::SELECTOR_KEY || ! is_string( $item['kind'] ) || ! in_array( $item['kind'], Condition::KINDS, true ) ) {
				return null;
			}

			$id = self::count_of( $item['id'] );

			if ( ! is_string( $item['subject'] ) || 1 !== preg_match( '/\A[a-z0-9_-]{0,32}\z/', $item['subject'] ) || null === $id ) {
				return null;
			}

			$out[] = array(
				'kind'    => $item['kind'],
				'subject' => $item['subject'],
				'id'      => $id,
			);
		}

		return $out;
	}

	/**
	 * Reads the snapshot of the posts of a task: at most Limits::PROPAGATION_IDS positive whole numbers.
	 *
	 * @param mixed $raw The candidate.
	 * @return list<int>|null
	 */
	private static function post_ids( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && ! array_is_list( $raw ) ) || count( $raw ) > Limits::PROPAGATION_IDS ) {
			return null;
		}

		$out = array();

		foreach ( $raw as $item ) {
			if ( ! is_int( $item ) || $item < 1 || $item > self::MAX_COUNT ) {
				return null;
			}

			$out[] = $item;
		}

		return $out;
	}

	/**
	 * A whole number from 0 to the largest count, null for anything else.
	 *
	 * @param mixed $value The candidate.
	 */
	private static function count_of( mixed $value ): ?int {
		return is_int( $value ) && $value >= 0 && $value <= self::MAX_COUNT ? $value : null;
	}

	/**
	 * The answer for a stored value that cannot be used.
	 *
	 * @param string $state BLOCKED or CORRUPT.
	 * @return array{state: string, document: self}
	 */
	private static function unreadable( string $state ): array {
		return array(
			'state'    => $state,
			'document' => self::empty(),
		);
	}
}
