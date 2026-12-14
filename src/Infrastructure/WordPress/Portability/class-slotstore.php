<?php
/**
 * The twelve operation slots: one option row each, admitted by an insert that fails when the row exists and changed only by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use Closure;
use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Infrastructure\WordPress\Analysis\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * Where the operations live. An operation occupies exactly one slot from its preview to its eviction; the first two hex digits of its identifier are
 * the slot, so reading one operation is reading one row (no scan, no index document that could disagree with the rows).
 *
 *  - Admission (admit()) takes a free slot with an INSERT that fails when the row exists (Rows::insert_option, INSERT IGNORE on the unique option
 *    name), so two requests can never take the same slot. When every slot is taken, the oldest operation that promises nothing is dropped to make room
 *    with a delete that is conditional on its exact stored bytes: a preview that ran out of time, or a finished operation that holds no rollback. An
 *    operation that still promises a rollback (a written item that was not taken back, or may have been written), a running operation, a preview that
 *    is still good, an operation being released and a slot that holds a document this build cannot read (a newer version, damaged) are NEVER dropped:
 *    when every slot is like that, admission is refused with Code::LEDGER_FULL and nothing is lost.
 *  - Every change (update()) is a compare-and-swap on the exact stored text (OptionDocuments): the callback sees the fresh operation and answers the
 *    new one, nothing (no change) or a refusal word, and runs again on the fresh text when another writer got in between, so it must have no effect
 *    of its own. A slot of a newer version or a damaged one is never read as an operation and never replaced.
 *  - The statement that writes a target asks the database for this very slot (option name) and the head of this operation with this run (see
 *    Operation::run_text()), so a cancelled, taken over or finished run writes nothing.
 */
final class SlotStore {

	public const APPLIED   = 'applied';
	public const UNCHANGED = 'unchanged';
	public const REFUSED   = 'refused';
	public const CONFLICT  = 'conflict';
	public const BLOCKED   = 'blocked';
	public const FULL      = 'full';
	public const MISSING   = 'missing';

	/**
	 * Creates the store.
	 *
	 * @param OptionDocuments $options Option documents.
	 */
	public function __construct( private readonly OptionDocuments $options ) {
	}

	/**
	 * The option name of the slot an identifier names, null for a text that is no identifier.
	 *
	 * @param string $id The operation id.
	 */
	public function option_of( string $id ): ?string {
		$slot = Operation::slot_of( $id );

		return null === $slot ? null : Names::slot_option( $slot );
	}

	/**
	 * The operation with an identifier as it is stored right now (fresh from the database): the state of the slot (a Document constant) and the
	 * operation when the slot holds exactly it.
	 *
	 * @param string $id The operation id.
	 * @return array{state: string, operation: Operation|null}
	 */
	public function read( string $id ): array {
		$option = $this->option_of( $id );

		if ( null === $option ) {
			return array(
				'state'     => Document::ABSENT,
				'operation' => null,
			);
		}

		$read = Operation::read( $this->options->read( $option ) );

		if ( null !== $read['operation'] && $read['operation']->id !== $id ) {
			return array(
				'state'     => Document::ABSENT,
				'operation' => null,
			);
		}

		return $read;
	}

	/**
	 * Every slot as it is stored: the number, the option name, the state and the operation when there is one.
	 *
	 * @return list<array{slot: int, option: string, state: string, operation: Operation|null, raw: string|null}>
	 */
	public function all(): array {
		$slots = array();

		foreach ( Names::slots() as $slot => $option ) {
			$raw     = $this->options->read( $option );
			$read    = Operation::read( $raw );
			$slots[] = array(
				'slot'      => $slot,
				'option'    => $option,
				'state'     => $read['state'],
				'operation' => $read['operation'],
				'raw'       => $raw,
			);
		}

		return $slots;
	}

	/**
	 * The operations that are stored, newest first.
	 *
	 * @return list<Operation>
	 */
	public function operations(): array {
		$operations = array();

		foreach ( $this->all() as $slot ) {
			if ( null !== $slot['operation'] ) {
				$operations[] = $slot['operation'];
			}
		}

		usort( $operations, static fn ( Operation $first, Operation $second ): int => $second->created <=> $first->created );

		return $operations;
	}

	/**
	 * Stores a new operation in a free slot, dropping the oldest operation that promises nothing when there is no free one.
	 *
	 * @param Closure $make Receives the slot number and answers the Operation (its identifier names that slot); it may run for several slots.
	 * @param int     $now  Unix time.
	 * @return array{status: string, operation: Operation|null, code: string} APPLIED, FULL (every slot is taken by something that is not dropped) or REFUSED (the operation does not fit: Code::CAPACITY).
	 *
	 * @phpstan-param Closure(int): Operation $make
	 */
	public function admit( Closure $make, int $now ): array {
		$slots = $this->all();

		foreach ( $slots as $slot ) {
			if ( null !== $slot['raw'] ) {
				continue;
			}

			$tried = $this->insert( $make, $slot['slot'], $slot['option'] );

			if ( self::CONFLICT !== $tried['status'] ) {
				return $tried;
			}
		}

		// No free slot: the oldest one that promises nothing is dropped, by exact bytes, and its place is taken.
		$droppable = array();

		foreach ( $slots as $slot ) {
			if ( null !== $slot['operation'] && null !== $slot['raw'] && $slot['operation']->is_evictable( $now ) ) {
				$droppable[] = $slot;
			}
		}

		usort( $droppable, static fn ( array $first, array $second ): int => $first['operation']->updated <=> $second['operation']->updated );

		foreach ( $droppable as $slot ) {
			if ( ! Rows::delete_option( $slot['option'], (string) $slot['raw'] ) ) {
				continue;
			}

			$tried = $this->insert( $make, $slot['slot'], $slot['option'] );

			if ( self::CONFLICT !== $tried['status'] ) {
				return $tried;
			}
		}

		return array(
			'status'    => self::FULL,
			'operation' => null,
			'code'      => Code::LEDGER_FULL,
		);
	}

