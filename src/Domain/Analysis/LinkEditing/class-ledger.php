<?php
/**
 * The ledger: the bounded list of operations the site keeps.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Document;

/**
 * The one stored document of link editing operations (an option, versioned JSON, newest first). It holds at most Capacity::OPERATIONS operations and
 * never more than one document of Document::MAX_BYTES. Room is made for a new preview only by dropping what promises nothing: previews that ran out of
 * time, and finished operations that hold no rollback. An operation that still holds a rollback (a post that was written and not taken back, or may have
 * been) is never dropped to make room: when every place is taken by such operations a new preview is refused (ledger full) until somebody rolls one back
 * or releases it on purpose. Nothing is lost silently.
 *
 * Stored form: v version, ops operations.
 */
final class Ledger {

	public const VERSION = 1;

	/**
	 * Creates the ledger; empty(), from_document() and the with methods are the way in.
	 *
	 * @param array<int, Operation> $operations The operations, newest first.
	 */
	private function __construct( private readonly array $operations ) {
	}

	/**
	 * A ledger with nothing in it.
	 */
	public static function empty(): self {
		return new self( array() );
	}

	/**
	 * The ledger a stored document holds: an empty one when nothing is stored, null when the document is of a newer version or is damaged.
	 *
	 * @param string|null $raw The stored text.
	 */
	public static function from_document( ?string $raw ): ?self {
		$read = Document::decode( $raw, self::VERSION );

		if ( Document::ABSENT === $read['state'] ) {
			return self::empty();
		}

		if ( Document::CURRENT !== $read['state'] ) {
			return null;
		}

		$list = $read['data']['ops'] ?? null;

		if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > Capacity::OPERATIONS ) {
			return null;
		}

		$operations = array();
		$seen       = array();

		foreach ( $list as $entry ) {
			$operation = Operation::from_array( $entry );

			if ( null === $operation || isset( $seen[ $operation->id ] ) ) {
				return null;
			}

			$seen[ $operation->id ] = true;
			$operations[]           = $operation;
		}

		return new self( $operations );
	}

	/**
	 * The stored text, null when it would be too big.
	 */
	public function to_document(): ?string {
		return Document::encode(
			array(
				'v'   => self::VERSION,
				'ops' => array_map( static fn ( Operation $operation ): array => $operation->to_array(), $this->operations ),
			)
		);
	}

	/**
	 * The operations, newest first.
	 *
	 * @return array<int, Operation>
	 */
	public function operations(): array {
		return $this->operations;
	}

	/**
	 * The operation with an id, null when there is none.
	 *
	 * @param string $id Operation id.
	 */
	public function find( string $id ): ?Operation {
		foreach ( $this->operations as $operation ) {
			if ( $operation->id === $id ) {
				return $operation;
			}
		}

		return null;
	}

	/**
	 * The operation that is running (an apply or a rollback), null when none is.
	 */
	public function running(): ?Operation {
		foreach ( $this->operations as $operation ) {
			if ( $operation->is_running() ) {
				return $operation;
			}
		}

		return null;
	}

	/**
	 * A ledger with an operation that is already in it replaced.
	 *
	 * @param Operation $replacement The new state of the operation.
	 */
	public function with( Operation $replacement ): self {
		$all = array();

		foreach ( $this->operations as $operation ) {
			$all[] = $operation->id === $replacement->id ? $replacement : $operation;
		}

		return new self( $all );
	}

	/**
	 * A ledger without an operation.
	 *
	 * @param string $id Operation id.
	 */
	public function without( string $id ): self {
		return new self( array_values( array_filter( $this->operations, static fn ( Operation $operation ): bool => $operation->id !== $id ) ) );
	}

	/**
	 * A ledger with the previews that ran out of time removed.
	 *
	 * @param int $now Unix time.
	 */
	public function pruned( int $now ): self {
		return new self( array_values( array_filter( $this->operations, static fn ( Operation $operation ): bool => Operation::PREVIEW !== $operation->status || $operation->expires >= $now ) ) );
	}

	/**
	 * A ledger with a new operation in front, after room was made by dropping the oldest operations that promise nothing; null when there is no
	 * room (every place holds a running operation, a preview that is still good, or a rollback that is still promised) or the document would be too big.
	 *
	 * @param Operation $incoming The new operation.
	 * @param int       $now      Unix time.
	 */
	public function admitting( Operation $incoming, int $now ): ?self {
		$kept = $this->pruned( $now )->operations;
		$size = count( $kept );

		while ( $size >= Capacity::OPERATIONS ) {
			$dropped = false;

			for ( $index = $size - 1; $index >= 0; --$index ) {
				if ( $kept[ $index ]->is_evictable( $now ) ) {
					array_splice( $kept, $index, 1 );

					$size    = count( $kept );
					$dropped = true;

					break;
				}
			}

			if ( ! $dropped ) {
				return null;
			}
		}

		array_unshift( $kept, $incoming );

		$ledger = new self( $kept );
		$text   = $ledger->to_document();

		// Room is kept for what a running operation still adds to its own rows (claims, codes, outcomes): a ledger filled to the last byte could not record a batch.
		return null === $text || strlen( $text ) > Document::MAX_BYTES - Capacity::JOURNAL_RESERVE ? null : $ledger;
	}
}
