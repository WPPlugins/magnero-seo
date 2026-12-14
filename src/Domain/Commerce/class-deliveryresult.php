<?php
/**
 * The closed receipt of one explicit hand-off of a page to the IndexNow queue.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

use InvalidArgumentException;

/**
 * What a consumer may tell its caller about one page: settled (the shared queue took it or already had it), skipped (a current, explicit policy says it is not to be announced) or retry (nothing can be
 * said yet, so the caller must keep the page). Every status has its own closed set of reasons; any other word is refused, and there is no arbitrary success value and no boolean result. Only a settled or a skipped
 * receipt may be acknowledged by a caller; that is the caller's own bookkeeping, not a proof that a search engine was told or indexed anything. The reasons "modified" and "unchanged" are reserved for a later
 * tracker and prove nothing about it. Pure: no IO, no clock, no randomness.
 */
final class DeliveryResult {

	/**
	 * The statuses.
	 */
	public const SETTLED = 'settled';
	public const SKIPPED = 'skipped';
	public const RETRY   = 'retry';

	/**
	 * The reasons of each status.
	 */
	private const SETTLED_REASONS = array( 'queued', 'duplicate', 'modified', 'unchanged' );
	private const SKIPPED_REASONS = array( 'module_off', 'automatic_off', 'not_eligible' );
	private const RETRY_REASONS   = array( 'invalid', 'unavailable', 'changed', 'capacity', 'unresolved', 'busy' );

	/**
	 * Creates the receipt; only the named constructors reach it.
	 *
	 * @param string $status One of the statuses.
	 * @param string $reason A reason of that status.
	 */
	private function __construct(
		public readonly string $status,
		public readonly string $reason,
	) {
	}

	/**
	 * The page is in the queue (or was already): the caller may acknowledge it.
	 *
	 * @param string $reason queued, duplicate, modified or unchanged.
	 * @throws InvalidArgumentException For any other reason.
	 */
	public static function settled( string $reason ): self {
		return new self( self::SETTLED, self::checked( $reason, self::SETTLED_REASONS ) );
	}

	/**
	 * The page is not to be announced, by a policy that was read now: the caller may acknowledge it.
	 *
	 * @param string $reason module_off, automatic_off or not_eligible.
	 * @throws InvalidArgumentException For any other reason.
	 */
	public static function skipped( string $reason ): self {
		return new self( self::SKIPPED, self::checked( $reason, self::SKIPPED_REASONS ) );
	}

	/**
	 * Nothing can be said yet: the caller keeps the page and asks again later.
	 *
	 * @param string $reason invalid, unavailable, changed, capacity, unresolved or busy.
	 * @throws InvalidArgumentException For any other reason.
	 */
	public static function retry( string $reason ): self {
		return new self( self::RETRY, self::checked( $reason, self::RETRY_REASONS ) );
	}

	/**
	 * Whether the caller may drop the page from its own list: only a settled or a skipped receipt.
	 */
	public function acknowledged(): bool {
		return self::SETTLED === $this->status || self::SKIPPED === $this->status;
	}

	/**
	 * The receipt as plain data.
	 *
	 * @return array{status: string, reason: string}
	 */
	public function to_array(): array {
		return array(
			'status' => $this->status,
			'reason' => $this->reason,
		);
	}

	/**
	 * The reason itself when it is one of the allowed words.
	 *
	 * @param string             $reason  The reason asked for.
	 * @param array<int, string> $allowed The allowed reasons of the status.
	 * @throws InvalidArgumentException When it is not allowed (the message never carries the input).
	 */
	private static function checked( string $reason, array $allowed ): string {
		if ( ! in_array( $reason, $allowed, true ) ) {
			throw new InvalidArgumentException( 'The delivery reason is not allowed for this status.' );
		}

		return $reason;
	}
}
