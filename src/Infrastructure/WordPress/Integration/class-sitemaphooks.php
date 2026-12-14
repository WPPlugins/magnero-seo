<?php
/**
 * The one shared set of sitemap callbacks (XML request, core sitemap switch, robots.txt line, plan invalidation and the HTML shortcode) that serves whatever site WordPress is on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use LogicException;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\HtmlOutput;
use MagneroSEO\Infrastructure\WordPress\Sitemap\HttpOutput;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ModificationStore;
use Throwable;
use WP_Hook;

/**
 * Hooks the standard sitemap family ONCE and routes every call to the graph of the site WordPress is on at that moment, instead of to the graph that happened to boot first. The constructor stores the resolver (a
 * closure that gives the current SitemapRoute; Bootstrap passes one that asks Bootstrap::current()) and nothing else: no graph, route or resolution is built before a callback runs.
 *
 * register() adds, once per instance, exactly twelve bindings, in this order: template_redirect serve (priority 0, no accepted argument), wp_sitemaps_enabled core_enabled (PHP_INT_MAX, one argument), robots_txt robots_txt
 * (100, two arguments), then meta_changed (10, three arguments) on added_post_meta, updated_post_meta, deleted_post_meta, added_term_meta, updated_term_meta and deleted_term_meta, then user_meta_changed (10, three
 * arguments) on added_user_meta, updated_user_meta and deleted_user_meta. All twelve are reserved even while the sitemap module of the graph that registers first is switched off. That reservation is intentional and
 * inert: with the module off every callback gives the incoming value (the filters), prints and answers nothing (serve) and invalidates nothing, and the reservation is what lets a later graph of another site, whose sitemap
 * module is on, be served by the same callbacks. It intercepts no hook by pattern, takes no module registration over and resets no query or global. The attempt is made at most once: each own binding is written down BEFORE
 * its native call, the mark of "not ready" comes first, and each binding is proven in the hook object itself, not only by has_filter(): the entry under the key and priority WordPress computes for this object's callback must
 * hold exactly this object's callback and the accepted arguments of the binding. The cleanup of a failed attempt removes only those own entries that the proof still shows as own, each step on its own, so a step that fails
 * or throws is swallowed; this is best effort, not a full rollback, and nothing is replayed or repaired later. A binding of this very object that already exists is refused and never removed; callbacks of others are never touched.
 * is_registered() asks WordPress itself for those twelve bindings and nothing else.
 *
 * The HTML shortcode HtmlOutput::TAG is an independent, optional reservation made only after the twelve bindings were proven. When nobody else has the tag, this object's render() is added and proven; a handler of the same tag
 * that somebody else registered first (or later) is foreign: it is never overwritten, replaced or removed, and it does NOT make is_registered() false, so the XML, core, robots and invalidation callbacks keep serving the
 * graph of the site WordPress is on. A foreign shortcode handler simply means this family's HTML sitemap is not served by this object. The reservation is inert while the sitemap module is off (render() then gives an empty
 * string) and is made earlier than any module's readiness on purpose, so that a page never shows the literal shortcode to a visitor. render() additionally needs a private exact proof that the shortcode table still holds this
 * very object's render() and that this object put it there; a lost or foreign handler gives an empty string and is never removed.
 *
 * Every callback has its own latch, set BEFORE the environment or the resolver is asked: a call of the same callback from inside it gets neutral input (a filter hands back what it was given, serve and the invalidation do
 * nothing, render gives an empty string) and asks nothing; different callbacks may nest. Each call captures a fresh AuthorityContext and proves, before and after the origin of the resolved route, its readiness and the work
 * of the output, that WordPress is still in the captured frame (asked on both sides of the route's own site question) and the route still belongs to it. serve() asks the cheap request preflight of HttpOutput under that same
 * frame before any graph is resolved, so an ordinary page view that is not shaped like a sitemap request reads no graph, no setting and no factory. The invalidation callbacks compare the meta key first and resolve nothing for a
 * key that cannot matter; the plan keeper of the graph enforces its own origin and its own capabilities key. serve(), render() and the two filters (through core_enabled_routed() and robots_txt_routed()) hand the output an allow closure that proves that SAME frame and the route and its readiness
 * again at every boundary the output crosses, and render() and the filters prove the result once more before it is returned. A second site's graph is never read after an observed drift. On any drift, refusal or exception a callback
 * returns exactly what it was given (filters), an empty string (render) or nothing (serve, invalidation). The public methods may be called directly without register(); they still need the real readiness of the resolved route.
 *
 * Not claimed: rollback or suppression of what a filter or action of another plugin does while these run, a status line, header or body part that was already sent, an away-and-back site switch nobody can observe, the
 * identity of the request or query, the special sitemaps (news, video, podcast) and every other event family, and atomicity of any callback.
 */
