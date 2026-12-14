<?php
/**
 * The one shared set of head callbacks (title, robots, metadata, social) that serves whatever site WordPress is on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use LogicException;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress\Request as BuddyPressRequest;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;
use Throwable;
use WP_Hook;

/**
 * Hooks the metadata and social half of the head output ONCE and routes every call to the graph of the site WordPress is on at that moment, instead of to the graph that happened to boot first. The constructor stores the
 * resolver (a closure that gives the current HeadRoute; Bootstrap passes one that asks Bootstrap::current()) and nothing else: no graph, route or resolution is built before a callback runs.
 *
 * The method register() adds, once per instance, exactly these bindings, metadata before social: pre_get_document_title (20, one argument), wp_robots (100, one argument), wp_head print_metadata (2, none), wp_head print_social (2,
 * none), the two pass markers of wp_head, begin_head (PHP_INT_MIN) and end_head (PHP_INT_MAX), and the start marker of bp_head, begin_bp_head (PHP_INT_MIN, see "BuddyPress canonical"). It intercepts no hook by pattern, takes no module registration over and resets no query or global. is_registered() asks
 * WordPress itself (has_filter) for the exact priority of each own callback, and for the canonical slot below, not only a flag. has_filter() reads only the callback key, so each binding is also proven in the hook object
 * itself: the entry under the key and priority WordPress computes for this object's callback must still hold exactly this object's callback and the accepted arguments of the binding. The same proof runs right after
 * the native add and again before the cleanup removes anything. A same-key entry with another function or other accepted arguments is neither ready nor ever removed. A failed attempt is never replayed: each own binding is written down BEFORE its native call, the
 * mark of "not ready" comes first, and the cleanup removes only those own callbacks that the proof still shows as own (and puts back only the function value of the canonical slot, see below) with every step on its own, so a step that fails or throws is swallowed;
 * this is best effort, not a full rollback. The error is private and the answer of is_registered() is false. A binding of this very object that already exists is refused and never removed; callbacks of others are never touched.
 *
 * Canonical link. The legacy print_metadata() of HeadOutput removes core's rel_canonical for good; the routed path never calls it. When core's own entry of wp_head (priority 10, key "rel_canonical", the string function,
 * one accepted argument) is intact in the hook object of wp_head at the first registration, ONLY the function value of that one entry is replaced by this object's core_canonical(); its key, priority, accepted arguments,
 * place and hook object stay, so has_filter and remove_action( 'wp_head', 'rel_canonical' ) of other plugins still find and remove it. That single native-slot substitution is the only write to a callback table this class
 * makes (no generic rewrite, no interception, no other callback is touched). The original function stays the fallback, called as \rel_canonical(). A rel_canonical that is absent, moved or already changed is left alone and nothing
 * is invented. is_registered() verifies that the same hook object still holds this wrapper in that slot; a slot that somebody removed or overwrote later is respected and never reinstalled, and readiness is lost with it.
 * Rollback of a failed attempt writes back only the function value, and only while that slot still holds this wrapper. A page that the metadata half handles suppresses core's link for its own wp_head pass only, in the site
 * frame the pass began in; any other page (module off, foreign or unavailable site, ineligible page) gets core's link as usual. Not covered: custom or late edits of core's canonical by third parties.
 *
 * BuddyPress canonical. Upstream BuddyPress registers _bp_maybe_remove_rel_canonical at wp_head priority 8 (one accepted argument, a string function): it removes core's rel_canonical (this object's wrapper, under the same key)
 * and adds bp_rel_canonical to bp_head at priority 10, which a theme runs from wp_head (bp_head at the default priority) or a legacy theme runs on its own. This object takes those two exact native slots under the same proof as
 * core's one (the string function itself, the one accepted argument, the hook object WordPress holds) and replaces only the function value of each: bp_setup() ALWAYS runs BuddyPress's own setup and around it records the one
 * transition it can witness (its wrapper held core's slot just before, the same hook object has no rel_canonical at any priority just after, BuddyPress holds its canonical in bp_head), and bp_canonical() skips BuddyPress's canonical
 * only while the top wp_head pass was served by the metadata half for the very same community page (a fresh BuddyPress route capture with exactly the identity the pass served), including an intentional noindex page, and
 * otherwise calls BuddyPress's function unchanged (metadata off, blocked or failed, no proof, an unknown route, a native page, another site, a bp_head outside a pass of ours). The slots are looked for again at the start of every
 * wp_head pass (begin_head) and of every bp_head run (begin_bp_head, the one extra own binding, priority PHP_INT_MIN), so a registration that came after priority 8 or after this object's registration is not missed, and a slot
 * that BuddyPress put back (it adds bp_rel_canonical again at every setup, which restores its own function value) is taken again. The scoped transition is the ONLY way readiness survives core's slot disappearing (core_slot_ok());
 * the removal of the slot by anyone else, an unwitnessed removal, a rel_canonical that was put back and every other disappearance still make is_registered() false. No callback is removed, reinserted or reordered, the hook
 * state of BuddyPress is never cleared, no redirect is touched and no second head writer exists. Not covered: BuddyPress's canonical on any other hook layout, a customized priority or accepted arguments of those two
 * callbacks (the slot is then simply not taken and BuddyPress prints as it always did), and the legacy HeadOutput::print_metadata() printer, which takes no BuddyPress slot.
 *
 * The passes of wp_head are kept as an explicit stack of at most 64 entries. begin_head reserves its pass FIRST with an empty frame, then captures the frame (an error leaves it empty) and writes it into that pass by id; a begin
 * from inside begin_head, or beyond the bound, counts one overflow level without touching the environment, and end_head pops either one overflow level or the top pass only. While a pass is too deep the metadata and social
 * halves print nothing and the canonical falls back. print_metadata() and print_social() both need the top pass to be proven for the frame captured at their entry (same pass id and stack marker after the work); print_metadata()
 * marks that pass handled only after every check held, and then prints; a valid empty markup still means the pass is handled. An external action that throws before end_head is not unwound; the state is request-local and
 * bounded and a later pass has its own top.
 *
 * Every callback has its own latch, set BEFORE the environment or the resolver is asked: a call of the same callback from inside it gets neutral input (the filters hand back what they were given, the actions print
 * nothing; a nested begin_head counts one overflow level, see above) and asks nothing; different callbacks may nest (print_metadata asks wp_robots, which runs robots()). Each call captures a fresh AuthorityContext, resolves
 * the current route and proves, before and after the readiness of the route and after the work of the head output, that WordPress is still in the captured frame (asked on both sides of the route's own site question) and the
 * route still belongs to it. On any drift, refusal or exception a filter returns exactly the value it
 * received and an action prints nothing of its own. The public methods may be called directly without register(); they still need the real readiness of the resolved route.
 *
 * Not claimed: rollback or suppression of what a filter or action of another plugin does while these run, an away-and-back site switch nobody can observe, the identity of the post or query, and atomicity of any callback.
 * The pass stack is request-local and is not reset.
 */
