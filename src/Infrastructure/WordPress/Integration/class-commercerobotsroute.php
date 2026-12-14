<?php
/**
 * The shop robots policy of one site graph, handed to the shared wp_robots callback only while WordPress is on that site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use LogicException;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Commerce\PageRobots;
use Throwable;

/**
 * What the shared wp_robots callback (CommerceRobotsHooks) asks a graph for: its own PageRobots, and whether the shared binding really exists for the site WordPress is on. It stores what it is given and does nothing else
 * when it is made.
 *
 * It exposes the very PageRobots of its graph, never a rebuilt one, and never hands it out for a site the graph does not belong to: the origin is the gate the graph owns (bound and on its own site right now). ready() is
 * ONLY the proof of that one binding and of the origin: the gate is asked before and after the readiness closure (which must answer the literal true), and anything false, foreign or thrown is "not ready". It activates no
 * module and no registry, so the product script and the change hooks of the graph are neither registered nor claimed by it; PageRobots checks its own switch and the shared indexing policy itself. Nothing here switches a site,
 * grants a right, registers a hook or resets a cache. What a callback of another plugin does while it runs is not seen, and the checks are not atomic.
 */
final class CommerceRobotsRoute {

	/**
	 * Stores the parts of one graph; nothing is read or called here.
	 *
	 * @param PageRobots $output         The shop robots policy of the graph.
	 * @param Gate       $gate           The gate of the same graph (its origin).
	 * @param Closure    $bindings_ready Answers true only while the shared wp_robots binding exists and the graph is on its own site.
	 *
	 * @phpstan-param Closure(): mixed $bindings_ready
	 */
	public function __construct(
		private readonly PageRobots $output,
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
	 * The shop robots policy of this graph (the same object every time).
	 *
	 * @throws LogicException When this graph is foreign to the current site or closed; the message is fixed.
	 */
	public function output(): PageRobots {
		if ( ! $this->in_current_site() ) {
			throw new LogicException( 'The routed commerce robots are unavailable.' );
		}

		return $this->output;
	}

	/**
	 * Whether the shared wp_robots binding exists and this graph is on its own site. The site is proven before and after the closure, which is code outside of this class; that is a boundary, not atomicity. It says nothing
	 * about any other commerce callback and activates nothing; a failure of any kind answers false without a message.
	 *
	 * @phpstan-impure
	 */
	public function ready(): bool {
		try {
			return $this->in_current_site() && true === ( $this->bindings_ready )() && $this->in_current_site();
		} catch ( Throwable ) {
			return false;
		}
	}
}
