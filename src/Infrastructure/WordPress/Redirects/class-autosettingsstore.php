<?php
/**
 * The option of the automatic redirect settings: reads it strictly and writes it by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Redirects\Auto\Settings;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;

/**
 * One small versioned document (Settings) in an option of its own, not autoloaded: the opt-in of the automatic redirects, off until the owner turns it on.
 * The name of the option is given to the constructor (the default is OPTION), so the data register of the product can hand over its own entry for it.
 *
 * - get() and state() read what the options cache has, never write, and never throw. A document that is absent, of a newer version, or not exactly what
 *   Settings writes is read as the defaults, with the switch off.
 * - save() is strict and writes only against the stored bytes it read from the database row (compare-and-swap, JsonOption): nothing is written unless the
 *   whole input is valid, a document of a newer version or one that is not readable is never overwritten ("blocked"), and a change made by someone else
 *   in between is "stale", not lost.
 * Reading this option is the only thing the automatic redirects do on an event of a post or a term before they know the switch is on.
 */
final class AutoSettingsStore {

	/**
	 * The default name of the option.
	 */
	public const OPTION = 'magneroseo_redirect_auto_settings';

	/**
	 * Outcomes of save().
	 */
	public const SAVED   = 'saved';
	public const INVALID = 'invalid';
	public const BLOCKED = 'blocked';
	public const STALE   = 'stale';
	public const FAILED  = 'failed';

	/**
	 * The option reader and writer.
	 *
	 * @var JsonOption
	 */
	private JsonOption $option;

	/**
	 * Creates the store.
	 *
	 * @param string $option The name of the option; OPTION by default.
	 */
	public function __construct( string $option = self::OPTION ) {
		$this->option = new JsonOption( $option, false );
	}

	/**
	 * The current settings (the defaults, with the switch off, when nothing usable is stored).
	 */
	public function get(): Settings {
		$read = $this->option->cached();

		return JsonOption::PRESENT === $read['status'] ? Settings::from_stored( $read['document'] ) : Settings::default_settings();
	}

	/**
	 * What is stored: one of the STATE_ words of Settings. Something that is not canonical JSON is invalid.
	 */
	public function state(): string {
		$read = $this->option->cached();

		if ( JsonOption::ABSENT === $read['status'] ) {
			return Settings::STATE_ABSENT;
		}

		return JsonOption::PRESENT === $read['status'] ? Settings::state( $read['document'] ) : Settings::STATE_INVALID;
	}

	/**
	 * Applies a change to the stored settings, strictly.
	 *
	 * @param array<array-key, mixed> $input The keys to change, in the types Settings::parse() expects (see Settings::coerce_form()).
	 * @return array{status: string, settings: Settings, issues: list<Issue>}
	 */
	public function save( array $input ): array {
		$fresh   = $this->option->fresh();
		$current = JsonOption::PRESENT === $fresh['status'] ? Settings::from_stored( $fresh['document'] ) : Settings::default_settings();

		// A row that is not canonical JSON, or a document of a newer version or of another shape, is never replaced.
		$state = JsonOption::ABSENT === $fresh['status'] ? Settings::STATE_ABSENT : ( JsonOption::PRESENT === $fresh['status'] ? Settings::state( $fresh['document'] ) : Settings::STATE_INVALID );

		if ( Settings::STATE_ABSENT !== $state && Settings::STATE_CURRENT !== $state ) {
			return array(
				'status'   => self::BLOCKED,
				'settings' => $current,
				'issues'   => array(),
			);
		}

		$parsed = Settings::parse( $input, $current );

		if ( array() !== $parsed['issues'] ) {
			return array(
				'status'   => self::INVALID,
				'settings' => $current,
				'issues'   => $parsed['issues'],
			);
		}

		$written = $this->option->write( $parsed['settings']->to_array(), $fresh['raw'] );

		if ( JsonOption::SAVED === $written ) {
			return array(
				'status'   => self::SAVED,
				'settings' => $parsed['settings'],
				'issues'   => array(),
			);
		}

		return array(
			'status'   => JsonOption::STALE === $written ? self::STALE : self::FAILED,
			'settings' => $this->get(),
			'issues'   => array(),
		);
	}
}
