<?php
/**
 * Carries a change of the schema output to the lastmod of the pages it changed, in bounded batches.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use Closure;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PropagationState;
use MagneroSEO\Domain\Schema\Advanced\TemplateDocument;
use MagneroSEO\Domain\Schema\Advanced\TemplateEffect;
use MagneroSEO\Infrastructure\Queue\Batch;
use MagneroSEO\Infrastructure\Queue\Budget;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\Queue\Runner;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ModificationStore;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ModificationTracker;
use Throwable;

/**
 * What the sitemap lastmod needs when the output of the schema module changes for pages without any event of the pages: the template library was committed (a template appeared, went, or
 * started to reach other posts), the schema module was switched on or off, or a term a template depends on was deleted. It keeps the work as tasks in a small working document
 * (PropagationStore, PropagationState), one bounded batch at a time, as a job of the shared queue (PropagationHandler); announcing a change only writes a task, never walks a post.
 *
 * Announcing (announce_library(), announce_switch(), announce_terms()): each writes or replaces a task by compare-and-swap and answers a fixed word. QUEUED: a task waits. NOTHING: there is nothing to
 * carry (a change of a name, a template that stays inert, a library that is back to what it was, a term no template depends on). SCHEMA_OFF: the module is off, so no page prints anything of it. REFUSED:
 * the working document is of a newer version or damaged and is not replaced. OVER_CAPACITY: more tasks wait than the document may hold. FAILED: something could not be written.
 *
 * The library task, which is the one that needs a proof. A page changed by a commit of the library when what its templates make it print differs between the library before and the library after
 * (TemplateEffects::digest_with(), through the very runtime a preview uses). The library before is kept for the task (PropagationStore::put_base()): the first commit that waits keeps it, the later commits
 * of the same task keep that same copy, so the proof compares the live library with the state before ALL of them and the date is the time of the LAST commit (a page is never given a date earlier than the
 * change that moved it, and never a date after the clock). The posts it walks are those the old and the new condition of every changed template can reach (TemplateEffect::selectors()), by selector (one
 * post, the posts of one term, the posts of one type), published and viewable only, a keyset page at a time (PostCandidates). For each post the tracker is told (ModificationTracker::propagated()): the
 * time of the commit, the proof, and the digest of the template nodes after. A page whose digests are the same gets no date at all: the proof is false, and the record is only settled when it already
 * disagreed with the page. The record writes are idempotent compare-and-swaps decided on the exact stored text, so a batch that is repeated after a crash, a retry or a second runner never raises a date
 * a second time.
 *
 * A library that is not the one a task was made for (it was written by a path that does not announce its commits, or two commits raced) is found at the next batch, because the task carries the
 * revision it was made for: the task is planned again from the live library with the time it was seen. The same is true at the end of a walk: a library that moved while the walk ran makes a new walk.
 * A library that cannot be read pauses the task (a person has to look at it); a module that is switched off ends it.
 *
 * Switch and term tasks have no proof to compute and are settled against the record of each page (ModificationTracker::switched(), ModificationTracker::observe()): a record that already agrees with
 * the page is left alone, one that disagrees is stamped. The term task works on a snapshot of the posts that had the term, read before it was deleted (after it is gone nobody can read it); a term with
 * more posts than the snapshot holds is said to be partial, and the posts beyond it are settled by their own next event.
 *
 * Cost and bounds: at most Limits::PROPAGATION_TASKS tasks, Limits::PROPAGATION_SELECTORS selectors and Limits::PROPAGATION_IDS snapshot posts, at most the budget of the queue per batch (25 posts, 8 seconds),
 * two previews per post for a library task, none for the others besides the digest the tracker reads.
 *
 * Counters of a task: seen, stamped (a record was written), same (the record already agreed), skipped (not a tracked post, or its nodes could not be read), failed (the record is one that no later try changes:
 * it belongs to a newer build, or it is damaged).
 *
 * A page whose record could not be written for a reason a later try may get through (the write failed, or another writer kept changing the record) is never passed: the position of the walk stands in
 * front of it, nothing behind it is touched, and it is counted as neither seen nor failed until it is settled. When pages in front of it were settled in the same batch that is progress and the next batch
 * starts at the page; a batch that settles nothing is a failed attempt of the job (the queue repeats it after 30 and 120 seconds), and at the last attempt the queue allows the task is paused at that page
 * with the reason STUCK (a person looks at it and resumes it; the other tasks go on). A task is never finished with a page that was not settled.
 *
 * The copy of the library belongs to the task it was made for (PropagationStore): the task reads only its own copy and, when it ends, removes only its own copy, so the task of the next commit keeps the
 * copy it made even when it is announced between the end of the task before it and that task's cleanup.
 *
 * @phpstan-import-type Task from PropagationState
 * @phpstan-import-type Counts from PropagationState
 */
final class Propagation {

	public const QUEUED        = 'queued';
	public const NOTHING       = 'nothing';
	public const SCHEMA_OFF    = 'schema_off';
	public const REFUSED       = 'refused';
	public const OVER_CAPACITY = 'over_capacity';
	public const FAILED        = 'failed';

