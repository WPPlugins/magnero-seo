<?php
/**
 * The head output of one site graph, handed to the shared head callbacks only while WordPress is on that site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use LogicException;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;
use MagneroSEO\Modules\Registry;
use Throwable;

/**
 * What the shared head callbacks (HeadHooks) ask a graph for: its own head output, and whether the metadata or the social half of it is really active. It stores what it is given and does nothing else when it is made.
 *
 * It exposes the very HeadOutput of its graph, never a rebuilt one, and never hands it out for a site the graph does not belong to: the origin is the gate the graph owns (bound and on its own site right now). ready() activates
 * ONE of the two routed modules through the registry's selected activation (never the whole registry: the other modules of that graph stay as they are) and answers from the registry's own status, so a module that is
 * switched off, blocked or failed is not ready. The readiness closure (the shared hook bindings really exist) and the gate are asked before AND after the activation, and anything false, foreign or thrown is "not ready".
 * Nothing here switches a site, grants a right, registers a hook or resets a cache; what a callback of another plugin does while it runs is not seen, and the checks are not atomic.
 */
final class HeadRoute {

	/**
	 * The only ids ready() answers for: the two modules that are routed.
	 *
	 * @var list<string>
	 */
	private const IDS = array( 'metadata', 'social' );

	/**
	 * Stores the parts of one graph; nothing is read or called here.
	 *
	 * @param HeadOutput $head           The head output of the graph.
	 * @param Registry   $modules        The module registry of the same graph.
	 * @param Gate       $gate           The gate of the same graph (its origin).
	 * @param Closure    $bindings_ready Answers true only while the shared hook bindings exist and the graph is on its own site.
	 *
	 * @phpstan-param Closure(): mixed $bindings_ready
	 */
	public function __construct(
		private readonly HeadOutput $head,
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
	 * The head output of this graph (the same object every time).
	 *
	 * @throws LogicException When this graph is foreign to the current site or closed; the message is fixed.
	 */
	public function head(): HeadOutput {
		if ( ! $this->in_current_site() ) {
			throw new LogicException( 'The routed head is unavailable.' );
		}

		return $this->head;
	}

	/**
	 * Whether the routed module "metadata" or "social" of this graph is registered now, after an activation that touches only that one module if it can run. No other id is ever ready. The site and the shared
	 * bindings are proven before and after the activation, and a failure of any kind answers false without a message. It never boots the whole registry and never registers a hook itself.
	 *
	 * @param string $id Module id, "metadata" or "social".
	 *
	 * @phpstan-impure
	 */
	public function ready( string $id ): bool {
		if ( ! in_array( $id, self::IDS, true ) ) {
			return false;
		}

		try {
			if ( ! $this->usable() ) {
				return false;
			}

			$this->modules->activate_ready( array( $id ) );

			if ( ! $this->usable() ) {
				return false;
			}

			$status = $this->modules->status();

			return true === ( $status[ $id ]['active'] ?? false ) && $this->usable();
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
