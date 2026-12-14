<?php
/**
 * A sitemap source whose every call is proved by the guard of the routed operation that reads it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use MagneroSEO\Domain\Sitemap\Source;
use MagneroSEO\Domain\Sitemap\SourceBatch;
use RuntimeException;

/**
 * Stands in for a Source inside one routed operation. key() and next() each make the real call of the source between the two proofs of OperationGuard::run(), and hand on exactly what the source gave (the same
 * string, the same SourceBatch object) or exactly what it threw; no batch is ever made here, filled in or repaired.
 *
 * Each method has its own latch, set before the guard is asked and before the source is called: a source (or a guard closure) that reaches back into the same method of this wrapper is refused with the fixed text and
 * the source is not called a second time. The two methods do not block each other, as the plan walk may ask the key while it holds a batch. The latch is released when the call returns or throws.
 *
 * What it does not prove: what the source does inside next() (its queries, its scope, its hooks) is one call and is not atomic, and nothing here undoes it.
 */
final class GuardedSource implements Source {

	/**
	 * The fixed text of the refusal of a reentrant call.
	 */
	private const REENTERED = 'The sitemap source is already being asked.';

	/**
	 * Whether key() is running.
	 *
	 * @var bool
	 */
	private bool $keying = false;

	/**
	 * Whether next() is running.
	 *
	 * @var bool
	 */
	private bool $advancing = false;

	/**
	 * Creates the wrapper. The source is not asked here.
	 *
	 * @param Source         $source The source of the operation.
	 * @param OperationGuard $guard  The proof of the operation.
	 */
	public function __construct(
		private readonly Source $source,
		private readonly OperationGuard $guard,
	) {
	}

	/**
	 * The key of the source, between the two proofs.
	 *
	 * @throws RuntimeException With a fixed text when a proof fails or the call is reentrant.
	 */
	public function key(): string {
		if ( $this->keying ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->keying = true;

		try {
			return $this->guard->run( fn(): string => $this->source->key() );
		} finally {
			$this->keying = false;
		}
	}

	/**
	 * The next batch of the source, between the two proofs.
	 *
	 * @param int $after_id The cursor.
	 * @param int $limit    The most rows the batch may scan.
	 * @throws RuntimeException With a fixed text when a proof fails or the call is reentrant.
	 */
	public function next( int $after_id, int $limit ): SourceBatch {
		if ( $this->advancing ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->advancing = true;

		try {
			return $this->guard->run( fn(): SourceBatch => $this->source->next( $after_id, $limit ) );
		} finally {
			$this->advancing = false;
		}
	}
}