	/**
	 * The reason a task is paused at a page whose record could not be written, at the last attempt the queue allows.
	 */
	public const STUCK = 'record_write_failed';

	/**
	 * What an announcement of a library answers to itself when another announcement came in between its read and its write (it starts again, a few times).
	 */
	private const RACED = 'raced';

	/**
	 * How many times an announcement of a library starts again when another announcement came in between.
	 */
	private const ANNOUNCE_TRIES = 3;

	/**
	 * What a page counts as when its record could not be written for a reason a later try may get through: it is not counted at all and the walk stands in front of it.
	 */
	private const RETRY = 'retry';

	/**
	 * What a counter is called for each answer of the tracker. A refused record (it belongs to a newer build) and a damaged one are failures no later try changes, and are counted as failed; any
	 * other answer (a conflict, a write that failed) is RETRY.
	 */
	private const COUNTED = array(
		ModificationStore::WRITTEN   => 'stamped',
		ModificationStore::UNCHANGED => 'same',
		ModificationTracker::SKIPPED => 'skipped',
		ModificationStore::REFUSED   => 'failed',
		ModificationStore::CORRUPT   => 'failed',
	);

	/**
	 * Creates the propagation.
	 *
	 * @param PropagationStore    $store      The storage of the tasks and of the copy of the library.
	 * @param TemplateStore       $templates  The storage of the template library.
	 * @param TemplateEffects     $effects    The reader of what the templates make a page print.
	 * @param PostCandidates      $candidates The reader of the posts a selector reaches.
	 * @param ModificationTracker $tracker    The tracker of the modification records.
	 * @param SettingsRepository  $settings   The site settings (the schema switch).
	 * @param Closure|null        $clock      Gives the current Unix time; time() when null.
	 */
	public function __construct(
		private readonly PropagationStore $store,
		private readonly TemplateStore $templates,
		private readonly TemplateEffects $effects,
		private readonly PostCandidates $candidates,
		private readonly ModificationTracker $tracker,
		private readonly SettingsRepository $settings,
		private readonly ?Closure $clock = null,
	) {
	}

	/**
	 * A commit of the template library: the library before, the library after and the time of the commit.
	 *
	 * @param TemplateDocument $before The library before the commit (an empty one when there was none).
	 * @param TemplateDocument $after  The library after.
	 * @param int              $at     The time of the commit, Unix seconds.
	 * @return string QUEUED, NOTHING, SCHEMA_OFF, REFUSED, OVER_CAPACITY or FAILED.
	 */
	public function announce_library( TemplateDocument $before, TemplateDocument $after, int $at ): string {
		for ( $try = 0; $try < self::ANNOUNCE_TRIES; ++$try ) {
			$word = $this->announce_library_once( $before, $after, $at );

			if ( self::RACED !== $word ) {
				return $word;
			}
		}

		return self::FAILED;
	}

	/**
	 * The schema module was switched on or off.
	 *
	 * @param bool $on The new state.
	 * @param int  $at The time of the switch, Unix seconds.
	 * @return string QUEUED, REFUSED, OVER_CAPACITY or FAILED.
	 */
	public function announce_switch( bool $on, int $at ): string {
		$read = $this->store->read();

		if ( ! self::usable( $read['state'] ) ) {
			return self::REFUSED;
		}

		$user   = get_current_user_id();
		$over   = false;
		$result = $this->store->change(
			static function ( PropagationState $state ) use ( $on, $at, $user, &$over ): ?PropagationState {
				$existing = $state->of_kind( PropagationState::TOGGLE );
				$next     = $state->announced();
				$task     = PropagationState::make( $next->epoch(), PropagationState::TOGGLE, $at, $user, '', $on, array(), array(), false );

				// A switch that waits is made again with its identifier: only the last state of the module matters.
				if ( null !== $existing ) {
					$task['id'] = $existing['id'];
				}

				$changed = $next->with_task( $task );
				$over    = null === $changed;

				return $changed;
			}
		);

		return $this->announced( $result['status'], $over, false );
	}

	/**
	 * A term is about to be deleted: when a template depends on it, the posts that have it are the posts the deletion changes, and after it nobody can read them, so they are read now.
	 *
	 * @param int    $term_id  The term ID.
	 * @param string $taxonomy The taxonomy slug.
	 * @param int    $at       The time, Unix seconds.
	 * @return string QUEUED, NOTHING, SCHEMA_OFF, REFUSED, OVER_CAPACITY or FAILED.
	 */
	public function announce_terms( int $term_id, string $taxonomy, int $at ): string {
		if ( ! $this->settings->get()->schema_enabled() ) {
			return self::SCHEMA_OFF;
		}

		$library = $this->templates->cached();

		if ( TemplateDocument::CURRENT !== $library['state'] || ! TemplateEffect::references( $library['document'], $taxonomy, $term_id ) ) {
			return self::NOTHING;
		}

		$ids = $this->candidates->of_term( $taxonomy, $term_id, Limits::PROPAGATION_IDS + 1 );

		if ( null === $ids ) {
			return self::FAILED;
		}

		if ( array() === $ids ) {
			return self::NOTHING;
		}

		$read = $this->store->read();

		if ( ! self::usable( $read['state'] ) ) {
			return self::REFUSED;
		}

		$partial = count( $ids ) > Limits::PROPAGATION_IDS;
		$posts   = array_slice( $ids, 0, Limits::PROPAGATION_IDS );
		$user    = get_current_user_id();
		$over    = false;
		$result  = $this->store->change(
			static function ( PropagationState $state ) use ( $at, $user, $posts, $partial, &$over ): ?PropagationState {
				$next    = $state->announced();
				$changed = $next->with_task( PropagationState::make( $next->epoch(), PropagationState::TERM, $at, $user, '', false, array(), $posts, $partial ) );
				$over    = null === $changed;

				return $changed;
			}
		);

		return $this->announced( $result['status'], $over, false );
	}