	/**
	 * Changes an operation with a compare-and-swap.
	 *
	 * @param string  $id     The operation id.
	 * @param Closure $change Receives the fresh Operation and answers the new Operation, null for no change, or a Code word to refuse; it may run more than once, so it must have no effect of its own.
	 * @return array{status: string, operation: Operation|null, code: string} APPLIED (the new operation), UNCHANGED (the current one), REFUSED (the word), CONFLICT (another writer kept winning), MISSING (no such operation) or BLOCKED (the slot is not this build's to change).
	 *
	 * @phpstan-param Closure(Operation): (Operation|string|null) $change
	 */
	public function update( string $id, Closure $change ): array {
		$option = $this->option_of( $id );

		if ( null === $option ) {
			return $this->answer( self::MISSING, null, Code::NOT_FOUND );
		}

		$result  = null;
		$current = null;
		$code    = '';
		$state   = Document::ABSENT;

		$status = $this->options->update(
			$option,
			static function ( ?string $raw ) use ( $change, $id, &$result, &$current, &$code, &$state ): string|false|null {
				$result  = null;
				$current = null;
				$read    = Operation::read( $raw );
				$state   = $read['state'];

				if ( Document::ABSENT === $read['state'] ) {
					$code = Code::NOT_FOUND;

					return false;
				}

				$operation = $read['operation'];

				if ( null === $operation ) {
					$code = Code::LEDGER_BLOCKED;

					return false;
				}

				if ( $operation->id !== $id ) {
					$state = Document::ABSENT;
					$code  = Code::NOT_FOUND;

					return false;
				}

				$current = $operation;
				$next    = $change( $operation );

				if ( is_string( $next ) ) {
					$code = $next;

					return false;
				}

				if ( null === $next ) {
					return null;
				}

				$text = $next->id === $id ? $next->to_document() : null;

				if ( null === $text ) {
					$code = Code::CAPACITY;

					return false;
				}

				$result = $next;

				return $text;
			}
		);

		if ( OptionDocuments::APPLIED === $status ) {
			return $this->answer( self::APPLIED, $result, '' );
		}

		if ( OptionDocuments::UNCHANGED === $status ) {
			return $this->answer( self::UNCHANGED, $current, '' );
		}

		if ( OptionDocuments::REFUSED === $status ) {
			if ( Document::ABSENT === $state ) {
				return $this->answer( self::MISSING, null, Code::NOT_FOUND );
			}

			return $this->answer( null === $current ? self::BLOCKED : self::REFUSED, $current, '' === $code ? Code::STORE_FAILED : $code );
		}

		return $this->answer( self::CONFLICT, null, Code::BUSY );
	}

	/**
	 * Deletes the slot of an operation only while it holds exactly the given operation text (an operation that changed meanwhile is left).
	 *
	 * @param string $id  The operation id.
	 * @param string $raw The exact stored text that may be removed.
	 */
	public function drop( string $id, string $raw ): bool {
		$option = $this->option_of( $id );

		return null !== $option && Rows::delete_option( $option, $raw );
	}

	/**
	 * Tries to create the operation in one slot.
	 *
	 * @param Closure $make   Gives the operation for the slot number.
	 * @param int     $slot   The slot number.
	 * @param string  $option The option name of the slot.
	 * @return array{status: string, operation: Operation|null, code: string}
	 *
	 * @phpstan-param Closure(int): Operation $make
	 */
	private function insert( Closure $make, int $slot, string $option ): array {
		$operation = $make( $slot );
		$text      = $operation->to_document();

		// A new operation leaves room for what a run still adds to its own items (claims, states, codes).
		if ( null === $text || strlen( $text ) > Capacity::item_budget() + 8192 || Operation::slot_of( $operation->id ) !== $slot ) {
			return $this->answer( self::REFUSED, null, Code::CAPACITY );
		}

		if ( Rows::insert_option( $option, $text ) ) {
			return $this->answer( self::APPLIED, $operation, '' );
		}

		return $this->answer( self::CONFLICT, null, Code::BUSY );
	}

	/**
	 * The answer of a call.
	 *
	 * @param string         $status    One of the status constants.
	 * @param Operation|null $operation The operation the answer is about.
	 * @param string         $code      A Code word, empty for none.
	 * @return array{status: string, operation: Operation|null, code: string}
	 */
	private function answer( string $status, ?Operation $operation, string $code ): array {
		return array(
			'status'    => $status,
			'operation' => $operation,
			'code'      => $code,
		);
	}
}
