<?php
/**
 * Migration stage of the settings document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Migration\Record;
use MagneroSEO\Domain\Migration\Stage;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\VersionDecision;
use MagneroSEO\Domain\Versioning;
use MagneroSEO\Infrastructure\WordPress\Portability\SafeData;

/**
 * The migration stage of the settings document: at most one record (cursor 1). It is written with a
 * compare-and-swap on the raw stored value, so a settings save made while the migration runs is never
 * overwritten with a conversion of the older document.
 *
 * The migration has this stage twice. The first one keeps its original name and place at the front. The second,
 * the final upgrade, comes after every other stage: a pass that was saved part way by an older build is resumed
 * past the first one, and without a second look the settings document would never reach the current version. Both
 * decide the same way (a document that is current by then is simply counted as current again).
 */
final class SettingsStage implements Stage {

	private const CURSOR = 1;

	/**
	 * Stage name of the first look at the settings document.
	 */
	private const NAME = 'settings';

	/**
	 * Stage name of the final look. A checkpoint only stores names made of lowercase letters and underscores, up
	 * to 16 of them, so this one has no digit.
	 */
	private const FINAL_NAME = 'settings_upgrade';

	/**
	 * Creates a stage.
	 *
	 * @param bool $final_upgrade Whether this is the final look at the end of the migration, not the first one.
	 */
	public function __construct( private readonly bool $final_upgrade = false ) {
	}

	/**
	 * The stage name used in the checkpoint: one of two fixed names, never anything else.
	 */
	public function name(): string {
		return $this->final_upgrade ? self::FINAL_NAME : self::NAME;
	}

	/**
	 * The settings record, when it exists and lies after the cursor.
	 *
	 * @param int $cursor Position after which to read.
	 * @param int $limit  Maximum number of records.
	 */
	public function next( int $cursor, int $limit ): array {
		if ( $cursor >= self::CURSOR || $limit < 1 ) {
			return array();
		}

		$record = $this->find( self::CURSOR );

		return null === $record ? array() : array( $record );
	}

	/**
	 * The settings record, or null when the option does not exist.
	 *
	 * @param int $cursor Position of the record; this stage has only one.
	 */
	public function find( int $cursor ): ?Record {
		$raw = Rows::option( OwnedData::OPTION_SETTINGS );

		if ( null === $raw ) {
			return null;
		}

		$read = SafeData::stored( $raw );

		// Decode without instantiating classes; an unreadable or object-bearing serialized row stays a non-empty string so Versioning blocks it as corrupt.
		return new Record( self::CURSOR, $read['ok'] ? $read['value'] : $raw, $raw );
	}

	/**
	 * Decides what to do with the stored settings value.
	 *
	 * @param mixed $value Stored value, already decoded.
	 */
	public function evaluate( mixed $value ): VersionDecision {
		return Versioning::settings( $value );
	}

	/**
	 * Writes the converted settings only while the stored value is unchanged.
	 *
	 * @param Record                  $record    The record as it was read.
	 * @param array<array-key, mixed> $converted Converted settings document.
	 */
	public function replace( Record $record, array $converted ): string {
		if ( Rows::replace_option( OwnedData::OPTION_SETTINGS, $record->token, maybe_serialize( $converted ) ) ) {
			return self::APPLIED;
		}

		// Nothing was written. If the row still holds what we read, the write itself failed; otherwise it changed.
		return Rows::option( OwnedData::OPTION_SETTINGS ) === $record->token ? self::FAILED : self::CONFLICT;
	}
}