	/**
	 * Whether pages whose terms of a taxonomy change are pages whose templates may change: the module is on and an effective template has a condition on a term of the taxonomy.
	 *
	 * @param string $taxonomy The taxonomy slug.
	 */
	public function watches( string $taxonomy ): bool {
		if ( ! $this->settings->get()->schema_enabled() ) {
			return false;
		}

		$library = $this->templates->cached();

		return TemplateDocument::CURRENT === $library['state'] && TemplateEffect::watches( $library['document'], $taxonomy );
	}

	/**
	 * Settles one page whose terms changed against its record (ModificationTracker::observe()).
	 *
	 * @param int $post_id The post ID.
	 * @return string WRITTEN, UNCHANGED, REFUSED, CONFLICT, CORRUPT, FAILED or SKIPPED.
	 */
	public function settle( int $post_id ): string {
		return $this->tracker->observe( $post_id );
	}

	/**
	 * Runs one bounded batch of the first task that is not paused (the work of the job of the queue).
	 *
	 * @param Job    $job    The job.
	 * @param Budget $budget What the batch may spend.
	 */
	public function run( Job $job, Budget $budget ): Batch {
		$read = $this->store->read();

		if ( ! self::usable( $read['state'] ) ) {
			return Batch::failed( 'state_unreadable' );
		}

		$task = $read['document']->runnable();

		if ( null === $task ) {
			return Batch::ok( true, $job->cursor, 'idle', 0 );
		}

		try {
			$step = $this->step( $task, $budget, $job->attempts );
		} catch ( Throwable ) {
			return Batch::failed( 'step_failed' );
		}

		if ( null === $step ) {
			return Batch::failed( 'candidates_failed' );
		}

		// A batch that settled nothing because a page could not be written is a failed attempt of the job (the queue repeats it after a delay), nothing it counted is reported.
		if ( '' !== $step['failure'] ) {
			return Batch::failed( $step['failure'] );
		}

		return Batch::ok( $step['done'], $job->cursor + 1, $task['kind'], max( 1, $step['handled'] ), $step['counts'] );
	}

	/**
	 * The state of the work as plain data: the tasks (identifiers, kinds, states, counters; never a post, a template or a value), what the last one did and whether the schema module is on. The
	 * job of the queue is not part of it.
	 *
	 * @return array{state: string, schema: bool, tasks: list<array<string, mixed>>, last: array<string, mixed>|null}
	 */
	public function status(): array {
		$read  = $this->store->read();
		$tasks = array();

		foreach ( $read['document']->tasks() as $task ) {
			$tasks[] = array(
				'id'        => $task['id'],
				'kind'      => $task['kind'],
				'state'     => $task['state'],
				'why'       => $task['why'],
				'at'        => $task['at'],
				'on'        => PropagationState::TOGGLE === $task['kind'] ? $task['on'] : null,
				'selectors' => count( $task['sel'] ),
				'posts'     => count( $task['ids'] ),
				'partial'   => $task['partial'],
				'counts'    => $task['counts'],
			);
		}

		return array(
			'state'  => $read['state'],
			'schema' => $this->settings->get()->schema_enabled(),
			'tasks'  => $tasks,
			'last'   => $read['document']->last(),
		);
	}

	/**
	 * Ends a task for good: it is removed and its result is kept. What it did stays done; what it did not do is settled by the next event of each page.
	 *
	 * @param string $id The identifier of the task.
	 * @return string "cancelled", "unknown", "refused" or "failed".
	 */
	public function cancel( string $id ): string {
		$read = $this->store->read();

		if ( ! self::usable( $read['state'] ) ) {
			return 'refused';
		}

		$task = $read['document']->find( $id );

		if ( null === $task ) {
			return 'unknown';
		}

		$result = $this->store->change(
			function ( PropagationState $state ) use ( $id ): ?PropagationState {
				$current = $state->find( $id );

				return null === $current ? null : $state->without( $id )->with_last( PropagationState::ended( $current, $this->now(), 'cancelled' ) );
			}
		);

		if ( PropagationStore::SAVED !== $result['status'] ) {
			return PropagationStore::UNCHANGED === $result['status'] ? 'unknown' : 'failed';
		}

		if ( PropagationState::LIBRARY === $task['kind'] ) {
			$this->store->drop_base( $task['id'] );
		}

		return 'cancelled';
	}

