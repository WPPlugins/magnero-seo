<?php
/**
 * The plain configuration of the link checker: the switch and the rate.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * One immutable, versioned document of its own, stored apart from the site settings in one small autoloaded option (it is the only thing a request reads
 * before it knows whether the checker is on). It holds no secret and no address:
 *
 *  - revision: counts every change; a form or a tool names the revision it read and a write over another one is refused as stale.
 *  - enabled: the module's own switch, off by default. While it is off nothing is queued, scheduled or sent. Switching it on only allows the explicit
 *    actions (a person starts a check); it starts nothing by itself.
 *  - epoch: counts the changes that make everything in flight stale (the switch). A run that started under another epoch cannot send or settle anything.
 *  - gap: the seconds between two requests to one host (Limits::GAP_MIN to GAP_MAX, default GAP_DEFAULT).
 *
 * Stored as exactly these keys in this order. A newer or unreadable value is never replaced. Pure and stateless.
 */
final class Config implements Document {

	use Versioned;

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	/**
	 * The largest counter value, so that no counter overflows and every revision is a number a tool can carry.
	 */
	private const MAX_COUNT = 2147483647;

	/**
	 * Creates the configuration from checked values.
	 *
	 * @param int  $revision The revision.
	 * @param bool $enabled  Whether the module is on.
	 * @param int  $epoch    The epoch.
	 * @param int  $gap      Seconds between two requests to one host.
	 */
	private function __construct(
		public readonly int $revision,
		public readonly bool $enabled,
		public readonly int $epoch,
		public readonly int $gap,
	) {
	}

	/**
	 * The defaults: off, the default gap.
	 */
	public static function defaults(): self {
		return new self( 0, false, 0, Limits::GAP_DEFAULT );
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'enabled', 'epoch', 'gap' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		if ( ! is_int( $stored['revision'] ) || $stored['revision'] < 0 || $stored['revision'] > self::MAX_COUNT || ! is_bool( $stored['enabled'] ) ) {
			return null;
		}

		if ( ! is_int( $stored['epoch'] ) || $stored['epoch'] < 0 || $stored['epoch'] > self::MAX_COUNT || ! is_int( $stored['gap'] ) || $stored['gap'] < Limits::GAP_MIN || $stored['gap'] > Limits::GAP_MAX ) {
			return null;
		}

		return new self( $stored['revision'], $stored['enabled'], $stored['epoch'], $stored['gap'] );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, enabled: bool, epoch: int, gap: int}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'enabled'  => $this->enabled,
			'epoch'    => $this->epoch,
			'gap'      => $this->gap,
		);
	}

	/**
	 * With the module switched on or off: a new revision and a new epoch, so that nothing started before the change can send or settle after it.
	 *
	 * @param bool $enabled The switch.
	 */
	public function with_enabled( bool $enabled ): self {
		return new self( self::next( $this->revision ), $enabled, self::next( $this->epoch ), $this->gap );
	}

	/**
	 * With another gap between two requests to one host: a new revision, the same epoch. A value outside the allowed range is cut into it.
	 *
	 * @param int $gap Seconds.
	 */
	public function with_gap( int $gap ): self {
		return new self( self::next( $this->revision ), $this->enabled, $this->epoch, max( Limits::GAP_MIN, min( Limits::GAP_MAX, $gap ) ) );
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