final class HeadHooks {

	/**
	 * Most wp_head passes kept at once; a deeper pass only counts.
	 */
	private const MAX_PASSES = 64;

	/**
	 * The bindings, in registration order: hook, own method, priority, accepted arguments.
	 *
	 * @var list<array{0: string, 1: string, 2: int, 3: int}>
	 */
	private const BINDINGS = array(
		array( 'pre_get_document_title', 'document_title', 20, 1 ),
		array( 'wp_robots', 'robots', 100, 1 ),
		array( 'wp_head', 'print_metadata', 2, 0 ),
		array( 'wp_head', 'print_social', 2, 0 ),
		array( 'wp_head', 'begin_head', PHP_INT_MIN, 0 ),
		array( 'wp_head', 'end_head', PHP_INT_MAX, 0 ),
		array( 'bp_head', 'begin_bp_head', PHP_INT_MIN, 0 ),
	);

	/**
	 * BuddyPress's own setup callback of the canonical (wp_head, priority 8, one accepted argument, a string function): it removes core's rel_canonical and adds BP_CANONICAL to bp_head.
	 */
	private const BP_SETUP = '_bp_maybe_remove_rel_canonical';

	/**
	 * BuddyPress's own canonical callback (bp_head, priority 10, one accepted argument, a string function), added by BP_SETUP.
	 */
	private const BP_CANONICAL = 'bp_rel_canonical';

	/**
	 * Whether register() was attempted (set before any hook is touched, never cleared).
	 *
	 * @var bool
	 */
	private bool $attempted = false;

	/**
	 * Whether the last, only attempt completed and every binding was proven present.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Whether this instance substituted the function value of core's rel_canonical slot and so owns the fallback.
	 *
	 * @var bool
	 */
	private bool $owns_canonical = false;

	/**
	 * The hook object whose rel_canonical slot this instance substituted, null when it did not.
	 *
	 * @var WP_Hook|null
	 */
	private ?WP_Hook $canonical_hook = null;

	/**
	 * Whether this instance substituted the function value of BuddyPress's own setup slot (wp_head, 8) and so delegates to it and records what it witnesses.
	 *
	 * @var bool
	 */
	private bool $owns_setup = false;

	/**
	 * The hook object whose BuddyPress setup slot this instance substituted, null when it did not.
	 *
	 * @var WP_Hook|null
	 */
	private ?WP_Hook $setup_hook = null;

	/**
	 * Whether this instance holds BuddyPress's canonical slot of bp_head (substituted while proven native; BuddyPress adds it again at every setup, which puts its own function value back and is taken again).
	 *
	 * @var bool
	 */
	private bool $owns_head = false;

	/**
	 * The hook object whose BuddyPress canonical slot this instance holds, null when it does not.
	 *
	 * @var WP_Hook|null
	 */
	private ?WP_Hook $head_hook = null;

	/**
	 * The one scoped transition that keeps readiness (see core_slot_ok()): this instance witnessed, through its own delegation of the BuddyPress setup, the native removal of its core canonical wrapper. It is bound to
	 * the authority frame (the site WordPress was on) and to the identity of the BuddyPress route it was witnessed for, and it is dropped for good the first time its structural facts are seen to change. Null when none.
	 *
	 * @var array{frame: array<string, mixed>, route: string}|null
	 */
	private ?array $moved = null;

	/**
	 * The callbacks that are running right now, by name.
	 *
	 * @var array<string, bool>
	 */
	private array $busy = array();

	/**
	 * The wp_head passes that began and did not end: an id, the frame captured when the pass began (null when it could not be proven) and whether the metadata half handled the pass.
	 *
	 * "community" is the internal frame identity (BuddyPress route) of the community page the metadata half served in that pass, null when it served a native page or nothing.
	 *
	 * @var list<array{id: int, frame: array<string, mixed>|null, suppress: bool, community: string|null}>
	 */
	private array $passes = array();

	/**
	 * The passes that began beyond the bound and did not end.
	 *
	 * @var int
	 */
	private int $overflow = 0;

	/**
	 * The id of the next pass.
	 *
	 * @var int
	 */
	private int $next_pass = 1;

	/**
	 * Stores the resolver; nothing is called here.
	 *
	 * @param Closure $resolve Gives the HeadRoute of the site WordPress is on; anything else it returns or throws is a refusal.
	 *
	 * @phpstan-param Closure(): mixed $resolve
	 */
	public function __construct( private readonly Closure $resolve ) {
	}

