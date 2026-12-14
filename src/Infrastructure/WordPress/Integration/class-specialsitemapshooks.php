<?php
/**
 * The one shared set of special sitemap callbacks (the news, video and podcast request, the robots.txt lines and the locations the generic index asks for) that serves whatever site WordPress is on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use LogicException;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Output;
use Throwable;
use WP_Hook;

/**
 * Hooks the special sitemap family ONCE and routes every call to the graph of the site WordPress is on at that moment, instead of to the graph that happened to boot first. The constructor stores the resolver (a
 * closure that gives the current SpecialSitemapsRoute; Bootstrap passes one that asks Bootstrap::current()) and nothing else: no graph, route or resolution is built before a callback runs.
 *
 * register() adds, once per instance, exactly two bindings, in this order: template_redirect serve (priority 0, no accepted argument) and robots_txt robots_txt (100, two arguments). Both are reserved even while the
 * special sitemaps module of the graph that registers first is switched off. That reservation is intentional and inert: with the module off every callback gives the incoming value or nothing (the route is not ready,
 * so nothing is built, read or queried), and the reservation is what lets a later graph of another site, whose module is on, be served by the same callbacks. It intercepts no hook by pattern, takes no module
 * registration over and resets no query or global. The attempt is made at most once: each own binding is written down BEFORE its native call, the mark of "not ready" comes first, and each binding is proven in the hook
 * object itself, not only by has_filter(): the entry under the key and priority WordPress computes for this object's callback must hold exactly this object's callback and the accepted arguments of the binding. The cleanup of
 * a failed attempt removes only those own entries that the proof still shows as own, each step on its own, so a step that fails or throws is swallowed; this is best effort, not a full rollback, and nothing is
 * replayed or repaired later. A binding of this very object that already exists is refused and never removed; callbacks of others are never touched. is_registered() asks WordPress itself for those two bindings and
 * nothing else.
 *
 * Every callback has its own latch, set BEFORE the environment or the resolver is asked: a call of the same callback from inside it gets neutral input (a filter hands back what it was given, serve does nothing, the
 * locations are an empty list) and asks nothing; different callbacks may nest. Each call captures a fresh AuthorityContext and proves, around the cheap request preflight, the resolver, the origin of the resolved route,
 * its readiness, the getter and the work, that WordPress is still in the captured frame (asked on both sides of the route's own site question) and the route still belongs to it. serve() asks the cheap request preflight
 * of Output under that same frame before any graph is resolved, so an ordinary page view that is not marked as a special address reads no graph, no setting and no factory; robots_txt() and locations() hand back what they
 * were given, without a resolver, for input that cannot matter (a text that is not a string, a site that is not public, a kind that is not one of the two). serve() and the two filters hand the output or the discovery an
 * allow closure that proves that SAME frame and the route and its readiness again at every boundary they cross, and the filters prove the result once more before it is returned. A second site's graph is never
 * read after an observed drift. On any drift, refusal or exception a callback returns exactly what it was given, an empty list (locations) or nothing (serve). The public methods may be called directly without
 * register(); they still need the real readiness of the resolved route.
 *
 * Not claimed: rollback or suppression of what a filter or action of another plugin does while these run, a status line, header or body part that was already sent, an away-and-back site switch nobody can observe, the
 * identity of the request or query, the transports that are not these two bindings (admin, MCP, every other event family) and atomicity of any callback.
 */
final class SpecialSitemapsHooks {

	/**
	 * The bindings, in registration order: hook, own method, priority, accepted arguments.
	 *
	 * @var list<array{0: string, 1: string, 2: int, 3: int}>
	 */
	private const BINDINGS = array(
		array( 'template_redirect', 'serve', 0, 0 ),
		array( 'robots_txt', 'robots_txt', 100, 2 ),
	);

	/**
	 * Whether register() was attempted (set before any hook is touched, never cleared).
	 *
	 * @var bool
	 */
	private bool $attempted = false;

	/**
	 * Whether the only attempt completed and both bindings were proven present.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * The callbacks that are running right now, by name.
	 *
	 * @var array<string, bool>
	 */
	private array $busy = array();

	/**
	 * Stores the resolver; nothing is called here.
	 *
	 * @param Closure $resolve Gives the SpecialSitemapsRoute of the site WordPress is on; anything else it returns or throws is a refusal.
	 *
	 * @phpstan-param Closure(): mixed $resolve
	 */
	public function __construct( private readonly Closure $resolve ) {
	}

