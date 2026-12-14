<?php
/**
 * The one shared wp_robots callback of the shop's own pages that serves whatever site WordPress is on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use LogicException;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use Throwable;
use WP_Hook;

/**
 * Hooks wp_robots ONCE (priority 101, one accepted argument) and routes every call to the PageRobots of the graph of the site WordPress is on at that moment, instead of to the graph that happened to boot first. The constructor
 * stores the resolver (a closure that gives the current CommerceRobotsRoute; Bootstrap passes one that asks Bootstrap::current()) and nothing else: no graph, route or resolution is built before a callback runs.
 *
 * register() adds, once per instance, exactly one binding. It is reserved even while the commerce switch of the graph that registers first is off: that reservation is intentional and inert, because PageRobots checks its own
 * switch and the shared indexing policy on every call, and it is what lets a later graph of another site, whose commerce switch is on, be served by the same callback. A binding that somebody else installs later is never
 * overwritten, replaced or removed. The attempt is made at most once: the own addition is written down BEFORE its native call, the mark of "not ready" comes first, and the cleanup of a failed attempt removes only what is still
 * this object's own (the exact callback at its own priority and accepted argument count), best effort, so a step that fails or throws is swallowed. No callback table is reset or rewritten and no hook is removed by pattern.
 * is_registered() asks WordPress itself: the real priority AND the native entry under the key core builds for this very callback (its function exactly this object's robots() with exactly one accepted argument, because
 * has_filter() only proves that a key exists, not what is stored under it), so a binding that was lost, rewritten or taken over later makes it false, is never silently repaired, and is never removed by this object.
 *
 * The callback has its own latch, set BEFORE the registration, the environment or the resolver is asked: a call from inside it gets its input back unchanged and asks nothing. Each call captures a fresh AuthorityContext and
 * proves, before and after the origin of the resolved route, its readiness, the getter of its output and the work of the output, that WordPress is still in the captured frame (asked on both sides of the route's own site
 * question) and the route still belongs to it. The output is given an allow closure that proves that SAME frame, route and readiness again at every boundary its guarded read crosses. A second site's graph is never read after
 * an observed drift. On any drift, refusal or exception the original input is returned. Nothing is echoed or buffered here.
 *
 * Readiness here is ONLY about this one filter binding and the origin of the graph: it never claims that any other commerce callback (the product script, the change hooks) is registered for that graph.
 *
 * Not claimed: rollback or suppression of what a filter or action of another plugin does while this runs, an away-and-back site switch nobody can observe, and atomicity of the callback.
 */
final class CommerceRobotsHooks {

	/**
	 * The priority of the callback, the same the shop's own robots filter always had: after the head output's own robots decision.
	 */
	private const PRIORITY = 101;

	/**
	 * The number of arguments the callback accepts (the directive map).
	 */
	private const ARGS = 1;

	/**
	 * Whether register() was attempted (set before any hook is touched, never cleared).
	 *
	 * @var bool
	 */
	private bool $attempted = false;

	/**
	 * Whether the only attempt completed and the binding was proven present.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Whether the callback is running right now.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Stores the resolver; nothing is called here.
	 *
	 * @param Closure $resolve Gives the CommerceRobotsRoute of the site WordPress is on; anything else it returns or throws is a refusal.
	 *
	 * @phpstan-param Closure(): mixed $resolve
	 */
	public function __construct( private readonly Closure $resolve ) {
	}

	/**
	 * Adds the binding once. A second call, a call from inside it and a call after a failed attempt return without touching a hook. A failure is not thrown: it is rolled back as far as it is this attempt's own and leaves
	 * is_registered() false. An entry of the same callback that already exists is not this attempt's own: the attempt then adds nothing at all.
	 */
	public function register(): void {
		if ( $this->attempted ) {
			return;
		}

		$this->attempted = true;

		// What this attempt intends to own is written down BEFORE the native call, so that a call that changed a table and then threw can still be undone.
		$added = false;

		try {
			if ( false !== has_filter( 'wp_robots', array( $this, 'robots' ) ) ) {
				throw new LogicException( 'The commerce robots binding is unavailable.' );
			}

			$added = true;

			add_filter( 'wp_robots', array( $this, 'robots' ), self::PRIORITY, self::ARGS );

			if ( ! $this->holds() ) {
				throw new LogicException( 'The commerce robots binding is unavailable.' );
			}

			$this->registered = true;
		} catch ( Throwable ) {
			// Not ready first, then a best-effort cleanup of this attempt's own addition only. No message is kept.
			$this->registered = false;

			if ( $added ) {
				$this->undo();
			}
		}
	}