	/**
	 * Adds the bindings once. A second call, a call from inside it and a call after a failed attempt return without touching a hook. A failure is not thrown: it is rolled back as far as it is this attempt's own
	 * and leaves is_registered() false.
	 *
	 * @throws LogicException Never reaches the caller: it is raised only inside this attempt when a binding or the substituted slot is not proven, and is always caught here (as Throwable) and turned into the rollback.
	 */
	public function register(): void {
		if ( $this->attempted ) {
			return;
		}

		$this->attempted = true;

		// What this attempt intends to own is written down BEFORE the native call, so that a call that changed the table and then threw can still be undone. A binding of this very object that is already there
		// is not this attempt's: it is refused, never recorded and never removed.
		$added = array();
		$took  = null;

		try {
			foreach ( self::BINDINGS as $binding ) {
				if ( false !== has_filter( $binding[0], array( $this, $binding[1] ) ) ) {
					throw new LogicException( 'The head bindings are unavailable.' );
				}

				$added[] = $binding;

				add_filter( $binding[0], array( $this, $binding[1] ), $binding[2], $binding[3] );

				if ( ! $this->holds_binding( $binding ) ) {
					throw new LogicException( 'The head bindings are unavailable.' );
				}
			}

			$native = self::native_canonical();

			if ( null !== $native ) {
				// The one scoped substitution of the request: only the function value of core's own entry changes, under its own key, priority, accepted arguments and place, in the same hook object. The slot is
				// written down BEFORE the write, so that a write that threw can still be undone; nothing else of the table is touched.
				$took = $native;

				$native->callbacks[10]['rel_canonical']['function'] = array( $this, 'core_canonical' );

				if ( ! $this->holds_slot( $native ) ) {
					throw new LogicException( 'The head bindings are unavailable.' );
				}

				$this->canonical_hook = $native;
			}

			$this->owns_canonical = null !== $native;
			$this->registered     = true;
		} catch ( Throwable ) {
			// Not ready first, then a best-effort cleanup of this attempt's own entries only, each step on its own: a failing step is swallowed and never hides the others, and no callback table is rewritten.
			// No full rollback is guaranteed; no message is kept.
			$this->registered     = false;
			$this->owns_canonical = false;
			$this->canonical_hook = null;

			foreach ( array_reverse( $added ) as $binding ) {
				try {
					// remove_filter() deletes whatever sits under the key, so it runs only while the slot is proven to hold this object's own callback; a same-key entry of someone else stays.
					if ( $this->holds_binding( $binding ) ) {
						remove_filter( $binding[0], array( $this, $binding[1] ), $binding[2] );
					}
				} catch ( Throwable ) {
					continue;
				}
			}

			try {
				// Only the function value, and only while the same hook object still holds this object's wrapper in that very slot: a slot that somebody removed is never recreated, nothing else is overwritten.
				if ( null !== $took && $this->holds_slot( $took ) ) {
					$took->callbacks[10]['rel_canonical']['function'] = 'rel_canonical';
				}
			} catch ( Throwable ) {
				return;
			}

			return;
		}

		// BuddyPress's two native canonical slots, when they already exist and are proven native: taken after readiness is settled, optional, each step on its own (see acquire()). They are looked for again at the start
		// of every wp_head pass and of every bp_head run, so a slot registered later is not missed.
		$this->acquire();
	}

