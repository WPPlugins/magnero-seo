<?php
/**
 * The stored focus document of a post as one fresh, exact read of its row.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\Focus;
use MagneroSEO\Domain\Analysis\FocusState;

/**
 * What FocusStore::fresh() read from the database (never from the meta cache): the state of the row (a FocusState constant), the row's meta_id, its exact stored text and the focus
 * that text says. It is the basis an edit is made on, and the basis a conditional save is pinned to: a save changes the row only while it still is this meta_id with exactly these bytes.
 *
 *  - ABSENT with no row: meta_id 0 and no text. ABSENT with a row (a row that holds no text): its meta_id and the empty text; it is replaced, never inserted next to.
 *  - CURRENT: the one row, its text and its focus.
 *  - CORRUPT and FUTURE: the row when there is exactly one text row (so a caller can say what it found), else nothing; never written.
 *  - UNAVAILABLE: the database did not answer provably; nothing is known.
 *
 * A value object: it reads and writes nothing.
 */
final class FocusBasis {

	/**
	 * Creates the basis; FocusStore::fresh() is the way in.
	 *
	 * @param string      $state   One of the FocusState constants.
	 * @param int         $meta_id The row number, 0 when there is no row (or it is not a single text row).
	 * @param string|null $raw     The exact stored text, null when there is no row.
	 * @param Focus|null  $focus   The focus the text says, null when the state is not CURRENT.
	 * @param string      $reason  A fixed word that says why the state is not writable, empty when it is.
	 */
	public function __construct(
		public readonly string $state,
		public readonly int $meta_id = 0,
		public readonly ?string $raw = null,
		public readonly ?Focus $focus = null,
		public readonly string $reason = '',
	) {
	}

	/**
	 * Whether a save may replace, remove or create the document on this basis.
	 */
	public function writable(): bool {
		return FocusState::writable( $this->state );
	}

	/**
	 * Whether there is a row of the key (a conditional statement can name it).
	 */
	public function has_row(): bool {
		return $this->meta_id > 0 && null !== $this->raw;
	}

	/**
	 * The three fields of the stored focus as plain values (the empty focus for an absent document, and for any state that holds no focus).
	 *
	 * @return array{primary: string|null, extra: list<string>, cornerstone: bool}
	 */
	public function values(): array {
		return null === $this->focus ? Focus::none() : $this->focus->to_values();
	}
}
