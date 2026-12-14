<?php
/**
 * Read-modify-write of the queue document with compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

use MagneroSEO\Domain\Analysis\Document;

/**
 * Every change of the queue document goes through update(): read, let the caller change the list, write back only if the stored
 * text is still the one that was read, and try again from a fresh read when it is not (at most $tries times). A document of a
 * newer version or one that is not a queue document is never written.
 */
final class Jobs {

	public const APPLIED   = 'applied';
	public const UNCHANGED = 'unchanged';
	public const CONFLICT  = 'conflict';
	public const BLOCKED   = 'blocked';
	public const UNSTORED  = 'unstored';

	/**
	 * Creates the helper.
	 *
	 * @param JobStore $store Storage of the queue document.
	 */
	public function __construct( private readonly JobStore $store ) {
	}

	/**
	 * The stored list and its state (a Document constant).
	 *
	 * @return array{state: string, list: JobList|null}
	 */
	public function snapshot(): array {
		return JobList::read( $this->store->read() );
	}

	/**
	 * Changes the list. The callback may run more than once, so it must have no effect of its own.
	 *
	 * @param callable(JobList): ?JobList $change Returns the new list, or null for no change.
	 * @param int                         $tries  Most attempts.
	 * @return array{status: string, list: JobList|null, state: string} The outcome, the list as it is now (the new one when applied) and the state of the stored document.
	 */
	public function update( callable $change, int $tries = 4 ): array {
		$list  = null;
		$state = Document::ABSENT;

		for ( $try = 0; $try < $tries; ++$try ) {
			$raw  = $this->store->read();
			$read = JobList::read( $raw );

			$state = $read['state'];

			if ( null === $read['list'] ) {
				return array(
					'status' => self::BLOCKED,
					'list'   => null,
					'state'  => $state,
				);
			}

			$list = $read['list'];
			$next = $change( $list );

			if ( null === $next ) {
				return array(
					'status' => self::UNCHANGED,
					'list'   => $list,
					'state'  => $state,
				);
			}

			$document = $next->to_document();

			if ( null === $document ) {
				return array(
					'status' => self::UNSTORED,
					'list'   => $list,
					'state'  => $state,
				);
			}

			if ( null === $raw ? $this->store->insert( $document ) : $this->store->replace( $raw, $document ) ) {
				return array(
					'status' => self::APPLIED,
					'list'   => $next,
					'state'  => $state,
				);
			}
		}

		return array(
			'status' => self::CONFLICT,
			'list'   => $list,
			'state'  => $state,
		);
	}

	/**
	 * Removes the stored document when it is not a queue document this build could ever read (a damaged one). A newer document and a
	 * good one are never removed.
	 *
	 * @return bool Whether a damaged document was removed.
	 */
	public function reset_invalid(): bool {
		$raw = $this->store->read();

		if ( null === $raw || Document::INVALID !== JobList::read( $raw )['state'] ) {
			return false;
		}

		return $this->store->delete( $raw );
	}
}