	/**
	 * Lets the paused tasks (one, or all of them) run again.
	 *
	 * @param string $id The identifier of the task, an empty text for every paused task.
	 * @return string "resumed" when a task was made runnable, "nothing" when none was paused, "unknown", "refused" or "failed".
	 */
	public function resume( string $id = '' ): string {
		$read = $this->store->read();

		if ( ! self::usable( $read['state'] ) ) {
			return 'refused';
		}

		if ( '' !== $id && null === $read['document']->find( $id ) ) {
			return 'unknown';
		}

		$result = $this->store->change(
			static function ( PropagationState $state ) use ( $id ): ?PropagationState {
				$changed = false;
				$next    = $state;

				foreach ( $state->tasks() as $task ) {
					if ( PropagationState::PAUSED !== $task['state'] || ( '' !== $id && $id !== $task['id'] ) ) {
						continue;
					}

					$next    = $next->with_task( PropagationState::resumed( $task ) ) ?? $next;
					$changed = true;
				}

				return $changed ? $next : null;
			}
		);

		if ( PropagationStore::UNCHANGED === $result['status'] ) {
			return 'nothing';
		}

		return PropagationStore::SAVED === $result['status'] ? 'resumed' : 'failed';
	}

	/**
	 * One attempt to announce a commit of the library.
	 *
	 * The copy of the library is written before the task (a batch that finds the task without its copy can prove nothing), so the copy has to name the task before the task exists: the identifier the
	 * task will have is the one of the task that waits, or the next one of the document that was read. The write of the task checks that it is that identifier; when another announcement came in
	 * between (it took the number, or it made the library task that waits) the copy that was just made is taken back (only this copy, by its task) and the answer is RACED: the caller starts again from
	 * what is stored now.
	 *
	 * @param TemplateDocument $before The library before the commit.
	 * @param TemplateDocument $after  The library after.
	 * @param int              $at     The time of the commit, Unix seconds.
	 * @return string QUEUED, NOTHING, SCHEMA_OFF, REFUSED, OVER_CAPACITY, FAILED or RACED.
	 */
	private function announce_library_once( TemplateDocument $before, TemplateDocument $after, int $at ): string {
		$read = $this->store->read();

		if ( ! self::usable( $read['state'] ) ) {
			return self::REFUSED;
		}

		$existing = $read['document']->of_kind( PropagationState::LIBRARY );

		// The module is off: no page prints a template node, so no page changed. What waits for the library, and its copy, can not be proven any more and goes: switching the module on later settles
		// every page that has anything to print.
		if ( ! $this->settings->get()->schema_enabled() ) {
			$this->end( $existing, $at, 'schema_off' );

			return self::SCHEMA_OFF;
		}

		// The state before all the commits that wait: the copy kept for the task that waits (a copy that names it), or the library this commit started from.
		$kept = null === $existing ? null : $this->store->base( $existing['id'] );
		$base = $kept ?? $before;
		$plan = TemplateEffect::selectors( $base, $after );

		if ( array() === $plan['selectors'] ) {
			// What changed (a name, an inert template, a change that was undone) moves no page: the task that waited, if any, has nothing left to carry.
			$this->end( $existing, $at, 'reverted' );

			return self::NOTHING;
		}

		// The task this announcement makes: the one that waits (made again), or the next one.
		$had_existing = null !== $existing;
		$id           = ! $had_existing ? 'p' . $read['document']->announced()->epoch() : $existing['id'];

		if ( null === $kept && ! $this->store->put_base( $base, $id ) ) {
			return self::RACED;
		}

		$revision = $after->revision();
		$user     = get_current_user_id();
		$over     = false;
		$raced    = false;
		$result   = $this->store->change(
			static function ( PropagationState $state ) use ( $plan, $revision, $at, $user, $id, $had_existing, &$over, &$raced ): ?PropagationState {
				$existing = $state->of_kind( PropagationState::LIBRARY );
				$next     = $state->announced();
				$task     = PropagationState::make( $next->epoch(), PropagationState::LIBRARY, $at, $user, $revision, false, $plan['selectors'], array(), ! $plan['complete'] );

				// A library task that waits is made again, with the identifier it had: the new library, the new selectors, the position at the start.
				if ( null !== $existing ) {
					$task['id'] = $existing['id'];
				}

				// The copy was made for one identifier and presence state, and another announcement raced in between: not written.
				$raced = ( null !== $existing ) !== $had_existing || $task['id'] !== $id;

				if ( $raced ) {
					return null;
				}

				$changed = $next->with_task( $task );
				$over    = null === $changed;

				return $changed;
			}
		);

		if ( $raced ) {
			// Only the copy that was made for this attempt goes; the copy of the task that waits (kept) is that task's.
			if ( null === $kept ) {
				$this->store->drop_base( $id );
			}

			return self::RACED;
		}

		return $this->announced( $result['status'], $over, null === $existing, $id );
	}

