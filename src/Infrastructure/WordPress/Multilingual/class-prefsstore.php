<?php
/**
 * The option that stores the preferences of the multilingual layer.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use MagneroSEO\Domain\Multilingual\Prefs;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;

/**
 * The versioned preferences (Prefs) in one small autoloaded option as canonical JSON (JsonOption), written by compare-and-swap on the exact stored bytes. Nothing stored means the defaults (the
 * layer is off); a newer, corrupt or non-canonical value gives no preferences (prefs() null) and is never replaced (BLOCKED). Reading never writes: an absent row stays absent. A change is based on
 * a fresh() read; if somebody else changed the row in between, the write is STALE and the other writer's value stands. A change that leaves the stored bytes as they are writes nothing.
 *
 * The store holds no value of the site's languages, no language ID and no provider object: only the two choices of Prefs.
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
	public function __construct( string $option = OwnedData::OPTION_MULTILINGUAL_PREFS ) {
		$this->storage = new JsonOption( $option, true );
	}

	/**
	 * What the stored value is for this build.
	 *
	 * @return string One of Prefs::ABSENT, CURRENT, NEWER, INVALID.
	 */
	public function state(): string {
		return self::state_of( $this->storage->cached() );
	}

	/**
	 * The preferences: the stored ones, the defaults when nothing is stored, null when the stored value cannot be read.
	 */
	public function prefs(): ?Prefs {
		$read = $this->storage->cached();

		return JsonOption::ABSENT === $read['status'] ? Prefs::defaults() : Prefs::from_stored( $read['document'] );
	}

	/**
	 * Whether the layer is on: the stored switch, false when nothing is stored or the value cannot be read.
	 */
	public function enabled(): bool {
		$prefs = $this->prefs();

		return null !== $prefs && $prefs->enabled;
	}

	/**
	 * The stored preferences straight from the database, with the exact bytes they have: the basis of a change.
	 *
	 * @return array{state: string, prefs: Prefs|null, raw: string|null}
	 */
	public function fresh(): array {
		$read = $this->storage->fresh();

		return array(
			'state' => self::state_of( $read ),
			'prefs' => JsonOption::ABSENT === $read['status'] ? Prefs::defaults() : Prefs::from_stored( $read['document'] ),
			'raw'   => $read['raw'],
		);
	}

	/**
	 * The revision of the stored preferences: a hash of the exact stored bytes ("nothing stored" has one of its own). It is only meaningful next to the document it was made from, so it is
	 * always made from the raw bytes of one fresh() read.
	 *
	 * @param string|null $raw The stored bytes, null when no row exists.
	 */
	public static function revision_of( ?string $raw ): string {
		return hash( 'sha256', null === $raw ? 'magneroseo-multilingual-prefs:absent' : 'magneroseo-multilingual-prefs:row:' . $raw );
	}

	/**
	 * Stores the preferences, based on a fresh() read.
	 *
	 * @param Prefs                                                     $prefs The preferences.
	 * @param array{state: string, prefs: Prefs|null, raw: string|null} $basis What fresh() returned before the change was made.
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
}
