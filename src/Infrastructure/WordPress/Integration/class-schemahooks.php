<?php
/**
 * The one shared set of schema callbacks (the JSON-LD script of the head and the advanced entry shortcode) that serves whatever site WordPress is on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use LogicException;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Names;
use Throwable;
use WP_Hook;

/**
 * Hooks the schema output ONCE and routes every call to the graph of the site WordPress is on at that moment, instead of to the graph that happened to boot first. The constructor stores the resolver (a closure that
 * gives the current SchemaRoute; Bootstrap passes one that asks Bootstrap::current()) and nothing else: no graph, route or resolution is built before a callback runs.
 *
 * register() adds, once per instance, exactly two bindings: wp_head print_schema at priority 3 with no accepted argument, and the shortcode Names::SHORTCODE with this object's render(). The shortcode is reserved even
 * while the schema module of the graph that registers first is switched off. That reservation is intentional and inert: with the module off every callback gives an empty own output (nothing is printed, the shortcode
 * renders an empty string), and the reservation is what lets a later graph of another site, whose schema module is on, be served by the same callbacks. A shortcode of that name that somebody else registered first, and a
 * binding that somebody else installs later, are never overwritten, replaced or removed. The attempt is made at most once: each own addition is written down BEFORE its native call, the mark of "not ready" comes first, and
 * the cleanup of a failed attempt removes only what is still this object's own (the exact callback of wp_head, the shortcode while it still holds exactly this object's callback), each step on its own, so a step that fails
 * or throws is swallowed; this is best effort, not a full rollback. No callback table is reset or rewritten and no hook is removed by pattern. is_registered() asks WordPress itself: for wp_head the real priority AND the native entry under the key core builds for this very callback (its function is exactly this object's print_schema() with no
 * accepted argument, because has_filter() only proves that a key exists, not what is stored under it), and for the shortcode the exact callback it holds, not only a flag, so a binding that was lost, rewritten or taken
 * over later makes it false, is never silently repaired, and is never removed by the cleanup of this object.
 *
 * Every callback has its own latch, set BEFORE the environment or the resolver is asked: a call of the same callback from inside it gets neutral input (nothing is printed, the shortcode gives an empty string) and asks
 * nothing; different callbacks may nest. Each call captures a fresh AuthorityContext and proves, before and after the origin of the resolved route, the readiness of its module, the getter of its output and the work of the
 * output, that WordPress is still in the captured frame (asked on both sides of the route's own site question) and the route still belongs to it. The print callback hands the head output an allow closure that proves that SAME
 * frame and the route and its readiness again at every boundary the output and the contributor commit cross. A second site's graph is never read after an observed drift. On any drift, refusal or exception a callback prints
 * or returns nothing further of its own (a script that was already echoed before the failure stays on the page). The public methods may be called directly without register(); they still need the real readiness of the resolved route.
 *
 * Not claimed: rollback or suppression of what a filter or action of another plugin does while these run, an echoed script that cannot be taken back, an away-and-back site switch nobody can observe, the identity of the
 * post or query, and atomicity of any callback.
 */
final class SchemaHooks {

	/**
	 * The priority of the head callback: after the title and robots tag of core and the metadata and social tags, before the local and shop scripts.
	 */
	private const PRIORITY = 3;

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
	 * @param Closure $resolve Gives the SchemaRoute of the site WordPress is on; anything else it returns or throws is a refusal.
	 *
	 * @phpstan-param Closure(): mixed $resolve
	 */
	public function __construct( private readonly Closure $resolve ) {
	}

	/**
	 * Adds the two bindings once. A second call, a call from inside it and a call after a failed attempt return without touching a hook. A failure is not thrown: it is rolled back as far as it is this attempt's own and
	 * leaves is_registered() false. A shortcode of the same name that already exists is foreign and is neither used nor overwritten: the attempt then adds nothing at all.
	 */
	public function register(): void {
		if ( $this->attempted ) {
			return;
		}

		$this->attempted = true;

		// What this attempt intends to own is written down BEFORE the native call, so that a call that changed a table and then threw can still be undone.
		$added_head      = false;
		$added_shortcode = false;

		try {
			if ( false !== has_filter( 'wp_head', array( $this, 'print_schema' ) ) || shortcode_exists( Names::SHORTCODE ) ) {
				throw new LogicException( 'The schema bindings are unavailable.' );
			}

			$added_head = true;

			add_action( 'wp_head', array( $this, 'print_schema' ), self::PRIORITY, 0 );

			if ( ! $this->holds_head() ) {
				throw new LogicException( 'The schema bindings are unavailable.' );
			}

			$added_shortcode = true;

			add_shortcode( Names::SHORTCODE, array( $this, 'render' ) );

			if ( ! $this->holds_shortcode() ) {
				throw new LogicException( 'The schema bindings are unavailable.' );
			}

			$this->registered = true;
		} catch ( Throwable ) {
			// Not ready first, then a best-effort cleanup of this attempt's own additions only, each step on its own. No message is kept.
			$this->registered = false;

			if ( $added_shortcode ) {
				$this->undo_shortcode();
			}

			if ( $added_head ) {
				$this->undo_head();
			}
		}
	}

