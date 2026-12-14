<?php
/**
 * The option that stores the settings of the public SEO projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use MagneroSEO\Domain\Presentation\Limits;
use MagneroSEO\Domain\Presentation\PresentationSettings;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;

/**
 * The versioned settings (PresentationSettings) in one small autoloaded option, stored as canonical JSON by JsonOption and written only by compare-and-swap on the exact bytes
 * that were read, so the loser of a race gets STALE and nothing is overwritten. The option name is given by the caller (the registered name from the register of owned data).
 *
 * Nothing stored means the defaults (everything is off). A document of a newer version, a damaged one, or one that is not exactly what this build writes gives no settings
 * (settings() is null), so nothing is switched on, registered or served from a document this build does not understand, and it is never replaced (save() answers BLOCKED).
 * The revision of a document is the first twenty digits of the SHA-256 of its exact stored text (the empty text for nothing stored): what a change has to carry back.
 */
final class SettingsStore {

	/**
	 * The settings were written.
	 */
	public const SAVED = 'saved';

	/**
	 * The stored value is of a newer version, damaged or not exactly this build's document: nothing was written.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * Somebody changed the stored document since it was read: nothing was written.
	 */
	public const STALE = 'stale';

	/**
	 * The document would be larger than its bound, or the write did not end with the document stored as given.
	 */
	public const FAILED = 'failed';

	/**
	 * The storage.
	 *
	 * @var JsonOption
	 */
	private JsonOption $storage;

	/**
	 * Creates the store.
	 *
	 * @param Names $names The storage names.
	 */
	public function __construct( Names $names ) {
		$this->storage = new JsonOption( $names->settings_option, true );
	}

	/**
	 * What the stored value is for this build.
	 *
	 * @return string One of PresentationSettings::ABSENT, CURRENT, NEWER, INVALID.
	 */
	public function state(): string {
		return self::state_of( $this->storage->cached() );
	}

	/**
	 * The settings: the stored ones, the defaults when nothing is stored, null when the stored value cannot be read.
	 */
	public function settings(): ?PresentationSettings {
		return self::settings_of( $this->storage->cached() );
	}

	/**
	 * Whether the module is on: the stored switch, false when nothing is stored or the value cannot be read.
	 */
	public function enabled(): bool {
		$settings = $this->settings();

		return null !== $settings && $settings->enabled();
	}

	/**
	 * The revision of the stored document as the options cache has it.
	 */
	public function revision(): string {
		return self::revision_of( $this->storage->cached()['raw'] );
	}

	/**
	 * The stored settings straight from the database, with the exact bytes they have: the basis of a change.
	 *
	 * @return array{state: string, settings: PresentationSettings|null, raw: string|null}
	 */
	public function fresh(): array {
		$read = $this->storage->fresh();

		return array(
			'state'    => self::state_of( $read ),
			'settings' => self::settings_of( $read ),
			'raw'      => $read['raw'],
		);
	}

	/**
	 * Stores the settings, based on a fresh() read.
	 *
	 * @param PresentationSettings $settings The settings.
	 * @param array<string, mixed> $basis    What fresh() returned before the change was made.
	 * @return string One of SAVED, BLOCKED, STALE, FAILED.
	 *
	 * @phpstan-param array{state: string, settings: PresentationSettings|null, raw: string|null} $basis
	 */
	public function save( PresentationSettings $settings, array $basis ): string {
		if ( ! in_array( $basis['state'], array( PresentationSettings::ABSENT, PresentationSettings::CURRENT ), true ) ) {
			return self::BLOCKED;
		}

		$json = JsonOption::encode( $settings->to_array() );

		if ( null === $json || strlen( $json ) > Limits::DOCUMENT_BYTES ) {
			return self::FAILED;
		}

		return match ( $this->storage->write( $settings->to_array(), $basis['raw'] ) ) {
			JsonOption::SAVED => self::SAVED,
			JsonOption::STALE => self::STALE,
			default => self::FAILED,
		};
	}

	/**
	 * The revision of a stored text.
	 *
	 * @param string|null $raw The exact stored text, null when nothing is stored.
	 */
	public static function revision_of( ?string $raw ): string {
		return substr( hash( 'sha256', $raw ?? '' ), 0, 20 );
	}

	/**
	 * The state of an interpreted stored value.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read What JsonOption read.
	 */
	private static function state_of( array $read ): string {
		return JsonOption::INVALID === $read['status'] ? PresentationSettings::INVALID : PresentationSettings::inspect( $read['document'] );
	}

	/**
	 * The settings of an interpreted stored value, null when it cannot be read.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read What JsonOption read.
	 */
	private static function settings_of( array $read ): ?PresentationSettings {
		if ( JsonOption::ABSENT === $read['status'] ) {
			return PresentationSettings::defaults();
		}

		return JsonOption::PRESENT === $read['status'] && null !== $read['document'] ? PresentationSettings::from_document( $read['document'] ) : null;
	}
}
