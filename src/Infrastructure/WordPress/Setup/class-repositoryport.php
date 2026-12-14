<?php
/**
 * The settings repository, as the setup guide sees it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Setup;

use MagneroSEO\Domain\Settings;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;

/**
 * The settings port over the real settings repository: a snapshot is one fresh read of the option row (its exact stored text is the basis), and a write is a conditional write on those exact bytes,
 * validated by the one settings schema; a newer or damaged stored document is never rewritten, and a row that another writer changed since the snapshot is a conflict that changes nothing.
 */
final class RepositoryPort implements SettingsPort {

	/**
	 * Creates the port.
	 *
	 * @param SettingsRepository $repository The settings repository.
	 */
	public function __construct( private readonly SettingsRepository $repository ) {
	}

	/**
	 * Reads the settings once, from the database.
	 */
	public function snapshot(): SettingsSnapshot {
		$fresh = $this->repository->fresh();

		return new SettingsSnapshot( $fresh['settings'], $fresh['raw'], null === $fresh['blocker'] ? null : $fresh['blocker']->code, $fresh['table'] );
	}

	/**
	 * Writes a whole document over the row of the snapshot, only while the row still holds exactly the bytes the snapshot read.
	 *
	 * @param SettingsSnapshot $basis    The snapshot the document was derived from.
	 * @param Settings         $settings The settings to store.
	 * @return string One of the constants of SettingsPort.
	 */
	public function save_from( SettingsSnapshot $basis, Settings $settings ): string {
		if ( null !== $basis->blocker ) {
			return self::BLOCKED;
		}

		$written = $this->repository->save_from(
			array(
				'state'    => null === $basis->basis ? SettingsRepository::FRESH_ABSENT : SettingsRepository::FRESH_ROW,
				'raw'      => $basis->basis,
				'settings' => $basis->settings,
				'blocker'  => null,
				'table'    => $basis->table,
			),
			$settings
		);

		return match ( $written ) {
			SettingsRepository::WRITE_WRITTEN, SettingsRepository::WRITE_UNCHANGED => self::SAVED,
			SettingsRepository::WRITE_STALE => self::CONFLICT,
			SettingsRepository::WRITE_BLOCKED => self::BLOCKED,
			default => self::FAILED,
		};
	}
}
