<?php
/**
 * The special sitemap output and discovery of one site graph, handed to the shared special sitemap callbacks only while WordPress is on that site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use LogicException;
use MagneroSEO\Domain\SpecialSitemaps\Names;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Output;
use MagneroSEO\Modules\Registry;
use Throwable;

/**
 * What the shared special sitemap callbacks (SpecialSitemapsHooks) ask a graph for: its own output of the news sitemap, the video sitemap and the podcast feed, its own bridge to the generic sitemap index and the
 * robots.txt, and whether the "special-sitemaps" module of it is really active. It stores what it is given and does nothing else when it is made: the composition is only kept, no service is built and nothing is asked.
 *
 * It exposes the very Output and SpecialDiscovery of its graph, never rebuilt ones, and never hands them out for a site the graph does not belong to: the origin is the gate the graph owns (bound and on its own
 * site right now). The Output of the graph sits behind a Lazy handle that builds the services on first use; the getter proves the site before AND after that construction, so a site that moved while the services were
 * built is not served. ready() activates ONE module through the registry's selected activation (the "special-sitemaps" module only, never the whole registry: the other modules of that graph stay as they are) and
 * answers from the registry's own status, so a module that is switched off, blocked or failed is not ready. The gate and the readiness closure (the shared hook bindings really exist) are asked before AND after the
 * activation, and anything false, foreign or thrown is "not ready". Nothing here switches a site, grants a right, registers a hook or resets a cache, and no actor is granted anything.
 *
 * Every method has its own latch, set BEFORE the environment, the registry or the Lazy handle is touched and released when the method returns or throws: a call of the same method from inside it asks nothing and
 * answers "no" (false) or throws the fixed LogicException; different methods may nest (the getters ask in_current_site()). The exception is always the same fixed text, with no previous exception and no detail of
 * what failed. What a callback of another plugin does while these run is not seen, and the checks are not atomic.
 */
final class SpecialSitemapsRoute {

	/**
	 * The fixed text of every refusal of a getter.
	 */
	private const UNAVAILABLE = 'The routed special sitemaps are unavailable.';

	/**
	 * The methods that are running right now, by name.
	 *
	 * @var array<string, bool>
	 */
	private array $busy = array();

	/**
	 * Stores the parts of one graph; nothing is read or called here.
	 *
	 * @param SpecialSitemapsComposition $composition    The composition of the same graph (its output and its discovery).
	 * @param Registry                   $modules        The module registry of the same graph.
	 * @param Gate                       $gate           The gate of the same graph (its origin).
	 * @param Closure                    $bindings_ready Answers true only while the shared hook bindings exist and the graph is on its own site.
	 *
	 * @phpstan-param Closure(): mixed $bindings_ready
	 */
	public function __construct(
		private readonly SpecialSitemapsComposition $composition,
		private readonly Registry $modules,
		private readonly Gate $gate,
		private readonly Closure $bindings_ready,
	) {
	}

	/**
	 * Whether the gate of this graph is bound and WordPress is on the site it was made for right now. It only observes the environment; anything that throws, and a call from inside itself, is "no".
	 *
	 * @phpstan-impure
	 */
	public function in_current_site(): bool {
		if ( ! $this->latch( 'origin' ) ) {
			return false;
		}

		try {
			return $this->gate->is_bound() && $this->gate->in_site();
		} catch ( Throwable ) {
			return false;
		} finally {
			unset( $this->busy['origin'] );
		}
	}

	/**
	 * The output of the news sitemap, the video sitemap and the podcast feed of this graph (the same object every time). The site is proven before and after the Lazy handle builds the services.
	 *
	 * @throws LogicException When this graph is foreign to the current site, closed, reentered or cannot build its output; the message is fixed.
	 */
	public function output(): Output {
		if ( ! $this->latch( 'output' ) ) {
			throw self::refusal();
		}

		try {
			if ( ! $this->in_current_site() ) {
				throw self::refusal();
			}

			$output = $this->composition->output();

			if ( ! $this->in_current_site() ) {
				throw self::refusal();
			}

			return $output;
		} catch ( Throwable ) {
			throw self::refusal();
		} finally {
			unset( $this->busy['output'] );
		}
	}

	/**
	 * The bridge to the generic sitemap index and the robots.txt of this graph (the same object every time). The site is proven before and after it is read.
	 *
	 * @throws LogicException When this graph is foreign to the current site, closed or reentered; the message is fixed.
	 */
	public function discovery(): SpecialDiscovery {
		if ( ! $this->latch( 'discovery' ) ) {
			throw self::refusal();
		}

		try {
			if ( ! $this->in_current_site() ) {
				throw self::refusal();
			}

			$discovery = $this->composition->discovery;

			if ( ! $this->in_current_site() ) {
				throw self::refusal();
			}

			return $discovery;
		} catch ( Throwable ) {
			throw self::refusal();
		} finally {
			unset( $this->busy['discovery'] );
		}
	}

	/**
	 * Whether the module "special-sitemaps" of this graph is registered now, after an activation that touches only that one module if it can run. The site and the shared bindings are proven before and after the
	 * activation, and a failure of any kind, and a call from inside itself, answers false without a message. It never boots the whole registry and never registers a hook itself.
	 *
	 * @phpstan-impure
	 */
	public function ready(): bool {
		if ( ! $this->latch( 'ready' ) ) {
			return false;
		}

		try {
			if ( ! $this->usable() ) {
				return false;
			}

			$this->modules->activate_ready( array( Names::MODULE ) );

			if ( ! $this->usable() ) {
				return false;
			}

			$status = $this->modules->status();

			return true === ( $status[ Names::MODULE ]['active'] ?? false ) && $this->usable();
		} catch ( Throwable ) {
			return false;
		} finally {
			unset( $this->busy['ready'] );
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

	/**
	 * Takes the latch of a method: false when that same method is already running.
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
	 * The one refusal of a getter: a LogicException with the fixed text and no previous exception.
	 */
	private static function refusal(): LogicException {
		return new LogicException( self::UNAVAILABLE );
	}
}
