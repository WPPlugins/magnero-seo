<?php
/**
 * What a save of keyphrases says its edits were made on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use Closure;
use Throwable;

/**
 * The proof a conditional save carries that its edits were made on the document that is stored now. Two kinds exist and either may be given, or both (then both must hold):
 *
 *  - accepts: a closure that is handed the fresh FocusBasis and says whether the edits were made on exactly that stored document (the editor gives the token it read: an HMAC of the
 *    row's number and exact bytes, which this class never sees);
 *  - base: the keyphrases the edits were made on, as plain values (what the caller read), compared with what the fresh row says now.
 *
 * It is asked once, on the fresh read the commit is then pinned to (FocusStore::save_from()); the answer is never reused for another read. An expectation that names nothing, a closure that
 * throws or answers anything but true, and a basis that holds no focus to compare, do not hold: no proof is no basis. A caller with no basis at all (the older callers) passes no
 * expectation, which is the unconditional, last-writer-wins save of FocusStore::save().
 */
final class FocusExpectation {

	/**
	 * Creates the expectation.
	 *
	 * @param Closure|null              $accepts Receives the fresh FocusBasis, answers whether the edits were made on exactly that stored document.
	 * @param array<string, mixed>|null $base    The keyphrases the edits were made on: primary (text or null), extra (a list of texts) and cornerstone (a flag).
	 *
	 * @phpstan-param (Closure(FocusBasis): bool)|null $accepts
	 * @phpstan-param array{primary: string|null, extra: list<string>, cornerstone: bool}|null $base
	 */
	public function __construct(
		private readonly ?Closure $accepts = null,
		private readonly ?array $base = null,
	) {
	}

	/**
	 * Whether the expectation names at least one proof.
	 */
	public function is_given(): bool {
		return null !== $this->accepts || null !== $this->base;
	}

	/**
	 * Whether the edits were made on exactly the stored document the basis is.
	 *
	 * @param FocusBasis $basis The fresh read of the row (writable).
	 */
	public function holds( FocusBasis $basis ): bool {
		if ( ! $this->is_given() || ! $basis->writable() ) {
			return false;
		}

		if ( null !== $this->accepts ) {
			try {
				if ( true !== ( $this->accepts )( $basis ) ) {
					return false;
				}
			} catch ( Throwable ) {
				return false;
			}
		}

		return null === $this->base || self::comparable( $this->base ) === self::comparable( $basis->values() );
	}

	/**
	 * The keyphrases in the one form two of them are compared in: no text and an empty text are the same, as the service reads them.
	 *
	 * @param array<string, mixed> $values The keyphrases.
	 * @return array{primary: string, extra: list<string>, cornerstone: bool}
	 *
	 * @phpstan-param array{primary: string|null, extra: list<string>, cornerstone: bool} $values
	 */
	private static function comparable( array $values ): array {
		return array(
			'primary'     => null === $values['primary'] ? '' : $values['primary'],
			'extra'       => $values['extra'],
			'cornerstone' => $values['cornerstone'],
		);
	}
}