	/**
	 * Removes a task that is not needed (and its copy of the library when it is the library task), keeping its result.
	 *
	 * @param array|null $task The task, null for none.
	 * @param int        $at   The time, Unix seconds.
	 * @param string     $why  The fixed word of why it ended.
	 *
	 * @phpstan-param Task|null $task
	 */
	private function end( ?array $task, int $at, string $why ): void {
		// No task, nothing to end and nothing to clean up: a copy that is stored may be the copy of a task that is being announced at this very moment, and the next copy replaces a stale one.
		if ( null === $task ) {
			return;
		}

		$this->store->change(
			static function ( PropagationState $state ) use ( $task, $at, $why ): ?PropagationState {
				$current = $state->find( $task['id'] );

				return null === $current ? null : $state->without( $current['id'] )->with_last( PropagationState::ended( $current, $at, $why ) );
			}
		);

		if ( PropagationState::LIBRARY === $task['kind'] ) {
			$this->store->drop_base( $task['id'] );
		}
	}

	/**
	 * The answer of an announcement from what the store said.
	 *
	 * @param string $status The status of PropagationStore::change().
	 * @param bool   $over   Whether the document had no room for one more task.
	 * @param bool   $fresh  Whether the announcement made a library task that was not there (its copy of the library is then to be taken back when it is not stored).
	 * @param string $task   The identifier the copy of the library was made for ($fresh only).
	 */
	private function announced( string $status, bool $over, bool $fresh, string $task = '' ): string {
		if ( PropagationStore::SAVED === $status ) {
			return self::QUEUED;
		}

		if ( $fresh && '' !== $task ) {
			$this->store->drop_base( $task );
		}

		if ( $over || PropagationStore::OVER_CAPACITY === $status ) {
			return self::OVER_CAPACITY;
		}

		return PropagationStore::BLOCKED === $status ? self::REFUSED : self::FAILED;
	}

	/**
	 * One batch of one task.
	 *
	 * @param array  $task     The task, as it was read.
	 * @param Budget $budget   What the batch may spend.
	 * @param int    $attempts The failed attempts the queue has seen at this checkpoint of the job (0, 1 or 2).
	 * @return array{done: bool, handled: int, counts: array<string, int>, gone: bool, failure: string}|null Null when the posts could not be read (the batch is tried again).
	 *
	 * @phpstan-param Task $task
	 */
	private function step( array $task, Budget $budget, int $attempts ): ?array {
		// The module is off: nothing is printed, so there is nothing to carry. A switch task is the one thing that still has work (it settles the pages that printed something).
		if ( PropagationState::TOGGLE !== $task['kind'] && ! $this->settings->get()->schema_enabled() ) {
			$step = $this->conclude( $task, self::idle( $task ), static fn ( array $current ): array => $current, 'schema_off' );

			if ( PropagationState::LIBRARY === $task['kind'] && $step['gone'] ) {
				$this->store->drop_base( $task['id'] );
			}

			return $step;
		}

		return match ( $task['kind'] ) {
			PropagationState::LIBRARY => $this->library_step( $task, $budget, $attempts ),
			PropagationState::TOGGLE => $this->switch_step( $task, $budget, $attempts ),
			default => $this->term_step( $task, $budget, $attempts ),
		};
	}

	/**
	 * One batch of a library task.
	 *
	 * @param array  $task     The task.
	 * @param Budget $budget   What the batch may spend.
	 * @param int    $attempts The failed attempts the queue has seen at this checkpoint of the job.
	 * @return array{done: bool, handled: int, counts: array<string, int>, gone: bool, failure: string}|null
	 *
	 * @phpstan-param Task $task
	 */
	private function library_step( array $task, Budget $budget, int $attempts ): ?array {
		$live = $this->templates->fresh();

		if ( TemplateDocument::BLOCKED === $live['state'] || TemplateDocument::CORRUPT === $live['state'] ) {
			return $this->conclude( $task, self::idle( $task ), static fn ( array $current ): array => PropagationState::paused( $current, 'library_unreadable' ), null );
		}

		$library = $live['document'];
		$base    = $this->store->base( $task['id'] );

		// The library is not the one the task was made for (written by a path that does not announce, or by commits that raced): plan again from what is live, dated now.
		if ( ! hash_equals( $task['rev'], $library->revision() ) ) {
			return $this->replan( $task, $base, $library, self::idle( $task ) );
		}

		$at   = $task['at'];
		$walk = $this->walk(
			$task['cursor'],
			$task['sel'],
			fn ( int $id ): string => $this->settle_library( $id, $base, $library, $at ),
			$budget
		);

		if ( null === $walk ) {
			return null;
		}

		if ( $walk['stuck'] ) {
			return $this->stalled( $task, $walk, $attempts );
		}

		if ( ! $walk['finished'] ) {
			return $this->conclude( $task, $walk, static fn ( array $current ): array => PropagationState::advanced( $current, $walk['cursor'], $walk['counts'] ), null );
		}

		// Every selector was walked. The task is done only when the library is still readable and the one it was made for; a library that moved while the walk ran is a new walk.
		$after_walk = $this->templates->fresh();

		if ( TemplateDocument::BLOCKED === $after_walk['state'] || TemplateDocument::CORRUPT === $after_walk['state'] ) {
			return $this->conclude( $task, $walk, static fn ( array $current ): array => PropagationState::paused( PropagationState::advanced( $current, $walk['cursor'], $walk['counts'] ), 'library_unreadable' ), null );
		}

		$still = $after_walk['document'];

		if ( ! hash_equals( $task['rev'], $still->revision() ) ) {
			return $this->replan( $task, $base, $still, $walk );
		}

		$step = $this->conclude( $task, $walk, static fn ( array $current ): array => PropagationState::advanced( $current, $walk['cursor'], $walk['counts'] ), '' );

		// The copy goes with the task, and only when the task is really gone: it is the copy of this task alone, so a commit that made its own in the meantime keeps it.
		if ( $step['gone'] ) {
			$this->store->drop_base( $task['id'] );
		}

		return $step;
	}

