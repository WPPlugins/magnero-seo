<?php
/**
 * The configuration of the diagnostics: its switches, the rate of its requests and the choices of the visible breadcrumb.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use MagneroSEO\Domain\Crawler\Document;
use MagneroSEO\Domain\Crawler\Versioned;

/**
 * One immutable, versioned document of its own, stored apart from the site settings in one small autoloaded option (it is the only thing a request reads before it knows
 * whether the module is on). It holds no secret and no address:
 *
 *  - revision: counts every change; a form or a tool names the revision it read and a write over another one is refused as stale.
 *  - epoch: counts the changes that make everything in flight stale (a switch of the module or of the HTTP opt-in). A run that started under another epoch can neither send nor
 *    settle anything.
 *  - enabled: the module's own switch, off by default. While it is off nothing is hooked: no robots.txt line, no shortcode, no block, no function, no queue handler.
 *  - http: the explicit opt-in to requests, off by default and independent of the switch above. While it is off no request is ever made by any action of the module, and
 *    every live check says "unavailable" with the reason.
 *  - gap: the seconds between the starts of two requests to one origin (Limits::GAP_MIN to GAP_MAX, default Limits::GAP_DEFAULT).
 *  - crumbs: the visible breadcrumb (TEC-04): its own switch (off by default; nothing is ever inserted into a theme), the home label (empty for the default word) and the
 *    separator. Both are plain text: no markup bracket, no shortcode bracket, no control or format character.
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
	 * The separator of a site that chose nothing.
	 */
	public const DEFAULT_SEPARATOR = '›';

	/**
	 * The largest counter value, so that no counter overflows and every revision is a number a tool can carry.
	 */
	private const MAX_COUNT = 2147483647;

	/**
	 * Creates the configuration from checked values.
	 *
	 * @param int    $revision    The revision.
	 * @param int    $epoch       The epoch.
	 * @param bool   $enabled     Whether the module is on.
	 * @param bool   $http        Whether requests are allowed.
	 * @param int    $gap         Seconds between two request starts to one origin.
	 * @param bool   $crumbs      Whether the visible breadcrumb is on.
	 * @param string $home        The home label, empty for the default word.
	 * @param string $separator   The separator.
	 */
	private function __construct(
		public readonly int $revision,
		public readonly int $epoch,
		public readonly bool $enabled,
		public readonly bool $http,
		public readonly int $gap,
		public readonly bool $crumbs,
		public readonly string $home,
		public readonly string $separator,
	) {
	}

	/**
	 * The defaults: everything off, the default gap and separator.
	 */
	public static function defaults(): self {
		return new self( 0, 0, false, false, Limits::GAP_DEFAULT, false, '', self::DEFAULT_SEPARATOR );
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'epoch', 'enabled', 'http', 'gap', 'crumbs' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		if ( ! self::counter( $stored['revision'] ) || ! self::counter( $stored['epoch'] ) || ! is_bool( $stored['enabled'] ) || ! is_bool( $stored['http'] ) ) {
			return null;
		}

		if ( ! is_int( $stored['gap'] ) || $stored['gap'] < Limits::GAP_MIN || $stored['gap'] > Limits::GAP_MAX ) {
			return null;
		}

		$crumbs = $stored['crumbs'];

		if ( ! is_array( $crumbs ) || array( 'on', 'home', 'sep' ) !== array_keys( $crumbs ) || ! is_bool( $crumbs['on'] ) ) {
			return null;
		}

		if ( ! is_string( $crumbs['home'] ) || ! self::label_ok( $crumbs['home'], Limits::LABEL_CHARS, true ) || ! is_string( $crumbs['sep'] ) || ! self::label_ok( $crumbs['sep'], Limits::SEPARATOR_CHARS, false ) ) {
			return null;
		}

		return new self( $stored['revision'], $stored['epoch'], $stored['enabled'], $stored['http'], $stored['gap'], $crumbs['on'], $crumbs['home'], $crumbs['sep'] );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, epoch: int, enabled: bool, http: bool, gap: int, crumbs: array{on: bool, home: string, sep: string}}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'epoch'    => $this->epoch,
			'enabled'  => $this->enabled,
			'http'     => $this->http,
			'gap'      => $this->gap,
			'crumbs'   => array(
				'on'   => $this->crumbs,
				'home' => $this->home,
				'sep'  => $this->separator,
			),
		);
	}

	/**
	 * Whether a text is a usable label or separator: valid UTF-8 with no leading or trailing white space, within the number of characters, and no markup bracket, no shortcode
	 * bracket and no control, format, separator-line or private character (the bidirectional overrides and the zero-width characters are format characters).
	 *
	 * @param string $value       The text.
	 * @param int    $chars       The most characters.
	 * @param bool   $allow_empty Whether the empty text is accepted.
	 */
	public static function label_ok( string $value, int $chars, bool $allow_empty ): bool {
		if ( '' === $value ) {
			return $allow_empty;
		}

		if ( ! mb_check_encoding( $value, 'UTF-8' ) || trim( $value ) !== $value || mb_strlen( $value, 'UTF-8' ) > $chars ) {
			return false;
		}

		return 1 !== preg_match( '/[\p{C}\p{Zl}\p{Zp}<>\[\]]/u', $value );
	}

	/**
	 * With the module switched on or off: a new revision and a new epoch, so that nothing started before the change can send or settle after it.
	 *
	 * @param bool $enabled The switch.
	 */
	public function with_enabled( bool $enabled ): self {
		return new self( self::next( $this->revision ), self::next( $this->epoch ), $enabled, $this->http, $this->gap, $this->crumbs, $this->home, $this->separator );
	}

	/**
	 * With the HTTP opt-in given or withdrawn: a new revision and a new epoch.
	 *
	 * @param bool $http The opt-in.
	 */
	public function with_http( bool $http ): self {
		return new self( self::next( $this->revision ), self::next( $this->epoch ), $this->enabled, $http, $this->gap, $this->crumbs, $this->home, $this->separator );
	}

	/**
	 * With another gap between two request starts to one origin: a new revision, the same epoch. A value outside the allowed range is cut into it.
	 *
	 * @param int $gap Seconds.
	 */
	public function with_gap( int $gap ): self {
		return new self( self::next( $this->revision ), $this->epoch, $this->enabled, $this->http, max( Limits::GAP_MIN, min( Limits::GAP_MAX, $gap ) ), $this->crumbs, $this->home, $this->separator );
	}

	/**
	 * With other choices of the visible breadcrumb: a new revision, the same epoch. The caller has checked the texts with label_ok().
	 *
	 * @param bool   $on        The switch.
	 * @param string $home      The home label, empty for the default word.
	 * @param string $separator The separator.
	 */
	public function with_crumbs( bool $on, string $home, string $separator ): self {
		return new self( self::next( $this->revision ), $this->epoch, $this->enabled, $this->http, $this->gap, $on, $home, $separator );
	}

	/**
	 * Whether a value is a counter: a whole number from 0 to the largest.
	 *
	 * @param mixed $value The value.
	 */
	private static function counter( mixed $value ): bool {
		return is_int( $value ) && $value >= 0 && $value <= self::MAX_COUNT;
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
