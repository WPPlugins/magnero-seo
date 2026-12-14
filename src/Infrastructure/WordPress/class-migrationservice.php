<?php
/**
 * Migration service shared by the REST routes and the admin form.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Migration\Lock;
use MagneroSEO\Domain\Migration\Migrator;
use MagneroSEO\Domain\Migration\Report;
use MagneroSEO\Domain\Migration\Stage;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Retention;
use MagneroSEO\Domain\Versioning;
use Throwable;

/**
 * The migration as a service with no interface of its own: the REST routes and the admin form call it, and
 * so can anything else (WP-CLI, a future panel or MCP tool). Nothing runs on its own. There is no scan on a
 * front-end request, on activation or on an admin page view; a call does at most one batch of 1 to 100
 * records and is always an explicit act of someone who passed the caller's permission check.
 *
 * Single site only: on a multisite install every call is refused before anything is read or written, so
 * no other blog and no network option is touched. The multisite contract is a later phase's.
 */
final class MigrationService {

	/**
	 * Creates the service.
	 *
	 * @param OptionState $state Option backed progress store.
	 */
	public function __construct( private readonly OptionState $state ) {
	}

	/**
	 * Runs one batch of the migration.
	 *
	 * @param int $batch Maximum number of records to process, 1 to 100.
	 */
	public function run( int $batch = Migrator::MAX_BATCH ): Report {
		if ( is_multisite() ) {
			return Report::stopped( Report::REJECTED, Report::CODE_MULTISITE );
		}

		try {
			$owner = bin2hex( random_bytes( 16 ) );
		} catch ( Throwable ) {
			return Report::stopped( Report::FAILED, Report::CODE_NO_OWNER );
		}

		$migrator = new Migrator(
			new Lock( new OptionLockStore(), $owner ),
			$this->state,
			self::stages(),
			static fn (): int => time()
		);

		return $migrator->run( $batch );
	}

	/**
	 * The stages in migration order; run() and status() must agree on them. The three original names and their
	 * order stay, so a checkpoint saved by an older build still resumes where it was. The settings document is
	 * looked at once more at the end, because such a resumed pass has already left the first settings stage.
	 *
	 * @return Stage[]
	 */
	private static function stages(): array {
		return array( new SettingsStage(), MetaStage::posts(), MetaStage::terms(), new SettingsStage( true ) );
	}

	/**
	 * Where the data stands: states, codes, counts and a cursor, never stored content.
	 *
	 * @return array<string, mixed>
	 */
	public function status(): array {
		$checkpoint   = $this->state->load();
		$settings_raw = get_option( OwnedData::OPTION_SETTINGS, null );
		$settings     = Versioning::settings( $settings_raw );
		$lock         = Rows::option( OwnedData::OPTION_MIGRATION_LOCK );
		$expiry       = null === $lock ? null : Lock::expiry( $lock );

		// Read only, like the rest of this method. State that is not this build's is named, not hidden behind "fresh".
		$unsupported = $this->state->blocker();

		if ( null === $unsupported && $checkpoint->names_unknown_stage( array_map( static fn ( Stage $stage ): string => $stage->name(), self::stages() ) ) ) {
			$unsupported = Report::CODE_CHECKPOINT_UNKNOWN_STAGE;
		}

		if ( null !== $unsupported ) {
			$state = 'unsupported';
		} elseif ( ! $checkpoint->is_started() ) {
			$state = 'unchecked';
		} elseif ( ! $checkpoint->is_done() ) {
			$state = 'partial';
		} else {
			$state = $checkpoint->blocked > 0 ? 'blocked' : 'complete';
		}

		return array(
			'supported'                => ! is_multisite(),
			'current_data_version'     => Versioning::DATA_VERSION,
			'data_version'             => $this->state->version(),
			'state'                    => $state,
			'state_blocker'            => $unsupported,
			'stage'                    => $checkpoint->stage,
			'cursor'                   => $checkpoint->cursor,
			'migrated'                 => $checkpoint->migrated,
			'current'                  => $checkpoint->current,
			'blocked'                  => $checkpoint->blocked,
			'codes'                    => $checkpoint->codes,
			'locked'                   => null !== $expiry && $expiry > time(),
			'settings'                 => array(
				'status' => $settings->status,
				'code'   => $settings->code,
			),
			'max_batch'                => Migrator::MAX_BATCH,
			'delete_data_on_uninstall' => Retention::delete_on_uninstall( $settings_raw ),
		);
	}
}
