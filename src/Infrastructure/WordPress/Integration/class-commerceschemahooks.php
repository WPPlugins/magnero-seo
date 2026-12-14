<?php
/**
 * The one shared set of shop schema callbacks (the Product script of the head and the three replacement filters of the shop plugins) that serves whatever site WordPress is on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use LogicException;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\Commerce\ProductSchemaOutput;
use Throwable;
use WP_Hook;

/**
 * Hooks the shop's product schema ONCE and routes every call to the ProductSchemaOutput of the graph of the site WordPress is on at that moment (the output that shares that graph's CompositionState), instead of to the graph
 * that happened to boot first. The constructor stores the resolver (a closure that gives the current CommerceSchemaRoute; Bootstrap passes one that asks Bootstrap::current()) and nothing else: no graph, route or resolution is
 * built before a callback runs.
 *
 * register() adds, once per instance, exactly four bindings: wp_head print_schema() at priority 4 with no accepted argument, and core_product() on woocommerce_structured_data_product, core_review() on
 * woocommerce_structured_data_review and core_download() on edd_generate_download_structured_data, each at priority PHP_INT_MAX with two accepted arguments. They are reserved even while the commerce switch of the graph that
 * registers first is off: that reservation is intentional and inert, because the output checks its own switches and the shared schema switch on every call, and it is what lets a later graph of another site, whose commerce switch
 * is on, be served by the same callbacks. No shortcode is added, nothing is buffered, and the hooks of the shop plugins or of anybody else are never replaced or removed. A binding that somebody else installs later is never
 * overwritten, replaced or removed either. The attempt is made at most once: the mark of "not ready" comes first, each own addition is written down BEFORE its native call, and the cleanup of a failed attempt removes only
 * what is still this object's own (the exact callback at its own priority and accepted argument count), each step on its own and best effort, so a step that fails or throws is swallowed. No callback table is reset or
 * rewritten, a binding that was stolen is not repaired, and no hook is removed by pattern. is_registered() asks WordPress itself, for ALL four bindings: the real priority AND the native entry under the key core builds for
 * each callback (its function exactly this object's method with exactly its accepted argument count, because has_filter() only proves that a key exists, not what is stored under it), so a binding that was lost, rewritten or
 * taken over later makes it false, is never silently repaired, and is never removed by this object.
 *
 * Every callback has its own latch, set BEFORE the context, the resolver or the readiness is asked: a call of the same callback from inside it gets neutral input (nothing is printed, the original filter input is returned)
 * and asks nothing; different callbacks may nest, and the shared latch of the output protects the routed work across them. Each call captures a fresh AuthorityContext and proves, before and after the origin of the resolved
 * route, its readiness, the getter of its output and the work of the output, that WordPress is still in the captured frame (asked on both sides of the route's own site question) and the route still belongs to it. The output
 * is given an allow closure that proves that SAME frame, route and readiness again at every boundary its guarded read crosses. A second site's graph is never resolved after an observed drift. On any drift, refusal, wrong
 * type or exception a callback prints or returns nothing further of its own and the filters return exactly their original input (a script that was already echoed before the failure stays on the page). The public methods
 * may be called directly without register(); they still need the real readiness of the resolved route, which includes all four bindings.
 *
 * Readiness here is ONLY about these four bindings and the origin of the graph: it never claims that the change hooks of that graph are registered.
 *
 * Not claimed: rollback or suppression of what a filter or action of another plugin does while these run, an echoed script that cannot be taken back, an away-and-back site switch nobody can observe, side effects of a
 * foreign hook that ran during an addition, and atomicity of any callback.
 */
final class CommerceSchemaHooks {

	/**
	 * The four own bindings by method name: the hook, the priority and the number of accepted arguments. The script comes after the shared schema output (priority 3); the three filters run last, after whatever the shop
	 * plugin and others added to the markup.
	 */
	private const BINDINGS = array(
		'print_schema'  => array(
			'hook'     => 'wp_head',
			'priority' => 4,
			'args'     => 0,
		),
		'core_product'  => array(
			'hook'     => 'woocommerce_structured_data_product',
			'priority' => PHP_INT_MAX,
			'args'     => 2,
		),
		'core_review'   => array(
			'hook'     => 'woocommerce_structured_data_review',
			'priority' => PHP_INT_MAX,
			'args'     => 2,
		),
		'core_download' => array(
			'hook'     => 'edd_generate_download_structured_data',
			'priority' => PHP_INT_MAX,
			'args'     => 2,
		),
	);

	/**
	 * Whether register() was attempted (set before any hook is touched, never cleared).
	 *
	 * @var bool
	 */
	private bool $attempted = false;