final class SitemapHooks {

	/**
	 * The post meta key that only a change of the featured image moves (the image list of an entry), the same key the plan keeper watches.
	 */
	private const THUMBNAIL = '_thumbnail_id';

	/**
	 * The suffix of the capabilities key of a user, the cheap comparison before the plan keeper decides whether the key is its own site's.
	 */
	private const CAPABILITIES = 'capabilities';

	/**
	 * The bindings, in registration order: hook, own method, priority, accepted arguments.
	 *
	 * @var list<array{0: string, 1: string, 2: int, 3: int}>
	 */
	private const BINDINGS = array(
		array( 'template_redirect', 'serve', 0, 0 ),
		array( 'wp_sitemaps_enabled', 'core_enabled', PHP_INT_MAX, 1 ),
		array( 'robots_txt', 'robots_txt', 100, 2 ),
		array( 'added_post_meta', 'meta_changed', 10, 3 ),
		array( 'updated_post_meta', 'meta_changed', 10, 3 ),
		array( 'deleted_post_meta', 'meta_changed', 10, 3 ),
		array( 'added_term_meta', 'meta_changed', 10, 3 ),
		array( 'updated_term_meta', 'meta_changed', 10, 3 ),
		array( 'deleted_term_meta', 'meta_changed', 10, 3 ),
		array( 'added_user_meta', 'user_meta_changed', 10, 3 ),
		array( 'updated_user_meta', 'user_meta_changed', 10, 3 ),
		array( 'deleted_user_meta', 'user_meta_changed', 10, 3 ),
	);

	/**
	 * Whether register() was attempted (set before any hook is touched, never cleared).
	 *
	 * @var bool
	 */
	private bool $attempted = false;

	/**
	 * Whether the only attempt completed and all twelve bindings were proven present.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Whether this object put its render() into the shortcode table (written down BEFORE the native call, cleared when the proof failed).
	 *
	 * @var bool
	 */
	private bool $html_owned = false;

	/**
	 * The callbacks that are running right now, by name.
	 *
	 * @var array<string, bool>
	 */
	private array $busy = array();

	/**
	 * Stores the resolver; nothing is called here.
	 *
	 * @param Closure $resolve Gives the SitemapRoute of the site WordPress is on; anything else it returns or throws is a refusal.
	 *
	 * @phpstan-param Closure(): mixed $resolve
	 */
	public function __construct( private readonly Closure $resolve ) {
	}