	/**
	 * One batch of a switch task.
	 *
	 * @param array  $task     The task.
	 * @param Budget $budget   What the batch may spend.
	 * @param int    $attempts The failed attempts the queue has seen at this checkpoint of the job.
	 * @return array{done: bool, handled: int, counts: array<string, int>, gone: bool, failure: string}|null
	 *
	 * @phpstan-param Task $task
	 */
	private function switch_step( array $task, Budget $budget, int $attempts ): ?array {
		$live   = $this->templates->fresh();
		$scopes = array(
			array(
				'kind'    => PostCandidates::SCHEMA,
				'subject' => '',
				'id'      => 0,
			),
		);

		// The pages the templates of the live library reach, after the pages that have a schema document of their own.
		if ( TemplateDocument::BLOCKED !== $live['state'] && TemplateDocument::CORRUPT !== $live['state'] ) {
			foreach ( TemplateEffect::everything( $live['document'] )['selectors'] as $selector ) {
				$scopes[] = $selector;
			}
		}

		$at   = $task['at'];
		$on   = $task['on'];
		$walk = $this->walk( $task['cursor'], $scopes, fn ( int $id ): string => self::counted( $this->tracker->switched( $id, $at, $on ) ), $budget );

		if ( null === $walk ) {
			return null;
		}

		if ( $walk['stuck'] ) {
			return $this->stalled( $task, $walk, $attempts );
		}

		return $this->conclude( $task, $walk, static fn ( array $current ): array => PropagationState::advanced( $current, $walk['cursor'], $walk['counts'] ), $walk['finished'] ? '' : null );
	}

	/**
	 * One batch of a term task: the posts of the snapshot, one after the other.
	 *
	 * @param array  $task     The task.
	 * @param Budget $budget   What the batch may spend.
	 * @param int    $attempts The failed attempts the queue has seen at this checkpoint of the job.
	 * @return array{done: bool, handled: int, counts: array<string, int>, gone: bool, failure: string}
	 *
	 * @phpstan-param Task $task
	 */
	private function term_step( array $task, Budget $budget, int $attempts ): array {
		$ids     = $task['ids'];
		$total   = count( $ids );
		$index   = $task['cursor']['scope'];
		$handled = 0;
		$counts  = self::zero();
		$stuck   = false;

		while ( $index < $total && $budget->has_room( $handled ) ) {
			$word = self::counted( $this->settle( $ids[ $index ] ) );

			// A page that could not be written now is not passed: the position stays on it.
			if ( self::RETRY === $word ) {
				$stuck = true;

				break;
			}

			++$counts['seen'];
			++$counts[ $word ];
			++$handled;
			++$index;
		}

		$walk = array(
			'cursor'   => array(
				'scope' => $index,
				'after' => 0,
			),
			'counts'   => $counts,
			'handled'  => $handled,
			'finished' => $index >= $total,
			'stuck'    => $stuck,
		);

		if ( $stuck ) {
			return $this->stalled( $task, $walk, $attempts );
		}

		return $this->conclude( $task, $walk, static fn ( array $current ): array => PropagationState::advanced( $current, $walk['cursor'], $walk['counts'] ), $walk['finished'] ? '' : null );
	}

