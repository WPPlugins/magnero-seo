<?php
/**
 * An exact reviewed selection for a single journalled batch approval.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Operation;

/**
 * Pure selection and all-or-nothing claim transformation. The caller must first prepare one real operation and verify live eligibility, permissions,
 * kind support and target conflicts, then persist claim() through ONE draft-store compare-and-swap. This class performs no IO and grants no rights.
 * A null result must never be replaced by partially claiming individual rows. A lost store acknowledgement must preserve the prepared operation.
 */
final class BatchApproval {

	/**
	 * Holds the validated selection, sorted by identifier.
	 *
	 * @param list<array{draft: int, digest: string}> $items Exact reviewed drafts.
	 */
	private function __construct( private readonly array $items ) {
	}

	/**
	 * Reads a transport value without coercion, ignored fields or deduplication.
	 *
	 * @param mixed $input One to twenty draft/digest pairs.
	 */
	public static function from_input( mixed $input ): ?self {
		if ( ! is_array( $input ) || ! array_is_list( $input ) || array() === $input || count( $input ) > Limits::BATCH_ITEMS ) {
			return null;
		}

		$items = array();
		$seen  = array();

		foreach ( $input as $row ) {
			if ( ! is_array( $row ) || 2 !== count( $row ) || ! Shape::whole( $row['draft'] ?? null, 1, 2147483647 ) || ! Shape::hex( $row['digest'] ?? null, 64 ) || isset( $seen[ $row['draft'] ] ) ) {
				return null;
			}

			$seen[ $row['draft'] ] = true;
			$items[]               = array(
				'draft'  => $row['draft'],
				'digest' => $row['digest'],
			);
		}

		usort( $items, static fn ( array $a, array $b ): int => $a['draft'] <=> $b['draft'] );

		return new self( $items );
	}

	/**
	 * The exact identifiers and digests in canonical order.
	 *
	 * @return list<array{draft: int, digest: string}>
	 */
	public function items(): array {
		return $this->items;
	}

	/**
	 * A digest of the complete selection, independent of transport ordering.
	 */
	public function digest(): string {
		return hash( 'sha256', (string) Canon::encode( array( 'ai-batch-approval-v1', $this->items ) ) );
	}

	/**
	 * Returns one complete new draft document or null; the input is immutable. Revalidate on every store CAS retry.
	 *
	 * @param Drafts $doc  Fresh stored drafts, never an earlier cached read.
	 * @param int    $user Approving actor whose rights the caller checks separately.
	 * @param string $op   The real prepared operation identifier, not a generated replacement claim token.
	 * @param int    $now  Claim time.
	 */
	public function claim( Drafts $doc, int $user, string $op, int $now ): ?Drafts {
		if ( ! Shape::whole( $user, 1, 2147483647 ) || ! Shape::whole( $now, 1, 4102444800 ) || null === Operation::slot_of( $op ) || $doc->revision() > 2147483647 - count( $this->items ) ) {
			return null;
		}

		foreach ( $this->items as $row ) {
			$draft = $doc->draft( $row['draft'] );

			if ( null === $draft || Drafts::PENDING !== $draft['state'] || ! hash_equals( $row['digest'], Approval::digest( $draft ) ) ) {
				return null;
			}
		}

		foreach ( $this->items as $row ) {
			$doc = $doc->with_claim( $row['draft'], $user, $op, $now );

			if ( null === $doc ) {
				return null;
			}
		}

		return $doc;
	}
}
