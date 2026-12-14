<?php
/**
 * The way the setup guide reads and writes the settings document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Setup;

use MagneroSEO\Domain\Settings;

/**
 * What the setup guide needs of the settings: one read of the document (a snapshot: the document, whether it can be written and the basis a write is bound to), and a write of a whole document
 * that is bound to such a snapshot. The real one is the settings repository (RepositoryPort), so there is one settings store and one schema; a test hands in a memory one.
 *
 * There is no way to write that is not bound to a read: the guide reviews a snapshot, compares its fingerprint with the one the review carries, and writes over THAT snapshot. A write whose basis is
 * not what is stored any more is a conflict and changes nothing; the guide never writes a document it derived from an older read over a newer one.
 */
interface SettingsPort {

	/**
	 * The write was done: the stored document is the one that was given.
	 */
	public const SAVED = 'saved';

	/**
	 * Nothing was written because the stored settings are not the ones of the snapshot any more (somebody changed them since it was read).
	 */
	public const CONFLICT = 'conflict';

	/**
	 * Nothing was written because the stored settings are of a newer version or cannot be rewritten without loss.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * Nothing was written and nothing is known to have changed the settings: the write itself failed.
	 */
	public const FAILED = 'failed';

	/**
	 * Reads the settings once, from where they are stored (not from a cache that another process's write would not have cleared).
	 */
	public function snapshot(): SettingsSnapshot;

	/**
	 * Writes a whole settings document over the one of a snapshot, only while the stored settings are still exactly what that snapshot read, through the one validation of the settings repository.
	 *
	 * @param SettingsSnapshot $basis    The snapshot the document was derived from.
	 * @param Settings         $settings The settings to store.
	 * @return string One of SAVED, CONFLICT, BLOCKED and FAILED.
	 */
	public function save_from( SettingsSnapshot $basis, Settings $settings ): string;
}