	/**
	 * Adds the two bindings once. A second call, a call from inside it and a call after a failed attempt return without touching a hook. A failure is not thrown: it is rolled back as far as it is this attempt's own and
	 * leaves is_registered() false.
	 */
	public function register(): void {
		if ( $this->attempted ) {
			return;
		}

		$this->attempted = true;

		// What this attempt intends to own is written down BEFORE the native call, so that a call that changed a table and then threw can still be undone. A binding of this very object that is already there is not
		// this attempt's: it is refused, never recorded and never removed.
		$added = array();

		try {
			foreach ( self::BINDINGS as $binding ) {
				if ( false !== has_filter( $binding[0], array( $this, $binding[1] ) ) ) {
					throw new LogicException( 'The special sitemap bindings are unavailable.' );
				}

				$added[] = $binding;

				add_filter( $binding[0], array( $this, $binding[1] ), $binding[2], $binding[3] );

				if ( ! $this->holds_binding( $binding ) ) {
					throw new LogicException( 'The special sitemap bindings are unavailable.' );
				}
			}

			$this->registered = true;
		} catch ( Throwable ) {
			// Not ready first, then a best-effort cleanup of this attempt's own entries only, each step on its own: a failing step is swallowed and never hides the others, and no callback table is rewritten.
			// No full rollback is guaranteed; no message is kept.
			$this->registered = false;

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
		}
	}

	/**
	 * Whether the attempt completed and WordPress still has both own bindings at their exact priority, with this object's own callback and accepted arguments in the slot (a same-key entry of someone else is not
	 * ready). A binding that was removed or replaced later by anyone makes this false and is never reinstalled.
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
		} catch ( Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * Answers a valid address of the news sitemap, the video sitemap or the podcast feed of the current site's graph through its own routed output and lets that output end the request, or does nothing at all. The
	 * cheap request preflight of Output runs first, under the same captured frame, before any graph is resolved.
	 */
	public function serve(): void {
		if ( ! $this->latch( 'serve' ) ) {
			return;
		}

		try {
			$context = AuthorityContext::pinned();
			$frame   = $context->enter();

			if ( null === $frame ) {
				return;
			}

			// The preflight reads only the ambient request; the frame is proven on both sides of it. A page view that is not marked as a special address ends here, before any graph exists.
			if ( $context->enter() !== $frame || ! Output::routable_request() || $context->enter() !== $frame ) {
				return;
			}

			$route = $this->routed( $context, $frame );

			if ( null === $route ) {
				return;
			}

			$output = $route->output();

			if ( ! $this->proven( $context, $frame, $route ) ) {
				return;
			}

			$output->serve_routed( $this->allow( $context, $frame, $route ) );
		} catch ( Throwable ) {
			// No detail is kept. A status line, header or body part that was already sent cannot be taken back; only what was not yet done is not done.
			return;
		} finally {
			unset( $this->busy['serve'] );
		}
	}

	/**
	 * The robots_txt filter of the current site's graph, or exactly the incoming text. Text that is not a string and a site that is not public are answered with the incoming value before anything is resolved.
	 *
	 * @param mixed $text        The robots.txt text computed so far.
	 * @param mixed $site_public Whether WordPress considers the site public.
	 */
	public function robots_txt( mixed $text, mixed $site_public = true ): mixed {
		if ( ! $this->latch( 'robots_txt' ) ) {
			return $text;
		}

		try {
			if ( ! is_string( $text ) || ! $site_public ) {
				return $text;
			}

			return $this->through(
				$text,
				static fn ( SpecialSitemapsRoute $route ): SpecialDiscovery => $route->discovery(),
				static fn ( SpecialDiscovery $discovery, Closure $allow ): mixed => $discovery->robots_txt_routed( $text, $site_public, $allow )
			);
		} finally {
			unset( $this->busy['robots_txt'] );
		}
	}

	/**
	 * The addresses that the generic sitemap index (SpecialDiscovery::LOCATIONS_FILES) or the robots.txt (SpecialDiscovery::LOCATIONS_INDEXES) announce for the current site's graph, or an empty list. A kind that is
	 * neither is answered with an empty list before anything is resolved.
	 *
	 * @param string $kind     SpecialDiscovery::LOCATIONS_FILES or SpecialDiscovery::LOCATIONS_INDEXES.
	 * @param string $home_url The absolute home URL.
	 * @param bool   $pretty   True for the path form of the addresses, false for the flat query form.
	 * @return list<string>
	 */
	public function locations( string $kind, string $home_url, bool $pretty ): array {
		if ( ! $this->latch( 'locations' ) ) {
			return array();
		}

		try {
			if ( SpecialDiscovery::LOCATIONS_FILES !== $kind && SpecialDiscovery::LOCATIONS_INDEXES !== $kind ) {
				return array();
			}

			$found = $this->through(
				array(),
				static fn ( SpecialSitemapsRoute $route ): SpecialDiscovery => $route->discovery(),
				static fn ( SpecialDiscovery $discovery, Closure $allow ): mixed => $discovery->locations_routed( $kind, $home_url, $pretty, $allow )
			);

			if ( ! is_array( $found ) ) {
				return array();
			}

			$urls = array();

			foreach ( $found as $url ) {
				if ( ! is_string( $url ) ) {
					return array();
				}

				$urls[] = $url;
			}

			return $urls;
		} finally {
			unset( $this->busy['locations'] );
		}
	}

