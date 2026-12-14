<?php
/**
 * The option that stores the preferences of the commerce module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;

/**
 * The versioned commerce preferences (CommercePrefs) in one small autoloaded option as canonical JSON (JsonOption), written by
 * compare-and-swap. The caller names the option. Nothing stored means the defaults (module off); a newer or unreadable value gives
 * no preferences (prefs() null) and is never replaced (BLOCKED).
 */
final class CommercePrefsStore {

	/**
	 * The preferences were written.
	 */
	public const SAVED = 'saved';

	/**
	 * The stored value is of a newer version or damaged: nothing was written.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * Somebody changed the stored document since it was read: nothing was written.
	 */
	public const STALE = 'stale';

	/**
	 * The write did not end with the document stored as given.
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
	 * @param string $option The name of the option that holds the document.
	 */
	public function __construct( string $option ) {
		$this->storage = new JsonOption( $option, true );
	}

	/**
	 * What the stored value is for this build.
	 *
	 * @return string One of CommercePrefs::ABSENT, CURRENT, NEWER, INVALID.
	 */
	public function state(): string {
		return self::state_of( $this->storage->cached() );
	}

	/**
	 * Whether the stored value can be read: nothing stored yet, or a current document.
	 */
	public function readable(): bool {
		return in_array( $this->state(), array( CommercePrefs::ABSENT, CommercePrefs::CURRENT ), true );
	}

	/**
	 * The preferences: the stored ones, the defaults when nothing is stored, null when the stored value cannot be read.
	 */
	public function prefs(): ?CommercePrefs {
		$read = $this->storage->cached();

		return JsonOption::ABSENT === $read['status'] ? CommercePrefs::defaults() : CommercePrefs::from_stored( $read['document'] );
	}

	/**
	 * Whether the module is on: the stored switch, false when nothing is stored or the value cannot be read.
	 */
	public function enabled(): bool {
		$prefs = $this->prefs();

		return null !== $prefs && $prefs->enabled;
	}

	/**
	 * The stored preferences straight from the database, with the exact bytes they have: the basis of a change.
	 *
	 * @return array{state: string, prefs: CommercePrefs|null, raw: string|null}
	 */
	public function fresh(): array {
		$read = $this->storage->fresh();

		return array(
			'state' => self::state_of( $read ),
			'prefs' => JsonOption::ABSENT === $read['status'] ? CommercePrefs::defaults() : CommercePrefs::from_stored( $read['document'] ),
			'raw'   => $read['raw'],
		);
	}

	/**
	 * The revision of the stored preferences: a hash of the exact stored bytes ("nothing stored" has one of its own). It is the basis a form carries, and it is meaningful only next to the
	 * document it was made from, so it is always made from the raw bytes of the very read that gave the document (fresh()), never from another read.
	 *
	 * @param string|null $raw The stored bytes, null when no row exists.
	 */
	public static function revision_of( ?string $raw ): string {
		return hash( 'sha256', null === $raw ? 'magneroseo-commerce-prefs:absent' : 'magneroseo-commerce-prefs:row:' . $raw );
	}

	/**
	 * Stores the preferences, based on a fresh() read.
	 *
	 * @param CommercePrefs                                                     $prefs The preferences.
	 * @param array{state: string, prefs: CommercePrefs|null, raw: string|null} $basis What fresh() returned before the change was made.
	 * @return string One of SAVED, BLOCKED, STALE, FAILED.
	 */
	public function save( CommercePrefs $prefs, array $basis ): string {
		if ( ! in_array( $basis['state'], array( CommercePrefs::ABSENT, CommercePrefs::CURRENT ), true ) ) {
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
		return JsonOption::INVALID === $read['status'] ? CommercePrefs::INVALID : CommercePrefs::inspect( $read['document'] );
	}
}