	/**
	 * Whether the only attempt completed and all four bindings were proven present.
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
	 * @param Closure $resolve Gives the CommerceSchemaRoute of the site WordPress is on; anything else it returns or throws is a refusal.
	 *
	 * @phpstan-param Closure(): mixed $resolve
	 */
	public function __construct( private readonly Closure $resolve ) {
	}

	/**
	 * Adds the four bindings once. A second call, a call from inside it and a call after a failed attempt return without touching a hook. A failure is not thrown: it is rolled back as far as it is this attempt's own and
	 * leaves is_registered() false. An entry of the same callback that already exists is not this attempt's own: the attempt then adds nothing at all.
	 */
	public function register(): void {
		if ( $this->attempted ) {
			return;
		}

		$this->attempted = true;

		// What this attempt intends to own is written down BEFORE each native call, so that a call that changed a table and then threw can still be undone.
		$added = array();

		try {
			foreach ( self::BINDINGS as $method => $binding ) {
				if ( false !== has_filter( $binding['hook'], array( $this, $method ) ) ) {
					throw new LogicException( 'The commerce schema bindings are unavailable.' );
				}
			}

			foreach ( self::BINDINGS as $method => $binding ) {
				$added[] = $method;

				add_filter( $binding['hook'], array( $this, $method ), $binding['priority'], $binding['args'] );

				if ( ! $this->holds( $method ) ) {
					throw new LogicException( 'The commerce schema bindings are unavailable.' );
				}
			}

			$this->registered = true;
		} catch ( Throwable ) {
			// Not ready first, then a best-effort cleanup of this attempt's own additions only, each step on its own. No message is kept.
			$this->registered = false;

			foreach ( array_reverse( $added ) as $method ) {
				$this->undo( $method );
			}
		}
	}

