<?php
/**
 * A keeper of sitemap windows whose every call is proved by the guard of the routed operation that uses it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use MagneroSEO\Domain\Sitemap\PlanStore;
use MagneroSEO\Domain\Sitemap\Window;
use RuntimeException;

/**
 * Stands in for a PlanStore inside one routed operation. windows(), remember() and forget() each make the real call between the two proofs of OperationGuard::run() and hand on exactly what the keeper gave or
 * threw. Where the keeper itself is allowed to answer with a miss, a failed proof here is NOT a miss: it is the fixed refusal, so the plan stops at once instead of walking a source after a context that was lost
 * answered "nothing kept", and no list is kept or forgotten for a site the operation is no longer in. Nothing is made up: no list, no window and no plan.
 *
 * Each method has its own latch, set before the guard is asked and before the keeper is called: a keeper (or a guard closure) that reaches back into the same method of this wrapper is refused with the fixed text and
 * the keeper is not called a second time. The latch is released when the call returns or throws.
 *
 * What it does not prove: what the keeper does inside the call (the object cache, the generation, the clock) is not atomic and is not undone; a write that was made before the proof after it failed stays made.
 */
final class GuardedPlanStore implements PlanStore {

	/**
	 * The fixed text of the refusal of a reentrant call.
	 */
	private const REENTERED = 'The sitemap window keeper is already being asked.';

	/**
	 * Whether windows() is running.
	 *
	 * @var bool
	 */
	private bool $reading = false;

	/**
	 * Whether remember() is running.
	 *
	 * @var bool
	 */
	private bool $keeping = false;

	/**
	 * Whether forget() is running.
	 *
	 * @var bool
	 */
	private bool $forgetting = false;

	/**
	 * Creates the wrapper. The keeper is not asked here.
	 *
	 * @param PlanStore      $store The keeper of the operation.
	 * @param OperationGuard $guard The proof of the operation.
	 */
	public function __construct(
		private readonly PlanStore $store,
		private readonly OperationGuard $guard,
	) {
	}

	/**
	 * The windows kept for a source in a scope, between the two proofs.
	 *
	 * @param string $source_key The key of the source.
	 * @param string $scope      The description of the request facts that decide the windows.
	 * @return Window[]|null What the keeper gave: the windows, or null for its own miss.
	 * @throws RuntimeException With a fixed text when a proof fails or the call is reentrant.
	 */
	public function windows( string $source_key, string $scope ): ?array {
		if ( $this->reading ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->reading = true;

		try {
			return $this->guard->run( fn(): ?array => $this->store->windows( $source_key, $scope ) );
		} finally {
			$this->reading = false;
		}
	}

	/**
	 * Keeps the windows of a source in a scope, between the two proofs.
	 *
	 * @param string   $source_key The key of the source.
	 * @param string   $scope      The description of the request facts that decide the windows.
	 * @param Window[] $windows    The windows of the source in order.
	 * @throws RuntimeException With a fixed text when a proof fails or the call is reentrant.
	 */
	public function remember( string $source_key, string $scope, array $windows ): void {
		if ( $this->keeping ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->keeping = true;

		try {
			$this->guard->run(
				function () use ( $source_key, $scope, $windows ): void {
					$this->store->remember( $source_key, $scope, $windows );
				}
			);
		} finally {
			$this->keeping = false;
		}
	}

	/**
	 * Makes every kept list a miss, between the two proofs.
	 *
	 * @throws RuntimeException With a fixed text when a proof fails or the call is reentrant.
	 */
	public function forget(): void {
		if ( $this->forgetting ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->forgetting = true;

		try {
			$this->guard->run(
				function (): void {
					$this->store->forget();
				}
			);
		} finally {
			$this->forgetting = false;
		}
	}
}
