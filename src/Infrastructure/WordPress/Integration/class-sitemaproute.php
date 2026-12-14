<?php
/**
 * The sitemap output of one site graph, handed to the shared sitemap callbacks only while WordPress is on that site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use LogicException;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Sitemap\HtmlOutput;
use MagneroSEO\Infrastructure\WordPress\Sitemap\HttpOutput;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ObjectCachePlans;
use MagneroSEO\Modules\Registry;
use Throwable;

/**
 * What the shared sitemap callbacks (SitemapHooks) ask a graph for: its own XML output, its own HTML output, its own keeper of the kept lists, and whether the "sitemap" module of it is really active. It stores what it
 * is given and does nothing else when it is made.
 *
 * It exposes the very HttpOutput, HtmlOutput and ObjectCachePlans of its graph, never rebuilt ones, and never hands them out for a site the graph does not belong to: the origin is the gate the graph owns (bound and on
 * its own site right now). The plan keeper it hands out is the graph's own object; whether that keeper is pinned to an origin is decided where it is composed, not here. ready() activates ONE module through the
 * registry's selected activation (the "sitemap" module only, never the whole registry: the other modules of that graph stay as they are) and answers from the registry's own status, so a module that is switched off,
 * blocked or failed is not ready. The gate and the readiness closure (the shared hook bindings really exist) are asked before AND after the activation, and anything false, foreign or thrown is "not ready". Nothing
 * here switches a site, grants a right, registers a hook or a shortcode or resets a cache, and no actor is granted anything. What a callback of another plugin does while it runs is not seen, and the checks are not
 * atomic.
 */
final class SitemapRoute {

	/**
	 * The one module id ready() answers for.
	 */
	private const ID = 'sitemap';

	/**
	 * Stores the parts of one graph; nothing is read or called here.
	 *
	 * @param HttpOutput       $http           The XML sitemap output of the graph.
	 * @param HtmlOutput       $html           The HTML sitemap output of the same graph.
	 * @param ObjectCachePlans $plans          The keeper of the kept lists of the same graph.
	 * @param Registry         $modules        The module registry of the same graph.
	 * @param Gate             $gate           The gate of the same graph (its origin).
	 * @param Closure          $bindings_ready Answers true only while the shared hook bindings exist and the graph is on its own site.
	 *
	 * @phpstan-param Closure(): mixed $bindings_ready
	 */
	public function __construct(
		private readonly HttpOutput $http,
		private readonly HtmlOutput $html,
		private readonly ObjectCachePlans $plans,
		private readonly Registry $modules,
		private readonly Gate $gate,
		private readonly Closure $bindings_ready,
	) {
	}

	/**
	 * Whether the gate of this graph is bound and WordPress is on the site it was made for right now. It only observes the environment; anything that throws is "no".
	 *
	 * @phpstan-impure
	 */
	public function in_current_site(): bool {
		try {
			return $this->gate->is_bound() && $this->gate->in_site();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The XML sitemap output of this graph (the same object every time).
	 *
	 * @throws LogicException When this graph is foreign to the current site or closed; the message is fixed.
	 */
	public function http(): HttpOutput {
		if ( ! $this->in_current_site() ) {
			throw new LogicException( 'The routed sitemap is unavailable.' );
		}

		return $this->http;
	}

	/**
	 * The HTML sitemap output of this graph (the same object every time).
	 *
	 * @throws LogicException When this graph is foreign to the current site or closed; the message is fixed.
	 */
	public function html(): HtmlOutput {
		if ( ! $this->in_current_site() ) {
			throw new LogicException( 'The routed sitemap is unavailable.' );
		}

		return $this->html;
	}

	/**
	 * The keeper of the kept lists of this graph (the same object every time).
	 *
	 * @throws LogicException When this graph is foreign to the current site or closed; the message is fixed.
	 */
	public function plans(): ObjectCachePlans {
		if ( ! $this->in_current_site() ) {
			throw new LogicException( 'The routed sitemap is unavailable.' );
		}

		return $this->plans;
	}

	/**
	 * Whether the module "sitemap" of this graph is registered now, after an activation that touches only that one module if it can run. The site and the shared bindings are proven before and after the activation, and a
	 * failure of any kind answers false without a message. It never boots the whole registry and never registers a hook or a shortcode itself.
	 *
	 * @phpstan-impure
	 */
	public function ready(): bool {
		try {
			if ( ! $this->usable() ) {
				return false;
			}

			$this->modules->activate_ready( array( self::ID ) );

			if ( ! $this->usable() ) {
				return false;
			}

			$status = $this->modules->status();

			return true === ( $status[ self::ID ]['active'] ?? false ) && $this->usable();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The graph is on its own site and the shared bindings say, with the literal true, that they exist. The site is asked again after the closure, which is code outside of this class; that is a boundary, not atomicity.
	 *
	 * @phpstan-impure
	 */
	private function usable(): bool {
		return $this->in_current_site() && true === ( $this->bindings_ready )() && $this->in_current_site();
	}
}