	/**
	 * Whether the attempt completed and WordPress still has the own wp_robots callback at priority 101 with one accepted argument. A binding that was removed or replaced later by anyone makes this false and is never
	 * reinstalled.
	 */
	public function is_registered(): bool {
		if ( ! $this->registered ) {
			return false;
		}

		try {
			return $this->holds();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The robots directives of the current site's own graph with the shop's default noindex applied, or exactly the input.
	 *
	 * @param mixed $robots The directives passed through wp_robots.
	 */
	public function robots( mixed $robots ): mixed {
		if ( $this->busy ) {
			return $robots;
		}

		$this->busy = true;

		try {
			$context = AuthorityContext::pinned();
			$frame   = $context->enter();

			if ( null === $frame ) {
				return $robots;
			}

			$route = $this->route();

			if ( null === $route || ! $this->proven( $context, $frame, $route ) || ! $route->ready() || ! $this->proven( $context, $frame, $route ) ) {
				return $robots;
			}

			$output = $route->output();

			if ( ! $this->proven( $context, $frame, $route ) ) {
				return $robots;
			}

			$result = $output->robots_routed( $robots, $this->allow( $context, $frame, $route ) );

			return $this->proven( $context, $frame, $route ) && true === $route->ready() && $this->proven( $context, $frame, $route ) ? $result : $robots;
		} catch ( Throwable ) {
			return $robots;
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * The route of the current site, or null for anything that is not a CommerceRobotsRoute.
	 */
	private function route(): ?CommerceRobotsRoute {
		$route = ( $this->resolve )();

		return $route instanceof CommerceRobotsRoute ? $route : null;
	}

	/**
	 * Whether WordPress is still in the captured frame and the route still belongs to the current site.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param CommerceRobotsRoute  $route   The resolved route.
	 *
	 * @phpstan-impure
	 */
	private function proven( AuthorityContext $context, array $frame, CommerceRobotsRoute $route ): bool {
		// The context is asked on both sides of the route's own question, which is code of its own.
		return $context->enter() === $frame && $route->in_current_site() && $context->enter() === $frame;
	}

	/**
	 * The closure the output asks at every boundary of its guarded read: true only while the SAME frame is proven and the route is ready (the shared binding present, the site its own). Anything else, and anything that
	 * throws, is false.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param CommerceRobotsRoute  $route   The resolved route.
	 *
	 * @phpstan-return Closure(): bool
	 */
	private function allow( AuthorityContext $context, array $frame, CommerceRobotsRoute $route ): Closure {
		return function () use ( $context, $frame, $route ): bool {
			try {
				return $this->proven( $context, $frame, $route ) && true === $route->ready() && $this->proven( $context, $frame, $route );
			} catch ( Throwable ) {
				return false;
			}
		};
	}

	/**
	 * Removes this object's own wp_robots callback at its own priority and accepted argument count, only while the native slot still holds exactly it (a function that somebody else wrote under the same key is never
	 * removed), and nothing else; a step that throws is swallowed.
	 */
	private function undo(): void {
		try {
			if ( $this->holds() ) {
				remove_filter( 'wp_robots', array( $this, 'robots' ), self::PRIORITY );
			}
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Whether the native wp_robots hook object really holds this object's robots(): the real priority (has_filter), and, under the key core builds for exactly this callback at that priority, an entry whose function is
	 * this object's callback with exactly one accepted argument. has_filter() only proves that the key exists, not what is stored under it, so a foreign function written under the same key, or an entry with another
	 * accepted argument count, is not "held" (and is therefore neither ready nor removed). No table is written here.
	 */
	private function holds(): bool {
		global $wp_filter;

		if ( self::PRIORITY !== has_filter( 'wp_robots', array( $this, 'robots' ) ) || ! function_exists( '_wp_filter_build_unique_id' ) ) {
			return false;
		}

		$hook = $wp_filter['wp_robots'] ?? null;

		if ( ! $hook instanceof WP_Hook ) {
			return false;
		}

		$key   = _wp_filter_build_unique_id( 'wp_robots', array( $this, 'robots' ), self::PRIORITY );
		$entry = $hook->callbacks[ self::PRIORITY ][ $key ] ?? null;

		return is_array( $entry ) && array( $this, 'robots' ) === ( $entry['function'] ?? null ) && self::ARGS === ( $entry['accepted_args'] ?? null );
	}
}
