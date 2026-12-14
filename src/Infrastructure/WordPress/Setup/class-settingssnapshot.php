<?php
/**
 * One read of the settings: the document, whether it can be written, and the basis a write is bound to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Setup;

use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Setup\Fingerprint;

/**
 * What the setup guide holds of the settings between the review and the write: ONE read, kept as it was read. The document, the fingerprint of that document and the basis that the write is
 * bound to are all of this one read, so a later read of the settings (another call of the port, a blocker question, a refreshed cache) can not change any of them, and the guide can not review one
 * document and write over another. The object never changes after it is made.
 *
 * The basis is opaque to the guide: it hands it back to the port with the document to write (SettingsPort::save_from()), and the port writes only while the stored settings are still the ones the
 * basis names. For the settings repository it is the exact stored text of the option row, null when nothing is stored; the document of a snapshot that cannot be written (a newer version, a damaged
 * one) is what the lenient reader makes of it, shown but never written. The options table of that read travels with the basis as well (opaque too): the repository writes only while the current
 * context is still that table, and a snapshot that was made without it (null) is never written by the settings repository.
 */
final class SettingsSnapshot {

	/**
	 * Creates the snapshot.
	 *
	 * @param Settings    $settings The document as it was read.
	 * @param string|null $basis    What a write over this document is bound to (opaque); null when nothing was stored.
	 * @param string|null $blocker  The reason code when the stored settings can not be written (a newer or damaged document); null when they can.
	 * @param string|null $table    The options table the read was made from (opaque, handed back with the basis); null when the snapshot knows none.
	 */
	public function __construct(
		public readonly Settings $settings,
		public readonly ?string $basis,
		public readonly ?string $blocker,
		public readonly ?string $table = null,
	) {
	}

	/**
	 * The fingerprint of the document of this read.
	 */
	public function fingerprint(): string {
		return Fingerprint::of( $this->settings->to_array() );
	}
}
