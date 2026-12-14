<?php
/**
 * What the write of an approved suggestion ended in.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The answer of the Applier: a fixed word for what happened, and, when a write was made, the identifier of the operation that holds its journal (so that it can be taken back by the same engine that wrote it). The words:
 * APPLIED (the suggestion was written and read back), UNAVAILABLE (the way to write this kind is not wired: nothing was written and the draft stays pending), CONFLICT (the stored value is not the one the draft was made
 * for: nothing was written), BLOCKED (the person or the object may not take the write now: not allowed, gone, not eligible, a damaged or newer document), and FAILED (the write did not end as given).
 *
 * UNAVAILABLE, CONFLICT and BLOCKED are a DEFINITE "nothing was written": the facade gives the claim of the draft back (it is pending again). FAILED, and any word this build does not know, is UNCERTAIN: the write may have
 * happened, so the claim is kept (the draft stays APPLYING) until it is reconciled with the same operation (see Applier). Only APPLIED ends a draft as applied.
 * UNCHANGED names a separate stored batch decision: the approved value already exists and no content was written. It is never an applied() result or a successful legacy single-applier write.
 */
final class ApplyResult {

	/**
	 * The words.
	 */
	public const APPLIED     = 'applied';
	public const UNCHANGED   = 'unchanged';
	public const UNAVAILABLE = 'unavailable';
	public const CONFLICT    = 'conflict';
	public const BLOCKED     = 'blocked';
	public const FAILED      = 'failed';

	public const HISTORY_WARNING      = 'history_not_recorded';
	public const ANNOUNCEMENT_WARNING = 'announcement_incomplete';
	public const REVISION_WARNING     = 'revision_not_recorded';
	public const AUDIT_UNVERIFIED     = 'audit_unverified';

	/**
	 * Fixed audit notices, independent of whether the content write succeeded.
	 *
	 * @var list<string>
	 */
	public readonly array $warnings;

	/**
	 * Creates the answer.
	 *
	 * @param string $status    One of the words.
	 * @param string $operation The identifier of the operation that holds the journal (up to 32 hexadecimal characters), empty for none.
	 * @param string $detail    A short fixed word that says more, empty for none.
	 * @param array  $warnings  Fixed audit notices; unknown values are omitted.
	 *
	 * @phpstan-param list<string> $warnings
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $operation = '',
		public readonly string $detail = '',
		array $warnings = array(),
	) {
		$this->warnings = self::known_warnings( $warnings );
	}


	/**
	 * Allows only fixed audit words, once each, without carrying arbitrary adapter or query text.
	 *
	 * @param array $warnings Potential warning codes.
	 * @phpstan-param array<array-key, mixed> $warnings
	 * @return list<string>
	 */
	public static function known_warnings( array $warnings ): array {
		$known = array( self::HISTORY_WARNING, self::ANNOUNCEMENT_WARNING, self::REVISION_WARNING, self::AUDIT_UNVERIFIED );
		$found = array();

		foreach ( $warnings as $warning ) {
			if ( is_string( $warning ) && in_array( $warning, $known, true ) && ! in_array( $warning, $found, true ) ) {
				$found[] = $warning;
			}
		}

		return $found;
	}

	/**
	 * Whether the suggestion was written.
	 */
	public function applied(): bool {
		return self::APPLIED === $this->status;
	}
}
