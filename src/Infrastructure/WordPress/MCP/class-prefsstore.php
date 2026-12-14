<?php
/**
 * The option that stores the switches of the MCP server.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\MCP\Prefs;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;

/**
 * The versioned preferences (Prefs) in one small autoloaded option, stored as canonical JSON by JsonOption and written by compare-and-swap, so two
 * administrators saving at once cannot overwrite each other (the loser is told it is stale). The option name is given by the caller (the registered
 * name of the plugin's data catalog); nothing here knows it.
 *
 * Nothing stored means everything off. A newer or unreadable stored value reads as everything off too, so the server never answers from a document
 * this build does not understand, and it is never replaced (save() answers BLOCKED). enabled() reads the options cache (used once at boot);
 * current() reads the database row itself and is what every call of a tool asks, so a switch that was turned off takes effect on the next call.
 */
final class PrefsStore {

	public const SAVED   = 'saved';
	public const BLOCKED = 'blocked';
	public const STALE   = 'stale';
	public const FAILED  = 'failed';

	/**
	 * The storage.
	 *
	 * @var JsonOption
	 */
	private JsonOption $storage;

	/**
	 * Creates the store.
	 *
	 * @param string $option The name of the option that holds the document.
	 */
	public function __construct( string $option ) {
		$this->storage = new JsonOption( $option, true );
	}

	/**
	 * What the stored value is for this build, from the options cache.
	 *
	 * @return string One of Prefs::ABSENT, CURRENT, NEWER, INVALID.
	 */
	public function state(): string {
		return self::state_of( $this->storage->cached() );
	}

	/**
	 * Whether the server is on: the stored switch, false when nothing is stored or the value cannot be read. From the options cache.
	 */
	public function enabled(): bool {
		return $this->prefs()->enabled;
	}

	/**
	 * The preferences from the options cache: the stored ones, everything off when nothing is stored or the value cannot be read.
	 */
	public function prefs(): Prefs {
		return self::prefs_of( $this->storage->cached() );
	}

	/**
	 * The preferences read from the database row itself, for the permission check of every call.
	 */
	public function current(): Prefs {
		return self::prefs_of( $this->storage->fresh() );
	}

	/**
	 * The stored value straight from the database with the exact bytes it has: the basis of a change.
	 *
	 * @return array{state: string, prefs: Prefs, raw: string|null}
	 */
	public function fresh(): array {
		$read = $this->storage->fresh();

		return array(
			'state' => self::state_of( $read ),
			'prefs' => self::prefs_of( $read ),
			'raw'   => $read['raw'],
		);
	}

	/**
	 * Stores the preferences, based on a fresh() read.
	 *
	 * @param Prefs                                                $prefs The preferences.
	 * @param array{state: string, prefs: Prefs, raw: string|null} $basis What fresh() returned before the change was made.
	 * @return string One of SAVED, BLOCKED, STALE, FAILED.
	 */
	public function save( Prefs $prefs, array $basis ): string {
		if ( ! in_array( $basis['state'], array( Prefs::ABSENT, Prefs::CURRENT ), true ) ) {
			return self::BLOCKED;
		}

		return match ( $this->storage->write( $prefs->to_array(), $basis['raw'] ) ) {
			JsonOption::SAVED => self::SAVED,
			JsonOption::STALE => self::STALE,
			default => self::FAILED,
		};
	}

	/**
	 * The state of an interpreted stored value.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read What JsonOption read.
	 */
	private static function state_of( array $read ): string {
		return JsonOption::INVALID === $read['status'] ? Prefs::INVALID : Prefs::inspect( $read['document'] );
	}

	/**
	 * The preferences of an interpreted stored value: the defaults unless it is a current document.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read What JsonOption read.
	 */
	private static function prefs_of( array $read ): Prefs {
		return Prefs::from_document( $read['document'] ) ?? Prefs::defaults();
	}
}