	/**
	 * Whether the attempt completed and WordPress still has all four own callbacks, each at its own priority with its own accepted argument count. A binding that was removed or replaced later by anyone makes this false and
	 * is never reinstalled.
	 */
	public function is_registered(): bool {
		if ( ! $this->registered ) {
			return false;
		}

		try {
			foreach ( array_keys( self::BINDINGS ) as $method ) {
				if ( ! $this->holds( $method ) ) {
					return false;
				}
			}

			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Prints the Product script of the current page of the current site's graph through its own routed output, or nothing. The output itself guards the work and the echo with the allow closure given here.
	 */
	public function print_schema(): void {
		$this->routed(
			'print_schema',
			null,
			static function ( ProductSchemaOutput $output, Closure $allow ): mixed {
				$output->print_routed( $allow );

				return null;
			}
		);
	}

	/**
	 * The WooCommerce product markup of the current site's graph (emptied only when its own replacement really printed this product), or exactly the input.
	 *
	 * @param mixed $markup  The markup passed through woocommerce_structured_data_product.
	 * @param mixed $product The product the markup is for.
	 */
	public function core_product( mixed $markup, mixed $product = null ): mixed {
		return $this->routed(
			'core_product',
			$markup,
			static fn ( ProductSchemaOutput $output, Closure $allow ): mixed => $output->core_product_routed( $markup, $product, $allow )
		);
	}

	/**
	 * The WooCommerce review markup of the current site's graph (emptied only when its own replacement really printed the product of the review), or exactly the input.
	 *
	 * @param mixed $markup  The markup passed through woocommerce_structured_data_review.
	 * @param mixed $comment The review comment the markup is for.
	 */
	public function core_review( mixed $markup, mixed $comment = null ): mixed {
		return $this->routed(
			'core_review',
			$markup,
			static fn ( ProductSchemaOutput $output, Closure $allow ): mixed => $output->core_review_routed( $markup, $comment, $allow )
		);
	}

	/**
	 * The Easy Digital Downloads product data of the current site's graph (emptied only when its own replacement really printed the download), or exactly the input.
	 *
	 * @param mixed $data     The data passed through edd_generate_download_structured_data.
	 * @param mixed $download The download the data is for.
	 */
	public function core_download( mixed $data, mixed $download = null ): mixed {
		return $this->routed(
			'core_download',
			$data,
			static fn ( ProductSchemaOutput $output, Closure $allow ): mixed => $output->core_download_routed( $data, $download, $allow )
		);
	}

	/**
	 * Runs one routed call: latch first, then a fresh frame, the route of the current site, its readiness and its output, each proven again, then the work of the output with the allow closure. The result is returned only if
	 * the frame, the route and its readiness still hold; anything else, and anything that throws, gives the original value.
	 *
	 * @param string  $name     The latch name (the callback).
	 * @param mixed   $original What a refusal returns.
	 * @param Closure $work     Calls the routed method of the output with the allow closure it is given.
	 *
	 * @phpstan-param Closure(ProductSchemaOutput, Closure): mixed $work
	 */
	private function routed( string $name, mixed $original, Closure $work ): mixed {
		if ( ! $this->latch( $name ) ) {
			return $original;
		}

		try {
			$context = AuthorityContext::pinned();
			$frame   = $context->enter();

			if ( null === $frame ) {
				return $original;
			}

			$route = $this->route();

			if ( null === $route || ! $this->proven( $context, $frame, $route ) || ! $route->ready() || ! $this->proven( $context, $frame, $route ) ) {
				return $original;
			}

			$output = $route->output();

			if ( ! $this->proven( $context, $frame, $route ) ) {
				return $original;
			}

			$result = $work( $output, $this->allow( $context, $frame, $route ) );

			return $this->proven( $context, $frame, $route ) && true === $route->ready() && $this->proven( $context, $frame, $route ) ? $result : $original;
		} catch ( Throwable ) {
			// No detail is kept. A script that was already echoed before the failure cannot be taken back; only what was not yet done is not done.
			return $original;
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
	 * The route of the current site, or null for anything that is not a CommerceSchemaRoute.
	 */
	private function route(): ?CommerceSchemaRoute {
		$route = ( $this->resolve )();

		return $route instanceof CommerceSchemaRoute ? $route : null;
	}

	/**
	 * Whether WordPress is still in the captured frame and the route still belongs to the current site.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param CommerceSchemaRoute  $route   The resolved route.
	 *
	 * @phpstan-impure
	 */
	private function proven( AuthorityContext $context, array $frame, CommerceSchemaRoute $route ): bool {
		// The context is asked on both sides of the route's own question, which is code of its own.
		return $context->enter() === $frame && $route->in_current_site() && $context->enter() === $frame;
	}

	/**
	 * The closure the output asks at every boundary of its guarded work: true only while the SAME frame is proven and the route is ready (all four shared bindings present, the site its own). Anything else, and anything
	 * that throws, is false.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param CommerceSchemaRoute  $route   The resolved route.
	 *
	 * @phpstan-return Closure(): bool
	 */
	private function allow( AuthorityContext $context, array $frame, CommerceSchemaRoute $route ): Closure {
		return function () use ( $context, $frame, $route ): bool {
			try {
				return $this->proven( $context, $frame, $route ) && true === $route->ready() && $this->proven( $context, $frame, $route );
			} catch ( Throwable ) {
				return false;
			}
		};
	}

	/**
	 * Removes this object's own callback of one binding at its own priority, only while the native slot still holds exactly it (a function that somebody else wrote under the same key is never removed), and nothing else; a
	 * step that throws is swallowed.
	 *
	 * @param string $method The method name of the binding.
	 */
	private function undo( string $method ): void {
		try {
			if ( isset( self::BINDINGS[ $method ] ) && $this->holds( $method ) ) {
				remove_filter( self::BINDINGS[ $method ]['hook'], array( $this, $method ), self::BINDINGS[ $method ]['priority'] );
			}
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Whether the native hook object really holds this object's callback of one binding: the real priority (has_filter), and, under the key core builds for exactly this callback at that priority, an entry whose function is
	 * this object's method with exactly the accepted argument count of the binding. has_filter() only proves that the key exists, not what is stored under it, so a foreign function written under the same key, or an entry
	 * with another accepted argument count, is not "held" (and is therefore neither ready nor removed). No table is written here.
	 *
	 * @param string $method The method name of the binding.
	 */
	private function holds( string $method ): bool {
		global $wp_filter;

		$binding = self::BINDINGS[ $method ] ?? null;

		if ( null === $binding || $binding['priority'] !== has_filter( $binding['hook'], array( $this, $method ) ) || ! function_exists( '_wp_filter_build_unique_id' ) ) {
			return false;
		}

		$hook = $wp_filter[ $binding['hook'] ] ?? null;

		if ( ! $hook instanceof WP_Hook ) {
			return false;
		}

		$key   = _wp_filter_build_unique_id( $binding['hook'], array( $this, $method ), $binding['priority'] );
		$entry = $hook->callbacks[ $binding['priority'] ][ $key ] ?? null;

		return is_array( $entry ) && array( $this, $method ) === ( $entry['function'] ?? null ) && $binding['args'] === ( $entry['accepted_args'] ?? null );
	}
}
