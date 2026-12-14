<?php
/**
 * The answer of the projection service: a projection, or the reason there is none.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Presentation;

/**
 * Either a projection or exactly one reason it was refused (one word of Reason). Nothing else: no message, no object and nothing of the input travels in a refusal.
 */
final class Answer {

	/**
	 * Creates the answer; projected() and refused() are the way in.
	 *
	 * @param Projection|null $projection The projection, null for a refusal.
	 * @param string          $reason     The reason of a refusal, an empty text for a projection.
	 */
	private function __construct(
		public readonly ?Projection $projection,
		public readonly string $reason,
	) {
	}

	/**
	 * A projection.
	 *
	 * @param Projection $projection The projection.
	 */
	public static function projected( Projection $projection ): self {
		return new self( $projection, '' );
	}

	/**
	 * A refusal.
	 *
	 * @param string $reason One of the Reason constants; anything else is unavailable.
	 */
	public static function refused( string $reason ): self {
		return new self( null, in_array( $reason, Reason::ALL, true ) ? $reason : Reason::UNAVAILABLE );
	}

	/**
	 * Whether there is a projection.
	 */
	public function is_ok(): bool {
		return null !== $this->projection;
	}
}