	/**
	 * Whether the attempt completed and WordPress still has the own wp_head callback at priority 3 and the shortcode bound to exactly this object's render(). A binding that was removed or replaced later by anyone makes
	 * this false and is never reinstalled.
	 */
	public function is_registered(): bool {
		if ( ! $this->registered ) {
			return false;
		}

		try {
			return $this->holds_head() && $this->holds_shortcode();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Prints the JSON-LD script of the current site's graph through its own routed output, or nothing. The output itself guards the work, the echo and the contributor commit with the allow closure given here.
	 */
	public function print_schema(): void {
		if ( ! $this->latch( 'print_schema' ) ) {
			return;
		}

		try {
			$context = AuthorityContext::pinned();
			$frame   = $context->enter();

			if ( null === $frame ) {
				return;
			}

			$route = $this->route();

			if ( null === $route || ! $this->proven( $context, $frame, $route ) || ! $route->ready() || ! $this->proven( $context, $frame, $route ) ) {
				return;
			}

			$output = $route->output();

			if ( ! $this->proven( $context, $frame, $route ) ) {
				return;
			}

			$output->print_routed( $this->allow( $context, $frame, $route ) );
		} catch ( Throwable ) {
			// No detail is kept. A script that was already echoed before the failure cannot be taken back, and the contributors that were already told stay told; only what was not yet done is not done.
			return;
		} finally {
			unset( $this->busy['print_schema'] );
		}
	}

	/**
	 * The markup of the advanced schema entry the shortcode names, from the graph of the site WordPress is on, or an empty string.
	 *
	 * @param mixed $atts    The attributes of the shortcode: "id".
	 * @param mixed $content The enclosed content (the shortcode is not an enclosing one).
	 * @param mixed $tag     The tag the shortcode was found under.
	 */
	public function render( mixed $atts = array(), mixed $content = null, mixed $tag = '' ): string {
		unset( $content, $tag );

		if ( ! $this->latch( 'render' ) ) {
			return '';
		}

		try {
			$context = AuthorityContext::pinned();
			$frame   = $context->enter();

			if ( null === $frame ) {
				return '';
			}

			$route = $this->route();

			if ( null === $route || ! $this->proven( $context, $frame, $route ) || ! $route->ready() || ! $this->proven( $context, $frame, $route ) ) {
				return '';
			}

			$entry = $route->entry();

			if ( ! $this->proven( $context, $frame, $route ) ) {
				return '';
			}

			$markup = $entry->render( $atts );

			return $this->proven( $context, $frame, $route ) && true === $route->ready() && $this->proven( $context, $frame, $route ) ? $markup : '';
		} catch ( Throwable ) {
			return '';
		} finally {
			unset( $this->busy['render'] );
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
	 * The route of the current site, or null for anything that is not a SchemaRoute.
	 */
	private function route(): ?SchemaRoute {
		$route = ( $this->resolve )();

		return $route instanceof SchemaRoute ? $route : null;
	}

	/**
	 * Whether WordPress is still in the captured frame and the route still belongs to the current site.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param SchemaRoute          $route   The resolved route.
	 *
	 * @phpstan-impure
	 */
	private function proven( AuthorityContext $context, array $frame, SchemaRoute $route ): bool {
		// The context is asked on both sides of the route's own question, which is code of its own.
		return $context->enter() === $frame && $route->in_current_site() && $context->enter() === $frame;
	}

	/**
	 * The closure the head output asks at every boundary of its routed print: true only while the SAME frame is proven and the route is ready (its module registered, the shared bindings present, the site its own).
	 * Anything else, and anything that throws, is false.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param SchemaRoute          $route   The resolved route.
	 *
	 * @phpstan-return Closure(): bool
	 */
	private function allow( AuthorityContext $context, array $frame, SchemaRoute $route ): Closure {
		return function () use ( $context, $frame, $route ): bool {
			try {
				return $this->proven( $context, $frame, $route ) && true === $route->ready() && $this->proven( $context, $frame, $route );
			} catch ( Throwable ) {
				return false;
			}
		};
	}

	/**
	 * Removes this object's own wp_head callback at its own priority, only while the native slot still holds exactly it (a function that somebody else wrote under the same key is never removed), and nothing else; a
	 * step that throws is swallowed.
	 */
	private function undo_head(): void {
		try {
			if ( $this->holds_head() ) {
				remove_action( 'wp_head', array( $this, 'print_schema' ), self::PRIORITY );
			}
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Whether the native wp_head hook object really holds this object's print_schema(): the real priority (has_filter), and, under the key core builds for exactly this callback at that priority, an entry whose function is
	 * this object's callback with no accepted argument. has_filter() only proves that the key exists, not what is stored under it, so a foreign function written under the same key, or an entry with another accepted
	 * argument count, is not "held" (and is therefore neither ready nor removed). No table is written here.
	 */
	private function holds_head(): bool {
		global $wp_filter;

		if ( self::PRIORITY !== has_filter( 'wp_head', array( $this, 'print_schema' ) ) || ! function_exists( '_wp_filter_build_unique_id' ) ) {
			return false;
		}

		$hook = $wp_filter['wp_head'] ?? null;

		if ( ! $hook instanceof WP_Hook ) {
			return false;
		}

		$key   = _wp_filter_build_unique_id( 'wp_head', array( $this, 'print_schema' ), self::PRIORITY );
		$entry = $hook->callbacks[ self::PRIORITY ][ $key ] ?? null;

		return is_array( $entry ) && array( $this, 'print_schema' ) === ( $entry['function'] ?? null ) && 0 === ( $entry['accepted_args'] ?? null );
	}

	/**
	 * Removes the shortcode, only while it still holds exactly this object's callback (a binding of anybody else is never removed); a step that throws is swallowed.
	 */
	private function undo_shortcode(): void {
		try {
			if ( $this->holds_shortcode() ) {
				remove_shortcode( Names::SHORTCODE );
			}
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Whether the shortcode of the advanced entries is bound to exactly this object's render() right now.
	 */
	private function holds_shortcode(): bool {
		global $shortcode_tags;

		return is_array( $shortcode_tags ) && array( $this, 'render' ) === ( $shortcode_tags[ Names::SHORTCODE ] ?? null );
	}
}
