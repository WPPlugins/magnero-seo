<?php
/**
 * A versioned document of the AI family that is stored as one JSON text.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * What every stored document of the AI family (the settings, the drafts and the budget ledger) and of the AI visibility family (its settings and its samples) offers to the store that writes it: the plain array that is
 * stored and the revision that grows by one with every change. A document is read back only by its own strict reader (a stored value that is not exactly what to_array() writes is not a document of this build and is
 * never replaced), so there is no "read" here.
 */
interface Document {

	/**
	 * The document as it is stored: plain data only. It holds no secret and no response of another server that was not validated.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array;

	/**
	 * The revision: grows by one with every change.
	 */
	public function revision(): int;
}
