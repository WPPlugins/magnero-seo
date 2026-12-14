<?php
/**
 * The plain configuration of IndexNow: the switches and the reference of the key.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

/**
 * One immutable, versioned document of its own, stored apart from the site settings in one small autoloaded option (it is the only thing a request
 * reads before it knows whether IndexNow is on). It holds no secret and no address:
 *
 *  - revision: counts every change; a form or a tool names the revision it read and a write over another one is refused as stale.
 *  - enabled: the module's own switch, off by default. Nothing is sent, scheduled, queued by an event or served while it is off.
 *  - auto: whether a meaningful change of a published page is queued by itself (on by default once the module is on). The manual actions work
 *    whatever it says.
 *  - epoch: counts the changes that make everything in flight stale (the switch, a new key). A run that took a batch under another epoch cannot
 *    finish it.
 *  - key_ref and key_at: the reference of the current key (Key::ref(), empty without a key) and the Unix time it was made.
 *
 * Stored as exactly these keys in this order. A newer or unreadable value is never replaced. Pure and stateless.
 */
final class Config {

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	/**
	 * The stored value is absent.
	 */
	public const ABSENT = 'absent';

	/**
	 * The stored value is a document of this version that reads back exactly.
	 */
	public const CURRENT = 'current';

	/**
	 * The stored value carries a version newer than this build knows.
	 */
	public const NEWER = 'newer';

	/**
	 * The stored value is not a document this build can read.
	 */
	public const INVALID = 'invalid';

	/**
	 * The largest counter value, so that no counter overflows and every revision is a number a tool can carry.
	 */
	private const MAX_COUNT = 2147483647;

	/**
	 * Creates the configuration from checked values.
	 *
	 * @param int    $revision The revision.
	 * @param bool   $enabled  Whether the module is on.
	 * @param bool   $auto     Whether a meaningful change is queued by itself.
	 * @param int    $epoch    The epoch.
	 * @param string $key_ref  The reference of the current key, an empty text without a key.
	 * @param int    $key_at   The Unix time the current key was made, 0 without a key.
	 */
	private function __construct(
		public readonly int $revision,
		public readonly bool $enabled,
		public readonly bool $auto,
		public readonly int $epoch,
		public readonly string $key_ref,
		public readonly int $key_at,
	) {
	}

	/**
	 * The defaults: off, nothing queued by itself yet, no key.
	 */
	public static function defaults(): self {
		return new self( 0, false, true, 0, '', 0 );
	}

	/**
	 * What a stored value is for this version.
	 *
	 * @param mixed $stored The stored value, null when nothing is stored.
	 * @return string One of ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( mixed $stored ): string {
		if ( null === $stored ) {
			return self::ABSENT;
		}

		if ( ! is_array( $stored ) || ! isset( $stored['version'] ) || ! is_int( $stored['version'] ) || $stored['version'] < 1 ) {
			return self::INVALID;
		}

		if ( $stored['version'] > self::VERSION ) {
			return self::NEWER;
		}

		return null === self::from_stored( $stored ) ? self::INVALID : self::CURRENT;
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'enabled', 'auto', 'epoch', 'key_ref', 'key_at' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		$revision = $stored['revision'];
		$epoch    = $stored['epoch'];
		$key_at   = $stored['key_at'];
		$key_ref  = $stored['key_ref'];

		if ( ! is_int( $revision ) || $revision < 0 || $revision > self::MAX_COUNT || ! is_bool( $stored['enabled'] ) || ! is_bool( $stored['auto'] ) ) {
			return null;
		}

		if ( ! is_int( $epoch ) || $epoch < 0 || $epoch > self::MAX_COUNT || ! is_int( $key_at ) || $key_at < 0 || ! is_string( $key_ref ) ) {
			return null;
		}

		if ( '' !== $key_ref && ! Key::is_ref( $key_ref ) ) {
			return null;
		}

		return new self( $revision, $stored['enabled'], $stored['auto'], $epoch, $key_ref, $key_at );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, enabled: bool, auto: bool, epoch: int, key_ref: string, key_at: int}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'enabled'  => $this->enabled,
			'auto'     => $this->auto,
			'epoch'    => $this->epoch,
			'key_ref'  => $this->key_ref,
			'key_at'   => $this->key_at,
		);
	}

	/**
	 * Whether a key was made and is referenced.
	 */
	public function has_key(): bool {
		return '' !== $this->key_ref;
	}

	/**
	 * With the module switched on or off: a new revision and a new epoch, so that nothing taken before the change can finish after it.
	 *
	 * @param bool $enabled The switch.
	 */
	public function with_enabled( bool $enabled ): self {
		return new self( self::next( $this->revision ), $enabled, $this->auto, self::next( $this->epoch ), $this->key_ref, $this->key_at );
	}

	/**
	 * With the automatic queueing switched on or off: a new revision, the same epoch (what is in flight is not affected).
	 *
	 * @param bool $auto The switch.
	 */
	public function with_auto( bool $auto ): self {
		return new self( self::next( $this->revision ), $this->enabled, $auto, $this->epoch, $this->key_ref, $this->key_at );
	}

	/**
	 * With a new key: its reference and the time, a new revision and a new epoch (the old key location stops being served and what is in flight
	 * was sent under the old key).
	 *
	 * @param string $key_ref The reference of the new key.
	 * @param int    $now     The Unix time.
	 */
	public function with_key( string $key_ref, int $now ): self {
		return new self( self::next( $this->revision ), $this->enabled, $this->auto, self::next( $this->epoch ), $key_ref, max( 0, $now ) );
	}

	/**
	 * The next value of a counter, never above the largest.
	 *
	 * @param int $value The counter.
	 */
	private static function next( int $value ): int {
		return min( self::MAX_COUNT, $value + 1 );
	}
}
