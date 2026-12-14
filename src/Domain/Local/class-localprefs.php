<?php
/**
 * The preferences of the local business module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

use MagneroSEO\Domain\Issue;

/**
 * The preferences of the local business module: one immutable versioned document of its own, stored apart from the site settings.
 * "enabled" is the module's own switch and is off by default; "output_home" and "output_pages" write the primary location on the home
 * page and a location on its own page; "shortcodes" lets the public shortcodes answer; "map_provider" (none, openstreetmap, google) picks
 * the plain outward map link; "link_organization" lets a location name the Organization of the site identity as its parent.
 *
 * Stored as {"version": 1} plus exactly these six keys. A newer or unreadable value is never replaced. Input is strict: real booleans
 * and one of the three providers, no unknown key; a missing choice keeps its default. Pure and stateless.
 */
final class LocalPrefs {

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
	 * The code of a key that is not a choice of the module.
	 */
	public const UNKNOWN_FIELD = 'unknown_field';

	/**
	 * The accepted map providers.
	 */
	public const MAP_PROVIDERS = array( 'none', 'openstreetmap', 'google' );

	/**
	 * Creates the preferences from checked values.
	 *
	 * @param bool   $enabled           Whether the module is on (the module's own switch; off by default).
	 * @param bool   $output_home       Whether the primary location is written on the home page.
	 * @param bool   $output_pages      Whether a location is written on its own page.
	 * @param bool   $shortcodes        Whether the public shortcodes answer.
	 * @param string $map_provider      One of MAP_PROVIDERS.
	 * @param bool   $link_organization Whether a location names the Organization of the site identity as its parent.
	 */
	private function __construct(
		public readonly bool $enabled,
		public readonly bool $output_home,
		public readonly bool $output_pages,
		public readonly bool $shortcodes,
		public readonly string $map_provider,
		public readonly bool $link_organization,
	) {
	}

	/**
	 * The defaults: the module is off, every other flag is on and there is no map link.
	 */
	public static function defaults(): self {
		return new self( false, true, true, true, 'none', true );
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
		if ( ! is_array( $stored ) || self::VERSION !== ( $stored['version'] ?? null ) ) {
			return null;
		}

		$input = $stored;

		unset( $input['version'] );

		$read = self::from_input( $input );

		if ( null === $read['prefs'] || $read['prefs']->to_array() !== $stored ) {
			return null;
		}

		return $read['prefs'];
	}

	/**
	 * Reads the choices of a form. A missing choice keeps its default.
	 *
	 * @param array<array-key, mixed> $input The choices by key: the flags as real booleans and "map_provider".
	 * @return array{prefs: LocalPrefs|null, issues: Issue[]}
	 */
	public static function from_input( array $input ): array {
		$issues   = array();
		$defaults = self::defaults();

		foreach ( array_keys( $input ) as $key ) {
			if ( ! is_string( $key ) || ! array_key_exists( $key, $defaults->choices() ) ) {
				$issues[] = Fields::issue( is_string( $key ) ? $key : '', self::UNKNOWN_FIELD );
			}
		}

		$enabled      = self::flag( $input, 'enabled', $defaults->enabled, $issues );
		$home         = self::flag( $input, 'output_home', $defaults->output_home, $issues );
		$pages        = self::flag( $input, 'output_pages', $defaults->output_pages, $issues );
		$shortcodes   = self::flag( $input, 'shortcodes', $defaults->shortcodes, $issues );
		$organization = self::flag( $input, 'link_organization', $defaults->link_organization, $issues );
		$provider     = Fields::choice( $input['map_provider'] ?? null, 'map_provider', self::MAP_PROVIDERS, $defaults->map_provider, $issues );

		if ( array() !== $issues ) {
			return array(
				'prefs'  => null,
				'issues' => $issues,
			);
		}

		return array(
			'prefs'  => new self( $enabled, $home, $pages, $shortcodes, $provider, $organization ),
			'issues' => array(),
		);
	}

	/**
	 * The choices, without the version.
	 *
	 * @return array{enabled: bool, output_home: bool, output_pages: bool, shortcodes: bool, map_provider: string, link_organization: bool}
	 */
	public function choices(): array {
		return array(
			'enabled'           => $this->enabled,
			'output_home'       => $this->output_home,
			'output_pages'      => $this->output_pages,
			'shortcodes'        => $this->shortcodes,
			'map_provider'      => $this->map_provider,
			'link_organization' => $this->link_organization,
		);
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, enabled: bool, output_home: bool, output_pages: bool, shortcodes: bool, map_provider: string, link_organization: bool}
	 */
	public function to_array(): array {
		return array( 'version' => self::VERSION ) + $this->choices();
	}

	/**
	 * Reads one flag that has to be a real boolean when it is given.
	 *
	 * @param array<array-key, mixed> $input    The input.
	 * @param string                  $key      The key.
	 * @param bool                    $fallback The value of a flag that is not given.
	 * @param Issue[]                 $issues   The issues so far; this call appends to it.
	 */
	private static function flag( array $input, string $key, bool $fallback, array &$issues ): bool {
		if ( ! array_key_exists( $key, $input ) ) {
			return $fallback;
		}

		if ( ! is_bool( $input[ $key ] ) ) {
			$issues[] = Fields::issue( $key, Fields::INVALID );

			return $fallback;
		}

		return $input[ $key ];
	}
}
