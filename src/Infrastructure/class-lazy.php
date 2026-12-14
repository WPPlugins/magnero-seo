<?php
/**
 * A value that is built on its first use.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure;

use Closure;

/**
 * Holds how to build one object and builds it the first time somebody asks, once: the bootstrap hands a handle like this to everyone that needs a service
 * that must not exist before it is used (a management service for the admin screen and, later, for a transport that checked its caller first), so that the
 * service exists once and nothing is built, read or hooked on a request that never asks. Asking is not permission: a service behind a handle still asks its own gate.
 * A build that throws leaves nothing kept, so the next call builds again.
 *
 * @template T of object
 */
final class Lazy {

	/**
	 * The built object, null until the first call of get().
	 *
	 * @var T|null
	 */
	private ?object $value = null;

	/**
	 * Keeps the recipe; nothing is built here.
	 *
	 * @param Closure $build Builds the object: it is called with nothing, and at most once while it succeeds.
	 * @phpstan-param Closure(): T $build
	 */
	public function __construct( private readonly Closure $build ) {
	}

	/**
	 * The object, built now when this is the first call.
	 *
	 * @return object
	 * @phpstan-return T
	 */
	public function get(): object {
		$this->value ??= ( $this->build )();

		return $this->value;
	}

	/**
	 * Whether the object was built already, which is what a test asks to prove that nothing was built too early.
	 */
	public function is_built(): bool {
		return null !== $this->value;
	}
}