	/**
	 * Walks the scopes of a task from its position: pages of candidates, each post handled by the callback, until the budget is spent or every scope is done. Nothing is written here.
	 *
	 * @param array   $cursor The position: the index of the scope and the last post ID handled in it.
	 * @param array   $scopes The scopes (selectors, or the schema scope).
	 * @param Closure $handle Receives a post ID and answers the name of a counter: stamped, same, skipped or failed; RETRY for a page whose record could not be written now (it is not counted and the walk stops in front of it).
	 * @param Budget  $budget What the batch may spend.
	 * @return array{cursor: array{scope: int, after: int}, counts: array{seen: int, stamped: int, same: int, skipped: int, failed: int}, handled: int, finished: bool, stuck: bool}|null Null when a page could not be read; "stuck" says that the walk stopped in front of a page that has to be tried again (the position is the last page that was settled).
	 *
	 * @phpstan-param array{scope: int, after: int} $cursor
	 * @phpstan-param list<array{kind: string, subject: string, id: int}> $scopes
	 * @phpstan-param Closure(int): string $handle
	 */
	private function walk( array $cursor, array $scopes, Closure $handle, Budget $budget ): ?array {
		$scope   = $cursor['scope'];
		$after   = $cursor['after'];
		$handled = 0;
		$counts  = self::zero();
		$limit   = $budget->items();
		$stuck   = false;
		$total   = count( $scopes );

		while ( $scope < $total && ! $stuck && $budget->has_room( $handled ) ) {
			$ids = $this->candidates->page( $scopes[ $scope ], $after, $limit );

			if ( null === $ids ) {
				return null;
			}

			$whole = true;

			foreach ( $ids as $id ) {
				if ( ! $budget->has_room( $handled ) ) {
					$whole = false;

					break;
				}

				$word = $handle( $id );

				// A page that could not be written now (the write failed, or the record kept changing under it) is not passed: the position stays on the page before it, so the next batch starts at it,
				// and nothing behind it is touched.
				if ( self::RETRY === $word ) {
					$stuck = true;
					$whole = false;

					break;
				}

				++$counts['seen'];
				++$counts[ $word ];
				++$handled;
				$after = $id;
			}

			// A page that was handled whole and was not full is the end of its scope; a full page may be followed by another.
			if ( $whole && count( $ids ) < $limit ) {
				++$scope;
				$after = 0;
			}
		}

		return array(
			'cursor'   => array(
				'scope' => $scope,
				'after' => $after,
			),
			'counts'   => $counts,
			'handled'  => $handled,
			'finished' => $scope >= $total,
			'stuck'    => $stuck,
		);
	}

	/**
	 * Settles one post for a library task: the digest of its template nodes under the library after and (when the copy is there) under the library before, and the tracker told of both.
	 *
	 * @param int              $id     The post ID.
	 * @param TemplateDocument $before The library before (null when the copy is lost: nothing can be proven then).
	 * @param TemplateDocument $after  The library after.
	 * @param int              $at     The time of the commit.
	 * @return string The name of the counter.
	 *
	 * @phpstan-param TemplateDocument|null $before
	 */
	private function settle_library( int $id, ?TemplateDocument $before, TemplateDocument $after, int $at ): string {
		$new = $this->effects->digest_with( $id, $after );

		if ( null === $new ) {
			return 'skipped';
		}

		$old = null === $before ? null : $this->effects->digest_with( $id, $before );

		return self::counted( $this->tracker->propagated( $id, $at, null !== $old && $old !== $new, $new ) );
	}

	/**
	 * Plans a library task again from the live library: the new selectors against the copy (all the effective templates when the copy is lost), the time it is seen, the position at the start.
	 * A library with nothing to carry ends the task.
	 *
	 * @param array                 $task    The task.
	 * @param TemplateDocument|null $base    The copy of the library before, null when it is lost.
	 * @param TemplateDocument      $library The live library.
	 * @param array                 $walk    What the batch did before the plan was found stale (cursor, counts, handled, finished); the counters are kept in the task.
	 * @return array{done: bool, handled: int, counts: array<string, int>, gone: bool, failure: string}
	 *
	 * @phpstan-param Task $task
	 * @phpstan-param array{cursor: array{scope: int, after: int}, counts: Counts, handled: int, finished: bool} $walk
	 */
	private function replan( array $task, ?TemplateDocument $base, TemplateDocument $library, array $walk ): array {
		$plan  = TemplateEffect::selectors( $base, $library );
		$now   = $this->now();
		$delta = $walk['counts'];

		if ( array() === $plan['selectors'] ) {
			$step = $this->conclude( $task, $walk, static fn ( array $current ): array => PropagationState::advanced( $current, $current['cursor'], $delta ), 'reverted' );

			if ( $step['gone'] ) {
				$this->store->drop_base( $task['id'] );
			}

			return $step;
		}

		$revision = $library->revision();

		return $this->conclude( $task, $walk, static fn ( array $current ): array => PropagationState::replanned( $current, $now, $revision, $plan['selectors'], ! $plan['complete'], $delta ), null );
	}

