<?php
/**
 * The one-shot holder of the WordPress registration of a composed site graph.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;

/**
 * Holds the registration of one graph (the hooks, the shortcode, the routes, the admin screens) as a closure that is made while the graph is composed and does nothing until run() is called. The
 * closure runs at most once: the attempt is latched BEFORE the callback is called, so a second call, a call from inside the callback and a call after the callback threw all return without calling it
 * again. A callback that throws leaves the exception to the caller and the latch set, because the global registrations it already made cannot be told apart from the ones it did not make and so are never
 * replayed; nothing here rolls back, resets or reports a success, and the holder keeps no state outside the object.
 */
final class BootRegistration {

	/**
	 * Whether the registration was attempted (set before the callback is called, never cleared).
	 *
	 * @var bool
	 */
	private bool $attempted = false;

	/**
	 * Keeps the registration; nothing is called here.
	 *
	 * @param Closure $register The registration of the graph: it takes no argument and is called at most once.
	 *
	 * @phpstan-param Closure(): void $register
	 */
	public function __construct( private readonly Closure $register ) {
	}

	/**
	 * Runs the registration if it was never attempted; otherwise returns without calling it. An exception of the callback propagates and the attempt stays latched.
	 */
	public function run(): void {
		if ( $this->attempted ) {
			return;
		}

		$this->attempted = true;

		( $this->register )();
	}
}