	/**
	 * Whether the attempt completed and WordPress still has every own binding at its exact priority, with this object's own callback and accepted arguments in the slot (a same-key entry of someone else is not ready), and, when
	 * this object substituted core's canonical slot, that very slot still holds its wrapper (a slot that was removed or overwritten later by anyone makes this false and is never reinstalled).
	 */
	public function is_registered(): bool {
		if ( ! $this->registered ) {
			return false;
		}

		try {
			foreach ( self::BINDINGS as $binding ) {
				if ( ! $this->holds_binding( $binding ) ) {
					return false;
				}
			}

			if ( $this->owns_canonical && ! $this->core_slot_ok() ) {
				return false;
			}
		} catch ( Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether core's canonical slot, which this instance substituted, is still in a state readiness accepts: either the very hook object still holds this object's wrapper, or this instance WITNESSED, through its own
	 * delegation of BuddyPress's native setup (see bp_setup()), that BuddyPress removed that wrapper, and everything that witness rested on still holds: the same hook object has no rel_canonical at any priority, this
	 * object still holds BuddyPress's setup slot (so the removal is still the native setup's) and BuddyPress's canonical slot is still this object's wrapper or still BuddyPress's own native entry. Those structural facts are
	 * dropped for good the first time one of them is seen to be false (a removal, a reinsertion or a foreign change after the witness never revives it), and the transition is also bound to the authority frame and to the
	 * identity of the BuddyPress route it was witnessed for: another site or another route is simply not ready, without touching the record. Nothing else is accepted: a slot removed or overwritten by anybody else, a
	 * rel_canonical that somebody put back, or a removal that was not witnessed never keeps readiness.
	 */
	private function core_slot_ok(): bool {
		$hook = $this->canonical_hook;

		if ( null === $hook ) {
			return false;
		}

		if ( $this->holds_slot( $hook ) ) {
			// The own wrapper is back (or never left): it is ready on its own proof, and an older witness is observed to be over, so it can never revive when the slot disappears again.
			$this->moved = null;

			return true;
		}

		$moved = $this->moved;

		if ( null === $moved ) {
			return false;
		}

		if ( ! self::core_gone( $hook ) || ! $this->moved_chain() ) {
			$this->moved = null;

			return false;
		}

		// The authority frame and the route are asked by code that is not ours (filters can run): the structure is proven again AFTER them, and the frame must be the same on both sides.
		$before = AuthorityContext::pinned()->enter();
		$route  = self::route_identity();
		$after  = AuthorityContext::pinned()->enter();

		if ( ! self::core_gone( $hook ) || ! $this->moved_chain() ) {
			$this->moved = null;

			return false;
		}

		return $before === $moved['frame'] && $after === $moved['frame'] && $route === $moved['route'];
	}

	/**
	 * Whether the very hook object of wp_head has no rel_canonical at any priority right now.
	 *
	 * @param WP_Hook $hook The hook object whose core slot this instance substituted.
	 *
	 * @phpstan-impure
	 */
	private static function core_gone( WP_Hook $hook ): bool {
		global $wp_filter;

		return ( $wp_filter['wp_head'] ?? null ) === $hook && ! isset( $hook->callbacks[10]['rel_canonical'] ) && false === has_filter( 'wp_head', 'rel_canonical' );
	}

	/**
	 * Whether the BuddyPress side of a witnessed transition still holds: this object holds BuddyPress's setup slot and BuddyPress's canonical slot is this object's wrapper or still BuddyPress's own native entry.
	 * It reads the live hook tables each time, so an answer before code that is not ours runs says nothing of the answer after it.
	 *
	 * @phpstan-impure
	 */
	private function moved_chain(): bool {
		return $this->holds_setup() && ( $this->holds_head() || null !== self::native_slot( 'bp_head', 10, self::BP_CANONICAL ) );
	}

	/**
	 * The identity of the BuddyPress route of the current request as an internal text for equality tests only (never output, logged or sent out): the frame's cache token, or the state and reason of a frame that has none.
	 * It captures the live request each time (filters can run), so it is impure.
	 *
	 * @phpstan-impure
	 */
	private static function route_identity(): string {
		$route = BuddyPressRequest::capture();
		$token = $route->cache_token();

		return null !== $token ? $token : $route->state() . ':' . $route->reason();
	}

	/**
	 * The document title of the metadata half of the current site's graph, or exactly the incoming value.
	 *
	 * @param mixed $title Title computed so far.
	 */
	public function document_title( mixed $title ): mixed {
		return $this->filtered( 'document_title', 'metadata', $title, static fn ( HeadOutput $head ): mixed => $head->document_title( $title ) );
	}

	/**
	 * The wp_robots directives of the metadata half of the current site's graph, or exactly the incoming value.
	 *
	 * @param mixed $robots Directive map passed through the wp_robots filter.
	 */
	public function robots( mixed $robots ): mixed {
		return $this->filtered( 'robots', 'metadata', $robots, static fn ( HeadOutput $head ): mixed => $head->robots( $robots ) );
	}

	/**
	 * Prints the description and canonical tags of a handled page, and marks the top wp_head pass as handled (so core's canonical is skipped in that pass) only after every check held. Prints nothing otherwise.
	 */
	public function print_metadata(): void {
		if ( ! $this->latch( 'print_metadata' ) ) {
			return;
		}

		try {
			$context = AuthorityContext::pinned();
			$frame   = $context->enter();
			$marker  = $this->marker();
			$pass    = null === $frame ? null : $this->top_of( $frame );

			if ( null === $frame || null === $pass ) {
				return;
			}

			$route = $this->route();

			if ( null === $route || ! $this->proven( $context, $frame, $route ) || ! $route->ready( 'metadata' ) || ! $this->proven( $context, $frame, $route ) ) {
				return;
			}

			$head   = $route->head();
			$markup = $head->metadata_markup();
			// The identity of the community page this very call served (null for a native page), read straight after the call that wrote it.
			$served = $head->community_token();

			if ( ! $this->proven( $context, $frame, $route ) || $marker !== $this->marker() || $pass !== $this->top_of( $frame ) || null === $markup ) {
				return;
			}

			$this->passes[ count( $this->passes ) - 1 ]['suppress']  = true;
			$this->passes[ count( $this->passes ) - 1 ]['community'] = $served;

			echo wp_kses( $markup, \MagneroSEO\Admin\Kses::head() );
		} catch ( Throwable ) {
			// Nothing of its own is printed and no detail is kept; a pass that was not marked leaves core's link alone.
			return;
		} finally {
			unset( $this->busy['print_metadata'] );
		}
	}

	/**
	 * Prints the Open Graph and Twitter tags of a handled page, only into a wp_head pass that is proven for the frame captured at its entry (same top pass id and stack marker before and after the work); nothing outside such a pass,
	 * nothing while the passes are deeper than the bound, and nothing when a check fails.
	 */
	public function print_social(): void {
		if ( ! $this->latch( 'print_social' ) ) {
			return;
		}

		try {
			$context = AuthorityContext::pinned();
			$frame   = $context->enter();
			$marker  = $this->marker();
			$pass    = null === $frame ? null : $this->top_of( $frame );

			// Like the metadata half, social tags go only into a pass that is proven for this very frame: no pass, a pass of another frame, a pass that could not capture its frame or a pass beyond the bound prints nothing.
			if ( null === $frame || null === $pass ) {
				return;
			}

			$route = $this->route();

			if ( null === $route || ! $this->proven( $context, $frame, $route ) || ! $route->ready( 'social' ) || ! $this->proven( $context, $frame, $route ) ) {
				return;
			}

			$markup = $route->head()->social_markup();

			if ( ! $this->proven( $context, $frame, $route ) || $marker !== $this->marker() || $pass !== $this->top_of( $frame ) || '' === $markup ) {
				return;
			}

			echo wp_kses( $markup, \MagneroSEO\Admin\Kses::head() );
		} catch ( Throwable ) {
			// Nothing of its own is printed and no detail is kept.
			return;
		} finally {
			unset( $this->busy['print_social'] );
		}
	}

	/**
	 * Marks the start of a wp_head pass. The pass is reserved FIRST, with no frame (so it can never be proven or handled while the environment is asked), and only then is the frame captured and written into that very pass by
	 * its id; a failing or throwing capture leaves the frame empty and is swallowed. A pass that begins while others are beyond the bound, or when the stack is full, only counts one overflow level. A begin from inside this
	 * callback (the capture is code outside of this class) counts one overflow level without touching the environment, so its end_head ends only that level and never pops the outer pass.
	 */
	public function begin_head(): void {
		if ( isset( $this->busy['begin_head'] ) ) {
			++$this->overflow;

			return;
		}

		$this->busy['begin_head'] = true;

		try {
			// Existing overflow is counted before anything new is captured, and the bound is never passed.
			if ( 0 !== $this->overflow || count( $this->passes ) >= self::MAX_PASSES ) {
				++$this->overflow;

				return;
			}

			$id             = $this->next_pass++;
			$this->passes[] = array(
				'id'        => $id,
				'frame'     => null,
				'suppress'  => false,
				'community' => null,
			);

			// BuddyPress's slots are looked for again at the start of every pass, before priority 8 runs its setup: a registration that came after ours is taken now, and one that BuddyPress put back is taken again.
			$this->acquire();

			$frame = null;

			try {
				$frame = AuthorityContext::pinned()->enter();
			} catch ( Throwable ) {
				$frame = null;
			}

			// The frame goes only into the pass that was reserved here; a pass that was popped meanwhile is simply gone.
			foreach ( array_keys( $this->passes ) as $key ) {
				if ( $this->passes[ $key ]['id'] === $id ) {
					$this->passes[ $key ]['frame'] = $frame;

					break;
				}
			}
		} finally {
			unset( $this->busy['begin_head'] );
		}
	}

	/**
	 * Marks the end of a wp_head pass: leaves one counted overflow pass, otherwise pops the top pass only.
	 */
	public function end_head(): void {
		if ( ! $this->latch( 'end_head' ) ) {
			return;
		}

		try {
			if ( $this->overflow > 0 ) {
				--$this->overflow;
			} else {
				array_pop( $this->passes );
			}
		} finally {
			unset( $this->busy['end_head'] );
		}
	}

	/**
	 * The function value of core's rel_canonical slot (substituted only when this instance verified and took that slot, never added as a binding of its own): skips the link while the top wp_head pass is handled by the metadata half in the frame it began in, otherwise
	 * calls core's own function, so every other page keeps core's link.
	 */
	public function core_canonical(): void {
		if ( ! $this->latch( 'core_canonical' ) ) {
			return;
		}

		try {
			if ( $this->owns_canonical && ! $this->suppressed() && function_exists( 'rel_canonical' ) ) {
				\rel_canonical();
			}
		} finally {
			unset( $this->busy['core_canonical'] );
		}
	}

	/**
	 * The function value of BuddyPress's setup slot (wp_head, priority 8; substituted only while proven native, see take_setup()): ALWAYS runs BuddyPress's own setup, whatever else happens here (the native behavior is
	 * never skipped, delayed or replaced), and around it records the one transition it can witness: if this object's wrapper still held core's rel_canonical slot just before BuddyPress ran, and right after it core's
	 * slot is gone from the very same hook object at every priority and BuddyPress holds its canonical in bp_head, then BuddyPress's own removal of that wrapper is the known native transition and readiness survives it
	 * (is_registered(), core_slot_ok(); the record is bound to the site frame and the BuddyPress route identity, and dropped for good when its structural facts are seen to change). It then takes BuddyPress's canonical slot of
	 * bp_head. A call from inside a running setup is neutral: it neither asks anything nor runs the native setup again. Nothing of BuddyPress's globals or redirects is touched.
	 */
	public function bp_setup(): void {
		// Like every callback of this class, a call from inside a running one is neutral: it asks nothing and does not run the native function again (BuddyPress's setup invokes filters, so a filter that re-enters
		// this callback would otherwise recurse without bound). The normal, non reentrant call always runs the native setup unchanged.
		if ( ! $this->latch( 'bp_setup' ) ) {
			return;
		}

		$before = false;

		try {
			$before = $this->owns_canonical && null !== $this->canonical_hook && $this->holds_slot( $this->canonical_hook );
		} catch ( Throwable ) {
			$before = false;
		}

		try {
			$native = self::provider( self::BP_SETUP );

			// The optional BuddyPress function exists only when BuddyPress is loaded: provider() answers its own name when it is callable right now, otherwise null.
			if ( null !== $native ) {
				$native();
			}
		} finally {
			$this->settle( $before );

			unset( $this->busy['bp_setup'] );
		}
	}

	/**
	 * What follows BuddyPress's own setup: records the witnessed transition and takes BuddyPress's canonical slot of bp_head. Nothing is thrown and no detail is kept.
	 *
	 * @param bool $before Whether this object's wrapper held core's slot immediately before the setup ran.
	 */
	private function settle( bool $before ): void {
		try {
			$this->witness( $before );
			$this->take_head();
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * The function value of BuddyPress's canonical slot of bp_head (priority 10; substituted only while proven native, see take_head()): skips BuddyPress's own canonical ONLY while the top wp_head pass was served by the
	 * metadata half for the very same community page (same frame, same site, same identity: see suppressed()), including an intentional noindex page that has no canonical; in every other case (metadata off, blocked or
	 * failed, no proof, a foreign site, a native page, a bp_head that runs outside a wp_head pass of ours) it calls BuddyPress's own function unchanged, and only while the slot actually holds this wrapper right now. A call from inside a running one is neutral (no native rerun).
	 */
	public function bp_canonical(): void {
		// A call from inside a running one is neutral (no native rerun: BuddyPress's canonical invokes filters, so a re-entering filter would otherwise recurse without bound); a normal call either suppresses for
		// the proven same-community pass or runs BuddyPress's function unchanged. The slot must actually hold this object's wrapper right now, not just have been taken once.
		if ( ! $this->latch( 'bp_canonical' ) ) {
			return;
		}

		try {
			// The suppression condition runs first; the optional function is looked up only when it did not suppress.
			if ( ! $this->holds_head() || ! $this->suppressed( true ) ) {
				$native = self::provider( self::BP_CANONICAL );

				if ( null !== $native ) {
					$native();
				}
			}
		} finally {
			unset( $this->busy['bp_canonical'] );
		}
	}

	/**
	 * Discovery of one optional BuddyPress provider function at the moment of the call (the function exists only while BuddyPress is loaded, so no install-time symbol can prove it): the same string function name when
	 * it is callable right now, null otherwise. The value stays the plain function name BuddyPress registered; nothing is wrapped, aliased or defined, and the caller invokes it with no argument.
	 *
	 * @param string $function_name Exact name of the optional provider function (BP_SETUP or BP_CANONICAL).
	 *
	 * @return callable-string|null The name when callable now, otherwise null.
	 */
	private static function provider( string $function_name ): ?string {
		return is_callable( $function_name ) ? $function_name : null;
	}

	/**
	 * The start of every bp_head run (priority PHP_INT_MIN, before any other callback of the hook): looks for BuddyPress's canonical slot of bp_head once more, so a slot that was registered late (after priority 8, or by a
	 * legacy theme that calls bp_head itself) is taken while it is still proven native. It changes nothing else and prints nothing.
	 */
	public function begin_bp_head(): void {
		if ( ! $this->latch( 'begin_bp_head' ) ) {
			return;
		}

		try {
			$this->take_head();
		} catch ( Throwable ) {
			return;
		} finally {
			unset( $this->busy['begin_bp_head'] );
		}
	}

	/**
	 * Looks for BuddyPress's two native slots and takes each one that is proven native and not yet held; each step on its own, nothing is thrown, nothing is rolled back (a slot that was taken stays this object's
	 * wrapper, which delegates to the native function whenever it does not own the pass). Nothing happens unless the attempt of register() completed. Same-callback reentry is neutral for both delegates.
	 */
	private function acquire(): void {
		foreach ( array( 'take_setup', 'take_head' ) as $step ) {
			try {
				$this->$step();
			} catch ( Throwable ) {
				continue;
			}
		}
	}

	/**
	 * Takes BuddyPress's setup slot (wp_head, priority 8, key "_bp_maybe_remove_rel_canonical") while it is exactly BuddyPress's own entry (the string function, one accepted argument, in the hook object of wp_head): ONLY the
	 * function value is replaced, under the same key, priority, accepted arguments and place. Already held, absent, moved or changed slots are left alone and nothing is invented.
	 */
	private function take_setup(): void {
		if ( ! $this->registered ) {
			return;
		}

		if ( $this->holds_setup() ) {
			return;
		}

		$hook = self::native_slot( 'wp_head', 8, self::BP_SETUP );

		if ( null === $hook ) {
			return;
		}

		$hook->callbacks[8][ self::BP_SETUP ]['function'] = array( $this, 'bp_setup' );

		if ( ! $this->holds_wrapper( $hook, 'wp_head', 8, self::BP_SETUP, 'bp_setup' ) ) {
			$this->put_back( $hook, 8, self::BP_SETUP, 'bp_setup' );

			return;
		}

		$this->setup_hook = $hook;
		$this->owns_setup = true;
	}

	/**
	 * Takes BuddyPress's canonical slot of bp_head (priority 10, key "bp_rel_canonical") under the same proof as take_setup(). BuddyPress adds that callback again at every setup, which puts its own function value
	 * back; it is taken again each time.
	 */
	private function take_head(): void {
		if ( ! $this->registered || $this->holds_head() ) {
			return;
		}

		$hook = self::native_slot( 'bp_head', 10, self::BP_CANONICAL );

		if ( null === $hook ) {
			return;
		}

		$hook->callbacks[10][ self::BP_CANONICAL ]['function'] = array( $this, 'bp_canonical' );

		if ( ! $this->holds_wrapper( $hook, 'bp_head', 10, self::BP_CANONICAL, 'bp_canonical' ) ) {
			$this->put_back( $hook, 10, self::BP_CANONICAL, 'bp_canonical' );

			return;
		}

		$this->head_hook = $hook;
		$this->owns_head = true;
	}

	/**
	 * Puts BuddyPress's own string function back as the function value of a slot this object just substituted, only while that value is still this object's own wrapper method: never another entry, and the key,
	 * priority and accepted arguments of the entry stay exactly as they are. The entry is read and written back whole, so the hook table's entry shape (function and accepted_args) is never narrowed or invented. A
	 * function that is not callable (BuddyPress absent) is not written.
	 *
	 * @param WP_Hook $hook     The hook object whose slot was substituted.
	 * @param int     $priority The priority of the slot.
	 * @param string  $native   The function name of BuddyPress, which is also the key of the slot.
	 * @param string  $method   The wrapper method of this object that was put in the slot.
	 */
	private function put_back( WP_Hook $hook, int $priority, string $native, string $method ): void {
		$entry = $hook->callbacks[ $priority ][ $native ] ?? null;

		if ( ! is_callable( $native ) || ! is_array( $entry ) || array( $this, $method ) !== ( $entry['function'] ?? null ) ) {
			return;
		}

		$entry['function']                       = $native;
		$hook->callbacks[ $priority ][ $native ] = $entry;
	}

	/**
	 * Whether this instance holds BuddyPress's canonical slot of bp_head right now.
	 */
	private function holds_head(): bool {
		return $this->owns_head && null !== $this->head_hook && $this->holds_wrapper( $this->head_hook, 'bp_head', 10, self::BP_CANONICAL, 'bp_canonical' );
	}

	/**
	 * Records the one witnessed native transition: this object's wrapper held core's rel_canonical slot just before BuddyPress's own setup ran ($before), and after it core's slot is gone from the very same hook object
	 * at every priority and BuddyPress holds its canonical in bp_head (native, or already taken here). Anything else records nothing, and nothing is ever recorded from the mere absence of the slot.
	 *
	 * @param bool $before Whether this object's wrapper held core's slot immediately before the setup ran.
	 */
	private function witness( bool $before ): void {
		global $wp_filter;

		$hook = $this->canonical_hook;

		if ( ! $before || null === $hook ) {
			return;
		}

		if ( ( $wp_filter['wp_head'] ?? null ) === $hook && ! isset( $hook->callbacks[10]['rel_canonical'] ) && false === has_filter( 'wp_head', 'rel_canonical' ) && $this->holds_setup() && ( null !== self::native_slot( 'bp_head', 10, self::BP_CANONICAL ) || $this->holds_head() ) ) {
			$frame = AuthorityContext::pinned()->enter();

			// Bound to the site and to the BuddyPress route it was witnessed for; without a frame nothing is recorded.
			if ( null !== $frame ) {
				$this->moved = array(
					'frame' => $frame,
					'route' => self::route_identity(),
				);
			}
		}
	}

	/**
	 * Whether this instance holds BuddyPress's setup slot right now.
	 */
	private function holds_setup(): bool {
		return $this->owns_setup && null !== $this->setup_hook && $this->holds_wrapper( $this->setup_hook, 'wp_head', 8, self::BP_SETUP, 'bp_setup' );
	}

	/**
	 * Whether the top wp_head pass is handled, in the frame it began in, right now. Anything that cannot be proven is "no", which lets core's link through. For BuddyPress's own canonical ($community) the pass must also
	 * have been served for a community page, and a fresh capture of the BuddyPress route must be a community frame with exactly the identity the pass served: the same community page, not another one, not a native page.
	 *
	 * @param bool $community Whether the answer is for BuddyPress's canonical slot (the same-community proof is then required).
	 */
	private function suppressed( bool $community = false ): bool {
		try {
			$last = array_key_last( $this->passes );

			if ( null === $last || 0 !== $this->overflow || ! doing_action( 'wp_head' ) ) {
				return false;
			}

			$pass = $this->passes[ $last ];

			if ( ! $pass['suppress'] || null === $pass['frame'] || ( $community && null === $pass['community'] ) ) {
				return false;
			}

			$marker = $this->marker();
			$fresh  = AuthorityContext::pinned()->enter();
			$now    = array_key_last( $this->passes );

			if ( $community ) {
				$route = BuddyPressRequest::capture();

				if ( ! $route->is_community() || $route->cache_token() !== $pass['community'] ) {
					return false;
				}

				// The capture is code that is not ours: authority, the top pass, the pass stack and the slot are proven again after it, and any drift is native behavior.
				if ( AuthorityContext::pinned()->enter() !== $pass['frame'] || $marker !== $this->marker() || ! $this->holds_head() ) {
					return false;
				}

				$now = array_key_last( $this->passes );
			}

			return $fresh === $pass['frame'] && null !== $now && $this->passes[ $now ]['id'] === $pass['id'];
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Runs one filter callback of the metadata half under its latch and its proofs; anything that is not proven or fails gives back the exact incoming value.
	 *
	 * @param string  $name  The latch name.
	 * @param string  $id    The routed module that must be ready.
	 * @param mixed   $input The value the filter received.
	 * @param Closure $call  Takes the HeadOutput and returns the filtered value.
	 *
	 * @phpstan-param Closure(HeadOutput): mixed $call
	 */
	private function filtered( string $name, string $id, mixed $input, Closure $call ): mixed {
		if ( ! $this->latch( $name ) ) {
			return $input;
		}

		try {
			$context = AuthorityContext::pinned();
			$frame   = $context->enter();

			if ( null === $frame ) {
				return $input;
			}

			$route = $this->route();

			if ( null === $route || ! $this->proven( $context, $frame, $route ) || ! $route->ready( $id ) || ! $this->proven( $context, $frame, $route ) ) {
				return $input;
			}

			$value = $call( $route->head() );

			return $this->proven( $context, $frame, $route ) ? $value : $input;
		} catch ( Throwable ) {
			return $input;
		} finally {
			unset( $this->busy[ $name ] );
		}
	}

	/**
	 * Takes the latch of a callback: false when that same callback is already running.
	 *
	 * @param string $name The latch name.
	 */
	private function latch( string $name ): bool {
		if ( isset( $this->busy[ $name ] ) ) {
			return false;
		}

		$this->busy[ $name ] = true;

		return true;
	}

	/**
	 * The route of the current site, or null for anything that is not a HeadRoute.
	 */
	private function route(): ?HeadRoute {
		$route = ( $this->resolve )();

		return $route instanceof HeadRoute ? $route : null;
	}

	/**
	 * Whether WordPress is still in the captured frame and the route still belongs to the current site.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param HeadRoute            $route   The resolved route.
	 *
	 * @phpstan-impure
	 */
	private function proven( AuthorityContext $context, array $frame, HeadRoute $route ): bool {
		// The context is asked on both sides of the route's own question, which is code of its own.
		return $context->enter() === $frame && $route->in_current_site() && $context->enter() === $frame;
	}

	/**
	 * The id of the top pass when it is proven for this frame (not beyond the bound, captured in this very frame), otherwise null.
	 *
	 * @param array<string, mixed> $frame The captured frame.
	 */
	private function top_of( array $frame ): ?int {
		$last = array_key_last( $this->passes );

		if ( null === $last || 0 !== $this->overflow || $this->passes[ $last ]['frame'] !== $frame ) {
			return null;
		}

		return $this->passes[ $last ]['id'];
	}

	/**
	 * A fingerprint of the pass stack: any nested pass that began or ended in between changes it.
	 */
	private function marker(): string {
		$last = array_key_last( $this->passes );

		// The generation of the next pass is part of it: a nested pass that began and ended in between leaves the other three numbers as they were, but moves the generation.
		return $this->overflow . ':' . count( $this->passes ) . ':' . ( null === $last ? 0 : $this->passes[ $last ]['id'] ) . ':' . $this->next_pass;
	}

	/**
	 * Whether WordPress holds this object's own callback of the binding in the hook object of its hook: has_filter() answers the exact priority, and the entry under the key WordPress computes for that callback at that priority
	 * holds this very callback (same object, same method) with exactly the accepted arguments of the binding. has_filter() alone reads the key only, so a foreign function or other accepted arguments under the same key would pass it.
	 * Anything that cannot be proven, or that throws, is "no" for the caller's own catch; nothing is written.
	 *
	 * @param array{0: string, 1: string, 2: int, 3: int} $binding One entry of BINDINGS.
	 */
	private function holds_binding( array $binding ): bool {
		global $wp_filter;

		$callback = array( $this, $binding[1] );
		$hook     = $wp_filter[ $binding[0] ] ?? null;

		if ( has_filter( $binding[0], $callback ) !== $binding[2] || ! $hook instanceof WP_Hook ) {
			return false;
		}

		$key   = _wp_filter_build_unique_id( $binding[0], $callback, $binding[2] );
		$entry = null === $key ? null : ( $hook->callbacks[ $binding[2] ][ $key ] ?? null );

		return is_array( $entry ) && ( $entry['function'] ?? null ) === $callback && ( $entry['accepted_args'] ?? null ) === $binding[3];
	}

	/**
	 * The hook object of wp_head when its priority 10 slot "rel_canonical" is exactly core's default (the string function, one accepted argument), otherwise null.
	 */
	private static function native_canonical(): ?WP_Hook {
		global $wp_filter;

		if ( 10 !== has_filter( 'wp_head', 'rel_canonical' ) || ! function_exists( 'rel_canonical' ) ) {
			return null;
		}

		$hook  = $wp_filter['wp_head'] ?? null;
		$entry = $hook instanceof WP_Hook ? ( $hook->callbacks[10]['rel_canonical'] ?? null ) : null;

		if ( ! $hook instanceof WP_Hook || ! is_array( $entry ) || 'rel_canonical' !== ( $entry['function'] ?? null ) || 1 !== ( $entry['accepted_args'] ?? null ) ) {
			return null;
		}

		return $hook;
	}

	/**
	 * The hook object of a hook when its slot at the priority under the key of a string function is exactly a native default entry (the string function itself, one accepted argument, in the hook object WordPress
	 * holds for that hook, and the function exists), otherwise null. It reads only; nothing is written.
	 *
	 * @param string $hook     The hook name.
	 * @param int    $priority The priority of the slot.
	 * @param string $name     The function name, which is also the key of the slot.
	 */
	private static function native_slot( string $hook, int $priority, string $name ): ?WP_Hook {
		global $wp_filter;

		if ( has_filter( $hook, $name ) !== $priority || ! function_exists( $name ) ) {
			return null;
		}

		$object = $wp_filter[ $hook ] ?? null;
		$entry  = $object instanceof WP_Hook ? ( $object->callbacks[ $priority ][ $name ] ?? null ) : null;

		if ( ! $object instanceof WP_Hook || ! is_array( $entry ) || ( $entry['function'] ?? null ) !== $name || 1 !== ( $entry['accepted_args'] ?? null ) ) {
			return null;
		}

		return $object;
	}

	/**
	 * Whether the given hook object is still the one of its hook and the slot under the key at the priority still holds this object's wrapper method with exactly one accepted argument (the one of the native entry it replaced).
	 *
	 * @param WP_Hook $hook     The hook object whose slot was substituted.
	 * @param string  $name     The hook name.
	 * @param int     $priority The priority of the slot.
	 * @param string  $key      The key of the slot (the native function name).
	 * @param string  $method   The wrapper method of this object.
	 */
	private function holds_wrapper( WP_Hook $hook, string $name, int $priority, string $key, string $method ): bool {
		global $wp_filter;

		$entry = $hook->callbacks[ $priority ][ $key ] ?? null;

		return ( $wp_filter[ $name ] ?? null ) === $hook
			&& has_filter( $name, $key ) === $priority
			&& is_array( $entry )
			&& array( $this, $method ) === ( $entry['function'] ?? null )
			&& 1 === ( $entry['accepted_args'] ?? null );
	}

	/**
	 * Whether the given hook object is still the one of wp_head and its native "rel_canonical" slot at priority 10 still holds this object's wrapper with core's one accepted argument.
	 *
	 * @param WP_Hook $hook The hook object whose slot was substituted.
	 *
	 * @phpstan-impure
	 */
	private function holds_slot( WP_Hook $hook ): bool {
		global $wp_filter;

		$entry = $hook->callbacks[10]['rel_canonical'] ?? null;

		return ( $wp_filter['wp_head'] ?? null ) === $hook
			&& 10 === has_filter( 'wp_head', 'rel_canonical' )
			&& is_array( $entry )
			&& array( $this, 'core_canonical' ) === ( $entry['function'] ?? null )
			&& 1 === ( $entry['accepted_args'] ?? null );
	}
}
