<?php
/**
 * The one lock around every change that touches the configuration and the secret store together.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections;

use Closure;
use MagneroSEO\Domain\Migration\Lock;
use MagneroSEO\Domain\Migration\LockStore;

/**
 * Runs one piece of work while it holds the single-owner lock (Domain\Migration\Lock, a row with an expiry, so a crashed request never blocks for
 * long), and gives the lock back afterwards whatever happened. Everything that writes the configuration and the secret store together (saving the
 * client, storing a new authorization, disconnecting, discarding an unreadable store) and the refresh of a token takes it, so two of them never
 * interleave: a refresh cannot store a token for a service that is being disconnected, and a client secret cannot be replaced while a refresh uses
 * the old one. The wait for a busy lock is bounded (twelve tries a quarter of a second apart); when it is still busy the work does not run and
 * the caller answers "busy" instead of waiting longer or going on without the lock.
 */
final class MutationLock {

	/**
	 * Tries to take the lock before giving up.
	 */
	private const TRIES = 12;

	/**
	 * Milliseconds between two tries.
	 */
	private const STEP_MS = 250;

	/**
	 * Creates the lock handle.
	 *
	 * @param LockStore    $store   The storage of the lock row.
	 * @param Context      $context The request facts (the time and the source of the owner token).
	 * @param Closure|null $wait    Takes milliseconds and waits that long; a real pause when none is given.
	 */
	public function __construct(
		private readonly LockStore $store,
		private readonly Context $context,
		private readonly ?Closure $wait = null,
	) {
	}

	/**
	 * Runs the work under the lock.
	 *
	 * @template T
	 * @param Closure $work The work: takes nothing and returns T.
	 * @phpstan-param Closure(): T $work
	 * @return array{ran: bool, value: T|null} Whether it ran (false when the lock stayed busy) and what it returned.
	 */
	public function run( Closure $work ): array {
		$lock = new Lock( $this->store, $this->context->random( 16 ) );

		for ( $try = 0; $try < self::TRIES; ++$try ) {
			if ( $lock->acquire( $this->context->now() ) ) {
				try {
					return array(
						'ran'   => true,
						'value' => $work(),
					);
				} finally {
					$lock->release();
				}
			}

			if ( $try < self::TRIES - 1 ) {
				null === $this->wait ? usleep( self::STEP_MS * 1000 ) : ( $this->wait )( self::STEP_MS );
			}
		}

		return array(
			'ran'   => false,
			'value' => null,
		);
	}
}
