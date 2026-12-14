<?php
/**
 * The preferences of the multilingual layer.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Multilingual;

use MagneroSEO\Domain\Issue;

/**
 * The preferences of the multilingual layer: one immutable, versioned document of its own, stored apart from the site settings. "enabled" is the layer's own switch and is off by default;
 * "sitemap_scope" says which languages a sitemap lists while a provider is in use: "request" (the language of the request, the default) or "all" (every language).
 *
 * Stored as exactly {"v": 1, "enabled": bool, "sitemap_scope": "request"|"all"}. The reading is strict and lossless: real booleans and one of the two words, no unknown key, no missing key, no other
 * type; nothing is normalised, so a document that is not exactly canonical is INVALID (and never replaced), and a document of a newer version is NEWER (and never replaced). Input from a person
 * (from_input()) may leave a choice out (it keeps its default) but is as strict about everything it does give. Pure and stateless.
 */
final class Prefs {

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	public const ABSENT  = 'absent';
	public const CURRENT = 'current';
	public const NEWER   = 'newer';
	public const INVALID = 'invalid';

	public const SCOPE_REQUEST = 'request';
	public const SCOPE_ALL     = 'all';

	public const UNKNOWN_FIELD = 'unknown_field';
	public const INVALID_FLAG  = 'invalid';
	public const INVALID_SCOPE = 'invalid_scope';

	/**
	 * Creates the preferences from checked values.
	 *
	 * @param bool   $enabled       Whether the layer is on (off by default).
	 * @param string $sitemap_scope SCOPE_REQUEST or SCOPE_ALL.
	 */
	private function __construct( public readonly bool $enabled, public readonly string $sitemap_scope ) {
	}

	/**
	 * The defaults: the layer is off and a sitemap lists the language of its request.
	 */
	public static function defaults(): self {
		return new self( false, self::SCOPE_REQUEST );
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

		if ( ! is_array( $stored ) || ! isset( $stored['v'] ) || ! is_int( $stored['v'] ) || $stored['v'] < 1 ) {
			return self::INVALID;
		}

		if ( $stored['v'] > self::VERSION ) {
			return self::NEWER;
		}

		return null === self::from_stored( $stored ) ? self::INVALID : self::CURRENT;
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one: every key present, no other key, each of the right type, in the canonical order.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || self::VERSION !== ( $stored['v'] ?? null ) ) {
			return null;
		}

		$input = $stored;

		unset( $input['v'] );

		$read = self::from_input( $input );

		if ( null === $read['prefs'] || $read['prefs']->to_array() !== $stored ) {
			return null;
		}

		return $read['prefs'];
	}

	/**
	 * Reads the choices of a person. A missing choice keeps its default; a given one has to be exactly right.
	 *
	 * @param array<array-key, mixed> $input The choices by key.
	 * @return array{prefs: Prefs|null, issues: Issue[]}
	 */
	public static function from_input( array $input ): array {
		$issues   = array();
		$defaults = self::defaults()->choices();

		foreach ( $input as $key => $value ) {
			if ( ! is_string( $key ) || ! array_key_exists( $key, $defaults ) ) {
				$issues[] = new Issue( is_string( $key ) ? $key : '', self::UNKNOWN_FIELD, 'This is not a choice of the multilingual layer.' );
			} elseif ( 'enabled' === $key && ! is_bool( $value ) ) {
				$issues[] = new Issue( $key, self::INVALID_FLAG, 'The choice is on or off.' );
			} elseif ( 'sitemap_scope' === $key && ! in_array( $value, array( self::SCOPE_REQUEST, self::SCOPE_ALL ), true ) ) {
				$issues[] = new Issue( $key, self::INVALID_SCOPE, 'The scope is "request" or "all".' );
			}
		}

		if ( array() !== $issues ) {
			return array(
				'prefs'  => null,
				'issues' => $issues,
			);
		}

		$choices = array_replace( $defaults, $input );

		return array(
			'prefs'  => new self( true === $choices['enabled'], self::SCOPE_ALL === $choices['sitemap_scope'] ? self::SCOPE_ALL : self::SCOPE_REQUEST ),
			'issues' => array(),
		);
	}

	/**
	 * The choices, without the version.
	 *
	 * @return array{enabled: bool, sitemap_scope: string}
	 */
	public function choices(): array {
		return array(
			'enabled'       => $this->enabled,
			'sitemap_scope' => $this->sitemap_scope,
		);
	}

	/**
	 * The stored document.
	 *
	 * @return array{v: int, enabled: bool, sitemap_scope: string}
	 */
	public function to_array(): array {
		return array( 'v' => self::VERSION ) + $this->choices();
	}
}