	/**
	 * Adds the twelve bindings once and then, independently, reserves the HTML shortcode when nobody has it. A second call, a call from inside it and a call after a failed attempt return without touching a hook. A failure is
	 * not thrown: it is rolled back as far as it is this attempt's own and leaves is_registered() false (and no shortcode is attempted).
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
					throw new LogicException( 'The sitemap bindings are unavailable.' );
				}

				$added[] = $binding;

				add_filter( $binding[0], array( $this, $binding[1] ), $binding[2], $binding[3] );

				if ( ! $this->holds_binding( $binding ) ) {
					throw new LogicException( 'The sitemap bindings are unavailable.' );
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

			return;
		}

		$this->reserve_html();
	}

	/**
	 * Whether the attempt completed and WordPress still has every one of the twelve own bindings at its exact priority, with this object's own callback and accepted arguments in the slot (a same-key entry of someone else
	 * is not ready). A binding that was removed or replaced later by anyone makes this false and is never reinstalled. The HTML shortcode is not part of this answer.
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
	 * Answers a valid sitemap address of the current site's graph through its own routed output and lets that output end the request, or does nothing at all. The cheap request preflight of HttpOutput runs first, under the same
	 * captured frame, before any graph is resolved.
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

			// The preflight reads only the ambient request; the frame is proven on both sides of it. A page view that is not shaped like a sitemap request ends here, before any graph exists.
			if ( $context->enter() !== $frame || ! HttpOutput::routable_request() || $context->enter() !== $frame ) {
				return;
			}

			$route = $this->routed( $context, $frame );

			if ( null === $route ) {
				return;
			}

			$http = $route->http();

			if ( ! $this->proven( $context, $frame, $route ) ) {
				return;
			}

			$http->serve_routed( $this->allow( $context, $frame, $route ) );
		} catch ( Throwable ) {
			// No detail is kept. A status line, header or body part that was already sent cannot be taken back; only what was not yet done is not done.
			return;
		} finally {
			unset( $this->busy['serve'] );
		}
	}

	/**
	 * The wp_sitemaps_enabled filter of the current site's graph, or exactly the incoming value.
	 *
	 * @param mixed $enabled The value computed so far.
	 */
	public function core_enabled( mixed $enabled ): mixed {
		return $this->filtered( 'core_enabled', $enabled, static fn ( HttpOutput $http, Closure $allow ): mixed => $http->core_enabled_routed( $enabled, $allow ) );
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

			return $this->through( $text, static fn ( HttpOutput $http, Closure $allow ): mixed => $http->robots_txt_routed( $text, $site_public, $allow ) );
		} finally {
			unset( $this->busy['robots_txt'] );
		}
	}

	/**
	 * The markup of the HTML sitemap of the current site's graph, or an empty string. Needs the private proof that the shortcode table still holds this object's own render().
	 *
	 * @param mixed $atts    The attributes of the shortcode.
	 * @param mixed $content The enclosed content (the shortcode is not an enclosing one).
	 * @param mixed $tag     The tag the shortcode was found under.
	 */
	public function render( mixed $atts = array(), mixed $content = null, mixed $tag = '' ): string {
		unset( $content, $tag );

		if ( ! $this->latch( 'render' ) ) {
			return '';
		}

		try {
			if ( ! $this->holds_html() ) {
				return '';
			}

			$context = AuthorityContext::pinned();
			$frame   = $context->enter();

			if ( null === $frame ) {
				return '';
			}

			$route = $this->routed( $context, $frame );

			if ( null === $route ) {
				return '';
			}

			$html = $route->html();

			if ( ! $this->proven( $context, $frame, $route ) ) {
				return '';
			}

			$markup = $html->render_routed( $atts, $this->allow( $context, $frame, $route ) );

			return $this->still( $context, $frame, $route ) ? $markup : '';
		} catch ( Throwable ) {
			return '';
		} finally {
			unset( $this->busy['render'] );
		}
	}

	/**
	 * The meta action of a post or a term: asks the plan keeper of the current site's graph to forget only when the key is one the keeper watches (the product's own document, a featured image or the modification record
	 * of a post). The key is compared first, so another key resolves nothing.
	 *
	 * @param mixed $meta_id   The ID of the meta row or rows (not looked at).
	 * @param mixed $object_id The ID of the post or term (not looked at).
	 * @param mixed $meta_key  The meta key.
	 */
	public function meta_changed( mixed $meta_id = 0, mixed $object_id = 0, mixed $meta_key = '' ): void {
		if ( ! $this->latch( 'meta_changed' ) ) {
			return;
		}

		try {
			if ( MetaRepository::KEY !== $meta_key && self::THUMBNAIL !== $meta_key && ModificationStore::KEY !== $meta_key ) {
				return;
			}

			$this->invalidate( $meta_id, $object_id, $meta_key, false );
		} finally {
			unset( $this->busy['meta_changed'] );
		}
	}

	/**
	 * The meta action of a user: asks the plan keeper of the current site's graph to forget only when the key ends in "capabilities". The keeper of a pinned graph then accepts only its own site's exact capabilities key;
	 * a key of another site's prefix is refused there, not here.
	 *
	 * @param mixed $meta_id   The ID of the meta row or rows (not looked at).
	 * @param mixed $object_id The ID of the user (not looked at).
	 * @param mixed $meta_key  The meta key.
	 */
	public function user_meta_changed( mixed $meta_id = 0, mixed $object_id = 0, mixed $meta_key = '' ): void {
		if ( ! $this->latch( 'user_meta_changed' ) ) {
			return;
		}

		try {
			if ( ! is_string( $meta_key ) || ! str_ends_with( $meta_key, self::CAPABILITIES ) ) {
				return;
			}

			$this->invalidate( $meta_id, $object_id, $meta_key, true );
		} finally {
			unset( $this->busy['user_meta_changed'] );
		}
	}

	/**
	 * Hands one meta action to the plan keeper of the current site's graph under a fresh frame, only while the route is proven and ready; anything else, and anything that throws, does nothing and writes nothing.
	 *
	 * @param mixed $meta_id   The ID of the meta row or rows.
	 * @param mixed $object_id The ID of the object.
	 * @param mixed $meta_key  The meta key, already compared.
	 * @param bool  $user      Whether it is a user meta action.
	 */
	private function invalidate( mixed $meta_id, mixed $object_id, mixed $meta_key, bool $user ): void {
		try {
			$context = AuthorityContext::pinned();
			$frame   = $context->enter();

			if ( null === $frame ) {
				return;
			}

			$route = $this->routed( $context, $frame );

			if ( null === $route ) {
				return;
			}

			$plans = $route->plans();

			if ( ! $this->proven( $context, $frame, $route ) ) {
				return;
			}

			if ( $user ) {
				$plans->user_meta_changed( $meta_id, $object_id, $meta_key );
			} else {
				$plans->meta_changed( $meta_id, $object_id, $meta_key );
			}
		} catch ( Throwable ) {
			// No detail is kept; what the keeper already wrote before a failure cannot be taken back.
			return;
		}
	}

	/**
	 * Runs one filter callback of the XML output under its latch and its proofs; anything that is not proven or fails gives back the exact incoming value.
	 *
	 * @param string  $name  The latch name.
	 * @param mixed   $input The value the filter received.
	 * @param Closure $call  Takes the HttpOutput and the allow closure of the operation and returns the filtered value.
	 *
	 * @phpstan-param Closure(HttpOutput, Closure): mixed $call
	 */
	private function filtered( string $name, mixed $input, Closure $call ): mixed {
		if ( ! $this->latch( $name ) ) {
			return $input;
		}

		try {
			return $this->through( $input, $call );
		} finally {
			unset( $this->busy[ $name ] );
		}
	}

	/**
	 * The proofs and the work of one filter, under a latch the caller already holds.
	 *
	 * @param mixed   $input The value the filter received.
	 * @param Closure $call  Takes the HttpOutput and the allow closure of the operation and returns the filtered value.
	 *
	 * @phpstan-param Closure(HttpOutput, Closure): mixed $call
	 */
	private function through( mixed $input, Closure $call ): mixed {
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

			$http = $route->http();

			if ( ! $this->proven( $context, $frame, $route ) ) {
				return $input;
			}

			// The routed filter of the output proves every explicit read it makes with the SAME frame, route and readiness; what it gives back is proven once more below.
			$value = $call( $http, $this->allow( $context, $frame, $route ) );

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
	 * The route of the current site, or null for anything that is not a SitemapRoute.
	 */
	private function route(): ?SitemapRoute {
		$route = ( $this->resolve )();

		return $route instanceof SitemapRoute ? $route : null;
	}

	/**
	 * The resolved route of the current site while the frame is proven and the route is ready, otherwise null. The frame is proven immediately BEFORE the resolver is called (the resolver is code of its own, it may compose a
	 * graph, and an earlier observed drift must never reach it), then the route is proven, ready and proven again.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 */
	private function routed( AuthorityContext $context, array $frame ): ?SitemapRoute {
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
	 * @param SitemapRoute         $route   The resolved route.
	 *
	 * @phpstan-impure
	 */
	private function proven( AuthorityContext $context, array $frame, SitemapRoute $route ): bool {
		// The context is asked on both sides of the route's own question, which is code of its own.
		return $context->enter() === $frame && $route->in_current_site() && $context->enter() === $frame;
	}

	/**
	 * The frame and the route proven, the route really ready (its module registered, the shared bindings present, the site its own) and the frame and the route proven again.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param SitemapRoute         $route   The resolved route.
	 */
	private function still( AuthorityContext $context, array $frame, SitemapRoute $route ): bool {
		return $this->proven( $context, $frame, $route ) && true === $route->ready() && $this->proven( $context, $frame, $route );
	}

	/**
	 * The closure the routed XML and HTML operations ask at every boundary: true only while the SAME frame is proven and the route is ready. Anything else, and anything that throws, is false.
	 *
	 * @param AuthorityContext     $context The context captured at the entry of the callback.
	 * @param array<string, mixed> $frame   The frame it answered then.
	 * @param SitemapRoute         $route   The resolved route.
	 *
	 * @phpstan-return Closure(): bool
	 */
	private function allow( AuthorityContext $context, array $frame, SitemapRoute $route ): Closure {
		return function () use ( $context, $frame, $route ): bool {
			try {
				return $this->still( $context, $frame, $route );
			} catch ( Throwable ) {
				return false;
			}
		};
	}

	/**
	 * Whether WordPress holds this object's own callback of the binding in the hook object of its hook: has_filter() answers the exact priority, and the entry under the key WordPress computes for that callback at that priority
	 * holds this very callback (same object, same method) with exactly the accepted arguments of the binding. has_filter() alone reads the key only, so a foreign function or other accepted arguments under the same key would
	 * pass it. Anything that cannot be proven is "no"; nothing is written.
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

	/**
	 * Reserves the HTML shortcode when nobody holds the tag, on its own: whatever happens here, the twelve bindings and is_registered() stay as they were proven. A foreign handler is left exactly as it is. The own addition is
	 * written down BEFORE the native call, a proof that fails is undone only while the table still holds this object's callback, and nothing is retried.
	 */
	private function reserve_html(): void {
		try {
			if ( shortcode_exists( HtmlOutput::TAG ) ) {
				return;
			}

			$this->html_owned = true;

			add_shortcode( HtmlOutput::TAG, array( $this, 'render' ) );

			if ( ! $this->holds_html() ) {
				$this->html_owned = false;
			}
		} catch ( Throwable ) {
			try {
				if ( $this->holds_html() ) {
					remove_shortcode( HtmlOutput::TAG );
				}
			} catch ( Throwable ) {
				$this->html_owned = false;

				return;
			}

			$this->html_owned = false;
		}
	}

	/**
	 * Whether this object put its render() into the shortcode table and the table still holds exactly that callback. A handler of anybody else, a lost one and one that was never added are "no" and are never removed.
	 */
	private function holds_html(): bool {
		global $shortcode_tags;

		return $this->html_owned && is_array( $shortcode_tags ) && array( $this, 'render' ) === ( $shortcode_tags[ HtmlOutput::TAG ] ?? null );
	}
}
