<?php
/**
 * A versioned document of the notifications that is stored as one JSON text.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * What every stored document of the family (the settings, the outbox and the history) offers to the store that writes it: the plain array that is stored and the revision that grows by one with every
 * change. A document is read back only by its own strict reader (a stored value that is not exactly what to_array() writes is not a document of this build and is never replaced), so there is no
 * "read" here.
 */
interface Document {

	/**
	 * The document as it is stored: plain data only. It holds no secret, no response of another server and no message text.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array;

	/**
	 * The revision: grows by one with every change.
	 */
	public function revision(): int;
}
