<?php
/**
 * The queue document in one option row.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * The queue document as one non-autoloaded option row, read and written with the single-statement primitives of Rows (insert that
 * fails on an existing row, update and delete conditioned on the exact stored text), so the compare-and-swap is atomic.
 *
 * Without a frame (the default, and what every caller that does not hand one in keeps) every method is exactly what it always was and no environment is read when the store is made. A composition
 * that has already captured its site (the main site of a network) hands the store its frame as the second constructor argument, and the store then works through the bounded option documents of that
 * frame (its own copy of it, never shared): a read that cannot say is NOT an absent row. read() answers null only when the storage was asked and said there is no row, the exact bytes only for a canonical document,
 * and the one-character INVALID text for everything else (a database that could not answer, another frame, a damaged or oversized value), which no queue document can be, so that Jobs blocks instead of creating a
 * queue over an unknown row. insert() and replace() store only canonical array documents whose canonical encoding is exactly the text given and answer true only for a stored-and-read-back write; delete() deletes
 * only while the row holds exactly the text given. The store itself does byte-exact compare-and-swap and applies no queue policy: that a newer or unknown queue document is not rewritten is what Jobs does
 * (it reads the text this store gives, finds a document it cannot read and never calls insert() or replace() for it). A false is "this call cannot vouch for it", never a rollback.
 */
final class OptionJobStore implements JobStore {

	/**
	 * What a framed read answers for a row that is there but cannot be named: damaged, over the bound, in another frame or unreadable. It is not a queue document, so Jobs reads it as damaged and never writes over it.
	 */
	public const INVALID = '!';

	/**
	 * The bounded document storage of the frame; null when the store is not framed. Assigned only when the store is made and when it is cloned (see __clone()), so it is not readonly.
	 *
	 * @var OptionDocuments|null
	 */
	private ?OptionDocuments $documents;

	/**
	 * Creates the store.
	 *
	 * @param string              $option Option name (from StorageNames).
	 * @param OptionRowFrame|null $frame  The frame of a composition that has already captured its site: the store works on its own copy of it, never on the instance itself. None keeps the unframed behaviour.
	 */
	public function __construct( private readonly string $option, ?OptionRowFrame $frame = null ) {
		$this->documents = null === $frame ? null : new OptionDocuments( $option, false, null, $frame );
	}

	/**
	 * A clone of a framed store gets its own storage (which keeps the frame of the original as it is now); it reads no environment. An unframed store has nothing to copy.
	 */
	public function __clone(): void {
		if ( null !== $this->documents ) {
			$this->documents = clone $this->documents;
		}
	}

	/**
	 * The stored text, null when there is none (with a frame: null only for a row proved absent, INVALID for anything that cannot be named).
	 */
	public function read(): ?string {
		if ( null !== $this->documents ) {
			$read = $this->documents->fresh();

			if ( Documents::ABSENT === $read['status'] ) {
				return null;
			}

			return Documents::PRESENT === $read['status'] && is_string( $read['raw'] ) ? $read['raw'] : self::INVALID;
		}

		return Rows::option( $this->option );
	}

	/**
	 * Creates the row; false when it exists.
	 *
	 * @param string $value Text to store.
	 */
	public function insert( string $value ): bool {
		if ( null !== $this->documents ) {
			$document = self::canonical( $value );

			return null !== $document && Documents::SAVED === $this->documents->write( $document, null );
		}

		return Rows::insert_option( $this->option, $value );
	}

	/**
	 * Replaces the text only while it is exactly $expected.
	 *
	 * @param string $expected Text that must be stored right now.
	 * @param string $value    Replacement.
	 */
	public function replace( string $expected, string $value ): bool {
		if ( null !== $this->documents ) {
			$document = self::canonical( $value );

			return null !== $document && Documents::SAVED === $this->documents->write( $document, $expected );
		}

		return Rows::replace_option( $this->option, $expected, $value );
	}

	/**
	 * Deletes the row only while it holds exactly $expected.
	 *
	 * @param string $expected Text that must be stored right now.
	 */
	public function delete( string $expected ): bool {
		if ( null !== $this->documents ) {
			return $this->documents->delete( $expected );
		}

		return Rows::delete_option( $this->option, $expected );
	}

	/**
	 * The array a text is the canonical document of, or null when it is not: decoding it and encoding the result must give exactly the same text.
	 *
	 * @param string $value The text.
	 * @return array<array-key, mixed>|null
	 */
	private static function canonical( string $value ): ?array {
		$document = json_decode( $value, true, 16 );

		return is_array( $document ) && JsonOption::encode( $document ) === $value ? $document : null;
	}
}