	/**
	 * Writes what a batch did to its task (a new position and counters, a pause, a plan made again) or the end of the task, and tells whether the work is done.
	 *
	 * The write is a compare-and-swap that applies only to the task that was read: when it is gone, was made again by a newer commit (another time or revision) or was stopped while the batch
	 * ran, what the batch did is not applied (the work it did is idempotent, and the newer task does it again from its own start).
	 *
	 * @param array       $task   The task as the batch read it.
	 * @param array       $walk   What the batch did: cursor, counts, handled, finished (the counts and handled are reported to the queue).
	 * @param Closure     $change Receives the task as it is stored now and answers the task to store.
	 * @param string|null $end    The fixed word to end the task with (an empty text for done), null to keep it.
	 * @return array{done: bool, handled: int, counts: array<string, int>, gone: bool, failure: string} Whether no runnable task is left, what the batch handled and counted, whether the task is no longer in the document, and the failure word of a batch that failed (none here: an empty text).
	 *
	 * @phpstan-param Task $task
	 * @phpstan-param array{cursor: array{scope: int, after: int}, counts: Counts, handled: int, finished: bool} $walk
	 * @phpstan-param Closure(Task): Task $change
	 */
	private function conclude( array $task, array $walk, Closure $change, ?string $end ): array {
		$now    = $this->now();
		$result = $this->store->change(
			static function ( PropagationState $state ) use ( $task, $change, $end, $now ): ?PropagationState {
				$current = $state->find( $task['id'] );

				// Gone, made again for another commit, or stopped while the batch ran: nothing of this batch is applied.
				if ( null === $current || $current['at'] !== $task['at'] || $current['rev'] !== $task['rev'] || $current['on'] !== $task['on'] || PropagationState::PAUSED === $current['state'] ) {
					return null;
				}

				$updated = $change( $current );

				if ( null !== $end ) {
					return $state->without( $current['id'] )->with_last( PropagationState::ended( $updated, $now, $end ) );
				}

				return $state->with_task( $updated );
			}
		);

		if ( PropagationStore::SAVED !== $result['status'] && PropagationStore::UNCHANGED !== $result['status'] ) {
			return array(
				'done'    => false,
				'handled' => 0,
				'counts'  => self::zero(),
				'gone'    => false,
				'failure' => 'state_' . $result['status'],
			);
		}

		return array(
			'done'    => null === $result['document']->runnable(),
			'handled' => $walk['handled'],
			'counts'  => $walk['counts'],
			'gone'    => null === $result['document']->find( $task['id'] ),
			'failure' => '',
		);
	}

	/**
	 * A walk that stopped in front of a page whose record could not be written (the position of the task is the last page that was settled, the page is tried again by the next batch).
	 *
	 * Pages in front of it were settled in this batch: that is progress. The position and the counters are written and the batch is a success, so the queue starts the next one at once, at the page.
	 * Nothing was settled: the batch is a failed attempt of the job, which the queue repeats after a delay (30 s, then 120 s) and fails for good at the third; the third attempt at this checkpoint
	 * pauses the task at the page instead (the reason STUCK stays on it, a person resumes it), so the job and the tasks behind this one are not failed for one page.
	 *
	 * @param array $task     The task as the batch read it.
	 * @param array $walk     What the batch did: cursor, counts, handled, finished, stuck.
	 * @param int   $attempts The failed attempts the queue has seen at this checkpoint of the job.
	 * @return array{done: bool, handled: int, counts: array<string, int>, gone: bool, failure: string}
	 *
	 * @phpstan-param Task $task
	 * @phpstan-param array{cursor: array{scope: int, after: int}, counts: Counts, handled: int, finished: bool, stuck: bool} $walk
	 */
	private function stalled( array $task, array $walk, int $attempts ): array {
		if ( $walk['handled'] > 0 ) {
			return $this->conclude( $task, $walk, static fn ( array $current ): array => PropagationState::advanced( $current, $walk['cursor'], $walk['counts'] ), null );
		}

		if ( $attempts + 1 < Runner::MAX_ATTEMPTS ) {
			return array(
				'done'    => false,
				'handled' => 0,
				'counts'  => self::zero(),
				'gone'    => false,
				'failure' => self::STUCK,
			);
		}

		return $this->conclude( $task, $walk, static fn ( array $current ): array => PropagationState::paused( $current, self::STUCK ), null );
	}

	/**
	 * What a batch that handled no post reports: the position the task has, nothing counted.
	 *
	 * @param array $task The task.
	 * @return array{cursor: array{scope: int, after: int}, counts: array{seen: int, stamped: int, same: int, skipped: int, failed: int}, handled: int, finished: bool, stuck: bool}
	 *
	 * @phpstan-param Task $task
	 */
	private static function idle( array $task ): array {
		return array(
			'cursor'   => $task['cursor'],
			'counts'   => self::zero(),
			'handled'  => 0,
			'finished' => false,
			'stuck'    => false,
		);
	}

	/**
	 * The name of the counter an answer of the tracker is counted in: a record written, a record that already agreed, a post that is not tracked, a record no later try changes (a failure of that page),
	 * and RETRY for anything else (a conflict, a write that failed, an answer that is not known): the page is not counted and is tried again.
	 *
	 * @param string $outcome The answer of the tracker.
	 */
	private static function counted( string $outcome ): string {
		return self::COUNTED[ $outcome ] ?? self::RETRY;
	}

	/**
	 * The five counters at zero.
	 *
	 * @return array{seen: int, stamped: int, same: int, skipped: int, failed: int}
	 */
	private static function zero(): array {
		return array(
			'seen'    => 0,
			'stamped' => 0,
			'same'    => 0,
			'skipped' => 0,
			'failed'  => 0,
		);
	}

	/**
	 * Whether the working document can be changed: it is there and current, or there is none yet.
	 *
	 * @param string $state The state PropagationStore::read() found.
	 */
	private static function usable( string $state ): bool {
		return PropagationState::CURRENT === $state || PropagationState::ABSENT === $state;
	}

	/**
	 * The current Unix time.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