	/**
	 * The proofs and the work of one callback that needs the discovery, under a latch the caller already holds: anything that is not proven or fails gives back the exact incoming value.
	 *
	 * @param mixed   $input The value the callback received (or the neutral one).
	 * @param Closure $get   Takes the resolved route and gives the object the work is asked of.
	 * @param Closure $call  Takes that object and the allow closure of the operation and returns the value.
	 *
	 * @phpstan-param Closure(SpecialSitemapsRoute): SpecialDiscovery $get
	 * @phpstan-param Closure(SpecialDiscovery, Closure): mixed $call
	 */
	private function through( mixed $input, Closure $get, Closure $call ): mixed {
		try {
			$context = AuthorityContext::pinned();
			$frame   = $context->enter();

			if ( null === $frame ) {
				return $input;
			}

			$route = $this->routed( $context, $frame );

			if ( null === $route ) {
				return $input;
			}

			$target = $get( $route );

			if ( ! $this->proven( $context, $frame, $route ) ) {
				return $input;
			}

			// The routed method of the discovery proves every explicit read it makes with the SAME frame, route and readiness; what it gives back is proven once more below.
			$value = $call( $target, $this->allow( $context, $frame, $route ) );

			return $this->still( $context, $frame, $route ) ? $value : $input;
		} catch ( Throwable ) {
			return $input;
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
	 * The route of the current site, or null for anything that is not a SpecialSitemapsRoute.
	 */
	private function route(): ?SpecialSitemapsRoute {
		$route = ( $this->resolve )();

		return $route instanceof SpecialSitemapsRoute ? $route : null;
	}

	/**
	 * The resolved route of the current site while the frame is proven and the route is ready, otherwise null. The frame is proven immediately BEFORE the resolver is called (the resolver is code of its own, it may
	 * compose a graph, and an earlier observed drift must never reach it), then the route is proven, ready and proven again.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 */
	private function routed( AuthorityContext $context, array $frame ): ?SpecialSitemapsRoute {
		if ( $context->enter() !== $frame ) {
			return null;
		}

		$route = $this->route();

		return null !== $route && $this->still( $context, $frame, $route ) ? $route : null;
	}

	/**
	 * Whether WordPress is still in the captured frame and the route still belongs to the current site.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param SpecialSitemapsRoute $route   The resolved route.
	 *
	 * @phpstan-impure
	 */
	private function proven( AuthorityContext $context, array $frame, SpecialSitemapsRoute $route ): bool {
		// The context is asked on both sides of the route's own question, which is code of its own.
		return $context->enter() === $frame && $route->in_current_site() && $context->enter() === $frame;
	}

	/**
	 * The frame and the route proven, the route really ready (its module registered, the shared bindings present, the site its own) and the frame and the route proven again.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param SpecialSitemapsRoute $route   The resolved route.
	 */
	private function still( AuthorityContext $context, array $frame, SpecialSitemapsRoute $route ): bool {
		return $this->proven( $context, $frame, $route ) && true === $route->ready() && $this->proven( $context, $frame, $route );
	}

	/**
	 * The closure the routed output and the routed discovery ask at every boundary: true only while the SAME frame is proven and the route is ready. Anything else, and anything that throws, is false.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param SpecialSitemapsRoute $route   The resolved route.
	 *
	 * @phpstan-return Closure(): bool
	 */
	private function allow( AuthorityContext $context, array $frame, SpecialSitemapsRoute $route ): Closure {
		return function () use ( $context, $frame, $route ): bool {
			try {
				return $this->still( $context, $frame, $route );
			} catch ( Throwable ) {
				return false;
			}
		};
	}

	/**
	 * Whether WordPress holds this object's own callback of the binding in the hook object of its hook: has_filter() answers the exact priority, and the entry under the key WordPress computes for that callback at that
	 * priority holds this very callback (same object, same method) with exactly the accepted arguments of the binding. has_filter() alone reads the key only, so a foreign function or other accepted arguments under the
	 * same key would pass it. Anything that cannot be proven is "no"; nothing is written.
	 *
	 * @param array{0: string, 1: string, 2: int, 3: int} $binding One entry of BINDINGS.
	 */
	private function holds_binding( array $binding ): bool {
		global $wp_filter;

		$callback = array( $this, $binding[1] );
		$hook     = $wp_filter[ $binding[0] ] ?? null;

		if ( $binding[2] !== has_filter( $binding[0], $callback ) || ! $hook instanceof WP_Hook || ! function_exists( '_wp_filter_build_unique_id' ) ) {
			return false;
		}

		$key   = _wp_filter_build_unique_id( $binding[0], $callback, $binding[2] );
		$entry = null === $key ? null : ( $hook->callbacks[ $binding[2] ][ $key ] ?? null );

		return is_array( $entry ) && $callback === ( $entry['function'] ?? null ) && $binding[3] === ( $entry['accepted_args'] ?? null );
	}
}
